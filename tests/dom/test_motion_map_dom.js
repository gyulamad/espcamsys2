#!/usr/bin/env node
'use strict';
// test_motion_map_dom.js — the motion map (#169, MOTION_MAP) on the REAL dashboard page (served by a real
// PHP server, in front of a fake relay, loaded into jsdom with its scripts running), about how its cells
// are painted (#276): the transparency of a cell's square IS the motion the cell reported.
//   * a cell with no motion is not painted at all; the painted squares sit row-major on the step grid
//     (col*step, row*step, step wide) of the canvas that is the detector picture's own raster
//   * the colour keeps the landed #169 ramp, green → yellow → red as the change grows
//   * the ALPHA follows the very same reading: the more a cell moved the more solid the square —
//     the strongest byte paints at 0.90 (the ceiling the map always had, the picture never fully
//     disappears), a mid cell at half that, a weak one at a faint fraction of it (on the pre-#276 map
//     every painted cell sat between 0.35 and 0.90, so a whisper of motion looked as solid as a hit),
//     and a stronger cell is always more solid than a weaker one
//   * the smallest non-zero byte paints with alpha 0.00 — honest: a whisper of motion shows nothing
//   * the two places that describe the map to the visitor say the rule (the canvas tooltip and the
//     MOTION line's "motion map on" note)
//   * the old contracts stand: no map (the setting is off) hides and clears the canvas again, a map
//     whose cells do not fill its raster hides it without painting, a map without step still lands on
//     the default grid, and a DOM without canvas support draws nothing instead of crashing (#247)
// jsdom has no canvas: the test fits the page with a recording 2d context before its scripts run, so the
// real rendering code paints into a spy and every fillStyle/fillRect call is checked.
// Needs `php` and the jsdom package (cd tests/dom && npm install); skips if either is missing.
//
//   node tests/dom/test_motion_map_dom.js

const fs = require('fs');
const http = require('http');
const os = require('os');
const path = require('path');
const { spawn, spawnSync } = require('child_process');
const { closeWindow, pageScriptLoader } = require('./dom_helpers');
const { installFakeMux } = require('./fake_mux');

let JSDOM, jsdomModule;
try { jsdomModule = require('jsdom'); ({ JSDOM } = jsdomModule); } catch (e) { JSDOM = null; }

const DASH_SRC = path.join(__dirname, '../../php/cameras');
const PHP_PORT = Number(process.env.E2E_MAPDOM_PORT || 19520);
const RELAY_PORT = PHP_PORT + 1;
const AUTH = { user: 'owner', pass: 'a-good-long-password' };
const BASE = `http://127.0.0.1:${PHP_PORT}`;
const basic = 'Basic ' + Buffer.from(`${AUTH.user}:${AUTH.pass}`).toString('base64');

