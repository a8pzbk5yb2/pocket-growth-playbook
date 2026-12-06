<?php
declare(strict_types=1);
/** Plan-wise 1st/2nd/3rd daily IST referral reward helpers, transactional awarder, and dashboard aggregators. */

const PLAN_REFERRAL_MAX_INR = 1000000;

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
