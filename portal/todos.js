/* Wallaby portal v3.4 (v4.2: "They see", the words the client reads; v4.3: Holds up permit) - to-dos. Draws the list on Today, the To-dos page inside a job, the Next step line in the job
   header and the templates screen, all from window.WP_TODOS (todos_inc.php). Every change goes to todos.php as a
   POST with the portal's csrf token, then the screen redraws from the answer. Fails safe: any error leaves the
   page as the server printed it.
   N1 (2026-10-07): a to-do keeps a list of notes. The detail panel shows them all with "Add a note"; the row shows the
   newest one. To-dos on a lead (Leads screen) show here too, named "Lead · name" and linked to the lead. */
(function () {
  'use strict';
  var C = window.WP_TODOS; if (!C || !C.me) return;
  var TODAY = C.today || new Date().toISOString().slice(0, 10);
  var DN = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'], MN = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  var LN = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
  var DL = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function pd(ymd) { if (!ymd) return null; var p = ymd.split('-'); return new Date(+p[0], +p[1] - 1, +p[2]); }
  function ymd(d) { return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
  function addDays(s, n) { var d = pd(s); d.setDate(d.getDate() + n); return ymd(d); }
  var T0 = pd(TODAY);
  function dd(s) { var d = pd(s); return d ? Math.round((d - T0) / 864e5) : null; }
  function fmt(s) { var d = pd(s); return d ? DN[d.getDay()] + ' ' + MN[d.getMonth()] + ' ' + d.getDate() : ''; }
  function fmtLong(s) { var d = pd(s); return d ? DL[d.getDay()] + ', ' + LN[d.getMonth()] + ' ' + d.getDate() : ''; }
  function dueL(t) {
    if (!t.due) return ['No date', 'none'];
    var n = dd(t.due);
    if (n < 0) return [n === -1 ? '1 day late' : (-n) + ' days late', 'late'];
    if (n === 0) return ['Today', 'today'];
    if (n === 1) return ['Tomorrow', ''];
    if (n < 7) return [fmt(t.due), ''];
    var d = pd(t.due); return [MN[d.getMonth()] + ' ' + d.getDate(), ''];
  }
  function initials(name) { return String(name || '').split(/\s+/).filter(Boolean).slice(0, 2).map(function (w) { return w[0].toUpperCase(); }).join('') || '?'; }
  function money(n) { return '$' + Math.round(n).toLocaleString('en-US'); }
  function store(k, v) { try { if (v === null) localStorage.removeItem(k); else localStorage.setItem(k, JSON.stringify(v)); } catch (e) { } }
  function load(k, d) { try { var v = localStorage.getItem(k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } }
  var CHK = '<span><svg viewBox="0 0 24 24"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></span>';
  var CHEV = '<svg viewBox="0 0 24 24"><path d="M6 9l6 6 6-6"/></svg>';

  // ---------- talking to todos.php ----------
  function post(act, data) {
    var fd = new FormData(); fd.append('act', act); fd.append('csrf', C.csrf || '');
    Object.keys(data || {}).forEach(function (k) { if (data[k] !== undefined && data[k] !== null) fd.append(k, data[k]); });
    return fetch(C.endpoint || 'todos.php', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The portal did not answer. Reload the page.' }; }); })
      .catch(function () { return { ok: false, error: 'No connection. Try again.' }; });
  }

  // ---------- toast with Undo ----------
  var toastEl = null, toastTimer = null, toastUndo = null;
  function toast(msg, undo) {
    if (!toastEl) { toastEl = document.createElement('div'); toastEl.className = 'wt-toast'; toastEl.innerHTML = '<span></span><button type="button">Undo</button>'; document.body.appendChild(toastEl); toastEl.querySelector('button').addEventListener('click', function () { if (toastUndo) toastUndo(); hideToast(); }); }
    toastEl.querySelector('span').textContent = msg; toastUndo = undo || null; toastEl.querySelector('button').hidden = !undo; toastEl.hidden = false;
    clearTimeout(toastTimer); toastTimer = setTimeout(hideToast, undo ? 7000 : 3500);
  }
  function hideToast() { if (toastEl) toastEl.hidden = true; toastUndo = null; }

  // ---------- state ----------
  var S = { todos: [], sug: [], det: null, open: load('wt-open', {}), adding: null, sugOpen: load('wt-sug', false), jobFilter: '', nd: {} };   // N1: nd = a note being typed, per to-do
  var people = C.people || [], me = C.me;
  function person(id) { for (var i = 0; i < people.length; i++) if (people[i].id === id) return people[i]; return null; }
  function byId(id) { for (var i = 0; i < S.todos.length; i++) if (S.todos[i].id === id) return S.todos[i]; return null; }
  function replaceTodo(t) { for (var i = 0; i < S.todos.length; i++) if (S.todos[i].id === t.id) { S.todos[i] = withJob(t); return; } S.todos.push(withJob(t)); }
  function removeTodo(id) { S.todos = S.todos.filter(function (t) { return t.id !== id; }); }
  function withJob(t) {
    if (t.job_name === undefined) { var j = jobBySlug(t.job); t.job_name = j ? j.name : (t.job || 'Business'); t.job_stage = j ? j.stage : ''; }
    t.days = t.due ? dd(t.due) : null; t.follow = !!t.follow || /^fu:/.test(t.id || ''); return t;
  }
  function jobBySlug(slug) {
    if (C.job && C.job.slug === slug) return C.job;
    var js = C.jobs || []; for (var i = 0; i < js.length; i++) if (js[i].slug === slug) return js[i];
    return null;
  }
  function sortTodos(a, b) { if (!!a.done !== !!b.done) return a.done ? 1 : -1; var ad = a.due || '9999', bd = b.due || '9999'; if (ad !== bd) return ad < bd ? -1 : 1; return (a.created_ts || 0) - (b.created_ts || 0); }
  function openCount() { return S.todos.filter(function (t) { return !t.done; }).length; }
  function topCount() { return S.todos.filter(function (t) { return t.top && !t.done; }).length; }

  // ---------- one row ----------
  function whoChip(t) {
    if (t.wait) return '<span class="wt-tag wt-wait">' + esc(C.wait && C.wait[t.wait] ? C.wait[t.wait] : 'Waiting') + '</span>';
    if (t.who && t.who !== me.id) { var p = person(t.who); var nm = p ? p.name : (t.who_name || ''); return '<span class="wt-who" title="' + esc(nm) + '">' + esc(initials(p ? p.first : nm)) + '</span>'; }
    return '';
  }
  function row(t, o) {
    o = o || {};
    var dl = dueL(t), n = t.days;
    var showDue = t.done ? '' : ((n !== null && n <= 0) || o.alwaysDue) ? '<span class="wt-due ' + dl[1] + '">' + esc(dl[0]) + '</span>' : (o.soft && t.due ? '<span class="wt-soft">' + esc(dl[0]) + '</span>' : (!t.due && o.soft ? '<span class="wt-soft">No date</span>' : ''));
    var sub = o.job !== false ? '<small><span class="wt-job">' + esc(t.job_name) + '</span>' + (t.client_vis ? ' <span class="wt-tag wt-cl">Client</span>' : '') + '</small>' : (t.client_vis ? '<small><span class="wt-tag wt-cl">Client can see</span></small>' : '');
    if (t.gate && !t.done) { var gt = '<span class="wt-tag" style="background:#dbe7f5;color:#1d4e89">Holds up permit</span>'; sub = sub ? sub.replace(/<\/small>$/, ' ' + gt + '</small>') : '<small>' + gt + '</small>'; }   // v4.3
    var nts = t.notes || []; if (nts.length && S.det !== t.id) { var ln = nts[nts.length - 1]; sub += '<small class="wt-nl">' + esc(noteDay(ln)) + esc(clip(ln.text, 120)) + (nts.length > 1 ? ' <span class="wt-nn">· ' + nts.length + ' notes</span>' : '') + '</small>'; }   // N1
    var h = '<div class="wt-row' + (t.done ? ' done' : '') + (t.top ? ' top' : '') + '" data-id="' + esc(t.id) + '">'
      + '<button type="button" class="wt-chk" data-done="' + esc(t.id) + '" aria-label="' + (t.done ? 'Not done: ' : 'Done: ') + esc(t.title) + '">' + CHK + '</button>'
      + '<div class="wt-tt"><button type="button" class="wt-open" data-det="' + esc(t.id) + '" aria-expanded="' + (S.det === t.id) + '"><b>' + esc(t.title) + '</b>' + sub + '</button></div>'
      + '<div class="wt-rs">' + showDue + whoChip(t) + '</div>';
    if (S.det === t.id) h += detail(t);
    return h + '</div>';
  }
  function detail(t) {
    var isFu = t.follow;
    var h = '<div class="wt-detail">';
    if (t.lead && !t.job) h += '<div class="l"><span class="k">Lead</span><a href="' + esc(t.lead_href || ('leads.php?id=' + encodeURIComponent(t.lead))) + '">' + esc(t.lead_name || 'Open the lead') + '</a>' + (t.lead_site ? ' <span class="wt-soft">' + esc(t.lead_site) + '</span>' : '') + '</div>';   // N1
    else if (!C.job || C.job.slug !== t.job) h += '<div class="l"><span class="k">Job</span>' + (t.job ? '<a href="admin.php?job=' + encodeURIComponent(t.job) + '&amp;tab=todos">' + esc(t.job_name) + '</a>' : 'Business, not tied to a job') + '</div>';
    h += '<div class="l"><span class="k">Due</span><input type="date" class="wt-in" data-due="' + esc(t.id) + '" value="' + esc(t.due || '') + '">'
      + '<button type="button" class="wt-opt" data-when="0" data-for="' + esc(t.id) + '">Today</button><button type="button" class="wt-opt" data-when="1" data-for="' + esc(t.id) + '">Tomorrow</button><button type="button" class="wt-opt" data-when="7" data-for="' + esc(t.id) + '">Next week</button></div>';
    if (!isFu) {
      h += '<div class="l"><span class="k">Who</span>';
      people.forEach(function (p) { h += '<button type="button" class="wt-opt' + (t.who === p.id ? ' on' : '') + '" data-who="' + esc(p.id) + '" data-for="' + esc(t.id) + '">' + esc(p.first || p.name) + '</button>'; });
      h += '<select class="wt-in" data-wait="' + esc(t.id) + '"><option value="">Waiting on someone...</option>';
      Object.keys(C.wait || {}).forEach(function (k) { h += '<option value="' + esc(k) + '"' + (t.wait === k ? ' selected' : '') + '>' + esc(C.wait[k]) + '</option>'; });
      h += '</select></div>';
      h += '<div class="l"><span class="k">Client</span><button type="button" class="wt-opt eye' + (t.client_vis ? ' on' : '') + '" data-vis="' + esc(t.id) + '">' + (t.client_vis ? 'Client can see this' : 'Only us') + '</button>'
        + '<button type="button" class="wt-opt' + (t.top ? ' on' : '') + '" data-top="' + esc(t.id) + '">' + (t.top ? 'In the Top 3' : 'Put in the Top 3') + '</button>'
        + (/^t_/.test(t.id) ? '<button type="button" class="wt-opt' + (t.gate ? ' on' : '') + '" data-gate="' + esc(t.id) + '" aria-pressed="' + !!t.gate + '">' + (t.gate ? 'Holds up the permit' : 'Mark as holding up the permit') + '</button>' : '')   // v4.3
        + '<select class="wt-in" data-repeat="' + esc(t.id) + '">';
      Object.keys(C.repeat || { '': 'Once' }).forEach(function (k) { h += '<option value="' + esc(k) + '"' + ((t.repeat || '') === k ? ' selected' : '') + '>' + esc(C.repeat[k]) + '</option>'; });
      h += '</select></div>';
      // v4.2: the words the client reads on their page (blank: the to-do's own words)
      if (t.client_vis) h += '<div class="l"><span class="k">They see</span><input type="text" class="wt-in" data-ctitle="' + esc(t.id) + '" value="' + esc(t.client_title || '') + '" placeholder="Same words as the to-do" maxlength="200" aria-label="What the client reads on their page" style="flex:1 1 220px;min-width:0"></div>';
    }
    h += notesBlock(t);   // N1: every note, then a box to add one (a Jobs page follow-up becomes a real to-do on its first note)
    h += '<div class="l"><span class="k">Came from</span><span>' + esc(t.src && t.src.label ? t.src.label : (t.src && t.src.kind === 'template' ? 'A template' : 'Added by hand')) + (t.created_by ? ' · ' + esc(t.created_by) : '') + '</span>'
      + '<span class="sp"></span><button type="button" class="wt-opt quiet" data-trash="' + esc(t.id) + '">' + (isFu ? 'Clear the follow-up' : 'Remove') + '</button></div>';
    return h + '</div>';
  }

  // ---------- N1: notes ----------
  function clip(s, n) { s = String(s || '').replace(/\s+/g, ' ').trim(); return s.length > n ? s.slice(0, n - 1).replace(/\s+\S*$/, '') + '…' : s; }
  function noteDay(n) { if (!n || !n.ts) return ''; var d = new Date(n.ts * 1000); return MN[d.getMonth()] + ' ' + d.getDate() + ' · '; }
  function notesBlock(t) {
    var ns = t.notes || [];
    var h = '<div class="l wt-notes"><span class="k">Notes</span><div class="wt-nlist">';
    if (!ns.length) h += '<p class="wt-muted">No notes yet. Only your team sees notes, never the client.</p>';
    ns.forEach(function (n) { h += '<div class="wt-n"><span class="wt-nm">' + esc(noteDay(n).replace(/ · $/, '')) + (n.who ? ' · ' + esc(n.who) : '') + '</span><p>' + esc(n.text).replace(/\n/g, '<br>') + '</p></div>'; });
    h += '<div class="wt-nadd"><textarea class="wt-in" rows="2" data-nd="' + esc(t.id) + '" aria-label="Add a note" placeholder="Add a note. Paste an email if you like.">' + esc(S.nd[t.id] || '') + '</textarea>'
      + '<button type="button" class="wt-btn sm" data-nadd="' + esc(t.id) + '">Add note</button></div></div></div>';
    return h;
  }
  function addNote(id) {
    var text = String(S.nd[id] || '').trim(); if (!text) { var ta = document.querySelector('[data-nd="' + id + '"]'); if (ta) ta.focus(); return; }
    post('note_add', { id: id, text: text }).then(function (r) {
      if (!r.ok) { toast(r.error || 'Could not save the note.'); return; }
      delete S.nd[id];
      if (r.replaced) { removeTodo(r.replaced); if (S.det === r.replaced) S.det = r.todo.id; }
      replaceTodo(r.todo); if (C.job && r.next !== undefined) C.job.next = r.next; render(); paintNext(); toast('Note saved.');
    });
  }

  // ---------- the add box ----------
  function addBox(ctx) {
    // ctx: {job: slug|null, stage: name|'', label}
    var a = S.adding; if (!a) return '';
    var whoBtns = people.map(function (p) { return '<button type="button" class="wt-opt' + (a.who === p.id ? ' on' : '') + '" data-add-who="' + esc(p.id) + '">' + esc(p.id === me.id ? 'Me' : (p.first || p.name)) + '</button>'; }).join('');
    var jobPick = '';
    if (!C.job) {
      jobPick = '<select class="wt-in" data-add-job><option value="">Business, no job</option>' + (C.jobs || []).map(function (j) { return '<option value="' + esc(j.slug) + '"' + (a.job === j.slug ? ' selected' : '') + '>' + esc(j.name) + (j.client ? ' · ' + esc(j.client) : '') + '</option>'; }).join('') + '</select>';
    }
    return '<div class="wt-add"><input type="text" class="wt-addin" placeholder="What needs doing?" aria-label="New to-do" maxlength="200" value="' + esc(a.title || '') + '">'
      + '<div class="opts">' + jobPick
      + '<button type="button" class="wt-opt' + (a.when === 0 ? ' on' : '') + '" data-add-when="0">Today</button><button type="button" class="wt-opt' + (a.when === 1 ? ' on' : '') + '" data-add-when="1">Tomorrow</button><button type="button" class="wt-opt' + (a.when === 7 ? ' on' : '') + '" data-add-when="7">Next week</button>'
      + '<input type="date" class="wt-in" data-add-date value="' + esc(a.due || '') + '" aria-label="Pick a day">'
      + '<span class="gap"></span>' + whoBtns
      + '<button type="button" class="wt-opt eye' + (a.vis ? ' on' : '') + '" data-add-vis>Client can see</button>'
      + '<span class="sp"></span><button type="button" class="wt-btn gh sm" data-add-cancel>Cancel</button><button type="button" class="wt-btn sm" data-add-go>Add</button></div></div>';
  }
  function startAdd(job, stage) { S.adding = { job: job === undefined ? (C.job ? C.job.slug : '') : job, stage: stage || '', when: C.job ? 1 : 0, due: C.job ? addDays(TODAY, 1) : TODAY, who: me.id, vis: false, title: '' }; S.det = null; render(); var i = document.querySelector('.wt-addin'); if (i) i.focus(); }
  function submitAdd() {
    var a = S.adding, inp = document.querySelector('.wt-addin'); if (!a) return;
    var title = (inp ? inp.value : a.title || '').trim(); if (!title) { if (inp) inp.focus(); return; }
    var data = { title: title, job: a.job || '', stage: a.stage || '', due: a.due || '', who: a.who || '', client_vis: a.vis ? '1' : '0' };
    post('add', data).then(function (r) {
      if (!r.ok) { toast(r.error || 'Could not add it.'); return; }
      S.todos.push(withJob(r.todo)); S.adding = null; if (C.job) C.job.next = r.next; render(); paintNext(); toast('Added.');
    });
  }

  // ---------- suggestions strip ----------
  function suggestions() {
    var sug = S.sug || []; if (!sug.length) return '';
    var h = '<div class="wt-sugg"><button type="button" data-sug aria-expanded="' + !!S.sugOpen + '"><span class="spark">C</span><span><b>' + sug.length + ' suggestion' + (sug.length === 1 ? '' : 's') + '</b> waiting for a yes or no</span><em>' + (S.sugOpen ? 'Hide' : 'Review') + '</em></button>';
    if (S.sugOpen) {
      h += '<div class="list">' + sug.map(function (s) {
        return '<div class="si"><div><b>' + esc(s.title) + '</b>' + (s.quote ? '<q>' + esc(s.quote) + '</q>' : '') + (s.why ? '<small>' + esc(s.why) + '</small>' : '')
          + '<div class="from"><span class="wt-src">' + esc(s.src || 'Claude') + '</span>' + esc(s.when || '') + (s.flag ? ' · you flagged this' : '') + (s.job ? ' · <span class="wt-job">' + esc(s.job_name || s.job) + '</span>' : '') + (s.due ? ' · ' + esc(fmt(s.due)) : '') + (s.who ? ' · ' + esc(s.who) : '') + '</div></div>'
          + '<div class="acts"><button type="button" class="wt-btn sm" data-acc="' + esc(s.id) + '">' + (s.kind === 'cost' ? 'Count it' : 'Add') + '</button><button type="button" class="wt-btn gh sm" data-dis="' + esc(s.id) + '">' + (s.kind === 'cost' ? 'Not this job' : 'Dismiss') + '</button></div></div>';
      }).join('') + '</div>';
    }
    return h + '</div>';
  }

  // ---------- Today ----------
  function screenToday() {
    var open = S.todos.filter(function (t) { return !t.done; });
    var mine = open.filter(function (t) { return !t.wait && t.days !== null && t.days <= 0; });
    var top = open.filter(function (t) { return t.top && !t.wait; }).sort(sortTodos);
    var topIds = {}; top.forEach(function (t) { topIds[t.id] = 1; });
    var late = mine.filter(function (t) { return !topIds[t.id] && t.days < 0; }).sort(sortTodos);
    var rest = mine.filter(function (t) { return !topIds[t.id] && t.days === 0; }).sort(sortTodos);
    var wait = open.filter(function (t) { return t.wait; }).sort(sortTodos);
    var soon = open.filter(function (t) { return !t.wait && !topIds[t.id] && t.days !== null && t.days > 0 && t.days <= 7; }).sort(sortTodos);
    var undated = open.filter(function (t) { return !t.wait && !topIds[t.id] && t.days === null; }).sort(sortTodos);
    var nTodo = mine.length + top.filter(function (t) { return t.days === null || t.days > 0; }).length;
    var hour = new Date().getHours(), greet = hour < 12 ? 'Good morning' : (hour < 17 ? 'Good afternoon' : 'Good evening');
    var h = '<div class="wt-th"><div><h1>' + esc(greet) + (me.first ? ', ' + esc(me.first) : '') + '.</h1><p>' + esc(fmtLong(TODAY)) + ' · ' + nTodo + ' to do' + (late.length ? ' · ' + late.length + ' late' : '') + (wait.length ? ' · ' + wait.length + ' waiting on others' : '') + '</p></div>'
      + '<div class="tools"><button type="button" class="wt-btn sm" data-adding="1">+ Add a to-do</button></div></div>';
    var sg = window.WP_TODAY || {};
    var also = [];
    if (sg.sig) also.push('<a href="#wt-c-sig"><b>' + sg.sig + '</b> waiting for a signature</a>');
    if (sg.msgs) also.push('<a href="#wt-c-msgs"><b>' + sg.msgs + '</b> unread message' + (sg.msgs === 1 ? '' : 's') + '</a>');
    if (sg.due) also.push('<a href="#wt-c-due"><b class="red">' + esc(money(sg.due)) + '</b> to collect</a>');
    if (sg.sched) also.push('<a href="#wt-c-week"><b>' + sg.sched + '</b> on the schedule this week</a>');
    if (also.length) h += '<div class="wt-also">' + also.map(function (x) { return '<span>' + x + '</span>'; }).join('') + '</div>';
    if (S.adding && !S.adding.stage) h += addBox();
    h += (typeof window.WP_PUSH_RENDER === 'function' ? window.WP_PUSH_RENDER() : '');   // v4.1: Needs a push (push41.js)
    h += suggestions();
    if (top.length) h += '<div class="wt-card wt-top3"><h2>Top 3</h2><div class="rows">' + top.map(function (t) { return row(t, { alwaysDue: true }); }).join('') + '</div></div>';
    if (late.length) h += '<div class="wt-sec late">Late<em>' + late.length + '</em></div><div class="wt-plain">' + late.map(function (t) { return row(t); }).join('') + '</div>';
    var g = {}, order = [];
    rest.forEach(function (t) { var k = t.job || (t.lead ? 'lead:' + t.lead : ''); if (!g[k]) { g[k] = []; order.push(k); } g[k].push(t); });   // N1: a lead's to-dos group under the lead
    if (order.length) {
      h += '<div class="wt-sec">Today, by job<em>' + rest.length + '</em></div><div class="wt-plain">' + order.map(function (k) {
        var o = S.open['g' + k] !== false, j = jobBySlug(k), nm = k.indexOf('lead:') === 0 ? (g[k][0].job_name || 'A lead') : (k ? (j ? j.name : k) : 'Business');
        return '<div class="wt-grp"><button type="button" data-grp="g' + esc(k) + '" aria-expanded="' + o + '"><span><b>' + esc(nm) + '</b>' + (j && j.stage ? ' <small>· ' + esc(j.stage) + '</small>' : '') + '</span><span class="n">' + g[k].length + '</span>' + CHEV + '</button>' + (o ? '<div class="rows">' + g[k].map(function (t) { return row(t, { job: false }); }).join('') + '</div>' : '') + '</div>';
      }).join('') + '</div>';
    }
    if (!mine.length && !top.length) h += '<div class="wt-plain"><p class="wt-empty">All clear for today.' + (soon.length ? ' ' + soon.length + ' coming up this week.' : '') + '</p></div>';
    h += '<div class="wt-quiet">';
    h += '<button type="button" class="wt-quietlink" data-grp="waitAll" aria-expanded="' + !!S.open.waitAll + '">Waiting on others<small>' + wait.length + (S.open.waitAll ? ' · hide' : ' · show') + '</small></button>' + (S.open.waitAll ? '<div class="wt-plain">' + (wait.length ? wait.map(function (t) { return row(t, { alwaysDue: true }); }).join('') : '<p class="wt-empty">Nothing is out with anyone.</p>') + '</div>' : '');
    h += '<button type="button" class="wt-quietlink" data-grp="soonAll" aria-expanded="' + !!S.open.soonAll + '">Coming up this week<small>' + soon.length + (S.open.soonAll ? ' · hide' : ' · show') + '</small></button>' + (S.open.soonAll ? '<div class="wt-plain">' + (soon.length ? soon.map(function (t) { return row(t, { soft: true }); }).join('') : '<p class="wt-empty">Nothing dated in the next seven days.</p>') + '</div>' : '');
    if (undated.length) h += '<button type="button" class="wt-quietlink" data-grp="undAll" aria-expanded="' + !!S.open.undAll + '">No date yet<small>' + undated.length + (S.open.undAll ? ' · hide' : ' · show') + '</small></button>' + (S.open.undAll ? '<div class="wt-plain">' + undated.map(function (t) { return row(t, { soft: true }); }).join('') + '</div>' : '');
    h += '</div>';
    return h;
  }

  // ---------- the job's To-dos page ----------
  function stagesOf(list) {
    var order = [], seen = {};
    list.forEach(function (t) { var k = t.stage || ''; if (!seen[k]) { seen[k] = { name: k, list: [] }; order.push(k); } seen[k].list.push(t); });
    var arr = order.map(function (k) { return seen[k]; });
    arr.forEach(function (s) {
      s.list.sort(sortTodos);
      var dates = s.list.map(function (t) { return t.due; }).filter(Boolean).sort();
      s.first = dates[0] || ''; s.last = dates[dates.length - 1] || '';
      s.open = s.list.filter(function (t) { return !t.done; }).length;
      var minOpen = s.list.filter(function (t) { return !t.done && t.due; }).map(function (t) { return t.due; }).sort()[0] || '';
      s.minOpen = minOpen;
    });
    // stages in the order the work happens: by first date, undated last, "no stage" last of all
    arr.sort(function (a, b) { if (a.name === '' && b.name !== '') return 1; if (b.name === '' && a.name !== '') return -1; var x = a.first || '9999', y = b.first || '9999'; return x < y ? -1 : (x > y ? 1 : 0); });
    return arr;
  }
  function screenJob() {
    var j = C.job, list = S.todos.slice(), open = openCount();
    var h = '<div class="wt-ttl"><h1>To-dos</h1><p>' + esc(j.name) + ' · ' + open + ' open</p><div class="tools"><button type="button" class="wt-btn gh sm" data-tpl-pick="1">' + (j.tpl && j.tpl.name ? 'Load another template' : 'Load a template') + '</button><button type="button" class="wt-btn sm" data-adding="1">+ Add a to-do</button></div></div>';
    if (j.tpl && j.tpl.name) h += '<div class="wt-tplnote"><span class="wt-src">Template</span>' + esc(j.tpl.name) + (j.tpl.applied ? ', loaded ' + esc(j.tpl.applied) : '') + '</div>';
    if (S.adding && !S.adding.stage) h += addBox();
    if (S.tplPick) h += tplPicker();
    if (!list.length) { h += '<div class="wt-plain"><p class="wt-empty">No to-dos on this job yet. Load a template, or add the first one.</p></div>'; return h; }
    var stages = stagesOf(list);
    var nowIdx = -1; stages.forEach(function (s, i) { if (nowIdx < 0 && s.open) nowIdx = i; });
    h += '<div class="wt-plain wt-stages">';
    stages.forEach(function (s, i) {
      var allDone = s.open === 0, now = i === nowIdx, key = 's' + (s.name || '_');
      var o = S.open[key] !== undefined ? S.open[key] : (now || stages.length === 1);
      var when = allDone ? (s.last ? 'Done ' + fmt(s.last) : 'Done') : (s.first ? (s.first === s.last || !s.last ? fmt(s.first) : fmt(s.first) + ' to ' + fmt(s.last)) : 'No dates yet');
      h += '<div class="wt-stg"><button type="button" data-grp="' + esc(key) + '" aria-expanded="' + o + '"><span class="ring ' + (allDone ? 'ok' : (now ? 'now' : '')) + '">' + (allDone ? '&#10003;' : (i + 1)) + '</span><span class="nm"><b>' + esc(s.name || (stages.length === 1 ? 'To-dos' : 'Other')) + '</b><small>' + esc(when) + '</small></span><span class="n">' + (allDone ? s.list.length + ' done' : s.open + ' to do') + '</span>' + CHEV + '</button>';
      if (o) {
        h += '<div class="rows">' + s.list.map(function (t) { return row(t, { job: false, soft: true }); }).join('');
        if (S.adding && S.adding.stage === (s.name || '_')) h += addBox(); else h += '<button type="button" class="wt-addbtn" data-adding="1" data-stage="' + esc(s.name || '_') + '">+ Add a to-do' + (s.name ? ' to ' + esc(s.name) : '') + '</button>';
        h += '</div>';
      }
      h += '</div>';
    });
    return h + '</div>';
  }
  function tplPicker() {
    var tpls = C.templates || [], p = S.tplPick;
    var h = '<div class="wt-card wt-picker"><h2>Load a template</h2>';
    if (!p.id) {
      h += '<p class="wt-muted">Every to-do lands in its stage, dated from the key days you give it. Steps whose day you do not know yet land without a date.</p><div class="wt-tlist">' + tpls.map(function (t) { return '<button type="button" data-tpl-id="' + esc(t.id) + '"><b>' + esc(t.name) + '</b><small>' + t.n + ' to-dos · used on ' + t.uses + ' job' + (t.uses === 1 ? '' : 's') + '</small></button>'; }).join('') + '</div>';
      h += '<div class="opts"><button type="button" class="wt-btn gh sm" data-tpl-cancel>Cancel</button><a class="wt-btn gh sm" href="todos.php?screen=templates">Edit the templates</a></div>';
    } else {
      var t = null; tpls.forEach(function (x) { if (x.id === p.id) t = x; });
      var guess = (C.job && C.job.guess) || {};
      h += '<p class="wt-muted"><b>' + esc(t ? t.name : '') + '</b>: give it the key days it counts from. Leave one blank and those steps land undated.</p><div class="wt-anch">';
      (t ? t.anchors : []).forEach(function (k) { h += '<label><span>' + esc(C.anchors[k] || k) + '</span><input type="date" class="wt-in" data-anch="' + esc(k) + '" value="' + esc(p.a[k] !== undefined ? p.a[k] : (guess[k] || '')) + '"></label>'; });
      h += '</div><div class="opts"><button type="button" class="wt-btn gh sm" data-tpl-cancel>Cancel</button><button type="button" class="wt-btn sm" data-tpl-go>Load ' + (t ? t.n : '') + ' to-dos</button></div>';
    }
    return h + '</div>';
  }

  // ---------- the Next step line in the job header (Overview) ----------
  function paintNext() {
    var hero = document.querySelector('.wj-hero'); if (!hero || !C.job) return;
    var old = hero.querySelector('.wt-nextline'); if (old) old.remove();
    var nx = C.job.next, open = S.todos.length ? openCount() : null;
    var more = open === null ? '' : Math.max(0, open - (nx ? 1 : 0));
    var el = document.createElement('div'); el.className = 'wt-nextline';
    if (nx) {
      el.innerHTML = '<button type="button" class="wt-chk" data-next-done="' + esc(nx.id) + '" aria-label="Done: ' + esc(nx.t) + '">' + CHK + '</button><div><span class="lbl2">Next step</span><b>' + esc(nx.t) + '</b><small>' + esc(nx.due ? dueL({ due: nx.due, days: dd(nx.due) })[0] : 'No date') + (nx.who && nx.who !== me.name ? ' · ' + esc(nx.who) : '') + (nx.follow ? ' · follow-up' : '') + '</small></div><a class="more" href="admin.php?job=' + encodeURIComponent(C.job.slug) + '&amp;tab=todos">' + (more !== '' ? more + ' more on To-dos' : 'All to-dos') + ' &rsaquo;</a>';
    } else {
      el.innerHTML = '<div><span class="lbl2">Next step</span><b class="wt-muted">Nothing on the list yet</b></div><a class="more" href="admin.php?job=' + encodeURIComponent(C.job.slug) + '&amp;tab=todos">Add a to-do or load a template &rsaquo;</a>';
    }
    var qa = hero.querySelector('.wj-qa'); if (qa) hero.insertBefore(el, qa); else hero.appendChild(el);
  }

  // ---------- templates screen ----------
  var TP = window.WP_TPL || null, tsel = null, tdraft = null, tdirty = false, tmode = null;
  function screenTemplates() {
    var tpls = TP.templates || [];
    if (!tsel && tpls.length) tsel = tpls[0].id;
    var t = tdraft || null; if (!t) { tpls.forEach(function (x) { if (x.id === tsel) t = JSON.parse(JSON.stringify(x)); }); tdraft = t; }
    var h = '<div class="wt-ttl"><h1>To-do templates</h1><p>Checklists you load onto a job in one click</p></div><div class="wt-tgrid"><div class="wt-tlist">'
      + tpls.map(function (x) { var n = 0; (x.stages || []).forEach(function (s) { n += (s.steps || []).length; }); return '<button type="button" class="' + (x.id === tsel ? 'on' : '') + '" data-tsel="' + esc(x.id) + '"><b>' + esc(x.name) + '</b><small>' + n + ' to-dos · used on ' + (x.uses || 0) + ' job' + (x.uses === 1 ? '' : 's') + '</small></button>'; }).join('')
      + '<button type="button" class="dashed" data-tnew>+ New template</button><button type="button" class="dashed" data-tcopy>Copy from a job</button></div>';
    if (!t) return h + '<div class="wt-card"><p class="wt-muted">No template picked.</p></div></div>';
    var n = 0; (t.stages || []).forEach(function (s) { n += (s.steps || []).length; });
    h += '<div class="wt-card wt-tedit"><div class="wt-tname"><input type="text" class="wt-in big" data-tname value="' + esc(t.name) + '" placeholder="Template name" maxlength="80"><span class="ct">' + n + ' to-dos</span></div>'
      + '<p class="wt-muted">Each step is dated from a key day on the job, so the list follows the schedule. A gold tag means the client sees it on their page too.</p>';
    (t.stages || []).forEach(function (s, si) {
      h += '<div class="wt-tstage"><div class="wt-sub"><span class="dia"></span><input type="text" class="wt-in" data-sname="' + si + '" value="' + esc(s.name) + '" placeholder="Stage name" maxlength="80"><button type="button" class="wt-opt quiet" data-sdel="' + si + '">Remove stage</button></div>';
      (s.steps || []).forEach(function (st, ki) {
        h += '<div class="wt-trow"><input type="text" class="wt-in" data-st="' + si + '.' + ki + '.title" value="' + esc(st.title) + '" placeholder="What needs doing" maxlength="200">'
          + '<span class="when"><input type="number" class="wt-in num" data-st="' + si + '.' + ki + '.days" value="' + esc(st.days) + '" step="1" aria-label="Days"> days from <select class="wt-in" data-st="' + si + '.' + ki + '.from"><option value="none"' + (st.from === 'none' ? ' selected' : '') + '>no set day</option>';
        Object.keys(TP.anchors || {}).forEach(function (k) { h += '<option value="' + esc(k) + '"' + (st.from === k ? ' selected' : '') + '>' + esc(TP.anchors[k]) + '</option>'; });
        h += '</select></span><select class="wt-in" data-st="' + si + '.' + ki + '.who" aria-label="Who">';
        [['owner', people.length && people[0].role === 'owner' ? people[0].first : 'Owner'], ['staff', 'Office'], ['client', 'Client'], ['sub', 'Sub'], ['inspector', 'Inspector']].forEach(function (w) { h += '<option value="' + w[0] + '"' + (st.who === w[0] ? ' selected' : '') + '>' + esc(w[1]) + '</option>'; });
        h += '</select><label class="wt-tag-lbl"><input type="checkbox" data-st="' + si + '.' + ki + '.client_vis"' + (st.client_vis ? ' checked' : '') + '> Client sees</label><label class="wt-tag-lbl" style="color:#1d4e89"><input type="checkbox" data-st="' + si + '.' + ki + '.gate"' + (st.gate ? ' checked' : '') + '> Holds up permit</label><button type="button" class="wt-opt quiet" data-stdel="' + si + '.' + ki + '" aria-label="Remove step">&times;</button>'
          + (st.client_vis ? '<span style="flex:1 1 100%;display:flex;gap:10px;align-items:center;min-width:0"><span class="wt-muted" style="font-size:14px;white-space:nowrap;margin:0;line-height:44px">They see</span><input type="text" class="wt-in" data-st="' + si + '.' + ki + '.client_title" value="' + esc(st.client_title || '') + '" placeholder="Blank: the same words as the step" aria-label="What the client reads on their page" maxlength="200" style="flex:1 1 auto;min-width:0"></span>' : '')   // v4.2
          + '</div>';
      });
      h += '<button type="button" class="wt-addbtn" data-stadd="' + si + '">+ Add a step</button></div>';
    });
    h += '<button type="button" class="wt-addbtn" data-sadd>+ Add a stage</button>';
    h += '<div class="opts wt-tbtns"><button type="button" class="wt-btn" data-tsave' + (tdirty ? '' : ' disabled') + '>' + (tdirty ? 'Save changes' : 'Saved') + '</button><button type="button" class="wt-btn gh" data-tuse>Use on a job</button><button type="button" class="wt-btn gh" data-tcopy data-into="' + esc(t.id) + '">Refresh from a job</button><span class="sp"></span><button type="button" class="wt-opt quiet" data-tdel>Remove template</button></div>';
    if (tmode) h += tmodeBox(t);
    return h + '</div></div>';
  }
  function tmodeBox(t) {
    var jobs = TP.jobs || [];
    var pick = '<select class="wt-in" data-tjob><option value="">Pick a job...</option>' + jobs.map(function (j) { return '<option value="' + esc(j.slug) + '"' + (tmode.job === j.slug ? ' selected' : '') + '>' + esc(j.name) + (j.client ? ' · ' + esc(j.client) : '') + (j.stage ? ' · ' + esc(j.stage) : '') + '</option>'; }).join('') + '</select>';
    if (tmode.kind === 'use') {
      var anchors = []; (t.stages || []).forEach(function (s) { (s.steps || []).forEach(function (st) { if (st.from !== 'none' && anchors.indexOf(st.from) < 0) anchors.push(st.from); }); });
      return '<div class="wt-picker inner"><h3>Use "' + esc(t.name) + '" on a job</h3>' + pick + '<div class="wt-anch">' + anchors.map(function (k) { return '<label><span>' + esc(TP.anchors[k] || k) + '</span><input type="date" class="wt-in" data-anch="' + esc(k) + '" value="' + esc(tmode.a[k] || '') + '"></label>'; }).join('') + '</div><div class="opts"><button type="button" class="wt-btn gh sm" data-tmode-cancel>Cancel</button><button type="button" class="wt-btn sm" data-tuse-go>Load the to-dos</button></div></div>';
    }
    return '<div class="wt-picker inner"><h3>' + (tmode.into ? 'Refresh "' + esc(t.name) + '" from a job' : 'New template from a job') + '</h3><p class="wt-muted">Takes that job\'s to-dos, works out each one\'s day against the job\'s key days, and ' + (tmode.into ? 'replaces the steps in this template.' : 'saves them as a new template.') + '</p>' + pick + (tmode.into ? '' : '<input type="text" class="wt-in" data-tcopy-name placeholder="Name the template" maxlength="80" value="' + esc(tmode.name || '') + '">') + '<div class="opts"><button type="button" class="wt-btn gh sm" data-tmode-cancel>Cancel</button><button type="button" class="wt-btn sm" data-tcopy-go>' + (tmode.into ? 'Refresh it' : 'Make the template') + '</button></div></div>';
  }
  function tplPath(path, val) { var p = path.split('.'), st = tdraft.stages[+p[0]].steps[+p[1]]; if (p[2] === 'days') st.days = parseInt(val, 10) || 0; else if (p[2] === 'client_vis') st.client_vis = !!val; else if (p[2] === 'gate') st.gate = !!val; else st[p[2]] = val; tdirty = true; }
  function tplSave() {
    if (!tdraft) return;
    post('tpl_save', { tpl: JSON.stringify(tdraft) }).then(function (r) {
      if (!r.ok) { toast(r.error || 'Could not save.'); return; }
      TP.templates = r.templates; tsel = r.tpl.id; tdraft = null; tdirty = false; render(); toast('Template saved.');
    });
  }

  // ---------- render ----------
  var root = null, mode = null;
  function render() {
    if (!root) return;
    var h = mode === 'today' ? screenToday() : (mode === 'job' ? screenJob() : screenTemplates());
    root.innerHTML = h;
    if (mode === 'today') updateRailCount();
  }
  function updateRailCount() {
    var n = S.todos.filter(function (t) { return !t.done && !t.wait && t.days !== null && t.days <= 0; }).length;
    document.querySelectorAll('.wp-nav[href="today.php"], .wp-nav[href$="/today.php"]').forEach(function (a) {
      var em = a.querySelector('.wt-cnt'); if (!em) { em = document.createElement('em'); em.className = 'wp-ct wt-cnt'; a.appendChild(em); } em.textContent = n ? n : ''; em.hidden = !n;
    });
  }

  // ---------- actions ----------
  function setDone(id, on) {
    var t = byId(id); if (t) { t.done = on; if (on) t.top = false; }
    render(); paintNext();
    post(on ? 'done' : 'undone', { id: id }).then(function (r) {
      if (!r.ok) { if (t) t.done = !on; render(); toast(r.error || 'Could not save that.'); return; }
      if (r.todo && r.todo.follow) { removeTodo(id); }
      else if (r.todo) replaceTodo(r.todo);
      if (r.made) { S.todos.push(withJob(r.made)); }
      if (r.gone) { removeTodo(r.gone); }   // HO1: Undo of done took the next copy away on the server
      if (C.job) C.job.next = r.next;
      render(); paintNext();
      if (on) toast(r.made ? 'Done. The next one is on the list for ' + fmt(r.made.due) + '.' : 'Done.', r.todo && r.todo.follow ? null : function () { setDone(id, false); });
    });
  }
  function update(id, data, msg) {
    post('update', Object.assign({ id: id }, data)).then(function (r) {
      if (!r.ok) { toast(r.error || 'Could not save that.'); return; }
      replaceTodo(r.todo); if (C.job) C.job.next = r.next; render(); paintNext(); if (msg) toast(msg);
    });
  }
  function trash(id) {
    var t = byId(id); removeTodo(id); render(); paintNext();
    post('trash', { id: id }).then(function (r) {
      if (!r.ok) { if (t) S.todos.push(t); render(); toast(r.error || 'Could not remove it.'); return; }
      if (C.job && r.todo && !r.todo.follow) refreshNext();
      toast(r.todo && r.todo.follow ? 'Follow-up cleared.' : 'Removed.', r.todo && !r.todo.follow ? function () { post('restore', { id: id }).then(function (r2) { if (r2.ok) { S.todos.push(withJob(r2.todo)); render(); refreshNext(); } }); } : null);
    });
  }
  function refreshNext() { if (!C.job) return; post('list', { job: C.job.slug }).then(function (r) { if (r.ok) { S.todos = r.todos.map(withJob); var open = S.todos.filter(function (t) { return !t.done && !t.wait; }).sort(sortTodos); C.job.next = open.length ? { id: open[0].id, t: open[0].title, due: open[0].due, who: open[0].who_name, follow: open[0].follow } : null; render(); paintNext(); } }); }

  function onClick(e) {
    var b;
    if ((b = e.target.closest('[data-done]'))) { var t = byId(b.getAttribute('data-done')); if (t) setDone(t.id, !t.done); return; }
    if ((b = e.target.closest('[data-next-done]'))) { var id = b.getAttribute('data-next-done'); post('done', { id: id }).then(function (r) { if (!r.ok) { toast(r.error || 'Could not save that.'); return; } C.job.next = r.next; if (r.todo && !r.todo.follow) replaceTodo(r.todo); paintNext(); toast('Done.', r.todo && r.todo.follow ? null : function () { post('undone', { id: id }).then(function (r2) { if (r2.ok) { C.job.next = r2.next; paintNext(); } }); }); }); return; }
    if ((b = e.target.closest('[data-det]'))) { var id2 = b.getAttribute('data-det'); S.det = S.det === id2 ? null : id2; S.adding = null; render(); return; }
    if ((b = e.target.closest('[data-grp]'))) { var k = b.getAttribute('data-grp'); var cur = b.getAttribute('aria-expanded') === 'true'; S.open[k] = !cur; store('wt-open', S.open); render(); return; }
    if ((b = e.target.closest('[data-sug]'))) { S.sugOpen = !S.sugOpen; store('wt-sug', S.sugOpen); render(); return; }
    if ((b = e.target.closest('[data-acc]'))) { var sid = b.getAttribute('data-acc'); post('sug_accept', { id: sid }).then(function (r) { if (!r.ok) { toast(r.error || 'Could not add it.'); return; } S.sug = S.sug.filter(function (s) { return s.id !== sid; }); if (r.todo && r.todo.kind === 'cost') { render(); toast('Now counts on ' + (r.todo.job_name || 'the job') + ' costs. QuickBooks unchanged.'); return; } S.todos.push(withJob(r.todo)); render(); toast('Added to the list.'); }); return; }
    if ((b = e.target.closest('[data-dis]'))) { var sid2 = b.getAttribute('data-dis'); post('sug_dismiss', { id: sid2 }).then(function (r) { if (!r.ok) { toast(r.error || 'Could not dismiss it.'); return; } S.sug = S.sug.filter(function (s) { return s.id !== sid2; }); render(); }); return; }
    if ((b = e.target.closest('[data-adding]'))) { startAdd(undefined, b.getAttribute('data-stage') || ''); return; }
    if ((b = e.target.closest('[data-add-cancel]'))) { S.adding = null; render(); return; }
    if ((b = e.target.closest('[data-add-go]'))) { submitAdd(); return; }
    if ((b = e.target.closest('[data-add-when]'))) { var n = +b.getAttribute('data-add-when'); S.adding.when = n; S.adding.due = addDays(TODAY, n); S.adding.title = (document.querySelector('.wt-addin') || {}).value || ''; render(); document.querySelector('.wt-addin').focus(); return; }
    if ((b = e.target.closest('[data-add-who]'))) { S.adding.who = b.getAttribute('data-add-who'); S.adding.title = (document.querySelector('.wt-addin') || {}).value || ''; render(); return; }
    if ((b = e.target.closest('[data-add-vis]'))) { S.adding.vis = !S.adding.vis; S.adding.title = (document.querySelector('.wt-addin') || {}).value || ''; render(); return; }
    if ((b = e.target.closest('[data-when]'))) { var id3 = b.getAttribute('data-for'); update(id3, { due: addDays(TODAY, +b.getAttribute('data-when')) }); return; }
    if ((b = e.target.closest('[data-who]'))) { var id4 = b.getAttribute('data-for'), w = b.getAttribute('data-who'), t4 = byId(id4); update(id4, { who: t4 && t4.who === w ? '' : w, wait: '' }); return; }
    if ((b = e.target.closest('[data-vis]'))) { var t5 = byId(b.getAttribute('data-vis')); if (t5) update(t5.id, { client_vis: t5.client_vis ? '0' : '1' }, t5.client_vis ? 'Hidden from the client again.' : 'The client will see this on their page.'); return; }
    if ((b = e.target.closest('[data-gate]'))) { var t7 = byId(b.getAttribute('data-gate')); if (t7) update(t7.id, { gate: t7.gate ? '0' : '1' }, t7.gate ? 'No longer marked as holding up the permit.' : 'Marked: holds up the permit.'); return; }   // v4.3
    if ((b = e.target.closest('[data-top]'))) { var t6 = byId(b.getAttribute('data-top')); if (!t6) return; if (!t6.top && topCount() >= 3) { toast('Three is the point. Take one out of the Top 3 first.'); return; } update(t6.id, { top: t6.top ? '0' : '1' }); return; }
    if ((b = e.target.closest('[data-trash]'))) { trash(b.getAttribute('data-trash')); return; }
    if ((b = e.target.closest('[data-nadd]'))) { addNote(b.getAttribute('data-nadd')); return; }   // N1
    if ((b = e.target.closest('[data-tpl-pick]'))) { S.tplPick = { id: '', a: {} }; S.adding = null; render(); return; }
    if ((b = e.target.closest('[data-tpl-cancel]'))) { S.tplPick = null; render(); return; }
    if ((b = e.target.closest('[data-tpl-id]'))) { S.tplPick = { id: b.getAttribute('data-tpl-id'), a: {} }; render(); return; }
    if ((b = e.target.closest('[data-tpl-go]'))) {
      var data = { tpl: S.tplPick.id, job: C.job.slug };
      document.querySelectorAll('[data-anch]').forEach(function (i) { if (i.value) data['a_' + i.getAttribute('data-anch')] = i.value; });
      post('tpl_apply', data).then(function (r) { if (!r.ok) { toast(r.error || 'Could not load it.'); return; } S.tplPick = null; S.todos = r.todos.map(withJob); C.job.tpl = r.tpl; C.job.next = r.next; S.open = {}; render(); paintNext(); toast(r.n + ' to-dos added.'); });
      return;
    }
    // templates screen
    if (TP) {
      if ((b = e.target.closest('[data-tsel]'))) { if (tdirty && !confirm('Leave without saving the changes to this template?')) return; tsel = b.getAttribute('data-tsel'); tdraft = null; tdirty = false; tmode = null; render(); return; }
      if ((b = e.target.closest('[data-tnew]'))) { if (tdirty && !confirm('Leave without saving the changes to this template?')) return; tsel = ''; tdraft = { id: '', name: '', kind: 'other', uses: 0, stages: [{ name: 'Steps', steps: [{ title: '', from: 'start', days: 0, who: 'owner', client_vis: false }] }] }; tdirty = true; tmode = null; render(); var ni = document.querySelector('[data-tname]'); if (ni) ni.focus(); return; }
      if ((b = e.target.closest('[data-tcopy]'))) { tmode = { kind: 'copy', into: b.getAttribute('data-into') || '', job: '', name: '' }; render(); return; }
      if ((b = e.target.closest('[data-tuse]'))) { if (tdirty) { toast('Save the template first.'); return; } tmode = { kind: 'use', job: '', a: {} }; render(); return; }
      if ((b = e.target.closest('[data-tmode-cancel]'))) { tmode = null; render(); return; }
      if ((b = e.target.closest('[data-tsave]'))) { tplSave(); return; }
      if ((b = e.target.closest('[data-tdel]'))) { if (!tdraft || !tdraft.id) { tdraft = null; tdirty = false; tsel = null; render(); return; } if (!confirm('Remove the template "' + tdraft.name + '"? Jobs that already loaded it keep their to-dos.')) return; post('tpl_trash', { id: tdraft.id }).then(function (r) { if (!r.ok) { toast(r.error || 'Could not remove it.'); return; } TP.templates = r.templates; tsel = null; tdraft = null; tdirty = false; render(); toast('Template removed.'); }); return; }
      if ((b = e.target.closest('[data-sadd]'))) { tdraft.stages.push({ name: '', steps: [] }); tdirty = true; render(); return; }
      if ((b = e.target.closest('[data-sdel]'))) { tdraft.stages.splice(+b.getAttribute('data-sdel'), 1); tdirty = true; render(); return; }
      if ((b = e.target.closest('[data-stadd]'))) { var st = tdraft.stages[+b.getAttribute('data-stadd')]; var last = st.steps[st.steps.length - 1]; st.steps.push({ title: '', from: last ? last.from : 'start', days: last ? last.days : 0, who: 'owner', client_vis: false }); tdirty = true; render(); return; }
      if ((b = e.target.closest('[data-stdel]'))) { var p = b.getAttribute('data-stdel').split('.'); tdraft.stages[+p[0]].steps.splice(+p[1], 1); tdirty = true; render(); return; }
      if ((b = e.target.closest('[data-tuse-go]'))) {
        var sel = document.querySelector('[data-tjob]'); if (!sel || !sel.value) { toast('Pick a job first.'); return; }
        var d = { tpl: tdraft.id, job: sel.value }; document.querySelectorAll('[data-anch]').forEach(function (i) { if (i.value) d['a_' + i.getAttribute('data-anch')] = i.value; });
        post('tpl_apply', d).then(function (r) { if (!r.ok) { toast(r.error || 'Could not load it.'); return; } tmode = null; render(); toast(r.n + ' to-dos added to the job.'); }); return;
      }
      if ((b = e.target.closest('[data-tcopy-go]'))) {
        var sel2 = document.querySelector('[data-tjob]'); if (!sel2 || !sel2.value) { toast('Pick a job first.'); return; }
        var nm = document.querySelector('[data-tcopy-name]');
        post('tpl_from_job', { job: sel2.value, name: nm ? nm.value : '', kind: tdraft ? tdraft.kind : 'other', into: tmode.into || '' }).then(function (r) { if (!r.ok) { toast(r.error || 'Could not make it.'); return; } TP.templates = r.templates; tsel = r.tpl.id; tdraft = null; tdirty = false; tmode = null; render(); toast('Template ' + (tmode && tmode.into ? 'refreshed' : 'made') + ' from the job.'); }); return;
      }
    }
  }
  function onChange(e) {
    var el = e.target, id;
    if ((id = el.getAttribute('data-due'))) { if (el.value) update(id, { due: el.value }); return; }
    if ((id = el.getAttribute('data-wait')) !== null && el.hasAttribute('data-wait')) { update(el.getAttribute('data-wait'), { wait: el.value, who: el.value ? '' : undefined }); return; }
    if (el.hasAttribute('data-repeat')) { update(el.getAttribute('data-repeat'), { repeat: el.value }); return; }
    if (el.hasAttribute('data-note')) { update(el.getAttribute('data-note'), { note: el.value }, 'Note saved.'); return; }
    if (el.hasAttribute('data-ctitle')) { update(el.getAttribute('data-ctitle'), { client_title: el.value.trim() }, 'Saved. That is what the client reads.'); return; }   // v4.2
    if (el.hasAttribute('data-add-date')) { S.adding.due = el.value; S.adding.when = null; return; }
    if (el.hasAttribute('data-add-job')) { S.adding.job = el.value; return; }
    if (el.hasAttribute('data-anch') && S.tplPick) { S.tplPick.a[el.getAttribute('data-anch')] = el.value; return; }
    if (el.hasAttribute('data-anch') && tmode) { tmode.a[el.getAttribute('data-anch')] = el.value; return; }
    if (el.hasAttribute('data-tjob') && tmode) { tmode.job = el.value; return; }
    if (el.hasAttribute('data-tcopy-name') && tmode) { tmode.name = el.value; return; }
    if (TP && tdraft) {
      if (el.hasAttribute('data-tname')) { tdraft.name = el.value; tdirty = true; enableSave(); return; }
      if (el.hasAttribute('data-sname')) { tdraft.stages[+el.getAttribute('data-sname')].name = el.value; tdirty = true; enableSave(); return; }
      if (el.hasAttribute('data-st')) { tplPath(el.getAttribute('data-st'), el.type === 'checkbox' ? el.checked : el.value); if (/\.client_vis$/.test(el.getAttribute('data-st'))) render(); enableSave(); return; }   // v4.2: show or hide the client's words
    }
  }
  function enableSave() { var b = document.querySelector('[data-tsave]'); if (b) { b.disabled = false; b.textContent = 'Save changes'; } }
  function onKey(e) {
    if (e.key === 'Enter' && e.target.classList && e.target.classList.contains('wt-addin')) { e.preventDefault(); submitAdd(); }
    if (e.key === 'Escape') { if (S.adding) { S.adding = null; render(); } else if (S.det) { S.det = null; render(); } else if (S.tplPick) { S.tplPick = null; render(); } }
  }

  // ---------- start ----------
  function start() {
    document.body.classList.add('wt-on');
    var page = C.page || '';
    if (page === 'today.php') {
      root = document.getElementById('wt-today'); if (!root) return; mode = 'today';
      S.todos = (C.todos || []).map(withJob); S.sug = C.suggestions || [];
      // the legacy cards below keep their place; give the strip something to point at
      var oldHero = document.querySelector('main .hero'); if (oldHero) oldHero.classList.add('wt-hide');
      document.querySelectorAll('main .card h3').forEach(function (h) { var t = h.textContent || ''; var c = h.closest('.card'); if (!c) return; if (/signature/i.test(t)) c.id = 'wt-c-sig'; else if (/Unread/i.test(t)) c.id = 'wt-c-msgs'; else if (/collect/i.test(t)) c.id = 'wt-c-due'; else if (/This week/i.test(t)) c.id = 'wt-c-week'; });
      render();
    } else if (C.job && page === 'admin.php') {
      S.todos = (C.job.todos || []).map(withJob);
      if (C.tab === 'todos') {
        var box = document.getElementById('wt-page'), main = document.querySelector('.shell > main');
        if (!box || !main) return;
        var fl = main.querySelector('.flash'); if (fl && fl.nextSibling) main.insertBefore(box, fl.nextSibling); else main.insertBefore(box, main.firstChild);
        box.hidden = false; root = box; mode = 'job'; document.title = 'To-dos - ' + C.job.name;
        var side = document.querySelector('aside.side'); if (side) side.querySelectorAll('a.on').forEach(function (a) { if (!/tab=todos/.test(a.getAttribute('href') || '')) a.classList.remove('on'); });
        render();
      }
      // the Overview prints after job_shell.js has moved it; wait for that
      var tries = 0, tm = setInterval(function () { tries++; var hero = document.querySelector('#wj-overview:not([hidden]) .wj-hero'); if (hero) { clearInterval(tm); paintNext(); } else if (tries > 40) clearInterval(tm); }, 50);
      // the To-dos link gets its own icon
      var lnk = document.querySelector('aside.side a[href*="tab=todos"] .si'); if (lnk) { lnk.innerHTML = '<svg class="wj-i" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="3"/><path d="M8 12l3 3 5-6"/></svg>'; lnk.classList.add('wj-si'); }
    } else if (page === 'todos.php' && TP) {
      root = document.getElementById('wt-templates'); if (!root) return; mode = 'templates'; render();
    }
    document.addEventListener('click', onClick);
    document.addEventListener('change', onChange);
    document.addEventListener('input', function (e) { var el = e.target; if (el && el.hasAttribute && el.hasAttribute('data-nd')) S.nd[el.getAttribute('data-nd')] = el.value; });   // N1: keep a half-typed note
    document.addEventListener('keydown', onKey);
  }
  try { if (document.readyState !== 'loading') start(); else document.addEventListener('DOMContentLoaded', start); } catch (e) { if (window.console) console.warn('To-dos switched off:', e); }
})();
