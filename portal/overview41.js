/* Wallaby portal v4.1 - the job Overview's stage bar and "Do next" list.
   v4.2: a long list shows the 12 most urgent with "Show all N" (the other-stages section shows 6); the choice is
   remembered for the job until the tab is closed.
   v4.3: "Holds up permit". Rows carry a pale blue tag, the band says how many hold up the permit and the permit target,
   and "Mark what holds up the permit" puts a switch on every to-do and every line we wait on (Done to finish).
   Draws from window.WP_OV41 (prompts_lib.php). A tick goes to todos.php (the same call the To-dos page uses),
   Got it and Nudge go to overview41_act.php. Everything taken off the list has an Undo.
   Fails safe: if anything here goes wrong the plain list the server printed stays on the page.
   N1 (2026-10-07, Winston's Option 3): each to-do shows its newest note under it ("See all N notes" opens the rest), and
   the add box is one write box with a To-do / Note switch. Note mode: write it, say which to-do it is about (or the job
   in general, which goes to Activity), and optionally add the next step, ticking off the one it was about. Typing is
   kept while the list redraws. A long paste into a to-do is offered as its note, so the to-do gets a short name. */
(function () {
  'use strict';
  var C = window.WP_OV41; if (!C || !C.model) return;
  var M = C.model, S = { sel: 'all', gone: {}, nudged: {}, busy: false, toast: null, tm: null, adding: false, err: '', mark: false,
    mode: 'todo', about: '', openNotes: {}, draft: {}, mk: false, tick: true };   // N1
  var KEY = 'ov41-stage-' + C.slug, MKEY = 'ov41-more-' + C.slug, CAP = 12, CAP2 = 6;   // v4.2
  S.more = store(MKEY) === '1';
  var WKEY = 'ov41-mode-' + C.slug; S.mode = store(WKEY) === 'note' ? 'note' : 'todo';   // N1: the switch remembers its side
  var IC = {
    doc: '<path d="M6 3h9l4 4v14H6zM14 3v5h5M9 13h7M9 17h5"/>', card: '<rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18M7 15h4"/>',
    msg: '<path d="M4 5h16v11H9l-5 4z"/>', cal: '<rect x="4" y="5" width="16" height="15" rx="2"/><path d="M4 10h16M9 3v4M15 3v4"/>',
    list: '<path d="M9 6h11M9 12h11M9 18h11M4 6h1M4 12h1M4 18h1"/>', clock: '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
    home: '<path d="M4 11l8-6 8 6v9H4z"/><path d="M10 20v-5h4v5"/>', check: '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
    reply: '<path d="M6 4v8a3 3 0 0 0 3 3h10"/><path d="M15 11l4 4-4 4"/>'
  };
  function svg(k, cls) { return '<svg class="' + (cls || 'ov41-i') + '" viewBox="0 0 24 24" aria-hidden="true">' + (IC[k] || IC.doc) + '</svg>'; }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function store(k, v) { try { if (v === undefined) return sessionStorage.getItem(k); sessionStorage.setItem(k, v); } catch (e) { return null; } }
  function stage(name) { for (var i = 0; i < M.stages.length; i++) if (M.stages[i].name === name) return M.stages[i]; return null; }
  function todayYmd() { var d = new Date(); return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
  function iconFor(it) {
    if (it.kind === 'wait') return 'clock'; if (it.kind === 'client') return 'home';
    var k = it.key || '';
    if (k === 'payments') return 'card'; if (k === 'msgs' || k === 'notes' || k === 'update') return 'msg'; if (k === 'dates') return 'cal'; if (k === 'template') return 'list';
    return 'doc';
  }
  function open() { return M.items.filter(function (it) { return !S.gone[it.id]; }); }
  function gatesIn(name) { return open().filter(function (it) { return it.gate && (name === 'all' || it.stage === name); }).length; }   // v4.3
  function gateBand(name) {
    var g = gatesIn(name); if (!g) return '';
    return '<span class="ov41-chip c-gate">' + g + ' hold' + (g === 1 ? 's' : '') + ' up the permit</span>' + (M.permit && M.permit.label ? '<span class="ov41-muted">' + esc(M.permit.label) + '</span>' : '');
  }
  function stats(name) {
    var st = stage(name); if (!st) return null;
    var r = { name: st.name, total: st.total, done: st.done, open: st.open, late: st.late, now: st.now };
    M.items.forEach(function (it) { if (S.gone[it.id] && it.todoId && it.stage === name) { r.done++; r.open--; if (it.late) r.late--; } });
    r.open = Math.max(0, r.open); r.late = Math.max(0, r.late);
    return r;
  }
  function pickSel() {
    if (!M.hasStages) { S.sel = 'all'; return; }
    var s = store(KEY);
    S.sel = s === 'all' || (s && stage(s)) ? s : (M.current || 'all');
  }

  // ---------- the stage bar in the header ----------
  function paintStages() {
    var box = document.getElementById('ov41-stages'); if (!box) return;
    if (!M.hasStages) { box.innerHTML = ''; box.hidden = true; return; }
    box.hidden = false;
    var h = M.stages.map(function (s0) {
      var s = stats(s0.name), on = S.sel === s.name;
      var pct = s.total ? Math.round(s.done / s.total * 100) : 0, sub, sc = '';
      if (!s.total) sub = 'Nothing added yet';
      else if (!s.open) { sub = 'Done'; sc = ' ok'; }
      else { sub = (s.now ? 'Now · ' + s.open + ' left' : s.open + ' to do') + (s.late ? ', ' + s.late + ' late' : ''); if (s.late) sc = ' late'; else if (s.now) sc = ' now'; }
      return '<button type="button" class="ov41-st' + (on ? ' on' : '') + (s.now ? ' cur' : '') + '" data-stage="' + esc(s.name) + '" aria-pressed="' + on + '">'
        + '<span class="ov41-bar"><i style="width:' + pct + '%"></i></span><span class="ov41-sn">' + esc(s.name) + '</span><span class="ov41-ss' + sc + '">' + esc(sub) + '</span></button>';
    }).join('');
    h += '<button type="button" class="ov41-st all' + (S.sel === 'all' ? ' on' : '') + '" data-stage="all" aria-pressed="' + (S.sel === 'all') + '"><span class="ov41-sn">All stages</span><span class="ov41-ss">' + open().length + ' open</span></button>';
    box.innerHTML = h;
  }

  // ---------- one row ----------
  function row(it, showStage) {
    var lead = it.kind === 'todo'
      ? (S.mark ? '<span class="ov41-tick" aria-hidden="true">' + svg('check', 'ov41-ck') + '</span>' : '<button type="button" class="ov41-tick" data-a="tick" data-id="' + esc(it.id) + '" aria-label="Mark done: ' + esc(it.title) + '">' + svg('check', 'ov41-ck') + '</button>')
      : '<span class="ov41-ic k-' + esc(it.kind) + '">' + svg(iconFor(it)) + '</span>';
    var chips = (it.chip ? '<span class="ov41-chip c-' + esc(it.cls || 'plain') + '">' + esc(it.chip) + '</span>' : '')
      + (showStage && it.stage ? '<span class="ov41-chip c-plain">' + esc(it.stage) + '</span>' : '')
      + (S.nudged[it.id] ? '<span class="ov41-chip c-auto">Nudged today</span>' : '')
      + (it.gate && !S.mark ? '<span class="ov41-chip c-gate">Holds up permit</span>' : '');   // v4.3
    var acts = '';
    if (it.nudge) acts += '<a class="ov41-btn" href="' + esc(it.nudge.href) + '" data-a="nudge" data-id="' + esc(it.id) + '">' + esc(it.nudge.label) + '</a>';
    if (it.kind === 'wait' && (it.sched !== undefined || it.tickToo)) acts += '<button type="button" class="ov41-btn" data-a="got" data-id="' + esc(it.id) + '">Got it</button>';
    if (it.kind === 'client' && it.todoId) acts += '<button type="button" class="ov41-btn" data-a="tick" data-id="' + esc(it.id) + '">Mark done</button>';
    if (it.go) acts += '<a class="ov41-btn' + (it.go.primary ? ' p' : '') + '" href="' + esc(it.go.href) + '">' + esc(it.go.label) + '</a>';
    if (it.todoId && C.todos && !S.mark) acts += '<button type="button" class="ov41-quiet ov41-addnote" data-a="notefor" data-id="' + esc(it.id) + '" aria-label="Write a note about: ' + esc(it.title) + '">+ Note</button>';   // N1
    if (S.mark) acts = it.gk ? '<button type="button" class="ov41-gtg" data-a="gate" data-id="' + esc(it.id) + '" aria-pressed="' + !!it.gate + '">' + svg('check', 'ov41-gck') + 'Holds up permit</button>' : '';   // v4.3
    return '<div class="ov41-row' + (S.mark && !it.gk ? ' ov41-dim' : '') + '" data-row="' + esc(it.id) + '">' + lead
      + '<div class="ov41-t"><div class="ov41-h"><strong>' + esc(it.title) + '</strong>' + chips + '</div>' + (it.sub ? '<small>' + esc(it.sub) + '</small>' : '') + notesHtml(it) + '</div>'
      + (acts ? '<div class="ov41-acts">' + acts + '</div>' : '') + '</div>';
  }

  // ---------- N1: notes under a to-do ----------
  function clip(s, n) { s = String(s || '').replace(/\s+/g, ' ').trim(); return s.length > n ? s.slice(0, n - 1).replace(/\s+\S*$/, '') + '…' : s; }
  function lines(s) { return esc(s).replace(/\n/g, '<br>'); }
  function notesHtml(it) {
    var ns = it.notes || []; if (!ns.length || S.mark) return '';
    var last = ns[ns.length - 1], isOpen = !!S.openNotes[it.id], long = String(last.text || '').length > 160;
    if (!isOpen) {
      return '<div class="ov41-notes"><p class="ov41-note">' + svg('reply', 'ov41-ni') + '<span><b>' + esc(last.when || 'Note') + '</b> · ' + esc(clip(last.text, 160)) + '</span></p>'
        + ((it.nn || ns.length) > 1 || long ? '<button type="button" class="ov41-quiet sm" data-a="notes" data-id="' + esc(it.id) + '" aria-expanded="false">' + ((it.nn || ns.length) > 1 ? 'See all ' + (it.nn || ns.length) + ' notes' : 'Read it all') + '</button>' : '') + '</div>';
    }
    var h = '<div class="ov41-notes open">';
    if ((it.nn || 0) > ns.length) h += '<p class="ov41-muted">The ' + ns.length + ' newest of ' + it.nn + ' notes. All of them are on the To-dos page.</p>';
    ns.forEach(function (n) { h += '<div class="ov41-nfull"><span class="ov41-nm">' + esc(n.when || '') + (n.who ? ' · ' + esc(n.who) : '') + '</span><p>' + lines(n.text) + '</p></div>'; });
    return h + '<div class="ov41-nacts"><button type="button" class="ov41-quiet sm" data-a="notefor" data-id="' + esc(it.id) + '">Write a note about this</button>'
      + '<button type="button" class="ov41-quiet sm" data-a="notes" data-id="' + esc(it.id) + '" aria-expanded="true">Hide the notes</button></div></div>';
  }

  // ---------- N1: the write box, To-do / Note ----------
  function whoOptions(sel) {
    var who = '<option value="me"' + (sel === 'me' || !sel ? ' selected' : '') + '>Me</option>';
    (C.people || []).forEach(function (p) { if (p.id !== C.me) who += '<option value="p:' + esc(p.id) + '"' + (sel === 'p:' + p.id ? ' selected' : '') + '>' + esc(p.first) + '</option>'; });
    return who + '<option value="client"' + (sel === 'client' ? ' selected' : '') + '>The client</option><option value="other"' + (sel === 'other' ? ' selected' : '') + '>Someone else</option>';
  }
  function aboutList() { return open().filter(function (it) { return !!it.todoId; }); }
  function writeBox() {
    var D = S.draft, note = S.mode === 'note';
    var h = '<div class="ov41-write" id="ov41-write"><div class="ov41-sw" role="group" aria-label="What are you adding">'
      + '<button type="button" class="ov41-swb' + (!note ? ' on' : '') + '" data-a="mode" data-m="todo" aria-pressed="' + !note + '">To-do</button>'
      + '<button type="button" class="ov41-swb' + (note ? ' on' : '') + '" data-a="mode" data-m="note" aria-pressed="' + note + '">Note</button></div>';
    if (!note) {
      var st = '';
      if (M.hasStages) {
        var cur = D.stage || (S.sel !== 'all' ? S.sel : (M.current || ''));
        st = '<label class="ov41-f">Stage<select name="stage">' + M.stages.map(function (s) { return '<option' + (s.name === cur ? ' selected' : '') + '>' + esc(s.name) + '</option>'; }).join('') + '</select></label>';
      }
      var long = (D.title || '').length > 120 && !S.keepLong;
      h += '<form class="ov41-add" data-add>'
        + '<label class="ov41-f wide">Add a to-do<input type="text" name="title" placeholder="What needs doing" required value="' + esc(D.title || '') + '"></label>'
        + '<label class="ov41-f">Who<select name="who">' + whoOptions(D.who) + '</select></label>' + st
        + '<label class="ov41-f">By<input type="date" name="due" value="' + esc(D.due || '') + '"></label>'
        + '<button type="submit" class="ov41-btn p">Add</button>'
        + '<div class="ov41-hint" id="ov41-long"' + (long ? '' : ' hidden') + '><span>That is long for a to-do. Keep it as the note and give the to-do a short name?</span><button type="button" class="ov41-btn" data-a="mknote">Make it the note</button><button type="button" class="ov41-quiet" data-a="keeplong">Keep as is</button></div>'
        + '<label class="ov41-f full">First note <span class="ov41-muted">(optional)</span><textarea name="note" rows="2" placeholder="Anything worth remembering. Paste an email if you like.">' + esc(D.note || '') + '</textarea></label>'
        + '</form>';
    } else {
      var ab = aboutList(), about = S.about;
      if (about && !ab.some(function (it) { return it.todoId === about; })) about = '';
      h += '<form class="ov41-add ov41-noteform" data-note>'
        + '<label class="ov41-f full">Write a note<textarea name="text" rows="3" placeholder="What happened, what they said. Paste an email if you like." required>' + esc(D.text || '') + '</textarea></label>'
        + '<label class="ov41-f wide">About<select name="about"><option value=""' + (about ? '' : ' selected') + '>The job in general (goes to Activity)</option>'
        + ab.map(function (it) { return '<option value="' + esc(it.todoId) + '"' + (about === it.todoId ? ' selected' : '') + '>' + esc(clip(it.title, 70)) + (it.chip ? ' (' + esc(it.chip) + ')' : '') + '</option>'; }).join('') + '</select></label>'
        + '<button type="submit" class="ov41-btn p">Save note</button>'
        + '<label class="ov41-ck full"><input type="checkbox" name="mk" value="1"' + (S.mk ? ' checked' : '') + '> Also make a to-do from this</label>'
        + '<div class="ov41-next full"' + (S.mk ? '' : ' hidden') + '>'
        + '<label class="ov41-f wide">What needs doing next<input type="text" name="next_title" maxlength="200" placeholder="Call back" value="' + esc(D.next_title || '') + '"></label>'
        + '<label class="ov41-f">Who<select name="next_who">' + whoOptions(D.next_who) + '</select></label>'
        + '<label class="ov41-f">By<input type="date" name="next_due" value="' + esc(D.next_due || '') + '"></label>'
        + '<label class="ov41-ck full"' + (about ? '' : ' hidden') + ' data-tickrow><input type="checkbox" name="tick" value="1"' + (S.tick ? ' checked' : '') + '> and tick off the to-do this note is about</label>'
        + '</div></form>';
    }
    return h + (S.err ? '<p class="ov41-err" role="alert">' + esc(S.err) + '</p>' : '') + '</div>';
  }
  function focusBox(text) {
    var w = document.getElementById('ov41-write'); if (!w) return;
    var r = w.getBoundingClientRect(); if (r.top < 0 || r.bottom > window.innerHeight) w.scrollIntoView({ block: 'center' });
    var el = w.querySelector(text || S.mode === 'note' ? 'textarea[name="text"]' : 'input[name="title"]'); if (el) { try { el.focus({ preventScroll: true }); } catch (e) { el.focus(); } }
  }
  // keep what is typed, so a redraw (a tick, a toast) never loses it
  function onInput(e) {
    var el = e.target; if (!el || !el.name) return;
    var f = el.closest('form[data-add], form[data-note]'); if (!f || !f.closest('#ov41-do')) return;
    if (el.name === 'mk') { S.mk = el.checked; var nx = f.querySelector('.ov41-next'); if (nx) nx.hidden = !el.checked; if (el.checked) { var ni = f.querySelector('input[name="next_title"]'); if (ni) ni.focus(); } return; }
    if (el.name === 'tick') { S.tick = el.checked; return; }
    if (el.name === 'about') { S.about = el.value; var tr = f.querySelector('[data-tickrow]'); if (tr) tr.hidden = !el.value; return; }
    S.draft[el.name] = el.value;
    if (el.name === 'title' && !S.keepLong) { var hn = document.getElementById('ov41-long'); if (hn) hn.hidden = el.value.length <= 120; }
  }
  function saveNote(form) {
    var f = new FormData(form), text = String(f.get('text') || '').trim(), mk = !!f.get('mk');
    var nt = mk ? String(f.get('next_title') || '').trim() : '';
    if (!text && !nt) { var ta = form.querySelector('textarea'); if (ta) ta.focus(); return; }
    if (mk && !nt) { S.err = 'Say what needs doing next, or untick "Also make a to-do".'; paintList(); return; }
    var about = String(f.get('about') || ''), data = { act: 'note', job: C.slug, text: text, about: about };
    if (nt) {
      data.next_title = nt; data.next_due = String(f.get('next_due') || '');
      var w = String(f.get('next_who') || 'me'); data.next_who = w.indexOf('p:') === 0 ? w.slice(2) : w;
      if (about && f.get('tick')) data.tick = '1';
    }
    if (S.busy) return; S.busy = true;
    post(C.todosEndpoint, data).then(function (j) {
      S.busy = false;
      if (!j.ok) { S.err = j.error || 'Could not save the note. Try again.'; paintList(); return; }
      S.err = ''; S.draft.text = ''; S.draft.next_title = ''; S.draft.next_due = ''; S.mk = false;
      if (j.note && j.note.id) { S.openNotes['t:' + j.note.id] = false; S.about = ''; }
      toast(j.general ? 'Note saved on the job\'s Activity.' + (j.next ? ' Next step added.' : '') : (text ? 'Note saved' : 'Saved') + (j.ticked ? ', "' + clip(j.ticked.title, 40) + '" ticked off' : '') + (j.next ? ', next step added.' : '.'));
      refresh();
    }).catch(function () { S.busy = false; S.err = 'Could not save the note. Try again.'; paintList(); });
  }

  // ---------- the list ----------
  function paintList() {
    var box = document.getElementById('ov41-do'); if (!box) return;
    var all = open(), rows, also = [], title, band = '';
    if (!M.hasStages || S.sel === 'all') {
      rows = all;
      title = M.hasStages ? 'Every stage, most urgent first' : 'Do next on this job';
    } else {
      rows = all.filter(function (it) { return it.stage === S.sel; });
      also = all.filter(function (it) { return it.stage !== S.sel && (it.late || it.soon); });
      title = S.sel + ': do next';
      var s = stats(S.sel);
      if (s && s.total) band = '<div class="ov41-band"><span>' + s.done + ' of ' + s.total + ' done</span>' + (s.late ? '<span class="ov41-chip c-late">' + s.late + ' late</span>' : '') + gateBand(S.sel) + (s.now && !gatesIn(S.sel) ? '<span class="ov41-muted">The stage you are in now</span>' : '') + '</div>';
    }
    if (!band && gatesIn(S.sel === 'all' || !M.hasStages ? 'all' : S.sel)) band = '<div class="ov41-band">' + gateBand(S.sel === 'all' || !M.hasStages ? 'all' : S.sel) + '</div>';   // v4.3
    if (S.mark) band = '<div class="ov41-band ov41-markbar"><span>Switch on everything that has to be done before the permit can be issued.</span><button type="button" class="ov41-btn p" data-a="markdone">Done</button></div>';
    var h = '<h2 id="ov41-h">' + esc(title) + (rows.length ? ' <span class="ov41-n">· ' + rows.length + ' open</span>' : '') + '</h2>' + band;
    if (!rows.length) h += '<p class="ov41-empty">' + (M.hasStages && S.sel !== 'all' ? (stats(S.sel) && stats(S.sel).total ? 'Everything in ' + esc(S.sel) + ' is done.' : 'Nothing added to ' + esc(S.sel) + ' yet. Add the first to-do below.') : 'Nothing needs you on this job right now.') + '</p>';
    // v4.2: the most urgent come first, so a long list shows the top 12 and a quiet "Show all N"
    var cut = !S.more && !S.mark && rows.length > CAP + 2, shown = cut ? rows.slice(0, CAP) : rows;
    h += '<div class="ov41-list">' + shown.map(function (it) { return row(it, M.hasStages && S.sel === 'all'); }).join('') + '</div>';
    if (cut) h += '<div class="ov41-more"><button type="button" class="ov41-btn" data-a="more" aria-expanded="false">Show all ' + rows.length + '</button><span class="ov41-muted">' + (rows.length - CAP) + ' more, less urgent</span></div>';
    else if (S.more && !S.mark && rows.length > CAP + 2) h += '<div class="ov41-more"><button type="button" class="ov41-btn" data-a="less" aria-expanded="true">Show the first ' + CAP + '</button></div>';
    if (also.length) {
      var cut2 = !S.more && !S.mark && also.length > CAP2 + 1, shown2 = cut2 ? also.slice(0, CAP2) : also;
      h += '<div class="ov41-also"><span class="ov41-lbl">Late or due this week, from other stages</span>' + shown2.map(function (it) { return row(it, true); }).join('')
        + (cut2 ? '<div class="ov41-more"><button type="button" class="ov41-btn" data-a="more" aria-expanded="false">Show all ' + also.length + '</button></div>' : '') + '</div>';
    }
    // v4.3: one quiet link puts a switch on every line that can hold up the permit
    if (S.mark) h += '<div class="ov41-markrow"><button type="button" class="ov41-btn p" data-a="markdone">Done</button></div>';
    else if (all.some(function (it) { return it.gk; })) h += '<div class="ov41-markrow"><button type="button" class="ov41-quietlink" data-a="mark">Mark what holds up the permit</button></div>';
    if (C.todos && !S.mark) h += writeBox();   // N1
    box.innerHTML = h;
  }
  function paint() { paintStages(); paintList(); paintToast(); }

  // ---------- toast with Undo ----------
  function paintToast() {
    var t = document.getElementById('ov41-toast');
    if (!S.toast) { if (t) t.remove(); return; }
    if (!t) { t = document.createElement('div'); t.id = 'ov41-toast'; t.setAttribute('role', 'status'); document.body.appendChild(t); }
    t.innerHTML = '<span>' + esc(S.toast.text) + '</span>' + (S.toast.undo ? '<button type="button" class="ov41-btn" data-a="undo">Undo</button>' : '');
  }
  function toast(text, undo) {
    S.toast = { text: text, undo: undo || null }; paintToast();
    clearTimeout(S.tm); S.tm = setTimeout(function () { S.toast = null; paintToast(); }, 10000);
  }

  // ---------- talking to the server ----------
  function post(url, data) {
    var fd = new FormData(); fd.append('csrf', C.csrf || '');
    Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
    return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server did not answer properly.' }; }); });
  }
  function refresh() {
    return fetch(C.endpoint + '?act=model&job=' + encodeURIComponent(C.slug), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); }).then(function (j) { if (j && j.ok && j.model) { M = j.model; S.gone = {}; if (M.hasStages && S.sel !== 'all' && !stage(S.sel)) S.sel = M.current || 'all'; if (!M.hasStages) S.sel = 'all'; paint(); } });
  }
  function find(id) { for (var i = 0; i < M.items.length; i++) if (M.items[i].id === id) return M.items[i]; return null; }
  function fail(j) { toast((j && j.error) || 'Could not save that. Try again.'); }

  function tick(it) {
    if (S.busy) return; S.busy = true;
    post(C.todosEndpoint, { act: 'done', id: it.todoId }).then(function (j) {
      S.busy = false; if (!j.ok) return fail(j);
      S.gone[it.id] = true; paint();
      toast('Done: ' + it.title, function () { post(C.todosEndpoint, { act: 'undone', id: it.todoId }).then(function (k) { if (!k.ok) return fail(k); delete S.gone[it.id]; S.toast = null; paint(); }); });
    }).catch(function () { S.busy = false; fail(); });
  }
  // v4.3: Holds up the permit, on or off. Saved straight away; put back if the portal says no.
  function gate(it) {
    var on = !it.gate; it.gate = on; paintList();
    post(C.endpoint, { act: 'gate', job: C.slug, key: it.gk, on: on ? '1' : '0', title: it.schedTitle || '' }).then(function (j) {
      if (!j.ok) { it.gate = !on; paintList(); fail(j); }
    }).catch(function () { it.gate = !on; paintList(); fail(); });
  }
  function gotIt(it) {
    if (it.sched === undefined) return tick(it);
    if (S.busy) return; S.busy = true;
    post(C.endpoint, { act: 'sched_done', job: C.slug, i: it.sched, title: it.schedTitle }).then(function (j) {
      S.busy = false; if (!j.ok) return fail(j);
      S.gone[it.id] = true; paint();
      var prev = j.prev || 'now';
      toast('Marked done on the schedule: ' + it.title, function () { post(C.endpoint, { act: 'sched_status', job: C.slug, i: it.sched, title: it.schedTitle, status: prev }).then(function (k) { if (!k.ok) return fail(k); delete S.gone[it.id]; S.toast = null; paint(); }); });
    }).catch(function () { S.busy = false; fail(); });
  }
  function nudged(it) {
    S.nudged[it.id] = true;
    setTimeout(paint, 300);
    if (it.sched !== undefined) post(C.endpoint, { act: 'sched_nudged', job: C.slug, i: it.sched, title: it.schedTitle });
    else if (it.todoId) post(C.todosEndpoint, { act: 'update', id: it.todoId, nudge: todayYmd() });
  }
  function add(form) {
    var f = new FormData(form), title = String(f.get('title') || '').trim(); if (!title) return;
    if (title.length > 200) { S.err = 'That is too long for a to-do. Press "Make it the note", then give the to-do a short name.'; paintList(); return; }   // N1
    var who = String(f.get('who') || 'me'), data = { act: 'add', title: title, job: C.slug, due: String(f.get('due') || '') };
    if (M.hasStages && f.get('stage')) data.stage = String(f.get('stage'));
    var first = String(f.get('note') || '').trim(); if (first) data.note = first;   // N1: the to-do's first note
    if (who === 'me') data.who = 'me';
    else if (who === 'client') { data.wait = 'client'; data.client_vis = '1'; }
    else if (who === 'other') data.wait = 'other';
    else if (who.indexOf('p:') === 0) data.who = who.slice(2);
    if (S.busy) return; S.busy = true;
    post(C.todosEndpoint, data).then(function (j) {
      S.busy = false;
      if (!j.ok) { S.err = j.error || 'Could not add it. Try again.'; paintList(); return; }
      S.err = ''; S.draft.title = ''; S.draft.note = ''; toast('Added: ' + title + (who === 'client' ? '. It is on the client\'s to-do list now.' : '')); refresh();
    }).catch(function () { S.busy = false; S.err = 'Could not add it. Try again.'; paintList(); });
  }

  function onClick(e) {
    var b = e.target.closest('[data-stage]');
    if (b && b.closest('#ov41-stages')) { S.sel = b.getAttribute('data-stage'); store(KEY, S.sel); paint(); return; }
    b = e.target.closest('[data-a]'); if (!b) return;
    var a = b.getAttribute('data-a');
    if (a === 'undo') { if (S.toast && S.toast.undo) S.toast.undo(); return; }
    if (a === 'mark' || a === 'markdone') { S.mark = a === 'mark'; paintList(); var hb = document.getElementById('ov41-h'); if (hb && hb.getBoundingClientRect().top < 0) hb.scrollIntoView({ block: 'start' }); if (!S.mark) toast('Saved. The tags show on the list.'); return; }   // v4.3
    if (a === 'more' || a === 'less') { S.more = a === 'more'; store(MKEY, S.more ? '1' : '0'); paintList(); if (!S.more) { var hh = document.getElementById('ov41-h'); if (hh && hh.getBoundingClientRect().top < 0) hh.scrollIntoView({ block: 'start' }); } return; }
    if (a === 'mode') { S.mode = b.getAttribute('data-m') === 'note' ? 'note' : 'todo'; store(WKEY, S.mode); S.err = ''; paintList(); focusBox(); return; }   // N1
    if (a === 'mknote') { var tt = (S.draft.title || '').trim(); if (tt) { S.draft.note = tt + (S.draft.note ? '\n\n' + S.draft.note : ''); S.draft.title = ''; S.err = ''; paintList(); var ti = document.querySelector('#ov41-do form[data-add] input[name="title"]'); if (ti) { ti.placeholder = 'Now a short name, like "Reply about the budget"'; ti.focus(); } } return; }
    if (a === 'keeplong') { var hn = document.getElementById('ov41-long'); if (hn) hn.hidden = true; S.keepLong = true; return; }
    var it = find(b.getAttribute('data-id')); if (!it) return;
    if (a === 'notes') { S.openNotes[it.id] = !S.openNotes[it.id]; paintList(); return; }   // N1
    if (a === 'notefor') { S.mode = 'note'; store(WKEY, 'note'); S.about = it.todoId || ''; S.err = ''; paintList(); focusBox(true); return; }   // N1
    if (a === 'gate') { e.preventDefault(); gate(it); return; }   // v4.3
    if (a === 'tick') { e.preventDefault(); tick(it); }
    else if (a === 'got') { e.preventDefault(); gotIt(it); }
    else if (a === 'nudge') nudged(it);   // the mailto link opens the owner's own email; nothing is sent from here
  }

  function start() {
    var ov = document.getElementById('wj-overview'); if (!ov || !document.getElementById('ov41-do')) return;
    pickSel(); paint();
    document.addEventListener('click', onClick);
    document.addEventListener('submit', function (e) {
      var f = e.target.closest('form[data-add]'); if (f) { e.preventDefault(); add(f); return; }
      var n = e.target.closest('form[data-note]'); if (n) { e.preventDefault(); saveNote(n); }   // N1
    });
    document.addEventListener('input', onInput); document.addEventListener('change', onInput);   // N1: keep what is typed
    ov.classList.add('ov41-js');
  }
  try { if (document.readyState !== 'loading') start(); else document.addEventListener('DOMContentLoaded', start); }
  catch (e) { if (window.console) console.warn('Overview v4.1 switched off:', e); }
})();
