<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;

require dirname(__DIR__) . '/api/v1/services/ledger.php';

$passed = 0;
function check(bool $ok, string $rule): void {
  global $passed;
  if (!$ok) throw new RuntimeException($rule);
  $passed++;
}

// 1. IST midnight rollover around 18:29:59Z / 18:30:00Z
$beforeMidnightIst = new DateTimeImmutable('2026-12-06 18:29:59', new DateTimeZone('UTC'));
$atMidnightIst = new DateTimeImmutable('2026-12-06 18:30:00', new DateTimeZone('UTC'));
check(plan_referral_ist_date($beforeMidnightIst) === '2026-12-06', '23:59:59 IST stays on 2026-12-06');
check(plan_referral_ist_date($atMidnightIst) === '2026-12-07', '00:00:00 IST advances to 2026-12-07');

// 2. Cycle transitions: 1 -> 2 -> 3 -> reset (1, 2, 3...)
$slot0 = plan_referral_next_slot(0);
$slot1 = plan_referral_next_slot(1);
$slot2 = plan_referral_next_slot(2);
$slot3 = plan_referral_next_slot(3);
$slot5 = plan_referral_next_slot(5);
check($slot0 === ['cycleNumber' => 1, 'positionInCycle' => 1, 'completedCyclesAfter' => 0], '0 eligible -> Cycle 1 Pos 1');
check($slot1 === ['cycleNumber' => 1, 'positionInCycle' => 2, 'completedCyclesAfter' => 0], '1 eligible -> Cycle 1 Pos 2');
check($slot2 === ['cycleNumber' => 1, 'positionInCycle' => 3, 'completedCyclesAfter' => 1], '2 eligible -> Cycle 1 Pos 3 + completes cycle 1');
check($slot3 === ['cycleNumber' => 2, 'positionInCycle' => 1, 'completedCyclesAfter' => 1], '3 eligible -> resets to Cycle 2 Pos 1');
check($slot5 === ['cycleNumber' => 2, 'positionInCycle' => 3, 'completedCyclesAfter' => 2], '5 eligible -> Cycle 2 Pos 3 + completes cycle 2');

// 3. Tier extraction per position
$cfg = ['enabled' => 1, 'reward_1_paise' => 5000, 'reward_2_paise' => 7500, 'reward_3_paise' => 10000];
check(plan_referral_tier_paise($cfg, 1) === 5000, 'Position 1 maps to reward_1_paise');
check(plan_referral_tier_paise($cfg, 2) === 7500, 'Position 2 maps to reward_2_paise');
check(plan_referral_tier_paise($cfg, 3) === 10000, 'Position 3 maps to reward_3_paise');
check(plan_referral_tier_paise($cfg, 4) === 0, 'Out-of-range position returns 0');

// 4. Eligibility conditions (all 8 backend constraints)
check(plan_referral_eligible_for_purchase(10, 20, 1, 'active', 10000, false, true, 5000), 'First active positive investment qualifies');
check(!plan_referral_eligible_for_purchase(0, 20, 1, 'active', 10000, false, true, 5000), 'Missing referrer never qualifies');
check(!plan_referral_eligible_for_purchase(20, 20, 1, 'active', 10000, false, true, 5000), 'Self-referral never qualifies');
check(!plan_referral_eligible_for_purchase(10, 20, 2, 'active', 10000, false, true, 5000), 'Second investment never qualifies');
check(!plan_referral_eligible_for_purchase(10, 20, 1, 'pending', 10000, false, true, 5000), 'Pending investment never qualifies');
check(!plan_referral_eligible_for_purchase(10, 20, 1, 'failed', 10000, false, true, 5000), 'Failed investment never qualifies');
check(!plan_referral_eligible_for_purchase(10, 20, 1, 'cancelled', 10000, false, true, 5000), 'Cancelled investment never qualifies');
check(!plan_referral_eligible_for_purchase(10, 20, 1, 'active', 0, false, true, 5000), 'Zero-amount investment never qualifies');
check(!plan_referral_eligible_for_purchase(10, 20, 1, 'active', 10000, true, true, 5000), 'Already awarded invited user never qualifies');
check(!plan_referral_eligible_for_purchase(10, 20, 1, 'active', 10000, false, false, 5000), 'Disabled plan never qualifies');
check(!plan_referral_eligible_for_purchase(10, 20, 1, 'active', 10000, false, true, 0), 'Zero-paise tier never qualifies');

// 5. Validation rules
$validEnabled = plan_referral_validate_input(['enabled' => true, 'reward1' => 50, 'reward2' => 75, 'reward3' => 100]);
check($validEnabled['errors'] === [] && $validEnabled['reward1Paise'] === 5000, 'Enabled plan with positive rewards passes validation');
$invalidZeroTier = plan_referral_validate_input(['enabled' => true, 'reward1' => 50, 'reward2' => 0, 'reward3' => 100]);
check(isset($invalidZeroTier['errors']['reward2']), 'Enabled plan with 0 reward fails field reward2');
$validDisabled = plan_referral_validate_input(['enabled' => false, 'reward1' => 0, 'reward2' => 75, 'reward3' => 0]);
check($validDisabled['errors'] === [] && $validDisabled['enabled'] === false, 'Disabled plan allows 0 rewards');

echo "ALL $passed PLAN REFERRAL REWARDS ASSERTIONS PASSED\n";
