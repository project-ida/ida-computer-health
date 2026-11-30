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
$folder = sys_get_temp_dir() . '/ida-descriptions-' . bin2hex(random_bytes(8));
check(mkdir($folder, 0700), 'create description test directory');
$path = $folder . '/computer_descriptions.json';
try {
    [$descriptions, $warning] = sync_descriptions($path, ['computer-01', 'computer-02']);
    check($warning === null && is_file($path), 'create descriptions file');
    check($descriptions->{'computer-01'} === '' && $descriptions->{'computer-02'} === '', 'blank initial descriptions');
    $raw = '{"computer-01":"Temperature & humidity","retired":"Preserve me","0":"Numeric name"}';
    file_put_contents($path, $raw);
    [$descriptions, $warning] = sync_descriptions($path, ['computer-01']);
    check($warning === null && file_get_contents($path) === $raw, 'no rewrite when unchanged');
    [$descriptions, $warning] = sync_descriptions($path, ['computer-01', 'computer-03']);
    check($warning === null && $descriptions->{'computer-01'} === 'Temperature & humidity' &&
        $descriptions->retired === 'Preserve me' && $descriptions->{'0'} === 'Numeric name' &&
        $descriptions->{'computer-03'} === '', 'merge new names and preserve all existing descriptions');
    $display = add_descriptions([['computer_name'=>'computer-01'],['computer_name'=>'unlisted']], $descriptions);
    check($display[0]['description'] === 'Temperature & humidity' && $display[1]['description'] === '', 'attach optional descriptions');
    foreach (['{bad json', '[]', '{"computer-01":42}'] as $invalid) {
        file_put_contents($path, $invalid);
        [$descriptions, $warning] = sync_descriptions($path, ['computer-04']);
        check($warning !== null && file_get_contents($path) === $invalid, 'invalid file preserved');
    }
    unlink($path);
    [$descriptions, $warning] = sync_descriptions($path, []);
    check($warning === null && trim(file_get_contents($path)) === '{}', 'empty object with no discovered computers');
    [$descriptions, $warning] = sync_descriptions($folder . '/missing/desc.json', ['computer-01']);
    check($warning !== null, 'unwritable location does not throw');
} finally {
    foreach (glob($folder . '/*') as $file) unlink($file);
    rmdir($folder);
}
echo "Health tests passed\n";
