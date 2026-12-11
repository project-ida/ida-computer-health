<?php
declare(strict_types=1);
require_once __DIR__ . '/alerts.php';

function read_alert_samples(array $config, int $from, int $through): array {
    $db = database($config);
    $sql = <<<'SQL'
SELECT computer_name, EXTRACT(EPOCH FROM time) AS ts, EXTRACT(EPOCH FROM boot_time) AS boot_ts,
    disk_free_bytes, disk_total_bytes, memory_available_bytes, memory_total_bytes, swap_used_bytes
FROM public.computer_health
WHERE time >= to_timestamp(?) AND time <= to_timestamp(?)
SQL;
    $names = array_values(array_unique($config['computers']));
    if ($names !== []) {
        $sql .= ' AND computer_name IN (' . implode(', ', array_fill(0, count($names), '?')) . ')';
    }
    $query = $db->prepare($sql . ' ORDER BY computer_name, time');
    $query->execute([$from, $through, ...$names]);
    $samples = [];
    while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
        $samples[$row['computer_name']][] = $row;
    }
    $db->commit();
    return $samples;
}

function replay_alerts(array $config, int $from, int $until, callable $evaluate): int {
    $checks = 0;
    // Read a day's ticks plus the forecast lookback to bound memory use.
    for ($chunk = $from; $chunk < $until; $chunk += 86400) {
        $end = min($until, $chunk + 86400);
        $history = read_alert_samples($config, $chunk - ALERT_LOOKBACK, $end);
        $starts = $ends = array_fill_keys(array_keys($history), 0);
        for ($now = $chunk; $now < $end; $now += ALERT_INTERVAL) {
            $windows = [];
            foreach ($history as $computer => $samples) {
                $size = count($samples);
                $last = $ends[$computer];
                while ($last < $size && $samples[$last]['ts'] <= $now) {
                    ++$last;
                }
                $ends[$computer] = $last;
                if ($last === 0 || $samples[$last - 1]['ts'] < $now - ALERT_INTERVAL) {
                    continue;
                }
                $first = $starts[$computer];
                while ($samples[$first]['ts'] < $now - ALERT_LOOKBACK) {
                    ++$first;
                }
                $starts[$computer] = $first;
                $windows[$computer] = array_slice($samples, $first, $last - $first);
            }
            [, $reporting] = $evaluate($windows, $now);
            $checks += $reporting;
        }
    }
    return $checks;
}

function read_alert_state(string $path): array {
    if (!file_exists($path) && !is_link($path)) {
        return [];
    }
    $raw = @file_get_contents($path);
    $state = $raw === false ? null : json_decode($raw, true);
    if (!is_array($state) || ($state !== [] && array_is_list($state))) {
        throw new SetupException('Cannot read alert incident state.');
    }
    foreach ($state as $incident) {
        if (!is_array($incident) || !in_array($incident['sent'] ?? null, [0, FORECAST_ALERT, URGENT_ALERT], true) ||
            !is_int($incident['attempts'] ?? null) || $incident['attempts'] < 0 || $incident['attempts'] > 5 ||
            !is_int($incident['retry_at'] ?? null) || !is_int($incident['last_check'] ?? null) ||
            !array_key_exists('clear_since', $incident) ||
            ($incident['clear_since'] !== null && !is_int($incident['clear_since']))) {
            throw new SetupException('Invalid alert incident state.');
        }
    }
    return $state;
}

function save_alert_state(string $path, array $state): void {
    $json = json_encode($state, JSON_THROW_ON_ERROR);
    $temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
    try {
        if (@file_put_contents($temporary, $json) !== strlen($json) || !@rename($temporary, $path)) {
            throw new SetupException('Cannot write alert incident state.');
        }
    } finally {
        if (is_file($temporary)) {
            @unlink($temporary);
        }
    }
}

// The delivery callback returns null on acceptance or a minimum retry delay on failure.
function update_alert_incidents(
    array $checks, array &$state, int $now, callable $deliver, callable $save, callable $recovered
): bool {
    $ok = true;
    foreach ($checks as $check) {
        $key = $check['metric'] . ':' . $check['computer'];
        $previous = $state[$key] ?? null;
        $level = $check['level'];
        if ($previous === null && $level === 0) {
            continue;
        }
        $incident = $previous ?? ['sent' => 0, 'attempts' => 0, 'retry_at' => 0, 'last_check' => 0, 'clear_since' => null];
        if ($check['recovering']) {
            if ($incident['clear_since'] === null || $now - $incident['last_check'] > ALERT_INTERVAL + 60 ||
                $now < $incident['last_check']) {
                $incident['clear_since'] = $now;
            }
            if ($now - $incident['clear_since'] >= 1800) {
                unset($state[$key]);
                $save($state);
                $recovered($check, $now);
                continue;
            }
            $incident['last_check'] = $now;
        } else {
            $incident['clear_since'] = null;
        }
        if ($level <= $incident['sent'] || $now < $incident['retry_at']) {
            if ($incident !== $previous) {
                $state[$key] = $incident;
                $save($state);
            }
            continue;
        }

        // Persist a retry deadline before sending so an interrupted run can resume.
        $incident['attempts'] = min(5, $incident['attempts'] + 1);
        $incident['retry_at'] = $now + min(3600, ALERT_INTERVAL * 2 ** ($incident['attempts'] - 1));
        $state[$key] = $incident;
        $save($state);
        $retryAfter = $deliver($check, $incident['sent'] > 0, $now);
        if ($retryAfter === null) {
            $incident['sent'] = $level;
            $incident['attempts'] = 0;
            $incident['retry_at'] = 0;
        } else {
            $incident['retry_at'] = max($incident['retry_at'], $now + $retryAfter);
            $ok = false;
        }
        if ($state[$key] !== $incident) {
            $state[$key] = $incident;
            $save($state);
        }
    }
    return $ok;
}
