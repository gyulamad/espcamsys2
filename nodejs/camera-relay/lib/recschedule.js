'use strict';

// recschedule.js — the recording OFF scheduler, as pure logic.
//
// Per camera, the operator can schedule the recording OFF: entries of
// { h, m, minutes } that fire EVERY DAY — at h:m the camera's recording is
// switched OFF for `minutes`, and it switches itself back ON when the window
// is over (the plain timed OFF of lib/recswitch.js already does that part).
// The operator can override a running window by switching the camera ON by
// hand: that CANCELS the window for today, so the scheduler does not switch
// the camera OFF again in the middle of the hour it was told to leave alone.
// The next day's window applies as usual.
//
// Like recswitch.js this is a pure module: no fs, no clock of its own (the
// caller passes the time), no Express — so tests can walk through a day
// minute by minute. The wall-clock entries are read in the RELAY'S LOCAL
// TIME: the relay runs next to the cameras, its clock is the operator's
// clock, and that is the time of day an operator means by "8:30".
//
// The state file (written by server.js, same shape as the recording-switch
// file) looks like:
//   { "v": 1,
//     "cameras": { "cam1": [ { "h": 8, "m": 30, "minutes": 720 } ] },
//     "cancelled": { "cam1@1791000000000": 1791025200000 } }   // window start -> window end
// A damaged or unreadable file means NO scheduling: for a surveillance system
// losing the schedule must fail towards RECORDING, never towards silence.

const { MAX_OFF_MINUTES } = require('./recswitch');

const MAX_ENTRIES_PER_CAMERA = 64;      // more than a day of 15-minute slots could want
const CANCELLED_GRACE_MS = 25 * 60 * 60 * 1000;  // cancelled windows are remembered for a day + an hour

// Validates one schedule entry as sent by the dashboard:
//   { h, m, minutes } — h a whole 0..23, m a whole 0..59, minutes a whole
//   1..MAX_OFF_MINUTES. Numbers or numeric strings (JSON arrives from the
//   dashboard as real numbers; being lenient here costs nothing and keeps
//   hand-written files usable). minutes has no 0/"forever": a window without
//   an end is exactly what the scheduler exists to prevent.
function parseScheduleEntry(raw) {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return { ok: false, error: 'an entry must be an object { h, m, minutes }' };
  const nums = {};
  for (const key of ['h', 'm', 'minutes']) {
    const v = raw[key];
    let n;
    if (typeof v === 'number') n = v;
    else if (typeof v === 'string' && /^\s*-?\d+\s*$/.test(v)) n = Number(v.trim());
    else if (typeof v === 'boolean' || v === undefined || v === null) return { ok: false, error: `entry.${key} must be a whole number` };
    else return { ok: false, error: `entry.${key} must be a whole number` };
    if (!Number.isInteger(n)) return { ok: false, error: `entry.${key} must be a whole number` };
    nums[key] = n;
  }
  if (nums.h < 0 || nums.h > 23) return { ok: false, error: 'entry.h must be 0..23' };
  if (nums.m < 0 || nums.m > 59) return { ok: false, error: 'entry.m must be 0..59' };
  if (nums.minutes < 1) return { ok: false, error: 'entry.minutes must be at least 1 (a window without an end would leave the camera OFF forever)' };
  if (nums.minutes > MAX_OFF_MINUTES) return { ok: false, error: `entry.minutes must be at most ${MAX_OFF_MINUTES}` };
  return { ok: true, entry: { h: nums.h, m: nums.m, minutes: nums.minutes } };
}

// Validates a whole entry list as the dashboard sends it (one camera's schedule).
function parseScheduleEntries(raw) {
  if (!Array.isArray(raw)) return { ok: false, error: 'entries must be an array' };
  if (raw.length > MAX_ENTRIES_PER_CAMERA) return { ok: false, error: `at most ${MAX_ENTRIES_PER_CAMERA} entries per camera` };
  const entries = [];
  for (const rawEntry of raw) {
    const r = parseScheduleEntry(rawEntry);
    if (!r.ok) return r;
    entries.push(r.entry);
  }
  return { ok: true, entries };
}

// Today's occurrence of an h:m wall-clock time, as epoch-ms (relay-local time).
// `base` anchors the day: the day of `base` at h:m:00.000.
function todayAt(baseMs, h, m) {
  const d = new Date(baseMs);
  d.setHours(h, m, 0, 0);
  return d.getTime();
}

// One window occurrence: when it starts, when it ends, which entry made it.
function windowOf(entry, baseMs, nowMs) {
  const start = todayAt(baseMs, entry.h, entry.m);
  const end = start + entry.minutes * 60000;
  return { start, end, minutes: entry.minutes, h: entry.h, m: entry.m, active: start <= nowMs && nowMs < end };
}

class RecordingSchedule {
  constructor() {
    this._entries = new Map();     // cameraId -> [{ h, m, minutes }, ...]
    this._cancelled = new Map();   // cameraId -> Map(startMs -> endMs)
  }

  // Replaces one camera's schedule (an empty list removes it). `id` is trusted
  // (server.js checks it against the camera-id rules before calling).
  set(id, entries) {
    if (entries.length === 0) this._entries.delete(id);
    else this._entries.set(id, entries.slice());
    return this.entries(id);
  }

  entries(id) {
    return (this._entries.get(id) || []).slice();
  }

  ids() {
    return [...this._entries.keys()].sort();
  }

