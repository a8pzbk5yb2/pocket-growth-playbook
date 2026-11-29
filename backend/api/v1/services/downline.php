<?php
declare(strict_types=1);
function referral_plan_active(?string $until, int $now): bool {
  return $until !== null && strtotime($until . ' UTC') > $now;
}
function downline_levels(int $root, callable $fetch, int $now): array {
  $levels = ['B'=>[], 'C'=>[], 'D'=>[]]; $parents = [$root]; $seen = [$root=>true];
  foreach (array_keys($levels) as $level) {
    if (!$parents) break;
    $next = [];
    foreach ($fetch($parents) as $r) {
      $id = (int)$r['id']; if (isset($seen[$id])) continue;
      $seen[$id] = true; $next[] = $id;
      if ($r['deleted_at'] !== null) continue;
      $levels[$level][] = ['id'=>$r['public_id'], 'name'=>$r['full_name'],
        'mobile'=>preg_replace('/\D/', '', $r['country_code'] . $r['mobile']),
        'status'=>referral_plan_active($r['active_until'], $now) ? 'active' : 'inactive',
        'joined'=>iso_utc($r['created_at']), 'invested'=>paise_to_inr((int)$r['invested']),
        'earned'=>paise_to_inr((int)$r['earned']), 'reward'=>paise_to_inr((int)$r['reward_paise'])];
    }
    $parents = $next;
  }
  return $levels;
}
function referral_downline(PDO $p, int $uid): array {
  $levels = downline_levels($uid, function(array $parents) use ($p): array {
    $rows = [];
    foreach (array_chunk($parents, 500) as $chunk) {
      $ph = implode(',', array_fill(0,count($chunk),'?'));
      $s = $p->prepare("SELECT u.id,u.public_id,u.full_name,u.country_code,u.mobile,u.deleted_at,r.created_at,r.reward_paise,
        (SELECT MAX(DATE_ADD(i.started_at, INTERVAL i.duration_days DAY)) FROM investments i WHERE i.user_id=u.id AND i.status='active') AS active_until,
        (SELECT COALESCE(SUM(i.amount_paise),0) FROM investments i WHERE i.user_id=u.id) AS invested,
        (SELECT COALESCE(SUM(i.daily_paise*i.days_credited),0) FROM investments i WHERE i.user_id=u.id) AS earned
        FROM referrals r JOIN users u ON u.id=r.referred_user_id WHERE r.referrer_user_id IN ($ph) ORDER BY r.id DESC");
      $s->execute($chunk); array_push($rows,...$s->fetchAll());
    }
    return $rows;
  }, time());
  $stats=[];
  foreach($levels as $level=>$members) {
    $active=count(array_filter($members,fn($m)=>$m['status']==='active'));
    $stats[$level]=['total'=>count($members),'active'=>$active,'inactive'=>count($members)-$active,
      'invested'=>array_sum(array_column($members,'invested')),'earned'=>array_sum(array_column($members,'earned'))];
  }
  return ['members'=>$levels,'stats'=>$stats];
}
