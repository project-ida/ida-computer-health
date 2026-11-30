<?php
declare(strict_types=1);

const GIB = 1073741824;
const WINDOWS = ['1h' => [3600, 60], '24h' => [86400, 120], '7d' => [604800, 900], '30d' => [2592000, 3600]];

class SetupException extends RuntimeException {}

// Read literal assignments in the shared Python credentials format without executing code.
function read_credentials(string $path): array {
    $lines = @file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        throw new SetupException('Cannot read psql_credentials.py. Place it in the repository root.');
    }
    $keys = ['PGHOST', 'PGPORT', 'PGDATABASE', 'PGUSER', 'PGPASSWORD'];
    $pattern = <<<'REGEX'
~^\s*(PGHOST|PGPORT|PGDATABASE|PGUSER|PGPASSWORD)\s*=\s*(?:"((?:[^"\\]|\\.)*)"|'((?:[^'\\]|\\.)*)'|([0-9]+))\s*(?:\#.*)?$~D
REGEX;
    $values = [];
    foreach ($lines as $line) {
        if (!preg_match('/^\s*(PGHOST|PGPORT|PGDATABASE|PGUSER|PGPASSWORD)\b/', $line)) continue;
        if (!preg_match($pattern, $line, $m, PREG_UNMATCHED_AS_NULL)) {
            throw new SetupException('Use literal assignments in psql_credentials.py (quoted strings and an integer port).');
        }
        if ($m[4] !== null) {
            if ($m[1] !== 'PGPORT') throw new SetupException('Quote string values in psql_credentials.py.');
            $value = $m[4];
        } else {
            $value = preg_replace_callback('/\\\\(.)/s', static function ($escape) {
                return match ($escape[1]) {
                    '\\' => '\\', '"' => '"', "'" => "'",
                    'n' => "\n", 'r' => "\r", 't' => "\t",
                    'a' => "\x07", 'b' => "\x08", 'f' => "\x0c", 'v' => "\x0b",
                    'x', 'u', 'U', 'N', '0', '1', '2', '3', '4', '5', '6', '7' =>
                        throw new SetupException('Use ordinary quoted strings in psql_credentials.py, not numeric or Unicode escapes.'),
                    default => $escape[0],
                };
            }, $m[2] ?? $m[3]);
        }
        $values[$m[1]] = $value;
    }
    foreach ($keys as $key) {
        if (!array_key_exists($key, $values) || ($key !== 'PGPASSWORD' && $values[$key] === '') ||
            str_contains($values[$key], "\0")) {
            throw new SetupException("Missing or invalid $key in psql_credentials.py.");
        }
    }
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
    return $config;
}

function request_allowed(string $sapi, array $server): bool {
    if ($sapi !== 'cli-server') return !empty($server['REMOTE_USER']);
    // Do not trust forwarded headers; reject non-loopback clients and DNS rebinding.
    return in_array($server['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) &&
        preg_match('/^(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]+)?$/iD', $server['HTTP_HOST'] ?? '') === 1;
}

function database(array $config): PDO {
    if (!in_array('pgsql', PDO::getAvailableDrivers(), true)) {
        throw new SetupException('The PDO PostgreSQL driver is missing. Install php-pgsql.');
    }
    $db = new PDO($config['dsn'], $config['user'], $config['password'] ?? '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $db->beginTransaction();
    $db->exec("SET TRANSACTION READ ONLY");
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

function health_row(array $row, int $now): array {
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
    $reasons = [];
    if ($age === null) { $status = 'missing'; $reasons[] = 'No measurements'; }
    elseif ($age > 300) { $status = 'missing'; $reasons[] = 'Not reporting for over 5 min'; }
    elseif ($age < -120) { $status = 'warning'; $reasons[] = 'Computer clock appears ahead'; }
    else {
        $status = 'healthy';
        foreach ([['RAM', $ram, 10, 5], ['Disk', $disk, 15, 5]] as [$label, $value, $warn, $critical]) {
            if ($value === null || $value < 0 || $value > 100) {
                if ($status === 'healthy') $status = 'warning';
                $reasons[] = "$label data unavailable";
            } elseif ($value <= $critical) {
                $status = 'critical'; $reasons[] = "$label space critically low";
            } elseif ($value <= $warn) {
                if ($status === 'healthy') $status = 'warning';
                $reasons[] = "$label space low";
            }
        }
    }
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

// A missing file is an empty description map. Never rewrite malformed JSON.
function read_descriptions(string $path): array {
    clearstatcache(true, $path);
    if (!file_exists($path) && !is_link($path)) return [new stdClass(), null];
    $raw = @file_get_contents($path);
    if ($raw === false) throw new RuntimeException('Cannot read computer_descriptions.json.');
    try {
        $map = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new RuntimeException('Invalid JSON in computer_descriptions.json.');
    }
    if (!$map instanceof stdClass) {
        throw new RuntimeException('computer_descriptions.json must be an object mapping computer names to strings.');
    }
    foreach ($map as $description) {
        if (!is_string($description)) {
            throw new RuntimeException('All computer descriptions must be strings.');
        }
    }
    return [$map, $raw];
}

// Synchronise only missing keys. Retain descriptions for computers no longer reporting.
// Failure to read or write the optional file must not prevent monitoring.
function sync_descriptions(string $path, array $names): array {
    $map = new stdClass();
    $lock = null;
    $temp = null;
    try {
        [$map, $raw] = read_descriptions($path);
        $needsWrite = $raw === null;
        foreach ($names as $name) {
            if (!property_exists($map, $name)) $needsWrite = true;
        }
        if (!$needsWrite) return [$map, null];

        // Serialise dashboard writers; use a separate lock because the JSON is replaced atomically.
        $lock = @fopen($path . '.lock', 'c');
        if ($lock === false) throw new RuntimeException('Cannot update computer_descriptions.json. Check directory permissions.');
        if (!flock($lock, LOCK_EX | LOCK_NB)) return [$map, null];
        // Re-read after locking so a concurrent request or completed manual edit is preserved.
        [$map, $raw] = read_descriptions($path);
        $changed = $raw === null;
        foreach ($names as $name) {
            if (!property_exists($map, $name)) {
                $map->{$name} = '';
                $changed = true;
            }
        }
        if (!$changed) return [$map, null];
        $json = json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $temp = @tempnam(dirname($path), '.computer-descriptions-');
        if ($temp === false || dirname($temp) !== dirname($path) ||
            @file_put_contents($temp, $json) !== strlen($json)) {
            throw new RuntimeException('Cannot update computer_descriptions.json. Check directory permissions.');
        }
        // If an editor saved during this update, defer the merge to the next refresh.
        [$current, $currentRaw] = read_descriptions($path);
        if ($currentRaw !== $raw) return [$current, null];
        if (!@rename($temp, $path)) {
            throw new RuntimeException('Cannot update computer_descriptions.json. Check directory permissions.');
        }
        $temp = null;
        return [$map, null];
    } catch (Throwable $error) {
        return [$map, $error instanceof JsonException ? 'Cannot encode computer descriptions.' :
            ($error instanceof RuntimeException ? $error->getMessage() : 'Computer descriptions unavailable.')];
    } finally {
        if (is_string($temp)) @unlink($temp);
        if (is_resource($lock)) fclose($lock);
    }
}

function add_descriptions(array $rows, stdClass $map): array {
    foreach ($rows as &$row) {
        $row['description'] = $map->{$row['computer_name']} ?? '';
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
              [3, 0.04, 0.45, 84, 45], [4, 0.65, 0.54, 9, 980]] as [$id, $ram, $disk, $cpu, $age]) {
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
    return $rows;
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
