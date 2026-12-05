<?php
declare(strict_types=1);
/** Plan-wise 1st/2nd/3rd daily IST referral reward helpers, transactional awarder, and dashboard aggregators. */

if (!defined('PLAN_REFERRAL_MAX_INR')) {
  define('PLAN_REFERRAL_MAX_INR', 1000000);

  /** Returns current calendar date (YYYY-MM-DD) in Asia/Kolkata for daily cycle partitioning. */
  function plan_referral_ist_date(?DateTimeImmutable $now = null): string {
    $tz = new DateTimeZone('Asia/Kolkata');
    $dt = $now ?? new DateTimeImmutable('now', $tz);
    return $dt->setTimezone($tz)->format('Y-m-d');
  }

  /** Computes next cycle number, 1..3 position, and post-award completed cycles count from prior eligible count. */
  function plan_referral_next_slot(int $eligibleCount): array {
    $safeCount = max(0, $eligibleCount);
    return [
      'cycleNumber' => intdiv($safeCount, 3) + 1,
      'positionInCycle' => ($safeCount % 3) + 1,
      'completedCyclesAfter' => intdiv($safeCount + 1, 3),
    ];
  }

  /** Returns tier reward amount in paise for cycle position 1, 2, or 3. */
  function plan_referral_tier_paise(array $configRow, int $positionInCycle): int {
    return match ($positionInCycle) {
      1 => max(0, (int)($configRow['reward_1_paise'] ?? 0)),
      2 => max(0, (int)($configRow['reward_2_paise'] ?? 0)),
      3 => max(0, (int)($configRow['reward_3_paise'] ?? 0)),
      default => 0,
    };
  }

  /** Pure rule check enforcing all 8 eligibility invariants before crediting any reward. */
  function plan_referral_eligible_for_purchase(
    int $referrerId,
    int $buyerId,
    int $successfulInvCount,
    string $investmentStatus,
    int $amountPaise,
    bool $alreadyAwarded,
    bool $planEnabled,
    int $tierPaise
  ): bool {
    return $referrerId > 0
      && $referrerId !== $buyerId
      && $successfulInvCount === 1
      && $investmentStatus === 'active'
      && $amountPaise > 0
      && !$alreadyAwarded
      && $planEnabled
      && $tierPaise > 0;
  }

  /** Validates admin referral reward config payload; requires >= 1 INR per tier when enabled. */
  function plan_referral_validate_input(array $in): array {
    $errors = [];
    $enabledRaw = $in['enabled'] ?? false;
    if (!is_bool($enabledRaw)) {
      $errors['enabled'] = 'Must be true or false';
    }
    $enabled = $enabledRaw === true;
    $min = $enabled ? 1 : 0;

    $parsed = [];
    foreach (['reward1', 'reward2', 'reward3'] as $key) {
      $val = $in[$key] ?? null;
      if (!is_int($val) || $val < $min || $val > PLAN_REFERRAL_MAX_INR) {
        $errors[$key] = $enabled
          ? 'Must be an integer between ₹1 and ₹' . number_format(PLAN_REFERRAL_MAX_INR)
          : 'Must be an integer between ₹0 and ₹' . number_format(PLAN_REFERRAL_MAX_INR);
        $parsed[$key] = 0;
      } else {
        $parsed[$key] = $val;
      }
    }

    return [
      'enabled' => $enabled,
      'reward1Paise' => $parsed['reward1'] * 100,
      'reward2Paise' => $parsed['reward2'] * 100,
      'reward3Paise' => $parsed['reward3'] * 100,
      'errors' => $errors,
    ];
  }

  /** Resolves active non-deleted inviter user ID BEFORE locking wallets so lock acquisition order stays ascending. */
  function plan_referral_referrer_for_buyer(PDO $p, int $buyerId): ?int {
    if ($buyerId <= 0) return null;
    $s = $p->prepare(
      'SELECT r.referrer_user_id
       FROM referrals r
       JOIN users u ON u.id = r.referrer_user_id
       WHERE r.referred_user_id = ? AND r.referrer_user_id <> ? AND u.deleted_at IS NULL
       LIMIT 1'
    );
    $s->execute([$buyerId, $buyerId]);
    $refId = $s->fetchColumn();
    if ($refId === false) return null;
    $rid = (int)$refId;
    return $rid > 0 ? $rid : null;
  }

  /**
   * Credits a plan-wise referral reward inside an active purchase transaction.
   * Precondition: caller already acquired ascending lock_wallet() locks for $buyerId (and $referrerId if present).
   */
  function award_plan_referral_reward(
    PDO $p,
    int $buyerId,
    array $plan,
    string $invPublicId,
    int $amountPaise,
    ?int $referrerId,
    ?DateTimeImmutable $now = null
  ): array {
    $none = ['credited' => false, 'amount' => 0];
    if ($referrerId === null || $referrerId <= 0 || $referrerId === $buyerId || $amountPaise <= 0) {
      return $none;
    }
    if (!$p->inTransaction()) {
      throw new LogicException('Plan referral reward requires an active purchase transaction');
    }

    $planId = (int)($plan['id'] ?? 0);
    if ($planId <= 0) return $none;

    // Verify this just-inserted investment belongs to buyer, is active, positive, and is buyer's first successful investment.
    $curSt = $p->prepare('SELECT status, amount_paise FROM investments WHERE public_id = ? AND user_id = ? LIMIT 1 FOR UPDATE');
    $curSt->execute([$invPublicId, $buyerId]);
    $invRow = $curSt->fetch();
    $invStatus = $invRow ? (string)$invRow['status'] : '';
    $invAmount = $invRow ? (int)$invRow['amount_paise'] : 0;

    $cntSt = $p->prepare("SELECT COUNT(*) FROM investments WHERE user_id = ? AND status IN ('active', 'completed') AND amount_paise > 0");
    $cntSt->execute([$buyerId]);
    $successfulCount = (int)$cntSt->fetchColumn();
    if ($successfulCount !== 1 || $invStatus !== 'active' || $invAmount <= 0) {
      return $none;
    }

    // Load plan reward config with lock to keep tier read & award atomic with concurrent admin edits.
    $cfgSt = $p->prepare('SELECT enabled, reward_1_paise, reward_2_paise, reward_3_paise FROM plan_referral_rewards WHERE plan_id = ? LIMIT 1 FOR UPDATE');
    $cfgSt->execute([$planId]);
    $cfg = $cfgSt->fetch();
    if (!$cfg || (int)$cfg['enabled'] !== 1) {
      return $none;
    }

    // Guard 1: invited user can only earn one referral reward ever across all plans/days (non-locking read avoids gap lock; INSERT IGNORE enforces global uniqueness).
    $priorSt = $p->prepare('SELECT 1 FROM plan_referral_awards WHERE referred_user_id = ? LIMIT 1');
    $priorSt->execute([$buyerId]);
    if ($priorSt->fetchColumn() !== false) {
      return $none;
    }

    $rewardDate = plan_referral_ist_date($now);

    // Guard 2: serialize (referrer, plan, istDate) cycle position assignment under row lock.
    $p->prepare(
      'INSERT IGNORE INTO plan_referral_progress (referrer_user_id, plan_id, reward_date, eligible_count, completed_cycles, total_reward_paise)
       VALUES (?, ?, ?, 0, 0, 0)'
    )->execute([$referrerId, $planId, $rewardDate]);

    $progSt = $p->prepare(
      'SELECT eligible_count FROM plan_referral_progress WHERE referrer_user_id = ? AND plan_id = ? AND reward_date = ? LIMIT 1 FOR UPDATE'
    );
    $progSt->execute([$referrerId, $planId, $rewardDate]);
    $eligibleCount = (int)$progSt->fetchColumn();

    $slot = plan_referral_next_slot($eligibleCount);
    $cycleNumber = $slot['cycleNumber'];
    $position = $slot['positionInCycle'];
    $rewardPaise = plan_referral_tier_paise($cfg, $position);

    if (!plan_referral_eligible_for_purchase($referrerId, $buyerId, $successfulCount, $invStatus, $amountPaise, false, true, $rewardPaise)) {
      return $none;
    }

    // Guard 3: immutable audit row enforces uniqueness before touching progress or wallet.
    $ins = $p->prepare(
      'INSERT IGNORE INTO plan_referral_awards
         (referrer_user_id, referred_user_id, plan_id, investment_public_id, reward_date, cycle_number, position_in_cycle, reward_paise)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $ins->execute([$referrerId, $buyerId, $planId, $invPublicId, $rewardDate, $cycleNumber, $position, $rewardPaise]);
    if ($ins->rowCount() !== 1) {
      return $none;
    }

    $nextEligible = $eligibleCount + 1;
    $p->prepare(
      'UPDATE plan_referral_progress
       SET eligible_count = ?, completed_cycles = ?, total_reward_paise = total_reward_paise + ?
       WHERE referrer_user_id = ? AND plan_id = ? AND reward_date = ?'
    )->execute([$nextEligible, $slot['completedCyclesAfter'], $rewardPaise, $referrerId, $planId, $rewardDate]);

    $p->prepare(
      'UPDATE referrals
       SET reward_paise = ?, reward_credited_at = COALESCE(reward_credited_at, UTC_TIMESTAMP())
       WHERE referred_user_id = ? AND referrer_user_id = ? AND reward_paise = 0'
    )->execute([$rewardPaise, $buyerId, $referrerId]);

    $buyerPubSt = $p->prepare('SELECT public_id FROM users WHERE id = ? LIMIT 1');
    $buyerPubSt->execute([$buyerId]);
    $buyerPubId = (string)($buyerPubSt->fetchColumn() ?: ('U' . $buyerId));

    $rw = lock_wallet($p, $referrerId);
    $newDep = (int)$rw['deposit_paise'];
    $newWdr = (int)$rw['withdrawable_paise'] + $rewardPaise;
    $p->prepare('UPDATE wallets SET withdrawable_paise = ?, total_earned_paise = total_earned_paise + ? WHERE user_id = ?')
      ->execute([$newWdr, $rewardPaise, $referrerId]);

    $planName = trim((string)($plan['name'] ?? 'Plan'));
    $note = sprintf('Plan referral reward (%s • %d/3) from %s', $planName, $position, $buyerPubId);
    $txRef = record_wallet_tx($p, $referrerId, 'referral', 'withdrawable', 'credit', $rewardPaise, $newDep + $newWdr, $invPublicId, 'success', $note);

    return [
      'credited' => true,
      'amount' => paise_to_inr($rewardPaise),
      'position' => $position,
      'cycle' => $cycleNumber,
      'txRef' => $txRef,
    ];
  }
}
