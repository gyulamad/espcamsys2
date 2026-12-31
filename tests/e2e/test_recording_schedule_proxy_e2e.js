'use strict';
// test_recording_schedule_proxy_e2e.js — end-to-end check of the dashboard's recording-schedule
// proxy (php/cameras/recording-schedule.php, #218): a REAL PHP server in front of a fake relay
// that records exactly what it is sent.
//
// The scheduler stores the per-camera OFF windows on the relay and the dashboard only proxies,
// so the proxy has to be strict exactly like the switch's is. This checks that:
//   - without the dashboard login it is refused (401), and without the custom X-Requested-With
//     header (or with a different one) it is refused (403) — a page on another website can't
//     rewrite the schedule with the login the browser has cached
//   - only GET and POST are accepted (405)
//   - with no relay_control_key configured it refuses (503) instead of sending an
//     unauthenticated request; an empty key counts as not configured; a key with a line break
//     (header injection) is refused (500)
//   - a valid POST reaches the relay as the right call — POST /recording/schedule/camera/<id>
//     with the JSON body {"entries":[...]} CHECKED and NORMALIZED (whole numbers), the control
//     key in X-Control-Key, and WHO is acting (X-Actor) — and the relay's answer comes back
//   - a GET reaches the relay as GET /recording/schedule and is answered
//   - nonsense never reaches the relay: an unknown camera (404), no cam (400), entries not a
//     list (400), an entry with h 24 / m 60 / minutes 0 / fractional / not a number (400),
//     and entries that are not whole numbers are never forwarded
//   - the control key never reaches the browser, in any response
//   - an unreachable relay is a 502
//
// Needs `php` on PATH (skips with a message if not). Own ports, a throwaway copy of the
// dashboard with a generated config.php (your real one is never read), everything removed
// afterwards. Core modules only.
//
// Usage:  node tests/e2e/test_recording_schedule_proxy_e2e.js
//         E2E_SCHED_PORT=19370 E2E_SCHED_RELAY_PORT=19371 node ...

const fs = require('fs');
const nodeHttp = require('http');
const os = require('os');
const path = require('path');
const { spawn, spawnSync } = require('child_process');

const DASH_SRC = path.join(__dirname, '../../php/cameras');
const PHP_PORT = Number(process.env.E2E_SCHED_PORT || 19370);
const RELAY_PORT = Number(process.env.E2E_SCHED_RELAY_PORT || 19371);
const DEAD_PORT = Number(process.env.E2E_SCHED_DEAD_PORT || 19372);
const AUTH = { user: 'e2e-user', pass: 'e2e-pass' };
const KEY = 'a-long-secret-control-key-0123456789';
const CAMS = ['e2e-cam-a', 'e2e-cam-b'];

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
function summarize() {
  finished = true;
  console.log(`\n${passCount} passed, ${failCount} failed`);
  process.exitCode = failCount === 0 ? 0 : 1;
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

// A throwaway copy of the dashboard with a generated config.
// `keyPhp` is the PHP expression for relay_control_key (or null to leave it out entirely).
function makeDashboard(relayUrl, keyPhp) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'e2e-sched-'));
  spawnSync('cp', ['-r', DASH_SRC + '/.', dir]);
  fs.rmSync(path.join(dir, 'config.php'), { force: true });
  const cams = CAMS.map((id) => `['id' => '${id}', 'name' => '${id}', 'icon' => '📷']`).join(', ');
  const keyLine = keyPhp === null ? '' : `'relay_control_key' => ${keyPhp}, `;
  fs.writeFileSync(path.join(dir, 'config.php'),
    `<?php return ['auth_user' => '${AUTH.user}', 'auth_pass' => '${AUTH.pass}', 'relay_url' => '${relayUrl}', ${keyLine}'cameras' => [${cams}]];\n`);
  return dir;
}

