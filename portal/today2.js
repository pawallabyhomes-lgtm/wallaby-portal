/* today2.js (pack TD1, 3 Nov 2026) - the new Today, Version A "Spotlight".
   today2_lib.php builds the list on the server (window.WP_TD2); this draws it:
   the header and ring, Your 3 (Now, Up next, Focus mode), the tiles with their lists (inline on a desktop, a sheet
   on a phone), All clear, the quiet line, the light panel in the rail, Edit my tiles, and the call outcome sheets.
   Ticking a to-do off and the morning brief's suggestions go to todos.php; Later, pins, tiles, call outcomes and
   Remind Winston go to today2_act.php. Nothing here keeps data in the browser. */
(function () {
  'use strict';
  var D = window.WP_TD2, root = document.getElementById('td2');
  if (!D || !root) return;
  var ICONS = {"pen":"<path d=\"M4 20h4L19 9l-4-4L4 16z\"></path><path d=\"M14 6l4 4\"></path>","doc":"<path d=\"M6 3h9l4 4v14H6z\"></path><path d=\"M14 3v5h5M9 13h7M9 17h5\"></path>","coin":"<circle cx=\"12\" cy=\"12\" r=\"8.5\"></circle><path d=\"M14.6 9.2c-.4-.9-1.4-1.4-2.6-1.4-1.5 0-2.6.8-2.6 1.9 0 2.6 5.3 1.3 5.3 4.2 0 1.1-1.2 2-2.7 2-1.3 0-2.4-.6-2.8-1.6M12 6.3v1.5M12 16.2v1.5\"></path>","cal":"<rect x=\"4\" y=\"5\" width=\"16\" height=\"15\" rx=\"2\"></rect><path d=\"M4 10h16M9 3v4M15 3v4\"></path>","clock":"<circle cx=\"12\" cy=\"12\" r=\"8.5\"></circle><path d=\"M12 7.5V12l3 2\"></path>","phone":"<path d=\"M5.5 4h3l1.6 4.2-2 1.3a10.5 10.5 0 0 0 4.4 4.4l1.3-2 4.2 1.6v3A2 2 0 0 1 16 18.5 13.5 13.5 0 0 1 3.5 6a2 2 0 0 1 2-2z\"></path>","msg":"<path d=\"M4 5h16v11H9l-5 4z\"></path>","spark":"<path d=\"M12 3.5l1.8 4.9 4.9 1.8-4.9 1.8L12 16.9l-1.8-4.9-4.9-1.8 4.9-1.8z\"></path><path d=\"M18.5 15.5l.8 2 2 .8-2 .8-.8 2-.8-2-2-.8 2-.8z\"></path>","check":"<path d=\"M5 12.5l4.5 4.5L19 7.5\"></path>","hat":"<path d=\"M3.5 17.5h17\"></path><path d=\"M5.5 17.5v-3a6.5 6.5 0 0 1 13 0v3\"></path><path d=\"M10 8.3V5.5h4v2.8\"></path>","eye":"<path d=\"M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12z\"></path><circle cx=\"12\" cy=\"12\" r=\"3\"></circle>","plus":"<path d=\"M12 5v14M5 12h14\"></path>","chev":"<path d=\"M9 6l6 6-6 6\"></path>","x":"<path d=\"M6 6l12 12M18 6L6 18\"></path>","camera":"<rect x=\"3\" y=\"7\" width=\"18\" height=\"13\" rx=\"2\"></rect><circle cx=\"12\" cy=\"13.5\" r=\"3.5\"></circle><path d=\"M8.5 7l1.5-2.5h4L15.5 7\"></path>","mail":"<rect x=\"3\" y=\"5\" width=\"18\" height=\"14\" rx=\"2\"></rect><path d=\"M3.5 7l8.5 6 8.5-6\"></path>","shield":"<path d=\"M12 3l8 3v6c0 4.8-3.4 8-8 9-4.6-1-8-4.2-8-9V6z\"></path><path d=\"M8.8 12l2.2 2.2 4.2-4.4\"></path>","house":"<path d=\"M3.5 11L12 4l8.5 7\"></path><path d=\"M5.5 9.5V20h13V9.5\"></path>","grip":"<circle cx=\"9\" cy=\"6\" r=\"1.3\"></circle><circle cx=\"15\" cy=\"6\" r=\"1.3\"></circle><circle cx=\"9\" cy=\"12\" r=\"1.3\"></circle><circle cx=\"15\" cy=\"12\" r=\"1.3\"></circle><circle cx=\"9\" cy=\"18\" r=\"1.3\"></circle><circle cx=\"15\" cy=\"18\" r=\"1.3\"></circle>","bell":"<path d=\"M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15z\"></path><path d=\"M10 20.5a2 2 0 0 0 4 0\"></path>","grid":"<rect x=\"4\" y=\"4\" width=\"7\" height=\"7\" rx=\"1.5\"></rect><rect x=\"13\" y=\"4\" width=\"7\" height=\"7\" rx=\"1.5\"></rect><rect x=\"4\" y=\"13\" width=\"7\" height=\"7\" rx=\"1.5\"></rect><rect x=\"13\" y=\"13\" width=\"7\" height=\"7\" rx=\"1.5\"></rect>","user":"<circle cx=\"12\" cy=\"8\" r=\"4\"></circle><path d=\"M4 21c0-4 3.6-6.5 8-6.5s8 2.5 8 6.5\"></path>","trades":"<rect x=\"3\" y=\"7\" width=\"18\" height=\"13\" rx=\"2\"></rect><path d=\"M9 7V5h6v2M3 12.5h18\"></path>","crew":"<circle cx=\"9\" cy=\"8\" r=\"3\"></circle><path d=\"M3 19c0-3.3 2.7-5.5 6-5.5s6 2.2 6 5.5\"></path><circle cx=\"17\" cy=\"9\" r=\"2.4\"></circle><path d=\"M16.5 13.6c2.6.2 4.5 2 4.5 4.6\"></path>","star":"<path d=\"M12 3.5l2.5 5.3 5.8.7-4.3 4 1.1 5.7L12 16.4l-5.1 2.8 1.1-5.7-4.3-4 5.8-.7z\"></path>","arrow":"<path d=\"M5 12h14M13 6l6 6-6 6\"></path>","down":"<path d=\"M6 9l6 6 6-6\"></path>","list":"<path d=\"M9 6h11M9 12h11M9 18h11\"></path><circle cx=\"4.5\" cy=\"6\" r=\"1\"></circle><circle cx=\"4.5\" cy=\"12\" r=\"1\"></circle><circle cx=\"4.5\" cy=\"18\" r=\"1\"></circle>","pin":"<path d=\"M12 21s-6.5-6-6.5-11a6.5 6.5 0 0 1 13 0c0 5-6.5 11-6.5 11z\"></path><circle cx=\"12\" cy=\"10\" r=\"2.5\"></circle>","jobs":"<path d=\"M3 7.5V18a1.5 1.5 0 0 0 1.5 1.5h15A1.5 1.5 0 0 0 21 18V9.5A1.5 1.5 0 0 0 19.5 8H12l-2-2.5H4.5A1.5 1.5 0 0 0 3 7z\"></path>","flag":"<path d=\"M5 21V4\"></path><path d=\"M5 4.5h12l-2.5 4 2.5 4H5\"></path>","lock":"<rect x=\"5\" y=\"11\" width=\"14\" height=\"10\" rx=\"2\"></rect><path d=\"M8 11V8a4 4 0 0 1 8 0v3\"></path>"};
  var BRAND = { pools: 'Wallaby Pools', homes: 'Wallaby Homes', dadu: 'Nashville Backyard Homes', deck: 'Wallaby Decks', land: 'Wallaby Land Works', roof: 'Wallaby Roofing' };
  var KIND_FAM = { paper: 'paper', people: 'people', money: 'money', date: 'date' };

  // ---------------------------------------------------------------- state
  var S = {
    items: {}, three: (D.three || []).slice(0, 3), queue: (D.queue || []).slice(), gone: {}, doneN: 0,
    done: D.done || 0, all: D.all || 0, open: null, focus: !!(D.prefs && D.prefs.focus), edit: false,
    tiles: (D.tiles || []).slice(), clear: (D.clear || []).slice(), shownCall: {}, busy: false
  };
  (D.items || []).forEach(function (it) { S.items[it.id] = it; });
  var phoneQ = window.matchMedia ? window.matchMedia('(max-width: 900px)') : { matches: false };
  var isPhone = function () { return !!phoneQ.matches; };
  var canAct = !D.viewing;   // the owner looking at an office login's Today: read mostly

  // ---------------------------------------------------------------- helpers
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function ico(name, size, sw) { var p = ICONS[name] || ICONS.doc; size = size || 20; return '<svg class="td2-i" width="' + size + '" height="' + size + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="' + (sw || 1.8) + '" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + p + '</svg>'; }
  function tico(fam, name, size, isz) { return '<span class="td2-ti td2-f-' + esc(fam || 'paper') + '" style="width:' + size + 'px;height:' + size + 'px">' + ico(name, isz || Math.round(size * 0.52)) + '</span>'; }
  function famOf(it) { return it.late ? 'late' : (KIND_FAM[it.kind] || 'paper'); }
  function chip(c) { return c && c.text ? '<span class="td2-chip td2-c-' + esc(c.cls || 'plain') + '">' + esc(c.text) + '</span>' : ''; }
  function item(id) { return S.items[id] || null; }
  function live(id) { var it = item(id); return it && !S.gone[id] ? it : null; }
  function first(s) { return String(s || '').trim().split(/\s+/)[0] || ''; }
  function ymd(d) { var m = d.getMonth() + 1, dd = d.getDate(); return d.getFullYear() + '-' + (m < 10 ? '0' : '') + m + '-' + (dd < 10 ? '0' : '') + dd; }
  function addDays(n) { var d = new Date(); d.setDate(d.getDate() + n); return ymd(d); }
  function post(url, data) {
    var fd = new FormData(); fd.append('csrf', D.csrf);
    Object.keys(data).forEach(function (k) { var v = data[k]; if (Array.isArray(v)) v.forEach(function (x) { fd.append(k + '[]', x); }); else if (v != null) fd.append(k, v); });
    return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.text().then(function (t) { var j = null; try { j = JSON.parse(t); } catch (e) { } if (!j) j = { ok: false, error: r.status === 400 && /stale/i.test(t) ? 'This page has been open a long time. Refresh it and try again.' : 'The portal did not answer. Try again.' }; return j; }); })
      .catch(function () { return { ok: false, error: 'No connection. Try again.' }; });
  }
  function forParam() { return D.viewing ? D.me.id : ''; }

  // the message strip at the top ("Logged: no answer, 10:42 am")
  function toast(msg, bad) {
    var t = document.getElementById('td2-toast');
    if (!t) return;
    t.className = 'td2-toast' + (bad ? ' td2-toast-bad' : '');
    t.innerHTML = ico(bad ? 'x' : 'check', 18, 2.2) + '<span>' + esc(msg) + '</span>';
    t.hidden = false;
    clearTimeout(toast.t); toast.t = setTimeout(function () { t.hidden = true; }, bad ? 9000 : 6000);
  }

  // ---------------------------------------------------------------- the list moving on
  // something was finished: it leaves Your 3, its tile and the panel; the next one moves up
  function finish(id, countDone) {
    if (!S.items[id] || S.gone[id]) return;
    S.gone[id] = true;
    if (countDone !== false) S.done++;
    if (S.three.indexOf(id) > -1) S.doneN++;
    S.queue = S.queue.filter(function (x) { return x !== id; });
    retile();
    draw();
  }
  // Later: out of Your 3 for today, to the back of the queue; the next one takes its place
  function later(id) {
    var it = item(id); if (!it) return;
    it.laterToday = true;
    var i = S.three.indexOf(id);
    S.queue = S.queue.filter(function (x) { return x !== id; });
    if (i > -1) {
      var next = nextFromQueue();
      if (next) S.three[i] = next; else S.three.splice(i, 1);
    }
    S.queue.push(id);
    draw();
    if (canAct) post(D.endpoint, { act: 'later', id: id }).then(function (r) { if (!r.ok) toast(r.error, true); });
  }
  function nextFromQueue() {
    for (var i = 0; i < S.queue.length; i++) { var x = S.queue[i]; var it = live(x); if (it && !it.laterToday && S.three.indexOf(x) < 0) { S.queue.splice(i, 1); return x; } }
    return null;
  }
  function nextThree() {
    var ids = [];
    while (ids.length < 3) { var n = nextFromQueue(); if (!n) break; ids.push(n); }
    if (ids.length < 3) S.queue.forEach(function (x) { if (ids.length < 3 && live(x) && ids.indexOf(x) < 0) ids.push(x); });
    S.queue = S.queue.filter(function (x) { return ids.indexOf(x) < 0; });
    S.three = ids; S.doneN = 0;
    draw();
  }
  // tile counts follow the list
  function retile() {
    var keep = [], clear = S.clear.slice();
    S.tiles.forEach(function (t) {
      var ids = t.items.filter(function (x) { return !S.gone[x]; });
      if (ids.length === t.items.length) { keep.push(t); return; }
      t.items = ids;
      if (t.key !== 'money' && t.key !== 'office') {
        t.n = ids.length; t.count = String(ids.length);
        var f = item(ids[0]); t.line = f ? (f.short || f.title) : '';
        var late = ids.filter(function (x) { return item(x) && item(x).late; }).length;
        t.tag = late ? { text: late + ' late', cls: 'late' } : (t.tag && t.tag.cls !== 'late' ? t.tag : null);
      }
      if (!ids.length && t.key !== 'office') { clear.push({ key: t.key, name: t.name, hidden: t.hidden }); if (S.open === t.key) S.open = null; }
      else keep.push(t);
    });
    S.tiles = keep; S.clear = clear;
  }

  // ---------------------------------------------------------------- buttons
  function btn(a, it, cls) {
    if (!a) return '';
    var c = 'td2-btn ' + (cls || 'td2-ghost');
    var lab = (a.tel ? ico('phone', 18) : a.sms ? ico('msg', 18) : a.todo ? ico('check', 18) : a.outcome ? ico('cal', 18) : '') + '<span>' + esc(a.label) + '</span>';
    if (a.href) return '<a class="' + c + '" href="' + esc(a.href) + '">' + lab + '</a>';
    if (a.tel) return '<a class="' + c + '" href="tel:' + esc(a.tel) + '" data-call="' + esc(it.id) + '">' + lab + '</a>';
    if (a.sms) return '<a class="' + c + '" href="sms:' + esc(a.sms) + '">' + lab + '</a>';
    if (!canAct) return '';
    if (a.todo) return '<button type="button" class="' + c + '" data-do="done" data-id="' + esc(it.id) + '">' + lab + '</button>';
    if (a.outcome) return '<button type="button" class="' + c + '" data-do="outcome" data-o="' + esc(a.outcome) + '" data-id="' + esc(it.id) + '">' + lab + '</button>';
    if (a.sug) return '<button type="button" class="' + c + '" data-do="sug" data-s="' + esc(a.sug) + '" data-id="' + esc(it.id) + '">' + lab + '</button>';
    return '';
  }
  function outcomes(it) {
    if (!canAct || !it.lead || !it.lead.id) return '';
    return '<div class="td2-after"><div class="td2-k">After the call, one tap</div><div class="td2-outs">' +
      '<button type="button" class="td2-btn td2-ghost" data-do="outcome" data-o="visit" data-id="' + esc(it.id) + '">' + ico('cal', 18) + '<span>Booked a visit</span></button>' +
      '<button type="button" class="td2-btn td2-ghost" data-do="outcome" data-o="noanswer" data-id="' + esc(it.id) + '">' + ico('phone', 18) + '<span>No answer</span></button>' +
      '<button type="button" class="td2-btn td2-ghost" data-do="outcome" data-o="callback" data-id="' + esc(it.id) + '">' + ico('clock', 18) + '<span>Call back</span></button>' +
      '<button type="button" class="td2-btn td2-ghost" data-do="outcome" data-o="notfit" data-id="' + esc(it.id) + '">' + ico('x', 18) + '<span>Not a fit</span></button>' +
      '</div><p class="td2-small">Each one logs the call and sets the next follow-up for you.</p></div>';
  }
  function asks(it) {
    if (!it.lead || !it.lead.site) return '';
    var a = (D.asks || {})[it.lead.site]; if (!a || !a.length) return '';
    return '<div class="td2-asks"><span class="td2-small">Ask about</span>' + a.map(function (x) { return '<span class="td2-chip td2-c-plain">' + esc(x) + '</span>'; }).join('') + '</div>';
  }
  // the second line under a title: the job in green, then why
  function sub(it, green) {
    var bits = [];
    if (it.job) bits.push(green ? '<b class="td2-job">' + esc(it.job) + '</b>' : esc(it.job));
    if (it.why) bits.push(esc(it.why));
    return bits.join(' <span class="td2-dot">·</span> ');
  }

  // ---------------------------------------------------------------- the header
  function header() {
    var hr = D.hour, greet = hr < 12 ? 'Good morning' : hr < 17 ? 'Good afternoon' : 'Good evening';
    var short = hr < 12 ? 'Morning' : hr < 17 ? 'Afternoon' : 'Evening';
    var all = Math.max(S.all, S.done), pct = all ? Math.min(1, S.done / all) : 0, r = 26, c = 2 * Math.PI * r;
    var ring = '<div class="td2-ring" role="img" aria-label="' + S.done + ' of ' + all + ' done today"><svg width="64" height="64" viewBox="0 0 64 64" aria-hidden="true"><circle cx="32" cy="32" r="' + r + '" fill="none" stroke="#ece4d6" stroke-width="6"></circle>' +
      '<circle cx="32" cy="32" r="' + r + '" fill="none" stroke="#2c6437" stroke-width="6" stroke-linecap="round" stroke-dasharray="' + (c * pct).toFixed(1) + ' ' + c.toFixed(1) + '" transform="rotate(-90 32 32)"></circle></svg><b>' + S.done + '/' + all + '</b></div>' +
      '<div class="td2-ringtxt"><b>' + S.done + ' of ' + all + '</b><span>done today</span></div>';
    var sw = '';
    if (D.switch && D.switch.length) sw = '<nav class="td2-switch" aria-label="Whose Today">' + D.switch.map(function (s) { return '<a href="today.php' + (s.id ? '?who=' + encodeURIComponent(s.id) : '') + '"' + (s.on ? ' class="on" aria-current="page"' : '') + '>' + esc(s.label) + '</a>'; }).join('') + '</nav>';
    var add = canAct ? '<button type="button" class="td2-btn td2-primary td2-add" data-do="add">' + ico('plus', 18, 2.2) + '<span>Add</span></button>' : '';
    var name = D.me.first;
    return '<header class="td2-head' + (sw ? ' td2-has-switch' : '') + '"><div class="td2-hello"><div class="td2-date">' + esc(D.date) + '</div>' +
      '<h1><span class="td2-long">' + greet + ', ' + esc(name) + '.</span><span class="td2-short">' + short + ', ' + esc(name) + '.</span></h1></div>' +
      '<div class="td2-headr">' + ring + sw + add + '</div></header>' +
      (D.viewing ? '<div class="td2-viewing">' + ico('eye', 18) + '<span>You are looking at ' + esc(name) + '\'s Today. ' + (D.ho1 ? 'You can change, move, finish or delete her to-dos here. Her calls, Later and her 3 stay hers.' : 'Her calls, ticks and Later stay hers; you can move and hide her tiles.') + '</span><a href="today.php">Back to mine</a></div>' : '') +
      '<div id="td2-toast" class="td2-toast" role="status" aria-live="polite" hidden></div>';
  }

  // ---------------------------------------------------------------- Your 3
  function dots() {
    var h = '<ol class="td2-dots" aria-label="Your 3">';
    for (var i = 0; i < 3; i++) {
      var id = S.three[i], st = !id ? 'empty' : (S.gone[id] ? 'done' : (cur() === id ? 'now' : 'next'));
      h += (i ? '<li class="td2-dash" aria-hidden="true"></li>' : '') + '<li class="td2-d td2-d-' + st + '" aria-label="' + (i + 1) + (st === 'done' ? ', done' : st === 'now' ? ', now' : '') + '">' + (st === 'done' ? ico('check', 16, 2.4) : (i + 1)) + '</li>';
    }
    return h + '</ol>';
  }
  function cur() { for (var i = 0; i < S.three.length; i++) if (live(S.three[i])) return S.three[i]; return null; }
  function upNext() { var n = cur(); return S.three.filter(function (x) { return x !== n && live(x); }); }
  function moreCount() { var c = 0; Object.keys(S.items).forEach(function (k) { var it = S.items[k]; if (!S.gone[k] && !it.info && S.three.indexOf(k) < 0) c++; }); return c; }

  function nowCard(it, big) {
    var a = it.act, primary = btn(a, it, 'td2-primary');
    var second = btn(it.act2, it, 'td2-ghost');
    var doneBtn = (canAct && it.todo && !(a && a.todo)) ? '<button type="button" class="td2-btn td2-ghost" data-do="done" data-id="' + esc(it.id) + '">' + ico('check', 18) + '<span>Done</span></button>' : '';
    var lat = canAct ? '<button type="button" class="td2-btn td2-later" data-do="later" data-id="' + esc(it.id) + '">Later</button>' : '';
    var nSec = [second, doneBtn, lat].filter(Boolean).length;
    return '<div class="td2-now' + (big ? ' td2-now-big' : '') + '">' + tico(famOf(it), it.icon, 88, big ? 40 : 36) +
      '<div class="td2-k td2-k-now">Now' + (it.chip ? ' ' + chip(it.chip) : '') + '</div><h2>' + esc(it.title) + '</h2>' +
      '<p class="td2-nowsub">' + sub(it, true) + '</p>' +
      '<div class="td2-acts td2-acts-' + nSec + '">' + primary + second + doneBtn + lat + '</div>' + asks(it) + outcomes(it) + '</div>';
  }
  function nextCard(it, n) {
    return '<button type="button" class="td2-next" data-do="open-item" data-id="' + esc(it.id) + '"><span class="td2-n">' + n + '</span>' + tico(famOf(it), it.icon, 40, 20) +
      '<span class="td2-nextb"><b>' + esc(it.title) + '</b><small>' + esc(it.job || it.why) + '</small></span></button>';
  }
  function your3() {
    var now = cur(), nx = upNext(), upn = '';
    var focusBtn = '<button type="button" class="td2-btn td2-ghost td2-focusbtn" data-do="focus">' + ico('eye', 18) + '<span class="td2-fl-long">Focus mode</span><span class="td2-fl-short">Focus</span></button>';
    var body;
    if (!S.three.length) {
      body = '<div class="td2-empty3"><h2>Nothing needs you right now.</h2><p>Your 3 fill up as things come in. The tiles below show what is waiting on others.</p></div>';
    } else if (!now) {
      var left = moreCount();
      body = '<div class="td2-empty3"><h2>Your 3 are done.</h2><p>' + (left ? left + ' more thing' + (left === 1 ? ' is' : 's are') + ' on Today.' : 'Nothing else is waiting on you.') + '</p><div class="td2-row">' +
        (left ? '<button type="button" class="td2-btn td2-primary" data-do="next3">' + ico('arrow', 18) + '<span>Show the next 3</span></button>' : '') +
        '<a class="td2-btn td2-ghost" href="#td2-tiles">Pick from the tiles</a></div></div>';
    } else {
      var it = item(now);
      upn = nx.length ? '<div class="td2-k">Up next</div>' + nx.map(function (x) { return nextCard(item(x), S.three.indexOf(x) + 1); }).join('') : '';
      body = '<div class="td2-3grid"><div>' + nowCard(it) + '</div>' + (upn ? '<div class="td2-upnext td2-in">' + upn + '</div>' : '') + '</div>';
    }
    return '<section class="td2-card td2-your3" aria-label="Your 3 for today"><div class="td2-3top"><div class="td2-k">Your 3 for today</div>' + dots() + '<span class="td2-grow"></span>' + (now ? focusBtn : '') + '</div>' + body + '</section>' +
      (upn ? '<div class="td2-upnext td2-out">' + upn + '</div>' : '');
  }

  // ---------------------------------------------------------------- the tiles
  function tileHtml(t) {
    var on = S.open === t.key;
    var tag = t.tag ? '<span class="td2-chip td2-c-' + esc(t.tag.cls) + ' td2-tag">' + esc(t.tag.text) + '</span>' : '';
    return '<button type="button" class="td2-tile' + (on ? ' on' : '') + '" data-do="tile" data-k="' + esc(t.key) + '" aria-expanded="' + (on ? 'true' : 'false') + '" aria-controls="td2-list">' +
      tico(t.key === 'office' ? 'money' : t.fam, t.icon, 52, 26) + tag +
      '<span class="td2-tn"><b>' + esc(t.count) + '</b> ' + esc(t.name) + '</span><span class="td2-tl">' + esc(t.line) + '</span></button>';
  }
  function row(it) {
    var pinned = it.pinned;
    var acts = btn(it.act, it, it.act && it.act.tel ? 'td2-primary' : 'td2-ghost') + btn(it.act2, it, 'td2-ghost');
    if (canAct && it.todo && !(it.act && it.act.todo)) acts += '<button type="button" class="td2-btn td2-ghost td2-sq" data-do="done" data-id="' + esc(it.id) + '" title="Done" aria-label="Done: ' + esc(it.title) + '">' + ico('check', 18, 2.2) + '</button>';
    if (canAct && !it.info) acts += '<button type="button" class="td2-btn td2-ghost td2-sq' + (pinned ? ' on' : '') + '" data-do="pin" data-id="' + esc(it.id) + '" aria-pressed="' + (pinned ? 'true' : 'false') + '" title="' + (pinned ? 'Take out of my 3' : 'Put in my 3') + '" aria-label="' + (pinned ? 'Take out of my 3: ' : 'Put in my 3: ') + esc(it.title) + '">' + ico('star', 18) + '</button>';
    var calling = S.shownCall[it.id];
    return '<li class="td2-li' + (it.laterToday ? ' td2-later' : '') + '" data-id="' + esc(it.id) + '">' + tico(famOf(it), it.icon, 40, 20) +
      '<div class="td2-lib"><div class="td2-lit"><b>' + esc(it.title) + '</b>' + chip(it.chip) + (it.laterToday ? '<span class="td2-chip td2-c-plain">Later</span>' : '') + '</div>' +
      '<div class="td2-lis">' + sub(it, false) + '</div>' + (calling ? outcomes(it) : '') + '</div><div class="td2-lia">' + acts + '</div></li>';
  }
  function listHtml(t) {
    var ids = t.items.filter(function (x) { return !S.gone[x]; });
    var foot = '';
    if (t.key === 'money' && D.owner) foot = '<div class="td2-lfoot">' + (t.sum ? '<div class="td2-sum"><span>' + esc(t.sumLabel || 'To collect') + '</span><b>' + esc(t.sum) + '</b></div>' : '') + '<a class="td2-btn td2-ghost" href="admin.php">Open the Jobs page</a></div>';
    if (t.key === 'winston' && !D.owner && canAct) foot = '<div class="td2-lfoot">' + (D.prefs.remindedToday ? '<span class="td2-small">You reminded ' + esc(D.boss) + ' today. One reminder a day.</span>' :
      '<button type="button" class="td2-btn td2-ghost" data-do="remind">' + ico('bell', 18) + '<span>Remind ' + esc(D.boss) + '</span></button><span class="td2-small">Sends him one email with this list. Once a day at most.</span>') + '</div>';
    if (t.key === 'office' && D.switch && D.switch[1]) foot = '<div class="td2-lfoot"><a class="td2-btn td2-ghost" href="today.php?who=' + encodeURIComponent(D.switch[1].id) + '">Open ' + esc(D.switch[1].label) + ' Today</a></div>';
    if (t.key === 'claude') foot = '<div class="td2-lfoot"><span class="td2-small">From the morning brief. Add it makes it a to-do; No thanks lets it go.</span></div>';
    return '<div class="td2-lhead"><h3>' + esc(t.name) + '</h3><button type="button" class="td2-link" data-do="close">' + ico('x', 18) + '<span>Close</span></button></div>' +
      (ids.length ? '<ul class="td2-ul">' + ids.map(function (x) { return row(item(x)); }).join('') + '</ul>' : '<p class="td2-small">Nothing in here now.</p>') + foot;
  }
  function tiles() {
    var shown = S.tiles.filter(function (t) { return !t.hidden; });
    if (S.edit) return editTiles();
    var per = perRow(), h = '', i;
    for (i = 0; i < shown.length; i += per) {
      var rowT = shown.slice(i, i + per);
      h += '<div class="td2-trow" style="--td2-per:' + per + '">' + rowT.map(tileHtml).join('') + '</div>';
      var openHere = !isPhone() && rowT.some(function (t) { return t.key === S.open; });
      if (openHere) {
        var t = rowT.filter(function (x) { return x.key === S.open; })[0], col = rowT.indexOf(t);
        h += '<div class="td2-list" id="td2-list" style="--td2-col:' + col + ';--td2-per:' + per + '">' + listHtml(t) + '</div>';
      }
    }
    var clear = S.clear.filter(function (c) { return !c.hidden; });
    var hiddenN = S.tiles.filter(function (t) { return t.hidden; }).length + S.clear.filter(function (c) { return c.hidden; }).length;
    return '<section class="td2-tiles" id="td2-tiles" aria-label="Everything else"><div class="td2-k">Everything else</div>' + (shown.length ? h : '<p class="td2-small">Nothing else today.</p>') +
      (clear.length ? '<div class="td2-clear"><span class="td2-k">All clear</span>' + clear.map(function (c) { return '<span class="td2-chip td2-c-done">' + ico('check', 15, 2.4) + esc(c.name) + '</span>'; }).join('') + '</div>' : '') +
      '<p class="td2-phonehint">Tap a tile and its list slides up from the bottom.</p>' +
      '<div class="td2-editrow">' + (canAct ? '<button type="button" class="td2-link" data-do="add">' + ico('plus', 18, 2.2) + '<span>Add a to-do or note</span></button>' : '') + '<button type="button" class="td2-link" data-do="edit">' + ico('grid', 18) + '<span>Edit ' + (D.viewing ? esc(D.me.first) + '\'s' : 'my') + ' tiles</span></button>' + (hiddenN ? '<span class="td2-small">' + hiddenN + ' hidden</span>' : '') + '</div></section>';
  }

  function perRow() {
    var cs = window.getComputedStyle(root), w = root.clientWidth - (parseFloat(cs.paddingLeft) || 0) - (parseFloat(cs.paddingRight) || 0);
    return w >= 860 ? 4 : w >= 600 ? 3 : 2;
  }

  // ---------------------------------------------------------------- Edit my tiles
  var E = null;
  function startEdit() {
    var known = {}, order = [];
    (D.order || []).forEach(function (k) { known[k] = true; order.push(k); });
    (D.library || []).forEach(function (l) { if (!known[l.key]) order.push(l.key); });
    E = { order: order, hidden: (D.prefs.hidden || []).slice(), pick: D.prefs.pick || 'portal' };
    S.edit = true; S.open = null; draw();
    var f = root.querySelector('.td2-edit'); if (f) f.scrollIntoView({ block: 'start', behavior: 'smooth' });
  }
  function libOf(k) { return (D.library || []).filter(function (l) { return l.key === k; })[0]; }
  function editTiles() {
    var on = E.order.filter(function (k) { return E.hidden.indexOf(k) < 0 && libOf(k); });
    var off = E.order.filter(function (k) { return E.hidden.indexOf(k) > -1 && libOf(k); });
    var who = D.viewing ? esc(D.me.first) + '\'s tiles' : 'My tiles';
    return '<section class="td2-edit" aria-label="Edit tiles"><div class="td2-edith"><h2>' + who + '</h2><p class="td2-small">Drag a tile, or use the arrows, to move it. Hide puts it in the library; Add brings it back.</p></div>' +
      '<div class="td2-editgrid"><ol class="td2-eorder">' + on.map(function (k, i) { var l = libOf(k); return '<li class="td2-etile" draggable="true" data-k="' + esc(k) + '">' + ico('grip', 18) + tico(l.fam, l.icon, 36, 18) + '<b>' + esc(l.name) + '</b><span class="td2-grow"></span>' +
        '<button type="button" class="td2-btn td2-ghost td2-sq" data-do="emove" data-k="' + esc(k) + '" data-d="-1" aria-label="Move ' + esc(l.name) + ' up"' + (i ? '' : ' disabled') + '>' + ico('arrow', 16) + '</button>' +
        '<button type="button" class="td2-btn td2-ghost td2-sq" data-do="emove" data-k="' + esc(k) + '" data-d="1" aria-label="Move ' + esc(l.name) + ' down"' + (i < on.length - 1 ? '' : ' disabled') + '>' + ico('arrow', 16) + '</button>' +
        '<button type="button" class="td2-btn td2-ghost" data-do="ehide" data-k="' + esc(k) + '">Hide</button></li>'; }).join('') + '</ol>' +
      '<aside class="td2-lib"><h3>Tile library</h3>' + (off.length ? off.map(function (k) { var l = libOf(k); return '<div class="td2-libr">' + tico(l.fam, l.icon, 36, 18) + '<b>' + esc(l.name) + '</b><span class="td2-grow"></span><button type="button" class="td2-btn td2-ghost" data-do="eadd" data-k="' + esc(k) + '">' + ico('plus', 16, 2.2) + '<span>Add</span></button></div>'; }).join('') : '<p class="td2-small">Every tile is on the page.</p>') +
      '<h3>Your 3</h3><label class="td2-radio"><input type="radio" name="td2pick" value="portal"' + (E.pick === 'portal' ? ' checked' : '') + '><span><b>The portal picks</b><small>Pinned first, then what is late, due today or holding someone up.</small></span></label>' +
      '<label class="td2-radio"><input type="radio" name="td2pick" value="me"' + (E.pick === 'me' ? ' checked' : '') + '><span><b>I pick them</b><small>Only what you pin with the star shows in Your 3.</small></span></label></aside></div>' +
      '<div class="td2-row td2-editbtns"><button type="button" class="td2-btn td2-primary" data-do="esave">' + ico('check', 18, 2.2) + '<span>Save my tiles</span></button><button type="button" class="td2-btn td2-ghost" data-do="ecancel">Cancel</button></div></section>';
  }
  function editMove(k, d) { var i = E.order.indexOf(k); if (i < 0) return; var vis = E.order.filter(function (x) { return E.hidden.indexOf(x) < 0; }); var vi = vis.indexOf(k), other = vis[vi + d]; if (!other) return; var j = E.order.indexOf(other); E.order[i] = other; E.order[j] = k; draw(); var b = root.querySelector('.td2-etile[data-k="' + k + '"] [data-d="' + d + '"]'); if (b && !b.disabled) b.focus(); }

  // ---------------------------------------------------------------- the quiet line
  function quiet() {
    var bits = (D.quiet || []).map(function (q) { return '<span>' + esc(q) + '</span>'; });
    if (D.owner && !D.viewing) bits.push('<a href="today.php?classic=1">Classic Today and the activity log</a>');
    if (!bits.length) return '';
    return '<footer class="td2-quiet">' + ico('check', 16, 2.2) + bits.join('') + '</footer>';
  }

  // ---------------------------------------------------------------- focus mode
  function focusView() {
    var now = cur();
    var h = '<section class="td2-focus" aria-label="Focus mode"><div class="td2-3top"><div class="td2-k">Focus mode</div>' + dots() + '<span class="td2-grow"></span><button type="button" class="td2-btn td2-ghost" data-do="focus">' + ico('x', 18) + '<span class="td2-fl-long">Leave focus mode</span><span class="td2-fl-short">Leave</span></button></div>';
    if (!now) h += '<div class="td2-empty3"><h2>Your 3 are done.</h2><div class="td2-row">' + (moreCount() ? '<button type="button" class="td2-btn td2-primary" data-do="next3">' + ico('arrow', 18) + '<span>Show the next 3</span></button>' : '') + '<button type="button" class="td2-btn td2-ghost" data-do="focus">Back to Today</button></div></div>';
    else {
      h += '<div class="td2-card">' + nowCard(item(now), true) + '</div>';
      var nx = upNext();
      if (nx.length) h += '<div class="td2-k td2-mt">Then</div>' + nx.map(function (x) { return nextCard(item(x), S.three.indexOf(x) + 1); }).join('');
    }
    var more = moreCount();
    h += '<p class="td2-small td2-mt">' + (more ? more + ' more thing' + (more === 1 ? ' is' : 's are') + ' waiting on Today. ' : '') + 'Nothing new pops up while you are in focus mode. Escape leaves it.</p></section>';
    return h;
  }

  // ---------------------------------------------------------------- draw
  function draw() {
    var keepFocus = document.activeElement && document.activeElement.closest && document.activeElement.closest('#td2') ? sel(document.activeElement) : null;
    document.body.classList.toggle('td2-focus-on', S.focus);
    var toastEl = document.getElementById('td2-toast'), toastKeep = toastEl && !toastEl.hidden ? toastEl.outerHTML : null;
    root.innerHTML = header() + (S.focus ? focusView() : your3() + tiles() + quiet());
    if (toastKeep) { var t = document.getElementById('td2-toast'); if (t) t.outerHTML = toastKeep; }
    if (keepFocus) { var el = root.querySelector(keepFocus); if (el) el.focus(); }
    railCount();
    refreshTileSheet();
    if (S.edit) wireDrag();
    if (window.HO1 && window.HO1.after) { try { window.HO1.after(); } catch (e) { if (window.console) console.error(e); } }   // HO1
  }
  function sel(el) { var d = el.getAttribute && el.getAttribute('data-do'); if (!d) return null; var id = el.getAttribute('data-id'), k = el.getAttribute('data-k'); return '[data-do="' + d + '"]' + (id ? '[data-id="' + cssq(id) + '"]' : '') + (k ? '[data-k="' + cssq(k) + '"]' : ''); }
  function cssq(s) { return String(s).replace(/["\\]/g, function (c) { return '\\' + c; }); }

  // the strip's Today button shows what is due or late
  function railCount() {
    var n = 0; Object.keys(S.items).forEach(function (k) { var it = S.items[k]; if (!S.gone[k] && !it.info && !it.laterToday && it.days !== null && it.days <= 0) n++; });
    if (D.viewing) n = D.dueCount;
    document.querySelectorAll('.wp-nav[href="today.php"], .wp-nav[href$="/today.php"]').forEach(function (a) {
      var em = a.querySelector('.td2-cnt'); if (!em) { em = document.createElement('em'); em.className = 'wp-ct td2-cnt'; a.appendChild(em); }
      em.textContent = n ? String(n) : ''; em.hidden = !n;
    });
  }

  // ---------------------------------------------------------------- the light panel in the rail (desktop)
  function panel() {
    if (!window.WPRail || !window.WPRail.addGroup || document.getElementById('td2-panel')) return;
    var g = window.WPRail.addGroup('', 'td2-panel');
    var fam = { pools: 'date', homes: 'people', roof: 'paper' };
    var h = '<div class="td2-ph">Today</div><div class="wp-lbl td2-plbl">Jobs with something today</div>';
    (D.panel || []).forEach(function (j) {
      h += '<a class="wp-nav wp-tiled td2-pj" href="' + esc(j.href) + '"><span class="navicon"><span class="wp-tile wpt-' + ({ date: 'client', people: 'build', paper: 'park' }[fam[j.brand] || 'paper']) + '" data-k="td2">' + ico('house', 17) + '</span></span>' +
        '<span class="td2-pjt"><b>' + esc(j.name) + '</b><small>' + esc(j.why) + '</small></span><em class="td2-pjn">' + j.n + '</em></a>';
    });
    if (!(D.panel || []).length) h += '<p class="td2-pnone">Nothing on a job needs you today.</p>';
    h += '<a class="wp-nav wp-tiled" href="admin.php"><span class="navicon"><span class="wp-tile wpt-park" data-k="td2">' + ico('jobs', 17) + '</span></span><span>All jobs</span></a>';
    if (canAct) {
      h += '<div class="wp-lbl td2-plbl">Quick add</div>' +
        '<button type="button" class="wp-nav wp-tiled" data-do="add" data-tab="todo"><span class="navicon"><span class="wp-tile wpt-build" data-k="td2">' + ico('check', 17) + '</span></span><span>To-do</span></button>' +
        '<button type="button" class="wp-nav wp-tiled" data-do="add" data-tab="note"><span class="navicon"><span class="wp-tile wpt-park" data-k="td2">' + ico('doc', 17) + '</span></span><span>Note</span></button>' +
        (!D.owner ? '<a class="wp-nav wp-tiled" href="leads.php#add"><span class="navicon"><span class="wp-tile wpt-build" data-k="td2">' + ico('spark', 17) + '</span></span><span>Lead</span></a>' : '');
    }
    h += '<span class="td2-pgrow"></span><button type="button" class="wp-nav wp-tiled td2-pedit" data-do="edit"><span class="navicon"><span class="wp-tile wpt-park" data-k="td2">' + ico('grid', 17) + '</span></span><span>Edit my tiles</span></button>';
    g.innerHTML = h;
    g.addEventListener('click', onClick);
  }

  // ---------------------------------------------------------------- sheets (a dialog on a desktop, a sheet from the bottom on a phone)
  var sheetEl = null, sheetBack = null;
  function sheet(html, onSubmit) {
    closeSheet();
    sheetBack = document.activeElement;
    sheetEl = document.createElement('div'); sheetEl.className = 'td2-sheetwrap';
    sheetEl.innerHTML = '<div class="td2-scrim" data-close="1"></div><div class="td2-sheet" role="dialog" aria-modal="true"><div class="td2-grab" aria-hidden="true"></div>' + html + '</div>';
    document.body.appendChild(sheetEl);
    document.body.classList.add('td2-sheet-on');
    var s = sheetEl.querySelector('.td2-sheet'), lab = s.querySelector('h2');
    if (lab) { lab.id = 'td2-sh-t'; s.setAttribute('aria-labelledby', 'td2-sh-t'); }
    sheetEl.addEventListener('click', function (e) {
      var t = e.target.closest('[data-close], [data-do]'); if (!t) return;
      if (t.hasAttribute('data-close')) { e.preventDefault(); closeSheet(); return; }
      if (sheetEl.contains(t) && s.contains(t)) onClick(e);
    });
    var f = s.querySelector('form');
    if (f) f.addEventListener('submit', function (e) { e.preventDefault(); if (onSubmit) onSubmit(f); });
    var go = s.querySelector('input:not([type=hidden]):not([type=radio]), input[type=radio]:checked, select, textarea, button');
    if (go) go.focus();
    return s;
  }
  function closeSheet() {
    if (!sheetEl) return;
    sheetEl.remove(); sheetEl = null; S.sheetTile = null; document.body.classList.remove('td2-sheet-on');
    if (sheetBack && document.body.contains(sheetBack)) sheetBack.focus();
  }
  function sheetErr(s, msg) { var e = s.querySelector('.td2-sherr'); if (e) { e.textContent = msg; e.hidden = !msg; } }
  function busy(s, on) { s.querySelectorAll('button[type=submit]').forEach(function (b) { b.disabled = on; }); }

  // a tile's list on a phone
  function tileSheet(k) {
    var t = S.tiles.filter(function (x) { return x.key === k; })[0]; if (!t) return;
    sheet('<div class="td2-shlist">' + listHtml(t).replace('data-do="close"', 'data-close="1"') + '</div>');
    S.sheetTile = k;
  }
  function refreshTileSheet() {
    if (!sheetEl || !S.sheetTile) return;
    var box = sheetEl.querySelector('.td2-shlist'); if (!box) return;
    var t = S.tiles.filter(function (x) { return x.key === S.sheetTile; })[0];
    if (!t) { closeSheet(); return; }
    box.innerHTML = listHtml(t).replace('data-do="close"', 'data-close="1"');
  }

  // ---------------------------------------------------------------- call outcomes
  function leadOf(it) { return it && it.lead && it.lead.id ? it.lead : null; }
  function shHead(icon, fam, title, subl) { return '<div class="td2-shh">' + tico(fam, icon, 48, 24) + '<div><h2>' + esc(title) + '</h2><p class="td2-small">' + esc(subl) + '</p></div></div>'; }
  function opt(name, val, title, small, on) { return '<label class="td2-opt"><input type="radio" name="' + name + '" value="' + esc(val) + '"' + (on ? ' checked' : '') + '><span><b>' + esc(title) + '</b>' + (small ? '<small>' + esc(small) + '</small>' : '') + '</span></label>'; }
  function whenFields(defDate, defTime) {
    return '<div class="td2-two"><label class="td2-fl">Day<input type="date" name="when" value="' + esc(defDate) + '" min="' + esc(addDays(0)) + '" required></label>' +
      '<label class="td2-fl">Time<input type="time" name="time" value="' + esc(defTime || '') + '" step="900"></label></div>';
  }
  function saveBtns(label) { return '<p class="td2-sherr" role="alert" hidden></p><div class="td2-two td2-shb"><button type="submit" class="td2-btn td2-primary">' + esc(label || 'Save') + '</button><button type="button" class="td2-btn td2-ghost" data-close="1">Cancel</button></div>'; }
  function tryWord(n) { return ['first', 'second', 'third', 'fourth', 'fifth'][n] || ('try ' + (n + 1)); }
  function readyText(it) {
    var L = leadOf(it), who = first(L && L.name) || 'there';
    return 'Hi ' + who + ', this is ' + D.me.first + ' from ' + (BRAND[L && L.site] || 'Wallaby') + '. Sorry I missed you just now. When is a good time to call you back?';
  }
  function outcome(id, o) {
    var it = item(id), L = leadOf(it); if (!it || !L || !canAct) return;
    var where = L.name || it.job || 'the lead';
    var send = function (f, extra) {
      var data = { act: 'outcome', lead: L.id, outcome: o, todo: it.todo || '' };
      ['when', 'time', 'reason'].forEach(function (k) { if (f && f.elements[k] && f.elements[k].value) data[k] = f.elements[k].value; });
      Object.keys(extra || {}).forEach(function (k) { data[k] = extra[k]; });
      var s = f ? f.closest('.td2-sheet') : null; if (s) { busy(s, true); sheetErr(s, ''); }
      return post(D.endpoint, data).then(function (r) {
        if (s) busy(s, false);
        if (!r.ok) { if (s) sheetErr(s, r.error); else toast(r.error, true); return; }
        closeSheet();
        var tm = new Date(), hh = tm.getHours(), mm = tm.getMinutes();
        toast('Logged: ' + r.msg + '. ' + ((hh % 12) || 12) + ':' + (mm < 10 ? '0' : '') + mm + (hh < 12 ? ' am' : ' pm'));
        finish(id);
        if (r.askClose) askClose(it, r.tries);
      });
    };
    if (o === 'visit') sheet('<form>' + shHead('cal', 'date', 'Booked a visit', where) + '<p>When is the site visit?</p>' + whenFields(addDays(1), '10:00') +
      '<p class="td2-small">Logs the call, moves the lead to Site visit and puts the visit on ' + esc(D.boss) + '\'s Today.</p>' + saveBtns('Save the visit') + '</form>', function (f) { send(f); });
    if (o === 'callback') sheet('<form>' + shHead('clock', 'people', 'Call back', where) + '<p>When did they ask you to call?</p>' + whenFields(addDays(1), '') + saveBtns() + '</form>', function (f) { send(f); });
    if (o === 'notfit') {
      var rs = D.lost || {}, keys = Object.keys(rs);
      sheet('<form>' + shHead('x', 'late', 'Not a fit', where) + '<p>Why not?</p>' + keys.map(function (k, i) { return opt('reason', k, rs[k], '', i === 0); }).join('') +
        '<p class="td2-small">Closes the lead as Lost with that reason.</p>' + saveBtns('Close the lead') + '</form>', function (f) { send(f); });
    }
    if (o === 'noanswer') {
      var tries = L.tries || 0, pm = new Date().getHours() < 15;
      sheet('<form>' + shHead('phone', 'people', 'No answer', where + ' · ' + tryWord(tries) + ' try') + '<p>When should you try again?</p>' +
        opt('again', 'tomorrow', 'Tomorrow at 10 am', 'Goes on your Follow-ups tile', true) +
        (pm ? opt('again', 'pm', 'This afternoon, 3 pm', 'Same day, another try') : '') +
        (L.tel ? opt('again', 'text', 'Send a text now', 'Ready-made text, then try again tomorrow') : '') +
        opt('again', 'pick', 'Pick a day', 'Choose from the calendar') +
        '<div class="td2-pick" hidden>' + whenFields(addDays(2), '10:00') + '</div>' + saveBtns() +
        '<p class="td2-small">After ' + (D.tries || 3) + ' tries with no answer, the portal asks you to close the lead.</p></form>', function (f) {
        var v = (f.querySelector('input[name=again]:checked') || {}).value || 'tomorrow', ex = {};
        if (v === 'tomorrow' || v === 'text') { ex.when = addDays(1); ex.time = '10:00'; }
        if (v === 'pm') { ex.when = addDays(0); ex.time = '15:00'; }
        if (v === 'text') { ex.text = '1'; window.location.href = 'sms:' + L.tel + '?&body=' + encodeURIComponent(readyText(it)); }
        if (v !== 'pick') { ['when', 'time'].forEach(function (k) { var el = f.elements[k]; if (el) el.disabled = true; }); }
        send(f, ex);
      });
      var s = sheetEl.querySelector('form');
      s.addEventListener('change', function () { var v = (s.querySelector('input[name=again]:checked') || {}).value; var p = s.querySelector('.td2-pick'); p.hidden = v !== 'pick'; p.querySelectorAll('input').forEach(function (x) { x.disabled = v !== 'pick'; }); });
      s.querySelectorAll('.td2-pick input').forEach(function (x) { x.disabled = true; });
    }
  }
  function askClose(it, tries) {
    var L = leadOf(it); if (!L) return;
    sheet('<form>' + shHead('phone', 'late', tries + ' tries, no answer', L.name || it.job || '') + '<p>Close the lead as Lost (no response)? The call again to-do is already set if you keep trying.</p>' +
      '<p class="td2-sherr" role="alert" hidden></p><div class="td2-two td2-shb"><button type="submit" class="td2-btn td2-primary">Close the lead</button><button type="button" class="td2-btn td2-ghost" data-close="1">Keep trying</button></div></form>', function (f) {
      var s = f.closest('.td2-sheet'); busy(s, true);
      post(D.endpoint, { act: 'outcome', lead: L.id, outcome: 'close' }).then(function (r) {
        busy(s, false);
        if (!r.ok) { sheetErr(s, r.error); return; }
        closeSheet(); toast('Logged: ' + r.msg + '.');
        Object.keys(S.items).forEach(function (k) { var x = S.items[k]; if (x.lead && x.lead.id === L.id) finish(k, false); });
      });
    });
  }

  // ---------------------------------------------------------------- Add (a to-do or a note)
  function addSheet(tab) {
    tab = tab === 'note' ? 'note' : 'todo';
    var jobs = '<option value="">' + (D.owner ? 'No job (just mine)' : 'Pick a job') + '</option>' + (D.jobs || []).map(function (j) { return '<option value="' + esc(j.slug) + '">' + esc(j.name) + '</option>'; }).join('');
    var people = (D.people || []).map(function (p) { return '<option value="' + esc(p.id) + '"' + (p.id === D.me.id ? ' selected' : '') + '>' + esc(p.id === D.me.id ? 'Me' : p.first) + '</option>'; }).join('');
    var s = sheet('<div class="td2-tabs" role="tablist"><button type="button" role="tab" data-tab="todo" aria-selected="' + (tab === 'todo') + '">To-do</button><button type="button" role="tab" data-tab="note" aria-selected="' + (tab === 'note') + '">Note</button></div>' +
      '<form data-tab="todo"' + (tab === 'todo' ? '' : ' hidden') + '><h2>Add a to-do</h2><label class="td2-fl">What needs doing<input type="text" name="title" maxlength="200" required></label>' +
      '<label class="td2-fl">Job<select name="job">' + jobs + '</select></label><div class="td2-two"><label class="td2-fl">When<select name="due"><option value="' + addDays(0) + '">Today</option><option value="' + addDays(1) + '">Tomorrow</option><option value="">No date</option></select></label>' +
      '<label class="td2-fl">Who<select name="who">' + people + '</select></label></div>' + saveBtns('Add it') + '</form>' +
      '<form data-tab="note"' + (tab === 'note' ? '' : ' hidden') + '><h2>Add a note</h2><label class="td2-fl">Job<select name="job" required>' + jobs.replace(/<option value="">[^<]*<\/option>/, '<option value="">Pick a job</option>') + '</select></label>' +
      '<label class="td2-fl">Note<textarea name="text" rows="4" maxlength="4000" required></textarea></label>' + saveBtns('Save the note') + '</form>');
    s.querySelectorAll('[role=tab]').forEach(function (b) {
      b.addEventListener('click', function () { var t = b.getAttribute('data-tab'); s.querySelectorAll('[role=tab]').forEach(function (x) { x.setAttribute('aria-selected', x === b ? 'true' : 'false'); }); s.querySelectorAll('form').forEach(function (f) { f.hidden = f.getAttribute('data-tab') !== t; }); var i = s.querySelector('form:not([hidden]) input, form:not([hidden]) select'); if (i) i.focus(); });
    });
    s.querySelectorAll('form').forEach(function (f) {
      f.addEventListener('submit', function (e) {
        e.preventDefault(); busy(s, true); sheetErr(f, '');
        var t = f.getAttribute('data-tab');
        var data = t === 'todo' ? { act: 'add', title: f.elements.title.value, job: f.elements.job.value, due: f.elements.due.value, who: f.elements.who.value } : { act: 'note', job: f.elements.job.value, text: f.elements.text.value };
        post(D.todosEndpoint, data).then(function (r) {
          busy(s, false);
          if (!r.ok) { sheetErr(f, r.error || 'That did not save.'); return; }
          closeSheet(); toast(t === 'todo' ? 'Added.' : 'Note saved.');
          setTimeout(function () { window.location.reload(); }, 700);
        });
      });
    });
    var first0 = s.querySelector('form:not([hidden]) input, form:not([hidden]) select'); if (first0) first0.focus();
  }

  // ---------------------------------------------------------------- clicks
  function onClick(e) {
    var t = e.target.closest('[data-do], a[data-call]');
    if (!t) return;
    if (t.hasAttribute('data-call') && !t.hasAttribute('data-do')) {   // Call: the phone opens; the outcomes show under it
      S.shownCall[t.getAttribute('data-call')] = true;
      setTimeout(draw, 300);
      return;
    }
    var d = t.getAttribute('data-do'), id = t.getAttribute('data-id'), k = t.getAttribute('data-k');
    if (t.tagName === 'A') return;
    e.preventDefault();
    if (d === 'tile') {
      if (isPhone()) { S.open = null; tileSheet(k); return; }
      S.open = S.open === k ? null : k; draw();
      var l = document.getElementById('td2-list'); if (l) { var h = l.querySelector('h3'); if (h) { h.setAttribute('tabindex', '-1'); h.focus({ preventScroll: true }); } l.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }
      else { var tb = root.querySelector('[data-do="tile"][data-k="' + k + '"]'); if (tb) tb.focus(); }
      return;
    }
    if (d === 'close') { var was = S.open; S.open = null; draw(); var tb2 = root.querySelector('[data-do="tile"][data-k="' + was + '"]'); if (tb2) tb2.focus(); return; }
    if (d === 'later') { later(id); return; }
    if (d === 'next3') { nextThree(); return; }
    if (d === 'focus') {
      S.focus = !S.focus; draw(); window.scrollTo(0, 0);
      if (!D.viewing) post(D.endpoint, { act: 'prefs', focus: S.focus ? '1' : '0' }).then(function (r) { if (!r.ok) toast(r.error || 'Focus mode is on for now, but it was not saved.', true); });
      return;
    }
    if (d === 'open-item') {
      var it0 = item(id); if (!it0) return;
      var tile = S.tiles.filter(function (x) { return x.items.indexOf(id) > -1; })[0];
      if (S.focus) { S.three = [id].concat(S.three.filter(function (x) { return x !== id; })); draw(); return; }
      if (tile) { if (isPhone()) tileSheet(tile.key); else { S.open = tile.key; draw(); var li = root.querySelector('.td2-li[data-id="' + cssq(id) + '"]'); if (li) { li.classList.add('td2-flash'); li.scrollIntoView({ block: 'center', behavior: 'smooth' }); } } }
      return;
    }
    if (d === 'done') {
      var it = item(id); if (!it || !it.todo) return;
      t.disabled = true;
      post(D.todosEndpoint, { act: 'done', id: it.todo }).then(function (r) {
        if (!r.ok) { t.disabled = false; toast(r.error || 'That did not save.', true); return; }
        toast('Done: ' + it.title); finish(id);
      });
      return;
    }
    if (d === 'sug') {
      var it2 = item(id); if (!it2 || !it2.act) return;
      var accept = t.getAttribute('data-s') === 'accept', sid = (accept ? it2.act : it2.act2 || it2.act).sid;
      t.disabled = true;
      post(D.todosEndpoint, { act: accept ? 'sug_accept' : 'sug_dismiss', id: sid }).then(function (r) {
        if (!r.ok) { t.disabled = false; toast(r.error || 'That did not save.', true); return; }
        toast(accept ? 'Added as a to-do.' : 'Let it go.'); finish(id, false);
      });
      return;
    }
    if (d === 'pin') {
      var it3 = item(id); if (!it3) return;
      var on = !it3.pinned; it3.pinned = on;
      if (on && S.three.indexOf(id) < 0) { var free = S.three.filter(function (x) { return live(x); }); if (free.length < 3) S.three.push(id); else { var last = S.three.filter(function (x) { return live(x) && !item(x).pinned; }).pop(); if (last) { S.three[S.three.indexOf(last)] = id; S.queue.unshift(last); } } S.queue = S.queue.filter(function (x) { return x !== id; }); }
      draw();
      post(D.endpoint, { act: 'pin', id: id, on: on ? '1' : '0' }).then(function (r) { if (!r.ok) { it3.pinned = !on; toast(r.error, true); draw(); } else toast(on ? 'In your 3.' : 'Out of your 3.'); });
      return;
    }
    if (d === 'outcome') { outcome(id, t.getAttribute('data-o')); return; }
    if (d === 'add') { addSheet(t.getAttribute('data-tab')); return; }
    if (d === 'remind') {
      var tt = S.tiles.filter(function (x) { return x.key === 'winston'; })[0]; if (!tt) return;
      var its = tt.items.map(item).filter(Boolean);
      t.disabled = true;
      post(D.endpoint, { act: 'remind' }).then(function (r) {
        if (!r.ok) { t.disabled = false; toast(r.error, true); return; }
        D.prefs.remindedToday = true; toast(r.msg); closeSheet(); draw();
      });
      return;
    }
    if (d === 'edit') { if (S.focus) { S.focus = false; } startEdit(); return; }
    if (d === 'ecancel') { S.edit = false; E = null; draw(); return; }
    if (d === 'ehide') { E.hidden.push(k); draw(); return; }
    if (d === 'eadd') { E.hidden = E.hidden.filter(function (x) { return x !== k; }); var i0 = E.order.indexOf(k); E.order.splice(i0, 1); E.order.push(k); draw(); return; }
    if (d === 'emove') { editMove(k, parseInt(t.getAttribute('data-d'), 10)); return; }
    if (d === 'esave') {
      var pick = (root.querySelector('input[name=td2pick]:checked') || {}).value || 'portal';
      t.disabled = true;
      post(D.endpoint, { act: 'prefs', order: E.order, hidden: E.hidden.length ? E.hidden : [''], pick: pick, 'for': forParam() }).then(function (r) {
        if (!r.ok) { t.disabled = false; toast(r.error, true); return; }
        toast('Tiles saved.'); setTimeout(function () { window.location.reload(); }, 500);
      });
      return;
    }
  }

  // drag a tile in Edit my tiles
  function wireDrag() {
    var list = root.querySelector('.td2-eorder'); if (!list) return;
    var dragK = null;
    list.querySelectorAll('.td2-etile').forEach(function (li) {
      li.addEventListener('dragstart', function (e) { dragK = li.getAttribute('data-k'); li.classList.add('td2-drag'); try { e.dataTransfer.setData('text/plain', dragK); e.dataTransfer.effectAllowed = 'move'; } catch (x) { } });
      li.addEventListener('dragend', function () { li.classList.remove('td2-drag'); });
      li.addEventListener('dragover', function (e) { e.preventDefault(); });
      li.addEventListener('drop', function (e) {
        e.preventDefault(); var to = li.getAttribute('data-k'); if (!dragK || dragK === to) return;
        var a = E.order.indexOf(dragK); E.order.splice(a, 1); E.order.splice(E.order.indexOf(to), 0, dragK); dragK = null; draw();
      });
    });
  }

  // ---------------------------------------------------------------- start
  root.addEventListener('click', onClick);
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    if (sheetEl) { closeSheet(); return; }
    if (S.edit) { S.edit = false; E = null; draw(); return; }
    if (S.open) { var was = S.open; S.open = null; draw(); var tb = root.querySelector('[data-do="tile"][data-k="' + was + '"]'); if (tb) tb.focus(); return; }
    if (S.focus) { S.focus = false; draw(); if (!D.viewing) post(D.endpoint, { act: 'prefs', focus: '0' }); }
  });
  var lastPhone = isPhone(), lastPer = 0, rto = 0;
  window.addEventListener('resize', function () {
    clearTimeout(rto);
    rto = setTimeout(function () { var p = isPhone(), n = perRow(); if (p !== lastPhone || n !== lastPer) { lastPhone = p; lastPer = n; if (p && S.open) S.open = null; draw(); } }, 80);
  });
  draw();
  if (!isPhone()) panel();
  lastPer = perRow();
  // the menu narrowing or widening changes the page's own width without a window resize
  if (window.ResizeObserver) new ResizeObserver(function () { var n = perRow(); if (n !== lastPer){ lastPer = n; draw(); } }).observe(root);
  // HO1: the hand-out tray and the to-do sheet (ho1.js) use these
  if (window.HO1 && window.HO1.init) { try { window.HO1.init({ S: S, D: D, root: root, item: item, live: live, cur: cur, finish: finish, draw: draw, sheet: sheet, closeSheet: closeSheet, post: post, toast: toast, esc: esc, ico: ico, tico: tico, chip: chip, isPhone: isPhone, famOf: famOf }); } catch (e) { if (window.console) console.error(e); } }
  root.setAttribute('data-ready', 'TD1');
})();
