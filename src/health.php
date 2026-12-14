<?php
declare(strict_types=1);

const GIB = 1073741824;
const WINDOWS = ['1h' => [3600, 60], '24h' => [86400, 120], '7d' => [604800, 900], '30d' => [2592000, 3600]];
const CAPACITY_METRICS = [
    'ram' => ['label' => 'RAM', 'free' => 'memory_available_bytes', 'total' => 'memory_total_bytes',
        'warning_percent' => 10, 'critical_cap' => GIB],
    'disk' => ['label' => 'Disk', 'free' => 'disk_free_bytes', 'total' => 'disk_total_bytes',
        'warning_percent' => 15, 'critical_cap' => 20 * GIB],
];

class SetupException extends RuntimeException {}

// Read literal assignments in the shared Python credentials format without executing code.
function read_python_credentials(
    string $path, array $keys, ?string $integerKey = null, ?string $emptyKey = null
): array {
    $name = basename($path);
    $lines = @file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        throw new SetupException("Cannot read $name.");
    }
    $keyPattern = implode('|', array_map(static fn(string $key): string => preg_quote($key, '~'), $keys));
    $prefix = '~^\s*(' . $keyPattern . ')';
    $literal = <<<'REGEX'
\s*=\s*(?:"((?:[^"\\]|\\.)*)"|'((?:[^'\\]|\\.)*)'|([0-9]+))\s*(?:\#.*)?$~D
REGEX;
    $values = [];
    foreach ($lines as $line) {
        if (!preg_match($prefix . '\b~', $line)) continue;
        if (!preg_match($prefix . $literal, $line, $m, PREG_UNMATCHED_AS_NULL)) {
            throw new SetupException("Use literal assignments in $name.");
        }
        if ($m[4] !== null) {
            if ($m[1] !== $integerKey) throw new SetupException("Quote string values in $name.");
            $value = $m[4];
        } else {
            $value = preg_replace_callback('/\\\\(.)/s', static function ($escape) use ($name) {
                return match ($escape[1]) {
                    '\\' => '\\', '"' => '"', "'" => "'",
                    'n' => "\n", 'r' => "\r", 't' => "\t",
                    'a' => "\x07", 'b' => "\x08", 'f' => "\x0c", 'v' => "\x0b",
                    'x', 'u', 'U', 'N', '0', '1', '2', '3', '4', '5', '6', '7' =>
                        throw new SetupException("Use literal characters in quoted strings in $name."),
                    default => $escape[0],
                };
            }, $m[2] ?? $m[3]);
        }
        $values[$m[1]] = $value;
    }
    foreach ($keys as $key) {
        if (!array_key_exists($key, $values) || ($key !== $emptyKey && $values[$key] === '') ||
            str_contains($values[$key], "\0")) {
            throw new SetupException("Missing or invalid $key in $name.");
        }
    }
    return $values;
}

