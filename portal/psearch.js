/* psearch.js - change PS1 (Winston, 10 Dec 2026): the partner pickers find close matches, not just exact spelling.
 *
 * Used by the "Search by name, trade or company" box on a job's Team tab and the "Everyone else in the directory"
 * boxes on Bid requests. The matching is done by the portal (psearch.php, the same matcher as the Trade partners
 * page), so "Chabdellaine" finds Chapdelaine & Associates everywhere.
 *
 * The page marks it up:
 *   <input data-ps-url="psearch.php?set=..." data-ps-list="#list">   the search box
 *   [data-ps-group]   a category: its heading and its people (hidden when none of them match)
 *   [data-ps-key]     one person (a label or row with its tick box)
 * What it does: exact matches stay in their categories; close matches move to a "Close matches" section under them;
 * nothing at all shows "No exact match. Did you mean...?" with the 3 closest names. Clearing the box puts everything
 * back where it was. Ticked boxes stay ticked. If the portal cannot be asked, it falls back to plain matching.
 */
(function () {
  'use strict';

  var CSS = '.ps-closebox{margin-top:12px;border-top:1px dashed var(--line,#e0d8c8);padding-top:6px}'
    + '.ps-h{margin:10px 6px 2px;font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:var(--muted,#6b6f64);font-weight:700}'
    + '.ps-note{margin:8px 2px;font-size:14px;color:var(--ink,#23271f)}'
    + '.ps-note b{display:block;margin-bottom:6px}'
    + '.ps-sug{display:inline-flex;align-items:center;min-height:44px;margin:0 8px 8px 0;padding:0 14px;border:1px solid var(--line,#e0d8c8);'
    + 'border-radius:12px;background:#fff;color:var(--forest,#1b2a22);font:inherit;font-weight:600;cursor:pointer}'
    + '.ps-sug:hover{border-color:var(--bronze,#b08850)}'
    + '.ps-wait{opacity:.6}';

  function addCss() {
    if (document.getElementById('ps-css')) return;
    var st = document.createElement('style');
    st.id = 'ps-css';
    st.textContent = CSS;
    document.head.appendChild(st);
  }

  function setup(input) {
    var list = document.querySelector(input.getAttribute('data-ps-list') || '');
    var url = input.getAttribute('data-ps-url') || '';
    if (!list || !url || input.getAttribute('data-ps-on')) return;
    input.setAttribute('data-ps-on', '1');
    input.removeAttribute('oninput');   // the old plain filter, if the page had one
    addCss();

    var rows = Array.prototype.slice.call(list.querySelectorAll('[data-ps-key]'));
    var homes = rows.map(function (r) { return r.parentNode; });
    var byKey = {};
    rows.forEach(function (r) { byKey[r.getAttribute('data-ps-key')] = r; });
    var groups = Array.prototype.slice.call(list.querySelectorAll('[data-ps-group]'));
    var legacyNone = input.getAttribute('data-ps-none') ? document.querySelector(input.getAttribute('data-ps-none')) : null;

    var closeBox = document.createElement('div');
    closeBox.className = 'ps-closebox';
    closeBox.style.display = 'none';
    var closeH = document.createElement('div');
    closeH.className = 'ps-h';
    closeBox.appendChild(closeH);
    list.appendChild(closeBox);

    var note = document.createElement('div');
    note.className = 'ps-note';
    note.setAttribute('role', 'status');
    note.setAttribute('aria-live', 'polite');
    note.style.display = 'none';
    list.parentNode.insertBefore(note, list);

    var timer = null, seq = 0;

    function show(el, on) { el.style.display = on ? '' : 'none'; }

    function reset() {
      rows.forEach(function (r, i) {   // back home, in the first order
        if (homes[i] === list) list.insertBefore(r, closeBox); else homes[i].appendChild(r);
        show(r, true);
      });
      groups.forEach(function (g) { show(g, true); });
      show(closeBox, false);
      show(note, false);
      if (legacyNone) legacyNone.hidden = true;
      list.classList.remove('ps-wait');
    }

    function fitGroups() {
      groups.forEach(function (g) {
        var any = Array.prototype.some.call(g.querySelectorAll('[data-ps-key]'), function (r) { return r.style.display !== 'none'; });
        show(g, any);
      });
    }

    function apply(res) {
      reset();
      var exact = (res.exact || []).filter(function (k) { return byKey[k]; });
      var close = (res.close || []).filter(function (k) { return byKey[k] && exact.indexOf(k) < 0; });
      var isEx = {};
      exact.forEach(function (k) { isEx[k] = true; });
      rows.forEach(function (r) { show(r, !!isEx[r.getAttribute('data-ps-key')]); });
      close.forEach(function (k) { var r = byKey[k]; closeBox.appendChild(r); show(r, true); });
      closeH.textContent = exact.length ? 'Close matches' : 'No exact match. Close matches';
      show(closeBox, close.length > 0);
      fitGroups();
      if (!exact.length && !close.length) {
        var sug = (res.suggest || []).filter(function (s) { return byKey[s.key]; }).slice(0, 3);
        note.innerHTML = '';
        var b = document.createElement('b');
        b.textContent = sug.length ? 'No exact match. Did you mean...?' : 'No match. Try a different word.';
        note.appendChild(b);
        sug.forEach(function (s) {
          var btn = document.createElement('button');
          btn.type = 'button';
          btn.className = 'ps-sug';
          btn.textContent = s.label;
          btn.addEventListener('click', function () { input.value = s.label; run(true); input.focus(); });
          note.appendChild(btn);
        });
        show(note, true);
      }
    }

    // the portal could not be asked: plain matching on what the row says, as before
    function plain(q) {
      reset();
      q = q.toLowerCase();
      var n = 0;
      rows.forEach(function (r) {
        var hay = (r.getAttribute('data-ps-text') || r.textContent || '').toLowerCase();
        var hit = hay.indexOf(q) !== -1;
        show(r, hit);
        if (hit) n++;
      });
      fitGroups();
      if (legacyNone) legacyNone.hidden = n > 0;
      else if (!n) { note.textContent = 'Nobody matches that. Try a different word.'; show(note, true); }
    }

    function run(now) {
      clearTimeout(timer);
      var q = input.value.trim();
      if (!q) { seq++; reset(); return; }
      timer = setTimeout(function () {
        var mine = ++seq;
        list.classList.add('ps-wait');
        var u = url + (url.indexOf('?') < 0 ? '?' : '&') + 'q=' + encodeURIComponent(q);
        fetch(u, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
          .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
          .then(function (res) { if (mine === seq && res && res.ok) apply(res); else if (mine === seq) plain(q); })
          .catch(function () { if (mine === seq) plain(q); });
      }, now ? 0 : 220);
    }

    input.addEventListener('input', function () { run(false); });
    input.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); run(true); } });   // never sends the form
    if (input.value.trim()) run(true);
  }

  function start() { Array.prototype.forEach.call(document.querySelectorAll('input[data-ps-url]'), setup); }
  if (document.readyState !== 'loading') start(); else document.addEventListener('DOMContentLoaded', start);
})();
