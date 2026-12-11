<?php
declare(strict_types=1);
require __DIR__ . '/../src/alert_runner.php';
require __DIR__ . '/../src/telegram.php';

function check(bool $ok, string $message): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

$credentialsPath = tempnam(sys_get_temp_dir(), 'ida-telegram-');
try {
    file_put_contents($credentialsPath, <<<'CREDENTIALS'
# Telegram bot credentials
TELEGRAM_BOT_TOKEN = "1234:fixture_bot_token"
TELEGRAM_CHAT_ID = "-1001234567890" # group chat
CREDENTIALS);
    check(read_telegram_credentials($credentialsPath) === [
        'token' => '1234:fixture_bot_token', 'chat' => '-1001234567890',
    ], 'Telegram credentials use quoted assignments');
    file_put_contents($credentialsPath, "TELEGRAM_BOT_TOKEN = os.getenv('TELEGRAM_BOT_TOKEN')\n");
    try {
        read_telegram_credentials($credentialsPath);
        check(false, 'reject Telegram credential expressions');
    } catch (SetupException $error) {
        check(str_contains($error->getMessage(), 'literal assignments'), 'Telegram assignment error');
    }
} finally {
    unlink($credentialsPath);
}

function trace(int $now, int $minutes, callable $measure): array {
    $samples = [];
    for ($minute = -$minutes; $minute <= 0; ++$minute) {
        $samples[] = array_replace([
            'computer_name' => 'example-daq',
            'ts' => $now + 60 * $minute, 'boot_ts' => $now - 3 * 86400,
            'disk_total_bytes' => 1024 * GIB, 'disk_free_bytes' => 300 * GIB,
            'memory_total_bytes' => 64 * GIB, 'memory_available_bytes' => 32 * GIB,
            'swap_used_bytes' => 0,
        ], $measure($minute));
    }
    return $samples;
}

$zone = new DateTimeZone('America/New_York');
$now = (new DateTimeImmutable('2026-03-06 15:00', $zone))->getTimestamp();
$staffedCheck = next_weekend_check($now, $zone);
check($staffedCheck === $now + 65 * 3600, 'Friday horizon includes the spring clock change');
check(next_weekend_check($now - 3 * 3600, $zone) === null, 'Friday horizon starts at 13:00');
check(next_weekend_check($staffedCheck - 1, $zone) === $staffedCheck &&
    next_weekend_check($staffedCheck, $zone) === null, 'Monday horizon ends at 09:00');

$linear = trace($now, 1470, static fn(int $m): array => ['disk_free_bytes' => (204.8 - $m * 102.4 / 1440) * GIB]);
$friday = array_column(capacity_alert_checks($linear, $now, $staffedCheck, false), null, 'metric')['disk'];
check($friday['level'] === FORECAST_ALERT && abs($friday['forecast']['rate'] - 4.2667) < 0.001 &&
    abs($friday['forecast']['crossing'] - ($now + 155925)) <= 1, 'Friday forecast reaches the 20 GiB reserve');
check(capacity_alert_checks($linear, $now, null, false)[1]['level'] === 0, 'Friday example is outside the normal horizon');
check(capacity_alert_checks(array_slice($linear, -400), $now, $staffedCheck, false)[1]['level'] === 0,
    'long forecast requires corroborating daily trend');
check(capacity_alert_checks(array_slice($linear, 0, -6), $now, $staffedCheck, false) === [],
    'stale samples do not produce observations');

$steady = trace($now, 1470, static fn(): array => ['disk_total_bytes' => 952 * GIB, 'disk_free_bytes' => 40 * GIB]);
check(capacity_alert_checks($steady, $now, $staffedCheck, false)[1]['level'] === 0,
    'low percentage with enough GiB is quiet');
$falling = trace($now, 420, static fn(int $m): array => ['disk_free_bytes' => (87 - 0.1 * $m) * GIB]);
check(capacity_alert_checks($falling, $now, null, false)[1]['level'] === FORECAST_ALERT,
    '87 GiB can alert when it will hit the reserve within 12 hours');
$step = trace($now, 1470, static fn(int $m): array => ['disk_free_bytes' => ($m < -90 ? 260 : 40) * GIB]);
check(capacity_alert_checks($step, $now, $staffedCheck, false)[1]['level'] === 0,
    'a one-off write followed by a plateau is quiet');
