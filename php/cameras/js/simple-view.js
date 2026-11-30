'use strict';
// simple-view.js — simple-view.php: shows one camera, the pager, the status line and the slideshow. The
// decisions (next camera, what is shown at once, priorities) are in js/simple-logic.js; this only wires
// them to the page. Everything live arrives on ONE mux.php connection (js/mux-pictures.js): the picture of the
// camera being shown (one at a time: switching hides the old one and shows the new one), the recording state
// (the status line and the red frame around the picture) and the detectors' readings (motion). Nothing is
// polled. While the connection is down the picture is blank (its alt text shows) and nothing is known: the
// status line says so. A camera that is not connected is skipped by the slideshow and, when picked
// by hand, has its stale last picture covered with an "offline" message (js/camera-offline.js). A click on the picture
// toggles full screen of the picture alone, the FULL SCREEN button toggles it for the whole page with the status line
// (js/fullscreen.js). While the slideshow runs (it is on when the page opens), "NEXT IN n s" and a bar
// under the picture show the time left before the next camera; when the slideshow only HOLDS on the camera
// on screen (it is recording, or it saw somebody) the bar stays and freezes instead of vanishing — its four
// pixels would otherwise move the page whenever the red recording frame lights up. The status line is a row that
// wraps on a phone: every text in it that changes reserves the room of its widest wording (js/stable-text.js, F-35),
// so a change of value can never move the line breaks and hop the page.

