<?php
declare(strict_types=1);
/** Admin real-money endpoints: deposits, MXPay withdrawal approvals/rejections, investments, transactions, gift codes. */

function admin_deposits_list(): never {
  require_admin('viewer');
  $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
  $status = is_string($_GET['status'] ?? null) ? $_GET['status'] : 'all';
  $where = ['1=1'];
  $params = [];
  if (in_array($status, ['pending', 'success', 'failed'], true)) { $where[] = 'd.status = ?'; $params[] = $status; }
  if ($q !== '') {
    $like = like_esc($q);
    $where[] = '(d.order_id LIKE ? OR u.full_name LIKE ? OR u.public_id LIKE ? OR COALESCE(d.platform_id,"") LIKE ?)';
    array_push($params, $like, $like, $like, $like);
  }
  $wSql = implode(' AND ', $where);
  $p = db();
  $s = $p->prepare("SELECT d.*, u.public_id AS user_public_id, u.full_name AS user_name FROM deposits d JOIN users u ON u.id = d.user_id WHERE $wSql ORDER BY d.id DESC LIMIT 200");
  $s->execute($params);
  $items = array_map(fn($d) => deposit_out($d) + ['userId' => $d['user_public_id'], 'userName' => $d['user_name']], $s->fetchAll());
  $counts = ['pending' => 0, 'success' => 0, 'failed' => 0];
  foreach ($p->query('SELECT status, COUNT(*) AS c FROM deposits GROUP BY status')->fetchAll() as $r) {
    $counts[$r['status']] = (int)$r['c'];
  }
  ok(['items' => $items, 'counts' => $counts]);
}

function admin_withdrawals_list(): never {
  require_admin('viewer');
  $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
  $status = is_string($_GET['status'] ?? null) ? $_GET['status'] : 'all';
  $where = ['1=1'];
  $params = [];
  if (in_array($status, ['pending', 'processing', 'success', 'rejected', 'failed'], true)) { $where[] = 'w.status = ?'; $params[] = $status; }
  if ($q !== '') {
    $like = like_esc($q);
    $where[] = '(w.order_id LIKE ? OR u.full_name LIKE ? OR u.public_id LIKE ? OR w.bank_name LIKE ? OR w.ifsc LIKE ?)';
    array_push($params, $like, $like, $like, $like, $like);
  }
  $wSql = implode(' AND ', $where);
  $p = db();
  $s = $p->prepare("SELECT w.*, u.public_id AS user_public_id, u.full_name AS user_name FROM withdrawals w JOIN users u ON u.id = w.user_id WHERE $wSql ORDER BY w.id DESC LIMIT 200");
  $s->execute($params);
  $items = array_map(fn($w) => withdrawal_out($w) + ['userId' => $w['user_public_id'], 'userName' => $w['user_name']], $s->fetchAll());
  $counts = ['pending' => 0, 'processing' => 0, 'success' => 0, 'rejected' => 0, 'failed' => 0];
  foreach ($p->query('SELECT status, COUNT(*) AS c FROM withdrawals GROUP BY status')->fetchAll() as $r) {
    $counts[$r['status']] = (int)$r['c'];
  }
  ok(['items' => $items, 'counts' => $counts]);
}

