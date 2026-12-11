<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../src/alert_runner.php';
require_once __DIR__ . '/../src/telegram.php';

const ALERT_USAGE = "php bin/health_alerts.php [--dry-run | --send | --replay FROM UNTIL]\n"
    . "Replay dates use YYYY-MM-DD in the alert timezone. UNTIL is exclusive.\n";

function replay_date(string $value, DateTimeZone $zone): int {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);
    if ($date === false || $date->format('Y-m-d') !== $value) {
        throw new SetupException('Use YYYY-MM-DD for replay dates.');
    }
    return $date->getTimestamp();
}

function alert_log($stream, int $now, DateTimeZone $zone, string $event, string $message): void {
    $time = (new DateTimeImmutable('@' . $now))->setTimezone($zone)->format(DATE_ATOM);
    fwrite($stream, $time . ' ' . $event . ' ' . str_replace(["\r", "\n"], [' ', ' | '], $message) . "\n");
}

function run_health_alerts(array $args): int {
    $live = $args === ['--send'];
    $replay = count($args) === 3 && $args[0] === '--replay';
    if (!$live && !$replay && $args !== [] && $args !== ['--dry-run']) {
        fwrite($args === ['--help'] ? STDOUT : STDERR, ALERT_USAGE);
        return $args === ['--help'] ? 0 : 2;
    }
    $config = settings();
    $zone = is_string($config['alert_timezone']) ? timezone_open($config['alert_timezone']) : false;
    if ($zone === false) {
        throw new SetupException('Set a valid alert_timezone in config.local.php.');
    }
    $url = $config['alert_dashboard_url'];
    if ($url !== '' && (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL) ||
        !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true))) {
        throw new SetupException('Set alert_dashboard_url to a web URL or an empty string.');
    }
    $root = dirname(__DIR__);
    $credentials = null;
    if ($live) {
        if (!function_exists('curl_init')) {
            throw new SetupException('Telegram delivery requires PHP cURL. Install php-curl.');
        }
        $credentials = read_telegram_credentials($root . '/telegram_credentials.py');
    }
    $state = [];
    $statePath = null;
    $lock = null;
    if (!$replay) {
        umask(0077);
        $directory = $root . '/.alert-state';
        if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
            throw new SetupException('Cannot create .alert-state in the repository root.');
        }
        $statePath = $directory . ($live ? '/live.json' : '/dry-run.json');
        $lock = @fopen($statePath . '.lock', 'c');
        if ($lock === false) {
            throw new SetupException('Cannot open alert incident lock.');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($lock);
            if ($wouldBlock) {
                return 0;
            }
            throw new SetupException('Cannot lock alert incident state.');
        }
    }
    try {
        if ($statePath !== null) {
            $state = read_alert_state($statePath);
        }
        $save = static function (array $incidents) use ($statePath): void {
            if ($statePath !== null) {
                save_alert_state($statePath, $incidents);
            }
        };
        $simulated = $trialForecasts = 0;
        $deliver = static function (array $check, bool $escalation, int $now) use (
            $zone, $url, $credentials, $replay, &$simulated, &$trialForecasts
        ): ?int {
            $message = alert_message($check, $escalation, $zone, $url);
            if ($credentials === null) {
                if ($check['metric'] === 'ram' && $check['forecast'] !== null) {
                    ++$trialForecasts;
                } else {
                    ++$simulated;
                }
                alert_log(STDOUT, $now, $zone, $replay ? 'REPLAY' : 'DRY RUN', $message);
                return null;
            }
            $result = send_telegram_alert($credentials, $message);
            if ($result['error'] !== null) {
                alert_log(STDERR, $now, $zone, 'Telegram delivery failed', alert_subject($check) . ' · ' . $result['error']);
                return $result['retry_after'];
            }
            alert_log(STDOUT, $now, $zone, 'SENT', $message);
            return null;
        };
        $recovered = static function (array $check, int $now) use ($zone): void {
            alert_log(STDOUT, $now, $zone, 'RECOVERED', alert_subject($check));
        };
        $evaluate = static function (array $history, int $now) use ($zone, $live, &$state, $deliver, $save, $recovered): array {
            $staffedCheck = next_weekend_check($now, $zone);
            $ok = true;
            $reporting = 0;
            foreach ($history as $samples) {
                $checks = capacity_alert_checks($samples, $now, $staffedCheck, !$live);
                if ($checks !== []) {
                    ++$reporting;
                    if (!update_alert_incidents($checks, $state, $now, $deliver, $save, $recovered)) {
                        $ok = false;
                    }
                }
            }
            return [$ok, $reporting];
        };
        if ($replay) {
            $from = replay_date($args[1], $zone);
            $until = replay_date($args[2], $zone);
            if ($until <= $from) {
                throw new SetupException('Replay UNTIL must be after FROM.');
            }
            $checks = replay_alerts($config, $from, $until, $evaluate);
            fwrite(STDOUT, "Replay complete. $simulated simulated alerts and $trialForecasts trial RAM forecasts.\n");
            fwrite(STDOUT, "$checks computer checks with fresh capacity measurements.\n");
            return 0;
        }
        $now = time();
        [$ok, $reporting] = $evaluate(read_alert_samples($config, $now - ALERT_LOOKBACK, $now), $now);
        if (!$live) {
            alert_log(STDOUT, $now, $zone, 'DRY RUN', "Checked $reporting computers with fresh capacity measurements.");
        }
        return $ok ? 0 : 1;
    } finally {
        if (is_resource($lock)) {
            fclose($lock);
        }
    }
}

try {
    exit(run_health_alerts(array_slice($argv, 1)));
} catch (SetupException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Health alert job failed (' . get_class($error) . "). Check database access and local state.\n");
}
exit(1);
