/* clientdocs.js (CP1.1, 3 Nov 2026) - the CLIENT's job page only.
   1. Add photos or files from every screen: a card on the Overview, Add files on All documents and on Photos, and
      drag-and-drop anywhere. A short "Which folder?" step, a size and type check, then the chosen folder's OWN upload
      form on this page is sent (the same form its "Add a file" button opens), so the server side, the limits, the
      spinner and the email to Wallaby are exactly as before.
   2. A real first-page preview on every PDF (folder lists, All documents, Latest uploads, the Overview). Drawn once
      in the browser with pdf.js, then kept on the server (cthumb.php) so the next visit shows it straight away.
   Anything that fails leaves the page as it was. Switch off with ?classic=1 (the whole new layout) or delete this file. */
(function () {
  'use strict';
  var CD = window.WP_CD || {};
  if (!CD.slug) return;
  var SLUG = CD.slug;
  var EXT = (CD.ext || []).map(function (x) { return String(x).toLowerCase(); });
  // limits from the server: maxMb is the smaller of the portal's limit and PHP's upload_max_filesize; PHP drops any file past max_file_uploads
  var MAXMB = +CD.maxMb || 25, MAXB = MAXMB * 1048576, POSTB = (+CD.postMb || 0) * 1048576, MAXF = Math.max(0, +CD.maxFiles || 0);
  var MBT = (Math.round(MAXMB * 10) / 10) + ' MB';   // "25 MB", "2 MB", "0.5 MB"
  var ACCEPT = EXT.map(function (x) { return '.' + x; }).join(',');

  function el(tag, cls, html) { var e = document.createElement(tag); if (cls) e.className = cls; if (html != null) e.innerHTML = html; return e; }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function txt(e) { return e ? (e.textContent || '').replace(/\s+/g, ' ').trim() : ''; }
  function mb(n) { return n >= 1048576 ? (n / 1048576).toFixed(n >= 10485760 ? 0 : 1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB'; }
  var ICON = {
    up: '<path d="M12 16V4M7 9l5-5 5 5M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/>',
    folder: '<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
    x: '<path d="M6 6l12 12M18 6 6 18"/>', file: '<path d="M6 3h9l4 4v14H6zM14 3v5h5"/>'
  };
  function ic(n) { return '<svg viewBox="0 0 24 24" aria-hidden="true" class="cd-i">' + (ICON[n] || ICON.file) + '</svg>'; }

  /* ------------------------------------------------------------------ the folders this client can add to */
  function folders() {
    var out = [];
    [].forEach.call(document.querySelectorAll('form.tupform'), function (f) {
      var act = f.querySelector('input[name="act"]'), inp = f.querySelector('input[type="file"]'), sec = f.querySelector('input[name="sec"]');
      if (!act || act.value !== 'client_upload' || !inp || !sec) return;
      var view = f.closest('.wps-view'), name = view ? txt(view.querySelector('.wps-vh h1')) : '';
      if (!name) { var m = /"([^"]+)"/.exec(txt(f.querySelector('.dzt b'))); name = m ? m[1] : 'Documents'; }
      var n = view ? view.querySelectorAll('.wps-row, .pics .pic').length : 0;
      out.push({ form: f, input: inp, sec: sec.value, key: view ? view.getAttribute('data-v') : '', name: name, n: n });
    });
    return out;
  }
  function photoFolder(list) { var p = list.filter(function (x) { return /photo/i.test(x.name); }); return p.length === 1 ? p[0] : null; }
  function currentKey() { var v = [].filter.call(document.querySelectorAll('.wps-view'), function (x) { return x.offsetParent !== null; })[0]; return v ? v.getAttribute('data-v') : ''; }
  function preferred(list) {
    var k = currentKey();
    if (k === 'photos') return photoFolder(list);
    for (var i = 0; i < list.length; i++) if (list[i].key && list[i].key === k) return list[i];
    return list.length === 1 ? list[0] : null;
  }

  /* ------------------------------------------------------------------ the check before anything is sent */
  function check(files) {
    var ok = [], bad = [], total = 0;
    files.forEach(function (f) {
      var dot = f.name.lastIndexOf('.'), ext = dot > 0 ? f.name.slice(dot + 1).toLowerCase() : '';
      if (!ext || EXT.indexOf(ext) < 0) bad.push(f.name + ': we can’t take ' + (ext ? '.' + ext + ' files' : 'that kind of file') + ' here. Photos, PDFs, videos, drawings (.dwg) and Word or Excel files are fine.');
      else if (f.size > MAXB) bad.push(f.name + ': that one is ' + mb(f.size) + '. The limit is ' + MBT + ' a file. Call or text us and we’ll get it another way.');
      else if (!f.size) bad.push(f.name + ': that file is empty.');
      else { ok.push(f); total += f.size; }
    });
    var tooMuch = POSTB > 0 && total > POSTB * 0.95;
    var tooMany = MAXF > 0 && ok.length > MAXF;   // the server would quietly drop the rest, so send none
    return { ok: ok, bad: bad, total: total, tooMuch: tooMuch, tooMany: tooMany, stop: tooMuch || tooMany };
  }
  function batchMsg(r) {
    if (r.tooMany) return 'That is ' + r.ok.length + ' files. Please add up to ' + MAXF + ' at a time.';
    if (r.tooMuch) return 'That comes to ' + mb(r.total) + '. Please add them in two or three batches.';
    return '';
  }

  /* ------------------------------------------------------------------ sending through the folder's own form */
  var canAssign = (function () {
    try { var dt = new DataTransfer(); dt.items.add(new File(['x'], 'x.txt', { type: 'text/plain' })); var i = document.createElement('input'); i.type = 'file'; i.files = dt.files; return !!(i.files && i.files.length === 1); }
    catch (e) { return false; }
  })();
  function submitForm(form) {
    if (form.requestSubmit) { form.requestSubmit(); return; }
    var ev; try { ev = new Event('submit', { bubbles: true, cancelable: true }); } catch (e) { ev = document.createEvent('Event'); ev.initEvent('submit', true, true); }
    if (form.dispatchEvent(ev)) form.submit();
  }
  function send(folder, files) {
    try { sessionStorage.setItem('wps-view-' + SLUG, folder.key || 'docs'); } catch (e) {}
    var lbl = folder.form.querySelector('input[name="label"]'); if (lbl) lbl.value = '';
    if (files && files.length && canAssign) {
      var dt = new DataTransfer(); files.forEach(function (f) { dt.items.add(f); });
      try { folder.input.files = dt.files; } catch (e) {}
      if (folder.input.files && folder.input.files.length === files.length) { submitForm(folder.form); return true; }
    }
    // this browser cannot hand the files over: open that folder's own file picker instead, then check and send
    folder.input.setAttribute('data-cd-send', '1');
    folder.input.click();
    return false;
  }
  // a folder's own picker opened by us (or by the client): check the files before they go
  document.addEventListener('change', function (e) {
    var inp = e.target; if (!inp || inp.type !== 'file') return;
    var form = inp.closest('form.tupform'); if (!form) return;
    var act = form.querySelector('input[name="act"]'); if (!act || act.value !== 'client_upload') return;
    var files = [].slice.call(inp.files || []), r = check(files), note = form.querySelector('.cd-note');
    if (!note) { note = el('div', 'cd-note'); var z = form.querySelector('.tupz'); (z || form).insertAdjacentElement('afterend', note); }
    note.innerHTML = r.bad.map(function (b) { return '<div>' + esc(b) + '</div>'; }).join('') + (r.stop ? '<div>' + esc(batchMsg(r)) + '</div>' : '');
    note.style.display = note.innerHTML ? '' : 'none';
    if (r.bad.length || r.stop) {   // keep only the good ones in the box (none at all if there are too many)
      if (canAssign) { var dt = new DataTransfer(); (r.stop ? [] : r.ok).forEach(function (f) { dt.items.add(f); }); try { inp.files = dt.files; } catch (x) {} }
      else if (r.stop) { try { inp.value = ''; } catch (x) {} }
    }
    if (inp.getAttribute('data-cd-send') === '1') {
      inp.removeAttribute('data-cd-send');
      if (r.ok.length && !r.bad.length && !r.stop) submitForm(form);
      else { var v = form.closest('.wps-view'); if (v && v.getAttribute('data-v')) location.hash = v.getAttribute('data-v'); form.classList.add('wps-open'); }
    }
  }, true);

  document.addEventListener('submit', function (e) {
    var form = e.target; if (!form || !form.matches || !form.matches('form.tupform')) return;
    var act = form.querySelector('input[name="act"]'), inp = form.querySelector('input[type="file"]'); if (!act || act.value !== 'client_upload' || !inp) return;
    var r = check([].slice.call(inp.files || [])); if (!r.stop) return;
    e.preventDefault(); e.stopPropagation();
    var note = form.querySelector('.cd-note'); if (!note) { note = el('div', 'cd-note'); var z = form.querySelector('.tupz'); (z || form).insertAdjacentElement('afterend', note); }
    note.innerHTML = '<div>' + esc(batchMsg(r)) + '</div>'; note.style.display = '';
  }, true);

  /* ------------------------------------------------------------------ the "Which folder?" step */
  var dlg = null;
  function closeDlg() { if (dlg) { dlg.remove(); dlg = null; document.removeEventListener('keydown', escKey, true); } }
  function escKey(e) { if (e.key === 'Escape') { e.preventDefault(); closeDlg(); } }
  function pick(files, pre) {
    var list = folders(); if (!list.length) return;
    closeDlg();
    var r = files ? check(files) : { ok: [], bad: [], total: 0, tooMuch: false, tooMany: false, stop: false };
    var chosen = pre ? list.filter(function (f) { return f.form === pre.form; })[0] || null : preferred(list);   // same folder, from this list
    dlg = el('div', 'cd-modal');
    dlg.setAttribute('role', 'dialog'); dlg.setAttribute('aria-modal', 'true'); dlg.setAttribute('aria-labelledby', 'cd-mh');
    var shown = r.ok.slice(0, 5).map(function (f) { return '<li>' + ic('file') + '<span>' + esc(f.name) + '</span><small>' + mb(f.size) + '</small></li>'; }).join('')
      + (r.ok.length > 5 ? '<li class="cd-more">and ' + (r.ok.length - 5) + ' more</li>' : '');
    dlg.innerHTML = '<div class="cd-card"><button type="button" class="cd-x" aria-label="Close">' + ic('x') + '</button>'
      + '<h2 id="cd-mh">' + (files ? (r.stop ? 'Too many at once' : r.ok.length ? 'Add ' + (r.ok.length === 1 ? 'this file' : 'these ' + r.ok.length + ' files') + ' to your project' : 'Nothing we can add yet') : 'Add photos or files') + '</h2>'
      + (shown ? '<ul class="cd-files">' + shown + '</ul>' : '')
      + (r.bad.length ? '<div class="cd-bad"><b>' + (r.bad.length === 1 ? 'This one can’t go up:' : 'These can’t go up:') + '</b>' + r.bad.map(function (b) { return '<div>' + esc(b) + '</div>'; }).join('') + '</div>' : '')
      + (r.stop ? '<div class="cd-bad cd-many"><b>Nothing has been sent.</b><div>' + esc(batchMsg(r)) + '</div></div>' : '')
      + '<div class="cd-lbl">Which folder?</div><div class="cd-folders" role="radiogroup" aria-label="Which folder?"></div>'
      + '<div class="cd-acts"><button type="button" class="cd-cancel">Cancel</button><button type="button" class="cd-go"></button></div>'
      + '<p class="cd-fine">Up to ' + MBT + ' a file' + (MAXF ? ', ' + MAXF + ' files at a time' : '') + '. Your Wallaby team gets an email as soon as it lands.</p></div>';
    var box = dlg.querySelector('.cd-folders'), go = dlg.querySelector('.cd-go');
    list.forEach(function (f) {
      var b = el('button', 'cd-f' + (chosen === f ? ' on' : ''), ic('folder') + '<span><b>' + esc(f.name) + '</b><small>' + f.n + (f.n === 1 ? ' file' : ' files') + '</small></span>');
      b.type = 'button'; b.setAttribute('role', 'radio'); b.setAttribute('aria-checked', chosen === f ? 'true' : 'false');
      b.addEventListener('click', function () { chosen = f; [].forEach.call(box.children, function (c) { c.classList.remove('on'); c.setAttribute('aria-checked', 'false'); }); b.classList.add('on'); b.setAttribute('aria-checked', 'true'); paint(); });
      box.appendChild(b);
    });
    function paint() {
      var n = r.ok.length, ready = !!chosen && (!files || (n && !r.stop));
      go.disabled = !ready;
      go.textContent = files && (r.stop || !n) ? 'Nothing to add' : !chosen ? 'Pick a folder first' : !files ? 'Choose files for ' + chosen.name : 'Add ' + (n === 1 ? 'it' : n + ' files') + ' to ' + chosen.name;
    }
    paint();
    if (files && (!r.ok.length || r.stop)) {   // nothing to send: no folder to pick, just the message and OK
      dlg.querySelector('.cd-lbl').hidden = true; box.hidden = true; go.hidden = true; dlg.querySelector('.cd-cancel').textContent = 'OK';
    }
    go.addEventListener('click', function () {
      if (!chosen || go.disabled) return;
      var f = chosen, ok = r.ok; closeDlg();
      if (files) send(f, ok); else { f.input.setAttribute('data-cd-send', '1'); f.input.click(); }
    });
    dlg.querySelector('.cd-x').addEventListener('click', closeDlg);
    dlg.querySelector('.cd-cancel').addEventListener('click', closeDlg);
    dlg.addEventListener('click', function (e) { if (e.target === dlg) closeDlg(); });
    document.addEventListener('keydown', escKey, true);
    document.body.appendChild(dlg);
    var first = box.querySelector('.cd-f.on') || box.querySelector('.cd-f'); if (first) try { first.focus({ preventScroll: true }); } catch (e) { first.focus(); }
  }

  // one hidden picker for every "Add files" button that is not inside a folder
  function choose(preFn) {
    var inp = el('input'); inp.type = 'file'; inp.multiple = true; inp.accept = ACCEPT; inp.className = 'cd-hidden';
    inp.addEventListener('change', function () { var files = [].slice.call(inp.files || []); inp.remove(); if (files.length) pick(files, preFn ? preFn() : null); });
    document.body.appendChild(inp);
    if (!canAssign) { inp.remove(); pick(null, preFn ? preFn() : null); return; }   // old browser: folder first, then its own picker
    inp.click();
  }

  /* ------------------------------------------------------------------ the buttons and drop zones on each screen */
  function zone(text, preFn) {
    var z = el('button', 'cd-zone', ic('up') + '<span><b>' + text + '</b><small>Drop them here, or tap to choose. Photos, PDFs and drawings, up to ' + MBT + ' each.</small></span>');
    z.type = 'button'; z.addEventListener('click', function () { choose(preFn); });
    return z;
  }
  function headerBtn(view, label, preFn) {
    var vh = view.querySelector('.wps-vh'); if (!vh || vh.querySelector('.cd-add')) return;
    var r = vh.querySelector('.wps-vh-r'); if (!r) { r = el('div', 'wps-vh-r'); var p = vh.querySelector('p'); if (p) vh.insertBefore(r, p); else vh.appendChild(r); }
    var b = el('button', 'wps-btn cd-add', ic('up') + label); b.type = 'button'; b.addEventListener('click', function () { choose(preFn); });
    r.appendChild(b);
  }
  function screens() {
    var list = folders(); if (!list.length) return;
    // Overview: one calm card under the welcome
    var ov = document.querySelector('.wps-view[data-v="overview"]');
    if (ov && !ov.querySelector('.cd-ovc')) {
      var c = el('div', 'cd-ovc', '<div class="cd-ovt"><span class="cd-ovi">' + ic('up') + '</span><div><h2>Add photos or files</h2><p>Send us site photos, your selections or any paperwork. It goes straight to your Wallaby team.</p></div></div>');
      var b = el('button', 'wps-btn cd-add', ic('up') + 'Add files'); b.type = 'button'; b.addEventListener('click', function () { choose(null); });
      c.appendChild(b);
      var after = ov.querySelector('.wps-loose') || ov.querySelector('.wps-hero');
      if (after && after.parentNode === ov) ov.insertBefore(c, after.nextSibling); else ov.insertBefore(c, ov.firstChild);
    }
    // All documents and Photos: a button in the heading and a drop zone under it
    var docs = document.querySelector('.wps-view[data-v="docs"]');
    if (docs && !docs.querySelector('.cd-zone')) {
      headerBtn(docs, 'Add files', null);
      var after2 = docs.querySelector('.wps-lu') || docs.querySelector('.wps-vh'); after2.insertAdjacentElement('afterend', zone('Add files to your project', null));
    }
    var pics = document.querySelector('.wps-view[data-v="photos"]');
    var pf = function () { return photoFolder(folders()); };
    if (pics && !pics.querySelector('.cd-zone')) {
      headerBtn(pics, 'Add photos', pf);
      var vh2 = pics.querySelector('.wps-vh'); if (vh2) vh2.insertAdjacentElement('afterend', zone('Add photos', pf));
    }
    // each folder: its drop zone shows without pressing "Add a file" first
    list.forEach(function (f) { f.form.classList.add('wps-open'); });
  }

  /* ------------------------------------------------------------------ drag files anywhere on the page */
  var ov = null;
  function hasFiles(e) { var t = e.dataTransfer && e.dataTransfer.types; if (!t) return false; for (var i = 0; i < t.length; i++) if (t[i] === 'Files') return true; return false; }
  function overlay(on) {
    if (on && !ov) {
      ov = el('div', 'cd-drop', '<div class="cd-dropin">' + ic('up') + '<b>Drop to add them to your project</b><small>' + (canAssign ? 'Photos, PDFs and drawings, up to ' + MBT + ' each. You pick the folder next.' : 'This browser can’t take dropped files. Let go, then tap Add files instead.') + '</small></div>');
      document.body.appendChild(ov);
    }
    if (ov) ov.classList.toggle('on', !!on);
  }
  function wireDrop() {
    if (!folders().length) return;
    document.addEventListener('dragenter', function (e) { if (!hasFiles(e)) return; overlay(true); e.preventDefault(); });
    document.addEventListener('dragover', function (e) { if (!hasFiles(e)) return; e.preventDefault(); try { e.dataTransfer.dropEffect = 'copy'; } catch (x) {} overlay(true); });
    document.addEventListener('dragleave', function (e) { if (ov && e.target === ov && (!e.relatedTarget || !ov.contains(e.relatedTarget))) overlay(false); });
    document.addEventListener('dragend', function () { overlay(false); });
    document.addEventListener('drop', function (e) {
      if (!hasFiles(e)) return;
      e.preventDefault(); e.stopPropagation(); overlay(false);
      var files = [].slice.call((e.dataTransfer && e.dataTransfer.files) || []);
      if (!files.length) return;
      if (!canAssign) { pick(null, null); return; }
      pick(files, null);
    }, true);
  }

  /* ------------------------------------------------------------------ PDF previews */
  var TH = {}; (CD.thumbs || []).forEach(function (f) { TH[f] = 1; });
  var SIZE = {}, DONE = {}, WAIT = {}, QUEUE = [], running = 0, LIB = null, libP = null;
  function fileOf(url) { var m = /[?&]f=([^&#]+)/.exec(url || ''); try { return m ? decodeURIComponent(m[1]) : ''; } catch (e) { return ''; } }
  function thumbUrl(f) { return 'cthumb.php?j=' + encodeURIComponent(SLUG) + '&f=' + encodeURIComponent(f); }
  function sizeOf(a) { var m = /([\d.]+)\s*(GB|MB|KB|B)\b/.exec(txt(a && a.querySelector('.meta'))); if (!m) return 0; return +m[1] * ({ GB: 1073741824, MB: 1048576, KB: 1024, B: 1 })[m[2]]; }
  // One picture per box, however often it is asked for (fill() and the box's own observer both ask): a box remembers the
  // picture it shows or is loading, and a new picture replaces the old one rather than going in beside it.
  function paintImg(box, src) {
    if (!box || !src) return;
    if (box.getAttribute('data-cd-src') === src) return;                                        // already there, or on its way
    if (box.getAttribute('data-cd-done') === '1' && !box.hasAttribute('data-cd-src')) return;   // drawn by the page itself
    box.setAttribute('data-cd-src', src);
    var im = el('img'); im.alt = ''; im.decoding = 'async'; im.className = 'cd-thumb';
    im.onload = function () {
      if (box.getAttribute('data-cd-src') !== src) return;   // a newer picture took over
      box.setAttribute('data-cd-done', '1');
      [].forEach.call(box.querySelectorAll('.ph, .wps-lupg, canvas, img.cd-thumb'), function (x) { x.remove(); });
      if (box.classList.contains('wps-lut')) box.insertBefore(im, box.firstChild); else { box.textContent = ''; box.appendChild(im); }
    };
    im.onerror = function () {
      if (box.getAttribute('data-cd-src') === src) box.removeAttribute('data-cd-src');
      if (src.indexOf('cthumb.php') === 0) { var f = box.getAttribute('data-cd-f'); if (DONE[f] === src) delete DONE[f]; delete TH[f]; want(f); }
    };
    im.src = src;
  }
  function boxesOf(f) { return [].filter.call(document.querySelectorAll('[data-cd-f]'), function (b) { return b.getAttribute('data-cd-f') === f; }); }
  function fill(f, src) { DONE[f] = src; WAIT[f] = 0; boxesOf(f).forEach(function (b) { paintImg(b, src); }); }
  function loadLib() {
    if (LIB) return Promise.resolve(LIB);
    if (libP) return libP;
    libP = new Promise(function (res, rej) {
      if (window.pdfjsLib) {   // the portal already loads pdf.js on this page: use it, with its own worker
        LIB = window.pdfjsLib;
        try { if (!LIB.GlobalWorkerOptions.workerSrc) LIB.GlobalWorkerOptions.workerSrc = 'pdf.worker.min.js'; } catch (e) {}
        return res(LIB);
      }
      var s = document.createElement('script'); s.src = CD.pdfjs; s.async = true;
      s.onload = function () { if (!window.pdfjsLib) return rej(new Error('no pdf.js')); LIB = window.pdfjsLib; try { LIB.GlobalWorkerOptions.workerSrc = CD.worker; } catch (e) {} res(LIB); };
      s.onerror = function () { rej(new Error('pdf.js did not load')); };
      document.head.appendChild(s);
    });
    return libP;
  }
  function want(f) {
    if (!f || DONE[f] || WAIT[f]) return;
    if (TH[f]) { fill(f, thumbUrl(f)); return; }
    if (SIZE[f] && SIZE[f] > 25 * 1048576) return;    // too big to draw on a phone; the PDF tile stays
    WAIT[f] = 1; QUEUE.push(f); pump();
  }
  function pump() {
    while (running < 2 && QUEUE.length) {
      var f = QUEUE.shift(); running++;
      draw(f).then(function (res) { if (res) { fill(res.f, res.url); save(res.f, res.blob); } })
        .catch(function () {})
        .then(function () { running--; pump(); });
    }
  }
  function draw(f) {
    return loadLib().then(function (lib) {
      var url = 'cfile.php?j=' + encodeURIComponent(SLUG) + '&f=' + encodeURIComponent(f);
      // ranges only: page 1 of a big PDF costs about 1 MB, not the whole file (disableStream stops the full download running alongside)
      return lib.getDocument({ url: url, rangeChunkSize: 262144, disableAutoFetch: true, disableStream: true, isEvalSupported: false }).promise.then(function (pdf) {
        return pdf.getPage(1).then(function (page) {
          var base = page.getViewport({ scale: 1 }), sc = Math.min(480 / base.width, 900 / base.height), v = page.getViewport({ scale: sc });
          var cv = document.createElement('canvas'); cv.width = Math.round(v.width); cv.height = Math.round(v.height);
          var ctx = cv.getContext('2d'); ctx.fillStyle = '#ffffff'; ctx.fillRect(0, 0, cv.width, cv.height);
          return page.render({ canvasContext: ctx, viewport: v }).promise.then(function () {
            try { pdf.destroy(); } catch (e) {}
            return blobOf(cv, 0.82).then(function (bl) { return bl && bl.size > 300 * 1024 ? blobOf(cv, 0.6) : bl; }).then(function (bl) { return bl && bl.size > 300 * 1024 ? blobOf(cv, 0.45) : bl; })
              .then(function (bl) { return { f: f, blob: bl && bl.size <= 300 * 1024 ? bl : null, url: bl ? URL.createObjectURL(bl) : cv.toDataURL('image/jpeg', 0.7) }; });
          });
        });
      });
    });
  }
  function blobOf(cv, q) { return new Promise(function (res) { try { cv.toBlob(function (b) { res(b); }, 'image/jpeg', q); } catch (e) { res(null); } }); }
  function save(f, blob) {
    if (!blob || !window.fetch || !window.FormData || !CD.csrf) return;
    var fd = new FormData(); fd.append('j', SLUG); fd.append('f', f); fd.append('csrf', CD.csrf); fd.append('thumb', blob, 'thumb.jpg');
    fetch('cthumb.php', { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.text().then(function () { if (r.ok) TH[f] = 1; }); }).catch(function () {});   // read the reply so the browser lets the request go
  }
  function previews() {
    // sizes from the file lists (the cards on "Latest uploads" carry no size)
    [].forEach.call(document.querySelectorAll('a.set'), function (a) { var f = fileOf(a.getAttribute('href')); if (f && /\.pdf$/i.test(f)) SIZE[f] = Math.max(SIZE[f] || 0, sizeOf(a)); });
    var boxes = [];
    [].forEach.call(document.querySelectorAll('.pdfthumb[data-pdf]'), function (b) { var f = fileOf(b.getAttribute('data-pdf')); if (f) { b.setAttribute('data-cd-f', f); b.setAttribute('data-done', '1'); boxes.push(b); } });   // data-done: the older 96px renderer at the foot of the page leaves it to us
    [].forEach.call(document.querySelectorAll('.wps-lut[data-pdf]'), function (b) {
      var f = fileOf(b.getAttribute('data-pdf')); if (!f) return;
      b.setAttribute('data-cd-f', f);
      if (b.querySelector('canvas')) { b.setAttribute('data-cd-done', '1'); if (!TH[f]) { var cv = b.querySelector('canvas'); blobOf(cv, 0.82).then(function (bl) { if (bl && bl.size <= 300 * 1024) save(f, bl); }); } return; }
      b.removeAttribute('data-pdf');   // the shell's own drawing would only do it again
      boxes.push(b);
    });
    if (!boxes.length) return;
    if (!('IntersectionObserver' in window)) { boxes.forEach(function (b) { var f = b.getAttribute('data-cd-f'); if (DONE[f]) paintImg(b, DONE[f]); else want(f); }); return; }
    var io = new IntersectionObserver(function (es) {
      es.forEach(function (e) { if (!e.isIntersecting) return; io.unobserve(e.target); var f = e.target.getAttribute('data-cd-f'); if (DONE[f]) paintImg(e.target, DONE[f]); else want(f); });
    }, { rootMargin: '300px' });
    boxes.forEach(function (b) { io.observe(b); });
  }

  function start() {
    try { if (document.body.classList.contains('wps-on')) screens(); } catch (e) { if (window.console) console.warn('Add files:', e); }
    try { wireDrop(); } catch (e) {}
    try { previews(); } catch (e) { if (window.console) console.warn('PDF previews:', e); }
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