function admin_withdrawal_approve(string $orderId): never {
  $a = require_admin('admin');
  [$apiBase, , $token] = mxpay_urls();

  $wdr = tx(function (PDO $p) use ($orderId, $a) {
    $s = $p->prepare('SELECT * FROM withdrawals WHERE order_id = ? FOR UPDATE');
    $s->execute([$orderId]);
    $row = $s->fetch();
    if (!$row) fail(404, 'not_found', 'Withdrawal request not found');
    if ($row['status'] !== 'pending') fail(422, 'invalid_state', 'Only pending withdrawals can be approved');
    $p->prepare("UPDATE withdrawals SET status = 'processing', reviewed_by_admin_id = ?, reviewed_at = UTC_TIMESTAMP() WHERE id = ?")
      ->execute([(int)$a['id'], (int)$row['id']]);
    return $row;
  });

  $callback = "$apiBase/webhooks/mxpay/payout/$token";
  $amtInr = paise_to_inr((int)$wdr['amount_paise']);
  $refundAndFail = function (string $msg) use ($wdr, $orderId, $a): never {
    tx(function (PDO $p) use ($wdr, $orderId, $msg) {
      $s = $p->prepare('SELECT * FROM withdrawals WHERE id = ? FOR UPDATE');
      $s->execute([(int)$wdr['id']]);
      $cur = $s->fetch();
      if (!$cur || $cur['status'] !== 'processing') return;
      $uid = (int)$cur['user_id'];
      $amt = (int)$cur['amount_paise'];
      $p->prepare("UPDATE withdrawals SET status = 'failed', gateway_message = ?, completed_at = UTC_TIMESTAMP() WHERE id = ?")
        ->execute([substr($msg, 0, 255), (int)$cur['id']]);
      $w = lock_wallet($p, $uid);
      $newTotal = (int)$w['deposit_paise'] + (int)$w['withdrawable_paise'] + $amt;
      $p->prepare('UPDATE wallets SET withdrawable_paise = withdrawable_paise + ? WHERE user_id = ?')->execute([$amt, $uid]);
      $p->prepare("UPDATE wallet_transactions SET status = 'failed' WHERE ref_id = ? AND type = 'withdrawal' AND status = 'pending'")->execute([$orderId]);
      record_wallet_tx($p, $uid, 'refund', 'withdrawable', 'credit', $amt, $newTotal, $orderId, 'success', 'MxPay payout rejected — refunded');
    });
    admin_log($a, 'withdrawal_failed', 'withdrawal', $orderId, ['message' => $msg]);
    fail(502, 'gateway_error', $msg);
  };

  try {
    $res = mxpay_create_payout($orderId, $amtInr, $wdr, $callback);
  } catch (Throwable $e) {
    $refundAndFail($e->getMessage());
  }

  if (($res['status'] ?? false) !== true) {
    $refundAndFail((string)($res['message'] ?? 'MxPay payout request failed'));
  }

  $msg = is_string($res['message'] ?? null) ? $res['message'] : 'Payout initiated';
  db()->prepare('UPDATE withdrawals SET gateway_message = ? WHERE id = ?')->execute([substr($msg, 0, 255), (int)$wdr['id']]);
  admin_log($a, 'withdrawal_approve', 'withdrawal', $orderId, ['amount' => $amtInr]);

  $s = db()->prepare('SELECT w.*, u.public_id AS user_public_id, u.full_name AS user_name FROM withdrawals w JOIN users u ON u.id = w.user_id WHERE w.id = ?');
  $s->execute([(int)$wdr['id']]);
  $row = $s->fetch();
  ok(['withdrawal' => withdrawal_out($row) + ['userId' => $row['user_public_id'], 'userName' => $row['user_name']]]);
}

