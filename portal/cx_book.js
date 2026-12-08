/* cx_book.js (pack CX5, 2026-10-08) - the agreement and every exhibit as one PDF, put together in the browser.
 *
 * A link with data-cx5-book (cx_terms.php cx5_book_button) carries the list of parts: the agreement PDF (the
 * signed copy once signed), and for each exhibit that is a file, a cover page and the file itself (the frozen
 * copy the agreement fingerprints, from cx_file.php). The parts are fetched one at a time with the portal's own
 * copy of pdf-lib, joined, and saved as one file. The signature certificate is moved to the end, after the
 * drawings. A file that cannot be joined (protected, or not a PDF) gets a page saying it comes separately.
 * Without JavaScript, or if joining fails, the link downloads the agreement on its own.
 */
(function () {
  'use strict';
  if (window.cxBook) return;
  var libP = null;
  function lib(src) {
    if (window.PDFLib) return Promise.resolve(window.PDFLib);
    if (libP) return libP;
    libP = new Promise(function (res, rej) {
      var s = document.createElement('script'); s.src = src; s.async = true;
      s.onload = function () { if (window.PDFLib) res(window.PDFLib); else { libP = null; rej(new Error('lib')); } };
      s.onerror = function () { libP = null; rej(new Error('lib')); };
      document.head.appendChild(s);
    });
    return libP;
  }
  function get(u) {
    return fetch(u, { credentials: 'same-origin' }).then(function (r) {
      if (!r.ok) throw new Error('HTTP ' + r.status);
      return r.arrayBuffer();
    });
  }
  // The standard PDF fonts only know Western characters: curly quotes and dashes become plain ones
  function plain(s) {
    return String(s == null ? '' : s).replace(/[‘’′]/g, "'").replace(/[“”″]/g, '"').replace(/[–—−]/g, '-')
      .replace(/•/g, '-').replace(/…/g, '...').replace(/ /g, ' ').replace(/[^\x20-\x7E\xA1-\xFF]/g, '');
  }
  function wrap(text, font, size, width) {
    var words = plain(text).split(/\s+/), lines = [], cur = '';
    words.forEach(function (w) {
      var t = cur ? cur + ' ' + w : w;
      if (font.widthOfTextAtSize(t, size) <= width || !cur) cur = t; else { lines.push(cur); cur = w; }
    });
    if (cur) lines.push(cur);
    return lines;
  }
  function cover(P, out, F, part, note) {
    var pg = out.addPage([612, 792]), rgb = P.rgb;
    var forest = rgb(0.106, 0.165, 0.133), bronze = rgb(0.69, 0.533, 0.314), muted = rgb(0.42, 0.44, 0.39), ink = rgb(0.137, 0.153, 0.122);
    pg.drawRectangle({ x: 0, y: 0, width: 612, height: 792, color: rgb(1, 1, 1) });
    pg.drawRectangle({ x: 72, y: 700, width: 468, height: 1.2, color: bronze });
    var y = 560;
    pg.drawText(plain(part.letters ? 'EXHIBIT ' + part.l : 'ATTACHED DOCUMENT ' + part.l), { x: 72, y: y, size: 13, font: F.b, color: bronze });
    y -= 40;
    wrap(part.n, F.b, 30, 468).forEach(function (l) { pg.drawText(l, { x: 72, y: y, size: 30, font: F.b, color: forest }); y -= 36; });
    y -= 8;
    wrap(part.title, F.r, 14, 468).forEach(function (l) { pg.drawText(l, { x: 72, y: y, size: 14, font: F.r, color: ink }); y -= 19; });
    y -= 10;
    var facts = [];
    if (part.issued) facts.push('Issued ' + part.issued);
    if (part.sealed) facts.push('Sealed by ' + part.sealed);
    if (part.fp) facts.push('Fingerprint ' + part.fp + ' (the first 8 characters of the file\'s SHA-256)');
    facts.forEach(function (f) { wrap(f, F.r, 12, 468).forEach(function (l) { pg.drawText(l, { x: 72, y: y, size: 12, font: F.r, color: muted }); y -= 17; }); });
    y -= 22;
    wrap(note, F.r, 12, 468).forEach(function (l) { pg.drawText(l, { x: 72, y: y, size: 12, font: F.r, color: ink }); y -= 17; });
    if (part.foot) wrap('Part of the ' + part.foot, F.r, 9, 468).forEach(function (l, i) { pg.drawText(l, { x: 72, y: 60 - i * 12, size: 9, font: F.r, color: muted }); });
  }
  function save(bytes, name) {
    var blob = new Blob([bytes], { type: 'application/pdf' });
    if (window.navigator && window.navigator.msSaveOrOpenBlob) { window.navigator.msSaveOrOpenBlob(blob, name); return; }
    var u = URL.createObjectURL(blob), a = document.createElement('a');
    a.href = u; a.download = name; a.rel = 'noopener'; document.body.appendChild(a); a.click();
    setTimeout(function () { URL.revokeObjectURL(u); a.remove(); }, 120000);
  }
  function build(M, say) {
    var P, out, F = {}, tail = [], total = M.parts.filter(function (p) { return p.t === 'pdf'; }).length, k = 0;
    return lib(M.lib).then(function (L) {
      P = L; return P.PDFDocument.create();
    }).then(function (d) {
      out = d;
      return Promise.all([out.embedFont(P.StandardFonts.Helvetica), out.embedFont(P.StandardFonts.HelveticaBold)]);
    }).then(function (f) {
      F.r = f[0]; F.b = f[1];
      var chain = Promise.resolve(), pending = null;
      M.parts.forEach(function (part) {
        chain = chain.then(function () {
          if (part.t === 'cover') {
            if (part.sep) { cover(P, out, F, part, 'This exhibit is a separate file that cannot be joined into this PDF. Download it from your project page, under "Part of your agreement".'); return; }
            pending = part;   // drawn with its file, once it is known whether the file joins
            return;
          }
          if (part.t !== 'pdf') return;
          var cv = pending; pending = null;
          k++; say('Getting ' + part.label + ', ' + k + ' of ' + total + '...');
          return get(part.u).then(function (buf) {
            return P.PDFDocument.load(buf, { ignoreEncryption: true, updateMetadata: false }).then(function (src) {
              if (src.isEncrypted) throw new Error('protected');
              var n = src.getPageCount(), all = [];
              for (var i = 0; i < n; i++) all.push(i);
              var main = all, cert = [];
              if (part.cert > 1 && part.cert <= n) { main = all.slice(0, part.cert - 1); cert = all.slice(part.cert - 1); }
              say('Adding ' + part.label + ', ' + k + ' of ' + total + '...');
              return out.copyPages(src, main).then(function (pages) {
                if (cv) cover(P, out, F, cv, 'The file follows, exactly as it is attached to the agreement.');
                pages.forEach(function (p) { out.addPage(p); });
                if (cert.length) return out.copyPages(src, cert).then(function (cp) { tail = tail.concat(cp); });
              });
            }, function () { throw new Error('unreadable'); });
          }).catch(function (e) {
            if (!cv) throw e;   // the agreement itself must come through, or nothing is saved
            cover(P, out, F, cv, 'This file could not be joined into this PDF (it may be protected, or it did not come through). Download it on its own from your project page, under "Part of your agreement".');
          });
        });
      });
      return chain;
    }).then(function () {
      tail.forEach(function (p) { out.addPage(p); });
      out.setTitle(plain(M.title)); out.setProducer('Wallaby client portal'); out.setCreator('Wallaby client portal');
      say('Saving...');
      return out.save();
    });
  }
  function run(a) {
    if (a.getAttribute('aria-busy') === 'true') return;
    var M; try { M = JSON.parse(a.getAttribute('data-cx5-book') || ''); } catch (e) { M = null; }
    if (!M || !M.parts || !window.fetch || !window.Promise || !window.Blob) { window.location.href = a.href; return; }
    var t = a.querySelector('.cx5-bk-t'), was = t ? t.textContent : '';
    var msg = a.nextElementSibling && a.nextElementSibling.classList.contains('cx5-bk-msg') ? a.nextElementSibling : null;
    var say = function (s) { if (t) t.textContent = s; };
    a.setAttribute('aria-busy', 'true'); if (msg) { msg.textContent = ''; msg.classList.remove('err'); }
    build(M, say).then(function (bytes) {
      save(bytes, M.name);
      a.removeAttribute('aria-busy'); say(was);
      if (msg) msg.textContent = 'Saved as one PDF: ' + M.name + '. Look in your downloads.';
    }, function () {
      a.removeAttribute('aria-busy'); say(was);
      if (msg) { msg.classList.add('err'); msg.textContent = 'This device could not put the file together. The agreement is downloading on its own; the drawings are under "Part of your agreement" on your project page.'; }
      window.location.href = a.href;
    });
  }
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[data-cx5-book]');
    if (!a) return;
    e.preventDefault();
    run(a);
  });
  window.cxBook = { build: build };   // for tests
})();
