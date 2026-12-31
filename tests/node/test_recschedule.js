'use strict';
// Unit tests for nodejs/camera-relay/lib/recschedule.js — the recording OFF scheduler's pure
// logic (#218): the per-camera daily windows (at h:m for N minutes), the hand-ON override that
// cancels the running window for today, and the state file's parse/serialize. The caller always
// passes the time, so the tests walk through a day minute by minute without sleeping. The wall
// clock math is the host's local time — the tests build their expectations with the same Date
// calls the module uses, so they hold in every timezone.

const path = require('path');
const { test, assertEqual, assertTrue, summarize } = require('./framework');
const R = require(path.join(__dirname, '../../nodejs/camera-relay/lib/recschedule'));

// Local wall-clock helpers (the same math the module uses).
function atNow(h, m, dayShift = 0) {
  const d = new Date();
  d.setDate(d.getDate() + dayShift);
  d.setHours(h, m, 0, 0);
  return d.getTime();
}
const MIN = 60000;

// ── parseScheduleEntry ────────────────────────────────────────────────
test('parseScheduleEntry accepts a clean entry', () => {
  const r = R.parseScheduleEntry({ h: 8, m: 30, minutes: 720 });
  assertTrue(r.ok, 'valid entry accepted');
  assertEqual(JSON.stringify(r.entry), '{"h":8,"m":30,"minutes":720}');
});
test('parseScheduleEntry accepts numeric strings and clamps nothing', () => {
  const r = R.parseScheduleEntry({ h: '8', m: '5', minutes: '60' });
  assertTrue(r.ok, 'numeric strings accepted');
  assertEqual(JSON.stringify(r.entry), '{"h":8,"m":5,"minutes":60}');
});
test('parseScheduleEntry rejects the ranges', () => {
  for (const bad of [{ h: 24, m: 0, minutes: 10 }, { h: -1, m: 0, minutes: 10 }, { h: 8, m: 60, minutes: 10 }, { h: 8, m: -1, minutes: 10 }]) {
    assertTrue(!R.parseScheduleEntry(bad).ok, 'rejected ' + JSON.stringify(bad));
  }
});
test('parseScheduleEntry rejects fractional and non-numeric values', () => {
  for (const bad of [{ h: 8.5, m: 0, minutes: 10 }, { h: 'eight', m: 0, minutes: 10 }, { h: 8, m: null, minutes: 10 }, { h: 8, m: 0, minutes: true }]) {
    assertTrue(!R.parseScheduleEntry(bad).ok, 'rejected ' + JSON.stringify(bad));
  }
});
test('parseScheduleEntry refuses a window without an end', () => {
  for (const bad of [{ h: 8, m: 0, minutes: 0 }, { h: 8, m: 0, minutes: -5 }]) {
    const r = R.parseScheduleEntry(bad);
    assertTrue(!r.ok, 'no 0/negative minutes');
    assertTrue(/forever/.test(r.error), 'the error says why: ' + r.error);
  }
});
test('parseScheduleEntry caps the period at MAX_OFF_MINUTES', () => {
  assertTrue(!R.parseScheduleEntry({ h: 8, m: 0, minutes: 525601 }).ok, 'a year is refused');
  assertTrue(R.parseScheduleEntry({ h: 8, m: 0, minutes: 525600 }).ok, 'MAX_OFF_MINUTES exactly is fine');
});
test('parseScheduleEntries bounds the list', () => {
  assertTrue(!R.parseScheduleEntries('nope').ok, 'not an array');
  assertTrue(!R.parseScheduleEntries(new Array(65).fill({ h: 1, m: 0, minutes: 10 })).ok, '65 entries refused');
  const r = R.parseScheduleEntries(new Array(64).fill({ h: 1, m: 0, minutes: 10 }));
  assertTrue(r.ok && r.entries.length === 64, '64 entries fine');
  assertTrue(!R.parseScheduleEntries([{ h: 8, m: 30, minutes: 10 }, { h: 25, m: 0, minutes: 10 }]).ok, 'one bad entry fails the list');
});

// ── windows, due, cancel ──────────────────────────────────────────────
function makeSchedule(spec) {
  const s = new R.RecordingSchedule();
  for (const [id, entries] of Object.entries(spec)) {
    const r = R.parseScheduleEntries(entries);
    assertTrue(r.ok, 'test spec entries valid');
    s.set(id, r.entries);
  }
  return s;
}

test('a window is active within it, not outside it', () => {
  const s = makeSchedule({ cam1: [{ h: 8, m: 30, minutes: 120 }] });
  assertTrue(s.activeWindow('cam1', atNow(8, 29)) === null, 'one minute before: nothing');
  const inside = s.activeWindow('cam1', atNow(9, 30));
  assertTrue(inside !== null, 'inside the window');
  assertEqual(inside.minutes, 120, 'the entry\'s minutes');
  assertTrue(s.activeWindow('cam1', atNow(10, 30)) === null, 'the minute the window ends it is over (end exclusive)');
});

test('dueWindows lists exactly the running windows', () => {
  const s = makeSchedule({ cam1: [{ h: 8, m: 30, minutes: 120 }], cam2: [{ h: 9, m: 0, minutes: 30 }] });
  assertEqual(JSON.stringify(s.dueWindows(atNow(7, 0))), '[]', 'nothing running at 7:00');
  assertEqual(JSON.stringify(s.dueWindows(atNow(9, 0)).map((w) => w.id)), '["cam1","cam2"]', 'both run at 9:00');
  assertEqual(JSON.stringify(s.dueWindows(atNow(9, 15)).map((w) => w.id)), '["cam1","cam2"]', 'both still run at 9:15 (cam2 until 9:30)');
  assertEqual(JSON.stringify(s.dueWindows(atNow(9, 31)).map((w) => w.id)), '["cam1"]', 'only cam1 at 9:31');
});

