<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;

$name = getenv('PB_TEST_DB_NAME') ?: 'powerbank_deposit_cooldown_test';
if (!preg_match('/^[a-zA-Z0-9_]+_test$/', $name)) {
  throw new RuntimeException('Use an isolated _test database');
}

function app_config(): array {
  global $name;
  return ['db' => ['host' => '127.0.0.1', 'port' => (int)(getenv('PB_TEST_DB_PORT') ?: 33307), 'name' => $name, 'user' => 'root', 'pass' => '']];
}

require dirname(__DIR__) . '/api/v1/helpers/response.php';
require dirname(__DIR__) . '/api/v1/config/database.php';
require dirname(__DIR__) . '/api/v1/services/deposits.php';

$passed = 0;
function check(bool $ok, string $rule): void {
  global $passed;
  if (!$ok) throw new RuntimeException($rule);
  $passed++;
}

$now = strtotime('2026-12-11 18:00:00 UTC');

// Pure cooldown evaluation checks (always run without requiring MySQL)
check(deposit_pending_cooldown(null, $now) === null, 'Null deposit allows new order');
check(deposit_pending_cooldown([
  'order_id' => 'DEP_DONE',
  'status' => 'success',
  'amount_paise' => 50000,
  'created_at' => '2026-12-11 17:59:00',
], $now) === null, 'Confirmed deposit does not trigger cooldown');
check(deposit_pending_cooldown([
  'order_id' => 'DEP_FAIL',
  'status' => 'failed',
  'amount_paise' => 50000,
  'created_at' => '2026-12-11 17:59:00',
], $now) === null, 'Failed deposit does not trigger cooldown');

$fresh = deposit_pending_cooldown([
  'order_id' => 'DEP_FRESH',
  'status' => 'pending',
  'amount_paise' => 150000,
  'created_at' => '2026-12-11 18:00:00',
], $now);
check(
  is_array($fresh)
  && ($fresh['blocked'] ?? false) === true
  && $fresh['orderId'] === 'DEP_FRESH'
  && $fresh['amount'] === 1500.0
  && $fresh['remainingSeconds'] === 3600,
  'Brand new pending deposit blocks for 3600 seconds'
);

$halfway = deposit_pending_cooldown([
  'order_id' => 'DEP_WAIT',
  'status' => 'pending',
  'amount_paise' => 50000,
  'created_at' => '2026-12-11 17:30:00',
], $now);
check(
  is_array($halfway) && $halfway['remainingSeconds'] === 1800,
  'Pending deposit at 30 minutes reports 1800 remaining seconds'
);
$msg = deposit_pending_cooldown_message($halfway);
check(
  str_contains($msg, 'DEP_WAIT')
  && stripos($msg, 'customer support') !== false
  && stripos($msg, '1 hour') === false
  && stripos($msg, 'minute') === false,
  'Cooldown message directs user to Customer Support without showing 1 hour wait text'
);

$edge = deposit_pending_cooldown([
  'order_id' => 'DEP_EDGE',
  'status' => 'pending',
  'amount_paise' => 50000,
  'created_at' => '2026-12-11 17:00:01',
], $now);
check(is_array($edge) && $edge['remainingSeconds'] === 1, 'Pending deposit at 59m59s stays blocked');

$expired = deposit_pending_cooldown([
  'order_id' => 'DEP_OLD',
  'status' => 'pending',
  'amount_paise' => 50000,
  'created_at' => '2026-12-11 17:00:00',
], $now);
check($expired === null, 'Pending deposit unlocks at exact 1-hour mark');

