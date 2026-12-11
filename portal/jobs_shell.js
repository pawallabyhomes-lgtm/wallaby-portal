/* jobs_shell.js (v3.1, v3.4: the next to-do in the Next step column, v3.6: double-click or double-tap a row to open the job) - the Jobs screen as list and record.
   Reads window.WP_JOBS (written by jobs_shell_inc.php), then MOVES the page's own pieces into new places:
   the top menu into a rail on the left, each job's buttons and forms into the record panel on the right.
   Nothing is re-made, so every link, form and confirm the portal already had keeps working.
   Fails open: if anything it needs is missing, the page stays exactly as the server printed it. */
(function () {
  'use strict';
  var D = window.WP_JOBS;
  if (!D || !D.jobs || !document.querySelector) return;
  var main = document.querySelector('main');
  var bar = document.querySelector('header.bar');
  var secs = Array.prototype.slice.call(document.querySelectorAll('details.dsec'));
  if (!main || !bar || !secs.length) return;

  // ---------- helpers ----------
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function el(tag, cls, html) { var e = document.createElement(tag); if (cls) e.className = cls; if (html != null) e.innerHTML = html; return e; }
  function money(n) { n = Math.round(Number(n) || 0); return '$' + n.toLocaleString('en-US'); }
  function inDays(n) { if (n === null || n === undefined) return ''; if (n === 0) return 'today'; if (n === 1) return 'tomorrow'; if (n === -1) return 'yesterday'; return n > 1 ? 'in ' + n + ' days' : (-n) + ' days ago'; }
  function ago(n) { if (n === null || n === undefined) return ''; var d = -n; return d <= 0 ? 'today' : (d === 1 ? '1 day ago' : d + ' days ago'); }
  function prettyDate(ymd) { if (!ymd) return ''; var p = ymd.split('-'); if (p.length !== 3) return ymd; var m = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']; return m[+p[1] - 1] + ' ' + (+p[2]) + (p[0] !== D.today.slice(0, 4) ? ', ' + p[0] : ''); }
  function store(k, v) { try { if (v === null) localStorage.removeItem(k); else localStorage.setItem(k, v); } catch (e) { } }
  function read(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
  function tel(s) { return 'tel:' + String(s).replace(/[^0-9+]/g, ''); }
  function nicePhone(s) { var d = String(s).replace(/\D/g, ''); if (d.length === 11 && d[0] === '1') d = d.slice(1); return d.length === 10 ? d.slice(0, 3) + '-' + d.slice(3, 6) + '-' + d.slice(6) : String(s); }

  var I = {
    sun: '<circle cx="8" cy="8" r="3.4"/><path d="M8 1v2M8 13v2M1 8h2M13 8h2"/>',
    folder: '<path d="M1.5 4.5h5l1.2 1.6h6.8v7.4h-13z"/>',
    inbox: '<path d="M2 3.6h12v8.8H2z"/><path d="M2 4.2l6 4.4 6-4.4"/>',
    roof: '<path d="M1.6 8.4L8 3l6.4 5.4"/><path d="M3.6 8.6v5h8.8v-5"/>',
    case: '<rect x="2" y="5" width="12" height="8.4" rx="1.4"/><path d="M6 5V3.4h4V5"/>',
    person: '<circle cx="8" cy="5.6" r="2.6"/><path d="M3.2 13.6c.7-2.6 2.5-3.8 4.8-3.8s4.1 1.2 4.8 3.8"/>',
    people: '<circle cx="6" cy="6" r="2.4"/><path d="M2 13.4c.5-2.3 2-3.4 4-3.4s3.5 1.1 4 3.4"/><circle cx="12.2" cy="6.4" r="1.8"/>',
    doc: '<rect x="3" y="1.8" width="10" height="12.4" rx="1.5"/><path d="M5.6 5.4h4.8M5.6 8h4.8M5.6 10.6h3"/>',
    gear: '<circle cx="8" cy="8" r="2.4"/><path d="M8 1.6v1.8M8 12.6v1.8M1.6 8h1.8M12.6 8h1.8M3.5 3.5l1.3 1.3M11.2 11.2l1.3 1.3M12.5 3.5l-1.3 1.3M4.8 11.2l-1.3 1.3"/>',
    out: '<path d="M6.4 2.4H3.2v11.2h3.2"/><path d="M9.6 8h5M12.4 5.6L14.8 8l-2.4 2.4"/>',
    check: '<path d="M2.4 8.4l3.6 3.6 7.6-8"/>',
    plus: '<circle cx="8" cy="8" r="6.2"/><path d="M8 5v6M5 8h6"/>',
    quote: '<path d="M4 1.8h5.6l3.2 3.2v9.2H4z"/><path d="M9.4 1.8V5h3.4M6.2 8.4h4M6.2 11h4"/>',
    send: '<path d="M14 2L7 9M14 2l-4.6 12-2.4-5.4L1.6 6.2z"/>',
    bell: '<path d="M4 6.4a4 4 0 018 0c0 3 1.2 4 1.6 4.6H2.4C2.8 10.4 4 9.4 4 6.4z"/><path d="M6.6 13.2a1.5 1.5 0 002.8 0"/>',
    eyeoff: '<path d="M1.6 8s2.4-4.4 6.4-4.4S14.4 8 14.4 8s-2.4 4.4-6.4 4.4S1.6 8 1.6 8z"/><path d="M3 13L13 3"/>',
    clock: '<circle cx="8" cy="8" r="6.2"/><path d="M8 4.6V8l2.4 1.8"/>',
    cup: '<path d="M4 2h8v4.6a4 4 0 01-8 0z"/><path d="M6.4 11.2h3.2M5.4 14h5.2"/>',
    x: '<path d="M4.4 4.4l7.2 7.2M11.6 4.4l-7.2 7.2"/>',
    house: '<path d="M2 7.6L8 2.6l6 5"/><path d="M3.6 7.2v6.2h8.8V7.2"/><path d="M6.6 13.4V9.6h2.8v3.8"/>',
    hammer: '<path d="M9.4 2.6l4 4-1.6 1.6-4-4zM8.6 5.4L2.4 11.6l2 2 6.2-6.2"/>',
    tag: '<path d="M2 2h6l6 6-6 6-6-6z"/><circle cx="5.2" cy="5.2" r="1"/>',
    dollar: '<path d="M8 1.8v12.4M11 5.2c0-1.4-1.3-2.2-3-2.2S5 3.8 5 5.2c0 3 6 1.8 6 5 0 1.4-1.3 2.2-3 2.2s-3-.8-3-2.2"/>',
    sync: '<path d="M2.4 6.4a5.8 5.8 0 0110.4-2M13.6 9.6a5.8 5.8 0 01-10.4 2"/><path d="M12.8 1.6v3h-3M3.2 14.4v-3h3"/>',
    key: '<circle cx="5.6" cy="10.4" r="3"/><path d="M7.8 8.2L14 2M11 5l2 2M9 7l2 2"/>',
    grid: '<rect x="2" y="2" width="5" height="5" rx="1"/><rect x="9" y="2" width="5" height="5" rx="1"/><rect x="2" y="9" width="5" height="5" rx="1"/><rect x="9" y="9" width="5" height="5" rx="1"/>',
    list: '<path d="M2.4 4h11.2M2.4 8h11.2M2.4 12h11.2"/>'
  };
  function ico(k) { return '<svg class="wj-ic" width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (I[k] || I.grid) + '</svg>'; }
  function navIcon(label) {
    var l = label.toLowerCase();
    if (l.indexOf('today') > -1) return 'sun';
    if (l === 'jobs' || l.indexOf('job') > -1) return 'folder';
    if (l.indexOf('ready') > -1) return 'inbox';
    if (l.indexOf('roof') > -1) return 'roof';
    if (l.indexOf('partner') > -1) return 'case';
    if (l.indexOf('applicant') > -1) return 'person';
    if (l.indexOf('bid') > -1) return 'doc';
    if (l.indexOf('setup') > -1 || l.indexOf('setting') > -1) return 'gear';
    if (l.indexOf('people') > -1 || l.indexOf('roster') > -1) return 'people';
    if (l.indexOf('service') > -1) return 'hammer';
    if (l.indexOf('price') > -1) return 'dollar';
    if (l.indexOf('crm') > -1) return 'sync';
    if (l.indexOf('login') > -1) return 'key';
    if (l.indexOf('categor') > -1) return 'tag';
    return 'grid';
  }

  // ---------- the data, enriched ----------
  var jobs = D.jobs.slice();
  var byslug = {};
  jobs.forEach(function (j) {
    byslug[j.slug] = j;
    j.card = document.getElementById('jc-' + j.slug);
    j.fuDays = j.fu ? j.fu.days : null;
    j.overdue = j.fu && j.fuDays !== null && j.fuDays < 0;
    j.dueNow = j.fu && j.fuDays !== null && j.fuDays >= 0 && j.fuDays <= 1;
    j.expired = j.qs === 'published' && j.expDays !== null && j.expDays < 0;
    j.expSoon = j.qs === 'published' && j.expDays !== null && j.expDays >= 0 && j.expDays <= 7;
    j.hay = (j.name + ' ' + j.client + ' ' + j.phone + ' ' + j.email + ' ' + j.address + ' ' + j.brand + (j.client2 || j.email2 || j.phone2 ? ' ' + (j.client2 || '') + ' ' + (j.email2 || '') + ' ' + (j.phone2 || '') : '') + (j.more || []).map(function (q) { return ' ' + q.name + ' ' + q.email + ' ' + q.phone; }).join('')).toLowerCase();   // MC1: search finds every client   // TC1
  });

  // ---------- what each list means ----------
  var LISTS = [
    { id: 'chase', label: 'To chase', icon: 'check', f: function (j) { return (j.list === 'sent' || j.list === 'ready') && !(window.SM1 && SM1.cold(j)); }, empty: 'Nothing to chase. Every quote is either won, parked or waiting on you to build it.' },
    { id: 'active', label: 'In progress', icon: 'hammer', f: function (j) { return j.list === 'active'; }, empty: 'Nothing under construction right now.' },
    { id: 'new', label: 'New leads', icon: 'plus', f: function (j) { return window.SM1 ? SM1.stg(j) === 'new' : (j.list === 'ready' && !(j.amt > 0)); }, empty: 'No new leads waiting. New jobs with Stage set to Quoting land here until a quote is started.' },
    { id: 'ready', label: 'Ready to quote', icon: 'quote', f: function (j) { return window.SM1 ? SM1.stg(j) === 'ready' : j.list === 'ready'; }, empty: 'Nothing waiting on a quote.' },
    { id: 'sent', label: 'Quotes out', icon: 'send', f: function (j) { return j.list === 'sent'; }, empty: 'No quotes out with clients right now. Publish a quote and the job lands here.' },
    { id: 'expiring', label: 'Expiring soon', icon: 'bell', f: function (j) { return j.list === 'sent' && (j.expSoon || j.expired); }, empty: 'No held prices are running out this week.' },
    { id: 'unopened', label: 'Never opened', icon: 'eyeoff', f: function (j) { return j.list === 'sent' && !j.opened && !(window.SM1 && j.qs !== 'published' && j.qs !== 'approved'); }, empty: 'Every client with a quote out has opened it at least once.' },
    { id: 'notnow', label: 'Not now', icon: 'clock', f: function (j) { return j.list === 'notnow'; }, empty: 'Nothing parked. When a client says the timing is wrong, press Not now on their job and give it the day it comes back.' },
    { id: 'cold', label: 'Gone cold', icon: 'bell', f: function (j) { return !!(window.SM1 && SM1.cold(j)); }, empty: 'No quotes have gone cold. A quote lands here once its held price ran out more than 30 days ago.', hideEmpty: true },   // SM1
    { id: 'won', label: 'Won', icon: 'cup', f: function (j) { return !!j.won; }, empty: 'No jobs marked won yet. Press Won on a quote when the client says yes.' },
    { id: 'lost', label: 'Lost', icon: 'x', f: function (j) { return !!j.lost; }, empty: 'No lost jobs here. A job marked Lost is archived and locked: only an owner login can open it.' },
    { id: 'past', label: 'Past clients', icon: 'house', f: function (j) { return j.list === 'archived' && !j.lost; }, empty: 'No past clients here. A job moved here when it is done is archived and locked: only an owner login can open it.' },
    { id: 'all', label: 'All jobs', icon: 'list', f: function () { return true; }, empty: 'No jobs yet.' }
  ];
  function listById(id) { for (var i = 0; i < LISTS.length; i++) if (LISTS[i].id === id) return LISTS[i]; return LISTS[0]; }

  // ---------- next step for a job ----------
  function nextStep(j) { var ns0 = nextStep0(j); return window.SM1 ? SM1.calm(ns0, j) : ns0; }   // SM1: no repeated name, only recent misses red
  function nextStep0(j) {
    if (j.nn) return { k: 'warn', t: 'Back ' + prettyDate(j.nn.date), s: j.nn.note || inDays(j.nn.days) };
    if (j.lost) return { k: 'muted', t: 'Lost: ' + j.lost, s: j.lostNote || j.lostDate };
    if (j.list === 'archived') return { k: 'muted', t: 'Archived', s: j.won ? 'Won ' + j.won : '' };
    if (j.overdue) return { k: 'bad', t: 'Overdue ' + inDays(j.fuDays), s: j.fu.note };
    if (j.dueNow) return { k: 'bad', t: 'Follow up ' + inDays(j.fuDays), s: j.fu.note };
    if (j.fu && j.fu.date) return { k: '', t: 'Follow up ' + prettyDate(j.fu.date), s: j.fu.note };
    if (j.fu && j.fu.note) return { k: '', t: 'Note', s: j.fu.note };
    // v3.4: the job's next to-do, when it has one
    if (j.todo && j.todo.t) return { k: j.todo.days !== null && j.todo.days < 0 ? 'bad' : (j.todo.days === 0 ? 'warn' : ''), t: j.todo.t, s: (j.todo.due ? (j.todo.days < 0 ? 'Was due ' : 'Due ') + prettyDate(j.todo.due) : 'No date') + (j.todo.who ? ' · ' + j.todo.who : '') };
    if (j.list === 'active') return { k: 'good', t: j.balance > 0 ? money(j.balance) + ' to collect' : 'In progress', s: j.won ? 'Won ' + j.won : '' };
    if (j.expired) return { k: 'bad', t: 'Price expired, nothing set', s: 'Re-price it or park it under Not now' };
    if (j.list === 'sent' && !j.opened) return { k: 'warn', t: 'Nothing set', s: 'Client has not opened it' };
    if (j.list === 'sent') return { k: 'warn', t: 'Nothing set', s: 'Set a follow-up so it does not drift' };
    if (j.list === 'ready' && j.amt > 0) return { k: '', t: 'Finish the quote', s: 'Draft started' };
    if (j.list === 'ready') return { k: '', t: 'Build the quote', s: j.createdDays !== null ? 'Came in ' + ago(j.createdDays) : '' };
    return { k: '', t: '', s: '' };
  }
  function stageChip(j) {
    if (window.SM1) return SM1.chip(j, true);   // SM1: the tag opens Move this job to
    if (j.nn) return '<span class="wj-chip wj-gold">Not now</span>';
    if (j.lost) return '<span class="wj-chip wj-red">Lost</span>';
    if (j.list === 'archived') return '<span class="wj-chip">Archived</span>';
    if (j.list === 'active') return '<span class="wj-chip wj-green">In progress</span>';
    if (j.qs === 'approved') return '<span class="wj-chip wj-green">Quote approved</span>';
    if (j.qs === 'published') return '<span class="wj-chip wj-blue">Quote sent</span>';
    if (j.amt > 0) return '<span class="wj-chip">Ready to quote</span>';
    return '<span class="wj-chip">New lead</span>';
  }

  // ---------- build the frame ----------
  document.body.classList.add('wj-on');
  var G = window.WPRail || null;   // v3.2: the portal rail already on every screen; My lists joins it
  var app = el('div', 'wj-app');
  var rail = G ? G.rail : el('aside', 'wj-rail');
  var mainCol = el('section', 'wj-main');
  if (!G) app.appendChild(rail);
  app.appendChild(mainCol);

  var grpMine, foot;
  if (G) {
    grpMine = G.addGroup('My lists', 'wj-mine');
    G.clearCurrent();   // the list below shows where you are; "Jobs" itself is this page
    foot = G.foot;
  } else {
    // rail: brand
    rail.innerHTML = '<div class="wj-brand"><a href="admin.php">Wallaby</a><small>Job Portal</small></div>';
    var grpAll = el('div', 'wj-grp', '<div class="wj-lbl">Everything</div>'); grpAll.id = 'wj-all';
    grpMine = el('div', 'wj-grp', '<div class="wj-lbl">My lists</div>'); grpMine.id = 'wj-mine';
    foot = el('div', 'wj-foot');
    rail.appendChild(grpAll); rail.appendChild(grpMine); rail.appendChild(foot);

    // rail: the portal's own menu, moved link by link (icons swapped for line icons, labels untouched)
    var navLinks = Array.prototype.slice.call(bar.querySelectorAll('.barnav > a'));
    var logoutForm = bar.querySelector('.barnav form');
    navLinks.forEach(function (a) {
      var label = a.textContent.replace(/\s+/g, ' ').trim();
      var iconSpan = a.querySelector('.navicon');
      var isAccount = /account\.php/.test(a.getAttribute('href') || '');
      if (iconSpan) iconSpan.innerHTML = ico(isAccount ? 'person' : navIcon(label));
      a.classList.add('wj-nav');
      if (a.classList.contains('on')) a.classList.remove('on');   // "Jobs" is this page; the active list below shows where you are
      (isAccount ? foot : grpAll).appendChild(a);
    });
    // the top bar folds its setup screens into a "Setup" drop-down (details.navmore); every link inside it comes across too
    Array.prototype.slice.call(bar.querySelectorAll('.barnav details')).forEach(function (dd) {
      if (dd.getAttribute('data-wj-done')) return; dd.setAttribute('data-wj-done', '1');
      var sum = dd.querySelector('summary');
      var label = sum ? sum.textContent.replace(/[^\x20-\x7E]/g, '').replace(/\s+/g, ' ').trim() : 'More';
      var links = Array.prototype.slice.call(dd.querySelectorAll('a'));
      if (!links.length) return;
      grpAll.appendChild(el('div', 'wj-lbl wj-lbl-sub', esc(label || 'More')));
      links.forEach(function (a) {
        var lab = a.textContent.replace(/\s+/g, ' ').trim();
        var ic = a.querySelector('.navicon');
        if (ic) ic.innerHTML = ico(navIcon(lab)); else a.insertAdjacentHTML('afterbegin', '<span class="navicon" aria-hidden="true">' + ico(navIcon(lab)) + '</span>');
        a.classList.add('wj-nav'); a.classList.remove('on');
        grpAll.appendChild(a);
      });
    });
    if (logoutForm) { logoutForm.classList.add('wj-logout'); var lb = logoutForm.querySelector('button'); if (lb) lb.innerHTML = ico('out') + '<span>Log out</span>'; foot.appendChild(logoutForm); }

  }
  // rail: my lists
  var listBtns = {};
  LISTS.forEach(function (L) {
    var b = el('button', (G ? 'wp-nav' : 'wj-nav') + ' wj-list', (G ? G.ico(L.icon) : ico(L.icon)) + '<span>' + esc(L.label) + '</span><em class="' + (G ? 'wp-ct' : 'wj-ct') + '"></em>');
    b.title = L.label;
    b.type = 'button'; b.setAttribute('data-list', L.id);
    b.addEventListener('click', function () { setList(L.id); });
    listBtns[L.id] = b; grpMine.appendChild(b);
  });
  // main: head
  var head = el('div', 'wj-head');
  head.innerHTML = '<div class="wj-title"><h1 id="wj-h1"></h1><span id="wj-sub" class="wj-sub"></span></div>'
    + '<label class="wj-search"><span class="wj-vh">Search jobs</span>' + ico('list').replace('wj-ic', 'wj-ic wj-sic') + '<input type="search" id="wj-q" placeholder="Search name, street, phone" autocomplete="off"></label>'
    + '<div class="wj-tools" id="wj-tools"></div>';
  mainCol.appendChild(head);
  var tools = head.querySelector('#wj-tools');
  var flashSlot = el('div', 'wj-flashslot'); mainCol.appendChild(flashSlot);
  var tabs = el('div', 'wj-tabs'); mainCol.appendChild(tabs);
  var body = el('div', 'wj-body'); mainCol.appendChild(body);
  var listWrap = el('div', 'wj-listwrap'); body.appendChild(listWrap);
  var rec = el('aside', 'wj-rec'); rec.hidden = true; body.appendChild(rec);
  var newSlot = el('div', 'wj-newjob'); newSlot.hidden = true; mainCol.appendChild(newSlot);
  var classic = el('div', 'wj-classic'); classic.hidden = true; mainCol.appendChild(classic);
  if (window.SM1) SM1.mount({ mainCol: mainCol, body: body, setList: function (id) { setList(id); }, select: function (s) { select(s); }, byslug: byslug });   // SM1

  // move the page's own pieces into the frame
  var kids = Array.prototype.slice.call(main.childNodes);
  var takeNextCard = false;
  kids.forEach(function (n) {
    if (n.nodeType !== 1) return;
    if (n.classList.contains('flash')) { flashSlot.appendChild(n); return; }
    if (n.classList.contains('dsort')) { tools.appendChild(n); return; }
    if (n.tagName === 'DETAILS' && n.classList.contains('dsec')) { classic.appendChild(n); return; }
    if (n.tagName === 'H2' && /add a new job/i.test(n.textContent)) { newSlot.appendChild(n); takeNextCard = true; return; }
    if (takeNextCard && n.classList.contains('card')) { newSlot.appendChild(n); takeNextCard = false; return; }
  });
  main.insertBefore(app, main.firstChild);

  // order links become plain buttons in the toolbar
  var dsort = tools.querySelector('.dsort');
  if (dsort) { dsort.classList.add('wj-order'); var txt = dsort.firstChild; if (txt && txt.nodeType === 3) txt.textContent = 'Order '; }
  var newBtn = el('button', 'wj-btn', '+ New job'); newBtn.type = 'button';
  newBtn.addEventListener('click', function () { newSlot.hidden = !newSlot.hidden; if (!newSlot.hidden) { var f = newSlot.querySelector('input[name=name]'); newSlot.scrollIntoView({ behavior: 'smooth', block: 'start' }); if (f) f.focus(); } });
  tools.appendChild(newBtn);

  // ---------- state ----------
  var S = { list: read('wjlist') || 'chase', tab: 'all', sort: null, dir: 1, q: '', sel: null };
  if (!listById(S.list) || S.list !== listById(S.list).id || (S.list === 'cold' && !window.SM1)) S.list = 'chase';   // SM1: Gone cold only while SM1 is on
  try { S.sel = sessionStorage.getItem('wjsel'); } catch (e) { }

  var TABS = [
    { id: 'all', label: 'All', f: function () { return true; } },
    { id: 'overdue', label: 'Overdue', f: function (j) { return j.overdue; } },
    { id: 'due', label: 'Due now', f: function (j) { return j.dueNow; } },
    { id: 'expired', label: 'Expired', f: function (j) { return j.expired; } },
    { id: 'unopened', label: 'Never opened', f: function (j) { return j.list === 'sent' && !j.opened && !(window.SM1 && j.qs !== 'published' && j.qs !== 'approved'); } },
    { id: 'nothing', label: 'Nothing set', f: function (j) { return (j.list === 'sent' || j.list === 'ready') && !j.fu && !j.nn; } },
    { id: 'msgs', label: 'New messages', f: function (j) { return j.newMsg; } }
  ];

  function baseSort(a, b) {
    var o = D.order || 'new';
    if (o === 'due') {
      var fa = a.fu && a.fuDays !== null ? a.fuDays : 1e9, fb = b.fu && b.fuDays !== null ? b.fuDays : 1e9;
      if (fa !== fb) return fa - fb;
    }
    var ka = a.list === 'sent' && a.sentDays !== null ? a.sentDays : (a.createdDays === null ? -1e9 : a.createdDays);
    var kb = b.list === 'sent' && b.sentDays !== null ? b.sentDays : (b.createdDays === null ? -1e9 : b.createdDays);
    return o === 'old' ? ka - kb : kb - ka;   // newest = closest to today
  }
  var COLS = [
    { id: 'name', label: 'Job and client', k: function (j) { return (window.SM1 ? SM1.title(j) : j.name).toLowerCase(); } },
    { id: 'amt', label: 'Value', k: function (j) { return j.amt || j.total || 0; } },
    { id: 'stage', label: 'Stage', k: function (j) { return (window.SM1 ? SM1.rank(j) : (j.nn ? 5 : j.lost ? 7 : j.list === 'archived' ? 6 : j.list === 'active' ? 4 : j.qs === 'published' ? 3 : j.amt > 0 ? 2 : 1)) * 1e6 + (j.sentDays === null ? 0 : -j.sentDays); } },
    { id: 'held', label: 'Price held', k: function (j) { return j.expDays === null ? 1e9 : j.expDays; } },
    { id: 'next', label: 'Next step', k: function (j) { if (j.overdue) return -1e6 + j.fuDays; if (j.fu && j.fuDays !== null) return j.fuDays; if (j.todo && j.todo.days !== null) return j.todo.days; if (j.nn) return 1e5 + j.nn.days; return 9e5; } }
  ];

  function visible() {
    var L = listById(S.list), T = null;
    for (var i = 0; i < TABS.length; i++) if (TABS[i].id === S.tab) T = TABS[i];
    var rows = jobs.filter(function (j) { return L.f(j) && (!T || T.f(j)) && (!S.q || j.hay.indexOf(S.q) > -1); });
    if (S.sort) { var C = null; COLS.forEach(function (c) { if (c.id === S.sort) C = c; }); if (C) rows.sort(function (a, b) { var x = C.k(a), y = C.k(b); return (x > y ? 1 : x < y ? -1 : 0) * S.dir; }); }
    else if (S.list === 'notnow') rows.sort(function (a, b) { return (a.nn ? a.nn.days : 1e9) - (b.nn ? b.nn.days : 1e9); });
    else rows.sort(baseSort);
    return rows;
  }

  // ---------- render: rail counts ----------
  function renderRail() {
    LISTS.forEach(function (L) {
      var n = jobs.filter(L.f).length, b = listBtns[L.id];
      b.querySelector('.wj-ct, .wp-ct').textContent = n || '';
      if (L.hideEmpty) b.hidden = !n && S.list !== L.id;   // SM1: Gone cold shows only when something is in it
      b.classList.toggle('on', L.id === S.list);
      if (L.id === 'chase') { var late = jobs.filter(function (j) { return L.f(j) && (window.SM1 ? SM1.lateRow(j) : j.overdue); }).length; b.classList.toggle('wj-alert', late > 0); }
    });
  }

  // ---------- render: tabs ----------
  function renderTabs() {
    var L = listById(S.list), inList = jobs.filter(L.f);
    tabs.innerHTML = '';
    TABS.forEach(function (T) {
      var n = inList.filter(T.f).length;
      if (T.id !== 'all' && !n) return;
      var b = el('button', 'wj-tab' + (S.tab === T.id ? ' on' : ''), esc(T.label) + ' <b>' + n + '</b>');
      b.type = 'button'; b.addEventListener('click', function () { S.tab = T.id; render(); });
      tabs.appendChild(b);
    });
    if (S.tab !== 'all' && !inList.filter(function (j) { for (var i = 0; i < TABS.length; i++) if (TABS[i].id === S.tab) return TABS[i].f(j); return true; }).length) { S.tab = 'all'; renderTabs(); }
  }

  // ---------- render: the list ----------
  function renderList() {
    var rows = visible(), L = listById(S.list);
    var out = jobs.filter(L.f).reduce(function (s, j) { return s + (j.list === 'sent' ? j.amt : 0); }, 0);
    document.getElementById('wj-h1').textContent = L.label;
    var sub = rows.length + (rows.length === 1 ? ' job' : ' jobs');
    if (S.list === 'chase' || S.list === 'sent') sub += ', ' + money(out) + ' out for decision';
    if (S.list === 'notnow') sub += ', ' + money(rows.reduce(function (s, j) { return s + j.amt; }, 0)) + ' parked';
    if (S.list === 'active') sub += ', ' + money(rows.reduce(function (s, j) { return s + j.balance; }, 0)) + ' to collect';
    document.getElementById('wj-sub').textContent = sub;
    if (window.SM1) SM1.banner(S.list, jobs);   // SM1: Gone cold note on To chase
    if (!rows.length) { listWrap.innerHTML = '<div class="wj-empty">' + esc(S.q ? 'Nothing matches "' + S.q + '".' : L.empty) + '</div>'; return; }
    var h = '<table class="wj-table"><thead><tr>';
    COLS.forEach(function (c) { h += '<th class="wj-th wj-c-' + c.id + (S.sort === c.id ? ' on' : '') + '"><button type="button" data-sort="' + c.id + '">' + esc(c.label) + (S.sort === c.id ? (S.dir > 0 ? ' &#9650;' : ' &#9660;') : '') + '</button></th>'; });
    h += '</tr></thead><tbody>';
    rows.forEach(function (j) {
      var ns = nextStep(j), held = '';
      if (j.nn) held = '<span>' + (j.qs === 'published' && j.exp ? 'Was ' + esc(j.exp) : 'Re-price on return') + '</span>';
      else if (j.qs === 'published' && j.exp) held = j.expired ? '<span class="wj-bad">Expired</span><small class="wj-bad">' + esc(ago(j.expDays)) + '</small>' : '<span>Until ' + esc(j.exp) + '</span><small' + (j.expSoon ? ' class="wj-warnt"' : '') + '>' + esc(j.expDays + ' days left') + '</small>';
      else if (j.qs === 'approved') held = '<span class="wj-goodt">Approved</span>';
      else if (j.list === 'active') held = '<span>' + esc(money(j.paid)) + ' paid</span><small>' + esc(money(j.total)) + ' contract</small>';
      else held = window.SM1 ? '<span class="wj-vh">Not sent</span>' : '<small>Not sent</small>';   // SM1: an empty cell
      var badges = '';
      if (j.newMsg) badges += '<span class="wj-dot wj-dot-msg" title="New client message"></span>';
      if (j.sig) badges += '<span class="wj-dot wj-dot-sig" title="' + j.sig + ' awaiting signature"></span>';
      var stageSub = j.list === 'sent' ? (j.sent ? esc(j.sent) + ' · ' + esc(ago(j.sentDays)) : (window.SM1 && j.pin === 'sent' ? 'Set by hand' : '')) : (j.list === 'notnow' ? 'Since ' + esc(j.nn.set) : (j.list === 'ready' ? (j.amt > 0 ? (window.SM1 && (j.qs === 'published' || j.qs === 'approved') ? 'Quote still on their page' : 'Draft started') : (j.createdDays !== null ? 'Came in ' + esc(ago(j.createdDays)) : '')) : (j.won ? 'Won ' + esc(j.won) : (j.lostDate ? esc(j.lostDate) : ''))));
      h += '<tr class="wj-row' + (S.sel === j.slug ? ' on' : '') + ((window.SM1 ? SM1.lateRow(j) : j.overdue) ? ' wj-late' : '') + '" data-slug="' + esc(j.slug) + '" tabindex="0">'
        + '<td class="wj-c-name"><div class="wj-jn">' + badges + '<b' + (window.SM1 && SM1.title(j) !== j.name ? ' title="' + esc(j.name) + '"' : '') + '>' + esc(window.SM1 ? SM1.title(j) : j.name) + '</b></div><small>' + esc([j.client, j.brand].filter(Boolean).join(' · ')) + '</small></td>'
        + '<td class="wj-c-amt">' + (j.amt > 0 ? '<b>' + money(j.amt) + '</b>' : (j.total > 0 ? '<b>' + money(j.total) + '</b>' : (window.SM1 ? '<span class="wj-vh">Not priced</span>' : '<small>Not priced</small>'))) + (j.list === 'ready' && j.amt > 0 && !(window.SM1 && (j.qs === 'published' || j.qs === 'approved')) ? '<small>draft</small>' : '') + '</td>'
        + '<td class="wj-c-stage">' + stageChip(j) + (stageSub ? '<small>' + stageSub + '</small>' : '') + '</td>'
        + '<td class="wj-c-held">' + held + '</td>'
        + '<td class="wj-c-next"><span class="wj-chip' + (ns.k ? ' wj-' + ns.k : '') + '">' + esc(ns.t) + '</span>' + (ns.s ? '<small>' + esc(ns.s) + '</small>' : '') + '</td>'
        + '</tr>';
    });
    h += '</tbody></table>';
    listWrap.innerHTML = h;
    listWrap.querySelectorAll('th button').forEach(function (b) {
      b.addEventListener('click', function () { var id = b.getAttribute('data-sort'); if (S.sort === id) { if (S.dir === 1) S.dir = -1; else { S.sort = null; S.dir = 1; } } else { S.sort = id; S.dir = 1; } renderList(); });
    });
    listWrap.querySelectorAll('tr.wj-row').forEach(function (tr) {
      // v3.6: one click (or tap) shows the record on the right; a second click or tap on the same
      // row within half a second opens the job. Timed by hand rather than 'dblclick' because an
      // iPad does not send dblclick for a double tap. Enter on a row that is already showing opens it too.
      tr.title = 'Double-click to open this job';
      tr.style.touchAction = 'manipulation';   // no double-tap zoom on a phone or iPad
      tr.addEventListener('mousedown', function (e) { if (e.detail > 1) e.preventDefault(); });   // no text highlight on a double-click
      tr.addEventListener('click', function (e) {
        if (e.target.closest('a')) return;
        var slug = tr.getAttribute('data-slug'), now = Date.now();
        if (lastTap.slug === slug && now - lastTap.t < 500) { lastTap = { slug: null, t: 0 }; openJob(slug); return; }
        lastTap = { slug: slug, t: now };
        select(slug);
      });
      tr.addEventListener('keydown', function (e) {
        if ((e.key === 'Enter' || e.key === ' ') && !(e.target.closest && e.target.closest('button'))) {   // SM1: the stage button keeps its own keys
          e.preventDefault();
          var slug = tr.getAttribute('data-slug');
          if (e.key === 'Enter' && S.sel === slug && !rec.hidden) { openJob(slug); return; }
          select(slug);
        }
      });
    });
  }

  // v3.6: open a job from the list (double-click, double-tap, or Enter on the row already showing)
  var lastTap = { slug: null, t: 0 }, opening = false;
  function openJob(slug) {
    if (opening || !byslug[slug]) return;
    opening = true;
    location.href = 'admin.php?job=' + encodeURIComponent(slug);
  }

  // ---------- render: the record ----------
  var parked = null;   // the job whose buttons and forms currently sit in the panel
  function giveBack() {
    if (!parked || !parked.card) { parked = null; return; }
    var ja = parked.card.querySelector('.ja');
    if (parked._qa && ja) ja.appendChild(parked._qa);
    if (parked._forms) parked._forms.forEach(function (f) { parked.card.appendChild(f); });
    parked._qa = null; parked._forms = null; parked = null;
  }
  function select(slug) {
    var j = byslug[slug]; if (!j) return;
    S.sel = slug; try { sessionStorage.setItem('wjsel', slug); } catch (e) { }
    giveBack();
    var ns = nextStep(j);
    var h = '<button type="button" class="wj-close" aria-label="Close">' + ico('x') + '</button>'
      + (j.cover ? '<img class="wj-cover" src="' + esc(j.cover) + '" alt="">' : '')
      + '<div class="wj-rh"><h2>' + esc(window.SM1 ? SM1.title(j) : j.name) + '</h2><small>' + esc([j.brand, window.SM1 ? SM1.label(j) : (j.list === 'archived' ? 'Archived' : (j.list === 'active' ? 'In progress' : (j.nn ? 'Not now' : (j.qs === 'published' ? 'Quote sent' : (j.qs === 'approved' ? 'Quote approved' : 'Quoting'))))), j.created ? 'since ' + j.created : ''].filter(Boolean).join(' · ')) + '</small></div>'
      + '<div class="wj-quick">'
      + (j.phone ? '<a class="wj-btn" href="' + esc(tel(j.phone)) + '">Call</a><a class="wj-btn2" href="sms:' + esc(String(j.phone).replace(/[^0-9+]/g, '')) + '">Text</a>' : '')
      + (j.email ? '<a class="wj-btn2" href="mailto:' + esc(j.email) + '?subject=' + encodeURIComponent(j.name) + '">Email</a>' : '')
      + '<a class="wj-btn2" href="admin.php?job=' + encodeURIComponent(j.slug) + '">Open job</a>'
      + '</div>'
      + (window.SM1 ? SM1.steps(j) : '')   // SM1: Where this job is
      + '<div class="wj-actions" id="wj-actions"></div>'
      + '<div class="wj-forms" id="wj-forms"></div>'
      + '<div class="wj-client">'
      + '<b>' + esc(j.client || 'No client name yet') + '</b>'
      + (j.phone ? '<a href="' + esc(tel(j.phone)) + '">' + esc(nicePhone(j.phone)) + '</a>' : '')
      + (j.email ? '<a href="mailto:' + esc(j.email) + '">' + esc(j.email) + '</a>' : '')
      + (j.client2 || j.phone2 || j.email2 ? '<b style="margin-top:8px">' + esc(j.client2 || 'Client 2') + '</b>' + (j.phone2 ? '<a href="' + esc(tel(j.phone2)) + '">' + esc(nicePhone(j.phone2)) + '</a>' : '') + (j.email2 ? '<a href="mailto:' + esc(j.email2) + '">' + esc(j.email2) + '</a>' : '') : '')   // TC1
      + (j.more || []).map(function (q, i) { return '<b style="margin-top:8px">' + esc(q.name || ('Client ' + (i + 3))) + '</b>' + (q.phone ? '<a href="' + esc(tel(q.phone)) + '">' + esc(nicePhone(q.phone)) + '</a>' : '') + (q.email ? '<a href="mailto:' + esc(q.email) + '">' + esc(q.email) + '</a>' : ''); }).join('')   // MC1
      + (j.address ? '<a href="https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(j.address) + '" target="_blank" rel="noopener">' + esc(j.address) + '</a>' : '')
      + '<small>' + (j.opened ? 'Opened their page ' + esc(j.opened) : 'Has not opened their page yet') + '</small>'
      + '</div>';
    // money tiles
    var tiles = '';
    if (j.list === 'active' || j.total > 0) tiles += '<div><small>Contract</small><strong>' + money(j.total) + '</strong></div><div><small>Paid</small><strong>' + money(j.paid) + '</strong></div><div><small>To collect</small><strong' + (j.balance > 0 ? ' class="wj-bad"' : '') + '>' + money(j.balance) + '</strong></div>';
    else if (j.amt > 0) tiles += '<div><small>' + (j.qs === 'published' || j.qs === 'approved' ? 'Quote' : 'Draft quote') + '</small><strong>' + money(j.amt) + '</strong></div>' + (j.exp && j.qs === 'published' ? '<div><small>Held until</small><strong' + (j.expired ? ' class="wj-bad"' : '') + '>' + esc(j.exp) + '</strong></div>' : '') + (j.model ? '<div><small>Pool</small><strong class="wj-sm">' + esc(j.model) + '</strong></div>' : '');
    if (tiles) h += '<div class="wj-tiles">' + tiles + '</div>';
    // where it stands
    var facts = [];
    if (j.sent) facts.push(['Sent', j.sent + ', ' + ago(j.sentDays)]);
    if (j.nudges) facts.push(['Nudged', j.nudges + 'x, last ' + prettyDate(j.nudgeLast)]);
    if (j.nn) facts.push(['Comes back', prettyDate(j.nn.date) + ', ' + inDays(j.nn.days)]);
    if (j.nn && j.nn.note) facts.push(['Why the wait', j.nn.note]);
    if (j.fu && j.fu.date) facts.push([j.overdue ? 'Follow-up overdue' : 'Follow up', prettyDate(j.fu.date) + ', ' + inDays(j.fuDays)]);
    if (j.fu && j.fu.note) facts.push(['Your note', j.fu.note]);
    if (j.won) facts.push(['Won', j.won]);
    if (j.lost) facts.push(['Lost', j.lost + (j.lostNote ? ': ' + j.lostNote : '') + (j.lostDate ? ' (' + j.lostDate + ')' : '')]);
    if (j.newMsg) facts.push(['Messages', 'New message from the client, open the job to read it']);
    if (j.sig) facts.push(['Signatures', j.sig + ' waiting on the client']);
    if (facts.length) { h += '<div class="wj-facts">'; facts.forEach(function (f) { h += '<div><small>' + esc(f[0]) + '</small><span' + (f[0].indexOf('overdue') > -1 && !(window.SM1 && !SM1.lateRow(j)) ? ' class="wj-bad"' : '') + '>' + esc(f[1]) + '</span></div>'; }); h += '</div>'; }
    // history
    h += '<div class="wj-hist"><small class="wj-lbl2">History</small>';
    if (j.hist && j.hist.length) { j.hist.forEach(function (a) { h += '<div><span>' + esc(a.t) + '</span><small>' + esc(a.d) + '</small></div>'; }); h += '<a class="wj-more" href="admin.php?job=' + encodeURIComponent(j.slug) + '&tab=activity">All activity</a>'; }
    else h += '<p class="wj-muted">Nothing logged yet.</p>';
    h += '</div>';
    rec.innerHTML = h;
    rec.hidden = false;
    document.body.classList.add('wj-recopen');
    if (window.SM1) SM1.wire(rec, j);   // SM1
    rec.querySelector('.wj-close').addEventListener('click', closeRec);
    // move this job's real buttons and forms into the panel
    if (j.card) {
      var qa = j.card.querySelector('.ja .qa');
      var forms = Array.prototype.slice.call(j.card.querySelectorAll(':scope > form.fu'));
      if (qa) { document.getElementById('wj-actions').appendChild(qa); j._qa = qa; }
      if (forms.length) { var fs = document.getElementById('wj-forms'); forms.forEach(function (f) { fs.appendChild(f); }); j._forms = forms; }
      parked = j;
      // label the moved buttons in plain words (the emoji were the old look)
      qa && Array.prototype.forEach.call(qa.querySelectorAll('a, button'), function (b) {
        var t = b.textContent.replace(/[^\x20-\x7E]/g, '').trim(); if (t) b.textContent = t;
        if (/^Call$/.test(t) || /^Email$/.test(t)) b.classList.add('wj-hide');   // already in the quick row above
        if (/^Nudge$/.test(t) && !j.nn) b.classList.add('wj-primary');
        if (/Won$/.test(t)) b.classList.add(window.SM1 ? 'wj-hide' : 'wj-won');   // SM1: Won, Not now and Lost are in the stage list
        if (/^Not now$/.test(t)) b.classList.add(window.SM1 ? 'wj-hide' : 'wj-notnow');
        if (/^Lost$/.test(t)) b.classList.add(window.SM1 ? 'wj-hide' : 'wj-lost');
        if (/Bring back/.test(t)) b.classList.add('wj-primary');
      });
      var lab = document.getElementById('wj-actions'); if (qa && qa.querySelector('a:not(.wj-hide), button:not(.wj-hide)')) lab.insertAdjacentHTML('afterbegin', '<small class="wj-lbl2">' + (window.SM1 ? 'Follow up' : 'Move this job') + '</small>');
    }
    // highlight the row
    listWrap.querySelectorAll('tr.wj-row').forEach(function (tr) { tr.classList.toggle('on', tr.getAttribute('data-slug') === slug); });
    if (window.innerWidth < 900) rec.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }
  function closeRec() { giveBack(); rec.hidden = true; rec.innerHTML = ''; document.body.classList.remove('wj-recopen'); S.sel = null; try { sessionStorage.removeItem('wjsel'); } catch (e) { } listWrap.querySelectorAll('tr.wj-row.on').forEach(function (tr) { tr.classList.remove('on'); }); }

  function setList(id) { S.list = id; S.tab = 'all'; S.sort = null; S.dir = 1; store('wjlist', id); render(); }
  function render() { renderRail(); renderTabs(); renderList(); }

  // the portal's own Follow-up / Not now / Lost buttons close each other's forms inside a card; once moved into the
  // record they need the same courtesy, so close every other open form before their own handler runs
  rec.addEventListener('click', function (e) {
    var b = e.target.closest('.fub, .nnb, .lostb'); if (!b) return;
    var own = b.classList.contains('fub') ? 'fu-' + b.getAttribute('data-fu') : (b.classList.contains('nnb') ? 'nn-' + b.getAttribute('data-nn') : 'lost-' + b.getAttribute('data-lost'));
    rec.querySelectorAll('.wj-forms form.fu.on').forEach(function (f) { if (f.id !== own) f.classList.remove('on'); });
  }, true);
  document.getElementById('wj-q').addEventListener('input', function (e) { S.q = e.target.value.trim().toLowerCase(); renderList(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !rec.hidden && !e.defaultPrevented) closeRec(); });

  render();
  // after a save the page reloads: reopen the record that was open, if it is still on this list
  if (S.sel && byslug[S.sel]) { var still = visible().some(function (j) { return j.slug === S.sel; }); if (still) select(S.sel); else S.sel = null; }
  // a flash that names a job is easier to act on when that job is open
  window.WJ = { select: select, setList: setList, state: S, jobs: jobs };
})();