function admin_withdrawal_reject(string $orderId): never {
  $a = require_admin('admin');
  $note = is_string(body()['note'] ?? null) ? substr(trim(body()['note']), 0, 255) : 'Rejected by admin';
  if ($note === '') $note = 'Rejected by admin';

  tx(function (PDO $p) use ($orderId, $a, $note) {
    $s = $p->prepare('SELECT * FROM withdrawals WHERE order_id = ? FOR UPDATE');
    $s->execute([$orderId]);
    $wdr = $s->fetch();
    if (!$wdr) fail(404, 'not_found', 'Withdrawal request not found');
    if ($wdr['status'] !== 'pending') fail(422, 'invalid_state', 'Only pending withdrawals can be rejected');

    $uid = (int)$wdr['user_id'];
    $amt = (int)$wdr['amount_paise'];
    $p->prepare("UPDATE withdrawals SET status = 'rejected', gateway_message = ?, reviewed_by_admin_id = ?, reviewed_at = UTC_TIMESTAMP(), completed_at = UTC_TIMESTAMP() WHERE id = ?")
      ->execute([$note, (int)$a['id'], (int)$wdr['id']]);
    $w = lock_wallet($p, $uid);
    $newTotal = (int)$w['deposit_paise'] + (int)$w['withdrawable_paise'] + $amt;
    $p->prepare('UPDATE wallets SET withdrawable_paise = withdrawable_paise + ? WHERE user_id = ?')->execute([$amt, $uid]);
    $p->prepare("UPDATE wallet_transactions SET status = 'failed' WHERE ref_id = ? AND type = 'withdrawal' AND status = 'pending'")->execute([$orderId]);
    record_wallet_tx($p, $uid, 'refund', 'withdrawable', 'credit', $amt, $newTotal, $orderId, 'success', $note);
  });

  admin_log($a, 'withdrawal_reject', 'withdrawal', $orderId, ['note' => $note]);
  $s = db()->prepare('SELECT w.*, u.public_id AS user_public_id, u.full_name AS user_name FROM withdrawals w JOIN users u ON u.id = w.user_id WHERE w.order_id = ?');
  $s->execute([$orderId]);
  $row = $s->fetch();
  ok(['withdrawal' => withdrawal_out($row) + ['userId' => $row['user_public_id'], 'userName' => $row['user_name']]]);
}

