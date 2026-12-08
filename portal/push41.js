/* Wallaby portal v4.1 - "Needs a push" on Today: what the portal noticed across every job.
   window.WP_PUSH comes from prompts_lib.php. todos.js draws Today and calls window.WP_PUSH_RENDER() for this card,
   so the card sits under the greeting and survives every redraw. Not now hides one for a week; Got it marks a
   schedule line done; Nudge opens a ready-made email in the owner's own mail. Fails safe: no card, nothing else changes. */
(function () {
  'use strict';
  var P = window.WP_PUSH; if (!P || !P.rows) return;
  var S = { more: false, list: {}, busy: false };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  var IC = {
    doc: '<path d="M6 3h9l4 4v14H6zM14 3v5h5M9 13h7M9 17h5"/>', card: '<rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18M7 15h4"/>',
    msg: '<path d="M4 5h16v11H9l-5 4z"/>', cal: '<rect x="4" y="5" width="16" height="15" rx="2"/><path d="M4 10h16M9 3v4M15 3v4"/>',
    clock: '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>', pen: '<path d="M4 20h4L19 9l-4-4L4 16zM14 6l4 4"/>'
  };
  function icon(r) {
    var k = r.key || '', i = r.kind === 'wait' ? 'clock' : (k === 'payments' ? 'card' : (k === 'update' ? 'msg' : (k === 'dates' ? 'cal' : (k === 'quotes' ? 'pen' : 'doc'))));
    return '<span class="ov41-ic k-' + (r.kind === 'wait' ? 'wait' : 'prompt') + '"><svg class="ov41-i" viewBox="0 0 24 24" aria-hidden="true">' + IC[i] + '</svg></span>';
  }
  function row(r) {
    var acts = '';
    if (r.nudge) acts += '<a class="ov41-btn" href="' + esc(r.nudge.href) + '" data-p41="nudge" data-id="' + esc(r.id) + '">' + esc(r.nudge.label) + '</a>';
    if (r.kind === 'wait' && r.sched !== undefined) acts += '<button type="button" class="ov41-btn" data-p41="got" data-id="' + esc(r.id) + '">Got it</button>';
    if (r.list) acts += '<button type="button" class="ov41-btn" data-p41="list" data-id="' + esc(r.id) + '" aria-expanded="' + !!S.list[r.id] + '">' + (S.list[r.id] ? 'Hide the list' : 'Show them') + '</button>';
    else if (r.go) acts += '<a class="ov41-btn' + (r.go.primary ? ' p' : '') + '" href="' + esc(r.go.href) + '">' + esc(r.go.label) + '</a>';
    acts += '<button type="button" class="ov41-quiet" data-p41="hide" data-id="' + esc(r.id) + '">Not now</button>';
    var list = r.list && S.list[r.id] ? '<div class="p41-list">' + r.list.map(function (q) { return '<a href="' + esc(q.href) + '"><span>' + esc(q.name) + '</span><small>sent ' + esc(q.sent) + '</small></a>'; }).join('') + '</div>' : '';
    return '<div class="ov41-row" data-row="' + esc(r.id) + '">' + icon(r)
      + '<div class="ov41-t"><div class="ov41-h"><strong>' + esc(r.title) + '</strong>' + (r.job ? '<a class="ov41-chip c-job" href="' + esc(r.jobHref) + '">' + esc(r.job) + '</a>' : '') + (r.chip ? '<span class="ov41-chip c-' + esc(r.cls || 'plain') + '">' + esc(r.chip) + '</span>' : '') + (r.nudged ? '<span class="ov41-chip c-auto">Nudged today</span>' : '') + '</div>'
      + (r.sub ? '<small>' + esc(r.sub) + '</small>' : '') + list + '</div>'
      + '<div class="ov41-acts">' + acts + '</div></div>';
  }
  window.WP_PUSH_RENDER = function () {
    var rows = P.rows; if (!rows.length) return '';
    var show = S.more ? rows : rows.slice(0, 6);
    return '<section class="p41" aria-labelledby="p41-h"><div class="p41-head"><h2 id="p41-h">Needs a push <span>· ' + rows.length + '</span></h2><small>Spotted by the portal across your jobs</small></div>'
      + '<div class="ov41-list">' + show.map(row).join('') + '</div>'
      + (rows.length > 6 ? '<button type="button" class="ov41-quiet p41-more" data-p41="more">' + (S.more ? 'Show fewer' : rows.length - 6 + ' more') + '</button>' : '') + '</section>';
  };
  function redraw() {
    var el = document.querySelector('section.p41'), html = window.WP_PUSH_RENDER();
    if (el) { if (html) el.outerHTML = html; else el.remove(); }
  }
  function find(id) { for (var i = 0; i < P.rows.length; i++) if (P.rows[i].id === id) return P.rows[i]; return null; }
  function drop(id) { P.rows = P.rows.filter(function (r) { return r.id !== id; }); redraw(); }
  function post(data) {
    var fd = new FormData(); fd.append('csrf', P.csrf || ''); Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
    return fetch(P.endpoint || 'overview41_act.php', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { return r.json().catch(function () { return { ok: false }; }); });
  }
  function say(el, msg) { var r = el.closest('.ov41-row'); if (!r) return; var p = r.querySelector('.p41-err'); if (!p) { p = document.createElement('p'); p.className = 'p41-err'; p.setAttribute('role', 'alert'); r.querySelector('.ov41-t').appendChild(p); } p.textContent = msg; }
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-p41]'); if (!b) return;
    var a = b.getAttribute('data-p41');
    if (a === 'more') { S.more = !S.more; redraw(); return; }
    var r = find(b.getAttribute('data-id')); if (!r) return;
    if (a === 'list') { S.list[r.id] = !S.list[r.id]; redraw(); return; }
    if (a === 'nudge') { r.nudged = true; setTimeout(redraw, 300); if (r.sched !== undefined) post({ act: 'sched_nudged', job: r.slug, i: r.sched, title: r.schedTitle }); return; }
    if (S.busy) return;
    if (a === 'hide') { S.busy = true; post({ act: 'hide', job: r.slug, key: r.key, days: 7 }).then(function (j) { S.busy = false; if (j.ok) drop(r.id); else say(b, j.error || 'Could not hide it. Try again.'); }); return; }
    if (a === 'got') { S.busy = true; post({ act: 'sched_done', job: r.slug, i: r.sched, title: r.schedTitle }).then(function (j) { S.busy = false; if (j.ok) drop(r.id); else say(b, j.error || 'Could not save that. Try again.'); }); return; }
  });
})();
