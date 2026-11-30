<?php
declare(strict_types=1);
require __DIR__ . '/../src/health.php';
function check(bool $ok, string $message): void {
    if (!$ok) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
}
$now = 1700000000;
$row = ['computer_name'=>'example', 'ts'=>$now-20, 'boot_ts'=>$now-1000,
    'cpu_percent'=>10, 'memory_total_bytes'=>1000, 'memory_available_bytes'=>400,
    'disk_total_bytes'=>1000, 'disk_free_bytes'=>400, 'swap_total_bytes'=>0, 'swap_used_bytes'=>0];
$r = health_row($row,$now);
check($r['status']==='healthy', 'healthy');
check($r['uptime_seconds']===980.0, 'uptime at sample');
check($r['swap_used_percent']===null, 'disabled swap');
check(health_row(array_replace($row,['memory_available_bytes'=>100]),$now)['status']==='warning','RAM warning');
check(health_row(array_replace($row,['disk_free_bytes'=>150]),$now)['status']==='warning','disk warning');
check(health_row(array_replace($row,['memory_available_bytes'=>50]),$now)['status']==='critical','RAM critical');
check(health_row(array_replace($row,['disk_free_bytes'=>50]),$now)['status']==='critical','disk critical');
check(health_row(array_replace($row,['ts'=>$now-301]),$now)['status']==='missing','stale');
check(health_row(array_replace($row,['ts'=>$now+121]),$now)['status']==='warning','future clock');
check(health_row(['computer_name'=>'example'],$now)['status']==='missing','no sample');
check(health_row(array_replace($row,['memory_available_bytes'=>null]),$now)['status']==='warning','missing RAM');
check(count(demo_latest($now))===5,'demo overview');
check(count(demo_history('computer-05',$now-3600,$now,60))===0,'no demo history');
foreach (WINDOWS as [$seconds,$bucket]) {
    $points=demo_history('computer-01',$now-$seconds,$now,$bucket);
    check(count($points)>0 && count($points)<=721,'bounded demo history');
    check($points[0]['ts']<=$now && $points[count($points)-1]['ts']<=$now,'history time bound');
}
echo "Health tests passed\n";
