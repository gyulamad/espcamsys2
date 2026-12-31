<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/cameras.php';
require_once __DIR__ . '/lib/Logic.php';
require_once __DIR__ . '/lib/Layout.php';
require_once __DIR__ . '/relay.php';
$count = count($cameras);
// The site's address itself (https://host/) opens SIMPLE LIST; the dashboard is one click away in the navigation bar.
$landing = CamLogic::defaultPageRedirect(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH));
if ($landing !== null) {
    header('Location: ' . $landing, true, 302);
    exit;
}
$cols  = CamLogic::computeGridColumns($count);

// How many recordings each camera has, worked out NOW so the FILES buttons
// already show it in the page the browser receives — no waiting for a
// background request. Short timeout: the relay is on the local network, and
// if it's down the page must still appear promptly (just without numbers;
// the mux.php connection fills them in once it's reachable). See
// CamLogic::collectRecordingCounts() for exactly what is asked of the relay.
$readHeaders = relay_read_headers($config);
$recordingCounts = CamLogic::collectRecordingCounts($cameras, function (string $url) use ($readHeaders): ?string {
    [$body] = relay_fetch($url, 'GET', 2, $readHeaders);
    return $body === false ? null : $body;
});

// Whether the recording ON/OFF buttons can work: they need the relay's control
// key (see recording-switch.php). Without it they are shown disabled, saying why.
$switchConfigured = (string) ($config['relay_control_key'] ?? '') !== '';

// The numbers the buttons use (recording length, how long OFF lasts) are set on the SETTINGS
// page, not typed on this page — the dashboard only has buttons.
$recordSeconds    = CamLogic::recordSeconds($config);
$switchOffMinutes = CamLogic::switchOffMinutes($config);
$offFor           = $switchOffMinutes > 0 ? "for $switchOffMinutes min" : 'until switched ON';

