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
check($r['ip_address']===null && $r['username']===null, 'health-only computer has no connection details');
check(health_row(array_replace($row,['memory_available_bytes'=>100]),$now)['status']==='warning','RAM warning');
check(health_row(array_replace($row,['disk_free_bytes'=>150]),$now)['status']==='warning','disk warning');
check(health_row(array_replace($row,['memory_available_bytes'=>50]),$now)['status']==='critical','RAM critical');
check(health_row(array_replace($row,['disk_free_bytes'=>50]),$now)['status']==='critical','disk critical');
$large = array_replace($row, ['disk_total_bytes' => 952 * GIB, 'disk_free_bytes' => 40 * GIB,
    'memory_total_bytes' => 64 * GIB, 'memory_available_bytes' => 3 * GIB]);
$largeStatus = health_row($large, $now);
check($largeStatus['status'] === 'warning' && $largeStatus['disk_status'] === 'warning' &&
    $largeStatus['ram_status'] === 'warning', 'low percentage with ample GiB stays amber');
check(health_row(array_replace($large, ['disk_free_bytes' => 20 * GIB]), $now)['disk_status'] === 'critical',
    'large disk critical at 20 GiB');
check(health_row(array_replace($large, ['memory_available_bytes' => GIB]), $now)['ram_status'] === 'critical',
    'large RAM critical at 1 GiB');
check(health_row(array_replace($large, ['disk_total_bytes' => 100 * GIB, 'disk_free_bytes' => 10 * GIB]),
    $now)['disk_status'] === 'warning', 'small disk uses the lower percentage threshold');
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
$fixture = tempnam(sys_get_temp_dir(), 'ida-health-');
try {
    file_put_contents($fixture, <<<'CREDENTIALS'
# Example credentials (synthetic)
PGHOST = "localhost"
PGPORT = '5432' # quoted port also supported
PGDATABASE = 'example_db'
PGUSER = "example_user"
PGPASSWORD = 'a#b; c\'d\\e' # comment
CREDENTIALS);
    $config = read_credentials($fixture);
    check($config['dsn'] === 'pgsql:host=localhost;port=5432;dbname=example_db;connect_timeout=3', 'credentials DSN');
    check($config['user'] === 'example_user', 'credentials user');
    check($config['password'] === "a#b; c'd\\e", 'password quoting');
    file_put_contents($fixture, "PGHOST = 'localhost'\n");
    try { read_credentials($fixture); check(false, 'missing credentials rejected'); }
    catch (SetupException $e) { check(str_contains($e->getMessage(), 'PGPORT'), 'missing field message'); }
    file_put_contents($fixture, "PGHOST = os.getenv('PGHOST')\n");
    try { read_credentials($fixture); check(false, 'nonliteral credentials rejected'); }
    catch (SetupException $e) { check(str_contains($e->getMessage(), 'literal assignments'), 'literal assignment message'); }
} finally { unlink($fixture); }
check(request_allowed('cli-server', ['REMOTE_ADDR'=>'127.0.0.1','HTTP_HOST'=>'localhost:8080']), 'localhost allowed');
check(request_allowed('cli-server', ['REMOTE_ADDR'=>'::1','HTTP_HOST'=>'[::1]:8080']), 'IPv6 localhost allowed');
check(!request_allowed('cli-server', ['REMOTE_ADDR'=>'192.0.2.1','HTTP_HOST'=>'localhost:8080']), 'remote blocked');
check(!request_allowed('cli-server', ['REMOTE_ADDR'=>'127.0.0.1','HTTP_HOST'=>'example.org']), 'unexpected Host blocked');
check(!request_allowed('apache2handler', []), 'unauthenticated Apache blocked');
check(request_allowed('apache2handler', ['REMOTE_USER'=>'example']), 'authenticated Apache allowed');
$all = demo_latest($now);
check(count(select_computers($all, [], $now)) === 5, 'automatic computer discovery');
$subset = select_computers($all, ['computer-02','never-reported'], $now);
check(count($subset) === 2 && $subset[0]['computer_name'] === 'computer-02' &&
    $subset[1]['status'] === 'missing', 'computer selection with missing computer');