(function () {
  const S = window.CamSimple;
  const root = document.getElementById('view');
  if (!S || !window.CamOffline || !window.CamMuxPictures || !root) return;

  const TICK_MS = 1000;     // clock, and how often the slideshow looks at the situation
  const VIEW_KEEP_MS = 20000;   // the live view of a detector is renewed this often while the slideshow runs
  const DEFAULT_SLIDESHOW_SECONDS = 10;

  function readCameras() {
    try {
      const list = JSON.parse(root.dataset.cameras);
      return Array.isArray(list) ? list.filter((c) => c && typeof c.id === 'string') : [];
    } catch (e) {
      return [];
    }
  }

  const cameras = readCameras();
  const ids = cameras.map((c) => c.id);
  const nameOf = (id) => (cameras.find((c) => c.id === id) || { name: id }).name;
  const iconOf = (id) => (cameras.find((c) => c.id === id) || {}).icon || '';
  const slideshowMs = (Number(root.dataset.slideshowSeconds) || DEFAULT_SLIDESHOW_SECONDS) * 1000;

  const el = (id) => document.getElementById(id);
  const picture = el('picture');
  const pictureBox = el('picture-box');   // what goes full screen: everything laid over the picture goes with it
  let current = ids.includes(root.dataset.current) ? root.dataset.current : ids[0];
  let slideshow = null;            // the running slideshow, or null
  let status = null;               // the newest recording state of the cameras the relay pushed (null: not known)
  let detectors = null;            // the newest readings of the detectors (null: not known)
  const viewAsked = {};            // detector id -> when its live view was last requested
  const humans = S.createHumanHold();   // a camera that had a human keeps it for a moment when a look is lost or fails

  // How interesting each camera is at `now`, the way the slideshow (and its countdown) must see it: from the last
  // answers of the relay, with a human held through a gap in them. One place, so they can never disagree.
  const situation = (now) => humans.apply(now, S.priorities(ids, status, detectors));

  // The status line and the red frame around the picture follow the recording state of the current camera.
  // The line is a flex row that wraps on a phone: every text in it that changes reserves the width of its
  // widest wording (js/stable-text.js, F-35), or a change of value would move the line breaks and hop the page.
  const REC_LABELS = ['RECORDING: –', 'RECORDING: ON', 'RECORDING: off'];   // what renderRecording composes
  const SLIDESHOW_OFF = '▶ SLIDESHOW';
  const SLIDESHOW_ON = '⏸ SLIDESHOW ON';
  const SLIDESHOW_LABELS = [SLIDESHOW_OFF, SLIDESHOW_ON];                   // what setSlideshow puts on the button
  const SCREEN_LABELS = ['SCREEN: KEPT ON', 'SCREEN: KEPT ON (VIDEO)', 'SCREEN: NOT HELD – TOUCH THE PAGE'];
  function renderRecording() {
    const rec = el('rec');
    const on = S.isRecording(status, current);
    rec.textContent = 'RECORDING: ' + (status === null ? '–' : on ? 'ON' : 'off');
    rec.className = on ? 'rec-on' : 'rec-off';
    if (pictureBox) pictureBox.classList.toggle('recording', on);
  }

  // A camera that is not connected sends nothing, and the picture would stay on its last frame: cover it with the
  // "offline" message until the camera is back.
  function renderOffline() {
    window.CamOffline.render(el('offline'), status, current);
  }

  // Only the camera on screen is asked for: the old one is hidden first (its picture is dropped from the one
  // connection, which is renewed once for both calls) and frames of any other camera are never painted.
  function show(id) {
    if (id !== current && current !== undefined) pictures.hide(current);
    current = id;
    pictures.show(id);
    picture.alt = nameOf(id);
    el('cam-name').textContent = nameOf(id);
    el('cam-icon').textContent = iconOf(id);
    document.title = nameOf(id) + ' — ESP32-CAM Dashboard';
    try { history.replaceState(null, '', 'simple-view.php?cam=' + encodeURIComponent(id)); } catch (e) { /* not allowed here: the address just stays */ }
    renderRecording();
    renderOffline();
  }

  function step(direction) {
    const id = S.neighbor(ids, current, direction);
    if (id === null) return;
    if (slideshow) slideshow.show(id, Date.now());   // the viewer's choice gets a full time
    show(id);
    renderCountdown(Date.now(), situation(Date.now()));
  }

  function setSlideshow(on) {
    if (!on) for (const id of ids) delete viewAsked[id];   // the views lapse by themselves: the detectors rest again
    slideshow = on ? S.createSlideshow(ids, current, slideshowMs, Date.now()) : null;
    const button = el('slideshow');
    button.classList.toggle('on', on);
    button.setAttribute('aria-pressed', on ? 'true' : 'false');
    if (on) keepViews();
    button.textContent = on ? SLIDESHOW_ON : SLIDESHOW_OFF;
    lastFraction = 0;
    renderCountdown(Date.now(), on ? situation(Date.now()) : null);
  }

  // The slideshow's "time left" indicator: seconds in the status line and a bar under the picture that runs
  // out. The seconds hide when there is nothing to count — with visibility, never with `hidden`: this
  // status line is a flex row that wraps, and a display:none item would LEAVE the row's flow, letting the
  // remaining items re-break their lines by a whole row on the fonts whose widths allow it (the hold hopped
  // the picture by 32px on the CI runner, F-35). The item stands in the row instead, invisible, at the room
  // its reservation keeps — the row's breaking then depends on the screen's width alone. The bar cannot
  // hide with them: it belongs to the slideshow MODE, not to whether a countdown runs this
  // second — a camera that records (or saw somebody) holds the slideshow, and hiding the bar then would
  // grow the picture by the bar's four pixels and hop the page, at the very moment the red recording frame
  // lights up around it. While the slideshow holds, the bar freezes where it stands and runs on when the
  // hold lifts. Stopping the slideshow with the button is the user's own decision: the bar goes with the mode.
  let lastFraction = 0;
  function renderCountdown(now, prio) {
    const left = slideshow ? S.countdown(slideshow.remainingMs(now, prio), slideshowMs) : null;
    el('countdown-bar').hidden = !slideshow;
    el('countdown').classList.toggle('off', left === null);
    if (left === null) return;
    el('countdown').textContent = S.countdownText(left.seconds);
    // Back to full after a switch must not slide up slowly: only the running-out is animated.
    el('countdown-fill').style.transition = left.fraction > lastFraction ? 'none' : '';
    el('countdown-fill').style.width = (left.fraction * 100) + '%';
    lastFraction = left.fraction;
  }

  function tick() {
    el('clock').textContent = S.formatClock(new Date());
    if (!slideshow) { renderCountdown(Date.now(), null); return; }
    const now = Date.now();
    const prio = situation(now);
    keepViews();   // no poll to ride on any more: the tick renews the views (viewRequests lets one through per VIEW_KEEP_MS)
    const next = slideshow.tick(now, prio);
    if (next !== null) show(next);
    renderCountdown(now, prio);
  }

  // A resting detector sends no sensor values. The slideshow needs them (motion, person) of all cameras, so
  // while it runs the live view of every detector is switched on and renewed; it is never turned off here
  // (another viewer may be watching) but lapses by itself when nobody renews it.
  function keepViews() {
    if (!slideshow) return;
    const now = Date.now();
    for (const { id, action } of S.viewRequests(ids, detectors, viewAsked, now, VIEW_KEEP_MS)) {
      viewAsked[id] = now;
      fetch('detector-view.php?cam=' + encodeURIComponent(id) + '&action=' + action, {
        method: 'POST', credentials: 'same-origin', headers: { 'X-Requested-With': 'camdash' },
      }).catch(() => { delete viewAsked[id]; });   // out of reach: ask again at the next tick
    }
  }

  // What the relay pushed is all there is to know: the pages' state follows it, and the slideshow and the
  // status line are brought up to date at once (a camera that has just started recording is shown now, not
  // at the next second).
  function refresh() {
    renderRecording();
    renderOffline();
    tick();
  }

  const asMap = (data) => (data && typeof data === 'object' && !Array.isArray(data) ? data : null);

  const alarmSounds = window.CamAlarmSounds ? window.CamAlarmSounds.create() : null;   // plays the alarm sounds the relay asks the browsers for
  const pictures = window.CamMuxPictures.create({
    url: 'mux.php',
    onAlarms: alarmSounds ? alarmSounds.handle : undefined,
    // Only the camera on screen has an image; a frame of any other is dropped by the caller.
    imgFor: (kind, id) => (kind === 'cam' && id === current ? picture : null),
    onStatus: (data) => { detectors = asMap(data); refresh(); },
    onCameraStatus: (data) => { status = asMap(data); refresh(); },
    // The connection ended (it opens again by itself): nothing is known until it is back, and the picture
    // that stands is the last one — blank it rather than show a frozen image as if it were live.
    onDown: () => {
      status = null;
      detectors = null;
      picture.removeAttribute('src');
      refresh();
    },
  });

  // F-35: the status line is a flex row that wraps on a phone, so no text in it may change where the lines
  // break. Reserve, before the first paint, the room of the widest wording of everything that changes here.
  // (The clock is left out: its text is always the same eight characters. The camera's title is its two plain
  // spans, icon and name, each reserved for the widest of ALL the cameras — the slideshow switches cameras,
  // and a longer name would otherwise move the line breaks at every switch.) The page works without the
  // helper: only the jumps are left then.
  function reserveStatusLine() {
    const stable = window.CamStableText;
    if (!stable) return;
    stable.reserve(el('countdown'), S.countdownTexts(Math.ceil(slideshowMs / 1000)));
    stable.reserve(el('rec'), REC_LABELS);
    stable.reserve(el('slideshow'), SLIDESHOW_LABELS);
    stable.reserve(el('screen-state'), SCREEN_LABELS);
    stable.reserve(el('cam-name'), cameras.map((c) => c.name));
    stable.reserve(el('cam-icon'), cameras.map((c) => c.icon || ''));
  }
  reserveStatusLine();

  // ── The swipe (#168): page to the previous / next camera with a horizontal drag, the way photo
  // galleries do — on a phone or tablet by a finger, on a desktop by dragging with the mouse. The
  // picture follows the finger while the drag is horizontal (`touch-action: pan-y` in the page's style
  // keeps the page's own vertical scrolling native, so only a horizontal pan arrives here); a drag past
  // the threshold commits — the frame on screen slides out and the new camera's picture slides in from
  // the side the gallery logic says. A short drag snaps back and, being a tap, still toggles the full
  // screen; a committed swipe swallows the click it ends with, or the page would throw itself full
  // screen whenever somebody swiped.
  const SWIPE_THRESHOLD = 48;   // px of horizontal travel that counts as a page gesture
  const SWIPE_DRAG_SLOP = 8;    // px before the picture starts following the finger (a tap stays a tap)
  const SWIPE_MS = 200;         // the slide's length
  function wireSwipe() {
    if (!pictureBox) return;
    let drag = null;            // the pointer being tracked: { pointerId, x0, y0, following }
    let suppressClick = false;  // a committed swipe ends with a click: swallow exactly that one
    // Runs before the full screen toggle's own click listener (this wiring happens first): a committed
    // swipe must not also toggle the full screen.
    pictureBox.addEventListener('click', (e) => {
      if (suppressClick) { e.stopPropagation(); e.preventDefault(); suppressClick = false; }
    }, true);
    pictureBox.addEventListener('pointerdown', (e) => {
      if (drag || !e.isPrimary || ids.length < 2) return;   // one gesture at a time; one camera has no neighbour
      drag = { pointerId: e.pointerId, x0: e.clientX, y0: e.clientY, following: false };
    });
    pictureBox.addEventListener('pointermove', (e) => {
      if (!drag || e.pointerId !== drag.pointerId) return;
      const dx = e.clientX - drag.x0;
      const dy = e.clientY - drag.y0;
      if (!drag.following && Math.abs(dx) > SWIPE_DRAG_SLOP && Math.abs(dx) > Math.abs(dy)) {
        drag.following = true;
        picture.style.transition = 'none';
        // #247: the capture engages only when the gesture really becomes a drag. Taken on
        // pointerdown, it would retarget even a plain tap's derived click to the picture box
        // (Chrome fires the click at the capture target), and the picture's own full-screen
        // trigger - a click listener on the <img> - would never hear a tap again.
        try { pictureBox.setPointerCapture(e.pointerId); } catch (err) { /* gone: the drag just never starts */ }
      }
      if (drag.following) picture.style.transform = 'translateX(' + dx + 'px)';
    });
    const end = (e) => {
      if (!drag || e.pointerId !== drag.pointerId) return;
      const d = drag;
      drag = null;
      const dir = d.following ? S.swipeVerdict(d.x0, d.y0, e.clientX, e.clientY, SWIPE_THRESHOLD) : 0;
      if (dir !== 0) {
        suppressClick = true;
        slideTo(dir);
      } else if (d.following) {
        picture.style.transition = '';   // not a page gesture: snap the picture back where it belongs
        picture.style.transform = '';
      }
    };
    pictureBox.addEventListener('pointerup', end);
    pictureBox.addEventListener('pointercancel', (e) => {
      if (!drag || e.pointerId !== drag.pointerId) return;
      picture.style.transition = '';
      picture.style.transform = '';
      drag = null;
    });
  }
  // The gallery motion of a committed swipe: the frame on screen slides out while the new camera's
  // picture slides in from the far side. The old frame rides a GHOST (a clone with the last frame — the
  // live <img> is the one the mux paints the new camera into), both moves are transform-only
  // transitions, and the ghost is removed once it is off-screen (a timeout, so a hidden tab cannot
  // leave one behind). Reduced-motion visitors (the page's style turns the transitions off) still get
  // the page change, without the animation.
  function slideTo(dir) {
    const ghost = picture.cloneNode();
    ghost.removeAttribute('id');
    ghost.className += ' tb-swipe-ghost';
    pictureBox.appendChild(ghost);
    ghost.style.transform = 'translateX(0)';
    picture.style.transition = 'none';
    picture.style.transform = 'translateX(' + (dir * 100) + '%)';
    requestAnimationFrame(() => {
      picture.style.transition = 'transform ' + SWIPE_MS + 'ms ease-out';
      picture.style.transform = 'translateX(0)';
    });
    step(dir);   // the camera switches at once: the mux paints the new picture into the sliding-in <img>
    setTimeout(() => ghost.remove(), SWIPE_MS * 2);
  }

  wireSwipe();

  // Two ways into full screen, both toggles (the page works without the helper: no listener, the button stays hidden):
  // a click on the picture shows the picture alone (its box: no status line), the FULL SCREEN button shows the whole
  // page, status line (camera name, clock, recording, countdown) included.
  function wireFullscreen() {
    const fullscreen = window.CamFullscreen;
    if (!fullscreen) return;
    const toggleOnClick = (trigger, target) => trigger.addEventListener('click', () => fullscreen.toggle(target));
    if (pictureBox) toggleOnClick(picture, pictureBox);
    const button = el('fullscreen');
    const page = document.documentElement;
    if (!button || !fullscreen.supported(page)) return;   // nothing the button could do here: it stays hidden
    toggleOnClick(button, page);
    // Pressed while the whole page is full screen. (While the picture alone is, its box covers the button.)
    const renderPressed = () => {
      const on = fullscreen.current(document) === page;
      button.classList.toggle('on', on);
      button.setAttribute('aria-pressed', on ? 'true' : 'false');
    };
    fullscreen.watch(renderPressed);   // also when the browser ends it (Esc)
    renderPressed();
    button.hidden = false;
  }

  wireFullscreen();
  el('prev').addEventListener('click', () => step(-1));
  el('next').addEventListener('click', () => step(1));
  el('slideshow').addEventListener('click', () => setSlideshow(slideshow === null));
  document.addEventListener('keydown', (e) => {
    if (e.key === 'ArrowLeft') step(-1);
    else if (e.key === 'ArrowRight') step(1);
  });

  // A phone or tablet must not switch its screen off while the pictures run (the page works without the helper).
  if (window.CamScreenKeeper) {
    const keeper = window.CamScreenKeeper.create();
    keeper.keepAwake();
    const state = el('screen-state');
    // Says what holds the screen, so a device that still goes dark can be told apart from one that is not held.
    // Said AT ONCE (not at the first tick two seconds in): the line shows up with the page, and with its width
    // reserved above (F-35) its text changing as the keeper finds its method moves nothing.
    const renderScreenState = () => {
      if (!state) return;
      const how = keeper.method();
      state.hidden = false;
      state.textContent = how === 'wake-lock' ? SCREEN_LABELS[0] : how === 'video' ? SCREEN_LABELS[1] : SCREEN_LABELS[2];
    };
    renderScreenState();
    setInterval(renderScreenState, 2000);
  }

  if (current !== undefined) pictures.show(current);   // (no usable camera list: nothing to show)
  pictures.watchCameraStatus(true);
  pictures.watchStatus(true);
  if (alarmSounds) pictures.watchAlarms(true);
  setSlideshow(true);   // the slideshow runs from the moment the page opens; the button stops it
  tick();
  setInterval(tick, TICK_MS);
})();