  // Every window (today's and yesterday's occurrences — a window may reach
  // past midnight) that covers `nowMs` for `id`, cancelled ones excluded.
  activeWindows(id, nowMs) {
    const out = [];
    const entries = this._entries.get(id);
    if (!entries || entries.length === 0) return out;
    const cancelled = this._cancelled.get(id);
    for (const base of [nowMs, nowMs - 24 * 60 * 60 * 1000]) {
      for (const entry of entries) {
        const w = windowOf(entry, base, nowMs);
        if (!w.active) continue;
        if (cancelled && cancelled.get(w.start) === w.end) continue;
        out.push(w);
      }
    }
    return out.sort((a, b) => a.start - b.start);
  }

  // The one window that covers `nowMs` (a schedule should not overlap itself;
  // if hand-edited files do, the earliest start wins — the same deterministic
  // pick the tick applies).
  activeWindow(id, nowMs) {
    const wins = this.activeWindows(id, nowMs);
    return wins.length ? wins[0] : null;
  }

  // A hand ON arrived for `id`: the operator wants the camera to record NOW,
  // so the window that is running (if any) must not switch the camera OFF
  // again today. Returns the cancelled window, or null when none was running.
  noteManualOn(id, nowMs) {
    const win = this.activeWindow(id, nowMs);
    if (!win) return null;
    let cancelled = this._cancelled.get(id);
    if (!cancelled) { cancelled = new Map(); this._cancelled.set(id, cancelled); }
    cancelled.set(win.start, win.end);
    return win;
  }

  // Every window across every camera that covers `nowMs` and is not cancelled
  // — what the tick should have applied. Windows whose camera has no entries
  // do not exist. The CALLER decides what applying means (an OFF that is
  // already running — manual or scheduled — means nothing to do).
  dueWindows(nowMs) {
    const out = [];
    for (const id of this.ids()) {
      for (const w of this.activeWindows(id, nowMs)) out.push({ id, ...w });
    }
    return out.sort((a, b) => (a.start - b.start) || (a.id < b.id ? -1 : 1));
  }

  // Forgets cancelled windows long past (keeps the file from growing
  // without bound). The clock comes from the caller.
  prune(nowMs) {
    for (const [id, cancelled] of this._cancelled) {
      for (const [start, end] of cancelled) {
        if (end + CANCELLED_GRACE_MS < nowMs) cancelled.delete(start);
      }
      if (cancelled.size === 0) this._cancelled.delete(id);
    }
  }
}

// The exact text server.js writes (atomic write, like the switch file):
// pruning with the current time happens here, so RecordingSchedule itself
// never needs a clock.
function serializeSchedule(schedule, nowMs) {
  schedule.prune(nowMs);
  const cameras = {};
  for (const id of schedule.ids()) cameras[id] = schedule.entries(id);
  const cancelled = {};
  for (const [id, map] of schedule._cancelled) {
    for (const [start, end] of map) cancelled[`${id}@${start}`] = end;
  }
  return JSON.stringify({ v: 1, cameras, cancelled }, null, 2) + '\n';
}

// Reads a state file. Never throws and never fails towards "silent": whatever
// can't be understood is dropped with a warning (and an empty schedule means
// nothing is ever switched by it).
RecordingSchedule.parse = function (text, nowMs) {
  const schedule = new RecordingSchedule();
  const warnings = [];
  let data;
  try {
    data = JSON.parse(text);
  } catch (err) {
    return { schedule, warnings: ['the recording-schedule file is not valid JSON — ignoring it, nothing is scheduled'] };
  }
  if (!data || typeof data !== 'object' || Array.isArray(data)) {
    return { schedule, warnings: ['the recording-schedule file has an unexpected shape — ignoring it, nothing is scheduled'] };
  }
  const cameras = data.cameras && typeof data.cameras === 'object' && !Array.isArray(data.cameras) ? data.cameras : {};
  for (const id of Object.keys(cameras)) {
    const r = parseScheduleEntries(cameras[id]);
    if (!r.ok) { warnings.push(`ignored the unusable schedule for "${String(id).slice(0, 40)}": ${r.error}`); continue; }
    if (r.entries.length === 0) continue;
    schedule._entries.set(id, r.entries);
  }
  const cancelled = data.cancelled && typeof data.cancelled === 'object' && !Array.isArray(data.cancelled) ? data.cancelled : {};
  for (const key of Object.keys(cancelled)) {
    const at = key.lastIndexOf('@');
    const end = cancelled[key];
    if (at <= 0 || typeof end !== 'number' || !Number.isFinite(end)) {
      warnings.push(`ignored an unusable cancelled-window entry "${String(key).slice(0, 40)}" in the recording-schedule file`);
      continue;
    }
    const id = key.slice(0, at);
    const start = Number(key.slice(at + 1));
    if (!Number.isFinite(start)) { warnings.push(`ignored an unusable cancelled-window entry "${String(key).slice(0, 40)}" in the recording-schedule file`); continue; }
    if (end + CANCELLED_GRACE_MS < nowMs) continue;   // stale: not even worth loading
    let map = schedule._cancelled.get(id);
    if (!map) { map = new Map(); schedule._cancelled.set(id, map); }
    map.set(start, end);
  }
  return { schedule, warnings };
};

module.exports = { MAX_ENTRIES_PER_CAMERA, CANCELLED_GRACE_MS, parseScheduleEntry, parseScheduleEntries, RecordingSchedule, serializeSchedule };
