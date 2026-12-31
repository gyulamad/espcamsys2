#!/usr/bin/env node
'use strict';
// test_recording_schedule_runtime_e2e.js — end-to-end check of the recording OFF SCHEDULER's
// enforcement against a REAL server.js, real HTTP, a real TCP "camera", and the real state,
// schedule and log files on disk (#218).
//
// The schedule says WHEN recording is OFF; the relay applies it. This checks that:
//   - a schedule is stored per camera (GET /recording/schedule) and refused when it is nonsense
//     (minutes 0 would leave the camera OFF forever — 400), or for a camera the relay doesn't know (404)
//   - a window that starts while the relay runs is applied by the tick: the camera goes OFF at the
//     window's start (within the 5s tick), for the window's period, and the log says it was the scheduler
//   - a hand ON during the running window CANCELS it: the camera stays ON (no re-OFF behind the
//     operator's back), the ON answer names the cancellation, and the log says so
//   - a window nobody cancelled switches the camera back ON by itself when its time is over
//     (that part is the plain timed switch — the scheduler only sets its end)
//   - the schedule survives the camera of a later day — an empty entries list removes it again
//
// Independent client, own ports, throwaway state/log/schedule files in a temp folder. Takes
// about 90 seconds (real time — the window is 60 seconds of real clock). Core modules only.
//
// Usage:  node tests/e2e/test_recording_schedule_runtime_e2e.js
//         E2E_SCHEDRT_PORT=19380 E2E_SCHEDRT_PUSH_PORT=19381 node ...

const fs = require('fs');
const net = require('net');
const nodeHttp = require('http');
const os = require('os');
const path = require('path');
const { spawn } = require('child_process');

const RELAY_DIR = path.join(__dirname, '../../nodejs/camera-relay');
const CONFIG_PATH = path.join(RELAY_DIR, 'config.js');
const PORT = Number(process.env.E2E_SCHEDRT_PORT || 19380);
const PUSH_PORT = Number(process.env.E2E_SCHEDRT_PUSH_PORT || 19381);
const CAM_KEY = 'e2e-cam-key';
const CONTROL_KEY = 'e2e-control-key-different-from-the-camera-key';

const A = 'e2e-sch-a', B = 'e2e-sch-b';
const MIN = 60000;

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

let createdTempConfig = false;
function startRelay(env) {
  if (!fs.existsSync(CONFIG_PATH)) {
    fs.writeFileSync(CONFIG_PATH, "module.exports = { port: 8080, pushPort: 8081, camKey: 'placeholder' };\n");
    createdTempConfig = true;
  }
  return new Promise((resolve, reject) => {
    const child = spawn('node', ['server.js'], {
      cwd: RELAY_DIR,
      env: Object.assign({}, process.env, { PORT: String(PORT), PUSH_PORT: String(PUSH_PORT), CAM_KEY, PREROLL_SECONDS: '3' }, env),
    });
    let out = '';
    let settled = false;
    const onData = (d) => {
      out += d.toString();
      if (!settled && out.includes(`raw push) listening on :${PUSH_PORT}`)) { settled = true; resolve({ child, output: () => out }); }
    };
    child.stdout.on('data', onData);
    child.stderr.on('data', onData);
    child.on('exit', (code) => { if (!settled) { settled = true; reject(new Error(`relay exited early (code ${code}):\n${out}`)); } });
    setTimeout(() => { if (!settled) { settled = true; child.kill('SIGKILL'); reject(new Error(`relay not ready in 5s:\n${out}`)); } }, 5000).unref();
  });
}
function stopRelay(relay) {
  return new Promise((resolve) => {
    const child = relay && relay.child;
    if (!child || child.exitCode !== null || child.signalCode !== null) return resolve();
    child.once('exit', () => resolve());
    child.kill('SIGTERM');
    setTimeout(() => { try { child.kill('SIGKILL'); } catch (e) { /* dead */ } resolve(); }, 2000);
  });
}