function startPhp(docroot) {
  return new Promise((resolve, reject) => {
    const child = spawn('php', ['-S', `127.0.0.1:${PHP_PORT}`, '-t', docroot], { stdio: ['ignore', 'pipe', 'pipe'] });
    let out = '';
    child.stdout.on('data', (d) => { out += d.toString(); });
    child.stderr.on('data', (d) => { out += d.toString(); });
    child.on('exit', (code) => reject(new Error(`php -S exited early (code ${code}): ${out}`)));
    const started = Date.now();
    (async () => {
      while (Date.now() - started < 5000) {
        const ok = await new Promise((r) => { const q = nodeHttp.get(`http://127.0.0.1:${PHP_PORT}/`, () => r(true)); q.on('error', () => r(false)); });
        if (ok) return resolve(child);
        await sleep(100);
      }
      child.kill('SIGKILL');
      reject(new Error(`php -S not ready in 5s: ${out}`));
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

// What the fake relay saw, and what it answers.
const seen = [];
const scheduleCalls = () => seen.filter((x) => x.url.startsWith('/recording/schedule')).length;
let relayAnswer = { status: 200, body: { ok: true } };
function startFakeRelay() {
  return new Promise((resolve) => {
    const server = nodeHttp.createServer((req, res) => {
      let body = '';
      req.on('data', (c) => { body += c; });
      req.on('end', () => {
        seen.push({ method: req.method, url: req.url, headers: req.headers, body });
        res.statusCode = relayAnswer.status;
        res.setHeader('Content-Type', 'application/json');
        res.end(JSON.stringify(relayAnswer.body));
      });
    });
    server.listen(RELAY_PORT, '127.0.0.1', () => resolve(server));
  });
}

// A request to the dashboard. opts: { method, auth (default true), ajax (default true), body (object for JSON) }
function dash(pathName, { method = 'POST', auth = true, ajax = true, headers = {}, body = null } = {}) {
  return new Promise((resolve, reject) => {
    const h = Object.assign({}, headers);
    if (auth) h.Authorization = 'Basic ' + Buffer.from(`${AUTH.user}:${AUTH.pass}`).toString('base64');
    if (ajax === true) h['X-Requested-With'] = 'camdash';
    else if (typeof ajax === 'string') h['X-Requested-With'] = ajax;
    const payload = body === null ? null : JSON.stringify(body);
    if (payload !== null) { h['Content-Type'] = 'application/json'; h['Content-Length'] = Buffer.byteLength(payload); }
    else if (method === 'POST') h['Content-Length'] = 0;
    const req = nodeHttp.request(`http://127.0.0.1:${PHP_PORT}/${pathName}`, { method, headers: h }, (res) => {
      let data = '';
      res.setEncoding('utf8');
      res.on('data', (c) => { data += c; });
      res.on('end', () => {
        let json = null;
        try { json = JSON.parse(data); } catch (e) { /* not JSON */ }
        resolve({ status: res.statusCode, json, text: data });
      });
    });
    req.on('error', reject);
    req.setTimeout(15000, () => req.destroy(new Error('request timed out')));
    if (payload !== null) req.write(payload);
    req.end();
  });
}

async function main() {
  if (spawnSync('php', ['-v'], { stdio: 'ignore' }).status !== 0) {
    console.log('SKIP: php is not installed — cannot run the dashboard proxy.');
    finished = true;
    return;
  }
  const dirs = [];
  let php; let relay;
  try {
    relay = await startFakeRelay();
    let docroot = makeDashboard(`http://127.0.0.1:${RELAY_PORT}`, `'${KEY}'`);
    dirs.push(docroot);
    php = await startPhp(docroot);

    // ── who may call it ─────────────────────────────────────────────
    let r = await dash('recording-schedule.php', { method: 'GET', auth: false });
    check('without the dashboard login: refused (401)', r.status === 401, `status=${r.status}`);
    r = await dash('recording-schedule.php', { body: { cam: 'e2e-cam-a', entries: [] }, ajax: false });
    check('logged in but WITHOUT the dashboard\'s request header (what a page on another website would send): refused (403)', r.status === 403 && r.json && r.json.error, JSON.stringify(r));
    r = await dash('recording-schedule.php', { body: { cam: 'e2e-cam-a', entries: [] }, ajax: 'XMLHttpRequest' });
    check('...a different X-Requested-With value does not pass either (403)', r.status === 403);
    r = await dash('recording-schedule.php', { method: 'PUT', body: { cam: 'e2e-cam-a', entries: [] } });
    check('only GET and POST are accepted (405)', r.status === 405, `status=${r.status}`);
    check('none of those reached the relay', scheduleCalls() === 0, JSON.stringify(seen));

    // ── a valid POST reaches the relay exactly ──────────────────────
    relayAnswer = { status: 200, body: { ok: true, camera: 'e2e-cam-a', entries: [{ h: 8, m: 30, minutes: 720 }] } };
    r = await dash('recording-schedule.php', { body: { cam: 'e2e-cam-a', entries: [{ h: 8, m: 30, minutes: 720 }] } });
    const s1 = seen[seen.length - 1];
    check('a valid schedule POST is answered with the relay\'s own JSON', r.status === 200 && r.json && r.json.ok === true && r.json.entries[0].h === 8, JSON.stringify(r));
    check('...as a POST to /recording/schedule/camera/<id> on the relay', s1 && s1.method === 'POST' && s1.url === '/recording/schedule/camera/e2e-cam-a', JSON.stringify(s1));
    check('...with a JSON body carrying exactly the validated entries', s1 && s1.body === '{"entries":[{"h":8,"m":30,"minutes":720}]}', JSON.stringify(s1 && s1.body));
    check('...carrying the control key in X-Control-Key (added by the server — the browser never sent it)', s1 && s1.headers['x-control-key'] === KEY, JSON.stringify(s1 && s1.headers));
    check('...and who is acting, for the relay\'s log', s1 && s1.headers['x-actor'] === `${AUTH.user}@127.0.0.1`, JSON.stringify(s1 && s1.headers['x-actor']));

    // numeric strings are normalized before they are sent (the relay stores whole numbers)
    r = await dash('recording-schedule.php', { body: { cam: 'e2e-cam-b', entries: [{ h: '7', m: '05', minutes: '60' }] } });
    check('numeric strings are accepted and sent as whole numbers', r.status === 200 && seen[seen.length - 1].body === '{"entries":[{"h":7,"m":5,"minutes":60}]}', JSON.stringify(seen[seen.length - 1]));

    // ── the GET read reaches the relay and is answered ──────────────
    relayAnswer = { status: 200, body: { ok: true, cameras: { 'e2e-cam-a': [{ h: 8, m: 30, minutes: 720 }] }, controlEnabled: true } };
    r = await dash('recording-schedule.php', { method: 'GET' });
    const s2 = seen[seen.length - 1];
    check('the GET reaches the relay as GET /recording/schedule', s2 && s2.method === 'GET' && s2.url === '/recording/schedule', JSON.stringify(s2));
    check('...and the schedules come back to the browser', r.status === 200 && r.json && r.json.ok === true && r.json.cameras['e2e-cam-a'][0].minutes === 720, JSON.stringify(r));

    // ── the relay's refusals are passed back faithfully ─────────────
    for (const [status, body] of [[401, { error: 'missing or wrong control key' }], [400, { error: 'entries must be a list' }]]) {
      relayAnswer = { status, body };
      r = await dash('recording-schedule.php', { body: { cam: 'e2e-cam-a', entries: [] } });
      check(`a ${status} from the relay comes back as ${status} with its message (so the page can explain it)`, r.status === status && r.json && r.json.error === body.error, JSON.stringify(r));
    }
    relayAnswer = { status: 200, body: { ok: true } };

    // ── nonsense never reaches the relay ────────────────────────────
    const before = scheduleCalls();
    const bad = [
      { body: { entries: [] }, why: 'no cam' },
      { body: { cam: 'no-such-camera', entries: [] }, why: 'unknown camera', status: 404 },
      { body: { cam: '../escape', entries: [] }, why: 'a path-smuggling cam is just unknown', status: 404 },
      { body: { cam: 'e2e-cam-a' }, why: 'entries missing' },
      { body: { cam: 'e2e-cam-a', entries: 'nope' }, why: 'entries not a list' },
      { body: { cam: 'e2e-cam-a', entries: [{ h: 24, m: 0, minutes: 10 }] }, why: 'hour out of range' },
      { body: { cam: 'e2e-cam-a', entries: [{ h: 8, m: 60, minutes: 10 }] }, why: 'minute out of range' },
      { body: { cam: 'e2e-cam-a', entries: [{ h: 8, m: 30, minutes: 0 }] }, why: 'no "forever"' },
      { body: { cam: 'e2e-cam-a', entries: [{ h: 8, m: 30, minutes: -5 }] }, why: 'negative minutes' },
      { body: { cam: 'e2e-cam-a', entries: [{ h: 8.5, m: 0, minutes: 10 }] }, why: 'fractional hour' },
      { body: { cam: 'e2e-cam-a', entries: [{ h: 8, m: 0, minutes: 10081 }] }, why: 'period over the cap' },
      { body: { cam: 'e2e-cam-a', entries: [{ h: 8, m: 0, minutes: 'ten' }] }, why: 'period not a number' },
      { body: { cam: 'e2e-cam-a', entries: [{ h: 8, m: 0, minutes: true }] }, why: 'period is a bool' },
      { body: { cam: 'e2e-cam-a', entries: new Array(65).fill({ h: 1, m: 0, minutes: 10 }) }, why: 'too many entries' },
    ];
    for (const { body, why, status } of bad) {
      r = await dash('recording-schedule.php', { body });
      check(`refused with ${status || 400}: ${why}`, r.status === (status || 400) && r.json && typeof r.json.error === 'string', JSON.stringify(r));
    }
    check('...and none of them was forwarded to the relay', scheduleCalls() === before, `forwarded ${scheduleCalls() - before}`);

    // ── the key never reaches the browser ───────────────────────────
    r = await dash('recording-schedule.php', { body: { cam: 'e2e-cam-a', entries: [] } });
    check('the control key is NOT in the proxy\'s response', !r.text.includes(KEY), r.text.slice(0, 200));

    // ── relay unreachable ───────────────────────────────────────────
    await stopProc(php);
    docroot = makeDashboard(`http://127.0.0.1:${DEAD_PORT}`, `'${KEY}'`);
    dirs.push(docroot);
    php = await startPhp(docroot);
    r = await dash('recording-schedule.php', { body: { cam: 'e2e-cam-a', entries: [] } });
    check('an unreachable relay is a 502, with a message', r.status === 502 && r.json && r.json.error, JSON.stringify(r));
    await stopProc(php);

    // ── not configured / unsafe key ─────────────────────────────────
    docroot = makeDashboard(`http://127.0.0.1:${RELAY_PORT}`, null);
    dirs.push(docroot);
    php = await startPhp(docroot);
    const n = scheduleCalls();
    r = await dash('recording-schedule.php', { body: { cam: 'e2e-cam-a', entries: [] } });
    check('no relay_control_key in config.php: refused (503) with instructions, NOT sent without a key', r.status === 503 && /relay_control_key/.test(r.json.error) && scheduleCalls() === n, JSON.stringify(r));
    await stopProc(php);

    docroot = makeDashboard(`http://127.0.0.1:${RELAY_PORT}`, `''`);
    dirs.push(docroot);
    php = await startPhp(docroot);
    r = await dash('recording-schedule.php', { body: { cam: 'e2e-cam-a', entries: [] } });
    check('an EMPTY relay_control_key is treated as not configured (503)', r.status === 503 && scheduleCalls() === n, JSON.stringify(r));
    await stopProc(php);

    docroot = makeDashboard(`http://127.0.0.1:${RELAY_PORT}`, `"k\\r\\nX-Evil: 1"`);
    dirs.push(docroot);
    php = await startPhp(docroot);
    r = await dash('recording-schedule.php', { body: { cam: 'e2e-cam-a', entries: [] } });
    check('a control key containing a line break (header injection) is refused (500) and nothing is sent', r.status === 500 && scheduleCalls() === n, JSON.stringify(r));
  } catch (err) {
    check('test run completed without an unexpected error', false, err.stack || err.message);
  } finally {
    await stopProc(php);
    if (relay) relay.close();
    for (const d of dirs) fs.rmSync(d, { recursive: true, force: true });
    summarize();
  }
}

main();
