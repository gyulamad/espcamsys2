<?php
// lib/Logic.php — pure, dependency-free helper functions factored out of
// the various dashboard endpoints so they can be unit tested from the
// command line (`php tests/php/test_logic.php`) with no web server, no
// running relay, and no framework (no PHPUnit/Composer).
//
// Rules for anything added to this file:
//   - No $_GET/$_POST/$_SERVER access, no filesystem, no network calls.
//   - Every function takes plain values in and returns a plain value out,
//     so it can be called identically from a real request or from a test.
//
// See tests/php/test_logic.php for the unit tests covering this file.

class CamLogic
{
    // Only ever matches filenames the relay itself generates for saved
    // recordings — also rules out path traversal (no '/', no '..').
    // The pattern's body also goes into the page's JavaScript (index.php), where $ already means the very end;
    // PHP's $ also matches just before a trailing newline, so the PHP side adds the /D flag (review F-15).
    const SAFE_FILENAME_REGEX = '^[A-Za-z0-9_.-]+\.mp4$';
    const SAFE_FILENAME_PATTERN = '/' . self::SAFE_FILENAME_REGEX . '/D';

    // Constant-time comparison of both the username and password against
    // config — mirrors auth.php's use of hash_equals() so a wrong guess
    // doesn't leak timing info about how much of it was right.
    // Both are always compared (no short-circuit &&), so the time does not reveal whether the
    // username was right. A config with an empty username or password never matches anything
    // (hash_equals('', '') is true — that would let a request with NO login in).
    public static function checkCredentials(string $configUser, string $configPass, string $suppliedUser, string $suppliedPass): bool
    {
        $userOk = hash_equals($configUser, $suppliedUser);
        $passOk = hash_equals($configPass, $suppliedPass);
        return $userOk && $passOk && $configUser !== '' && $configPass !== '';
    }

    // What the template ships with; never acceptable as a real login.
    const PLACEHOLDER_CREDENTIAL = 'change-me';
    // (review PHP-007 reverted) the dashboard's minimum password length is 8.
    // Patch 0007 had raised it to 12 (NIST SP 800-63B §5.1.1.2 sets 8 as the
    // floor for memorized secrets paired with rate limiting AND MFA; the
    // dashboard has no MFA, and over Tor the per-IP throttle is moot, so the
    // argument was 8 is too low without MFA). Operators found 12 too strict
    // for a Tor-only dashboard already protected by the global exponential
    // back-off (15s → 30s → ... → 15min cap, see CamLogic::loginAfterFailure),
    // so the constant is back to 8 — the original value before the security
    // batch. Operators who want a stronger policy can set a 12+ char password
    // themselves; the throttle is what protects short passwords online.
    const MIN_PASSWORD_LENGTH = 8;

    // Why the configured login is not safe to run with, or null if it is fine. (The dashboard answers
    // 503 instead of showing anything until config.php is fixed.)
    public static function credentialProblem($user, $pass): ?string
    {
        if (!is_string($user) || $user === '') return 'auth_user is empty';
        if (!is_string($pass) || $pass === '') return 'auth_pass is empty';
        if (strtolower($user) === self::PLACEHOLDER_CREDENTIAL || strtolower($pass) === self::PLACEHOLDER_CREDENTIAL) {
            return 'auth_user / auth_pass still has the template value "' . self::PLACEHOLDER_CREDENTIAL . '"';
        }
        if (strlen($pass) < self::MIN_PASSWORD_LENGTH) return 'auth_pass is shorter than ' . self::MIN_PASSWORD_LENGTH . ' characters';
        return null;
    }

    // ── Slowing down password guessing ──
    // Tor connects from 127.0.0.1, so a per-address limit cannot tell an attacker from the owner:
    // the counter is global. After LOGIN_FREE_FAILURES wrong logins in a row, every further attempt is
    // refused (429) for a growing time (15 s, 30 s, 60 s ... at most 15 min), and a wrong attempt after
    // the pause extends it again. Failures older than LOGIN_DECAY_SECONDS are forgotten.
    // State is ['fails' => int, 'last' => unix time of the last failure, 'lockUntil' => unix time].
    const LOGIN_FREE_FAILURES = 10;
    const LOGIN_LOCK_BASE_SECONDS = 15;
    const LOGIN_LOCK_MAX_SECONDS = 900;
    const LOGIN_DECAY_SECONDS = 3600;

    // Cleans what was read back from the state file (anything may be in there) and forgets old failures.
    public static function loginThrottleState($raw, int $now): array
    {
        $s = ['fails' => 0, 'last' => 0, 'lockUntil' => 0];
        if (is_array($raw)) {
            foreach (['fails', 'last', 'lockUntil'] as $k) {
                if (isset($raw[$k]) && is_int($raw[$k]) && $raw[$k] >= 0) $s[$k] = $raw[$k];
            }
        }
        if ($s['fails'] > 0 && $now - $s['last'] > self::LOGIN_DECAY_SECONDS && $now >= $s['lockUntil']) {
            return ['fails' => 0, 'last' => 0, 'lockUntil' => 0];
        }
        if ($s['lockUntil'] > $now + self::LOGIN_LOCK_MAX_SECONDS) {   // a clock that jumped back must not lock forever
            $s['lockUntil'] = $now + self::LOGIN_LOCK_MAX_SECONDS;
        }
        return $s;
    }

    // Seconds until logins are looked at again; 0 = not locked.
    public static function loginLockRemaining(array $state, int $now): int
    {
        return max(0, $state['lockUntil'] - $now);
    }

    public static function loginAfterFailure(array $state, int $now): array
    {
        $fails = $state['fails'] + 1;
        $lockUntil = $state['lockUntil'];
        if ($fails >= self::LOGIN_FREE_FAILURES) {
            $step = min($fails - self::LOGIN_FREE_FAILURES, 6);   // 2^6 * 15 s is past the maximum
            $lockUntil = $now + min(self::LOGIN_LOCK_MAX_SECONDS, self::LOGIN_LOCK_BASE_SECONDS * (1 << $step));
        }
        return ['fails' => $fails, 'last' => $now, 'lockUntil' => $lockUntil];
    }

    public static function loginAfterSuccess(array $state): array
    {
        return ['fails' => 0, 'last' => 0, 'lockUntil' => 0];
    }

    // The one realm name of the dashboard's login. The login prompt (auth.php) and the reply to a
    // logout (logout.php) must name the SAME realm: a browser only forgets a saved login when it
    // gets a 401 for the realm that login was saved under.
    const AUTH_REALM = 'Camera Dashboard';

    public static function basicChallengeHeader(): string
    {
        return 'WWW-Authenticate: Basic realm="' . self::AUTH_REALM . '"';
    }

    // Decides whether a request to logout.php may log the browser out: null if it may, else the
    // HTTP status to refuse it with — 405 when it is not a POST (a link, an <img> or a prefetch must
    // not be able to log the owner out), 403 when the browser says it came from another website.
    // The custom X-Requested-With header is NOT required here, on purpose: the LOG OUT button is a
    // plain <form> POST that works without JavaScript, and logging out gives an attacker nothing
    // but a nuisance.
    //
    // Why this is not just isSameOriginRequest(): every page sends "Referrer-Policy: no-referrer", and
    // a browser then sends "Origin: null" even on a form POST to the page's own site. So:
    //   - Sec-Fetch-Site, when the browser sends it, decides alone (page script cannot forge it);
    //   - a browser too old to send it and sending "Origin: null" is let through (the nuisance case
    //     above is all a forged request could achieve);
    //   - otherwise the usual Origin-must-match-Host rule applies.
    public static function logoutRefusalStatus(array $server): ?int
    {
        if (($server['REQUEST_METHOD'] ?? '') !== 'POST') {
            return 405;
        }
        $site = $server['HTTP_SEC_FETCH_SITE'] ?? '';
        if ($site !== '') {
            return ($site === 'same-origin' || $site === 'none') ? null : 403;
        }
        if (($server['HTTP_ORIGIN'] ?? '') === 'null') {
            return null;
        }
        return self::isSameOriginRequest($server) ? null : 403;
    }

    // Attaches the relay's base URL to every camera from config.php —
    // exactly what cameras.php does to build the $cameras array used by
    // every other endpoint.
    public static function attachRelayUrl(array $camerasConfig, string $relayUrl): array
    {
        $relayUrl = rtrim($relayUrl, '/');
        return array_map(function ($cam) use ($relayUrl) {
            $cam['url'] = $relayUrl;
            return $cam;
        }, $camerasConfig);
    }

    // Cameras whose id is not a plain id ([A-Za-z0-9_.-], see CAMERA_ID_PATTERN) are dropped: the id goes into
    // page ids, URLs and the relay's folder names, and config.php can be edited by hand. $skipped receives
    // what was dropped, for the log. (Review F-05.)
    public static function onlyValidCameras($camerasConfig, ?array &$skipped = null): array
    {
        $skipped = [];
        $valid = [];
        foreach (is_array($camerasConfig) ? $camerasConfig : [] as $cam) {
            if (is_array($cam) && isset($cam['id']) && is_string($cam['id']) && preg_match(self::CAMERA_ID_PATTERN, $cam['id']) === 1) {
                $valid[] = $cam;
            } else {
                $skipped[] = is_array($cam) && isset($cam['id']) && is_string($cam['id']) ? substr(preg_replace('/[^\x20-\x7e]/', '?', $cam['id']), 0, 40) : '(no id)';
            }
        }
        return $valid;
    }

    // What the relay says its list of recordings is, cut down to what the dashboard needs and no more:
    // PHP is the trust boundary, so a name that is not a clean recording filename never reaches the
    // browser (where it would become a page id, a URL and a button label). Null when it is not a list.
    // Each entry: filename (checked by isSafeFilename), sizeBytes (a whole number, else 0), seen (only a real boolean).
    // The person-check state of one clip as the relay reports it: null (nothing going on), or
    // ['state' => 'queued'|'processing'] / ['state' => 'error', 'reason' => text]. Anything else is dropped.
    public static function sanitizeScanState($scan): ?array
    {
        if (!is_array($scan) || !isset($scan['state']) || !is_string($scan['state'])) {
            return null;
        }
        if ($scan['state'] === 'queued' || $scan['state'] === 'processing') {
            return ['state' => $scan['state']];
        }
        if ($scan['state'] !== 'error') {
            return null;
        }
        // At most 200 characters, cut on a character boundary (PCRE, not mbstring: the Pi's PHP has no mbstring).
        // Text that is not valid UTF-8 would break json_encode for the whole list, so it becomes ''.
        $reason = '';
        if (isset($scan['reason']) && is_string($scan['reason']) && preg_match('/\A.{0,200}/su', $scan['reason'], $m) === 1) {
            $reason = $m[0];
        }
        return ['state' => 'error', 'reason' => $reason];
    }

    public static function sanitizeRecordingList($decoded): ?array
    {
        if (!is_array($decoded) || ($decoded !== [] && array_keys($decoded) !== range(0, count($decoded) - 1))) {
            return null;
        }
        $out = [];
        foreach ($decoded as $f) {
            if (!is_array($f) || !isset($f['filename']) || !is_string($f['filename']) || !self::isSafeFilename($f['filename'])) {
                continue;
            }
            $entry = [
                'filename'  => $f['filename'],
                'sizeBytes' => (isset($f['sizeBytes']) && is_int($f['sizeBytes']) && $f['sizeBytes'] >= 0) ? $f['sizeBytes'] : 0,
            ];
            if (isset($f['seen']) && is_bool($f['seen'])) {
                $entry['seen'] = $f['seen'];
            }
            if (isset($f['person']) && is_bool($f['person'])) {
                $entry['person'] = $f['person'];
            }
            $scan = self::sanitizeScanState($f['scan'] ?? null);
            if ($scan !== null) {
                $entry['scan'] = $scan;
            }
            $out[] = $entry;
        }
        return $out;
    }

    // What the relay says the size of a camera's archive is ({"count": N}): a whole number, 0 or more — or
    // null for anything else, so nothing but a plain number ever goes on to the browser.
    public static function sanitizeArchiveCount($decoded): ?int
    {
        if (!is_array($decoded) || !isset($decoded['count']) || !is_int($decoded['count']) || $decoded['count'] < 0) {
            return null;
        }
        return $decoded['count'];
    }

    // The text of the low-storage warning (shown in the browser's alert box, so plain text — nothing in
    // it is ever read as HTML). $freeMB is a whole number the caller has already checked.
    public static function storageWarningMessage(int $freeMB): string
    {
        return sprintf('The recording storage is almost full (only %d MB is free). Please delete old files.', $freeMB);
    }

    // What the relay says about its recording storage (GET /storage), cut down to what the browser needs:
    // PHP is the trust boundary, so nothing but a plain flag, a whole number and OUR message text goes on.
    //   low => true, freeMB, message   only when the relay says the free space is below the minimum
    //   low => false                   in every other case: fine, unknown, switched off, or an answer that is not
    //                                  what the relay sends (an error body, junk) — a warning needs a clear reason
    public static function sanitizeStorageStatus($decoded): array
    {
        $none = ['low' => false];
        if (!is_array($decoded) || ($decoded['low'] ?? null) !== true) {
            return $none;
        }
        $freeMB = $decoded['freeMB'] ?? null;
        if (!is_int($freeMB) || $freeMB < 0) {
            return $none;
        }
        return ['low' => true, 'freeMB' => $freeMB, 'message' => self::storageWarningMessage($freeMB)];
    }

    // The free-space number the file lists' headers show (#193), from the same relay answer (GET /storage)
    // that the low-storage warning reads: PHP is the trust boundary, so nothing but a plain flag and a
    // whole number goes on. Unlike the warning this answers every time, whatever the minimum is set to:
    //   known => true, freeMB         when the relay could read the disk (freeMB a whole number >= 0)
    //   known => false, freeMB null   in every other case: the relay could not say (diskspace answers
    //                                 known:false), or an answer that is not what the relay sends
    //                                 (an error body, junk) — a header never invents a number.
    // The low flag, the minimum and any text the relay sends along are dropped: not this header's business.
    public static function sanitizeFreeSpace($decoded): array
    {
        if (!is_array($decoded) || ($decoded['known'] ?? null) !== true) {
            return ['known' => false, 'freeMB' => null];
        }
        $freeMB = $decoded['freeMB'] ?? null;
        if (!is_int($freeMB) || $freeMB < 0) {
            return ['known' => false, 'freeMB' => null];
        }
        return ['known' => true, 'freeMB' => $freeMB];
    }

    // The most devices SETUP_MODE warning names; a longer list says "and N more" (the banner must stay readable).
    const SETUP_MODE_MAX_DEVICES = 20;