function read_credentials(string $path): array {
    $values = read_python_credentials(
        $path, ['PGHOST', 'PGPORT', 'PGDATABASE', 'PGUSER', 'PGPASSWORD'],
        integerKey: 'PGPORT', emptyKey: 'PGPASSWORD'
    );
    $port = filter_var($values['PGPORT'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    if ($port === false) throw new SetupException('PGPORT must be an integer from 1 to 65535.');
    // The PDO PostgreSQL DSN is semicolon-delimited; prevent accidental extra options.
    foreach (['PGHOST', 'PGDATABASE'] as $key) {
        if (preg_match('/[;\r\n]/', $values[$key])) throw new SetupException("Invalid $key in psql_credentials.py.");
    }
    return ['dsn' => 'pgsql:host=' . $values['PGHOST'] . ';port=' . $port .
        ';dbname=' . $values['PGDATABASE'] . ';connect_timeout=3',
        'user' => $values['PGUSER'], 'password' => $values['PGPASSWORD']];
}

function settings(): array {
    $root = dirname(__DIR__);
    $config = read_credentials(getenv('IDA_HEALTH_CREDENTIALS') ?: $root . '/psql_credentials.py');
    $path = getenv('IDA_HEALTH_CONFIG') ?: $root . '/config.local.php';
    $options = is_file($path) ? require $path : [];
    $computers = is_array($options) ? ($options['computers'] ?? []) : null;
    if (!is_array($computers) || !array_is_list($computers) ||
        count(array_filter($computers, static fn($name) => is_string($name) && $name !== '' &&
            strlen($name) <= 256 && !str_contains($name, "\0"))) !== count($computers)) {
        throw new SetupException('config.local.php must contain a list of computer names.');
    }
    $config['computers'] = $computers;
    $config['alert_timezone'] = $options['alert_timezone'] ?? 'America/New_York';
    $config['alert_dashboard_url'] = $options['alert_dashboard_url'] ?? '';
    return $config;
}

function request_allowed(string $sapi, array $server): bool {
    if ($sapi !== 'cli-server') return !empty($server['REMOTE_USER']);
    // Do not trust forwarded headers; reject non-loopback clients and DNS rebinding.
    return in_array($server['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) &&
        preg_match('/^(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]+)?$/iD', $server['HTTP_HOST'] ?? '') === 1;
}

function database(array $config, bool $readOnly = true): PDO {
    if (!in_array('pgsql', PDO::getAvailableDrivers(), true)) {
        throw new SetupException('The PDO PostgreSQL driver is missing. Install php-pgsql.');
    }
    $db = new PDO($config['dsn'], $config['user'], $config['password'] ?? '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $db->beginTransaction();
    $db->exec($readOnly ? "SET TRANSACTION READ ONLY" : "SET TRANSACTION READ WRITE");
    $db->exec("SET LOCAL statement_timeout = '5s'");
    $db->exec("SET LOCAL lock_timeout = '2s'");
    return $db;
}

function number(mixed $value): ?float {
    return is_numeric($value) && is_finite((float)$value) ? (float)$value : null;
}

function percent(?float $part, ?float $total): ?float {
    return $part !== null && $total !== null && $total > 0 ? 100 * $part / $total : null;
}

function capacity_reading(array $row, string $metric): ?array {
    $limits = CAPACITY_METRICS[$metric];
    $free = number($row[$limits['free']] ?? null);
    $total = number($row[$limits['total']] ?? null);
    if ($free === null || $total === null || $total <= 0 || $free < 0 || $free > $total) {
        return null;
    }
    return ['free' => $free, 'total' => $total, 'reserve' => min($total * 0.05, $limits['critical_cap'])];
}

function health_row(array $row, int $now): array {
    $row['ip_address'] = $row['ip_address'] ?? null;
    $row['username'] = $row['username'] ?? null;
    foreach (['ts', 'boot_ts', 'cpu_percent', 'memory_total_bytes', 'memory_available_bytes',
              'swap_total_bytes', 'swap_used_bytes', 'disk_total_bytes', 'disk_free_bytes'] as $key) {
        $row[$key] = number($row[$key] ?? null);
    }
    $age = $row['ts'] === null ? null : $now - $row['ts'];
    $ram = percent($row['memory_available_bytes'], $row['memory_total_bytes']);
    $disk = percent($row['disk_free_bytes'], $row['disk_total_bytes']);
    $swap = percent($row['swap_used_bytes'], $row['swap_total_bytes']);
    $row['age_seconds'] = $age;
    $row['ram_free_percent'] = $ram;
    $row['disk_free_percent'] = $disk;
    $row['swap_used_percent'] = $swap;
    $row['uptime_seconds'] = $row['ts'] !== null && $row['boot_ts'] !== null && $row['ts'] >= $row['boot_ts']
        ? $row['ts'] - $row['boot_ts'] : null;
    $status = 'healthy';
    $reasons = [];
    foreach (CAPACITY_METRICS as $metric => $limits) {
        $reading = capacity_reading($row, $metric);
        $level = match (true) {
            $reading === null => 'unavailable',
            $reading['free'] <= $reading['reserve'] => 'critical',
            $row[$metric . '_free_percent'] <= $limits['warning_percent'] => 'warning',
            default => 'healthy',
        };
        $row[$metric . '_status'] = $level;
        if ($level !== 'healthy') {
            $label = $limits['label'];
            $reasons[] = match ($level) {
                'critical' => "$label space critically low",
                'warning' => "$label space low",
                'unavailable' => "$label data unavailable",
            };
            if ($level === 'critical' || $status === 'healthy') {
                $status = $level === 'critical' ? 'critical' : 'warning';
            }
        }
    }
    if ($age === null) { $status = 'missing'; $reasons = ['No measurements']; }
    elseif ($age > 300) { $status = 'missing'; $reasons = ['Not reporting for over 5 min']; }
    elseif ($age < -120) { $status = 'warning'; $reasons = ['Computer clock appears ahead']; }
    $row['status'] = $status;
    $row['reasons'] = $reasons;
    return $row;
}

// An empty selection discovers all computers; an explicit selection also retains never-seen ones.
function select_computers(array $rows, array $selected, int $now): array {
    if ($selected !== []) {
        $byName = array_column($rows, null, 'computer_name');
        $rows = [];
        foreach (array_unique($selected) as $name) {
            $rows[] = $byName[$name] ?? health_row(['computer_name' => $name], $now);
        }
    }
    usort($rows, fn($a, $b) => strnatcasecmp($a['computer_name'], $b['computer_name']));
    return $rows;
}

function latest(PDO $db, array $selected, int $now): array {
    $sql = <<<'SQL'
SELECT DISTINCT ON (computer_name) computer_name,
    EXTRACT(EPOCH FROM time) AS ts, EXTRACT(EPOCH FROM boot_time) AS boot_ts,
    cpu_percent, memory_total_bytes, memory_available_bytes, swap_total_bytes,
    swap_used_bytes, disk_total_bytes, disk_free_bytes
FROM public.computer_health
ORDER BY computer_name, time DESC
SQL;
    $rows = array_map(fn($row) => health_row($row, $now), $db->query($sql)->fetchAll(PDO::FETCH_ASSOC));
    return select_computers($rows, $selected, $now);
}

// Metadata is optional so an unavailable registry cannot hide health measurements.
function read_registry(PDO $db): array {
    $db->exec('SAVEPOINT computer_registry');
    try {
        // Extract optional fields from the row so older schemas return NULL until migrated.
        // host() keeps both IPv4 and IPv6 addresses ready to copy, without a subnet suffix.
        $rows = $db->query('SELECT c.computer_name, c.description, c.anydesk_address,
            EXTRACT(EPOCH FROM c.anydesk_updated_at) AS anydesk_updated_ts,
            host((to_jsonb(c)->>\'ip_address\')::inet) AS ip_address,
            to_jsonb(c)->>\'username\' AS username FROM public.computers AS c')
            ->fetchAll(PDO::FETCH_ASSOC);
        $warning = null;
    } catch (PDOException $error) {
        $db->exec('ROLLBACK TO SAVEPOINT computer_registry');
        $rows = [];
        $warning = 'Computer metadata unavailable. Check read access to the computers table.';
    }
    $db->exec('RELEASE SAVEPOINT computer_registry');
    return [$rows, $warning];
}

// Include registered computers without health measurements and health-only computers.
function merge_registry(array $rows, array $registry, int $now): array {
    $byName = array_column($rows, null, 'computer_name');
    foreach ($registry as $record) {
        $name = $record['computer_name'];
        $row = $byName[$name] ?? health_row(['computer_name' => $name], $now);
        $row['description'] = $record['description'] ?? '';
        $row['ip_address'] = $record['ip_address'] ?? null;
        $row['username'] = $record['username'] ?? null;
        $row['anydesk_address'] = $record['anydesk_address'] ?? '';
        $row['anydesk_updated_ts'] = number($record['anydesk_updated_ts'] ?? null);
        $row['anydesk_age_seconds'] = $row['anydesk_updated_ts'] === null
            ? null : $now - $row['anydesk_updated_ts'];
        $byName[$name] = $row;
    }
    return array_values($byName);
}

// Optional local overrides are read-only. Blank entries defer to the database.
function read_description_overrides(string $path): array {
    clearstatcache(true, $path);
    if (!file_exists($path) && !is_link($path)) return [new stdClass(), null];
    $raw = @file_get_contents($path);
    if ($raw === false) return [new stdClass(), 'Cannot read computer_descriptions.json.'];
    try {
        $map = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        if (!$map instanceof stdClass) throw new RuntimeException('Expected an object');
        foreach ($map as $description) {
            if (!is_string($description)) throw new RuntimeException('Expected strings');
        }
        return [$map, null];
    } catch (JsonException | RuntimeException $error) {
        return [new stdClass(), 'Invalid computer_descriptions.json; using database descriptions.'];
    }
}

function add_descriptions(array $rows, stdClass $map): array {
    foreach ($rows as &$row) {
        $override = $map->{$row['computer_name']} ?? '';
        $row['database_description'] = $row['description'] ?? '';
        $row['description_overridden'] = trim($override) !== '';
        $row['description'] = $row['description_overridden'] ? $override : $row['database_description'];
    }
    unset($row);
    return $rows;
}

function history(PDO $db, string $computer, int $start, int $end, int $bucket): array {
    $sql = <<<'SQL'
SELECT EXTRACT(EPOCH FROM date_bin(CAST(:width AS interval), time,
    TIMESTAMPTZ '1970-01-01 00:00:00+00')) AS ts,
    AVG(cpu_percent) AS cpu,
    MIN(memory_available_bytes) / 1073741824.0 AS ram,
    MIN(disk_free_bytes) / 1073741824.0 AS disk,
    MAX(swap_used_bytes) / 1073741824.0 AS swap
FROM public.computer_health
WHERE computer_name = :computer AND time >= to_timestamp(:start)
    AND time <= to_timestamp(:end)
GROUP BY 1 ORDER BY 1
SQL;
    $stmt = $db->prepare($sql);
    $stmt->execute(['width' => "$bucket seconds", 'computer' => $computer, 'start' => $start, 'end' => $end]);
    return array_map(fn($r) => array_map('number', $r), $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function demo_latest(int $now): array {
    $rows = [];
    foreach ([[1, 0.45, 0.63, 12, 18], [2, 0.35, 0.11, 26, 32],
              [3, 0.025, 0.45, 84, 45], [4, 0.65, 0.54, 9, 980]] as [$id, $ram, $disk, $cpu, $age]) {
        $rows[] = health_row([
            'computer_name' => "computer-0$id", 'ts' => $now - $age,
            'boot_ts' => $now - (2 + $id) * 86400 - 2350,
            'cpu_percent' => $cpu, 'memory_total_bytes' => 32 * GIB,
            'memory_available_bytes' => (int)(32 * GIB * $ram),
            'disk_total_bytes' => 1024 * GIB, 'disk_free_bytes' => (int)(1024 * GIB * $disk),
            'swap_total_bytes' => 8 * GIB, 'swap_used_bytes' => $id === 3 ? 5 * GIB : 0,
        ], $now);
    }
    $rows[] = health_row(['computer_name' => 'computer-05'], $now);
    return merge_registry($rows, [
        ['computer_name' => 'computer-01', 'description' => 'Temperature monitoring',
            'ip_address' => '192.0.2.11', 'username' => 'example', 'anydesk_address' => '123456789', 'anydesk_updated_ts' => $now - 18],
        ['computer_name' => 'computer-02', 'description' => 'Pressure monitoring',
            'ip_address' => '2001:db8::12', 'username' => 'Example User', 'anydesk_address' => '1234567890', 'anydesk_updated_ts' => $now - 32],
        ['computer_name' => 'computer-03', 'anydesk_address' => 'example@ad',
            'anydesk_updated_ts' => $now - 980],
    ], $now);
}

function demo_history(string $name, int $start, int $end, int $bucket): array {
    $row = null;
    foreach (demo_latest($end) as $candidate) if ($candidate['computer_name'] === $name) $row = $candidate;
    if ($row === null || $row['ts'] === null) return [];
    $points = [];
    for ($t = (int)floor($start / $bucket) * $bucket; $t <= $row['ts']; $t += $bucket) {
        $f = ($t - $start) / ($end - $start);
        if ($f > 0.36 && $f < 0.40) continue;
        $points[] = ['ts' => $t, 'cpu' => max(0, min(100, $row['cpu_percent'] + 8*sin($f*50))),
            'ram' => max(0, $row['memory_available_bytes']/GIB + (1-$f)*3 + 0.4*sin($f*32)),
            'disk' => $row['disk_free_bytes']/GIB + (1-$f)*15,
            'swap' => max(0, $row['swap_used_bytes']/GIB * $f)];
    }
    return $points;
}
