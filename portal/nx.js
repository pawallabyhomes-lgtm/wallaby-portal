/* nx.js - pack NX1 (4 Nov 2026).
 * 1. The client's page: once the side menu is built (shell.js), a "Next steps" item with the count goes in under
 *    Overview, and the phone's Home button carries the same count. Both take the client to the card at the top.
 * 2. The owner's Client page tab: in the preview, a link such as "Open payments" or "See payments" opens the client's
 *    page at that screen, in a new tab (it used to do nothing, so it looked broken). While editing, nothing changes.
 * Nothing here posts or saves anything. If anything goes wrong it stops quietly and the page works as before. */
(function () {
  'use strict';
  if (window.NX1_ON) return; window.NX1_ON = true;   // the card and the owner's box can both load this file on one page
  function card() { return document.querySelector('[data-nx-card]'); }
  function count(c) {
    if (!c || c.hidden) return 0;
    return c.querySelectorAll('.nx-row:not(.nx-wait)').length + (c.querySelector('[data-nx-extra]') && !c.querySelector('[data-nx-extra]').hidden ? c.querySelectorAll('[data-nx-extra] .cph-tick').length : 0);
  }
  var FLAG = '<svg class="wps-i" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 21V4M5 4h11l-2 4 2 4H5"/></svg>';
  function badge(n) { return '<i class="nx-badge" aria-hidden="true">' + n + '</i>'; }
  function css() {
    if (document.getElementById('nx-nav-css')) return;
    var s = document.createElement('style'); s.id = 'nx-nav-css';
    s.textContent = '.nx-badge{display:inline-flex;align-items:center;justify-content:center;min-width:24px;height:24px;padding:0 7px;border-radius:12px;background:#f7eedb;border:1px solid #d8b878;color:#6e4f1f;font:600 14px/1 Jost,Arial,sans-serif;font-style:normal;box-sizing:border-box}'
      + '.wps-bbar .wps-n{position:relative}.wps-bbar .nx-badge{position:absolute;top:2px;left:50%;margin-left:6px;min-width:22px;height:22px;font-size:14px;padding:0 6px}'
      + '.wps-nav .nx-nav{font-weight:500}';
    document.head.appendChild(s);
  }
  function client(tries) {
    var c = card(); if (!c) return;
    var nav = document.querySelector('.wps-nav');
    if (!nav) { if (tries < 40) setTimeout(function () { client(tries + 1); }, 100); return; }
    var n = count(c); if (!n || nav.querySelector('.nx-nav')) return;
    css();
    var ov = nav.querySelector('.wps-n[data-go="overview"]');
    // no data-go of its own: it presses Overview (so only Overview shows as the screen you are on), then brings the card up
    var b = document.createElement('button'); b.type = 'button'; b.className = 'wps-n nx-nav';
    b.setAttribute('aria-label', 'Next steps, ' + n + ' waiting on you');
    b.innerHTML = FLAG + '<span>Next steps</span>' + badge(n);
    b.addEventListener('click', function () { if (ov) ov.click(); setTimeout(function () { var k = card(); if (k && k.scrollIntoView) k.scrollIntoView({ block: 'start' }); }, 40); });
    if (ov && ov.nextSibling) ov.parentNode.insertBefore(b, ov.nextSibling); else nav.appendChild(b);
    var home = document.querySelector('.wps-bbar .wps-n[data-go="overview"]');
    if (home && !home.querySelector('.nx-badge')) { home.insertAdjacentHTML('beforeend', badge(n)); home.setAttribute('aria-label', 'Home, ' + n + ' next steps'); }
  }
  // client_todo.php sends the client back to #todos after "Mark it done": the card at the top is where they were
  function backToCard() {
    if (location.hash !== '#todos') return;
    var c = card(); if (!c || c.hidden) return;
    var up = function () { if (c.scrollIntoView) c.scrollIntoView({ block: 'start' }); };
    setTimeout(up, 200); setTimeout(up, 700);   // after shell.js has used the hash (60 ms), and again for a slow phone
  }
  function preview() {
    var admin = document.querySelector('.cph-admin'); if (!admin) return;
    var open = admin.querySelector('.cph-aacts a[target="_blank"]'); if (!open) return;
    var base = (open.getAttribute('href') || '').split('#')[0]; if (!base) return;
    document.addEventListener('click', function (e) {
      if (admin.classList.contains('cph-editing')) return;
      var g = e.target.closest && e.target.closest('[data-cph-frame] [data-go]');
      if (!g) return;
      e.preventDefault();
      var key = g.getAttribute('data-go') || 'overview';
      var w = window.open(base + '#' + encodeURIComponent(key), '_blank', 'noopener');
      if (w) { try { w.opener = null; } catch (x) {} }
    });
  }
  function start() { try { client(0); backToCard(); preview(); } catch (err) { if (window.console) console.warn('Next steps:', err); } }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { setTimeout(start, 0); }); else setTimeout(start, 0);
})();
