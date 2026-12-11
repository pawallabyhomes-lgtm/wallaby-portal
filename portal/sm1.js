/* sm1.js - SM1 (23 Nov 2026): move a job from stage to stage on the Jobs page, and five clean-ups to the list.
   Loaded just before jobs_shell.js, which calls window.SM1 where it is present and works exactly as before where it is not.
   - Option A: the job's panel lists the stages (New lead, Ready to quote, Quote sent, In progress, Past client) with
     "Here now" on the current one and a button on each other one; Not now and Lost underneath.
   - Option B: the stage tag in each row is a button that opens "Move this job to".
   - Next step drops the client name or address it repeats; only follow-ups late by 14 days or less are red; quotes whose
     price ran out more than 30 days ago move out of To chase into Gone cold; one name format on the list; empty cells
     instead of "Not priced" and "Not sent".
   Every move posts act=sm1_move to admin.php (the server checks it and writes one Activity line). */
(function () {
  'use strict';
  var D = window.WP_JOBS;
  if (!D || !D.sm1 || !document.querySelector) return;
  var CSRF = String(D.sm1.csrf || '');
  if (!CSRF) return;

  var ORDER = ['new', 'ready', 'sent', 'active', 'past'];
  var NAME = { 'new': 'New lead', ready: 'Ready to quote', sent: 'Quote sent', active: 'In progress', past: 'Past client', notnow: 'Not now', lost: 'Lost' };
  var TINT = { 'new': 'sm1-t-new', ready: 'sm1-t-ready', sent: 'sm1-t-sent', active: 'sm1-t-active', past: 'sm1-t-past', notnow: 'sm1-t-notnow', lost: 'sm1-t-lost' };
  var COLD_DAYS = 30, LATE_DAYS = 14;
  var REASONS = [['price', 'Price'], ['competitor', 'Went with someone else'], ['timing', 'Not now / postponed'], ['site', 'Site or permit problem'], ['noresponse', 'Went quiet'], ['other', 'Other']];

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function chev() { return '<svg class="sm1-chev" width="12" height="12" viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 4.5l3 3 3-3"/></svg>'; }
  function tick() { return '<svg width="14" height="14" viewBox="0 0 14 14" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 7.5l2.5 2.5L11 4.5"/></svg>'; }
  function tomorrow() { var t = new Date(D.today + 'T12:00:00'); t.setDate(t.getDate() + 1); return t.toISOString().slice(0, 10); }

  // ---------- where a job is ----------
  function stg(j) {
    if (j.stg && NAME[j.stg]) return j.stg;
    if (j.nn) return 'notnow';
    if (j.list === 'archived') return j.lost ? 'lost' : 'past';
    if (j.list === 'active') return 'active';
    if (j.pin) return j.pin;
    if (j.list === 'sent') return 'sent';
    return j.amt > 0 ? 'ready' : 'new';
  }
  // a quote whose held price ran out more than 30 days ago, still under Quote sent
  function cold(j) { return stg(j) === 'sent' && j.qs === 'published' && j.expDays !== null && j.expDays !== undefined && j.expDays < -COLD_DAYS; }
  // not won yet: moving it to In progress (or straight to Past client) marks it won, and asks first
  function fromQuote(j) { var s = stg(j); return ['new', 'ready', 'sent', 'notnow', 'lost'].indexOf(s) > -1 || (s === 'past' && !j.won); }
  function rank(j) { var s = stg(j); return { 'new': 1, ready: 2, sent: 3, active: 4, notnow: 5, past: 6, lost: 7 }[s] || 9; }

  // ---------- 1. Next step: drop the name or address it repeats ----------
  // only when everything before the colon is the job's own name, client or address (a few small words aside), so
  // "Chris Rigtest, 7456 Cox Run Dr: Plungie options" becomes "Plungie options" but "Close out Halewood Drive: ..." stays
  var FILLER = { and: 1, the: 1, at: 1, 'for': 1, of: 1, on: 1, tn: 1, nashville: 1, mr: 1, mrs: 1, ms: 1 };
  function toks(s) { return String(s || '').toLowerCase().split(/[^a-z0-9]+/).filter(Boolean); }
  function tidy(text, j) {
    var t = String(text || ''); if (!t) return t;
    var m = /^(.{3,90}?):\s+(\S.*)$/.exec(t);
    if (!m) return t;
    var own = {}; toks([j.name, j.client, j.client2, j.address].join(' ')).forEach(function (w) { own[w] = 1; });
    var head = toks(m[1]); if (!head.length) return t;
    var named = 0;
    for (var i = 0; i < head.length; i++) { if (own[head[i]]) { if (!FILLER[head[i]]) named++; continue; } if (FILLER[head[i]]) continue; return t; }
    if (!named) return t;
    var rest = m[2];
    return rest.charAt(0).toUpperCase() + rest.slice(1);
  }

  // ---------- 2. only recent misses are red ----------
  function calm(ns, j) {
    if (!ns) return ns;
    if (j.todo && ns.t && ns.t === j.todo.t) ns.t = tidy(ns.t, j);   // only words a person typed: a to-do's title, a follow-up note
    if (j.fu && j.fu.note && ns.s === j.fu.note) ns.s = tidy(ns.s, j);
    if (ns.t === 'Finish the quote' && (j.qs === 'published' || j.qs === 'approved')) ns.s = 'Quote still on their page';
    if (ns.k !== 'bad') return ns;
    var d = null;
    if (j.overdue) d = j.fuDays; else if (j.todo && j.todo.days !== null && j.todo.days !== undefined && !(j.fu && j.fu.date)) d = j.todo.days;
    if (d !== null && d < -LATE_DAYS) { ns.k = 'stale'; }
    return ns;
  }
  function lateRow(j) { return j.overdue && !(j.fuDays < -LATE_DAYS); }

  // ---------- 4. one name format on the list ----------
  function cap(w) { return w ? w.charAt(0).toUpperCase() + w.slice(1) : w; }
  function titleCase(s) {
    return s.split(' ').map(function (w) {
      if (w.toLowerCase() === 'tn') return 'TN';
      return w.split('-').map(function (p) { return /^[a-z\u00e0-\u024f]['\u2019][a-z\u00e0-\u024f]/.test(p) ? p.charAt(0).toUpperCase() + p.charAt(1) + cap(p.slice(2)) : cap(p); }).join('-');   // Smith-Jones, O'Brien
    }).join(' ');
  }
  function lowerOnly(t) { var x = t.replace(/\b[A-Z]{2}\b/g, ''); return x === x.toLowerCase(); }   // typed all in lower case (a state code like TN aside)
  function streetOf(j) { var st = String(j.address || '').split(',')[0].trim(); return (st && /\d/.test(st) && /[A-Za-z]{2}/.test(st) && st.length <= 60) ? st : ''; }
  function withoutClient(j, t) {
    // the client's name taken out of the job name, as whole words only ("Ann" never comes out of "Annex")
    [j.client, j.client2].filter(Boolean).forEach(function (c) {
      var e = String(c).trim().replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); if (!e) return;
      t = t.replace(new RegExp('(^|[\\s\\-\u2013\u2014:,(&])\\s*' + e + '(?=$|[\\s\\-\u2013\u2014:,)&])', 'i'), '$1');
    });
    t = t.replace(/\(\s*\)/g, ' ').replace(/\s{2,}/g, ' ').replace(/^[\s\-\u2013\u2014:,&]+|[\s\-\u2013\u2014:,&]+$/g, '').trim();
    return /[A-Za-z\u00C0-\u024F]/.test(t) ? t : '';
  }
  var streetCount = null;
  function sameStreet(st) {
    if (!streetCount) { streetCount = {}; var all = ctx && ctx.byslug ? ctx.byslug : {}; Object.keys(all).forEach(function (k) { var x = streetOf(all[k]).toLowerCase(); if (x) streetCount[x] = (streetCount[x] || 0) + 1; }); }
    return (streetCount[st.toLowerCase()] || 0) > 1;
  }
  function title(j) {
    var name = String(j.name || ''), st = streetOf(j), t;
    if (st) {
      t = st;
      if (sameStreet(st)) {   // two jobs at one address (a pool, then a deck): say which
        var rest = withoutClient(j, name.replace(new RegExp(st.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'i'), ' '));
        t = st + ' \u00b7 ' + (rest || (j.created ? 'since ' + j.created : name));   // the name only repeats the street: when it came in
      }
    } else t = withoutClient(j, name) || name;
    if (lowerOnly(t)) t = titleCase(t);
    return t;
  }

  // ---------- the stage tag (Option B) ----------
  function label(j) { var s = stg(j); return cold(j) ? 'Gone cold' : (s === 'sent' && j.qs === 'approved' ? 'Quote approved' : NAME[s]); }
  function chip(j, asButton) {
    var s = stg(j), label0 = label(j);
    var cls = 'sm1-chip ' + TINT[s] + (cold(j) ? ' sm1-t-cold' : '');
    if (!asButton) return '<span class="' + cls + '">' + esc(label0) + '</span>';
    return '<button type="button" class="' + cls + ' sm1-stg" data-sm1-stg="' + esc(j.slug) + '" aria-haspopup="menu" aria-expanded="false" title="Move this job to another stage"><span class="sm1-lt">' + esc(label0) + '</span>' + chev() + '</button>';
  }

  // ---------- posting a move ----------
  var posting = false;
  function post(slug, to, extra) {
    if (posting) return;
    posting = true;   // one move per page: a double click never sends two, or lands on the row underneath
    var f = document.createElement('form');
    f.method = 'post'; f.action = 'admin.php'; f.className = 'sm1-post';
    var fields = { act: 'sm1_move', csrf: CSRF, job: slug, to: to };
    if (extra) for (var k in extra) if (Object.prototype.hasOwnProperty.call(extra, k)) fields[k] = extra[k];
    for (var n in fields) if (Object.prototype.hasOwnProperty.call(fields, n)) { var i = document.createElement('input'); i.type = 'hidden'; i.name = n; i.value = fields[n]; f.appendChild(i); }
    document.body.appendChild(f);
    try { sessionStorage.setItem('wjsel', slug); } catch (e) { }
    f.submit();
  }

  // what pressing a stage does: simple moves go at once; anything that marks a job won, takes a won date off, parks it or
  // loses it asks first, in the panel
  // ARC1: what archiving does, said where Winston presses it
  var LOCKS = '<p class="sm1-lock">This archives the job and locks it. The client, team, inspector and subs can no longer open it. Only an owner login can bring it back.</p>';
  function needsAsk(j, to) {
    var s = stg(j);
    if (to === 'notnow' || to === 'lost') return true;
    if (to === 'active' && fromQuote(j)) return true;
    if (to === 'past') return true;   // ARC1: Past client archives the job, and that locks it, so it always asks
    if (['new', 'ready', 'sent'].indexOf(to) > -1 && (s === 'active' || (s === 'past' && j.won))) return true;   // a live or won job going back
    return false;
  }
  function stepLabel(j, k, state) {
    if (k === 'active' && fromQuote(j)) return 'Won, move here';
    return state === 'done' ? 'Move back' : 'Move here';
  }

  // ---------- the panel (Option A) ----------
  function steps(j) {
    var s = stg(j), cur = ORDER.indexOf(s);
    var h = '<div class="sm1-box" data-sm1-box="' + esc(j.slug) + '">';
    h += '<small class="sm1-lbl">Where this job is</small>';
    if (cold(j)) h += '<p class="sm1-cold">This price ran out ' + esc(-j.expDays) + ' days ago. Mark it Lost, park it under Not now, or move it back to Ready to quote to re-price.</p>';
    if (s === 'notnow' && j.nn) h += '<p class="sm1-side sm1-t-notnow">Parked under Not now until ' + esc(j.nn.date ? prettyShort(j.nn.date) : 'its day') + '. Pick a stage to bring it back.</p>';
    if (s === 'past' && !j.won) h += '<p class="sm1-side sm1-t-past">Archived without a won date.</p>';
    if (s === 'lost') h += '<p class="sm1-side sm1-t-lost">Lost' + (j.lost ? ': ' + esc(j.lost) : '') + '. Pick a stage to reopen it.</p>';
    h += '<ol class="sm1-steps">';
    ORDER.forEach(function (k, i) {
      var state = (cur < 0) ? 'other' : (i < cur ? 'done' : (i === cur ? 'cur' : (i === cur + 1 ? 'next' : 'later')));
      var dot = state === 'done' ? '<span class="sm1-dot sm1-dot-done">' + tick() + '</span>' : '<span class="sm1-dot sm1-dot-' + state + '" aria-hidden="true"></span>';
      var right;
      if (state === 'cur') right = '<span class="sm1-here">Here now</span>';
      else {
        var lab = stepLabel(j, k, state);
        right = '<button type="button" class="' + (state === 'next' ? 'sm1-go sm1-go-main' : (state === 'done' ? 'sm1-back' : 'sm1-go')) + '" data-sm1-to="' + k + '">' + esc(lab) + '</button>';
      }
      h += '<li class="sm1-step sm1-step-' + state + '"' + (state === 'cur' ? ' aria-current="step"' : '') + '>' + dot + '<span class="sm1-sn">' + esc(NAME[k]) + '</span>' + right + '</li>';
    });
    h += '</ol>';
    h += '<div class="sm1-exits">'
      + (s !== 'notnow' ? '<button type="button" class="sm1-x sm1-x-nn" data-sm1-to="notnow">Not now</button>' : '')
      + (s !== 'lost' ? '<button type="button" class="sm1-x sm1-x-lost" data-sm1-to="lost">Lost</button>' : '')
      + '</div>';
    h += '<div class="sm1-ask" hidden></div>';
    h += '</div>';
    return h;
  }
  function prettyShort(ymd) { var p = String(ymd).split('-'); if (p.length !== 3) return ymd; return ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][+p[1] - 1] + ' ' + (+p[2]) + (p[0] !== String(D.today).slice(0, 4) ? ', ' + p[0] : ''); }

  function ask(box, j, to) {
    var a = box.querySelector('.sm1-ask'); if (!a) return;
    var h = '';
    if (to === 'active') {
      h = '<p>Mark <b>' + esc(title(j)) + '</b> as won and move it to In progress?</p>'
        + '<div class="sm1-row"><button type="button" class="sm1-yes" data-sm1-yes="active">Yes, it is won</button><button type="button" class="sm1-no">Cancel</button></div>';
    } else if (to === 'past') {
      h = '<p>Move <b>' + esc(title(j)) + '</b> to Past clients as a finished job?' + (fromQuote(j) ? ' It is marked won today.' : '') + '</p>' + LOCKS
        + '<div class="sm1-row"><button type="button" class="sm1-yes" data-sm1-yes="past">Yes, it is finished</button><button type="button" class="sm1-no">Cancel</button></div>';
    } else if (['new', 'ready', 'sent'].indexOf(to) > -1) {
      h = '<p>' + (j.won ? 'This job is marked won (' + esc(j.won) + '). Move it back to ' + esc(NAME[to]) + '? The won date comes off.' : 'This job is In progress. Move it back to ' + esc(NAME[to]) + '?') + '</p>'
        + '<div class="sm1-row"><button type="button" class="sm1-yes" data-sm1-yes="' + to + '">Yes, move it back</button><button type="button" class="sm1-no">Cancel</button></div>';
    } else if (to === 'notnow') {
      h = '<p>Wrong timing, not lost. Pick the day it comes back to To chase.' + (j.won ? ' The won date (' + esc(j.won) + ') comes off.' : '') + '</p>'
        + '<label class="sm1-f"><span>Back on</span><input type="date" name="nn_date" min="' + esc(tomorrow()) + '" required></label>'
        + '<label class="sm1-f"><span>Why the wait (optional)</span><input type="text" name="nn_note" maxlength="140" placeholder="e.g. after the holidays"></label>'
        + '<p class="sm1-err" hidden></p>'
        + '<div class="sm1-row"><button type="button" class="sm1-yes" data-sm1-yes="notnow">Park it</button><button type="button" class="sm1-no">Cancel</button></div>';
    } else if (to === 'lost') {
      h = '<p>Why was it lost?' + (j.won ? ' The won date (' + esc(j.won) + ') comes off.' : '') + '</p>' + LOCKS + '<label class="sm1-f"><span>Reason</span><select name="reason">'
        + REASONS.map(function (r) { return '<option value="' + r[0] + '">' + esc(r[1]) + '</option>'; }).join('') + '</select></label>'
        + '<label class="sm1-f"><span>Note (optional)</span><input type="text" name="reason_note" maxlength="140"></label>'
        + '<div class="sm1-row"><button type="button" class="sm1-yes sm1-yes-lost" data-sm1-yes="lost">Mark as lost</button><button type="button" class="sm1-no">Cancel</button></div>';
    }
    a.innerHTML = h; a.hidden = false; a.setAttribute('data-for', to);
    var first = a.querySelector('input, select, .sm1-yes'); if (first) first.focus();
  }

  function wire(rec, j) {
    var box = rec.querySelector('.sm1-box'); if (!box) return;
    box.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b || !box.contains(b)) return;
      if (b.hasAttribute('data-sm1-to')) {
        var to = b.getAttribute('data-sm1-to');
        if (needsAsk(j, to)) ask(box, j, to); else { b.disabled = true; post(j.slug, to); }
        return;
      }
      if (b.classList.contains('sm1-no')) { var a = box.querySelector('.sm1-ask'); a.hidden = true; a.innerHTML = ''; return; }
      if (b.hasAttribute('data-sm1-yes')) {
        var t = b.getAttribute('data-sm1-yes'), a2 = box.querySelector('.sm1-ask'), extra = {};
        if (t === 'notnow') {
          var d = a2.querySelector('input[name=nn_date]'), err = a2.querySelector('.sm1-err');
          if (!d.value || d.value <= D.today) { err.textContent = 'Pick a day after today.'; err.hidden = false; d.focus(); return; }
          extra.nn_date = d.value; extra.nn_note = a2.querySelector('input[name=nn_note]').value;
        }
        if (t === 'lost') { extra.reason = a2.querySelector('select[name=reason]').value; extra.reason_note = a2.querySelector('input[name=reason_note]').value; }
        b.disabled = true; post(j.slug, t, extra);
      }
    });
    box.addEventListener('keydown', function (e) {
      var a = box.querySelector('.sm1-ask'); if (!a || a.hidden || !a.contains(e.target)) return;
      if (e.key === 'Escape') { e.preventDefault(); a.hidden = true; a.innerHTML = ''; var back = box.querySelector('[data-sm1-to="' + (a.getAttribute('data-for') || '') + '"]'); if (back) back.focus(); }
      else if (e.key === 'Enter' && e.target.tagName === 'INPUT') { e.preventDefault(); var y = a.querySelector('.sm1-yes'); if (y) y.click(); }
    });
    box.addEventListener('input', function (e) { if (e.target.name === 'nn_date') { var err = box.querySelector('.sm1-err'); if (err) err.hidden = true; } });
    if (pendingAsk && pendingAsk.slug === j.slug) { var to = pendingAsk.to; pendingAsk = null; ask(box, j, to); box.scrollIntoView({ block: 'nearest' }); }
  }

  // ---------- the menu on the stage tag (Option B) ----------
  var menu = null, menuBtn = null, pendingAsk = null, ctx = null;
  function closeMenu(back) {
    if (menu) { menu.remove(); menu = null; }
    if (menuBtn) { menuBtn.setAttribute('aria-expanded', 'false'); if (back) menuBtn.focus(); menuBtn = null; }
  }
  function openMenu(btn, j) {
    closeMenu(false);
    var s = stg(j);
    menuBtn = btn; btn.setAttribute('aria-expanded', 'true');
    menu = document.createElement('div'); menu.className = 'sm1-menu'; menu.setAttribute('role', 'menu'); menu.setAttribute('aria-label', 'Move this job to');
    var h = '<div class="sm1-mh">Move this job to</div>';
    ORDER.concat(['notnow', 'lost']).forEach(function (k, i) {
      if (k === 'notnow') h += '<div class="sm1-sep" role="separator"></div>';
      var here = k === s;
      var note = here ? tick() + ' here now' : (((k === 'active' || k === 'past') && fromQuote(j) && s !== 'active') ? 'marks it won' : (['new', 'ready', 'sent'].indexOf(k) > -1 && (s === 'active' || s === 'past') && j.won ? 'takes off won' : (['new', 'ready', 'sent'].indexOf(k) > -1 && s === 'active' ? 'asks first' : (k === 'notnow' ? 'pick a date' : (k === 'lost' ? 'give a reason' : '')))));
      if (!here && (k === 'past' || k === 'lost')) note = (note ? note + ', ' : '') + 'locks it';   // ARC1
      h += '<button type="button" role="menuitem" class="sm1-mi' + (here ? ' sm1-mi-here' : '') + '" data-sm1-to="' + k + '"' + (here ? ' aria-disabled="true"' : '') + ' tabindex="-1">'
        + '<span class="sm1-sw ' + TINT[k] + '" aria-hidden="true"></span><span class="sm1-mn">' + esc(NAME[k]) + '</span><span class="sm1-mnote">' + note + '</span></button>';
    });
    menu.innerHTML = h;
    document.body.appendChild(menu);
    // fixed to the window, never taller than it (it scrolls inside on a short screen), below the tag or above it,
    // and always fully inside the window
    var r = btn.getBoundingClientRect(), vh = window.innerHeight, vw = window.innerWidth;
    menu.style.maxHeight = (vh - 16) + 'px';
    var mw = menu.offsetWidth, mh = Math.min(menu.offsetHeight, vh - 16);
    var left = Math.max(8, Math.min(r.left, vw - mw - 8));
    var top = r.bottom + 6;
    if (top + mh > vh - 8) top = (r.top - mh - 6 >= 8) ? r.top - mh - 6 : Math.max(8, vh - 8 - mh);
    menu.style.left = left + 'px'; menu.style.top = top + 'px';
    var items = Array.prototype.slice.call(menu.querySelectorAll('.sm1-mi'));
    var start = items.filter(function (b) { return !b.classList.contains('sm1-mi-here'); })[0] || items[0];
    try { start.focus({ preventScroll: true }); } catch (e) { start.focus(); }
    menu.addEventListener('keydown', function (e) {
      var i = items.indexOf(document.activeElement);
      var go = function (n) { e.preventDefault(); var b = items[n]; try { b.focus({ preventScroll: true }); } catch (x) { b.focus(); } b.scrollIntoView({ block: 'nearest' }); };
      if (e.key === 'ArrowDown') go((i + 1) % items.length);
      else if (e.key === 'ArrowUp') go((i - 1 + items.length) % items.length);
      else if (e.key === 'Home') go(0);
      else if (e.key === 'End') go(items.length - 1);
      else if (e.key === 'Escape') { e.preventDefault(); closeMenu(true); }
      else if (e.key === 'Tab') { closeMenu(true); }   // back on the tag, and Tab goes on from there
    });
    menu.addEventListener('click', function (e) {
      var b = e.target.closest('.sm1-mi'); if (!b) return;
      if (b.classList.contains('sm1-mi-here')) { closeMenu(true); return; }
      var to = b.getAttribute('data-sm1-to');
      closeMenu(false);
      if (needsAsk(j, to)) { pendingAsk = { slug: j.slug, to: to }; if (ctx && ctx.select) ctx.select(j.slug); }
      else post(j.slug, to);
    });
  }
  document.addEventListener('click', function (e) {
    if (posting) { e.stopPropagation(); e.preventDefault(); return; }   // a move is on its way: nothing else takes a click
    var b = e.target.closest && e.target.closest('.sm1-stg');
    if (b) {
      e.stopPropagation(); e.preventDefault();
      if (menuBtn === b) { closeMenu(true); return; }
      var j = ctx && ctx.byslug ? ctx.byslug[b.getAttribute('data-sm1-stg')] : null;
      if (j) openMenu(b, j);
      return;
    }
    if (menu && !menu.contains(e.target)) closeMenu(false);
  }, true);
  window.addEventListener('resize', function () { closeMenu(false); });
  window.addEventListener('scroll', function (e) { if (menu && e.target && e.target.nodeType === 1 && menu.contains(e.target)) return; closeMenu(false); }, true);

  // ---------- 3. Gone cold: the note on To chase ----------
  var bannerEl = null, bannerKey = '';
  function banner(listId, jobs) {
    if (!bannerEl) return;
    var n = jobs.filter(cold).length, key = listId + ':' + n;
    if (key === bannerKey) return;   // the search box redraws the list on every key: the note only when it changes
    bannerKey = key;
    if (listId !== 'chase' || !n) { bannerEl.hidden = true; bannerEl.innerHTML = ''; return; }
    bannerEl.innerHTML = '<span>' + n + (n === 1 ? ' quote went cold: its price ran out' : ' quotes went cold: their price ran out') + ' more than ' + COLD_DAYS + ' days ago, so ' + (n === 1 ? 'it is' : 'they are') + ' not in To chase.</span>'
      + '<button type="button" class="sm1-coldgo">Sort them out</button>';
    bannerEl.hidden = false;
  }

  function mount(c) {
    ctx = c;
    bannerEl = document.createElement('div'); bannerEl.className = 'sm1-banner'; bannerEl.hidden = true;
    bannerEl.setAttribute('role', 'status');
    c.mainCol.insertBefore(bannerEl, c.body);
    bannerEl.addEventListener('click', function (e) { if (e.target.closest('.sm1-coldgo') && ctx.setList) ctx.setList('cold'); });
  }

  window.SM1 = { label: label, fromQuote: fromQuote, stg: stg, cold: cold, rank: rank, tidy: tidy, calm: calm, lateRow: lateRow, title: title, chip: chip, steps: steps, wire: wire, banner: banner, mount: mount, NAME: NAME, closeMenu: closeMenu };
})();