// The detector's motion area rule (picture size, smallest side), generated from the firmware's own
// constants: the picture's rectangle below is clamped to it, so a dragged area is always one the
// detector accepts.
$areaRule = (require __DIR__ . '/lib/device_schema.php')['detector']['rules']['motionArea'];
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>ESP32-CAM Dashboard</title>
<?= CamLayout::faviconLinks() ?>
<link rel="stylesheet" href="fonts/fonts.css">
<style>
  :root {
    --bg:      #0b0e14;
    --surface: #111520;
    --border:  #1e2840;
    --border-light: #3c4d80;
    --accent:  #00e5ff;
    --accent2: #ff4f5e;
    --text:    #cdd8f0;
    --muted:   #4a5780;
    --seen:    #858c99;   /* footage already played or downloaded: a neutral gray, readable on the panel (about 5.5:1) */
    --mono:    'Share Tech Mono', monospace;
    --sans:    'Barlow', sans-serif;
    --radius:  6px;
    --shadow:  0 4px 32px rgba(0,0,0,.55);
    --cols:    <?= $cols ?>;
  }

  *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

  body {
    background: var(--bg);
    color: var(--text);
    font-family: var(--sans);
    font-weight: 300;
    min-height: 100vh;
    display: flex;
    flex-direction: column;
  }

  body::before {
    content: '';
    position: fixed; inset: 0;
    background: repeating-linear-gradient(
      0deg, transparent, transparent 3px,
      rgba(0,0,0,.08) 3px, rgba(0,0,0,.08) 4px
    );
    pointer-events: none;
    z-index: 9999;
  }

  /* ── Header ── */
  header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 18px 32px;
    border-bottom: 1px solid var(--border);
    background: var(--surface);
    gap: 16px;
    flex-wrap: wrap;
  }

  .logo { display: flex; align-items: center; gap: 14px; }

  .logo-icon {
    width: 36px; height: 36px;
    border: 2px solid var(--accent);
    border-radius: var(--radius);
    display: grid; place-items: center;
    font-size: 18px; color: var(--accent);
    box-shadow: 0 0 12px rgba(0,229,255,.25);
  }

  .logo h1 {
    font-family: var(--mono);
    font-size: 1.1rem;
    letter-spacing: .12em;
    color: var(--accent);
    text-shadow: 0 0 16px rgba(0,229,255,.4);
  }

  .logo p { font-size: .72rem; color: var(--muted); letter-spacing: .08em; text-transform: uppercase; }

  .header-meta { display: flex; align-items: center; gap: 24px; }

  .badge {
    font-family: var(--mono); font-size: .7rem;
    padding: 4px 10px; border-radius: 20px;
    border: 1px solid var(--border); color: var(--muted);
    letter-spacing: .06em;
  }
  .badge.online { border-color: #1a4d3a; color: #2dd67b; background: rgba(45,214,123,.07); }

  #clock { font-family: var(--mono); font-size: .85rem; color: var(--muted); letter-spacing: .1em; }

  .controls { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }

  .btn {
    font-family: var(--mono); font-size: .7rem;
    padding: 6px 12px; border-radius: var(--radius);
    border: 1px solid var(--border-light);
    background: transparent; color: var(--text);
    cursor: pointer; letter-spacing: .06em; transition: all .2s;
  }
  .btn:hover, .btn.active { border-color: var(--accent); color: var(--accent); box-shadow: 0 0 8px rgba(0,229,255,.2); }
  .btn:disabled { opacity: .5; cursor: default; }
  a.btn { text-decoration: none; display: inline-block; }
  .btn.recording {
    border-color: var(--accent2); color: var(--accent2);
    box-shadow: 0 0 8px rgba(255,79,94,.3);
    animation: blink 1.4s ease-in-out infinite;
  }

  .record-controls { display: flex; align-items: center; gap: 6px; }

  /* Recording ON/OFF switch — in the header (all cameras) and on each camera card */
  .switch-controls { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
  .switch-controls .lbl { font-family: var(--mono); font-size: .62rem; color: var(--muted); }
  .switch-controls .lbl.title { color: var(--text); }
  .switch-pill {
    font-family: var(--mono); font-size: .62rem; padding: 2px 8px; border-radius: 20px;
    border: 1px solid var(--border); color: var(--muted); white-space: nowrap;
  }
  .switch-pill.on  { color: var(--accent); border-color: rgba(0,229,255,.35); }
  .switch-pill.off { color: #ffb74d; border-color: #6b4a14; }
  .cam-btn.switched-off { opacity: .45; }

  /* Reboot / reset drop-down (CamLayout::rebootMenu): a split button — the main action plus an arrow
     that opens the list of every target. In the header (.btn) and on each camera card (.cam-btn).
     Its result message is a toast popup now (js/toast.js), not a note printed next to the button. */
  .reboot-menu { display: inline-flex; align-items: center; gap: 6px; flex-wrap: wrap; }
  .reboot-split { position: relative; display: inline-flex; }
  .reboot-menu .danger { border-color: #7a2e3a; color: var(--accent2); }
  .reboot-menu .danger:hover:not(:disabled),
  .reboot-menu .reboot-caret[aria-expanded="true"] {
    border-color: var(--accent2); color: var(--accent2);
    box-shadow: 0 0 8px rgba(255,79,94,.25); position: relative; z-index: 1;
  }
  .reboot-menu .reboot-main  { border-top-right-radius: 0; border-bottom-right-radius: 0; }
  .reboot-menu .reboot-caret { border-top-left-radius: 0; border-bottom-left-radius: 0; margin-left: -1px; padding-left: 7px; padding-right: 7px; }
  .reboot-list {
    position: absolute; top: calc(100% + 4px); left: 0; z-index: 50; min-width: 100%;
    display: flex; flex-direction: column;
    background: var(--surface); border: 1px solid var(--border-light); border-radius: var(--radius);
    box-shadow: var(--shadow); padding: 4px;
  }
  .reboot-list[hidden] { display: none; }
  .reboot-list.align-right { left: auto; right: 0; }   /* set by the page when the list would stick out of its card / the window */
  .reboot-item {
    font-family: var(--mono); font-size: .68rem; letter-spacing: .04em; text-align: left; white-space: nowrap;
    padding: 7px 10px; border: 0; border-radius: 3px; background: transparent; color: var(--text); cursor: pointer;
  }
  .reboot-item:hover, .reboot-item:focus-visible { background: rgba(255,79,94,.12); color: var(--accent2); outline: none; }
  .reboot-item:disabled { opacity: .5; cursor: default; }
  .reboot-item.default::after { content: '  · default'; color: var(--muted); }

  /* ── Main grid ── */
  main { flex: 1; padding: 24px 32px; }

  .grid {
    display: grid;
    grid-template-columns: repeat(var(--cols), 1fr);
    gap: 20px;
    /* Cards keep their own height: opening a long file list on one camera
       must not stretch the cards beside it in the same row. */
    align-items: start;
  }

  /* ── Camera card ── */
  .cam-card {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: var(--radius);
    overflow: hidden;
    display: flex; flex-direction: column;
    box-shadow: var(--shadow);
    transition: border-color .2s, box-shadow .2s;
    animation: fadeIn .4s ease both;
  }
  .cam-card:hover {
    border-color: rgba(0,229,255,.3);
    box-shadow: var(--shadow), 0 0 20px rgba(0,229,255,.08);
  }

  @keyframes fadeIn {
    from { opacity: 0; transform: translateY(8px); }
    to   { opacity: 1; transform: translateY(0); }
  }
  .cam-card:nth-child(1){animation-delay:.05s}
  .cam-card:nth-child(2){animation-delay:.10s}
  .cam-card:nth-child(3){animation-delay:.15s}
  .cam-card:nth-child(4){animation-delay:.20s}
  .cam-card:nth-child(5){animation-delay:.25s}
  .cam-card:nth-child(6){animation-delay:.30s}

  .cam-header {
    display: flex; align-items: center; justify-content: space-between;
    padding: 10px 14px; border-bottom: 1px solid var(--border);
    background: rgba(0,0,0,.2); gap: 10px; flex-wrap: wrap;
  }

  .cam-title {
    display: flex; align-items: center; gap: 8px;
    font-size: .82rem; font-weight: 500;
    letter-spacing: .05em; text-transform: uppercase; color: var(--text);
  }

  a.cam-btn { text-decoration: none; display: inline-block; }
  .cam-actions { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }

  <?= CamLayout::recordingsListStyle() ?>
  .cam-btn.recording {
    border-color: var(--accent2); color: var(--accent2);
    box-shadow: 0 0 6px rgba(255,79,94,.3);
    animation: blink 1.4s ease-in-out infinite;
  }

  /* Per-camera record controls */
  .cam-record-row {
    display: flex; align-items: center; gap: 6px; flex-wrap: wrap;
    padding: 6px 14px; border-top: 1px solid var(--border);
    background: rgba(0,0,0,.15);
  }

  .rec-dot {
    width: 7px; height: 7px; border-radius: 50%;
    background: var(--accent2); box-shadow: 0 0 6px var(--accent2);
    animation: blink 1.4s ease-in-out infinite; flex-shrink: 0;
  }
  @keyframes blink { 0%,100%{opacity:1} 50%{opacity:.25} }

  /* Recording-in-progress pill, separate from the LIVE/ERROR status pill */
  .rec-pill {
    font-family: var(--mono); font-size: .62rem;
    padding: 2px 7px; border-radius: 20px;
    border: 1px solid #4d1a1a; color: var(--accent2);
    white-space: nowrap; display: none;
  }
  .rec-pill.active { display: inline-block; animation: blink 1.4s ease-in-out infinite; }

  /* ── Stream image ── */
  .cam-stream-wrap {
    position: relative;
    width: 100%;
    background: #060810;
    aspect-ratio: 4/3;
    overflow: hidden;
    display: flex; align-items: center; justify-content: center;
  }


  <?= CamLayout::recordingFrameStyle() ?>

  /* A camera that is not connected keeps its last picture on the relay: a dark, see-through cover (js/camera-offline.js) says so. */
  <?= CamLayout::offlineCoverStyle() ?>

  /* The picture is a link to the camera's simple view (where a click on it goes full screen). */
  .cam-stream-wrap a.stream-link { display: block; width: 100%; height: 100%; }

  .cam-stream-wrap img.stream {
    width: 100%;
    height: 100%;
    object-fit: contain;
    display: block;
    cursor: pointer;
  }

  /* Offline / error overlay */
  .cam-overlay {
    position: absolute; inset: 0;
    display: none;
    flex-direction: column; align-items: center; justify-content: center;
    background: rgba(6,8,16,.93);
    gap: 10px; color: var(--muted);
    font-family: var(--mono); font-size: .8rem; letter-spacing: .08em;
  }
  .cam-overlay.visible { display: flex; }
  .cam-overlay .x { font-size: 2rem; color: var(--accent2); }

  /* Spinner shown while connecting */
  .spinner {
    width: 28px; height: 28px;
    border: 2px solid var(--border);
    border-top-color: var(--accent);
    border-radius: 50%;
    animation: spin .8s linear infinite;
  }
  @keyframes spin { to { transform: rotate(360deg); } }

  /* ── Person detector row: what the detector sees + the numbers behind its alarm line ── */
  .det-row {
    display: flex; gap: 14px; align-items: flex-start; flex-wrap: wrap;
    padding: 10px 14px; border-top: 1px solid var(--border);
    background: rgba(0,0,0,.15);
  }
  .det-pic { position: relative; flex: 0 0 auto; width: 192px; height: 192px; background: #000; border: 1px solid var(--border); }
  .det-pic img { width: 100%; height: 100%; display: block; image-rendering: pixelated; object-fit: contain; }
  /* The motion map (#169, MOTION_MAP): the detector's motion raster painted over its picture - every
     cell that moved, coloured green → yellow → red by how strongly it moved, and painted as solid as
     it moved (#276: the transparency IS the motion - a hard-hit cell is nearly opaque, a barely-moving
     one almost invisible). The canvas is the picture's own 96x96 raster scaled up, so each cell lands
     exactly on the picture; clicks pass through (the motion area stays draggable). */
  .det-map { position: absolute; left: 0; top: 0; width: 100%; height: 100%; image-rendering: pixelated; pointer-events: none; }
  .det-map[hidden] { display: none; }
  .det-row.offline .det-map { display: none; }
  /* The motion area: the part of the picture watched for motion. Drag it to move it, its edges and corners
     to resize it; what lies outside is dimmed. The handles sit INSIDE the rectangle so the picture's own
     edge never clips them. */
  .det-pic { overflow: hidden; }
  .det-area { position: absolute; border: 1px dashed var(--accent); box-shadow: 0 0 0 400px rgba(0,0,0,.4); cursor: move; touch-action: none; user-select: none; }
  .det-area[hidden] { display: none; }
  .det-area.pending { border-color: #fff; border-style: solid; }
  .det-row.offline .det-area { display: none; }
  .det-area .h { position: absolute; touch-action: none; }
  .det-area .h-n, .det-area .h-s { left: 8px; right: 8px; height: 6px; cursor: ns-resize; }
  .det-area .h-e, .det-area .h-w { top: 8px; bottom: 8px; width: 6px; cursor: ew-resize; }
  .det-area .h-n { top: 0; } .det-area .h-s { bottom: 0; } .det-area .h-e { right: 0; } .det-area .h-w { left: 0; }
  .det-area .h-nw, .det-area .h-ne, .det-area .h-sw, .det-area .h-se { width: 9px; height: 9px; background: var(--accent); opacity: .85; }
  .det-area .h-nw { top: 0; left: 0; cursor: nwse-resize; } .det-area .h-se { bottom: 0; right: 0; cursor: nwse-resize; }
  .det-area .h-ne { top: 0; right: 0; cursor: nesw-resize; } .det-area .h-sw { bottom: 0; left: 0; cursor: nesw-resize; }
  .det-pic .det-off {
    position: absolute; inset: 0; display: none; flex-direction: column; align-items: center; justify-content: center; gap: 8px;
    padding: 10px; overflow-y: auto; text-align: center;
    background: rgba(6,8,16,.85); color: var(--muted); font-family: var(--mono); font-size: .7rem; letter-spacing: .08em;
  }
  .det-pic .det-off .det-off-why { font-size: .55rem; letter-spacing: 0; line-height: 1.35; }
  .det-row.offline .det-off { display: flex; }
  .det-row.stale .det-vals { opacity: .45; }  /* the numbers are the last ones received, not live */
  .det-vals { flex: 1 1 200px; min-width: 200px; display: flex; flex-direction: column; gap: 7px; font-family: var(--mono); font-size: .65rem; }
  .det-line { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
  .det-line .k { color: var(--muted); letter-spacing: .06em; }
  .det-line .v { color: var(--text); text-align: right; }
  .det-bar { position: relative; height: 8px; background: #060810; border: 1px solid var(--border); border-radius: 2px; }
  .det-bar .fill { position: absolute; left: 0; top: 0; bottom: 0; width: 0; background: var(--accent); opacity: .75; }
  .det-bar .fill.hit { background: #2dd67b; }
  .det-bar .fill.warn { background: #f0a500; }
  .det-bar .mark { position: absolute; top: -3px; bottom: -3px; width: 2px; background: var(--accent2); }
  .det-bar .mark.soft { background: #f0a500; }
  /* The threshold sticks can be dragged (see the drag code below); the ::before is a wider grab area. */
  .det-bar .mark { cursor: ew-resize; touch-action: none; }
  .det-bar .mark::before { content: ''; position: absolute; top: -4px; bottom: -4px; left: -6px; right: -6px; }
  .det-bar .mark.pending { box-shadow: 0 0 0 1px #fff, 0 0 6px 1px rgba(255,255,255,.6); }
  .det-bar .mark.dragging { box-shadow: 0 0 0 1px #fff, 0 0 8px 2px rgba(255,255,255,.8); }
  .det-apply { display: none; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; border: 1px dashed #f0a500; border-radius: 4px; padding: 5px 8px; color: #f0a500; }
  .det-apply .det-apply-btns { display: flex; gap: 6px; }
  .det-sub { color: var(--muted); font-size: .58rem; }
  .det-chip { padding: 2px 8px; border-radius: 20px; border: 1px solid var(--border); color: var(--muted); white-space: nowrap; }
  .det-chip.active { color: #2dd67b; border-color: #1a4d3a; }
  .det-chip.still  { color: #f0a500; border-color: #4d3a00; }
  .det-chip.dark   { color: var(--accent2); border-color: #4d1a1a; }
  .det-chip.high   { color: var(--accent2); border-color: var(--accent2); box-shadow: 0 0 6px rgba(255,79,94,.35); }
  .det-chip.low    { color: #2dd67b; border-color: #1a4d3a; }

  /* The ALARM CHAIN line (js/alarm-chain.js): can the detector's alarm pin start a recording at all. */
  .det-sub.alarmchain.ok      { color: #2dd67b; }
  .det-sub.alarmchain.off     { color: #f0a500; }
  .det-sub.alarmchain.broken  { color: var(--accent2); }
  .det-sub.alarmchain.unknown { color: var(--muted); }

  /* The Wi-Fi chip of a camera and of a detector (js/wifi-info.js): signal bars, network, strength. */
  .wifi-chip { display: inline-flex; align-items: center; gap: 6px; max-width: 100%; min-width: 0; font-family: var(--mono); font-size: .65rem; letter-spacing: 0; text-transform: none; color: var(--muted); }
  .wifi-chip[hidden] { display: none; }
  .cam-wifi { display: flex; padding: 5px 14px; border-bottom: 1px solid var(--border); }
  .cam-device { padding: 5px 14px; border-bottom: 1px solid var(--border); font-family: var(--mono); font-size: .65rem; color: var(--muted); overflow-wrap: anywhere; }
  .cam-device[hidden] { display: none; }
  .wifi-chip .wifi-text { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .wifi-bars { display: inline-flex; align-items: flex-end; gap: 2px; height: 11px; flex: none; }
  .wifi-bars i { display: block; width: 3px; background: var(--border-light); opacity: .45; border-radius: 1px; }
  .wifi-bars i:nth-child(1) { height: 25%; } .wifi-bars i:nth-child(2) { height: 50%; }
  .wifi-bars i:nth-child(3) { height: 75%; } .wifi-bars i:nth-child(4) { height: 100%; }
  .wifi-chip[data-level="4"], .wifi-chip[data-level="3"] { color: #2dd67b; }
  .wifi-chip[data-level="2"] { color: #f0a500; }
  .wifi-chip[data-level="1"], .wifi-chip[data-level="0"] { color: var(--accent2); }
  .wifi-chip[data-level="4"] .wifi-bars i, .wifi-chip[data-level="3"] .wifi-bars i:nth-child(-n+3),
  .wifi-chip[data-level="2"] .wifi-bars i:nth-child(-n+2), .wifi-chip[data-level="1"] .wifi-bars i:nth-child(1),
  .wifi-chip[data-level="0"] .wifi-bars i:nth-child(1) { background: currentColor; opacity: 1; }

  .cam-footer {
    padding: 7px 14px; border-top: 1px solid var(--border);
    background: rgba(0,0,0,.15);
    font-family: var(--mono); font-size: .65rem; color: var(--muted);
    display: flex; align-items: center; justify-content: space-between; gap: 8px;
    overflow: hidden;
  }
  .cam-footer span { white-space: nowrap; }

  /* status pill */
  .status-pill {
    font-family: var(--mono); font-size: .62rem;
    padding: 2px 7px; border-radius: 20px;
    border: 1px solid var(--border);
    white-space: nowrap;
  }
  .status-pill.connecting { color: #f0a500; border-color: #4d3a00; }
  .status-pill.live       { color: #2dd67b; border-color: #1a4d3a; }
  .status-pill.error      { color: var(--accent2); border-color: #4d1a1a; }
  .status-pill.hidden     { color: var(--muted); }

  /* ── Footer ── */
  footer {
    padding: 12px 32px; border-top: 1px solid var(--border);
    background: var(--surface);
    display: flex; align-items: center; justify-content: space-between;
    font-family: var(--mono); font-size: .65rem;
    color: var(--muted); letter-spacing: .07em;
    flex-wrap: wrap; gap: 8px;
  }

  @media (max-width: 900px) {
    :root { --cols: 1; }
    header, main, footer { padding-left: 18px; padding-right: 18px; }
  }
  @media (max-width: 600px) { .header-meta { display: none; } }
  <?= CamLayout::navBarStyle() ?>
  <?= CamLayout::busyStyle() ?>
</style>
</head>
<body>
<?= CamLayout::navBar('dashboard', $config) ?>
<header>
  <div class="logo">
    <div class="logo-icon">📷</div>
    <div>
      <h1>ESP32-CAM DASHBOARD</h1>
      <p>Raspberry Pi · Tor-safe proxy</p>
    </div>
  </div>

  <div class="header-meta">
    <span class="badge online">● LIVE</span>
    <span class="badge"><?= $count ?> CAMERA<?= $count !== 1 ? 'S' : '' ?></span>
    <span id="clock">--:--:--</span>
  </div>

  <div class="controls">
    <button class="btn" onclick="reloadAll()">↺ RELOAD ALL</button>
    <a class="btn" id="btn-settings" href="settings-page.php"<?= CamLayout::pageLoadAttr() ?>
       title="Settings of the whole system: recording lengths, relay, keys, pre-roll, log, alarm, dashboard login">⚙ SETTINGS</a>
    <span class="record-controls">
      <button class="btn" id="btn-record-all" onclick="CamBusy.run(this, () => recordAll())"
              title="Record every camera for <?= $recordSeconds ?> s (set on the SETTINGS page). Press again mid-recording to extend it by that many seconds from now">⏺ RECORD ALL</button>
      <button class="btn danger" id="btn-stop-all" onclick="CamBusy.run(this, () => stopRecordAll())" style="display:none;">⏹ STOP ALL</button>
    </span>
    <span class="switch-controls" id="switch-all"
          title="Switch recording OFF while people are on site, so nothing is recorded for no reason. Applies to every camera the relay currently knows; each camera can then be changed on its own.">
      <span class="lbl title">⏻ RECORDING:</span>
      <span class="switch-pill" id="switch-all-pill">…</span>
      <button class="btn danger" id="btn-switch-all-off" onclick="CamBusy.run(this, () => switchRecording('all', null, 'off'))"
              title="Switch recording OFF for every camera <?= $offFor ?> (set on the SETTINGS page)">⏻ ALL OFF</button>
      <button class="btn" id="btn-switch-all-on" onclick="CamBusy.run(this, () => switchRecording('all', null, 'on'))"
              title="Switch recording back ON for every camera">⏻ ALL ON</button>
    </span>
    <?= CamLayout::rebootMenu(CamLogic::rebootMenu('system'), 'btn') ?>
  </div>
</header>

<main>
  <div class="grid" id="grid">
    <?php foreach ($cameras as $i => $cam):
      $camId    = htmlspecialchars($cam['id']);
      $camName  = htmlspecialchars($cam['name']);
    ?>
    <div class="cam-card" id="card-<?= $camId ?>">

      <div class="cam-header">
        <div class="cam-title">
          <span><?= htmlspecialchars($cam['icon']) ?></span>
          <?= $camName ?>
        </div>
        <div class="cam-actions">
          <span class="rec-dot"></span>
          <span class="status-pill connecting" id="pill-<?= $camId ?>">CONNECTING</span>
          <span class="rec-pill" id="recpill-<?= $camId ?>"></span>
          <button data-cam="<?= $camId ?>" class="cam-btn" onclick="reloadStream(this.dataset.cam)">↺ RELOAD</button>
          <a class="cam-btn" id="settings-<?= $camId ?>" href="camera-settings-page.php?cam=<?= urlencode($cam['id']) ?>"<?= CamLayout::pageLoadAttr() ?>
             title="Settings of this camera: name, icon and everything stored in the board">⚙ SETTINGS</a>
          <?= CamLayout::rebootMenu(CamLogic::rebootMenu('camera', CamLogic::detectorIdOf($cam) !== null), 'cam-btn', $cam['id']) ?>
          <button data-cam="<?= $camId ?>" class="cam-btn danger" id="hide-<?= $camId ?>"
                  onclick="toggleHide(this.dataset.cam)">✕ HIDE</button>
        </div>
      </div>

      <!-- The Wi-Fi network this camera is on and its signal strength (js/wifi-info.js); hidden until the relay has a reading. -->
      <span class="wifi-chip cam-wifi" id="wifi-<?= $camId ?>" hidden></span>

      <!-- The rest of what the relay knows about the camera's board (js/device-info.js): its address, how long it has been
           connected and running, its free memory and its firmware, like the detector's line below. Hidden until there is something. -->
      <div class="cam-device" id="dev-<?= $camId ?>" hidden></div>

      <!-- Recording + its file list live together: start/stop a recording,
           browse and download what's already been saved, all in one place. -->
      <div class="cam-record-row">
        <button data-cam="<?= $camId ?>" class="cam-btn" id="rec-btn-<?= $camId ?>"
                title="Record this camera for <?= $recordSeconds ?> s (set on the SETTINGS page). Press again mid-recording to extend it"
                onclick="CamBusy.run(this, () => recordOne(this.dataset.cam))">⏺ RECORD</button>
        <button data-cam="<?= $camId ?>" class="cam-btn danger" id="stop-btn-<?= $camId ?>" style="display:none;"
                onclick="CamBusy.run(this, () => stopOne(this.dataset.cam))">⏹ STOP</button>
        <button data-cam="<?= $camId ?>" class="cam-btn" id="files-btn-<?= $camId ?>"
                title="Saved recordings for this camera — click to open the list"
                onclick="CamBusy.run(this, () => toggleRecordingsPanel(this.dataset.cam))"><?= CamLogic::formatFilesButtonLabel($recordingCounts[$cam['id']] ?? null) ?></button>
      </div>

      <div class="cam-record-row cam-switch-row">
        <span class="switch-pill" id="sw-pill-<?= $camId ?>">…</span>
        <button data-cam="<?= $camId ?>" class="cam-btn danger" id="sw-off-<?= $camId ?>"
                title="Switch recording OFF for this camera only, <?= $offFor ?> (set on the SETTINGS page)"
                onclick="CamBusy.run(this, () => switchRecording('camera', this.dataset.cam, 'off'))">⏻ OFF</button>
        <button data-cam="<?= $camId ?>" class="cam-btn" id="sw-on-<?= $camId ?>"
                title="Switch recording back ON for this camera"
                onclick="CamBusy.run(this, () => switchRecording('camera', this.dataset.cam, 'on'))">⏻ ON</button>
      </div>

      <div class="files-panel" id="files-<?= $camId ?>"></div>

      <div class="cam-stream-wrap rec-frame" id="wrap-<?= $camId ?>">

        <!-- Offline cover: dims the last picture of a camera that is not connected (js/camera-offline.js).
             Before the overlay below, so that one (connecting, error, paused) is on top when both show. -->
        <?= CamLayout::offlineCover('offline-' . $cam['id']) ?>

        <!-- Connecting spinner (visible until image loads) -->
        <div class="cam-overlay visible" id="overlay-<?= $camId ?>">
          <div class="spinner"></div>
          <span>CONNECTING…</span>
        </div>

        <!-- The picture has no src: js/mux-pictures.js paints each picture that arrives on the one mux.php connection. -->
        <a class="stream-link" href="<?= htmlspecialchars(CamLayout::simpleViewUrl($cam['id'])) ?>"<?= CamLayout::pageLoadAttr() ?>
           title="Click to open this camera in the simple view">
          <img data-cam="<?= $camId ?>"
            class="stream"
            id="img-<?= $camId ?>"
            alt="<?= $camName ?>"
            onload="onStreamLoad(this.dataset.cam)"
            onerror="onStreamError(this.dataset.cam)"
          >
        </a>

      </div>

      <?php if (CamLogic::detectorIdOf($cam) !== null): ?>
      <!-- The paired person detector: its 96x96 picture (what the model sees) and the numbers behind
           its alarm line, to aim it and tune its thresholds (DARK_THRESH, MOTION_THRESH, DETECT_THRESH...)
           with visual confirmation. Filled in from the readings pushed on the mux.php connection. -->
      <div class="det-row offline" id="det-<?= $camId ?>" data-cam="<?= $camId ?>">
        <div class="det-pic">
          <img data-cam="<?= $camId ?>" id="detimg-<?= $camId ?>" alt="person detector view of <?= $camName ?>">
          <canvas class="det-map" id="detmap-<?= $camId ?>" width="<?= (int) $areaRule['frame'] ?>" height="<?= (int) $areaRule['frame'] ?>" hidden title="Motion map (MOTION_MAP): every raster cell that moved is painted over the picture, green = a little, red = a lot, and the stronger the motion the more solid the colour."></canvas>
          <div class="det-area" id="detarea-<?= $camId ?>" data-cam="<?= $camId ?>" hidden title="Motion area: only motion inside this rectangle counts. Drag it to move it, drag an edge or corner to resize it, then APPLY.">
            <?php foreach (['n', 'ne', 'e', 'se', 's', 'sw', 'w', 'nw'] as $h): ?><span class="h h-<?= $h ?>" data-h="<?= $h ?>"></span><?php endforeach; ?>
          </div>
          <div class="det-off" id="detoff-<?= $camId ?>"><div class="det-off-title" id="dettitle-<?= $camId ?>">DETECTOR OFFLINE</div><div class="det-off-why" id="detwhy-<?= $camId ?>"></div></div>
        </div>
        <div class="det-vals">
          <div class="det-line"><span class="k">DETECTOR</span><span class="det-chip" id="detgate-<?= $camId ?>">…</span><button type="button" class="cam-btn" id="detwatch-<?= $camId ?>" data-cam="<?= $camId ?>" hidden onclick="CamBusy.run(this, () => toggleDetectorWatch(this.dataset.cam))"></button><a class="cam-btn" id="detcalib-<?= $camId ?>" href="camera-settings-page.php?cam=<?= urlencode($cam['id']) ?>&amp;type=detector" title="This detector's settings and calibration: DARK_THRESH, MOTION_THRESH, DETECT_THRESH, CLEAR_THRESH ... from the browser">⚙ CALIBRATE</a></div>
          <div class="det-line" id="detwifirow-<?= $camId ?>" hidden><span class="k">WI-FI</span><span class="wifi-chip" id="detwifi-<?= $camId ?>" hidden></span></div>
          <div>
            <div class="det-line"><span class="k">BRIGHTNESS</span><span class="v" id="detbright-<?= $camId ?>">–</span></div>
            <div class="det-bar"><div class="fill" id="detbrightbar-<?= $camId ?>"></div><div class="mark" id="detbrightmark-<?= $camId ?>" style="display:none"></div></div>
            <div class="det-sub" id="detbrightsub-<?= $camId ?>"></div>
          </div>
          <div>
            <div class="det-line"><span class="k">MOTION</span><span class="v" id="detmotion-<?= $camId ?>">–</span></div>
            <div class="det-bar"><div class="fill" id="detmotionbar-<?= $camId ?>"></div><div class="mark" id="detmotionmark-<?= $camId ?>" style="display:none"></div></div>
            <div class="det-sub" id="detmotionsub-<?= $camId ?>"></div>
            <div class="det-sub" id="detmotionmap-<?= $camId ?>"></div>
          </div>
          <div>
            <div class="det-line"><span class="k">HUMAN</span><span class="v" id="detperson-<?= $camId ?>">–</span></div>
            <div class="det-bar"><div class="fill" id="detpersonbar-<?= $camId ?>"></div><div class="mark" id="detpersondetect-<?= $camId ?>" style="display:none"></div><div class="mark soft" id="detpersonclear-<?= $camId ?>" style="display:none"></div></div>
            <div class="det-sub" id="detpersonsub-<?= $camId ?>"></div>
          </div>
          <div class="det-apply" id="detapply-<?= $camId ?>"><span id="detapplytxt-<?= $camId ?>"></span><span class="det-apply-btns"><button data-cam="<?= $camId ?>" type="button" class="cam-btn" id="detapplybtn-<?= $camId ?>" onclick="CamBusy.run(this, () => applyDetectorThresholds(this.dataset.cam))" title="Send the moved thresholds to the detector (it stores them and restarts)">APPLY</button><button data-cam="<?= $camId ?>" type="button" class="cam-btn" onclick="resetDetectorThresholds(this.dataset.cam)" title="Forget the moved thresholds">RESET</button></span></div>
          <div class="det-line"><span class="k" id="detpinlabel-<?= $camId ?>">ALARM PIN</span><span class="det-chip" id="detpin-<?= $camId ?>">–</span></div>
          <div class="det-sub alarmchain" id="detchainsub-<?= $camId ?>"></div>
          <div class="det-sub" id="detinfo-<?= $camId ?>"></div>
        </div>
      </div>
      <?php endif; ?>

      <div class="cam-footer">
        <span>PROXY → mux.php</span>
        <span>CAM <?= str_pad($i + 1, 2, '0', STR_PAD_LEFT) ?></span>
      </div>

    </div>
    <?php endforeach; ?>
  </div>
</main>

<footer>
  <span>ESP32-CAM DASHBOARD · <?= date('Y') ?> · PHP MUX PROXY</span>
  <span id="footer-time"></span>
</footer>

<script src="js/busy.js"></script>
<?= CamLayout::recordingsListScript(CamLogic::timezoneSetting($config)) ?>
<script src="js/toast.js"></script>
<script src="js/screen-keeper.js"></script>
<script>if (window.CamScreenKeeper) CamScreenKeeper.create().keepAwake();   // live pictures: the device screen must not go dark</script>
<script src="js/mux-codec.js"></script>
<script src="js/mux-client.js"></script>
<script src="js/mux-pictures.js"></script>
<script src="js/alarm-sounds.js"></script>
<script src="js/wifi-info.js"></script>
<script src="js/camera-offline.js"></script>
<script src="js/alarm-chain.js"></script>
<script src="js/device-info.js"></script>
<script src="js/stable-text.js"></script>
<script src="js/switch-status.js"></script>
<script>
  // ── Clock ──
  function tick() {
    const t = new Date();
    document.getElementById('clock').textContent = t.toLocaleTimeString('en-GB', {hour12:false});
    document.getElementById('footer-time').textContent = t.toLocaleString('en-GB');
  }
  tick(); setInterval(tick, 1000);

  function getAllCameraIds() {
    return [...document.querySelectorAll('.cam-card')].map(el => el.id.replace('card-', ''));
  }

  // ── F-35: the page must not move when a value changes ──
  // The pills and buttons below sit in rows that wrap on a phone (flex-wrap), so a text whose WIDTH changes
  // (LIVE -> CONNECTING, "9 s" left -> "59 s" left) can move where those rows break their lines and hop the
  // whole page. Each of them reserves, once, the room of its widest wording (js/stable-text.js). The two
  // countdowns whose widest wording depends on what the relay reports reserve when that arrives:
  // reserveSwitchPill (the recording switch, on applySwitchState) and the REC pill (beginRecordCountdown).
  function reserveStatusRows() {
    const stable = window.CamStableText;
    if (!stable) return;   // the page works without the helper: only the jumps are left
    const ids = getAllCameraIds();
    const n = ids.length;
    for (const id of ids) {
      stable.reserve(document.getElementById('pill-' + id), ['CONNECTING', 'LIVE', 'ERROR', 'HIDDEN']);
      stable.reserve(document.getElementById('hide-' + id), ['✕ HIDE', '▶ SHOW']);
      // the recordings count the relay reports is unbounded: reserved for four digits, whatever it does
      stable.reserve(document.getElementById('files-btn-' + id), ['📼 FILES', '📼 FILES (9999)']);
    }
    stable.reserve(document.getElementById('switch-all-pill'), ['ALL ON', 'ALL OFF', `${n} of ${n} OFF`]);
  }
  reserveStatusRows();

  // ── Which preloader a camera's card shows ──
  // A card can have two: the stream overlay below (CONNECTING… / STREAM ERROR / FEED PAUSED) and the relay's
  // offline cover with its "Reconnecting…" note (js/camera-offline.js, shown from the pushed status map). Both at once
  // was the F-25 bug: an offline camera never sends the picture that would end the CONNECTING… spinner, so the two
  // preloaders stacked. CamOffline.preloaderFor() is the one rule; these two maps are its inputs, and every writer
  // of either layer goes through setStreamState / setKnownOffline, so the rule is applied wherever a state changes.
  // <stream-preloader-source>
  const streamStates = {};       // camera id -> what the stream overlay shows: 'connecting' | 'live' | 'error' | 'paused'
  const knownOfflineCams = {};   // camera id -> whether the relay's last status push said the camera is not connected

  // Applies the rule to one camera's two layers: the cover shows alone while the relay says the camera is offline
  // (but not when the user paused that feed, which would hide the overlay's RESTORE button), the stream overlay
  // shows alone otherwise while it has something to say, and neither shows while the picture is live.
  function syncPreloaders(id) {
    const verdict = CamOffline.preloaderFor(knownOfflineCams[id] === true, streamStates[id]);
    const cover = document.getElementById('offline-' + id);
    if (cover) cover.hidden = verdict !== 'cover';
    const overlay = document.getElementById('overlay-' + id);
    if (overlay) overlay.classList.toggle('visible', verdict === 'overlay');
  }

  function setStreamState(id, state) {
    streamStates[id] = state;
    syncPreloaders(id);
  }

  // `offline` is what CamOffline.render() made of the last status push (only a plain online: false counts).
  function setKnownOffline(id, offline) {
    knownOfflineCams[id] = offline === true;
    syncPreloaders(id);
  }
  // </stream-preloader-source>

  // ── Stream state callbacks ──
  // Called for every picture the mux paints on a camera's <img> (onload) and when the connection goes down (onDown below).
  function onStreamLoad(id) {
    setStatus(id, 'live', 'LIVE');
    hideOverlay(id);
    setStreamState(id, 'live');
  }

  function onStreamError(id) {
    setStatus(id, 'error', 'ERROR');
    showOverlay(id, '✕', 'STREAM ERROR', true);
    setStreamState(id, 'error');
  }

  // ── Where the live data comes from ──
  // ONE connection (mux.php) carries every camera's picture, every detector's picture and readings, and the cameras'
  // recording state: a browser allows only about 6 connections per address over HTTP/1.1, and a connection per picture
  // used to leave no room for the other requests of this page. js/mux-client.js reopens it for ever when it drops, so
  // nothing here asks for live data by itself: it arrives, or the page says there is none (onDown).
  // <pictures-source>
  const alarmSounds = typeof CamAlarmSounds !== 'undefined' ? CamAlarmSounds.create() : null;   // plays the alarm sounds the relay asks the browsers for
  const pictures = CamMuxPictures.create({
    url: 'mux.php',
    imgFor: (kind, id) => document.getElementById((kind === 'det' ? 'detimg-' : 'img-') + id),
    onStatus: (data) => onLiveDetectorData(data),
    onCameraStatus: (data) => onLiveCameraStatus(data),
    ...(alarmSounds ? { onAlarms: alarmSounds.handle } : {}),   // (js/alarm-sounds.js: without it the page just has no alarm sounds)
    onDown: (ids) => {   // it is reopened by itself; pictures and numbers resume on their own
      ids.forEach((id) => onStreamError(id));
      onLiveDataDown();
    },
  });

  const openPicture = (id) => pictures.show(id);
  const closePicture = (id) => pictures.hide(id);
  const closeDetectorPicture = (id) => pictures.hideDetector(id);

  // The images have no src: start every camera now, and ask for what rides along on the connection.
  getAllCameraIds().forEach((id) => reloadStream(id));
  pictures.watchCameraStatus(true);   // recording state, FILES counts, switch: pushed on the same connection
  if (alarmSounds) pictures.watchAlarms(true);   // an alarm sound is due: also on the same connection
  const detectorRows = document.querySelectorAll('.det-row');
  detectorRows.forEach((row) => pictures.showDetector(row.dataset.cam));
  if (detectorRows.length > 0) pictures.watchStatus(true);   // the readings come on the same connection, whatever the tab does
  // </pictures-source>

  function setStatus(id, cls, label) {
    const pill = document.getElementById('pill-' + id);
    const full = 'status-pill ' + cls;
    if (pill.className === full && pill.textContent === label) return;   // nothing changed: touch nothing (F-35)
    pill.className = full;
    pill.textContent = label;
  }

  function hideOverlay(id) {
    document.getElementById('overlay-' + id).classList.remove('visible');
  }

  // Page elements are built with createElement / textContent / addEventListener — never from HTML
  // strings — so nothing that came from the relay or config.php (names, ids, messages) can ever become
  // markup or script (security review F-05). `h('div', {className: 'x'}, child, 'text', ...)`.
  function h(tag, props, ...children) {
    return CamRecordingsList.h(tag, props, ...children);   // lib/recordings-list.js: the one implementation
  }

  function showOverlay(id, icon, msg, showRetry) {
    const el = document.getElementById('overlay-' + id);
    el.replaceChildren(h('span', { className: 'x', textContent: icon }), h('span', { textContent: msg }));
    if (showRetry) el.append(h('button', { className: 'cam-btn', textContent: '↺ RETRY', onclick: () => reloadStream(id) }));
    el.classList.add('visible');
  }

  // ── Reload a single stream ──
  function reloadStream(id) {
    const img  = document.getElementById('img-' + id);

    if (img.dataset.hidden === '1') return;   // the user pressed HIDE on this camera

    setStatus(id, 'connecting', 'CONNECTING');
    const overlay = document.getElementById('overlay-' + id);
    overlay.replaceChildren(h('div', { className: 'spinner' }), h('span', { textContent: 'CONNECTING…' }));
    overlay.classList.add('visible');
    setStreamState(id, 'connecting');   // the relay may have this camera offline: then the offline cover shows instead (syncPreloaders)

    openPicture(id);
  }

  function reloadAll() {
    document.querySelectorAll('img.stream').forEach(img => {
      const id = img.id.replace('img-', '');
      reloadStream(id);
    });
  }

  // ── Hide / show (local to this browser tab only — it just stops THIS tab
  // from loading the live stream, which saves bandwidth when viewing over
  // a slow link. The camera itself keeps capturing and pushing frames, the
  // relay keeps its pre-roll buffer, and recordings are unaffected.) ──
  function toggleHide(id) {
    const img  = document.getElementById('img-' + id);
    const btn  = document.getElementById('hide-' + id);
    const hidden = img.dataset.hidden === '1';

    if (hidden) {
      // Restore
      img.dataset.hidden = '0';
      showDetectorPicture(id);
      btn.textContent = '✕ HIDE';
      btn.classList.remove('danger');
      reloadStream(id);
    } else {
      // Hide — the mux stops sending this camera's picture
      img.dataset.hidden = '1';
      stopPictures(id);
      btn.textContent = '▶ SHOW';
      btn.classList.add('danger');
      setStatus(id, 'hidden', 'HIDDEN');
      showOverlay(id, '◼', 'FEED PAUSED', false);
      setStreamState(id, 'paused');   // the user's own choice: the overlay (with RESTORE) shows even if the camera is offline
      document.getElementById('overlay-' + id).append(
        h('button', { className: 'cam-btn', textContent: '▶ RESTORE', onclick: () => toggleHide(id) }));
    }
  }

  // Stops showing one camera's picture and its detector's picture (the one connection stays: it carries the rest).
  function stopPictures(id) {
    closePicture(id);
    closeDetectorPicture(id);
  }

  // The picture of the detector paired with a camera, unless the user pressed HIDE on that camera.
  function showDetectorPicture(id) {
    if (!document.getElementById('detimg-' + id)) return;   // a camera without a detector
    const cam = document.getElementById('img-' + id);
    if (cam && cam.dataset.hidden === '1') return;
    pictures.showDetector(id);
  }

  // ── Recording — one button + one duration field starts a timed,
  // server-side recording on every camera at once (footage is written on
  // the Pi by server.js, not on the ESP32-CAM boards). Pressing it again
  // while already recording extends that same recording: the relay resets
  // its countdown to the new seconds value measured from the moment of
  // this second press, rather than adding on top of what was left. ──
  const recordCountdowns = {}; // id -> interval id


  // ── Recording ON/OFF switch ──
  // Switching recording OFF keeps the cameras streaming (live view is unaffected)
  // but nothing is recorded — no alarm, no person detector, no RECORD button — and
  // a recording in progress is stopped (what it captured is saved). OFF is for N
  // minutes (then it switches itself back ON) or, with 0 or a negative number,
  // until you press ON. The state lives on the relay (it survives restarts); this
  // page only asks it to change (via recording-switch.php, which adds the secret
  // control key — the browser never has it) and shows what the relay reports.
  const SWITCH_ENABLED = <?= $switchConfigured ? 'true' : 'false' ?>;
  const RECORD_SECONDS = <?= (int) $recordSeconds ?>;          // from the SETTINGS page
  const SWITCH_OFF_MINUTES = <?= (int) $switchOffMinutes ?>;   // from the SETTINGS page
  const switchState = {};   // camera id -> { forever, untilAt } while OFF (untilAt: this browser's clock, ms); absent = recording is ON

  // The words of the recording switch (formatRemaining, label) are CamSwitchStatus's (js/switch-status.js) —
  // the same rules the tests run. The pill is a flex row item on a phone: its text changes every second while
  // it counts down, so it reserves the room of its widest wording (F-35) at every state change.
  function reserveSwitchPill(id, st) {
    const pill = document.getElementById('sw-pill-' + id);
    if (!window.CamStableText || !pill) return;
    if (!st) { window.CamStableText.reserve(pill, ['REC ON']); return; }
    const until = st.forever ? undefined : new Date(st.untilAt).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    window.CamStableText.reserve(pill, CamSwitchStatus.labelCandidates(st.forever ? 0 : Math.max(0, st.untilAt - Date.now()), until));
  }

  function renderSwitch(id) {
    const st = switchState[id];
    const label = CamSwitchStatus.label(st, Date.now());
    const pill = document.getElementById('sw-pill-' + id);
    const cls = 'switch-pill ' + (label.off ? 'off' : 'on');
    if (pill && !cameraDataIsDown() && !(pill.textContent === label.text && pill.className === cls)) {
      pill.textContent = label.text;
      pill.className = cls;
    }
    const rec = document.getElementById('rec-btn-' + id);
    if (rec) {
      rec.classList.toggle('switched-off', label.off);
      rec.title = label.off ? 'Recording is switched OFF for this camera — press ON first'
                            : 'Press again mid-recording to extend it by this many seconds from now';
    }
  }

  function renderSwitchAll() {
    const ids = getAllCameraIds();
    const off = ids.filter(id => switchState[id]).length;
    const pill = document.getElementById('switch-all-pill');
    if (!pill || cameraDataIsDown()) return;
    const label = off === 0 ? ['ALL ON', 'switch-pill on']
      : off === ids.length ? ['ALL OFF', 'switch-pill off']
      : [`${off} of ${ids.length} OFF`, 'switch-pill off'];
    if (pill.textContent === label[0] && pill.className === label[1]) return;   // nothing changed: touch nothing (F-35)
    pill.textContent = label[0];
    pill.className = label[1];
  }

  // `off` is what the relay reports for a camera: null (may record) or { forever, until, remainingMs }.
  function applySwitchState(id, off) {
    if (!off) delete switchState[id];
    else switchState[id] = { forever: !!off.forever, untilAt: off.forever ? null : Date.now() + off.remainingMs };
    reserveSwitchPill(id, switchState[id]);
    renderSwitch(id);
    renderSwitchAll();
    renderAlarmChain(id);   // the alarm chain's last step is the switch: its OFF state is what silences an otherwise working chain
  }

  // ── Toasts (F-12) ──
  // The short result messages of the buttons (the recording switch, RECORD, REBOOT...) used to be
  // printed in a span next to the button they belong to, where a longer message wrapped the
  // surrounding UI into extra lines. They are toast popups now (js/toast.js): they appear in a
  // corner of the window, clear themselves, and never move the layout. The one implementation is
  // window.CamToast; unit tested in tests/node/test_toast.js.
  function toast(text, kind) {
    CamToast.show(text, kind || 'info');
  }

  // A camera's name as the card shows it (the text node after the icon), for messages that must say
  // WHICH camera they are about, now that they no longer sit on that camera's card. Falls back to the id.
  function cameraNameOf(id) {
    const card = document.getElementById('card-' + id);
    const title = card && card.querySelector('.cam-title');
    const name = title && title.lastChild;
    return name && name.nodeType === 3 && name.textContent.trim() ? name.textContent.trim() : id;
  }

  // scope: 'camera' (with id) or 'all'; action: 'on' or 'off'.
  async function switchRecording(scope, id, action) {
    if (!SWITCH_ENABLED) {
      toast('Not set up: add relay_control_key to config.php (see MANUAL.md)', 'error');
      return;
    }
    let url = `recording-switch.php?scope=${scope}&action=${action}`;
    if (scope === 'camera') url += `&cam=${encodeURIComponent(id)}`;

    if (action === 'off') {
      const minutes = SWITCH_OFF_MINUTES;
      if (scope === 'all') {
        const forHowLong = minutes > 0 ? `for ${minutes} minutes` : 'until you switch it back ON';
        if (!confirm(`Switch recording OFF for ALL cameras ${forHowLong}?\n\nNothing will be recorded meanwhile, and recordings in progress are stopped.`)) return;
      }
      url += `&minutes=${encodeURIComponent(String(minutes))}`;
    }

    const buttons = scope === 'all'
      ? ['btn-switch-all-off', 'btn-switch-all-on'].map(b => document.getElementById(b))
      : ['sw-off-' + id, 'sw-on-' + id].map(b => document.getElementById(b));
    buttons.forEach(b => { if (b) b.disabled = true; });
    try {
      // The custom header is required by the server: a page on another website can't make a browser send it.
      const res = await fetch(url, { method: 'POST', headers: { 'X-Requested-With': 'camdash' } });
      let data = null;
      try { data = await res.json(); } catch (e) { /* not JSON */ }
      if (res.ok && data && data.ok) {
        for (const affectedId of data.affected) applySwitchState(affectedId, data.off[affectedId] || null);
        const n = data.affected.length;
        // A single camera's message names it (the toast does not sit on that camera's card any more).
        const what = scope === 'all' ? `${n} camera${n === 1 ? '' : 's'}` : cameraNameOf(id);
        if (action === 'on') {
          // Pressing ON by hand also cancels the scheduler's running OFF window for today (the relay
          // answers which cameras had one cancelled) — the popup must say so, or the person would
          // wonder why the camera is not switched OFF again by the schedule they set.
          const cancelled = Array.isArray(data.cancelledWindows) ? data.cancelledWindows : [];
          const wasScheduled = scope === 'all' ? cancelled.length > 0 : cancelled.includes(id);
          toast(wasScheduled ? `Recording is ON for ${what} — the scheduled OFF period was cancelled (the scheduler leaves it ON until its next window)`
            : `Recording is ON for ${what}`, 'ok');
        } else {
          toast(data.forever ? `Recording is OFF for ${what} until switched ON` : `Recording is OFF for ${what} for ${data.minutes} min`, 'ok');
        }
        pollAllStatuses(); // a recording that was running has just been stopped: pick that up now
      } else {
        let msg = (data && data.error) || `Request failed (HTTP ${res.status})`;
        if (res.status === 401) msg = "The relay refused the control key — relay_control_key in config.php must equal controlKey in the relay's config.js";
        toast(msg, 'error');
      }
    } catch (e) {
      toast('Could not reach the dashboard server', 'error');
    } finally {
      buttons.forEach(b => { if (b) b.disabled = false; });
    }
  }

  // ── Reboot / reset menus (CamLayout::rebootMenu): in the header for the system, on a camera card for
  // that camera and/or its detector. The main button runs the menu's default target, the arrow opens
  // the list of the others. A hard reset cannot be taken back, so every target asks first. The server
  // side is reboot.php?target=<target>[&cam=<id>]: POST, with the same anti-forgery header as the other
  // buttons. One listener (below) serves every menu. ──
  function closeRebootLists() {
    document.querySelectorAll('.reboot-list:not([hidden])').forEach(list => {
      list.hidden = true;
      list.parentElement.querySelector('.reboot-caret').setAttribute('aria-expanded', 'false');
    });
  }

  function toggleRebootList(caret) {
    const list = caret.parentElement.querySelector('.reboot-list');
    const opening = list.hidden;
    closeRebootLists();
    if (!opening) return;
    list.hidden = false;
    caret.setAttribute('aria-expanded', 'true');
    // Open towards the left when the list would stick out of its card (cards clip) or the window.
    list.classList.remove('align-right');
    const limit = (list.closest('.cam-card') || document.documentElement).getBoundingClientRect().right;
    if (list.getBoundingClientRect().right > limit) list.classList.add('align-right');
  }

  async function requestReboot(menu, target, confirmText) {
    if (!confirm(confirmText)) return;
    let url = `reboot.php?target=${encodeURIComponent(target)}`;
    if (menu.dataset.cam) url += `&cam=${encodeURIComponent(menu.dataset.cam)}`;
    const buttons = menu.querySelectorAll('button');
    buttons.forEach(b => { b.disabled = true; });
    toast('Sending…', 'busy');
    try {
      const res = await fetch(url, { method: 'POST', headers: { 'X-Requested-With': 'camdash' } });
      let data = null;
      try { data = await res.json(); } catch (e) { /* not JSON */ }
      if (res.ok && data && data.ok) toast(data.message || 'Reboot requested', 'ok');
      else toast((data && data.error) || `Request failed (HTTP ${res.status})`, 'error');
    } catch (e) {
      toast('Could not reach the dashboard server', 'error');
    } finally {
      buttons.forEach(b => { b.disabled = false; });
    }
  }

  document.addEventListener('click', ev => {
    const caret = ev.target.closest('.reboot-caret');
    if (caret) { toggleRebootList(caret); return; }
    closeRebootLists();   // any other click closes an open list
    const action = ev.target.closest('.reboot-main, .reboot-item');
    if (action) CamBusy.run(action, () => requestReboot(action.closest('.reboot-menu'), action.dataset.target, action.dataset.confirm));
  });

  document.addEventListener('keydown', ev => {
    if (ev.key !== 'Escape') return;
    const open = document.querySelector('.reboot-list:not([hidden])');
    if (!open) return;
    closeRebootLists();
    open.parentElement.querySelector('.reboot-caret').focus();
  });

  // Keep the "N min left" text ticking between status polls.
  setInterval(() => { getAllCameraIds().forEach(renderSwitch); }, 1000);

  async function recordAll() {
    const seconds = RECORD_SECONDS;
    const btn = document.getElementById('btn-record-all');
    btn.disabled = true;
    // The per-camera "switched OFF" note stays quiet here: the summary below names them in one toast.
    const results = await Promise.all(getAllCameraIds().map(id => startRecording(id, seconds, { quiet: true })));
    btn.disabled = false;

    if (results.some(r => r && r.recording)) {
      btn.classList.add('recording');
      document.getElementById('btn-stop-all').style.display = '';
    }
    const skipped = results.filter(r => r && r.suppressed).length;
    if (skipped > 0) toast(`${skipped} camera${skipped === 1 ? ' is' : 's are'} switched OFF and ${skipped === 1 ? 'was' : 'were'} not recorded`, 'info');
  }

  async function stopRecordAll() {
    const btn = document.getElementById('btn-stop-all');
    btn.disabled = true;
    await Promise.all(getAllCameraIds().map(stopRecording));
    btn.disabled = false;
  }

  // Same start/extend behaviour as "RECORD ALL", just scoped to one camera
  // for a single camera. Both use the length from the SETTINGS page.
  async function recordOne(id) {
    const seconds = RECORD_SECONDS;
    const btn = document.getElementById('rec-btn-' + id);
    btn.disabled = true;
    await startRecording(id, seconds);
    btn.disabled = false;
  }

  async function stopOne(id) {
    const btn = document.getElementById('stop-btn-' + id);
    btn.disabled = true;
    await stopRecording(id);
    btn.disabled = false;
  }

  function updateRecordAllButtonState() {
    const anyRecording = Object.keys(recordCountdowns).length > 0;
    document.getElementById('btn-record-all').classList.toggle('recording', anyRecording);
    document.getElementById('btn-stop-all').style.display = anyRecording ? '' : 'none';
  }

  function updateCameraRecordButtonState(id, recording) {
    const recBtn = document.getElementById('rec-btn-' + id);
    const stopBtn = document.getElementById('stop-btn-' + id);
    if (recBtn) recBtn.classList.toggle('recording', recording);
    if (stopBtn) stopBtn.style.display = recording ? '' : 'none';
    const frame = document.getElementById('wrap-' + id);   // the picture's red blinking frame (CamLayout::recordingFrameStyle)
    if (frame) frame.classList.toggle('recording', recording);
  }

  // Starts (or extends) one camera's timed recording. `opts.quiet` keeps the "switched OFF" toast
  // quiet: RECORD ALL sums the suppressed cameras up in one toast of its own.
  async function startRecording(id, seconds, opts = {}) {
    try {
      const res = await fetch(`record.php?cam=${encodeURIComponent(id)}&seconds=${seconds}`, { method: 'POST', headers: { 'X-Requested-With': 'camdash' } });
      const data = await res.json();
      if (res.ok && data.recording) {
        beginRecordCountdown(id, seconds); // restarts the countdown, whether this was a fresh start or an extend
      } else if (data && data.suppressed) {
        // The camera is switched OFF: nothing was started. Say so, instead of failing silently.
        if (!opts.quiet) toast(`Recording is switched OFF for ${cameraNameOf(id)} — press ON first`, 'error');
      } else {
        console.warn('Record start failed for', id, data);
      }
      return data;
    } catch (e) {
      console.error('Record start error for', id, e);
      return null;
    }
  }

  async function stopRecording(id) {
    try {
      const res = await fetch(`record.php?cam=${encodeURIComponent(id)}&stop=1`, { method: 'POST', headers: { 'X-Requested-With': 'camdash' } });
      const data = await res.json().catch(() => null);
      endRecordCountdown(id);
      return data;
    } catch (e) {
      console.error('Record stop error for', id, e);
      return null;
    }
  }

  function beginRecordCountdown(id, seconds) {
    const pill = document.getElementById('recpill-' + id);
    let remaining = seconds;
    pill.classList.add('active');
    pill.textContent = `⏺ REC ${remaining}s`;
    // The pill joins a flex row that wraps on a phone, and its seconds tick every second: reserve the room of
    // its widest text (this countdown's own full time — its digits are the most any of its ticks will show) so
    // the ticks cannot move the row's line breaks (F-35). A resync (an extended recording) reserves again.
    if (window.CamStableText) window.CamStableText.reserve(pill, [`⏺ REC ${remaining}s`]);

    if (recordCountdowns[id]) clearInterval(recordCountdowns[id]);
    recordCountdowns[id] = setInterval(() => {
      remaining -= 1;
      if (remaining <= 0) {
        endRecordCountdown(id);
      } else {
        pill.textContent = `⏺ REC ${remaining}s`;
      }
    }, 1000);
    updateRecordAllButtonState();
    updateCameraRecordButtonState(id, true);
  }

  function endRecordCountdown(id) {
    const pill = document.getElementById('recpill-' + id);
    if (recordCountdowns[id]) { clearInterval(recordCountdowns[id]); delete recordCountdowns[id]; }
    pill.classList.remove('active');
    pill.textContent = '';
    updateRecordAllButtonState();
    updateCameraRecordButtonState(id, false);
    refreshRecordingsList(id); // pick up the newly finished file if the panel is open
  }

  // Poll-driven counterpart to beginRecordCountdown/endRecordCountdown:
  // decides which one applies based on whether recording state actually
  // changed since the last poll, so this is safe to call every few seconds
  // regardless of whether anything happened.
  function applyRecordingState(id, recording, endAt) {
    const wasRecording = !!recordCountdowns[id];
    if (recording) {
      if (endAt) {
        const remaining = Math.max(1, Math.round((new Date(endAt).getTime() - Date.now()) / 1000));
        beginRecordCountdown(id, remaining); // resyncs the pill to the relay's real remaining time either way —
                                              // catches extends triggered from another tab or the alarm GPIO too
      }
    } else if (wasRecording) {
      endRecordCountdown(id); // recording finished server-side without this tab's own countdown reaching 0
    }
  }

  // ── Recordings list panel — browse, play, download and delete saved footage ──
  // The list itself (rows, buttons, selection, play / download / delete) is lib/recordings-list.js, the
  // same code the all-files page runs. This page adds what only the dashboard needs: a list per camera panel
  // (see recordingsListOf), and the recording count on the FILES button. The live pictures keep running while footage
  // loads: they are one connection, so they leave the browser's other connections free.

  // <recordings-panels>
  // Shows how many recordings a camera has right on its FILES button —
  // "📼 FILES (3)" — so you don't have to open the list to know. The page
  // arrives with the number already in it (PHP wrote it, see the top of this
  // file); from there it's kept current by the relay's status (pushed on the
  // mux.php connection, so it follows clips finishing and deletes made anywhere) and
  // set instantly whenever this tab loads the list itself. Anything that isn't
  // a whole number (a folder the relay couldn't read) leaves the button
  // showing whatever it showed before rather than a wrong number. The text
  // must match CamLogic::formatFilesButtonLabel() in lib/Logic.php.
  function setFilesCount(id, count) {
    if (!Number.isInteger(count) || count < 0) return;
    const btn = document.getElementById('files-btn-' + id);
    const text = `📼 FILES (${count})`;
    if (btn && btn.textContent !== text) btn.textContent = text;   // nothing changed: touch nothing (F-35)
  }

  const recordingLists = {};   // camera id -> the list drawn in its panel
  function recordingsListOf(id) {
    if (!recordingLists[id]) {
      recordingLists[id] = CamRecordingsList.create({
        panel: document.getElementById('files-' + id),
        prefix: id,
        cams: [id],
        camLabel: null,   // one camera: no need to say which
        deleteAllConfirm: 'Delete ALL recordings for this camera? This cannot be undone.',
        hooks: {
          // keep the button in step with what the list shows (but never from a list that could not be read in full)
          loaded: (files, failed) => { if (failed.length === 0) setFilesCount(id, files.length); },
        },
      });
    }
    return recordingLists[id];
  }

  async function toggleRecordingsPanel(id) {
    const panel = document.getElementById('files-' + id);
    const open = panel.classList.toggle('open');
    if (!open) return;
    await refreshRecordingsList(id);
  }

  // Redraws a camera's list if its panel is open (the list refreshes itself when a recording finishes).
  async function refreshRecordingsList(id) {
    const panel = document.getElementById('files-' + id);
    if (!panel || !panel.classList.contains('open')) return;
    await recordingsListOf(id).refresh();
  }
  // </recordings-panels>

  // ── Recording state: kept in sync with what can change on the relay without this browser tab being the one that
  // caused it (another tab, another user, a camera's alarm-trigger GPIO calling /record directly on the relay). ──
  // The relay pushes the { camId: status } map of every camera on the mux.php connection (at once when it opens, then
  // every 2 s), so nothing here asks for it on a timer. That is also the page's initial state, including "was already
  // recording before I opened this page".
  // <camera-status-source>
  // One-shot ask for the same map, for after a command of this page (switching recording OFF stops a running recording:
  // show that now, not at the next push). status.php answers it, short and once.
  async function pollAllStatuses() {
    try {
      const res = await fetch('status.php');
      if (!res.ok) return;
      const data = await res.json();
      // Only trust a genuine status map. An error-shaped or malformed answer must
      // not be read as "no camera has any footage" and wipe the FILES counts.
      if (!isStatusMap(data)) return;
      applyCameraStatuses(data);
    } catch (e) {
      // Relay unreachable this round — the next push will show it.
    }
  }

  // Shows a { camId: status } map (status.php's answer, or the same pushed on the mux.php connection).
  function applyCameraStatuses(data) {
    cameraDataDown = false;   // an answer: the pills are drawn again below
    for (const id of getAllCameraIds()) {
      const s = data[id];
      CamWifi.render(document.getElementById('wifi-' + id), s && s.wifi);   // the network and signal the camera reported (or nothing)
      // A camera that is not connected: its last picture is dimmed and says so — and its stream overlay (CONNECTING…,
      // STREAM ERROR) steps aside, so the two preloaders never stack (F-25, syncPreloaders above).
      setKnownOffline(id, CamOffline.render(document.getElementById('offline-' + id), data, id));
      CamDeviceInfo.render(document.getElementById('dev-' + id), s && s.device);   // address, uptime, memory, firmware (or nothing)
      if (!s) {
        // Neither connected to the relay yet nor any footage on disk for it.
        setFilesCount(id, 0);
        applySwitchState(id, null); // a camera the relay doesn't know can't be switched OFF
        continue;
      }
      applyRecordingState(id, s.recording, s.recordingEndAt);
      setFilesCount(id, s.recordingCount);
      applySwitchState(id, s.recordingOff || null);
    }
  }

  // The map pushed on the mux.php connection.
  function onLiveCameraStatus(data) {
    if (!isStatusMap(data)) return;
    applyCameraStatuses(data);
  }

  // The connection is down: the switch pills must not keep saying "REC ON" for a state nobody is reporting any more.
  // (The REC countdown is this page's own clock and the FILES count the last known number: both stay.) renderSwitch
  // (also drawn by a 1 s clock for its "N min left") leaves the pills alone meanwhile; the next push draws the real state.
  let cameraDataDown = false;
  const cameraDataIsDown = () => cameraDataDown;
  function showCameraStatusProblem() {
    cameraDataDown = true;
    for (const id of getAllCameraIds()) setSwitchPillNoData(document.getElementById('sw-pill-' + id));
    setSwitchPillNoData(document.getElementById('switch-all-pill'));
  }
  function setSwitchPillNoData(pill) {
    if (!pill || (pill.textContent === CamSwitchStatus.NO_DATA && pill.className === 'switch-pill')) return;   // touch nothing twice (F-35)
    pill.textContent = CamSwitchStatus.NO_DATA;
    pill.className = 'switch-pill';
  }
  // </camera-status-source>
  // ── Person detector rows (cameras with a 'detector' in config.php) ──
  // The detector keeps one connection open to the relay and pushes its 96x96 grayscale picture and
  // the numbers behind its alarm line up it (it may sit behind a NAT router, so nothing connects to
  // it). The relay passes both on to this page on the mux.php connection (the picture as an <img> painted by
  // js/mux-pictures.js, the numbers as the { camId: status } map the moment they change) so you can
  // aim the detector and tune DARK_THRESH / MOTION_THRESH / DETECT_THRESH / CLEAR_THRESH per camera
  // and SEE the effect: a bar per value, a red mark at the threshold the value has to cross, and the
  // alarm pin level the detector is driving. When the detector is not showing, the picture says WHY
  // (the relay works it out: never connected, connection lost, no picture, ...).
  const detEl = (k, id) => document.getElementById('det' + k + '-' + id);
  const setW = (e, frac) => { e.style.width = Math.max(0, Math.min(1, frac)) * 100 + '%'; };

  // One of the detector's sub-lines: the full-width text under a bar. The text wraps into however many lines
  // fit the card, so a change of wording (or of a number inside the sentence) can add or take a line — and
  // everything below it in the card would hop (F-35). When the text changes, the line's height is reserved for
  // what it now wraps to (js/stable-text.js); a taller reservation is never given back, so the height stays
  // put from then on. `candidates` reserves for more than the current text when the page knows its widest wording.
  function setDetSub(id, key, text, candidates) {
    const el = detEl(key, id);
    if (!el || el.textContent === text) return;   // nothing changed: touch nothing
    el.textContent = text;
    if (window.CamStableText) window.CamStableText.reserveHeight(el, candidates || [text]);
  }
  // The same, for a line whose text is not known yet: only the reservation, for the widest wording it may
  // ever show, before the first readings arrive.
  function reserveDetSub(id, key, candidates) {
    const el = detEl(key, id);
    if (!el || !window.CamStableText || !candidates) return;
    window.CamStableText.reserveHeight(el, candidates);
  }
  // The sub-lines under the bars wrap into whole sentences: their height is reserved for the widest wording
  // each can show before the first readings arrive (F-35). The formats are literal in renderDetector above,
  // so the widest is computable; the motion line's wording depends on what the detector reports, so it
  // reserves as it changes (setDetSub). Runs here, after detEl's own definition.
  function reserveDetectorSubs() {
    if (!window.CamStableText) return;   // the page works without the helper: only the jumps are left
    for (const id of getAllCameraIds()) {
      reserveDetSub(id, 'brightsub', ['darkness check off (DARK_THRESH=0)', 'dark below 255 (DARK_THRESH)']);
      reserveDetSub(id, 'personsub', ['person at ≥ 100 % (DETECT_THRESH, red), clears below 100 % (CLEAR_THRESH, amber)']);
    }
  }
  reserveDetectorSubs();
  function placeMark(e, frac) {
    if (frac === null) { e.style.display = 'none'; return; }
    e.style.display = ''; e.style.left = 'calc(' + Math.max(0, Math.min(1, frac)) * 100 + '% - 1px)';
  }

  // What is printed over the picture while it is not showing: a title and, below it, the reason.
  function setDetectorOverlay(id, title, why) {
    detEl('title', id).textContent = title || '';
    detEl('why', id).textContent = why || '';
    detEl('off', id).title = why || '';
  }

  // ── The motion area ──
  // The rectangle over the detector's picture is the part watched for motion (MOTION_X0/Y0/X1/Y1, in pixels
  // of the 96x96 picture, left/top inside and right/bottom outside). Pure geometry first (tests/node/
  // test_area_geometry.js runs exactly this block): it keeps every area inside the picture and at least
  // AREA_MIN pixels wide and high, which is what the detector accepts.
  // <area-geometry>
  const AREA_FRAME = <?= (int) $areaRule['frame'] ?>, AREA_MIN = <?= (int) $areaRule['minSide'] ?>;
  const AREA_KEYS = { x0: 'MOTION_X0', y0: 'MOTION_Y0', x1: 'MOTION_X1', y1: 'MOTION_Y1' };
  const isAreaKey = k => Object.values(AREA_KEYS).includes(k);
  const clampInt = (v, lo, hi) => Math.max(lo, Math.min(hi, Math.round(v)));
  // `start` moved or resized by (dx, dy) picture pixels. handle: 'move' or n, ne, e, se, s, sw, w, nw.
  function dragArea(start, handle, dx, dy) {
    const a = { x0: start.x0, y0: start.y0, x1: start.x1, y1: start.y1 };
    if (handle === 'move') {
      const w = start.x1 - start.x0, h = start.y1 - start.y0;
      a.x0 = clampInt(start.x0 + dx, 0, AREA_FRAME - w); a.x1 = a.x0 + w;
      a.y0 = clampInt(start.y0 + dy, 0, AREA_FRAME - h); a.y1 = a.y0 + h;
      return a;
    }
    if (handle.includes('w')) a.x0 = clampInt(start.x0 + dx, 0, start.x1 - AREA_MIN);
    if (handle.includes('e')) a.x1 = clampInt(start.x1 + dx, start.x0 + AREA_MIN, AREA_FRAME);
    if (handle.includes('n')) a.y0 = clampInt(start.y0 + dy, 0, start.y1 - AREA_MIN);
    if (handle.includes('s')) a.y1 = clampInt(start.y1 + dy, start.y0 + AREA_MIN, AREA_FRAME);
    return a;
  }
  // The area the detector reports with the not yet applied edges laid over it ({} = none pending).
  function effectiveArea(reported, pending) {
    const a = {};
    Object.keys(AREA_KEYS).forEach(k => { a[k] = pending[AREA_KEYS[k]] !== undefined ? pending[AREA_KEYS[k]] : reported[k]; });
    return a;
  }
  const fmtArea = a => a.x0 + ',' + a.y0 + ' – ' + a.x1 + ',' + a.y1;
  const isWholePicture = a => a.x0 === 0 && a.y0 === 0 && a.x1 === AREA_FRAME && a.y1 === AREA_FRAME;
  // </area-geometry>

  // ── Dragging the threshold sticks ──
  // Drag a stick along its bar to try a threshold: the stick, the "value/threshold" number and the text
  // under the bar follow the mouse at once. Nothing is sent while dragging — the moved thresholds wait
  // (white glow) until APPLY queues them for the detector in ONE change, because the detector stores a
  // change and restarts. RESET forgets them. Once the detector reports the new values they are dropped.
  const detLast = {};      // cam id -> last report received
  const detLastD = {};     // cam id -> last detector status (what renderDetector was given)
  const detPending = {};   // cam id -> { SETTING: value } moved but not applied yet
  const detApplying = {};  // cam id -> true between APPLY and the detector reporting the values
  const detDrag = {};      // cam id -> { key, scale } while a stick is held
  const DET_STICKS = {     // setting -> [mark element, bar element, value kind]
    DARK_THRESH:   ['brightmark',   'brightbar', 'int'],
    MOTION_THRESH: ['motionmark',   'motionbar', 'int'],
    DETECT_THRESH: ['persondetect', 'personbar', 'pct'],
    CLEAR_THRESH:  ['personclear',  'personbar', 'pct'],
  };
  const isDragging = (id, key) => !!(detDrag[id] && detDrag[id].key === key);
  const detKind = k => (DET_STICKS[k] || [0, 0, 'int'])[2];   // how a value is written: int or pct (the area's edges are ints)

  // The motion threshold the readings are judged against: a value dragged but not applied yet, else the one the
  // detector reports as in force (MOTION_THRESH, or more while the auto-calibration follows a noisy scene), else -
  // a detector from before that report - the set one.
  function motionLimitOf(sc, eff, pd) {
    if (pd.MOTION_THRESH !== undefined) return eff.MOTION_THRESH;
    return Number.isFinite(sc.motionLimit) ? sc.motionLimit : eff.MOTION_THRESH;
  }

  // <motion-scale>
  // What the motion bar's full width stands for. It has to stay STILL: the stick is placed (and dragged) on this
  // scale, so a scale that moved would carry the stick away from the pointer. It therefore depends on ONE
  // thing only — the MOTION_THRESH the detector reports (the setting the stick sets, which does not move; NOT the
  // threshold in force, which the auto-calibration raises and lowers with the scene) — and not on the value being dragged (the stick would
  // jump on release: drag it to 10 % and the scale shrank to fit, throwing it back to the middle) and not
  // on the live motion readings (a spike stretched the scale to the spike: the stick was squeezed against
  // the left edge and one pixel was hundreds of units). Motion above the scale simply fills the bar.
  // The bar is MOTION_SCALE_HEADROOM times the reported threshold wide: room to raise it, and the live
  // reading still shows up to that many times the threshold. It changes only when the reported threshold does
  // (after APPLY, or a change made elsewhere); `previous` is what this returned last time ({ reported, scale }).
  const MOTION_SCALE_HEADROOM = 4;
  const MOTION_SCALE_MIN = 100;
  function nextMotionScale(previous, reported) {
    if (previous && previous.reported === reported) return previous;
    return { reported, scale: Math.max(reported * MOTION_SCALE_HEADROOM, MOTION_SCALE_MIN) };
  }
  // </motion-scale>
  const detScale = {};     // cam id -> { reported, scale } (nextMotionScale)
  function motionScale(id, sc) {
    detScale[id] = nextMotionScale(detScale[id], sc.motionAtLeast);
    return detScale[id].scale;
  }

  // <motion-map>
  // The motion map (#169, MOTION_MAP): the detector's raster of per-cell change, painted over its picture.
  // scene.map = { step, cols, rows, cells } - cells the row-major bytes as standard base64 (the relay has
  // already checked the shape); no map (the setting is off, the default) hides the canvas again. Each cell
  // with a change gets one square: the colour runs green → yellow → red as the change grows
  // (v = byte/255) and the square's transparency follows the very same reading (#276) - the more a cell
  // moved the more solid it is painted (alpha 0.9 at the strongest, falling linearly to invisible at a
  // whisper of motion), so the motioning area shows on the picture coloured exactly as much as the
  // motion that happened there. The canvas is the picture's own raster scaled
  // up (image-rendering: pixelated), so every cell lands exactly on the picture it came from.
  function renderMotionMap(id, map) {
    const cv = detEl('map', id);
    if (!cv) return;
    // #247: a DOM without canvas support (jsdom in the suites, exotic embedded browsers) hands back
    // null from getContext - the map simply does not draw there, exactly like when the canvas is absent.
    const ctx = cv.getContext ? cv.getContext('2d') : null;
    if (!ctx) return;
    if (!map || typeof map.cells !== 'string') {
      cv.hidden = true;
      ctx.clearRect(0, 0, cv.width, cv.height);
      return;
    }
    let bytes;
    try { bytes = atob(map.cells); } catch (e) { cv.hidden = true; return; }   // the relay validated it; belt and braces
    if (bytes.length !== map.cols * map.rows) { cv.hidden = true; return; }
    ctx.clearRect(0, 0, cv.width, cv.height);
    const step = map.step || Math.floor(cv.width / map.cols);
    for (let row = 0; row < map.rows; row++) {
      for (let col = 0; col < map.cols; col++) {
        const v = bytes.charCodeAt(row * map.cols + col) / 255;
        if (v <= 0) continue;
        // green (a little) → yellow → red (a lot); the transparency is the same reading (#276):
        // the more the cell moved the more solid the square (0.9 at the strongest, invisible at ~0)
        const r = Math.round(80 + 175 * Math.min(1, v * 2));
        const g = Math.round(220 - 200 * v);
        const b = 0;
        ctx.fillStyle = 'rgba(' + r + ',' + g + ',' + b + ',' + (0.9 * v).toFixed(2) + ')';
        ctx.fillRect(col * step, row * step, step, step);
      }
    }
    cv.hidden = false;
  }
  // </motion-map>

  // The detector's reported value of a setting, in the same unit as the pending one.
  function reportedThreshold(r, key) {
    const area = r.scene.area || {};
    return { DARK_THRESH: r.scene.darkBelow, MOTION_THRESH: r.scene.motionAtLeast, DETECT_THRESH: r.person.detectAt, CLEAR_THRESH: r.person.clearAt,
             MOTION_X0: area.x0, MOTION_Y0: area.y0, MOTION_X1: area.x1, MOTION_Y1: area.y1 }[key];
  }
  const sameThreshold = (a, b) => Math.abs(a - b) < 0.0051;

  // A pending value the detector now reports (or one dragged back to what it already has) is no longer pending.
  function dropAppliedPending(id, r) {
    const pd = detPending[id];
    if (!pd) return;
    Object.keys(pd).forEach(k => { if (!isDragging(id, k) && sameThreshold(pd[k], reportedThreshold(r, k))) delete pd[k]; });
    if (!Object.keys(pd).length) { delete detPending[id]; delete detApplying[id]; }
  }

  function markPendingSticks(id) {
    const pd = detPending[id] || {};
    Object.keys(DET_STICKS).forEach(k => detEl(DET_STICKS[k][0], id).classList.toggle('pending', pd[k] !== undefined));
  }

  function renderApplyBar(id) {
    const box = detEl('apply', id), pd = detPending[id];
    if (!box) return;
    if (!pd) { box.style.display = 'none'; return; }
    const r = detLast[id];
    const fmt = (k, v) => detKind(k) === 'pct' ? Math.round(v * 100) + ' %' : v;
    const parts = Object.keys(pd).filter(k => !isAreaKey(k)).map(k => k + ' ' + (r ? fmt(k, reportedThreshold(r, k)) + ' → ' : '') + fmt(k, pd[k]));
    if (r && r.scene.area && Object.keys(pd).some(isAreaKey)) parts.push('motion area ' + fmtArea(r.scene.area) + ' → ' + fmtArea(effectiveArea(r.scene.area, pd)));
    const busy = !!detApplying[id];
    detEl('applytxt', id).textContent = (busy ? 'queued — the detector applies it and restarts: ' : 'not applied yet: ') + parts.join(', ');
    detEl('applybtn', id).disabled = busy;
    box.style.display = 'flex';
  }

  function setPendingThreshold(id, key, value) {
    const r = detLast[id];
    if (r && sameThreshold(value, reportedThreshold(r, key))) {
      if (detPending[id]) delete detPending[id][key];
      if (detPending[id] && !Object.keys(detPending[id]).length) delete detPending[id];
    } else {
      (detPending[id] = detPending[id] || {})[key] = value;
    }
    detApplying[id] = false;   // changed since it was queued: it has to be applied again
  }

  // Value under the pointer for one stick, kept inside what the detector accepts.
  function thresholdFromX(id, key, frac) {
    const r = detLast[id], pd = detPending[id] || {};
    const kind = DET_STICKS[key][2];
    if (kind === 'int') {
      const max = key === 'DARK_THRESH' ? 255 : Math.round(detDrag[id].scale);
      return Math.max(1, Math.min(max, Math.round(frac * max)));   // 0 would switch the check off
    }
    const v = Math.round(frac * 100) / 100;
    const detect = pd.DETECT_THRESH !== undefined ? pd.DETECT_THRESH : r.person.detectAt;
    const clear  = pd.CLEAR_THRESH  !== undefined ? pd.CLEAR_THRESH  : r.person.clearAt;
    return key === 'DETECT_THRESH' ? Math.max(clear, Math.min(1, v)) : Math.max(0.01, Math.min(detect, v));   // 0.01..1, clear <= detect
  }

  function startStickDrag(ev, id, key, mark) {
    const r = detLast[id];
    if (!r || ev.button > 0) return;
    ev.preventDefault();
    const bar = detEl(DET_STICKS[key][1], id).parentElement;   // the whole bar, not its (partly filled) .fill
    const rect = bar.getBoundingClientRect();
    if (rect.width <= 0) return;
    const pd = detPending[id] || {};
    // Both person sticks at the same spot: the amber one is on top, but which one is meant depends on the
    // direction it is pulled (right = the red one, left = the amber one), decided on the first movement.
    const tied = key === 'CLEAR_THRESH' && Math.abs(
      (pd.DETECT_THRESH !== undefined ? pd.DETECT_THRESH : r.person.detectAt) -
      (pd.CLEAR_THRESH  !== undefined ? pd.CLEAR_THRESH  : r.person.clearAt)) < 0.005;
    detDrag[id] = { key, scale: key === 'MOTION_THRESH' ? motionScale(id, r.scene) : 0 };
    const startX = ev.clientX;
    let decided = !tied;
    try { mark.setPointerCapture(ev.pointerId); } catch (e) { /* older browser: window listeners below still work */ }
    const place = (k, el) => {
      const frac = Math.max(0, Math.min(1, (ev.clientX - rect.left) / rect.width));
      const v = thresholdFromX(id, k, frac);
      setPendingThreshold(id, k, v);
      placeMark(el, DET_STICKS[k][2] === 'pct' ? v : v / (k === 'DARK_THRESH' ? 255 : Math.round(detDrag[id].scale)));
      return v;
    };
    const redraw = () => { if (detLast[id]) renderDetector(id, detLastD[id]); };
    const onMove = e => {
      ev = e;
      if (!decided) {
        if (Math.abs(e.clientX - startX) < 3) return;
        decided = true;
        if (e.clientX > startX) { detDrag[id].key = key = 'DETECT_THRESH'; mark.classList.remove('dragging'); mark = detEl(DET_STICKS[key][0], id); }
        mark.classList.add('dragging');
      }
      place(key, mark);
      redraw();
    };
    const onUp = () => {
      window.removeEventListener('pointermove', onMove);
      window.removeEventListener('pointerup', onUp);
      window.removeEventListener('pointercancel', onUp);
      mark.classList.remove('dragging');
      delete detDrag[id];
      redraw();
    };
    mark.classList.add('dragging');
    window.addEventListener('pointermove', onMove);
    window.addEventListener('pointerup', onUp);
    window.addEventListener('pointercancel', onUp);
  }

  // One listener for every stick (ids look like detbrightmark-<cam>), so it does not matter when the rows are drawn.
  document.addEventListener('pointerdown', ev => {
    const m = ev.target.closest && ev.target.closest('.det-bar .mark');
    if (!m || !m.id) return;
    const hit = /^det(brightmark|motionmark|persondetect|personclear)-(.+)$/.exec(m.id);
    if (!hit) return;
    const key = { brightmark: 'DARK_THRESH', motionmark: 'MOTION_THRESH', persondetect: 'DETECT_THRESH', personclear: 'CLEAR_THRESH' }[hit[1]];
    startStickDrag(ev, hit[2], key, m);
  });

  // Moving / resizing the motion area on the picture. Nothing is sent while dragging: the edges wait
  // (white outline) with the thresholds until APPLY queues them in ONE change.
  function startAreaDrag(ev, id, handle, el) {
    const r = detLast[id];
    if (!r || !r.scene.area || ev.button > 0) return;
    ev.preventDefault();
    const scale = el.parentElement.clientWidth / AREA_FRAME;   // screen pixels per picture pixel
    if (!(scale > 0)) return;
    const start = effectiveArea(r.scene.area, detPending[id] || {});
    const x = ev.clientX, y = ev.clientY;
    try { el.setPointerCapture(ev.pointerId); } catch (e) { /* older browser: window listeners below still work */ }
    const onMove = e => {
      const a = dragArea(start, handle, (e.clientX - x) / scale, (e.clientY - y) / scale);
      Object.keys(AREA_KEYS).forEach(k => setPendingThreshold(id, AREA_KEYS[k], a[k]));
      if (detLast[id]) renderDetector(id, detLastD[id]);
    };
    const onUp = () => {
      window.removeEventListener('pointermove', onMove);
      window.removeEventListener('pointerup', onUp);
      window.removeEventListener('pointercancel', onUp);
    };
    window.addEventListener('pointermove', onMove);
    window.addEventListener('pointerup', onUp);
    window.addEventListener('pointercancel', onUp);
  }
  document.addEventListener('pointerdown', ev => {
    const el = ev.target.closest && ev.target.closest('.det-area');
    if (el && el.dataset.cam) startAreaDrag(ev, el.dataset.cam, ev.target.dataset.h || 'move', el);
  });

  async function applyDetectorThresholds(id) {
    const pd = detPending[id];
    if (!pd || detApplying[id]) return;
    const values = {};
    Object.keys(pd).forEach(k => { values[k] = detKind(k) === 'pct' ? pd[k].toFixed(2) : String(pd[k]); });
    const txt = detEl('applytxt', id);
    detEl('applybtn', id).disabled = true;
    txt.textContent = 'sending…';
    try {
      const res = await fetch('camera-settings.php?cam=' + encodeURIComponent(id) + '&type=detector', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'camdash' },
        body: JSON.stringify({ values }),
      });
      const j = await res.json().catch(() => ({}));
      if (!res.ok || !j.ok) throw new Error(j.error || ('HTTP ' + res.status));
      if (!j.queued) { delete detPending[id]; renderApplyBar(id); return; }   // the detector already has these values
      detApplying[id] = true;
      renderApplyBar(id);
    } catch (e) {
      detApplying[id] = false;
      renderApplyBar(id);
      txt.textContent = 'could not apply: ' + e.message;
    }
  }

  function resetDetectorThresholds(id) {
    delete detPending[id];
    delete detApplying[id];
    if (detLast[id]) renderDetector(id, detLastD[id]);
  }

  // Nothing could be learned about the detector this round (the dashboard lost the relay, say).
  function renderDetectorProblem(id, title, why) {
    const row = document.getElementById('det-' + id);
    if (!row) return;
    row.classList.add('offline', 'stale');
    setDetectorOverlay(id, title, why);
  }

  // The detector's Wi-Fi line: shown only while the server sends the network (it does not when the setting of this
  // detector hides it, or the detector has not reported one).
  function renderDetectorWifi(id, d) {
    const chip = detEl('wifi', id);
    const line = detEl('wifirow', id);
    CamWifi.render(chip, d && d.wifi);
    if (line && chip) line.hidden = chip.hidden;   // the line (its label too) follows the chip
  }

  // ── ALARM CHAIN (F-31) ──
  // Whether the detector's alarm pin CAN start a recording on this camera, and when it cannot, why not —
  // in words, in the line under the ALARM PIN chip (js/alarm-chain.js; tests/node/test_alarm_chain.js).
  // Every way the chain fails is silent: an alarm input left OFF (ALARM_GPIO_PIN=-1 is the firmware default),
  // ALARM_ACTIVE=LOW armed against the detector's active-high output, or the recording switch OFF — none of
  // them is an error anywhere (the relay logs the refused alarm at INFO and throttles it, the camera logs any
  // HTTP answer at INFO). The red pin says the detector did its part; this line says whether the rest can follow.
  const alarmChainRecorder = {};   // cam id -> what the board reported it holds ({ alarmGpioPin, alarmActive }) | null (nothing reported) | undefined (fetch pending or failed)
  const alarmChainError = {};      // cam id -> why the settings could not be read (empty once read)

  function renderAlarmChain(id) {
    const el = detEl('chainsub', id);
    if (!el) return;
    if (!window.CamAlarmChain) return;   // the helper did not load: an empty line, never a broken panel (the e2e byte-for-byte check keeps the file served)
    if (alarmChainRecorder[id] === undefined && !alarmChainError[id]) {
      el.textContent = 'checking the camera\'s alarm input…';
      el.className = 'det-sub alarmchain unknown';
      return;
    }
    const verdict = CamAlarmChain.describe({
      name: cameraNameOf(id),
      recorder: alarmChainRecorder[id],
      recorderError: alarmChainError[id] || null,
      offLabel: switchState[id] ? CamSwitchStatus.label(switchState[id], Date.now()).text : null,
    });
    el.textContent = verdict.text;
    el.className = 'det-sub alarmchain ' + verdict.level;
  }

  // One fetch per camera with a detector panel, when the page loads: what the board REPORTED it holds
  // (camera-settings.php passes on the relay's device-settings state; the staged line would be a wish,
  // not the truth). From then on the line follows the live switch state (applySwitchState re-renders);
  // a page reload re-reads the settings, which is often enough for values that change by the SETTINGS page.
  async function fetchAlarmChain(id) {
    try {
      const res = await fetch('camera-settings.php?cam=' + encodeURIComponent(id), {
        headers: { 'X-Requested-With': 'camdash' },
      });
      const j = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(j.error || ('HTTP ' + res.status));
      const s = j.state && j.state.reported && j.state.reported.settings;
      alarmChainRecorder[id] = s ? { alarmGpioPin: s.ALARM_GPIO_PIN, alarmActive: s.ALARM_ACTIVE } : null;
      alarmChainError[id] = '';
    } catch (e) {
      alarmChainRecorder[id] = undefined;
      alarmChainError[id] = e.message;
    }
    // The board answered after the page was already closed (a test tearing its window down): the document is
    // gone with it, and touching it would crash whoever is left running. Nothing is drawn any more, then.
    if (!document) return;
    renderAlarmChain(id);
  }

  function renderDetector(id, d) {
    const row = document.getElementById('det-' + id);
    if (!row) return;
    detLastD[id] = d;
    renderWatchButton(id, d);
    renderDetectorWifi(id, d);   // before the early returns below: a resting detector has no readings but is on a network
    const r = d && d.report;
    const online = !!(d && d.online && r);
    const showing = online && !!d.hasPicture;
    row.classList.toggle('offline', !showing);
    row.classList.toggle('stale', !online);
    if (showing) {
      setDetectorOverlay(id, '', '');
    } else if (!d) {
      setDetectorOverlay(id, 'NO DATA', 'the dashboard got no answer about this detector');
    } else {
      const idle = d.state === 'idle';
      setDetectorOverlay(
        id,
        idle ? 'LIVE VIEW OFF' : d.state === 'no-picture' ? 'NO PICTURE' : 'DETECTOR OFFLINE',
        idle ? 'Press ▶ WATCH to see the sensor values and the picture. The detector keeps detecting and driving its alarm pin; it only rests its Wi-Fi.' : (d.message || '')
      );
    }
    if (!r) return;   // never heard from: keep the dashes
    const sc = r.scene, pe = r.person;
    detLast[id] = r;
    dropAppliedPending(id, r);
    const pd = detPending[id] || {};
    // A threshold dragged but not applied yet shows in place of the one the detector reports.
    const eff = {
      DARK_THRESH:   pd.DARK_THRESH   !== undefined ? pd.DARK_THRESH   : sc.darkBelow,
      MOTION_THRESH: pd.MOTION_THRESH !== undefined ? pd.MOTION_THRESH : sc.motionAtLeast,
      DETECT_THRESH: pd.DETECT_THRESH !== undefined ? pd.DETECT_THRESH : pe.detectAt,
      CLEAR_THRESH:  pd.CLEAR_THRESH  !== undefined ? pd.CLEAR_THRESH  : pe.clearAt,
    };

    const gate = detEl('gate', id);
    gate.textContent = { dark: 'DARK — paused', still: 'STILL — paused', active: 'ACTIVE — detecting', off: 'GATE OFF' }[sc.state] || sc.state.toUpperCase();
    gate.className = 'det-chip ' + (sc.state === 'off' ? '' : sc.state);

    // Brightness 0..255, mark = DARK_THRESH (below it the picture counts as dark)
    setW(detEl('brightbar', id), sc.brightness / 255);
    const darkOn = eff.DARK_THRESH > 0;
    // "current/threshold", e.g. 45/230 (just the value while the check is off)
    detEl('bright', id).textContent = darkOn ? sc.brightness + '/' + eff.DARK_THRESH : sc.brightness;
    if (!isDragging(id, 'DARK_THRESH')) placeMark(detEl('brightmark', id), darkOn ? eff.DARK_THRESH / 255 : null);
    detEl('brightbar', id).className = 'fill' + (darkOn && sc.brightness < eff.DARK_THRESH ? ' warn' : '');
    setDetSub(id, 'brightsub', darkOn ? 'dark below ' + eff.DARK_THRESH + ' (DARK_THRESH)' : 'darkness check off (DARK_THRESH=0)');

    // Motion; the bar's scale is a fixed multiple of the REPORTED threshold (see nextMotionScale), so the stick
    // stays where it was put whatever the live readings do.
    const mOn = eff.MOTION_THRESH > 0;
    const limit = mOn ? motionLimitOf(sc, eff, pd) : 0;   // the number the reading is compared with
    const mScale = motionScale(id, sc);
    detEl('motion', id).textContent = mOn ? sc.motion + '/' + limit : sc.motion;
    setW(detEl('motionbar', id), sc.motion / mScale);
    if (!isDragging(id, 'MOTION_THRESH')) placeMark(detEl('motionmark', id), mOn ? eff.MOTION_THRESH / mScale : null);
    detEl('motionbar', id).className = 'fill' + (mOn && sc.motion >= limit ? ' hit' : '');
    const area = sc.area ? effectiveArea(sc.area, pd) : null;   // null: a detector from before the motion area
    setDetSub(id, 'motionsub', (mOn
      ? 'moving at ≥ ' + limit + (limit > eff.MOTION_THRESH ? ' (raised by the auto-calibration; MOTION_THRESH ' + eff.MOTION_THRESH + ' is the lowest)' : ' (MOTION_THRESH)') + ', detection stays on ' + sc.holdS + ' s after (MOTION_HOLD_S)'
      : 'motion check off (MOTION_THRESH=0)') +
      (area ? (isWholePicture(area) ? '; whole picture counts' : '; only inside the dashed area ' + fmtArea(area)) : ''));
    const box = detEl('area', id);
    box.hidden = !area;
    if (area) {
      box.style.left = area.x0 / AREA_FRAME * 100 + '%';
      box.style.top = area.y0 / AREA_FRAME * 100 + '%';
      box.style.width = (area.x1 - area.x0) / AREA_FRAME * 100 + '%';
      box.style.height = (area.y1 - area.y0) / AREA_FRAME * 100 + '%';
      box.classList.toggle('pending', Object.keys(pd).some(isAreaKey));
    }

    // The motion map (#169, MOTION_MAP): the raster cells that moved, painted over the picture
    // (hidden again when the detector does not send one - the setting is off, the default).
    renderMotionMap(id, sc.map);
    setDetSub(id, 'motionmap', sc.map ? 'motion map on (each moved raster cell is painted on the picture, green = a little, red = a lot, the stronger the motion the more solid the colour)' : '');

    // Human score (null while the model is paused: dark / still)
    const hasScore = pe.score !== null && pe.score !== undefined;
    detEl('person', id).textContent = hasScore ? Math.round(pe.score * 100) + '/' + Math.round(eff.DETECT_THRESH * 100) + ' %' + (pe.detected ? '  — PERSON' : '') : 'model paused';
    setW(detEl('personbar', id), hasScore ? pe.score : 0);
    detEl('personbar', id).className = 'fill' + (pe.detected ? ' hit' : '');
    if (!isDragging(id, 'DETECT_THRESH')) placeMark(detEl('persondetect', id), eff.DETECT_THRESH);
    if (!isDragging(id, 'CLEAR_THRESH')) placeMark(detEl('personclear', id), eff.CLEAR_THRESH);
    setDetSub(id, 'personsub', 'person at ≥ ' + Math.round(eff.DETECT_THRESH * 100) + ' % (DETECT_THRESH, red), clears below ' + Math.round(eff.CLEAR_THRESH * 100) + ' % (CLEAR_THRESH, amber)');
    markPendingSticks(id);
    renderApplyBar(id);

    // The alarm line the detector drives (its PERSON_GPIO, wired to the camera's alarm input)
    detEl('pinlabel', id).textContent = 'ALARM PIN (GPIO ' + r.gpio.pin + ')';
    const pin = detEl('pin', id);
    pin.textContent = r.gpio.high ? 'HIGH' : 'LOW';
    pin.className = 'det-chip ' + (r.gpio.high ? 'high' : 'low');
    renderAlarmChain(id);   // the chain's verdict follows the pin: a red pin with a broken chain is the F-31 blind spot

    // The board itself, for tracking down trouble: where it is, how long it has run (its Wi-Fi has a line of its own),
    // its memory, which firmware it runs (did the update reach it?), and the trouble it counted.
    const lk = r.link || {};
    CamDeviceInfo.render(detEl('info', id), {
      ip: r.ip, uptimeMs: r.uptimeMs, heapBytes: lk.heap, reconnects: lk.reconnects, jpegFails: lk.jpegFails, fw: r.fw,
    });
  }

  // The WATCH button: the detector streams its sensor values and small picture only while somebody wants to
  // look, so its Wi-Fi radio can rest (it keeps detecting and driving its alarm pin either way).
  // Pure logic first (tests/node/test_detector_watch.js runs exactly this block).
  // <detector-watch>
  const WATCH_KEEP_MS = 20000;               // while somebody watches, the page tells the relay "still looking" this often
  const WATCH_ACTIVE_MS = 10 * 60 * 1000;    // ... as long as the person touched the page within this time
  const isStreaming = (d) => !!d && (d.state === 'online' || d.state === 'no-picture');
  // What the button of one detector shows and does, from its status (the detector-status.php shape).
  //   -> { hidden, label, title, action: 'on' | 'off' }
  function watchButton(d) {
    const view = d && d.view;
    if (!view || !view.supported) return { hidden: true, label: '', title: '', action: 'on' };   // an older firmware streams all the time
    if (isStreaming(d)) {
      return { hidden: false, label: '■ STOP', title: 'Stop the live view now, so the detector can rest', action: 'off' };
    }
    if (view.wanted) {
      // F-33: an ask only reaches a detector that checks in. When this one is not there (offline, never
      // heard from), the ask sits unheard — the title says so instead of promising a start that cannot come.
      const silent = d.state === 'offline' || d.state === 'never';
      return {
        hidden: false,
        label: '… STARTING',
        title: silent
          ? 'Asked, but the detector has not checked in with the relay lately — it cannot hear the ask until it is back. Click to cancel.'
          : 'Asked: the detector checks in about every 30 s while it rests. Click to cancel.',
        action: 'off',
      };
    }
    return { hidden: false, label: '▶ WATCH', title: 'Show the sensor values and the small picture (the detector rests when nobody watches)', action: 'on' };
  }
  // Should this page tell the relay "still looking" now? Only while the live view is wanted or running, the
  // page is in view, and the person has been active on it lately — an abandoned tab lets the view run out.
  function keepAliveDue(d, nowMs, lastActivityMs, hidden) {
    if (hidden || !d || !d.view || !d.view.supported) return false;
    if (!d.view.wanted && !isStreaming(d)) return false;
    return nowMs - lastActivityMs < WATCH_ACTIVE_MS;
  }
  // </detector-watch>

  async function postDetectorView(id, action) {
    try {
      const res = await fetch('detector-view.php?cam=' + encodeURIComponent(id) + '&action=' + action, { method: 'POST', headers: { 'X-Requested-With': 'camdash' } });
      if (res.ok) return true;
      let why = 'HTTP ' + res.status;
      try { const j = await res.json(); if (j && j.error) why = j.error; } catch (e) { /* not JSON */ }
      setDetectorOverlay(id, 'LIVE VIEW', why);
    } catch (e) {
      setDetectorOverlay(id, 'LIVE VIEW', 'could not reach the dashboard: ' + ((e && e.message) || e));
    }
    return false;
  }
  function toggleDetectorWatch(id) {
    const b = watchButton(detLastD[id]);
    if (b.hidden) return;
    lastActivityAt = Date.now();
    detEl('watch', id).disabled = true;   // re-enabled by the next status (the relay pushes one at once)
    return postDetectorView(id, b.action).then((ok) => { if (!ok) detEl('watch', id).disabled = false; });
  }
  function renderWatchButton(id, d) {
    const el = detEl('watch', id);
    if (!el) return;
    const b = watchButton(d);
    el.hidden = b.hidden;
    el.textContent = b.label;
    el.title = b.title;
    el.disabled = false;
  }
  // "Still looking" while somebody watches (the activity of the person is what keeps the view alive).
  let lastActivityAt = Date.now();
  ['pointerdown', 'pointermove', 'keydown', 'wheel', 'touchstart'].forEach((ev) => window.addEventListener(ev, () => { lastActivityAt = Date.now(); }, { passive: true }));
  function keepDetectorViewsAlive() {
    document.querySelectorAll('.det-row').forEach((row) => {
      const id = row.dataset.cam;
      if (keepAliveDue(detLastD[id], Date.now(), lastActivityAt, document.hidden)) postDetectorView(id, 'keep');
    });
  }

  // Shows one { camId: status } map on every detector row. Applied at most once per animation frame, and only the
  // newest map: when messages come faster than the screen draws, the ones in between are skipped, never queued.
  let pendingDetectorData = null;
  function showDetectorData(data) {
    const schedule = pendingDetectorData === null;
    pendingDetectorData = data;
    if (!schedule) return;
    requestAnimationFrame(() => {
      const latest = pendingDetectorData;
      pendingDetectorData = null;
      if (latest === null) return;   // the connection went down meanwhile: its message is the newer one
      document.querySelectorAll('.det-row').forEach(row => renderDetector(row.dataset.cam, latest[row.dataset.cam]));
    });
  }
  function showDetectorProblem(why) {
    pendingDetectorData = null;
    document.querySelectorAll('.det-row').forEach(row => renderDetectorProblem(row.dataset.cam, 'NO DATA', why));
  }
  const isStatusMap = (data) => !!data && typeof data === 'object' && !Array.isArray(data) && !data.error;

  // The readings pushed on the mux.php connection.
  function onLiveDetectorData(data) {
    if (!isStatusMap(data)) return;
    showDetectorData(data);
  }

  // The connection is down: neither the bars nor the pills are live. Say so; the next push replaces it.
  function onLiveDataDown() {
    showDetectorProblem('the live connection to the dashboard is down; trying again');
    showCameraStatusProblem();
  }

  // ── Coming back to the page ──
  // A locked phone (or a tab left in the background for a while) cannot keep its connection: it dies without a
  // sound and the pictures are blank when the page is shown again. So after the page has been hidden for a while, the
  // one connection is opened again; the relay sends the state at once and the pictures follow. Cameras the user
  // pressed HIDE on stay hidden (reloadStream / showDetectorPicture both skip them).
  const RESUME_AFTER_HIDDEN_MS = 3000;   // shorter than this is a tab switch, not a lock: the connection is fine
  let hiddenSince = null;
  function resumeAfterHidden() {
    reloadAll();
    document.querySelectorAll('.det-row').forEach((row) => showDetectorPicture(row.dataset.cam));
    pictures.reconnect();   // the one connection may have died without a sound
  }
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) { hiddenSince = Date.now(); return; }
    const away = hiddenSince === null ? Infinity : Date.now() - hiddenSince;   // shown without ever being seen hidden: reconnect too
    hiddenSince = null;
    if (away >= RESUME_AFTER_HIDDEN_MS) resumeAfterHidden();
  });
  // Back/forward cache: the page returns exactly as it was left, with the connection the browser closed meanwhile.
  window.addEventListener('pageshow', (ev) => { if (ev.persisted) resumeAfterHidden(); });

  // While somebody watches a detector, tell the relay "still looking" (an abandoned tab lets the view run out).
  if (document.querySelector('.det-row')) setInterval(keepDetectorViewsAlive, WATCH_KEEP_MS);

  // F-31: read every camera-with-detector's reported alarm input once, for the ALARM CHAIN line (fetchAlarmChain).
  document.querySelectorAll('.det-row').forEach((row) => fetchAlarmChain(row.dataset.cam));

</script>
<?= CamLayout::storageWarningScript() ?>
<?= CamLayout::setupModeAlertScript() ?>
</body>
</html>
