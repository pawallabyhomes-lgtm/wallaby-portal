/* rail.js (v4.1) - one rail on every owner screen.
   v4.1 (2026-10-08, icon Set 3 "Soft tiles", Winston's pick): every page in the light panel gets its own icon on
   a pale coloured tile. One map covers the sections, My lists (jobs_shell.js) and the job's own menu
   (job_shell.js), so no page can fall back to a shared icon again. Off for one page: ?tiles=0.
   v4.0 (2026-10-08, menu Option B, Winston's pick): six sections in a slim dark strip (Today, Jobs, Sales, Trades,
   Crew, Setup) and, beside it, a light panel with the pages of one section. Inside a job the panel is the job's own
   menu. On a phone the strip is a bar along the bottom. Nothing is re-made: the same server-printed links move
   into section groups, Today and Jobs move into the strip itself (todos.js still finds Today and keeps its count
   on it). Off switch: define('PORTAL_RAIL_B_OFF', true) in config.php, or ?railb=0 for one page.
   v3.7 (2026-09-30): drag the rail's right edge to make it wider or narrower (remembered in this browser;
   double-click the edge, or press Home on it, to put it back). The client card pins again (rail.css).
   Moves the portal's own top-bar links (header.bar) into a rail down the left, wraps the page's content beside
   it, and inside a job folds the job's own side menu (aside.side) into the same rail. Nothing is re-made: every
   link, form and count is the element the server printed. Fails open: if the bar or the content is missing,
   the page is left exactly as it was. Other layers (jobs_shell.js on the Jobs page) add their own groups
   through window.WPRail. */
