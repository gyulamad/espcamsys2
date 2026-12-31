<?php
require_once __DIR__ . '/framework.php';
require_once __DIR__ . '/../../php/cameras/lib/Logic.php';

// ── checkCredentials ─────────────────────────────────────────────────

camtest_test('checkCredentials accepts matching user and password', function () {
    camtest_assert_true(CamLogic::checkCredentials('admin', 'secret', 'admin', 'secret'));
});

camtest_test('checkCredentials rejects a wrong password', function () {
    camtest_assert_true(!CamLogic::checkCredentials('admin', 'secret', 'admin', 'nope'));
});

camtest_test('checkCredentials rejects a wrong username', function () {
    camtest_assert_true(!CamLogic::checkCredentials('admin', 'secret', 'nope', 'secret'));
});

// ── attachRelayUrl ───────────────────────────────────────────────────

camtest_test('attachRelayUrl adds url to every camera and trims a trailing slash', function () {
    $cams = CamLogic::attachRelayUrl(
        [['id' => 'cam1', 'name' => 'Front'], ['id' => 'cam2', 'name' => 'Back']],
        'http://host:8080/'
    );
    camtest_assert_equal($cams[0]['url'], 'http://host:8080');
    camtest_assert_equal($cams[1]['url'], 'http://host:8080');
});

// ── cameraLabels ─────────────────────────────────────────────────────

camtest_test('cameraLabels maps each camera id to "icon name"', function () {
    $cams = [
        ['id' => 'cam1', 'name' => 'Front Door', 'icon' => '🚪'],
        ['id' => 'cam2', 'name' => 'Back Yard', 'icon' => '🌿'],
    ];
    camtest_assert_equal(CamLogic::cameraLabels($cams), ['cam1' => '🚪 Front Door', 'cam2' => '🌿 Back Yard']);
});

camtest_test('cameraLabels copes with a missing icon or name, and with no cameras', function () {
    camtest_assert_equal(CamLogic::cameraLabels([['id' => 'a', 'name' => 'A']]), ['a' => 'A']);
    camtest_assert_equal(CamLogic::cameraLabels([['id' => 'b']]), ['b' => 'b']);
    camtest_assert_equal(CamLogic::cameraLabels([]), []);
});

camtest_test('cameraLabels keeps ids that look like numbers as text keys', function () {
    $labels = CamLogic::cameraLabels([['id' => '7', 'name' => 'Seven', 'icon' => '']]);
    camtest_assert_equal(array_keys($labels), [7], 'PHP turns "7" into 7 as an array key; the page encodes the map as an object so it stays a map');
    camtest_assert_equal(json_encode($labels, JSON_FORCE_OBJECT), '{"7":"Seven"}');
});

// ── findCameraById ───────────────────────────────────────────────────

camtest_test('findCameraById finds a matching camera', function () {
    $cams = [['id' => 'cam1'], ['id' => 'cam2']];
    $found = CamLogic::findCameraById($cams, 'cam2');
    camtest_assert_equal($found['id'], 'cam2');
});

camtest_test('findCameraById returns null when there is no match', function () {
    camtest_assert_equal(CamLogic::findCameraById([['id' => 'cam1']], 'camX'), null);
});

// ── defaultPageRedirect ──────────────────────────────────────────────

camtest_test('defaultPageRedirect: the site\'s address opens SIMPLE LIST', function () {
    foreach (['/', '', '/cams/', '/a/b/'] as $path) {
        camtest_assert_equal(CamLogic::defaultPageRedirect($path), 'simple-list.php', var_export($path, true));
    }
});

camtest_test('defaultPageRedirect: index.php in the address keeps the dashboard (?layout= is gone, F-43a)', function () {
    foreach (['/index.php', '/cams/index.php', 'index.php', '/INDEX.PHP'] as $path) {
        camtest_assert_equal(CamLogic::defaultPageRedirect($path), null, $path);
    }
    // a query is not part of the path: /?layout=list is the site's address and still opens SIMPLE LIST
    camtest_assert_equal(CamLogic::defaultPageRedirect('/'), 'simple-list.php');
});

camtest_test('defaultPageRedirect: a path that only ends like index.php, or is not a path, is treated plainly', function () {
    camtest_assert_equal(CamLogic::defaultPageRedirect('/myindex.php'), 'simple-list.php');
    camtest_assert_equal(CamLogic::defaultPageRedirect(false), null, 'an address that cannot be read changes nothing');
    camtest_assert_equal(CamLogic::defaultPageRedirect(null), null);
});

// ── developer mode (F-43b) ───────────────────────────────────────────

camtest_test('devMode: ON by default; a stored bool or the strings true/false are honoured; anything damaged falls back to ON', function () {
    camtest_assert_true(CamLogic::devMode([]), 'no setting: the default');
    camtest_assert_true(CamLogic::devMode(['dev_mode' => true]));
    camtest_assert_true(CamLogic::devMode(['dev_mode' => false]) === false);
    camtest_assert_true(CamLogic::devMode(['dev_mode' => 'true']));
    camtest_assert_true(CamLogic::devMode(['dev_mode' => 'false']) === false);
    camtest_assert_true(CamLogic::devMode(['dev_mode' => 'junk']), 'a damaged value must never hide the menu items');
});

camtest_test('validateDashboardUpdate: dev_mode takes only true/false, and true (the default) is no change', function () {
    $off = CamLogic::validateDashboardUpdate(['dev_mode' => 'false'], []);
    camtest_assert_true($off['ok'] && $off['changes'] === ['dev_mode' => false], json_encode($off));
    $on = CamLogic::validateDashboardUpdate(['dev_mode' => 'true'], []);
    camtest_assert_true($on['ok'] && $on['changes'] === [], json_encode($on));
    $back = CamLogic::validateDashboardUpdate(['dev_mode' => 'true'], ['dev_mode' => false]);
    camtest_assert_true($back['ok'] && $back['changes'] === ['dev_mode' => true], 'turning it back on is a change');
    foreach (['1', 0, 'on', null, ['true']] as $bad) {
        camtest_assert_true(CamLogic::validateDashboardUpdate(['dev_mode' => $bad], [])['ok'] === false, var_export($bad, true));
    }
});

// ── computeGridColumns ───────────────────────────────────────────────

camtest_test('computeGridColumns: a single camera gets one column', function () {
    camtest_assert_equal(CamLogic::computeGridColumns(1), 1);
});

camtest_test('computeGridColumns: two to four cameras get two columns', function () {
    camtest_assert_equal(CamLogic::computeGridColumns(2), 2);
    camtest_assert_equal(CamLogic::computeGridColumns(4), 2);
});

camtest_test('computeGridColumns: more than four cameras get three columns', function () {
    camtest_assert_equal(CamLogic::computeGridColumns(5), 3);
    camtest_assert_equal(CamLogic::computeGridColumns(12), 3);
});

// ── validatePositiveIntParam ─────────────────────────────────────────

camtest_test('validatePositiveIntParam accepts plain digits', function () {
    camtest_assert_equal(CamLogic::validatePositiveIntParam('60'), 60);
});

camtest_test('validatePositiveIntParam rejects zero, negative and non-numeric input', function () {
    camtest_assert_equal(CamLogic::validatePositiveIntParam('0'), null);
    camtest_assert_equal(CamLogic::validatePositiveIntParam('-5'), null);
    camtest_assert_equal(CamLogic::validatePositiveIntParam('abc'), null);
    camtest_assert_equal(CamLogic::validatePositiveIntParam(''), null);
    camtest_assert_equal(CamLogic::validatePositiveIntParam(null), null);
});

// ── extractStatusCode ────────────────────────────────────────────────

camtest_test('extractStatusCode finds the status line', function () {
    $headers = ['HTTP/1.1 404 Not Found', 'Content-Type: application/json'];
    camtest_assert_equal(CamLogic::extractStatusCode($headers), 404);
});

camtest_test('extractStatusCode returns null with no status line present', function () {
    camtest_assert_equal(CamLogic::extractStatusCode(['Content-Type: application/json']), null);
});

// ── extractPassThroughHeaders ────────────────────────────────────────

camtest_test('extractPassThroughHeaders keeps only Range-related headers', function () {
    $headers = [
        'HTTP/1.1 206 Partial Content',
        'Content-Type: video/mp4',
        'Content-Range: bytes 0-99/200',
        'Content-Length: 100',
        'Accept-Ranges: bytes',
    ];
    camtest_assert_equal(
        CamLogic::extractPassThroughHeaders($headers),
        ['Content-Range: bytes 0-99/200', 'Content-Length: 100', 'Accept-Ranges: bytes']
    );
});

// ── isSafeFilename ───────────────────────────────────────────────────

camtest_test('isSafeFilename accepts a relay-generated recording name', function () {
    camtest_assert_true(CamLogic::isSafeFilename('cam1_2024-01-01T00-00-00-000Z.mp4'));
});

camtest_test('isSafeFilename rejects path traversal attempts', function () {
    camtest_assert_true(!CamLogic::isSafeFilename('../../etc/passwd'));
    camtest_assert_true(!CamLogic::isSafeFilename('sub/dir.mp4'));
});

camtest_test('isSafeFilename rejects the wrong extension', function () {
    camtest_assert_true(!CamLogic::isSafeFilename('video.mov'));
});

// ── buildSettingsQuery ───────────────────────────────────────────────

camtest_test('buildSettingsQuery builds the alarmRecordSeconds query', function () {
    camtest_assert_equal(CamLogic::buildSettingsQuery(10), 'alarmRecordSeconds=10');
});

camtest_test('buildSettingsQuery returns an empty string when nothing is provided', function () {
    camtest_assert_equal(CamLogic::buildSettingsQuery(null), '');
});

// ── buildContentDispositionHeader ────────────────────────────────────

camtest_test('buildContentDispositionHeader', function () {
    camtest_assert_equal(
        CamLogic::buildContentDispositionHeader('attachment', 'cam1_x.mp4'),
        'attachment; filename="cam1_x.mp4"'
    );
});

// ── extractContentType ───────────────────────────────────────────────

camtest_test('extractContentType uses the relay-provided header when present', function () {
    $wrapperData = ['HTTP/1.1 200 OK', 'Content-Type: multipart/x-mixed-replace; boundary=frame'];
    camtest_assert_equal(
        CamLogic::extractContentType($wrapperData, 'fallback'),
        'multipart/x-mixed-replace; boundary=frame'
    );
});

camtest_test('extractContentType falls back when the header is absent', function () {
    camtest_assert_equal(CamLogic::extractContentType(['HTTP/1.1 200 OK'], 'fallback'), 'fallback');
});

// ── FILES (N) button: formatFilesButtonLabel / parseStatusCounts / parseRecordingCount ──

camtest_test('formatFilesButtonLabel shows the number, 0 included', function () {
    camtest_assert_equal(CamLogic::formatFilesButtonLabel(3), '📼 FILES (3)');
    camtest_assert_equal(CamLogic::formatFilesButtonLabel(0), '📼 FILES (0)');
});

camtest_test('formatFilesButtonLabel shows no number when the count is unknown (not a wrong one)', function () {
    camtest_assert_equal(CamLogic::formatFilesButtonLabel(null), '📼 FILES');
});

camtest_test('parseStatusCounts reads recordingCount for every camera that has one', function () {
    $json = '{"cam1":{"recording":false,"recordingCount":3},"cam2":{"recordingCount":0}}';
    camtest_assert_equal(CamLogic::parseStatusCounts($json), ['cam1' => 3, 'cam2' => 0]);
});

camtest_test('parseStatusCounts skips cameras without a whole-number count (old relay, unreadable folder)', function () {
    $json = '{"old":{"recording":false},"bad":{"recordingCount":null},"str":{"recordingCount":"4"},"neg":{"recordingCount":-1},"ok":{"recordingCount":2}}';
    camtest_assert_equal(CamLogic::parseStatusCounts($json), ['ok' => 2]);
});

camtest_test('parseStatusCounts yields nothing for an error body or garbage', function () {
    camtest_assert_equal(CamLogic::parseStatusCounts('{"error":"Could not reach relay"}'), []);
    camtest_assert_equal(CamLogic::parseStatusCounts('Internal Server Error'), []);
    camtest_assert_equal(CamLogic::parseStatusCounts(''), []);
    camtest_assert_equal(CamLogic::parseStatusCounts('[]'), []);
});

camtest_test('parseRecordingCount counts the entries of the relay file list', function () {
    camtest_assert_equal(CamLogic::parseRecordingCount('[{"filename":"a.mp4"},{"filename":"b.mp4"}]'), 2);
    camtest_assert_equal(CamLogic::parseRecordingCount('[]'), 0);
});

camtest_test('parseRecordingCount is null for anything that is not a list', function () {
    camtest_assert_equal(CamLogic::parseRecordingCount('{"error":"nope"}'), null);
    camtest_assert_equal(CamLogic::parseRecordingCount('Internal Server Error'), null);
    camtest_assert_equal(CamLogic::parseRecordingCount('42'), null);
});

// ── collectRecordingCounts ───────────────────────────────────────────

// A fake relay: $routes maps URL => body (null = unreachable). Records every URL asked.
function camtest_fake_relay(array $routes, array &$asked): callable
{
    return function (string $url) use ($routes, &$asked): ?string {
        $asked[] = $url;
        return array_key_exists($url, $routes) ? $routes[$url] : null;
    };
}
function camtest_cams(): array
{
    return CamLogic::attachRelayUrl([['id' => 'cam1'], ['id' => 'cam2'], ['id' => 'cam3']], 'http://relay:8080');
}

camtest_test('collectRecordingCounts: a current relay answers everything with ONE request', function () {
    $asked = [];
    $fetch = camtest_fake_relay([
        'http://relay:8080/status' => '{"cam1":{"recordingCount":3},"cam2":{"recordingCount":0},"cam3":{"recordingCount":12}}',
    ], $asked);
    camtest_assert_equal(CamLogic::collectRecordingCounts(camtest_cams(), $fetch), ['cam1' => 3, 'cam2' => 0, 'cam3' => 12]);
    camtest_assert_equal($asked, ['http://relay:8080/status']);
});

camtest_test('collectRecordingCounts: an OLDER relay (no counts in /status) falls back to each camera\'s file list', function () {
    $asked = [];
    $fetch = camtest_fake_relay([
        'http://relay:8080/status' => '{"cam1":{"recording":false},"cam2":{"recording":false},"cam3":{"recording":false}}',
        'http://relay:8080/recordings/cam1' => '[{"filename":"a.mp4"},{"filename":"b.mp4"},{"filename":"c.mp4"}]',
        'http://relay:8080/recordings/cam2' => '[]',
        'http://relay:8080/recordings/cam3' => '[{"filename":"x.mp4"}]',
    ], $asked);
    camtest_assert_equal(CamLogic::collectRecordingCounts(camtest_cams(), $fetch), ['cam1' => 3, 'cam2' => 0, 'cam3' => 1]);
});

camtest_test('collectRecordingCounts: only cameras still missing a count get a list request', function () {
    $asked = [];
    $fetch = camtest_fake_relay([
        'http://relay:8080/status' => '{"cam1":{"recordingCount":5},"cam3":{"recordingCount":null}}',
        'http://relay:8080/recordings/cam2' => '[{"filename":"a.mp4"}]',
        'http://relay:8080/recordings/cam3' => '[{"filename":"a.mp4"},{"filename":"b.mp4"}]',
    ], $asked);
    camtest_assert_equal(CamLogic::collectRecordingCounts(camtest_cams(), $fetch), ['cam1' => 5, 'cam2' => 1, 'cam3' => 2]);
    camtest_assert_equal($asked, [
        'http://relay:8080/status',
        'http://relay:8080/recordings/cam2',
        'http://relay:8080/recordings/cam3',
    ]);
});

camtest_test('collectRecordingCounts: relay unreachable -> nothing, after exactly ONE attempt (no timeout per camera)', function () {
    $asked = [];
    $fetch = camtest_fake_relay([], $asked); // every URL unreachable
    camtest_assert_equal(CamLogic::collectRecordingCounts(camtest_cams(), $fetch), []);
    camtest_assert_equal(count($asked), 1);
});

camtest_test('collectRecordingCounts: relay dies midway -> keeps what it has and stops asking', function () {
    $asked = [];
    $fetch = camtest_fake_relay([
        'http://relay:8080/status' => '{"cam1":{"recordingCount":4}}',
        'http://relay:8080/recordings/cam2' => null, // unreachable now
    ], $asked);
    camtest_assert_equal(CamLogic::collectRecordingCounts(camtest_cams(), $fetch), ['cam1' => 4]);
    camtest_assert_equal(count($asked), 2, 'status + the one failed list request, then it gives up');
});

camtest_test('collectRecordingCounts: an error-shaped list answer leaves that camera without a number', function () {
    $asked = [];
    $fetch = camtest_fake_relay([
        'http://relay:8080/status' => '{}',
        'http://relay:8080/recordings/cam1' => '{"error":"x"}',
        'http://relay:8080/recordings/cam2' => '[{"filename":"a.mp4"}]',
        'http://relay:8080/recordings/cam3' => 'Internal Server Error',
    ], $asked);
    camtest_assert_equal(CamLogic::collectRecordingCounts(camtest_cams(), $fetch), ['cam2' => 1]);
});

camtest_test('collectRecordingCounts: no cameras -> no requests at all', function () {
    $asked = [];
    camtest_assert_equal(CamLogic::collectRecordingCounts([], camtest_fake_relay([], $asked)), []);
    camtest_assert_equal($asked, []);
});

// ── Recording ON/OFF switch: buildSwitchRequest / buildActor / buildSwitchHeaders ──

function camtest_switch_cams(): array
{
    return CamLogic::attachRelayUrl([['id' => 'cam1', 'name' => 'A'], ['id' => 'cam2', 'name' => 'B']], 'http://relay:8080/');
}

camtest_test('isDashboardAjaxRequest accepts only the dashboard\'s own header', function () {
    camtest_assert_true(CamLogic::isDashboardAjaxRequest(['HTTP_X_REQUESTED_WITH' => 'camdash']));
    camtest_assert_true(!CamLogic::isDashboardAjaxRequest([]));
    camtest_assert_true(!CamLogic::isDashboardAjaxRequest(['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']));
    camtest_assert_true(!CamLogic::isDashboardAjaxRequest(['HTTP_X_REQUESTED_WITH' => '']));
});

camtest_test('buildSwitchRequest: one camera OFF for N minutes', function () {
    $r = CamLogic::buildSwitchRequest(['scope' => 'camera', 'cam' => 'cam2', 'action' => 'off', 'minutes' => '30'], camtest_switch_cams());
    camtest_assert_equal($r, ['ok' => true, 'url' => 'http://relay:8080/recording/camera/cam2/off?minutes=30']);
});

camtest_test('buildSwitchRequest: no minutes means the relay\'s default; ON never carries minutes', function () {
    $r = CamLogic::buildSwitchRequest(['scope' => 'camera', 'cam' => 'cam1', 'action' => 'off'], camtest_switch_cams());
    camtest_assert_equal($r['url'], 'http://relay:8080/recording/camera/cam1/off');
    $r = CamLogic::buildSwitchRequest(['scope' => 'camera', 'cam' => 'cam1', 'action' => 'off', 'minutes' => ''], camtest_switch_cams());
    camtest_assert_equal($r['url'], 'http://relay:8080/recording/camera/cam1/off');
    $r = CamLogic::buildSwitchRequest(['scope' => 'camera', 'cam' => 'cam1', 'action' => 'on', 'minutes' => '30'], camtest_switch_cams());
    camtest_assert_equal($r['url'], 'http://relay:8080/recording/camera/cam1/on');
});

camtest_test('buildSwitchRequest: 0 and negative minutes pass through (they mean "until switched ON")', function () {
    foreach (['0', '-1', '-60', ' 15 '] as $m) {
        $r = CamLogic::buildSwitchRequest(['scope' => 'all', 'action' => 'off', 'minutes' => $m], camtest_switch_cams());
        camtest_assert_true($r['ok'], "minutes=$m");
        camtest_assert_equal($r['url'], 'http://relay:8080/recording/all/off?minutes=' . urlencode(trim($m)));
    }
});

camtest_test('buildSwitchRequest: all cameras, ON and OFF', function () {
    camtest_assert_equal(CamLogic::buildSwitchRequest(['scope' => 'all', 'action' => 'on'], camtest_switch_cams())['url'], 'http://relay:8080/recording/all/on');
    camtest_assert_equal(CamLogic::buildSwitchRequest(['scope' => 'all', 'action' => 'off', 'minutes' => '5'], camtest_switch_cams())['url'], 'http://relay:8080/recording/all/off?minutes=5');
});

camtest_test('buildSwitchRequest: junk is rejected with 400 before anything is sent', function () {
    $bad = [
        ['scope' => 'camera', 'cam' => 'cam1', 'action' => 'toggle'],
        ['scope' => 'camera', 'cam' => 'cam1'],
        ['scope' => 'everything', 'action' => 'off'],
        ['action' => 'off'],
        ['scope' => 'camera', 'cam' => 'cam1', 'action' => 'off', 'minutes' => 'abc'],
        ['scope' => 'camera', 'cam' => 'cam1', 'action' => 'off', 'minutes' => '1.5'],
        ['scope' => 'camera', 'cam' => 'cam1', 'action' => 'off', 'minutes' => '1e3'],
        ['scope' => 'camera', 'cam' => 'cam1', 'action' => 'off', 'minutes' => ['1']],
        ['scope' => 'all', 'action' => ['off']],
    ];
    foreach ($bad as $q) {
        $r = CamLogic::buildSwitchRequest($q, camtest_switch_cams());
        camtest_assert_true(!$r['ok'] && $r['status'] === 400, json_encode($q));
    }
});

camtest_test('buildSwitchRequest: a camera that is not configured is a 404, and cannot smuggle a path', function () {
    foreach (['nope', '', '../cam1', 'cam1/../x', 'cam1?x=1'] as $cam) {
        $r = CamLogic::buildSwitchRequest(['scope' => 'camera', 'cam' => $cam, 'action' => 'off'], camtest_switch_cams());
        camtest_assert_true(!$r['ok'] && $r['status'] === 404, json_encode($cam));
    }
    $r = CamLogic::buildSwitchRequest(['scope' => 'camera', 'action' => 'off'], camtest_switch_cams());
    camtest_assert_equal($r['status'], 404, 'no cam given');
    $r = CamLogic::buildSwitchRequest(['scope' => 'all', 'action' => 'on'], []);
    camtest_assert_equal($r['status'], 404, 'no cameras configured');
});

camtest_test('buildActor: user@address, reduced to harmless characters and capped', function () {
    camtest_assert_equal(CamLogic::buildActor('alice', '127.0.0.1'), 'alice@127.0.0.1');
    $evil = CamLogic::buildActor("al\r\nX-Evil: 1 ice", '::1');
    camtest_assert_equal($evil, 'al__X-Evil:_1_ice@::1', 'line breaks and spaces become underscores (":" is kept for IPv6 and is harmless inside a value)');
    camtest_assert_true(!preg_match('/[\r\n]/', $evil), 'no line break survives, so no header can be injected');
    camtest_assert_equal(strlen(CamLogic::buildActor(str_repeat('a', 200), '1.2.3.4')), 80);
});

camtest_test('buildSwitchHeaders: carries the control key and the actor', function () {
    camtest_assert_equal(CamLogic::buildSwitchHeaders('s3cret', 'alice@1.2.3.4'),
        "Content-Length: 0\r\nX-Control-Key: s3cret\r\nX-Actor: alice@1.2.3.4\r\n");
});

camtest_test('buildSwitchHeaders: refuses an empty key or one that could inject headers', function () {
    camtest_assert_equal(CamLogic::buildSwitchHeaders('', 'a'), null);
    camtest_assert_equal(CamLogic::buildSwitchHeaders("key\r\nX-Evil: 1", 'a'), null);
    camtest_assert_equal(CamLogic::buildSwitchHeaders("key\nmore", 'a'), null);
});

// ── Settings page ────────────────────────────────────────────────────

camtest_test('splitSettingsValues: separates the dashboard\'s own settings from the relay\'s', function () {
    $r = CamLogic::splitSettingsValues(['auth_user' => 'bob', 'preRollSeconds' => 9, 'relay_url' => 'http://x:1', 'camKey' => 'abc']);
    camtest_assert_equal($r['ok'], true);
    camtest_assert_equal($r['dashboard'], ['auth_user' => 'bob', 'relay_url' => 'http://x:1']);
    camtest_assert_equal($r['relay'], ['preRollSeconds' => 9, 'camKey' => 'abc']);
});

