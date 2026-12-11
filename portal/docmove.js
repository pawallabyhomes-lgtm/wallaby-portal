/* docmove.js (pack v2.9.1, v3.6, v4.0) - the Documents screen and the Who-sees-what screen.
 *
 * v4.0 (Winston, 5 Oct): the Documents screen is "2C". Folders are grouped by who sees them
 *   (Client and team, Client only, Inspector when there is one, Only you), "Latest uploads" shows the
 *   newest files with previews, and the folder you pick opens in a panel: beside the list on a
 *   computer, sliding in over it on an iPad, full screen on a phone. Bigger PDF previews. The
 *   folder's settings (who sees it, sort, show or hide) are plain menus at the top of the panel.
 *   Every old form still posts exactly as it did; the new controls just press them.
 *
 * v3.6 (Winston, 28 Sep): "Documents" and then "All documents" under it said the same thing twice;
 *   a folder you opened could look empty (a folder minimised on the old long page stayed minimised,
 *   and the one-folder view hides the triangle that opens it); and every folder carried an
 *   "Add section" box. Now: the "Documents" link IS the overview of every folder (its arrow opens and
 *   closes the list), an opened folder always shows its documents, and one "+ New folder" button sits
 *   at the top of Documents instead of a box under every folder. Folder pills are pale tints, not
 *   solid fills.
 *
 * Replaces v2.6's version. What changed and why:
 *   v2.6 added a drag handle and a "Move to" button to a screen that already had too much on it -
 *   ten folders and thirty-eight documents stacked on one page, nine controls on every folder
 *   header, and everything a document can do hidden behind a grey line of text.
 *   v2.8 puts the folders in the side menu the way the client's page has always had them, shows
 *   ONE folder at a time in the main pane, and lets a document be dropped straight onto a folder
 *   in that tree.
 *
 * v2.9 adds two things: the Team tab's "Who sees what" screen (two tabs over one card - by folder
 * and by person), and a folder tree that is drawn the instant the page runs instead of a quarter of
 * a second later, which is what made every click on the side menu feel like a reload.
 *
 * Nothing here rewrites a single one of the page's own forms. The original controls are still on
 * the page, hidden; "Folder settings" in the new menu shows them again, unchanged. So if any of
 * this misbehaves, deleting docmove.js gives the old screen back exactly as it was.
 */
