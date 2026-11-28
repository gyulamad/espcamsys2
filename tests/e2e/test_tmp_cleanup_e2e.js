#!/usr/bin/env node
'use strict';
// test_tmp_cleanup_e2e.js — the leftover recording temp folder cleanup (#194) against the REAL relay:
//
//   1. a `.tmp_<two days ago>/` folder with frame files in a camera's recordings folder is GONE shortly after
//      the relay boots (the boot sweep), and the relay's log names the removal (camera, folder, frame count);
//   2. a `.tmp_` folder younger than the window stays (a recording in progress looks exactly like this);
//   3. a folder with no parsable stamp in its name is dated by its mtime — an old one goes with it;
//   4. nothing that is not a `.tmp_` folder inside a camera folder is touched (clips, the archive, a stray
//      file) — and a `.tmp_` folder directly in the recordings root is nobody's business;
//   5. with TMP_RETENTION_HOURS=0 the sweep is off: even the two-days-old folder survives the boot pass.
//
// No php and no browser needed: the dashboard is not part of this. Needs `npm install` in
// nodejs/camera-relay/ (the relay's own dependencies). Runs on its own ports, points the relay's log and
// settings at throwaway files in a temp folder (your real config.js is never read or touched), and cleans up
// everything it creates. Core modules only.
//
// Usage:  node tests/e2e/test_tmp_cleanup_e2e.js
//         E2E_TMP_PORT=19440 E2E_TMP_PUSH_PORT=19441 node ...
// Exit code: 0 if every check passed, 1 otherwise.

const fs = require('fs');
const os = require('os');
const path = require('path');
const { spawn } = require('child_process');

const RELAY_DIR = path.join(__dirname, '../../nodejs/camera-relay');
const CONFIG_PATH = path.join(RELAY_DIR, 'config.js');
const RECORDINGS_DIR = path.join(RELAY_DIR, 'recordings');

const RELAY_PORT = Number(process.env.E2E_TMP_PORT || 19440);
const PUSH_PORT = Number(process.env.E2E_TMP_PUSH_PORT || 19441);

const CAMS = ['e2e-tmp-a', 'e2e-tmp-b'];
const HOUR = 60 * 60 * 1000;
const OLD = Date.now() - 48 * HOUR;     // way past the default 24h window
const YOUNG = Date.now() - 5 * 1000;    // a recording "in progress"
const stampName = (ms) => `.tmp_${new Date(ms).toISOString().replace(/[:.]/g, '-')}`;
const OLD_NAME = stampName(OLD);
const YOUNG_NAME = stampName(YOUNG);
const UNDATED_NAME = '.tmp_not_a_stamp';