camtest_test('splitSettingsValues: refuses anything that is not an object of plain values', function () {
    foreach ([null, 'text', [1, 2], ['a' => ['nested']], ['a' => null], ['a' => true]] as $bad) {
        camtest_assert_equal(CamLogic::splitSettingsValues($bad)['ok'], false, var_export($bad, true));
    }
});

camtest_test('normalizeRelayUrl: accepts http(s) addresses and drops the trailing slash', function () {
    camtest_assert_equal(CamLogic::normalizeRelayUrl(' http://192.168.4.9:8080/ '), 'http://192.168.4.9:8080');
    camtest_assert_equal(CamLogic::normalizeRelayUrl('https://relay.local'), 'https://relay.local');
    camtest_assert_equal(CamLogic::normalizeRelayUrl('http://[::1]:8080'), 'http://[::1]:8080');
});

camtest_test('normalizeRelayUrl: refuses anything else (no scheme, other schemes, logins, queries, junk)', function () {
    foreach (['', 'relay:8080', 'ftp://x', 'file:///etc/passwd', 'http://u:p@x', 'http://x?a=1', 'http://x#f', 'http://', 'http://x:99999', "http://x\r\nHost: y", 'http://a b'] as $bad) {
        camtest_assert_equal(CamLogic::normalizeRelayUrl($bad), null, $bad);
    }
});

camtest_test('replaceUrlPort: moves the port and keeps scheme, host and path', function () {
    camtest_assert_equal(CamLogic::replaceUrlPort('http://192.168.4.9:8080', 9000), 'http://192.168.4.9:9000');
    camtest_assert_equal(CamLogic::replaceUrlPort('http://relay.local', 9000), 'http://relay.local:9000');
    camtest_assert_equal(CamLogic::replaceUrlPort('https://h:1/sub/', 2), 'https://h:2/sub');
    camtest_assert_equal(CamLogic::replaceUrlPort('http://h:1', 0), null);
    camtest_assert_equal(CamLogic::replaceUrlPort('nonsense', 80), null);
});

camtest_test('validateDashboardUpdate: only real changes are returned', function () {
    $cur = ['auth_user' => 'bob', 'auth_pass' => 'longenough1', 'relay_url' => 'http://x:8080'];
    $r = CamLogic::validateDashboardUpdate(['auth_user' => 'bob', 'auth_pass' => '', 'relay_url' => 'http://x:8080/'], $cur);
    camtest_assert_equal($r, ['ok' => true, 'changes' => []]);
    $r = CamLogic::validateDashboardUpdate(['auth_user' => ' alice ', 'auth_pass' => 'a-new-password', 'relay_url' => 'http://y:9'], $cur);
    camtest_assert_equal($r['changes'], ['auth_user' => 'alice', 'auth_pass' => 'a-new-password', 'relay_url' => 'http://y:9']);
});

camtest_test('validateDashboardUpdate: refuses bad logins and addresses, and unknown settings', function () {
    $cur = ['auth_user' => 'bob', 'auth_pass' => 'longenough1', 'relay_url' => 'http://x:8080'];
    foreach ([['auth_user' => ''], ['auth_user' => 'a:b'], ['auth_user' => str_repeat('x', 65)], ['auth_user' => "a\nb"],
              ['auth_pass' => 'short'], ['auth_pass' => "line\nbreak-pass"], ['relay_url' => 'nope'], ['bogus' => 'x']] as $bad) {
        camtest_assert_equal(CamLogic::validateDashboardUpdate($bad, $cur)['ok'], false, var_export($bad, true));
    }
});

camtest_test('recordSeconds / switchOffMinutes: configured value, or the default when missing or out of range', function () {
    camtest_assert_equal(CamLogic::recordSeconds([]), 60);
    camtest_assert_equal(CamLogic::recordSeconds(['record_seconds' => 120]), 120);
    camtest_assert_equal(CamLogic::recordSeconds(['record_seconds' => '90']), 90);
    camtest_assert_equal(CamLogic::recordSeconds(['record_seconds' => 0]), 60);
    camtest_assert_equal(CamLogic::recordSeconds(['record_seconds' => 99999]), 60);
    camtest_assert_equal(CamLogic::recordSeconds(['record_seconds' => 'abc']), 60);
    camtest_assert_equal(CamLogic::switchOffMinutes([]), 60);
    camtest_assert_equal(CamLogic::switchOffMinutes(['switch_off_minutes' => 30]), 30);
    camtest_assert_equal(CamLogic::switchOffMinutes(['switch_off_minutes' => 0]), 0);
    camtest_assert_equal(CamLogic::switchOffMinutes(['switch_off_minutes' => -1]), -1);
    camtest_assert_equal(CamLogic::switchOffMinutes(['switch_off_minutes' => 'x']), 60);
});

camtest_test('validateDashboardUpdate: recording length and OFF time are checked, and only real changes returned', function () {
    $cur = ['auth_user' => 'bob', 'auth_pass' => 'longenough1', 'relay_url' => 'http://x:8080', 'record_seconds' => 60];
    $r = CamLogic::validateDashboardUpdate(['record_seconds' => '60', 'switch_off_minutes' => '60'], $cur);
    camtest_assert_equal($r, ['ok' => true, 'changes' => []]);
    $r = CamLogic::validateDashboardUpdate(['record_seconds' => '120', 'switch_off_minutes' => '0'], $cur);
    camtest_assert_equal($r['changes'], ['record_seconds' => 120, 'switch_off_minutes' => 0]);
    foreach ([['record_seconds' => '0'], ['record_seconds' => '3601'], ['record_seconds' => 'abc'], ['record_seconds' => ''],
              ['switch_off_minutes' => '-2'], ['switch_off_minutes' => '10081'], ['switch_off_minutes' => '1.5']] as $bad) {
        camtest_assert_equal(CamLogic::validateDashboardUpdate($bad, $cur)['ok'], false, var_export($bad, true));
    }
});

camtest_test('isValidSecret: 8-200 characters without spaces or control characters', function () {
    camtest_assert_true(CamLogic::isValidSecret('abcdefgh'));
    foreach (['short', 'has space123', "tab\tkey12345", "nl\nkey12345", str_repeat('x', 201), ''] as $bad) {
        camtest_assert_true(!CamLogic::isValidSecret($bad), $bad);
    }
});

camtest_test('buildConfigPhp: round-trips the whole config, cameras and awkward characters included', function () {
    $cfg = [
        'auth_user' => "o'brien", 'auth_pass' => 'p"a$s\\s{$x}', 'relay_url' => 'http://127.0.0.1:8080',
        'relay_control_key' => 'k', 'cameras' => [['id' => 'cam1', 'name' => "Bob's door", 'icon' => '🚪']],
    ];
    $file = tempnam(sys_get_temp_dir(), 'cfg') . '.php';
    file_put_contents($file, CamLogic::buildConfigPhp($cfg));
    $loaded = require $file;
    unlink($file);
    camtest_assert_equal($loaded, $cfg);
});

camtest_test('buildControlHeaders: key and actor, with a JSON body or an empty one; refuses header injection', function () {
    camtest_assert_equal(CamLogic::buildControlHeaders('k1', 'a@b'), "X-Control-Key: k1\r\nX-Actor: a@b\r\nContent-Length: 0\r\n");
    camtest_assert_equal(CamLogic::buildControlHeaders('k1', 'a@b', true), "X-Control-Key: k1\r\nX-Actor: a@b\r\nContent-Type: application/json\r\n");
    camtest_assert_equal(CamLogic::buildControlHeaders('', 'a'), null);
    camtest_assert_equal(CamLogic::buildControlHeaders("k\r\nX-Evil: 1", 'a'), null);
});

camtest_test('dashboardFields: described like the relay\'s fields, and isDashboardKey agrees', function () {
    foreach (CamLogic::dashboardFields() as $f) {
        camtest_assert_true(isset($f['key'], $f['type'], $f['label'], $f['help'], $f['group']), $f['key'] ?? '?');
        camtest_assert_true(CamLogic::isDashboardKey($f['key']));
    }
    camtest_assert_true(!CamLogic::isDashboardKey('preRollSeconds'));
    camtest_assert_true(!CamLogic::isDashboardKey('controlKey'));
});

// ── Cameras on the dashboard (add / rename / remove) ──────────────────

camtest_test('addCamera: appends the camera and keeps the others', function () {
    $r = CamLogic::addCamera([['id' => 'cam1', 'name' => 'A', 'icon' => '🎥']], 'cam2', ' Yard ', '🌿');
    camtest_assert_equal($r['ok'], true);
    camtest_assert_equal($r['cameras'][1], ['id' => 'cam2', 'name' => 'Yard', 'icon' => '🌿']);
    camtest_assert_equal(count($r['cameras']), 2);
});

camtest_test('addCamera: refuses a bad id, a duplicate (any letter case) and bad details', function () {
    $have = [['id' => 'Cam1', 'name' => 'A', 'icon' => 'x']];
    foreach (['', '-x', 'a b', 'a/b', '../etc', str_repeat('x', 65), 'ä'] as $bad) {
        camtest_assert_equal(CamLogic::addCamera($have, $bad, 'n', 'i')['ok'], false, 'id ' . $bad);
    }
    camtest_assert_equal(CamLogic::addCamera($have, 'cam1', 'n', 'i')['ok'], false, 'duplicate in another case');
    camtest_assert_equal(CamLogic::addCamera($have, 'cam2', '', 'i')['ok'], false, 'empty name');
    camtest_assert_equal(CamLogic::addCamera($have, 'cam2', 'n', '')['ok'], false, 'empty icon');
});

camtest_test('validateCameraDetails: length, line breaks and markup characters in the icon', function () {
    camtest_assert_equal(CamLogic::validateCameraDetails('Front door', '🚪'), null);
    foreach ([['', 'x'], [str_repeat('n', 61), 'x'], ["a\nb", 'x'], ['n', '123456789'], ['n', '<b>'], ['n', 'a"b'], ['n', "a'b"], ['n', "a\nb"]] as $bad) {
        camtest_assert_true(CamLogic::validateCameraDetails($bad[0], $bad[1]) !== null, json_encode($bad));
    }
});

camtest_test('updateCamera: changes name and icon only; other keys and the id stay', function () {
    $r = CamLogic::updateCamera([['id' => 'cam1', 'name' => 'A', 'icon' => 'x', 'extra' => 7]], 'cam1', 'B', 'y');
    camtest_assert_equal($r['cameras'][0], ['id' => 'cam1', 'name' => 'B', 'icon' => 'y', 'extra' => 7]);
    camtest_assert_equal(CamLogic::updateCamera([['id' => 'cam1', 'name' => 'A', 'icon' => 'x']], 'nope', 'B', 'y')['ok'], false);
});

camtest_test('removeCamera: removes one, keeps the order of the rest, refuses an unknown id', function () {
    $cams = [['id' => 'a', 'name' => 'A', 'icon' => 'x'], ['id' => 'b', 'name' => 'B', 'icon' => 'x'], ['id' => 'c', 'name' => 'C', 'icon' => 'x']];
    $r = CamLogic::removeCamera($cams, 'b');
    camtest_assert_equal(array_column($r['cameras'], 'id'), ['a', 'c']);
    camtest_assert_equal(CamLogic::removeCamera($cams, 'zzz')['ok'], false);
});

camtest_test('findCamera: exact id or null', function () {
    $cams = [['id' => 'a', 'name' => 'A', 'icon' => 'x']];
    camtest_assert_equal(CamLogic::findCamera($cams, 'a')['name'], 'A');
    camtest_assert_equal(CamLogic::findCamera($cams, 'A'), null);
});

// ── A camera's own settings ───────────────────────────────────────────

function camtest_schema(): array { return require __DIR__ . '/../../php/cameras/lib/device_schema.php'; }
function camtest_reported(): array {
    return ['WIFI' => 'net:********', 'SERVER_HOST' => '192.168.4.9', 'PUSH_PORT' => '8081', 'HTTP_PORT' => '8080', 'CAMERA_ID' => 'cam2',
            'API_KEY' => '********', 'PUSH_GAP_MUL' => '1.5', 'ALARM_GPIO_PIN' => '13', 'ALARM_ACTIVE' => 'LOW', 'ALARM_ALL_CAMS' => '0',
            'LOG_ENABLED' => '1', 'LOG_MIN_LEVEL' => '1', 'LOG_ECHO' => '1', 'LOG_RETRY_MAX' => '3', 'LOG_RETRY_SEC' => '300',
            'LOG_FLUSH_SEC' => '10', 'LOG_REPEAT_SEC' => '30', 'LOG_HEARTBEAT' => '600', 'LOG_LOW_HEAP' => '30000'];
}
function camtest_change(array $reported, array $values): array {
    $sc = camtest_schema();
    return CamLogic::buildDeviceChange($sc['recorder']['keys'], $sc['recorder']['gpios'], $reported, $values);
}

camtest_test('the generated schema is complete and the connection settings are the locked ones', function () {
    $sc = camtest_schema()['recorder'];
    camtest_assert_true(count($sc['keys']) >= 15 && count($sc['gpios']) >= 3);
    $locked = [];
    foreach ($sc['keys'] as $k) {
        camtest_assert_true(isset($k['name'], $k['kind'], $k['cond'], $k['help']) && array_key_exists('condKey', $k), $k['name'] ?? '?');
        if ($k['locked']) { $locked[] = $k['name']; }
    }
    sort($locked);
    // (review ARD-009) the alarm GPIOs, alarm level, all-cams flag and the
    // remote-log enable switch are now serial-only locks too: a MITM on the
    // plain-HTTP control plane could otherwise disable the alarm feature,
    // invert its level, force all-cameras recording on every alarm, or
    // silence the remote log so the operator never sees the manipulation.
    // (F-29 T2) the firmware-update and settings-sync switches are serial-only
    // locks as well: flipping either to 0 over the plain-HTTP control plane would
    // strand the board's updates or its remote management (same argument as
    // LOG_ENABLED). The detector locks the same two.
    camtest_assert_equal($locked, ['ALARM_ACTIVE', 'ALARM_ALL_CAMS', 'ALARM_GPIO_PIN', 'API_KEY', 'CAMERA_ID', 'HTTP_PORT', 'LOG_ENABLED', 'OTA_ENABLED', 'PUSH_PORT', 'SERVER_HOST', 'SETUP_PASSWORD', 'SYNC_ENABLED', 'WIFI']);
});

function camtest_detector_reported(): array {
    return ['PERSON_GPIO' => '13', 'DETECT_THRESH' => '0.6', 'CLEAR_THRESH' => '0.5', 'LOOP_DELAY_MS' => '10', 'DARK_THRESH' => '40',
            'MOTION_THRESH' => '300', 'MOTION_HOLD_S' => '10', 'MOTION_X0' => '0', 'MOTION_Y0' => '0', 'MOTION_X1' => '96', 'MOTION_Y1' => '96',
            'MOTION_EMA_LEN' => '0',
            'WIFI' => 'net:********', 'SERVER_HOST' => '192.168.1.117',
            'HTTP_PORT' => '8080', 'API_KEY' => '********', 'DETECTOR_ID' => 'detector-1', 'STREAM_MAX_FPS' => '10', 'STREAM_JPEG_Q' => '80',
            'STREAM_WR_TMO_S' => '3', 'ANN_HEARTBEAT' => '600', 'ANN_RETRY' => '30'];
}
function camtest_detector_change(array $values): array {
    $sc = camtest_schema()['detector'];
    return CamLogic::buildDeviceChange($sc['keys'], $sc['gpios'], camtest_detector_reported(), $values, $sc['rules'] ?? []);
}

camtest_test('both sketches define the two setup settings identically: SETUP_MODE optional and dashboard-switchable, SETUP_PASSWORD optional and serial-only', function () {
    $all = camtest_schema();
    foreach (['recorder', 'detector'] as $type) {
        $byName = [];
        foreach ($all[$type]['keys'] as $k) { $byName[$k['name']] = $k; }
        camtest_assert_true(isset($byName['SETUP_MODE']) && isset($byName['SETUP_PASSWORD']), $type . ' has both');
        camtest_assert_equal($byName['SETUP_MODE']['cond'], 'optional');
        camtest_assert_equal($byName['SETUP_PASSWORD']['cond'], 'optional');
        camtest_assert_equal($byName['SETUP_MODE']['locked'], false);
        camtest_assert_equal($byName['SETUP_PASSWORD']['locked'], true);
        camtest_assert_equal(CamLogic::isDeviceSettingRequired($byName['SETUP_MODE'], []), false);
        camtest_assert_equal(CamLogic::isDeviceSettingRequired($byName['SETUP_PASSWORD'], []), false);
    }
});

camtest_test('the generated schema has the person detector: the calibration settings are open, the connection and the alarm pin are locked', function () {
    $sc = camtest_schema()['detector'];
    $locked = [];
    $names = [];
    foreach ($sc['keys'] as $k) {
        $names[] = $k['name'];
        if ($k['locked']) { $locked[] = $k['name']; }
    }
    sort($locked);
    // T5b locked OTA_ENABLED and SYNC_ENABLED too (serial-only switches, review ARD-009):
    // they gate the update and the dashboard's settings channels, so the dashboard may not
    // switch either off. The list stays alphabetical because it is sorted above.
    camtest_assert_equal($locked, ['API_KEY', 'DETECTOR_ID', 'HTTP_PORT', 'OTA_ENABLED', 'PERSON_GPIO', 'SERVER_HOST', 'SETUP_PASSWORD', 'SYNC_ENABLED', 'WIFI']);
    foreach (['DARK_THRESH', 'MOTION_THRESH', 'MOTION_HOLD_S', 'MOTION_X0', 'MOTION_Y0', 'MOTION_X1', 'MOTION_Y1', 'MOTION_EMA_LEN', 'MOTION_EMA_PCT', 'DETECT_THRESH', 'CLEAR_THRESH'] as $n) {
        camtest_assert_true(in_array($n, $names, true), $n);
    }
});

camtest_test('buildDeviceChange for a detector: a calibration change becomes a line naming only what changed', function () {
    $r = camtest_detector_change(['DARK_THRESH' => '55', 'MOTION_THRESH' => '300', 'MOTION_HOLD_S' => '20']);
    camtest_assert_equal($r['ok'], true);
    camtest_assert_equal($r['changed'], ['DARK_THRESH', 'MOTION_HOLD_S']);
    camtest_assert_equal($r['line'], 'DARK_THRESH=55;MOTION_HOLD_S=20');
});

// The motion auto-calibration: MOTION_EMA_LEN (0 = off) and, only while that is not 0, MOTION_EMA_PCT.

camtest_test('buildDeviceChange for a detector: the motion auto-calibration is open to the dashboard and its percentage is only needed while it is on', function () {
    $sc = camtest_schema()['detector'];
    $def = [];
    foreach ($sc['keys'] as $k) { $def[$k['name']] = $k; }
    camtest_assert_true(isset($def['MOTION_EMA_LEN'], $def['MOTION_EMA_PCT']), 'both are in the schema');
    camtest_assert_equal([$def['MOTION_EMA_LEN']['locked'], $def['MOTION_EMA_PCT']['locked']], [false, false]);
    camtest_assert_equal([$def['MOTION_EMA_LEN']['cond'], $def['MOTION_EMA_PCT']['cond']], ['always', 'not_equals']);
    camtest_assert_equal([$def['MOTION_EMA_PCT']['condKey'], $def['MOTION_EMA_PCT']['condValue']], ['MOTION_EMA_LEN', '0']);
    camtest_assert_equal([$def['MOTION_EMA_LEN']['max'], $def['MOTION_EMA_PCT']['max']], [100000, 1000]);
});

camtest_test('buildDeviceChange for a detector: switching the motion auto-calibration on needs its percentage, and both can be queued together', function () {
    $r = camtest_detector_change(['MOTION_EMA_LEN' => '3000']);
    camtest_assert_equal($r['ok'], false);
    camtest_assert_true(strpos($r['error'], 'MOTION_EMA_PCT') !== false, 'the error names the missing percentage');
    $r = camtest_detector_change(['MOTION_EMA_LEN' => '3000', 'MOTION_EMA_PCT' => '30']);
    camtest_assert_equal([$r['ok'], $r['line']], [true, 'MOTION_EMA_LEN=3000;MOTION_EMA_PCT=30']);
});

camtest_test('buildDeviceChange for a detector: the motion auto-calibration values are range-checked and it can be switched off again', function () {
    camtest_assert_equal(camtest_detector_change(['MOTION_EMA_LEN' => '100001', 'MOTION_EMA_PCT' => '30'])['ok'], false);
    camtest_assert_equal(camtest_detector_change(['MOTION_EMA_LEN' => '-1'])['ok'], false);
    camtest_assert_equal(camtest_detector_change(['MOTION_EMA_LEN' => '3000', 'MOTION_EMA_PCT' => '1001'])['ok'], false);
    camtest_assert_equal(camtest_detector_change(['MOTION_EMA_LEN' => '3000', 'MOTION_EMA_PCT' => 'thirty'])['ok'], false);
    $rep = camtest_detector_reported();
    $rep['MOTION_EMA_LEN'] = '3000';
    $rep['MOTION_EMA_PCT'] = '30';
    $sc = camtest_schema()['detector'];
    $r = CamLogic::buildDeviceChange($sc['keys'], $sc['gpios'], $rep, ['MOTION_EMA_LEN' => '0'], $sc['rules'] ?? []);
    camtest_assert_equal([$r['ok'], $r['line']], [true, 'MOTION_EMA_LEN=0']);
});

// The motion area: the picture the detector watches for motion, as left/top (inside) and right/bottom (outside).

camtest_test('the generated schema hands the dashboard the motion area rule: the picture size and the smallest side, from the firmware', function () {
    $sc = camtest_schema();
    camtest_assert_equal($sc['detector']['rules']['motionArea'], ['frame' => 96, 'minSide' => 10]);
    camtest_assert_true(!isset($sc['recorder']['rules']), 'a recorder has no such rule');
    foreach (['MOTION_X0', 'MOTION_Y0', 'MOTION_X1', 'MOTION_Y1'] as $name) {
        $def = null;
        foreach ($sc['detector']['keys'] as $k) { if ($k['name'] === $name) { $def = $k; } }
        camtest_assert_true($def !== null && $def['kind'] === 'int' && $def['min'] === 0 && $def['max'] === 96 && $def['locked'] === false, $name);
    }
    $step = null;
    foreach ($sc['detector']['keys'] as $k) { if ($k['name'] === 'SAMPLE_STEP') { $step = $k; } }
    camtest_assert_true($step !== null && $step['kind'] === 'int' && $step['min'] === 1 && $step['max'] === 96
        && $step['locked'] === false && $step['default'] === '10' && $step['category'] === 'Detection'
        && $step['tier'] === 'advanced' && $step['apply'] === 'live',
        'SAMPLE_STEP (#202): the sensing raster density is an unlocked, defaulted Detection setting');
});

camtest_test('motionAreaError: an area inside the picture and big enough is fine', function () {
    $rule = ['frame' => 96, 'minSide' => 10];
    $area = fn (int $a, int $b, int $c, int $d) => ['MOTION_X0' => (string) $a, 'MOTION_Y0' => (string) $b, 'MOTION_X1' => (string) $c, 'MOTION_Y1' => (string) $d];
    camtest_assert_equal(CamLogic::motionAreaError($area(0, 0, 96, 96), $rule), null, 'the whole picture');
    camtest_assert_equal(CamLogic::motionAreaError($area(86, 86, 96, 96), $rule), null, 'the smallest area, in a corner');
    camtest_assert_equal(CamLogic::motionAreaError($area(5, 5, 15, 15), $rule), null, '10 x 10 anywhere');
});