let passCount = 0;
let failCount = 0;
let finished = false;
process.on('exit', () => {
  if (!finished) { console.error('[FAIL] the test ended without finishing (no summary was reached)'); process.exitCode = 1; }
});
function check(name, cond, detail) {
  if (cond) { passCount += 1; console.log(`[PASS] ${name}`); }
  else { failCount += 1; console.error(`[FAIL] ${name}${detail ? ' -- ' + detail : ''}`); }
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
async function waitFor(fn, ms = 6000) {
  const end = Date.now() + ms;
  for (;;) { const v = await fn(); if (v) return v; if (Date.now() > end) return null; await sleep(50); }
}

function nodeFetch(url, opts = {}) {
  return new Promise((resolve, reject) => {
    const req = http.request(url, { method: opts.method || 'GET', headers: opts.headers || {} }, (res) => {
      let data = '';
      res.setEncoding('utf8');
      res.on('data', (c) => { data += c; });
      res.on('end', () => resolve({
        ok: res.statusCode >= 200 && res.statusCode < 300,
        status: res.statusCode,
        headers: { get: (k) => res.headers[String(k).toLowerCase()] || null },
        text: () => Promise.resolve(data),
        json: () => Promise.resolve().then(() => JSON.parse(data)),
      }));
    });
    req.on('error', reject);
    req.setTimeout(20000, () => req.destroy(new Error('request timed out')));
    if (opts.body) req.write(opts.body);
    req.end();
  });
}

// The detector readings the relay pushes on the mux.php connection, keyed by camera (see fake_mux.js).
// scene.map = { step, cols, rows, cells } - cells the row-major per-cell change bytes, standard base64.
const detectors = (map) => ({
  cam1: { state: 'online', online: true, hasPicture: true, connected: true, ageMs: 100, pictureAgeMs: 100, ip: '10.0.0.7', message: '',
    report: { ip: '10.0.0.7', fw: 'abc', rssi: -66, ssid: 'DetNet', uptimeMs: 5000,
      scene: Object.assign({ state: 'active', brightness: 100, motion: 10, darkBelow: 40, motionAtLeast: 300, holdS: 10, area: { x0: 0, y0: 0, x1: 95, y1: 95 } }, map ? { map } : {}),
      person: { score: 0.1, detectAt: 0.6, clearAt: 0.5, detected: false }, gpio: { pin: 13, high: false }, link: { frames: 1, jpegFails: 0, reconnects: 0, heap: 90000 } },
    wifi: { ssid: 'DetNet', rssi: -66, ageMs: 4000 }, view: { supported: true, wanted: true } },
});

// A recording 2d context: everything the page paints on a det-map canvas lands here, in order.
function installCanvasSpy(window) {
  const ops = [];   // { canvas, op: 'clear'|'fill', fillStyle, x, y, w, h } in call order
  window.HTMLCanvasElement.prototype.getContext = function () {
    const canvas = this;
    return {
      clearRect() { ops.push({ canvas, op: 'clear' }); },
      fillRect(x, y, w, h) { ops.push({ canvas, op: 'fill', fillStyle: this.fillStyle, x, y, w, h }); },
    };
  };
  return ops;
}
// The fill squares painted on one canvas, in order.
const fills = (ops, canvas) => ops.filter((o) => o.op === 'fill' && o.canvas === canvas);
const clears = (ops, canvas) => ops.filter((o) => o.op === 'clear' && o.canvas === canvas);
// rgba(116,200,0,0.09) → { r, g, b, a } (what the page must have put in fillStyle).
function parseFill(style) {
  const m = /^rgba\((\d+),(\d+),(\d+),([\d.]+)\)$/.exec(String(style));
  return m ? { r: Number(m[1]), g: Number(m[2]), b: Number(m[3]), a: m[4] } : null;
}
// The landed #169 colour ramp, re-implemented here from its comment: green → yellow → red as v grows.
const rampR = (v) => Math.round(80 + 175 * Math.min(1, v * 2));
const rampG = (v) => Math.round(220 - 200 * v);

function startRelay() {
  return new Promise((resolve) => {
    const server = http.createServer((req, res) => {
      res.setHeader('Content-Type', 'application/json');
      res.end('{}');   // (all the page asks of it at load is the recording counts)
    });
    server.listen(RELAY_PORT, '127.0.0.1', () => resolve(server));
  });
}
function makeDashboard() {
  const dir = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'e2e-mapdom-')));
  spawnSync('cp', ['-r', DASH_SRC + '/.', dir]);
  fs.rmSync(path.join(dir, 'config.php'), { force: true });
  const cams = [
    { id: 'cam1', name: 'Front door', icon: '📷', detector: 'det-1' },
    { id: 'cam2', name: 'Garden', icon: '📷' },
  ];
  fs.writeFileSync(path.join(dir, 'config.php'),
    `<?php return ['auth_user' => '${AUTH.user}', 'auth_pass' => '${AUTH.pass}', 'relay_url' => 'http://127.0.0.1:${RELAY_PORT}', 'cameras' => json_decode(${JSON.stringify(JSON.stringify(cams))}, true)];\n`);
  return dir;
}
function startPhp(dir) {
  return new Promise((resolve, reject) => {
    const child = spawn('php', ['-S', `127.0.0.1:${PHP_PORT}`, '-t', dir], { stdio: 'ignore', env: { ...process.env, PHP_CLI_SERVER_WORKERS: '4' } });
    child.on('exit', (code) => reject(new Error(`php -S exited early (code ${code})`)));
    const started = Date.now();
    (async () => {
      while (Date.now() - started < 5000) {
        const ok = await new Promise((r) => { const q = http.get(`${BASE}/`, () => r(true)); q.on('error', () => r(false)); });
        if (ok) return resolve(child);
        await sleep(100);
      }
      child.kill('SIGKILL');
      reject(new Error('php -S not ready in 5s'));
    })();
  });
}
function stopProc(child) {
  return new Promise((resolve) => {
    if (!child || child.exitCode !== null || child.signalCode !== null) return resolve();
    child.removeAllListeners('exit');
    child.once('exit', () => resolve());
    child.kill('SIGTERM');
    setTimeout(() => { try { child.kill('SIGKILL'); } catch (e) { /* dead */ } resolve(); }, 1500);
  });
}