    // What the relay says about boards that are armed for setup (SETUP_MODE=1: GET /setup-mode:
    // { devices: [ { type, id, reportedAt } ] }), cut down to what the browser needs. PHP is the trust
    // boundary: only valid types and ids go on, and the message text is OURS (device ids reach the page as
    // plain text, and the page sets them with textContent only).
    //   on => true, devices [ {type, id} ], message   when at least one valid device is listed
    //   on => false                                   in every other case, including an answer that is not
    //                                                 what the relay sends (an error body, junk)
    public static function sanitizeSetupModeStatus($decoded): array
    {
        $off = ['on' => false];
        if (!is_array($decoded) || !isset($decoded['devices']) || !is_array($decoded['devices'])) {
            return $off;
        }
        $devices = [];
        $seen = [];
        foreach ($decoded['devices'] as $d) {
            if (!is_array($d) || !isset($d['type'], $d['id']) || !is_string($d['type']) || !is_string($d['id'])) {
                continue;
            }
            if (!in_array($d['type'], ['recorder', 'detector'], true) || preg_match(self::CAMERA_ID_PATTERN, $d['id']) !== 1) {
                continue;
            }
            if (isset($seen[$d['type'] . '/' . $d['id']])) {
                continue;
            }
            $seen[$d['type'] . '/' . $d['id']] = true;
            $devices[] = ['type' => $d['type'], 'id' => $d['id']];
        }
        if (!$devices) {
            return $off;
        }
        $shown = array_slice($devices, 0, self::SETUP_MODE_MAX_DEVICES);
        return [
            'on' => true,
            'devices' => $shown,
            'message' => self::setupModeMessage($shown, count($devices) - count($shown)),
        ];
    }

    // The text of the setup-mode warning. $devices are checked [type, id] pairs; $more counts the ones not listed.
    //
    // What it has to say follows how the firmware behaves: an armed board restarts, opens its OWN setup WiFi and
    // waits there (no timeout, normal work paused) until someone saves its settings or presses "Exit setup mode"
    // on its setup page; anyone in range who knows the master password can reconfigure it meanwhile. The
    // dashboard only sees the board's last report, so it cannot tell "armed, about to restart" from "already
    // waiting in setup" (and a waiting board is offline: the dashboard cannot switch it off) — hence the advice
    // names both ways out. The master password itself is never part of the text.
    public static function setupModeMessage(array $devices, int $more = 0): string
    {
        $names = array_map(static fn(array $d): string => $d['id'] . ($d['type'] === 'detector' ? ' (detector)' : ' (camera)'), $devices);
        $list = implode(', ', $names) . ($more > 0 ? ' and ' . $more . ' more' : '');
        $many = count($devices) + $more > 1;
        $subject = $many ? 'Each of those devices' : 'This device';
        $them = $many ? 'them' : 'it';
        $each = $many ? 'each device' : 'the device';
        return 'SETUP MODE is ON for ' . $list . '. ' . $subject . ' opens its own setup WiFi and stays in setup, not working normally,'
            . ' until someone saves its settings or presses Exit setup mode on its setup page.'
            . ' Anyone in range who knows the master password can reconfigure ' . $them . '.'
            . ' Finish or exit setup on ' . $each . ' itself; a device that is still online can also be switched off'
            . ' with SETUP_MODE on its settings page.';
    }

    // Finds one camera by its 'id' in the $cameras array built above.
    // Returns null if there's no match — the "camera not found" case every
    // proxying endpoint checks before doing anything else.
    // The first of $names that is present in $src (a $_GET) but is not plain text — ?cam[]=x arrives as an
    // array, and handing that to a function that wants a string ends in a TypeError (HTTP 500, log noise).
    // Null when every present one is fine. (Review F-16.)
    public static function firstNonStringParam(array $src, array $names): ?string
    {
        foreach ($names as $name) {
            if (array_key_exists($name, $src) && !is_string($src[$name])) {
                return $name;
            }
        }
        return null;
    }

    // Camera id => the text that names the camera on a page that mixes cameras ("🚪 Front Door"). Plain
    // text; the page shows it with textContent. Ids are unique in $cameras, so none is lost.
    public static function cameraLabels(array $cameras): array
    {
        $labels = [];
        foreach ($cameras as $cam) {
            $id = (string) $cam['id'];
            $labels[$id] = trim((string) ($cam['icon'] ?? '') . ' ' . (string) ($cam['name'] ?? $id));
        }
        return $labels;
    }

    public static function findCameraById(array $cameras, string $id): ?array
    {
        foreach ($cameras as $cam) {
            if ($cam['id'] === $id) {
                return $cam;
            }
        }
        return null;
    }

    // The camera a page was asked to show: the one whose id is $requested, or — when no id was given ('') — the
    // first one. Null when there is no such camera (an unknown id, or no cameras at all).
    public static function selectCamera(array $cameras, string $requested): ?array
    {
        if ($requested === '') {
            return $cameras[0] ?? null;
        }
        return self::findCameraById($cameras, $requested);
    }

    // The icon of a camera that has none (a camera the owner never gave one).
    public const DEFAULT_CAMERA_ICON = '📷';

    // What the simple pages' scripts need to know of every camera, nothing more: [{id, name, icon}]
    // (a camera without a name is shown by its id, one without an icon by DEFAULT_CAMERA_ICON).
    public static function cameraSummaries(array $cameras): array
    {
        return array_map(static function (array $cam): array {
            $id = (string) $cam['id'];
            $name = trim((string) ($cam['name'] ?? ''));
            $icon = trim((string) ($cam['icon'] ?? ''));
            return ['id' => $id, 'name' => $name === '' ? $id : $name, 'icon' => $icon === '' ? self::DEFAULT_CAMERA_ICON : $icon];
        }, array_values($cameras));
    }

    // The page a visit to the site's address (https://host/) opens: SIMPLE LIST, unless the visitor asked for the
    // dashboard by naming index.php in the address (a bookmark, a typed address), so every address that showed the
    // dashboard before still shows it. $path is the path of the request (REQUEST_URI without its query).
    // (F-43a: the list layout is gone, so there is no ?layout= to pick a layout with any more.)
    public static function defaultPageRedirect($path): ?string
    {
        if (!is_string($path)) return null;
        if (preg_match('~(^|/)index\.php$~i', $path) === 1) return null;
        return 'simple-list.php';
    }

    // Grid column count for the dashboard: 1 camera -> 1 column, up to 4 ->
    // 2 columns, more than that -> 3 columns. Pure presentation logic, but
    // easy to get subtly wrong at the boundaries, so worth pinning down.
    public static function computeGridColumns(int $count): int
    {
        if ($count === 1) return 1;
        return $count <= 4 ? 2 : 3;
    }

    // Interprets a raw ?seconds= value the way settings.php/record.php do:
    // must be written in plain digits (ctype_digit) and be at least 1.
    // Returns null for anything else (missing, non-numeric, zero, negative,
    // or containing anything but digits — e.g. a leading '+' or '-').
    public static function validatePositiveIntParam($raw): ?int
    {
        if ($raw === null || $raw === '') return null;
        if (!ctype_digit((string) $raw)) return null;
        $n = (int) $raw;
        return $n >= 1 ? $n : null;
    }

    // Builds the "alarmRecordSeconds=.." query string settings.php sends
    // through to the relay's POST /settings. Returns '' if nothing was
    // provided, so the caller can answer 400 instead of making a pointless
    // request. (Takes a nullable value rather than a bare int so "not
    // provided" stays distinguishable from a real value.)
    public static function buildSettingsQuery(?int $alarmRecordSeconds): string
    {
        if ($alarmRecordSeconds === null) {
            return '';
        }
        return 'alarmRecordSeconds=' . urlencode((string) $alarmRecordSeconds);
    }