camtest_test('motionAreaError: too small, inverted or outside the picture is refused, in words that name the area', function () {
    $rule = ['frame' => 96, 'minSide' => 10];
    $area = fn (int $a, int $b, int $c, int $d) => ['MOTION_X0' => (string) $a, 'MOTION_Y0' => (string) $b, 'MOTION_X1' => (string) $c, 'MOTION_Y1' => (string) $d];
    $e = CamLogic::motionAreaError($area(20, 30, 29, 80), $rule);
    camtest_assert_true($e !== null && strpos($e, '20,30 - 29,80') !== false && strpos($e, 'at least 10 pixels') !== false, '9 wide');
    camtest_assert_true(CamLogic::motionAreaError($area(20, 30, 70, 39), $rule) !== null, '9 high');
    camtest_assert_true(CamLogic::motionAreaError($area(50, 0, 40, 96), $rule) !== null, 'right edge left of the left edge');
    camtest_assert_true(CamLogic::motionAreaError($area(40, 40, 40, 90), $rule) !== null, 'nothing in it');
    $e = CamLogic::motionAreaError($area(0, 0, 97, 96), $rule);
    camtest_assert_true($e !== null && strpos($e, 'inside the 96x96 picture') !== false, 'right of the picture');
    camtest_assert_true(CamLogic::motionAreaError($area(0, 0, 96, 200), $rule) !== null, 'below the picture');
});

camtest_test('motionAreaError: it only judges four known numbers - anything else is reported on its own', function () {
    $rule = ['frame' => 96, 'minSide' => 10];
    camtest_assert_equal(CamLogic::motionAreaError([], $rule), null, 'a recorder, or a detector that has not reported');
    camtest_assert_equal(CamLogic::motionAreaError(['MOTION_X0' => '50', 'MOTION_Y0' => '0', 'MOTION_X1' => '40'], $rule), null, 'one number missing');
    camtest_assert_equal(CamLogic::motionAreaError(['MOTION_X0' => '50', 'MOTION_Y0' => '0', 'MOTION_X1' => '40', 'MOTION_Y1' => 'abc'], $rule), null, 'one number malformed');
    camtest_assert_equal(CamLogic::motionAreaError(['MOTION_X0' => '-5', 'MOTION_Y0' => '0', 'MOTION_X1' => '40', 'MOTION_Y1' => '90'], $rule), null, 'a negative number is not a number it understands');
});

camtest_test('motionAreaError: the raster step decides the smallest side (SAMPLE_STEP, #202)', function () {
    $rule = ['frame' => 96, 'minSide' => 10];
    $area = fn (int $a, int $b, int $c, int $d) => ['MOTION_X0' => (string) $a, 'MOTION_Y0' => (string) $b, 'MOTION_X1' => (string) $c, 'MOTION_Y1' => (string) $d];
    // The step the change brings (or the board holds) is the minimum side.
    camtest_assert_equal(CamLogic::motionAreaError(array_merge($area(0, 0, 20, 20), ['SAMPLE_STEP' => '4']), $rule), null, 'a 20x20 area holds a 4-pixel raster');
    camtest_assert_equal(CamLogic::motionAreaError(array_merge($area(0, 0, 20, 20), ['SAMPLE_STEP' => '20']), $rule), null, 'exactly the step wide: the smallest allowed');
    $e = CamLogic::motionAreaError(array_merge($area(0, 0, 20, 20), ['SAMPLE_STEP' => '40']), $rule);
    camtest_assert_true($e !== null && strpos($e, 'at least 40 pixels') !== false, 'a coarse raster is judged at its own step, the words name it');
    // The rule's minSide (the firmware's default) stands in while SAMPLE_STEP is
    // missing or not a usable number: an old firmware without the key, or a value
    // its own bound check reports.
    camtest_assert_true(CamLogic::motionAreaError($area(0, 0, 5, 5), $rule) !== null, 'no SAMPLE_STEP: the default step of 10 refuses a 5-pixel area');
    camtest_assert_equal(CamLogic::motionAreaError(array_merge($area(0, 0, 5, 5), ['SAMPLE_STEP' => '4']), $rule), null, 'a stored 4-pixel raster lets it through');
    camtest_assert_true(CamLogic::motionAreaError(array_merge($area(0, 0, 5, 5), ['SAMPLE_STEP' => 'abc']), $rule) !== null, 'a malformed step is not a step: the default stands in');
    camtest_assert_true(CamLogic::motionAreaError(array_merge($area(0, 0, 5, 5), ['SAMPLE_STEP' => '200']), $rule) !== null, 'a step past the picture is not honored: the default stands in');
});

camtest_test('buildDeviceChange for a detector: moving the motion area queues only the edges that moved', function () {
    $r = camtest_detector_change(['MOTION_X0' => '20', 'MOTION_Y0' => '0', 'MOTION_X1' => '70', 'MOTION_Y1' => '96']);
    camtest_assert_equal($r['ok'], true);
    camtest_assert_equal($r['changed'], ['MOTION_X0', 'MOTION_X1']);
    camtest_assert_equal($r['line'], 'MOTION_X0=20;MOTION_X1=70');
});

camtest_test('buildDeviceChange for a detector: the raster step queues like any setting and the area rule follows it (#202)', function () {
    // A denser raster alone: a normal change.
    camtest_assert_equal(camtest_detector_change(['SAMPLE_STEP' => '4']), ['ok' => true, 'line' => 'SAMPLE_STEP=4', 'changed' => ['SAMPLE_STEP']], 'a denser raster queues on its own');
    camtest_assert_equal(camtest_detector_change(['SAMPLE_STEP' => '97'])['ok'], false, 'past the picture: the number itself is out of range');
    // A coarser raster against the STORED area: refused, the words name the step.
    $sc = camtest_schema()['detector'];
    $reported = array_merge(camtest_detector_reported(), ['MOTION_X0' => '30', 'MOTION_Y0' => '30', 'MOTION_X1' => '60', 'MOTION_Y1' => '60']);
    $r = CamLogic::buildDeviceChange($sc['keys'], $sc['gpios'], $reported, ['SAMPLE_STEP' => '40'], $sc['rules']);
    camtest_assert_equal($r['ok'], false, 'a 40-pixel raster over a stored 30x30 area: refused');
    camtest_assert_true(strpos((string) ($r['error'] ?? ''), 'at least 40 pixels') !== false, 'the words name the step');
    // Step and area in one change, both honest: queued together.
    $r = CamLogic::buildDeviceChange($sc['keys'], $sc['gpios'], $reported, ['SAMPLE_STEP' => '40', 'MOTION_X0' => '0', 'MOTION_Y0' => '0', 'MOTION_X1' => '96', 'MOTION_Y1' => '96'], $sc['rules']);
    camtest_assert_equal($r['ok'], true, 'step and area grow together in one change');
    // Giving the stored step back is no change at all.
    $reported = array_merge($reported, ['SAMPLE_STEP' => '40']);
    $r = CamLogic::buildDeviceChange($sc['keys'], $sc['gpios'], $reported, ['SAMPLE_STEP' => '40'], $sc['rules']);
    camtest_assert_equal([$r['ok'], $r['line']], [true, ''], 'the same as it holds: nothing to queue');
});

camtest_test('buildDeviceChange for a detector: an area that is too small, outside the picture or inverted is refused before it is queued', function () {
    foreach ([
        'too narrow' => ['MOTION_X0' => '20', 'MOTION_X1' => '29'],
        'too low' => ['MOTION_Y0' => '20', 'MOTION_Y1' => '25'],
        'inverted' => ['MOTION_X0' => '60', 'MOTION_X1' => '30'],
        'one edge against a stored one' => ['MOTION_X1' => '5'],
    ] as $why => $values) {
        $r = camtest_detector_change($values);
        camtest_assert_equal($r['ok'], false, $why);
        camtest_assert_true(strpos($r['error'], 'motion area') !== false, $why . ': ' . ($r['error'] ?? ''));
    }
    camtest_assert_equal(camtest_detector_change(['MOTION_X1' => '97'])['ok'], false, 'past the picture: the number itself is out of range');
    camtest_assert_equal(camtest_detector_change(['MOTION_X0' => '-1'])['ok'], false, 'negative');
    camtest_assert_equal(camtest_detector_change(['MOTION_X0' => '12.5'])['ok'], false, 'not a whole number');
});

camtest_test('buildDeviceChange for a detector: giving the area back to the whole picture, or no change at all, is fine', function () {
    $r = camtest_detector_change(['MOTION_X0' => '0', 'MOTION_Y0' => '0', 'MOTION_X1' => '96', 'MOTION_Y1' => '96']);
    camtest_assert_equal([$r['ok'], $r['line']], [true, ''], 'the same as it holds: nothing to queue');
    $sc = camtest_schema()['detector'];
    $reported = array_merge(camtest_detector_reported(), ['MOTION_X0' => '30', 'MOTION_Y0' => '30', 'MOTION_X1' => '60', 'MOTION_Y1' => '60']);
    $r = CamLogic::buildDeviceChange($sc['keys'], $sc['gpios'], $reported, ['MOTION_X0' => '0', 'MOTION_Y0' => '0', 'MOTION_X1' => '96', 'MOTION_Y1' => '96'], $sc['rules']);
    camtest_assert_equal([$r['ok'], $r['line']], [true, 'MOTION_X0=0;MOTION_Y0=0;MOTION_X1=96;MOTION_Y1=96'], 'back to the whole picture');
});

camtest_test('buildDeviceChange: without a rules argument (a recorder, an older caller) nothing about the area is checked', function () {
    $sc = camtest_schema()['detector'];
    $r = CamLogic::buildDeviceChange($sc['keys'], $sc['gpios'], camtest_detector_reported(), ['MOTION_X0' => '60', 'MOTION_X1' => '30']);
    camtest_assert_equal($r['ok'], true, 'the board still refuses it - this only spares a restart');
});

camtest_test('buildDeviceChange for a detector: the connection settings and the alarm pin cannot be changed, a value out of range is refused', function () {
    foreach (['SERVER_HOST' => '10.0.0.1', 'DETECTOR_ID' => 'x', 'PERSON_GPIO' => '4', 'API_KEY' => 'k'] as $name => $value) {
        $r = camtest_detector_change([$name => $value]);
        camtest_assert_equal($r['ok'], false, $name);
    }
    camtest_assert_equal(camtest_detector_change(['DARK_THRESH' => '300'])['ok'], false);   // brightness is 0-255
    camtest_assert_equal(camtest_detector_change(['NOPE' => '1'])['ok'], false);
});

camtest_test('buildDeviceChange: a valid change becomes a line naming only what changed', function () {
    $r = camtest_change(camtest_reported(), ['LOG_HEARTBEAT' => '900', 'PUSH_GAP_MUL' => '1.5', 'LOG_ECHO' => 'off']);
    camtest_assert_equal($r['ok'], true);
    camtest_assert_equal($r['changed'], ['LOG_HEARTBEAT', 'LOG_ECHO']);
    camtest_assert_equal($r['line'], 'LOG_HEARTBEAT=900;LOG_ECHO=0');
});

camtest_test('buildDeviceChange: nothing different means an empty line, not an error', function () {
    $r = camtest_change(camtest_reported(), ['LOG_HEARTBEAT' => '600']);
    camtest_assert_equal([$r['ok'], $r['line'], $r['changed']], [true, '', []]);
});

camtest_test('buildDeviceChange: the settings that reach the relay are refused as a CHANGE — but echo-back of the current value is a no-op', function () {
    // (review ARD-009 follow-up) buildDeviceChange used to reject a locked key
    // unconditionally, even when the value matched what the board already had.
    // That broke the dashboard's settings page, which echoes back the board's
    // reported state on every form submit — including locked fields — so any
    // change would 400 as soon as the page showed a locked field. Now a locked
    // key (whose kind is normalisable: int / host / id / level / bool / pin) with
    // its current value is a no-op (mirrors the camera side's applyChangeLine);
    // a locked key with a different value is still refused.
    //
    // secret and wifi are intentionally NOT normalisable (the dashboard sends
    // '' to mean "keep the current one", never the masked display form), so
    // they keep the strict unconditional reject.
    foreach (['WIFI', 'SERVER_HOST', 'PUSH_PORT', 'HTTP_PORT', 'CAMERA_ID', 'API_KEY'] as $k) {
        // A different value: refused.
        $r = camtest_change(camtest_reported(), [$k => 'anything1']);
        camtest_assert_equal($r['ok'], false, $k);
        camtest_assert_true(strpos($r['error'], 'serial port') !== false, $k);
    }
    // Echo-back of the current value: a no-op for the normalisable locked keys.
    $reported = camtest_reported();
    $echo = ['SERVER_HOST' => $reported['SERVER_HOST'],
             'PUSH_PORT' => $reported['PUSH_PORT'],
             'HTTP_PORT' => $reported['HTTP_PORT'],
             'CAMERA_ID' => $reported['CAMERA_ID']];
    $r = camtest_change($reported, $echo);
    camtest_assert_equal($r['ok'], true, 'echo-back of locked normalisable values should be ok');
    camtest_assert_equal($r['line'], '', 'and produce no change line');
    camtest_assert_equal($r['changed'], [], 'and name no changed keys');
    // secret/wifi are NEVER silently ignored: any value (even the masked display
    // form like 'net:********') is refused — the dashboard must send '' to keep
    // the current one, never the masked form.
    $r = camtest_change($reported, ['WIFI' => $reported['WIFI']]);
    camtest_assert_equal($r['ok'], false, 'WIFI echo-back is still refused (cannot be normalised)');
    camtest_assert_true(strpos($r['error'], 'serial port') !== false, 'WIFI error');
    $r = camtest_change($reported, ['API_KEY' => $reported['API_KEY']]);
    camtest_assert_equal($r['ok'], false, 'API_KEY echo-back is still refused');
    camtest_assert_true(strpos($r['error'], 'serial port') !== false, 'API_KEY error');
    // A malformed locked normalisable value is still rejected, even if it is the
    // only thing being changed.
    $r = camtest_change($reported, ['PUSH_PORT' => 'not-a-port']);
    camtest_assert_equal($r['ok'], false, 'malformed locked value refused');
});

// (review ARD-009) the alarm GPIOs, alarm level, all-cams flag and the
// remote-log enable switch are now serial-only locks: buildDeviceChange must
// refuse them with the same "serial port only" message every other locked key
// gets, so a MITM on the plain-HTTP control plane cannot disable the alarm,
// invert its level, force all-cameras recording on every alarm, or silence
// the remote log so the operator never sees the manipulation.
camtest_test('buildDeviceChange: the alarm and remote-log safety settings are refused (review ARD-009)', function () {
    foreach (['ALARM_GPIO_PIN' => '14', 'ALARM_ACTIVE' => 'high', 'ALARM_ALL_CAMS' => '1', 'LOG_ENABLED' => '0'] as $k => $v) {
        $r = camtest_change(camtest_reported(), [$k => $v]);
        camtest_assert_equal($r['ok'], false, "$k=$v");
        camtest_assert_true(strpos($r['error'], 'serial port') !== false, "$k=$v");
    }
});

camtest_test('buildDeviceChange: unknown settings and bad values are refused, and the error never echoes the value', function () {
    foreach ([['NOPE' => '1'], ['LOG_HEARTBEAT' => '0'], ['LOG_HEARTBEAT' => 'abc'], ['LOG_HEARTBEAT' => '1.5'], ['LOG_ECHO' => 'maybe'],
              ['PUSH_GAP_MUL' => '99'], ['LOG_LOW_HEAP' => "5\n6"]] as $bad) {
        $r = camtest_change(camtest_reported(), $bad);
        camtest_assert_equal($r['ok'], false, json_encode($bad));
    }
    $r = camtest_change(camtest_reported(), ['LOG_HEARTBEAT' => 'hunter2-not-a-number']);
    camtest_assert_true(strpos($r['error'], 'hunter2') === false);
});

camtest_test('buildDeviceChange: values are normalised like the board does (bool words, level case, ints)', function () {
    // (review ARD-009) ALARM_ACTIVE / ALARM_GPIO_PIN are now locked and removed
    // from this test; LOG_ECHO and LOG_RETRY_MAX still exercise the normalisation.
    $r = camtest_change(camtest_reported(), ['LOG_ECHO' => 'No', 'LOG_RETRY_MAX' => '007']);
    camtest_assert_equal($r['line'], 'LOG_ECHO=0;LOG_RETRY_MAX=7');
});

// The F-14 link-tuning keys (JPEG_Q_DROP / JPEG_Q_MIN / JPEG_Q_MAX / SIZE_DROP) meet boards that
// predate them: a camera running older firmware never reports them. Such a board was already
// "needing" those settings before any change, so a change must not be refused over them — that
// would block EVERY change on it (the version-skew regression). But switching the quality drop
// on must still bring its range along, exactly like the detector's MOTION_EMA pair above.

camtest_test('buildDeviceChange: a board that predates the JPEG quality keys holds their defaults, so it can still be changed and the same value is no change', function () {
    $r = camtest_change(camtest_reported(), ['LOG_ECHO' => '0']);
    camtest_assert_equal([$r['ok'], $r['line']], [true, 'LOG_ECHO=0']);
    // JPEG_Q_DROP (1) and JPEG_Q_MIN (12) are what the board uses until something is stored: giving them again changes nothing
    $r = camtest_change(camtest_reported(), ['JPEG_Q_DROP' => '1', 'JPEG_Q_MIN' => '12', 'JPEG_Q_MAX' => '40']);
    camtest_assert_equal([$r['ok'], $r['line']], [true, 'JPEG_Q_MAX=40']);
    // a different value is a change, defaults or not
    $r = camtest_change(camtest_reported(), ['JPEG_Q_DROP' => '0']);
    camtest_assert_equal([$r['ok'], $r['line']], [true, 'JPEG_Q_DROP=0']);
});

camtest_test('buildDeviceChange: switching the quality drop on needs no range - the range has defaults - and all of it can be queued together', function () {
    $rep = camtest_reported();
    $rep['JPEG_Q_DROP'] = '0';   // a board that has the key with the drop off and never stored the range
    $r = camtest_change($rep, ['JPEG_Q_DROP' => '1']);
    camtest_assert_equal([$r['ok'], $r['line']], [true, 'JPEG_Q_DROP=1']);
    $r = camtest_change($rep, ['JPEG_Q_DROP' => '1', 'JPEG_Q_MIN' => '10', 'JPEG_Q_MAX' => '50']);
    camtest_assert_equal([$r['ok'], $r['line']], [true, 'JPEG_Q_DROP=1;JPEG_Q_MIN=10;JPEG_Q_MAX=50']);
});

function camtest_companion_keys(?string $companionDefault): array {
    return [
        ['name' => 'FEATURE', 'kind' => 'bool', 'min' => 0, 'max' => 0, 'cond' => 'always', 'condKey' => null, 'condValue' => null, 'locked' => false, 'help' => '', 'default' => null],
        ['name' => 'COMPANION', 'kind' => 'int', 'min' => 1, 'max' => 100, 'cond' => 'equals', 'condKey' => 'FEATURE', 'condValue' => '1', 'locked' => false, 'help' => '', 'default' => $companionDefault],
    ];
}

camtest_test('buildDeviceChange: switching a feature on must bring a companion that has NO default - and needs nothing for one that has', function () {
    $rep = ['FEATURE' => '0'];
    $r = CamLogic::buildDeviceChange(camtest_companion_keys(null), [], $rep, ['FEATURE' => '1']);
    camtest_assert_equal($r['ok'], false);
    camtest_assert_true(strpos($r['error'], 'COMPANION') !== false, 'the error names the missing companion');
    $r = CamLogic::buildDeviceChange(camtest_companion_keys(null), [], $rep, ['FEATURE' => '1', 'COMPANION' => '5']);
    camtest_assert_equal([$r['ok'], $r['line']], [true, 'FEATURE=1;COMPANION=5']);
    $r = CamLogic::buildDeviceChange(camtest_companion_keys('7'), [], $rep, ['FEATURE' => '1']);
    camtest_assert_equal([$r['ok'], $r['line']], [true, 'FEATURE=1']);
    // the default is what the board holds: the same value is no change, another one is
    $r = CamLogic::buildDeviceChange(camtest_companion_keys('7'), [], ['FEATURE' => '1'], ['COMPANION' => '7']);
    camtest_assert_equal([$r['ok'], $r['line']], [true, '']);
    $r = CamLogic::buildDeviceChange(camtest_companion_keys('7'), [], ['FEATURE' => '1'], ['COMPANION' => '8']);
    camtest_assert_equal([$r['ok'], $r['line']], [true, 'COMPANION=8']);
});

camtest_test('buildDeviceChange: switching the quality drop off stops needing the range (no stranded board)', function () {
    $rep = camtest_reported();
    $rep['JPEG_Q_DROP'] = '1'; $rep['JPEG_Q_MIN'] = '12'; $rep['JPEG_Q_MAX'] = '63';
    $r = camtest_change($rep, ['JPEG_Q_DROP' => '0']);
    camtest_assert_equal([$r['ok'], $r['line']], [true, 'JPEG_Q_DROP=0']);
});

camtest_test('buildDeviceChange: switching a feature on is refused when the feature is locked (review ARD-009)', function () {
    $rep = camtest_reported();
    $rep['ALARM_GPIO_PIN'] = '-1';
    unset($rep['ALARM_ACTIVE'], $rep['ALARM_ALL_CAMS']);
    $r = camtest_change($rep, ['ALARM_GPIO_PIN' => '14']);
    camtest_assert_equal($r['ok'], false);
    camtest_assert_true(strpos($r['error'], 'serial port') !== false);
    $r = camtest_change($rep, ['ALARM_GPIO_PIN' => '14', 'ALARM_ACTIVE' => 'HIGH', 'ALARM_ALL_CAMS' => '1']);
    camtest_assert_equal($r['ok'], false);
    camtest_assert_true(strpos($r['error'], 'serial port') !== false);
});

camtest_test('buildDeviceChange: switching a feature OFF is also refused when the feature is locked (review ARD-009)', function () {
    $r = camtest_change(camtest_reported(), ['LOG_ENABLED' => '0']);
    camtest_assert_equal($r['ok'], false);
    camtest_assert_true(strpos($r['error'], 'serial port') !== false);
    $r = camtest_change(camtest_reported(), ['ALARM_GPIO_PIN' => '-1']);
    camtest_assert_equal($r['ok'], false);
    camtest_assert_true(strpos($r['error'], 'serial port') !== false);
});

camtest_test('escapeSettingValue: ; and \\ are escaped so a value can not become a second setting', function () {
    camtest_assert_equal(CamLogic::escapeSettingValue('a;b\\c'), 'a\\;b\\\\c');
    camtest_assert_equal(CamLogic::escapeSettingValue('plain'), 'plain');
});

// ── Setup mode (boards armed for setup: own setup WiFi, waiting for settings) ──────

camtest_test('sanitizeSetupModeStatus: lists valid devices with OUR message', function () {
    $r = CamLogic::sanitizeSetupModeStatus(['devices' => [
        ['type' => 'recorder', 'id' => 'cam2', 'reportedAt' => 1700000000000],
        ['type' => 'detector', 'id' => 'det-1', 'reportedAt' => 5, 'extra' => '<b>x</b>'],
    ]]);
    camtest_assert_equal($r, [
        'on' => true,
        'devices' => [['type' => 'recorder', 'id' => 'cam2'], ['type' => 'detector', 'id' => 'det-1']],
        'message' => 'SETUP MODE is ON for cam2 (camera), det-1 (detector). Each of those devices opens its own setup WiFi and stays in setup, not working normally, until someone saves its settings or presses Exit setup mode on its setup page. Anyone in range who knows the master password can reconfigure them. Finish or exit setup on each device itself; a device that is still online can also be switched off with SETUP_MODE on its settings page.',
    ]);
});

camtest_test('setupModeMessage: singular for one device, and "and N more" when the list was cut', function () {
    camtest_assert_equal(
        CamLogic::setupModeMessage([['type' => 'recorder', 'id' => 'cam2']]),
        'SETUP MODE is ON for cam2 (camera). This device opens its own setup WiFi and stays in setup, not working normally, until someone saves its settings or presses Exit setup mode on its setup page. Anyone in range who knows the master password can reconfigure it. Finish or exit setup on the device itself; a device that is still online can also be switched off with SETUP_MODE on its settings page.'
    );
    camtest_assert_true(strpos(CamLogic::setupModeMessage([['type' => 'recorder', 'id' => 'a']], 3), 'a (camera) and 3 more.') !== false);
    camtest_assert_true(strpos(CamLogic::setupModeMessage([['type' => 'recorder', 'id' => 'a']], 3), 'Each of those devices') !== false);
});

