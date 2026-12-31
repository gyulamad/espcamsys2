<?php
// recording-schedule.php — the dashboard's proxy for the per-camera recording
// OFF scheduler. The schedule lives on the relay (server.js keeps it in
// recording-schedule.json and applies it: at the hour:minute of a window the
// camera's recording is switched OFF for the entry's minutes, and a hand ON
// during a running window cancels that window for today — the same control
// path as the recording switch, of which the scheduler is a timed brother).
// The settings page reads and writes it through here, so the browser never
// sees the control key, like with recording-switch.php.
//
//   GET  recording-schedule.php
//        -> { ok, cameras: { <camera id>: [ { h, m, minutes }, ... ] }, scheduleConfigured }
//   POST recording-schedule.php     body: { "cam": "cam1", "entries": [ { "h": 8, "m": 30, "minutes": 720 } ] }
//        -> { ok, camera, entries }   (an empty entries list removes the camera's schedule)
//
// The hour and minute are the relay's local wall clock (the operator's). The
// values are checked twice: here (CamLogic::buildScheduleRequest, unit tested
// in tests/php/test_logic.php) and again on the relay before anything is
// stored — a wrong value must not be able to do the opposite of what was
// asked. `minutes` has no 0/"forever": a window without an end is exactly
// what the scheduler exists to prevent.
//
// Protected like recording-switch.php, in layers:
//   1. the dashboard login (auth.php) — as every page;
//   2. the custom X-Requested-With header the dashboard's own script sends;
//   3. the relay's CONTROL key (relay_control_key in config.php), added here —
//      the browser never sees it.
require_once __DIR__ . '/auth.php';      // dashboard login; also defines $config
require_once __DIR__ . '/cameras.php';
require_once __DIR__ . '/lib/Logic.php';
require_once __DIR__ . '/relay.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$method = $_SERVER['REQUEST_METHOD'];
if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    json_fail(405, 'GET or POST only');
}
if (!CamLogic::isDashboardMutationAllowed($_SERVER)) {
    json_fail(403, 'This request must come from the dashboard page itself');
}

$controlKey = (string) ($config['relay_control_key'] ?? '');
if ($controlKey === '') {
    json_fail(503, 'The recording scheduler is not set up: add relay_control_key to config.php (and the same value as controlKey in the relay config) — see "Switching recording ON / OFF" in MANUAL.md');
}
if (empty($cameras)) {
    json_fail(404, 'No cameras configured');
}
$actor = CamLogic::buildActor((string) ($_SERVER['PHP_AUTH_USER'] ?? ''), (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
$headers = CamLogic::buildControlHeaders($controlKey, $actor);
$jsonHeaders = CamLogic::buildControlHeaders($controlKey, $actor, true);
if ($headers === null || $jsonHeaders === null) {
    json_fail(500, 'relay_control_key in config.php contains a line break');
}

// Settings are relay-wide (not per camera), so — like settings.php — one
// request to the relay covers everything, using the first camera's relay URL.
$relayBase = rtrim((string) ($cameras[0]['url'] ?? ''), '/');

if ($method === 'GET') {
    relay_proxy_json($relayBase . '/recording/schedule', 'GET', 5, $headers, 'Could not reach the relay');
    exit;
}

// ── POST: replace one camera's schedule ──
$parsed = camdash_read_json_input(16384);   // 16 KB cap (review PHP-H1)
if (isset($parsed['error'])) {
    json_fail($parsed['status'], $parsed['error']);
}
$input = $parsed['input'];
if (!is_array($input)) {
    json_fail(400, 'send { "cam": "...", "entries": [ { "h": 8, "m": 30, "minutes": 720 } ] }');
}
$r = CamLogic::buildScheduleRequest($input, $cameras);
if (!$r['ok']) {
    json_fail($r['status'], $r['error']);
}

[$body, $resp] = relay_fetch($r['url'], 'POST', 6, $jsonHeaders, json_encode($r['body']));
if ($body === false) {
    json_fail(502, 'Could not reach the relay — the schedule was not saved');
}
$status = CamLogic::extractStatusCode($resp) ?? 200;
$j = json_decode($body, true);
if ($status !== 200 || !is_array($j) || empty($j['ok'])) {
    http_response_code($status === 200 ? 502 : $status);
    echo json_encode(['error' => is_array($j) && isset($j['error']) ? $j['error'] : 'The relay refused the schedule']);
    exit;
}
echo json_encode(['ok' => true, 'camera' => (string) $r['camera'], 'entries' => $j['entries'] ?? $r['entries']]);