    // Pulls the numeric HTTP status code out of the header array
    // $http_response_header gives you after a stream_context_create()
    // request, so the proxying endpoints can forward the relay's actual
    // status (e.g. 400, 409) instead of always answering 200. Returns null
    // if none of the headers look like a status line.
    public static function extractStatusCode(array $headers): ?int
    {
        foreach ($headers as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $header, $m)) {
                return (int) $m[1];
            }
        }
        return null;
    }

    // Filters a raw header array down to just the ones recordings.php
    // forwards on to the browser while streaming a recording — the ones
    // that make Range-based seeking in the <video> player work.
    // Only these three headers, and only with values of the exact shape they must have (the relay's text
    // is copied into our response, so a header that does not look right is dropped, review F-14).
    public static function extractPassThroughHeaders(array $headers): array
    {
        return array_values(array_filter($headers, function ($header) {
            return is_string($header) && preg_match('#^(Content-Range:[ \t]*bytes (\d{1,15}-\d{1,15}|\*)/(\d{1,15}|\*)|Content-Length:[ \t]*\d{1,15}|Accept-Ranges:[ \t]*(bytes|none))[ \t]*\r?\n?$#iD', $header) === 1;
        }));
    }

    // ── The mux stream (mux.php): the pictures of every camera on ONE connection ──
    // A browser allows only about 6 connections per address over HTTP/1.1, so a connection per camera would leave no
    // room for the dashboard's other requests: everything live rides on this one. The format is documented in
    // nodejs/camera-relay/lib/muxcodec.js.

    public const MUX_CONTENT_TYPE = 'application/x-espcam-mux';

    // The cameras a mux request asks for ("cam1,cam2"): each once, in the order given; [] when it asks for none (a
    // page whose cameras are all hidden still wants the readings and the recording state). Null when the list is not
    // a string, has an empty entry, or names a camera config.php does not have.
    public static function muxCameraIds(array $cameras, $requested): ?array
    {
        if (!is_string($requested)) {
            return null;
        }
        if ($requested === '') {
            return [];
        }
        $ids = array_values(array_unique(explode(',', $requested)));
        foreach ($ids as $id) {
            if (self::findCameraById($cameras, $id) === null) {
                return null;
            }
        }
        return $ids;
    }

    // The cameras whose DETECTOR's picture a mux request asks for ("cam1,cam2": the cameras' ids, as the page knows
    // them): each once, in the order given; [] when it asks for none. Null when the list is not a string, has an empty
    // entry, or names a camera that does not exist or has no detector paired.
    public static function muxDetectorCameraIds(array $cameras, $requested): ?array
    {
        if (!is_string($requested)) {
            return null;
        }
        if ($requested === '') {
            return [];
        }
        $ids = array_values(array_unique(explode(',', $requested)));
        foreach ($ids as $id) {
            $camera = self::findCameraById($cameras, $id);
            if ($camera === null || self::detectorIdOf($camera) === null) {
                return null;
            }
        }
        return $ids;
    }

    // camera id => the id of the detector paired with it, for these cameras (all of which have one).
    public static function detectorIdsByCamera(array $cameras, array $camIds): array
    {
        $out = [];
        foreach ($camIds as $id) {
            $out[$id] = self::detectorIdOf(self::findCameraById($cameras, $id) ?? []);
        }
        return $out;
    }

    // Whether a mux request asks for anything at all: pictures of cameras or detectors, the readings, or the
    // recording state. The relay refuses a request for nothing; refusing it here too means no connection is opened.
    public static function muxWantsAnything(array $ids, array $detectorCams, bool $status, bool $recording, bool $alarms = false): bool
    {
        return $ids !== [] || $detectorCams !== [] || $status || $recording || $alarms;
    }

    // Where the relay serves the mux stream: the pictures of these cameras (none is fine), of these detectors (their
    // own ids), and when $status also the readings of the detectors, when $recording the recording state of the
    // cameras. Only what is asked for is in the address.
    public static function muxUrl(string $relayUrl, array $ids, array $detectorIds = [], bool $status = false, bool $recording = false, bool $alarms = false): string
    {
        $params = [];
        if ($ids) {
            $params[] = 'cams=' . rawurlencode(implode(',', $ids));
        }
        if ($detectorIds) {
            $params[] = 'dets=' . rawurlencode(implode(',', $detectorIds));
        }
        if ($status) {
            $params[] = 'status=1';
        }
        if ($recording) {
            $params[] = 'rec=1';
        }
        if ($alarms) {
            $params[] = 'alarms=1';
        }
        return rtrim($relayUrl, '/') . '/mux' . ($params ? '?' . implode('&', $params) : '');
    }

    // Whether the relay's answer says it is the mux stream. Anything else (JSON saying why not, or text/html from
    // a spoofed relay, which would run as a page in the dashboard's own origin) is not passed on (review F-14).
    public static function isMuxContentType(array $wrapperData): bool
    {
        return strtolower(trim(self::extractContentType($wrapperData, ''))) === self::MUX_CONTENT_TYPE;
    }

    // Why mux.php could not get the mux stream, as one line for the web server's error log (the browser only ever
    // gets "Could not connect to the relay": the relay's address and words stay out of it). $relayStatus is null when
    // the relay could not be reached at all ($transportError then carries PHP's reason, which names the address:
    // that is fine in a log). Anything else is an answer that is not the mux stream: a redirect (never followed),
    // or - the likeliest after an update - a relay that predates GET /mux and answers its 404.
    public static function muxRelayProblem(?int $relayStatus, string $transportError = ''): string
    {
        if ($relayStatus === null) {
            return 'could not reach the relay for GET /mux' . ($transportError !== '' ? ' (' . $transportError . ')' : '')
                . ': is it running, and is relay_url in config.php right?';
        }
        if (self::isRedirectStatus($relayStatus)) {
            return 'the relay answered GET /mux with a redirect (HTTP ' . $relayStatus . '), which is never followed (the control key must not be sent anywhere else): check relay_url in config.php';
        }
        return 'the relay answered GET /mux with HTTP ' . $relayStatus . ' and not the mux stream: is the relay (nodejs/camera-relay on the Pi)'
            . ' older than this dashboard? Update and restart it - the relay first, then the dashboard.';
    }

    // The browser's Range header, if it is exactly ONE plain byte range (bytes=0-99, bytes=500-, bytes=-500),
    // else null: it is passed on to the relay, and anything odd is simply not passed on (the whole file is served).
    public static function validRangeHeader($value): ?string
    {
        if (!is_string($value) || !preg_match('/^bytes=(\d{1,15})?-(\d{1,15})?$/D', $value, $m)) {
            return null;
        }
        $from = $m[1] ?? '';
        $to = $m[2] ?? '';
        if ($from === '' && $to === '') {
            return null;
        }
        if ($from !== '' && $to !== '' && (int) $from > (int) $to) {
            return null;
        }
        return $value;
    }

    // A status the relay answered that the dashboard will repeat to the browser: a real final one (200-599).
    // 1xx, 3xx and nonsense are not passed on (the caller answers 502 instead).
    public static function passableStatus(?int $status): ?int
    {
        return ($status !== null && $status >= 200 && $status <= 299) || ($status !== null && $status >= 400 && $status <= 599) ? $status : null;
    }


    // True for exactly the filenames the relay generates for recordings —
    // used to reject path traversal / arbitrary filenames before ever
    // building a URL or filesystem path out of user input.
    public static function isSafeFilename(string $name): bool
    {
        return preg_match(self::SAFE_FILENAME_PATTERN, $name) === 1;
    }

    // The Content-Disposition header value recordings.php sends when
    // streaming a recording down as either a download or an inline
    // <video>-player source.
    public static function buildContentDispositionHeader(string $disposition, string $filename): string
    {
        return $disposition . '; filename="' . $filename . '"';
    }

    // Picks the Content-Type to forward for a proxied stream:
    // whatever the relay actually sent, or a sane fallback if it didn't say
    // (or said something empty).
    public static function extractContentType(array $wrapperData, string $fallback): string
    {
        foreach ($wrapperData as $header) {
            if (stripos($header, 'Content-Type:') === 0) {
                $value = trim(substr($header, strlen('Content-Type:')));
                if ($value !== '') return $value;
            }
        }
        return $fallback;
    }

    // ── FILES (N) button — the recording count shown when the page first loads ──
    //
    // The count is worked out HERE, on the server, while the page is built, and
    // written straight into the HTML — so it's there the moment the page
    // appears, instead of waiting for a background request from the browser
    // (which, over Tor, may be slow or, if it fails, never fill it in).

    // The text of a camera's FILES button. No number when the count isn't
    // known (relay unreachable) — better than a wrong one. The dashboard's
    // JavaScript (setFilesCount in index.php) produces the identical text when
    // it updates the number later.
    public static function formatFilesButtonLabel(?int $count): string
    {
        return $count === null ? '📼 FILES' : '📼 FILES (' . $count . ')';
    }

    // Reads the relay's GET /status JSON into [cameraId => recordingCount],
    // keeping only cameras that carry a whole-number count. Anything else — an
    // error body, garbage, or a relay too old to report counts (no
    // recordingCount field) — simply contributes nothing, so the caller can
    // fall back to another way of finding out.
    public static function parseStatusCounts(string $json): array
    {
        $data = json_decode($json, true);
        if (!is_array($data) || isset($data['error'])) {
            return [];
        }
        $counts = [];
        foreach ($data as $id => $entry) {
            if (is_array($entry) && isset($entry['recordingCount'])
                && is_int($entry['recordingCount']) && $entry['recordingCount'] >= 0) {
                $counts[(string) $id] = $entry['recordingCount'];
            }
        }
        return $counts;
    }

    // Reads the relay's GET /recordings/<id> JSON — a plain list of files —
    // into how many there are. Null if it isn't a list (an error body, garbage).
    // That endpoint exists on every relay version, which is why it's the fallback.
    public static function parseRecordingCount(string $json): ?int
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }
        // A JSON list decodes to keys 0..n-1; an error object like {"error":"..."} does not.
        if ($data !== [] && array_keys($data) !== range(0, count($data) - 1)) {
            return null;
        }
        return count($data);
    }

    // Works out [cameraId => recordingCount] for the dashboard, asking the relay
    // through $fetch — a function(string $url): ?string returning the response
    // body, or null if the relay couldn't be reached. (Injected so this can be
    // tested without a network; index.php passes one with a short timeout.)
    //
    //   1. ONE request: the relay's /status, which carries every camera's count.
    //      If the relay can't be reached at all, stop right there — the page
    //      must not sit through one timeout per camera.
    //   2. For any camera still without a count (a relay that predates counts in
    //      /status, or one that hasn't seen the camera and has no footage),
    //      ask its file list instead and count that. If the relay stops
    //      answering midway, stop asking.
    // Cameras whose count couldn't be found are left out of the result.
    public static function collectRecordingCounts(array $cameras, callable $fetch): array
    {
        if (empty($cameras)) {
            return [];
        }
        $statusBody = $fetch(rtrim($cameras[0]['url'], '/') . '/status');
        if ($statusBody === null) {
            return [];
        }
        $counts = self::parseStatusCounts($statusBody);
        foreach ($cameras as $cam) {
            if (isset($counts[$cam['id']])) {
                continue;
            }
            $listBody = $fetch(rtrim($cam['url'], '/') . '/recordings/' . rawurlencode($cam['id']));
            if ($listBody === null) {
                break;
            }
            $n = self::parseRecordingCount($listBody);
            if ($n !== null) {
                $counts[$cam['id']] = $n;
            }
        }
        return $counts;
    }

    // ── Recording ON/OFF switch (recording-switch.php) ──────────────────────
    //
    // Switching recording off is a security-relevant action — it is exactly
    // what someone who wants to go unrecorded would try — so beyond the
    // dashboard login it is protected twice more:
    //   * the relay wants its own CONTROL key (relay_control_key here,
    //     controlKey in the relay's config.js), which this server adds; the
    //     browser never sees it, and it is not the key flashed into cameras;
    //   * the request must carry a custom header, which a page on another
    //     website cannot make a browser send (it would need permission via
    //     CORS first) — so a malicious page can't trigger "OFF" using the
    //     login the browser has cached for the dashboard.

    // The value the dashboard's JavaScript sends in X-Requested-With.
    const AJAX_HEADER_VALUE = 'camdash';

    public static function isDashboardAjaxRequest(array $server): bool
    {
        return ($server['HTTP_X_REQUESTED_WITH'] ?? '') === self::AJAX_HEADER_VALUE;
    }

    // Second layer, for browsers that send them: a state-changing request must come from the
    // dashboard's own origin. Sec-Fetch-Site (if present) must be same-origin (or none), and Origin
    // (if present) must name the host the request was sent to. Both are set by the browser itself,
    // not by page script, so another website cannot fake them. Requests that carry neither (curl,
    // old browsers) are decided by the custom header alone.
    public static function isSameOriginRequest(array $server): bool
    {
        $site = $server['HTTP_SEC_FETCH_SITE'] ?? '';
        if ($site !== '' && $site !== 'same-origin' && $site !== 'none') {
            return false;
        }
        $origin = $server['HTTP_ORIGIN'] ?? '';
        if ($origin === '') {
            return true;
        }
        $parts = parse_url($origin);
        if (!is_array($parts) || !isset($parts['host'], $parts['scheme'])) {   // includes the literal "null"
            return false;
        }
        $authority = strtolower($parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''));
        return $authority === strtolower($server['HTTP_HOST'] ?? '');
    }

    // What every state-changing endpoint (anything that is not a plain read) must pass.
    public static function isDashboardMutationAllowed(array $server): bool
    {
        return self::isDashboardAjaxRequest($server) && self::isSameOriginRequest($server);
    }

    // The longest recording the dashboard will ask the relay for (the SETTINGS page uses the same maximum).
    const MAX_RECORD_SECONDS = 3600;

    // A ?seconds= value for a manual recording: a whole number from 1 to MAX_RECORD_SECONDS, else null.
    public static function validateRecordSeconds($raw): ?int
    {
        if (!is_string($raw) && !is_int($raw)) return null;
        $n = self::validatePositiveIntParam($raw);
        return ($n !== null && $n <= self::MAX_RECORD_SECONDS) ? $n : null;
    }

    // Headers for a state-changing relay call: who is acting and, when one is configured, the
    // control key. Null if the key holds a line break (it would inject extra headers).
    public static function buildActorHeaders(string $controlKey, string $actor, bool $withLength = true): ?string
    {
        if (preg_match('/[\r\n]/', $controlKey)) {
            return null;
        }
        return ($withLength ? "Content-Length: 0\r\n" : '')
            . ($controlKey !== '' ? "X-Control-Key: " . $controlKey . "\r\n" : '')
            . "X-Actor: " . $actor . "\r\n";
    }

    // The OFF time of a switch request: a whole number, at most MAX_SWITCH_OFF_MINUTES (a week), else null.
    // 0 and any negative number mean "until switched back ON" and are passed on as they are; it is the
    // other direction that needs the limit — a huge number would switch recording off for years.
    public static function validateSwitchMinutes($raw): ?int
    {
        if (!is_string($raw) || !preg_match('/^\s*-?\d{1,9}\s*$/D', $raw)) {
            return null;
        }
        $n = (int) trim($raw);
        return $n <= self::MAX_SWITCH_OFF_MINUTES ? $n : null;
    }

    // Checks a switch request and turns it into the URL to call on the relay.
    //   action   on | off
    //   scope    camera (needs cam=ID, one of the configured cameras) | all
    //   minutes  off only, optional: a whole number, at most 10080 (0 or negative = "until switched ON");
    //            left out, the relay uses 60
    // Returns ['ok' => true, 'url' => ...] or ['ok' => false, 'status' => 4xx, 'error' => ...].
    public static function buildSwitchRequest(array $query, array $cameras): array
    {
        $action = $query['action'] ?? '';
        if ($action !== 'on' && $action !== 'off') {
            return ['ok' => false, 'status' => 400, 'error' => 'action must be "on" or "off"'];
        }
        $scope = $query['scope'] ?? '';
        if ($scope !== 'camera' && $scope !== 'all') {
            return ['ok' => false, 'status' => 400, 'error' => 'scope must be "camera" or "all"'];
        }

        $suffix = '';
        if ($action === 'off' && isset($query['minutes']) && $query['minutes'] !== '') {
            $minutes = self::validateSwitchMinutes($query['minutes']);
            if ($minutes === null) {
                return ['ok' => false, 'status' => 400, 'error' => 'minutes must be a whole number, at most ' . self::MAX_SWITCH_OFF_MINUTES . ' (0 or negative = until switched back ON)'];
            }
            $suffix = '?minutes=' . $minutes;   // the checked number, written out fresh — not the text that came in
        }

        if ($scope === 'camera') {
            $camera = self::findCameraById($cameras, is_string($query['cam'] ?? null) ? $query['cam'] : '');
            if (!$camera) {
                return ['ok' => false, 'status' => 404, 'error' => 'Camera not found'];
            }
            $url = rtrim($camera['url'], '/') . '/recording/camera/' . rawurlencode($camera['id']) . '/' . $action;
        } else {
            if (empty($cameras)) {
                return ['ok' => false, 'status' => 404, 'error' => 'No cameras configured'];
            }
            $url = rtrim($cameras[0]['url'], '/') . '/recording/all/' . $action;
        }
        return ['ok' => true, 'url' => $url . $suffix];
    }

    // ── Recording OFF scheduler (recording-schedule.php) ─────────────────────
    //
    // A schedule entry is the operator's promise about when a camera must not
    // record; a bad entry would do the opposite of what was asked, so every
    // value is checked here (unit tested in tests/php/test_logic.php) before
    // anything reaches the relay. One entry is { h, m, minutes }: the hour and
    // minute of the day (relay's local clock) the window starts and how long
    // it lasts, in minutes. There is deliberately no 0 / "forever": a window
    // without an end is exactly what the scheduler exists to prevent. The cap
    // is the same as the manual switch's (MAX_SWITCH_OFF_MINUTES, a week).

    // One entry, from JSON as the dashboard's script sends it (real numbers) or
    // a hand-written file/string (numeric strings): the clean entry or null.
    public static function parseScheduleEntry($raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $out = [];
        foreach (['h' => 23, 'm' => 59] as $key => $max) {
            $v = $raw[$key] ?? null;
            if (is_int($v)) {
                $n = $v;
            } elseif (is_string($v) && preg_match('/^\s*\d{1,2}\s*$/D', $v)) {
                $n = (int) trim($v);
            } else {
                return null;
            }
            if ($n < 0 || $n > $max) {
                return null;
            }
            $out[$key] = $n;
        }
        $v = $raw['minutes'] ?? null;
        if (is_int($v)) {
            $n = $v;
        } elseif (is_string($v) && preg_match('/^\s*\d{1,9}\s*$/D', $v)) {
            $n = (int) trim($v);
        } else {
            return null;
        }
        if ($n < 1 || $n > self::MAX_SWITCH_OFF_MINUTES) {
            return null;
        }
        $out['minutes'] = $n;
        return $out;
    }

    // One camera's whole schedule: a plain list (at most 64 entries — more than
    // a day of quarter-hour slots could want), every one valid, or null.
    public static function parseScheduleEntries($raw): ?array
    {
        if (!is_array($raw) || count($raw) > 64) {
            return null;
        }
        $out = [];
        foreach ($raw as $entry) {
            $one = self::parseScheduleEntry($entry);
            if ($one === null) {
                return null;
            }
            $out[] = $one;
        }
        return $out;
    }

    // Checks a schedule POST for one camera and turns it into the relay URL and
    // body. Returns ['ok' => true, 'url' => ..., 'body' => ..., 'camera' => id]
    // or ['ok' => false, 'status' => 4xx, 'error' => ...].
    public static function buildScheduleRequest(array $input, array $cameras): array
    {
        $camId = $input['cam'] ?? null;
        if (!is_string($camId) || $camId === '') {
            return ['ok' => false, 'status' => 400, 'error' => 'cam must name a camera'];
        }
        $camera = self::findCameraById($cameras, $camId);
        if (!$camera) {
            return ['ok' => false, 'status' => 404, 'error' => 'Camera not found'];
        }
        if (!isset($input['entries']) || !is_array($input['entries'])) {
            return ['ok' => false, 'status' => 400, 'error' => 'entries must be a list of { h, m, minutes }'];
        }
        $entries = self::parseScheduleEntries($input['entries']);
        if ($entries === null) {
            return ['ok' => false, 'status' => 400, 'error' => 'an entry needs h 0..23, m 0..59 and minutes 1..' . self::MAX_SWITCH_OFF_MINUTES . ' (whole numbers; a window without an end would leave the camera OFF forever)'];
        }
        return [
            'ok' => true,
            'url' => rtrim($camera['url'], '/') . '/recording/schedule/camera/' . rawurlencode($camera['id']),
            'body' => ['entries' => $entries],
            'camera' => (string) $camera['id'],
            'entries' => $entries,
        ];
    }

    // Who is acting, for the relay's log: "<dashboard user>@<their address>",
    // reduced to harmless characters (it goes into an HTTP header and a log line).
    public static function buildActor(string $user, string $remoteAddr): string
    {
        $actor = preg_replace('/[^A-Za-z0-9_.:@-]/', '_', $user . '@' . $remoteAddr);
        return substr($actor, 0, 80);
    }

    // The request headers for the relay call. Null if the key could not be
    // sent safely (a line break in it would let it inject extra headers).
    public static function buildSwitchHeaders(string $controlKey, string $actor): ?string
    {
        if ($controlKey === '' || preg_match('/[\r\n]/', $controlKey)) {
            return null;
        }
        return "Content-Length: 0\r\nX-Control-Key: " . $controlKey . "\r\nX-Actor: " . $actor . "\r\n";
    }

    // ── Settings page ──
    // The dashboard's own settings (config.php) and the plumbing for saving them
    // together with the relay's (see system-settings.php). The relay's settings are
    // described and validated by the relay itself (lib/sysconfig.js); here is only what
    // is the dashboard's: the login, and the address of the relay.

    // Settings that make cameras unable to connect until each board is updated.
    const CAMERA_BREAKING_KEYS = ['camKey', 'pushPort'];

    // The dashboard's own settings, described the way the relay describes its own,
    // so the page can draw both the same way.
    public static function dashboardFields(): array
    {
        return [
            ['key' => 'auth_user', 'type' => 'string', 'group' => 'Dashboard', 'restart' => false, 'scope' => 'dashboard',
             'label' => 'Dashboard username', 'help' => 'The HTTP login of this dashboard. After saving, the browser asks you to log in again.'],
            ['key' => 'auth_pass', 'type' => 'secret', 'group' => 'Dashboard', 'restart' => false, 'scope' => 'dashboard', 'min' => self::MIN_PASSWORD_LENGTH, 'max' => 200,
             'label' => 'Dashboard password', 'help' => 'At least ' . self::MIN_PASSWORD_LENGTH . ' characters. Leave empty to keep the current one.'],
            ['key' => 'relay_url', 'type' => 'string', 'group' => 'Dashboard', 'restart' => false, 'scope' => 'dashboard',
             'label' => 'Relay address', 'help' => 'Where this dashboard reaches the relay, e.g. http://127.0.0.1:8080. A new address is tested before it is saved.'],
            ['key' => 'dev_mode', 'type' => 'bool', 'group' => 'Dashboard', 'restart' => false, 'scope' => 'dashboard', 'default' => true,
             'label' => 'Developer mode', 'help' => 'ON (the default): the DASHBOARD and OTA & LOGS entries stay in the navigation bar and every page carries the developer-mode notice. OFF hides them, for an everyday operator — turn it back on here.'],
            self::intField('record_seconds', 'Recording',
             'Manual recording length (seconds)', 'How long the RECORD and RECORD ALL buttons on the dashboard record for. Pressing them again mid-recording extends it by this many seconds from that moment.'),
            self::intField('switch_off_minutes', 'Recording',
             'Recording OFF time (minutes)', 'How long the dashboard\'s recording OFF buttons keep recording switched off before it switches itself back ON. 0 or -1 = off until you press ON.'),
            self::intField('slideshow_seconds', 'Dashboard',
             'Slideshow time per camera (seconds)', 'How long the SLIDESHOW on the simple view page shows one camera before it moves on to the next. A camera that starts recording, or whose person detector sees motion, is shown at once.'),
            ['key' => 'timezone', 'type' => 'string', 'group' => 'Dashboard', 'restart' => false, 'scope' => 'dashboard', 'default' => '',
             'label' => 'Timezone', 'help' => 'The zone the footage lists show the recording times in (a zone name like Europe/Budapest, see the IANA list). Empty, the default, shows the names exactly as the relay wrote them (UTC). Display only: the files themselves keep their names, and a change takes effect at once.'],
        ];
    }

    const DEFAULT_RECORD_SECONDS = 60;
    const DEFAULT_SWITCH_OFF_MINUTES = 60;
    // The same limits the SETTINGS page enforces (dashboardFields above): -1 = until switched back ON, at most a week.
    const MIN_SWITCH_OFF_MINUTES = -1;
    const MAX_SWITCH_OFF_MINUTES = 10080;
    const DEFAULT_SLIDESHOW_SECONDS = 10;

    // The dashboard's whole-number settings: key => [lowest, highest, default]. ONE place for the limits, so
    // the settings page, the check of a save, the file loader and the readers below cannot disagree.
    const INT_SETTINGS = [
        'record_seconds'     => [1, 3600, self::DEFAULT_RECORD_SECONDS],
        'switch_off_minutes' => [self::MIN_SWITCH_OFF_MINUTES, self::MAX_SWITCH_OFF_MINUTES, self::DEFAULT_SWITCH_OFF_MINUTES],
        'slideshow_seconds'  => [2, 300, self::DEFAULT_SLIDESHOW_SECONDS],
    ];

    // The description of one whole-number setting for the settings page, from INT_SETTINGS.
    private static function intField(string $key, string $group, string $label, string $help): array
    {
        [$min, $max, $default] = self::INT_SETTINGS[$key];
        return ['key' => $key, 'type' => 'int', 'group' => $group, 'restart' => false, 'scope' => 'dashboard',
                'min' => $min, 'max' => $max, 'default' => $default, 'label' => $label, 'help' => $help];
    }

    // Developer mode (F-43b): ON by default. A stored bool is honoured, so are the strings 'true' /
    // 'false' (a hand-edited config.php), and anything damaged falls back to ON — a broken value must
    // never hide the menu items, only an explicit OFF does.
    const DEFAULT_DEV_MODE = true;

    public static function devMode(array $config): bool
    {
        $v = $config['dev_mode'] ?? null;
        if ($v === 'true') return true;
        if ($v === 'false') return false;
        return $v === null ? self::DEFAULT_DEV_MODE : (bool) $v;
    }

    // A whole-number setting as it is in effect: the configured value if it is a whole number inside its
    // limits, else its default (a hand-edited config.php must never break a page).
    public static function intSetting(array $config, string $key): int
    {
        [$min, $max, $default] = self::INT_SETTINGS[$key];
        $v = $config[$key] ?? null;
        if (!is_int($v) && !(is_string($v) && preg_match('/^\s*-?\d+\s*$/D', $v))) {
            return $default;
        }
        return (int) $v >= $min && (int) $v <= $max ? (int) $v : $default;
    }

    // The dashboard's manual recording length in seconds (what the RECORD buttons use).
    public static function recordSeconds(array $config): int
    {
        return self::intSetting($config, 'record_seconds');
    }

    // Minutes the dashboard's OFF buttons switch recording off for (0 or negative = until switched ON).
    public static function switchOffMinutes(array $config): int
    {
        return self::intSetting($config, 'switch_off_minutes');
    }

    // Seconds the simple view's slideshow shows one camera.
    public static function slideshowSeconds(array $config): int
    {
        return self::intSetting($config, 'slideshow_seconds');
    }

    // Is this a zone name the conversion can use? Only real IANA identifiers (with UTC) count — the same
    // list the browser's own converter accepts, so a zone the settings save agrees to is one the lists
    // can actually show.
    public static function isValidTimezone(string $zone): bool
    {
        return in_array($zone, DateTimeZone::listIdentifiers(), true);
    }

    // The timezone setting as it is in effect: the configured IANA zone, or '' when it is unset — and
    // also '' when a hand-edited config.php carries something no zone matches (a bad value must never
    // break a page; the lists then show the names as the relay wrote them, exactly as when unset).
    public static function timezoneSetting(array $config): string
    {
        $v = $config['timezone'] ?? '';
        return is_string($v) && $v !== '' && self::isValidTimezone($v) ? $v : '';
    }

    public static function isDashboardKey(string $key): bool
    {
        foreach (self::dashboardFields() as $f) {
            if ($f['key'] === $key) {
                return true;
            }
        }
        return false;
    }

    // Splits the submitted { key: value } into the dashboard's own settings and the
    // relay's. Only plain values are accepted (no arrays or objects).
    //   -> ['ok' => true, 'dashboard' => [...], 'relay' => [...]] | ['ok' => false, 'error' => ...]
    // The relay settings the dashboard may CHANGE (review F-09). An ALLOW-list, so a setting the
    // relay gains later stays out of reach until it is added here on purpose — tests/php checks it
    // against the relay's own table (lib/sysfields.js) after every change. Numbers, ports, keys,
    // switches, chat ids, URLs and host names only (apacheErrorLog below is the one path
    // exception); the relay is the authority on each value's shape.
    // Every row of the relay's table that is neither a path nor locked ends up here (F-29 T6a put
    // the old config.js- and environment-only values into the settings store; T6b opened them).
    const RELAY_SETTING_KEYS = [
        // Recording
        'alarmRecordSeconds', 'minFreeStorageMB', 'preRollSeconds', 'preRollMaxBytes',
        // #194's leftover-recording sweep window: an ordinary row in the relay's sysfields table
        // (advanced tier, live apply), so the dashboard's settings page offers it like the rest.
        'tmpRetentionHours',
        // Person check
        'personScanEnabled', 'personScanConfidence', 'personScanAuto', 'personScanAction', 'personScanStride', 'personScanTimeoutSeconds',
        // Alarm sounds
        'alarmSoundRecordStart', 'alarmSoundRecordStartRelay', 'alarmSoundRecordStartBrowser',
        'alarmSoundPersonDetected', 'alarmSoundPersonDetectedRelay', 'alarmSoundPersonDetectedBrowser',
        'alarmSoundTimeoutSeconds',
        // Network
        'port', 'pushPort', 'discoveryPort', 'relayBind', 'pushAuthTimeoutMs', 'pushIdleTimeoutMs',
        // Keys
        'camKey', 'controlKey',
        // Log
        'logMaxBytes', 'logKeepFiles',
        // F-30: a path row in the relay's table, but a file the relay READS and shows on the OTA & LOGS
        // page, not one it writes — so it is offered like any other setting. The relay is the authority
        // on the value: set from the page it must be a .log inside the relay's own folder (R-04); a file
        // elsewhere (the default is the system's Apache log) can only be named in config.js or the
        // environment, on the machine itself. The one exception to RELAY_PATH_SETTING_KEYS below.
        'apacheErrorLog',
        // Detectors
        'detectorViewMinutes', 'detectorNoPictureWarnMs',
        // Notifications
        'telegramEnabled', 'telegramBotToken', 'telegramChatId', 'footageBaseUrl',
        'notifyCooldownSeconds', 'storageReminderHours',
        // Security
        'maxAlarmRecordings', 'readKeyRequired', 'allowKeylessAlarm', 'keylessAlarmGapMs', 'relayHsts',
        'authMaxFailures', 'authLockSeconds', 'authLockMaxSeconds', 'restartCooldownMs',
        // Diagnostics
        'loopWatch',
    ];

    // Free-text FILE and FOLDER paths on the Pi. Whoever can save settings here must not be able to point
    // the relay (which runs with its own rights) at an arbitrary place — a log written into another
    // program's folder, firmware served from /etc, the on/off state file overwritten, a model file that
    // is not one. These are changed on the Pi itself: config.js or the relay's environment (MANUAL.md).
    // The one exception is apacheErrorLog (F-30): a confined read-path, offered on the settings page.
    const RELAY_PATH_SETTING_KEYS = ['logFile', 'deviceSettingsDir', 'firmwareDir', 'soundsDir', 'switchFile', 'scheduleFile', 'personScanModel'];

    // The relay's LOCKED settings (F-29 T6a): they decide which program the relay RUNS (the person
    // detector's python and script, the sound player), so they are SHOWN read-only on the page and
    // refused here — only config.js on the machine itself can change them. The relay refuses them too;
    // this is the dashboard's own refusal, so a hostile relay cannot talk the page into editing them.
    const RELAY_LOCKED_SETTING_KEYS = ['personScanPython', 'personScanScript', 'alarmSoundPlayer'];

    // The fields from the relay's GET /system-settings that the page may see: the ones it may change,
    // plus the locked ones (shown read-only, never changed). The others — the file and folder paths
    // (all but apacheErrorLog, F-30), and anything unknown — are dropped, so the page never offers them.
    // The `locked` flag is set from THIS list, not from what the relay sent: a relay that marks an
    // editable row locked (or forgets the flag on a locked one) cannot change what the page offers.
    public static function visibleRelayFields($fields): array
    {
        $out = [];
        foreach (is_array($fields) ? $fields : [] as $f) {
            if (!is_array($f) || !isset($f['key']) || !is_string($f['key'])) {
                continue;
            }
            if (in_array($f['key'], self::RELAY_LOCKED_SETTING_KEYS, true)) {
                $f['locked'] = true;
                $out[] = $f;
            } elseif (in_array($f['key'], self::RELAY_SETTING_KEYS, true)) {
                unset($f['locked']);
                $out[] = $f;
            }
        }
        return $out;
    }

    public static function splitSettingsValues($values): array
    {
        if (!is_array($values) || array_is_list($values)) {
            return ['ok' => false, 'error' => 'values must be an object of { setting: value }'];
        }
        $dash = [];
        $relay = [];
        foreach ($values as $key => $value) {
            if (!is_string($key) || !(is_string($value) || is_int($value) || is_float($value))) {
                return ['ok' => false, 'error' => 'every setting must be a single text or number value'];
            }
            if (self::isDashboardKey($key)) {
                $dash[$key] = (string) $value;
            } elseif (in_array($key, self::RELAY_SETTING_KEYS, true)) {
                $relay[$key] = $value;
            } elseif (in_array($key, self::RELAY_PATH_SETTING_KEYS, true)) {
                return ['ok' => false, 'error' => $key . ' is a file or folder path on the Pi: it can only be changed there (in the relay\'s config.js or its environment, see MANUAL.md), never from the dashboard — nothing was saved'];
            } elseif (in_array($key, self::RELAY_LOCKED_SETTING_KEYS, true)) {
                return ['ok' => false, 'error' => $key . ' is locked: it decides what program the relay runs, so it can only be changed in config.js on the machine itself (see MANUAL.md) — nothing was saved'];
            } else {
                $shown = substr(preg_replace('/[^\x20-\x7e]/', '?', $key), 0, 40);
                return ['ok' => false, 'error' => 'unknown setting "' . $shown . '" — nothing was saved'];
            }
        }
        return ['ok' => true, 'dashboard' => $dash, 'relay' => $relay];
    }

    // The relay address as it is stored: http(s)://host[:port][/path] without a trailing
    // slash, no login in it, no query. Null if it is not usable.
    public static function normalizeRelayUrl(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '' || strlen($raw) > 300 || preg_match('/[\x00-\x20\x7f]/', $raw)) {
            return null;
        }
        $p = parse_url($raw);
        if ($p === false || !isset($p['scheme'], $p['host'])) {
            return null;
        }
        if (!in_array(strtolower($p['scheme']), ['http', 'https'], true)) {
            return null;
        }
        if (isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])) {
            return null;
        }
        if (isset($p['port']) && ($p['port'] < 1 || $p['port'] > 65535)) {
            return null;
        }
        return rtrim($raw, '/');
    }

    // ── Talking to the relay safely (review F-08) ──

    // The 'http' options for every call from the dashboard to the relay. Redirects are NEVER followed:
    // PHP would resend the custom headers — X-Control-Key and X-Actor — to wherever a redirect points,
    // so a relay (or anything answering at relay_url) could collect the control key on another host.
    public static function relayHttpOptions(string $method = 'GET', int $timeout = 5, string $headers = '', ?string $body = null): array
    {
        $http = ['method' => $method, 'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 0];
        if ($headers !== '') {
            $http['header'] = $headers;
        }
        if ($body !== null) {
            $http['content'] = $body;
        }
        return $http;
    }

    // A relay never redirects; one that does is wrong or not the relay.
    public static function isRedirectStatus(?int $status): bool
    {
        return $status !== null && $status >= 300 && $status <= 399;
    }

    // Where the relay may live: this machine or the local network — never the internet, and never a
    // link-local address (169.254.x.x is where cloud metadata services answer). Accepts: loopback,
    // 10/8, 172.16/12, 192.168/16, 100.64/10 (Tailscale and carrier-grade NAT), ::1, fc00::/7, and
    // names that cannot be public: localhost, one word (raspberrypi), *.local, *.lan, *.home.arpa,
    // *.localdomain. A single word must start with a letter, so 2130706433 or 0x7f000001 (other ways
    // to write an IPv4 address) do not slip through as "names". The address is checked as written, never resolved,
    // because a name that resolves differently on the next lookup (DNS rebinding) would defeat a check.
    public static function isAllowedRelayHost(string $host): bool
    {
        $host = strtolower($host);
        if ($host !== '' && $host[0] === '[' && substr($host, -1) === ']') {
            $host = substr($host, 1, -1);
        }
        if ($host === '') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $n = ip2long($host);
            if ($n === false) {
                return false;
            }
            foreach ([['127.0.0.0', 8], ['10.0.0.0', 8], ['172.16.0.0', 12], ['192.168.0.0', 16], ['100.64.0.0', 10]] as [$net, $bits]) {
                if (($n & (-1 << (32 - $bits))) === ip2long($net)) {
                    return true;
                }
            }
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $bin = inet_pton($host);
            return $bin !== false && ($bin === inet_pton('::1') || (ord($bin[0]) & 0xfe) === 0xfc);
        }
        if ($host === 'localhost') {
            return true;
        }
        if (!preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/D', $host)) {
            return false;
        }
        if (strpos($host, '.') === false) {
            return (bool) preg_match('/^[a-z]/', $host);
        }
        foreach (['.local', '.lan', '.home.arpa', '.localdomain'] as $suffix) {
            if (substr($host, -strlen($suffix)) === $suffix) {
                return true;
            }
        }
        return false;
    }

    // normalizeRelayUrl() said the address is well formed; may the dashboard send the control key there?
    public static function relayUrlHostAllowed(string $url): bool
    {
        $p = parse_url($url);
        return is_array($p) && isset($p['host']) && self::isAllowedRelayHost($p['host']);
    }

    // Did this look like the relay's /status? (200 and a JSON object or list — an empty relay answers {}.)
    // The settings page asks before saving a new relay address; a web server that merely answers is not enough.
    // A relay that wants the control key (401, with its own error text) is a relay too: the probe carries no
    // key on purpose (see system-settings.php), so a protected relay answers it exactly like that.
    public static function isRelayStatusAnswer($body, ?int $status): bool
    {
        if (!is_string($body)) {
            return false;
        }
        $json = json_decode($body, true);
        if ($status === 200) {
            return is_array($json);
        }
        return $status === 401 && is_array($json) && is_string($json['error'] ?? null) && $json['error'] === 'missing or wrong control key';
    }

    // The same address with another port (the relay's port changed, and the dashboard
    // has to keep finding it). Null if the address has no usable host.
    public static function replaceUrlPort(string $url, int $port): ?string
    {
        $p = parse_url($url);
        if ($p === false || !isset($p['scheme'], $p['host']) || $port < 1 || $port > 65535) {
            return null;
        }
        return $p['scheme'] . '://' . $p['host'] . ':' . $port . rtrim($p['path'] ?? '', '/');
    }

    // Checks the dashboard's part of a settings update against the current config.
    // Only real changes are returned: a value equal to the current one, or an empty
    // password ("keep it"), is not a change.
    //   -> ['ok' => true, 'changes' => ['auth_user' => ..., ...]] | ['ok' => false, 'error' => ...]
    public static function validateDashboardUpdate(array $values, array $current): array
    {
        $changes = [];
        foreach ($values as $key => $value) {
            if ($key === 'auth_user') {
                $v = trim($value);
                if ($v === '' || strlen($v) > 64 || preg_match('/[\x00-\x1f\x7f:]/', $v)) {
                    return ['ok' => false, 'error' => 'auth_user must be 1-64 characters, without a colon or line breaks'];
                }
                if (strtolower($v) === self::PLACEHOLDER_CREDENTIAL) {
                    return ['ok' => false, 'error' => 'auth_user must not be the template value "' . self::PLACEHOLDER_CREDENTIAL . '"'];
                }
                if ($v !== ($current['auth_user'] ?? null)) {
                    $changes[$key] = $v;
                }
            } elseif ($key === 'auth_pass') {
                if ($value === '') {
                    continue;
                }
                if (strlen($value) < self::MIN_PASSWORD_LENGTH || strlen($value) > 200 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                    return ['ok' => false, 'error' => 'auth_pass must be ' . self::MIN_PASSWORD_LENGTH . '-200 characters, without line breaks'];
                }
                if (strtolower($value) === self::PLACEHOLDER_CREDENTIAL) {
                    return ['ok' => false, 'error' => 'auth_pass must not be the template value "' . self::PLACEHOLDER_CREDENTIAL . '"'];
                }
                if ($value !== ($current['auth_pass'] ?? null)) {
                    $changes[$key] = $value;
                }
            } elseif ($key === 'relay_url') {
                $v = self::normalizeRelayUrl($value);
                if ($v === null) {
                    return ['ok' => false, 'error' => 'relay_url must look like http://host:port (no login, no query)'];
                }
                if ($v !== rtrim((string) ($current['relay_url'] ?? ''), '/')) {
                    // (only a CHANGED address is checked: a relay that already lives elsewhere, set by hand
                    // in config.php, must not block saving the other settings)
                    if (!self::relayUrlHostAllowed($v)) {
                        return ['ok' => false, 'error' => 'relay_url must point at this machine or your local network (127.x, 10.x, 172.16-31.x, 192.168.x, 100.64-127.x, ::1, fc00::/7, or a name like raspberrypi / pi.local) — the control key is sent there, so use the relay\'s IP address'];
                    }
                    $changes[$key] = $v;
                }
            } elseif ($key === 'dev_mode') {
                if ($value !== 'true' && $value !== 'false') {
                    return ['ok' => false, 'error' => 'dev_mode must be true or false'];
                }
                $v = $value === 'true';
                if ($v !== self::devMode($current)) {
                    $changes[$key] = $v;
                }
            } elseif (isset(self::INT_SETTINGS[$key])) {
                [$lo, $hi] = self::INT_SETTINGS[$key];
                if (!preg_match('/^\s*-?\d+\s*$/D', $value) || (int) $value < $lo || (int) $value > $hi) {
                    return ['ok' => false, 'error' => $key . ' must be a whole number between ' . $lo . ' and ' . $hi];
                }
                if ((int) $value !== self::intSetting($current, $key)) {
                    $changes[$key] = (int) $value;
                }
            } elseif ($key === 'timezone') {
                // Empty is the unset default and always fine; anything else must be a real zone name,
                // so a typo can never sit in config.php looking like a setting that does something.
                $v = trim($value);
                if ($v !== '' && !self::isValidTimezone($v)) {
                    return ['ok' => false, 'error' => 'timezone must be a zone name like Europe/Budapest (see the IANA list), or empty to show the names as recorded'];
                }
                if ($v !== self::timezoneSetting($current)) {
                    $changes[$key] = $v;
                }
            } else {
                return ['ok' => false, 'error' => 'unknown dashboard setting: ' . $key];
            }
        }
        return ['ok' => true, 'changes' => $changes];
    }

    // A shared secret (the control key) the way it will be sent in a header and stored.
    public static function isValidSecret(string $secret): bool
    {
        return strlen($secret) >= 8 && strlen($secret) <= 200 && !preg_match('/[\s\x00-\x1f\x7f]/', $secret);
    }

    // The text of config.php for a config array — everything in it, `cameras` included,
    // so saving the settings never loses a camera.
    // ── Settings saved on the dashboard: data/settings.json over config.php (review F-18, F-10) ──
    // config.php stays what the owner wrote (read-only for the web server, nothing but code a human
    // edited). What the settings pages change is kept in a small JSON file the web server may write —
    // not code, so a bug can never turn it into code that runs — and laid over config.php when the
    // config is loaded. Only these keys can be overridden; anything else in the file is ignored.
    const CONFIG_OVERRIDE_KEYS = ['auth_user', 'auth_pass', 'relay_url', 'relay_control_key', 'record_seconds', 'switch_off_minutes', 'slideshow_seconds', 'timezone', 'dev_mode', 'cameras'];

    // What of a decoded settings.json may be used: only the known keys, each with the right type, and
    // cameras with a valid id. Anything else is dropped, so a damaged or tampered file can neither add
    // new settings nor break the dashboard with a value of the wrong type.
    public static function sanitizeOverrides($decoded): array
    {
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach (['auth_user', 'auth_pass', 'relay_url', 'relay_control_key', 'timezone'] as $k) {
            if (isset($decoded[$k]) && is_string($decoded[$k])) {
                $out[$k] = $decoded[$k];
            }
        }
        foreach (array_keys(self::INT_SETTINGS) as $k) {
            if (isset($decoded[$k]) && is_int($decoded[$k])) {
                $out[$k] = $decoded[$k];
            }
        }
        if (isset($decoded['dev_mode']) && is_bool($decoded['dev_mode'])) {
            $out['dev_mode'] = $decoded['dev_mode'];
        }
        if (isset($decoded['cameras']) && is_array($decoded['cameras'])) {
            $cams = [];
            foreach ($decoded['cameras'] as $cam) {
                if (!is_array($cam) || !isset($cam['id']) || !is_string($cam['id']) || preg_match(self::CAMERA_ID_PATTERN, $cam['id']) !== 1) {
                    continue;
                }
                $clean = [];
                foreach ($cam as $ck => $cv) {   // id, name, icon, detector, and any other plain value the entry already had
                    if (is_string($ck) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,31}$/D', $ck) === 1 && (is_string($cv) || is_int($cv) || is_bool($cv))) {
                        $clean[$ck] = $cv;
                    }
                }
                $cams[] = $clean;
            }
            $out['cameras'] = $cams;
        }
        return $out;
    }

    // config.php's values with the saved overrides on top (a camera list replaces the whole list).
    public static function mergeConfig(array $base, array $overrides): array
    {
        foreach ($overrides as $k => $v) {
            if (in_array($k, self::CONFIG_OVERRIDE_KEYS, true)) {
                $base[$k] = $v;
            }
        }
        return $base;
    }

    // What has to be saved so that mergeConfig($base, result) gives $effective: the overridable keys whose
    // value is not what config.php says. A value changed back to the config.php one drops its override.
    public static function configOverrides(array $base, array $effective): array
    {
        $out = [];
        foreach (self::CONFIG_OVERRIDE_KEYS as $k) {
            if (array_key_exists($k, $effective) && (!array_key_exists($k, $base) || $base[$k] !== $effective[$k])) {
                $out[$k] = $effective[$k];
            }
        }
        return self::sanitizeOverrides($out);
    }

    public static function buildConfigPhp(array $config): string
    {
        return "<?php\n"
            . "// config.php — written by the dashboard's settings page. You can still edit it by hand;\n"
            . "// see example.config.php for what each setting means.\n"
            . 'return ' . var_export($config, true) . ";\n";
    }

    // Request headers for a call to the relay that needs the control key and carries a
    // JSON body (PHP adds Content-Length itself). Null if the key could not be sent safely.
    public static function buildControlHeaders(string $controlKey, string $actor, bool $json = false): ?string
    {
        if ($controlKey === '' || preg_match('/[\r\n]/', $controlKey)) {
            return null;
        }
        return 'X-Control-Key: ' . $controlKey . "\r\nX-Actor: " . $actor . "\r\n" . ($json ? "Content-Type: application/json\r\n" : "Content-Length: 0\r\n");
    }

    // ── The OTA & LOGS page (ota-logs.php) ──
    // Two read-only views of the relay: the firmware status of the boards (GET /ota/status) and the end of the relay's and
    // Apache's logs (GET /logs/tail). PHP is the trust boundary: what the relay sends is cut down to what the page draws —
    // fixed fields, plain text with no control characters, bounded sizes — and the page puts it on the screen as text.

    const OTA_STATUS_COLUMNS = ['id', 'type', 'target', 'running', 'state', 'seen', 'error'];
    const OTA_STATUS_MAX_ROWS = 200;
    const LOG_TAIL_KINDS = ['relay', 'apache'];
    const LOG_TAIL_MAX_SOURCES = 4;
    const LOG_TAIL_MAX_LINES = 5000;
    const LOG_TAIL_MAX_LINE_CHARS = 2000;

    // A text for the page: control characters (a tab stays) become '?', and it is cut to $max characters (with a …).
    public static function plainText(string $text, int $max): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '?', $text);
        if (strlen($clean) <= $max) {
            return $clean;
        }
        if (preg_match('/^(.{0,' . $max . '})(.?)/su', $clean, $m) === 1) {
            return $m[2] === '' ? $m[1] : $m[1] . '…';
        }
        return substr($clean, 0, $max) . '…';   // not valid UTF-8: cut by bytes; json_encode then replaces the broken end
    }

    // The relay's /ota/status text — one line per board, seven tab-separated columns:
    //   id type published running state last-seen last-error
    // — as { at, rows: [ { id, type, target, running, state, seen, error } ] }. A line that is not seven columns is dropped.
    public static function sanitizeOtaStatus(string $text, int $now): array
    {
        $rows = [];
        foreach (explode("\n", $text) as $line) {
            $line = rtrim($line, "\r");
            if ($line === '') {
                continue;
            }
            $cells = explode("\t", $line);
            if (count($cells) !== count(self::OTA_STATUS_COLUMNS)) {
                continue;
            }
            $row = [];
            foreach (self::OTA_STATUS_COLUMNS as $i => $name) {
                $row[$name] = self::plainText($cells[$i], $name === 'error' ? 300 : 80);
            }
            $rows[] = $row;
            if (count($rows) >= self::OTA_STATUS_MAX_ROWS) {
                break;
            }
        }
        return ['at' => date('c', $now), 'rows' => $rows];
    }

    // The relay's /logs/tail answer (already decoded) as { at, sources: [ { kind, path, ok, lines | error } ] }, or null when
    // it is not that shape. Only the two known kinds of file are kept; every line is plain text of bounded length.
    public static function sanitizeLogTail($decoded, int $now): ?array
    {
        if (!is_array($decoded) || !isset($decoded['sources']) || !is_array($decoded['sources'])) {
            return null;
        }
        $sources = [];
        foreach ($decoded['sources'] as $s) {
            if (count($sources) >= self::LOG_TAIL_MAX_SOURCES) {
                break;
            }
            if (!is_array($s) || !isset($s['kind'], $s['path']) || !is_string($s['kind']) || !is_string($s['path'])
                || !in_array($s['kind'], self::LOG_TAIL_KINDS, true)) {
                continue;
            }
            $source = ['kind' => $s['kind'], 'path' => self::plainText($s['path'], 300)];
            if (($s['ok'] ?? false) !== true) {
                $source['ok'] = false;
                $source['error'] = self::plainText(is_string($s['error'] ?? null) ? $s['error'] : 'it could not be read', 200);
                $sources[] = $source;
                continue;
            }
            $lines = [];
            if (isset($s['lines']) && is_array($s['lines'])) {
                foreach (array_slice($s['lines'], -self::LOG_TAIL_MAX_LINES) as $line) {
                    if (is_string($line)) {
                        $lines[] = self::plainText($line, self::LOG_TAIL_MAX_LINE_CHARS);
                    }
                }
            }
            $source['ok'] = true;
            $source['lines'] = $lines;
            $sources[] = $source;
        }
        return ['at' => date('c', $now), 'sources' => $sources];
    }

    // What the browser may ask of logs-tail.php, as the query string for the relay: ?lines= (1 to 5000, 1000 when absent)
    // and ?levels= (a comma-separated list of WARN, ERROR, DEBUG, INFO; absent = every level). Null for anything else:
    // nothing from the browser reaches the relay unchecked.
    public static function logTailQuery(array $get): ?string
    {
        $lines = $get['lines'] ?? '1000';
        if (!is_string($lines) || preg_match('/^[0-9]{1,5}$/D', $lines) !== 1 || (int) $lines < 1 || (int) $lines > self::LOG_TAIL_MAX_LINES) {
            return null;
        }
        $query = 'lines=' . (int) $lines;
        if (!isset($get['levels'])) {
            return $query;
        }
        $levels = $get['levels'];
        if (!is_string($levels) || preg_match('/^(WARN|ERROR|DEBUG|INFO)(,(WARN|ERROR|DEBUG|INFO))*$/D', $levels) !== 1) {
            return null;
        }
        return $query . '&levels=' . $levels;
    }

    // The words of the relay's own refusal — { "error": "missing or wrong control key" } — as plain text for the page; a
    // fixed sentence when the body is not that.
    public static function relayErrorText(string $body): string
    {
        $decoded = json_decode($body, true);
        if (is_array($decoded) && isset($decoded['error']) && is_string($decoded['error']) && $decoded['error'] !== '') {
            return self::plainText($decoded['error'], 200);
        }
        return 'The relay answered with an error';
    }

    // ── Cameras on the dashboard (the `cameras` list of config.php) ──
    // Add, rename and remove from the settings pages. The id is what ties an entry to a board
    // (its CAMERA_ID setting), so it can never be edited — remove the entry and add a new one.

    const CAMERA_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/D';

    // Null when fine, else what is wrong. The icon is shown on the page (it is escaped there too).
    // Length in characters (not bytes) without the mbstring extension; -1 if it is not valid UTF-8.
    public static function charLength(string $s): int
    {
        $n = preg_match_all('/./su', $s);
        return $n === false ? -1 : $n;
    }

    public static function validateCameraDetails(string $name, string $icon): ?string
    {
        $name = trim($name);
        $nameLen = self::charLength($name);
        $iconLen = self::charLength($icon);
        if ($name === '' || $nameLen < 0 || $nameLen > 60 || preg_match('/[\x00-\x1f\x7f]/', $name)) {
            return 'the name must be 1-60 characters, without line breaks';
        }
        if ($icon === '' || $iconLen < 0 || $iconLen > 8 || preg_match('/[\x00-\x1f\x7f<>&"\']/', $icon)) {
            return 'the icon must be 1-8 characters (an emoji is fine), without < > & or quotes';
        }
        return null;
    }

    // -> ['ok' => true, 'cameras' => [...]] | ['ok' => false, 'error' => ...]. Other keys of an entry are kept.
    public static function addCamera(array $cameras, string $id, string $name, string $icon): array
    {
        if (!preg_match(self::CAMERA_ID_PATTERN, $id)) {
            return ['ok' => false, 'error' => 'the id must be 1-64 characters: letters, digits, _ . - (it starts with a letter or digit)'];
        }
        foreach ($cameras as $c) {
            if (strcasecmp((string) ($c['id'] ?? ''), $id) === 0) {
                return ['ok' => false, 'error' => 'there is already a camera with the id ' . $c['id']];
            }
        }
        $err = self::validateCameraDetails($name, $icon);
        if ($err !== null) {
            return ['ok' => false, 'error' => $err];
        }
        $cameras[] = ['id' => $id, 'name' => trim($name), 'icon' => $icon];
        return ['ok' => true, 'cameras' => array_values($cameras)];
    }

    public static function updateCamera(array $cameras, string $id, string $name, string $icon): array
    {
        $err = self::validateCameraDetails($name, $icon);
        if ($err !== null) {
            return ['ok' => false, 'error' => $err];
        }
        foreach ($cameras as $i => $c) {
            if (($c['id'] ?? null) === $id) {
                $cameras[$i]['name'] = trim($name);
                $cameras[$i]['icon'] = $icon;
                return ['ok' => true, 'cameras' => array_values($cameras)];
            }
        }
        return ['ok' => false, 'error' => 'no camera with the id ' . $id];
    }

    // ── The person detector paired with a camera ──
    // A camera entry may carry 'detector' => '<DETECTOR_ID of its person detector board>'. The
    // dashboard then shows that detector's 96x96 picture and sensor numbers under the camera's
    // picture. Optional; the pairing lives only here (no board is touched, so re-pairing needs no
    // reflash). A detector belongs to one camera.

    // The paired detector id of a camera entry, or null.
    public static function detectorIdOf(array $cam): ?string
    {
        $d = $cam['detector'] ?? null;
        return is_string($d) && preg_match(self::CAMERA_ID_PATTERN, $d) ? $d : null;
    }

    // Pairs ($detectorId) or unpairs ('') a camera. Other keys of the entry stay.
    // -> ['ok' => true, 'cameras' => [...]] | ['ok' => false, 'error' => ...]
    public static function setCameraDetector(array $cameras, string $id, string $detectorId): array
    {
        $detectorId = trim($detectorId);
        if ($detectorId !== '' && !preg_match(self::CAMERA_ID_PATTERN, $detectorId)) {
            return ['ok' => false, 'error' => 'the detector id must be 1-64 characters: letters, digits, _ . - (it starts with a letter or digit)'];
        }
        $found = false;
        foreach ($cameras as $i => $c) {
            $cid = (string) ($c['id'] ?? '');
            if ($cid === $id) {
                $found = true;
                continue;
            }
            if ($detectorId !== '' && self::detectorIdOf($c) === $detectorId) {
                return ['ok' => false, 'error' => 'the detector ' . $detectorId . ' is already paired with the camera ' . $cid];
            }
            if ($detectorId !== '' && strcasecmp($cid, $detectorId) === 0) {
                return ['ok' => false, 'error' => 'the detector id must not be the id of a camera (' . $cid . ')'];
            }
        }
        if (!$found) {
            return ['ok' => false, 'error' => 'no camera with the id ' . $id];
        }
        foreach ($cameras as $i => $c) {
            if (($c['id'] ?? null) === $id) {
                if ($detectorId === '') {
                    unset($cameras[$i]['detector']);
                } else {
                    $cameras[$i]['detector'] = $detectorId;
                }
            }
        }
        return ['ok' => true, 'cameras' => array_values($cameras)];
    }

    // What detector-status.php answers: for every camera with a paired detector,
    //   { camId: { detector, state, online, hasPicture, connected, ageMs, pictureAgeMs, ip, message, report } }
    // from the relay's GET /detectors answer ($relayDetectors: id => the relay's view of that detector, see
    // detectorstate.buildView()). `state` is 'online', 'no-picture' (the numbers arrive, the picture does
    // not), 'offline' or 'never' (the relay has not heard from a detector of that id); `message` says WHY
    // it is not (fully) showing, empty while all is well — the dashboard prints it on the picture instead of
    // a bare "offline", because a detector that does not show up is hard enough to track down already.
    public static function buildDetectorStatus(array $cameras, array $relayDetectors): array
    {
        $paired = [];
        foreach ($cameras as $c) {
            $d = self::detectorIdOf($c);
            if ($d !== null) {
                $paired[$d] = true;
            }
        }
        // Detectors the relay hears that no camera here is paired with: the usual sign of a mistyped id.
        $unpaired = array_values(array_filter(array_map('strval', array_keys($relayDetectors)), function ($id) use ($paired) {
            return !isset($paired[$id]);
        }));
        sort($unpaired);

        $out = [];
        foreach ($cameras as $c) {
            $d = self::detectorIdOf($c);
            if ($d === null) {
                continue;
            }
            $v = $relayDetectors[$d] ?? null;
            if (!is_array($v)) {
                $out[(string) $c['id']] = [
                    'detector' => $d, 'state' => 'never', 'online' => false, 'hasPicture' => false, 'connected' => false,
                    'ageMs' => null, 'pictureAgeMs' => null, 'ip' => null,
                    'message' => self::detectorNeverHeardMessage($d, $unpaired),
                    'report' => null,
                    'wifi' => null,
                    'view' => self::detectorViewSummary(null),
                ];
                continue;
            }
            $online = !empty($v['online']);
            $out[(string) $c['id']] = [
                'detector' => $d,
                'state' => is_string($v['state'] ?? null) ? $v['state'] : ($online ? 'online' : 'offline'),
                'online' => $online,
                // a relay that predates the picture flag: the numbers being fresh is the best available answer
                'hasPicture' => array_key_exists('hasPicture', $v) ? !empty($v['hasPicture']) : $online,
                'connected' => !empty($v['connected']),
                'ageMs' => isset($v['ageMs']) ? $v['ageMs'] : null,
                'pictureAgeMs' => isset($v['pictureAgeMs']) ? $v['pictureAgeMs'] : null,
                'ip' => isset($v['ip']) && is_string($v['ip']) ? $v['ip'] : null,
                'message' => isset($v['message']) && is_string($v['message']) ? $v['message'] : '',
                'report' => isset($v['report']) ? self::withoutWifiReadings($v['report']) : null,
                'wifi' => self::sanitizeWifi($v['wifi'] ?? null),
                'view' => self::detectorViewSummary($v['view'] ?? null),
            ];
        }
        return $out;
    }

    // The live-view switch of a detector as the page needs it: { supported, wanted }. `supported` = the
    // firmware asks the relay whether to stream, so there is something to switch (an older one streams all
    // the time); `wanted` = somebody asked recently. Anything else the relay says is dropped.
    public static function detectorViewSummary($view): array
    {
        $view = is_array($view) ? $view : [];
        return ['supported' => !empty($view['supported']), 'wanted' => !empty($view['wanted'])];
    }

    // ── The Wi-Fi network and signal strength on the dashboard ──
    // The relay knows which Wi-Fi network each camera and each detector is on and how strong the signal is
    // (lib/wifiinfo.js there). The dashboard shows it next to every camera and detector. It is checked here once more,
    // so the browser only ever gets a strictly shaped { ssid, rssi, ageMs } or null.

    // Longest network name (bytes) and the range of a signal strength (dBm) that are believed: the relay checks the
    // same, and this is checked again because what is handed to the browser must not depend on a neighbour's care.
    public const WIFI_MAX_SSID_BYTES = 32;
    public const WIFI_MIN_RSSI = -127;
    public const WIFI_MAX_RSSI = -1;

    // What the browser may be told about a device's Wi-Fi: { ssid, rssi, ageMs } with the values checked again, or
    // null when the relay sent none or anything that is not one (a name with control characters, a signal outside
    // the range, a missing age). Nothing but those three keys ever passes.
    public static function sanitizeWifi($raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $ssid = $raw['ssid'] ?? null;
        $rssi = $raw['rssi'] ?? null;
        $ageMs = $raw['ageMs'] ?? null;
        if (!is_string($ssid) || $ssid === '' || strlen($ssid) > self::WIFI_MAX_SSID_BYTES || preg_match('/[\x00-\x1f\x7f]/', $ssid) || !mb_check_encoding($ssid, 'UTF-8')) {
            return null;
        }
        if (!is_int($rssi) || $rssi < self::WIFI_MIN_RSSI || $rssi > self::WIFI_MAX_RSSI) {
            return null;
        }
        if (!is_int($ageMs) || $ageMs < 0) {
            return null;
        }
        return ['ssid' => $ssid, 'rssi' => $rssi, 'ageMs' => $ageMs];
    }

    // ── The board of a camera on the dashboard ──
    // Besides its Wi-Fi the relay knows the address a camera connects from, how long the connection has been up, the
    // firmware it runs, its uptime and its free memory (lib/deviceinfo.js there); the dashboard shows it on the camera's
    // card like a detector's report. Checked here once more, so the browser only gets this strict shape.

    public const DEVICE_MAX_FW_CHARS = 80;
    public const DEVICE_MAX_COUNT = 1000000000000;   // a duration (ms) or size (bytes) beyond this is nonsense

    // A non-negative whole number within DEVICE_MAX_COUNT, else null.
    private static function deviceCount($raw): ?int
    {
        return is_int($raw) && $raw >= 0 && $raw <= self::DEVICE_MAX_COUNT ? $raw : null;
    }

    // A firmware name that is safe to show: a non-empty UTF-8 string of at most DEVICE_MAX_FW_CHARS characters without
    // control characters, else null.
    private static function deviceFirmware($raw): ?string
    {
        if (!is_string($raw) || $raw === '' || !mb_check_encoding($raw, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $raw)) {
            return null;
        }
        return mb_strlen($raw, 'UTF-8') <= self::DEVICE_MAX_FW_CHARS ? $raw : null;
    }

    // What the browser may be told about a camera's board: { ip, connectedForMs, fw, uptimeMs, heapBytes }
    // with every value checked on its own (one that is not valid becomes null and the rest stay), or null when the
    // relay sent none or nothing in it is valid. Nothing but those keys ever passes.
    public static function sanitizeDevice($raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $ip = $raw['ip'] ?? null;
        $device = [
            'ip' => is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null,
            'connectedForMs' => self::deviceCount($raw['connectedForMs'] ?? null),
            'fw' => self::deviceFirmware($raw['fw'] ?? null),
            'uptimeMs' => self::deviceCount($raw['uptimeMs'] ?? null),
            'heapBytes' => self::deviceCount($raw['heapBytes'] ?? null),
        ];
        return array_filter($device, function ($v) { return $v !== null; }) === [] ? null : $device;
    }

    // The relay's GET /status answer (JSON text) made fit for the browser: every camera's `wifi` and `device` are checked (a
    // value that is not valid becomes null). Everything else is passed on as it is. Text that is not a JSON object is returned
    // unchanged.
    public static function shapeCameraStatuses(string $json): string
    {
        $statuses = json_decode($json, true);
        if (!is_array($statuses) || $statuses === []) {
            return $json;
        }
        foreach ($statuses as $id => $status) {
            if (is_array($status)) {
                $statuses[$id]['wifi'] = self::sanitizeWifi($status['wifi'] ?? null);
                $statuses[$id]['device'] = self::sanitizeDevice($status['device'] ?? null);
            }
        }
        return (string) json_encode((object) $statuses);
    }

    // A detector's readings without the Wi-Fi numbers: they are shown as `wifi` (checked), not as part of the readings,
    // so the network and the signal have one place on the page.
    public static function withoutWifiReadings($report)
    {
        if (!is_array($report)) {
            return $report;
        }
        unset($report['rssi'], $report['ssid']);
        return $report;
    }

    // Why a paired detector the relay has never heard from is not showing. $unpaired: the ids of the
    // detectors the relay DOES hear that no camera is paired with.
    public static function detectorNeverHeardMessage(string $detectorId, array $unpaired): string
    {
        $msg = "the relay has not heard from a detector called '" . $detectorId . "' since it started";
        if (!empty($unpaired)) {
            $msg .= '; it does hear ' . implode(', ', array_map(function ($id) { return "'" . $id . "'"; }, $unpaired))
                . ', which no camera here is paired with: is DETECTOR_ID on the board or the pairing mistyped?';
        } else {
            $msg .= ': check that the board is powered, has joined Wi-Fi and its SERVER_HOST / HTTP_PORT / API_KEY are right (the relay log shows every refused or accepted attempt)';
        }
        return $msg;
    }

    // Whether something that can repeat every few seconds (the dashboard re-asking for a stream that is
    // not there) may be written to the error log again: at most once per $everySec seconds. $lastLoggedAt
    // is when it was last written (null = never).
    public static function logDue(?int $lastLoggedAt, int $now, int $everySec): bool
    {
        return $lastLoggedAt === null || $now < $lastLoggedAt || $now - $lastLoggedAt >= $everySec;
    }

    public static function removeCamera(array $cameras, string $id): array
    {
        $kept = array_values(array_filter($cameras, function ($c) use ($id) {
            return ($c['id'] ?? null) !== $id;
        }));
        if (count($kept) === count($cameras)) {
            return ['ok' => false, 'error' => 'no camera with the id ' . $id];
        }
        return ['ok' => true, 'cameras' => $kept];
    }

    public static function findCamera(array $cameras, string $id): ?array
    {
        foreach ($cameras as $c) {
            if (($c['id'] ?? null) === $id) {
                return $c;
            }
        }
        return null;
    }

    // ── A camera's own settings (stored in the board's flash) ──
    // The settings page checks a change here first so a mistake is answered at once; the board
    // checks again and has the last word (a change it refuses comes back as "rejected").
    // $schemaKeys / $gpios come from lib/device_schema.php (generated from the firmware's table).

    // -> ['ok' => true, 'value' => canonical text] | ['ok' => false, 'error' => ...]. Never echoes the value.
    public static function normalizeDeviceValue(array $def, array $gpios, string $raw): array
    {
        $bad = function (string $why) use ($def): array { return ['ok' => false, 'error' => $def['name'] . ' ' . $why]; };
        if (preg_match('/[\x00-\x1f\x7f]/', $raw)) {
            return $bad('must not contain control characters or line breaks');
        }
        $isInt = function (string $v): bool { return (bool) preg_match('/^-?\d{1,15}$/D', $v); };
        switch ($def['kind']) {
            case 'int':
                if (!$isInt($raw) || (int) $raw < $def['min'] || (int) $raw > $def['max']) {
                    return $bad('must be a whole number from ' . $def['min'] . ' to ' . $def['max']);
                }
                return ['ok' => true, 'value' => (string) (int) $raw];
            case 'float':
                if (!preg_match('/^-?\d+(\.\d+)?$/D', $raw) || (float) $raw < $def['min'] || (float) $raw > $def['max']) {
                    return $bad('must be a number from ' . $def['min'] . ' to ' . $def['max']);
                }
                return ['ok' => true, 'value' => $raw];
            case 'bool':
                $l = strtolower($raw);
                if (in_array($l, ['1', 'true', 'yes', 'on'], true)) {
                    return ['ok' => true, 'value' => '1'];
                }
                if (in_array($l, ['0', 'false', 'no', 'off'], true)) {
                    return ['ok' => true, 'value' => '0'];
                }
                return $bad('must be 1 or 0');
            case 'level':
                $u = strtoupper($raw);
                if ($u === 'LOW' || $u === '0') {
                    return ['ok' => true, 'value' => 'LOW'];
                }
                if ($u === 'HIGH' || $u === '1') {
                    return ['ok' => true, 'value' => 'HIGH'];
                }
                return $bad('must be LOW or HIGH');
            case 'pin':
            case 'pin_or_off':
                if ($isInt($raw) && (int) $raw === -1 && $def['kind'] === 'pin_or_off') {
                    return ['ok' => true, 'value' => '-1'];
                }
                if (!$isInt($raw) || !in_array((int) $raw, $gpios, true)) {
                    return $bad('must be one of the usable GPIOs (' . implode(', ', $gpios) . ($def['kind'] === 'pin_or_off' ? ', or -1 for off' : '') . ')');
                }
                return ['ok' => true, 'value' => (string) (int) $raw];
            case 'host':
            case 'id':
                $max = $def['kind'] === 'host' ? 253 : 64;
                if ($raw === '' || strlen($raw) > $max || !preg_match('/^[A-Za-z0-9_.-]+$/D', $raw)) {
                    return $bad('may only contain letters, digits and _ . - (1 to ' . $max . ' characters)');
                }
                return ['ok' => true, 'value' => $raw];
            case 'text':
                if ($raw === '') {
                    return $bad('must not be empty');
                }
                return ['ok' => true, 'value' => $raw];
        }
        return $bad('can only be changed over the serial port');   // secret, wifi
    }

    // Is this setting needed, given the values the camera would hold?
    // 'optional' (a setting such as SETUP_MODE that a board may simply not have, absent = off) is never needed,
    // whatever the other values are — so a board without it stays complete and no change has to bring it along.
    public static function isDeviceSettingRequired(array $def, array $values): bool
    {
        if ($def['cond'] === 'optional') {
            return false;
        }
        if ($def['cond'] === 'always' || $def['condKey'] === null) {
            return true;
        }
        if (!isset($values[$def['condKey']])) {
            return true;
        }
        $equal = $values[$def['condKey']] === $def['condValue'];
        return $def['cond'] === 'equals' ? $equal : !$equal;
    }

    // A value as it goes in a "KEY=value;KEY=value" line: \ and ; are escaped.
    public static function escapeSettingValue(string $v): string
    {
        $out = '';
        for ($i = 0, $n = strlen($v); $i < $n; $i++) {
            if ($v[$i] === '\\' || $v[$i] === ';') {
                $out .= '\\';
            }
            $out .= $v[$i];
        }
        return $out;
    }

    // The detector's motion area (MOTION_X0, MOTION_Y0, MOTION_X1, MOTION_Y1): the four numbers together
    // must lie inside the picture and make an area at least the raster's step pixels wide and high - the same
    // rule as person_scene::motionAreaUsable in the firmware's scene_logic.h, whose constants arrive in
    // $rule (the 'motionArea' member of the generated lib/device_schema.php). Left/top are inside the area,
    // right/bottom outside. $settings holds what the detector WOULD hold ({ SETTING: text }).
    // The minimum side is the raster's step (the SAMPLE_STEP setting, #202): the value the change brings
    // or the board already holds decides, so a coarser raster is judged against its own step; the rule's
    // minSide (the firmware's default step) only stands in while SAMPLE_STEP is missing or not a whole
    // number inside the picture - an old firmware without the key, or a malformed value its own check reports.
    // -> the problem in words, or null when the area is fine or not all four numbers are known yet.
    public static function motionAreaError(array $settings, array $rule): ?string
    {
        $n = [];
        foreach (['MOTION_X0', 'MOTION_Y0', 'MOTION_X1', 'MOTION_Y1'] as $name) {
            if (!isset($settings[$name]) || !is_string($settings[$name]) || !preg_match('/^\d{1,4}$/D', $settings[$name])) {
                return null;   // missing or malformed: reported on its own, not by this rule
            }
            $n[] = (int) $settings[$name];
        }
        [$x0, $y0, $x1, $y1] = $n;
        $frame = (int) ($rule['frame'] ?? 0);
        $min = (int) ($rule['minSide'] ?? 0);
        if (isset($settings['SAMPLE_STEP']) && is_string($settings['SAMPLE_STEP'])
            && preg_match('/^\d{1,4}$/D', $settings['SAMPLE_STEP'])) {
            $step = (int) $settings['SAMPLE_STEP'];
            if ($step >= 1 && ($frame === 0 || $step <= $frame)) {
                $min = $step;
            }
        }
        $area = $x0 . ',' . $y0 . ' - ' . $x1 . ',' . $y1;
        if ($x1 > $frame || $y1 > $frame) {
            return 'the motion area ' . $area . ' must lie inside the ' . $frame . 'x' . $frame . ' picture';
        }
        if ($x1 - $x0 < $min || $y1 - $y0 < $min) {
            return 'the motion area ' . $area . ' must be at least ' . $min . ' pixels wide and high';
        }
        return null;
    }

    // What a device reported, made safe to hand to a browser: a setting of kind `secret` (API_KEY, SETUP_PASSWORD, ...)
    // is always shown as SECRET_MASK, whatever the device sent. The firmware already masks its report, so this is the
    // second lock: a device that reported a secret in the clear (an old or broken build) must not put it on the page.
    // A secret that was not reported stays absent (the page shows "not set"). Other kinds are returned untouched
    // (a Wi-Fi list arrives unescaped here, so its passwords cannot be told apart reliably: the firmware masks those).
    public const SECRET_MASK = '********';

    public static function maskReportedSecrets(array $schemaKeys, array $reported): array
    {
        foreach ($schemaKeys as $k) {
            if (($k['kind'] ?? '') !== 'secret' || !array_key_exists($k['name'], $reported)) {
                continue;
            }
            $reported[$k['name']] = self::SECRET_MASK;
        }
        return $reported;
    }

    // The relay's state document with the reported settings masked by maskReportedSecrets().
    public static function maskStateSecrets(array $schemaKeys, array $state): array
    {
        if (!isset($state['reported']['settings']) || !is_array($state['reported']['settings'])) {
            return $state;
        }
        $state['reported']['settings'] = self::maskReportedSecrets($schemaKeys, $state['reported']['settings']);
        return $state;
    }

    // ── Linked settings: values that must agree across devices (F-29 T8) ──
    // The Linked settings panel (designs/Main-v2.png) watches the values whose drift breaks the
    // system quietly: the camera's PUSH_PORT against the relay's pushPort, the shared API key, the
    // discovery port, the push write timeout against the relay's live window, the alarm repeat
    // against the relay's recording length, and the detector picture limit the two sides must share.
    // The rules only WATCH (and say so in words); changing a value stays where it lives — the
    // board's own page or the relay's settings page. They never echo a secret: the API key rule
    // speaks about "set / not set", because neither side's value is ever sent anywhere.

    // The relay-side PROTOCOL constants the rules need. They are not settings — nothing can edit
    // them — so the dashboard mirrors the values the relay's code hard-codes. tests/php re-reads
    // the three sources and fails when a mirror drifts (test_linked_settings.php).
    const RELAY_LIVE_WINDOW_MS = 2000;        // nodejs/camera-relay/lib/connection.js LIVE_WINDOW_MS
    const RELAY_MAX_JPEG_BYTES = 16384;      // nodejs/camera-relay/lib/detectorlink.js MAX_JPEG_BYTES (16 * 1024)
    const DETECTOR_MAX_JPEG_BYTES = 16384;   // Arduino/ESP32_CAM_TFLite_Person/report_logic.h MAX_JPEG_BYTES (16 * 1024)

    // A number the linked rules can compare, or null: an int, or text that is one (device values
    // arrive as text, the relay's JSON as ints), and never anything else — junk answers
    // "cannot check" instead of being guessed into a comparison.
    private static function ruleInt($v): ?int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_string($v) && preg_match('/^-?\d{1,15}$/D', $v)) {
            return (int) $v;
        }
        return null;
    }

    // The relay's values the linked rules watch, out of its GET /system-settings answer:
    // pushPort, discoveryPort and alarmRecordSeconds with their `value`, and the camera key's
    // `isSet` (a secret's value is never sent). A field that is missing or unreadable stays null —
    // a relay older than the field answers "cannot check" rather than a wrong verdict.
    //   -> ['pushPort' => ?int, 'camKeySet' => ?bool, 'discoveryPort' => ?int, 'alarmRecordSeconds' => ?int]
    public static function relayLinkedValues(array $fields): array
    {
        $out = ['pushPort' => null, 'camKeySet' => null, 'discoveryPort' => null, 'alarmRecordSeconds' => null];
        foreach ($fields as $f) {
            if (!is_array($f) || !isset($f['key']) || !is_string($f['key'])) {
                continue;
            }
            if (in_array($f['key'], ['pushPort', 'discoveryPort', 'alarmRecordSeconds'], true)) {
                $out[$f['key']] = self::ruleInt($f['value'] ?? null);
            } elseif ($f['key'] === 'camKey') {
                $out['camKeySet'] = array_key_exists('isSet', $f) && $f['isSet'] === true;
            }
        }
        return $out;
    }

    // The detector's and the relay's picture-size limit (MAX_JPEG_BYTES) must be the same: the
    // detector sends its small live-view JPEGs to the relay, which drops one that passes its own
    // limit. Both values are compile-time constants, so what is compared here are the dashboard's
    // mirrors of the two sources; the null/problem split keeps the rule a plain function like the
    // other linked checks, and lets the test prove a mismatch is named.
    //   -> null when they match, the problem in words when they do not
    public static function linkedMaxJpegBytesProblem(int $detectorBytes, int $relayBytes): ?string
    {
        if ($detectorBytes === $relayBytes) {
            return null;
        }
        return 'the detector\'s picture limit (MAX_JPEG_BYTES ' . $detectorBytes . ') does not match the relay\'s ('
            . $relayBytes . ') — the relay drops a picture the detector was still allowed to send, so the live view shows gaps';
    }

    // The Linked settings panel's data: every rule that watches values which must agree across
    // devices, offered together, each with its verdict. Which rules apply is the device type:
    // a recorder pushes (PUSH_PORT, push write timeout, alarm input), a detector streams its
    // small pictures (MAX_JPEG_BYTES); the shared key and the discovery port concern both.
    //   $schemaKeys/$reported: the device's schema and what it reported ($reported null: the board
    //                          has not reported yet — every rule answers "cannot check").
    //   $relay: relayLinkedValues() of the relay's /system-settings fields, or null/missing keys
    //           when they could not be read (older relay, momentary failure): same answer.
    //   $type: 'recorder' or 'detector'.
    // -> [ ['formula' => text, 'status' => 'ok'|'problem'|'unknown', 'problem' => ?string, 'note' => ?string], ... ]
    //    'unknown' means the values needed are not (yet) known; 'problem' always carries the reason.
    public static function linkedSettings(array $schemaKeys, ?array $reported, ?array $relay, string $type): array
    {
        if ($type !== 'recorder' && $type !== 'detector') {
            throw new InvalidArgumentException('unknown device type for the linked rules: ' . $type);
        }
        $relay = array_merge(['pushPort' => null, 'camKeySet' => null, 'discoveryPort' => null, 'alarmRecordSeconds' => null],
            is_array($relay) ? $relay : []);
        // What the board would hold: what it reported, and for a setting it never stored its
        // default — the same view of a board as buildDeviceChange().
        $held = $reported === null ? [] : self::deviceHeldValues($schemaKeys, $reported);
        $dev = static function (string $name) use ($held): ?string {
            return array_key_exists($name, $held) && is_string($held[$name]) ? $held[$name] : null;
        };
        $rules = [];
        $add = static function (array $rule) use (&$rules): void { $rules[] = $rule; };
        $entry = static function (string $formula, string $status, ?string $problem = null, ?string $note = null): array {
            return ['formula' => $formula, 'status' => $status, 'problem' => $problem, 'note' => $note];
        };
        $notReported = 'the device has not reported its settings yet';
        $relaySilent = 'the relay did not tell its settings, so this cannot be checked';

        // The shared key. Neither side's value is ever sent anywhere, so the rule watches what can
        // be known — that both sides HAVE one — and says plainly that equality itself is only
        // proven by the camera connecting (a masked report is presence, never a value).
        $camKeySet = $relay['camKeySet'];
        $deviceKeySet = $reported !== null && array_key_exists('API_KEY', $reported) && $reported['API_KEY'] !== '';
        if ($reported === null) {
            $add($entry('API_KEY = relay camKey', 'unknown', null, $notReported));
        } elseif ($camKeySet === null) {
            $add($entry('API_KEY = relay camKey', 'unknown', null, $relaySilent));
        } elseif (!$camKeySet) {
            $add($entry('API_KEY = relay camKey', 'problem',
                'the relay has no camKey set — no camera can connect to it. Set the camera key in the relay\'s settings.'));
        } elseif (!$deviceKeySet) {
            $add($entry('API_KEY = relay camKey', 'problem',
                'this device has no API_KEY stored — it cannot prove who it is to the relay. Set it over the USB serial port.'));
        } else {
            $add($entry('API_KEY = relay camKey', 'ok', null,
                'both sides are set — the values themselves are never sent, so a device that keeps connecting is what proves they agree'));
        }

        // The discovery port: what the cameras ask on when they have lost the relay's address.
        // 0 switches the relay's discovery off; a camera that never searches (RF_ENABLED 0) does
        // not need the ports to agree. Both device types share it.
        $rfPort = self::ruleInt($dev('RF_PORT'));
        $discoveryPort = $relay['discoveryPort'];
        if ($reported === null) {
            $add($entry('RF_PORT = relay discoveryPort', 'unknown', null, $notReported));
        } elseif ($dev('RF_ENABLED') === '0') {
            $add($entry('RF_PORT = relay discoveryPort', 'unknown', null, 'not used while the relay search is off (RF_ENABLED 0)'));
        } elseif ($discoveryPort === null) {
            $add($entry('RF_PORT = relay discoveryPort', 'unknown', null, $relaySilent));
        } elseif ($discoveryPort === 0) {
            $add($entry('RF_PORT = relay discoveryPort', 'problem',
                'the relay\'s camera discovery is switched off (discoveryPort 0) — a camera that loses the relay\'s address cannot ask for it again'));
        } elseif ($rfPort === null) {
            $add($entry('RF_PORT = relay discoveryPort', 'unknown', null, 'the device has no RF_PORT value'));
        } elseif ($rfPort !== $discoveryPort) {
            $add($entry('RF_PORT = relay discoveryPort', 'problem',
                'RF_PORT (' . $rfPort . ') does not equal the relay\'s discoveryPort (' . $discoveryPort . ') — a camera that loses the relay\'s address asks on a port nobody answers. Make them equal: change discoveryPort in the relay\'s settings, or RF_PORT over the device\'s USB serial port.'));
        } else {
            $add($entry('RF_PORT = relay discoveryPort', 'ok'));
        }

        // ── the recorder's own links ──
        if ($type === 'recorder') {
            // Where the camera pushes its pictures. A mismatch means no connection at all.
            $pushPort = self::ruleInt($dev('PUSH_PORT'));
            $relayPushPort = $relay['pushPort'];
            if ($reported === null) {
                $add($entry('PUSH_PORT = relay pushPort', 'unknown', null, $notReported));
            } elseif ($relayPushPort === null) {
                $add($entry('PUSH_PORT = relay pushPort', 'unknown', null, $relaySilent));
            } elseif ($pushPort === null) {
                $add($entry('PUSH_PORT = relay pushPort', 'unknown', null, 'the camera has no PUSH_PORT value'));
            } elseif ($pushPort !== $relayPushPort) {
                $add($entry('PUSH_PORT = relay pushPort', 'problem',
                    'PUSH_PORT (' . $pushPort . ') does not equal the relay\'s pushPort (' . $relayPushPort . ') — the camera pushes its pictures to the wrong port and cannot connect. Make them equal: change pushPort in the relay\'s settings, or PUSH_PORT over the camera\'s USB serial port.'));
            } else {
                $add($entry('PUSH_PORT = relay pushPort', 'ok'));
            }

            // The push write timeout must outlive the relay's live window: a camera that gave up
            // on a stalled push has, by definition, been silent for its own timeout, so a timeout
            // shorter than the window makes its OWN reconnect look like a second camera fighting
            // over the same id (connection.js classifyPreviousConnection).
            $timeoutMs = self::ruleInt($dev('PUSH_WR_TMO_MS'));
            if ($reported === null) {
                $add($entry('PUSH_WR_TMO_MS > relay LIVE_WINDOW_MS', 'unknown', null, $notReported));
            } elseif ($timeoutMs === null) {
                $add($entry('PUSH_WR_TMO_MS > relay LIVE_WINDOW_MS', 'unknown', null, 'the camera has no PUSH_WR_TMO_MS value'));
            } elseif ($timeoutMs <= self::RELAY_LIVE_WINDOW_MS) {
                $add($entry('PUSH_WR_TMO_MS > relay LIVE_WINDOW_MS', 'problem',
                    'PUSH_WR_TMO_MS (' . $timeoutMs . ') must stay longer than the relay\'s live window (LIVE_WINDOW_MS ' . self::RELAY_LIVE_WINDOW_MS . ') — a camera that gives up on a stalled push and reconnects would look like a second camera fighting over the same id, instead of the same one coming back'));
            } else {
                $add($entry('PUSH_WR_TMO_MS > relay LIVE_WINDOW_MS', 'ok'));
            }

            // The alarm repeat must stay inside the relay's recording length: while the line stays
            // active the camera re-sends the alarm every ALARM_HOLD_MS, and a repeat that arrives
            // after the recording has ended starts a second clip instead of extending the first.
            // No rule while the alarm input is not used (ALARM_GPIO_PIN -1/absent) — the setting is
            // "not used" in the schema's own words, and the panel shows only what applies.
            if ($reported !== null && $dev('ALARM_GPIO_PIN') !== '-1' && $dev('ALARM_GPIO_PIN') !== null) {
                $holdMs = self::ruleInt($dev('ALARM_HOLD_MS'));
                $recordS = $relay['alarmRecordSeconds'];
                if ($recordS === null) {
                    $add($entry('ALARM_HOLD_MS < relay alarmRecordSeconds', 'unknown', null, $relaySilent));
                } elseif ($holdMs === null) {
                    $add($entry('ALARM_HOLD_MS < relay alarmRecordSeconds', 'unknown', null, 'the camera has no ALARM_HOLD_MS value'));
                } elseif ($holdMs >= $recordS * 1000) {
                    $add($entry('ALARM_HOLD_MS < relay alarmRecordSeconds', 'problem',
                        'ALARM_HOLD_MS (' . $holdMs . ') must stay below the relay\'s alarmRecordSeconds (' . $recordS . ' s = ' . $recordS * 1000 . ' ms) — while the alarm line stays active the camera re-sends it every ALARM_HOLD_MS, and a repeat that arrives after the recording has ended starts a second clip instead of extending the first'));
                } else {
                    $add($entry('ALARM_HOLD_MS < relay alarmRecordSeconds', 'ok'));
                }
            }
        }

        // ── the detector's own links ──
        if ($type === 'detector') {
            // The picture limit both sides hard-code (see linkedMaxJpegBytesProblem).
            $problem = self::linkedMaxJpegBytesProblem(self::DETECTOR_MAX_JPEG_BYTES, self::RELAY_MAX_JPEG_BYTES);
            $add($problem === null
                ? $entry('MAX_JPEG_BYTES = relay MAX_JPEG_BYTES', 'ok', null,
                    'both are compile-time limits (' . self::DETECTOR_MAX_JPEG_BYTES . ' bytes) — they can only drift between a detector and a relay built from different code')
                : $entry('MAX_JPEG_BYTES = relay MAX_JPEG_BYTES', 'problem', $problem));
        }

        return $rules;
    }

    // What the board really holds: what it reported, and for a setting it never stored (and so
    // never reported) its default — the value the firmware uses until something is stored, which
    // used to be fixed in the code. buildDeviceChange() and the linked rules share this view, so
    // "what the camera has" is decided once.
    private static function deviceHeldValues(array $schemaKeys, array $reported): array
    {
        $held = $reported;
        foreach ($schemaKeys as $k) {
            if (!array_key_exists($k['name'], $held) && isset($k['default']) && is_string($k['default'])) {
                $held[$k['name']] = $k['default'];
            }
        }
        return $held;
    }

    // Turns the submitted { SETTING: value } into the line to queue for the camera.
    //   $reported: what the camera says it holds ({ SETTING: text }, secrets masked).
    //   $rules: the rules over several settings that the device's schema carries (device_schema.php 'rules'),
    //           e.g. the detector's 'motionArea'; none for a recorder.
    //   -> ['ok' => true, 'line' => '...' ('' when nothing differs), 'changed' => [names]]
    //    | ['ok' => false, 'error' => ...]
    public static function buildDeviceChange(array $schemaKeys, array $gpios, array $reported, array $values, array $rules = []): array
    {
        $byName = [];
        foreach ($schemaKeys as $k) {
            $byName[$k['name']] = $k;
        }
        // What the board really holds (see deviceHeldValues): submitting a default's value is
        // therefore no change, and a setting with a default is never "missing".
        $held = self::deviceHeldValues($schemaKeys, $reported);
        $changes = [];
        foreach ($values as $name => $raw) {
            $name = (string) $name;
            if (!isset($byName[$name])) {
                return ['ok' => false, 'error' => 'unknown setting ' . $name];
            }
            $def = $byName[$name];
            // A locked key (or a secret/wifi) is refused as a CHANGE. But the
            // dashboard's settings page echoes back the board's reported state on
            // every form submit, including the values of locked settings, so a
            // value that matches what the board already has must be a no-op, not
            // an error — otherwise submitting any change would 400 as soon as the
            // page shows a locked field. This mirrors the camera side's
            // applyChangeLine() behaviour (review ARD-009 / test
            // a_locked_setting_given_with_its_current_value_is_just_ignored).
            //
            // secret and wifi are special: their normalizeDeviceValue() ALWAYS
            // returns ok:false (they cannot be normalised as values — the dashboard
            // sends '' to mean "keep the current one", never the masked display
            // form like 'net:********'). For these two kinds, fall back to the
            // strict unconditional reject (the original behaviour), so a wifi or
            // secret value the dashboard sent by mistake is still refused.
            if ($def['locked'] || in_array($def['kind'], ['secret', 'wifi'], true)) {
                if (in_array($def['kind'], ['secret', 'wifi'], true)) {
                    return ['ok' => false, 'error' => $name . ' can only be changed over the serial port (a wrong value would cut the camera off from the relay)'];
                }
                $n = self::normalizeDeviceValue($def, $gpios, (string) $raw);
                if (!$n['ok']) {
                    // A malformed value for a locked key still returns the "serial
                    // port" error, never the per-kind validation message — the latter
                    // would mislead the operator into thinking a valid value would
                    // be accepted, when in fact the key is locked regardless.
                    return ['ok' => false, 'error' => $name . ' can only be changed over the serial port (a wrong value would cut the camera off from the relay)'];
                }
                if (isset($held[$name]) && $held[$name] === $n['value']) {
                    continue;   // unchanged: silently ignore, like the camera does
                }
                return ['ok' => false, 'error' => $name . ' can only be changed over the serial port (a wrong value would cut the camera off from the relay)'];
            }
            $n = self::normalizeDeviceValue($def, $gpios, (string) $raw);
            if (!$n['ok']) {
                return $n;
            }
            if (isset($held[$name]) && $held[$name] === $n['value']) {
                continue;
            }
            $changes[$name] = $n['value'];
        }
        if (!$changes) {
            return ['ok' => true, 'line' => '', 'changed' => []];
        }
        // The camera must not be left needing a setting it does not have (the board checks this too).
        // But a setting the camera never reported — its firmware predates the setting, like a board
        // from before the JPEG_Q_* / SIZE_DROP keys — was already needed before this change: the
        // change did not cause it, and demanding a value would refuse EVERY change on such a board.
        // So only a setting that this change has just made needed (it was not needed with the values
        // the camera itself reported) is an error: switching a feature on must bring its companions,
        // exactly like the detector's MOTION_EMA pair (see isDeviceSettingRequired).
        $after = array_merge($held, $changes);
        foreach ($schemaKeys as $def) {
            if (isset($after[$def['name']])) {
                continue;
            }
            if (!self::isDeviceSettingRequired($def, $after)) {
                continue;
            }
            if (self::isDeviceSettingRequired($def, $held)) {
                continue;   // needed before the change as well: not this change's doing
            }
            return ['ok' => false, 'error' => $def['name'] . ' is needed too — it has no value yet'];
        }
        if (isset($rules['motionArea']) && is_array($rules['motionArea'])) {
            $problem = self::motionAreaError($after, $rules['motionArea']);
            if ($problem !== null) {
                return ['ok' => false, 'error' => $problem];
            }
        }
        $parts = [];
        foreach ($changes as $name => $value) {
            $parts[] = $name . '=' . self::escapeSettingValue($value);
        }
        return ['ok' => true, 'line' => implode(';', $parts), 'changed' => array_keys($changes)];
    }

    // ── Reboot / reset menus ──
    // The drop-down buttons that hard-reset parts of the system: one at the top of the dashboard
    // (scope 'system': the relay's servers, or everything) and one on every camera card (scope
    // 'camera': the camera board, its person detector, or both). The MAIN button of a menu runs its
    // default target; the other targets are in the list the arrow opens. The target names are what
    // the page sends to the server (reboot.php?target=<name>), so they are part of that contract.
    //
    // -> ['default' => target, 'mainLabel' => text, 'options' => [target => ['label' => ..., 'confirm' => ...], ...]]
    // The options are in the order they are listed. 'confirm' is what the user is asked before
    // anything is sent: a hard reset cannot be taken back, and it takes the part offline for a while.
    // A camera without a paired person detector has nothing to reset but the camera itself.
    public static function rebootMenu(string $scope, bool $hasDetector = true): array
    {
        if ($scope === 'system') {
            return [
                'default'   => 'all',
                'mainLabel' => 'REBOOT ALL',
                'options'   => [
                    'nodejs' => ['label' => 'REBOOT NODEJS ONLY',
                                 'confirm' => "Restart the relay's Node.js server?\n\nLive pictures and recording pause for a few seconds while it restarts."],
                    'php'    => ['label' => 'REBOOT PHP ONLY',
                                 'confirm' => "Restart the dashboard's PHP web server?\n\nThis page is unreachable for a few seconds while it restarts."],
                    'relay'  => ['label' => 'REBOOT RELAY (BOTH SERVERS)',
                                 'confirm' => "Restart BOTH the relay's Node.js server and the dashboard's PHP web server?\n\nLive pictures, recording and this page are unreachable for a short while."],
                    'all'    => ['label' => 'REBOOT and RESET ALL',
                                 'confirm' => "HARD RESET EVERYTHING?\n\nEvery camera and detector is reset, both servers restart and the Raspberry Pi itself reboots. Nothing is watched or recorded until it is all back, which takes a few minutes."],
                ],
            ];
        }
        if ($scope !== 'camera') {
            throw new InvalidArgumentException('unknown reboot menu scope: ' . $scope);
        }
        $options = [
            'camera' => ['label' => 'RESET CAMERA',
                         'confirm' => "Hard-reset this camera?\n\nIts picture is gone for about a minute while the board restarts."],
        ];
        if (!$hasDetector) {
            return ['default' => 'camera', 'mainLabel' => 'RESET', 'options' => $options];
        }
        $options['detector'] = ['label' => 'RESET DETECTOR',
                                'confirm' => "Hard-reset this camera's person detector?\n\nIt restarts and its alarm line is released for about 10 seconds."];
        $options['both']     = ['label' => 'RESET (BOTH)',
                                'confirm' => "Hard-reset this camera AND its person detector?\n\nBoth boards restart; the picture is gone for about a minute."];
        return ['default' => 'both', 'mainLabel' => 'RESET', 'options' => $options];
    }
}
