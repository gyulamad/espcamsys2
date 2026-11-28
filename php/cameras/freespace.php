<?php
// freespace.php — how much room is left on the relay's recording disk, for the file lists' header (#193):
// the ALL FILES page and every camera's FILES panel show it at the top of the list, so the operator sees
// the disk BEFORE the low-storage warning ever fires. The relay (server.js) owns the recordings and
// answers GET /storage; this asks it and passes on only what the browser needs.
//
// GET freespace.php -> { "known": true, "freeMB": 12345 }    the relay could read the disk
//                    or { "known": false, "freeMB": null }   the relay could not (or did not) say
//
// Cleaning the relay's answer lives in lib/Logic.php (CamLogic::sanitizeFreeSpace) so it can be unit
// tested — see tests/php/test_logic.php. Read-only, no state changes. This endpoint is independent of
// the low-storage warning (storage.php): that one needs the minimum-free-space setting to compare
// against and only speaks up when the disk is low; this one answers every time, whatever the minimum.
//
// A relay the page cannot reach stays a 502 (like storage.php): the lists' header keeps whatever it
// showed and says nothing — a number that cannot be read must not become an error box on a page whose
// actual job is the footage list.

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/cameras.php';
require_once __DIR__ . '/lib/Logic.php';
require_once __DIR__ . '/relay.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

if (empty($cameras)) {
    json_fail(404, 'No cameras configured');
}

// Every camera in config.php shares the same relay, so the first one's address is the relay's.
[$body] = relay_fetch(rtrim($cameras[0]['url'], '/') . '/storage', 'GET', 5, relay_read_headers($config));
if ($body === false) {
    json_fail(502, 'Could not reach relay');
}
echo json_encode(CamLogic::sanitizeFreeSpace(json_decode($body, true)));
