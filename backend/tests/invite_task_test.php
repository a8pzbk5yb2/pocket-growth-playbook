<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
$name = getenv('PB_TEST_DB_NAME') ?: 'powerbank_invite_test';
if (!preg_match('/^[a-zA-Z0-9_]+_test$/', $name)) throw new RuntimeException('Use an isolated _test database');
function app_config(): array {
  global $name;
  return ['db' => ['host' => '127.0.0.1', 'port' => (int)(getenv('PB_TEST_DB_PORT') ?: 33307), 'name' => $name, 'user' => 'root', 'pass' => '']];
}
require dirname(__DIR__) . '/api/v1/config/database.php';
require dirname(__DIR__) . '/api/v1/services/ledger.php';
require dirname(__DIR__) . '/api/v1/helpers/validator.php';
require dirname(__DIR__) . '/api/v1/controllers/MoneyController.php';
$passed = 0;
function check(bool $ok, string $rule): void { global $passed; if (!$ok) throw new RuntimeException($rule); $passed++; }
final class Result extends RuntimeException { public function __construct(public array $data) { parent::__construct('response'); } }
function ok(array $data, int $status = 200): never { throw new Result($data); }
function fail(int $status, string $code, string $message, array $fields = []): never { throw new RuntimeException($code); }
function require_user(): array { return ['id' => $GLOBALS['buyer']]; }
function body(): array { return ['planId' => 1]; }
function iso_utc(?string $value): ?string { return $value === null ? null : $value . 'Z'; }
function buy(int $id): array {
  $GLOBALS['buyer'] = $id;
  try { money_investment_create(); } catch (Result $r) { return $r->data; }
}
function balance(): int { return (int)db()->query('SELECT withdrawable_paise FROM wallets WHERE user_id=1')->fetchColumn(); }
$day = invite_task_day('2026-12-01 18:29:59');
check($day['date'] === '2026-12-01' && $day['start'] === '2026-11-30 18:30:00', 'Day boundaries use IST');
check(invite_task_day('2026-12-01 18:30:00')['date'] === '2026-12-02', 'Midnight IST starts a new day');
check(invite_task_amount(1) === 10000, 'First invite pays ₹100');
check(invite_task_amount(2) === 15000, 'Second invite pays ₹150');
check(invite_task_amount(3) === 20000, 'Third invite pays ₹200');
check(invite_task_amount(4) === 10000 && invite_task_amount(6) === 20000, 'Sequence restarts after three valid invites');
check(!invite_task_eligible($day, $day['start'], $day['start'], $day['start'], 0), 'Deposit without investment is invalid');
check(!invite_task_eligible($day, $day['start'], null, $day['start'], 1), 'Investment without confirmed deposit is invalid');
check(!invite_task_eligible($day, '2026-11-30 18:29:59', $day['start'], $day['start'], 1), 'Joining on another day is invalid');
check(!invite_task_eligible($day, $day['start'], $day['start'], $day['end'], 1), 'Investment next day is invalid');
check(!invite_task_eligible($day, $day['start'], $day['end'], $day['start'], 1), 'Deposit after investment is invalid');
check(!invite_task_eligible($day, $day['start'], $day['start'], $day['start'], 2), 'Repeat purchases never count as a new invite');
$p = db();
if ($p->query('SHOW TABLES')->fetchColumn()) throw new RuntimeException('Test database must be empty');
foreach (['001_schema.sql','005_money_mxpay.sql','010_daily_invite_task.sql','011_joining_bonus.sql'] as $file) $p->exec((string)file_get_contents(dirname(__DIR__) . '/database/migrations/' . $file));
$p->exec("INSERT INTO plans (id,name,display_price,display_daily,duration_days) VALUES (1,'Test',100,10,5)");
$today = invite_task_day();
$joined = $today['start'];
$s = $p->prepare('INSERT INTO users (id,public_id,full_name,mobile,password_hash,created_at) VALUES (?,?,?,?,?,?)');
for ($id = 1; $id <= 12; $id++) {
  $s->execute([$id, sprintf('TEST%04d',$id), 'Test Member', sprintf('900000%04d',$id), password_hash('local-test-only', PASSWORD_DEFAULT), $joined]);
  ensure_wallet($p,$id);
  $p->prepare('UPDATE wallets SET deposit_paise=50000 WHERE user_id=?')->execute([$id]);
}
$p->exec("INSERT INTO invitation_codes (id,code) VALUES (1,'TESTONLY')");
for ($id = 2; $id <= 12; $id++) $p->prepare('INSERT INTO referrals (referred_user_id,referrer_user_id,invitation_code_id) VALUES (?,1,1)')->execute([$id]);
for ($id = 2; $id <= 11; $id++) $p->prepare("INSERT INTO deposits (order_id,user_id,amount_paise,status,paid_at) VALUES (?, ?,50000,'success',?)")->execute(['DEP-'.$id,$id,$joined]);
check(balance() === 0, 'Successful deposits alone leave inviter wallet at zero');
foreach ([2=>10000,3=>25000,4=>45000,5=>55000,6=>70000,7=>90000] as $id=>$expected) {
  $result = buy($id);
  check($result['wallet']['depositBalance'] === 400.0 && balance() === $expected, 'Real purchase deduction and correct inviter sequence for member '.$id);
}
$progress = invite_task_progress($p,1);
check($progress['validInvites'] === 6 && $progress['cycleProgress'] === 0 && $progress['completedCycles'] === 2 && $progress['nextReward'] === 100.0 && $progress['earnedToday'] === 900.0, 'Task reads paid cycles and next reward from the database');
buy(2);
check(balance() === 90000 && (int)$p->query('SELECT COUNT(*) FROM daily_invite_rewards')->fetchColumn() === 6, 'Another purchase by the same member cannot pay again');
$p->exec("UPDATE users SET created_at=DATE_SUB(created_at,INTERVAL 1 DAY) WHERE id=8");
buy(8); check(balance() === 90000, 'Earlier join date cannot receive same-day bonus');
buy(12); check(balance() === 90000, 'Funded wallet without an actual deposit cannot qualify');
$p->exec('UPDATE wallets SET deposit_paise=0 WHERE user_id=9');
try { buy(9); throw new LogicException('Expected insufficient balance'); } catch (RuntimeException $e) { check($e->getMessage() === 'insufficient_balance' && balance() === 90000, 'Failed wallet deduction cannot award bonus'); }
$p->exec("UPDATE referrals SET reward_paise=5000,reward_credited_at=UTC_TIMESTAMP() WHERE referred_user_id=10");
buy(10); check(balance() === 90000, 'Existing legacy rewards are preserved and not paid twice');
$p->exec("CREATE TRIGGER fail_invite_tx BEFORE INSERT ON wallet_transactions FOR EACH ROW BEGIN IF NEW.ref_id='INVITE-11' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='test rollback'; END IF; END");
try { buy(11); throw new LogicException('Expected rollback'); } catch (PDOException $e) {
  check(balance() === 90000 && (int)$p->query('SELECT COUNT(*) FROM investments WHERE user_id=11')->fetchColumn() === 0 && (int)$p->query('SELECT deposit_paise FROM wallets WHERE user_id=11')->fetchColumn() === 50000, 'Audit failure rolls back purchase, both wallets and invite progress');
}
$p->exec('DROP TRIGGER fail_invite_tx');
// Simulate yesterday's history while preserving rewards; today's counter must start from zero.
$yesterday = (new DateTimeImmutable($today['date']))->modify('-1 day')->format('Y-m-d');
$p->prepare('UPDATE daily_invite_progress SET reward_date=?')->execute([$yesterday]);
$p->prepare('UPDATE daily_invite_rewards SET reward_date=?')->execute([$yesterday]);
check(invite_task_progress($p,1)['nextReward'] === 100.0 && invite_task_progress($p,1)['validInvites'] === 0, 'Next calendar day starts a fresh ₹100 cycle');
buy(11); check(balance() === 100000 && invite_task_progress($p,1)['cycleProgress'] === 1, 'New day first invite pays ₹100');
try { $p->exec('INSERT INTO daily_invite_rewards (referred_user_id,referrer_user_id,investment_id,reward_date,ordinal,amount_paise) SELECT referred_user_id,referrer_user_id,investment_id,reward_date,ordinal,amount_paise FROM daily_invite_rewards LIMIT 1'); throw new LogicException('Expected unique failure'); }
catch (PDOException $e) { check($e->getCode() === '23000', 'Database constraint prevents duplicate member rewards'); }
echo "ALL $passed INVITE TASK ASSERTIONS PASSED\n";