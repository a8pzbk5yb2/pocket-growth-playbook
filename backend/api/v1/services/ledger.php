<?php
declare(strict_types=1);
/** Atomic wallet, ledger, daily earnings accrual, and referral bonus helpers. */

require_once __DIR__ . '/gift-codes.php';
require_once __DIR__ . '/joining-bonus.php';
const DAILY_REFERRAL_RATES = ['B' => 8, 'C' => 4, 'D' => 2];

/** Round each day's commission to the nearest paise, without floating point. */
function daily_referral_commission(int $dailyPaise, string $level): int {
  if ($dailyPaise < 0 || !isset(DAILY_REFERRAL_RATES[$level])) {
    throw new InvalidArgumentException('Invalid daily earning or referral level');
  }
  $rate = DAILY_REFERRAL_RATES[$level];
  return intdiv($dailyPaise, 100) * $rate + intdiv(($dailyPaise % 100) * $rate + 50, 100);
}

/** Follow actual inviter edges; missing users end the chain and cycles never pay twice. */
function daily_referral_uplines(PDO $p, int $sourceUserId): array {
  $seen = [$sourceUserId => true];
  $uplines = [];
  $currentId = $sourceUserId;
  $s = $p->prepare('SELECT r.referrer_user_id, u.deleted_at FROM referrals r JOIN users u ON u.id = r.referrer_user_id WHERE r.referred_user_id = ?');
  foreach (DAILY_REFERRAL_RATES as $level => $rate) {
    $s->execute([$currentId]);
    $row = $s->fetch();
    if (!$row) break;
    $currentId = (int)$row['referrer_user_id'];
    if (isset($seen[$currentId])) break;
    $seen[$currentId] = true;
    // Deleted accounts are not paid; their parents keep their original level/rate.
    if ($row['deleted_at'] === null) $uplines[$level] = $currentId;
  }
  return $uplines;
}

/** Called only inside the earnings transaction with beneficiary wallets already locked. */
function credit_daily_referral_commissions(PDO $p, array $inv, int $targetDays, array $uplines): void {
  $insert = $p->prepare('INSERT INTO referral_commissions (investment_id, earning_day, source_user_id, beneficiary_user_id, level, rate_percent, daily_earning_paise, amount_paise) VALUES (?,?,?,?,?,?,?,?)');
  foreach ($uplines as $level => $beneficiaryId) {
    $dailyCommission = daily_referral_commission((int)$inv['daily_paise'], $level);
    for ($day = (int)$inv['days_credited'] + 1; $day <= $targetDays; $day++) {
      // A uniqueness failure aborts the entire earning transaction, never a partial credit.
      $insert->execute([(int)$inv['id'], $day, (int)$inv['user_id'], $beneficiaryId, $level, DAILY_REFERRAL_RATES[$level], (int)$inv['daily_paise'], $dailyCommission]);
    }
    $amount = $dailyCommission * ($targetDays - (int)$inv['days_credited']);
    if ($amount <= 0) continue;
    $w = lock_wallet($p, $beneficiaryId);
    $p->prepare('UPDATE wallets SET withdrawable_paise = withdrawable_paise + ?, total_earned_paise = total_earned_paise + ? WHERE user_id = ?')
      ->execute([$amount, $amount, $beneficiaryId]);
    $balance = (int)$w['deposit_paise'] + (int)$w['withdrawable_paise'] + $amount;
    $firstDay = (int)$inv['days_credited'] + 1;
    record_wallet_tx($p, $beneficiaryId, 'referral', 'withdrawable', 'credit', $amount, $balance, $inv['public_id'], 'success', "Level $level daily earnings commission (" . DAILY_REFERRAL_RATES[$level] . "%), member {$inv['user_id']}, days $firstDay-$targetDays");
  }
}

function paise_to_inr(int $paise): float {
  return round($paise / 100, 2);
}

function inr_to_paise(int|float|string $inr): int {
  return (int)round(((float)$inr) * 100);
}

function make_ref(string $prefix): string {
  return $prefix . gmdate('ymdHis') . strtoupper(bin2hex(random_bytes(3)));
}

function ensure_wallet(PDO $p, int $userId): void {
  $p->prepare('INSERT IGNORE INTO wallets (user_id) VALUES (?)')->execute([$userId]);
}

function lock_wallet(PDO $p, int $userId): array {
  ensure_wallet($p, $userId);
  $s = $p->prepare('SELECT * FROM wallets WHERE user_id = ? FOR UPDATE');
  $s->execute([$userId]);
  return $s->fetch();
}

function wallet_out(array $w): array {
  $dep = (int)$w['deposit_paise'];
  $wdr = (int)$w['withdrawable_paise'];
  return [
    'depositBalance' => paise_to_inr($dep),
    'withdrawableBalance' => paise_to_inr($wdr),
    'availableBalance' => paise_to_inr($dep + $wdr),
    'totalDeposited' => paise_to_inr((int)$w['total_deposited_paise']),
    'totalEarned' => paise_to_inr((int)$w['total_earned_paise']),
    'totalWithdrawn' => paise_to_inr((int)$w['total_withdrawn_paise']),
  ];
}

function record_wallet_tx(
  PDO $p,
  int $userId,
  string $type,
  string $bucket,
  string $dir,
  int $amountPaise,
  int $balAfterPaise,
  ?string $refId,
  string $status = 'success',
  string $note = ''
): string {
  $txRef = make_ref('TXN');
  $p->prepare('INSERT INTO wallet_transactions (tx_ref, user_id, type, bucket, direction, amount_paise, balance_after_paise, ref_id, status, note) VALUES (?,?,?,?,?,?,?,?,?,?)')
    ->execute([$txRef, $userId, $type, $bucket, $dir, $amountPaise, $balAfterPaise, $refId, $status, substr($note, 0, 255)]);
  return $txRef;
}

