<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit('CLI only');
$name=getenv('PB_TEST_DB_NAME')?:'powerbank_recovery_test';
if (!preg_match('/^[a-zA-Z0-9_]+_test$/',$name)) throw new RuntimeException('Disposable _test database required');
function app_config(): array { global $name; return ['db'=>['host'=>getenv('PB_TEST_DB_HOST')?:'127.0.0.1','port'=>(int)(getenv('PB_TEST_DB_PORT')?:33307),'name'=>$name,'user'=>getenv('PB_TEST_DB_USER')?:'root','pass'=>getenv('PB_TEST_DB_PASSWORD')?:'']]; }
require dirname(__DIR__).'/api/v1/config/database.php';
require dirname(__DIR__).'/api/v1/helpers/response.php';
require dirname(__DIR__).'/api/v1/services/ledger.php';
require dirname(__DIR__).'/api/v1/services/historical-recovery.php';
require dirname(__DIR__).'/api/v1/controllers/AdminRecoveryController.php';
if (($argv[1]??'')==='--credit') { tx(fn(PDO $p)=>recovery_credit($p,(int)$argv[2],1)); exit; }
$passed=0;
function check(bool $v,string $label): void { global $passed; if (!$v) throw new RuntimeException('FAIL: '.$label); $passed++; }
function rejects(callable $fn,string $code,string $label): void { try { $fn(); } catch (ApiError $e) { check($e->errCode===$code,$label); return; } throw new RuntimeException('FAIL: '.$label); }
$p=db();
if ($p->query('SHOW TABLES')->fetchAll()) throw new RuntimeException('An empty disposable database is required');
foreach (['001_schema.sql','005_money_mxpay.sql','007_referral_commissions.sql','008_historical_recovery.sql'] as $f) $p->exec(file_get_contents(dirname(__DIR__).'/database/migrations/'.$f));
$p->exec("INSERT INTO admin_users (id,username,full_name,password_hash,role) VALUES (1,'test','Test Admin','unused','super_admin')");
$p->exec("INSERT INTO plans (id,name,display_price,display_daily,duration_days) VALUES (1,'Test',100,100,5)");
for ($id=1;$id<=6;$id++) {
 $p->prepare('INSERT INTO users (id,public_id,full_name,mobile,password_hash) VALUES (?,?,?,?,?)')->execute([$id,sprintf('TEST%04d',$id),'User '.$id,sprintf('900000%04d',$id),'unused']); ensure_wallet($p,$id);
}
$p->exec("INSERT INTO invitation_codes (id,code) VALUES (1,'TEST')");
for ($id=1;$id<=3;$id++) $p->prepare("INSERT INTO referrals (referred_user_id,referrer_user_id,invitation_code_id,created_at) VALUES (?,?,1,'2026-11-01')")->execute([$id,$id+1]);
$p->exec("INSERT INTO investments (id,public_id,user_id,plan_id,amount_paise,daily_paise,duration_days,days_credited,started_at,last_credited_at) VALUES (1,'INV-OLD',1,1,10000,10000,5,3,'2026-11-20 12:00:00','2026-11-23 12:00:00'),(2,'INV-UNVERIFIED',1,1,10000,10000,5,1,'2026-11-20 12:00:00','2026-11-21 12:00:00')");
record_wallet_tx($p,1,'earning','withdrawable','credit',30000,30000,'INV-OLD');
$p->exec('UPDATE wallets SET withdrawable_paise=30000,total_earned_paise=30000 WHERE user_id=1');
$p->exec("INSERT INTO referral_commissions (investment_id,earning_day,source_user_id,beneficiary_user_id,level,rate_percent,daily_earning_paise,amount_paise) VALUES (1,1,1,2,'B',8,10000,800)");
record_wallet_tx($p,2,'referral','withdrawable','credit',800,800,'INV-OLD');
$p->exec('UPDATE wallets SET withdrawable_paise=800,total_earned_paise=800 WHERE user_id=2');
$input=['name'=>'Approved historical test','from'=>'2026-11-21','to'=>'2026-11-23','featureStartedAt'=>'2026-11-24T00:00','evidence'=>'Verified archived referral edges and historical daily earning policy.','hierarchyVerified'=>true];
rejects(fn()=>recovery_policy_input(array_replace($input,['hierarchyVerified'=>false])),'policy','Hierarchy evidence must be explicitly verified');
rejects(fn()=>recovery_policy_input(array_replace($input,['to'=>'2026-11-24'])),'policy','No date overlaps feature introduction');
rejects(fn()=>recovery_policy_input(array_replace($input,['from'=>'2026-02-30'])),'policy','Invalid calendar dates rejected');
$pi=recovery_policy_input($input);
$p->prepare('INSERT INTO historical_commission_policies (name,from_date,to_date,feature_started_at,rates,evidence,created_by) VALUES (?,?,?,?,?,?,1)')->execute(array_values($pi));
$policy=recovery_policy_get($p,1);
rejects(fn()=>tx(fn(PDO $p)=>recovery_preview($p,$policy,1)),'policy_unapproved','Draft historical policies cannot backfill');
$p->exec("UPDATE historical_commission_policies SET status='approved',approved_by=1,approved_at=UTC_TIMESTAMP() WHERE id=1"); $policy=recovery_policy_get($p,1);
$lines=recovery_snapshot($p,$policy);
check(count($lines)===12,'Only historical credited earning days and three levels considered');
check(count(array_filter($lines,fn($r)=>$r['status']==='blocked'))===3,'Unreconciled original earning records blocked');
check(array_sum(array_column($lines,'missing_paise'))===3400,'Existing 800 paise skipped from 4200 paise entitlement');
check(array_column(array_slice($lines,0,3),'expected_paise')===[800,400,200],'B 8%, C 4%, D 2% daily earnings rules');
check(daily_referral_commission(7,'B')===1,'Per-day half-up paise rounding');
$original=[]; foreach (['investments','wallet_transactions','wallets'] as $t) $original[$t]=$p->query("SELECT * FROM $t ORDER BY ".($t==='wallets'?'user_id':'id'))->fetchAll();
$batch=tx(fn(PDO $p)=>recovery_preview($p,$policy,1));
$overlap=tx(fn(PDO $p)=>recovery_preview($p,$policy,1));
check((int)$p->query('SELECT COUNT(*) FROM promotional_reward_ledger')->fetchColumn()===0,'Preview never pays');
$p->exec("CREATE TRIGGER test_reward_failure BEFORE INSERT ON promotional_reward_ledger FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Rollback test'");
$failed=false; try { tx(fn(PDO $p)=>recovery_credit($p,$batch,1)); } catch (PDOException $e) { $failed=true; }
check($failed && (int)$p->query('SELECT COUNT(*) FROM referral_commissions')->fetchColumn()===1 && (int)$p->query('SELECT COUNT(*) FROM promotional_reward_ledger')->fetchColumn()===0,'Failure rolls back all commission and reward inserts');
$p->exec('DROP TRIGGER test_reward_failure');
// Two concurrent approvals of the same saved preview must be idempotent.
$processes=[];
for ($i=0;$i<2;$i++) { $pipes=[]; $proc=proc_open([PHP_BINARY,__FILE__,'--credit',(string)$batch],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes); fclose($pipes[0]); $processes[]=[$proc,$pipes]; }
foreach ($processes as [$proc,$pipes]) { $out=stream_get_contents($pipes[1]); $err=stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); check(proc_close($proc)===0,'Concurrent approval succeeds without duplicate credit: '.$err); }
check((int)$p->query('SELECT SUM(amount_paise) FROM promotional_reward_ledger')->fetchColumn()===3400,'Only missing amount credited to promotional ledger');
check($p->query('SELECT user_id,SUM(amount_paise) AS amount FROM promotional_reward_ledger GROUP BY user_id ORDER BY user_id')->fetchAll(PDO::FETCH_KEY_PAIR)===[2=>'1600',3=>'1200',4=>'600'],'Correct historical beneficiaries receive level rewards');
check((int)$p->query('SELECT COUNT(*) FROM promotional_reward_ledger')->fetchColumn()===8,'Unique item reward rows written');
$r=tx(fn(PDO $p)=>recovery_credit($p,$batch,1)); check($r['alreadyProcessed'] && $r['credited']===0,'Repeated approval pays nothing');
rejects(fn()=>tx(fn(PDO $p)=>recovery_credit($p,$overlap,1)),'stale_preview','Overlapping previews cannot repay commissions');
foreach ($original as $t=>$rows) check($rows===$p->query("SELECT * FROM $t ORDER BY ".($t==='wallets'?'user_id':'id'))->fetchAll(),"Original $t never modified");
check((int)$p->query("SELECT COUNT(*) FROM admin_activity_logs WHERE action='historical_credit'")->fetchColumn()===1,'Successful payout audit is atomic and unique');
$dashboard=recovery_dashboard_data($p,$batch);
check($dashboard['stats']['missing']===0.0 && $dashboard['stats']['recovered']===34.0 && $dashboard['stats']['alreadyCredited']===8.0,'Dashboard reads credits back from promotional ledger');
check($dashboard['items'][1]['transaction_ref']==='HCR-1-1-C','Deterministic transaction reference visible');
$newBatch=tx(fn(PDO $p)=>recovery_preview($p,$policy,1)); $new=recovery_dashboard_data($p,$newBatch);
check($new['stats']['missing']===0.0 && $new['stats']['alreadyCredited']===42.0,'New previews recognize previously recovered commissions');
check(recovery_csv_cell('=HYPERLINK("evil")')==='\'=HYPERLINK("evil")','CSV neutralizes spreadsheet formulas');
check(recovery_uplines($p,1,'2026-10-01 00:00:00')===[],'Edges created after historical earnings excluded');
$p->exec('UPDATE users SET deleted_at=UTC_TIMESTAMP() WHERE id=3');
check(recovery_uplines($p,1,'2026-11-21 12:00:00')===['B'=>2,'D'=>4],'Deleted upline skipped without shifting levels');
$p->exec('UPDATE users SET deleted_at=NULL WHERE id=3');
$p->exec("INSERT INTO referrals (referred_user_id,referrer_user_id,invitation_code_id,created_at) VALUES (5,6,1,'2026-11-01'),(6,5,1,'2026-11-01')");
check(recovery_uplines($p,5,'2026-11-21 12:00:00')===['B'=>6],'Cycle cannot pay source user');
$duplicate=false; try { $p->exec("INSERT INTO promotional_reward_ledger (transaction_ref,user_id,amount_paise,commission_id,recovery_item_id,approved_by) SELECT transaction_ref,user_id,amount_paise,commission_id,recovery_item_id,approved_by FROM promotional_reward_ledger LIMIT 1"); } catch (PDOException $e) { $duplicate=true; }
check($duplicate,'Database constraints reject duplicate promotional rewards');
// Exercise the existing server-side role gate using a test-only verified claim.
function jwt_verify(string $token): ?array { return ['typ'=>'admin','sub'=>1]; }
require dirname(__DIR__).'/api/v1/middleware/admin.php';
$p->exec("UPDATE admin_users SET role='viewer' WHERE id=1");
check(require_admin('viewer')['role']==='viewer','Viewers can inspect historical recovery');
rejects(fn()=>require_admin('admin'),'forbidden','Viewers cannot create policies or previews');
rejects(fn()=>require_admin('super_admin'),'forbidden','Viewers cannot approve historical credits');
$p->exec("UPDATE admin_users SET role='admin' WHERE id=1");
check(require_admin('admin')['role']==='admin','Admins can draft policies and previews');
rejects(fn()=>require_admin('super_admin'),'forbidden','Ordinary admins cannot approve policy or credit');
$p->exec("UPDATE admin_users SET role='super_admin' WHERE id=1");
check(require_admin('super_admin')['role']==='super_admin','Super admin approval is verified from database');
echo "ALL $passed HISTORICAL RECOVERY ASSERTIONS PASSED\n";