// Pure deposit fail transition guards & admin note decoding
try {
  deposit_fail_guard(null);
  throw new LogicException('Expected 404 for missing deposit');
} catch (ApiError $e) {
  check($e->status === 404 && $e->errCode === 'not_found', 'Missing deposit fail guard throws 404');
}
foreach (['success', 'failed'] as $terminalStatus) {
  try {
    deposit_fail_guard(['order_id' => 'DEP_TERM', 'status' => $terminalStatus]);
    throw new LogicException("Expected 409 for $terminalStatus deposit");
  } catch (ApiError $e) {
    check($e->status === 409 && $e->errCode === 'invalid_state', "Rejects marking $terminalStatus deposit as failed");
  }
}
deposit_fail_guard(['order_id' => 'DEP_OK', 'status' => 'pending']);
$passed++;
check(deposit_decode_admin_note(null) === null, 'Null raw_callback yields null note');
check(deposit_decode_admin_note('{"status":true}') === null, 'Non-admin callback yields null note');
check(
  deposit_decode_admin_note('{"adminAction":"failed","reason":"  Unpaid UPI timeout  "}') === 'Unpaid UPI timeout',
  'Extracts trimmed admin failure reason from raw_callback'
);

if (in_array('--with-db', $argv, true)) {
  $p = db();
  if ($p->query('SHOW TABLES')->fetchColumn()) throw new RuntimeException('Test database must be empty');
  foreach (['001_schema.sql', '005_money_mxpay.sql'] as $file) {
    $p->exec((string)file_get_contents(dirname(__DIR__) . '/database/migrations/' . $file));
  }
  $p->prepare('INSERT INTO users (id, public_id, full_name, mobile, password_hash) VALUES (?, ?, ?, ?, ?)')
    ->execute([1, 'TEST0001', 'User One', '9000000001', password_hash('local-test-only', PASSWORD_DEFAULT)]);
  $p->prepare('INSERT INTO users (id, public_id, full_name, mobile, password_hash) VALUES (?, ?, ?, ?, ?)')
    ->execute([2, 'TEST0002', 'User Two', '9000000002', password_hash('local-test-only', PASSWORD_DEFAULT)]);

  tx(fn(PDO $txp) => deposit_create_pending_record($txp, 1, 'DEP_DB_1', 50000));
  try {
    tx(fn(PDO $txp) => deposit_create_pending_record($txp, 1, 'DEP_DB_2', 50000));
    throw new LogicException('Expected pending_deposit_exists');
  } catch (ApiError $e) {
    check(
      $e->status === 409
      && $e->errCode === 'pending_deposit_exists'
      && ($e->fields['orderId'] ?? '') === 'DEP_DB_1'
      && stripos($e->getMessage(), 'customer support') !== false
      && stripos($e->getMessage(), '1 hour') === false,
      'DB blocks second pending deposit within 1 hour with 409 and Customer Support message'
    );
  }

  // User 2 is unaffected by User 1 pending deposit
  tx(fn(PDO $txp) => deposit_create_pending_record($txp, 2, 'DEP_DB_U2', 50000));

  // Backdating User 1 pending deposit past 1 hour allows a new deposit
  $p->prepare("UPDATE deposits SET created_at = UTC_TIMESTAMP() - INTERVAL 3601 SECOND WHERE order_id = ?")
    ->execute(['DEP_DB_1']);
  tx(fn(PDO $txp) => deposit_create_pending_record($txp, 1, 'DEP_DB_3', 75000));
  check((int)$p->query("SELECT COUNT(*) FROM deposits WHERE user_id = 1")->fetchColumn() === 2, 'Allows new deposit after 1 hour passes');

  // Admin marking active pending deposit failed updates status and clears user's 1-hour lock
  $failedRow = tx(fn(PDO $txp) => deposit_mark_failed($txp, 'DEP_DB_U2', 'Payment not received', null));
  check(
    $failedRow['status'] === 'failed' && deposit_decode_admin_note($failedRow['raw_callback'] ?? null) === 'Payment not received',
    'Admin marks pending deposit failed and stores reason'
  );
  check(
    (int)$p->query("SELECT COUNT(*) FROM notifications WHERE user_id = 2 AND title = 'Deposit DEP_DB_U2'")->fetchColumn() === 1,
    'User notification recorded when admin marks deposit failed'
  );
  tx(fn(PDO $txp) => deposit_create_pending_record($txp, 2, 'DEP_DB_U2_RETRY', 50000));
  check(deposit_latest_pending($p, 2)['order_id'] === 'DEP_DB_U2_RETRY', 'User 2 can immediately create a new deposit after admin fails pending order');
}

echo "ALL $passed DEPOSIT COOLDOWN ASSERTIONS PASSED\n";

