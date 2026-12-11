<?php
declare(strict_types=1);
require_once __DIR__ . '/health.php';

const ALERT_INTERVAL = 300;
const FORECAST_BUCKET = 1800;
const ALERT_LOOKBACK = 86400 + FORECAST_BUCKET;
const FORECAST_ALERT = 1;
const URGENT_ALERT = 2;

function next_weekend_check(int $now, DateTimeZone $zone): ?int {
    $local = (new DateTimeImmutable('@' . $now))->setTimezone($zone);
    $day = (int)$local->format('N');
    $hour = (int)$local->format('G');
    if (($day === 5 && $hour >= 13) || $day >= 6) {
        return $local->modify('next monday')->setTime(9, 0)->getTimestamp();
    }
    return $day === 1 && $hour < 9 ? $local->setTime(9, 0)->getTimestamp() : null;
}

// Return the first sample that confirms a low run with consecutive minute readings.
function sustained_low(array $samples, string $metric, array $current): ?array {
    $latest = $samples[array_key_last($samples)];
    $latestMinute = intdiv((int)$latest['ts'], 60);
    $previousMinute = $latestMinute;
    $boot = number($latest['boot_ts'] ?? null);
    for ($i = count($samples) - 1; $i >= 0; --$i) {
        $sample = $samples[$i];
        $minute = intdiv((int)$sample['ts'], 60);
        $reading = capacity_reading($sample, $metric);
        if ($previousMinute - $minute > 1 || $reading === null ||
            $reading['total'] !== $current['total'] || $reading['free'] > $current['reserve'] ||
            ($metric === 'ram' && number($sample['boot_ts'] ?? null) !== $boot)) {
            return null;
        }
        if ($metric === 'disk' ? $latestMinute - $minute >= 2 : $latest['ts'] - $sample['ts'] >= 600) {
            return $sample;
        }
        $previousMinute = $minute;
    }
    return null;
}

// Use completed buckets with at least 24 distinct reporting minutes.
function capacity_medians(array $samples, string $metric, array $current, int $end, int $hours): array {
    $latest = $samples[array_key_last($samples)];
    $boot = number($latest['boot_ts'] ?? null);
    if ($metric === 'ram' && $boot === null) {
        return [];
    }
    $minutes = [];
    $lowestSince = $current['free'];
    $cleanup = max(GIB, $current['reserve'] * 0.1);
    for ($i = count($samples) - 1; $i >= 0; --$i) {
        $sample = $samples[$i];
        $ts = (int)$sample['ts'];
        if ($ts < $end - $hours * 3600 || ($metric === 'ram' && number($sample['boot_ts'] ?? null) !== $boot)) {
            break;
        }
        $reading = capacity_reading($sample, $metric);
        if ($reading === null) {
            continue;
        }
        if ($reading['total'] !== $current['total'] || ($metric === 'disk' && $lowestSince - $reading['free'] >= $cleanup)) {
            break;
        }
        $lowestSince = min($lowestSince, $reading['free']);
        if ($ts < $end) {
            $bucket = intdiv($ts, FORECAST_BUCKET) * FORECAST_BUCKET;
            $minutes[$bucket][intdiv($ts, 60)] ??= $reading['free'] / GIB;
        }
    }
    $medians = [];
    foreach ($minutes as $bucket => $values) {
        $count = count($values);
        if ($count < 24) {
            continue;
        }
        sort($values, SORT_NUMERIC);
        $medians[$bucket] = ($values[intdiv($count - 1, 2)] + $values[intdiv($count, 2)]) / 2;
    }
    return $medians;
}

// Least-squares decline in GiB/hour. Centre time near the data for numerical stability.
function decline_rate(array $points): float {
    $origin = array_key_first($points);
    $sumX = $sumY = $sumXX = $sumXY = 0.0;
    foreach ($points as $ts => $free) {
        $hours = ($ts - $origin) / 3600;
        $sumX += $hours;
        $sumY += $free;
        $sumXX += $hours * $hours;
        $sumXY += $hours * $free;
    }
    $count = count($points);
    return ($sumX * $sumY - $count * $sumXY) / ($count * $sumXX - $sumX * $sumX);
}

function stable_decline(array $medians, int $end, int $hours, float $minDrop): ?float {
    $points = array_filter($medians, static fn(int $ts): bool => $ts >= $end - $hours * 3600, ARRAY_FILTER_USE_KEY);
    $midpoint = $end - $hours * 1800;
    $first = array_filter($points, static fn(int $ts): bool => $ts < $midpoint, ARRAY_FILTER_USE_KEY);
    $second = array_diff_key($points, $first);
    $minimum = (int)ceil(0.8 * $hours);
    if (count($first) < $minimum || count($second) < $minimum) {
        return null;
    }
    $rate = decline_rate($points);
    $rates = [$rate, decline_rate($first), decline_rate($second)];
    if (min($rates) <= 0 || max($rates) > 2 * min($rates) || $rate * $hours < $minDrop) {
        return null;
    }
    return $rate;
}

