/* msgs.js (pack v2.7)
 *
 * Client page:  a red count on Messages in the side menu and a banner up top, so a message from
 *               Wallaby cannot be sat on unnoticed. Opening Messages marks them read and tells
 *               Winston, which is how he finds out the message actually landed.
 * Owner console: under each message on the Updates screen, one line saying whether it really was
 *               emailed, to what address, and whether the client has opened it.
 * Both:          the Call / Text / Email card stays pinned to the bottom of the side menu instead
 *               of scrolling away, and turns into a small floating bar on a phone.
 */
(function () {
  'use strict';

  var SH = window.WP_SHELL || null;        // client / team page
  var JS_ = window.WP_JOBSHELL || null;    // owner job console
  var MS = window.WP_MSGS || null;         // what this pack adds

  var el = function (t, c, h) { var n = document.createElement(t); if (c) n.className = c; if (h != null) n.innerHTML = h; return n; };
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  function waitFor(sel, ms, done) {
    var t0 = Date.now();
    (function tick() {
      var n = document.querySelector(sel);
      if (n) return done(n);
      if (Date.now() - t0 > (ms || 4000)) return done(null);
      setTimeout(tick, 120);
    })();
  }

  // ---------------------------------------------------------------- the contact card, always reachable

  function pinContact() {
    var card = document.querySelector('.wps-contact, .wj-contact');
    if (!card) return;
    card.classList.add('wm-pin');
    // On a phone the side menu turns into a horizontal strip and the card is hidden, so put the
    // three buttons into a small bar that floats above everything instead.
    var row = card.querySelector('.wps-cr, .wj-cr');
    var who = card.querySelector('strong');
    if (!row || document.querySelector('.wm-float')) return;
    var f = el('div', 'wm-float');
    f.innerHTML = '<span class="wm-fw">' + esc(who ? who.textContent : 'Contact') + '</span>';
    f.appendChild(row.cloneNode(true));
    var tc1c = card.querySelectorAll('.wj-c');   // TC1: a job with two clients gets a second line in the floating bar
    if (tc1c.length > 1 && tc1c[1].querySelector('.wj-cr')) {
      var tc1a = el('div', 'wm-frow'), tc1rows = [tc1a];
      while (f.firstChild) tc1a.appendChild(f.firstChild);
      [].slice.call(tc1c, 1).forEach(function (cx, i) { if (!cx.querySelector('.wj-cr')) return; var r = el('div', 'wm-frow'), s = cx.querySelector('strong'); r.innerHTML = '<span class="wm-fw">' + esc(s ? s.textContent : 'Client ' + (i + 2)) + '</span>'; r.appendChild(cx.querySelector('.wj-cr').cloneNode(true)); tc1rows.push(r); });   // MC1: a line per client
      var mc1More = tc1rows.slice(1), mc1Pad = function () { if (window.matchMedia && window.matchMedia('(max-width: 900px)').matches) document.body.style.paddingBottom = f.offsetHeight + 20 + 'px'; };   // MC1: Client 1 and 2 show, the rest behind "+N more". CC1 (10 Dec 2026): Client 1 only, the rest behind "+N more"
      tc1rows.slice(0, 1).forEach(function (l) { l.style.display = 'flex'; l.style.alignItems = 'center'; l.style.gap = '10px'; var w = l.querySelector('.wm-fw'); if (w){ w.style.flex = '0 0 30%'; w.style.maxWidth = '30%'; } f.appendChild(l); });
      f.style.flexDirection = 'column'; f.style.alignItems = 'stretch'; f.style.gap = '8px';
      if (mc1More.length) {   // MC1: "+N more" opens the other clients' lines, "Fewer" closes them
        var mc1Box = el('div', 'wm-fmore'), mc1Btn = document.createElement('button');
        mc1Box.style.cssText = 'display:none;flex-direction:column;gap:8px;max-height:40vh;overflow-y:auto';
        mc1More.forEach(function (l) { l.style.display = 'flex'; l.style.alignItems = 'center'; l.style.gap = '10px'; var w = l.querySelector('.wm-fw'); if (w){ w.style.flex = '0 0 30%'; w.style.maxWidth = '30%'; } mc1Box.appendChild(l); });
        mc1Btn.type = 'button'; mc1Btn.textContent = '+' + mc1More.length + ' more'; mc1Btn.setAttribute('aria-expanded', 'false');
        mc1Btn.style.cssText = 'align-self:flex-start;background:none;border:0;color:inherit;font:inherit;font-size:14px;text-decoration:underline;min-height:44px;padding:0 4px;cursor:pointer';
        mc1Btn.addEventListener('click', function () { var open = mc1Btn.getAttribute('aria-expanded') !== 'true'; mc1Box.style.display = open ? 'flex' : 'none'; mc1Btn.setAttribute('aria-expanded', open ? 'true' : 'false'); mc1Btn.textContent = open ? 'Fewer' : '+' + mc1More.length + ' more'; mc1Pad(); });
        f.appendChild(mc1Box); f.appendChild(mc1Btn);
      }
      if (window.matchMedia && window.matchMedia('(max-width: 900px)').matches) document.body.style.paddingBottom = '124px';
    }
    document.body.appendChild(f);
    if (typeof mc1Pad === 'function' && mc1More.length) mc1Pad();   // MC1: room for the bar as drawn
  }

  // ---------------------------------------------------------------- client page

  function initClient() {
    if (!MS || !MS.slug) return;
    var unread = MS.unread | 0;
    var marked = false;

    function markSeen() {
      if (marked) return;
      marked = true;
      var fd = new FormData();
      fd.append('a', 'seen');
      fd.append('j', MS.slug);
      fd.append('k', MS.k || '');
      fetch('msgs.php', { method: 'POST', body: fd, credentials: 'same-origin' }).catch(function () { });
      var b = document.querySelector('.wm-ct');
      if (b) b.remove();
      var ban = document.querySelector('.wm-ban');
      if (ban) ban.remove();
    }

    // MC1.2: on an MC1 job, every way into Messages counts as opening them: the phone's bottom bar and the home page's
    // Reply and Read it all too, not only the menu (they never told the portal, so phone readers stayed "not opened yet")
    if (MS.mc1) document.addEventListener('click', function (e) { var g = e.target && e.target.closest ? e.target.closest('[data-go="messages"]') : null; if (g) setTimeout(markSeen, 400); }, true);
    waitFor('.wps-nav [data-go="messages"]', 5000, function (btn) {
      if (!btn) return;
      if (unread > 0) {
        var dot = el('i', 'wps-ct wm-ct', String(unread));
        dot.title = unread === 1 ? 'One message waiting for you' : unread + ' messages waiting for you';
        btn.appendChild(dot);
      }
      // Whichever way they get to Messages, that is when it counts as read.
      btn.addEventListener('click', function () { setTimeout(markSeen, 400); });
      if ((location.hash || '') === '#msgbox') setTimeout(markSeen, 600);

      if (unread > 0) {
        var host = document.querySelector('.wps-scr, .wps-main, main') || document.body;
        var ban = el('div', 'wm-ban');
        ban.innerHTML = '<span class="wm-bd"></span><div class="wm-bt"><strong>' +
          (unread === 1 ? 'You have a new message from ' + esc(MS.brand || 'us') :
            'You have ' + unread + ' new messages from ' + esc(MS.brand || 'us')) +
          '</strong><small>' + esc(MS.preview || 'Open Messages to read it.') + '</small></div>';
        var go = el('button', 'wm-bb', 'Read it');
        go.type = 'button';
        go.addEventListener('click', function () { btn.click(); setTimeout(markSeen, 400); });
        ban.appendChild(go);
        host.insertBefore(ban, host.firstChild);
      }
    });
  }

  // ---------------------------------------------------------------- owner console, Updates screen

  function initOwner() {
    var qs = new URLSearchParams(location.search);
    if ((qs.get('tab') || '') !== 'updates') return;
    var slug = qs.get('job') || (JS_ && JS_.slug) || '';
    if (!slug) return;

    fetch('msgs.php?a=list&j=' + encodeURIComponent(slug), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) { if (d && d.ok) paint(d); })
      .catch(function () { });

    function paint(d) {
      var main = document.querySelector('.shell main') || document.querySelector('main');
      if (main && !d.clientEmail) {
        var warn = el('div', 'wm-warn');
        warn.innerHTML = '<strong>Nothing you send here is being emailed.</strong> This job has no client email on it, ' +
          'so a reply only appears on ' + esc(d.client || 'the client') + '\'s page and they have no way of knowing it is there. ' +
          'Add it on <a href="admin.php?job=' + esc(d.slug) + '&tab=setup">Job details</a> and the next one goes out by email too.';
        main.insertBefore(warn, main.firstChild);
      }

      // Match each message row to its record by the index its Remove form already carries.
      var byIdx = {};
      (d.messages || []).forEach(function (m) { byIdx[m.i] = m; });
      Array.prototype.slice.call(document.querySelectorAll('input[name="i"]')).forEach(function (h) {
        var f = h.closest('form');
        if (!f) return;
        var act = f.querySelector('input[name="act"]');
        if (!act || act.value !== 'msg_del') return;
        var rec = byIdx[h.value];
        if (!rec || rec.from !== 'owner' || !rec.status) return;
        var row = f.closest('.mrow') || f.parentNode.parentNode;
        if (!row || row.querySelector('.wm-st')) return;
        var bad = rec.status.indexOf('NOT emailed') > -1;
        var line = el('div', 'wm-st' + (bad ? ' bad' : ''), esc(rec.status) + (rec.doc ? ' &middot; document attached: ' + esc(rec.doc) : ''));
        row.appendChild(line);
      });
    }
  }

  // ---------------------------------------------------------------- go

  function boot() {
    pinContact();
    if (SH && SH.role === 'client') initClient();
    if (JS_) initOwner();
  }
  // shell.js and job_shell.js rebuild the side menu, so wait a beat for them before decorating it.
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { setTimeout(boot, 250); });
  else setTimeout(boot, 250);
})();