async function main() {
  if (Number(process.versions.node.split('.')[0]) < 16) { console.log(`SKIP: this test needs Node 16 or newer (this is ${process.version}).`); finished = true; return; }
  if (!JSDOM) { console.log('SKIP: the jsdom package is not installed, or does not run on this Node (cd tests/dom && npm install).'); finished = true; return; }
  if (spawnSync('php', ['-v'], { stdio: 'ignore' }).status !== 0) { console.log('SKIP: php is not installed.'); finished = true; return; }
  let php; let relay; let dir; let dom;
  try {
    relay = await startRelay();
    dir = makeDashboard();
    php = await startPhp(dir);
    const html = await (await nodeFetch(`${BASE}/index.php`, { headers: { Authorization: basic } })).text();

    let mux; let ops;
    dom = new JSDOM(html, {
      url: `${BASE}/index.php`, runScripts: 'dangerously', resources: pageScriptLoader(jsdomModule, ['toast.js', 'wifi-info.js', 'camera-offline.js', 'alarm-chain.js', 'busy.js', 'device-info.js', 'stable-text.js', 'switch-status.js', 'alarm-sounds.js']), pretendToBeVisual: true,
      beforeParse(window) {
        mux = installFakeMux(window);
        ops = installCanvasSpy(window);   // jsdom has no canvas: the real painting code records here
        window.confirm = () => false;
        window.alert = () => {};
        window.fetch = (u, opts = {}) => nodeFetch(new URL(u, `${BASE}/index.php`).toString(), { method: opts.method, body: opts.body, headers: { ...(opts.headers || {}), Authorization: basic } });
      },
    });
    const { window } = dom;
    const doc = window.document;
    const $ = (id) => doc.getElementById(id);
    const cv = $('detmap-cam1');

    check('the detector canvas exists on the page, at the raster size the schema names', !!cv && cv.width === 96 && cv.height === 96 && cv.hidden, cv && `${cv.width}x${cv.height} hidden=${cv.hidden}`);

    // ── the map arrives on the pushed readings (the real path: mux.php → renderDetector → renderMotionMap) ──
    check('the page opens its one mux connection', !!(await waitFor(() => mux.options)));
    mux.pushCameraStatus({ cam1: { lastSeen: null, recording: false, recordingCount: 0 } });
    // 2x2 raster, step 48: byte 0 (no motion), then 26, 128, 255 row-major - a whisper, a half, a full hit.
    const cells = [0, 26, 128, 255];
    const cellsB64 = Buffer.from(cells).toString('base64');
    mux.pushStatus(detectors({ step: 48, cols: 2, rows: 2, cells: cellsB64 }));

    const painted = await waitFor(() => cv.hidden === false && fills(ops, cv).length === 3);
    check('a map on the readings unhides the canvas and paints every moved cell', !!painted, `${fills(ops, cv).length} squares painted, hidden=${cv.hidden}`);

    // ── where and what: the zero cell is skipped, the squares sit row-major on the step grid ──
    const square = fills(ops, cv);
    check('the no-motion cell is not painted at all (only the three that moved)', square.length === 3, JSON.stringify(square.map((s) => s.fillStyle)));
    check('the squares sit row-major on the step grid, each exactly one cell wide',
      square[0].x === 48 && square[0].y === 0 && square[1].x === 0 && square[1].y === 48 && square[2].x === 48 && square[2].y === 48
        && square.every((s) => s.w === 48 && s.h === 48), JSON.stringify(square.map((s) => [s.x, s.y, s.w, s.h])));

    // ── the colour ramp (#169) stands ──
    const styles = square.map((s) => parseFill(s.fillStyle));
    check('every square carries a rgba() fill', styles.every(Boolean), JSON.stringify(square.map((s) => s.fillStyle)));
    check('the colour keeps the landed ramp: green (a little) → yellow → red (a lot)',
      styles[0].r === rampR(26 / 255) && styles[0].g === rampG(26 / 255) && styles[0].b === 0
        && styles[1].r === rampR(128 / 255) && styles[1].g === rampG(128 / 255)
        && styles[2].r === 255 && styles[2].g === rampG(1) && styles[2].b === 0, JSON.stringify(styles));

    // ── #276: the transparency is the motion ──
    const moved = cells.filter((b) => b > 0);   // the squares, in paint order = the non-zero cells row-major
    const a = (byte) => Number(styles[moved.indexOf(byte)].a);
    check('the strongest cell paints at the 0.90 ceiling the map always had (the picture never fully disappears)', a(255) === 0.9, String(styles[2].a));
    check('a half-motion cell paints at half the ceiling, not at the old one-size floor', a(128) === 0.45 && a(128) < 0.5, String(styles[1].a));
    check('a whisper of motion paints almost invisible (the pre-#276 map started every square at 0.35)', a(26) === 0.09 && a(26) <= 0.15, String(styles[0].a));
    check('the transparency strictly follows the motion: the more a cell moved the more solid it is', a(26) < a(128) && a(128) < a(255), JSON.stringify(styles.map((s) => s.a)));

    // ── the smallest non-zero byte: a whisper below the first decimal shows nothing, honestly ──
    ops.length = 0;
    window.renderDetector('cam1', detectors({ step: 48, cols: 1, rows: 1, cells: Buffer.from([1]).toString('base64') }).cam1);
    const tiny = fills(ops, cv);
    check('the smallest motion byte still paints (the cell moved), at alpha 0.00 - invisible, as the rule says', tiny.length === 1 && parseFill(tiny[0].fillStyle).a === '0.00', tiny[0] && tiny[0].fillStyle);

    // ── the map follows the readings away again (the old contracts stand) ──
    ops.length = 0;
    window.renderDetector('cam1', detectors(null).cam1);
    check('no map (the setting is off): the canvas hides itself and is cleared again', cv.hidden && clears(ops, cv).length === 1 && fills(ops, cv).length === 0, `hidden=${cv.hidden} clears=${clears(ops, cv).length} fills=${fills(ops, cv).length}`);

    ops.length = 0;
    window.renderDetector('cam1', detectors({ step: 10, cols: 10, rows: 10, cells: 'AAAA' }).cam1);
    check('a map whose byte count does not fill its raster: hidden, nothing painted (a hidden canvas carries nothing visible, so no clear is owed)', cv.hidden && fills(ops, cv).length === 0, `hidden=${cv.hidden} fills=${fills(ops, cv).length}`);

    ops.length = 0;
    window.renderDetector('cam1', detectors({ step: 48, cols: 2, rows: 2, cells: '!!!not-base64!!!' }).cam1);
    check('a map of junk base64: hidden, nothing painted, no crash', cv.hidden && fills(ops, cv).length === 0, `hidden=${cv.hidden} fills=${fills(ops, cv).length}`);

    // ── a map without step still lands on the default grid (canvas width / cols) ──
    ops.length = 0;
    window.renderDetector('cam1', detectors({ cols: 2, rows: 2, cells: Buffer.from([255, 255, 255, 255]).toString('base64') }).cam1);
    const nos = fills(ops, cv);
    check('a map without step falls back to the canvas raster (96 / 2 = 48)', nos.length === 4 && nos.every((s) => s.w === 48 && s.h === 48), nos.length ? JSON.stringify([nos[0].x, nos[0].y, nos[0].w]) : 'none');

    // ── a DOM without canvas support draws nothing instead of crashing (#247) ──
    const realGet = window.HTMLCanvasElement.prototype.getContext;
    window.HTMLCanvasElement.prototype.getContext = null;
    let survived = true;
    try { window.renderDetector('cam1', detectors({ step: 48, cols: 2, rows: 2, cells: cellsB64 }).cam1); } catch (e) { survived = false; }
    window.HTMLCanvasElement.prototype.getContext = realGet;
    check('a DOM without canvas support (jsdom without the spy): nothing drawn, no crash (the canvas keeps its last state, the map just does not draw there)', survived, `survived=${survived}`);

    // ── the visitor is told the rule ──
    check('the canvas tooltip says the transparency follows the motion', /the stronger the motion the more solid the colour/.test(cv.title), cv.title);
    const note = $('detmotionmap-cam1');
    check('the MOTION line says it too', !!note && /the stronger the motion the more solid the colour/.test(note.textContent), note && note.textContent);
    check('a camera without a detector has no motion map at all', $('detmap-cam2') === null);
  } finally {
    closeWindow(dom);
    await stopProc(php);
    if (relay) await new Promise((r) => relay.close(r));
    if (dir) fs.rmSync(dir, { recursive: true, force: true });
  }
}

main().then(() => {
  finished = true;
  console.log(`\n${passCount} passed, ${failCount} failed`);
  process.exitCode = failCount === 0 ? 0 : 1;
}).catch((err) => { finished = true; console.error(`[FAIL] ${err.stack || err}`); process.exitCode = 1; });
