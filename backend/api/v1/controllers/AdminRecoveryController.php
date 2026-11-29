<?php
declare(strict_types=1);
function recovery_policy_get(PDO $p, int $id): array {
  $s=$p->prepare('SELECT * FROM historical_commission_policies WHERE id=?'); $s->execute([$id]); $r=$s->fetch(); if (!$r) fail(404,'not_found','Policy not found'); return $r;
}
function recovery_dashboard_data(PDO $p, int $batchId=0): array {
  $policies=$p->query('SELECT p.*,c.full_name AS creator,a.full_name AS approver FROM historical_commission_policies p JOIN admin_users c ON c.id=p.created_by LEFT JOIN admin_users a ON a.id=p.approved_by ORDER BY p.id DESC')->fetchAll();
  $batches=$p->query('SELECT b.*,p.name AS policy_name,c.full_name AS creator,a.full_name AS approver FROM historical_commission_batches b JOIN historical_commission_policies p ON p.id=b.policy_id JOIN admin_users c ON c.id=b.created_by LEFT JOIN admin_users a ON a.id=b.credited_by ORDER BY b.id DESC LIMIT 100')->fetchAll();
  $s=$p->prepare('SELECT i.*,u.public_id AS source_id,u.full_name AS source_name,v.public_id AS beneficiary_id,v.full_name AS beneficiary_name,l.transaction_ref,l.amount_paise AS recovered_paise,l.created_at AS recovered_at FROM historical_commission_items i JOIN users u ON u.id=i.source_user_id JOIN users v ON v.id=i.beneficiary_user_id LEFT JOIN promotional_reward_ledger l ON l.recovery_item_id=i.id WHERE i.batch_id=? ORDER BY i.id'); $s->execute([$batchId]); $items=$s->fetchAll();
  $stats=['eligibleUsers'=>0,'missing'=>0,'alreadyCredited'=>0,'recovered'=>0,'blocked'=>0]; $users=[];
  foreach ($items as &$item) {
    if ($item['status']==='missing') $users[$item['source_id']]=true;
    $stats['missing']+=$item['recovered_paise']?0:(int)$item['missing_paise'];
    $stats['alreadyCredited']+=(int)$item['credited_paise']; $stats['recovered']+=(int)($item['recovered_paise']??0);
    if ($item['status']==='blocked') $stats['blocked']++;
    foreach (['id','investment_id','earning_day','rate_percent','daily_earning_paise','expected_paise','credited_paise','missing_paise'] as $k) $item[$k]=(int)$item[$k];
    $item['recovered_paise']=(int)($item['recovered_paise']??0);
  } unset($item);
  $stats['eligibleUsers']=count($users);
  foreach (['missing','alreadyCredited','recovered'] as $k) $stats[$k]=paise_to_inr($stats[$k]);
  foreach ($policies as &$policy) { $policy['id']=(int)$policy['id']; $policy['rates']=json_decode($policy['rates'],true); } unset($policy);
  foreach ($batches as &$batch) { $batch['id']=(int)$batch['id']; $batch['policy_id']=(int)$batch['policy_id']; } unset($batch);
  $promotional=paise_to_inr((int)$p->query('SELECT COALESCE(SUM(amount_paise),0) FROM promotional_reward_ledger')->fetchColumn());
  return ['policies'=>$policies,'batches'=>$batches,'items'=>$items,'stats'=>$stats,'promotionalTotal'=>$promotional];
}
function admin_recovery_dashboard(): never {
  require_admin('viewer'); ok(recovery_dashboard_data(db(),max(0,(int)($_GET['batch']??0))));
}
function admin_recovery_policy_create(): never {
  $a=require_admin('admin'); $input=recovery_policy_input(body());
  $id=tx(function(PDO $p) use($a,$input) {
    $p->prepare('INSERT INTO historical_commission_policies (name,from_date,to_date,feature_started_at,rates,evidence,created_by) VALUES (?,?,?,?,?,?,?)')->execute(array_merge(array_values($input),[$a['id']]));
    $id=(int)$p->lastInsertId(); admin_log($a,'historical_policy_create','recovery_policy',$id,$input); return $id;
  }); ok(['id'=>$id],201);
}
function admin_recovery_policy_approve(string $id): never {
  $a=require_admin('super_admin'); if ((body()['confirm']??false)!==true) fail(422,'confirmation','Explicit historical policy approval required');
  tx(function(PDO $p) use($id,$a) {
    $s=$p->prepare('SELECT * FROM historical_commission_policies WHERE id=? FOR UPDATE'); $s->execute([(int)$id]); $policy=$s->fetch(); if (!$policy) fail(404,'not_found','Policy not found');
    if ($policy['status']==='approved') return;
    $p->prepare("UPDATE historical_commission_policies SET status='approved',approved_by=?,approved_at=UTC_TIMESTAMP() WHERE id=?")->execute([$a['id'],(int)$id]);
    admin_log($a,'historical_policy_approve','recovery_policy',$id,['policy'=>$policy]);
  }); ok(['approved'=>true]);
}
function admin_recovery_preview(): never {
  $a=require_admin('admin'); $id=(int)(body()['policyId']??0);
  $batch=tx(function(PDO $p) use($id,$a) {
    $s=$p->prepare('SELECT * FROM historical_commission_policies WHERE id=? FOR UPDATE'); $s->execute([$id]); $policy=$s->fetch(); if (!$policy) fail(404,'not_found','Policy not found');
    $batch=recovery_preview($p,$policy,(int)$a['id']); admin_log($a,'historical_preview','recovery_batch',$batch,['policyId'=>$id]); return $batch;
  }); ok(['batchId'=>$batch],201);
}
function admin_recovery_credit(string $id): never {
  $a=require_admin('super_admin'); $b=body(); $reason=$b['reason']??'';
  if (($b['confirm']??false)!==true || !is_string($reason) || strlen(trim($reason))<10 || strlen($reason)>1000) fail(422,'confirmation','Confirm the payout and provide an approval reason');
  try {
    $result=tx(function(PDO $p) use($id,$a,$reason) {
      $r=recovery_credit($p,(int)$id,(int)$a['id']); admin_log($a,'historical_credit_approval','recovery_batch',$id,['reason'=>$reason,'result'=>$r]); return $r;
    });
  } catch (Throwable $e) {
    admin_log($a,'historical_credit_failed','recovery_batch',$id,['reason'=>$reason,'error'=>$e instanceof ApiError?$e->errCode:'transaction_failed']); throw $e;
  }
  ok($result);
}
function admin_recovery_export(string $id): never {
  $a=require_admin('viewer'); $data=recovery_dashboard_data(db(),(int)$id);
  $batch=null; foreach ($data['batches'] as $b) if ($b['id']===(int)$id) $batch=$b;
  if (!$batch) fail(404,'not_found','Preview not found');
  $fp=fopen('php://temp','r+');
  $head=['Source ID','Source name','Beneficiary ID','Beneficiary name','Investment','Earning day','Earned at UTC','Level','Rate percent','Daily earning INR','Expected INR','Previously credited INR','Missing INR','Recovered INR','Status','Reason','Transaction reference','Policy ID','Batch ID','Snapshot hash'];
  fputcsv($fp,$head,',','"','');
  foreach ($data['items'] as $r) {
    $row=[$r['source_id'],$r['source_name'],$r['beneficiary_id'],$r['beneficiary_name'],$r['investment_id'],$r['earning_day'],$r['earning_at'],$r['level'],$r['rate_percent'],number_format($r['daily_earning_paise']/100,2,'.',''),number_format($r['expected_paise']/100,2,'.',''),number_format($r['credited_paise']/100,2,'.',''),number_format(($r['recovered_paise']?0:$r['missing_paise'])/100,2,'.',''),number_format($r['recovered_paise']/100,2,'.',''),$r['recovered_paise']?'recovered':$r['status'],$r['reason'],$r['transaction_ref']??'',$batch['policy_id'],$id,$batch['snapshot_hash']];
    fputcsv($fp,array_map('recovery_csv_cell',$row),',','"','');
  }
  rewind($fp); $csv=stream_get_contents($fp); fclose($fp);
  admin_log($a,'historical_csv_export','recovery_batch',$id,['rows'=>count($data['items']),'snapshotHash'=>$batch['snapshot_hash']]);
  ok(['filename'=>'powerbank-recovery-'.$id.'.csv','csv'=>$csv]);
}
