'use strict';
// recording-scheduler.js — the recording OFF scheduler on the settings page: per camera, the
// windows of every day when its recording is switched OFF (at h:m for N minutes — the plain
// timed switch of the dashboard does the "back ON" part), with a simple form to add a window
// and a delete button on every row. Everything acts at once, like the camera list and the
// sound library: a window is not part of APPLY. The schedule itself lives on the relay (it
// keeps working with no dashboard open, survives restarts, and a hand ON during a running
// window cancels that window for today); this page reads and writes it through
// recording-schedule.php, which adds the secret control key — the browser never sees it.
//
//   const scheduler = CamRecordingScheduler.mount(container, { fetch, notify, run, cameras });
//   scheduler.refresh()      reads the schedules again (also after the camera list changes)
//
// The server decides what is a valid window (recording-schedule.php / CamLogic, and the relay
// behind them); the checks here only save a round trip and say it in plain words — nothing
// depends on them. Every number and message that comes from the server is put on the page as
// TEXT, never as markup.
// The pure helpers are tested in tests/node/test_recording_scheduler.js.

(function (root) {
  // The same cap the manual switch has (a week); there is deliberately no "forever" — a window
  // without an end is exactly what the scheduler exists to prevent.
  const MAX_MINUTES = 10080;
  const AJAX_HEADERS = { 'X-Requested-With': 'camdash' };

  // What the person typed -> one schedule entry { h, m, minutes }, or the words to say.
  // Accepts whole numbers (and numeric strings, which number inputs may still hold).
  function parseEntryInput(hour, minute, minutes) {
    const nums = {};
    for (const [key, raw, max] of [['h', hour, 23], ['m', minute, 59]]) {
      const v = typeof raw === 'number' ? raw : String(raw === undefined || raw === null ? '' : raw).trim();
      if (!/^\d{1,2}$/.test(v)) return { error: 'Fill the hour and the minute as whole numbers (the hour 0–23, the minute 0–59).' };
      const n = Number(v);
      if (n > max) return { error: 'The ' + (key === 'h' ? 'hour' : 'minute') + ' must be at most ' + max + '.' };
      nums[key] = n;
    }
    const mv = typeof minutes === 'number' ? minutes : String(minutes === undefined || minutes === null ? '' : minutes).trim();
    if (!/^\d{1,9}$/.test(mv)) return { error: 'The period is required: how many minutes the recording stays OFF (a window without an end would leave it OFF forever).' };
    const n = Number(mv);
    if (n < 1) return { error: 'The period must be at least 1 minute (a window without an end would leave the camera OFF forever).' };
    if (n > MAX_MINUTES) return { error: 'The period must be at most ' + MAX_MINUTES + ' minutes.' };
    return { entry: { h: nums.h, m: nums.m, minutes: n } };
  }

  // The words a row shows: "08:30 — 720 min". Plain, the same on every row.
  function formatEntry(e) {
    if (!e || typeof e !== 'object') return '';
    const h = String(e.h).padStart(2, '0');
    const m = String(e.m).padStart(2, '0');
    return h + ':' + m + ' — ' + e.minutes + ' min';
  }

  // Adds one entry to a camera's list. A window that exists already is refused — the same
  // window twice would apply once and mean nothing twice.
  function addEntry(entries, entry) {
    const dup = (entries || []).some((e) => e.h === entry.h && e.m === entry.m && e.minutes === entry.minutes);
    if (dup) return { error: 'That window is scheduled already (same time and period).' };
    return { entries: (entries || []).concat([entry]) };
  }

  // Removes the first row that matches `entry` (the delete button's job). Matching is by the
  // whole window — the same rule addEntry refuses duplicates with.
  function removeEntry(entries, entry) {
    const i = (entries || []).findIndex((e) => e.h === entry.h && e.m === entry.m && e.minutes === entry.minutes);
    if (i < 0) return { entries: (entries || []).slice() };
    const out = (entries || []).slice();
    out.splice(i, 1);
    return { entries: out };
  }

  // deps: fetch, notify(text, kind), run(button, fn) (a busy indicator around an action; default: just run it),
  // cameras: [{ id, name, icon }] — the dashboard's camera list, so the panel shows every camera.
  function mount(container, deps) {
    const doc = container.ownerDocument;
    const {
      fetch: request, notify = () => {}, run = (button, fn) => fn(), cameras = [],
    } = deps;

    const el = (tag, props, ...children) => {
      const e = doc.createElement(tag);
      Object.assign(e, props || {});
      for (const c of children) e.append(c);
      return e;
    };
    const box = el('div', { className: 'sched-list' });
    container.append(
      el('div', { className: 'slot-help', textContent: 'Per camera: the windows of every day when its recording is switched OFF — at the hour:minute for the period, and back ON after it. The times are the relay machine\'s own clock. Turning the recording ON by hand during a window cancels that window for today.' }),
      box,
    );

    // One camera block: its windows and the form to add one.
    function cameraBlock(cam, entries) {
      const rows = el('div', { className: 'sched-rows' });
      if (!entries.length) rows.append(el('div', { className: 'help', textContent: 'No windows scheduled — recording runs every day.' }));
      for (const e of entries) {
        const del = el('button', { className: 'btn', type: 'button', textContent: '🗑 DELETE', title: 'Remove this window from the schedule' });
        del.addEventListener('click', () => run(del, () => setSchedule(cam.id, removeEntry(entries, e).entries, e)));
        rows.append(el('div', { className: 'cam-row sched-row' }, el('div', { className: 'nm', textContent: formatEntry(e) }), del));
      }

      const hour = el('input', { type: 'number', min: '0', max: '23', placeholder: 'h', className: 'sched-num' });
      hour.setAttribute('aria-label', 'Hour of the day (0–23)');
      const minute = el('input', { type: 'number', min: '0', max: '59', placeholder: 'min', className: 'sched-num' });
      minute.setAttribute('aria-label', 'Minute of the hour (0–59)');
      const minutes = el('input', { type: 'number', min: '1', max: String(MAX_MINUTES), placeholder: 'period', className: 'sched-num' });
      minutes.setAttribute('aria-label', 'Period in minutes (required, at least 1)');
      const set = el('button', { className: 'btn', type: 'button', textContent: 'SET', title: 'Add the window to the schedule' });

      set.addEventListener('click', () => run(set, async () => {
        const checked = parseEntryInput(hour.value, minute.value, minutes.value);
        if (checked.error) { notify(checked.error, 'error'); return; }
        const added = addEntry(entries, checked.entry);
        if (added.error) { notify(added.error, 'error'); return; }
        const r = await setSchedule(cam.id, added.entries);
        if (r) {
          hour.value = '';
          minute.value = '';
          minutes.value = '';
        }
      }));

      return el('div', { className: 'cam-row sched-cam' },
        el('div', { className: 'nm' }, (cam.icon || '🎥') + ' ' + cam.name, el('small', { textContent: cam.id })),
        rows,
        el('div', { className: 'add' },
          el('span', { className: 'help', textContent: 'Recording turns off at' }),
          hour, minute, el('span', { className: 'help', textContent: 'for' }),
          minutes, el('span', { className: 'help', textContent: 'minute(s)' }),
          set));
    }

    // Replaces one camera's schedule on the relay. On success the answer's entries (what is
    // actually stored) are drawn. Returns true when it worked. `removed` only names the row
    // in the toast.
    async function setSchedule(camId, entries, removed) {
      let res;
      try {
        res = await request('recording-schedule.php', {
          method: 'POST',
          headers: Object.assign({ 'Content-Type': 'application/json' }, AJAX_HEADERS),
          body: JSON.stringify({ cam: camId, entries: entries.map((e) => ({ h: e.h, m: e.m, minutes: e.minutes })) }),
        });
      } catch (err) {
        notify('Could not reach the dashboard server', 'error');
        return false;
      }
      const data = await res.json().catch(() => ({}));
      if (!res.ok || !data.ok) { notify(data.error || ('Error ' + res.status), 'error'); return false; }
      notify(removed ? ('Removed ' + formatEntry(removed) + ' from ' + camId + '.')
        : ('Scheduled ' + formatEntry(data.entries[data.entries.length - 1] || entries[entries.length - 1]) + ' for ' + camId + '.'), 'ok');
      await refresh();
      return true;
    }

    async function refresh() {
      let res;
      try {
        res = await request('recording-schedule.php', { headers: AJAX_HEADERS });
      } catch (err) {
        box.textContent = '';
        box.append(el('div', { className: 'help', textContent: 'Could not reach the dashboard server.' }));
        return;
      }
      const data = await res.json().catch(() => ({}));
      box.textContent = '';
      if (!res.ok || !data.ok) {
        box.append(el('div', { className: 'help', textContent: data.error || ('Error ' + res.status) }));
        return;
      }
      if (!Array.isArray(cameras) || cameras.length === 0) {
        box.append(el('div', { className: 'help', textContent: 'No cameras yet — add one above.' }));
        return;
      }
      for (const cam of cameras) box.append(cameraBlock(cam, Array.isArray(data.cameras[cam.id]) ? data.cameras[cam.id] : []));
    }

    return { refresh };
  }

  const api = { mount, parseEntryInput, formatEntry, addEntry, removeEntry, MAX_MINUTES };
  root.CamRecordingScheduler = api;
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
})(typeof window !== 'undefined' ? window : globalThis);