$cleaned = trace($now, 1470, static fn(int $m): array => ['disk_free_bytes' => (90 - 0.1 * $m + ($m >= -90 ? 10 : 0)) * GIB]);
check(capacity_alert_checks($cleaned, $now, $staffedCheck, false)[1]['level'] === 0,
    'a cleanup starts a new forecast window');
$resized = trace($now, 1470, static fn(int $m): array => [
    'disk_total_bytes' => ($m < -90 ? 1024 : 952) * GIB, 'disk_free_bytes' => (87 - 0.1 * $m) * GIB,
]);
check(capacity_alert_checks($resized, $now, $staffedCheck, false)[1]['level'] === 0,
    'forecast restarts after a capacity change');

$diskLow = trace($now, 2, static fn(): array => ['disk_free_bytes' => 20 * GIB]);
$urgent = capacity_alert_checks($diskLow, $now, null, false)[1];
check($urgent['level'] === URGENT_ALERT, 'three low disk readings are urgent');
check(capacity_alert_checks([$diskLow[0], $diskLow[2]], $now, null, false)[1]['level'] === 0,
    'a gap breaks the three-reading check');
$ramLow = trace($now, 10, static fn(int $m): array => [
    'memory_available_bytes' => GIB, 'swap_used_bytes' => ($m + 10) * GIB / 10,
]);
$ram = capacity_alert_checks($ramLow, $now, null, false)[0];
check($ram['level'] === URGENT_ALERT && $ram['swap_growth'] === (float)GIB, 'ten minutes of low RAM with swap context');
check(capacity_alert_checks(array_slice($ramLow, 1), $now, null, false)[0]['level'] === 0,
    'nine minutes of pressure are quiet');
for ($i = 5; $i < count($ramLow); ++$i) {
    $ramLow[$i]['boot_ts'] = $now - 300;
}
check(capacity_alert_checks($ramLow, $now, null, false)[0]['level'] === 0, 'a reboot breaks the RAM run');
$ramLeak = trace($now, 420, static fn(int $m): array => ['memory_available_bytes' => (2 - $m / 120) * GIB]);
check(capacity_alert_checks($ramLeak, $now, null, false)[0]['level'] === 0 &&
    capacity_alert_checks($ramLeak, $now, null, true)[0]['level'] === FORECAST_ALERT,
    'RAM forecasts are logged during validation');

$state = $attempts = [];
$recoveries = 0;
$path = tempnam(sys_get_temp_dir(), 'ida-alert-state-');
try {
    $save = static fn(array $incidents) => save_alert_state($path, $incidents);
    $recovered = static function () use (&$recoveries): void { ++$recoveries; };
    $send = static function (array $candidate, bool $escalation) use (&$attempts): ?int {
        $attempts[] = [$candidate['level'], $escalation];
        return count($attempts) === 1 ? 600 : null;
    };
    $tick = static function (array $candidate, int $at) use (&$state, $send, $save, $recovered): bool {
        return update_alert_incidents([$candidate], $state, $at, $send, $save, $recovered);
    };
    check(!$tick($friday, $now), 'failed delivery is reported');
    $state = read_alert_state($path);
    check($state['disk:example-daq']['sent'] === 0, 'failed delivery leaves incident unsent');
    $tick($friday, $now + 300);
    check(count($attempts) === 1, 'delivery backs off until the retry deadline');
    $tick($friday, $now + 600);
    $state = read_alert_state($path);
    $tick($friday, $now + 900);
    $tick($urgent, $now + 1200);
    $tick($urgent, $now + 1500);
    check($attempts === [[FORECAST_ALERT, false], [FORECAST_ALERT, false], [URGENT_ALERT, true]],
        'confirmed sends survive restart and escalate once');

    $healthy = array_replace($friday, ['level' => 0, 'recovering' => true]);
    $tick($healthy, $now + 1800);
    $tick($healthy, $now + 3600);
    check($recoveries === 0, 'missing checks interrupt the recovery period');
    for ($at = $now + 3900; $at <= $now + 5400; $at += 300) {
        $tick($healthy, $at);
    }
    check($recoveries === 1 && read_alert_state($path) === [], '30 minutes of recovery re-arms the incident');
    $tick($urgent, $now + 5700);
    check(end($attempts) === [URGENT_ALERT, false], 'a new incident can alert after recovery');
} finally {
    unlink($path);
}
echo "Alert tests passed\n";
