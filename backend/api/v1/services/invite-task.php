<?php
declare(strict_types=1);

/** Calendar-day boundaries are IST, stored/queryable as UTC. */
function invite_task_day(?string $utc = null): array {
  $now = new DateTimeImmutable($utc ?? 'now', new DateTimeZone('UTC'));
  $day = $now->setTimezone(new DateTimeZone('Asia/Kolkata'))->setTime(0, 0);
  return ['date' => $day->format('Y-m-d'),
    'start' => $day->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
    'end' => $day->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')];
}

function invite_task_amount(int $ordinal): int {
  if ($ordinal < 1) throw new InvalidArgumentException('Invalid invite position');
  return [10000, 15000, 20000][($ordinal - 1) % 3];
}

function invite_task_eligible(array $day, string $joined, ?string $paid, string $started, int $investmentCount): bool {
  return $investmentCount === 1 && $paid !== null
    && $joined >= $day['start'] && $joined < $day['end']
    && $paid >= $joined && $paid < $day['end'] && $paid <= $started
    && $started >= $joined && $started < $day['end'];
}

/** Must run inside the successful purchase transaction, after wallet deduction. */
function award_valid_invite_task(PDO $p, int $userId, string $investmentRef): void {
  if (!$p->inTransaction()) throw new LogicException('Invite reward needs a purchase transaction');
  $s = $p->prepare('SELECT r.id, r.referrer_user_id, r.reward_credited_at, u.created_at AS joined,
    i.id AS investment_id, i.started_at,
    (SELECT COUNT(*) FROM investments WHERE user_id = u.id) AS investment_count,
    (SELECT MAX(paid_at) FROM deposits WHERE user_id = u.id AND status = \'success\' AND amount_paise > 0 AND paid_at <= i.started_at) AS paid
    FROM referrals r JOIN users u ON u.id = r.referred_user_id
    JOIN investments i ON i.user_id = u.id AND i.public_id = ? AND i.status = \'active\' AND i.amount_paise > 0
    WHERE r.referred_user_id = ? AND u.deleted_at IS NULL FOR UPDATE');
  $s->execute([$investmentRef, $userId]);
  $ref = $s->fetch();
  if (!$ref || !$ref['referrer_user_id'] || $ref['reward_credited_at'] !== null) return;
  $day = invite_task_day($ref['started_at']);
  if (!invite_task_eligible($day, $ref['joined'], $ref['paid'], $ref['started_at'], (int)$ref['investment_count'])) return;
  $owner = (int)$ref['referrer_user_id'];
  if ($owner === $userId) return;
  $s = $p->prepare("SELECT id FROM users WHERE id = ? AND status = 'active' AND deleted_at IS NULL");
  $s->execute([$owner]);
  if (!$s->fetch()) return;
  $w = lock_wallet($p, $owner);
  $p->prepare('INSERT IGNORE INTO daily_invite_progress (referrer_user_id, reward_date) VALUES (?,?)')->execute([$owner, $day['date']]);
  $s = $p->prepare('SELECT valid_count FROM daily_invite_progress WHERE referrer_user_id = ? AND reward_date = ? FOR UPDATE');
  $s->execute([$owner, $day['date']]);
  $ordinal = (int)$s->fetchColumn() + 1;
  $amount = invite_task_amount($ordinal);
  $p->prepare('INSERT INTO daily_invite_rewards (referred_user_id, referrer_user_id, investment_id, reward_date, ordinal, amount_paise) VALUES (?,?,?,?,?,?)')
    ->execute([$userId, $owner, (int)$ref['investment_id'], $day['date'], $ordinal, $amount]);
  $p->prepare('UPDATE daily_invite_progress SET valid_count = ? WHERE referrer_user_id = ? AND reward_date = ?')->execute([$ordinal, $owner, $day['date']]);
  $p->prepare('UPDATE wallets SET withdrawable_paise = withdrawable_paise + ?, total_earned_paise = total_earned_paise + ? WHERE user_id = ?')->execute([$amount, $amount, $owner]);
  $p->prepare('UPDATE referrals SET reward_paise = ?, reward_credited_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$amount, (int)$ref['id']]);
  record_wallet_tx($p, $owner, 'referral', 'withdrawable', 'credit', $amount,
    (int)$w['deposit_paise'] + (int)$w['withdrawable_paise'] + $amount,
    'INVITE-' . $userId, 'success', 'Daily valid invite task: ' . $day['date'] . ', invite ' . $ordinal . ', cycle position ' . (($ordinal - 1) % 3 + 1));
}

function invite_task_progress(PDO $p, int $userId): array {
  $day = invite_task_day();
  $s = $p->prepare('SELECT valid_count FROM daily_invite_progress WHERE referrer_user_id = ? AND reward_date = ?');
  $s->execute([$userId, $day['date']]);
  $count = (int)$s->fetchColumn();
  $s = $p->prepare('SELECT COALESCE(SUM(amount_paise),0) FROM daily_invite_rewards WHERE referrer_user_id = ? AND reward_date = ?');
  $s->execute([$userId, $day['date']]);
  return ['date' => $day['date'], 'timezone' => 'Asia/Kolkata', 'validInvites' => $count,
    'cycleProgress' => $count % 3, 'completedCycles' => intdiv($count, 3),
    'nextReward' => paise_to_inr(invite_task_amount($count + 1)),
    'earnedToday' => paise_to_inr((int)$s->fetchColumn())];
}