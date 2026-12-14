<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/health.php';
require_once __DIR__ . '/../src/description_editor.php';
ini_set('display_errors', '0');

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; img-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
$demo = PHP_SAPI === 'cli-server' && getenv('IDA_HEALTH_DEMO') === '1';
// Local development uses loopback; web-server deployments require authentication.
if (!request_allowed(PHP_SAPI, $_SERVER)) {
    http_response_code(403); header('Content-Type: text/plain; charset=utf-8');
    exit('Local access or authentication required.');
}
// The PHP development server falls back to index.php for missing paths.
if (PHP_SAPI === 'cli-server' && !in_array(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), ['/', '/index.php'], true)) {
    http_response_code(404); exit;
}
if (($_GET['api'] ?? '') === 'description' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    handle_description_save($demo); exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405); header('Allow: GET'); exit;
}
if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    $api = $_GET['api'];
    $range = $_GET['range'] ?? '24h';
    $name = $_GET['computer'] ?? '';
    if (!in_array($api, ['overview', 'history'], true) ||
        ($api === 'history' && (!is_string($range) || !isset(WINDOWS[$range]) ||
         !is_string($name) || $name === '' || strlen($name) > 256 || strpos($name, "\0") !== false))) {
        http_response_code(400); echo json_encode(['error' => 'Invalid request.']); exit;
    }
    $now = time();
    try {
        $config = $demo ? [] : settings();
        $selected = $config['computers'] ?? [];
        if ($api === 'history' && $selected !== [] && !in_array($name, $selected, true)) {
            http_response_code(404); echo json_encode(['error' => 'Computer not in the dashboard selection.']); exit;
        }
        $db = $demo ? null : database($config);
        $zone = $demo ? 'UTC' : $db->query('SHOW timezone')->fetchColumn();
        if (!is_string($zone)) throw new RuntimeException('Invalid display timezone');
        new DateTimeZone($zone);
        if ($api === 'overview') {
            $rows = $demo ? demo_latest($now) : latest($db, [], $now);
            $warnings = [];
            if (!$demo) {
                [$registry, $registryWarning] = read_registry($db);
                $rows = select_computers(merge_registry($rows, $registry, $now), $selected, $now);
                [$overrides, $descriptionWarning] = read_description_overrides(dirname(__DIR__) . '/computer_descriptions.json');
                $rows = add_descriptions($rows, $overrides);
                $warnings = array_filter([$registryWarning, $descriptionWarning]);
            }
            $data = ['computers' => select_computers($rows, $selected, $now),
                'description_warning' => implode(' ', $warnings)];
        } else {
            [$duration, $bucket] = WINDOWS[$range];
            $start = $now - $duration;
            $data = ['start' => $start, 'end' => $now, 'bucket' => $bucket,
                'points' => $demo ? demo_history($name, $start, $now, $bucket) : history($db, $name, $start, $now, $bucket)];
        }
        if ($db) $db->commit();
        echo json_encode($data + ['server_time' => $now, 'timezone' => $zone, 'demo' => $demo], JSON_THROW_ON_ERROR);
    } catch (SetupException $error) {
        http_response_code(503); echo json_encode(['error' => $error->getMessage()]);
    } catch (Throwable $error) {
        // Never expose database error strings, connection details or credentials.
        error_log('Computer health API failed: ' . get_class($error));
        http_response_code(503); echo json_encode(['error' => 'Monitoring data unavailable. Check the database connection and computer_health table.']);
    }
    exit;
}
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>IDA Computer Health</title>
<link rel="stylesheet" href="style.css?v=<?= hash_file('sha256', __DIR__ . '/style.css') ?>">
<script src="app.js?v=<?= hash_file('sha256', __DIR__ . '/app.js') ?>" defer></script>
</head>
<body>
<main>
<header class="top">
  <div><div class="eyebrow">IDA / Infrastructure</div><h1>Computer health</h1><p>System resources and reporting status</p></div>
  <div class="refresh"><span id="updated" role="status">Loading…</span><button id="refresh" type="button">Refresh now</button></div>
</header>
<p id="demo" class="notice" hidden>Demo mode — synthetic measurements only.</p>
<p id="error" class="notice error" role="alert" hidden></p>
<section class="summary" aria-label="Computer status summary">
  <div><span>Reporting</span><strong id="reporting">—</strong></div>
  <div><span>Healthy</span><strong id="healthy">—</strong></div>
  <div><span>Warnings / critical</span><strong id="warnings">—</strong></div>
  <div><span>Not reporting</span><strong id="missing">—</strong></div>
</section>
<section class="panel">
  <div class="heading"><h2>Computers</h2><span>Updates every minute</span></div>
  <div class="table-wrap"><table>
    <thead><tr><th>Computer</th><th>IP address</th><th>AnyDesk</th><th>Status</th><th>CPU used</th><th>RAM available</th><th>Disk free</th><th>Swap used</th><th>Uptime</th><th>Last sample</th></tr></thead>
    <tbody id="computers"><tr><td colspan="10">Loading measurements…</td></tr></tbody>
  </table></div>
  <p class="footnote">RAM and disk: remaining capacity. Stale rows show the last known values.</p>
  <p id="description-warning" class="footnote" role="status" hidden></p>
</section>
<section class="panel" id="details">
  <div class="heading detail-head"><div><h2>History</h2><p id="history-note">Select a computer to explore its measurements.</p></div>
    <div class="controls"><label>Computer<select id="computer" disabled><option value="">Select a computer</option></select></label>
    <label>Time range<select id="range"><option value="1h">Last hour</option><option value="24h" selected>Last 24 hours</option><option value="7d">Last 7 days</option><option value="30d">Last 30 days</option></select></label></div>
  </div>
  <p id="history-error" class="notice error" role="alert" hidden></p>
  <div id="charts" class="charts"></div>
</section>
<footer>IDA Computer Health · System monitoring</footer>
<p id="copy-status" class="copy-status" role="status" aria-live="polite" aria-atomic="true"></p>
<dialog id="description-editor" class="description-editor" aria-labelledby="editor-title">
  <form id="description-form">
    <h2 id="editor-title">Edit computer description</h2>
    <p id="editor-computer" class="editor-computer"></p>
    <label for="editor-description">Description</label>
    <input id="editor-description" type="text" maxlength="250" autocomplete="off" placeholder="Enter a description" autofocus>
    <p id="editor-override" class="editor-note" hidden>A local JSON override is active. Saving changes the database description; the local override will still be displayed.</p>
    <p id="editor-error" class="editor-error" role="alert" hidden></p>
    <div class="editor-actions"><button id="editor-cancel" type="button">Cancel</button><button id="editor-save" type="submit">Save</button></div>
  </form>
</dialog>
</main>
</body>
</html>