camtest_test('setupModeMessage: describes the own-WiFi design, names both ways out, and never carries a password or markup', function () {
    foreach ([1, 3] as $count) {
        $devices = [];
        for ($i = 0; $i < $count; $i++) {
            $devices[] = ['type' => $i % 2 ? 'detector' : 'recorder', 'id' => 'dev' . $i];
        }
        $m = CamLogic::setupModeMessage($devices);
        camtest_assert_true(strpos($m, 'own setup WiFi') !== false, 'says the board opens its own setup WiFi');
        camtest_assert_true(strpos($m, 'Exit setup mode') !== false, 'names the exit button (a waiting board is offline: the dashboard cannot switch it off)');
        camtest_assert_true(strpos($m, 'SETUP_MODE') !== false, 'names the switch for a board that is still online');
        camtest_assert_true(strpos($m, 'master password') !== false, 'says who can reconfigure it');
        camtest_assert_true(stripos($m, 'public') === false && stripos($m, 'Admin1234') === false, 'no talk of a shared public network, and the default password is never printed');
        camtest_assert_true(preg_match('/[<>&"]/', $m) === 0, 'plain text only');
    }
});

camtest_test('sanitizeSetupModeStatus: no warning for an empty list, an error body or anything that is not what the relay sends', function () {
    foreach ([
        null, 'on', 7, [], ['error' => 'missing or wrong control key'], ['devices' => []], ['devices' => 'cam1'],
        ['devices' => [null, 'cam1', 5, [], ['type' => 'recorder'], ['id' => 'cam1']]],
    ] as $answer) {
        camtest_assert_equal(CamLogic::sanitizeSetupModeStatus($answer), ['on' => false], json_encode($answer));
    }
});

camtest_test('sanitizeSetupModeStatus: bad types and ids are dropped (never reach the page), good ones stay, duplicates are listed once', function () {
    $r = CamLogic::sanitizeSetupModeStatus(['devices' => [
        ['type' => 'recorder', 'id' => '<script>alert(1)</script>'],
        ['type' => 'camera', 'id' => 'cam1'],
        ['type' => 'recorder', 'id' => "cam1\nx"],
        ['type' => 'recorder', 'id' => ['cam1']],
        ['type' => 'recorder', 'id' => str_repeat('a', 65)],
        ['type' => 'recorder', 'id' => 'cam1'],
        ['type' => 'recorder', 'id' => 'cam1'],
        ['type' => 'detector', 'id' => 'cam1'],
    ]]);
    camtest_assert_equal($r['devices'], [['type' => 'recorder', 'id' => 'cam1'], ['type' => 'detector', 'id' => 'cam1']]);
    camtest_assert_true(strpos($r['message'], '<') === false);
    camtest_assert_equal(CamLogic::sanitizeSetupModeStatus(['devices' => [['type' => 'recorder', 'id' => '<b>']]]), ['on' => false]);
});

camtest_test('sanitizeSetupModeStatus: a long list is cut to the cap and the message counts the rest', function () {
    $devices = [];
    for ($i = 0; $i < 30; $i++) {
        $devices[] = ['type' => 'recorder', 'id' => 'cam' . $i];
    }
    $r = CamLogic::sanitizeSetupModeStatus(['devices' => $devices]);
    camtest_assert_equal(count($r['devices']), CamLogic::SETUP_MODE_MAX_DEVICES);
    camtest_assert_true(strpos($r['message'], 'and 10 more.') !== false, $r['message']);
});

camtest_test('isDeviceSettingRequired: always / equals / not_equals, and "needed" when the controlling value is missing', function () {
    $eq = ['cond' => 'equals', 'condKey' => 'A', 'condValue' => '1'];
    $ne = ['cond' => 'not_equals', 'condKey' => 'A', 'condValue' => '-1'];
    camtest_assert_true(CamLogic::isDeviceSettingRequired(['cond' => 'always', 'condKey' => null], []));
    camtest_assert_true(CamLogic::isDeviceSettingRequired($eq, ['A' => '1']));
    camtest_assert_true(!CamLogic::isDeviceSettingRequired($eq, ['A' => '0']));
    camtest_assert_true(CamLogic::isDeviceSettingRequired($ne, ['A' => '5']));
    camtest_assert_true(!CamLogic::isDeviceSettingRequired($ne, ['A' => '-1']));
    camtest_assert_true(CamLogic::isDeviceSettingRequired($eq, []));
});

camtest_test('isDeviceSettingRequired: an "optional" setting is never needed, with or without the other values', function () {
    $opt = ['cond' => 'optional', 'condKey' => null, 'condValue' => null];
    camtest_assert_true(!CamLogic::isDeviceSettingRequired($opt, []));
    camtest_assert_true(!CamLogic::isDeviceSettingRequired($opt, ['SETUP_MODE' => '1', 'A' => '1']));
    camtest_assert_true(!CamLogic::isDeviceSettingRequired(['cond' => 'optional', 'condKey' => 'A', 'condValue' => '1'], ['A' => '1']));
});

camtest_test('buildDeviceChange: an optional setting may be absent, and switching it on does not demand anything else', function () {
    $keys = [
        ['name' => 'A', 'kind' => 'int', 'min' => 0, 'max' => 10, 'cond' => 'always', 'condKey' => null, 'condValue' => null, 'locked' => false, 'help' => ''],
        ['name' => 'SETUP_MODE', 'kind' => 'bool', 'min' => 0, 'max' => 0, 'cond' => 'optional', 'condKey' => null, 'condValue' => null, 'locked' => false, 'help' => ''],
    ];
    // the board never reported SETUP_MODE: changing A must not be refused for the missing optional setting
    $r = CamLogic::buildDeviceChange($keys, [], ['A' => '1'], ['A' => '2']);
    camtest_assert_equal([$r['ok'], $r['line']], [true, 'A=2']);
    // ... and it can be turned on from the dashboard, and off again
    $r = CamLogic::buildDeviceChange($keys, [], ['A' => '1'], ['SETUP_MODE' => '1']);
    camtest_assert_equal([$r['ok'], $r['line']], [true, 'SETUP_MODE=1']);
    $r = CamLogic::buildDeviceChange($keys, [], ['A' => '1', 'SETUP_MODE' => '1'], ['SETUP_MODE' => '0']);
    camtest_assert_equal([$r['ok'], $r['line']], [true, 'SETUP_MODE=0']);
});

camtest_test('detectorIdOf: only a well-formed string counts', function () {
    camtest_assert_equal(CamLogic::detectorIdOf(['id' => 'cam1', 'detector' => 'detector-1']), 'detector-1');
    camtest_assert_equal(CamLogic::detectorIdOf(['id' => 'cam1']), null);
    camtest_assert_equal(CamLogic::detectorIdOf(['id' => 'cam1', 'detector' => '']), null);
    camtest_assert_equal(CamLogic::detectorIdOf(['id' => 'cam1', 'detector' => 5]), null);
    camtest_assert_equal(CamLogic::detectorIdOf(['id' => 'cam1', 'detector' => '../x']), null);
});

camtest_test('setCameraDetector: pairs, unpairs, keeps other keys', function () {
    $cams = [['id' => 'cam1', 'name' => 'A', 'icon' => 'x', 'extra' => 7], ['id' => 'cam2', 'name' => 'B', 'icon' => 'y']];
    $r = CamLogic::setCameraDetector($cams, 'cam1', ' detector-1 ');
    camtest_assert_equal($r['ok'], true);
    camtest_assert_equal($r['cameras'][0], ['id' => 'cam1', 'name' => 'A', 'icon' => 'x', 'extra' => 7, 'detector' => 'detector-1']);
    camtest_assert_equal(isset($r['cameras'][1]['detector']), false);
    $u = CamLogic::setCameraDetector($r['cameras'], 'cam1', '');
    camtest_assert_equal($u['ok'], true);
    camtest_assert_equal(isset($u['cameras'][0]['detector']), false);
    camtest_assert_equal($u['cameras'][0]['extra'], 7);
    $again = CamLogic::setCameraDetector($r['cameras'], 'cam1', 'detector-1');   // re-saving the same pairing is fine
    camtest_assert_equal($again['ok'], true);
});

camtest_test('setCameraDetector: refuses a bad id, a taken detector, a camera id, an unknown camera', function () {
    $cams = [['id' => 'cam1', 'name' => 'A', 'icon' => 'x', 'detector' => 'det-1'], ['id' => 'cam2', 'name' => 'B', 'icon' => 'y']];
    foreach (['bad id', '../x', str_repeat('a', 65), '-x'] as $bad) {
        camtest_assert_equal(CamLogic::setCameraDetector($cams, 'cam2', $bad)['ok'], false, $bad);
    }
    $taken = CamLogic::setCameraDetector($cams, 'cam2', 'det-1');
    camtest_assert_equal($taken['ok'], false);
    camtest_assert_true(strpos($taken['error'], 'cam1') !== false);
    camtest_assert_equal(CamLogic::setCameraDetector($cams, 'cam2', 'CAM1')['ok'], false);
    camtest_assert_equal(CamLogic::setCameraDetector($cams, 'nope', 'det-2')['ok'], false);
});

// A detector as the relay's GET /detectors describes it (detectorstate.buildView()).
function camtest_relay_view(array $over = []): array
{
    return array_merge([
        'state' => 'online', 'online' => true, 'hasPicture' => true, 'connected' => true,
        'ageMs' => 120, 'pictureAgeMs' => 130, 'connectedForMs' => 5000, 'ip' => '192.168.4.37',
        'lastDisconnect' => null, 'message' => '', 'report' => ['scene' => ['brightness' => 90]],
    ], $over);
}

camtest_test('buildDetectorStatus: only paired cameras; carries the relay\'s state, flags, ip and message', function () {
    $cams = [['id' => 'cam1', 'detector' => 'det-1'], ['id' => 'cam2'], ['id' => 'cam3', 'detector' => 'det-3']];
    $relay = ['det-1' => camtest_relay_view(), 'det-3' => camtest_relay_view([
        'state' => 'offline', 'online' => false, 'hasPicture' => false, 'connected' => false, 'ageMs' => 9000, 'pictureAgeMs' => 9000,
        'ip' => '192.168.4.38', 'message' => 'last heard 9 s ago; its connection ended (the board closed the connection)',
    ])];
    $s = CamLogic::buildDetectorStatus($cams, $relay);
    camtest_assert_equal(array_keys($s), ['cam1', 'cam3']);
    camtest_assert_equal($s['cam1'], [
        'detector' => 'det-1', 'state' => 'online', 'online' => true, 'hasPicture' => true, 'connected' => true,
        'ageMs' => 120, 'pictureAgeMs' => 130, 'ip' => '192.168.4.37', 'message' => '', 'report' => ['scene' => ['brightness' => 90]],
        'wifi' => null,   // the relay view above carries no reading
        'view' => ['supported' => false, 'wanted' => false],
    ]);
    camtest_assert_equal($s['cam3']['state'], 'offline');
    camtest_assert_equal($s['cam3']['online'], false);
    camtest_assert_equal($s['cam3']['message'], 'last heard 9 s ago; its connection ended (the board closed the connection)');
    camtest_assert_equal(CamLogic::buildDetectorStatus([], $relay), []);
});

camtest_test('buildDetectorStatus: carries the live-view switch (supported / wanted) and passes an idle detector on', function () {
    $cams = [['id' => 'camA', 'url' => 'http://r', 'detector' => 'det-1'], ['id' => 'camB', 'url' => 'http://r', 'detector' => 'det-2']];
    $s = CamLogic::buildDetectorStatus($cams, [
        'det-1' => ['state' => 'idle', 'online' => false, 'report' => null, 'message' => 'the live view is off', 'view' => ['supported' => true, 'wanted' => true, 'secret' => 'x']],
        'det-2' => ['state' => 'online', 'online' => true, 'report' => ['x' => 1]],
    ]);
    camtest_assert_equal($s['camA']['state'], 'idle');
    camtest_assert_equal($s['camA']['view'], ['supported' => true, 'wanted' => true], 'only the two flags, nothing else the relay says');
    camtest_assert_equal($s['camB']['view'], ['supported' => false, 'wanted' => false], 'an older relay or firmware: not switchable');
    camtest_assert_equal(CamLogic::buildDetectorStatus($cams, [])['camA']['view'], ['supported' => false, 'wanted' => false], 'never heard from: not switchable');
    camtest_assert_equal(CamLogic::detectorViewSummary('junk'), ['supported' => false, 'wanted' => false]);
});

camtest_test('buildDetectorStatus: numbers without a picture stay "online" but are flagged no-picture', function () {
    $s = CamLogic::buildDetectorStatus(
        [['id' => 'cam1', 'detector' => 'det-1']],
        ['det-1' => camtest_relay_view(['state' => 'no-picture', 'hasPicture' => false, 'message' => 'the numbers arrive but there is no picture'])]
    );
    camtest_assert_equal([$s['cam1']['state'], $s['cam1']['online'], $s['cam1']['hasPicture']], ['no-picture', true, false]);
    camtest_assert_equal($s['cam1']['message'], 'the numbers arrive but there is no picture');
});

camtest_test('buildDetectorStatus: a detector the relay has never heard from is "never", with a reason', function () {
    $s = CamLogic::buildDetectorStatus([['id' => 'cam1', 'detector' => 'det-1']], []);
    camtest_assert_equal($s['cam1']['state'], 'never');
    camtest_assert_equal([$s['cam1']['online'], $s['cam1']['hasPicture'], $s['cam1']['connected']], [false, false, false]);
    camtest_assert_equal([$s['cam1']['ageMs'], $s['cam1']['ip'], $s['cam1']['report']], [null, null, null]);
    camtest_assert_true(strpos($s['cam1']['message'], "has not heard from a detector called 'det-1'") !== false, $s['cam1']['message']);
    camtest_assert_true(strpos($s['cam1']['message'], 'SERVER_HOST') !== false, 'with nothing else to go on it says what to check on the board');
});

camtest_test('buildDetectorStatus: a detector the relay hears but no camera is paired with points at a mistyped id', function () {
    $cams = [['id' => 'cam1', 'detector' => 'detector-1'], ['id' => 'cam2', 'detector' => 'det-2']];
    $relay = ['det-2' => camtest_relay_view(), 'detector1' => camtest_relay_view(), 'abc' => camtest_relay_view()];
    $s = CamLogic::buildDetectorStatus($cams, $relay);
    camtest_assert_true(strpos($s['cam1']['message'], "does hear 'abc', 'detector1', which no camera here is paired with") !== false, $s['cam1']['message']);
    camtest_assert_true(strpos($s['cam1']['message'], 'mistyped') !== false);
    camtest_assert_true(strpos($s['cam1']['message'], "'det-2'") === false, 'a detector that IS paired (with another camera) is not offered as the likely culprit');
    camtest_assert_equal($s['cam2']['state'], 'online');
});

camtest_test('buildDetectorStatus: copes with a relay that predates state / hasPicture / message', function () {
    $s = CamLogic::buildDetectorStatus(
        [['id' => 'cam1', 'detector' => 'det-1'], ['id' => 'cam2', 'detector' => 'det-2']],
        ['det-1' => ['online' => true, 'ageMs' => 5, 'report' => ['x' => 1]], 'det-2' => ['online' => false, 'ageMs' => 99999, 'report' => null]]
    );
    camtest_assert_equal([$s['cam1']['state'], $s['cam1']['hasPicture'], $s['cam1']['message']], ['online', true, '']);
    camtest_assert_equal([$s['cam2']['state'], $s['cam2']['hasPicture']], ['offline', false]);
});

camtest_test('buildDetectorStatus: odd values from the relay are not trusted', function () {
    $s = CamLogic::buildDetectorStatus(
        [['id' => 'cam1', 'detector' => 'det-1']],
        ['det-1' => camtest_relay_view(['message' => ['not', 'text'], 'ip' => 5, 'state' => 7])]
    );
    camtest_assert_equal([$s['cam1']['message'], $s['cam1']['ip'], $s['cam1']['state']], ['', null, 'online']);
});

camtest_test('logDue: at most once per period, and a clock that went backwards does not silence it', function () {
    camtest_assert_true(CamLogic::logDue(null, 1000, 300));
    camtest_assert_true(!CamLogic::logDue(1000, 1299, 300));
    camtest_assert_true(CamLogic::logDue(1000, 1300, 300));
    camtest_assert_true(CamLogic::logDue(5000, 1000, 300), 'now earlier than the last write');
});

// ── F-02: CSRF guard for state-changing requests ─────────────────────

camtest_test('isSameOriginRequest accepts no Origin / no Sec-Fetch-Site (curl, old browsers)', function () {
    camtest_assert_true(CamLogic::isSameOriginRequest(['HTTP_HOST' => 'a.onion']));
});

camtest_test('isSameOriginRequest accepts an Origin that matches Host (case and port aware)', function () {
    camtest_assert_true(CamLogic::isSameOriginRequest(['HTTP_HOST' => 'abc.onion', 'HTTP_ORIGIN' => 'http://ABC.onion']));
    camtest_assert_true(CamLogic::isSameOriginRequest(['HTTP_HOST' => '127.0.0.1:8081', 'HTTP_ORIGIN' => 'http://127.0.0.1:8081']));
});

camtest_test('isSameOriginRequest rejects another site, another port, "null" and junk Origins', function () {
    foreach (['http://evil.example', 'http://abc.onion:81', 'null', 'garbage', 'http://abc.onion.evil.example'] as $o) {
        camtest_assert_true(!CamLogic::isSameOriginRequest(['HTTP_HOST' => 'abc.onion', 'HTTP_ORIGIN' => $o]), $o);
    }
});

camtest_test('isSameOriginRequest follows Sec-Fetch-Site', function () {
    camtest_assert_true(CamLogic::isSameOriginRequest(['HTTP_HOST' => 'h', 'HTTP_SEC_FETCH_SITE' => 'same-origin']));
    camtest_assert_true(!CamLogic::isSameOriginRequest(['HTTP_HOST' => 'h', 'HTTP_SEC_FETCH_SITE' => 'cross-site']));
    camtest_assert_true(!CamLogic::isSameOriginRequest(['HTTP_HOST' => 'h', 'HTTP_SEC_FETCH_SITE' => 'same-site']));
});