function admin_investments_list(): never {
  require_admin('viewer');
  $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
  $status = is_string($_GET['status'] ?? null) ? $_GET['status'] : 'all';
  $planName = is_string($_GET['plan'] ?? null) ? trim($_GET['plan']) : 'all';
  $from = is_string($_GET['from'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from']) ? $_GET['from'] : '';
  $to = is_string($_GET['to'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to']) ? $_GET['to'] : '';

  $where = ['1=1'];
  $params = [];
  if (in_array($status, ['active', 'completed'], true)) { $where[] = 'i.status = ?'; $params[] = $status; }
  if ($planName !== '' && $planName !== 'all') { $where[] = 'pl.name = ?'; $params[] = $planName; }
  if ($q !== '') {
    $like = like_esc($q);
    $where[] = '(i.public_id LIKE ? OR u.full_name LIKE ? OR u.public_id LIKE ?)';
    array_push($params, $like, $like, $like);
  }
  if ($from !== '') { $where[] = 'i.started_at >= ?'; $params[] = "$from 00:00:00"; }
  if ($to !== '') { $where[] = 'i.started_at <= ?'; $params[] = "$to 23:59:59"; }

  $p = db();
  $s = $p->prepare('SELECT i.*, pl.name AS plan_name, u.public_id AS user_public_id, u.full_name AS user_name FROM investments i JOIN plans pl ON pl.id = i.plan_id JOIN users u ON u.id = i.user_id WHERE ' . implode(' AND ', $where) . ' ORDER BY i.id DESC LIMIT 200');
  $s->execute($params);
  $items = array_map(fn($r) => investment_out($r) + ['userId' => $r['user_public_id'], 'userName' => $r['user_name']], $s->fetchAll());

  $counts = ['active' => 0, 'completed' => 0, 'totalAmount' => 0];
  $sumPaise = 0;
  foreach ($p->query('SELECT status, COUNT(*) AS c, COALESCE(SUM(amount_paise),0) AS amt FROM investments GROUP BY status')->fetchAll() as $r) {
    $counts[$r['status']] = (int)$r['c'];
    $sumPaise += (int)$r['amt'];
  }
  $counts['totalAmount'] = paise_to_inr($sumPaise);

  $dist = array_map(fn($r) => ['name' => $r['name'], 'value' => (int)$r['c']],
    $p->query('SELECT pl.name, COUNT(*) AS c FROM investments i JOIN plans pl ON pl.id = i.plan_id GROUP BY pl.id ORDER BY c DESC')->fetchAll());
  $monthly = array_map(fn($r) => ['m' => $r['ym'], 'count' => (int)$r['c'], 'value' => paise_to_inr((int)$r['amt'])],
    $p->query("SELECT DATE_FORMAT(started_at, '%Y-%m') AS ym, COUNT(*) AS c, SUM(amount_paise) AS amt FROM investments GROUP BY ym ORDER BY ym ASC LIMIT 12")->fetchAll());

  ok(['items' => $items, 'counts' => $counts, 'distribution' => $dist, 'monthly' => $monthly]);
}

function admin_investment_update(string $publicId): never {
  $a = require_admin('admin');
  $v = new V(body());
  $status = $v->oneOf('status', ['active', 'completed']);
  $v->done();
  $s = db()->prepare('UPDATE investments SET status = ? WHERE public_id = ?');
  $s->execute([$status, $publicId]);
  if ($s->rowCount() === 0) fail(404, 'not_found', 'Investment not found');
  admin_log($a, 'investment_status', 'investment', $publicId, ['status' => $status]);
  ok(['status' => $status]);
}

function admin_transactions_list(): never {
  require_admin('viewer');
  $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
  $type = is_string($_GET['type'] ?? null) ? strtolower(trim($_GET['type'])) : 'all';
  $status = is_string($_GET['status'] ?? null) ? $_GET['status'] : 'all';
  $from = is_string($_GET['from'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from']) ? $_GET['from'] : '';
  $to = is_string($_GET['to'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to']) ? $_GET['to'] : '';

  $where = ['1=1'];
  $params = [];
  $allowed = ['deposit', 'withdrawal', 'investment', 'earning', 'task', 'referral', 'refund', 'admin_adjust', 'joining_bonus', 'gift_code'];
  if (in_array($type, $allowed, true)) { $where[] = 't.type = ?'; $params[] = $type; }
  if (in_array($status, ['success', 'pending', 'failed'], true)) { $where[] = 't.status = ?'; $params[] = $status; }
  if ($q !== '') {
    $like = like_esc($q);
    $where[] = '(t.tx_ref LIKE ? OR COALESCE(t.ref_id,"") LIKE ? OR u.full_name LIKE ? OR u.public_id LIKE ?)';
    array_push($params, $like, $like, $like, $like);
  }
  if ($from !== '') { $where[] = 't.created_at >= ?'; $params[] = "$from 00:00:00"; }
  if ($to !== '') { $where[] = 't.created_at <= ?'; $params[] = "$to 23:59:59"; }

  $s = db()->prepare('SELECT t.*, u.public_id AS user_public_id, u.full_name AS user_name FROM wallet_transactions t JOIN users u ON u.id = t.user_id WHERE ' . implode(' AND ', $where) . ' ORDER BY t.id DESC LIMIT 200');
  $s->execute($params);
  $items = array_map(fn($r) => tx_out($r) + ['userId' => $r['user_public_id'], 'userName' => $r['user_name']], $s->fetchAll());
  ok(['items' => $items]);
}

function gift_code_out(array $g): array {
  return [
    'id' => (string)$g['public_id'],
    'code' => (string)$g['code'],
    'title' => (string)$g['title'],
    'reward' => paise_to_inr((int)$g['reward_paise']),
    'maxUses' => $g['max_uses'] !== null ? (int)$g['max_uses'] : null,
    'uses' => (int)$g['uses'],
    'expiresAt' => iso_utc($g['expires_at'] ?? null),
    'status' => (string)$g['status'],
    'createdAt' => iso_utc($g['created_at'] ?? null),
  ];
}

function gift_code_input(PDO $p, ?int $excludeId = null): array {
  $b = body();
  $v = new V($b);
  $rawCode = is_string($b['code'] ?? null) ? normalize_gift_code($b['code']) : '';
  if (!preg_match(GIFT_CODE_PATTERN, $rawCode)) {
    $v->error('code', 'Code must be 3–40 letters, numbers, - or _');
  }
  $title = $v->str('title', 2, 160, null, 'Title must be 2–160 characters');
  $reward = $v->int('reward', 1, 100000);
  $maxUses = $v->optInt('maxUses', 1, 1000000);
  $status = isset($b['status']) ? $v->oneOf('status', ['active', 'paused']) : 'active';
  $expRaw = $v->optStr('expiresAt', 40);
  $expiresAt = null;
  if ($expRaw !== null) {
    $ts = strtotime($expRaw);
    if ($ts === false) {
      $v->error('expiresAt', 'Invalid expiry date');
    } else {
      $expiresAt = gmdate('Y-m-d H:i:s', $ts);
    }
  }
  $v->done();

  $dupSql = $excludeId
    ? 'SELECT id FROM gift_codes WHERE code = ? AND id <> ? LIMIT 1'
    : 'SELECT id FROM gift_codes WHERE code = ? LIMIT 1';
  $ds = $p->prepare($dupSql);
  $ds->execute($excludeId ? [$rawCode, $excludeId] : [$rawCode]);
  if ($ds->fetchColumn()) {
    fail(409, 'duplicate_code', 'Gift code already exists', ['code' => 'Gift code already exists']);
  }

  return [
    'code' => $rawCode,
    'title' => $title,
    'reward_paise' => $reward * 100,
    'max_uses' => $maxUses,
    'expires_at' => $expiresAt,
    'status' => $status,
  ];
}

function admin_gift_codes_list(): never {
  require_admin('viewer');
  $rows = db()->query('SELECT * FROM gift_codes ORDER BY id DESC LIMIT 200')->fetchAll();
  ok(['giftCodes' => array_map('gift_code_out', $rows)]);
}

function admin_gift_code_create(): never {
  $a = require_admin('admin');
  $p = db();
  $in = gift_code_input($p);
  $publicId = 'GC_' . bin2hex(random_bytes(8));
  $p->prepare('INSERT INTO gift_codes (public_id, code, title, reward_paise, max_uses, expires_at, status) VALUES (?,?,?,?,?,?,?)')
    ->execute([$publicId, $in['code'], $in['title'], $in['reward_paise'], $in['max_uses'], $in['expires_at'], $in['status']]);
  $s = $p->prepare('SELECT * FROM gift_codes WHERE public_id = ? LIMIT 1');
  $s->execute([$publicId]);
  $row = $s->fetch();
  admin_log($a, 'gift_code_create', 'gift_code', $publicId, ['code' => $in['code'], 'reward' => paise_to_inr($in['reward_paise'])]);
  ok(['giftCode' => gift_code_out($row)], 201);
}

function admin_gift_code_update(string $id): never {
  $a = require_admin('admin');
  $p = db();
  $chk = $p->prepare('SELECT * FROM gift_codes WHERE public_id = ? LIMIT 1');
  $chk->execute([$id]);
  $cur = $chk->fetch();
  if (!$cur) fail(404, 'not_found', 'Gift code not found');

  $in = gift_code_input($p, (int)$cur['id']);
  if ($in['max_uses'] !== null && $in['max_uses'] < (int)$cur['uses']) {
    fail(422, 'validation', 'Max uses cannot be lower than redemptions already claimed', ['maxUses' => 'Must be at least ' . (int)$cur['uses']]);
  }
  $p->prepare('UPDATE gift_codes SET code = ?, title = ?, reward_paise = ?, max_uses = ?, expires_at = ?, status = ? WHERE id = ?')
    ->execute([$in['code'], $in['title'], $in['reward_paise'], $in['max_uses'], $in['expires_at'], $in['status'], (int)$cur['id']]);
  $s = $p->prepare('SELECT * FROM gift_codes WHERE id = ? LIMIT 1');
  $s->execute([(int)$cur['id']]);
  $row = $s->fetch();
  admin_log($a, 'gift_code_update', 'gift_code', $id, ['code' => $in['code'], 'status' => $in['status']]);
  ok(['giftCode' => gift_code_out($row)]);
}

function admin_gift_code_delete(string $id): never {
  $a = require_admin('admin');
  $s = db()->prepare('DELETE FROM gift_codes WHERE public_id = ?');
  $s->execute([$id]);
  if ($s->rowCount() === 0) fail(404, 'not_found', 'Gift code not found');
  admin_log($a, 'gift_code_delete', 'gift_code', $id);
  ok(['deleted' => true]);
}

