<?php
declare(strict_types=1);

const GIB = 1073741824;
const WINDOWS = ['1h' => [3600, 60], '24h' => [86400, 120], '7d' => [604800, 900], '30d' => [2592000, 3600]];

function settings(): array {
    $path = getenv('IDA_HEALTH_CONFIG') ?: '/etc/ida-computer-health/config.php';
    if (!is_file($path)) throw new RuntimeException('Configuration missing');
    $config = require $path;
    if (!is_array($config) || empty($config['dsn']) || empty($config['user'])) {
        throw new RuntimeException('Invalid database configuration');
    }
    return $config;
}

function database(array $config): PDO {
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

function latest(PDO $db, array $expected, int $now): array {
    $sql = <<<'SQL'
SELECT DISTINCT ON (computer_name) computer_name,
    EXTRACT(EPOCH FROM time) AS ts, EXTRACT(EPOCH FROM boot_time) AS boot_ts,
    cpu_percent, memory_total_bytes, memory_available_bytes, swap_total_bytes,
    swap_used_bytes, disk_total_bytes, disk_free_bytes
FROM public.computer_health
ORDER BY computer_name, time DESC
SQL;
    $rows = [];
    foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rows[$row['computer_name']] = health_row($row, $now);
    }
    foreach ($expected as $name) {
        if (is_string($name) && $name !== '' && !isset($rows[$name])) {
            $rows[$name] = health_row(['computer_name' => $name], $now);
        }
    }
    $rows = array_values($rows);
    usort($rows, fn($a, $b) => strnatcasecmp($a['computer_name'], $b['computer_name']));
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