let passCount = 0;
let failCount = 0;
let finished = false; // set once the run reaches its summary (or deliberately skips)
// Safety net: if the process ever ends WITHOUT reaching the summary, that must read as a failure, not a pass.
process.on('exit', () => {
  if (!finished) {
    console.error('[FAIL] the test ended without finishing (no summary was reached)');
    process.exitCode = 1;
  }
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

async function waitFor(fn, timeoutMs, stepMs = 250) {
  const end = Date.now() + timeoutMs;
  for (;;) {
    const v = await fn();
    if (v) return v;
    if (Date.now() > end) return null;
    await sleep(stepMs);
  }
}

// Boots the real server.js with throwaway config/keys and a log file the test can read. Resolves once the
// push port is announced (the boot sweep runs 2s after that).
function startRelay(workDir, extraEnv = {}) {
  return new Promise((resolve, reject) => {
    if (!fs.existsSync(CONFIG_PATH)) {
      fs.writeFileSync(CONFIG_PATH, "module.exports = { port: 8080, pushPort: 8081, camKey: 'placeholder' };\n");
      createdTempConfig = true;
    }
    const child = spawn('node', ['server.js'], {
      cwd: RELAY_DIR,
      env: Object.assign({}, process.env, {
        PORT: String(RELAY_PORT), PUSH_PORT: String(PUSH_PORT), CAM_KEY: 'e2e-key', CONTROL_KEY: 'e2e-control-key',
        SETTINGS_FILE: path.join(workDir, 'settings.json'),
        LOG_FILE: path.join(workDir, 'relay.log'),
        SWITCH_FILE: path.join(workDir, 'switch.json'),
      }, extraEnv),
    });
    let out = '';
    const onData = (d) => { out += d.toString(); };
    child.stdout.on('data', onData);
    child.stderr.on('data', onData);
    child.on('exit', (code) => reject(new Error(`relay exited early (code ${code}): ${out}`)));
    const ready = Date.now() + 8000;
    const poll = setInterval(() => {
      if (out.includes(`raw push) listening on :${PUSH_PORT}`)) { clearInterval(poll); resolve({ child, logPath: path.join(workDir, 'relay.log'), out }); }
      else if (Date.now() > ready) { clearInterval(poll); reject(new Error(`relay not ready in 8s: ${out}`)); }
    }, 100);
  });
}

// Stops a child process and resolves once it is gone (see test_dashboard_counts_e2e.js for the checks that
// make this safe on a child a signal already ended).
function stopProc(child) {
  return new Promise((resolve) => {
    if (!child || child.exitCode !== null || child.signalCode !== null) return resolve();
    child.removeAllListeners('exit');
    child.once('exit', () => resolve());
    child.kill('SIGTERM');
    setTimeout(() => { try { child.kill('SIGKILL'); } catch (e) { /* dead */ } resolve(); }, 1500);
  });
}

function makeCam(cam) { fs.mkdirSync(path.join(RECORDINGS_DIR, cam), { recursive: true }); }
function makeTemp(cam, name, frames) {
  const dir = path.join(RECORDINGS_DIR, cam, name);
  fs.mkdirSync(dir, { recursive: true });
  for (let i = 1; i <= (frames || 1); i++) fs.writeFileSync(path.join(dir, `frame_${String(i).padStart(6, '0')}.jpg`), 'x');
  return dir;
}
const exists = (p) => fs.existsSync(p);
const camPath = (cam, name) => path.join(RECORDINGS_DIR, cam, name);

let createdTempConfig = false;

async function main() {
  if (!fs.existsSync(path.join(RELAY_DIR, 'node_modules', 'express'))) {
    check('relay dependencies are installed', false, `run "npm install" in ${RELAY_DIR} first`);
    summarize();
    return;
  }

  const preexisting = new Set(CAMS.filter((id) => exists(path.join(RECORDINGS_DIR, id))));
  const work1 = fs.mkdtempSync(path.join(os.tmpdir(), 'e2e-tmp1-'));
  const work2 = fs.mkdtempSync(path.join(os.tmpdir(), 'e2e-tmp2-'));
  let relay1;
  let relay2;
  let rootTmp = null;
  try {
    // ── the fixtures ────────────────────────────────────────────────
    // cam-a: the whole story — an old leftover (3 frames), a young one (a recording "in progress"), an
    // undated one (no stamp in the name, mtime pushed back three days so an mtime fallback would delete it),
    // a finished clip and the archive that must not be touched.
    makeCam('e2e-tmp-a');
    const oldDir = makeTemp('e2e-tmp-a', OLD_NAME, 3);
    const youngDir = makeTemp('e2e-tmp-a', YOUNG_NAME, 1);
    const undatedDir = makeTemp('e2e-tmp-a', UNDATED_NAME, 1);
    fs.utimesSync(undatedDir, new Date(Date.now() - 72 * HOUR), new Date(Date.now() - 72 * HOUR));
    const clip = camPath('e2e-tmp-a', 'e2e-tmp-a_20261128.mp4');
    fs.writeFileSync(clip, 'x');
    const archive = camPath('e2e-tmp-a', 'no-person');
    fs.mkdirSync(archive, { recursive: true });
    fs.writeFileSync(path.join(archive, 'kept.mp4'), 'x');
    // cam-b: one old leftover (its removal must be reported for its own camera)…
    makeCam('e2e-tmp-b');
    const oldB = makeTemp('e2e-tmp-b', OLD_NAME, 1);
    // …and a `.tmp_` folder directly in the RECORDINGS root: startRecording never writes one there, so the
    // sweep (which walks camera folders) must leave it alone.
    rootTmp = path.join(RECORDINGS_DIR, OLD_NAME);
    fs.mkdirSync(rootTmp, { recursive: true });

    // ── boot #1: the default window ─────────────────────────────────
    relay1 = await startRelay(work1);
    const gone = await waitFor(() => !exists(oldDir) && !exists(oldB), 15000);
    check('the two-days-old leftover in cam-a is gone shortly after boot', gone !== null && !exists(oldDir));
    check('the two-days-old leftover in cam-b is gone too', !exists(oldB));

    check('the young .tmp_ folder (a recording "in progress") stays', exists(youngDir));
    check('a non-stamp folder dated by its old mtime goes too (the mtime fallback)', !exists(undatedDir));
    check('the finished clip stays', exists(clip));
    check('the archive stays', exists(path.join(archive, 'kept.mp4')));
    check('a .tmp_ folder directly in the recordings root is untouched', exists(rootTmp));

    await waitFor(() => exists(relay1.logPath) && fs.readFileSync(relay1.logPath, 'utf8').includes('removed the leftover recording temp folder'), 8000);
    const log1 = exists(relay1.logPath) ? fs.readFileSync(relay1.logPath, 'utf8') : '';
    check('the log names the removal (camera a, folder, frame count)', log1.includes('e2e-tmp-a') && log1.includes(OLD_NAME) && log1.includes('3 frame file(s)'), log1.slice(-400));
    check('the log names the removal for camera b as well', log1.includes('e2e-tmp-b'));

    await stopProc(relay1.child);
    relay1 = null;

    // ── boot #2: tmpRetentionHours=0 switches the sweep off ─────────
    makeTemp('e2e-tmp-a', OLD_NAME, 1); // the same old leftover again
    relay2 = await startRelay(work2, { TMP_RETENTION_HOURS: '0' });
    await sleep(5000); // longer than the 2s the boot sweep would wait at
    check('with tmpRetentionHours=0 the old leftover survives the boot pass', exists(camPath('e2e-tmp-a', OLD_NAME)));
    const log2 = exists(relay2.logPath) ? fs.readFileSync(relay2.logPath, 'utf8') : '';
    check('with the sweep off nothing was removed', !log2.includes('removed the leftover recording temp folder'));
  } catch (err) {
    check('the test run completed without an unexpected error', false, err && err.stack ? err.stack : String(err));
  } finally {
    if (relay1) await stopProc(relay1.child);
    if (relay2) await stopProc(relay2.child);
    for (const id of CAMS) if (!preexisting.has(id)) fs.rmSync(path.join(RECORDINGS_DIR, id), { recursive: true, force: true });
    if (rootTmp) fs.rmSync(rootTmp, { recursive: true, force: true });
    fs.rmSync(work1, { recursive: true, force: true });
    fs.rmSync(work2, { recursive: true, force: true });
    if (createdTempConfig) { try { fs.unlinkSync(CONFIG_PATH); } catch (e) { /* gone */ } }
  }
  summarize();
}

main();
