'use strict';

// test_tmpcleanup.js — the leftover recording temp folder cleanup (lib/tmpcleanup.js): the stamp parser, the
// age rule (and its never-delete-what-you-cannot-date safety), and one sweep over a real recordings root
// with a pinned clock — old folders go, young ones and anything protected stay, non-folder junk is untouched,
// and a failing disk answer becomes a report row rather than an exception.

const fs = require('fs');
const os = require('os');
const path = require('path');
const { test, assertEqual, assertTrue, summarize } = require('./framework');
const tc = require('../../nodejs/camera-relay/lib/tmpcleanup');

// The same name server.js writes: `.tmp_<ISO stamp with : and . as ->`.
const stampName = (ms) => `.tmp_${new Date(ms).toISOString().replace(/[:.]/g, '-')}`;

// A fixed "now": 2026-11-28T12:00:00.000Z.
const NOW = Date.UTC(2026, 10, 28, 12, 0, 0, 0);
const HOUR = 60 * 60 * 1000;
const RETENTION = 24 * HOUR;

// ── parseTempStamp ──────────────────────────────────────────────────

test('parseTempStamp: the exact shape startRecording writes parses back to its moment', () => {
  assertEqual(tc.parseTempStamp(stampName(NOW)), NOW);
  assertEqual(tc.parseTempStamp('.tmp_2026-11-28T18-22-25-123Z'), Date.UTC(2026, 10, 28, 18, 22, 25, 123));
});

test('parseTempStamp: anything else is null (no prefix, real ISO punctuation, missing millis, extra bits)', () => {
  for (const bad of ['', '.tmp_', '.tmp_nonsense', 'tmp_2026-11-28T18-22-25-123Z', '.tmp_2026-11-28T18:22:25.123Z',
    '.tmp_2026-11-28T18-22-25Z', '.tmp_2026-11-28T18-22-25-123Z.extra', '.TMP_2026-11-28T18-22-25-123Z',
    '.tmp_2026-1-28T18-22-25-123Z', undefined, null, 42]) {
    assertEqual(tc.parseTempStamp(bad), null, JSON.stringify(bad));
  }
});

// ── tempFolderStartMs ───────────────────────────────────────────────

test('tempFolderStartMs: the stamp in the name wins over the mtime (a copied folder keeps its true start)', () => {
  assertEqual(tc.tempFolderStartMs(stampName(NOW), 1), NOW);
});

test('tempFolderStartMs: no parsable stamp -> the mtime; neither -> null (undated, never removed)', () => {
  assertEqual(tc.tempFolderStartMs('.tmp_leftover', 12345), 12345);
  assertEqual(tc.tempFolderStartMs('.tmp_leftover', null), null);
  assertEqual(tc.tempFolderStartMs('.tmp_leftover', 'junk'), null);
});

// ── planTempCleanup ─────────────────────────────────────────────────

test('planTempCleanup: older than the window goes, younger stays, the window boundary itself goes', () => {
  const items = [
    { name: stampName(NOW - RETENTION), startMs: NOW - RETENTION },          // exactly on the window: go
    { name: stampName(NOW - RETENTION - 1), startMs: NOW - RETENTION - 1 }, // older: go
    { name: stampName(NOW - RETENTION + 1), startMs: NOW - RETENTION + 1 }, // a moment younger: stay
    { name: stampName(NOW), startMs: NOW },                                 // brand new: stay
  ];
  assertEqual(tc.planTempCleanup(items, { now: NOW, retentionMs: RETENTION }),
    [stampName(NOW - RETENTION - 1), stampName(NOW - RETENTION)]);
});

test('planTempCleanup: retention 0 (or worse) switches the cleanup off entirely', () => {
  const items = [{ name: stampName(NOW - 10 * 365 * 24 * HOUR), startMs: NOW - 10 * 365 * 24 * HOUR }];
  assertEqual(tc.planTempCleanup(items, { now: NOW, retentionMs: 0 }), []);
  assertEqual(tc.planTempCleanup(items, { now: NOW, retentionMs: -1 }), []);
  assertEqual(tc.planTempCleanup(items, { now: NOW, retentionMs: undefined }), []);
});

