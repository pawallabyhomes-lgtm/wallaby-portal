/* Wallaby portal v2.4 (v4.0: Latest uploads with previews on All documents; v4.1: the client's to-do list; v4.2: no empty column beside it) - side-menu shell for the CLIENT and TEAM pages.
   It only MOVES the page's existing blocks into screens; every form, link and button is the original one.
   If anything goes wrong it switches itself off and the classic one-page layout shows. */
(function(){
  'use strict';
  var CFG = window.WP_SHELL || {};
  var ROLE = CFG.role;
  var H = document.documentElement;
  function bail(){ H.classList.remove('wps-pre'); document.body && document.body.classList.remove('wps-on'); }
  if (['client','team','permit','crew'].indexOf(ROLE) < 0){ bail(); return; }
  var TAG = {client:'Client portal', team:'Project team', permit:'Inspector \u00b7 Permitting', crew:'Crew \u00b7 Job site'}[ROLE];

  var IC = {
    home:'<path d="M4 11 12 4l8 7v9h-5v-6H9v6H4z"/>', folder:'<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
    photo:'<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="10" r="1.6"/><path d="m4 18 5-5 4 4 3-3 4 4"/>',
    cal:'<rect x="4" y="5" width="16" height="15" rx="2"/><path d="M4 10h16M9 3v4M15 3v4"/>', pen:'<path d="M4 20h4L19 9l-4-4L4 16zM14 6l4 4"/>',
    card:'<rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18M7 15h4"/>', team:'<circle cx="9" cy="9" r="3"/><path d="M3 19a6 6 0 0 1 12 0M16 6a3 3 0 0 1 0 6M17 14a6 6 0 0 1 4 5"/>',
    msg:'<path d="M4 5h16v11H9l-5 4z"/>', chev:'<path d="m9 6 6 6-6 6"/>', menu:'<path d="M4 7h16M4 12h16M4 17h16"/>', plus:'<path d="M12 5v14M5 12h14"/>',
    doc:'<path d="M6 3h9l4 4v14H6zM14 3v5h5M9 13h7M9 17h5"/>', search:'<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>', user:'<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>'
  };
  function ic(n, c){ return '<svg class="wps-i ' + (c || '') + '" viewBox="0 0 24 24" aria-hidden="true">' + (IC[n] || IC.doc) + '</svg>'; }
  function el(tag, cls, html){ var e = document.createElement(tag); if (cls) e.className = cls; if (html != null) e.innerHTML = html; return e; }
  function esc(s){ return String(s == null ? '' : s).replace(/[&<>"]/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  function txt(e){ return e ? (e.textContent || '').replace(/\s+/g, ' ').trim() : ''; }
  function headText(sh){ // heading text without pills / controls
    var c = sh.cloneNode(true); c.querySelectorAll('.spill,.tpill,.sx-ctrls,button,svg').forEach(function(x){ x.remove(); }); return txt(c);
  }
  var MONTHS = {jan:0,feb:1,mar:2,apr:3,may:4,jun:5,jul:6,aug:7,sep:8,oct:9,nov:10,dec:11};
  function parseDate(s){ var m = /([A-Z][a-z]{2})[a-z]*\.? (\d{1,2}),? (\d{4})/.exec(s || ''); if (!m) return 0; var mo = MONTHS[m[1].toLowerCase()]; return mo == null ? 0 : new Date(+m[3], mo, +m[2]).getTime(); }
  function store(k, v){ try { if (v === undefined) return localStorage.getItem(k); localStorage.setItem(k, v); } catch(e){ return null; } }

  function build(){
    var main = document.querySelector('main'); if (!main) throw new Error('no main');
    var header = document.querySelector('body > header'), jobHero = document.querySelector('body > .job');
    // ---- 1. collect the page's blocks -------------------------------------------------
    var sects = Array.prototype.slice.call(main.querySelectorAll('.sect'));
    if (!sects.length){ // older layout: headings followed by loose content - wrap them ourselves
      var heads = Array.prototype.slice.call(main.querySelectorAll(':scope > .shead'));
      heads.forEach(function(h){ var s = el('section', 'sect'); h.parentNode.insertBefore(s, h); var n = h, nx; do { nx = n.nextSibling; s.appendChild(n); n = nx; } while (n && !(n.nodeType === 1 && (n.classList.contains('shead') || n.tagName === 'SCRIPT' || n.classList.contains('updated')))); sects.push(s); });
    }
    if (!sects.length) throw new Error('no sections');
    var views = [], byKey = {};
    function addView(key, title, icon, group, node, opt){ var v = {key:key, title:title, icon:icon, group:group, node:node, opt:opt || {}}; views.push(v); byKey[key] = v; return v; }

    var folders = [], sched = null;
    sects.forEach(function(s, i){
      var sh = s.querySelector('.shead'), id = sh ? sh.id : '', title = sh ? headText(sh) : 'Section ' + (i + 1), low = title.toLowerCase();
      var key, icon = 'doc', group = 'more';
      if (s.querySelector('.gantt,.sched') && !s.querySelector('#quotebox')){ key = 'schedule'; icon = 'cal'; group = 'project'; title = ROLE === 'team' ? 'Key dates' : 'Schedule'; sched = s; }   // CP2a.2: the proposal's own timeline does not make it the Schedule
      else if (id === 'teamdir'){ key = 'team'; icon = 'team'; group = 'people'; title = 'Project team'; }
      else if (id === 'clientbrief'){ key = 'brief'; icon = 'user'; group = 'brief'; title = 'Client & brief'; }   // CB1
      else if (id === 'msgbox'){ key = 'messages'; icon = 'msg'; group = 'people'; title = 'Messages'; }
      else if (id === 'teamnotes'){ key = 'notes'; icon = 'msg'; group = 'people'; title = 'Group notes'; }
      else if (/^sec-/.test(id)){ key = 'f-' + id; icon = 'folder'; group = 'files'; }
      else if (/payment/.test(low)){ key = 'payments'; icon = 'card'; group = 'paper'; title = 'Payments'; }
      else if (/quote|proposal|estimate/.test(low)){ key = 'quote'; icon = 'doc'; group = 'paper'; }
      else { key = 'x-' + (s.getAttribute('data-key') || i); }
      if (byKey[key]) key += '-' + i;
      var v = addView(key, title, icon, group, s);
      if (group === 'files') folders.push(v);
    });

    // ---- 2. page skeleton ------------------------------------------------------------
    var shell = el('div', 'wps-shell'), side = el('aside', 'wps-side'), body = el('div', 'wps-body');
    main.parentNode.insertBefore(shell, main); shell.appendChild(side); shell.appendChild(body); body.appendChild(main);
    var foot = document.querySelector('body > footer'); if (foot) body.appendChild(foot);
    if (header){
      var burger = el('button', 'wps-burger', ic('menu')); burger.type = 'button'; burger.setAttribute('aria-label', 'Menu');
      burger.onclick = function(){ document.body.classList.toggle('wps-menu'); };
      header.insertBefore(burger, header.firstChild);
      header.appendChild(el('span', 'wps-tag', TAG));
    }
    var scrim = el('div', 'wps-scrim'); scrim.onclick = function(){ document.body.classList.remove('wps-menu'); }; document.body.appendChild(scrim);

    // things that sit above every screen (result banners, the who-are-you box) stay at the top of <main>
    var topbits = el('div', 'wps-top'); main.insertBefore(topbits, main.firstChild);
    var loose = [];
    Array.prototype.slice.call(main.children).forEach(function(c){
      if (c === topbits || c.tagName === 'SCRIPT' || c.classList.contains('sects')) return;
      if (c.classList.contains('gbanner') || c.id === 'whoami'){ topbits.appendChild(c); return; }
      if (c.id === 'welcometip' || c.classList.contains('teambanner')){ c.style.display = 'none'; c.setAttribute('data-wps-hidden', '1'); return; }
      if (c.classList.contains('updated')){ return; }
      if (c.classList.contains('sect')) return;
      loose.push(c); // anything we do not recognise (owner's note, approval cards...) goes onto the Overview, never lost
    });

    // ---- 3. screens -------------------------------------------------------------------
    var stage = el('div', 'wps-stage'); var sectsWrap = main.querySelector('.sects');
    if (sectsWrap && sectsWrap.parentNode === main) main.insertBefore(stage, sectsWrap); else main.appendChild(stage);
    function screen(key){ var d = el('div', 'wps-view'); d.setAttribute('data-v', key); stage.appendChild(d); return d; }
    var scrOverview = screen('overview');
    views.forEach(function(v){ v.screen = screen(v.key); v.screen.appendChild(v.node); });
    if (sectsWrap && !sectsWrap.children.length) sectsWrap.style.display = 'none';

    // ---- 4. tidy each document folder ---------------------------------------------------
    var allFiles = [], allPics = [], lastVisit = +(store('wps-seen-' + CFG.slug) || 0);
    folders.forEach(function(v){
      var sb = v.node.querySelector('.sbody') || v.node, rows = [];
      Array.prototype.slice.call(sb.querySelectorAll(':scope > a.set')).forEach(function(a){
        var row = el('div', 'wps-row'); a.parentNode.insertBefore(row, a); row.appendChild(a);
        var nx = row.nextElementSibling; if (nx && nx.classList.contains('cml')){ row.appendChild(nx); var ca = nx.querySelector('a'); if (ca && /comment on this/i.test(ca.textContent)){ ca.title = txt(ca); ca.textContent = '\uD83D\uDCAC Comment'; } }
        var when = parseDate(txt(a.querySelector('.meta'))); var isNew = lastVisit && when && when > lastVisit;
        if (isNew){ var nm = a.querySelector('.name'); if (nm) nm.insertAdjacentHTML('beforeend', ' <span class="wps-new">NEW</span>'); }
        rows.push(row); allFiles.push({a:a, when:when, folder:v.title, key:v.key, isNew:isNew, name:txt(a.querySelector('.name')) || txt(a)});
      });
      sb.querySelectorAll('.pics .pic').forEach(function(p){ allPics.push({p:p, key:v.key, folder:v.title}); });
      if (rows.length > 8){
        var extra = rows.slice(8), more = el('button', 'wps-more', 'Show ' + extra.length + ' older file' + (extra.length > 1 ? 's' : '')); more.type = 'button';
        extra.forEach(function(r){ r.classList.add('wps-older'); });
        more.onclick = function(){ var open = sb.classList.toggle('wps-showall'); more.textContent = open ? 'Hide older files' : 'Show ' + extra.length + ' older file' + (extra.length > 1 ? 's' : ''); };
        extra[0].parentNode.insertBefore(more, extra[0]);
      }
      var up = sb.querySelector('form.tupform, form[enctype*="multipart"]');
      if (up){
        up.classList.add('wps-up'); var add = el('button', 'wps-btn wps-ghost wps-add', ic('plus') + 'Add a file'); add.type = 'button';
        add.onclick = function(){ up.classList.toggle('wps-open'); if (up.classList.contains('wps-open')) up.scrollIntoView({block:'center', behavior:'smooth'}); };
        v.addBtn = add;
      }
      v.count = rows.length + sb.querySelectorAll('.pics .pic').length;
      v.hasNew = rows.some(function(r){ return r.querySelector('.wps-new'); });
      var pill = v.node.querySelector('.shead .spill, .shead .tpill'); v.pill = pill ? txt(pill) : '';
    });
    allFiles.sort(function(a, b){ return b.when - a.when; });

    // every screen gets a proper title; the old coloured heading bar is hidden by CSS
    views.forEach(function(v){
      var h = el('div', 'wps-vh', (v.group === 'files' ? '<div class="wps-crumb">Documents &rsaquo; ' + esc(v.title) + '</div>' : '') + '<h1>' + esc(v.title) + '</h1>' + (v.pill ? '<span class="wps-chip">' + esc(v.pill) + '</span>' : ''));
      if (v.addBtn){ var r = el('div', 'wps-vh-r'); r.appendChild(v.addBtn); h.appendChild(r); }
      v.screen.insertBefore(h, v.screen.firstChild);
    });

    // ---- 5. extra screens: All documents, Photos ----------------------------------------------
    var scrAll = null, scrPics = null;
    if (allFiles.length){
      scrAll = screen('docs');
      scrAll.innerHTML = '<div class="wps-vh"><h1>All documents</h1><p>Every file on this project, newest first. Pick a folder in the menu to narrow it down.</p></div><label class="wps-search">' + ic('search') + '<input type="search" placeholder="Search documents" aria-label="Search documents"></label><div class="wps-list"></div><div class="wps-empty" style="display:none">No documents match that search.</div>';
      var list = scrAll.querySelector('.wps-list');
      allFiles.forEach(function(f){
        var c = f.a.cloneNode(true); c.removeAttribute('id'); var row = el('div', 'wps-row'); row.appendChild(c);
        var m = c.querySelector('.meta'); if (m) m.insertAdjacentHTML('afterbegin', '<span class="wps-in">' + esc(f.folder) + '</span> &middot; ');
        row.setAttribute('data-q', (f.name + ' ' + f.folder).toLowerCase()); list.appendChild(row);
      });
      scrAll.querySelector('input').addEventListener('input', function(){
        var q = this.value.toLowerCase().trim(), n = 0;
        list.querySelectorAll('.wps-row').forEach(function(r){ var hit = !q || r.getAttribute('data-q').indexOf(q) > -1; r.style.display = hit ? '' : 'none'; if (hit) n++; });
        scrAll.querySelector('.wps-empty').style.display = n ? 'none' : '';
      });
    }
    if (allPics.length){
      scrPics = screen('photos');
      scrPics.innerHTML = '<div class="wps-vh"><h1>Photos</h1><p>Photos and renders from every folder. Tap one to open it full size.</p></div><div class="pics wps-pics"></div>';
      var pg = scrPics.querySelector('.wps-pics'); allPics.forEach(function(x){ var c = x.p.cloneNode(true); c.title = x.folder; pg.appendChild(c); });
    }

    // ---- 5b. v4.0: "Latest uploads" with previews at the top of All documents (Photos if there are no documents) ----
    // Newest first across every folder this person can see, with a "New" tag on anything added since their last visit.
    // The cards are plain links to the same files the lists below link to; nothing new can be opened through them.
    (function(){
      var host = scrAll || scrPics; if (!host) return;
      var items = [];
      allFiles.forEach(function(f){ var th = f.a.querySelector('.pdfthumb[data-pdf]'); items.push({kind: th ? 'pdf' : 'doc', when: f.when, name: f.name, folder: f.folder, isNew: !!f.isNew, a: f.a, pdf: th ? th.getAttribute('data-pdf') : ''}); });
      allPics.forEach(function(x){
        var img = x.p.querySelector('img'), a = x.p.querySelector('a'), when = parseDate(x.p.getAttribute('data-date') || '');
        items.push({kind: 'img', when: when, name: (img && img.getAttribute('alt')) || 'Photo', folder: x.folder, isNew: !!(lastVisit && when && when > lastVisit), src: img ? (img.getAttribute('src') || '') : '', href: a ? (a.getAttribute('href') || '') : ''});
      });
      if (!items.length) return;
      items.forEach(function(x, i){ x.k = i; });
      items.sort(function(a, b){ return (b.when - a.when) || (a.k - b.k); });
      var top = items.slice(0, 6), nNew = items.filter(function(x){ return x.isNew; }).length;
      var box = el('section', 'wps-lu'); box.setAttribute('aria-labelledby', 'wps-lu-h');
      box.innerHTML = '<div class="wps-luh"><h2 id="wps-lu-h">Latest uploads</h2>' + (nNew ? '<span>' + nNew + ' new since your last visit</span>' : '') + '</div><div class="wps-lug"></div>';
      var g = box.querySelector('.wps-lug');
      var io = ('IntersectionObserver' in window) ? new IntersectionObserver(function(es){ es.forEach(function(e){ if (e.isIntersecting){ io.unobserve(e.target); luPdf(e.target); } }); }, {rootMargin: '200px'}) : null;
      top.forEach(function(x){
        var c = el('a', 'wps-luc');
        if (x.kind === 'img'){ c.href = x.href || x.src; c.target = '_blank'; c.rel = 'noopener'; }
        else { c.href = x.a.getAttribute('href') || '#'; var dn = x.a.getAttribute('download'); if (dn !== null) c.setAttribute('download', dn); }
        c.innerHTML = '<span class="wps-lut"></span><span class="wps-lun"></span><span class="wps-lum"></span>';
        var t = c.querySelector('.wps-lut');
        if (x.kind === 'img' && x.src){ var im = el('img'); im.alt = ''; im.loading = 'lazy'; im.src = x.src; t.appendChild(im); }
        else { t.innerHTML = '<span class="wps-lupg" aria-hidden="true"><i></i><i></i><i></i><i></i></span>'; if (x.pdf){ t.setAttribute('data-pdf', x.pdf); if (io) io.observe(t); else luPdf(t); } }
        if (x.isNew) t.insertAdjacentHTML('beforeend', '<b class="wps-lunew">New</b>');
        c.querySelector('.wps-lun').textContent = x.name;
        c.querySelector('.wps-lum').textContent = x.folder + (x.when ? ' · ' + shortDay(x.when) : '');
        c.setAttribute('aria-label', x.name + ', in ' + x.folder + (x.when ? ', ' + shortDay(x.when) : '') + (x.isNew ? ', new' : ''));
        g.appendChild(c);
      });
      var vh = host.querySelector('.wps-vh');
      if (vh && vh.parentNode === host) host.insertBefore(box, vh.nextSibling); else host.insertBefore(box, host.firstChild);
      function shortDay(t){ var d = new Date(t), m = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'][d.getMonth()]; return m + ' ' + d.getDate() + (d.getFullYear() !== new Date().getFullYear() ? ', ' + d.getFullYear() : ''); }
      function luPdf(box){
        var lib = window.pdfjsLib, url = box.getAttribute('data-pdf'); if (!lib || !url) return;
        try { if (!lib.GlobalWorkerOptions.workerSrc) lib.GlobalWorkerOptions.workerSrc = 'pdf.worker.min.js'; } catch(e){}
        lib.getDocument({url: url, rangeChunkSize: 262144}).promise.then(function(pdf){ return pdf.getPage(1); }).then(function(page){
          var base = page.getViewport({scale: 1}), dpr = Math.min(window.devicePixelRatio || 1, 2), v = page.getViewport({scale: 300 / base.width});
          var cv = document.createElement('canvas'); cv.width = Math.round(v.width * dpr); cv.height = Math.round(v.height * dpr);
          var ctx = cv.getContext('2d'); ctx.scale(dpr, dpr);
          return page.render({canvasContext: ctx, viewport: v}).promise.then(function(){ var pg = box.querySelector('.wps-lupg'); if (pg) pg.remove(); box.insertBefore(cv, box.firstChild); });
        }).catch(function(){ /* the page shape stays */ });
      }
    })();

    // ---- 6. Overview ------------------------------------------------------------------------
    var tasks = [], miles = [];
    if (sched){
      sched.querySelectorAll('.gtrow').forEach(function(r){
        var bar = r.querySelector('.gbar'), st = 'next'; if (bar){ ['done','now','next','todo'].forEach(function(k){ if (bar.classList.contains(k)) st = k; }); }
        var tx = r.querySelector('.gtx'), name = tx ? txt(tx.firstElementChild || tx) : txt(r.querySelector('.gtl')), who = tx && tx.children.length > 1 ? txt(tx.children[1]) : '';
        if (tx && !tx.firstElementChild) name = txt(tx);
        tasks.push({name:name, who:who, st:st, note:bar ? txt(bar) : ''});
      });
      if (!tasks.length) sched.querySelectorAll('.srow').forEach(function(r){ var st = 'next'; ['done','now','next','todo'].forEach(function(k){ if (r.classList.contains(k)) st = k; }); var t2 = r.querySelector('.t'), w2 = r.querySelector('.w'), n2 = r.querySelector('.n'); tasks.push({name:t2 ? txt(t2) : (txt(r.firstElementChild) || txt(r)), who:'', st:st, note:[w2 ? txt(w2).replace(/^[\s\u00b7]+/, '') : '', n2 ? txt(n2) : ''].filter(Boolean).join(' \u00b7 ')}); });   // CP1: the undated list's title only (its status word and date were read into the name)
      sched.querySelectorAll('.gmstone .gml').forEach(function(m){ miles.push(txt(m)); });
    }
    var done = tasks.filter(function(t){ return t.st === 'done'; }).length, nowT = tasks.filter(function(t){ return t.st === 'now'; });
    var nextT = tasks.filter(function(t){ return t.st === 'next' || t.st === 'todo'; });
    var hr = new Date().getHours(), greet = hr < 12 ? 'Good morning' : hr < 18 ? 'Good afternoon' : 'Good evening';
    var who = ROLE === 'team' ? (CFG.member || '') : (CFG.client || '');
    var hero = '<div class="wps-hero"><small>' + esc(ROLE === 'client' ? 'Your project' : TAG) + ' &middot; ' + esc(CFG.today || '') + '</small><h1>' + (ROLE === 'team' ? (who ? 'Welcome back, ' + esc(who.split(',')[0]) : 'Welcome to the project workspace') : ROLE === 'permit' ? 'Permitted plans and documents' : ROLE === 'crew' ? 'Plans, photos and schedule' : greet + (who ? ', ' + esc(who) : '')) + '</h1><p>' + esc(CFG.job || '') + (nowT.length ? '. Happening now: ' + esc(nowT.slice(0, 2).map(function(t){ return t.name; }).join(' and ')) + '.' : '.') + '</p>';
    if (tasks.length){
      if (tasks.length <= 7){ hero += '<div class="wps-steps">' + tasks.map(function(t, i){ return '<div class="wps-st ' + (t.st === 'done' ? 'done' : t.st === 'now' ? 'now' : '') + '"><b>' + (t.st === 'done' ? '&#10003;' : (i + 1)) + '</b>' + esc(t.name) + '</div>'; }).join('') + '</div>'; }
      else { hero += '<div class="wps-prog"><div class="wps-bar"><i style="width:' + Math.round(done / tasks.length * 100) + '%"></i></div><span>' + done + ' of ' + tasks.length + ' steps done</span></div>'; }
    }
    hero += '</div>';
    var html = hero + '<div class="wps-loose"></div><div class="wps-cols"><div class="wps-colA"></div><div class="wps-colB"></div></div>';
    scrOverview.innerHTML = html;
    var looseBox = scrOverview.querySelector('.wps-loose'), colA = scrOverview.querySelector('.wps-colA'), colB = scrOverview.querySelector('.wps-colB');
    loose.forEach(function(n){ looseBox.appendChild(n); });
    function card(title, inner){ return el('div', 'wps-card', '<h2>' + title + '</h2>' + inner); }
    function goBtn(key, label){ return '<button type="button" class="wps-link" data-go="' + esc(key) + '">' + label + ' &rsaquo;</button>'; }
    // what needs this person: any signature / approval form still on the page
    var todo = [];
    views.forEach(function(v){
      v.node.querySelectorAll('canvas').forEach(function(cv){ var f = cv.closest('form'); if (f && !f.closest('[data-wps-counted]')){ f.setAttribute('data-wps-counted', '1'); var t = f.closest('.apcard,.ap,.card,.sbody') , nm = t ? txt(t.querySelector('.apn,.name,b,strong')) : ''; todo.push({key:v.key, name:nm || 'A document needs your signature', sub:'In ' + v.title}); } });
    });
    looseBox.querySelectorAll('canvas').forEach(function(cv){ var f = cv.closest('form'); if (f && !f.getAttribute('data-wps-counted')){ f.setAttribute('data-wps-counted', '1'); todo.push({key:'overview', name:'A document needs your signature', sub:'Just above on this screen'}); } });
    // v4.1: new photos since the last visit are a to-do for the client too, and on the client's page everything they
    // have to do sits in one "Your to-do list" (todos_lib.php prints it; signatures and new photos join it here)
    if (ROLE === 'client' && scrPics && lastVisit){
      var nPics = allPics.filter(function(x){ var d = parseDate(x.p.getAttribute('data-date') || ''); return d && d > lastVisit; }).length;
      if (nPics) todo.push({key:'photos', name:'Look through ' + nPics + ' new photo' + (nPics === 1 ? '' : 's'), sub:'Added since your last visit', btn:'Look through them', icon:'photo'});
    }
    todo = [].map.call(looseBox.querySelectorAll('[data-cx4-wait]'), function(c, i){ var h = c.querySelector('h2'); return {key:'cx4-' + i, name:h ? txt(h) : 'Your agreement is ready to sign', sub:'Read it and sign it in the signing room', btn:'Open the signing room'}; }).concat(todo);   // CX4: an agreement waiting to be signed is on the to-do list
    var ytdBox = ROLE === 'client' ? document.querySelector('.wt-cb[data-ytd]') : null;
    if (ytdBox && !looseBox.contains(ytdBox)) looseBox.insertBefore(ytdBox, looseBox.firstChild);
    var ytdList = ytdBox ? ytdBox.querySelector('[data-ytd-list]') : null;
    if (todo.length && ytdList){
      ytdList.insertAdjacentHTML('afterbegin', todo.map(function(t){ return '<div class="wt-cb-r"><span class="wt-cb-i" aria-hidden="true"></span><div class="wt-cb-t"><strong>' + esc(t.name) + '</strong><small>' + esc(t.sub) + '</small></div><button type="button" class="wt-cb-b' + (t.key !== 'photos' ? ' p' : '') + '" data-go="' + esc(t.key) + '">' + esc(t.btn || 'Review and sign') + '</button></div>'; }).join(''));
      var nOpen = ytdList.querySelectorAll('.wt-cb-r:not(.done)').length, ytdH = ytdBox.querySelector('#wt-cb-h'), ytdN = ytdH ? ytdH.querySelector('span') : null, ytdNote = ytdBox.querySelector('.wt-cb-note');
      if (ytdN) ytdN.innerHTML = '&middot; ' + nOpen; else if (ytdH) ytdH.insertAdjacentHTML('beforeend', ' <span>&middot; ' + nOpen + '</span>');
      if (ytdNote && nOpen) ytdNote.textContent = 'A few things from you keep your project on time. We see each one as soon as it\u2019s done.';
    } else if (todo.length){ colA.appendChild(card((ROLE === 'team' ? 'Needed from you' : (ROLE === 'client' ? 'Your to-do list' : 'Waiting on you')) + ' <span class="wps-badge">' + todo.length + '</span>', todo.map(function(t){ return '<div class="wps-todo"><div class="wps-ic">' + ic(t.icon || 'pen') + '</div><div class="wps-t"><strong>' + esc(t.name) + '</strong><small>' + esc(t.sub) + '</small></div><button type="button" class="wps-btn wps-sm" data-go="' + esc(t.key) + '">' + esc(t.btn || 'Review & sign') + '</button></div>'; }).join(''))); }
    if (nowT.length){ colA.appendChild(card('Happening now', nowT.slice(0, 4).map(function(t){ return '<div class="wps-todo"><div class="wps-ic">' + ic('cal') + '</div><div class="wps-t"><strong>' + esc(t.name) + '</strong><small>' + esc([t.who, t.note].filter(Boolean).join(' · ')) + '</small></div></div>'; }).join('') + goBtn('schedule', ROLE === 'team' ? 'All key dates' : 'Full schedule'))); }
    var up = miles.map(function(m){ return {name:m, sub:''}; }).concat(nextT.slice(0, 3).map(function(t){ return {name:t.name, sub:[t.who, t.note].filter(Boolean).join(' · ')}; })).slice(0, 4);
    if (up.length){ colB.appendChild(card('Coming up', up.map(function(u){ return '<div class="wps-kd"><span class="wps-dot"></span><div><strong>' + esc(u.name) + '</strong>' + (u.sub ? '<small>' + esc(u.sub) + '</small>' : '') + '</div></div>'; }).join('') + (byKey.schedule ? goBtn('schedule', 'See it on the schedule') : ''))); }
    if (byKey.payments && ROLE === 'client'){ colB.appendChild(card('Payments', '<p class="wps-muted">Your contract total, what has been paid and anything due.</p>' + goBtn('payments', 'Open payments'))); }
    if (byKey.messages || byKey.notes){ var mk = byKey.messages ? 'messages' : 'notes'; colB.appendChild(card(byKey.messages ? 'Questions?' : 'Notes for the group', '<p class="wps-muted">' + (byKey.messages ? 'Send us a message any time. For anything urgent, call or text.' : 'Leave a note everyone on the project can see.') + '</p>' + goBtn(mk, byKey.messages ? 'Send a message' : 'Open group notes'))); }
    var cx4Ws = looseBox.querySelectorAll('[data-cx4-wait]'); if (cx4Ws.length){ var cx4H = cx4Ws[0].closest('.cx4-home'); if (cx4H) looseBox.insertBefore(cx4H, looseBox.firstChild); scrOverview.querySelectorAll('[data-go^="cx4-"]').forEach(function(bt){ var a = (cx4Ws[+bt.getAttribute('data-go').slice(4)] || document).querySelector('a.cx4-btn'); if (!a) return; var l = document.createElement('a'); l.className = bt.className; l.href = a.getAttribute('href'); l.textContent = bt.textContent; l.style.textDecoration = 'none'; bt.replaceWith(l); }); }   // CX4: the sign-now card stays at the top of Home, and its to-do row opens the signing room
    if (!colA.children.length && !(ytdList && ytdList.querySelector('.wt-cb-r:not(.done)'))){ var ro = ROLE === 'permit' || ROLE === 'crew'; colA.appendChild(card(ro ? 'Always the current set' : 'You are all caught up', '<p class="wps-muted">' + (ro ? 'Everything here is the latest version. Open Documents in the menu to find a drawing.' : 'Nothing is waiting on you right now.') + '</p>' + (ro && (scrAll || folders.length) ? goBtn(scrAll ? 'docs' : folders[0].key, 'Open documents') : ''))); }
    // v4.2: when "Your to-do list" sits full width above and nothing needs the wide left column, the cards on the right
    // (Coming up, Payments, Questions) line up from the left instead of leaving an empty column beside them
    if (!colA.children.length && colB.children.length){
      colA.parentNode.classList.add('wps-one'); colA.remove();
      if (!document.getElementById('wps-one-css')){ var oneCss = document.createElement('style'); oneCss.id = 'wps-one-css'; oneCss.textContent = 'html body .wps-cols.wps-one{display:block}html body .wps-cols.wps-one .wps-colB{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:18px;align-items:start;margin-bottom:18px}html body .wps-cols.wps-one .wps-colB>.wps-card{margin:0}'; document.head.appendChild(oneCss); }
    }
    if (allFiles.length){
      var fresh = allFiles.filter(function(f){ return f.isNew; }), show = (fresh.length ? fresh : allFiles).slice(0, 5);
      var sec = el('div', null, '<div class="wps-subh">' + (fresh.length ? 'New since your last visit' : 'Latest files') + '<button type="button" class="wps-link" data-go="docs">All documents &rsaquo;</button></div><div class="wps-list"></div>');
      show.forEach(function(f){ var c = f.a.cloneNode(true); c.removeAttribute('id'); var row = el('div', 'wps-row'); row.appendChild(c); var m = c.querySelector('.meta'); if (m) m.insertAdjacentHTML('afterbegin', '<span class="wps-in">' + esc(f.folder) + '</span> &middot; '); sec.querySelector('.wps-list').appendChild(row); });
      scrOverview.appendChild(sec);
    }
    if (allPics.length){ var ps = el('div', null, '<div class="wps-subh">Latest photos<button type="button" class="wps-link" data-go="photos">All photos &rsaquo;</button></div><div class="pics wps-pics wps-strip"></div>'); allPics.slice(0, 4).forEach(function(x){ ps.querySelector('.wps-pics').appendChild(x.p.cloneNode(true)); }); scrOverview.appendChild(ps); }
    var upd = main.querySelector(':scope > .updated'); if (upd) scrOverview.appendChild(upd);

    // ---- 6b. CP2a (3 Nov 2026): the client home, "The Journey" (cph_view.php prints it; cph.css and cph.js style and run
    // it). When job.php printed one, it IS the Overview: the generic welcome and cards built just above are set aside,
    // only what needs the client stays on top of it (an agreement to sign, an approval card, a form or a signature pad),
    // and the to-dos worked out above (signatures, new photos) join its Get ready list. Anything else the old Overview
    // showed (on a job with trade partners: the old schedule chart, its own countdown and its legend) stays in the page,
    // hidden: the home's countdown, road and Day by day carry the dates. Client page only: the team, crew and inspector
    // pages never have one.
    var cphHome = ROLE === 'client' ? scrOverview.querySelector('[data-cph-home]') : null;
    if (cphHome){ try {
      var cphTop = el('div', 'wps-loose cph-loose'), cphAside = el('div', 'cph-aside'), cphUpd = scrOverview.querySelector(':scope > .updated');
      cphAside.hidden = true; cphAside.setAttribute('aria-hidden', 'true');
      var cphUrgent = function(n){ return n.nodeType === 1 && (n.matches('.cx4-home, [data-cx4-wait], .apcard, .apok, form') || !!n.querySelector('canvas, [data-cx4-wait], .apcard, form')); };
      [].slice.call(looseBox.childNodes).forEach(function(n){ if (n !== cphHome) (cphUrgent(n) ? cphTop : cphAside).appendChild(n); });
      while (scrOverview.firstChild) scrOverview.removeChild(scrOverview.firstChild);
      scrOverview.appendChild(cphTop); scrOverview.appendChild(cphHome); if (cphUpd) scrOverview.appendChild(cphUpd); scrOverview.appendChild(cphAside);
      var cphNx = cphHome.querySelector('[data-nx-card]');   // NX1: Your next steps lists agreements, approvals and the proposal itself; anything else (new photos) joins it from here
      if (cphNx){ var cphCov = ' ' + (cphNx.getAttribute('data-nx-covers') || '') + ' '; todo = todo.filter(function(t){ return !/^(cx4-|f-)/.test(t.key) && cphCov.indexOf(' ' + t.key + ' ') < 0; }); [].slice.call(cphTop.querySelectorAll('.cx4c')).forEach(function(c){ if (!c.hasAttribute('data-cx4-signed')) c.style.display = 'none'; }); }
      var cphList = cphNx ? cphNx.querySelector('[data-nx-extra]') : cphHome.querySelector('[data-cph-todo]');
      if (cphList && todo.length){
        var cphW = ['None', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten'];
        cphList.innerHTML = todo.map(function(t){ var a = /^cx4-/.test(t.key) ? (cx4Ws[+t.key.slice(4)] || document).querySelector('a.cx4-btn') : null, lb = esc(t.btn || 'Review and sign');
          return '<div class="cph-tick cph-gen"><span class="cph-check" aria-hidden="true"></span><span class="cph-tt"><b>' + esc(t.name) + '</b><small>' + esc(t.sub) + '</small></span>' + (a ? '<a class="cph-btn cph-sm" href="' + esc(a.getAttribute('href')) + '">' + lb + '</a>' : '<button type="button" class="cph-btn cph-sm' + (t.key === 'photos' ? ' cph-ghost' : '') + '" data-go="' + esc(t.key) + '">' + lb + '</button>') + '</div>'; }).join('');
        cphList.hidden = false;
        var cphB = cphList.closest('[data-cph-block],[data-cph-solo]'); if (cphB){ cphB.hidden = false; cphB.classList.remove('cph-empty'); }
        cphHome.querySelectorAll('[data-cph-needs="ready"]').forEach(function(b){ b.hidden = false; });
        var cphH = cphHome.querySelector('[data-cph-count]'); if (cphH){ var cphN = (+cphH.getAttribute('data-cph-count') || 0) + todo.length; cphH.textContent = (cphW[cphN] || cphN) + ' thing' + (cphN === 1 ? '' : 's') + ' for you'; }
      }
    } catch (cphErr){ if (window.console) console.warn('Client home:', cphErr); } }

    // ---- 7. side menu ---------------------------------------------------------------------------
    var pct = tasks.length ? Math.round(done / tasks.length * 100) : 0;
    side.innerHTML = '<div class="wps-proj"><strong>' + esc(CFG.job || '') + '</strong>' + (tasks.length ? '<div class="wps-bar"><i style="width:' + pct + '%"></i></div><em>' + done + ' of ' + tasks.length + ' steps done</em>' : '') + '</div><div class="wps-me" style="display:none"></div><nav class="wps-nav"></nav><div class="wps-contact"><div class="wps-c"><strong>' + esc(CFG.contact || 'Wallaby') + '</strong><small>' + (ROLE === 'client' ? 'Your point of contact' : 'General contractor') + '</small><div class="wps-cr">' + (CFG.tel ? '<a href="tel:' + esc(CFG.tel) + '">Call</a><a href="sms:' + esc(CFG.tel) + '">Text</a>' : '') + (CFG.email ? '<a href="mailto:' + esc(CFG.email) + '">Email</a>' : '') + '</div></div></div>';
    var nav = side.querySelector('.wps-nav');
    function item(key, label, icon, extra){ var b = el('button', 'wps-n', ic(icon) + '<span>' + esc(label) + '</span>' + (extra || '')); b.type = 'button'; b.setAttribute('data-go', key); return b; }
    function group(label){ nav.appendChild(el('div', 'wps-lbl', label)); }
    group(ROLE === 'client' ? 'Your project' : 'This project');
    nav.appendChild(item('overview', 'Overview', 'home'));
    if (byKey.brief) nav.appendChild(item('brief', byKey.brief.title, 'user'));   // CB1: right under Overview
    if (byKey.schedule) nav.appendChild(item('schedule', byKey.schedule.title, 'cal'));
    if (scrPics) nav.appendChild(item('photos', 'Photos', 'photo', '<i class="wps-ct">' + allPics.length + '</i>'));
    if (folders.length){
      group('Files');
      var db = el('button', 'wps-n wps-docs', ic('folder') + '<span>Documents</span>' + ic('chev', 'wps-chev') + '<i class="wps-ct">' + allFiles.length + '</i>'); db.type = 'button'; nav.appendChild(db);
      var sub = el('div', 'wps-sub'); nav.appendChild(sub);
      if (scrAll) sub.appendChild(item('docs', 'All documents', 'doc'));
      folders.forEach(function(v){ sub.appendChild(item(v.key, v.title, 'folder', (v.hasNew ? '<i class="wps-nd" title="New files"></i>' : '') + '<i class="wps-ct">' + v.count + '</i>')); });
      db.onclick = function(){ var open = sub.classList.toggle('wps-open'); db.classList.toggle('wps-open', open); if (open && !/^f-|^docs$/.test(cur)) go(scrAll ? 'docs' : folders[0].key); };
    }
    var paper = views.filter(function(v){ return v.group === 'paper'; }), people = views.filter(function(v){ return v.group === 'people'; }), more = views.filter(function(v){ return v.group === 'more'; });
    if (paper.length){ group('Paperwork'); paper.forEach(function(v){ nav.appendChild(item(v.key, v.title, v.icon)); }); }
    if (people.length){ group('People'); people.forEach(function(v){ nav.appendChild(item(v.key, v.title, v.icon)); }); }
    if (more.length){ group('More'); more.forEach(function(v){ nav.appendChild(item(v.key, v.title, v.icon)); }); }

    // phone bottom bar
    var bb = el('div', 'wps-bbar'); document.body.appendChild(bb);
    [['overview','Home','home'], (scrAll || folders.length) ? [scrAll ? 'docs' : folders[0].key,'Documents','folder'] : null, byKey.schedule ? ['schedule', ROLE === 'team' ? 'Dates' : 'Schedule','cal'] : null, byKey.messages ? ['messages','Messages','msg'] : byKey.notes ? ['notes','Notes','msg'] : null].forEach(function(x){ if (x) bb.appendChild(item(x[0], x[1], x[2])); });
    var mb = el('button', 'wps-n', ic('menu') + '<span>More</span>'); mb.type = 'button'; mb.onclick = function(){ document.body.classList.toggle('wps-menu'); }; bb.appendChild(mb);

    // ---- 8. moving between screens -----------------------------------------------------------------
    var cur = '';
    function go(key, quiet){
      if (!stage.querySelector('.wps-view[data-v="' + key + '"]')) key = 'overview';
      cur = key;
      stage.querySelectorAll('.wps-view').forEach(function(v){ v.classList.toggle('wps-cur', v.getAttribute('data-v') === key); });
      document.querySelectorAll('[data-go]').forEach(function(b){ if (b.classList.contains('wps-n')) b.classList.toggle('wps-cur', b.getAttribute('data-go') === key); });
      var inDocs = /^f-|^docs$/.test(key), s = nav.querySelector('.wps-sub'), d = nav.querySelector('.wps-docs');
      if (s && inDocs){ s.classList.add('wps-open'); d.classList.add('wps-open'); }
      if (d) d.classList.toggle('wps-in', inDocs);
      document.body.classList.remove('wps-menu');
      try { sessionStorage.setItem('wps-view-' + CFG.slug, key); } catch(e){}
      if (!quiet){ try { history.replaceState(null, '', '#' + key); } catch(e){} window.scrollTo(0, 0); }
    }
    document.addEventListener('click', function(e){ var b = e.target.closest('[data-go]'); if (b){ e.preventDefault(); go(b.getAttribute('data-go')); } });
    function viewOf(node){ var v = node && node.closest ? node.closest('.wps-view') : null; return v ? v.getAttribute('data-v') : ''; }
    function fromHash(){
      var h = decodeURIComponent((location.hash || '').slice(1)); if (!h) return false;
      if (stage.querySelector('.wps-view[data-v="' + h.replace(/"/g, '') + '"]')){ go(h, true); return true; }
      var t = document.getElementById(h); var k = viewOf(t); // old links such as #msgbox, #teamdir, #sec-... still land in the right place
      if (k){ go(k, true); setTimeout(function(){ t.scrollIntoView({block:'start'}); }, 60); return true; }
      return false;
    }
    window.addEventListener('hashchange', fromHash);
    // links inside the page that point at an anchor on this same page
    document.addEventListener('click', function(e){ var a = e.target.closest('a[href^="#"]'); if (!a) return; var t = document.getElementById(a.getAttribute('href').slice(1)), k = viewOf(t); if (k && k !== cur){ go(k, true); } });
    var start = 'overview';
    if (!fromHash()){
      var ban = topbits.querySelector('.gbanner'), last = null; try { last = sessionStorage.getItem('wps-view-' + CFG.slug); } catch(e){}
      if (ban && last) start = last; // just uploaded / sent something: come back to the screen they were on
      go(start, true);
    }
    store('wps-seen-' + CFG.slug, String(Date.now()));

    // ---- 9. team: never ask "who are you" twice -------------------------------------------------------
    if (ROLE === 'team'){
      var box = document.getElementById('whoami'), sel = document.getElementById('whosel'), meBox = side.querySelector('.wps-me');
      var paint = function(){
        if (!sel) return; var opt = sel.options[sel.selectedIndex], known = !!sel.value;
        if (box) box.classList.toggle('wps-hide', known || (CFG.owner && !box.classList.contains('wps-force')));
        meBox.style.display = (known || CFG.owner) ? '' : 'none';
        if (!known && CFG.owner){ meBox.innerHTML = '<span class="wps-av">' + ic('user') + '</span><div><strong>Previewing the team page</strong><small>You are signed in as the office &middot; <button type="button" class="wps-pick">Post as a team member</button></small></div>'; }
        if (known){ var nm = opt.getAttribute('data-name') || opt.textContent; meBox.innerHTML = '<span class="wps-av">' + esc(nm.replace(/[^A-Za-z ]/g, '').split(' ').filter(Boolean).slice(0, 2).map(function(w){ return w[0]; }).join('').toUpperCase()) + '</span><div><strong>' + esc(nm) + '</strong><small>Signed in &middot; <button type="button" class="wps-notme">Not you?</button></small></div>'; }
      };
      var remember = function(id){ // ask the server to remember this person on this device (long-lived, survives Safari clean-ups)
        if (!CFG.ident) return; try { var fd = new FormData(); fd.append('j', CFG.slug); fd.append('t', CFG.tkey || ''); fd.append('member', id || ''); fd.append('act', id ? 'remember' : 'forget'); fetch(CFG.ident, {method:'POST', body:fd, credentials:'same-origin'}); } catch(e){}
      };
      if (sel){
        if (!sel.value && CFG.me && sel.querySelector('option[value="' + CFG.me + '"]')){ sel.value = CFG.me; sel.dispatchEvent(new Event('change')); }
        sel.addEventListener('change', function(){ paint(); remember(sel.value); });
        side.addEventListener('click', function(e){ if (e.target.classList.contains('wps-pick') && box){ box.classList.add('wps-force'); paint(); document.body.classList.remove('wps-menu'); window.scrollTo(0, 0); return; }
          if (e.target.classList.contains('wps-notme')){ var ch = document.getElementById('wa-change'); if (ch) ch.click(); else { sel.value = ''; sel.dispatchEvent(new Event('change')); } remember(''); paint(); document.body.classList.remove('wps-menu'); window.scrollTo(0, 0); } });
        setTimeout(paint, 0);
      }
    }
    document.body.classList.add('wps-on', 'wps-' + ROLE);
    H.classList.remove('wps-pre');
  }

  function start(){ try { build(); } catch (err){ bail(); if (window.console) console.warn('Portal shell switched off:', err); } }
  if (document.readyState !== 'loading') start(); else document.addEventListener('DOMContentLoaded', start);
  setTimeout(function(){ H.classList.remove('wps-pre'); }, 3000); // never leave the page hidden
})();