function reserve_forecast(array $samples, string $metric, array $current, int $now, ?int $staffedCheck): ?array {
    $normalHours = $metric === 'disk' ? 12 : 4;
    $normalDeadline = $now + $normalHours * 3600;
    $longHorizon = $staffedCheck !== null && $staffedCheck > $normalDeadline;
    $sampleTime = (int)$samples[array_key_last($samples)]['ts'];
    $end = intdiv($sampleTime, FORECAST_BUCKET) * FORECAST_BUCKET;
    $medians = capacity_medians($samples, $metric, $current, $end, $longHorizon ? 24 : 6);
    $minDrop = $metric === 'disk' ? 0.5 : 0.25;
    $rate = stable_decline($medians, $end, 6, $minDrop);
    if ($rate === null) {
        return null;
    }
    $aboveReserve = ($current['free'] - $current['reserve']) / GIB;
    $crossing = $sampleTime + (int)ceil(3600 * $aboveReserve / $rate);
    if ($crossing <= $normalDeadline) {
        return ['rate' => $rate, 'crossing' => $crossing, 'staffed_check' => null];
    }
    if ($longHorizon) {
        $longRate = stable_decline($medians, $end, 24, $minDrop);
        if ($longRate !== null && max($rate, $longRate) <= 2 * min($rate, $longRate)) {
            $rate = min($rate, $longRate);
            $crossing = $sampleTime + (int)ceil(3600 * $aboveReserve / $rate);
            if ($crossing <= $staffedCheck) {
                return ['rate' => $rate, 'crossing' => $crossing, 'staffed_check' => $staffedCheck];
            }
        }
    }
    return null;
}

// Samples arrive in time order, with the most recent sample last.
function capacity_alert_checks(array $samples, int $now, ?int $staffedCheck, bool $preview): array {
    if ($samples === []) {
        return [];
    }
    $latest = $samples[array_key_last($samples)];
    if ($latest['ts'] < $now - ALERT_INTERVAL || $latest['ts'] > $now) {
        return [];
    }
    $checks = [];
    foreach (array_keys(CAPACITY_METRICS) as $metric) {
        $current = capacity_reading($latest, $metric);
        if ($current === null) {
            continue;
        }
        $check = [
            'computer' => $latest['computer_name'], 'metric' => $metric, 'reading' => $current,
            'level' => 0, 'forecast' => null, 'swap_growth' => null,
            'sample_time' => (int)$latest['ts'],
        ];
        if ($current['free'] <= $current['reserve']) {
            $firstLow = sustained_low($samples, $metric, $current);
            if ($firstLow !== null) {
                $check['level'] = URGENT_ALERT;
                if ($metric === 'ram') {
                    $startSwap = number($firstLow['swap_used_bytes'] ?? null);
                    $latestSwap = number($latest['swap_used_bytes'] ?? null);
                    if ($startSwap !== null && $latestSwap !== null && $latestSwap > $startSwap) {
                        $check['swap_growth'] = $latestSwap - $startSwap;
                    }
                }
            }
        } elseif ($metric === 'disk' || $preview) {
            $forecast = reserve_forecast($samples, $metric, $current, $now, $staffedCheck);
            if ($forecast !== null) {
                $check['forecast'] = $forecast;
                $check['level'] = $metric === 'disk' && $forecast['crossing'] <= $now + 7200
                    ? URGENT_ALERT : FORECAST_ALERT;
            }
        }
        $check['recovering'] = $check['level'] === 0 && $current['free'] >= 1.2 * $current['reserve'];
        $checks[] = $check;
    }
    return $checks;
}

function alert_subject(array $check): string {
    $computer = preg_replace('/[[:cntrl:]]/', ' ', $check['computer']);
    return $computer . ' · ' . CAPACITY_METRICS[$check['metric']]['label'];
}

function alert_message(array $check, bool $escalation, DateTimeZone $zone, string $dashboardUrl): string {
    $disk = $check['metric'] === 'disk';
    $forecast = $check['forecast'];
    $reading = $check['reading'];
    $free = $reading['free'] / GIB;
    $reserve = $reading['reserve'] / GIB;
    $percentage = percent($reading['free'], $reading['total']);
    $headline = $escalation ? 'Urgent update · ' : '';
    $headline .= alert_subject($check);
    $headline .= $forecast === null ? ' critically low' : ($disk ? ' reserve forecast' : ' trial forecast');
    $message = [$headline, sprintf('%.2f GiB available (%.1f%%). Reserve %.2f GiB.', $free, $percentage, $reserve)];
    if ($forecast !== null) {
        $crossing = (new DateTimeImmutable('@' . $forecast['crossing']))->setTimezone($zone);
        $message[] = sprintf('Falling by %.2f GiB/hour. Estimated to reach the reserve by %s.',
            $forecast['rate'], $crossing->format('D j M H:i T'));
        if ($disk) {
            $full = $crossing->setTimestamp($forecast['crossing'] + (int)ceil(3600 * $reserve / $forecast['rate']));
            $message[] = 'Estimated full by ' . $full->format('D j M H:i T') . ' at this rate.';
        }
    }
    if ($disk) {
        $staffedCheck = $forecast['staffed_check'] ?? null;
        if ($staffedCheck !== null) {
            $hours = ($staffedCheck - $check['sample_time']) / 3600;
            $needed = max(1, ceil($hours * $forecast['rate'] - ($free - $reserve)));
            $message[] = sprintf('Free at least %.0f GiB now to reach the next staffed check. Allow extra margin.', $needed);
        } else {
            $message[] = 'Free or move data now.';
        }
    } elseif ($forecast === null) {
        if ($check['swap_growth'] !== null) {
            $message[] = sprintf('Swap use grew by %.2f GiB during the low-memory period.', $check['swap_growth'] / GIB);
        }
        $message[] = 'Check the DAQ and any processes using large amounts of memory now.';
    }
    if ($dashboardUrl !== '') {
        $message[] = $dashboardUrl;
    }
    return implode("\n", $message);
}