function request(method, urlPath, { headers = {}, body = null } = {}) {
  return new Promise((resolve, reject) => {
    const h = Object.assign({ 'Content-Length': 0 }, headers);
    if (body !== null) { h['Content-Type'] = 'application/json'; h['Content-Length'] = Buffer.byteLength(body); }
    const req = nodeHttp.request(`http://127.0.0.1:${PORT}${urlPath}`, { method, headers: h }, (res) => {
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
    req.setTimeout(8000, () => req.destroy(new Error('request timed out')));
    if (body !== null) req.write(body);
    req.end();
  });
}
const ctl = (p, extra) => request('POST', p, { headers: Object.assign({ 'X-Control-Key': CONTROL_KEY }, extra) });
const get = (p) => request('GET', p, { headers: { 'X-Control-Key': CONTROL_KEY } });
const postJson = (p, obj) => request('POST', p, { headers: { 'X-Control-Key': CONTROL_KEY, 'Content-Type': 'application/json' }, body: JSON.stringify(obj) });

// A fake camera on the raw push port: connects, then keeps the connection warm at 1 fps
// (the relay drops a completely idle push connection after a minute).
class FakeCamera {
  constructor(id) { this.id = id; this.timer = null; this.socket = null; }
  async connect() {
    const JPEG = fs.readFileSync(path.join(RELAY_DIR, 'testimage.jpg'));
    const frame = (() => { const h = Buffer.alloc(4); h.writeUInt32BE(JPEG.length, 0); return Buffer.concat([h, JPEG]); })();
    await new Promise((resolve, reject) => {
      this.socket = net.connect(PUSH_PORT, '127.0.0.1', () => { this.socket.write(`${this.id}\t${CAM_KEY}\n`); resolve(); });
      this.socket.on('error', reject);
    });
    this.socket.on('data', () => {});
    this.timer = setInterval(() => { if (this.socket && !this.socket.destroyed) this.socket.write(frame); }, 1000);
  }
  stop() { clearInterval(this.timer); if (this.socket) this.socket.destroy(); }
}

async function waitFor(fn, timeoutMs, stepMs = 200) {
  const end = Date.now() + timeoutMs;
  for (;;) {
    const v = await fn();
    if (v) return v;
    if (Date.now() > end) return null;
    await sleep(stepMs);
  }
}
const readFile = (f) => (fs.existsSync(f) ? fs.readFileSync(f, 'utf8') : '');
let LOG_FILE_PATH = '';
const logMatches = async (re, timeoutMs = 4000) => !!(await waitFor(() => re.test(readFile(LOG_FILE_PATH)), timeoutMs, 100));

async function main() {
  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'e2e-schedrt-'));
  const SWITCH_FILE = path.join(tmp, 'switch.json');
  const SCHEDULE_FILE = path.join(tmp, 'schedule.json');
  LOG_FILE_PATH = path.join(tmp, 'relay.log');
  let cam; let relay;
  try {
    relay = await startRelay({ CONTROL_KEY, SWITCH_FILE, SCHEDULE_FILE, LOG_FILE: LOG_FILE_PATH, LOG_LEVEL: 'INFO' });
    cam = new FakeCamera(A);
    await cam.connect();
    const camB = new FakeCamera(B);
    await camB.connect();

    // ── the schedule store ─────────────────────────────────────────
    let r = await get('/recording/schedule');
    check('a fresh relay has no schedules', r.status === 200 && r.json && r.json.ok && Object.keys(r.json.cameras).length === 0, JSON.stringify(r.json));

    r = await request('POST', '/recording/schedule/camera/no-such-cam', { headers: { 'X-Control-Key': CONTROL_KEY, 'Content-Type': 'application/json' }, body: '{"entries":[]}' });
    check('a schedule for a camera the relay does not know: refused (404)', r.status === 404, JSON.stringify(r));
    r = await postJson(`/recording/schedule/camera/${A}`, { entries: [{ h: 8, m: 30, minutes: 0 }] });
    check('a window without an end is refused (400) — the scheduler exists to prevent exactly that', r.status === 400 && /forever/.test(r.json.error), JSON.stringify(r));
    r = await postJson(`/recording/schedule/camera/${A}`, { entries: [{ h: 24, m: 0, minutes: 10 }] });
    check('hour 24 is refused (400)', r.status === 400, JSON.stringify(r));

    // ── a window starting in about a minute, 60 seconds long ───────
    // (the next full minute: no race with the current one rolling over)
    const start = (() => { const d = new Date(Date.now() + 61 * 1000); d.setSeconds(0, 0); return d; })();
    const entry = { h: start.getHours(), m: start.getMinutes(), minutes: 1 };
    const startMs = start.getTime();
    const endMs = startMs + 60000;
    r = await postJson(`/recording/schedule/camera/${A}`, { entries: [entry] });
    check('the schedule is stored and answered as it will be applied', r.status === 200 && r.json.ok && r.json.entries[0].h === entry.h && r.json.entries[0].m === entry.m, JSON.stringify(r.json));
    r = await postJson(`/recording/schedule/camera/${B}`, { entries: [Object.assign({}, entry)] });
    check('...stored for the second camera too', r.status === 200, JSON.stringify(r.json));
    r = await get('/recording/schedule');
    check('GET shows both cameras\' schedules', r.json.cameras[A].length === 1 && r.json.cameras[B].length === 1, JSON.stringify(r.json.cameras));

    // ── the tick applies the window when it starts ─────────────────
    const offSeen = await waitFor(async () => {
      const s = await get('/recording/state');
      return s.json && s.json.off[A] && s.json.off[B] ? s.json.off : null;
    }, Math.max(1000, endMs - Date.now() + 15000));
    check('both cameras went OFF when the window started (within the tick)', !!offSeen, JSON.stringify(offSeen && offSeen[A]));
    check('...for the window\'s remaining time (until its end, rounded up to the minute)', !!offSeen && Math.abs(new Date(offSeen[A].until).getTime() - endMs) < 61000, JSON.stringify(offSeen && offSeen[A]));
    check('the log says the scheduler did it (not a hand OFF)', await logMatches(new RegExp(`scheduled recording OFF applied \\(daily ${String(entry.h).padStart(2, '0')}:${String(entry.m).padStart(2, '0')}`)), '');

    // ── a hand ON cancels the running window ───────────────────────
    const onAnswer = await ctl(`/recording/camera/${A}/on`);
    check('the hand ON is answered', onAnswer.status === 200 && onAnswer.json.ok, JSON.stringify(onAnswer.json));
    check('...naming the cancelled scheduled window', Array.isArray(onAnswer.json.cancelledWindows) && onAnswer.json.cancelledWindows.includes(A), JSON.stringify(onAnswer.json));
    check('the log says the window was cancelled', await logMatches(new RegExp(`hand ON cancelled today's scheduled OFF window \\(daily ${String(entry.h).padStart(2, '0')}:${String(entry.m).padStart(2, '0')}`)), '');
    check('the camera stays ON right after the cancel (no re-OFF behind the operator\'s back)', !!(await (async () => { const s = await get('/recording/state'); return s.json && !s.json.off[A]; })()), '');

    // ── the window nobody cancelled switches back ON by itself ─────
    const bBackOn = await waitFor(async () => {
      const s = await get('/recording/state');
      return s.json && !s.json.off[B] && Date.now() >= endMs ? true : null;
    }, Math.max(1000, endMs - Date.now() + 20000));
    check('the uncancelled camera is back ON when its window is over', !!bBackOn, '');
    // ...and the cancelled one stayed ON across the window's end:
    const sEnd = await get('/recording/state');
    check('...and the cancelled camera STAYED ON past the window\'s end', sEnd.json && !sEnd.json.off[A], JSON.stringify(sEnd.json.off));

    // ── removing a schedule ────────────────────────────────────────
    r = await postJson(`/recording/schedule/camera/${A}`, { entries: [] });
    check('an empty entries list removes the camera\'s schedule', r.status === 200 && r.json.ok && r.json.entries.length === 0, JSON.stringify(r.json));
    r = await get('/recording/schedule');
    check('GET no longer lists it', !r.json.cameras[A], JSON.stringify(r.json.cameras));

    check('the schedule file was written (it survives a restart)', fs.existsSync(SCHEDULE_FILE), SCHEDULE_FILE);
    check('...with today\'s cancelled window in it (so a restart will not re-OFF today)', /cancelled/.test(readFile(SCHEDULE_FILE)), readFile(SCHEDULE_FILE).slice(0, 200));
  } catch (err) {
    check('test run completed without an unexpected error', false, err.stack || err.message);
  } finally {
    if (cam) cam.stop();
    await stopRelay(relay);
    fs.rmSync(tmp, { recursive: true, force: true });
    if (createdTempConfig) fs.rmSync(CONFIG_PATH, { force: true });
    summarize();
  }
}

main();