test('planTempCleanup: an undated folder is never removed, whatever its age', () => {
  const items = [
    { name: '.tmp_undated', startMs: null },
    { name: '.tmp_also_undated' },
    { name: stampName(NOW - 10 * 365 * 24 * HOUR), startMs: NOW - 10 * 365 * 24 * HOUR },
  ];
  assertEqual(tc.planTempCleanup(items, { now: NOW, retentionMs: RETENTION }), [stampName(NOW - 10 * 365 * 24 * HOUR)]);
});

test('planTempCleanup: junk in, no crash out', () => {
  assertEqual(tc.planTempCleanup(undefined, { now: NOW, retentionMs: RETENTION }), []);
  assertEqual(tc.planTempCleanup([null, 42, {}, { name: 'clip.mp4', startMs: 0 }], { now: NOW, retentionMs: RETENTION }), []);
});

test('planTempCleanup: the plan is sorted, so a report reads the same every time', () => {
  const a = stampName(NOW - 3 * RETENTION);
  const b = stampName(NOW - 2 * RETENTION);
  assertEqual(tc.planTempCleanup([{ name: b, startMs: NOW - 2 * RETENTION }, { name: a, startMs: NOW - 3 * RETENTION }], { now: NOW, retentionMs: RETENTION }), [a, b].sort());
});

// ── cleanupRecordingsRoot (real fs, pinned clock) ───────────────────

const base = fs.mkdtempSync(path.join(os.tmpdir(), 'tmpcleanup-'));
let n = 0;
const freshRoot = () => {
  const root = path.join(base, `case${n++}`);
  fs.mkdirSync(root, { recursive: true });
  return root;
};
const makeCam = (root, cam) => fs.mkdirSync(path.join(root, cam), { recursive: true });
const makeTemp = (root, cam, ms, frames = 2) => {
  const dir = path.join(root, cam, stampName(ms));
  fs.mkdirSync(dir, { recursive: true });
  for (let i = 1; i <= frames; i++) fs.writeFileSync(path.join(dir, `frame_${String(i).padStart(6, '0')}.jpg`), 'x');
  return dir;
};
const exists = (p) => fs.existsSync(p);
const deps = (root, over = {}) => Object.assign({ fsp: fs.promises, now: () => NOW, retentionMs: RETENTION, protectedDirs: () => new Set() }, over);

