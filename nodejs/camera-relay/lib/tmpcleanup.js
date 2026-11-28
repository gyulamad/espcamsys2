'use strict';

// tmpcleanup.js — the cleanup of LEFTOVER recording temp folders: the `.tmp_<moment>/` folders a recording
// writes its frames into while it runs (server.js startRecording), which are encoded into an .mp4 and deleted
// when the recording stops. The recording flow cleans up after itself — a finished clip's folder is removed,
// and a folder whose encode failed is deliberately KEPT with its raw frames (footage we cannot otherwise
// recover, see the "raw frames kept" log lines) — but nothing cleans up after a recording the flow never got
// to finish: the relay stopping or dying mid-recording (a crash, a power cut, a kill -9) leaves the half-written
// folder on disk with nothing in memory to remember it. The dashboard's file counts and the person check already
// ignore `.tmp_` folders, so these sit there invisible and eat the disk.
//
// The rule is deliberately narrow: a folder may only go when BOTH hold —
//   1. it is OLDER than the retention window (a recording is minutes long, so anything live is young; the
//      window also gives the raw frames of a failed encode their grace period to be copied out), and
//   2. it is not the temp folder of a recording still in progress or still being encoded right now
//      (server.js hands that set in — this module must never guess).
// A folder whose age cannot be worked out (no parsable stamp, no readable mtime) is NEVER removed.
//
// Nothing here throws at the caller: a cleanup pass reports what it did and what it could not do, and a
// missing or unreadable recordings folder is simply nothing to clean. The fs work is injected (`deps.fsp`),
// so everything is unit tested with plain `node` — see tests/node/test_tmpcleanup.js.

const path = require('path');

// After this many hours a leftover folder may go. The default is what the relay used before this was a
// setting (a day: leftovers from yesterday's crash are gone by tomorrow's, with room to rescue anything).
const DEFAULT_RETENTION_HOURS = 24;

// A folder is a temp folder by its NAME: startRecording names them `.tmp_<ISO stamp with : and . as ->`.
// Anything else inside a camera's folder (clips, the archive) is never a candidate.
const TEMP_DIR_RE = /^\.tmp_/;

// `.tmp_2026-11-28T18-22-25-123Z` (what `new Date(ts).toISOString().replace(/[:.]/g, '-')` wrote) ->
// its moment in ms. Null for anything else — the stamp is the recording's true start, mtime only a fallback,
// so a name that almost matches is not trusted: it falls back to mtime, and if that fails too the folder
// stays (see tempFolderStartMs).
const TEMP_STAMP_RE = /^\.tmp_(\d{4})-(\d{2})-(\d{2})T(\d{2})-(\d{2})-(\d{2})-(\d{3})Z$/;
function parseTempStamp(name) {
  const m = TEMP_STAMP_RE.exec(typeof name === 'string' ? name : '');
  if (!m) return null;
  const ms = Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]), Number(m[4]), Number(m[5]), Number(m[6]), Number(m[7]));
  return Number.isFinite(ms) ? ms : null;
}

// When the folder's recording started: the stamp in its name when there is one, else the folder's mtime
// (the moment the last frame landed in it), else null — and null means "cannot be dated, never remove".
function tempFolderStartMs(name, mtimeMs) {
  const fromStamp = parseTempStamp(name);
  if (fromStamp !== null) return fromStamp;
  return typeof mtimeMs === 'number' && Number.isFinite(mtimeMs) ? mtimeMs : null;
}

// Which of the folders may go. `items` is [{ name, startMs }] — the CALLER has already dropped everything
// that is not a `.tmp_` directory and everything in the protected set, so this carries only the age rule
// (and stays honest about what it cannot date). Sorted, so a report reads the same every time.
function planTempCleanup(items, { now, retentionMs }) {
  if (!(retentionMs > 0)) return [];            // 0 (or nonsense) switches the cleanup off
  const doomed = [];
  for (const item of Array.isArray(items) ? items : []) {
    if (!item || !TEMP_DIR_RE.test(item.name)) continue;
    if (item.startMs === null || item.startMs === undefined) continue;   // undated: never remove
    if (now - item.startMs >= retentionMs) doomed.push(item.name);
  }
  return doomed.sort();
}

// One sweep over the recordings root: for every folder in it (a camera's folder — or anything else that
// ended up there; only `.tmp_` names are ever touched), plan and remove the leftovers. Never throws: every
// failure becomes a report row ({ removed: false, problem }) the caller can log.
//   deps.fsp             fs.promises (readdir withFileTypes, stat, rm)
//   deps.now             -> ms (tests pin the clock)
//   deps.retentionMs     the window; <= 0 switches the whole sweep off
//   deps.protectedDirs   -> Set of full paths never to touch (recordings in progress / being encoded)
//   -> [{ camera, name, removed: true, files, startMs } | { camera, name?, removed: false, problem }]
async function cleanupRecordingsRoot(rootDir, deps) {
  const report = [];
  const fsp = deps.fsp;
  if (!(deps.retentionMs > 0)) return report;
  const now = typeof deps.now === 'function' ? deps.now() : Date.now();
  let cameras;
  try {
    cameras = await fsp.readdir(rootDir, { withFileTypes: true });
  } catch (err) {
    return report;                    // no recordings folder (yet) or unreadable: nothing to clean
  }
  let busy;
  try {
    busy = typeof deps.protectedDirs === 'function' ? (deps.protectedDirs() || new Set()) : new Set();
  } catch (err) {
    busy = new Set();                 // a failing "who is busy?" answer must not skip the whole sweep —
  }                                   // the age rule alone is already safe for anything minutes old
  for (const camEntry of cameras) {
    if (!camEntry.isDirectory()) continue;
    const camDir = path.join(rootDir, camEntry.name);
    let entries;
    try {
      entries = await fsp.readdir(camDir, { withFileTypes: true });
    } catch (err) {
      report.push({ camera: camEntry.name, removed: false, problem: `could not list the folder: ${err.message}` });
      continue;
    }
    const items = [];
    for (const entry of entries) {
      if (!entry.isDirectory() || !TEMP_DIR_RE.test(entry.name)) continue;
      const full = path.join(camDir, entry.name);
      if (busy.has(full)) continue;
      let mtimeMs = null;
      try {
        mtimeMs = (await fsp.stat(full)).mtimeMs;
      } catch (err) { /* the stamp may still date it; both failing means it is undated and stays */ }
      items.push({ name: entry.name, full, startMs: tempFolderStartMs(entry.name, mtimeMs) });
    }
    for (const name of planTempCleanup(items, { now, retentionMs: deps.retentionMs })) {
      const item = items.find((i) => i.name === name);
      let files = null;
      try {
        files = (await fsp.readdir(item.full)).length;
      } catch (err) { /* count what we could; the removal below still runs */ }
      try {
        await fsp.rm(item.full, { recursive: true, force: true });
        report.push({ camera: camEntry.name, name, removed: true, files, startMs: item.startMs });
      } catch (err) {
        report.push({ camera: camEntry.name, name, removed: false, problem: err.message });
      }
    }
  }
  return report;
}

module.exports = { DEFAULT_RETENTION_HOURS, TEMP_DIR_RE, parseTempStamp, tempFolderStartMs, planTempCleanup, cleanupRecordingsRoot };