(function () {
  'use strict';
  var C = window.WP_RAIL || {};
  var bar = document.querySelector('header.bar');
  if (!bar || document.querySelector('.wp-rail') || !document.body) return;

  function el(tag, cls, html) { var e = document.createElement(tag); if (cls) e.className = cls; if (html != null) e.innerHTML = html; return e; }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function store(k, v) { try { localStorage.setItem(k, v); } catch (e) { } }
  function read(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }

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
    hammer: '<path d="M9.4 2.6l4 4-1.6 1.6-4-4zM8.6 5.4L2.4 11.6l2 2 6.2-6.2"/>',
    tag: '<path d="M2 2h6l6 6-6 6-6-6z"/><circle cx="5.2" cy="5.2" r="1"/>',
    dollar: '<path d="M8 1.8v12.4M11 5.2c0-1.4-1.3-2.2-3-2.2S5 3.8 5 5.2c0 3 6 1.8 6 5 0 1.4-1.3 2.2-3 2.2s-3-.8-3-2.2"/>',
    sync: '<path d="M2.4 6.4a5.8 5.8 0 0110.4-2M13.6 9.6a5.8 5.8 0 01-10.4 2"/><path d="M12.8 1.6v3h-3M3.2 14.4v-3h3"/>',
    key: '<circle cx="5.6" cy="10.4" r="3"/><path d="M7.8 8.2L14 2M11 5l2 2M9 7l2 2"/>',
    lead: '<path d="M2 3.5h12v7.6H6.4L3 13.6v-2.5H2z"/><path d="M5 6.4h6M5 8.6h4"/>',
    chart: '<path d="M2.4 13.6h11.2"/><path d="M4.6 11V8.2M8 11V4.4M11.4 11V6.6"/>',
    grid: '<rect x="2" y="2" width="5" height="5" rx="1"/><rect x="9" y="2" width="5" height="5" rx="1"/><rect x="2" y="9" width="5" height="5" rx="1"/><rect x="9" y="9" width="5" height="5" rx="1"/>',
    chev: '<path d="M10 3L5 8l5 5"/>',
    back: '<path d="M13 8H3M7 4L3 8l4 4"/>',
    cal: '<rect x="2" y="3" width="12" height="11" rx="1.5"/><path d="M2 6.6h12M5.4 1.8v2.6M10.6 1.8v2.6"/>',   // SV1.1: Site visits
    crew: '<circle cx="6" cy="5.4" r="2.3"/><path d="M2 13.4c.5-2.3 2-3.4 4-3.4s3.5 1.1 4 3.4"/><path d="M10.4 3.6h4M12.4 3.6v5.2M10.8 8.8h3.2"/>',   // v4.0: the Crew section (crew.js's own icon)
    more: '<circle cx="3.5" cy="8" r="1.1"/><circle cx="8" cy="8" r="1.1"/><circle cx="12.5" cy="8" r="1.1"/>'   // v4.0: More, on a phone
  };
  function ico(k) { return '<svg class="wp-ic" width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (I[k] || I.grid) + '</svg>'; }
  function navIcon(label) {
    var l = label.toLowerCase();
    if (l.indexOf('today') > -1) return 'sun';
    if (l === 'jobs' || l.indexOf('job') > -1) return 'folder';
    if (l.indexOf('ready') > -1) return 'inbox';
    if (l.indexOf('lead') > -1) return 'lead';   // A2: Leads
    if (l.indexOf('analytic') > -1) return 'chart';   // A2: Analytics
    if (l.indexOf('roof') > -1) return 'roof';
    if (l.indexOf('partner') > -1) return 'case';
    if (l.indexOf('applicant') > -1) return 'person';
    if (l.indexOf('visit') > -1) return 'cal';   // SV1.1: Site visits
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
  function labelOf(a) { return (a.textContent || '').replace(/[^\x20-\x7E]/g, '').replace(/\s+/g, ' ').trim(); }

  // ---------- 1. the rail, from the top bar's own links ----------
  var rail = el('aside', 'wp-rail'); rail.id = 'wp-rail'; rail.setAttribute('aria-label', 'Portal');
  var brandLink = bar.querySelector('a.t');
  var head = el('div', 'wp-brand', '<a href="' + esc(brandLink ? brandLink.getAttribute('href') : 'admin.php') + '" title="Jobs"><span class="wp-brand-full">Wallaby</span><span class="wp-brand-min" aria-hidden="true">W</span></a><small>Job Portal</small>');
  var toggle = el('button', 'wp-toggle', ico('chev')); toggle.type = 'button'; toggle.setAttribute('aria-label', 'Narrow or widen the menu'); toggle.title = 'Narrow or widen the menu';
  head.appendChild(toggle);
  rail.appendChild(head);
  var grpAll = el('div', 'wp-grp'); grpAll.id = 'wp-all'; grpAll.appendChild(el('div', 'wp-lbl', 'Everything'));
  var foot = el('div', 'wp-foot'); foot.id = 'wp-foot';
  rail.appendChild(grpAll); rail.appendChild(foot);

  var links = Array.prototype.slice.call(bar.querySelectorAll('.barnav > a'));
  var logoutForm = bar.querySelector('.barnav form');
  links.forEach(function (a) {
    var label = labelOf(a), isAccount = /account\.php/.test(a.getAttribute('href') || '');
    var ic = a.querySelector('.navicon');
    if (ic) ic.innerHTML = ico(isAccount ? 'person' : navIcon(label)); else a.insertAdjacentHTML('afterbegin', '<span class="navicon" aria-hidden="true">' + ico(isAccount ? 'person' : navIcon(label)) + '</span>');
    a.classList.add('wp-nav'); a.title = label;
    (isAccount ? foot : grpAll).appendChild(a);
  });
  // drop-downs in the bar (the Setup menu) come across under their own label
  Array.prototype.slice.call(bar.querySelectorAll('.barnav details')).forEach(function (dd) {
    var sum = dd.querySelector('summary'), label = sum ? labelOf(sum) : 'More';
    var inner = Array.prototype.slice.call(dd.querySelectorAll('a')); if (!inner.length) return;
    var lbl = el('div', 'wp-lbl wp-lbl-sub', esc(label || 'More')); lbl.setAttribute('data-icon', navIcon(label)); grpAll.appendChild(lbl);
    if (sum && sum.classList.contains('on')) lbl.classList.add('on');
    inner.forEach(function (a) {
      var lab = labelOf(a), ic = a.querySelector('.navicon');
      if (ic) ic.innerHTML = ico(navIcon(lab)); else a.insertAdjacentHTML('afterbegin', '<span class="navicon" aria-hidden="true">' + ico(navIcon(lab)) + '</span>');
      a.classList.add('wp-nav'); a.title = lab; grpAll.appendChild(a);
    });
  });
  if (logoutForm) { logoutForm.classList.add('wp-logout'); var lb = logoutForm.querySelector('button'); if (lb) { lb.innerHTML = ico('out') + '<span>Log out</span>'; lb.title = 'Log out'; } foot.appendChild(logoutForm); }
  if (!grpAll.querySelector('a')) return;   // nothing to build a rail from: leave the page alone

  // ---------- 2. the frame: rail on the left, the page's own content on the right ----------
  var app = el('div', 'wp-app'); app.id = 'wp-app';
  var mainCol = el('div', 'wp-main'); mainCol.id = 'wp-main';
  app.appendChild(rail); app.appendChild(mainCol);
  var after = false, moved = 0;
  Array.prototype.slice.call(document.body.childNodes).forEach(function (n) {
    if (n === bar) { after = true; return; }
    if (!after || n.nodeType !== 1) return;
    var t = n.tagName;
    if (t === 'SCRIPT' || t === 'STYLE' || t === 'LINK' || n.id === 'pus-ov' || n === app) return;
    mainCol.appendChild(n); moved++;
  });
  if (!moved) { return; }   // nothing after the bar: leave it
  bar.parentNode.insertBefore(app, bar.nextSibling);
  document.body.classList.add('wp-on');

  // ---------- 3. narrow / wide ----------
  var key = 'wprail:' + (C.page === 'quote.php' ? 'quote' : 'main');
  var saved = read(key);
  var compact = saved ? saved === 'compact' : !!C.compact;
  function setCompact(on, remember) { document.body.classList.toggle('wp-compact', on); toggle.setAttribute('aria-pressed', on ? 'true' : 'false'); if (remember) store(key, on ? 'compact' : 'full'); }
  setCompact(compact, false);
  toggle.addEventListener('click', function () { setCompact(!document.body.classList.contains('wp-compact'), true); });

  // ---------- 3b. v3.7: drag the rail's edge to set its width ----------
  // One width for every page, kept in this browser only. The grip sits just right of the rail (so it never
  // covers the rail's own scrollbar) and is hidden when the rail is narrow or on a phone (rail.css).
  var WKEY = 'wprail:w', WDEF = 232, WMIN = 200;
  function wmax() { return Math.max(WMIN, Math.min(440, Math.round((window.innerWidth || 1200) * 0.45))); }
  var grip = el('div', 'wp-grip');
  grip.id = 'wp-grip'; grip.tabIndex = 0;
  grip.setAttribute('role', 'separator'); grip.setAttribute('aria-orientation', 'vertical'); grip.setAttribute('aria-controls', 'wp-rail');
  grip.setAttribute('aria-label', 'Menu width. Drag, or use the arrow keys.'); grip.setAttribute('aria-valuemin', String(WMIN));
  grip.title = 'Drag to make the menu wider or narrower. Double-click to put it back.';
  app.insertBefore(grip, mainCol);
  function setW(px, remember) {
    px = Math.round(Math.max(WMIN, Math.min(wmax(), px)));
    document.body.style.setProperty('--wp-rail-w', px + 'px');
    grip.setAttribute('aria-valuenow', String(px)); grip.setAttribute('aria-valuemax', String(wmax()));
    if (remember) store(WKEY, String(px));
    return px;
  }
  function resetW() {
    document.body.style.removeProperty('--wp-rail-w');
    grip.setAttribute('aria-valuenow', String(WDEF));
    try { localStorage.removeItem(WKEY); } catch (e) { }
  }
  function savedW() { var n = parseInt(read(WKEY) || '', 10); return n > 0 ? n : 0; }
  if (savedW()) setW(savedW(), false); else grip.setAttribute('aria-valuenow', String(WDEF));
  var drag = null;
  grip.addEventListener('pointerdown', function (e) {
    if (document.body.classList.contains('wp-compact') || (e.button != null && e.button > 0)) return;
    e.preventDefault();
    drag = { x: e.clientX, w: rail.getBoundingClientRect().width, cur: 0 };
    try { grip.setPointerCapture(e.pointerId); } catch (x) { }
    document.body.classList.add('wp-resizing');
  });
  grip.addEventListener('pointermove', function (e) { if (drag) drag.cur = setW(drag.w + e.clientX - drag.x, false); });
  function endDrag() {
    if (!drag) return;
    var w = drag.cur; drag = null;
    document.body.classList.remove('wp-resizing');
    if (w) setW(w, true);
  }
  grip.addEventListener('pointerup', endDrag);
  grip.addEventListener('pointercancel', endDrag);
  grip.addEventListener('lostpointercapture', endDrag);
  grip.addEventListener('dblclick', function (e) { e.preventDefault(); resetW(); });
  grip.addEventListener('keydown', function (e) {
    var w = rail.getBoundingClientRect().width;
    if (e.key === 'ArrowLeft') { setW(w - 16, true); e.preventDefault(); }
    else if (e.key === 'ArrowRight') { setW(w + 16, true); e.preventDefault(); }
    else if (e.key === 'Home') { resetW(); e.preventDefault(); }
  });
  // a window made smaller never leaves the rail wider than the cap
  window.addEventListener('resize', function () { if (savedW()) setW(savedW(), false); });

  // ---------- 3c. v4.0 (Option B): the strip of sections, and the rail becomes the light panel beside it ----------
  var strip = null;
  if (C.b !== false && !/[?&]railb=0(&|$)/.test(location.search)) { try { buildB(); } catch (e) { strip = null; } }
  // ---------- 3d. v4.1 (icon Set 3): every page in the light panel gets its own icon on a soft coloured tile ----------
  // Colour: in My lists, the job's stage (the same colours as the tags on the Jobs page); everywhere else, the kind
  // of page (green people, gold money, blue dates and times, grey paperwork and settings). A row nobody has mapped
  // keeps its own icon on a grey tile, so the column still lines up. Only with the strip (Option B) on.
  if (strip && !/[?&]tiles=0(&|$)/.test(location.search)) { try { tiles(rail); } catch (e) { } }
  function tiles(rail) {
    var P = {
      chase: 'M4.3 2.2h1.9l1 2.6-1.3 1a6.6 6.6 0 0 0 3.6 3.6l1-1.3 2.6 1v1.9a1.3 1.3 0 0 1-1.4 1.3A10.4 10.4 0 0 1 3 3.6a1.3 1.3 0 0 1 1.3-1.4zM10.2 1.8h4v4M14.2 1.8l-4 4',
      progress: 'M9.4 2.6l4 4-1.6 1.6-4-4zM8.6 5.4L2.4 11.6l2 2 6.2-6.2',
      newlead: 'M7 1.8c.5 2.9 1.3 3.7 4.2 4.2-2.9.5-3.7 1.3-4.2 4.2-.5-2.9-1.3-3.7-4.2-4.2 2.9-.5 3.7-1.3 4.2-4.2zM12.4 10.2v4M10.4 12.2h4',
      toquote: 'M4.5 1.8h7a1.5 1.5 0 0 1 1.5 1.5v9.4a1.5 1.5 0 0 1 -1.5 1.5h-7a1.5 1.5 0 0 1 -1.5 -1.5v-9.4a1.5 1.5 0 0 1 1.5 -1.5zM5.7 4.2h4.6a0.4 0.4 0 0 1 0.4 0.4v1.6a0.4 0.4 0 0 1 -0.4 0.4h-4.6a0.4 0.4 0 0 1 -0.4 -0.4v-1.6a0.4 0.4 0 0 1 0.4 -0.4zM5.8 9.4h.01M8 9.4h.01M10.2 9.4h.01M5.8 11.8h.01M8 11.8h.01M10.2 11.8h.01',
      sent: 'M14.2 1.8L1.8 7l5 2.2 2.2 5zM14.2 1.8L6.8 9.2',
      expiring: 'M4.4 1.8h7.2M4.4 14.2h7.2M5.2 1.8v1.6c0 1.8 2.8 3 2.8 4.6s-2.8 2.8-2.8 4.6v1.6M10.8 1.8v1.6c0 1.8-2.8 3-2.8 4.6s2.8 2.8 2.8 4.6v1.6',
      unopened: 'M1.6 8s2.4-4.4 6.4-4.4S14.4 8 14.4 8s-2.4 4.4-6.4 4.4S1.6 8 1.6 8zM6.1 8a1.9 1.9 0 1 0 3.8 0a1.9 1.9 0 1 0 -3.8 0M2.4 2.4l11.2 11.2',
      notnow: 'M1.8 8a6.2 6.2 0 1 0 12.4 0a6.2 6.2 0 1 0 -12.4 0M6.6 5.8v4.4M9.4 5.8v4.4',
      won: 'M4.8 2.2h6.4v3.4a3.2 3.2 0 0 1-6.4 0zM4.8 3.4H2.6v.6a2.2 2.2 0 0 0 2.4 2.2M11.2 3.4h2.2v.6A2.2 2.2 0 0 1 11 6.2M8 8.8v2.8M5.2 13.8h5.6M6 11.6h4v2.2H6z',
      lost: 'M1.8 8a6.2 6.2 0 1 0 12.4 0a6.2 6.2 0 1 0 -12.4 0M5.8 5.8l4.4 4.4M10.2 5.8l-4.4 4.4',
      past: 'M1.8 7.6L8 2.4l6.2 5.2M3.4 6.4v7.4h9.2V6.4M5.8 10.2l1.6 1.6 2.8-3',
      all: 'M8 1.8l6.2 3.2L8 8.2 1.8 5zM1.8 8l6.2 3.2L14.2 8M1.8 11l6.2 3.2 6.2-3.2',
      leads: 'M1.8 2.6h12.4L9.4 8.2v4.6l-2.8 1.4V8.2z',
      odoo: 'M1.8 9.4v3.8a.8.8 0 0 0 .8.8h10.8a.8.8 0 0 0 .8-.8V9.4M1.8 9.4h3.6l1 1.6h3.2l1-1.6h3.6M8 1.8v5.4M5.6 4.8L8 7.2l2.4-2.4',
      analytics: 'M2.4 13.6h11.2M4.6 11V8.2M8 11V4.4M11.4 11V6.6',
      roof: 'M1.4 8.6L8 3l6.6 5.6M3.4 7.4v6.2h9.2V7.4M10.8 4.4V2.6h1.6v3.2',
      partners: 'M3.2 3.2h9.6a1.4 1.4 0 0 1 1.4 1.4v6.8a1.4 1.4 0 0 1 -1.4 1.4h-9.6a1.4 1.4 0 0 1 -1.4 -1.4v-6.8a1.4 1.4 0 0 1 1.4 -1.4zM4.1 6.9a1.5 1.5 0 1 0 3 0a1.5 1.5 0 1 0 -3 0M3.4 10.4c.4-1 1.2-1.5 2.2-1.5s1.8.5 2.2 1.5M9.4 6.4h3M9.4 9h2',
      bids: 'M5.6 2.6H4.2a1 1 0 0 0-1 1v10a1 1 0 0 0 1 1h7.6a1 1 0 0 0 1-1v-10a1 1 0 0 0-1-1h-1.4M6.2 1.6h3.6a0.6 0.6 0 0 1 0.6 0.6v1a0.6 0.6 0 0 1 -0.6 0.6h-3.6a0.6 0.6 0 0 1 -0.6 -0.6v-1a0.6 0.6 0 0 1 0.6 -0.6zM5.4 7.2h5.2M5.4 9.8h5.2M5.4 12.2h3',
      visits: 'M8 14.4s-4.6-4.2-4.6-7.8a4.6 4.6 0 0 1 9.2 0c0 3.6-4.6 7.8-4.6 7.8zM6.3 6.6a1.7 1.7 0 1 0 3.4 0a1.7 1.7 0 1 0 -3.4 0',
      subcontracts: 'M4.2 1.8h5.6l2.8 2.8v9.6H4.2zM9.8 1.8v2.8h2.8M6 8h4.8M6 10.4h3.2M10.2 12.2l1-1 1.6 1.6',   // TRADES: a signed page
      applicants: 'M4 5.4a2.4 2.4 0 1 0 4.8 0a2.4 2.4 0 1 0 -4.8 0M1.8 13.6c.6-2.5 2.3-3.7 4.6-3.7s4 1.2 4.6 3.7M12.6 4.2v4M10.6 6.2h4',
      crewtoday: 'M4 5.4a2.4 2.4 0 1 0 4.8 0a2.4 2.4 0 1 0 -4.8 0M1.8 13.6c.6-2.5 2.3-3.7 4.6-3.7s4 1.2 4.6 3.7M10.4 6.4l1.4 1.4 2.6-2.8',
      tasktimes: 'M2.8 9a5.2 5.2 0 1 0 10.4 0a5.2 5.2 0 1 0 -10.4 0M8 9V6.2M6.4 1.8h3.2M12.2 4.4l1-1',
      categories: 'M2 2h6l6 6-6 6-6-6zM4.2 5.2a1 1 0 1 0 2 0a1 1 0 1 0 -2 0',
      services: 'M13.8 4.6l-2.2 2.2-2.2-.6-.6-2.2 2.2-2.2a3.6 3.6 0 0 0-4.6 4.6L2.2 10.6a1.6 1.6 0 0 0 2.3 2.3l4.2-4.2a3.6 3.6 0 0 0 5.1-4.1z',
      prices: 'M8 1.8v12.4M11 5.2c0-1.4-1.3-2.2-3-2.2S5 3.8 5 5.2c0 3 6 1.8 6 5 0 1.4-1.3 2.2-3 2.2s-3-.8-3-2.2',
      templates: 'M6.2 4.8h6.6a1.4 1.4 0 0 1 1.4 1.4v6.6a1.4 1.4 0 0 1 -1.4 1.4h-6.6a1.4 1.4 0 0 1 -1.4 -1.4v-6.6a1.4 1.4 0 0 1 1.4 -1.4zM2 11.2V3a1 1 0 0 1 1-1h8.2M7.2 9.6l1.6 1.6 3-3.2',
      jobcosts: 'M3.2 1.8h9.6v12.4l-1.6-1.1-1.6 1.1-1.6-1.1-1.6 1.1-1.6-1.1-1.6 1.1zM5.6 5h4.8M5.6 7.6h4.8M5.6 10.2h2.6',
      logins: 'M2.6 10.4a3 3 0 1 0 6 0a3 3 0 1 0 -6 0M7.8 8.2L14 2M11 5l2 2M9 7l2 2',
      library: 'M2.3 2.4h2.2a0.5 0.5 0 0 1 0.5 0.5v10.4a0.5 0.5 0 0 1 -0.5 0.5h-2.2a0.5 0.5 0 0 1 -0.5 -0.5v-10.4a0.5 0.5 0 0 1 0.5 -0.5zM5.5 2.4h2.2a0.5 0.5 0 0 1 0.5 0.5v10.4a0.5 0.5 0 0 1 -0.5 0.5h-2.2a0.5 0.5 0 0 1 -0.5 -0.5v-10.4a0.5 0.5 0 0 1 0.5 -0.5zM9.4 3.4l2.8-.8 2.4 10.8-2.8.8zM2.6 5h1.6M5.8 5h1.6',
      packs: 'M8 1.8l6 3v6.4l-6 3-6-3V4.8zM2 4.8l6 3 6-3M8 7.8v6.4M5 3.3l6 3',
      sync: 'M2.4 6.4a5.8 5.8 0 0 1 10.4-2M13.6 9.6a5.8 5.8 0 0 1-10.4 2M12.8 1.6v3h-3M3.2 14.4v-3h3',
      me: 'M5.4 5.6a2.6 2.6 0 1 0 5.2 0a2.6 2.6 0 1 0 -5.2 0M3.2 13.6c.7-2.6 2.5-3.8 4.8-3.8s4.1 1.2 4.8 3.8',
      out: 'M6.4 2.4H3.2v11.2h3.2M9.6 8h5M12.4 5.6L14.8 8l-2.4 2.4',
      overview: 'M2 11.6a6 6 0 0 1 12 0M8 11.6l2.6-3.4M7.4 11.6a0.6 0.6 0 1 0 1.2 0a0.6 0.6 0 1 0 -1.2 0M2 13.8h12',
      todos: 'M1.8 4.2l1.2 1.2 2-2.2M7.2 4.4h7M1.8 10l1.2 1.2 2-2.2M7.2 10.2h7',
      details: 'M1.8 8a6.2 6.2 0 1 0 12.4 0a6.2 6.2 0 1 0 -12.4 0M8 7.2v4M8 4.8v.01',
      docs: 'M5.4 1.8h4.8l3 3v7.4a.8.8 0 0 1-.8.8H5.4a.8.8 0 0 1-.8-.8V2.6a.8.8 0 0 1 .8-.8zM10.2 1.8v3h3M2.4 4.6v8.8a.8.8 0 0 0 .8.8h6.6',
      schedule: 'M3.5 3h9a1.5 1.5 0 0 1 1.5 1.5v8a1.5 1.5 0 0 1 -1.5 1.5h-9a1.5 1.5 0 0 1 -1.5 -1.5v-8a1.5 1.5 0 0 1 1.5 -1.5zM2 6.6h12M5.4 1.8v2.6M10.6 1.8v2.6M5 9.4h.01M8 9.4h.01M11 9.4h.01M5 11.6h.01M8 11.6h.01',
      team: 'M3.6 6a2.4 2.4 0 1 0 4.8 0a2.4 2.4 0 1 0 -4.8 0M2 13.4c.5-2.3 2-3.4 4-3.4s3.5 1.1 4 3.4M9.5 5.2a1.9 1.9 0 1 0 3.8 0a1.9 1.9 0 1 0 -3.8 0M11.2 9.2c1.6 0 2.7.9 3.1 2.6',
      quote: 'M3.4 1.8h6.2l3 3v9.4H3.4zM9.6 1.8v3h3M9.4 7.6c0-.7-.6-1.1-1.4-1.1s-1.4.4-1.4 1.1c0 1.5 2.8.9 2.8 2.4 0 .7-.6 1.1-1.4 1.1s-1.4-.4-1.4-1.1M8 5.8v.7M8 11.5v.7',
      contracts: 'M10.6 2.2l3 3-7.4 7.4-3.6.6.6-3.6zM9.2 3.6l3 3M9 14.2h5',
      subs: 'M2.8 10.6V9.8a5.2 5.2 0 0 1 10.4 0v.8M1.4 10.6h13.2v1.8H1.4zM6.4 5.1v5.5M9.6 5.1v5.5M6.4 5.1a4 4 0 0 1 3.2 0',
      payments: 'M2.6 4h10.8a1 1 0 0 1 1 1v6a1 1 0 0 1 -1 1h-10.8a1 1 0 0 1 -1 -1v-6a1 1 0 0 1 1 -1zM6.2 8a1.8 1.8 0 1 0 3.6 0a1.8 1.8 0 1 0 -3.6 0M4 6.4v.01M12 9.6v.01',
      costs: 'M3.2 4.2h9.6a1.4 1.4 0 0 1 1.4 1.4v6.8a1.4 1.4 0 0 1 -1.4 1.4h-9.6a1.4 1.4 0 0 1 -1.4 -1.4v-6.8a1.4 1.4 0 0 1 1.4 -1.4zM10.6 7.4h3.6v3.2h-3.6a1.6 1.6 0 0 1 0-3.2zM3.4 4.2l7.4-2.2.8 2.2',
      updates: 'M2 6.4h2.6l6.2-3.4v10L4.6 9.6H2zM4.6 9.6l.9 3.8h1.8l-.6-3.4M12.8 6.2a2.4 2.4 0 0 1 0 3.6',
      client: 'M3 2.6h10a1.2 1.2 0 0 1 1.2 1.2v8.4a1.2 1.2 0 0 1 -1.2 1.2h-10a1.2 1.2 0 0 1 -1.2 -1.2v-8.4a1.2 1.2 0 0 1 1.2 -1.2zM1.8 5.4h12.4M3.8 4h.01M5.4 4h.01M6.6 8.3a1.4 1.4 0 1 0 2.8 0a1.4 1.4 0 1 0 -2.8 0M5.6 12c.4-1.2 1.3-1.8 2.4-1.8s2 .6 2.4 1.8',
      share: 'M2.6 2h3.2a0.6 0.6 0 0 1 0.6 0.6v3.2a0.6 0.6 0 0 1 -0.6 0.6h-3.2a0.6 0.6 0 0 1 -0.6 -0.6v-3.2a0.6 0.6 0 0 1 0.6 -0.6zM10.2 2h3.2a0.6 0.6 0 0 1 0.6 0.6v3.2a0.6 0.6 0 0 1 -0.6 0.6h-3.2a0.6 0.6 0 0 1 -0.6 -0.6v-3.2a0.6 0.6 0 0 1 0.6 -0.6zM2.6 9.6h3.2a0.6 0.6 0 0 1 0.6 0.6v3.2a0.6 0.6 0 0 1 -0.6 0.6h-3.2a0.6 0.6 0 0 1 -0.6 -0.6v-3.2a0.6 0.6 0 0 1 0.6 -0.6zM9.6 9.6h1.6v1.6M12.4 9.6h1.6M9.6 12.4v1.6h1.6M12.4 12.4h1.6v1.6M4.2 4.2h.01M11.8 4.2h.01M4.2 11.8h.01',
      activity: 'M2.4 8a5.6 5.6 0 1 0 1.6-3.9M2.2 2.4v2.8H5M8 5.2V8l2 1.4'
    };
    // My lists (jobs_shell.js), by its label: the stage colour
    var LIST = { 'to chase': ['chase', 'client'], 'in progress': ['progress', 'build'], 'new leads': ['newlead', 'wait'], 'ready to quote': ['toquote', 'wait'],
      'quotes out': ['sent', 'client'], 'expiring soon': ['expiring', 'bad'], 'never opened': ['unopened', 'client'], 'not now': ['notnow', 'park'],
      'gone cold': ['tasktimes', 'park'], 'won': ['won', 'build'], 'lost': ['lost', 'bad'], 'past clients': ['past', 'build'], 'all jobs': ['all', 'park'] };
    // inside a job (job_shell.js), by the tab its link opens
    var TAB = { overview: ['overview', 'park'], todos: ['todos', 'park'], setup: ['details', 'park'], files: ['docs', 'park'], sched: ['schedule', 'client'],
      team: ['team', 'build'], contracts: ['contracts', 'park'], subs: ['subs', 'build'], money: ['payments', 'wait'], costs: ['costs', 'wait'],
      updates: ['updates', 'park'], client: ['client', 'build'], share: ['share', 'park'], activity: ['activity', 'client'] };
    // the sections' pages, by the file their link opens (first match wins)
    var FILE = [
      [/^leads\.php/, 'leads', 'build'], [/^odoo\.php/, 'odoo', 'park'], [/^analytics\.php/, 'analytics', 'wait'], [/roof/i, 'roof', 'wait'],
      [/^partners\.php/, 'partners', 'build'], [/^bids\.php/, 'bids', 'park'], [/^trades\.php/, 'subcontracts', 'build'], [/^sitevisits\.php/, 'visits', 'client'], [/^applicants\.php/, 'applicants', 'build'],
      [/^crew\.php\?(.*&)?screen=tasks/, 'tasktimes', 'client'], [/^crew\.php/, 'crewtoday', 'build'],
      [/^categories\.php/, 'categories', 'park'], [/^services\.php/, 'services', 'park'], [/^package_prices\.php/, 'prices', 'wait'],
      [/^todos\.php\?(.*&)?screen=templates/, 'templates', 'park'], [/^roles\.php/, 'team', 'park'], [/^costs\.php\?(.*&)?screen=costs/, 'jobcosts', 'wait'], [/^users\.php/, 'logins', 'park'],
      [/^cph_setup\.php/, 'client', 'build'], [/^library\.php\?(.*&)?tab=packs/, 'packs', 'park'],   // CP2a: Client portal (Setup) gets the Client page tile [/^library\.php/, 'library', 'park'], [/^crm\.php/, 'sync', 'park'], [/^account\.php/, 'me', 'park']
    ];
    function file(h) { return String(h || '').replace(/^[a-z]+:\/\/[^\/]+/i, '').replace(/^.*\//, ''); }
    function which(row) {
      var h = row.getAttribute('href') || '', i, m;
      if (row.classList.contains('wj-list')) { var s = row.querySelector('span'); return LIST[String(s ? s.textContent : '').replace(/\s+/g, ' ').trim().toLowerCase()] || null; }
      if (row.classList.contains('wp-jobnav')) {
        if (/^quote\.php/.test(file(h))) return ['quote', 'wait'];
        m = h.match(/[?&]tab=([a-z_]+)/); return (m && TAB[m[1]]) || null;
      }
      if (row.tagName === 'BUTTON' && row.closest('form.wp-logout')) return ['out', 'park'];
      for (i = 0; i < FILE.length; i++) if (FILE[i][0].test(file(h))) return [FILE[i][1], FILE[i][2]];
      return null;
    }
    function put(row) {
      var kf = which(row), key = kf ? kf[0] : 'keep', fam = kf ? kf[1] : 'park';
      var holder = row.querySelector('.navicon, .si');
      var have = (holder || row).querySelector('.wp-tile');
      if (have && have.getAttribute('data-k') === key) return;   // already done: never touch it twice
      var t = document.createElement('span'); t.className = 'wp-tile wpt-' + fam; t.setAttribute('data-k', key); t.setAttribute('aria-hidden', 'true');
      if (kf) t.innerHTML = '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' + P[key] + '"/></svg>';
      else { var own = (holder || row).querySelector('svg'); if (!own || have) return; t.appendChild(own); }
      if (holder) { holder.innerHTML = ''; holder.appendChild(t); }
      else { var first = row.querySelector(':scope > svg'); if (first) row.replaceChild(t, first); else if (have) row.replaceChild(t, have); else row.insertBefore(t, row.firstChild); }
      row.classList.add('wp-tiled');
    }
    function run() {
      rail.querySelectorAll('.wp-sec-grp a.wp-nav, .wp-sec-grp form.wp-logout button, button.wj-list, aside.side a.wp-jobnav').forEach(function (r) {
        if (r.closest('.dm-tree') || r.classList.contains('wp-back')) return;
        try { put(r); } catch (e) { }
      });
    }
    run();
    // My lists, the job's menu and crew.js's own icons arrive after this runs: catch them as they land
    if (window.MutationObserver) { var tto = 0; new MutationObserver(function () { clearTimeout(tto); tto = setTimeout(run, 30); }).observe(rail, { childList: true, subtree: true }); }
    window.addEventListener('load', run);
  }
  function buildB() {
    var SEC = [
      { k: 'today', label: 'Today', icon: 'sun' },
      { k: 'jobs', label: 'Jobs', icon: 'folder' },
      { k: 'sales', label: 'Sales', icon: 'lead', sub: 'Leads and quotes', order: ['leads.php', 'odoo.php', 'analytics.php'] },
      { k: 'trades', label: 'Trades', icon: 'case', sub: 'Subs, bids and hiring', order: ['partners.php', 'bids.php', 'sitevisits.php', 'trades.php', 'applicants.php'] },   // TRADES: Subcontracts after Site visits (which sits indented under Bid requests)
      { k: 'crew', label: 'Crew', icon: 'crew', sub: 'The field crew' },
      { k: 'setup', label: 'Setup', icon: 'gear', sub: 'Prices, templates and logins' }
    ];
    function file(h) { return String(h || '').replace(/^[a-z]+:\/\/[^\/]+/i, '').replace(/^.*\//, ''); }
    // where a page lives. A link nobody has placed yet goes under Setup, so nothing ever drops out of the menu.
    function known(h) {
      var f = file(h);
      if (/^today\.php/.test(f)) return 'today';
      if (/^(admin|quote)\.php/.test(f)) return 'jobs';
      if (/^(leads|odoo|analytics)\.php/.test(f) || /roof/i.test(f)) return 'sales';
      if (/^(partners|bids|bid2?_[a-z_]*|trades|sitevisits|applicants)\.php/.test(f)) return 'trades';   // TRADES: trades.php lives under Trades
      if (/^crew\.php/.test(f)) return 'crew';
      if (/^(categories|services|package_prices|users|library|crm|roles)\.php/.test(f) || /^todos\.php\?screen=templates/.test(f) || /^costs\.php\?screen=costs/.test(f)) return 'setup';
      return '';
    }
    function secOf(h) { return known(h) || 'setup'; }
    var links = Array.prototype.slice.call(grpAll.querySelectorAll('a.wp-nav'));
    var cur = null; links.forEach(function (a) { if (!cur && a.classList.contains('on')) cur = a; });
    var pageSec = cur ? secOf(cur.getAttribute('href')) : (known(C.page) || 'none');

    // the strip
    strip = el('nav', 'wp-strip'); strip.id = 'wp-strip'; strip.setAttribute('aria-label', 'Sections');
    var mark = el('a', 'wp-mark', 'W'); mark.setAttribute('href', brandLink ? brandLink.getAttribute('href') : 'admin.php'); mark.title = 'Wallaby Job Portal'; mark.setAttribute('aria-label', 'Wallaby Job Portal');
    strip.appendChild(mark);
    var btns = {}, groups = {};
    SEC.forEach(function (s) {
      var b;
      if (s.k === 'today' || s.k === 'jobs') {
        // the server's own link moves here, so its highlight and the Today count (todos.js) stay on it
        b = links.filter(function (a) { return known(a.getAttribute('href')) === s.k; })[0];
        if (!b) { b = el('a', 'wp-nav', '<span class="navicon" aria-hidden="true">' + ico(s.icon) + '</span>' + esc(s.label)); b.setAttribute('href', s.k === 'today' ? 'today.php' : 'admin.php'); }
        b.title = s.label;
      } else {
        b = el('button', '', '<span class="navicon" aria-hidden="true">' + ico(s.icon) + '</span><span class="wp-sec-l">' + esc(s.label) + '</span><em class="wp-sec-dot" hidden></em>');
        b.type = 'button'; b.title = s.label; b.setAttribute('aria-controls', 'wp-rail'); b.setAttribute('aria-pressed', 'false');
        b.addEventListener('click', function () { pick(s.k); });
        if (pageSec === s.k) b.classList.add('on');
        var g = el('div', 'wp-grp wp-sec-grp', '<div class="wp-sec-h"><strong>' + esc(s.label) + '</strong><small>' + esc(s.sub || '') + '</small></div>');
        g.setAttribute('data-sec', s.k); g.id = 'wp-sec-' + s.k;
        groups[s.k] = g;
      }
      b.classList.add('wp-sec'); b.setAttribute('data-sec', s.k);
      btns[s.k] = b; strip.appendChild(b);
    });
    var more = el('button', 'wp-sec wp-sec-more', '<span class="navicon" aria-hidden="true">' + ico('more') + '</span><span class="wp-sec-l">More</span><em class="wp-sec-dot" hidden></em>');
    more.type = 'button'; more.title = 'More'; more.setAttribute('data-sec', 'more'); more.setAttribute('aria-controls', 'wp-rail'); more.setAttribute('aria-pressed', 'false');
    if (pageSec === 'crew' || pageSec === 'setup' || pageSec === 'none') more.classList.add('on');
    more.addEventListener('click', function () { pick('more'); });
    btns.more = more; strip.appendChild(more);

    // the pages, into their sections (the server's order, then each section's own order)
    links.forEach(function (a) { var k = secOf(a.getAttribute('href')); if (groups[k]) groups[k].appendChild(a); });
    SEC.forEach(function (s) {
      if (!s.order || !groups[s.k]) return;
      s.order.forEach(function (f) { var a = groups[s.k].querySelector('a.wp-nav[href^="' + f + '"]'); if (a) groups[s.k].appendChild(a); });
    });
    // Site visits belongs to Bid requests: it sits right under it
    var sv = groups.trades.querySelector('a[href^="sitevisits.php"]');
    if (sv) sv.classList.add('wp-sub');
    // the account and Log out: kept in the panel for a phone (under More), copied into the strip for a desktop
    var acct = foot.querySelector('a[href*="account.php"]'), outForm = foot.querySelector('form.wp-logout');
    var gAcct = el('div', 'wp-grp wp-sec-grp wp-sec-acct'); gAcct.setAttribute('data-sec', 'account'); gAcct.id = 'wp-sec-account';
    var sfoot = el('div', 'wp-strip-foot');
    if (acct) {
      var ac = acct.cloneNode(true); ac.removeAttribute('id'); ac.className = 'wp-sec wp-sec-me' + (acct.classList.contains('on') ? ' on' : ''); sfoot.appendChild(ac);
      gAcct.appendChild(acct);
    }
    if (outForm) {
      var oc = outForm.cloneNode(true); oc.removeAttribute('id'); oc.className = 'wp-sec-out';
      var ob = oc.querySelector('button'); if (ob) { ob.className = 'wp-sec'; ob.innerHTML = '<span class="navicon" aria-hidden="true">' + ico('out') + '</span><span class="wp-sec-l">Log out</span>'; ob.title = 'Log out'; }
      sfoot.appendChild(oc);
      gAcct.appendChild(outForm);
    }
    strip.appendChild(sfoot);
    ['sales', 'trades', 'crew', 'setup'].forEach(function (k) { rail.insertBefore(groups[k], foot); });
    rail.insertBefore(gAcct, foot);
    grpAll.querySelectorAll('.wp-lbl').forEach(function (l) { l.parentNode.removeChild(l); });
    // a section with nothing in it for this login (Staff, Sales) has no button
    ['sales', 'trades', 'crew', 'setup'].forEach(function (k) { if (!groups[k].querySelector('a')) btns[k].hidden = true; });

    // counts: a section's button shows what its pages are waiting on (Leads waiting for a reply, and so on)
    function counts() {
      function sum(gs) { var n = 0; gs.forEach(function (g) { if (!g) return; g.querySelectorAll('.wp-ct, .sc').forEach(function (e) { if (e.hidden) return; var v = parseInt((e.textContent || '').replace(/[^0-9]/g, ''), 10); if (v > 0) n += v; }); }); return n; }
      function put(b, n) { var d = b && b.querySelector('.wp-sec-dot'); if (d) { d.textContent = n ? String(n) : ''; d.hidden = !n; } }
      ['sales', 'trades', 'crew', 'setup'].forEach(function (k) { put(btns[k], sum([groups[k]])); });
      put(more, sum([groups.crew, groups.setup]));
    }
    counts();
    if (window.MutationObserver) {
      var cto = 0;
      new MutationObserver(function () { clearTimeout(cto); cto = setTimeout(counts, 50); }).observe(rail, { childList: true, subtree: true, characterData: true });
    }

    // which section the panel shows. Pressing another section's button shows its pages without leaving the page;
    // pressing it again (or Escape) goes back to this page's own.
    var shown = pageSec;
    function hasPanel(k) {
      if (k === 'sales' || k === 'trades' || k === 'crew' || k === 'setup' || k === 'more') return true;
      if (k === 'today' && document.getElementById('td2-panel')) return true;   // TD1: the new Today's own panel
      if (k === 'jobs') { for (var i = 0; i < rail.children.length; i++) { var c = rail.children[i]; if ((c.tagName === 'ASIDE' && c.classList.contains('side')) || (c.classList.contains('wp-grp') && !c.classList.contains('wp-sec-grp') && c !== grpAll)) return true; } }
      return false;
    }
    function own(k) { return k === pageSec || (k === 'more' && (pageSec === 'crew' || pageSec === 'setup' || pageSec === 'none')); }
    function paint() {
      rail.setAttribute('data-show', shown);
      document.body.classList.toggle('wp-peek', !own(shown));
      document.body.classList.toggle('wp-nopanel', !hasPanel(shown));
      Object.keys(btns).forEach(function (k) { var b = btns[k]; var on = k === shown && !own(k); b.classList.toggle('wp-sec-shown', on); if (b.tagName === 'BUTTON') b.setAttribute('aria-pressed', k === shown ? 'true' : 'false'); });
    }
    function pick(k) {
      if (k === shown && !own(k)) k = pageSec;   // pressed twice: back to this page's own
      shown = k;
      if (document.body.classList.contains('wp-compact')) setCompact(false, true);
      paint();
    }
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !own(shown)) { shown = pageSec; paint(); } });
    // the job menu and the Jobs page's own lists arrive after this runs
    if (window.MutationObserver) new MutationObserver(paint).observe(rail, { childList: true });
    toggle.setAttribute('aria-label', 'Hide this list'); toggle.title = 'Hide this list';
    app.insertBefore(strip, app.firstChild);
    document.body.classList.add('wp-b');
    paint();
  }

  // ---------- 4. inside a job: the job's own side menu folds into the rail ----------
  // v3.7: the client card (Call / Text / Email) moves to the foot of the rail, where rail.css pins it, so it
  // stays in view however far the rail scrolls, as the v2.7 menu had it ("always reachable"). Moved, not
  // copied: msgs.js and job_shell.js still find it by its class.
  function pinCard(side) {
    var card = side.querySelector('.wj-contact');
    if (!card) return;
    card.classList.add('wp-card');
    rail.insertBefore(card, foot);
  }
  // The whole aside.side element moves into the rail (not just its children), so the other layers that look it
  // up by name (the v2.5 job shell, the v2.8 Documents folder tree) keep finding it and keep working.
  function mergeJob() {
    var shell = document.querySelector('.shell'); if (!shell) return;
    var side = null; Array.prototype.forEach.call(shell.children, function (c) { if (!side && c.tagName === 'ASIDE' && c.classList.contains('side')) side = c; });
    if (!side || side.getAttribute('data-wp-merged')) return;
    var ctxLink = document.querySelector('.jobctx a');
    var back = el('a', 'wp-nav wp-back', ico('back') + '<span>All jobs</span>'); back.setAttribute('href', (ctxLink && ctxLink.getAttribute('href')) || 'admin.php'); back.title = 'All jobs';
    side.insertBefore(back, side.firstChild);
    side.querySelectorAll('.sg').forEach(function (s) { s.classList.add('wp-lbl'); });
    side.querySelectorAll('a').forEach(function (a) { if (a.classList.contains('sidepic') || a.classList.contains('wp-back') || a.closest('.wj-contact') || a.closest('.dm-tree')) return; a.classList.add('wp-nav', 'wp-jobnav'); var sl = a.querySelector('.sl'); a.title = sl ? sl.textContent.trim() : labelOf(a); });
    // any link the job menu marks as current outranks the bar's "Jobs" highlight
    if (side.querySelector('a.on')) grpAll.querySelectorAll('a.on').forEach(function (a) { a.classList.remove('on'); });
    side.classList.add('wp-grp', 'wp-job'); side.id = side.id || 'wp-job';
    side.setAttribute('data-wp-merged', '1');
    rail.insertBefore(side, grpAll);
    pinCard(side);
    shell.classList.add('wp-merged'); document.body.classList.add('wp-injob');
    // links added to the menu later (the Documents folder tree redraws itself) get the rail look too
    if (window.MutationObserver) new MutationObserver(function () {
      side.querySelectorAll('a:not(.wp-nav):not(.sidepic)').forEach(function (a) { if (a.closest('.wj-contact') || a.closest('.dm-tree')) return; a.classList.add('wp-nav', 'wp-jobnav'); });
      pinCard(side);   // v3.7: a card drawn after the merge goes to the foot too
    }).observe(side, { childList: true, subtree: true });
  }
  // after every other DOMContentLoaded handler (the job shell builds its cards there, the Documents tree too)
  function later() { setTimeout(mergeJob, 0); }
  if (document.readyState === 'complete') later(); else document.addEventListener('DOMContentLoaded', later);
  window.addEventListener('load', mergeJob);

  window.WPRail = {
    rail: rail, all: grpAll, foot: foot, main: mainCol, ico: ico, strip: strip,
    addGroup: function (label, id) { var g = el('div', 'wp-grp'); if (id) g.id = id; if (label) g.appendChild(el('div', 'wp-lbl', esc(label))); rail.insertBefore(g, foot); return g; },
    navButton: function (label, iconKey, count) { var b = el('button', 'wp-nav', ico(iconKey) + '<span>' + esc(label) + '</span><em class="wp-ct">' + (count != null ? esc(count) : '') + '</em>'); b.type = 'button'; b.title = label; return b; },
    clearCurrent: function () { grpAll.querySelectorAll('a.on').forEach(function (a) { a.classList.remove('on'); }); }
  };
})();
