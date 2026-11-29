<?php
declare(strict_types=1);

function recovery_policy_input(array $b): array {
  foreach (['from','to'] as $key) {
    $value = $b[$key] ?? '';
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) || gmdate('Y-m-d', strtotime($value . ' UTC')) !== $value) fail(422,'policy','Valid historical dates are required');
  }
  $feature = $b['featureStartedAt'] ?? '';
  $dt = is_string($feature) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $feature, new DateTimeZone('UTC')) : false;
  if (!$dt || $dt->format('Y-m-d\TH:i') !== $feature || $b['from'] > $b['to'] || $dt->getTimestamp() > time() || strtotime($b['to'].' 23:59:59 UTC') >= $dt->getTimestamp()) fail(422,'policy','Historical dates must end before the commission feature start time (UTC)');
  $name = $b['name'] ?? ''; $evidence = $b['evidence'] ?? '';
  if (!is_string($name) || strlen(trim($name)) < 3 || strlen($name) > 120 || !is_string($evidence) || strlen(trim($evidence)) < 20 || strlen($evidence) > 10000 || ($b['hierarchyVerified'] ?? false) !== true) fail(422,'policy','Provide policy name, evidence and explicit historical hierarchy verification');
  return ['name'=>trim($name),'from_date'=>$b['from'],'to_date'=>$b['to'],'feature_started_at'=>$dt->format('Y-m-d H:i:s'),'rates'=>json_encode(DAILY_REFERRAL_RATES),'evidence'=>trim($evidence)];
}

/** Historical edges are accepted only through explicit policy attestation, never silently assumed. */
function recovery_uplines(PDO $p, int $source, string $earnedAt): array {
  $seen=[$source=>true]; $current=$source; $out=[];
  $s=$p->prepare('SELECT r.referrer_user_id,r.created_at,u.deleted_at FROM referrals r JOIN users u ON u.id=r.referrer_user_id WHERE r.referred_user_id=?');
  foreach (DAILY_REFERRAL_RATES as $level=>$rate) {
    $s->execute([$current]); $r=$s->fetch();
    if (!$r || $r['created_at'] > $earnedAt) break;
    $current=(int)$r['referrer_user_id']; if (isset($seen[$current])) break; $seen[$current]=true;
    if ($r['deleted_at'] === null) $out[$level]=$current;
  }
  return $out;
}

