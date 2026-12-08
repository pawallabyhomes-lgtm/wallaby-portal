/* cb1.js (pack CB1, 11 Nov 2026): View on every file, and the client card on the team Overview.
   - A PDF or a photo opens in a viewer on the page (every page of a PDF, zoom, Download, Close, Esc); the file is
     read through the same cfile.php link the page already had, so nothing can be opened that could not be before.
   - Other files (CAD, Word, Excel, zip) keep downloading as before.
   - Each file row gets its own Download link next to View.
   - Team page: the short client card from "Client & brief" goes on the Overview, and the brief screen gets tiles of
     the latest files with a picture of their first page. */
(function(){
  'use strict';
  var CFG = window.WP_CB1 || {}, VIEW = /\.(pdf|jpe?g|png|gif|webp)$/i, IMG = /\.(jpe?g|png|gif|webp)$/i;
  function esc(s){ return String(s == null ? '' : s).replace(/[&<>"]/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  // the file's own name: the download name if the link has one, else the f= part of the cfile.php link
  function fileName(a){
    var d = a.getAttribute('download'); if (d) return d;
    var sib = a.parentNode && a.parentNode.querySelector(':scope > a.dl[download]'); if (sib && sib.getAttribute('download')) return sib.getAttribute('download');   // a photo: its Download button has the friendly name
    var h = a.getAttribute('href') || '', m = /[?&]f=([^&#]*)/.exec(h);
    try { return m ? decodeURIComponent(m[1]) : h.split(/[?#]/)[0]; } catch(e){ return ''; }
  }
  function rawName(a){ var h = a.getAttribute('href') || '', m = /[?&]f=([^&#]*)/.exec(h); try { return m ? decodeURIComponent(m[1]) : ''; } catch(e){ return ''; } }
  function viewable(a){ var h = a.getAttribute('href') || ''; if (!/cfile\.php\?/.test(h) || /[?&]dl=/.test(h)) return false; return VIEW.test(rawName(a)); }
  function title(a){ return titleRaw(a).replace(/\s+Latest\s+\u00b7.*$/, '').trim(); }
  function titleRaw(a){ var tn = a.querySelector('.cb1-tn'); if (tn) return tn.textContent; var im = a.querySelector('img[alt]'); if (im && im.getAttribute('alt')) return im.getAttribute('alt'); var n = a.querySelector('.name, .wps-lun'); return n ? (n.childNodes[0] && n.childNodes[0].nodeType === 3 ? n.childNodes[0].nodeValue : n.textContent).replace(/\s+/g, ' ').trim() : fileName(a); }

  /* ---------------- the viewer ---------------- */
  // One PDF open at a time, on one shared pdf.js worker. Pages are drawn as they scroll into view, and each canvas is
  // kept under 16 million pixels (iPad Safari draws nothing above that). Closing frees the PDF.
  var box = null, lastFocus = null, zoom = 1, cur = null, job = 0, doc = null, worker = null, io = null;
  var MAXPX = 16000000;
  function loadPdfJs(cb){
    if (window.pdfjsLib) return cb(window.pdfjsLib);
    var s = document.createElement('script'); s.src = CFG.pdfjs || 'cp1_pdf.min.js';
    s.onload = function(){ cb(window.pdfjsLib || null); }; s.onerror = function(){ cb(null); }; document.head.appendChild(s);
  }
  function lib0(cb){ loadPdfJs(function(lib){
    if (!lib) return cb(null);
    try { if (!lib.GlobalWorkerOptions.workerSrc) lib.GlobalWorkerOptions.workerSrc = CFG.worker || 'cp1_pdf.worker.min.js'; } catch(e){}
    try { if (!worker && lib.PDFWorker) worker = new lib.PDFWorker({name: 'cb1'}); } catch(e){ worker = null; }
    cb(lib);
  }); }
  function openPdf(lib, url){ var o = {url: url, rangeChunkSize: 262144}; if (worker) o.worker = worker; return lib.getDocument(o).promise; }
  function freeDoc(){ if (io){ io.disconnect(); io = null; } if (doc){ try { doc.destroy(); } catch(e){} doc = null; } }
  function focusables(){ return [].filter.call(box.querySelectorAll('button, a[href]'), function(el){ return el.offsetParent !== null; }); }
  function build(){
    box = document.createElement('div'); box.className = 'cb1-vw'; box.hidden = true;
    box.setAttribute('role', 'dialog'); box.setAttribute('aria-modal', 'true'); box.setAttribute('aria-labelledby', 'cb1-vw-t');
    box.innerHTML = '<div class="cb1-vw-bar"><div class="cb1-vw-t" id="cb1-vw-t"></div>'
      + '<button type="button" class="cb1-vw-b" data-z="-1" aria-label="Zoom out">&minus;</button><button type="button" class="cb1-vw-b" data-z="1" aria-label="Zoom in">+</button>'
      + '<a class="cb1-vw-b cb1-vw-dl" href="#">Download</a><button type="button" class="cb1-vw-b cb1-vw-x" aria-label="Close">&times;</button></div>'
      + '<div class="cb1-vw-pg" tabindex="-1"></div>';
    document.body.appendChild(box);
    box.querySelector('.cb1-vw-x').onclick = close;
    box.addEventListener('click', function(e){ var z = e.target.closest('[data-z]'); if (z){ var nz = Math.max(0.5, Math.min(3, zoom + (+z.getAttribute('data-z')) * 0.25)); if (nz !== zoom){ zoom = nz; paint(); } } if (e.target === box.querySelector('.cb1-vw-pg')) close(); });
    document.addEventListener('keydown', function(e){
      if (!box || box.hidden) return;
      if (e.key === 'Escape'){ e.preventDefault(); close(); }
      else if (e.key === 'Tab'){ var f = focusables(), first = f[0], last = f[f.length - 1]; if (!f.length) return;
        if (f.indexOf(document.activeElement) < 0){ e.preventDefault(); (e.shiftKey ? last : first).focus(); }
        else if (e.shiftKey && document.activeElement === first){ e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last){ e.preventDefault(); first.focus(); } }
    });
  }
  function open(a){
    if (!box) build();
    freeDoc(); lastFocus = document.activeElement; zoom = 1;
    cur = {href: a.getAttribute('href'), name: title(a), dl: fileName(a), img: IMG.test(rawName(a))};
    box.querySelector('.cb1-vw-t').textContent = cur.name;
    var dl = box.querySelector('.cb1-vw-dl'); dl.href = cur.href; dl.setAttribute('download', cur.dl);
    box.hidden = false; document.documentElement.classList.add('cb1-noscroll');
    paint();
    box.querySelector('.cb1-vw-x').focus();
  }
  function close(){ if (!box) return; job++; freeDoc(); box.hidden = true; box.querySelector('.cb1-vw-pg').innerHTML = ''; document.documentElement.classList.remove('cb1-noscroll'); if (lastFocus && lastFocus.focus) lastFocus.focus(); }
  function paint(){
    var pg = box.querySelector('.cb1-vw-pg'), my = ++job;
    if (io){ io.disconnect(); io = null; }
    pg.innerHTML = '';
    if (cur.img){ var im = document.createElement('img'); im.alt = cur.name; im.src = cur.href; im.style.width = Math.round(zoom * 100) + '%'; pg.appendChild(im); return; }
    pg.innerHTML = '<p class="cb1-vw-msg">Opening&hellip;</p>';
    var fail = function(){ if (my === job) pg.innerHTML = '<p class="cb1-vw-msg">This file could not be shown here. Use Download.</p>'; };
    lib0(function(lib){
      if (my !== job) return;
      if (!lib) return fail();
      (doc ? Promise.resolve(doc) : openPdf(lib, cur.href).then(function(d){ if (my !== job){ try { d.destroy(); } catch(e){} throw 0; } doc = d; return d; })).then(function(pdf){
        return pdf.getPage(1).then(function(p1){
          if (my !== job) return;
          pg.innerHTML = '';
          var v1 = p1.getViewport({scale: 1}), w = Math.max(200, Math.min(pg.clientWidth - 24, 1100)) * zoom, ratio = v1.height / v1.width;
          var draw = function(slot, n){
            pdf.getPage(n).then(function(page){
              if (my !== job) return;
              var v0 = page.getViewport({scale: 1}), cssW = w, cssH = w * v0.height / v0.width, dpr = Math.min(window.devicePixelRatio || 1, 2);
              if (cssW * cssH * dpr * dpr > MAXPX) dpr = Math.max(1, Math.sqrt(MAXPX / (cssW * cssH)));
              if (cssW * cssH * dpr * dpr > MAXPX){ var k = Math.sqrt(MAXPX / (cssW * cssH * dpr * dpr)); cssW *= k; cssH *= k; }
              var v = page.getViewport({scale: cssW / v0.width});
              var cv = document.createElement('canvas'); cv.width = Math.floor(v.width * dpr); cv.height = Math.floor(v.height * dpr);
              cv.style.width = Math.round(v.width) + 'px'; cv.setAttribute('role', 'img'); cv.setAttribute('aria-label', cur.name + ', page ' + n + ' of ' + pdf.numPages);
              var ctx = cv.getContext('2d'); ctx.scale(dpr, dpr);
              return page.render({canvasContext: ctx, viewport: v}).promise.then(function(){ if (my === job){ slot.innerHTML = ''; slot.style.height = ''; slot.appendChild(cv); } page.cleanup(); });
            }).catch(function(){});
          };
          var slots = [];
          for (var n = 1; n <= pdf.numPages; n++){ var s = document.createElement('div'); s.className = 'cb1-vw-slot'; s.setAttribute('data-n', n); s.style.width = Math.round(w) + 'px'; s.style.height = Math.round(w * ratio) + 'px'; pg.appendChild(s); slots.push(s); }
          if ('IntersectionObserver' in window){
            io = new IntersectionObserver(function(es){ es.forEach(function(e){ if (e.isIntersecting){ io.unobserve(e.target); draw(e.target, +e.target.getAttribute('data-n')); } }); }, {root: pg, rootMargin: '600px 0px'});
            slots.forEach(function(s){ io.observe(s); });
          } else slots.forEach(function(s, i){ draw(s, i + 1); });
        });
      }).catch(function(x){ if (x !== 0) fail(); });
    });
  }
  document.addEventListener('click', function(e){
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    var a = e.target.closest('a.set, a.wps-luc, a.cb1-tile, .pic > a:not(.dl)'); if (!a || !viewable(a)) return;
    e.preventDefault(); open(a);
  });

  /* ---------------- View and Download on every row ---------------- */
  function rows(){
    document.querySelectorAll('a.set').forEach(function(a){
      if (a.getAttribute('data-cb1') || !viewable(a)) return; a.setAttribute('data-cb1', '1');
      var pill = a.querySelector('.dl'); if (pill){ pill.textContent = 'View'; pill.classList.add('cb1-v'); }
      var d = document.createElement('a'); d.className = 'cb1-dl'; d.href = a.getAttribute('href'); d.setAttribute('download', fileName(a)); d.textContent = 'Download';
      d.setAttribute('aria-label', 'Download ' + title(a));
      a.parentNode.insertBefore(d, a.nextSibling);
    });
  }

  /* ---------------- team page: the client card on the Overview, file tiles on the brief ---------------- */
  function team(){
    var sec = document.querySelector('.sbody.cb1'); if (!sec) return;
    var ov = sec.querySelector('[data-cb1-ov]'), home = document.querySelector('.wps-view[data-v="overview"]');
    if (ov && home){ var hero = home.querySelector('.wps-hero'); ov.classList.add('cb1-ov-on'); if (hero && hero.nextSibling) home.insertBefore(ov, hero.nextSibling); else home.insertBefore(ov, home.firstChild); }
    var holder = sec.querySelector('[data-cb1-files]'), tiles = holder ? holder.querySelector('.cb1-tiles') : null; if (!tiles) return;
    var src = document.querySelector('.wps-view[data-v="docs"] .wps-list') ? document.querySelectorAll('.wps-view[data-v="docs"] .wps-list a.set') : document.querySelectorAll('.wps-view[data-v^="f-"] a.set:not(.old)');
    var seen = {}, n = 0;
    [].forEach.call(src, function(a){
      var h = a.getAttribute('href'); if (n >= 4 || seen[h]) return; seen[h] = 1; n++;
      var meta = a.querySelector('.meta'), t = document.createElement('a'); t.className = 'cb1-tile'; t.href = h; t.setAttribute('download', fileName(a));
      t.innerHTML = '<span class="cb1-th"><span class="cb1-ph">' + esc((rawName(a).split('.').pop() || 'file').toUpperCase()) + '</span></span><span class="cb1-tn"></span><span class="cb1-tm"></span>';
      t.querySelector('.cb1-tn').textContent = title(a); t.querySelector('.cb1-tm').textContent = meta ? meta.textContent.replace(/\s+/g, ' ').trim() : '';
      tiles.appendChild(t);
      if (/\.pdf$/i.test(rawName(a)) && viewable(a)) thumb(t.querySelector('.cb1-th'), h);
    });
    var more = document.createElement('div'); more.className = 'cb1-more'; more.innerHTML = '<button type="button" class="wps-link" data-go="docs">All documents &rsaquo;</button>';
    if (n){ holder.hidden = false; if (document.querySelector('.wps-view[data-v="docs"]')) holder.appendChild(more); }
  }
  function thumb(el, url){
    var go = function(){ lib0(function(lib){ if (!lib) return; var keep = null;
      openPdf(lib, url).then(function(p){ keep = p; return p.getPage(1); }).then(function(page){
        var v0 = page.getViewport({scale: 1}), v = page.getViewport({scale: 260 / v0.width}), cv = document.createElement('canvas'), d = Math.min(window.devicePixelRatio || 1, 2);
        cv.width = Math.round(v.width * d); cv.height = Math.round(v.height * d); var c = cv.getContext('2d'); c.scale(d, d);
        return page.render({canvasContext: c, viewport: v}).promise.then(function(){ el.innerHTML = ''; el.appendChild(cv); });
      }).catch(function(){}).then(function(){ if (keep){ try { keep.destroy(); } catch(e){} } }); }); };
    if ('IntersectionObserver' in window){ var o = new IntersectionObserver(function(es){ es.forEach(function(e){ if (e.isIntersecting){ o.disconnect(); go(); } }); }, {rootMargin: '200px'}); o.observe(el); } else go();
  }

  function start(){ try { rows(); team(); } catch (err){ if (window.console) console.warn('CB1:', err); } }
  if (document.readyState !== 'loading') start(); else document.addEventListener('DOMContentLoaded', start);
})();