(function () {
  'use strict';

  var qs = new URLSearchParams(location.search);
  var TAB = qs.get('tab') || '';
  var SLUG = qs.get('job') || (window.WP_JOBSHELL && window.WP_JOBSHELL.slug) || '';
  if (!SLUG) return;

  // v4.0: on Documents, hold the old stacked page back until the new screen is built (no jump), and tell
  // the page's own 64px PDF thumbnails they are done - the new screen draws bigger ones. Runs the moment this
  // script runs (and again at boot), before the page's thumbnail observer gets a turn. Shown again after
  // three seconds whatever happens.
  var held = false;
  function holdFiles() {
    if (TAB !== 'files' || !document.getElementById('seclist') || !document.body) return;
    Array.prototype.forEach.call(document.querySelectorAll('#seclist a.pdfthumb[data-pdf]'), function (a) { a.dataset.done = '1'; });
    if (held) return;
    held = true;
    document.body.classList.add('d2-pre');
    setTimeout(function () { document.body.classList.remove('d2-pre'); }, 3000);
  }
  holdFiles();
  var CSRF = (document.querySelector('input[name="csrf"]') || {}).value || '';
  var VIS = {
    all:    { dot: '#2c6437', label: 'Everyone',      tint: '#e6efe6', ink: '#2c6437' },
    client: { dot: '#b08850', label: 'Client only',   tint: '#f3e3c3', ink: '#7a5a25' },
    team:   { dot: '#5b4a8a', label: 'Client + team', tint: '#e7e2f2', ink: '#4a3b73' },
    permit: { dot: '#3b6ea5', label: 'Inspector',     tint: '#dbe7f5', ink: '#1d4e89' },
    owner:  { dot: '#a33b2e', label: 'Internal only', tint: '#f6e3df', ink: '#8a2f24' }
  };

  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var el = function (t, c, h) { var n = document.createElement(t); if (c) n.className = c; if (h != null) n.innerHTML = h; return n; };
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var store = {
    get: function (k) { try { return localStorage.getItem('dm-' + k); } catch (e) { return null; } },
    set: function (k, v) { try { localStorage.setItem('dm-' + k, v); } catch (e) { /* private window */ } }
  };

  function toast(msg, bad) {
    var t = $('#dm-toast');
    if (!t) { t = el('div'); t.id = 'dm-toast'; document.body.appendChild(t); }
    t.className = bad ? 'bad' : '';
    t.textContent = msg;
    t.classList.add('on');
    clearTimeout(t._h);
    t._h = setTimeout(function () { t.classList.remove('on'); }, bad ? 7000 : 4000);
  }
  try {
    var carried = sessionStorage.getItem('dm-say');
    if (carried) { sessionStorage.removeItem('dm-say'); setTimeout(function () { toast(carried); }, 60); }
  } catch (e) { /* fine */ }

  function post(action, body, done) {
    var fd = new FormData();
    fd.append('a', action); fd.append('j', SLUG); fd.append('csrf', CSRF);
    Object.keys(body).forEach(function (k) {
      var v = body[k];
      if (Array.isArray(v)) v.forEach(function (x) { fd.append(k + '[]', x); });
      else if (v !== null && v !== undefined) fd.append(k, v);
    });
    fetch('docmove.php', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server sent back something unexpected. Nothing was changed.' }; }); })
      .then(done)
      .catch(function () { done({ ok: false, error: 'Could not reach the server. Nothing was changed.' }); });
  }

  function finish(msg) {
    try { sessionStorage.setItem('dm-say', msg); } catch (e) { /* fine */ }
    location.reload();
  }

  // ================================================================ state

  var DATA = null;          // from docmove.php
  var cards = {};           // secId -> .seccard on the Documents tab
  var treeRows = {};        // secId -> tree <a>
  var picked = [];          // [{sec, i, label, row}]
  var current = null;       // secId, or 'all'
  var doSelect = null;      // set by initFiles; the tree calls it, and it is built first

  // ================================================================ the tree

  function buildTree() {
    var side = $('aside.side') || $('.shell aside');
    if (!side || !DATA) return;
    if (side.querySelector('.dm-tree')) return;

    // The job photo at the top of the side menu is ALSO a link to the Documents tab, and it comes
    // first in the document, so "the first link to tab=files" picked the picture and hung the whole
    // tree under it. Take the nav item: a direct child of the menu, no picture in it, and where
    // there is a choice, the one actually labelled Documents.
    var docsLink = (function () {
      var candidates = Array.prototype.filter.call(side.children, function (n) {
        return n.tagName === 'A' && !n.classList.contains('sidepic') && !n.querySelector('img');
      });
      var named = candidates.filter(function (a) {
        var t = ((a.querySelector('.sl') || a).textContent || '').trim();
        return /^documents\b/i.test(t);
      });
      if (named.length) return named[0];
      var byHref = candidates.filter(function (a) { return /tab=files/.test(a.getAttribute('href') || ''); });
      return byHref[0] || null;
    })();
    if (!docsLink) return;

    docsLink.classList.add('dm-docslink');
    var caret = el('span', 'dm-caret');
    caret.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M9 5l7 7-7 7"/></svg>';
    docsLink.appendChild(caret);

    var tree = el('div', 'dm-tree');
    var open = store.get('tree') !== 'shut';
    if (open) { tree.classList.add('on'); docsLink.classList.add('dm-open'); }

    // v3.6: "Documents" itself opens the overview of every folder (there is no "All documents" row
    // under it any more). Only its arrow opens and closes the folder list.
    var dhref = docsLink.getAttribute('href') || '';
    if (dhref && !/[?&]f=/.test(dhref)) docsLink.setAttribute('href', dhref + (dhref.indexOf('?') > -1 ? '&' : '?') + 'f=all');
    function setOpen(nowOpen) {
      tree.classList.toggle('on', nowOpen);
      docsLink.classList.toggle('dm-open', nowOpen);
      caret.setAttribute('aria-expanded', nowOpen ? 'true' : 'false');
      store.set('tree', nowOpen ? 'open' : 'shut');
    }
    caret.setAttribute('role', 'button');
    caret.setAttribute('tabindex', '0');
    caret.setAttribute('aria-label', 'Show or hide the folders');
    caret.setAttribute('aria-expanded', open ? 'true' : 'false');
    caret.addEventListener('click', function (ev) {
      ev.preventDefault();
      ev.stopPropagation();
      setOpen(!tree.classList.contains('on'));
    });
    caret.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); ev.stopPropagation(); setOpen(!tree.classList.contains('on')); }
    });
    // Bound once: paintTree() rebuilds the tree against the same link, and a second listener
    // must not stack up on it.
    if (!docsLink._dmBound) {
      docsLink._dmBound = true;
      docsLink.addEventListener('click', function (ev) {
        // On the Documents tab this switches to the overview in place. Anywhere else the href
        // (which now carries &f=all) navigates there.
        if (TAB !== 'files' || !doSelect) return;
        ev.preventDefault();
        var t = $('.dm-tree');
        if (t && !t.classList.contains('on')) { var c = $('.dm-caret', docsLink); if (c) c.click(); }
        doSelect('all');
      });
    }

    var total = 0;
    DATA.sections.forEach(function (s) { total += s.n; });

    treeRows.all = docsLink;   // v3.6: the Documents link stands for "every folder"

    // FO1 (Winston, 9 Dec 2026): a switch on top of the list (his order, newest first, most files first), and empty
    // folders always last, behind "Show empty folders".
    var mode = foMode();
    // FO2 (Winston, 10 Dec 2026): "That option should only really be available with the 3 dots ... if you press the
    // 3 dots, then that option comes up. Otherwise, we should keep that hidden." The sort switch and Arrange sit behind
    // three dots at the top of the folder list. Pressing them again hides it. A sort other than his own order says so.
    if (DATA.sections.length > 1) {
      if (foBarOpen) tree.classList.add('fo-baron');
      var top = el('div', 'fo-top');
      top.appendChild(el('span', 'fo-now', mode === 'mine' ? '' : esc(FO_NAMES[mode]) + ' first'));
      var dots = el('button', 'fo-dots', '<svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="5" cy="12" r="1.8"/><circle cx="12" cy="12" r="1.8"/><circle cx="19" cy="12" r="1.8"/></svg>');
      dots.type = 'button';
      dots.setAttribute('aria-label', 'Sort or arrange the folders');
      dots.title = 'Sort or arrange the folders';
      dots.setAttribute('aria-expanded', foBarOpen ? 'true' : 'false');
      var setBar = function (on) {
        foBarOpen = on;   // kept when the sort changes and the list is drawn again
        tree.classList.toggle('fo-baron', on);
        dots.setAttribute('aria-expanded', on ? 'true' : 'false');
      };
      dots.addEventListener('click', function (ev) {
        ev.preventDefault();
        ev.stopPropagation();
        setBar(!foBarOpen);
        if (foBarOpen) { var f = $('.fo-opt.on', tree) || $('.fo-opt', tree); if (f) f.focus(); }
      });
      tree.addEventListener('keydown', function (ev) {   // Escape inside the switch closes it
        if (ev.key !== 'Escape' || !foBarOpen || !ev.target.closest || !ev.target.closest('.fo-bar, .fo-top')) return;
        ev.preventDefault();
        setBar(false);
        dots.focus();
      });
      top.appendChild(dots);
      tree.appendChild(top);
    }
    tree.appendChild(foBar(mode));
    var empties = [];
    foOrdered(mode).forEach(function (s) {
      var r = row(s.id, s.name, s.n, s.vis, false, s);
      if (!(s.n > 0)) { r.classList.add('dm-empty'); empties.push(r); }
      tree.appendChild(r);
    });

    if (empties.length) {
      var more = el('button', 'dm-more', 'Show ' + empties.length + ' empty folder' + (empties.length === 1 ? '' : 's'));
      more.type = 'button';
      if (foShowEmpty) {
        tree.classList.add('dm-showempty');
        more.textContent = 'Hide the empty folder' + (empties.length === 1 ? '' : 's');
      }
      more.addEventListener('click', function () {
        var showing = tree.classList.toggle('dm-showempty');
        foShowEmpty = showing;   // FO1: kept when the sort changes
        more.textContent = showing
          ? 'Hide the empty folder' + (empties.length === 1 ? '' : 's')
          : 'Show ' + empties.length + ' empty folder' + (empties.length === 1 ? '' : 's');
      });
      tree.appendChild(more);
    }

    docsLink.parentNode.insertBefore(tree, docsLink.nextSibling);

    function row(id, name, n, vis, isAll, s) {
      var a = el('a', 'dm-t');
      a.href = 'admin.php?job=' + encodeURIComponent(SLUG) + '&tab=files&f=' + encodeURIComponent(id);
      var off = !!(s && s.hidden && !s.internal);   // FO1: a hidden folder ("Hide, even with files") says so
      if (!isAll) {
        var v = VIS[vis] || VIS.all;
        var dot = el('span', 'dm-dot');
        dot.style.background = off ? '#b4b9ad' : v.dot;
        dot.title = off ? 'Hidden from their pages' : v.label;
        a.appendChild(dot);
      }
      var lbl = el('span', 'dm-tn');
      lbl.textContent = name;
      a.appendChild(lbl);
      if (off) { var o = el('span', 'fo-off', 'hidden'); o.title = 'Hidden from their pages, even with files'; a.appendChild(o); }
      var c = el('span', 'dm-tc');
      c.textContent = n;
      a.appendChild(c);
      a.setAttribute('data-sec', id);
      treeRows[id] = a;
      // On the Documents tab this switches the pane in place. Anywhere else the href navigates,
      // and the &f= it carries tells the Documents tab which folder to open.
      a.addEventListener('click', function (ev) {
        if (TAB !== 'files' || !doSelect) return;
        ev.preventDefault();
        doSelect(id);
      });
      return a;
    }
  }

  // ================================================================ FO1: the order of the folders
  //
  // Winston, 9 Dec 2026: "I want to be able to move them around and put them in order ... the newest should be
  // elevated to the top ... the ones that are empty should be at the bottom." He picked: his own order (set by
  // Arrange, and the order every page follows), with a switch to Newest or Most files for his side menu only.
  // The switch is remembered on this device. Empty folders are always last.

  var FO_NAMES = { mine: 'My order', newest: 'Newest', most: 'Most files' };
  var foShowEmpty = false;
  var foBarOpen = false;     // FO2: the sort switch and Arrange show only after the three dots are pressed
  function foMode() { var m = store.get('fsort'); return FO_NAMES[m] ? m : 'mine'; }
  function foOrdered(mode) {
    var at = {};
    DATA.sections.forEach(function (s, i) { at[s.id] = i; });
    var full = DATA.sections.filter(function (s) { return s.n > 0; });
    var empty = DATA.sections.filter(function (s) { return !(s.n > 0); });
    if (mode === 'newest') full.sort(function (a, b) { return ((b.newest || 0) - (a.newest || 0)) || (at[a.id] - at[b.id]); });
    else if (mode === 'most') full.sort(function (a, b) { return (b.n - a.n) || (at[a.id] - at[b.id]); });
    return full.concat(empty);
  }
  function foBar(mode) {
    var bar = el('div', 'fo-bar');
    bar.setAttribute('role', 'group');
    bar.setAttribute('aria-label', 'Sort the folders');
    ['mine', 'newest', 'most'].forEach(function (m) {
      var b = el('button', 'fo-opt' + (m === mode ? ' on' : ''));
      b.type = 'button';
      b.textContent = FO_NAMES[m];
      b.setAttribute('aria-pressed', m === mode ? 'true' : 'false');
      b.addEventListener('click', function (ev) {
        ev.preventDefault(); ev.stopPropagation();
        if (m === foMode()) return;
        store.set('fsort', m);
        paintTree();
        var again = $('.fo-bar .fo-opt.on'); if (again) again.focus();
      });
      bar.appendChild(b);
    });
    if (DATA.sections.length > 1) {
      var ar = el('button', 'fo-arrange');
      ar.type = 'button';
      ar.textContent = 'Arrange';
      ar.title = 'Put the folders in your own order';
      ar.addEventListener('click', function (ev) { ev.preventDefault(); ev.stopPropagation(); foArrange(); });
      bar.appendChild(ar);
    }
    return bar;
  }

  /** The Arrange sheet: every folder in the job's order. Drag a row by its handle, or use the arrows. Save posts the
   *  whole order; Cancel changes nothing. */
  function foArrange() {
    if ($('.fo-sheet')) return;
    var back = el('div', 'fo-back');
    var sheet = el('div', 'fo-sheet');
    sheet.setAttribute('role', 'dialog');
    sheet.setAttribute('aria-modal', 'true');
    sheet.setAttribute('aria-label', 'Folder order');
    sheet.innerHTML = '<h2>Folder order</h2><p>Drag a folder by its handle, or use the arrows. The client\'s page uses this order too. '
      + 'Empty folders still show last in your side menu.</p>';
    var list = el('ol', 'fo-list');
    DATA.sections.forEach(function (s) {
      var li = el('li', 'fo-row' + (s.n > 0 ? '' : ' fo-empty'));
      li.setAttribute('data-sec', s.id);
      var v = s.internal ? VIS.owner : (VIS[s.vis] || VIS.all);
      li.innerHTML = '<span class="fo-grip" aria-hidden="true" title="Drag to move">'
        + '<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><circle cx="9" cy="6" r="1.6"/><circle cx="15" cy="6" r="1.6"/><circle cx="9" cy="12" r="1.6"/><circle cx="15" cy="12" r="1.6"/><circle cx="9" cy="18" r="1.6"/><circle cx="15" cy="18" r="1.6"/></svg></span>'
        + '<span class="dm-dot" style="background:' + ((s.hidden && !s.internal) ? '#b4b9ad' : v.dot) + '"></span>'
        + '<span class="fo-name">' + esc(s.name) + '</span><span class="fo-n">' + (s.n > 0 ? s.n : 'empty') + '</span>'
        + '<button type="button" class="fo-up" aria-label="Move ' + esc(s.name) + ' up">&#9650;</button>'
        + '<button type="button" class="fo-down" aria-label="Move ' + esc(s.name) + ' down">&#9660;</button>';
      list.appendChild(li);
    });
    sheet.appendChild(list);
    var errp = el('p', 'fo-err');
    errp.setAttribute('role', 'alert');
    errp.hidden = true;
    sheet.appendChild(errp);
    var foot = el('div', 'fo-foot');
    var cancel = el('button', 'fo-cancel', 'Cancel'); cancel.type = 'button';
    var save = el('button', 'fo-save', 'Save order'); save.type = 'button';
    foot.appendChild(cancel); foot.appendChild(save);
    sheet.appendChild(foot);
    document.body.appendChild(back);
    document.body.appendChild(sheet);
    var opener = document.activeElement;
    var first = $('.fo-up', list); if (first) first.focus();

    function close() {
      back.remove(); sheet.remove(); window.removeEventListener('keydown', onKey, true);
      if (opener && opener.focus && document.contains(opener)) opener.focus();
    }
    function onKey(ev) {
      if (ev.key === 'Escape') { ev.preventDefault(); ev.stopPropagation(); close(); return; }   // only the sheet closes
      if (ev.key === 'Tab') {   // keep the keyboard inside the sheet
        var f = $$('button:not([disabled])', sheet);
        if (!f.length) return;
        if (ev.shiftKey && document.activeElement === f[0]) { ev.preventDefault(); f[f.length - 1].focus(); }
        else if (!ev.shiftKey && document.activeElement === f[f.length - 1]) { ev.preventDefault(); f[0].focus(); }
      }
    }
    window.addEventListener('keydown', onKey, true);   // window, capture: runs before the folder panel's own Escape
    back.addEventListener('click', close);
    cancel.addEventListener('click', close);

    list.addEventListener('click', function (ev) {
      var b = ev.target.closest('.fo-up, .fo-down');
      if (!b) return;
      var li = b.closest('.fo-row');
      if (b.classList.contains('fo-up') && li.previousElementSibling) list.insertBefore(li, li.previousElementSibling);
      else if (b.classList.contains('fo-down') && li.nextElementSibling) list.insertBefore(li.nextElementSibling, li);
      b.focus();
    });

    // drag by the handle: mouse, pen and touch alike (pointer events)
    list.addEventListener('pointerdown', function (ev) {
      var grip = ev.target.closest('.fo-grip');
      if (!grip) return;
      var li = grip.closest('.fo-row');
      ev.preventDefault();
      li.classList.add('fo-lift');
      var pid = ev.pointerId;
      function move(e) {
        if (e.pointerId !== pid) return;
        e.preventDefault();
        var rows = $$('.fo-row', list);
        for (var i = 0; i < rows.length; i++) {
          var r = rows[i];
          if (r === li) continue;
          var box = r.getBoundingClientRect();
          if (e.clientY > box.top && e.clientY < box.bottom) {
            if (e.clientY < box.top + box.height / 2) list.insertBefore(li, r);
            else list.insertBefore(li, r.nextElementSibling);
            break;
          }
        }
      }
      function up(e) {
        if (e && e.pointerId !== pid) return;
        li.classList.remove('fo-lift');
        window.removeEventListener('pointermove', move);
        window.removeEventListener('pointerup', up);
        window.removeEventListener('pointercancel', up);
      }
      window.addEventListener('pointermove', move, { passive: false });
      window.addEventListener('pointerup', up);
      window.addEventListener('pointercancel', up);
    });

    save.addEventListener('click', function () {
      var ids = $$('.fo-row', list).map(function (li) { return li.getAttribute('data-sec'); });
      save.disabled = true; save.textContent = 'Saving...';
      post('order', { sec: ids }, function (r) {
        if (r && r.ok) { store.set('fsort', 'mine'); try { sessionStorage.removeItem(CKEY); } catch (e) { /* fine */ } finish(r.say || 'Folder order saved.'); return; }
        save.disabled = false; save.textContent = 'Save order';
        errp.textContent = (r && r.error) || 'The new order could not be saved. Nothing was changed.';   // shown in the sheet, not under it
        errp.hidden = false;
      });
    });
  }

  // ================================================================ the Documents tab (v4.0: "2C")
  //
  // Winston picked option 2C on 5 Oct 2026: the folders grouped by who sees them (Client and team,
  // Client only, Inspector when there is one, Only you), a "Latest uploads" strip with previews at the
  // top, and the folder you pick opening in a panel beside the list. On a computer the panel sits on
  // the right; on an iPad it slides in over the list; on a phone it fills the screen.
  //
  // Same rule as v2.8: none of the portal's own forms is rewritten or moved. The folder card the page
  // printed is shown inside the panel, its old controls hidden; the new controls set the old ones
  // and submit them, exactly as a click on the old button did. Delete docmove.js and the old screen
  // comes back as it was.

  var MON = { jan: 0, feb: 1, mar: 2, apr: 3, may: 4, jun: 5, jul: 6, aug: 7, sep: 8, oct: 9, nov: 10, dec: 11 };
  var MNAME = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  function parseDate(s) {
    var m = /([A-Z][a-z]{2})[a-z]*\.? (\d{1,2}),? (\d{4})/.exec(s || '');
    if (!m) return 0;
    var mo = MON[m[1].toLowerCase()];
    return mo == null ? 0 : new Date(+m[3], mo, +m[2]).getTime();
  }
  function shortDate(t) {
    if (!t) return '';
    var d = new Date(t);
    return MNAME[d.getMonth()] + ' ' + d.getDate() + (d.getFullYear() !== new Date().getFullYear() ? ', ' + d.getFullYear() : '');
  }

  var ICON = {
    people: '<circle cx="9" cy="8" r="3.2"/><path d="M3 19c0-3.3 2.7-5.5 6-5.5s6 2.2 6 5.5"/><circle cx="17" cy="9" r="2.6"/><path d="M16 13.6c2.8.2 5 2.1 5 5"/>',
    home: '<path d="M4 11l8-6.5 8 6.5"/><path d="M6 10v9h12v-9"/>',
    clip: '<rect x="6" y="4" width="12" height="17" rx="2"/><path d="M9 4h6v3H9zM9 12h6M9 16h4"/>',
    lock: '<rect x="5" y="10.5" width="14" height="9.5" rx="2"/><path d="M8.5 10.5V8a3.5 3.5 0 0 1 7 0v2.5"/>',
    search: '<circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/>',
    upload: '<path d="M12 15V4M7.5 8.5L12 4l4.5 4.5M5 15v3a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-3"/>',
    folderplus: '<path d="M3 7.5a2 2 0 0 1 2-2h4l2 2.5h8a2 2 0 0 1 2 2V17a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path d="M12 11v5M9.5 13.5h5"/>',
    chev: '<path d="M9.5 6l6 6-6 6"/>',
    back: '<path d="M15 6l-6 6 6 6"/>',
    x: '<path d="M6 6l12 12M18 6L6 18"/>',
    more: '<circle cx="5.5" cy="12" r="1.3"/><circle cx="12" cy="12" r="1.3"/><circle cx="18.5" cy="12" r="1.3"/>',
    dl: '<path d="M12 4v11M7.5 10.5L12 15l4.5-4.5M5 19h14"/>',
    pen: '<path d="M4 20h4l10.5-10.5a2.1 2.1 0 0 0-3-3L5 17v3z"/><path d="M13.5 7.5l3 3"/>',
    turn: '<path d="M19.5 12a7.5 7.5 0 1 1-2.2-5.3"/><path d="M19.5 4.5v4h-4"/>'
  };
  function svg(name, size) {
    var z = size || 18;
    return '<svg class="d2-i" width="' + z + '" height="' + z + '" viewBox="0 0 24 24" aria-hidden="true">' + (ICON[name] || '') + '</svg>';
  }

  // ---- PDF previews, drawn at the size they are shown (the page's own thumbnails are 64px wide) ----
  var pdfReady = null, pdfDocs = {}, pdfQueue = [], pdfBusy = 0;
  function pdfLib() {
    if (pdfReady) return pdfReady;
    pdfReady = new Promise(function (res, rej) {
      if (window.pdfjsLib) { res(window.pdfjsLib); return; }
      var tries = 0;
      function wait() {
        if (window.pdfjsLib) { res(window.pdfjsLib); return; }
        if (++tries > 150) { rej(); return; }
        setTimeout(wait, 100);
      }
      // The page may already be loading pdf.min.js for its own thumbnails: wait for that copy.
      if (document.querySelector('script[src$="pdf.min.js"]')) { wait(); return; }
      var s = document.createElement('script');
      s.src = 'pdf.min.js';
      s.onload = function () {
        if (!window.pdfjsLib) { rej(); return; }
        try { if (!window.pdfjsLib.GlobalWorkerOptions.workerSrc) window.pdfjsLib.GlobalWorkerOptions.workerSrc = 'pdf.worker.min.js'; } catch (e) { /* fine */ }
        res(window.pdfjsLib);
      };
      s.onerror = rej;
      document.head.appendChild(s);
    });
    return pdfReady;
  }
  function pump() {
    while (pdfBusy < 2 && pdfQueue.length) {
      var job = pdfQueue.shift();
      pdfBusy++;
      (function (url, box, width) {
        pdfLib().then(function (lib) {
          try { if (!lib.GlobalWorkerOptions.workerSrc) lib.GlobalWorkerOptions.workerSrc = 'pdf.worker.min.js'; } catch (e) { /* fine */ }
          if (!pdfDocs[url]) pdfDocs[url] = lib.getDocument({ url: url, rangeChunkSize: 262144 }).promise;
          return pdfDocs[url];
        }).then(function (pdf) { return pdf.getPage(1); }).then(function (page) {
          var base = page.getViewport({ scale: 1 });
          var dpr = Math.min(window.devicePixelRatio || 1, 2);
          var v = page.getViewport({ scale: width / base.width });
          var c = document.createElement('canvas');
          c.width = Math.round(v.width * dpr);
          c.height = Math.round(v.height * dpr);
          var ctx = c.getContext('2d');
          ctx.scale(dpr, dpr);
          return page.render({ canvasContext: ctx, viewport: v }).promise.then(function () {
            box.innerHTML = '';
            box.appendChild(c);
            box.classList.add('d2-drawn');
          });
        }).catch(function () { /* the page icon stays */ }).then(function () { pdfBusy--; pump(); });
      })(job[0], job[1], job[2]);
    }
  }
  var pdfIO = ('IntersectionObserver' in window) ? new IntersectionObserver(function (es) {
    es.forEach(function (e) {
      if (!e.isIntersecting) return;
      pdfIO.unobserve(e.target);
      pdfQueue.push([e.target.getAttribute('data-d2pdf'), e.target, +e.target.getAttribute('data-w') || 140]);
      pump();
    });
  }, { rootMargin: '200px' }) : null;
  function watchPdf(box) {
    if (pdfIO) pdfIO.observe(box);
    else { pdfQueue.push([box.getAttribute('data-d2pdf'), box, +box.getAttribute('data-w') || 140]); pump(); }
  }
  function fillThumb(box, x, w) {
    if (x.kind === 'img' && x.src) {
      var im = el('img');
      im.alt = '';
      im.loading = 'lazy';
      im.src = x.src;
      box.appendChild(im);
      box.classList.add('d2-photo');
      return;
    }
    box.innerHTML = '<span class="d2-page" aria-hidden="true"><i></i><i></i><i></i><i></i></span>';
    if (x.kind === 'pdf' && x.pdf) {
      box.setAttribute('data-d2pdf', x.pdf);
      box.setAttribute('data-w', w);
      watchPdf(box);
    }
  }

  var GROUPS = [
    { key: 'shared', title: 'Client and team', sub: "On the client's page and the team page", icon: 'people',
      test: function (s) { return !s.internal && (s.vis === 'all' || s.vis === 'team'); }, always: true,
      empty: 'No folders are shared with the client and the team yet.' },
    { key: 'client', title: 'Client only', sub: "On the client's page, never the team's", icon: 'home',
      test: function (s) { return !s.internal && s.vis === 'client'; }, always: true,
      empty: 'No client-only folders on this job yet.' },
    { key: 'permit', title: 'Inspector', sub: "On the inspector's page", icon: 'clip',
      test: function (s) { return !s.internal && s.vis === 'permit'; }, always: false, empty: '' },
    { key: 'mine', title: 'Only you', sub: 'Nobody else sees these, not even staff logins', icon: 'lock',
      test: function (s) { return s.internal; }, always: 'owner',
      empty: 'Nothing private on this job. Pick "Only you" under a folder\'s "Who sees this folder" to keep it here.' }
  ];
  var VIS_NAMES = { all: 'Everyone with the link', client: 'Client only', permit: 'Inspector', team: 'Client + team (the team can upload)', owner: 'Only you' };
  var SORT_NAMES = { 'new': 'Newest first', old: 'Oldest first', az: 'Name, A to Z' };
  var SHOWN_NAMES = { show: 'Show, even if empty', hide: 'Hide, even with files' };

  function initFiles() {
    var list = $('#seclist');
    if (!list) return;

    $$('.seccard[data-sec]', list).forEach(function (c) { cards[c.getAttribute('data-sec')] = c; });
    if (!Object.keys(cards).length) return;

    document.body.classList.add('dm-v28', 'd2c');

    // the long explanation above the list goes; the new header says it in one line
    var intro = $('.dm-intro');
    if (intro) intro.remove();
    var oldBlurb = list.previousElementSibling;
    while (oldBlurb && oldBlurb.tagName === 'P') { var prev = oldBlurb.previousElementSibling; oldBlurb.remove(); oldBlurb = prev; }
    var h2 = list.parentNode.querySelector('h2');
    if (h2 && /section/i.test(h2.textContent)) h2.remove();

    // v3.6: the portal's own "New folder" form, shown only when "New folder" is pressed
    var addCard = (function () {
      var a = document.querySelector('form input[name="act"][value="sec_add"]');
      var f = a ? a.form || a.closest('form') : null;
      if (!f) return null;
      var c = f.closest('.card') || f;
      var inp = f.querySelector('input[name="name"]');
      if (inp) inp.setAttribute('placeholder', 'New folder name (for example "Landscape plan")');
      $$('button', f).forEach(function (b) { if (/add section/i.test(b.textContent)) b.textContent = 'Add folder'; });
      c.classList.add('dm-addcard');
      return c;
    })();
    var IS_OWNER = !!document.querySelector('#seclist select[name="vis"] option[value="owner"]');

    // ---- the page's own documents, read once ----
    var ITEMS = [];
    Object.keys(cards).forEach(function (id) {
      $$('.item', cards[id]).forEach(function (row) {
        var iEl = row.querySelector('input[name="i"]');
        var l = row.querySelector('.fi .l');
        var meta = row.querySelector('.fi .muted');
        var img = row.querySelector(':scope > a > img');
        var pdf = row.querySelector(':scope > a.pdfthumb[data-pdf]');
        var dl = row.querySelector('a.dlink');
        ITEMS.push({
          sec: id, i: iEl ? (+iEl.value || 0) : 0,
          name: l ? l.textContent.trim() : (img ? 'Photo' : 'Document'),
          when: parseDate(meta ? meta.textContent : ''),
          kind: img ? 'img' : (pdf ? 'pdf' : 'other'),
          src: img ? (img.getAttribute('src') || '') : '',
          pdf: pdf ? (pdf.getAttribute('data-pdf') || '') : '',
          href: dl ? (dl.getAttribute('href') || '') : '',
          row: row
        });
      });
    });
    // The page draws its own 64px PDF thumbnails. The new screen draws bigger ones, so the page's
    // are told they are done (it skips anything marked done) and its click-to-preview still works.
    $$('a.pdfthumb[data-pdf]', list).forEach(function (a) { a.dataset.done = '1'; });
    function byNewest(a, b) { return (b.when - a.when) || (b.i - a.i); }

    var SEC = {}, SECS = [];
    (function () {
      var byId = {};
      ((DATA && DATA.sections) || []).forEach(function (s) { byId[s.id] = s; });
      $$('.seccard[data-sec]', list).forEach(function (c) {
        var id = c.getAttribute('data-sec'), d = byId[id] || {};
        var sh = $('.sechead', c), vis = d.vis || '';
        if (!vis) {
          vis = 'all';
          ['client', 'team', 'permit', 'owner'].forEach(function (v) { if (sh && sh.classList.contains('v-' + v)) vis = v; });
        }
        var its = ITEMS.filter(function (x) { return x.sec === id; });
        var last = 0;
        its.forEach(function (x) { if (x.when > last) last = x.when; });
        var s = {
          id: id, name: d.name || (($('.sname', c) || {}).textContent || 'Folder').trim(), vis: vis,
          internal: d.internal != null ? !!d.internal : vis === 'owner', hidden: !!d.hidden,
          n: its.length, last: last, items: its, card: c,
          photos: its.length > 0 && its.every(function (x) { return x.kind === 'img'; })
        };
        SEC[id] = s;
        SECS.push(s);
      });
    })();
    function countText(s, long) {
      if (!s.n) return 'No files yet';
      var t = s.n + (s.photos ? (s.n === 1 ? ' photo' : ' photos') : (s.n === 1 ? ' file' : ' files'));
      if (s.last) t += long ? ' · last added ' + shortDate(s.last) : ' · ' + shortDate(s.last);
      return t;
    }

    // ---- the layout: header, latest uploads, then the groups beside the folder panel ----
    var main = list.parentNode;
    var head = el('div', 'dm-head d2-head');
    var latest = el('section', 'd2-latest');
    var cols = el('div', 'd2-cols');
    var groupsBox = el('div', 'd2-groups');
    var panel = el('aside', 'd2-panel');
    var ptop = el('div', 'd2-ptop');
    var pset = el('div', 'd2-pset');
    var scrim = el('div', 'd2-scrim');
    main.insertBefore(head, list);
    main.insertBefore(latest, list);
    main.insertBefore(cols, list);
    cols.appendChild(groupsBox);
    cols.appendChild(panel);
    panel.appendChild(ptop);
    panel.appendChild(pset);
    panel.appendChild(list);            // the page's own folder cards, moved in as one block
    document.body.appendChild(scrim);
    scrim.addEventListener('click', function () { closePanel(); });

    var fl = document.querySelector('.flash');
    if (fl && fl.textContent.trim()) {
      var pf = el('div', 'd2-flash', esc(fl.textContent.trim()));
      pf.setAttribute('role', 'status');
      panel.insertBefore(pf, ptop);
      setTimeout(function () { pf.remove(); }, 6500);
    }

    Object.keys(cards).forEach(function (id) { dressCard(cards[id], id); });
    ITEMS.forEach(dressItem);
    SECS.forEach(dressFolder);

    var ROWS = {};
    paintHead();
    renderLatest();
    renderGroups();

    var mq = window.matchMedia ? window.matchMedia('(min-width: 1180px)') : null;
    function wide() { return mq ? mq.matches : window.innerWidth >= 1180; }

    // which folder to show first: the one the address names (a folder link from another tab, or
    // the page coming back from a save inside a folder), else the last one used, else the first
    // with files in it
    var hashSec = ((location.hash || '').match(/^#sec-([a-z0-9]+)/) || [])[1];
    var askF = qs.get('f');
    var want = (hashSec && cards[hashSec]) ? hashSec : ((askF && askF !== 'all' && cards[askF]) ? askF : '');
    if (want) { show(want); openPanel(true); }
    else {
      var last = store.get('last-' + SLUG);
      show(last && cards[last] ? last : defaultSec());
      var reopen = false;
      try { reopen = sessionStorage.getItem('d2-open-' + SLUG) === '1'; } catch (e) { /* fine */ }
      if (reopen && askF !== 'all') openPanel(true);
    }
    doSelect = function (id) { select(id, { open: true }); };

    // capture phase: this runs before the menus' own Escape handler, so Escape shuts an open menu
    // first and only closes the panel when no menu is open
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && !menu && document.body.classList.contains('d2-open') && !wide()) closePanel();
    }, true);

    function defaultSec() {
      for (var i = 0; i < SECS.length; i++) if (SECS[i].n > 0) return SECS[i].id;
      return SECS.length ? SECS[0].id : '';
    }

    // ---- choosing a folder ----
    function select(id, opts) {
      opts = opts || {};
      if (id === 'all' || !cards[id]) {
        if (!wide()) closePanel();
        window.scrollTo(0, 0);
        return;
      }
      show(id);
      if (opts.open) openPanel();
    }
    function show(id) {
      if (!id || !cards[id]) return;
      current = id;
      store.set('last-' + SLUG, id);
      clearPicks();
      Object.keys(cards).forEach(function (k) {
        cards[k].classList.toggle('dm-hide', k !== id);
        cards[k].classList.toggle('dm-solo', k === id);
        cards[k].classList.remove('dm-inall', 'mincol');
      });
      Object.keys(treeRows).forEach(function (k) { if (k !== 'all') treeRows[k].classList.toggle('dm-on', k === id); });
      Object.keys(ROWS).forEach(function (k) {
        ROWS[k].classList.toggle('d2-on', k === id);
        if (k === id) ROWS[k].setAttribute('aria-current', 'true'); else ROWS[k].removeAttribute('aria-current');
      });
      paintPanel(SEC[id]);
      var t = document.title;
      if (t.indexOf(' - ') > -1) document.title = SEC[id].name + ' - ' + t.split(' - ').slice(1).join(' - ');
    }
    function openPanel(quiet) {
      document.body.classList.add('d2-open');
      try { sessionStorage.setItem('d2-open-' + SLUG, '1'); } catch (e) { /* fine */ }
      if (!wide()) {
        panel.scrollTop = 0;
        if (!quiet) { var f = ptop.querySelector('.d2-x') || ptop.querySelector('.d2-back'); if (f) { try { f.focus({ preventScroll: true }); } catch (e) { f.focus(); } } }
      }
    }
    function closePanel() {
      var was = document.body.classList.contains('d2-open');
      document.body.classList.remove('d2-open');
      try { sessionStorage.removeItem('d2-open-' + SLUG); } catch (e) { /* fine */ }
      if (was && !wide()) {
        clearPicks();
        if (ROWS[current]) { try { ROWS[current].focus({ preventScroll: true }); } catch (e) { ROWS[current].focus(); } }
      }
    }

    // ---- the header ----
    function paintHead() {
      head.innerHTML = '';
      var lastAll = 0;
      ITEMS.forEach(function (x) { if (x.when > lastAll) lastAll = x.when; });
      var total = ITEMS.length, folders = SECS.length;
      var row = el('div', 'd2-hrow');
      var tl = el('div', 'd2-tl');
      tl.innerHTML = '<h1>Documents</h1><p>' + total + (total === 1 ? ' document' : ' documents') + ' in ' + folders
        + (folders === 1 ? ' folder' : ' folders') + (lastAll ? ' · last upload ' + esc(shortDate(lastAll)) : '') + '</p>';
      var tools = el('div', 'd2-tools');
      var search = el('label', 'd2-search');
      search.innerHTML = svg('search', 18) + '<input type="search" placeholder="Search files" aria-label="Search files and folders" autocomplete="off">';
      search.querySelector('input').addEventListener('input', function () { filter(this.value); });
      tools.appendChild(search);
      if (addCard) {
        var nf = el('button', 'd2-btn2', svg('folderplus', 18) + '<span>New folder</span>');
        nf.type = 'button';
        nf.setAttribute('aria-expanded', 'false');
        nf.addEventListener('click', function () {
          var opening = !addCard.classList.contains('dm-addopen');
          addCard.classList.toggle('dm-addopen', opening);
          nf.setAttribute('aria-expanded', opening ? 'true' : 'false');
          if (opening) {
            head.appendChild(addCard);
            var inp = addCard.querySelector('input[name="name"]');
            if (inp) { try { inp.focus({ preventScroll: true }); } catch (e) { inp.focus(); } }
          }
        });
        tools.appendChild(nf);
      }
      // FO1: Arrange is here too, for an iPad or a phone, where the side menu has no folder list.
      // FO2 (10 Dec): behind three dots here as well, like the side menu.
      if (DATA && DATA.sections && DATA.sections.length > 1) {
        var arr = el('button', 'd2-sq fo-arrange2', svg('more', 20));
        arr.type = 'button';
        arr.setAttribute('aria-label', 'More: arrange the folders');
        arr.title = 'Arrange the folders';
        arr.addEventListener('click', function (ev) {
          ev.preventDefault();
          closeMenu();
          menu = el('div', 'dm-pop');
          menu.appendChild(el('div', 'dm-pt', 'The folders'));
          var b = el('button', 'dm-opt', '<span>Arrange folders<small>Put them in your own order</small></span>');
          b.type = 'button';
          b.addEventListener('click', function (e2) { e2.preventDefault(); closeMenu(); foArrange(); });
          menu.appendChild(b);
          place(arr);
        });
        tools.appendChild(arr);
        // shown only when the side menu's folder list (which has its own three dots) is not on screen: an iPad, a
        // phone, a folded menu
        var sideShows = function () { var b = $('.dm-tree .fo-dots'); return !!(b && b.getClientRects().length); };
        var fit = function () { arr.hidden = sideShows(); };
        fit();
        window.addEventListener('resize', fit);
        document.addEventListener('click', function () { setTimeout(fit, 0); }, true);   // capture: the menu arrow stops its click
      }
      var af = el('button', 'd2-primary', svg('upload', 18) + '<span>Add files</span>');
      af.type = 'button';
      af.addEventListener('click', function (ev) { ev.preventDefault(); addFilesMenu(af); });
      tools.appendChild(af);
      row.appendChild(tl);
      row.appendChild(tools);
      head.appendChild(row);
      head.appendChild(el('p', 'd2-nomatch', ''));
    }

    function addFilesMenu(anchor) {
      closeMenu();
      menu = el('div', 'dm-pop');
      menu.appendChild(el('div', 'dm-pt', 'Add files to which folder?'));
      SECS.forEach(function (s) {
        var inp = s.card.querySelector('form.upform input[type="file"]');
        if (!inp) return;
        var v = VIS[s.vis] || VIS.all;
        var b = el('button', 'dm-opt', '<span class="dm-dot" style="background:' + v.dot + '"></span>' + esc(s.name)
          + '<small>' + esc(s.internal ? 'Only you' : v.label) + '</small>');
        b.type = 'button';
        b.addEventListener('click', function (ev) {
          ev.preventDefault();
          closeMenu();
          select(s.id, { open: true });
          inp.click();   // the phone's own file picker, straight away
        });
        menu.appendChild(b);
      });
      place(anchor);
    }

    // ---- searching ----
    function filter(q) {
      q = String(q || '').toLowerCase().trim();
      var any = false;
      SECS.forEach(function (s) {
        var hit = !q || s.name.toLowerCase().indexOf(q) > -1 || s.items.some(function (x) { return x.name.toLowerCase().indexOf(q) > -1; });
        if (ROWS[s.id]) ROWS[s.id].classList.toggle('d2-gone', !hit);
        if (hit) any = true;
      });
      $$('.d2-group', groupsBox).forEach(function (g) {
        var rows = $$('.d2-row', g);
        g.classList.toggle('d2-gone', !!q && (!rows.length || rows.every(function (r) { return r.classList.contains('d2-gone'); })));
      });
      $$('.d2-lc', latest).forEach(function (c) { c.classList.toggle('d2-gone', !!q && c.getAttribute('data-q').indexOf(q) < 0); });
      var nm = $('.d2-nomatch', head);
      if (nm) nm.textContent = (q && !any) ? 'No folder or file matches "' + q + '".' : '';
    }

    // ---- latest uploads ----
    function renderLatest() {
      latest.innerHTML = '';
      var top = ITEMS.slice().sort(byNewest).slice(0, 6);
      if (!top.length) { latest.style.display = 'none'; return; }
      latest.setAttribute('aria-labelledby', 'd2-lt');
      latest.innerHTML = '<h2 id="d2-lt">Latest uploads</h2><div class="d2-lg"></div>';
      var g = $('.d2-lg', latest);
      top.forEach(function (x) {
        var s = SEC[x.sec], v = VIS[s.vis] || VIS.all;
        var b = el('button', 'd2-lc');
        b.type = 'button';
        b.innerHTML = '<span class="d2-lthumb"></span><span class="d2-ln"></span>'
          + '<span class="d2-lm"><span class="d2-dot" style="background:' + v.dot + '"></span><span></span></span>';
        $('.d2-ln', b).textContent = x.name;
        $('.d2-lm span:last-child', b).textContent = s.name + (x.when ? ' · ' + shortDate(x.when) : '');
        b.setAttribute('aria-label', x.name + ', in ' + s.name + (x.when ? ', ' + shortDate(x.when) : ''));
        b.setAttribute('data-q', (x.name + ' ' + s.name).toLowerCase());
        fillThumb($('.d2-lthumb', b), x, 320);
        b.addEventListener('click', function () { select(x.sec, { open: true }); focusItem(x); });
        g.appendChild(b);
      });
    }
    function focusItem(x) {
      setTimeout(function () {
        if (!x.row) return;
        x.row.scrollIntoView({ block: 'center', behavior: 'smooth' });
        x.row.classList.add('dm-flash');
        setTimeout(function () { x.row.classList.remove('dm-flash'); }, 1600);
      }, 260);
    }

    // ---- the groups ----
    function renderGroups() {
      groupsBox.innerHTML = '';
      ROWS = {};
      GROUPS.forEach(function (g) {
        var mine = SECS.filter(g.test);
        if (!mine.length && !(g.always === true || (g.always === 'owner' && IS_OWNER))) return;
        var sec = el('section', 'd2-group d2-g-' + g.key);
        var hid = 'd2g-' + g.key;
        sec.setAttribute('aria-labelledby', hid);
        var n = 0;
        mine.forEach(function (s) { n += s.n; });
        sec.innerHTML = '<div class="d2-gh"><span class="d2-gi">' + svg(g.icon, 20) + '</span><div><h2 id="' + hid + '">' + esc(g.title)
          + '</h2><p>' + esc(g.sub) + (mine.length ? ' · ' + mine.length + (mine.length === 1 ? ' folder, ' : ' folders, ') + n + (n === 1 ? ' file' : ' files') : '') + '</p></div></div>';
        if (!mine.length) {
          sec.appendChild(el('div', 'd2-empty', esc(g.empty)));
        } else {
          var box = el('div', 'd2-rows');
          mine.forEach(function (s) { box.appendChild(rowFor(s)); });
          sec.appendChild(box);
        }
        groupsBox.appendChild(sec);
      });
    }
    function mini(x) {
      if (x.kind === 'img' && x.src) return '<span class="d2-mini"><img src="' + esc(x.src) + '" alt="" loading="lazy"></span>';
      return '<span class="d2-mini d2-mini-doc"><span></span></span>';
    }
    function rowFor(s) {
      var v = VIS[s.vis] || VIS.all;
      var a = el('a', 'd2-row');
      a.href = 'admin.php?job=' + encodeURIComponent(SLUG) + '&tab=files&f=' + encodeURIComponent(s.id);
      a.setAttribute('data-sec', s.id);
      var tags = '';
      if (s.vis === 'team') tags += '<span class="d2-tag d2-tag-team">Team can upload</span>';
      if (s.hidden) tags += '<span class="d2-tag d2-tag-off">Hidden</span>';
      a.innerHTML = '<span class="d2-dot" style="background:' + (s.internal ? VIS.owner.dot : v.dot) + '"></span>'
        + '<span class="d2-rn"><span class="d2-rt"></span>' + tags + '<span class="d2-rm">' + esc(countText(s)) + '</span></span>'
        + '<span class="d2-minis" aria-hidden="true">' + s.items.slice().sort(byNewest).slice(0, 3).map(mini).join('') + '</span>'
        + svg('chev', 16);
      $('.d2-rt', a).textContent = s.name;
      a.addEventListener('click', function (ev) {
        if (ev.metaKey || ev.ctrlKey || ev.shiftKey) return;   // a new tab still works
        ev.preventDefault();
        select(s.id, { open: true });
      });
      ROWS[s.id] = a;
      return a;
    }

    // ---- the panel ----
    function paintPanel(s) {
      if (!s) return;
      var v = VIS[s.vis] || VIS.all;
      var label = s.internal ? 'Only you' : v.label;
      panel.setAttribute('aria-label', s.name);
      ptop.innerHTML = '';
      var back = el('button', 'd2-back', svg('back', 18) + '<span>All folders</span>');
      back.type = 'button';
      back.addEventListener('click', function () { closePanel(); });
      ptop.appendChild(back);
      var title = el('div', 'd2-pt');
      title.innerHTML = '<h2></h2><p><span class="d2-tag" style="background:' + (s.internal ? VIS.owner.tint : v.tint) + ';color:' + (s.internal ? VIS.owner.ink : v.ink) + '">'
        + '<span class="d2-dot" style="background:' + (s.internal ? VIS.owner.dot : v.dot) + '"></span>' + esc(label) + '</span>'
        + (s.hidden ? '<span class="d2-tag d2-tag-off">Hidden</span>' : '') + '<span>' + esc(countText(s, true)) + '</span></p>';
      $('h2', title).textContent = s.name;
      ptop.appendChild(title);
      var acts = el('div', 'd2-pa');
      var more = el('button', 'd2-sq', svg('more', 20));
      more.type = 'button';
      more.setAttribute('aria-label', 'More for this folder: rename, move, delete');
      more.addEventListener('click', function (ev) { ev.preventDefault(); folderMenu(more, s); });
      acts.appendChild(more);
      var x = el('button', 'd2-sq d2-x', svg('x', 18));
      x.type = 'button';
      x.setAttribute('aria-label', 'Close this folder');
      x.addEventListener('click', function () { closePanel(); });
      acts.appendChild(x);
      ptop.appendChild(acts);

      pset.innerHTML = '';
      var card = s.card;
      var visSel = card.querySelector('.sbody form select[name="vis"]');
      var sortSel = card.querySelector('form.ssort select[name="sort"]') || card.querySelector('select[name="sort"]');
      var shownSel = card.querySelector('.sbody form select[name="shown"]');
      if (visSel) pset.appendChild(mirror('Who sees this folder', visSel, VIS_NAMES));
      if (sortSel) pset.appendChild(mirror('Sort files', sortSel, SORT_NAMES));
      if (shownSel && !s.internal) pset.appendChild(mirror('On their pages', shownSel, SHOWN_NAMES));
      pset.style.display = pset.children.length ? '' : 'none';
    }
    // a select of our own that sets the page's select and sends its form, as pressing Save did
    function mirror(label, orig, names) {
      var wrap = el('label', 'd2-set');
      wrap.appendChild(el('span', null, esc(label)));
      var sel = el('select');
      Array.prototype.forEach.call(orig.options, function (o) {
        var n = el('option');
        n.value = o.value;
        n.textContent = (names && names[o.value]) || o.textContent;
        if (o.value === orig.value) n.selected = true;
        sel.appendChild(n);
      });
      sel.addEventListener('change', function () {
        var f = orig.form || orig.closest('form');
        if (!f) return;
        orig.value = sel.value;
        wrap.classList.add('d2-saving');
        try { sessionStorage.setItem('d2-open-' + SLUG, '1'); } catch (e) { /* fine */ }
        if (f.requestSubmit) f.requestSubmit(); else f.submit();
      });
      wrap.appendChild(sel);
      return wrap;
    }

    // ---- the folder menu: rename, move in the list, delete ----
    function folderMenu(anchor, s) {
      closeMenu();
      var card = s.card;
      menu = el('div', 'dm-pop');
      menu.appendChild(el('div', 'dm-pt', 'This folder'));
      var ren = card.querySelector('input[name="act"][value="sec_rename"]');
      if (ren && ren.form) addItem('Rename', function () { renameInline(s, ren.form); });
      var moves = {};
      $$('input[name="act"][value="sec_move"]', card).forEach(function (a) {
        var d = a.form && a.form.querySelector('input[name="dir"]');
        if (d) moves[d.value] = a.form;
      });
      [['up', 'Move up the list'], ['down', 'Move down the list'], ['top', 'Move to the top'], ['bottom', 'Move to the bottom']].forEach(function (m) {
        if (moves[m[0]]) addItem(m[1], function () { sendForm(moves[m[0]]); });
      });
      var del = card.querySelector('input[name="act"][value="sec_del"]');
      if (del && del.form) {
        menu.appendChild(el('div', 'dm-pt', 'Careful'));
        addItem('Delete this folder', function () {
          var msg = 'Delete the folder "' + s.name + '"' + (s.n ? ' and the ' + s.n + (s.n === 1 ? ' file' : ' files') + ' in it' : '') + '?';
          if (window.confirm(msg)) sendForm(del.form);
        }, 'dm-optbad');
      }
      place(anchor);
      function addItem(text, fn, cls) {
        var b = el('button', 'dm-opt' + (cls ? ' ' + cls : ''), esc(text));
        b.type = 'button';
        b.addEventListener('click', function (ev) { ev.preventDefault(); closeMenu(); fn(); });
        menu.appendChild(b);
      }
    }
    function sendForm(f) {
      try { sessionStorage.setItem('d2-open-' + SLUG, '1'); } catch (e) { /* fine */ }
      if (f.requestSubmit) f.requestSubmit(); else f.submit();
    }
    function renameInline(s, form) {
      var t = $('.d2-pt', ptop);
      if (!t || $('.d2-ren', t)) return;
      var orig = form.querySelector('input[name="name"]');
      var box = el('div', 'd2-ren');
      box.innerHTML = '<label class="d2-set"><span>New name for this folder</span><input type="text" maxlength="80"></label>'
        + '<div class="d2-renb"><button type="button" class="d2-primary">Save</button><button type="button" class="d2-btn2">Cancel</button></div>';
      var inp = $('input', box);
      inp.value = s.name;
      t.appendChild(box);
      try { inp.focus(); inp.select(); } catch (e) { /* fine */ }
      $('.d2-primary', box).addEventListener('click', go);
      inp.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); go(); } if (ev.key === 'Escape') { ev.stopPropagation(); box.remove(); } });
      $('.d2-btn2', box).addEventListener('click', function () { box.remove(); });
      function go() {
        var v = inp.value.trim();
        if (!v || v === s.name) { box.remove(); return; }
        if (orig) orig.value = v;
        sendForm(form);
      }
    }

    // ---- dressing the page's own folder cards ----
    function dressCard(card, id) {
      var sh = $('.sechead', card);
      if (sh) sh.classList.add('dm-oldhead');
      $$('.item', card).forEach(function (item) {
        var h = item.querySelector('input[name="i"]');
        if (!h) return;
        item.classList.add('dm-row');
        item.dmSec = id;
        item.dmIdx = h.value;
        var box = el('input');
        box.type = 'checkbox';
        box.className = 'dm-pick';
        box.setAttribute('aria-label', 'Pick ' + labelOf(item) + ' to move');
        box.addEventListener('change', function () { onPick(item, box.checked); });
        item.insertBefore(box, item.firstChild);
        var det = item.querySelector('details');
        if (det) det.classList.add('dm-det');
        dragFrom(item);
      });
    }
    function dressItem(x) {
      var row = x.row, fi = row.querySelector('.fi');
      if (!fi) return;
      if (x.kind !== 'img') {
        var pv = el('button', 'd2-pv');
        pv.type = 'button';
        pv.setAttribute('aria-label', (x.kind === 'pdf' ? 'Preview ' : 'Open ') + x.name);
        fillThumb(pv, x, 260);
        pv.addEventListener('click', function () {
          var t = row.querySelector('a.pdfthumb');
          if (t) t.click();
          else if (x.href) window.open(x.href, '_blank');
        });
        row.insertBefore(pv, fi);
      }
      $$('br', fi).forEach(function (b) { b.classList.add('d2-br'); });
      var acts = el('span', 'd2-acts');
      var dl = fi.querySelector('a.dlink');
      if (dl) {
        dl.classList.add('d2-btn');
        dl.innerHTML = svg('dl', 17) + '<span>Download</span>';
        acts.appendChild(dl);
      }
      var rf = fi.querySelector('form.rotf');   // PH2: Rotate, next to Download
      if (rf) {
        var rb = rf.querySelector('button');
        if (rb) { rb.classList.add('d2-btn'); rb.innerHTML = svg('turn', 17) + '<span>Rotate</span>'; }
        rf.classList.add('d2-rotf');
        acts.appendChild(rf);
      }
      var det = fi.querySelector('details');
      var note = det ? det.querySelector('input[name="note"]') : null;
      if (note) {
        var ask = el('button', 'd2-btn', svg('pen', 17) + '<span>Ask to approve</span>');
        ask.type = 'button';
        ask.addEventListener('click', function () {
          det.open = true;
          try { note.focus({ preventScroll: true }); } catch (e) { note.focus(); }
          note.scrollIntoView({ block: 'center', behavior: 'smooth' });
        });
        acts.appendChild(ask);
      }
      if (det) {
        det.classList.add('d2-det');
        var mb = el('button', 'd2-btn d2-ico', svg('more', 20));
        mb.type = 'button';
        mb.setAttribute('aria-label', 'More for ' + x.name + ': rename, revision, approval, delete');
        mb.setAttribute('aria-expanded', det.open ? 'true' : 'false');
        mb.addEventListener('click', function () { det.open = !det.open; });
        det.addEventListener('toggle', function () { mb.setAttribute('aria-expanded', det.open ? 'true' : 'false'); });
        acts.appendChild(mb);
        // short headings inside the opened menu
        $$('form', det).forEach(function (f) {
          var a = f.querySelector('input[name="act"]');
          var t = a ? ({ item_sigreq: note ? 'Ask the client to approve or sign' : 'Approval request', item_sigclear: 'Approval', item_update: 'Name and revision', item_del: '' })[a.value] : '';
          if (t) f.parentNode.insertBefore(el('div', 'd2-dh', esc(t)), f);
        });
        fi.insertBefore(acts, det);
      } else {
        fi.appendChild(acts);
      }
    }
    function dressFolder(s) {
      var card = s.card, sb = $('.sbody', card);
      if (!sb) return;
      // the settings the panel now shows as its own controls
      $$('form', sb).forEach(function (f) {
        if (f.closest('.item')) return;
        var a = f.querySelector('input[name="act"]');
        if (a && (a.value === 'sec_vis' || a.value === 'sec_shown')) f.classList.add('d2-off');
      });
      $$(':scope > details', sb).forEach(function (d) {
        if (d.querySelector('input[name="act"][value="sec_rename"], input[name="act"][value="sec_del"]')) d.classList.add('d2-off');
      });
      if (!s.n) {
        var up0 = sb.querySelector('form.upform');
        var none = el('p', 'd2-none', 'No files in this folder yet.');
        if (up0) sb.insertBefore(none, up0); else sb.insertBefore(none, sb.firstChild);
      }
      var f = sb.querySelector('form.upform');
      if (!f) return;
      f.classList.add('d2-up');
      var dzt = f.querySelector('.dzt');
      if (dzt) {
        var dzs = dzt.querySelector('.dzs');
        var lim = dzs ? dzs.textContent.replace(/^[\s·]+/, '') : '';
        dzt.innerHTML = svg('upload', 20) + '<b>Drop files here</b> or tap to choose' + (lim ? '<span class="dzs">' + esc(lim) + '</span>' : '');
      }
      var g = f.querySelector('.grid2');
      if (g) {
        var t = el('button', 'd2-link', 'Add a label or revision to this upload');
        t.type = 'button';
        t.setAttribute('aria-expanded', 'false');
        t.addEventListener('click', function () {
          var on = f.classList.toggle('d2-meta-on');
          t.setAttribute('aria-expanded', on ? 'true' : 'false');
        });
        g.parentNode.insertBefore(t, g);
      }
      var go = f.querySelector('button:not([type="button"])');
      if (go && go.parentNode !== f) go.parentNode.classList.add('d2-upgo');
      else if (go) go.classList.add('d2-upgo');
      var inp = f.querySelector('input[type="file"]');
      if (inp) inp.addEventListener('change', function () { f.classList.toggle('d2-ready', !!(inp.files && inp.files.length)); });
    }

    function labelOf(item) {
      var l = $('.fi .l', item) || $('.l', item);
      var t = l ? l.textContent.trim() : '';
      if (t) return t;
      return item.querySelector('img') ? 'Photo' : 'Document';
    }

    // ---- ticking ----
    function onPick(item, on) {
      var key = item.dmSec + ':' + item.dmIdx;
      picked = picked.filter(function (p) { return p.key !== key; });
      if (on) picked.push({ key: key, sec: item.dmSec, i: item.dmIdx, label: labelOf(item), row: item });
      item.classList.toggle('dm-picked', on);
      drawBar();
    }
    function clearPicks() {
      picked.slice().forEach(function (p) {
        var b = p.row.querySelector('.dm-pick');
        if (b) b.checked = false;
        p.row.classList.remove('dm-picked');
      });
      picked = [];
      drawBar();
    }

    var bar = null;
    function drawBar() {
      if (!picked.length) { if (bar) { bar.remove(); bar = null; } return; }
      if (!bar) { bar = el('div', 'dm-bar'); document.body.appendChild(bar); }
      bar.innerHTML = '';
      var n = picked.length;
      bar.appendChild(el('span', 'dm-bn', n + (n === 1 ? ' document picked' : ' documents picked')));
      var go = el('button', 'dm-go', 'Move to');
      go.type = 'button';
      go.addEventListener('click', function (ev) { ev.preventDefault(); moveMenu(go); });
      var cl = el('button', 'dm-clear', 'Clear');
      cl.type = 'button';
      cl.addEventListener('click', function (ev) { ev.preventDefault(); clearPicks(); });
      bar.appendChild(go); bar.appendChild(cl);
    }

    function moveMenu(anchor) {
      closeMenu();
      menu = el('div', 'dm-pop');
      menu.appendChild(el('div', 'dm-pt', 'Move ' + (picked.length === 1 ? esc(picked[0].label) : picked.length + ' documents') + ' to'));
      SECS.forEach(function (s) {
        var v = VIS[s.vis] || VIS.all;
        var b = el('button', 'dm-opt', '<span class="dm-dot" style="background:' + (s.internal ? VIS.owner.dot : v.dot) + '"></span>' + esc(s.name) + '<small>' + s.n + ' in here now</small>');
        b.type = 'button';
        b.addEventListener('click', function (ev) { ev.preventDefault(); closeMenu(); doMove(s.id); });
        menu.appendChild(b);
      });
      place(anchor);
    }

    function doMove(toId) {
      var groups = {};
      picked.forEach(function (p) { (groups[p.sec] = groups[p.sec] || []).push(p.i); });
      var froms = Object.keys(groups).filter(function (k) { return k !== toId; });
      if (!froms.length) { toast('Those documents are already in that folder.'); return; }
      var toName = SEC[toId] ? SEC[toId].name : 'the folder';
      var moved = 0, err = '';
      (function step() {
        if (!froms.length) {
          if (moved) finish(moved + (moved === 1 ? ' document is' : ' documents are') + ' now in ' + toName + '.');
          else toast(err || 'Nothing was moved.', true);
          return;
        }
        var k = froms.shift();
        post('move', { from: k, to: toId, i: groups[k] }, function (d) {
          if (d.ok) moved += (d.moved || 0); else err = d.error || '';
          step();
        });
      })();
    }

    // ---- dragging a document onto a folder, in the side menu or in the list ----
    function dragFrom(item) {
      item.addEventListener('pointerdown', function (ev) {
        if (ev.button != null && ev.button !== 0) return;
        if (ev.pointerType === 'touch') return;   // on a phone or iPad, tick and "Move to" instead
        if (ev.target.closest('a, button, input, select, textarea, summary, details, label')) return;
        var sx = ev.clientX, sy = ev.clientY, live = false, ghost = null, over = null;

        var mine = picked.some(function (p) { return p.row === item; });
        var ids = mine ? picked.map(function (p) { return p.i; }) : [item.dmIdx];
        var from = mine ? picked[0].sec : item.dmSec;
        if (mine && !picked.every(function (p) { return p.sec === from; })) { ids = [item.dmIdx]; from = item.dmSec; }
        var many = ids.length;

        function move(e) {
          if (!live) {
            if (Math.abs(e.clientX - sx) + Math.abs(e.clientY - sy) < 6) return;
            live = true;
            document.body.classList.add('dm-dragging');
            ghost = el('div', 'dm-ghost', esc(many > 1 ? many + ' documents' : labelOf(item)));
            document.body.appendChild(ghost);
          }
          ghost.style.left = (e.clientX + 14) + 'px';
          ghost.style.top = (e.clientY + 10) + 'px';
          var under = document.elementFromPoint(e.clientX, e.clientY);
          var t = under ? under.closest('.dm-t, .d2-row') : null;
          if (t && t.getAttribute('data-sec') === 'all') t = null;
          if (t !== over) {
            if (over) over.classList.remove('dm-over');
            over = t;
            if (over && over.getAttribute('data-sec') !== from) over.classList.add('dm-over');
            else over = null;
          }
        }
        function up() {
          window.removeEventListener('pointermove', move);
          window.removeEventListener('pointerup', up);
          window.removeEventListener('pointercancel', up);
          document.body.classList.remove('dm-dragging');
          if (ghost) ghost.remove();
          var t = over;
          if (over) over.classList.remove('dm-over');
          if (!live || !t) return;
          var toId = t.getAttribute('data-sec');
          if (!toId || toId === from) return;
          if (!mine) { picked = [{ key: from + ':' + item.dmIdx, sec: from, i: item.dmIdx, label: labelOf(item), row: item }]; }
          doMove(toId);
        }
        window.addEventListener('pointermove', move);
        window.addEventListener('pointerup', up);
        window.addEventListener('pointercancel', up);
      });
    }
  }

  // ================================================================ menus

  var menu = null;
  var menuAnchor = null;
  function closeMenu() { if (menu) { menu.remove(); menu = null; menuAnchor = null; } }
  function place(anchor) {
    menuAnchor = anchor;
    document.body.appendChild(menu);
    var r = anchor.getBoundingClientRect();
    var top = r.bottom + window.scrollY + 6;
    var left = Math.max(8, Math.min(r.left + window.scrollX, window.innerWidth - menu.offsetWidth - 8));
    if (r.bottom + menu.offsetHeight + 20 > window.innerHeight) top = Math.max(window.scrollY + 8, r.top + window.scrollY - menu.offsetHeight - 6);
    menu.style.top = top + 'px';
    menu.style.left = left + 'px';
    var f = menu.querySelector('.dm-opt');
    if (f) f.focus();
  }
  // The click that OPENS a menu also bubbles to here, so the button that opened it has to be
  // let through or the menu shuts the instant it appears. (That bug shipped in v2.6.)
  document.addEventListener('click', function (ev) {
    if (!menu) return;
    if (menu.contains(ev.target)) return;
    if (menuAnchor && menuAnchor.contains(ev.target)) return;
    closeMenu();
  });
  document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') closeMenu(); });

  // ================================================================ Team tab: who sees what (v2.9)
  //
  // Replaces v2.6's "Who can upload where" strip. Two tabs over one card:
  //   By folder - a row per folder, a tick under each audience, and one control that sets the
  //               audience. Read a column DOWN and you have one person's whole view of the job.
  //   By person - a row per person, the folders they can see, and the folder they upload into.
  //               Read a row ACROSS and you have what one person can do.
  // Same header, same card, same grid, same chips on both, because they are one screen.
  //
  // The portal has four shared audiences, not eight free combinations of three ticks, so the ticks
  // report and the control sets. "Internal only (just me)" is not settable here at all - see the
  // note in docmove.php.

  var AUD = [
    { v: 'all',    short: 'Everyone',      label: 'Everyone with a link',  sub: 'Client, project team and crew', dot: '#2c6437' },
    { v: 'team',   short: 'Client + team', label: 'Client + project team', sub: 'Not the crew',                  dot: '#5b4a8a' },
    { v: 'client', short: 'Client only',   label: 'Client only',           sub: 'Nobody on the team sees it',    dot: '#b08850' },
    { v: 'permit', short: 'Inspector',     label: 'Inspector only',        sub: 'On the inspector link',         dot: '#3b6ea5' }
  ];
  function audOf(v) { for (var i = 0; i < AUD.length; i++) if (AUD[i].v === v) return AUD[i]; return AUD[0]; }
  function seesClient(v) { return v === 'all' || v === 'team' || v === 'client'; }
  function seesTeam(v) { return v === 'all' || v === 'team'; }
  function firstName(n) { return String(n || 'they').trim().split(/\s+/)[0]; }
  function initials(n) {
    var p = String(n || '?').trim().split(/\s+/);
    return ((p[0] || '?')[0] + (p.length > 1 ? p[p.length - 1][0] : '')).toUpperCase();
  }
  function secById(id) {
    for (var i = 0; i < DATA.sections.length; i++) if (DATA.sections[i].id === id) return DATA.sections[i];
    return null;
  }
  /** Everyone set to upload into a folder they cannot see. This is the whole point of the screen. */
  function blindList() {
    var out = [];
    (DATA.team || []).forEach(function (tm) {
      (tm.folders || []).forEach(function (id) {
        var s = secById(id);
        if (s && !s.internal && (s.hidden || !seesTeam(s.vis))) out.push({ tm: tm, sec: s });
      });
    });
    return out;
  }
  function uploaders(secId) {
    var out = [];
    (DATA.team || []).forEach(function (tm) { if ((tm.folders || []).indexOf(secId) > -1) out.push(tm.name || 'Team member'); });
    return out;
  }

  function initPerms() {
    var main = $('.shell main') || $('main');
    if (!main || $('.pm')) return;
    var wrap = el('div', 'pm');
    main.insertBefore(wrap, main.firstChild);
    if (!DATA || !DATA.sections) { wrap.remove(); return; }

    var view = store.get('permview') === 'person' ? 'person' : 'folder';
    var showInternal = false;

    function setVis(s, v, then) {
      post('vis', { sec: s.id, vis: v }, function (r) {
        if (!r.ok) { toast(r.error || 'Could not save that.', true); if (then) then(false); return; }
        s.vis = v;
        cacheSave();
        if (r.say) toast(r.say);
        paintTree();
        render();
        if (then) then(true);
      });
    }

    function render() {
      closeMenu();
      wrap.innerHTML = '';

      // ---- header + tabs (identical on both views)
      var head = el('div', 'pm-head');
      head.innerHTML = '<div class="pm-h1"><h2>Who sees what</h2><p>' + esc(DATA.job || '') + '</p></div>';
      var tabs = el('div', 'pm-tabs');
      [['folder', 'By folder'], ['person', 'By person']].forEach(function (t) {
        var b = el('button', 'pm-tab' + (view === t[0] ? ' on' : ''), esc(t[1]));
        b.type = 'button';
        b.addEventListener('click', function () { view = t[0]; store.set('permview', view); render(); });
        tabs.appendChild(b);
      });
      head.appendChild(tabs);
      wrap.appendChild(head);

      // ---- the one warning, in the same place on both views
      var blind = blindList();
      if (blind.length) {
        var b0 = blind[0];
        var bar = el('div', 'pm-warn');
        bar.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" aria-hidden="true"><path d="M12 8v5M12 17h.01M10.3 3.9L2.5 18a2 2 0 001.7 3h15.6a2 2 0 001.7-3L13.7 3.9a2 2 0 00-3.4 0z"/></svg>'
          + '<span>' + esc(b0.tm.name || 'Someone') + ' is set to upload into ' + esc(b0.sec.name)
          + ', but cannot see that folder, so no upload box appears for ' + esc(firstName(b0.tm.name)) + ' anywhere.'
          + (blind.length > 1 ? ' (' + (blind.length - 1) + ' more like this.)' : '') + '</span>';
        if (!b0.sec.hidden) {
          var fix = el('button', 'pm-fix', 'Open it to the team');
          fix.type = 'button';
          fix.addEventListener('click', function () {
            fix.disabled = true; fix.textContent = 'Saving...';
            setVis(b0.sec, 'team');
          });
          bar.appendChild(fix);
        } else {
          bar.appendChild(el('span', 'pm-fixnote', 'That folder is switched off on the Documents screen'));
        }
        wrap.appendChild(bar);
      }

      if (view === 'folder') renderFolders(); else renderPeople();
    }

    // ------------------------------------------------------------ By folder
    function renderFolders() {
      var rows = DATA.sections.filter(function (s) { return showInternal || !s.internal; });
      var nInt = DATA.sections.filter(function (s) { return s.internal; }).length;
      var nAll = DATA.sections.length;
      var nC = 0, nT = 0, nI = 0;
      DATA.sections.forEach(function (s) {
        if (s.internal || s.hidden) return;
        if (seesClient(s.vis)) nC++;
        if (seesTeam(s.vis)) nT++;
        if (s.vis === 'permit') nI++;
      });

      var card = el('div', 'pm-card');
      var strip = el('div', 'pm-strip pm-grid');
      strip.innerHTML = '<span class="pm-c4 pm-lab">Folder</span>'
        + col('ME', DATA.client || 'The client', nC, nAll, '#b08850')
        + col('PT', 'Project team', nT, nAll, '#5b4a8a')
        + col('IN', 'Inspector', nI, nAll, '#3b6ea5')
        + '<span class="pm-c2 pm-lab pm-r">Change</span>';
      card.appendChild(strip);

      var body = el('div', 'pm-body');
      rows.forEach(function (s, i) {
        var bad = uploaders(s.id).length > 0 && (s.hidden || !seesTeam(s.vis));
        var r = el('div', 'pm-row pm-grid' + (i ? '' : ' pm-first') + (bad ? ' pm-bad' : ''));
        var up = uploaders(s.id);
        var sub = s.internal ? 'Internal - only you'
          : (s.hidden ? 'Switched off: only the office, plus anything you sent the client' : audOf(s.vis).label);
        sub += ' · ' + s.n + (s.n === 1 ? ' document' : ' documents');
        if (up.length) sub += ' · ' + up.join(' and ') + ' upload' + (up.length === 1 ? 's' : '') + ' here';

        var nameCell = el('span', 'pm-c4 pm-name');
        var dot = el('span', 'pm-dot');
        dot.style.background = s.internal ? '#a33b2e' : (s.hidden ? '#b4b9ad' : audOf(s.vis).dot);
        nameCell.appendChild(dot);
        var txt = el('span', 'pm-nm');
        txt.innerHTML = '<b>' + esc(s.name) + '</b><small>' + esc(sub) + '</small>';
        nameCell.appendChild(txt);
        r.appendChild(nameCell);

        var live = !s.internal && !s.hidden;
        r.appendChild(cell(live && seesClient(s.vis), '#b08850'));
        r.appendChild(cell(live && seesTeam(s.vis), '#5b4a8a'));
        r.appendChild(cell(live && s.vis === 'permit', '#3b6ea5'));

        var ctl = el('span', 'pm-c2 pm-r');
        if (s.internal) ctl.appendChild(el('span', 'pm-locked', 'Internal'));
        else if (s.hidden) ctl.appendChild(el('span', 'pm-locked', 'Switched off'));
        else {
          var btn = el('button', 'pm-change', esc(audOf(s.vis).short)
            + '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>');
          btn.type = 'button';
          btn.addEventListener('click', function (ev) { ev.preventDefault(); visMenu(btn, s); });
          ctl.appendChild(btn);
        }
        r.appendChild(ctl);
        body.appendChild(r);
      });
      card.appendChild(body);

      var foot = el('div', 'pm-foot');
      if (nInt) {
        var t = el('button', 'pm-link', showInternal
          ? 'Hide the ' + nInt + ' internal folder' + (nInt === 1 ? '' : 's')
          : 'Show ' + nInt + ' internal folder' + (nInt === 1 ? '' : 's') + ' (only you)');
        t.type = 'button';
        t.addEventListener('click', function () { showInternal = !showInternal; render(); });
        foot.appendChild(t);
      }
      foot.appendChild(el('span', 'pm-grow'));
      foot.appendChild(el('span', 'pm-note', "Read a column down to see one person's whole view"));
      card.appendChild(foot);
      wrap.appendChild(card);

      function col(short, label, n, of, bg) {
        return '<span class="pm-c2 pm-col"><span class="pm-badge" style="background:' + bg + '">' + esc(short) + '</span>'
          + '<span class="pm-cl">' + esc(label) + '</span><span class="pm-cn">' + n + ' of ' + of + '</span></span>';
      }
      function cell(on, bg) {
        var c = el('span', 'pm-c2 pm-cell');
        var m = el('span', 'pm-mark' + (on ? ' on' : ''));
        if (on) { m.style.background = bg; m.style.borderColor = bg; m.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path d="M5 13l4 4L19 7"/></svg>'; }
        else m.innerHTML = '<i></i>';
        c.appendChild(m);
        return c;
      }
    }

    function visMenu(anchor, s) {
      closeMenu();
      menu = el('div', 'dm-pop pm-pop');
      menu.appendChild(el('div', 'pm-poph', 'Who can see "' + esc(s.name) + '"'));
      AUD.forEach(function (a) {
        var b = el('button', 'dm-opt pm-opt' + (s.vis === a.v ? ' on' : ''));
        b.type = 'button';
        b.innerHTML = '<span class="pm-odot" style="background:' + a.dot + '"></span>'
          + '<span class="pm-ot"><b>' + esc(a.label) + '</b><small>' + esc(a.sub) + '</small></span>';
        b.addEventListener('click', function (ev) {
          ev.preventDefault();
          closeMenu();
          if (s.vis === a.v) return;
          setVis(s, a.v);
        });
        menu.appendChild(b);
      });
      menu.appendChild(el('div', 'pm-popf', 'To store a folder outside the website, use Folder settings on the Documents screen.'));
      place(anchor);
    }

    // ------------------------------------------------------------ By person
    function renderPeople() {
      var teamSecs = DATA.sections.filter(function (s) { return !s.internal && !s.hidden && seesTeam(s.vis); });
      var clientSecs = DATA.sections.filter(function (s) { return !s.internal && !s.hidden && seesClient(s.vis); });

      if (DATA.client || clientSecs.length) {
        var cc = el('div', 'pm-client');
        cc.innerHTML = '<span class="pm-cav">' + esc(initials(DATA.client || 'Client')) + '</span>'
          + '<span class="pm-cwho"><b>' + esc(DATA.client || 'The client') + '</b><small>The client &middot; not on the team</small></span>';
        var chips = el('span', 'pm-chips');
        clientSecs.forEach(function (s) { chips.appendChild(chip(s, true)); });
        if (!clientSecs.length) chips.appendChild(el('span', 'pm-none', 'No folders are open to the client yet'));
        cc.appendChild(chips);
        cc.appendChild(el('span', 'pm-ctot', clientSecs.length + ' of ' + DATA.sections.length + ' · uploads anywhere he can see'));
        wrap.appendChild(cc);
      }

      var card = el('div', 'pm-card');
      var strip = el('div', 'pm-strip pm-grid');
      strip.innerHTML = '<span class="pm-c4 pm-lab">Person</span><span class="pm-c3 pm-lab">Can see</span>'
        + '<span class="pm-c3 pm-lab">Uploads to</span><span class="pm-c2 pm-lab pm-r">Change</span>';
      card.appendChild(strip);

      var body = el('div', 'pm-body');
      if (!DATA.team || !DATA.team.length) {
        body.appendChild(el('p', 'pm-empty', 'Add someone to the team below, then come back here to give them a folder.'));
      }
      (DATA.team || []).forEach(function (tm, i) {
        var mine = (tm.folders || []).map(secById).filter(Boolean);
        var bad = mine.filter(function (s) { return s.hidden || !seesTeam(s.vis); });
        var r = el('div', 'pm-row pm-grid' + (i ? '' : ' pm-first') + (bad.length ? ' pm-bad' : ''));

        var who = el('span', 'pm-c4 pm-name');
        var av = el('span', 'pm-av' + (bad.length ? ' pm-avbad' : ''));
        av.textContent = initials(tm.name);
        who.appendChild(av);
        var t = el('span', 'pm-nm');
        t.innerHTML = '<b>' + esc(tm.name || 'Team member') + '</b><small>'
          + esc([tm.role, tm.company].filter(Boolean).join(' · ')) + '</small>';
        who.appendChild(t);
        r.appendChild(who);

        var sees = el('span', 'pm-c3 pm-chips');
        teamSecs.forEach(function (s) { sees.appendChild(chip(s, false)); });
        if (!teamSecs.length) sees.appendChild(el('span', 'pm-none', 'No folders are open to the team'));
        r.appendChild(sees);

        var up = el('span', 'pm-c3');
        if (!mine.length) {
          up.appendChild(el('span', 'pm-up pm-any', 'Any open folder'));
        } else {
          mine.forEach(function (s) {
            var isBad = s.hidden || !seesTeam(s.vis);
            up.appendChild(el('span', 'pm-up' + (isBad ? ' pm-upbad' : ''), esc(s.name)));
          });
          if (bad.length) {
            up.appendChild(el('small', 'pm-warnline',
              'Cannot see ' + esc(bad.length === 1 ? 'that folder' : 'those folders') + ', so no upload box appears.'));
          }
        }
        r.appendChild(up);

        // v2.9.1: this was a bare three-dot button. The portal's own stylesheet forces
        // padding on every button in the main pane, which left the icon no room at all and
        // drew an empty box. A button that says what it does cannot fail that way.
        var ctl = el('span', 'pm-c2 pm-r');
        var k = el('button', 'pm-change', 'Change folder'
          + '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>');
        k.type = 'button';
        k.setAttribute('aria-label', 'Change which folder ' + (tm.name || 'this person') + ' uploads into');
        k.addEventListener('click', function (ev) { ev.preventDefault(); assignPop(k, tm); });
        ctl.appendChild(k);
        r.appendChild(ctl);
        body.appendChild(r);
      });
      card.appendChild(body);

      var foot = el('div', 'pm-foot');
      foot.appendChild(el('span', 'pm-note', 'Everyone on the team sees the same folders. Only the upload folder differs.'));
      foot.appendChild(el('span', 'pm-grow'));
      foot.appendChild(el('span', 'pm-note', "Read a row across to see one person's whole view"));
      card.appendChild(foot);
      wrap.appendChild(card);

      function chip(s, dark) {
        var c = el('span', 'pm-chip' + (dark ? ' pm-dk' : ''));
        var d = el('span', 'pm-cdot');
        d.style.background = audOf(s.vis).dot;
        c.appendChild(d);
        c.appendChild(document.createTextNode(s.name));
        return c;
      }
    }

    // A folder nobody on the team can see is the trap this screen exists to close: v2.6 offered it
    // as a plain tick box, which is how somebody ended up assigned to a folder with no upload box.
    // It is still offered - you may be about to open it - but it is marked, and the fix is one click.
    function assignPop(anchor, tm) {
      closeMenu();
      menu = el('div', 'dm-pop pm-pop pm-wide');
      menu.appendChild(el('div', 'pm-poph', 'Folders ' + esc(firstName(tm.name)) + ' uploads into'));
      menu.appendChild(el('div', 'pm-popsub', 'Tick none and ' + esc(firstName(tm.name))
        + ' can use any folder the team can see. What the team can SEE is set per folder, not per person, on the By folder tab.'));

      var chosen = (tm.folders || []).slice();
      var offer = DATA.sections.filter(function (s) {
        return !s.internal && !s.hidden && (seesTeam(s.vis) || chosen.indexOf(s.id) > -1);
      });
      var list = el('div', 'pm-popl');
      var boxes = [];
      offer.forEach(function (s) {
        var ok = seesTeam(s.vis);
        var row = el('label', 'pm-cb' + (ok ? '' : ' pm-cbbad'));
        var box = el('input');
        box.type = 'checkbox';
        box.value = s.id;
        box.checked = chosen.indexOf(s.id) > -1;
        boxes.push(box);
        row.appendChild(box);
        var lab = el('span', 'pm-cbt');
        lab.innerHTML = '<b>' + esc(s.name) + '</b><small>' + esc(ok ? audOf(s.vis).label : audOf(s.vis).label + ' - the team cannot see it') + '</small>';
        row.appendChild(lab);
        if (!ok) {
          var open = el('button', 'pm-open', 'Open to the team');
          open.type = 'button';
          open.addEventListener('click', function (ev) {
            ev.preventDefault(); ev.stopPropagation();
            open.disabled = true; open.textContent = 'Saving...';
            setVis(s, 'team');
          });
          row.appendChild(open);
        }
        list.appendChild(row);
      });
      var rest = DATA.sections.filter(function (s) {
        return !s.internal && !s.hidden && !seesTeam(s.vis) && chosen.indexOf(s.id) < 0;
      });
      if (!offer.length) list.appendChild(el('p', 'pm-empty', 'No folder on this job is open to the team yet. Open one on the By folder tab.'));
      menu.appendChild(list);
      if (rest.length) {
        menu.appendChild(el('div', 'pm-popf', 'Not shown: ' + esc(rest.map(function (s) { return s.name; }).join(', '))
          + ' are not open to the team. Open ' + (rest.length === 1 ? 'it' : 'one') + ' on the By folder tab to assign it.'));
      }

      var bar = el('div', 'pm-popbar');
      var save = el('button', 'pm-save', 'Save');
      save.type = 'button';
      save.addEventListener('click', function (ev) {
        ev.preventDefault();
        save.disabled = true; save.textContent = 'Saving...';
        var want = boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; });
        post('folders', { member: tm.id, sec: want }, function (r) {
          if (!r.ok) { save.disabled = false; save.textContent = 'Save'; toast(r.error || 'Could not save that.', true); return; }
          tm.folders = r.folders || [];
          cacheSave();
          toast(r.say);
          closeMenu();
          render();
        });
      });
      var cancel = el('button', 'pm-cancel', 'Cancel');
      cancel.type = 'button';
      cancel.addEventListener('click', function (ev) { ev.preventDefault(); closeMenu(); });
      bar.appendChild(cancel);
      bar.appendChild(save);
      menu.appendChild(bar);
      place(anchor);
    }

    render();
  }

  // ================================================================ go
  //
  // v2.9: the folder tree used to appear a quarter of a second after the rest of the side menu,
  // on every single click, which is most of what made the screen feel like it shattered. The
  // answer is a copy of the last reply kept for this tab: the tree is drawn from it the moment
  // this script runs, and quietly corrected when the real answer lands. First visit is as before.

  var CKEY = 'dm-cache-' + SLUG;
  function cacheSave() {
    try { sessionStorage.setItem(CKEY, JSON.stringify({ job: DATA.job, client: DATA.client || '', sections: DATA.sections.map(thin), team: DATA.team })); }
    catch (e) { /* private window, or full */ }
    function thin(s) { return { id: s.id, name: s.name, vis: s.vis, internal: s.internal, hidden: s.hidden, n: s.n, newest: s.newest || 0 }; }
  }
  function cacheLoad() {
    try {
      var raw = sessionStorage.getItem(CKEY);
      if (!raw) return null;
      var d = JSON.parse(raw);
      return (d && d.sections && d.sections.length) ? d : null;
    } catch (e) { return null; }
  }
  /** Redraw the tree against DATA as it now is. Cheap, and only ever touches the tree. */
  function paintTree() {
    var t = $('.dm-tree');
    if (t) { treeRows = {}; t.remove(); var d = $('.dm-docslink'); if (d) { d.classList.remove('dm-docslink'); var c = $('.dm-caret', d); if (c) c.remove(); } }
    buildTree();
  }

  function boot() {
    holdFiles();
    var warm = cacheLoad();
    if (warm) { DATA = warm; buildTree(); }          // instant, from the last look at this job

    fetch('docmove.php?a=list&j=' + encodeURIComponent(SLUG), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d && d.ok) {
          var changed = !warm || JSON.stringify(d.sections.map(function (s) { return [s.id, s.name, s.vis, s.n, s.internal, s.hidden, s.newest || 0]; }))
            !== JSON.stringify(warm.sections.map(function (s) { return [s.id, s.name, s.vis, s.n, s.internal, s.hidden, s.newest || 0]; }));
          DATA = d;
          cacheSave();
          if (changed) paintTree();
        }
        if (TAB === 'team') initPerms();
        else if (document.getElementById('seclist')) startFiles();
      })
      .catch(function () {
        if (document.getElementById('seclist')) startFiles();   // still usable without the tree
      });
  }
  function startFiles() {
    try { initFiles(); } catch (e) { if (window.console) console.warn('Documents screen: ', e); }
    document.body.classList.remove('d2-pre');
  }
  // job_shell.js is a deferred script emitted before this one, so it has already rebuilt the side
  // menu by the time this line runs. On the off chance the page is still parsing, wait for it.
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
})();