function recovery_snapshot(PDO $p, array $policy, bool $lock=false): array {
  if ($policy['status'] !== 'approved' || !$policy['approved_by'] || !$policy['approved_at']) fail(409,'policy_unapproved','Approve the historical policy before previewing or crediting');
  if (json_decode($policy['rates'],true) !== DAILY_REFERRAL_RATES) fail(409,'policy_rates','Unsupported historical rules');
  $s=$p->prepare('SELECT i.* FROM investments i JOIN users u ON u.id=i.user_id WHERE i.days_credited>0 AND u.deleted_at IS NULL AND i.started_at < ? AND DATE_ADD(i.started_at, INTERVAL i.days_credited DAY) >= ? ORDER BY i.id'.($lock?' FOR UPDATE':''));
  $s->execute([$policy['to_date'].' 23:59:59',$policy['from_date'].' 00:00:00']);
  $lines=[];
  $earn=$p->prepare("SELECT COALESCE(SUM(amount_paise),0) FROM wallet_transactions WHERE user_id=? AND ref_id=? AND type='earning' AND direction='credit' AND status='success'");
  $existing=$p->prepare('SELECT * FROM referral_commissions WHERE investment_id=? AND earning_day=? AND level=?'.($lock?' FOR UPDATE':''));
  foreach ($s->fetchAll() as $inv) {
    $earn->execute([$inv['user_id'],$inv['public_id']]);
    $verified=(int)$earn->fetchColumn() === (int)$inv['daily_paise']*(int)$inv['days_credited'] && (int)$inv['days_credited'] <= (int)$inv['duration_days'];
    for ($day=1;$day <= (int)$inv['days_credited'];$day++) {
      $at=gmdate('Y-m-d H:i:s',strtotime($inv['started_at'].' UTC')+$day*86400);
      if (substr($at,0,10)<$policy['from_date'] || substr($at,0,10)>$policy['to_date'] || $at >= $policy['feature_started_at']) continue;
      foreach (recovery_uplines($p,(int)$inv['user_id'],$at) as $level=>$uid) {
        $expected=daily_referral_commission((int)$inv['daily_paise'],$level);
        $existing->execute([$inv['id'],$day,$level]); $old=$existing->fetch();
        $credited=$old?(int)$old['amount_paise']:0;
        $reason=!$verified?'Historical earning ledger does not reconcile':($old && ((int)$old['beneficiary_user_id']!==$uid || $credited!==$expected || (int)$old['rate_percent']!==DAILY_REFERRAL_RATES[$level])?'Existing commission conflicts; manual review required':'');
        $status=$reason!==''?'blocked':($old || $expected===0?'credited':'missing');
        $lines[]=['investment_id'=>(int)$inv['id'],'earning_day'=>$day,'earning_at'=>$at,'source_user_id'=>(int)$inv['user_id'],'beneficiary_user_id'=>$uid,'level'=>$level,'rate_percent'=>DAILY_REFERRAL_RATES[$level],'daily_earning_paise'=>(int)$inv['daily_paise'],'expected_paise'=>$expected,'credited_paise'=>$credited,'missing_paise'=>$status==='missing'?$expected:0,'status'=>$status,'reason'=>$reason];
        if (count($lines)>10000) fail(422,'range_too_large','Narrow the historical dates: maximum 10,000 commission rows per preview');
      }
    }
  }
  return $lines;
}
function recovery_hash(array $lines): string { return hash('sha256',json_encode($lines,JSON_THROW_ON_ERROR)); }
function recovery_preview(PDO $p, array $policy, int $adminId): int {
  $lines=recovery_snapshot($p,$policy,true);
  $p->prepare('INSERT INTO historical_commission_batches (policy_id,snapshot_hash,created_by) VALUES (?,?,?)')->execute([$policy['id'],recovery_hash($lines),$adminId]); $id=(int)$p->lastInsertId();
  $s=$p->prepare('INSERT INTO historical_commission_items (batch_id,investment_id,earning_day,earning_at,source_user_id,beneficiary_user_id,level,rate_percent,daily_earning_paise,expected_paise,credited_paise,missing_paise,status,reason) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
  foreach ($lines as $line) $s->execute(array_merge([$id],array_values($line)));
  return $id;
}
function recovery_credit(PDO $p, int $batchId, int $adminId): array {
  $s=$p->prepare('SELECT * FROM historical_commission_batches WHERE id=? FOR UPDATE'); $s->execute([$batchId]); $batch=$s->fetch();
  if (!$batch) fail(404,'not_found','Preview not found');
  if ($batch['status']==='credited') return ['credited'=>0,'alreadyProcessed'=>true];
  $s=$p->prepare('SELECT * FROM historical_commission_policies WHERE id=? FOR UPDATE'); $s->execute([$batch['policy_id']]); $policy=$s->fetch();
  $fresh=recovery_snapshot($p,$policy,true);
  if (!hash_equals($batch['snapshot_hash'],recovery_hash($fresh))) fail(409,'stale_preview','Earnings, hierarchy or commissions changed. Generate a fresh preview');
  $items=$p->prepare("SELECT * FROM historical_commission_items WHERE batch_id=? AND status='missing' ORDER BY investment_id,earning_day,level"); $items->execute([$batchId]); $total=0;
  foreach ($items->fetchAll() as $item) {
    $p->prepare('INSERT INTO referral_commissions (investment_id,earning_day,source_user_id,beneficiary_user_id,level,rate_percent,daily_earning_paise,amount_paise) VALUES (?,?,?,?,?,?,?,?)')->execute([$item['investment_id'],$item['earning_day'],$item['source_user_id'],$item['beneficiary_user_id'],$item['level'],$item['rate_percent'],$item['daily_earning_paise'],$item['missing_paise']]);
    $commissionId=(int)$p->lastInsertId();
    $ref='HCR-'.$item['investment_id'].'-'.$item['earning_day'].'-'.$item['level'];
    $p->prepare('INSERT INTO promotional_reward_ledger (transaction_ref,user_id,amount_paise,commission_id,recovery_item_id,approved_by) VALUES (?,?,?,?,?,?)')->execute([$ref,$item['beneficiary_user_id'],$item['missing_paise'],$commissionId,$item['id'],$adminId]);
    $total+=(int)$item['missing_paise'];
  }
  $p->prepare("UPDATE historical_commission_batches SET status='credited',credited_by=?,credited_at=UTC_TIMESTAMP() WHERE id=?")->execute([$adminId,$batchId]);
  $p->prepare("INSERT INTO admin_activity_logs (admin_id,action,target_type,target_id,details) VALUES (?,'historical_credit','recovery_batch',?,?)")->execute([$adminId,(string)$batchId,json_encode(['amountPaise'=>$total,'snapshotHash'=>$batch['snapshot_hash'],'policyId'=>$batch['policy_id']])]);
  return ['credited'=>paise_to_inr($total),'alreadyProcessed'=>false];
}
function recovery_csv_cell($v): string { $v=(string)$v; return preg_match('/^[\s]*[=+@-]/',$v)?"'".$v:$v; }
