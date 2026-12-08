// ho1.js (pack HO1, 5 Nov 2026) - Today: the hand-out tray, and changing any to-do from Winston's Today or Celine's.
// Winston picked Option A on 5 Nov (canvas "Portal Today: 3 Redesigns", Round 4). today2.js calls HO1.init() once and
// HO1.after() after every redraw. Everything here posts to todos.php, the to-do endpoint every screen already uses
// (signed-in office logins only, csrf checked there). Nothing here shows money: the office login's Today model has
// none (today2_lib.php scrubs it before it reaches the page).
(function () {
  'use strict';
  var A = null, D = null, H = null, menuEl = null, menuFor = null, toastEl = null, toastT = 0, reloadT = 0, busy = {}, handled = {}, trayOpen = false;
  var MORE = { more: '<circle cx="5.5" cy="12" r="1.4" fill="currentColor" stroke="none"></circle><circle cx="12" cy="12" r="1.4" fill="currentColor" stroke="none"></circle><circle cx="18.5" cy="12" r="1.4" fill="currentColor" stroke="none"></circle>',
    inbox: '<path d="M4 13l2.2-7.2A1.5 1.5 0 0 1 7.6 4.8h8.8a1.5 1.5 0 0 1 1.4 1L20 13"></path><path d="M4 13v5.5A1.5 1.5 0 0 0 5.5 20h13a1.5 1.5 0 0 0 1.5-1.5V13h-5l-1.5 2.5h-3L9 13z"></path>',
    undo: '<path d="M9 14L4 9l5-5"></path><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"></path>',
    back: '<path d="M19 12H5M11 6l-6 6 6 6"></path>', swap: '<path d="M4 8h15M15 4l4 4-4 4"></path><path d="M20 16H5M9 12l-4 4 4 4"></path>',
    del: '<circle cx="12" cy="12" r="8.5"></circle><path d="M9 9l6 6M15 9l-6 6"></path>', tag: '<path d="M3.5 12.5V4.5h8l9 9-8 8z"></path><circle cx="8" cy="9" r="1.4"></circle>',
    note: '<path d="M6 3h9l4 4v14H6z"></path><path d="M14 3v5h5M9 13h7M9 17h5"></path>' };
  window.HO1 = { init: init, after: after };

  function ico(n, s, w) { if (MORE[n]) return '<svg class="td2-i" width="' + (s || 20) + '" height="' + (s || 20) + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="' + (w || 1.8) + '" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + MORE[n] + '</svg>'; return A.ico(n, s, w); }
  function esc(s) { return A.esc(s); }
  function tico(fam, n, size, isz) { if (!MORE[n]) return A.tico(fam, n, size, isz); return '<span class="td2-ti td2-f-' + esc(fam || 'paper') + '" style="width:' + size + 'px;height:' + size + 'px">' + ico(n, isz || Math.round(size * 0.52)) + '</span>'; }
  function person(id) { return (H.people || []).filter(function (p) { return p.id === id; })[0] || null; }
  function me() { return (H.people || []).filter(function (p) { return p.me; })[0] || null; }
  function office() { return (H.people || []).filter(function (p) { return !p.me && p.role !== 'owner'; }); }
  function firstOf(id) { var p = person(id); return p ? p.first : (id === H.ownerId ? H.boss : ''); }
  function tagName(k) { var t = (H.tags || []).filter(function (x) { return x.key === k; })[0]; return t ? t.name : k; }
  function tagChips(tags) { return (tags || []).map(function (k) { return '<span class="td2-chip td2-c-plain ho1-tag">' + esc(tagName(k)) + '</span>'; }).join(''); }
  function clock(at) { if (!at) return ''; var p = at.split(':'), h = +p[0], m = p[1]; var ap = h < 12 ? 'am' : 'pm'; h = h % 12 || 12; return h + (m === '00' ? '' : ':' + m) + ' ' + ap; }
  function post(data) { data.ho1_from = 'today'; return A.post(D.todosEndpoint || 'todos.php', data); }   // ho1_from: the server knows the words came from a Today
  function reload(ms) {
    clearTimeout(reloadT);
    reloadT = setTimeout(function again() {
      var undoUp = toastEl && !toastEl.hidden && say.undo;
      if (document.querySelector('.td2-sheetwrap') || menuEl || undoUp) { reloadT = setTimeout(again, 1500); return; }   // wait: never under a sheet, a menu or an Undo
      window.location.reload();
    }, ms || 700);
  }
  function undoNow(steps) {   // run each post in turn; say so if one fails; then reload so every list is right
    var i = 0;
    (function next() {
      if (i >= steps.length) { reload(150); return; }
      post(steps[i++]).then(function (r) { if (!r.ok) { say('Undo did not work: ' + (r.error || 'try again.'), null, true); return; } next(); });
    })();
  }

  function init(api) {
    A = api; D = api.D; H = D && D.ho1; if (!H) return;
    document.body.classList.add('ho1-on');
    document.addEventListener('click', onClick);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && menuEl) { closeMenu(true); e.stopPropagation(); } }, true);
    window.addEventListener('resize', function () { if (menuEl) closeMenu(); });
    if (window.MutationObserver) new MutationObserver(function () { decorate(); }).observe(document.body, { childList: true, subtree: true });
    after();
  }
  function after() { if (!H) return; tray(); decorate(); }

  // ---------------------------------------------------------------- the tray: To hand out (Winston's own Today)
  function trayLeft() { return (H.tray || []).filter(function (e) { return !handled[e.key]; }); }
  function giveBtns(e) {
    var ppl = [me()].concat(office()).filter(Boolean).slice(0, 4);
    return '<div class="ho1-give" role="group" aria-label="Give it to">' + ppl.map(function (p) {
      var isMe = p.me, sug = e.suggest === p.id;
      return '<button type="button" class="ho1-pbtn' + (sug ? ' ho1-sug' : '') + '" data-ho="give" data-key="' + esc(e.key) + '" data-who="' + esc(p.id) + '" aria-label="' + esc((isMe ? 'Keep it: ' : 'Give to ' + p.first + ': ') + e.title) + '">' +
        '<span class="ho1-av ho1-av-' + (p.role === 'owner' ? 'w' : 'c') + '" aria-hidden="true">' + esc((p.first || '?').charAt(0).toUpperCase()) + '</span>' + esc(isMe ? 'Me' : p.first) + '</button>';
    }).join('') + '</div>';
  }
  function trayRow(e) {
    var fam = e.back ? 'people' : (e.kind === 'sug' ? 'money' : 'date'), icon = e.back ? 'back' : (e.kind === 'sug' ? 'spark' : ((e.tags || []).indexOf('call') > -1 ? 'phone' : 'check'));
    var bits = [];
    if (e.job) bits.push('<b class="td2-job">' + esc(e.job) + '</b>');
    if (e.back) bits.push('<span class="ho1-backtxt">' + esc(e.back.by) + (e.back.code === 'added' ? ' added this for you' : ' sent it back: ' + esc(e.back.reason)) + (e.back.note ? '. "' + esc(e.back.note) + '"' : '') + '</span>');
    else if (e.src) bits.push(esc(e.src));
    if (e.why) bits.push(esc(e.why));
    var chips = (e.back ? '<span class="td2-chip td2-c-people">' + ico('back', 15, 2) + 'From ' + esc(e.back.by) + '</span>' : '') + tagChips(e.tags) +
      (e.when ? '<span class="td2-chip td2-c-' + (e.late ? 'late' : 'date') + '">' + esc(e.when) + '</span>' : '');
    var sug = e.suggest ? '<div class="ho1-sugtxt">Claude suggests <b>' + esc(e.suggest === (me() || {}).id ? 'you' : firstOf(e.suggest)) + '</b></div>' : '';
    var tools = e.kind === 'todo'
      ? '<button type="button" class="td2-btn td2-sq" data-ho="open" data-key="' + esc(e.key) + '" title="Open and change it" aria-label="Open and change it: ' + esc(e.title) + '">' + ico('pen', 18) + '</button>' +
        '<button type="button" class="td2-btn td2-sq" data-ho="menu" data-key="' + esc(e.key) + '" title="More" aria-label="More for: ' + esc(e.title) + '" aria-haspopup="menu">' + ico('more', 18) + '</button>'
      : '<button type="button" class="td2-btn td2-sq" data-ho="dismiss" data-key="' + esc(e.key) + '" title="No thanks" aria-label="No thanks: ' + esc(e.title) + '">' + ico('x', 18, 2) + '</button>';
    return '<li class="ho1-row" data-key="' + esc(e.key) + '">' + tico(fam, icon, 40, 20) + '<div class="ho1-rb"><div class="td2-lit"><b>' + esc(e.title) + '</b>' + chips + '</div>' +
      '<div class="td2-lis">' + bits.join(' <span class="td2-dot">·</span> ') + '</div></div><div class="ho1-ra">' + sug + '<div class="ho1-rab">' + giveBtns(e) + tools + '</div></div></li>';
  }
  function trayHtml() {
    var left = trayLeft(); if (!left.length) return '';
    var max = A.isPhone() ? 3 : 6, show = trayOpen ? left : left.slice(0, max), more = left.length - show.length;
    var picks = left.filter(function (e) { return e.suggest; }).length;
    var who = office().map(function (p) { return p.first; })[0] || 'the office';
    return '<section class="td2-card ho1-tray" aria-label="To hand out" data-ho1-tray="1"><div class="ho1-th">' + tico('people', 'inbox', 44, 24) +
      '<div class="ho1-tht"><h2>To hand out <span class="td2-chip td2-c-new">' + left.length + ' new</span></h2><p class="td2-small">New to-dos stop here first. Keep each one, or give it to ' + esc(who) + '.</p></div>' +
      (picks > 1 ? '<button type="button" class="td2-btn td2-ghost" data-ho="picks">' + A.ico('spark', 18) + '<span>Give Claude\'s picks</span></button>' : '') + '</div>' +
      '<ul class="ho1-ul">' + show.map(trayRow).join('') + '</ul>' +
      (more > 0 ? '<button type="button" class="td2-link ho1-more" data-ho="traymore">' + A.ico('down', 18) + '<span>' + more + ' more to hand out</span></button>' : '') + '</section>';
  }
  function tray() {
    var old = A.root.querySelector('[data-ho1-tray]'); if (old) old.remove();
    var oldF = A.root.querySelector('.ho1-focusbar'); if (oldF) oldF.remove();
    if (!H.viewerOwner || H.viewing || A.S.edit) return;
    var left = trayLeft(); if (!left.length) return;
    if (A.S.focus) {
      var f = A.root.querySelector('.td2-focus .td2-3top');
      if (f) f.insertAdjacentHTML('afterend', '<div class="ho1-focusbar">' + tico('people', 'inbox', 36, 20) + '<b>' + left.length + ' new to hand out</b><button type="button" class="td2-btn td2-ghost" data-do="focus">Hand them out</button></div>');
      return;
    }
    var y3 = A.root.querySelector('.td2-your3'); if (!y3) return;
    y3.insertAdjacentHTML('beforebegin', trayHtml());
  }
  function entry(key) { return (H.tray || []).filter(function (e) { return e.key === key; })[0] || null; }

  // ---------------------------------------------------------------- every to-do row and the Now card get the buttons
  function sq(ho, id, icon, label, extra) { return '<button type="button" class="td2-btn td2-sq ho1-x" data-ho="' + ho + '" data-id="' + esc(id) + '" title="' + esc(label) + '" aria-label="' + esc(label) + '"' + (extra || '') + '>' + ico(icon, 18, ho === 'done' ? 2.2 : 1.8) + '</button>'; }
  function decorate() {
    if (!H) return;
    var rows = document.querySelectorAll('.td2-li[data-id]:not([data-ho1])');
    for (var i = 0; i < rows.length; i++) {
      var li = rows[i]; li.setAttribute('data-ho1', '1');
      var id = li.getAttribute('data-id'), it = A.item(id); if (!it || !it.ho) continue;
      var lit = li.querySelector('.td2-lit'), lia = li.querySelector('.td2-lia');
      if (lit) lit.insertAdjacentHTML('beforeend', (!H.viewerOwner && it.ho.fromBoss ? '<span class="td2-chip td2-c-people">From ' + esc(H.boss) + '</span>' : '') + tagChips(it.ho.tags));
      if (!lia) continue;
      var h = '';
      if (!lia.querySelector('[data-do="done"]')) h += sq('done', id, 'check', 'Done: ' + it.title);
      h += sq('open', id, 'pen', 'Open and change it: ' + it.title) + sq('menu', id, 'more', 'More for: ' + it.title, ' aria-haspopup="menu"');
      lia.insertAdjacentHTML('beforeend', h);
    }
    var now = A.root.querySelector('.td2-now:not([data-ho1])');
    if (now) {
      now.setAttribute('data-ho1', '1');
      var cid = A.cur(), cit = cid && A.item(cid);
      if (cit && cit.ho) {
        var acts = now.querySelector('.td2-acts'), k = now.querySelector('.td2-k-now');
        if (k) k.insertAdjacentHTML('beforeend', (!H.viewerOwner && cit.ho.fromBoss ? '<span class="td2-chip td2-c-people">From ' + esc(H.boss) + '</span>' : '') + tagChips(cit.ho.tags));
        if (acts) {
          var b = '';
          if (!acts.querySelector('[data-do="done"]')) b += '<button type="button" class="td2-btn td2-ghost ho1-x" data-ho="done" data-id="' + esc(cid) + '">' + ico('check', 18) + '<span>Done</span></button>';
          b += sq('open', cid, 'pen', 'Open and change it: ' + cit.title) + sq('menu', cid, 'more', 'More for: ' + cit.title, ' aria-haspopup="menu"');
          acts.insertAdjacentHTML('beforeend', b);
        }
      }
    }
  }

  // a to-do, from a row (S.items) or from the tray
  function rec(el) {
    var key = el.getAttribute('data-key');
    if (key) { var e = entry(key); return e && e.ho ? { tray: e, id: null, ho: e.ho, title: e.title } : null; }
    var id = el.getAttribute('data-id'), it = id && A.item(id);
    return it && it.ho ? { tray: null, id: id, ho: it.ho, title: it.title, mine: /^todo:/.test(id) } : null;
  }
  // after a change: leave this Today (or the tray), or reload so every list is right
  function gone(r) { if (r.tray) { handled[r.tray.key] = true; tray(); } else if (r.id) A.finish(r.id, false); }

  // ---------------------------------------------------------------- the toast with Undo
  function say(msg, undo, bad) {
    if (!toastEl) { toastEl = document.createElement('div'); toastEl.className = 'ho1-toast'; toastEl.setAttribute('role', 'status'); toastEl.setAttribute('aria-live', 'polite'); document.body.appendChild(toastEl); }
    toastEl.className = 'ho1-toast' + (bad ? ' ho1-toast-bad' : '');
    toastEl.innerHTML = ico(bad ? 'x' : 'check', 18, 2.2) + '<span>' + esc(msg) + '</span>' + (undo ? '<button type="button" data-ho="undo">' + ico('undo', 18, 2) + '<span>Undo</span></button>' : '');
    toastEl.hidden = false; say.undo = undo || null;
    clearTimeout(toastT); toastT = setTimeout(function () { toastEl.hidden = true; say.undo = null; }, undo ? 8000 : (bad ? 9000 : 5000));
  }

  // ---------------------------------------------------------------- the three-dot menu
  function closeMenu(back) { if (!menuEl) return; menuEl.remove(); menuEl = null; if (back && menuFor && document.body.contains(menuFor)) menuFor.focus(); menuFor = null; }
  function menuItems(r) {
    var h = r.ho, out = [], m = me();
    out.push(['open', 'pen', 'Open and change it']);
    out.push(['note', 'note', 'Add a note']);
    if (h.due !== H.days.tomorrow) out.push(['tomorrow', 'cal', 'Move to tomorrow']);
    out.push(['time', 'clock', h.at ? 'Change the time' : 'Set a time']);
    if (H.viewerOwner) {
      if (r.tray) { /* the give buttons are on the row */ }
      else if (h.who && m && h.who !== m.id && h.who !== H.ownerId) out.push(['give:' + (m ? m.id : H.ownerId), 'swap', 'Move to my list']);
      office().forEach(function (p) { if (!r.tray && h.who !== p.id) out.push(['give:' + p.id, 'swap', 'Give to ' + p.first]); });
    }
    if (h.canSendBack) out.push(['sendback', 'back', 'Send it back to ' + H.boss]);
    if (h.canDelete) out.push(['-']), out.push(['delete', 'del', 'Delete', 'red']);
    return out;
  }
  function openMenu(btn, r) {
    closeMenu();
    var items = menuItems(r);
    menuEl = document.createElement('div'); menuEl.className = 'ho1-menu'; menuEl.setAttribute('role', 'menu'); menuEl.setAttribute('aria-label', 'More for: ' + r.title);
    menuEl.innerHTML = items.map(function (x) { return x[0] === '-' ? '<div class="ho1-sep" role="separator"></div>' : '<button type="button" role="menuitem" class="ho1-mi' + (x[3] === 'red' ? ' ho1-red' : '') + '" data-ho="m" data-a="' + esc(x[0]) + '">' + ico(x[1], 18, 2) + '<span>' + esc(x[2]) + '</span></button>'; }).join('');
    document.body.appendChild(menuEl); menuFor = btn; menuEl._r = r;
    var b = btn.getBoundingClientRect(), mw = menuEl.offsetWidth, mh = menuEl.offsetHeight;
    var left = Math.max(8, Math.min(window.innerWidth - mw - 8, b.right - mw)), top = b.bottom + 6;
    if (top + mh > window.innerHeight - 8 && b.top - mh - 6 > 8) top = b.top - mh - 6;
    menuEl.style.left = (left + window.scrollX) + 'px'; menuEl.style.top = (top + window.scrollY) + 'px';
    var f = menuEl.querySelector('button'); if (f) f.focus();
    menuEl.addEventListener('keydown', function (e) {
      var bs = [].slice.call(menuEl.querySelectorAll('button')), i = bs.indexOf(document.activeElement);
      if (e.key === 'ArrowDown') { e.preventDefault(); bs[(i + 1) % bs.length].focus(); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); bs[(i - 1 + bs.length) % bs.length].focus(); }
      else if (e.key === 'Tab') closeMenu();
    });
  }

  // ---------------------------------------------------------------- actions
  function act(r, a, btn) {
    var h = r.ho, k = h.tid; if (busy[k]) return;
    if (a === 'open') return sheetFor(r, '');
    if (a === 'note') return sheetFor(r, 'note');
    if (a === 'time') return sheetFor(r, 'time');
    if (a === 'sendback') return backSheet(r);
    var run = function (data, okMsg, undo, after2) {
      busy[k] = true; if (btn) btn.disabled = true;
      post(data).then(function (res) {
        busy[k] = false; if (btn) btn.disabled = false;
        if (!res.ok) { say(res.error || 'That did not save.', null, true); return; }
        if (after2) after2(res); say(okMsg, undo ? function () { undo(res); } : null);
      });
    };
    var inTray = !!r.tray;
    if (a === 'done') return run({ act: 'done', id: k }, 'Done: ' + r.title, function (res) {
      var steps = [{ act: 'undone', id: k }];   // a repeating one made its next copy: the server takes that away again on undone
      if (inTray) steps.push({ act: 'update', id: k, handout: '1' });
      undoNow(steps);
    }, function () { if (r.id) A.finish(r.id, /^todo:/.test(r.id) && !H.viewing); else gone(r); });
    if (a === 'delete') return run({ act: 'trash', id: k }, 'Deleted: ' + r.title, function () { undoNow([{ act: 'restore', id: k }]); }, function () { gone(r); });
    if (a === 'tomorrow') { var was = h.due; return run({ act: 'update', id: k, due: H.days.tomorrow }, 'Moved to tomorrow: ' + r.title, function () { undoNow([{ act: 'update', id: k, due: was }]); }, function () { if (r.id) gone(r); else reload(900); }); }
    if (a.indexOf('give:') === 0) {
      var to = a.slice(5), whoWas = h.who, isMeTo = to === (me() || {}).id;
      return run({ act: 'update', id: k, who: to, handout: '0' }, (isMeTo ? 'Moved to your list: ' : 'Given to ' + firstOf(to) + ': ') + r.title,
        function () { undoNow([inTray ? { act: 'update', id: k, handout: '1' } : { act: 'update', id: k, who: whoWas || (me() || {}).id || H.ownerId, handout: '0' }]); },
        function () {
          var here = H.viewing ? H.forId : (me() || {}).id, office0 = r.id && /^otodo:/.test(r.id);   // otodo: a row in the Celine tile on Winston's Today
          if (office0 || to !== here) gone(r);
          if (isMeTo || office0) reload(4500);   // it lands on another list on this page: reload so the lists are right
        });
    }
  }
  function give(e, who, btn) {
    if (busy[e.key]) return; busy[e.key] = true;
    [].slice.call(document.querySelectorAll('.ho1-row[data-key="' + e.key.replace(/"/g, '') + '"] button')).forEach(function (b) { b.disabled = true; });
    var isMe = who === (me() || {}).id;
    var data = e.kind === 'sug' ? { act: 'sug_accept', id: e.sid, who: who } : { act: 'update', id: e.tid, who: who, handout: '0' };
    post(data).then(function (r) {
      busy[e.key] = false;
      if (!r.ok) { say(r.error || 'That did not save.', null, true); tray(); return; }
      handled[e.key] = true; tray();
      var tid = e.kind === 'sug' ? (r.todo && r.todo.id) : e.tid;
      say((isMe ? 'Kept for you: ' : 'Given to ' + firstOf(who) + ': ') + e.title, tid ? function () { undoNow([{ act: 'update', id: tid, handout: '1' }]); } : null);
      if (isMe) reload(4500);
    });
  }

  // ---------------------------------------------------------------- the sheet: any to-do, opened
  function pill(name, val, label, on, type) { return '<label class="ho1-pill"><input type="' + (type || 'radio') + '" name="' + name + '" value="' + esc(val) + '"' + (on ? ' checked' : '') + '><span>' + label + '</span></label>'; }
  function notesHtml(h) {
    return (h.notes || []).map(function (n) {
      var w = n.who && n.who.toLowerCase() === String(H.boss).toLowerCase() ? 'w' : 'c';
      return '<li><span class="ho1-av ho1-av-' + w + '" aria-hidden="true">' + esc((n.who || '?').charAt(0).toUpperCase()) + '</span><div><div class="td2-small"><b>' + esc(n.who) + '</b> · ' + esc(n.when) + '</div><div>' + esc(n.text) + '</div></div></li>';
    }).join('') + (h.moreNotes ? '<li class="td2-small">Older and longer notes are on the job\'s To-dos page.</li>' : '') || '<li class="td2-small">No notes yet.</li>';
  }
  function sheetFor(r, focusOn) {
    closeMenu();
    var h = r.ho, owner = H.viewerOwner, d = H.days;
    var whoRow = '';
    if (owner && !h.wait) {
      var ppl = [me()].concat(office()).filter(Boolean);
      whoRow = '<fieldset class="ho1-fs"><legend>Who has it</legend><div class="ho1-pills">' + (r.tray ? pill('who', '', 'Still to hand out', !h.who) : '') + ppl.map(function (p) { return pill('who', p.id, '<span class="ho1-av ho1-av-' + (p.role === 'owner' ? 'w' : 'c') + '" aria-hidden="true">' + esc(p.first.charAt(0).toUpperCase()) + '</span>' + esc(p.me ? 'Me' : p.first), h.who === p.id || (!h.who && !r.tray && p.me)); }).join('') + '</div></fieldset>';
    }
    var dayOn = function (v) { return h.due === v; };
    var other = h.due && [d.today, d.tomorrow, d.nextMon].indexOf(h.due) < 0;
    var when = '<fieldset class="ho1-fs"><legend>When</legend><div class="ho1-pills">' + pill('day', d.today, 'Today', dayOn(d.today)) + pill('day', d.tomorrow, 'Tomorrow', dayOn(d.tomorrow)) + pill('day', d.nextMon, esc(d.nextMonLabel), dayOn(d.nextMon)) +
      pill('day', 'pick', 'Pick a day', other) + pill('day', '', 'No date', !h.due) + '</div><input type="date" name="due" class="ho1-in" value="' + esc(h.due) + '" aria-label="The day"' + (other ? '' : ' hidden') + '>' +
      '<div class="ho1-pills ho1-mt8">' + pill('tm', '', 'Any time', !h.at) + ['09:00', '10:00', '14:00'].map(function (t) { return pill('tm', t, clock(t), h.at === t); }).join('') + pill('tm', 'pick', 'Pick a time', h.at && ['09:00', '10:00', '14:00'].indexOf(h.at) < 0) +
      '</div><input type="time" name="at" class="ho1-in" step="900" value="' + esc(h.at) + '" aria-label="The time"' + (h.at && ['09:00', '10:00', '14:00'].indexOf(h.at) < 0 ? '' : ' hidden') + '></fieldset>';
    var tags = '<fieldset class="ho1-fs"><legend>Tags</legend><div class="ho1-pills">' + (H.tags || []).map(function (t) { return pill('tag', t.key, esc(t.name), (h.tags || []).indexOf(t.key) > -1, 'checkbox'); }).join('') + '</div></fieldset>';
    var jobs = '<option value="">' + (owner ? 'No job' : 'Pick a job') + '</option>' + (D.jobs || []).map(function (j) { return '<option value="' + esc(j.slug) + '"' + (j.slug === h.job ? ' selected' : '') + '>' + esc(j.name) + '</option>'; }).join('');
    if (h.job && !(D.jobs || []).some(function (j) { return j.slug === h.job; })) jobs += '<option value="' + esc(h.job) + '" selected>' + esc(h.jobName || h.job) + '</option>';
    var jobRow = h.lead ? '<div class="td2-small ho1-mt8">On the lead: <b>' + esc(h.jobName || 'Lead') + '</b></div>' : '<label class="td2-fl">Job<select name="job">' + jobs + '</select></label>';
    var rep = '<label class="td2-fl">Repeat<select name="repeat">' + (H.repeat || []).map(function (x) { return '<option value="' + esc(x.key) + '"' + (x.key === h.repeat ? ' selected' : '') + '>' + esc(x.name) + '</option>'; }).join('') + '</select></label>';
    var hist = [h.made && /^Added by /.test(h.src || '') ? '' : h.src, h.made ? 'Added by ' + h.made : '', h.given ? 'Given to ' + (h.whoFirst || 'them') + ' by ' + h.given + (h.givenWhen ? ', ' + h.givenWhen : '') : '', h.back ? (h.back.by + (h.back.code === 'added' ? ' added it for ' + H.boss : ' sent it back') + (h.back.when ? ', ' + h.back.when : '')) : ''].filter(Boolean).join(' · ');
    var foot = '<p class="td2-sherr" role="alert" hidden></p><div class="ho1-foot"><button type="submit" class="td2-btn td2-primary">' + A.ico('check', 18, 2.2) + '<span>Save</span></button>' +
      '<button type="button" class="td2-btn td2-ghost" data-ho="sdone">' + A.ico('check', 18) + '<span>Mark done</span></button><span class="ho1-grow"></span>' +
      (h.canSendBack ? '<button type="button" class="td2-btn td2-ghost" data-ho="sback">' + ico('back', 18, 2) + '<span>Send back</span></button>' : '') +
      (h.canDelete ? '<button type="button" class="td2-btn ho1-delbtn" data-ho="sdel">' + ico('del', 18, 2) + '<span>Delete</span></button>' : '') + '</div>';
    var s = A.sheet('<div class="ho1-sheet"><div class="td2-shh">' + tico((h.tags || []).indexOf('call') > -1 ? 'people' : 'paper', (h.tags || []).indexOf('call') > -1 ? 'phone' : 'check', 48, 24) + '<div><div class="td2-k">To-do' + (h.jobName ? ' · ' + esc(h.jobName) : '') + '</div><h2>' + esc(r.title) + '</h2></div></div>' +
      '<form class="ho1-form"><label class="td2-fl">What needs doing<input type="text" name="title" maxlength="200" required value="' + esc(h.title) + '"' + (h.titleLocked ? ' readonly aria-describedby="ho1-tl"' : '') + '></label>' +
      (h.titleLocked ? '<p class="td2-small ho1-hint" id="ho1-tl">This one has an amount you can\'t see here, so ' + esc(H.boss) + ' changes the words. Add a note instead.</p>' : '') + whoRow + when + tags +
      '<div class="td2-two">' + jobRow + rep + '</div>' +
      '<fieldset class="ho1-fs"><legend>Notes' + (h.nNotes ? ' (' + h.nNotes + ')' : '') + '</legend><ul class="ho1-notes">' + notesHtml(h) + '</ul><div class="ho1-noteadd"><textarea name="ntext" rows="2" maxlength="4000" aria-label="Add a note" placeholder="Add a note"></textarea><button type="button" class="td2-btn td2-ghost" data-ho="nadd">Add note</button></div></fieldset>' +
      (hist ? '<p class="td2-small ho1-hist">' + A.ico('clock', 16) + '<span>' + esc(hist) + '</span></p>' : '') + foot + '</form></div>', function (f) { save(r, f, s); });
    s.classList.add('ho1-wide'); s._r = r;
    var f = s.querySelector('form');
    // the day and time pills fill the date and time boxes
    f.addEventListener('change', function (e) {
      var t = e.target;
      if (t.name === 'day') { var din = f.elements.due; if (t.value === 'pick') { din.hidden = false; din.focus(); } else { din.hidden = true; din.value = t.value; }
        if (t.value === '') { var any = f.querySelector('input[name=tm][value=""]'); if (any) any.checked = true; f.elements.at.value = ''; f.elements.at.hidden = true; } }   // no day: no time either
      if (t.name === 'tm') { var tin = f.elements.at; if (t.value === 'pick') { tin.hidden = false; tin.focus(); } else { tin.hidden = true; tin.value = t.value; } }
    });
    if (focusOn === 'note') { var ta = f.elements.ntext; if (ta) { ta.focus(); ta.scrollIntoView({ block: 'center' }); } }
    if (focusOn === 'time') { var tp = f.querySelector('input[name=tm]:checked') || f.querySelector('input[name=tm]'); if (tp) { tp.focus(); tp.scrollIntoView({ block: 'center' }); } }
  }
  function err(s, m) { var e = s.querySelector('.td2-sherr'); if (e) { e.textContent = m || ''; e.hidden = !m; } }
  function save(r, f, s) {
    var h = r.ho, typed = f.elements.title.value.trim(), data = { act: 'update', id: h.tid, due: f.elements.due.value, at: f.elements.at.value, repeat: f.elements.repeat ? f.elements.repeat.value : h.repeat };
    if (typed !== '' && typed !== String(h.title).trim()) data.title = typed;   // only when changed: an office Today shows titles with amounts taken out
    if (data.at && !data.due) data.due = H.days.today;   // a time needs a day: today
    data.tags = [].slice.call(f.querySelectorAll('input[name=tag]:checked')).map(function (x) { return x.value; }).join(',');
    if (f.elements.job && f.elements.job.value !== h.job) data.job = f.elements.job.value;
    var w = f.querySelector('input[name=who]:checked');
    if (H.viewerOwner && w && w.value !== h.who) { if (w.value === '') data.handout = '1'; else { data.who = w.value; data.handout = '0'; } }
    if (data.repeat && !data.due) { err(s, 'A to-do that repeats needs a day.'); return; }
    var sb = s.querySelector('button[type=submit]'); sb.disabled = true;
    post(data).then(function (res) {
      sb.disabled = false;
      if (!res.ok) { err(s, res.error || 'That did not save.'); return; }
      A.closeSheet(); say('Saved: ' + (data.title || r.title)); reload(900);
    });
  }
  function picksSheet() {
    var list = trayLeft().filter(function (x) { return x.suggest; }), per = {};
    list.forEach(function (x) { per[x.suggest] = (per[x.suggest] || 0) + 1; });
    var lines = Object.keys(per).map(function (id) { var isMe = id === (me() || {}).id; return '<li><b>' + per[id] + '</b> ' + (isMe ? 'kept for you' : 'to ' + esc(firstOf(id))) + '</li>'; }).join('');
    A.sheet('<div class="ho1-sheet"><div class="td2-shh">' + tico('people', 'inbox', 48, 24) + '<div><h2>Give Claude\'s picks</h2><p class="td2-small">' + list.length + ' to hand out the way Claude suggests.</p></div></div>' +
      '<ul class="ho1-plist">' + lines + '</ul><p class="td2-small">Each person gets one email listing theirs. You can undo this right after.</p>' +
      '<div class="td2-two td2-shb"><button type="button" class="td2-btn td2-primary" data-ho="picksgo">' + A.ico('check', 18, 2.2) + '<span>Hand them out</span></button><button type="button" class="td2-btn td2-ghost" data-close="1">Cancel</button></div></div>');
  }
  function backSheet(r) {
    closeMenu();
    var s = A.sheet('<div class="ho1-sheet"><div class="td2-shh">' + tico('people', 'back', 48, 24) + '<div><h2>Send it back to ' + esc(H.boss) + '</h2><p class="td2-small">' + esc(r.title) + '</p></div></div>' +
      '<form><fieldset class="ho1-fs"><legend>Why?</legend><div class="ho1-pills">' + (H.reasons || []).map(function (x, i) { return pill('reason', x.key, esc(x.name), i === 0); }).join('') + '</div></fieldset>' +
      '<label class="td2-fl">A note for ' + esc(H.boss) + ' (if you like)<textarea name="text" rows="3" maxlength="600"></textarea></label>' +
      '<p class="td2-small">It goes back to his To hand out with your note.</p>' +
      '<p class="td2-sherr" role="alert" hidden></p><div class="td2-two td2-shb"><button type="submit" class="td2-btn td2-primary">' + ico('back', 18, 2) + '<span>Send it back</span></button><button type="button" class="td2-btn td2-ghost" data-close="1">Cancel</button></div></form></div>', function (f) {
      var rs = f.querySelector('input[name=reason]:checked'), sb = f.querySelector('button[type=submit]'); sb.disabled = true;
      post({ act: 'sendback', id: r.ho.tid, reason: rs ? rs.value : 'other', text: f.elements.text.value }).then(function (res) {
        sb.disabled = false;
        if (!res.ok) { err(s, res.error || 'That did not save.'); return; }
        A.closeSheet(); gone(r); say('Sent back to ' + H.boss + ': ' + r.title);
      });
    });
  }

  // ---------------------------------------------------------------- clicks
  function onClick(e) {
    if (menuEl && !menuEl.contains(e.target) && !(menuFor && menuFor.contains(e.target))) closeMenu();
    var t = e.target.closest && e.target.closest('[data-ho]'); if (!t) return;
    var a = t.getAttribute('data-ho');
    if (a === 'undo') { var u = say.undo; say.undo = null; if (toastEl) toastEl.hidden = true; clearTimeout(reloadT); if (u) u(); return; }
    if (a === 'traymore') { trayOpen = true; tray(); return; }
    if (a === 'picks') { picksSheet(); return; }
    if (a === 'picksgo') {
      var list = trayLeft().filter(function (x) { return x.suggest; }); if (!list.length) { A.closeSheet(); return; }
      t.disabled = true;
      post({ act: 'handout_batch', items: JSON.stringify(list.map(function (x) { return { key: x.key, tid: x.tid || '', sid: x.sid || '', who: x.suggest }; })) }).then(function (r) {
        A.closeSheet();
        if (!r.ok) { say(r.error || 'That did not save.', null, true); return; }
        var done = r.done || []; done.forEach(function (d) { if (d.key) handled[d.key] = true; }); tray();
        say('Handed out ' + done.length + ' the way Claude suggested.', function () { undoNow(done.map(function (d) { return { act: 'update', id: d.tid, handout: '1' }; })); });
        reload(9000);
      });
      return;
    }
    if (a === 'give') { var e3 = entry(t.getAttribute('data-key')); if (e3) give(e3, t.getAttribute('data-who'), t); return; }
    if (a === 'dismiss') {
      var e4 = entry(t.getAttribute('data-key')); if (!e4) return; t.disabled = true;
      post({ act: 'sug_dismiss', id: e4.sid }).then(function (r) { if (!r.ok) { t.disabled = false; say(r.error || 'That did not save.', null, true); return; } handled[e4.key] = true; tray(); say('Let it go: ' + e4.title); });
      return;
    }
    if (a === 'menu') { var rm = rec(t); if (!rm) return; if (menuEl && menuFor === t) { closeMenu(true); return; } openMenu(t, rm); return; }
    if (a === 'm') { var r0 = menuEl && menuEl._r, a0 = t.getAttribute('data-a'), b0 = menuFor; closeMenu(); if (r0) act(r0, a0, null); if (b0 && document.body.contains(b0) && a0 !== 'open' && a0 !== 'note' && a0 !== 'time' && a0 !== 'sendback') b0.focus(); return; }
    if (a === 'open' || a === 'done') { var r1 = rec(t); if (r1) act(r1, a, t); return; }
    // inside the sheet
    var s = t.closest('.td2-sheet'), rs = s && s._r; if (!rs) return;
    if (a === 'nadd') {
      var ta = s.querySelector('textarea[name=ntext]'), txt = ta ? ta.value.trim() : ''; if (!txt) { if (ta) ta.focus(); return; }
      t.disabled = true;
      post({ act: 'note_add', id: rs.ho.tid, text: txt }).then(function (r) {
        t.disabled = false;
        if (!r.ok) { err(s, r.error || 'The note did not save.'); return; }
        // only the words just typed join the list (the reply is never drawn: an office Today shows no amounts)
        rs.ho.notes = (rs.ho.notes || []).concat([{ who: (me() || {}).first || (H.viewerOwner ? H.boss : ''), when: 'just now', text: txt }]).slice(-6); rs.ho.nNotes = (rs.ho.nNotes || 0) + 1;
        s.querySelector('.ho1-notes').innerHTML = notesHtml(rs.ho); ta.value = ''; ta.focus(); err(s, '');
      });
      return;
    }
    if (a === 'sdone') { A.closeSheet(); act(rs, 'done', null); return; }
    if (a === 'sdel') { A.closeSheet(); act(rs, 'delete', null); return; }
    if (a === 'sback') { A.closeSheet(); backSheet(rs); return; }
  }
})();