/** Idempotently credits any due daily plan returns for a user. Returns credited paise. */
function accrue_user_earnings(int $userId): int {
  $p = db();
  $chk = $p->prepare("SELECT 1 FROM investments WHERE user_id = ? AND status = 'active' AND TIMESTAMPDIFF(SECOND, started_at, UTC_TIMESTAMP()) >= (days_credited + 1) * 86400 LIMIT 1");
  $chk->execute([$userId]);
  if (!$chk->fetch()) return 0;

  return tx(function (PDO $txp) use ($userId) {
    $is = $txp->prepare("SELECT * FROM investments WHERE user_id = ? AND status = 'active' ORDER BY id ASC FOR UPDATE");
    $is->execute([$userId]);
    $invs = $is->fetchAll();
    if (!$invs) return 0;

    $nowTs = (int)$txp->query('SELECT UNIX_TIMESTAMP(UTC_TIMESTAMP())')->fetchColumn();
    $uplines = daily_referral_uplines($txp, $userId);
    // Deterministic ordering prevents concurrent downlines locking shared wallets in reverse order.
    $walletIds = array_values(array_unique(array_merge([$userId], array_values($uplines))));
    sort($walletIds, SORT_NUMERIC);
    foreach ($walletIds as $walletId) lock_wallet($txp, $walletId);
    $w = lock_wallet($txp, $userId);
    $dep = (int)$w['deposit_paise'];
    $wdr = (int)$w['withdrawable_paise'];
    $credited = 0;

    foreach ($invs as $inv) {
      $startTs = strtotime($inv['started_at'] . ' UTC');
      $elapsedDays = (int)floor(max(0, $nowTs - $startTs) / 86400);
      $targetDays = min((int)$inv['duration_days'], $elapsedDays);
      $dueDays = $targetDays - (int)$inv['days_credited'];
      if ($dueDays <= 0) continue;

      $amt = $dueDays * (int)$inv['daily_paise'];
      $wdr += $amt;
      $credited += $amt;
      $nextStatus = $targetDays >= (int)$inv['duration_days'] ? 'completed' : 'active';
      $txp->prepare('UPDATE investments SET days_credited = ?, last_credited_at = UTC_TIMESTAMP(), status = ? WHERE id = ?')
        ->execute([$targetDays, $nextStatus, (int)$inv['id']]);
      if ($amt > 0) {
        record_wallet_tx($txp, $userId, 'earning', 'withdrawable', 'credit', $amt, $dep + $wdr, $inv['public_id'], 'success', "Daily plan return ($dueDays day(s))");
        credit_daily_referral_commissions($txp, $inv, $targetDays, $uplines);
      }
    }

    if ($credited > 0) {
      $txp->prepare('UPDATE wallets SET withdrawable_paise = withdrawable_paise + ?, total_earned_paise = total_earned_paise + ? WHERE user_id = ?')
        ->execute([$credited, $credited, $userId]);
    }
    return $credited;
  });
}

const DAILY_INCOME_TX_TYPES = ['earning', 'referral', 'task', 'joining_bonus', 'gift_code', 'admin_adjust'];

/** Returns UTC bounds [start, end] for the Asia/Kolkata calendar day containing $nowTs. */
function ist_day_utc_bounds(int $nowTs): array {
  $local = (new DateTimeImmutable('@' . $nowTs))->setTimezone(new DateTimeZone('Asia/Kolkata'));
  $start = $local->setTime(0, 0);
  $end = $start->modify('+1 day');
  $utc = new DateTimeZone('UTC');
  return [
    'start' => $start->setTimezone($utc)->format('Y-m-d H:i:s'),
    'end' => $end->setTimezone($utc)->format('Y-m-d H:i:s'),
  ];
}

/** Pure sum of credited income rows (in paise) falling inside the IST day bounds. */
function sum_daily_income_paise(array $rows, array $bounds): int {
  $sum = 0;
  foreach ($rows as $r) {
    if (($r['direction'] ?? '') !== 'credit' || ($r['status'] ?? '') !== 'success') continue;
    if (!in_array((string)($r['type'] ?? ''), DAILY_INCOME_TX_TYPES, true)) continue;
    $at = (string)($r['created_at'] ?? '');
    if ($at === '' || $at < $bounds['start'] || $at >= $bounds['end']) continue;
    $sum += max(0, (int)($r['amount_paise'] ?? 0));
  }
  return $sum;
}

/** Returns user's credited income in paise for the current Asia/Kolkata calendar day. */
function user_today_income_paise(PDO $p, int $userId, int $nowTs): int {
  $bounds = ist_day_utc_bounds($nowTs);
  $placeholders = implode(',', array_fill(0, count(DAILY_INCOME_TX_TYPES), '?'));
  $s = $p->prepare("SELECT COALESCE(SUM(amount_paise), 0) FROM wallet_transactions WHERE user_id = ? AND direction = 'credit' AND status = 'success' AND type IN ($placeholders) AND created_at >= ? AND created_at < ?");
  $s->execute(array_merge([$userId], DAILY_INCOME_TX_TYPES, [$bounds['start'], $bounds['end']]));
  return (int)$s->fetchColumn();
}