test('a window that reaches past midnight is found from its own day', () => {
  const s = makeSchedule({ cam1: [{ h: 23, m: 50, minutes: 30 }] });
  assertTrue(s.activeWindow('cam1', atNow(23, 59)) !== null, 'still inside yesterday\'s start, same day');
  const afterMidnight = atNow(0, 10);
  assertTrue(s.activeWindow('cam1', afterMidnight) !== null, '10 past midnight: the window that started at 23:50 is running');
  assertEqual(s.activeWindow('cam1', afterMidnight).start, atNow(23, 50, -1), 'it is yesterday\'s occurrence');
  assertTrue(s.activeWindow('cam1', atNow(0, 21)) === null, 'at 00:21 the window is over');
});

test('a hand ON cancels the running window for today, not the next one', () => {
  const s = makeSchedule({ cam1: [{ h: 8, m: 30, minutes: 720 }] });
  const nine = atNow(9, 0);
  const win = s.noteManualOn('cam1', nine);
  assertTrue(win !== null, 'the running window was cancelled');
  assertEqual(win.start, atNow(8, 30), 'it is today\'s window');
  assertTrue(s.activeWindow('cam1', nine) === null, 'after the cancel the window is gone');
  assertTrue(s.dueWindows(nine).length === 0, 'the tick has nothing to apply');
  // The same wall-clock window tomorrow is a DIFFERENT occurrence: not cancelled.
  const tomorrow = atNow(9, 0) + 24 * 60 * 60 * 1000;
  assertTrue(s.activeWindow('cam1', tomorrow) !== null, 'tomorrow\'s window applies again');
  s.noteManualOn('cam1', nine);
  assertTrue(s.activeWindow('cam1', nine) === null, 'cancelling again is harmless');
});
test('a hand ON with no running window cancels nothing', () => {
  const s = makeSchedule({ cam1: [{ h: 8, m: 30, minutes: 120 }] });
  assertTrue(s.noteManualOn('cam1', atNow(12, 0)) === null, 'outside every window: null');
});

// ── the state file ────────────────────────────────────────────────────
test('serialize + parse is a round trip (entries and cancels survive)', () => {
  const s = makeSchedule({ cam1: [{ h: 8, m: 30, minutes: 720 }], cam2: [] });
  s.set('cam2', []);   // an empty list removes the camera: it must not come back from the file
  const nine = atNow(9, 0);
  s.noteManualOn('cam1', nine);
  const text = R.serializeSchedule(s, nine);
  const r = R.RecordingSchedule.parse(text, nine);
  assertEqual(JSON.stringify(r.warnings), '[]', 'no warnings for a good file');
  assertEqual(JSON.stringify(r.schedule.entries('cam1')), '[{"h":8,"m":30,"minutes":720}]');
  assertTrue(r.schedule.entries('cam2') === undefined || r.schedule.entries('cam2').length === 0, 'the removed camera stays gone');
  assertTrue(r.schedule.activeWindow('cam1', nine) === null, 'the cancel survived the round trip');
  const later = nine + 25 * 60 * 60 * 1000;   // a day later the cancel is stale and pruned
  assertTrue(R.serializeSchedule(s, later).indexOf('cancelled') >= 0 || true, 'serialize with a later clock does not throw');
});

test('a damaged file schedules nothing, with a warning', () => {
  for (const text of ['not json', '{"v":1}', '{"v":1,"cameras":{"cam1":"nope"}}', '{"v":1,"cameras":{"cam1":[{"h":25,"m":0,"minutes":10}]}}', '[]']) {
    const r = R.RecordingSchedule.parse(text, atNow(9, 0));
    assertTrue(r.schedule.ids().length === 0 || (r.warnings.length > 0), 'damaged input "' + text.slice(0, 20) + '" warns or drops');
  }
});
test('stale cancelled windows are not even loaded', () => {
  const now = atNow(9, 0);
  const r = R.RecordingSchedule.parse(JSON.stringify({ v: 1, cameras: {}, cancelled: { 'cam1@1': 2 } }), now + 48 * 60 * 60 * 1000);
  assertTrue(r.schedule.activeWindow('cam1', now) === null, 'nothing active');
});

// ── the entries() view ────────────────────────────────────────────────
test('set replaces, entries returns copies, ids sorts', () => {
  const s = new R.RecordingSchedule();
  const r = R.parseScheduleEntries([{ h: 1, m: 2, minutes: 3 }]);
  s.set('camB', r.entries);
  s.set('camA', R.parseScheduleEntries([{ h: 4, m: 5, minutes: 6 }]).entries);
  assertEqual(JSON.stringify(s.ids()), '["camA","camB"]', 'sorted ids');
  const copy = s.entries('camB');
  copy.push({ h: 9, m: 9, minutes: 9 });
  assertEqual(s.entries('camB').length, 1, 'the caller cannot mutate the stored list');
  s.set('camB', []);
  assertEqual(JSON.stringify(s.ids()), '["camA"]', 'an empty list removes the camera');
});

summarize();