$registry = [
    ['computer_name'=>'example','description'=>'Database description',
        'ip_address'=>'192.0.2.11','username'=>'example','anydesk_address'=>'123456789','anydesk_updated_ts'=>$now-301],
    ['computer_name'=>'registered-only','description'=>'Registered computer',
        'ip_address'=>'2001:db8::12','username'=>'Example User','anydesk_address'=>null,'anydesk_updated_ts'=>null],
];
$merged = merge_registry([$r, health_row(['computer_name'=>'health-only'], $now)], $registry, $now);
$mergedByName = array_column($merged, null, 'computer_name');
check(count($merged) === 3, 'union of health and registry names');
check($mergedByName['example']['description'] === 'Database description' &&
    $mergedByName['example']['anydesk_address'] === '123456789' &&
    $mergedByName['example']['anydesk_age_seconds'] === 301.0 &&
    $mergedByName['example']['status'] === 'healthy', 'metadata and stale AnyDesk independent of health');
check($mergedByName['registered-only']['status'] === 'missing' &&
    $mergedByName['registered-only']['anydesk_updated_ts'] === null, 'registered computer without health');
check($mergedByName['example']['ip_address'] === '192.0.2.11' &&
    $mergedByName['registered-only']['ip_address'] === '2001:db8::12', 'IPv4 and IPv6 registry addresses retained');
check($mergedByName['health-only']['ip_address'] === null && $mergedByName['health-only']['username'] === null,
    'missing registry entry has null connection details');
check($mergedByName['example']['username'] === 'example' &&
    $mergedByName['registered-only']['username'] === 'Example User', 'SSH usernames preserved including spaces');
foreach ([[], ['username'=>null], ['username'=>'']] as $usernameField) {
    $legacy = $registry[0];
    unset($legacy['username']);
    $withoutUsername = merge_registry([$r], [array_replace($legacy, $usernameField)], $now)[0];
    check(($withoutUsername['username'] ?? '') === '' &&
        $withoutUsername['ip_address'] === '192.0.2.11' &&
        $withoutUsername['description'] === 'Database description' &&
        $withoutUsername['anydesk_address'] === '123456789',
        'missing or empty username preserves other metadata');
}
foreach ([[], ['ip_address'=>null]] as $ipField) {
    $legacy = $registry[0];
    unset($legacy['ip_address']);
    $withoutIp = merge_registry([$r], [array_replace($legacy, $ipField)], $now)[0];
    check($withoutIp['ip_address'] === null && $withoutIp['description'] === 'Database description' &&
        $withoutIp['anydesk_address'] === '123456789' && $withoutIp['status'] === 'healthy',
        'missing or null IP preserves existing metadata and health');
}
check(isset($mergedByName['health-only']), 'health-only computer retained');
$subset = select_computers($merged, ['registered-only'], $now);
check(count($subset) === 1 && $subset[0]['description'] === 'Registered computer' &&
    $subset[0]['ip_address'] === '2001:db8::12' && $subset[0]['username'] === 'Example User',
    'selection retains registry metadata');
$folder = sys_get_temp_dir() . '/ida-descriptions-' . bin2hex(random_bytes(8));
check(mkdir($folder, 0700), 'create description test directory');
$path = $folder . '/computer_descriptions.json';
try {
    [$overrides, $warning] = read_description_overrides($path);
    check($warning === null && !file_exists($path), 'absent file remains absent');
    $display = add_descriptions($merged, $overrides);
    check($display[0]['description'] === 'Database description', 'database description by default');
    $raw = '{"example":"Local override","registered-only":"  ","retired":"Preserve me"}';
    file_put_contents($path, $raw);
    [$overrides, $warning] = read_description_overrides($path);
    $display = array_column(add_descriptions($merged, $overrides), null, 'computer_name');
    check($warning === null && file_get_contents($path) === $raw, 'local file never rewritten');
    check($display['example']['description'] === 'Local override' &&
        $display['registered-only']['description'] === 'Registered computer' &&
        $display['health-only']['description'] === '', 'override and blank fallback');
    foreach (['{bad json', '[]', '{"example":42}'] as $invalid) {
        file_put_contents($path, $invalid);
        [$overrides, $warning] = read_description_overrides($path);
        check($warning !== null && file_get_contents($path) === $invalid &&
            add_descriptions($merged, $overrides)[0]['description'] === 'Database description',
            'invalid file preserved with database fallback');
    }
} finally {
    if (is_file($path)) unlink($path);
    rmdir($folder);
}
echo "Health tests passed\n";