(async () => {
  // 1. the ordinary sweep: an old leftover goes (with its frames counted), the young one, the clips and
  //    the archive stay, a `.tmp_` directly in the recordings root is not this module's business.
  const root1 = freshRoot();
  makeCam(root1, 'cam-a');
  makeCam(root1, 'cam-b');
  const old1 = makeTemp(root1, 'cam-a', NOW - 2 * RETENTION, 3);
  const young1 = makeTemp(root1, 'cam-a', NOW - 5 * 1000);
  const clip = path.join(root1, 'cam-a', 'cam-a_20261128.mp4');
  fs.writeFileSync(clip, 'x');
  const archive = path.join(root1, 'cam-a', 'no-person');
  fs.mkdirSync(archive, { recursive: true });
  fs.writeFileSync(path.join(archive, 'kept.mp4'), 'x');
  const oldB = makeTemp(root1, 'cam-b', NOW - 3 * RETENTION, 1);
  const rootLevel = path.join(root1, stampName(NOW - 2 * RETENTION));
  fs.mkdirSync(rootLevel, { recursive: true });
  const report1 = await tc.cleanupRecordingsRoot(root1, deps(root1));

  // 2. protection: a folder in the protected set stays, however old it is.
  const root2 = freshRoot();
  makeCam(root2, 'cam-a');
  const old2 = makeTemp(root2, 'cam-a', NOW - 2 * RETENTION);
  const report2 = await tc.cleanupRecordingsRoot(root2, deps(root2, { protectedDirs: () => new Set([old2]) }));

  // 3. retention 0: the whole sweep is off.
  const root3 = freshRoot();
  makeCam(root3, 'cam-a');
  makeTemp(root3, 'cam-a', NOW - 10 * 365 * 24 * HOUR);
  const report3 = await tc.cleanupRecordingsRoot(root3, deps(root3, { retentionMs: 0 }));

  // 4. no recordings folder at all: an empty report, no throw.
  const root4 = path.join(base, `case${n++}`, 'recordings-that-does-not-exist');
  const report4 = await tc.cleanupRecordingsRoot(root4, deps(root4));

  // 5. an unreadable camera folder: a problem row for it, the other camera still cleaned.
  const root5 = freshRoot();
  makeCam(root5, 'cam-a');
  makeCam(root5, 'cam-b');
  makeTemp(root5, 'cam-b', NOW - 2 * RETENTION);
  const locked = fs.promises.readdir;
  const brokenFsp5 = Object.assign({}, fs.promises, {
    readdir: (p, opts) => (p === path.join(root5, 'cam-a') ? Promise.reject(new Error('permission denied')) : locked(p, opts)),
  });
  const report5 = await tc.cleanupRecordingsRoot(root5, deps(root5, { fsp: brokenFsp5 }));

  // 6. a folder whose age cannot be worked out stays (stamp unreadable + stat fails).
  const root6 = freshRoot();
  makeCam(root6, 'cam-a');
  const undated = path.join(root6, 'cam-a', '.tmp_not_a_stamp');
  fs.mkdirSync(undated, { recursive: true });
  const realStat = fs.promises.stat;
  const brokenFsp6 = Object.assign({}, fs.promises, {
    stat: (p) => (p === undated ? Promise.reject(new Error('stat failed')) : realStat(p)),
  });
  const report6 = await tc.cleanupRecordingsRoot(root6, deps(root6, { fsp: brokenFsp6 }));

  // 7. a removal that fails is a report row, not an exception.
  const root7 = freshRoot();
  makeCam(root7, 'cam-a');
  makeTemp(root7, 'cam-a', NOW - 2 * RETENTION);
  const brokenFsp7 = Object.assign({}, fs.promises, {
    rm: () => Promise.reject(new Error('disk on fire')),
  });
  const report7 = await tc.cleanupRecordingsRoot(root7, deps(root7, { fsp: brokenFsp7 }));

  // ── assertions ──
  test('sweep: the old leftover is removed and the report names camera, folder, frame count and start', () => {
    assertTrue(!exists(old1), 'old .tmp_ folder should be gone');
    const row = report1.find((r) => r.camera === 'cam-a' && r.name === stampName(NOW - 2 * RETENTION));
    assertTrue(row && row.removed === true, JSON.stringify(report1));
    assertEqual(row.files, 3);
    assertEqual(row.startMs, NOW - 2 * RETENTION);
  });

  test('sweep: the young folder, the clips, the archive and the other camera all survive, unless old', () => {
    assertTrue(exists(young1), 'young .tmp_ folder should stay');
    assertTrue(exists(clip) && exists(path.join(archive, 'kept.mp4')), 'clips and archive must never be touched');
    assertTrue(!exists(oldB), 'the other camera\'s old leftover goes too');
    assertTrue(exists(rootLevel), 'a .tmp_ folder directly in the recordings root is not a camera folder — untouched');
  });

  test('sweep: a protected folder stays however old it is, and produces no report row', () => {
    assertTrue(exists(old2), 'protected .tmp_ folder should stay');
    assertEqual(report2, []);
  });

  test('sweep: retention 0 removes nothing and reports nothing', () => {
    assertTrue(exists(path.join(root3, 'cam-a', stampName(NOW - 10 * 365 * 24 * HOUR))));
    assertEqual(report3, []);
  });

  test('sweep: a missing recordings folder is an empty report, not an error', () => {
    assertEqual(report4, []);
  });

  test('sweep: an unreadable camera folder is one problem row; the other camera is still cleaned', () => {
    const problem = report5.find((r) => r.camera === 'cam-a' && r.removed === false);
    assertTrue(problem && /permission denied/.test(problem.problem), JSON.stringify(report5));
    assertTrue(!exists(path.join(root5, 'cam-b', stampName(NOW - 2 * RETENTION))), 'cam-b still cleaned');
    assertEqual(report5.filter((r) => r.camera === 'cam-b' && r.removed).length, 1);
  });

  test('sweep: an undated folder (bad stamp, stat failed) is left in place', () => {
    assertTrue(exists(undated), 'undated folder must never be removed');
    assertEqual(report6.filter((r) => r.removed).length, 0, JSON.stringify(report6));
  });

  test('sweep: a failed removal is a problem row, not an exception', () => {
    const row = report7.find((r) => r.name === stampName(NOW - 2 * RETENTION));
    assertTrue(row && row.removed === false && /disk on fire/.test(row.problem), JSON.stringify(report7));
  });

  fs.rmSync(base, { recursive: true, force: true });
  summarize();
})();
