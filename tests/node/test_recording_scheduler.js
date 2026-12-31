'use strict';
// Unit tests for php/cameras/js/recording-scheduler.js — the pure helpers of the settings page's
// recording OFF scheduler panel (#218): what the person typed -> a schedule entry (or the words to
// say), the words a row shows, and the add/remove that build one camera's list before it is sent
// to recording-schedule.php. The server decides what is really valid; these checks only hold the
// same line so a round trip is saved.

const path = require('path');
const { test, assertEqual, assertTrue, summarize } = require('./framework');
const S = require(path.join(__dirname, '../../php/cameras/js/recording-scheduler.js'));

test('a full valid input becomes an entry', () => {
  const r = S.parseEntryInput('8', '30', '720');
  assertTrue(!r.error, 'accepted');
  assertEqual(JSON.stringify(r.entry), '{"h":8,"m":30,"minutes":720}');
});
test('numbers are accepted as numbers too', () => {
  const r = S.parseEntryInput(23, 59, 10080);
  assertTrue(!r.error, 'accepted');
  assertEqual(JSON.stringify(r.entry), '{"h":23,"m":59,"minutes":10080}');
});
test('empty or garbage inputs are refused with words', () => {
  for (const bad of [['', '30', '10'], ['8', '', '10'], ['8', '30', ''], ['x', '30', '10'], ['8', 'x', '10'], ['8', '30', 'x']]) {
    const r = S.parseEntryInput(...bad);
    assertTrue(!!r.error, 'refused ' + JSON.stringify(bad));
    assertTrue(typeof r.error === 'string' && r.error.length > 0, 'it says what to do');
  }
});
test('the ranges hold: hour 0-23, minute 0-59, period 1-10080', () => {
  for (const bad of [['24', '0', '10'], ['-1', '0', '10'], ['8', '60', '10'], ['8', '-1', '10'], ['8', '30', '0'], ['8', '30', '-3'], ['8', '30', '10081']]) {
    assertTrue(!!S.parseEntryInput(...bad).error, 'refused ' + JSON.stringify(bad));
  }
  assertTrue(!S.parseEntryInput('0', '0', '1').error, 'the minimum window is valid');
  assertTrue(!S.parseEntryInput('23', '59', '10080').error, 'the maximum window is valid');
});
test('the period is required — no forever by accident', () => {
  const r = S.parseEntryInput('8', '30', '0');
  assertTrue(!!r.error, '0 minutes refused');
  assertTrue(/forever|required/i.test(r.error), 'it says why');
});

test('formatEntry reads "08:30 — 720 min"', () => {
  assertEqual(S.formatEntry({ h: 8, m: 30, minutes: 720 }), '08:30 — 720 min');
  assertEqual(S.formatEntry({ h: 0, m: 5, minutes: 1 }), '00:05 — 1 min');
  assertEqual(S.formatEntry(null), '');
});

test('addEntry appends and refuses an exact duplicate', () => {
  const r = S.addEntry([{ h: 8, m: 30, minutes: 720 }], { h: 9, m: 0, minutes: 60 });
  assertTrue(!r.error && r.entries.length === 2, 'appended');
  const dup = S.addEntry([{ h: 8, m: 30, minutes: 720 }], { h: 8, m: 30, minutes: 720 });
  assertTrue(!!dup.error, 'same time and period refused');
  assertTrue(!S.addEntry([{ h: 8, m: 30, minutes: 720 }], { h: 8, m: 30, minutes: 721 }).error, 'a different period is a different window');
  assertEqual(S.addEntry(undefined, { h: 1, m: 0, minutes: 5 }).entries.length, 1, 'works on an empty list');
});

test('removeEntry removes the matching row only', () => {
  const list = [{ h: 8, m: 30, minutes: 720 }, { h: 9, m: 0, minutes: 60 }];
  const r = S.removeEntry(list, { h: 8, m: 30, minutes: 720 });
  assertEqual(JSON.stringify(r.entries), '[{"h":9,"m":0,"minutes":60}]');
  const none = S.removeEntry(list, { h: 12, m: 0, minutes: 10 });
  assertEqual(none.entries.length, 2, 'no match: the list comes back unchanged');
  const orig = [{ h: 8, m: 30, minutes: 720 }];
  S.removeEntry(orig, orig[0]);
  assertEqual(orig.length, 1, 'the caller\'s list is not mutated');
});

test('the module exposes what mount needs', () => {
  assertTrue(typeof S.mount === 'function', 'mount');
  assertTrue(S.MAX_MINUTES === 10080, 'the cap matches the server');
});

summarize();