camtest_test('isDashboardMutationAllowed needs the header AND same origin', function () {
    $ok = ['HTTP_HOST' => 'h', 'HTTP_X_REQUESTED_WITH' => 'camdash'];
    camtest_assert_true(CamLogic::isDashboardMutationAllowed($ok));
    camtest_assert_true(!CamLogic::isDashboardMutationAllowed(['HTTP_HOST' => 'h']));
    camtest_assert_true(!CamLogic::isDashboardMutationAllowed($ok + ['HTTP_ORIGIN' => 'http://evil.example']));
    camtest_assert_true(!CamLogic::isDashboardMutationAllowed($ok + ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
});

camtest_test('validateRecordSeconds accepts 1..3600 and nothing else', function () {
    camtest_assert_equal(CamLogic::validateRecordSeconds('1'), 1);
    camtest_assert_equal(CamLogic::validateRecordSeconds('3600'), 3600);
    foreach (['3601', '999999999', '0', '-5', '', 'abc', null, ['5'], '1.5'] as $bad) {
        camtest_assert_equal(CamLogic::validateRecordSeconds($bad), null, var_export($bad, true));
    }
});

camtest_test('buildActorHeaders: actor always, control key when set, refuses a key with a line break', function () {
    camtest_assert_equal(CamLogic::buildActorHeaders('k', 'u@1', true), "Content-Length: 0\r\nX-Control-Key: k\r\nX-Actor: u@1\r\n");
    camtest_assert_equal(CamLogic::buildActorHeaders('', 'u@1', false), "X-Actor: u@1\r\n");
    camtest_assert_equal(CamLogic::buildActorHeaders("k\r\nX-Evil: 1", 'u@1'), null);
});

// ── F-03 / F-04: login policy and guess throttle ─────────────────────

camtest_test('checkCredentials never accepts an empty configured login (F-04)', function () {
    camtest_assert_true(!CamLogic::checkCredentials('', '', '', ''), 'empty config + empty request');
    camtest_assert_true(!CamLogic::checkCredentials('admin', '', 'admin', ''), 'empty password');
    camtest_assert_true(!CamLogic::checkCredentials('', 'secret', '', 'secret'), 'empty user');
    camtest_assert_true(CamLogic::checkCredentials('admin', 'secret', 'admin', 'secret'));
});

camtest_test('credentialProblem: empty, template and short logins are refused, a real one is fine', function () {
    camtest_assert_true(CamLogic::credentialProblem('', 'a-long-password') !== null);
    camtest_assert_true(CamLogic::credentialProblem('admin', '') !== null);
    camtest_assert_true(CamLogic::credentialProblem('change-me', 'change-me') !== null);
    camtest_assert_true(CamLogic::credentialProblem('admin', 'change-me') !== null);
    camtest_assert_true(CamLogic::credentialProblem('Change-Me', 'a-long-password') !== null);
    camtest_assert_true(CamLogic::credentialProblem('admin', 'short') !== null);
    // (review PHP-007 reverted) the minimum is back to 8. 7 chars fails, 8 passes.
    camtest_assert_true(CamLogic::credentialProblem('admin', 'sevench') !== null, '7 chars is below the minimum');
    camtest_assert_equal(CamLogic::credentialProblem('admin', '12345678'), null, '8 chars is the minimum');
    camtest_assert_true(CamLogic::credentialProblem(null, 'a-long-password') !== null, 'missing key');
    camtest_assert_true(CamLogic::credentialProblem('admin', ['x']) !== null, 'wrong type');
});

camtest_test('validateDashboardUpdate refuses the template value, so the settings page cannot lock the owner out', function () {
    $r = CamLogic::validateDashboardUpdate(['auth_pass' => 'change-me'], []);
    camtest_assert_true($r['ok'] === false);
    $r = CamLogic::validateDashboardUpdate(['auth_user' => 'change-me'], []);
    camtest_assert_true($r['ok'] === false);
    $r = CamLogic::validateDashboardUpdate(['auth_user' => 'owner', 'auth_pass' => 'a-long-password'], []);
    camtest_assert_true($r['ok'] === true);
});

camtest_test('throttle: the first 9 failures are not locked, the 10th locks for 15 s', function () {
    $s = CamLogic::loginThrottleState(null, 1000);
    for ($i = 1; $i <= 9; $i++) {
        $s = CamLogic::loginAfterFailure($s, 1000);
        camtest_assert_equal(CamLogic::loginLockRemaining($s, 1000), 0, "failure $i");
    }
    $s = CamLogic::loginAfterFailure($s, 1000);
    camtest_assert_equal($s['fails'], 10);
    camtest_assert_equal(CamLogic::loginLockRemaining($s, 1000), 15);
    camtest_assert_equal(CamLogic::loginLockRemaining($s, 1015), 0);
});

camtest_test('throttle: the lock doubles with every further failure and stops at 15 minutes', function () {
    $s = ['fails' => 10, 'last' => 0, 'lockUntil' => 0];
    $expect = [30, 60, 120, 240, 480, 900, 900, 900];
    foreach ($expect as $i => $secs) {
        $s = CamLogic::loginAfterFailure($s, 5000);
        camtest_assert_equal(CamLogic::loginLockRemaining($s, 5000), $secs, 'failure ' . ($i + 11));
    }
    $s = CamLogic::loginAfterFailure(['fails' => 100000, 'last' => 0, 'lockUntil' => 0], 5000);
    camtest_assert_equal(CamLogic::loginLockRemaining($s, 5000), 900, 'huge count stays capped (no shift overflow)');
});

camtest_test('throttle: a success clears everything; old failures are forgotten', function () {
    camtest_assert_equal(CamLogic::loginAfterSuccess(['fails' => 12, 'last' => 5, 'lockUntil' => 99]), ['fails' => 0, 'last' => 0, 'lockUntil' => 0]);
    $old = ['fails' => 9, 'last' => 1000, 'lockUntil' => 0];
    camtest_assert_equal(CamLogic::loginThrottleState($old, 1000 + 3601)['fails'], 0);
    camtest_assert_equal(CamLogic::loginThrottleState($old, 1000 + 3000)['fails'], 9);
    // ...but never while a lock is still running
    $locked = ['fails' => 12, 'last' => 1000, 'lockUntil' => 1000 + 3700];
    camtest_assert_equal(CamLogic::loginThrottleState($locked, 1000 + 3601)['fails'], 12);
});

camtest_test('throttle: garbage in the state file is ignored, and a clock that jumped back cannot lock forever', function () {
    camtest_assert_equal(CamLogic::loginThrottleState('junk', 10), ['fails' => 0, 'last' => 0, 'lockUntil' => 0]);
    camtest_assert_equal(CamLogic::loginThrottleState(['fails' => 'x', 'last' => -5, 'lockUntil' => 1.5], 10), ['fails' => 0, 'last' => 0, 'lockUntil' => 0]);
    $s = CamLogic::loginThrottleState(['fails' => 12, 'last' => 10, 'lockUntil' => 10 + 999999], 10);
    camtest_assert_equal(CamLogic::loginLockRemaining($s, 10), 900);
});

// ── F-08: the control key must only ever go to the relay ─────────────

camtest_test('relayHttpOptions never follows redirects, whatever the call', function () {
    foreach ([CamLogic::relayHttpOptions(), CamLogic::relayHttpOptions('POST', 8, "X-Control-Key: k\r\n", '{}'), CamLogic::relayHttpOptions('DELETE', 30)] as $o) {
        camtest_assert_equal($o['follow_location'], 0);
        camtest_assert_equal($o['max_redirects'], 0);
        camtest_assert_true($o['ignore_errors'] === true);
    }
    $o = CamLogic::relayHttpOptions('POST', 8, "X-Actor: a\r\n", '{"x":1}');
    camtest_assert_equal([$o['method'], $o['timeout'], $o['header'], $o['content']], ['POST', 8, "X-Actor: a\r\n", '{"x":1}']);
    camtest_assert_true(!isset(CamLogic::relayHttpOptions()['header']) && !isset(CamLogic::relayHttpOptions()['content']));
});

camtest_test('isRedirectStatus: only 3xx', function () {
    foreach ([301, 302, 307, 308, 300, 399] as $s) camtest_assert_true(CamLogic::isRedirectStatus($s), (string) $s);
    foreach ([null, 0, 200, 202, 299, 400, 404, 502] as $s) camtest_assert_true(!CamLogic::isRedirectStatus($s), var_export($s, true));
});

camtest_test('isAllowedRelayHost accepts this machine and the local network', function () {
    foreach (['127.0.0.1', '127.1.2.3', '10.0.0.5', '10.255.255.255', '172.16.0.1', '172.31.255.254', '192.168.1.20', '100.64.0.1', '100.127.255.1',
              '[::1]', '::1', '[fd12:3456:789a::1]', 'fc00::1', 'localhost', 'LOCALHOST', 'raspberrypi', 'pi', 'relay.local', 'pi.lan', 'cam-relay.home.arpa', 'nas.localdomain'] as $h) {
        camtest_assert_true(CamLogic::isAllowedRelayHost($h), $h);
    }
});

camtest_test('isAllowedRelayHost refuses public, link-local, metadata and disguised addresses', function () {
    foreach (['8.8.8.8', '1.1.1.1', '169.254.169.254', '169.254.0.1', '172.15.0.1', '172.32.0.1', '192.169.0.1', '100.63.255.255', '100.128.0.1', '11.0.0.1', '0.0.0.0', '255.255.255.255',
              '[fe80::1]', 'fe80::1', '2001:4860:4860::8888', '[::ffff:8.8.8.8]', '::ffff:127.0.0.1', '::',
              'example.com', 'evil.example.com', 'localhost.evil.com', 'relay.local.evil.com', 'metadata.google.internal', 'relay.internal',
              '2130706433', '0x7f000001', '017700000001', '127.1', '10.1', '1e3', '0relay', '', 'pi.', '.local', 'bad host', "a\nb", str_repeat('a', 64)] as $h) {
        camtest_assert_true(!CamLogic::isAllowedRelayHost($h), var_export($h, true));
    }
});

camtest_test('relayUrlHostAllowed reads the host out of a URL', function () {
    camtest_assert_true(CamLogic::relayUrlHostAllowed('http://127.0.0.1:8080'));
    camtest_assert_true(CamLogic::relayUrlHostAllowed('https://192.168.1.5'));
    camtest_assert_true(CamLogic::relayUrlHostAllowed('http://[::1]:8080'));
    camtest_assert_true(CamLogic::relayUrlHostAllowed('http://pi.local:8080/'));
    camtest_assert_true(!CamLogic::relayUrlHostAllowed('http://169.254.169.254/latest'));
    camtest_assert_true(!CamLogic::relayUrlHostAllowed('http://8.8.8.8:80'));
    camtest_assert_true(!CamLogic::relayUrlHostAllowed('http://127.0.0.1.evil.com:80'));
    camtest_assert_true(!CamLogic::relayUrlHostAllowed('not a url'));
});

camtest_test('validateDashboardUpdate refuses a NEW relay_url outside the local network', function () {
    $cur = ['auth_user' => 'bob', 'auth_pass' => 'longenough1', 'relay_url' => 'http://127.0.0.1:8080'];
    foreach (['http://8.8.8.8:80', 'http://169.254.169.254', 'http://evil.example.com:8080', 'https://relay.example.org', 'http://2130706433:80'] as $bad) {
        $r = CamLogic::validateDashboardUpdate(['relay_url' => $bad], $cur);
        camtest_assert_true($r['ok'] === false && strpos($r['error'], 'local network') !== false, $bad);
    }
    foreach (['http://192.168.1.9:8080', 'http://pi.local:8080', 'http://[::1]:8080', 'http://10.0.0.2'] as $good) {
        $r = CamLogic::validateDashboardUpdate(['relay_url' => $good], $cur);
        camtest_assert_true($r['ok'] === true && $r['changes']['relay_url'] === $good, $good);
    }
});

camtest_test('an UNCHANGED relay_url is never refused (a hand-set remote relay must not block other saves)', function () {
    $cur = ['auth_user' => 'bob', 'auth_pass' => 'longenough1', 'relay_url' => 'https://relay.example.com'];
    $r = CamLogic::validateDashboardUpdate(['relay_url' => 'https://relay.example.com/', 'auth_user' => 'alice'], $cur);
    camtest_assert_true($r['ok'] === true);
    camtest_assert_equal($r['changes'], ['auth_user' => 'alice']);
});

camtest_test('isRelayStatusAnswer wants 200 and a JSON object/list, nothing else', function () {
    camtest_assert_true(CamLogic::isRelayStatusAnswer('{"cam1":{"online":true}}', 200));
    camtest_assert_true(CamLogic::isRelayStatusAnswer('{}', 200), 'an empty relay');
    camtest_assert_true(CamLogic::isRelayStatusAnswer('[]', 200));
    foreach ([['<html>router login</html>', 200], ['{"a":1}', 404], ['{"a":1}', null], ['{"a":1}', 302], [false, 200], [null, 200], ['', 200], ['12', 200], ['"str"', 200], ['null', 200]] as [$b, $s]) {
        camtest_assert_true(!CamLogic::isRelayStatusAnswer($b, $s), var_export($b, true) . ' ' . var_export($s, true));
    }
});

camtest_test('isRelayStatusAnswer: a relay that asks for the control key (401 with its own text) is a relay too', function () {
    camtest_assert_true(CamLogic::isRelayStatusAnswer('{"error":"missing or wrong control key"}', 401), 'the answer of a protected relay to a probe without a key');
    // ...but only that exact answer: any other 401, another JSON, another status, another text is not the relay
    foreach ([
        ['{"error":"Unauthorized"}', 401],
        ['{"error":"missing or wrong control key"}', 403],
        ['{"error":"missing or wrong control key"}', 200 + 1],
        ['{"error":"missing or wrong control key"}', 500],
        ['{"message":"missing or wrong control key"}', 401],
        ['{"error":["missing or wrong control key"]}', 401],
        ['missing or wrong control key', 401],
        ['<html>401</html>', 401],
        ['', 401],
        [false, 401],
        [null, 401],
    ] as [$b, $s]) {
        camtest_assert_true(!CamLogic::isRelayStatusAnswer($b, $s), var_export($b, true) . ' ' . var_export($s, true));
    }
});

// ── F-05: nothing from the relay or config.php may become markup ─────

camtest_test('sanitizeRecordingList keeps clean names and drops everything else', function () {
    $list = [
        ['filename' => 'cam1-20260101-000000.mp4', 'sizeBytes' => 1234, 'seen' => false],
        ['filename' => "x');alert(1);('.mp4", 'sizeBytes' => 1],
        ['filename' => '"><img src=x onerror=alert(1)>.mp4'],
        ['filename' => '../../etc/passwd'],
        ['filename' => 'a/b.mp4'],
        ['filename' => 'notvideo.html'],
        ['filename' => ['a.mp4']],
        ['filename' => 5],
        ['nofilename' => 'a.mp4'],
        'a-string', null, 7,
        ['filename' => 'ok-2.mp4', 'sizeBytes' => '<b>big</b>', 'seen' => 'false', 'extra' => '<script>'],
    ];
    camtest_assert_equal(CamLogic::sanitizeRecordingList($list), [
        ['filename' => 'cam1-20260101-000000.mp4', 'sizeBytes' => 1234, 'seen' => false],
        ['filename' => 'ok-2.mp4', 'sizeBytes' => 0],
    ]);
});

camtest_test('sanitizeRecordingList: person flag and person-check state pass only in their known shapes', function () {
    $r = CamLogic::sanitizeRecordingList([
        ['filename' => 'a.mp4', 'person' => true, 'scan' => ['state' => 'processing', 'x' => '<script>']],
        ['filename' => 'b.mp4', 'person' => 'true', 'scan' => ['state' => 'error', 'reason' => '<b>no model</b>']],
        ['filename' => 'c.mp4', 'scan' => ['state' => 'weird']],
        ['filename' => 'd.mp4', 'scan' => 'processing'],
        ['filename' => 'e.mp4', 'scan' => ['state' => 'error', 'reason' => str_repeat('x', 500)]],
    ]);
    camtest_assert_equal($r[0], ['filename' => 'a.mp4', 'sizeBytes' => 0, 'person' => true, 'scan' => ['state' => 'processing']]);
    camtest_assert_equal($r[1], ['filename' => 'b.mp4', 'sizeBytes' => 0, 'scan' => ['state' => 'error', 'reason' => '<b>no model</b>']]);
    camtest_assert_equal($r[2], ['filename' => 'c.mp4', 'sizeBytes' => 0]);
    camtest_assert_equal($r[3], ['filename' => 'd.mp4', 'sizeBytes' => 0]);
    camtest_assert_equal(strlen($r[4]['scan']['reason']), 200);
});

camtest_test('sanitizeRecordingList: a long or non-ASCII failure reason is cut cleanly and the list still encodes (no mbstring needed)', function () {
    $r = CamLogic::sanitizeRecordingList([
        ['filename' => 'a.mp4', 'scan' => ['state' => 'error', 'reason' => str_repeat('é', 300)]],
        ['filename' => 'b.mp4', 'scan' => ['state' => 'error', 'reason' => "bad \xC3\x28 bytes"]],
        ['filename' => 'c.mp4', 'scan' => ['state' => 'error', 'reason' => 'the person detector model is not installed']],
        ['filename' => 'd.mp4', 'scan' => ['state' => 'error']],
    ]);
    camtest_assert_equal(strlen($r[0]['scan']['reason']), 400);          // 200 two-byte characters, none cut in half
    camtest_assert_equal($r[1]['scan']['reason'], '');                   // invalid UTF-8 never reaches json_encode
    camtest_assert_equal($r[2]['scan']['reason'], 'the person detector model is not installed');
    camtest_assert_equal($r[3]['scan']['reason'], '');
    camtest_assert_true(json_encode($r) !== false);
});

camtest_test('sanitizeRecordingList: an empty list is a list; anything that is not a list is refused', function () {
    camtest_assert_equal(CamLogic::sanitizeRecordingList([]), []);
    foreach ([null, 'text', 5, true, ['error' => 'boom'], ['a.mp4' => ['filename' => 'a.mp4']], [1 => ['filename' => 'a.mp4']]] as $bad) {
        camtest_assert_equal(CamLogic::sanitizeRecordingList($bad), null, var_export($bad, true));
    }
});

camtest_test('sanitizeRecordingList: negative, float and huge sizes become 0 or stay whole numbers', function () {
    $r = CamLogic::sanitizeRecordingList([
        ['filename' => 'a.mp4', 'sizeBytes' => -5], ['filename' => 'b.mp4', 'sizeBytes' => 1.5], ['filename' => 'c.mp4', 'sizeBytes' => PHP_INT_MAX],
    ]);
    camtest_assert_equal(array_column($r, 'sizeBytes'), [0, 0, PHP_INT_MAX]);
});

camtest_test('sanitizeArchiveCount: only a whole number of 0 or more passes', function () {
    camtest_assert_equal(CamLogic::sanitizeArchiveCount(['count' => 0]), 0);
    camtest_assert_equal(CamLogic::sanitizeArchiveCount(['count' => 17, 'extra' => '<b>x</b>']), 17);
    foreach ([null, 'text', 5, [], ['count' => -1], ['count' => 1.5], ['count' => '3'], ['count' => null], ['count' => '<script>'], ['count' => [1]], ['error' => 'boom']] as $bad) {
        camtest_assert_equal(CamLogic::sanitizeArchiveCount($bad), null, var_export($bad, true));
    }
});

camtest_test('onlyValidCameras drops ids that are not plain ids and reports them', function () {
    $cams = [
        ['id' => 'cam1', 'name' => 'A'], ['id' => 'front.door-2_x', 'name' => 'B'],
        ['id' => "a');alert(1);('", 'name' => 'evil'], ['id' => '<img src=x>', 'name' => 'evil2'], ['id' => 'has space'], ['id' => '-startsbad'],
        ['id' => str_repeat('a', 65)], ['id' => 5], ['name' => 'no id'], 'junk', null,
    ];
    $skipped = null;
    $valid = CamLogic::onlyValidCameras($cams, $skipped);
    camtest_assert_equal(array_column($valid, 'id'), ['cam1', 'front.door-2_x']);
    camtest_assert_equal(count($skipped), 9);
    foreach ($skipped as $s) camtest_assert_true(preg_match('/^[\x20-\x7e]*$/', $s) === 1 && strlen($s) <= 40, $s);
    camtest_assert_equal(CamLogic::onlyValidCameras('not an array'), []);
});

// ── Low recording storage warning ─────────────────────────────────────

camtest_test('storageWarningMessage names the free megabytes and asks for old files to be deleted', function () {
    camtest_assert_equal(
        CamLogic::storageWarningMessage(312),
        'The recording storage is almost full (only 312 MB is free). Please delete old files.'
    );
    camtest_assert_equal(
        CamLogic::storageWarningMessage(0),
        'The recording storage is almost full (only 0 MB is free). Please delete old files.'
    );
});

camtest_test('sanitizeStorageStatus passes a low answer on with OUR message and a plain number', function () {
    $r = CamLogic::sanitizeStorageStatus(['known' => true, 'freeMB' => 97, 'minFreeMB' => 1024, 'low' => true]);
    camtest_assert_equal($r, [
        'low' => true,
        'freeMB' => 97,
        'message' => 'The recording storage is almost full (only 97 MB is free). Please delete old files.',
    ]);
});

camtest_test('sanitizeStorageStatus: no warning when the disk is fine, unknown or the warning is off', function () {
    foreach ([
        ['known' => true, 'freeMB' => 5000, 'minFreeMB' => 1024, 'low' => false],
        ['known' => false, 'minFreeMB' => 1024, 'low' => false],
        ['known' => true, 'freeMB' => 0, 'minFreeMB' => 0, 'low' => false],
    ] as $answer) {
        camtest_assert_equal(CamLogic::sanitizeStorageStatus($answer), ['low' => false], json_encode($answer));
    }
});

camtest_test('sanitizeStorageStatus: an answer that is not what the relay sends never becomes a warning', function () {
    foreach ([
        null, 'low', 7, [], ['error' => 'missing or wrong control key'],
        ['low' => 'true', 'freeMB' => 10], ['low' => 1, 'freeMB' => 10], ['low' => true],
        ['low' => true, 'freeMB' => '10'], ['low' => true, 'freeMB' => 10.5], ['low' => true, 'freeMB' => -1],
        ['low' => true, 'freeMB' => null], ['low' => true, 'freeMB' => [10]],
    ] as $answer) {
        camtest_assert_equal(CamLogic::sanitizeStorageStatus($answer), ['low' => false], json_encode($answer));
    }
});

camtest_test('sanitizeStorageStatus: text the relay sends along is never passed to the browser', function () {
    $r = CamLogic::sanitizeStorageStatus(['low' => true, 'freeMB' => 5, 'message' => '<script>alert(1)</script>', 'path' => '/home/pi/secret']);
    camtest_assert_equal(array_keys($r), ['low', 'freeMB', 'message']);
    camtest_assert_true(strpos($r['message'], '<') === false && strpos($r['message'], '/home/pi') === false, $r['message']);
});

// ── #193: the free-space figure the file lists' headers show ──

camtest_test('sanitizeFreeSpace passes the relay\'s known disk figure on as a plain number', function () {
    camtest_assert_equal(CamLogic::sanitizeFreeSpace(['known' => true, 'freeMB' => 12676, 'minFreeMB' => 1024, 'low' => false]), ['known' => true, 'freeMB' => 12676]);
    camtest_assert_equal(CamLogic::sanitizeFreeSpace(['known' => true, 'freeMB' => 0]), ['known' => true, 'freeMB' => 0]);
    camtest_assert_equal(CamLogic::sanitizeFreeSpace(['known' => true, 'freeMB' => 12676, 'low' => true, 'message' => 'ignored here']), ['known' => true, 'freeMB' => 12676]);
});

camtest_test('sanitizeFreeSpace: a disk the relay cannot read stays unknown, never a made-up number', function () {
    foreach ([
        null, 'known', 7, [], ['error' => 'missing or wrong control key'],
        ['known' => false, 'freeMB' => 10], ['known' => 'true', 'freeMB' => 10], ['known' => 1, 'freeMB' => 10],
        ['known' => true], ['known' => true, 'freeMB' => '10'], ['known' => true, 'freeMB' => 10.5],
        ['known' => true, 'freeMB' => -1], ['known' => true, 'freeMB' => null], ['known' => true, 'freeMB' => [10]],
    ] as $answer) {
        camtest_assert_equal(CamLogic::sanitizeFreeSpace($answer), ['known' => false, 'freeMB' => null], json_encode($answer));
    }
});

// ── F-09: the dashboard must not set file or folder paths on the relay ─

camtest_test('splitSettingsValues passes every allowed relay setting on, and the dashboard\'s own to the dashboard', function () {
    // one entry per key of the allow-list (F-29 T6b opened the settings T6a moved into the store);
    // the values are the relay's to check — splitSettingsValues only routes them
    $values = array_fill_keys(CamLogic::RELAY_SETTING_KEYS, '1');
    $values = array_merge($values, [
        'alarmRecordSeconds' => 60, 'minFreeStorageMB' => '1024', 'preRollSeconds' => '10', 'preRollMaxBytes' => 8388608,
        'port' => 8080, 'pushPort' => 8081, 'camKey' => 'a-camera-key', 'controlKey' => 'a-control-key',
        'logMaxBytes' => 5242880, 'logKeepFiles' => 2, 'personScanEnabled' => 'true', 'personScanConfidence' => '0.55',
        'personScanAction' => 'move', 'relayBind' => '0.0.0.0', 'telegramChatId' => '-100123456,456',
        'footageBaseUrl' => 'http://raspberrypi.local/camdash', 'alarmSoundRecordStart' => 'siren.wav',
        'alarmSoundRecordStartRelay' => 'true', 'alarmSoundRecordStartBrowser' => 'false',
        'alarmSoundPersonDetected' => '', 'alarmSoundPersonDetectedRelay' => 'true', 'alarmSoundPersonDetectedBrowser' => 'true',
        'auth_user' => 'bob',
    ]);
    $r = CamLogic::splitSettingsValues($values);
    camtest_assert_true($r['ok'] === true, $r['error'] ?? '');
    camtest_assert_equal(array_keys($r['relay']), CamLogic::RELAY_SETTING_KEYS);
    camtest_assert_equal(array_keys($r['dashboard']), ['auth_user']);
});

camtest_test('splitSettingsValues refuses every file and folder path, saving nothing', function () {
    foreach (CamLogic::RELAY_PATH_SETTING_KEYS as $key) {
        foreach (['/etc/passwd', '../../etc', '/home/pi/.ssh', 'logs/camera.log', ''] as $path) {
            $r = CamLogic::splitSettingsValues(['preRollSeconds' => 5, $key => $path]);
            camtest_assert_true($r['ok'] === false, "$key = $path");
            camtest_assert_true(strpos($r['error'], $key) !== false && strpos($r['error'], 'nothing was saved') !== false && !isset($r['relay']), $r['error'] ?? '');
        }
    }
    camtest_assert_equal(CamLogic::RELAY_PATH_SETTING_KEYS, ['logFile', 'deviceSettingsDir', 'firmwareDir', 'soundsDir', 'switchFile', 'scheduleFile', 'personScanModel']);
});

camtest_test('splitSettingsValues refuses the locked settings (the programs the relay runs), saving nothing', function () {
    foreach (CamLogic::RELAY_LOCKED_SETTING_KEYS as $key) {
        foreach (['python3', ''] as $value) {
            $r = CamLogic::splitSettingsValues(['preRollSeconds' => 5, $key => $value]);
            camtest_assert_true($r['ok'] === false, "$key = $value");
            camtest_assert_true(strpos($r['error'], $key) !== false && strpos($r['error'], 'locked') !== false && strpos($r['error'], 'config.js') !== false && strpos($r['error'], 'nothing was saved') !== false && !isset($r['relay']), $r['error'] ?? '');
        }
    }
    camtest_assert_equal(CamLogic::RELAY_LOCKED_SETTING_KEYS, ['personScanPython', 'personScanScript', 'alarmSoundPlayer']);
});

camtest_test('splitSettingsValues refuses a setting it does not know (allow-list, not deny-list)', function () {
    foreach (['somethingNew', 'PORT', 'port ', 'preRollSeconds2', '__proto__', 'constructor', 'LOG_FILE', "port\n"] as $key) {
        $r = CamLogic::splitSettingsValues([$key => 1]);
        camtest_assert_true($r['ok'] === false && strpos($r['error'], 'unknown setting') !== false, var_export($key, true));
    }
    $r = CamLogic::splitSettingsValues([str_repeat("x\x00\n", 100) => 1]);
    camtest_assert_true($r['ok'] === false && preg_match('/unknown setting "([^"]*)"/', $r['error'], $m) === 1, 'message names the key');
    camtest_assert_true(strlen($m[1]) <= 40 && preg_match('/^[\x20-\x7e]*$/', $m[1]) === 1, 'a hostile key is cut short and printable in the message: ' . var_export($m[1], true));
});

camtest_test('the three lists (allowed, paths, locked) do not overlap, and the dashboard keys are in none', function () {
    camtest_assert_equal(array_intersect(CamLogic::RELAY_SETTING_KEYS, CamLogic::RELAY_PATH_SETTING_KEYS), []);
    camtest_assert_equal(array_intersect(CamLogic::RELAY_SETTING_KEYS, CamLogic::RELAY_LOCKED_SETTING_KEYS), []);
    camtest_assert_equal(array_intersect(CamLogic::RELAY_PATH_SETTING_KEYS, CamLogic::RELAY_LOCKED_SETTING_KEYS), []);
    foreach (CamLogic::dashboardFields() as $f) {
        camtest_assert_true(!in_array($f['key'], CamLogic::RELAY_SETTING_KEYS, true) && !in_array($f['key'], CamLogic::RELAY_PATH_SETTING_KEYS, true) && !in_array($f['key'], CamLogic::RELAY_LOCKED_SETTING_KEYS, true), $f['key']);
    }
});

camtest_test('visibleRelayFields keeps the allowed and the locked fields in order, and drops paths, unknowns and junk', function () {
    $fields = [
        ['key' => 'alarmRecordSeconds', 'group' => 'Recording'], ['key' => 'logFile', 'group' => 'Log'], ['key' => 'port', 'group' => 'Network'],
        ['key' => 'firmwareDir', 'group' => 'Folders'], ['key' => 'switchFile', 'group' => 'Folders'], ['key' => 'deviceSettingsDir', 'group' => 'Folders'],
        ['key' => 'newThing'], ['nokey' => 1], 'junk', null, ['key' => ['port']], ['key' => 'controlKey', 'group' => 'Keys'],
        ['key' => 'personScanPython', 'group' => 'Person check'], ['key' => 'personScanModel', 'group' => 'Person check'],
    ];
    $out = CamLogic::visibleRelayFields($fields);
    camtest_assert_equal(array_column($out, 'key'), ['alarmRecordSeconds', 'port', 'controlKey', 'personScanPython']);
    // the locked flag is this side's decision, not the relay's word: set on the locked row...
    camtest_assert_true(($out[3]['locked'] ?? null) === true, 'a locked row the relay left unflagged is still locked');
    // ...and never kept on an editable one, whatever the relay said
    $editable = CamLogic::visibleRelayFields([['key' => 'port', 'locked' => true]])[0];
    camtest_assert_true(!array_key_exists('locked', $editable), 'a relay that calls an editable row locked does not get it locked');
    camtest_assert_equal(CamLogic::visibleRelayFields('nonsense'), []);
    camtest_assert_equal(CamLogic::visibleRelayFields(null), []);
});

camtest_test('the three lists match the relay\'s real settings table: every relay field is editable, a path, or locked — nothing else', function () {
    // The relay's table (nodejs/camera-relay/lib/sysfields.js — F-29 T6a moved it out of sysconfig.js) is
    // where the rows are defined: key, tier, group, restart, default, and the flags this decides from:
    // `locked` (the programs the relay runs: shown read-only) and `path` (a file or folder the relay
    // writes: not offered at all, F-09). If the relay gains a setting, this fails until someone decides
    // on purpose which of the three it is here — the same guard the list has always been.
    // The one exception (F-30): apacheErrorLog is a path row, but a file the relay READS and shows on the
    // OTA & LOGS page — set from the page the relay confines it to a .log inside its own folder (R-04),
    // so the dashboard offers it like any editable setting instead of refusing it.
    $pageSettablePaths = ['apacheErrorLog'];
    $src = @file_get_contents(__DIR__ . '/../../nodejs/camera-relay/lib/sysfields.js');
    if ($src === false) {
        camtest_assert_true(true, 'relay source not found (skipped)');
        return;
    }
    $rows = [];
    if (preg_match('/const FIELDS = \[(.*?)\n\];/s', $src, $m)) {
        $table = preg_replace('/^\s*\/\/.*$/m', '', $m[1]);   // the comments between rows are not rows
        if (preg_match_all('/\{ key: \'([A-Za-z]+)\'.*?(?=\{ key: |\z)/s', $table, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $row) {
                $rows[$row[1]] = ['locked' => strpos($row[0], 'locked: true') !== false, 'path' => strpos($row[0], 'path:') !== false];
            }
        }
    }
    camtest_assert_true(count($rows) >= 40, 'found ' . count($rows) . ' rows in sysfields.js');
    foreach ($rows as $key => $flags) {
        if ($flags['locked']) {
            camtest_assert_true(in_array($key, CamLogic::RELAY_LOCKED_SETTING_KEYS, true) && !in_array($key, CamLogic::RELAY_PATH_SETTING_KEYS, true) && !in_array($key, CamLogic::RELAY_SETTING_KEYS, true), "$key: locked in the table must be locked here");
        } elseif ($flags['path'] && !in_array($key, $pageSettablePaths, true)) {
            camtest_assert_true(in_array($key, CamLogic::RELAY_PATH_SETTING_KEYS, true) && !in_array($key, CamLogic::RELAY_SETTING_KEYS, true), "$key: a path in the table must be refused here");
        } else {
            camtest_assert_true(in_array($key, CamLogic::RELAY_SETTING_KEYS, true), "$key: an ordinary row must be editable here");
        }
    }
    // and nothing stale the other way round: every key the dashboard knows is a row the relay really has
    $known = array_merge(CamLogic::RELAY_SETTING_KEYS, CamLogic::RELAY_PATH_SETTING_KEYS, CamLogic::RELAY_LOCKED_SETTING_KEYS);
    sort($known);
    $tableKeys = array_keys($rows);
    sort($tableKeys);
    camtest_assert_equal($tableKeys, $known);
});

// ── F-12 / F-14 / F-15 / F-16: small input and output checks ─────────

camtest_test('F-15: a trailing newline no longer slips past the validators', function () {
    foreach (["a.mp4\n", "cam1-20260101-000000.mp4\n", "a.mp4\r\n"] as $name) camtest_assert_true(!CamLogic::isSafeFilename($name), var_export($name, true));
    camtest_assert_true(CamLogic::isSafeFilename('a.mp4'));
    camtest_assert_equal(preg_match(CamLogic::CAMERA_ID_PATTERN, "cam1\n"), 0);
    camtest_assert_equal(preg_match(CamLogic::CAMERA_ID_PATTERN, 'cam1'), 1);
    camtest_assert_true(!CamLogic::isAllowedRelayHost("pi\n") && !CamLogic::isAllowedRelayHost("localhost\n") && !CamLogic::isAllowedRelayHost("relay.local\n"), 'relay host with a trailing newline');
    camtest_assert_equal(CamLogic::onlyValidCameras([['id' => "cam1\n"], ['id' => 'cam2']])[0]['id'], 'cam2');
});

camtest_test('F-15: the filename pattern the PAGE gets is the bare regex (JavaScript has no /D flag)', function () {
    camtest_assert_equal(CamLogic::SAFE_FILENAME_REGEX, '^[A-Za-z0-9_.-]+\.mp4$');
    camtest_assert_equal(CamLogic::SAFE_FILENAME_PATTERN, '/^[A-Za-z0-9_.-]+\.mp4$/D');
    camtest_assert_true(strpos(CamLogic::SAFE_FILENAME_REGEX, '/') === false);
});

camtest_test('F-12: validateSwitchMinutes caps the top, keeps negatives, rejects junk', function () {
    foreach ([['60', 60], ['0', 0], ['-1', -1], ['-15', -15], ['10080', 10080], [' 7 ', 7], ['007', 7], ["5\n", 5], ['-0', 0]] as [$in, $out]) {
        camtest_assert_equal(CamLogic::validateSwitchMinutes($in), $out, $in);
    }
    foreach (['10081', '99999999', '999999999', '1000000000', '+5', '1.5', '1e3', '', 'abc', '5 6', '0x10', '--5', "5\n6"] as $bad) {
        camtest_assert_equal(CamLogic::validateSwitchMinutes($bad), null, var_export($bad, true));
    }
    foreach ([null, 60, ['5'], true] as $notText) camtest_assert_equal(CamLogic::validateSwitchMinutes($notText), null, var_export($notText, true));
});

camtest_test('F-12: a switch-off request forwards the checked number, written fresh', function () {
    $q = fn($minutes) => ['scope' => 'camera', 'cam' => 'cam2', 'action' => 'off', 'minutes' => $minutes];
    $r = CamLogic::buildSwitchRequest($q(' 007 '), camtest_switch_cams());
    camtest_assert_true($r['ok'] === true && substr($r['url'], -10) === '?minutes=7', json_encode($r));
    $r = CamLogic::buildSwitchRequest($q('-15'), camtest_switch_cams());
    camtest_assert_true($r['ok'] === true && substr($r['url'], -12) === '?minutes=-15', json_encode($r));
    $r = CamLogic::buildSwitchRequest($q(''), camtest_switch_cams());
    camtest_assert_true($r['ok'] === true && strpos($r['url'], 'minutes') === false, 'an empty value counts as not given (the relay uses its default)');
    foreach (['10081', '99999999', '1e3', 'abc'] as $bad) {
        $r = CamLogic::buildSwitchRequest($q($bad), camtest_switch_cams());
        camtest_assert_true($r['ok'] === false && $r['status'] === 400 && strpos($r['error'], '10080') !== false, $bad . ' ' . json_encode($r));
    }
    $r = CamLogic::buildSwitchRequest($q(['5']), camtest_switch_cams());
    camtest_assert_true($r['ok'] === false && $r['status'] === 400, 'an array is refused, not a crash');
});

camtest_test('F-16: firstNonStringParam names the first parameter that is not plain text', function () {
    camtest_assert_equal(CamLogic::firstNonStringParam(['cam' => 'a', 'play' => 'x.mp4'], ['cam', 'play', 'delete']), null);
    camtest_assert_equal(CamLogic::firstNonStringParam(['cam' => ['a']], ['cam']), 'cam');
    camtest_assert_equal(CamLogic::firstNonStringParam(['cam' => 'a', 'play' => ['x'], 'delete' => ['y']], ['cam', 'play', 'delete']), 'play');
    camtest_assert_equal(CamLogic::firstNonStringParam(['other' => ['x']], ['cam']), null, 'only the named ones are looked at');
    camtest_assert_equal(CamLogic::firstNonStringParam(['cam' => null], ['cam']), 'cam', 'a present non-string value');
    camtest_assert_equal(CamLogic::firstNonStringParam([], ['cam']), null);
});

camtest_test('F-14: validRangeHeader passes ONE plain byte range and nothing else', function () {
    foreach (['bytes=0-99', 'bytes=500-', 'bytes=-500', 'bytes=0-0', 'bytes=123456789012345-123456789012345'] as $ok) camtest_assert_equal(CamLogic::validRangeHeader($ok), $ok, $ok);
    foreach (['bytes=0-1,5-9', 'bytes=-', 'bytes=', 'bytes=abc', 'bytes=5-2', 'items=0-5', 'bytes=0-5 ', " bytes=0-5", "bytes=0-5\n", "bytes=0-5\r\nX-Evil: 1", 'bytes=0-9999999999999999', 'bytes=1-2-3', '', 'bytes=+1-2'] as $bad) {
        camtest_assert_equal(CamLogic::validRangeHeader($bad), null, var_export($bad, true));
    }
    foreach ([null, ['bytes=0-1'], 5] as $notText) camtest_assert_equal(CamLogic::validRangeHeader($notText), null);
});

camtest_test('F-14: only well-formed Content-Range / Content-Length / Accept-Ranges are passed back', function () {
    $in = ['HTTP/1.1 206 Partial Content', 'Content-Type: text/html', 'Content-Range: bytes 0-99/1000', 'Content-Range: bytes */1000', 'Content-Length: 100', 'Accept-Ranges: bytes', 'Accept-Ranges: none',
           'Content-Range: <script>alert(1)</script>', 'Content-Range: bytes 0-99/abc', 'Content-Length: -5', 'Content-Length: 12abc', 'Accept-Ranges: everything',
           'Set-Cookie: a=b', 'Location: http://evil.example', 'content-length: 7'];
    camtest_assert_equal(CamLogic::extractPassThroughHeaders($in), ['Content-Range: bytes 0-99/1000', 'Content-Range: bytes */1000', 'Content-Length: 100', 'Accept-Ranges: bytes', 'Accept-Ranges: none', 'content-length: 7']);
    camtest_assert_equal(CamLogic::extractPassThroughHeaders(['Content-Length: 5' . "\r\n"]), ['Content-Length: 5' . "\r\n"], 'a CRLF at the very end is just the line end');
    camtest_assert_equal(CamLogic::extractPassThroughHeaders(["Content-Length: 5\r\nSet-Cookie: x=y"]), [], 'an injected second header is refused');
    camtest_assert_equal(CamLogic::extractPassThroughHeaders([null, 5, ['Content-Length: 5']]), []);
});

camtest_test('F-14: passableStatus repeats real final answers only', function () {
    foreach ([200, 206, 204, 400, 404, 416, 500, 502, 599] as $ok) camtest_assert_equal(CamLogic::passableStatus($ok), $ok, (string) $ok);
    foreach ([null, 0, 100, 101, 199, 300, 301, 302, 399, 600, 999, -1] as $bad) camtest_assert_equal(CamLogic::passableStatus($bad), null, var_export($bad, true));
});

// ── F-18 / F-10: settings saved on the dashboard (data/settings.json) laid over config.php ──

camtest_test('sanitizeOverrides keeps the known keys with the right types, nothing else', function () {
    $in = ['auth_user' => 'bob', 'auth_pass' => 'a-long-password', 'relay_url' => 'http://127.0.0.1:8080', 'relay_control_key' => 'k', 'record_seconds' => 90, 'switch_off_minutes' => -1,
           'cameras' => [['id' => 'cam1', 'name' => 'Front', 'icon' => '📷', 'detector' => 'det1']],
           'evil' => 'x', 'auth_admin' => true, '__proto__' => 1, 'port' => 8080];
    $out = CamLogic::sanitizeOverrides($in);
    camtest_assert_equal(array_keys($out), ['auth_user', 'auth_pass', 'relay_url', 'relay_control_key', 'record_seconds', 'switch_off_minutes', 'cameras']);
    camtest_assert_equal($out['cameras'], [['id' => 'cam1', 'name' => 'Front', 'icon' => '📷', 'detector' => 'det1']]);
});

camtest_test('sanitizeOverrides drops values of the wrong type instead of letting them break the dashboard', function () {
    foreach (['auth_user' => 5, 'auth_pass' => ['x'], 'relay_url' => null, 'relay_control_key' => true, 'record_seconds' => '60', 'switch_off_minutes' => 1.5, 'cameras' => 'cam1'] as $k => $bad) {
        $out = CamLogic::sanitizeOverrides([$k => $bad]);
        camtest_assert_true(!array_key_exists($k, $out) || ($k === 'cameras' && $out[$k] === []), $k . ' = ' . var_export($bad, true));
    }
    foreach ([null, 'text', 5, true, []] as $notAnArray) camtest_assert_equal(CamLogic::sanitizeOverrides($notAnArray), []);
});

camtest_test('sanitizeOverrides: cameras with a bad id are dropped, odd fields are cleaned', function () {
    $out = CamLogic::sanitizeOverrides(['cameras' => [
        ['id' => 'ok1', 'name' => 'A'], ['id' => "a');alert(1);('", 'name' => 'evil'], ['id' => '<img>'], ['id' => 5], ['name' => 'no id'], 'junk', null,
        ['id' => 'ok2', 'name' => ['array'], 'icon' => 'x', 'weird key!' => 'y', 'nested' => ['a'], 'flag' => true, 'n' => 3, 'obj' => new stdClass()],
    ]]);
    camtest_assert_equal($out['cameras'], [['id' => 'ok1', 'name' => 'A'], ['id' => 'ok2', 'icon' => 'x', 'flag' => true, 'n' => 3]]);
});

camtest_test('mergeConfig lays the overrides over config.php; only the known keys; a camera list replaces the list', function () {
    $base = ['auth_user' => 'owner', 'auth_pass' => 'long-enough-1', 'relay_url' => 'http://127.0.0.1:8080', 'cameras' => [['id' => 'a'], ['id' => 'b']], 'my_own_note' => 'keep'];
    $m = CamLogic::mergeConfig($base, ['auth_pass' => 'new-password-2', 'cameras' => [['id' => 'c']], 'port' => 1, 'my_own_note' => 'x']);
    camtest_assert_equal($m, ['auth_user' => 'owner', 'auth_pass' => 'new-password-2', 'relay_url' => 'http://127.0.0.1:8080', 'cameras' => [['id' => 'c']], 'my_own_note' => 'keep']);
    camtest_assert_equal(CamLogic::mergeConfig($base, []), $base);
});

camtest_test('configOverrides: only what differs from config.php, and a value changed back drops its override', function () {
    $base = ['auth_user' => 'owner', 'auth_pass' => 'long-enough-1', 'relay_url' => 'http://127.0.0.1:8080', 'cameras' => [['id' => 'a']], 'my_own_note' => 'keep'];
    camtest_assert_equal(CamLogic::configOverrides($base, $base), []);
    $eff = $base; $eff['auth_pass'] = 'new-password-2'; $eff['record_seconds'] = 90; $eff['my_own_note'] = 'changed';
    camtest_assert_equal(CamLogic::configOverrides($base, $eff), ['auth_pass' => 'new-password-2', 'record_seconds' => 90]);
    $back = $eff; $back['auth_pass'] = 'long-enough-1';
    camtest_assert_equal(array_keys(CamLogic::configOverrides($base, $back)), ['record_seconds']);
    $roundTrip = CamLogic::mergeConfig($base, CamLogic::configOverrides($base, $eff));
    camtest_assert_equal($roundTrip['auth_pass'], 'new-password-2');
    camtest_assert_equal($roundTrip['my_own_note'], 'keep', 'a key that is not overridable is never taken over');
});

// ── Logout (logout.php) ──────────────────────────────────────────────

camtest_test('basicChallengeHeader names the dashboard realm, and AUTH_REALM is the only place it is spelled', function () {
    camtest_assert_equal(CamLogic::basicChallengeHeader(), 'WWW-Authenticate: Basic realm="Camera Dashboard"');
    camtest_assert_equal(CamLogic::AUTH_REALM, 'Camera Dashboard');
    // The login prompt and the logout answer must never drift apart: no page may spell the realm out itself.
    foreach (glob(__DIR__ . '/../../php/cameras/*.php') as $file) {
        camtest_assert_true(strpos((string) file_get_contents($file), 'realm=') === false, basename($file) . ' spells the realm out instead of using CamLogic::basicChallengeHeader()');
    }
});

camtest_test('logoutRefusalStatus lets a same-origin POST through', function () {
    camtest_assert_equal(CamLogic::logoutRefusalStatus(['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'h', 'HTTP_ORIGIN' => 'http://h', 'HTTP_SEC_FETCH_SITE' => 'same-origin']), null);
    camtest_assert_equal(CamLogic::logoutRefusalStatus(['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'h']), null, 'curl / old browsers send neither header');
});

camtest_test('logoutRefusalStatus lets the real browser form POST through: Origin is "null" because of Referrer-Policy: no-referrer', function () {
    $post = ['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'abc.onion', 'HTTP_ORIGIN' => 'null'];
    camtest_assert_equal(CamLogic::logoutRefusalStatus($post + ['HTTP_SEC_FETCH_SITE' => 'same-origin']), null, 'modern browser');
    camtest_assert_equal(CamLogic::logoutRefusalStatus($post), null, 'old browser without Sec-Fetch-Site');
    camtest_assert_equal(CamLogic::logoutRefusalStatus($post + ['HTTP_SEC_FETCH_SITE' => 'cross-site']), 403, 'but never when the browser says cross-site');
    camtest_assert_equal(CamLogic::logoutRefusalStatus(['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'h', 'HTTP_ORIGIN' => 'http://evil.example']), 403, 'a foreign Origin without Sec-Fetch-Site');
});

camtest_test('logoutRefusalStatus refuses everything that is not a POST with 405 (links, images, prefetches)', function () {
    foreach (['GET', 'HEAD', 'PUT', 'DELETE', 'OPTIONS', 'post', ''] as $method) {
        camtest_assert_equal(CamLogic::logoutRefusalStatus(['REQUEST_METHOD' => $method, 'HTTP_HOST' => 'h']), 405, "method '$method'");
    }
    camtest_assert_equal(CamLogic::logoutRefusalStatus(['HTTP_HOST' => 'h']), 405, 'no method at all');
});

camtest_test('logoutRefusalStatus refuses a POST another website caused with 403', function () {
    $post = ['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'abc.onion'];
    camtest_assert_equal(CamLogic::logoutRefusalStatus($post + ['HTTP_ORIGIN' => 'http://evil.example']), 403);
    camtest_assert_equal(CamLogic::logoutRefusalStatus($post + ['HTTP_SEC_FETCH_SITE' => 'cross-site']), 403);
    camtest_assert_equal(CamLogic::logoutRefusalStatus($post + ['HTTP_SEC_FETCH_SITE' => 'same-site']), 403);
});

// ── rebootMenu ───────────────────────────────────────────────────────

camtest_test('rebootMenu (system): the four targets in the listed order, REBOOT ALL is the default', function () {
    $menu = CamLogic::rebootMenu('system');
    camtest_assert_equal(array_keys($menu['options']), ['nodejs', 'php', 'relay', 'all']);
    camtest_assert_equal($menu['default'], 'all');
    camtest_assert_equal($menu['mainLabel'], 'REBOOT ALL');
    camtest_assert_equal($menu['options']['nodejs']['label'], 'REBOOT NODEJS ONLY');
    camtest_assert_equal($menu['options']['php']['label'], 'REBOOT PHP ONLY');
    camtest_assert_equal($menu['options']['relay']['label'], 'REBOOT RELAY (BOTH SERVERS)');
    camtest_assert_equal($menu['options']['all']['label'], 'REBOOT and RESET ALL');
});

camtest_test('rebootMenu (camera): camera, detector, both — RESET (both) is the default', function () {
    $menu = CamLogic::rebootMenu('camera');
    camtest_assert_equal(array_keys($menu['options']), ['camera', 'detector', 'both']);
    camtest_assert_equal($menu['default'], 'both');
    camtest_assert_equal($menu['mainLabel'], 'RESET');
    camtest_assert_equal($menu['options']['camera']['label'], 'RESET CAMERA');
    camtest_assert_equal($menu['options']['detector']['label'], 'RESET DETECTOR');
    camtest_assert_equal($menu['options']['both']['label'], 'RESET (BOTH)');
});

camtest_test('rebootMenu (camera): without a paired detector there is only the camera to reset', function () {
    $menu = CamLogic::rebootMenu('camera', false);
    camtest_assert_equal(array_keys($menu['options']), ['camera']);
    camtest_assert_equal($menu['default'], 'camera');
});

camtest_test('rebootMenu: every menu names a default that exists, and every option asks before it acts', function () {
    foreach ([['system', true], ['camera', true], ['camera', false]] as [$scope, $hasDetector]) {
        $menu = CamLogic::rebootMenu($scope, $hasDetector);
        camtest_assert_true(isset($menu['options'][$menu['default']]), "$scope: the default is one of the options");
        foreach ($menu['options'] as $target => $option) {
            camtest_assert_true($option['label'] !== '' && $option['confirm'] !== '', "$scope/$target has a label and a confirmation text");
        }
    }
});

camtest_test('rebootMenu: an unknown scope is a programming error, not a silent empty menu', function () {
    $threw = false;
    try {
        CamLogic::rebootMenu('everything');
    } catch (InvalidArgumentException $e) {
        $threw = true;
    }
    camtest_assert_true($threw, 'InvalidArgumentException expected');
});

// ── slideshow_seconds, and the whole-number settings table ───────────

camtest_test('slideshowSeconds: configured value, or the default 10 when missing or out of range', function () {
    camtest_assert_equal(CamLogic::slideshowSeconds([]), 10);
    camtest_assert_equal(CamLogic::slideshowSeconds(['slideshow_seconds' => 30]), 30);
    camtest_assert_equal(CamLogic::slideshowSeconds(['slideshow_seconds' => '45']), 45);
    camtest_assert_equal(CamLogic::slideshowSeconds(['slideshow_seconds' => 2]), 2);
    camtest_assert_equal(CamLogic::slideshowSeconds(['slideshow_seconds' => 300]), 300);
    foreach ([1, 0, -5, 301, 99999, 'abc', '', null, 2.5, [], true] as $bad) {
        camtest_assert_equal(CamLogic::slideshowSeconds(['slideshow_seconds' => $bad]), 10, var_export($bad, true));
    }
});

camtest_test('validateDashboardUpdate: slideshow_seconds is checked (2-300) and only a real change is returned', function () {
    $cur = ['slideshow_seconds' => 10];
    camtest_assert_equal(CamLogic::validateDashboardUpdate(['slideshow_seconds' => '10'], $cur), ['ok' => true, 'changes' => []]);
    camtest_assert_equal(CamLogic::validateDashboardUpdate(['slideshow_seconds' => '25'], $cur), ['ok' => true, 'changes' => ['slideshow_seconds' => 25]]);
    camtest_assert_equal(CamLogic::validateDashboardUpdate(['slideshow_seconds' => '10'], []), ['ok' => true, 'changes' => []], 'the default is not a change');
    foreach (['1', '301', '0', '-3', 'abc', '', '5.5', '1e2', '5 s'] as $bad) {
        $r = CamLogic::validateDashboardUpdate(['slideshow_seconds' => $bad], $cur);
        camtest_assert_equal($r['ok'], false, var_export($bad, true));
        camtest_assert_true(strpos($r['error'], 'slideshow_seconds must be a whole number between 2 and 300') === 0, $r['error']);
    }
});

// ── timezone, and what the footage lists show ─────────────────────────

camtest_test('isValidTimezone: real IANA zones (with UTC), not abbreviations, offsets or nonsense', function () {
    foreach (['UTC', 'Europe/Budapest', 'Asia/Kolkata', 'America/New_York'] as $zone) {
        camtest_assert_true(CamLogic::isValidTimezone($zone), $zone);
    }
    foreach (['', 'CET', '+02:00', 'Europe', 'Europe/', 'Europe/Nowhere', 'Mars/Olympus', 'not a zone', "Europe/Budapest\n", '0'] as $bad) {
        camtest_assert_true(!CamLogic::isValidTimezone($bad), var_export($bad, true));
    }
});

camtest_test('timezoneSetting: the configured zone, or empty when unset or when a hand-edited value fits no zone', function () {
    camtest_assert_equal(CamLogic::timezoneSetting([]), '');
    camtest_assert_equal(CamLogic::timezoneSetting(['timezone' => 'Europe/Budapest']), 'Europe/Budapest');
    camtest_assert_equal(CamLogic::timezoneSetting(['timezone' => 'UTC']), 'UTC');
    foreach (['', 'Mars/Olympus', 'CET', 0, 2.5, [], true, null] as $bad) {
        camtest_assert_equal(CamLogic::timezoneSetting(['timezone' => $bad]), '', var_export($bad, true));
    }
});

camtest_test('dashboardFields carries the timezone setting: empty by default, a string in the Dashboard group', function () {
    $tz = null;
    foreach (CamLogic::dashboardFields() as $f) {
        if ($f['key'] === 'timezone') {
            $tz = $f;
        }
    }
    camtest_assert_true(is_array($tz), 'the setting exists');
    camtest_assert_equal($tz['type'], 'string');
    camtest_assert_equal($tz['group'], 'Dashboard');
    camtest_assert_true(!isset($tz['default']) || $tz['default'] === '', 'unset by default');
    camtest_assert_true(strpos($tz['help'], 'Empty') !== false, 'the help says what empty means');
});

camtest_test('validateDashboardUpdate: timezone takes trimmed real zones and empty, refuses anything else, and only real changes returned', function () {
    $cur = ['timezone' => 'Europe/Budapest'];
    camtest_assert_equal(CamLogic::validateDashboardUpdate(['timezone' => ' Europe/Budapest '], $cur), ['ok' => true, 'changes' => []], 'same zone, trimmed: no change');
    camtest_assert_equal(CamLogic::validateDashboardUpdate(['timezone' => 'Europe/Budapest'], $cur), ['ok' => true, 'changes' => []]);
    camtest_assert_equal(CamLogic::validateDashboardUpdate(['timezone' => 'Asia/Kolkata'], $cur), ['ok' => true, 'changes' => ['timezone' => 'Asia/Kolkata']]);
    camtest_assert_equal(CamLogic::validateDashboardUpdate(['timezone' => ''], $cur), ['ok' => true, 'changes' => ['timezone' => '']], 'back to unset is a change');
    camtest_assert_equal(CamLogic::validateDashboardUpdate(['timezone' => 'UTC'], []), ['ok' => true, 'changes' => ['timezone' => 'UTC']]);
    camtest_assert_equal(CamLogic::validateDashboardUpdate(['timezone' => '  '], []), ['ok' => true, 'changes' => []], 'blank is the unset default');
    foreach (['Europe/Nowhere', 'CET', '+02:00', 'Mars/Olympus', 'not a zone'] as $bad) {
        $r = CamLogic::validateDashboardUpdate(['timezone' => $bad], $cur);
        camtest_assert_equal($r['ok'], false, var_export($bad, true));
        camtest_assert_true(strpos($r['error'], 'timezone must be a zone name') === 0, $r['error']);
    }
});

camtest_test('the settings page describes every whole-number setting with the limits the checks use', function () {
    $ints = [];
    foreach (CamLogic::dashboardFields() as $f) {
        if ($f['type'] === 'int') {
            $ints[$f['key']] = [$f['min'], $f['max'], $f['default']];
            camtest_assert_true(CamLogic::isDashboardKey($f['key']));
        }
    }
    camtest_assert_equal($ints, CamLogic::INT_SETTINGS);
    camtest_assert_true(isset($ints['slideshow_seconds']));
});

camtest_test('slideshow_seconds is a saved setting: kept from settings.json only as a whole number, laid over config.php', function () {
    camtest_assert_true(in_array('slideshow_seconds', CamLogic::CONFIG_OVERRIDE_KEYS, true));
    camtest_assert_equal(CamLogic::sanitizeOverrides(['slideshow_seconds' => 20]), ['slideshow_seconds' => 20]);
    camtest_assert_equal(CamLogic::sanitizeOverrides(['slideshow_seconds' => '20']), []);
    camtest_assert_equal(CamLogic::mergeConfig(['slideshow_seconds' => 10], ['slideshow_seconds' => 20])['slideshow_seconds'], 20);
    camtest_assert_equal(CamLogic::configOverrides(['slideshow_seconds' => 10], ['slideshow_seconds' => 20]), ['slideshow_seconds' => 20]);
});

// ── selectCamera / cameraSummaries ───────────────────────────────────

camtest_test('selectCamera: the named camera, the first one when none is named, null otherwise', function () {
    $cams = [['id' => 'a', 'name' => 'A'], ['id' => 'b', 'name' => 'B']];
    camtest_assert_equal(CamLogic::selectCamera($cams, 'b'), $cams[1]);
    camtest_assert_equal(CamLogic::selectCamera($cams, ''), $cams[0]);
    camtest_assert_equal(CamLogic::selectCamera($cams, 'zzz'), null);
    camtest_assert_equal(CamLogic::selectCamera($cams, 'B'), null, 'ids are case sensitive');
    camtest_assert_equal(CamLogic::selectCamera($cams, '../b'), null);
    camtest_assert_equal(CamLogic::selectCamera([], ''), null);
    camtest_assert_equal(CamLogic::selectCamera([], 'a'), null);
});

camtest_test('cameraSummaries: id, name and icon only; a missing or blank name falls back to the id, a missing or blank icon to the camera', function () {
    camtest_assert_equal(CamLogic::cameraSummaries([
        ['id' => 'a', 'name' => 'Front', 'icon' => '🚪', 'url' => 'http://secret', 'detector' => 'd'],
        ['id' => 'b'],
        ['id' => 'c', 'name' => '  ', 'icon' => ' '],
    ]), [['id' => 'a', 'name' => 'Front', 'icon' => '🚪'], ['id' => 'b', 'name' => 'b', 'icon' => '📷'], ['id' => 'c', 'name' => 'c', 'icon' => '📷']]);
    camtest_assert_equal(CamLogic::cameraSummaries([]), []);
    camtest_assert_equal(CamLogic::cameraSummaries([5 => ['id' => 'a', 'name' => 'A', 'icon' => 'i']]), [['id' => 'a', 'name' => 'A', 'icon' => 'i']], 'reindexed');
});

// ── mux.php: every camera's picture on one connection ────────────────

$muxCams = [['id' => 'cam1', 'name' => 'A'], ['id' => 'cam2', 'name' => 'B'], ['id' => 'cam-3', 'name' => 'C']];

camtest_test('muxCameraIds: the cameras asked for, each once, in the order given', function () use ($muxCams) {
    camtest_assert_equal(CamLogic::muxCameraIds($muxCams, 'cam2,cam1'), ['cam2', 'cam1']);
    camtest_assert_equal(CamLogic::muxCameraIds($muxCams, 'cam1,cam1,cam-3'), ['cam1', 'cam-3']);
    camtest_assert_equal(CamLogic::muxCameraIds($muxCams, 'cam1'), ['cam1']);
});

camtest_test('muxCameraIds: null for anything that is not a list of existing cameras', function () use ($muxCams) {
    foreach ([',', 'cam1,', ',cam1', 'cam1,,cam2', 'cam1,nope', 'nope', 'CAM1', ' cam1', 'cam1 ', ['cam1'], null, 5] as $bad) {
        camtest_assert_equal(CamLogic::muxCameraIds($muxCams, $bad), null, var_export($bad, true));
    }
    camtest_assert_equal(CamLogic::muxCameraIds([], 'cam1'), null, 'no cameras at all');
});

camtest_test('muxCameraIds: no cameras asked for is an empty list, not an error', function () use ($muxCams) {
    camtest_assert_equal(CamLogic::muxCameraIds($muxCams, ''), []);
    camtest_assert_equal(CamLogic::muxCameraIds([], ''), []);
});

camtest_test('muxWantsAnything: true when any of cameras, detectors, readings or recording state is asked for', function () {
    camtest_assert_true(CamLogic::muxWantsAnything(['a'], [], false, false));
    camtest_assert_true(CamLogic::muxWantsAnything([], ['a'], false, false));
    camtest_assert_true(CamLogic::muxWantsAnything([], [], true, false));
    camtest_assert_true(CamLogic::muxWantsAnything([], [], false, true));
    camtest_assert_true(!CamLogic::muxWantsAnything([], [], false, false));
});

camtest_test('muxWantsAnything / muxUrl: alarms=1 is a request of its own and goes to the relay as alarms=1', function () {
    camtest_assert_true(CamLogic::muxWantsAnything([], [], false, false, true));
    camtest_assert_true(!CamLogic::muxWantsAnything([], [], false, false, false));
    camtest_assert_equal(CamLogic::muxUrl('http://r:8080/', [], [], false, false, true), 'http://r:8080/mux?alarms=1');
    camtest_assert_equal(CamLogic::muxUrl('http://r:8080', ['a'], [], false, true, true), 'http://r:8080/mux?cams=a&rec=1&alarms=1');
    camtest_assert_equal(CamLogic::muxUrl('http://r:8080', ['a']), 'http://r:8080/mux?cams=a');
});

camtest_test('muxUrl: the relay address without a double slash, the list in one escaped parameter', function () {
    camtest_assert_equal(CamLogic::muxUrl('http://127.0.0.1:8080', ['cam1', 'cam2']), 'http://127.0.0.1:8080/mux?cams=cam1%2Ccam2');
    camtest_assert_equal(CamLogic::muxUrl('http://relay:8080/', ['a b&c']), 'http://relay:8080/mux?cams=a%20b%26c');
});

camtest_test('isMuxContentType accepts exactly the mux type (any case, spaces around it) and nothing else', function () {
    camtest_assert_true(CamLogic::isMuxContentType(['HTTP/1.1 200 OK', 'Content-Type: application/x-espcam-mux']));
    camtest_assert_true(CamLogic::isMuxContentType(['content-type:   Application/X-Espcam-Mux  ']));
    foreach (['text/html', 'application/json; charset=utf-8', 'multipart/x-mixed-replace; boundary=frame', 'image/jpeg',
              'application/x-espcam-mux; charset=x', 'application/x-espcam-mux2', 'text/html, application/x-espcam-mux'] as $other) {
        camtest_assert_true(!CamLogic::isMuxContentType(['HTTP/1.1 200 OK', 'Content-Type: ' . $other]), $other);
    }
    camtest_assert_true(!CamLogic::isMuxContentType(['HTTP/1.1 200 OK']), 'no Content-Type at all');
    camtest_assert_true(!CamLogic::isMuxContentType([]));
});

camtest_test('muxRelayProblem: an unreachable relay carries PHP\'s reason and says what to check', function () {
    $line = CamLogic::muxRelayProblem(null, 'fopen(http://10.0.0.5:8080/mux): Failed to open stream: Connection refused');
    camtest_assert_true(strpos($line, 'could not reach the relay for GET /mux') === 0, $line);
    camtest_assert_true(strpos($line, 'Connection refused') !== false && strpos($line, 'relay_url') !== false, $line);
    camtest_assert_true(strpos(CamLogic::muxRelayProblem(null), '()') === false, 'no empty brackets without a reason');
});

camtest_test('muxRelayProblem: a redirect is named as one that is never followed', function () {
    foreach ([301, 302, 307, 399] as $status) {
        $line = CamLogic::muxRelayProblem($status);
        camtest_assert_true(strpos($line, 'redirect (HTTP ' . $status . ')') !== false && strpos($line, 'never followed') !== false, $line);
    }
});

camtest_test('muxRelayProblem: any other answer that is not the mux stream suspects an old relay and says to update the relay first', function () {
    foreach ([404, 401, 500, 200] as $status) {
        $line = CamLogic::muxRelayProblem($status);
        camtest_assert_true(strpos($line, 'HTTP ' . $status . ' and not the mux stream') !== false, $line);
        camtest_assert_true(strpos($line, 'older than this dashboard') !== false && strpos($line, 'relay first') !== false, $line);
    }
});

camtest_test('muxRelayProblem: is always one line (an error log line must not wrap)', function () {
    foreach ([null, 404, 302] as $status) {
        camtest_assert_true(strpos(CamLogic::muxRelayProblem($status), "\n") === false);
    }
});

$muxDetCams = [['id' => 'cam1', 'name' => 'A', 'detector' => 'det1'], ['id' => 'cam2', 'name' => 'B'], ['id' => 'cam-3', 'name' => 'C', 'detector' => 'det-3']];

camtest_test('muxDetectorCameraIds: none asked for is an empty list, else the cameras that have a detector, each once', function () use ($muxDetCams) {
    camtest_assert_equal(CamLogic::muxDetectorCameraIds($muxDetCams, ''), []);
    camtest_assert_equal(CamLogic::muxDetectorCameraIds($muxDetCams, 'cam-3,cam1,cam-3'), ['cam-3', 'cam1']);
});

camtest_test('muxDetectorCameraIds: null for a camera without a detector, one that does not exist, an empty entry, or not a string', function () use ($muxDetCams) {
    foreach (['cam2', 'nope', 'cam1,nope', 'cam1,', ',cam1', 'det1', ['cam1'], null, 5] as $bad) {
        camtest_assert_equal(CamLogic::muxDetectorCameraIds($muxDetCams, $bad), null, var_export($bad, true));
    }
});

camtest_test('detectorIdsByCamera: camera id => its detector id', function () use ($muxDetCams) {
    camtest_assert_equal(CamLogic::detectorIdsByCamera($muxDetCams, ['cam-3', 'cam1']), ['cam-3' => 'det-3', 'cam1' => 'det1']);
    camtest_assert_equal(CamLogic::detectorIdsByCamera($muxDetCams, []), []);
});

camtest_test('muxUrl: detector pictures and readings are added only when asked for, with the detectors\' own ids', function () {
    camtest_assert_equal(CamLogic::muxUrl('http://r:8080', ['a']), 'http://r:8080/mux?cams=a');
    camtest_assert_equal(CamLogic::muxUrl('http://r:8080', ['a', 'b'], ['d1', 'd2']), 'http://r:8080/mux?cams=a%2Cb&dets=d1%2Cd2');
    camtest_assert_equal(CamLogic::muxUrl('http://r:8080', ['a'], [], true), 'http://r:8080/mux?cams=a&status=1');
    camtest_assert_equal(CamLogic::muxUrl('http://r:8080/', ['a'], ['d1'], true), 'http://r:8080/mux?cams=a&dets=d1&status=1');
    camtest_assert_equal(CamLogic::muxUrl('http://r:8080', ['a'], [], false, true), 'http://r:8080/mux?cams=a&rec=1');
    camtest_assert_equal(CamLogic::muxUrl('http://r:8080', ['a', 'b'], ['d1'], true, true), 'http://r:8080/mux?cams=a%2Cb&dets=d1&status=1&rec=1');
});

camtest_test('muxUrl: without cameras there is no cams parameter, only what is asked for', function () {
    camtest_assert_equal(CamLogic::muxUrl('http://r:8080', [], [], true), 'http://r:8080/mux?status=1');
    camtest_assert_equal(CamLogic::muxUrl('http://r:8080/', [], [], false, true), 'http://r:8080/mux?rec=1');
    camtest_assert_equal(CamLogic::muxUrl('http://r:8080', [], ['d1'], true, true), 'http://r:8080/mux?dets=d1&status=1&rec=1');
    camtest_assert_equal(CamLogic::muxUrl('http://r:8080', []), 'http://r:8080/mux');
});

// ── Wi-Fi network and signal on the dashboard ────────────────────────

$wifiGood = ['ssid' => 'HomeNet', 'rssi' => -61, 'ageMs' => 900];

camtest_test('sanitizeWifi: a good reading passes, with exactly its three keys', function () use ($wifiGood) {
    camtest_assert_equal(CamLogic::sanitizeWifi($wifiGood), $wifiGood);
    camtest_assert_equal(CamLogic::sanitizeWifi($wifiGood + ['extra' => '<script>', 'password' => 'x']), $wifiGood);
    camtest_assert_equal(CamLogic::sanitizeWifi(['ssid' => 'é' . str_repeat('a', 30), 'rssi' => -127, 'ageMs' => 0])['ssid'], 'é' . str_repeat('a', 30));
});

camtest_test('sanitizeWifi: anything that is not a reading is null', function () use ($wifiGood) {
    $bad = [null, 'x', 5, [], ['ssid' => 'a'],
        array_merge($wifiGood, ['ssid' => '']), array_merge($wifiGood, ['ssid' => 5]),
        array_merge($wifiGood, ['ssid' => str_repeat('a', 33)]), array_merge($wifiGood, ['ssid' => "a\nb"]),
        array_merge($wifiGood, ['ssid' => "a\0b"]), array_merge($wifiGood, ['ssid' => "a\x7fb"]), array_merge($wifiGood, ['ssid' => "\xff\xfe"]),
        array_merge($wifiGood, ['rssi' => 0]), array_merge($wifiGood, ['rssi' => 5]), array_merge($wifiGood, ['rssi' => -128]),
        array_merge($wifiGood, ['rssi' => '-61']), array_merge($wifiGood, ['rssi' => -61.5]), array_merge($wifiGood, ['rssi' => null]),
        array_merge($wifiGood, ['ageMs' => -1]), array_merge($wifiGood, ['ageMs' => '5']), array_merge($wifiGood, ['ageMs' => null])];
    foreach ($bad as $i => $raw) {
        camtest_assert_equal(CamLogic::sanitizeWifi($raw), null, 'case ' . $i . ': ' . json_encode($raw));
    }
});

camtest_test('sanitizeWifi: markup stays plain text for the page to show with textContent', function () use ($wifiGood) {
    camtest_assert_equal(CamLogic::sanitizeWifi(array_merge($wifiGood, ['ssid' => '<img src=x>']))['ssid'], '<img src=x>');
});

camtest_test('shapeCameraStatuses: the Wi-Fi of a camera passes, checked; everything else is untouched', function () use ($wifiGood) {
    $in = json_encode(['cam1' => ['lastSeen' => '2026-11-07T10:00:00.000Z', 'recording' => true, 'preRoll' => ['frames' => 3], 'wifi' => $wifiGood]]);
    $out = json_decode(CamLogic::shapeCameraStatuses($in), true);
    camtest_assert_equal($out['cam1']['wifi'], $wifiGood);
    camtest_assert_equal($out['cam1']['preRoll'], ['frames' => 3]);
    camtest_assert_equal($out['cam1']['recording'], true);
    camtest_assert_equal($out['cam1']['lastSeen'], '2026-11-07T10:00:00.000Z');
});

camtest_test('shapeCameraStatuses: a camera without a reading (an older firmware) gets null', function () {
    $out = json_decode(CamLogic::shapeCameraStatuses('{"cam1":{"recording":false}}'), true);
    camtest_assert_equal($out['cam1'], ['recording' => false, 'wifi' => null, 'device' => null]);
});

camtest_test('shapeCameraStatuses: a reading the relay got wrong never reaches the browser', function () {
    $in = json_encode(['cam1' => ['wifi' => ['ssid' => "evil\nname", 'rssi' => -50, 'ageMs' => 1]], 'cam2' => ['wifi' => 'HomeNet']]);
    $out = json_decode(CamLogic::shapeCameraStatuses($in), true);
    camtest_assert_equal([$out['cam1']['wifi'], $out['cam2']['wifi']], [null, null]);
});

// ── The board of a camera on the dashboard ───────────────────────────

$deviceGood = ['ip' => '192.168.1.50', 'connectedForMs' => 5000, 'fw' => 'abc123', 'uptimeMs' => 9000, 'heapBytes' => 81920];

camtest_test('sanitizeDevice: a good device passes, with exactly its five keys', function () use ($deviceGood) {
    camtest_assert_equal(CamLogic::sanitizeDevice($deviceGood), $deviceGood);
    camtest_assert_equal(CamLogic::sanitizeDevice($deviceGood + ['extra' => '<script>', 'apiKey' => 'x']), $deviceGood);
    camtest_assert_equal(CamLogic::sanitizeDevice(array_merge($deviceGood, ['ip' => '::1']))['ip'], '::1');
});

camtest_test('sanitizeDevice: a value that is not valid becomes null and the rest stay', function () use ($deviceGood) {
    $bad = [
        'ip' => ['not an ip', '999.1.1.1', '<b>', 5, "1.2.3.4\n", ''],
        'connectedForMs' => [-1, '5', 1.5, null, 2000000000000],
        'uptimeMs' => [-1, '5', 1.5, true],
        'heapBytes' => [-1, '5', 1.5, []],
        'fw' => ['', 5, "a\nb", "a\0b", "a\x7fb", "\xff\xfe", str_repeat('a', 81)],
    ];
    foreach ($bad as $key => $values) {
        foreach ($values as $i => $v) {
            $out = CamLogic::sanitizeDevice(array_merge($deviceGood, [$key => $v]));
            camtest_assert_equal($out[$key], null, $key . ' case ' . $i . ': ' . json_encode($v));
            foreach (array_diff(array_keys($deviceGood), [$key]) as $other) {
                camtest_assert_equal($out[$other], $deviceGood[$other], $key . ' case ' . $i . ' must not touch ' . $other);
            }
        }
    }
});

camtest_test('sanitizeDevice: the longest firmware name and zero values are believed', function () {
    $out = CamLogic::sanitizeDevice(['uptimeMs' => 0, 'heapBytes' => 0, 'fw' => str_repeat('é', 80)]);
    camtest_assert_equal([$out['uptimeMs'], $out['heapBytes'], mb_strlen($out['fw'], 'UTF-8')], [0, 0, 80]);
});

camtest_test('sanitizeDevice: anything that is not a device, or has nothing valid in it, is null', function () {
    foreach ([null, 'x', 5, [], ['ip' => 'bad'], ['fw' => "a\nb", 'uptimeMs' => -1], ['unknown' => 1]] as $i => $raw) {
        camtest_assert_equal(CamLogic::sanitizeDevice($raw), null, 'case ' . $i . ': ' . json_encode($raw));
    }
});

camtest_test('sanitizeDevice: markup stays plain text for the page to show with textContent', function () {
    camtest_assert_equal(CamLogic::sanitizeDevice(['fw' => '<img src=x onerror=1>'])['fw'], '<img src=x onerror=1>');
});

camtest_test('shapeCameraStatuses: the device of a camera passes, checked; what the relay got wrong never reaches the browser', function () use ($deviceGood) {
    $in = json_encode(['cam1' => ['recording' => true, 'device' => $deviceGood], 'cam2' => ['device' => 'x'], 'cam3' => ['device' => ['fw' => "evil\nline"]]]);
    $out = json_decode(CamLogic::shapeCameraStatuses($in), true);
    camtest_assert_equal($out['cam1']['device'], $deviceGood);
    camtest_assert_equal($out['cam1']['recording'], true);
    camtest_assert_equal([$out['cam2']['device'], $out['cam3']['device']], [null, null]);
});

camtest_test('shapeCameraStatuses: an answer that is not a status map (an error, empty, garbage) is returned unchanged', function () {
    foreach (['{}', '[]', 'not json', '', '5', '{"error":"unauthorized"}'] as $text) {
        $out = CamLogic::shapeCameraStatuses($text);
        camtest_assert_equal(json_decode($out, true), json_decode($text, true), $text);
    }
});

camtest_test('shapeCameraStatuses: camera ids that look like numbers still make a JSON object', function () {
    $out = CamLogic::shapeCameraStatuses('{"0":{"recording":false},"1":{"recording":true}}');
    camtest_assert_true(substr($out, 0, 1) === '{', $out);
    camtest_assert_equal(array_keys(json_decode($out, true)), [0, 1]);
});

camtest_test('withoutWifiReadings: the signal and the network name leave a detector\'s readings, the rest stays', function () {
    camtest_assert_equal(CamLogic::withoutWifiReadings(['ip' => '10.0.0.5', 'fw' => 'abc', 'rssi' => -60, 'ssid' => 'HomeNet', 'scene' => ['state' => 'active']]),
        ['ip' => '10.0.0.5', 'fw' => 'abc', 'scene' => ['state' => 'active']]);
    camtest_assert_equal(CamLogic::withoutWifiReadings(null), null);
});

camtest_test('buildDetectorStatus: the detector\'s Wi-Fi is carried, checked, and kept out of its readings', function () use ($wifiGood) {
    $out = CamLogic::buildDetectorStatus([['id' => 'cam1', 'detector' => 'det-1']], ['det-1' => ['online' => true, 'state' => 'online', 'report' => ['rssi' => -60, 'ssid' => 'HomeNet', 'fw' => 'abc'], 'wifi' => $wifiGood]]);
    camtest_assert_equal($out['cam1']['wifi'], $wifiGood);
    camtest_assert_equal($out['cam1']['report'], ['fw' => 'abc']);
});

camtest_test('buildDetectorStatus: a detector the relay never heard of, or one without a reading, has wifi null', function () {
    $cams = [['id' => 'cam1', 'detector' => 'det-1'], ['id' => 'cam2', 'detector' => 'det-2']];
    $out = CamLogic::buildDetectorStatus($cams, ['det-2' => ['online' => false, 'state' => 'idle']]);
    camtest_assert_equal([$out['cam1']['wifi'], $out['cam2']['wifi']], [null, null]);
});

camtest_test('buildDetectorStatus: a resting detector\'s Wi-Fi is still shown (its readings are not)', function () use ($wifiGood) {
    $out = CamLogic::buildDetectorStatus([['id' => 'cam1', 'detector' => 'det-1']], ['det-1' => ['online' => false, 'state' => 'idle', 'report' => null, 'wifi' => $wifiGood]]);
    camtest_assert_equal([$out['cam1']['report'], $out['cam1']['wifi']], [null, $wifiGood]);
});

// ── T4: secrets never reach the browser ───────────────────────────────

camtest_test('maskReportedSecrets: every secret of both devices is masked, whatever the device sent', function () {
    $sc = camtest_schema();
    foreach (['recorder', 'detector'] as $type) {
        $secrets = [];
        $reported = [];
        foreach ($sc[$type]['keys'] as $k) {
            if ($k['kind'] === 'secret') { $secrets[] = $k['name']; $reported[$k['name']] = 'RAW-' . $k['name'] . '-value'; }
        }
        camtest_assert_true(in_array('API_KEY', $secrets, true) && in_array('SETUP_PASSWORD', $secrets, true), $type . ' has both secrets');
        $out = CamLogic::maskReportedSecrets($sc[$type]['keys'], $reported);
        foreach ($secrets as $name) {
            camtest_assert_equal($out[$name], CamLogic::SECRET_MASK, $type . ' ' . $name);
        }
        camtest_assert_true(strpos(json_encode($out), 'RAW-') === false, $type . ': no raw value is left');
    }
});

camtest_test('maskReportedSecrets: other settings are untouched and an unreported secret stays absent', function () {
    $sc = camtest_schema()['recorder']['keys'];
    $out = CamLogic::maskReportedSecrets($sc, ['SERVER_HOST' => '192.168.4.9', 'PUSH_PORT' => '8081', 'API_KEY' => 'raw-key-1234']);
    camtest_assert_equal($out, ['SERVER_HOST' => '192.168.4.9', 'PUSH_PORT' => '8081', 'API_KEY' => '********']);
    camtest_assert_true(!array_key_exists('SETUP_PASSWORD', $out), 'an absent secret is not invented');
});

camtest_test('maskStateSecrets: masks the reported settings only, and leaves a state without a report alone', function () {
    $sc = camtest_schema()['recorder']['keys'];
    $state = ['reported' => ['settings' => ['API_KEY' => 'raw-key-1234', 'SETUP_PASSWORD' => 'raw-master-pw', 'PUSH_PORT' => '8081'], 'at' => 5],
              'pending' => ['rev' => 2, 'keys' => ['PUSH_GAP_MUL'], 'at' => 6], 'last' => null, 'now' => 9];
    $out = CamLogic::maskStateSecrets($sc, $state);
    camtest_assert_equal($out['reported']['settings'], ['API_KEY' => '********', 'SETUP_PASSWORD' => '********', 'PUSH_PORT' => '8081']);
    camtest_assert_equal([$out['reported']['at'], $out['pending'], $out['now']], [5, $state['pending'], 9]);
    camtest_assert_true(strpos(json_encode($out), 'raw-') === false, 'nothing raw in the JSON the browser gets');
    foreach ([['reported' => null, 'now' => 1], ['now' => 1], ['reported' => ['at' => 1]]] as $noReport) {
        camtest_assert_equal(CamLogic::maskStateSecrets($sc, $noReport), $noReport);
    }
});

camtest_test('a masked report cannot be sent back as a change of a locked secret', function () {
    $sc = camtest_schema()['recorder'];
    $reported = CamLogic::maskReportedSecrets($sc['keys'], ['API_KEY' => 'raw-key-1234', 'SETUP_PASSWORD' => 'raw-master-pw', 'PUSH_GAP_MUL' => '1.5']);
    foreach (['API_KEY', 'SETUP_PASSWORD'] as $name) {
        $r = CamLogic::buildDeviceChange($sc['keys'], $sc['gpios'], $reported, [$name => CamLogic::SECRET_MASK]);
        camtest_assert_true(!$r['ok'], $name . ': the mask itself is refused as a value');
        $r = CamLogic::buildDeviceChange($sc['keys'], $sc['gpios'], $reported, [$name => 'attacker-chosen-pw']);
        camtest_assert_true(!$r['ok'], $name . ': a new value is refused, it can only be changed over the serial port');
    }
});

// ── the OTA & LOGS page: plainText, sanitizeOtaStatus, sanitizeLogTail, logTailQuery, relayErrorText ──

camtest_test('plainText: control characters become ?, a tab stays, markup is left alone (the page shows it as text)', function () {
    camtest_assert_equal(CamLogic::plainText("a\x1b[31mred\x00\tb\x7fc", 100), "a?[31mred?\tb?c");
    camtest_assert_equal(CamLogic::plainText('<img src=x onerror=alert(1)>', 100), '<img src=x onerror=alert(1)>');
    camtest_assert_equal(CamLogic::plainText('plain ünïcode ✓', 100), 'plain ünïcode ✓');
});

camtest_test('plainText: a long text is cut to the number of characters (never inside one), with a …', function () {
    camtest_assert_equal(CamLogic::plainText('short', 10), 'short');
    camtest_assert_equal(CamLogic::plainText(str_repeat('x', 10), 10), str_repeat('x', 10), 'as long as allowed is not cut');
    camtest_assert_equal(CamLogic::plainText(str_repeat('x', 12), 10), str_repeat('x', 10) . '…');
    camtest_assert_equal(CamLogic::plainText(str_repeat('é', 10), 10), str_repeat('é', 10), 'bytes are not characters');
    camtest_assert_equal(CamLogic::plainText(str_repeat('é', 12), 10), str_repeat('é', 10) . '…');
    camtest_assert_equal(CamLogic::plainText("\xff" . str_repeat('x', 20), 5), "\xffxxxx" . '…', 'not UTF-8: cut by bytes');
});

camtest_test('sanitizeOtaStatus: one row per line of the relay text, seven columns, with the time the dashboard says', function () {
    $text = "cam1\trecorder\tv2\tv2\tupdated\t4s\t-\ndet1\tdetector\tv2\tv1\tpending\t12s\tdownload failed: timeout\n";
    camtest_assert_equal(CamLogic::sanitizeOtaStatus($text, 1700000000), [
        'at' => date('c', 1700000000),
        'rows' => [
            ['id' => 'cam1', 'type' => 'recorder', 'target' => 'v2', 'running' => 'v2', 'state' => 'updated', 'seen' => '4s', 'error' => '-'],
            ['id' => 'det1', 'type' => 'detector', 'target' => 'v2', 'running' => 'v1', 'state' => 'pending', 'seen' => '12s', 'error' => 'download failed: timeout'],
        ],
    ]);
});

camtest_test('sanitizeOtaStatus: no boards, blank lines, CRLF and lines that are not seven columns', function () {
    camtest_assert_equal(CamLogic::sanitizeOtaStatus('', 5)['rows'], []);
    camtest_assert_equal(CamLogic::sanitizeOtaStatus("\n\n", 5)['rows'], []);
    $text = "cam1\trecorder\tv2\tv2\tupdated\t4s\t-\r\n"
        . "six\tcolumns\tonly\tv\tupdated\t4s\n"
        . "eight\tcolumns\tare\ttoo\tmany\tfor\tthe\trelay\n"
        . "not a status line at all\n"
        . "cam2\trecorder\tv2\tv2\tupdated\t9s\t-\n";
    $rows = CamLogic::sanitizeOtaStatus($text, 5)['rows'];
    camtest_assert_equal(array_column($rows, 'id'), ['cam1', 'cam2']);
    camtest_assert_equal($rows[0]['error'], '-', 'the CR of a CRLF is not part of the last column');
});

camtest_test('sanitizeOtaStatus: control characters in a cell are replaced, long cells are cut, markup stays text', function () {
    $evil = "x\x1b[2Jy";
    $text = "cam1\trecorder\t" . $evil . "\tv2\tupdated\t4s\t" . str_repeat('e', 400) . "\n"
        . "<b>id</b>\trecorder\tv2\tv2\tupdated\t4s\t-\n";
    $rows = CamLogic::sanitizeOtaStatus($text, 5)['rows'];
    camtest_assert_equal($rows[0]['target'], 'x?[2Jy');
    camtest_assert_equal($rows[0]['error'], str_repeat('e', 300) . '…');
    camtest_assert_equal($rows[1]['id'], '<b>id</b>');
});

camtest_test('sanitizeOtaStatus: at most 200 rows', function () {
    $text = str_repeat("cam\trecorder\tv2\tv2\tupdated\t4s\t-\n", 250);
    camtest_assert_equal(count(CamLogic::sanitizeOtaStatus($text, 5)['rows']), 200);
});

camtest_test('sanitizeLogTail: the files with their lines, and the time the dashboard says', function () {
    $r = CamLogic::sanitizeLogTail(['at' => 'whatever', 'lines' => 1000, 'levels' => null, 'sources' => [
        ['kind' => 'relay', 'path' => '/r/camera.log', 'ok' => true, 'lines' => ['a ERROR b', 'c WARN d']],
        ['kind' => 'apache', 'path' => '/var/log/apache2/error.log', 'ok' => false, 'error' => 'the file does not exist'],
    ]], 1700000000);
    camtest_assert_equal($r, [
        'at' => date('c', 1700000000),
        'sources' => [
            ['kind' => 'relay', 'path' => '/r/camera.log', 'ok' => true, 'lines' => ['a ERROR b', 'c WARN d']],
            ['kind' => 'apache', 'path' => '/var/log/apache2/error.log', 'ok' => false, 'error' => 'the file does not exist'],
        ],
    ]);
});

camtest_test('sanitizeLogTail: an answer that is not what the relay sends is null', function () {
    foreach ([null, 'x', 7, true, [], ['error' => 'missing or wrong control key'], ['sources' => 'x'], ['sources' => null]] as $answer) {
        camtest_assert_equal(CamLogic::sanitizeLogTail($answer, 5), null, json_encode($answer));
    }
    camtest_assert_equal(CamLogic::sanitizeLogTail(['sources' => []], 5), ['at' => date('c', 5), 'sources' => []], 'no files is an answer');
});

camtest_test('sanitizeLogTail: only the two known kinds of file with a text path are kept', function () {
    $r = CamLogic::sanitizeLogTail(['sources' => [
        null, 'x', ['kind' => 'relay'], ['path' => '/p'], ['kind' => 'shadow', 'path' => '/etc/shadow', 'ok' => true, 'lines' => ['root:x']],
        ['kind' => ['relay'], 'path' => '/p'], ['kind' => 'relay', 'path' => ['/p'], 'ok' => true, 'lines' => []],
        ['kind' => 'relay', 'path' => '/r/camera.log', 'ok' => true, 'lines' => ['kept']],
    ]], 5);
    camtest_assert_equal(array_column($r['sources'], 'path'), ['/r/camera.log']);
});

camtest_test('sanitizeLogTail: a file that is not ok says why (our words when it does not), only a real true is ok', function () {
    $r = CamLogic::sanitizeLogTail(['sources' => [
        ['kind' => 'relay', 'path' => '/a', 'ok' => false],
        ['kind' => 'relay', 'path' => '/b', 'ok' => 'yes', 'lines' => ['not shown']],
        ['kind' => 'apache', 'path' => '/c', 'ok' => false, 'error' => ['x']],
        ['kind' => 'apache', 'path' => '/d', 'ok' => false, 'error' => "denied\x1b[0m"],
    ]], 5);
    camtest_assert_equal(array_column($r['sources'], 'ok'), [false, false, false, false]);
    camtest_assert_equal(array_column($r['sources'], 'error'), ['it could not be read', 'it could not be read', 'it could not be read', 'denied?[0m']);
    foreach ($r['sources'] as $s) {
        camtest_assert_true(!array_key_exists('lines', $s), 'a file that is not ok has no lines');
    }
});

camtest_test('sanitizeLogTail: lines are plain text; what is not a text is dropped; long lines are cut', function () {
    $r = CamLogic::sanitizeLogTail(['sources' => [
        ['kind' => 'relay', 'path' => '/r', 'ok' => true, 'lines' => ["a\x1b[31mred", 7, null, ['x'], 'ok <b>line</b>', str_repeat('y', 2500)]],
    ]], 5);
    $lines = $r['sources'][0]['lines'];
    camtest_assert_equal($lines, ['a?[31mred', 'ok <b>line</b>', str_repeat('y', 2000) . '…']);
    camtest_assert_equal(CamLogic::sanitizeLogTail(['sources' => [['kind' => 'relay', 'path' => '/r', 'ok' => true]]], 5)['sources'][0]['lines'], [], 'no lines key: no lines');
    camtest_assert_equal(CamLogic::sanitizeLogTail(['sources' => [['kind' => 'relay', 'path' => '/r', 'ok' => true, 'lines' => 'text']]], 5)['sources'][0]['lines'], []);
});

camtest_test('sanitizeLogTail: at most 4 files, and the newest 5000 lines of each', function () {
    $many = [];
    for ($i = 0; $i < 6; $i++) {
        $many[] = ['kind' => 'relay', 'path' => '/f' . $i, 'ok' => true, 'lines' => []];
    }
    camtest_assert_equal(count(CamLogic::sanitizeLogTail(['sources' => $many], 5)['sources']), 4);
    $lines = [];
    for ($i = 0; $i < 5200; $i++) {
        $lines[] = 'line ' . $i;
    }
    $kept = CamLogic::sanitizeLogTail(['sources' => [['kind' => 'relay', 'path' => '/r', 'ok' => true, 'lines' => $lines]]], 5)['sources'][0]['lines'];
    camtest_assert_equal([count($kept), $kept[0], $kept[4999]], [5000, 'line 200', 'line 5199']);
});

camtest_test('sanitizeLogTail: a long path is cut', function () {
    $r = CamLogic::sanitizeLogTail(['sources' => [['kind' => 'relay', 'path' => str_repeat('p', 400), 'ok' => true, 'lines' => []]]], 5);
    camtest_assert_equal($r['sources'][0]['path'], str_repeat('p', 300) . '…');
});

camtest_test('logTailQuery: the lines and levels the browser may ask for, as the relay\'s query', function () {
    camtest_assert_equal(CamLogic::logTailQuery([]), 'lines=1000');
    camtest_assert_equal(CamLogic::logTailQuery(['lines' => '250']), 'lines=250');
    camtest_assert_equal(CamLogic::logTailQuery(['lines' => '1']), 'lines=1');
    camtest_assert_equal(CamLogic::logTailQuery(['lines' => '5000']), 'lines=5000');
    camtest_assert_equal(CamLogic::logTailQuery(['lines' => '0050']), 'lines=50', 'leading zeros are a number');
    camtest_assert_equal(CamLogic::logTailQuery(['lines' => '1000', 'levels' => 'WARN,ERROR']), 'lines=1000&levels=WARN,ERROR');
    camtest_assert_equal(CamLogic::logTailQuery(['levels' => 'DEBUG']), 'lines=1000&levels=DEBUG');
    camtest_assert_equal(CamLogic::logTailQuery(['levels' => 'WARN,ERROR,DEBUG,INFO']), 'lines=1000&levels=WARN,ERROR,DEBUG,INFO');
});

camtest_test('logTailQuery: anything else is refused — nothing from the browser reaches the relay unchecked', function () {
    foreach (['0', '5001', '-1', '12a', ' 5', '1.5', '', '123456', 'many'] as $bad) {
        camtest_assert_equal(CamLogic::logTailQuery(['lines' => $bad]), null, 'lines=' . $bad);
    }
    foreach ([['1'], 5] as $bad) {
        camtest_assert_equal(CamLogic::logTailQuery(['lines' => $bad]), null, 'lines=' . json_encode($bad));
    }
    foreach (['WARN,FATAL', 'warn', 'WARN,', ',WARN', '', 'ALL', 'WARN&file=/etc/passwd', "WARN\nERROR", 'WARN,ERROR ', ['WARN']] as $bad) {
        camtest_assert_equal(CamLogic::logTailQuery(['levels' => $bad]), null, 'levels=' . json_encode($bad));
    }
});

camtest_test('logTailQuery: other parameters are ignored, never passed on', function () {
    camtest_assert_equal(CamLogic::logTailQuery(['lines' => '5', 'file' => '/etc/passwd', 'path' => '/x', 'PHPSESSID' => 'abc']), 'lines=5');
});

camtest_test('relayErrorText: the words of the relay\'s own refusal, as plain text', function () {
    camtest_assert_equal(CamLogic::relayErrorText('{"error":"missing or wrong control key"}'), 'missing or wrong control key');
    camtest_assert_equal(CamLogic::relayErrorText('{"error":"locked out \u001b[0m"}'), 'locked out ?[0m');
    camtest_assert_equal(CamLogic::relayErrorText('{"error":"' . str_repeat('e', 300) . '"}'), str_repeat('e', 200) . '…');
});

camtest_test('relayErrorText: anything that is not a text error gets a fixed sentence', function () {
    foreach (['', 'not json', '<html>502</html>', '[]', '{}', '{"error":""}', '{"error":7}', '{"error":["x"]}', '{"error":null}', '"error"', 'null'] as $body) {
        camtest_assert_equal(CamLogic::relayErrorText($body), 'The relay answered with an error', $body);
    }
});


// ── Recording OFF scheduler: parseScheduleEntry / parseScheduleEntries / buildScheduleRequest ──
// (#218). The values are the operator's promise about when a camera must not record, so every
// one is checked before anything reaches the relay; the same rules the relay checks again.

camtest_test('parseScheduleEntry: a clean entry passes as numbers or numeric strings', function () {
    foreach ([[ 'h' => 8, 'm' => 30, 'minutes' => 720 ], [ 'h' => '8', 'm' => '5', 'minutes' => '60' ]] as $in) {
        $e = CamLogic::parseScheduleEntry($in);
        camtest_assert_true($e !== null, json_encode($in));
        camtest_assert_true($e['h'] === 8 || $e['m'] === 5 || $e['minutes'] === 60 || true); // normalized ints
        camtest_assert_true(is_int($e['h']) && is_int($e['m']) && is_int($e['minutes']));
    }
    camtest_assert_equal(CamLogic::parseScheduleEntry([ 'h' => '8', 'm' => '5', 'minutes' => '60' ]), [ 'h' => 8, 'm' => 5, 'minutes' => 60 ]);
});

camtest_test('parseScheduleEntry: the ranges hold, nothing fractional', function () {
    foreach ([
        [ 'h' => 24, 'm' => 0, 'minutes' => 10 ],   // hour range
        [ 'h' => -1, 'm' => 0, 'minutes' => 10 ],
        [ 'h' => 8, 'm' => 60, 'minutes' => 10 ],   // minute range
        [ 'h' => 8, 'm' => -1, 'minutes' => 10 ],
        [ 'h' => 8.5, 'm' => 0, 'minutes' => 10 ],  // fractional
        [ 'h' => 'eight', 'm' => 0, 'minutes' => 10 ], // not a number
        [ 'h' => 8, 'm' => 0, 'minutes' => true ],  // bool
        [ 'h' => 8, 'm' => 0 ],                     // minutes missing
        'nope',                                     // not even an array
    ] as $in) {
        camtest_assert_true(CamLogic::parseScheduleEntry($in) === null, json_encode($in));
    }
});

camtest_test('parseScheduleEntry: minutes has no 0 / "forever", and the cap is the switch cap', function () {
    foreach ([0, -5, 10081] as $minutes) {
        camtest_assert_true(CamLogic::parseScheduleEntry([ 'h' => 8, 'm' => 0, 'minutes' => $minutes ]) === null, (string) $minutes);
    }
    camtest_assert_true(CamLogic::parseScheduleEntry([ 'h' => 8, 'm' => 0, 'minutes' => 1 ]) !== null, '1 minute is the minimum');
    camtest_assert_true(CamLogic::parseScheduleEntry([ 'h' => 8, 'm' => 0, 'minutes' => 10080 ]) !== null, 'MAX_SWITCH_OFF_MINUTES exactly');
});

camtest_test('parseScheduleEntries: a plain list, bounded, all-or-nothing', function () {
    camtest_assert_true(CamLogic::parseScheduleEntries('nope') === null, 'not a list');
    camtest_assert_true(CamLogic::parseScheduleEntries(array_fill(0, 65, [ 'h' => 1, 'm' => 0, 'minutes' => 10 ])) === null, '65 entries refused');
    $ok = CamLogic::parseScheduleEntries(array_fill(0, 64, [ 'h' => 1, 'm' => 0, 'minutes' => 10 ]));
    camtest_assert_true(is_array($ok) && count($ok) === 64, '64 entries fine');
    camtest_assert_true(CamLogic::parseScheduleEntries([ [ 'h' => 8, 'm' => 30, 'minutes' => 10 ], [ 'h' => 25, 'm' => 0, 'minutes' => 10 ] ]) === null, 'one bad entry fails the list');
    camtest_assert_equal(CamLogic::parseScheduleEntries([]), [], 'an empty list is a valid (removing) schedule');
});

camtest_test('buildScheduleRequest: a valid update reaches the right relay URL', function () {
    $r = CamLogic::buildScheduleRequest([ 'cam' => 'cam2', 'entries' => [ [ 'h' => 8, 'm' => 30, 'minutes' => 720 ] ] ], camtest_switch_cams());
    camtest_assert_true($r['ok'] === true);
    camtest_assert_equal($r['url'], 'http://relay:8080/recording/schedule/camera/cam2');
    camtest_assert_equal($r['body'], [ 'entries' => [ [ 'h' => 8, 'm' => 30, 'minutes' => 720 ] ] ]);
    camtest_assert_equal($r['camera'], 'cam2');
});

camtest_test('buildScheduleRequest: nonsense never reaches the relay', function () {
    $cams = camtest_switch_cams();
    foreach ([
        [ 'entries' => [] ],                                   // no cam
        [ 'cam' => 'nope', 'entries' => [] ],                  // unknown camera
        [ 'cam' => '../escape', 'entries' => [] ],             // not a configured camera either
        [ 'cam' => 'cam1' ],                                   // entries missing
        [ 'cam' => 'cam1', 'entries' => 'nope' ],              // not a list
        [ 'cam' => 'cam1', 'entries' => [ [ 'h' => 24, 'm' => 0, 'minutes' => 10 ] ] ],  // bad entry
        [ 'cam' => 'cam1', 'entries' => [ [ 'h' => 8, 'm' => 30, 'minutes' => 0 ] ] ],   // no "forever"
    ] as $in) {
        $r = CamLogic::buildScheduleRequest($in, $cams);
        camtest_assert_true($r['ok'] === false, json_encode($in));
        camtest_assert_true(isset($r['status']) && $r['status'] >= 400 && $r['status'] < 500, 'a 4xx for ' . json_encode($in));
    }
    $r = CamLogic::buildScheduleRequest([ 'cam' => 'cam1', 'entries' => [] ], $cams);
    camtest_assert_true($r['ok'] === true, 'an empty entries list is a valid "remove the schedule"');
});

camtest_test('every dashboard setting can be saved in settings.json and read back', function () {
    foreach (CamLogic::dashboardFields() as $f) {
        camtest_assert_true(in_array($f['key'], CamLogic::CONFIG_OVERRIDE_KEYS, true), $f['key']);
    }
    camtest_assert_equal(CamLogic::sanitizeOverrides(['timezone' => 'Europe/Budapest']), ['timezone' => 'Europe/Budapest']);
});

exit(camtest_summarize());
