/* dp1.js - pack DP1 (20 Nov 2026). DP1
   1. The schedule bars, for Winston and the office only (the server prints the markers only for them): on "The next
      three weeks" (the client home) and on the Schedule tab's chart. Drag a bar to move it, drag its right end to make
      it longer or shorter, or click it (tap on a phone, Enter on a keyboard) for Earlier / Later / Shorter / Longer.
      After a move, one question: move the steps after it too? Undo after every save.
   2. Add to my calendar: the menu (subscribe on iPhone/Mac/Outlook, Google, or download a file).
   3. Copy on the Payments card's Zelle box.
   Fails safe: with this file missing, the bars are plain pictures, the calendar button downloads the file as before. */
(function () {
  'use strict';
  if (window.__dp1) return; window.__dp1 = 1;
  var D = document;
  function $$(s, r) { return Array.prototype.slice.call((r || D).querySelectorAll(s)); }
  function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }

  /* ---------------------------------------------------------------- dates: YYYY-MM-DD, worked at noon so a clock change never moves a day */
  function P(s) { var p = String(s).split('-'); return new Date(+p[0], +p[1] - 1, +p[2], 12); }
  function F(d) { var m = d.getMonth() + 1, x = d.getDate(); return d.getFullYear() + '-' + (m < 10 ? '0' : '') + m + '-' + (x < 10 ? '0' : '') + x; }
  function addD(s, n) { var d = P(s); d.setDate(d.getDate() + n); return F(d); }
  function addW(s, n) { if (!n) return s; var d = P(s), st = n > 0 ? 1 : -1, k = Math.abs(n); while (k) { d.setDate(d.getDate() + st); var w = d.getDay(); if (w !== 0 && w !== 6) k--; } return F(d); }
  function diff(a, b) { return Math.round((P(b) - P(a)) / 864e5); }
  function wdBetween(a, b) { if (a === b) return 0; var st = b > a ? 1 : -1, n = 0, d = P(a), end = P(b); while ((st > 0 && d < end) || (st < 0 && d > end)) { d.setDate(d.getDate() + st); var w = d.getDay(); if (w !== 0 && w !== 6) n += st; } return n; }
  var MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'], DAY = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
  function nice(s) { var d = P(s); return DAY[d.getDay()] + ', ' + MON[d.getMonth()] + ' ' + d.getDate(); }
  function rng(s, e, ms) { return (ms || s === e) ? nice(s) : nice(s) + ' to ' + nice(e); }

  /* ---------------------------------------------------------------- the two kinds of chart */
  function base(el, d) {
    return { el: el, slug: d.slug, csrf: d.csrf, api: d.api || '/dp1_api.php', tasks: d.tasks, undo: [], busy: false, panel: null, panelAfter: d.after, onSaved: d.onSaved || function () {} };
  }
  // "The next three weeks": 15 columns, Monday to Friday, three weeks from data-dp1-start. Moves in workdays.
  function cardGrid(el) {
    var list; try { list = JSON.parse(el.getAttribute('data-dp1-tasks') || '[]'); } catch (x) { return null; }
    var tasks = {}; list.forEach(function (t) { tasks[t.id] = t; });
    var start = el.getAttribute('data-dp1-start'), last = addD(start, 18);
    function col(ymd, isEnd) { var d = diff(start, ymd); if (d < 0) return isEnd ? -1 : 0; var w = Math.floor(d / 7), dow = d % 7; if (dow >= 5) { if (isEnd) dow = 4; else { w++; dow = 0; } } return Math.min(15, w * 5 + dow); }
    var G = base(el, { slug: el.getAttribute('data-dp1-slug'), csrf: el.getAttribute('data-dp1-csrf'), api: el.getAttribute('data-dp1-api'), tasks: tasks, after: el });
    G.unit = 'wd'; G.add = addW; G.between = wdBetween; G.word = 'workday';
    G.ppu = function (bar) { return bar.parentNode.getBoundingClientRect().width / 15; };
    G.place = function (bar, t) {
      var vis = !(t.e < start || t.s > last), c0 = col(t.s < start ? start : t.s, false), c1 = col(t.e > last ? last : t.e, true);
      if (c0 > 14) vis = false; if (c1 < c0) c1 = c0;
      bar.style.visibility = vis ? '' : 'hidden';
      bar.classList.toggle('dp1-nores', t.e > last);   // its end is past the card's edge: no resize handle
      if (!vis) return;
      if (t.ms) bar.style.left = 'calc(' + ((c0 + 0.5) / 15 * 100).toFixed(3) + '% - 8px)';
      else { bar.style.left = (c0 / 15 * 100).toFixed(3) + '%'; bar.style.width = ((Math.min(14, c1) - c0 + 1) / 15 * 100).toFixed(3) + '%'; }
    };
    G.note = 'Moves skip Saturdays and Sundays, like this chart.';
    G.endHidden = function (t) { return t.e > last; };   // the bar runs past the card's right edge: its end cannot be grabbed here
    return G;
  }
  // The Schedule tab: render_gantt's chart, a straight time line from minT over span seconds. Moves in days.
  function ganttGrid(script) {
    var data; try { data = JSON.parse(script.textContent); } catch (x) { return null; }
    var card = script.previousElementSibling, g = card && card.querySelector('.gantt');
    if (!g) return null;
    var rows = $$('.gtrow', g), miles = $$('.goverlay .gmstone', g);
    if (rows.length !== data.tasks.length || miles.length !== data.miles.length) return null;   // not the chart this was made for: leave it alone
    var tasks = {}; data.all.forEach(function (t) { tasks[t.id] = t; });
    var baseDay = data.base, dayPct = 86400 / data.span * 100;
    function pct(ymd) { return Math.max(0, Math.min(100, diff(baseDay, ymd) * dayPct)); }
    function mark(el, t, kind) {
      if (t.tr) { el.setAttribute('data-dp1-id', 'tr'); el.setAttribute('data-dp1-tr', '1'); el.title = t.n + ': a trade partner\'s booking. Change it on the Trades tab.'; return; }
      if (!t.id) return;
      el.setAttribute('data-dp1-id', t.id); el.tabIndex = 0; el.setAttribute('role', 'button');
      el.setAttribute('aria-label', t.n + ', ' + rng(t.s, t.e, t.ms) + '. Drag to move, or press Enter to change the dates.');
      if (kind) el.classList.add(kind);
    }
    rows.forEach(function (r, i) { var b = r.querySelector('.gbar'); if (b) { mark(b, data.tasks[i], 'dp1-gb'); if (pct(data.tasks[i].e) >= 100) b.classList.add('dp1-nores'); } });
    miles.forEach(function (m, i) { mark(m, data.miles[i], 'dp1-gm'); });
    card.setAttribute('data-dp1-grid', 'day');
    var G = base(card, { slug: data.slug, csrf: data.csrf, api: data.api, tasks: tasks, after: card });
    G.unit = 'day'; G.add = addD; G.between = diff; G.word = 'day';
    G.ppu = function (bar) { return bar.parentNode.getBoundingClientRect().width * dayPct / 100; };
    G.place = function (bar, t) {
      var l = pct(t.s);
      bar.classList.toggle('dp1-nores', pct(t.e) >= 100);
      bar.style.left = l.toFixed(2) + '%';
      if (!t.ms) bar.style.width = Math.max(2, pct(t.e) - l).toFixed(2) + '%';
    };
    G.note = '';
    G.endHidden = function (t) { return pct(t.e) >= 100; };
    // the Schedule form under the chart: its date boxes must show what was just saved, or saving a row would put the old dates back
    G.onSaved = function (t) {
      if (t.ms) barsOf(G, t.id).forEach(function (m) {   // the diamond's own words: "Inspection · Nov 24", "in 4 days"
        var d = P(t.s), l = m.querySelector('.gml'), w = m.querySelector('.gmd'), n = diff(data.today, t.s);
        if (l) l.textContent = t.n + ' \u00b7 ' + MON[d.getMonth()] + ' ' + d.getDate();
        if (w) { w.textContent = n >= 0 ? 'in ' + n + ' day' + (n === 1 ? '' : 's') : ''; w.hidden = n < 0; }
      });
      $$('.schedrow form').forEach(function (f) {
        var a = f.querySelector('input[name="act"]'), i = f.querySelector('input[name="i"]');
        if (!a || a.value !== 'sched_update' || !i || +i.value !== +t.i) return;
        var s = f.querySelector('input[name="start"]'), e = f.querySelector('input[name="end"]');
        if (s) s.value = t.s; if (e) e.value = t.ms ? '' : t.e;
      });
    };
    card.__dp1 = G;
    return G;
  }
  function gridOf(bar) {
    var el = bar.closest('[data-dp1-grid]'); if (!el) return null;
    if (!el.__dp1 && el.getAttribute('data-dp1-grid') === 'wd') el.__dp1 = cardGrid(el);
    return el.__dp1 || null;
  }
  function barsOf(G, id) { return $$('[data-dp1-id="' + id + '"]', G.el); }
  // a bar dp1 has moved keeps still: the card's grow-in animation must not start again on it (dp1-still)
  function placeAll(G, id, t) { barsOf(G, id).forEach(function (b) { b.classList.add('dp1-still'); G.place(b, t); }); }

  /* ---------------------------------------------------------------- the panel under a chart: messages, the question, the buttons */
  function panel(G) {
    if (G.panel && D.contains(G.panel)) return G.panel;
    var p = D.createElement('div'); p.className = 'dp1-panel';
    p.innerHTML = '<div class="dp1-msg" role="status" aria-live="polite"></div><div class="dp1-ask" hidden></div><div class="dp1-sheet" hidden></div>';
    G.panelAfter.parentNode.insertBefore(p, G.panelAfter.nextSibling);
    G.panel = p; return p;
  }
  function say(G, text, kind, withUndo) {
    var m = panel(G).querySelector('.dp1-msg');
    m.className = 'dp1-msg' + (kind ? ' dp1-' + kind : '');
    m.innerHTML = '<span>' + esc(text) + '</span>' + (withUndo && G.undo.length ? '<button type="button" class="dp1-link" data-dp1-undo>Undo</button>' : '');
  }
  function clearAsk(G) {
    if (!G.panel) return;
    var a = G.panel.querySelector('.dp1-ask'); a.hidden = true; a.innerHTML = '';
    $$('.dp1-hl', G.el).forEach(function (b) { b.classList.remove('dp1-hl'); });
  }
  function closeSheet(G, restore) {
    if (!G.panel) return;
    var s = G.panel.querySelector('.dp1-sheet');
    if (restore && s.__t) placeAll(G, s.__t.id, s.__t);
    s.hidden = true; s.innerHTML = ''; s.__t = null;
  }

  /* ---------------------------------------------------------------- saving */
  function save(G, changes, why, cb) {
    G.busy = true; say(G, 'Saving...');
    var fd = new FormData();
    fd.append('act', 'set'); fd.append('job', G.slug); fd.append('csrf', G.csrf); fd.append('why', why); fd.append('changes', JSON.stringify(changes));
    var undoIt = function () { changes.forEach(function (c) { var t = G.tasks[c.id]; if (t) placeAll(G, c.id, t); }); };
    fetch(G.api, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json().catch(function () { return { ok: false, msg: 'The portal did not answer properly. Nothing was saved. Try again.' }; }); })
      .then(function (j) {
        G.busy = false;
        if (!j || !j.ok) { undoIt(); if (why === 'undo') G.undo.push(changes); say(G, (j && j.msg) || 'Not saved. Try again.', 'bad', why === 'undo'); if (cb) cb(false); return; }
        var back = [];
        changes.forEach(function (c) {
          var t = G.tasks[c.id], a = j.tasks && j.tasks[c.id]; if (!t || !a) return;
          back.push({ id: c.id, from: [a[0], a[1]], to: [t.s, t.e] });
          t.s = a[0]; t.e = a[1]; placeAll(G, c.id, t); G.onSaved(t);
          barsOf(G, c.id).forEach(function (b) { if (b.hasAttribute('aria-label')) b.setAttribute('aria-label', t.n + ', ' + rng(t.s, t.e, t.ms) + '. Drag to move, or press Enter to change the dates.'); });
        });
        if (why !== 'undo') G.undo.push(back);
        say(G, j.msg, 'ok', true);
        if (cb) cb(true);
      })
      .catch(function () { G.busy = false; undoIt(); if (why === 'undo') G.undo.push(changes); say(G, 'Not saved: the portal could not be reached. Check the connection and try again.', 'bad', why === 'undo'); if (cb) cb(false); });
  }
  // one step to its new dates; then, for a move, the question about the steps after it (Option B)
  function commit(G, t, ns, ne) {
    var s0 = t.s, e0 = t.e, n = t.n;
    var delta = G.between(e0, ne);
    var after = [], trades = 0;
    Object.keys(G.tasks).forEach(function (id) {
      var x = G.tasks[id]; if (id === t.id || x.done) return;
      if (x.s > e0) { if (x.tr) trades++; else after.push(x); }
    });
    save(G, [{ id: t.id, from: [s0, e0], to: [ns, ne] }], 'move', function (ok) {
      if (!ok || !delta || (!after.length && !trades)) return;
      var a = panel(G).querySelector('.dp1-ask');
      var k = Math.abs(delta), dir = delta > 0 ? 'later' : 'earlier', unit = k + ' ' + G.word + (k === 1 ? '' : 's');
      if (!after.length) { a.innerHTML = '<span>' + esc('A trade partner\'s booking comes after ' + n + '. It stays put: change it on the Trades tab.') + '</span>'; a.hidden = false; return; }
      a.innerHTML = '<span class="dp1-q">' + esc('Move the ' + (after.length === 1 ? 'step' : after.length + ' steps') + ' after ' + n + ' ' + unit + ' ' + dir + ' too?') + '</span>'
        + '<span class="dp1-qb"><button type="button" class="dp1-btn" data-dp1-yes>Move ' + (after.length === 1 ? 'it' : 'them') + ' too</button><button type="button" class="dp1-btn dp1-ghost" data-dp1-no>Just this one</button></span>'
        + (trades ? '<small>' + esc((trades === 1 ? 'A trade partner\'s booking' : trades + ' trade partner bookings') + ' after it stay' + (trades === 1 ? 's' : '') + ' put. Change those on the Trades tab.') + '</small>' : '');
      a.hidden = false;
      after.forEach(function (x) { barsOf(G, x.id).forEach(function (b) { b.classList.add('dp1-hl'); }); });
      a.__go = function () {
        var ch = after.map(function (x) { var s = G.add(x.s, delta); return { id: x.id, from: [x.s, x.e], to: [s, x.ms ? s : G.add(x.e, delta)] }; });
        clearAsk(G);
        save(G, ch, 'after');
      };
      var y = a.querySelector('[data-dp1-yes]'); if (y) y.focus({ preventScroll: true });
    });
  }

  /* ---------------------------------------------------------------- the buttons (a click, a tap, or Enter) */
  function openSheet(G, bar) {
    var t = G.tasks[bar.getAttribute('data-dp1-id')]; if (!t) return;
    clearAsk(G); closeSheet(G, true);
    var s = panel(G).querySelector('.dp1-sheet');
    var cur = { s: t.s, e: t.e, ms: t.ms };
    s.__t = t;
    s.innerHTML = '<div class="dp1-sh-t"><b>' + esc(t.n) + '</b><span data-dp1-when></span></div>'
      + '<div class="dp1-sh-b"><button type="button" class="dp1-btn dp1-ghost" data-dp1-k="e">&larr; Earlier</button><button type="button" class="dp1-btn dp1-ghost" data-dp1-k="l">Later &rarr;</button>'
      + (t.ms ? '' : '<button type="button" class="dp1-btn dp1-ghost" data-dp1-k="s">Shorter</button><button type="button" class="dp1-btn dp1-ghost" data-dp1-k="g">Longer</button>') + '</div>'
      + '<div class="dp1-sh-f"><button type="button" class="dp1-btn" data-dp1-k="save">Save</button><button type="button" class="dp1-btn dp1-ghost" data-dp1-k="x">Cancel</button>' + (G.note ? '<small>' + esc(G.note) + '</small>' : '') + '</div>';
    s.setAttribute('aria-label', 'Change the dates of ' + t.n);
    var when = s.querySelector('[data-dp1-when]');
    var show = function () { when.textContent = rng(cur.s, cur.e, cur.ms); placeAll(G, t.id, cur); };
    s.__k = function (k) {
      if (k === 'e' || k === 'l') { var n = k === 'e' ? -1 : 1; cur.s = G.add(cur.s, n); cur.e = cur.ms ? cur.s : G.add(cur.e, n); show(); }
      else if (k === 's') { var e2 = G.add(cur.e, -1); if (e2 >= cur.s) { cur.e = e2; show(); } }
      else if (k === 'g') { cur.e = G.add(cur.e, 1); show(); }
      else if (k === 'x') { closeSheet(G, true); say(G, ''); bar.focus({ preventScroll: true }); }
      else if (k === 'save') {
        if (cur.s === t.s && cur.e === t.e) { closeSheet(G, false); say(G, 'No change.'); return; }
        var ns = cur.s, ne = cur.e; closeSheet(G, false); commit(G, t, ns, ne);
      }
    };
    s.hidden = false; show();
    var first = s.querySelector('[data-dp1-k="l"]'); if (first) first.focus({ preventScroll: true });
  }

  /* ---------------------------------------------------------------- dragging (a mouse or a pen; a finger scrolls the chart and taps for the buttons) */
  var drag = null, swallowUntil = 0, down = null;
  D.addEventListener('pointerdown', function (e) { down = { x: e.clientX, y: e.clientY, touch: e.pointerType === 'touch' }; }, true);   // where a press started (a scroll is not a click)
  var COARSE = window.matchMedia ? window.matchMedia('(pointer:coarse)') : { matches: false };
  D.addEventListener('pointerdown', function (e) {
    var bar = e.target.closest ? e.target.closest('[data-dp1-id]') : null; if (!bar) return;
    var G = gridOf(bar); if (!G) return;
    if (e.pointerType === 'touch' || e.button !== 0) return;
    e.stopPropagation();   // the chart's own drag-to-scroll (cph.js) must not start under a bar
    if (bar.hasAttribute('data-dp1-tr') || G.busy) return;
    var t = G.tasks[bar.getAttribute('data-dp1-id')]; if (!t) return;
    e.preventDefault();
    var r = bar.getBoundingClientRect();
    drag = { G: G, bar: bar, t: t, x: e.clientX, d: 0, moved: false, ns: t.s, ne: t.e, ppu: G.ppu(bar),
      mode: (!t.ms && !G.endHidden(t) && r.width > 22 && e.clientX > r.right - 11) ? 'end' : 'move' };
    try { bar.setPointerCapture(e.pointerId); } catch (x) { /* fine without */ }
  }, true);
  D.addEventListener('pointermove', function (e) {
    if (!drag) return;
    var dx = e.clientX - drag.x;
    if (!drag.moved) { if (Math.abs(dx) < 4) return; drag.moved = true; drag.bar.classList.add('dp1-dragging', 'dp1-still'); clearAsk(drag.G); closeSheet(drag.G, true); }
    if (!(drag.ppu > 0)) return;
    var d = Math.round(dx / drag.ppu); if (d === drag.d) return; drag.d = d;
    var t = drag.t, ns = t.s, ne = t.e;
    if (drag.mode === 'end') { ne = drag.G.add(t.e, d); if (ne < ns) ne = ns; }
    else { ns = drag.G.add(t.s, d); ne = t.ms ? ns : drag.G.add(t.e, d); }
    drag.ns = ns; drag.ne = ne;
    placeAll(drag.G, t.id, { s: ns, e: ne, ms: t.ms });
    say(drag.G, t.n + ': ' + rng(ns, ne, t.ms));
  });
  function endDrag(cancel) {
    if (!drag) return;
    var dd = drag; drag = null;
    dd.bar.classList.remove('dp1-dragging');
    if (!dd.moved) return;   // a click: the buttons open (click below)
    swallowUntil = Date.now() + 600;
    if (cancel || (dd.ns === dd.t.s && dd.ne === dd.t.e)) { placeAll(dd.G, dd.t.id, dd.t); say(dd.G, cancel ? '' : 'No change.'); return; }
    commit(dd.G, dd.t, dd.ns, dd.ne);
  }
  D.addEventListener('pointerup', function () { endDrag(false); });
  D.addEventListener('pointercancel', function () { endDrag(true); });
  D.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
      if (drag) { endDrag(true); return; }
      var open = $$('[data-dp1-calm]').filter(function (m) { return !m.hidden; })[0];
      if (open) { closeMenus(); var cb = open.parentNode.querySelector('[data-dp1-calbtn]'); if (cb) cb.focus({ preventScroll: true }); return; }
      $$('[data-dp1-grid]').forEach(function (el) {   // the Earlier / Later buttons: close, put the bar back, focus the bar
        var G = el.__dp1, sh = G && G.panel && G.panel.querySelector('.dp1-sheet');
        if (!sh || sh.hidden || !sh.__t) return;
        var id = sh.__t.id; closeSheet(G, true); say(G, ''); var b = barsOf(G, id)[0]; if (b) b.focus({ preventScroll: true });
      });
      return;
    }
    if (e.key !== 'Enter' && e.key !== ' ') return;
    var bar = e.target.closest ? e.target.closest('[data-dp1-id]') : null; if (!bar || bar !== e.target) return;
    var G = gridOf(bar); if (!G || bar.hasAttribute('data-dp1-tr')) return;
    e.preventDefault(); openSheet(G, bar);
  });

  /* ---------------------------------------------------------------- clicks: bars, the panel's buttons, the calendar menu, Copy */
  function closeMenus(except) {
    $$('[data-dp1-calm]').forEach(function (m) { if (m === except) return; m.hidden = true; var b = m.parentNode.querySelector('[data-dp1-calbtn]'); if (b) b.setAttribute('aria-expanded', 'false'); });
  }
  D.addEventListener('click', function (e) {
    var t = e.target; if (!t.closest) return;
    var cb = t.closest('[data-dp1-calbtn]');
    if (cb) {
      var m = cb.parentNode.querySelector('[data-dp1-calm]');
      if (m) { e.preventDefault(); var open = m.hidden; closeMenus(m); m.hidden = !open; cb.setAttribute('aria-expanded', open ? 'true' : 'false'); if (open) { var a = m.querySelector('a'); if (a) a.focus({ preventScroll: true }); } }
      return;
    }
    if (!t.closest('[data-dp1-calm]')) closeMenus();
    var cp = t.closest('[data-dp1-copy]');
    if (cp) { copy(cp); return; }
    var bar = t.closest('[data-dp1-id]');
    // a bigger target: a press on a row's name (or, on a touch screen, anywhere on the row) means that row's bar
    if (!bar && t.closest('[data-dp1-grid]') && down && Math.abs(down.x - e.clientX) < 6 && Math.abs(down.y - e.clientY) < 6) {
      var row = t.closest('.cph-drow, .gtrow');
      var onName = t.closest('.cph-dname, .gtl');
      if (row && (onName || COARSE.matches || down.touch)) { var only = $$('[data-dp1-id]', row); if (only.length === 1) bar = only[0]; }
    }
    if (bar) {
      var G = gridOf(bar); if (!G) return;
      e.preventDefault(); e.stopPropagation();
      if (Date.now() < swallowUntil) return;
      if (bar.hasAttribute('data-dp1-tr')) { say(G, 'That is a trade partner\'s booking. Its dates come from their subcontract: change them on the Trades tab.'); return; }
      if (!G.busy) openSheet(G, bar);
      return;
    }
    var pn = t.closest('.dp1-panel'); if (!pn) return;
    var g = null; $$('[data-dp1-grid]').forEach(function (el) { if (el.__dp1 && el.__dp1.panel === pn) g = el.__dp1; });
    if (!g) return;
    if (t.closest('[data-dp1-undo]')) { if (g.busy || !g.undo.length) return; clearAsk(g); closeSheet(g, true); save(g, g.undo.pop(), 'undo'); return; }
    if (t.closest('[data-dp1-yes]')) { var a2 = pn.querySelector('.dp1-ask'); if (a2.__go && !g.busy) a2.__go(); return; }
    if (t.closest('[data-dp1-no]')) { clearAsk(g); say(g, 'Saved. Only that step moved.', 'ok', true); return; }
    var k = t.closest('[data-dp1-k]'); if (k) { var s = pn.querySelector('.dp1-sheet'); if (s.__k && !g.busy) s.__k(k.getAttribute('data-dp1-k')); }
  }, true);
  function copy(btn) {
    var box = btn.closest('.dp1-zel'), el = box && box.querySelector('[data-dp1-copytext]'); if (!el) return;
    var txt = el.textContent.trim();
    var done = function () { btn.textContent = 'Copied'; setTimeout(function () { btn.textContent = 'Copy'; }, 2000); };
    if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(txt).then(done, function () { fallback(); }); } else fallback();
    function fallback() { var ta = D.createElement('textarea'); ta.value = txt; ta.setAttribute('readonly', ''); ta.style.position = 'absolute'; ta.style.left = '-9999px'; D.body.appendChild(ta); ta.select(); try { D.execCommand('copy'); done(); } catch (x) { /* the text is on screen to type */ } D.body.removeChild(ta); }
  }

  /* ---------------------------------------------------------------- start: the Schedule tab's chart, and the hint on the three-week card */
  function hints() {
    $$('[data-dp1-grid="wd"]').forEach(function (el) {
      if (el.__dp1hint) return; el.__dp1hint = 1;
      var G = gridOf(el.querySelector('[data-dp1-id]') || el);   // made now, so a bar running past the edge shows no resize handle
      if (G) $$('[data-dp1-id]', el).forEach(function (b) { var t = G.tasks[b.getAttribute('data-dp1-id')]; if (t && G.endHidden(t)) b.classList.add('dp1-nores'); });
      var card = el.closest('.cph-days'), h = card && card.querySelector('.cph-hintx');
      if (h) h.textContent = 'Drag a bar to change its dates';
    });
  }
  function start() {
    $$('script[data-dp1-gantt]').forEach(function (s) { if (!s.__dp1) { s.__dp1 = 1; ganttGrid(s); } });
    hints();
    if (window.MutationObserver) { var mo = new MutationObserver(function () { hints(); }); mo.observe(D.body, { childList: true, subtree: true }); }   // the Client page tab draws the home again after an edit
  }
  if (D.readyState === 'loading') D.addEventListener('DOMContentLoaded', start); else start();
})();
