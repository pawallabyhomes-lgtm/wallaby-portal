/* costs.js (pack v3.5) - the job Costs page, the Overview margin tile, and Setup > Job costs. Owner only (the server
   only prints window.WP_COSTS / WP_COSTS_SETUP for an owner). Nothing here talks to QuickBooks; costs.php does the
   reading, and never any writing. */
(function () {
  'use strict';
  var C = window.WP_COSTS || null, SU = window.WP_COSTS_SETUP || null;
  if (!C && !SU) return;
  var CFG = C || SU;
  var root = null, mode = '', S = { panel: null, open: {}, edit: null, busy: false, ov: SU ? SU.overview : null };

  // ---------- helpers ----------
  function $(sel, el) { return (el || document).querySelector(sel); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function m0(n) { n = Number(n) || 0; return (n < 0 ? '-' : '') + '$' + Math.round(Math.abs(n)).toLocaleString('en-US'); }
  function m2(n) { n = Number(n) || 0; return (n < 0 ? '-' : '') + '$' + Math.abs(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
  function dfmt(s) { if (!s) return ''; var p = s.split('-'); if (p.length !== 3) return s; var d = new Date(+p[0], +p[1] - 1, +p[2]); return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric' }) + (+p[0] !== new Date().getFullYear() ? ', ' + p[0] : ''); }
  function catName(k) { return (CFG.cats && CFG.cats[k]) || k; }
  var toastEl = null, toastUndo = null, toastTm = null;
  function toast(msg, undo) {
    if (!toastEl) { toastEl = document.createElement('div'); toastEl.className = 'wc-toast'; toastEl.innerHTML = '<span></span><button type="button">Undo</button>'; document.body.appendChild(toastEl); toastEl.querySelector('button').addEventListener('click', function () { if (toastUndo) toastUndo(); hideToast(); }); }
    toastEl.querySelector('span').textContent = msg; toastUndo = undo || null; toastEl.querySelector('button').hidden = !undo; toastEl.hidden = false;
    clearTimeout(toastTm); toastTm = setTimeout(hideToast, undo ? 9000 : 4500);
  }
  function hideToast() { if (toastEl) toastEl.hidden = true; toastUndo = null; }
  function post(data, cb, fd) {
    var body = fd || new FormData();
    if (!fd) Object.keys(data).forEach(function (k) { if (data[k] != null) body.append(k, data[k]); });
    body.append('csrf', CFG.csrf); if (C && C.job && !body.has('job')) body.append('job', C.job.slug);
    S.busy = true;
    return fetch(CFG.endpoint || 'costs.php', { method: 'POST', body: body, credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The portal did not answer.' }; }); })
      .then(function (j) { S.busy = false; if (!j.ok) { toast(j.error || 'That did not save.'); return null; } if (cb) cb(j); return j; })
      .catch(function () { S.busy = false; toast('No connection. Try again.'); return null; });
  }
  function apply(j) { if (!C || !C.job) return; if (j.summary) C.job.summary = j.summary; if (j.unassigned) C.job.unassigned = j.unassigned; if (j.hours) C.job.hours = j.hours; if (j.settings) C.job.settings = j.settings; C.job.has = !!(C.job.summary && C.job.summary.n_lines); render(); }

  // ---------- the job Costs page ----------
  function tiles(s) {
    var mp = (s.margin_pct == null || (!s.planned && !s.spent)) ? '' : s.margin_pct + '%';
    var co = s.co ? '<em>' + (s.co > 0 ? '+ ' : '') + m0(s.co) + ' in change orders</em>' : '<em>The contract on the job</em>';
    return '<div class="wc-sum">' +
      '<div><small>Contract</small><strong>' + m0(s.contract) + '</strong>' + co + '</div>' +
      '<div><small>Planned cost</small><strong>' + m0(s.planned) + '</strong><em>From the quote, awarded bids and your lines</em></div>' +
      '<div><small>Spent so far</small><strong>' + m0(s.spent) + '</strong><em>' + (s.synced ? 'QuickBooks, ' + esc(s.synced) : 'Nothing from QuickBooks yet') + '</em></div>' +
      '<div><small>Expected margin</small><strong>' + (mp || '&ndash;') + '</strong><em>' + (s.contract <= 0 ? 'Add the contract on Payments' : (mp ? m0(s.margin) + ' at today’s numbers' : 'Set up the lines to see it')) + '</em></div></div>';
  }
  function carry(s) {
    if (!s.spent && !s.paid) return '';
    var t = 'Client has paid ' + m0(s.paid) + ' so far (' + esc(s.paid_src) + ') and you have spent ' + m0(s.spent) + ', so ';
    t += s.carrying > 0 ? 'you are carrying ' + m0(s.carrying) : 'you are ' + m0(-s.carrying) + ' ahead';
    if (s.next && (s.next.due || s.next.label)) { var isDate = /^\d{4}-\d{2}-\d{2}$/.test(s.next.due || ''); t += ' until the next draw' + (s.next.amount ? ' of ' + m0(s.next.amount) : '') + (isDate ? ' on ' + dfmt(s.next.due) : (s.next.label ? ' (' + esc(s.next.label) + (s.next.due ? ', ' + esc(s.next.due.charAt(0).toLowerCase() + s.next.due.slice(1)) : '') + ')' : '')); }
    return '<p class="wc-note wc-carry">' + t + '.</p>';
  }
  function pace(s) {
    if (s.pace == null) return '';
    var prog = s.progress && s.progress.total ? Math.round(s.progress.done / s.progress.total * 100) : null;
    return '<div class="wc-pace"><span>Spent ' + s.pace + '% of the plan</span><span class="track"><i style="width:' + Math.min(s.pace, 100) + '%"></i>' + (prog != null ? '<b style="left:' + prog + '%" title="Job progress"></b>' : '') + '</span>' + (prog != null ? '<span>Job about ' + prog + '% done (' + s.progress.done + ' of ' + s.progress.total + ' steps)</span>' : '') + '</div>';
  }
  function unasBox(list, slug) {
    if (!list || !list.length) return '';
    return '<div class="wc-unas"><h5>' + list.length + ' purchase' + (list.length > 1 ? 's' : '') + ' in QuickBooks with no job yet</h5><p>They look like this job. Counting one here changes nothing in QuickBooks; the portal just remembers which job it belongs to.</p>' +
      list.slice(0, 8).map(function (u) { return '<div class="wc-ua"><div><b>' + esc(u.name || u.type || 'Purchase') + ' · ' + m2(u.amount) + '</b><small>' + esc(dfmt(u.date)) + (u.memo ? ' · ' + esc(u.memo) : '') + (u.guess && u.guess.why ? ' · ' + esc(u.guess.why) : '') + '</small></div><div class="wc-acts"><button type="button" class="wc-btn" data-assign="' + esc(u.key) + '">Count it on this job</button><button type="button" class="wc-btn gh" data-notjob="' + esc(u.key) + '">Not this job</button></div></div>'; }).join('') +
      (list.length > 8 ? '<p class="wc-more"><a href="costs.php?screen=costs">' + (list.length - 8) + ' more on Setup &rsaquo; Job costs</a></p>' : '') + '</div>';
  }
  function lineRow(l) {
    var p = l.planned ? Math.min(100, Math.round(l.spent / l.planned * 100)) : (l.spent > 0 ? 100 : 0);
    var open = !!S.open[l.id];
    var src = l.src === 'bid' ? '<span class="bid">' + esc(l.src_label) + '</span>' : esc(l.src_label || '');
    var h = '<tr class="' + (l.over ? 'over' : '') + (open ? ' isopen' : '') + '" data-line="' + esc(l.id) + '"><td class="what"><button type="button" class="wc-lbl" data-open="' + esc(l.id) + '">' + esc(l.label) + '</button><small>' + src + (l.note ? ' · ' + esc(l.note) : '') + '</small></td>';
    h += '<td class="n">' + (S.edit === l.id ? '<input type="text" inputmode="decimal" class="wc-in wc-pl" value="' + esc(l.planned || '') + '" data-plan="' + esc(l.id) + '" aria-label="Planned amount">' : '<button type="button" class="wc-num" data-plan-edit="' + esc(l.id) + '" title="Change the planned amount">' + m0(l.planned) + '</button>') + '</td>';
    h += '<td class="n"><button type="button" class="wc-num" data-open="' + esc(l.id) + '" title="What is in this line">' + m0(l.spent) + '</button></td>';
    h += '<td class="barcell"><div class="bar"><i style="width:' + p + '%"></i></div></td>';
    h += '<td class="n left">' + (l.over ? m0(-l.left) + ' over' : (l.planned ? m0(l.left) : (l.spent ? '<span class="wc-muted">no plan</span>' : '&ndash;'))) + '</td></tr>';
    if (open) h += '<tr class="wc-det"><td colspan="5">' + lineDetail(l) + '</td></tr>';
    return h;
  }
  function lineDetail(l) {
    var s = C.job.summary, opts = s.lines.map(function (x) { return '<option value="' + esc(x.id) + '"' + (x.id === l.id ? ' selected' : '') + '>' + esc(x.label) + '</option>'; }).join('');
    var h = '<div class="wc-dl">';
    if (!l.entries.length && !(l.cat === 'labor' && s.hours.total)) h += '<p class="wc-muted">Nothing spent on this line yet.</p>';
    if (l.cat === 'labor' && s.hours.total) h += '<div class="wc-e"><span class="d">Hours</span><span class="w">' + s.hours.total + ' hours logged at ' + m0(s.hours.rate) + '/hr</span><span class="a">' + m2(s.hours.cost) + '</span><span class="x"><button type="button" class="wc-lnk" data-panel="hours">See the log</button></span></div>';
    l.entries.forEach(function (e) {
      h += '<div class="wc-e"><span class="d">' + esc(dfmt(e.date)) + '</span><span class="w">' + esc(e.name || (e.kind === 'qb' ? 'Purchase' : 'By hand')) + (e.memo ? ' <small>' + esc(e.memo) + '</small>' : '') + ' <small class="src">' + esc(e.src) + (e.auto ? ', matched by customer' : '') + '</small></span><span class="a">' + m2(e.amount) + '</span>' +
        '<span class="x"><select class="wc-sel" data-move="' + esc(e.kind + ':' + e.key) + '" aria-label="Move to another line">' + opts + '</select>' + (e.kind === 'qb' ? '<button type="button" class="wc-lnk" data-notjob="' + esc(e.key) + '">Not this job</button>' : '<button type="button" class="wc-lnk" data-mremove="' + esc(e.key) + '">Remove</button>') + '</span></div>';
    });
    h += '<div class="wc-dlacts"><button type="button" class="wc-lnk" data-rename="' + esc(l.id) + '">Rename</button><button type="button" class="wc-lnk" data-panel="manual" data-preline="' + esc(l.id) + '">Add a cost here</button>' + (l.src !== 'quote' && l.src !== 'bid' ? '<button type="button" class="wc-lnk warn" data-lremove="' + esc(l.id) + '">Remove this line</button>' : '') + '</div></div>';
    return h;
  }
  function table(s) {
    if (!s.n_lines) return '<div class="wc-card wc-empty"><h4>No cost lines yet</h4><p>Start from the quote and the bids you awarded, or from a plain list for this kind of job. You can change every line after.</p><p><button type="button" class="wc-btn primary" data-act="seed">Set up the lines</button></p></div>';
    var h = '<div class="wc-card tight"><div class="wc-tabwrap"><table class="wc-tab"><thead><tr><th>What</th><th class="n">Planned</th><th class="n">Spent</th><th class="barcell"></th><th class="n">Left</th></tr></thead><tbody>';
    h += s.lines.map(lineRow).join('');
    h += '<tr class="total"><td>Total</td><td class="n">' + m0(s.planned) + '</td><td class="n">' + m0(s.spent) + '</td><td></td><td class="n">' + m0(s.planned - s.spent) + '</td></tr></tbody></table></div></div>';
    return h;
  }
  function actions(s) {
    return '<div class="wc-actions">' +
      '<button type="button" class="wc-btn" data-panel="line">+ Add a line</button>' +
      '<button type="button" class="wc-btn" data-panel="manual">+ Add a cost by hand</button>' +
      '<button type="button" class="wc-btn" data-panel="hours">+ Log hours</button>' +
      '<button type="button" class="wc-btn gh" data-panel="settings">Job settings</button>' +
      '<a class="wc-btn gh" href="costs.php?screen=costs">Import from QuickBooks</a>' +
      (s.n_lines ? '<button type="button" class="wc-btn gh" data-act="seed" title="Add any quote line or awarded bid that is not here yet">Refresh from quote and bids</button>' : '') + '</div>';
  }
  function panel() {
    if (!S.panel) return '';
    var s = C.job.summary, today = CFG.today;
    var lineOpts = function (sel) { return s.lines.map(function (x) { return '<option value="' + esc(x.id) + '"' + (x.id === sel ? ' selected' : '') + '>' + esc(x.label) + '</option>'; }).join(''); };
    var catOpts = Object.keys(CFG.cats || {}).map(function (k) { return '<option value="' + k + '">' + esc(CFG.cats[k]) + '</option>'; }).join('');
    var h = '<div class="wc-panel" data-pn="' + S.panel + '">';
    if (S.panel === 'line') h += '<h5>Add a line</h5><div class="wc-form"><label>What<input type="text" name="label" maxlength="90" placeholder="Retaining wall"></label><label>Kind<select name="cat">' + catOpts + '</select></label><label>Planned<input type="text" inputmode="decimal" name="planned" placeholder="0"></label><label class="grow">Note<input type="text" name="note" maxlength="160" placeholder="optional"></label><div class="btns"><button type="button" class="wc-btn primary" data-submit="line_add">Add the line</button><button type="button" class="wc-btn gh" data-panel="">Cancel</button></div></div>';
    if (S.panel === 'manual') h += '<h5>Add a cost by hand</h5><p class="wc-muted">For a cost that is not in QuickBooks, or not yet. It stays in the portal only.</p><div class="wc-form"><label>Date<input type="date" name="date" value="' + today + '"></label><label>Who you paid<input type="text" name="vendor" maxlength="80" placeholder="Home Depot"></label><label>Amount<input type="text" inputmode="decimal" name="amount" placeholder="0.00"></label><label>Line<select name="line">' + lineOpts(S.preline) + '</select></label><label class="grow">Note<input type="text" name="note" maxlength="160" placeholder="optional"></label><div class="btns"><button type="button" class="wc-btn primary" data-submit="manual_add">Add it</button><button type="button" class="wc-btn gh" data-panel="">Cancel</button></div></div>';
    if (S.panel === 'hours') {
      h += '<h5>Crew hours</h5><div class="wc-form"><label>Date<input type="date" name="date" value="' + today + '"></label><label>Who<input type="text" name="who" maxlength="60" placeholder="Miguel, or Crew"></label><label>Hours<input type="text" inputmode="decimal" name="hours" placeholder="8"></label><label>Rate<input type="text" inputmode="decimal" name="rate" placeholder="' + esc(s.hours.rate) + '"></label><label class="grow">Note<input type="text" name="note" maxlength="160" placeholder="optional"></label><div class="btns"><button type="button" class="wc-btn primary" data-submit="hours_add">Log it</button><button type="button" class="wc-btn gh" data-panel="">Close</button></div></div>';
      var hs = (C.job.hours || []).slice().reverse();
      if (hs.length) h += '<div class="wc-hlog">' + hs.map(function (x) { return '<div class="wc-e"><span class="d">' + esc(dfmt(x.date)) + '</span><span class="w">' + esc(x.who) + (x.note ? ' <small>' + esc(x.note) + '</small>' : '') + '</span><span class="a">' + x.hours + ' h' + (x.rate ? ' at ' + m0(x.rate) : '') + '</span><span class="x"><button type="button" class="wc-lnk" data-hremove="' + esc(x.id) + '">Remove</button></span></div>'; }).join('') + '</div>';
    }
    if (S.panel === 'settings') {
      var st = C.job.settings || {};
      h += '<h5>Job settings</h5><p class="wc-muted">The QuickBooks customer this job’s purchases are tagged to. Type it exactly as QuickBooks shows it (for a sub-customer: Parent : Job). Purchases tagged to that customer count here on their own.</p><div class="wc-form"><label class="grow">QuickBooks customer<input type="text" name="qb_customer" list="wc-custs" maxlength="120" value="' + esc(st.qb_customer || '') + '" placeholder="Alex Mason : Pool and Deck Install"><datalist id="wc-custs"></datalist></label><label>Costs from<input type="date" name="start" value="' + esc(st.start || '') + '" title="For a repeat client: purchases before this date belong to the earlier job"></label><label>Labor rate<input type="text" inputmode="decimal" name="labor_rate" value="' + esc(st.labor_rate || '') + '" placeholder="' + esc(s.hours.rate) + '"></label><div class="btns"><button type="button" class="wc-btn primary" data-submit="settings">Save</button><button type="button" class="wc-btn gh" data-panel="">Cancel</button></div></div>';
    }
    return h + '</div>';
  }
  function renderJob() {
    var s = C.job.summary;
    var qc = s.qb_customer ? 'QuickBooks customer: ' + esc(s.qb_customer) : '<button type="button" class="wc-lnk" data-panel="settings">Match this job to its QuickBooks customer</button>';
    var h = '<div class="wc-ttl"><h3>Costs</h3><p>' + esc(C.job.name) + ' · ' + qc + '</p></div>';
    h += tiles(s) + carry(s) + pace(s) + unasBox(C.job.unassigned, C.job.slug) + panel() + table(s) + actions(s);
    h += '<p class="wc-note">Planned numbers come from the quote’s cost lines and the sub bids you awarded under Subs &amp; bids, plus any line you add. Spent comes from QuickBooks, read only: purchases already tagged to this job’s customer count automatically, and any you count here are remembered by the portal. Crew hours logged on the job add the labor line. Expected margin uses the larger of planned and spent on every line, so it never flatters you.</p>';
    root.innerHTML = h;
    var pl = root.querySelector('input[data-plan]'); if (pl) { pl.focus(); pl.select(); }
    if (S.panel && S.focus) { var f = root.querySelector('.wc-panel input, .wc-panel select'); if (f) f.focus(); S.focus = false; }
    if (S.panel === 'settings' && s.qb_linked) post({ act: 'customers' }, function (j) { var dl = document.getElementById('wc-custs'); if (dl) dl.innerHTML = (j.customers || []).map(function (c) { return '<option value="' + esc(c.name) + '"></option>'; }).join(''); });
  }

  // ---------- the Overview tile ----------
  function paintTile() {
    var stats = $('#wj-overview:not([hidden]) .wj-stats'); if (!stats || stats.querySelector('.wc-tile')) return;
    var b = C.job.brief, tile = document.createElement('div'); tile.className = 'wc-tile';
    if (b && b.pct != null) tile.innerHTML = '<small>Expected margin</small><strong>' + b.pct + '%</strong><em>' + m0(b.amount) + ' · <a href="admin.php?job=' + encodeURIComponent(C.job.slug) + '&tab=costs">Costs</a></em>';
    else tile.innerHTML = '<small>Expected margin</small><strong class="wj-sm">Not set up</strong><em><a href="admin.php?job=' + encodeURIComponent(C.job.slug) + '&tab=costs">Set up costs &rsaquo;</a></em>';
    var paid = stats.children[1]; if (paid && paid.nextSibling) stats.insertBefore(tile, paid.nextSibling); else stats.appendChild(tile);
    stats.classList.add('wc-five');
  }

  // ---------- Setup > Job costs ----------
  function renderSetup() {
    var ov = S.ov, qb = SU.qb, h = '';
    h += '<div class="wc-ttl"><h3>Job costs</h3><p>What each job is costing you against what you planned, fed by QuickBooks, read only.</p></div>';
    if (SU.flash) h += '<div class="wc-flash ' + SU.flash[0] + '">' + esc(SU.flash[1]) + '</div>';
    // QuickBooks
    h += '<div class="wc-card"><h4>QuickBooks</h4>';
    if (qb.connected) {
      h += '<p>Linked to <b>' + esc((qb.tokens && qb.tokens.company) || 'your company') + '</b> since ' + esc(qb.tokens ? qb.tokens.since : '') + '. ' + (ov.settings.qb && ov.settings.qb.last_pull ? 'Last pulled ' + esc(ov.settings.qb.last_pull) + '.' : 'Not pulled yet.') + ' The portal pulls on its own when a Costs screen opens and the last pull is over six hours old. Read only: the portal never writes to QuickBooks.' + (qb.tokens ? ' Intuit asks you to approve again around ' + esc(qb.tokens.refresh_expires) + ' if the link sits unused.' : '') + '</p>';
      h += '<form method="post" action="qb_connect.php" class="wc-inline"><input type="hidden" name="csrf" value="' + esc(CFG.csrf) + '"><input type="hidden" name="act" value="pull"><button type="submit" class="wc-btn">Pull now</button></form> ';
      h += '<form method="post" action="qb_connect.php" class="wc-inline" data-confirm="Disconnect QuickBooks? Costs already counted on jobs stay as they are."><input type="hidden" name="csrf" value="' + esc(CFG.csrf) + '"><input type="hidden" name="act" value="disconnect"><button type="submit" class="wc-btn gh">Disconnect</button></form>';
    } else if (qb.app) {
      h += '<p>The app is saved. Press Connect, sign in to QuickBooks, and approve the read-only link once.</p><form method="post" action="qb_connect.php" class="wc-inline"><input type="hidden" name="csrf" value="' + esc(CFG.csrf) + '"><input type="hidden" name="act" value="start"><button type="submit" class="wc-btn primary">Connect QuickBooks</button></form> <button type="button" class="wc-btn gh" data-toggle="wc-appform">Change the app keys</button>';
    } else {
      h += '<p>Not linked yet. Until it is, import a report (below) whenever you want fresh numbers.</p><button type="button" class="wc-btn" data-toggle="wc-appform">Set up the link</button>';
    }
    h += '<div id="wc-appform" class="wc-appform"' + (qb.app ? ' hidden' : ' hidden') + '><p class="wc-muted">From your app on developer.intuit.com: Keys &amp; credentials. The redirect URI on that page must be exactly <code>' + esc(qb.redirect) + '</code>. Both keys are stored outside the web root, 0600, and never shown again.</p><form method="post" action="qb_connect.php" class="wc-form"><input type="hidden" name="csrf" value="' + esc(CFG.csrf) + '"><input type="hidden" name="act" value="setup"><label class="grow">Client ID<input type="text" name="client_id" autocomplete="off" required></label><label class="grow">Client secret<input type="password" name="client_secret" autocomplete="off" required></label><label>Keys<select name="env"><option value="production">Production</option><option value="sandbox">Sandbox (testing)</option></select></label><div class="btns"><button type="submit" class="wc-btn primary">Save the app</button></div></form></div>';
    // import
    var li = ov.settings.last_import;
    h += '<h5 class="wc-sub">Or import a report</h5><p class="wc-muted">In QuickBooks: Reports &rsaquo; <b>Transaction List by Customer</b> &rsaquo; set the date range (the last 3 months is plenty) &rsaquo; Export &rsaquo; Excel. Drop the file here. Purchases tagged to a job’s customer count on it straight away; the rest wait below. Importing the same range twice adds nothing twice.</p>';
    h += '<form class="wc-form wc-import" data-import="1"><label class="grow">Report file<input type="file" name="file" accept=".xlsx,.xlsm,.csv,.txt" required></label><div class="btns"><button type="submit" class="wc-btn primary">Import</button></div></form>';
    if (li) h += '<p class="wc-muted">Last import ' + esc(new Date(li.ts * 1000).toLocaleString('en-US', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })) + (li.file ? ' (' + esc(li.file) + ')' : '') + ': ' + li.new + ' new of ' + li.seen + ' rows, ' + li.matched + ' matched to a job, ' + li.unmatched + ' waiting' + (li.income ? ', ' + li.income + ' invoices or payments (not costs)' : '') + '.</p>';
    h += '</div>';
    // unassigned
    var un = ov.unassigned || [];
    h += '<div class="wc-card"><h4>Purchases with no job yet <span class="ct">' + un.length + '</span></h4>';
    if (!un.length) h += '<p class="wc-muted">Every purchase the portal knows about is counted on a job or marked as overhead.</p>';
    else {
      // purchases that already carry a QuickBooks customer: one tap matches that customer to the job for good
      var custs = {}; un.forEach(function (u) { if (u.customer && u.guess && u.guess.slug) { var k = u.customer + '|' + u.guess.slug; custs[k] = custs[k] || { customer: u.customer, slug: u.guess.slug, n: 0 }; custs[k].n++; } });
      Object.keys(custs).forEach(function (k) { var c = custs[k], jn = (ov.jobs.find(function (j) { return j.slug === c.slug; }) || {}).name || c.slug; h += '<div class="wc-match"><span>' + c.n + ' purchase' + (c.n > 1 ? 's' : '') + ' tagged to <b>' + esc(c.customer) + '</b> in QuickBooks.</span><button type="button" class="wc-btn sm" data-matchcust="' + esc(c.customer) + '" data-matchjob="' + esc(c.slug) + '">Match that customer to ' + esc(jn) + '</button></div>'; });
      var jobOpts = function (sel) { return '<option value="">Pick a job</option>' + ov.jobs.filter(function (j) { return j.active; }).map(function (j) { return '<option value="' + esc(j.slug) + '"' + (j.slug === sel ? ' selected' : '') + '>' + esc(j.name) + '</option>'; }).join(''); };
      h += '<div class="wc-ulist">' + un.slice(0, 60).map(function (u) { return '<div class="wc-ua" data-key="' + esc(u.key) + '"><div><b>' + esc(u.name || u.type || 'Purchase') + ' · ' + m2(u.amount) + '</b><small>' + esc(dfmt(u.date)) + (u.account ? ' · ' + esc(u.account) : '') + (u.memo ? ' · ' + esc(u.memo) : '') + (u.customer ? ' · customer: ' + esc(u.customer) : '') + (u.guess && u.guess.why ? ' · <i>looks like ' + esc((ov.jobs.find(function (j) { return j.slug === u.guess.slug; }) || {}).name || '') + ': ' + esc(u.guess.why) + '</i>' : '') + '</small></div><div class="wc-acts"><select class="wc-sel" data-ujob="' + esc(u.key) + '">' + jobOpts(u.guess ? u.guess.slug : '') + '</select><button type="button" class="wc-btn sm" data-uassign="' + esc(u.key) + '">Count it</button><button type="button" class="wc-btn gh sm" data-uover="' + esc(u.key) + '" title="Business overhead, not a job">Overhead</button></div></div>'; }).join('') + '</div>';
      if (un.length > 60) h += '<p class="wc-muted">' + (un.length - 60) + ' more after these.</p>';
    }
    h += '</div>';
    // jobs
    h += '<div class="wc-card tight"><h4 class="pad">Jobs</h4><div class="wc-tabwrap"><table class="wc-tab jobs"><thead><tr><th>Job</th><th>QuickBooks customer</th><th class="n">Contract</th><th class="n">Planned</th><th class="n">Spent</th><th class="n">Expected margin</th></tr></thead><tbody>';
    h += ov.jobs.map(function (j) { return '<tr' + (j.active ? '' : ' class="quiet"') + '><td class="what"><a href="admin.php?job=' + encodeURIComponent(j.slug) + '&tab=costs">' + esc(j.name) + '</a><small>' + esc(j.client) + '</small></td><td>' + (j.qb_customer ? esc(j.qb_customer) : '<a class="wc-muted" href="admin.php?job=' + encodeURIComponent(j.slug) + '&tab=costs">not matched</a>') + '</td><td class="n">' + m0(j.contract) + '</td><td class="n">' + (j.has ? m0(j.planned) : '&ndash;') + '</td><td class="n">' + (j.has ? m0(j.spent) : '&ndash;') + '</td><td class="n">' + (j.margin_pct != null ? j.margin_pct + '% <small>' + m0(j.margin) + '</small>' : '&ndash;') + '</td></tr>'; }).join('');
    if (!ov.jobs.length) h += '<tr><td colspan="6" class="wc-muted">No running jobs yet.</td></tr>';
    h += '</tbody></table></div></div>';
    // rate
    h += '<div class="wc-card"><h4>Rates</h4><div class="wc-form"><label>Default labor rate per hour<input type="text" inputmode="decimal" name="labor_rate" value="' + esc(ov.settings.labor_rate) + '"></label><div class="btns"><button type="button" class="wc-btn" data-submit="rate">Save</button></div></div><p class="wc-muted">Used for crew hours on any job that has not set its own rate.</p></div>';
    root.innerHTML = h;
  }

  function render() { if (mode === 'job') renderJob(); else if (mode === 'setup') renderSetup(); }

  // ---------- events ----------
  function form(el) { var o = {}; el.querySelectorAll('input[name],select[name]').forEach(function (i) { o[i.name] = i.value; }); return o; }
  function onClick(e) {
    var t = e.target.closest('[data-panel],[data-act],[data-submit],[data-open],[data-plan-edit],[data-assign],[data-notjob],[data-mremove],[data-hremove],[data-lremove],[data-rename],[data-toggle],[data-uassign],[data-uover],[data-matchcust]');
    if (!t || !root.contains(t)) return;
    if (t.dataset.toggle) { var box = document.getElementById(t.dataset.toggle); if (box) box.hidden = !box.hidden; return; }
    if (t.hasAttribute('data-panel')) { S.panel = t.dataset.panel || null; S.preline = t.dataset.preline || ''; S.focus = true; render(); return; }
    if (t.dataset.open) { S.open[t.dataset.open] = !S.open[t.dataset.open]; render(); return; }
    if (t.dataset.planEdit) { S.edit = t.dataset.planEdit; render(); return; }
    if (t.dataset.act === 'seed') { post({ act: 'seed' }, function (j) { apply(j); toast(j.n ? j.n + ' line' + (j.n > 1 ? 's' : '') + ' added.' : 'Nothing new to add.'); }); return; }
    if (t.dataset.submit) { var pn = t.closest('.wc-panel, .wc-card'); var data = form(pn); data.act = t.dataset.submit; if (data.act === 'rate') { post(data, function (j) { toast('Saved: ' + m0(j.labor_rate) + ' an hour.'); }); return; }
      post(data, function (j) { S.panel = data.act === 'hours_add' ? 'hours' : null; apply(j);
        if (data.act === 'manual_add') toast(m2(j.entry.amount) + ' added.', function () { post({ act: 'manual_remove', id: j.entry.id }, apply); });
        else if (data.act === 'hours_add') toast(j.entry.hours + ' hours logged.', function () { post({ act: 'hours_remove', id: j.entry.id }, apply); });
        else if (data.act === 'settings') toast(j.note || 'Saved.');
        else toast('Added.'); }); return; }
    if (t.dataset.assign) { var k = t.dataset.assign; post({ act: 'assign', key: k }, function (j) { apply(j); toast(esc(j.row.name || 'Purchase') + ' ' + m2(j.row.amount) + ' now counts on this job. QuickBooks unchanged.', function () { post({ act: 'unassign', key: k, undo: 1 }, apply); }); }); return; }
    if (t.dataset.notjob) { var k2 = t.dataset.notjob; post({ act: 'unassign', key: k2 }, function (j) { apply(j); toast('Taken off this job.', function () { post({ act: 'assign', key: k2 }, apply); }); }); return; }
    if (t.dataset.mremove) { var mk = t.dataset.mremove; post({ act: 'manual_remove', id: mk }, function (j) { apply(j); toast('Removed.'); }); return; }
    if (t.dataset.hremove) { post({ act: 'hours_remove', id: t.dataset.hremove }, function (j) { apply(j); toast('Removed.'); }); return; }
    if (t.dataset.lremove) { var lid = t.dataset.lremove; if (!confirm('Remove this line? Anything spent on it moves to Other.')) return; post({ act: 'line_remove', id: lid }, function (j) { delete S.open[lid]; apply(j); toast(j.note || 'Line removed.'); }); return; }
    if (t.dataset.rename) { var l = C.job.summary.lines.find(function (x) { return x.id === t.dataset.rename; }); var nm = prompt('Name this line', l ? l.label : ''); if (nm && nm.trim()) post({ act: 'line_update', id: t.dataset.rename, label: nm.trim() }, function (j) { apply(j); toast('Renamed.'); }); return; }
    if (t.dataset.uassign) { var uk = t.dataset.uassign, sel = root.querySelector('select[data-ujob="' + CSS.escape(uk) + '"]'); var jb = sel ? sel.value : ''; if (!jb) { toast('Pick a job first.'); return; }
      var fd = new FormData(); fd.append('act', 'assign'); fd.append('key', uk); fd.append('job', jb);
      post(null, function (j) { S.ov.unassigned = S.ov.unassigned.filter(function (u) { return u.key !== uk; }); refreshOverview(); toast('Now counts on ' + esc((S.ov.jobs.find(function (x) { return x.slug === jb; }) || {}).name || 'the job') + '. QuickBooks unchanged.', function () { var f2 = new FormData(); f2.append('act', 'unassign'); f2.append('key', uk); f2.append('undo', '1'); post(null, refreshOverview, f2); }); }, fd); return; }
    if (t.dataset.matchcust) { var mj = t.dataset.matchjob, mc = t.dataset.matchcust; var f4 = new FormData(); f4.append('act', 'settings'); f4.append('job', mj); f4.append('qb_customer', mc);
      post(null, function (j) { refreshOverview(); toast(j.note || 'Matched.'); }, f4); return; }
    if (t.dataset.uover) { var ok2 = t.dataset.uover; var f3 = new FormData(); f3.append('act', 'unassign'); f3.append('key', ok2); f3.append('overhead', '1'); post(null, function () { S.ov.unassigned = S.ov.unassigned.filter(function (u) { return u.key !== ok2; }); render(); toast('Marked as overhead.'); }, f3); return; }
  }
  function refreshOverview() { post({ act: 'overview' }, function (j) { S.ov = j.overview; render(); }); }
  function onChange(e) {
    var t = e.target;
    if (t.dataset && t.dataset.move) { var p = t.dataset.move.split(':'); var act = p[0] === 'qb' ? 'row_move' : 'manual_move'; var data = { act: act, line: t.value }; if (p[0] === 'qb') data.key = p.slice(1).join(':'); else data.id = p.slice(1).join(':'); post(data, function (j) { apply(j); toast('Moved.'); }); }
  }
  function onKey(e) {
    var t = e.target;
    if (t.dataset && t.dataset.plan) {
      if (e.key === 'Enter') { e.preventDefault(); var id = t.dataset.plan; post({ act: 'line_update', id: id, planned: t.value }, function (j) { S.edit = null; apply(j); toast('Planned amount saved.'); }); }
      if (e.key === 'Escape') { S.edit = null; render(); }
    } else if (e.key === 'Enter' && t.closest && t.closest('.wc-panel') && t.tagName === 'INPUT' && t.type !== 'file') { e.preventDefault(); var b = t.closest('.wc-panel').querySelector('[data-submit]'); if (b) b.click(); }
    else if (e.key === 'Escape' && S.panel) { S.panel = null; render(); }
  }
  function onBlur(e) { var t = e.target; if (t.dataset && t.dataset.plan && S.edit === t.dataset.plan) { var id = t.dataset.plan, v = t.value; setTimeout(function () { if (S.edit !== id) return; post({ act: 'line_update', id: id, planned: v }, function (j) { S.edit = null; apply(j); }); }, 120); } }
  function onSubmit(e) {
    var f = e.target;
    if (f.dataset && f.dataset.import) { e.preventDefault(); var fd = new FormData(f); fd.append('act', 'import'); var btn = f.querySelector('button'); btn.disabled = true; btn.textContent = 'Reading…';
      post(null, function (j) { S.ov = j.overview; render(); var n = j.import; toast(n.new + ' new of ' + n.seen + ' rows. ' + n.matched + ' matched to a job, ' + n.unmatched + ' waiting.'); }, fd).then(function (r) { if (!r) { btn.disabled = false; btn.textContent = 'Import'; } }); return; }
    if (f.dataset && f.dataset.confirm) { if (!confirm(f.dataset.confirm)) e.preventDefault(); }
  }

  // ---------- start ----------
  function start() {
    document.body.classList.add('wc-on');
    if (SU) { root = document.getElementById('wc-setup'); if (!root) return; mode = 'setup'; render(); }
    else if (C.job && C.page === 'admin.php') {
      if (C.tab === 'costs') {
        var box = document.getElementById('wc-page'), main = document.querySelector('.shell > main'); if (!box || !main) return;
        var fl = main.querySelector('.flash'); if (fl && fl.nextSibling) main.insertBefore(box, fl.nextSibling); else main.insertBefore(box, main.firstChild);
        box.hidden = false; root = box; mode = 'job'; document.title = 'Costs - ' + C.job.name;
        var side = document.querySelector('aside.side'); if (side) side.querySelectorAll('a.on').forEach(function (a) { if (!/tab=costs/.test(a.getAttribute('href') || '')) a.classList.remove('on'); });
        render();
      } else {
        var tries = 0, tm = setInterval(function () { tries++; if ($('#wj-overview:not([hidden]) .wj-stats')) { clearInterval(tm); paintTile(); } else if (tries > 40) clearInterval(tm); }, 50);
      }
      var lnk = document.querySelector('aside.side a[href*="tab=costs"] .si'); if (lnk) { lnk.innerHTML = '<svg class="wj-i" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 20h18M6 16V9M11 16V5M16 16v-7M21 16v-3"/></svg>'; lnk.classList.add('wj-si'); }
    }
    if (!root) return;
    document.addEventListener('click', onClick);
    document.addEventListener('change', onChange);
    document.addEventListener('keydown', onKey);
    document.addEventListener('focusout', onBlur);
    document.addEventListener('submit', onSubmit);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
