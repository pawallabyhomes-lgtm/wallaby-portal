/* ms1.js - MS1 (2 Dec 2026). On every office page: a Messages link on the section strip, under Today, with how many
   jobs have a new client message. Inside a job: the Activity row leaves the menu (the page is linked from Job history
   on the Overview). On the Overview and the Messages page: the conversation opens at its newest message.
   Fails safe: with no strip there is no link, and nothing else on the page changes. */
(function () {
  'use strict';
  var ICON = '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 5h16v11H9l-5 4z"/></svg>';
  var onPage = /(^|\/)messages\.php/.test(location.pathname);

  function stripLink() {
    var R = window.WPRail, strip = R && R.strip;
    if (!strip || strip.querySelector('.ms1-sec')) return !!strip;
    var today = strip.querySelector('.wp-sec[data-sec="today"]');
    var a = document.createElement('a');
    a.className = 'wp-nav wp-sec ms1-sec' + (onPage ? ' on' : '');
    a.href = 'messages.php'; a.title = 'Messages'; a.setAttribute('data-sec', 'messages');
    if (onPage) a.setAttribute('aria-current', 'page');
    a.innerHTML = '<span class="navicon" aria-hidden="true">' + ICON + '</span>Messages<em class="wp-ct" hidden></em>';
    if (today && today.parentNode === strip) strip.insertBefore(a, today.nextSibling); else strip.insertBefore(a, strip.children[1] || null);
    if (onPage) { var t = strip.querySelectorAll('.wp-sec.on'); for (var i = 0; i < t.length; i++) if (t[i] !== a) t[i].classList.remove('on'); }
    count(a);
    return true;
  }
  function count(a) {
    if (!window.fetch) return;
    fetch('messages.php?count=1', { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) {
        var n = j && j.n > 0 ? j.n : 0, e = a.querySelector('.wp-ct');
        if (!e) return;
        e.textContent = n ? String(n) : ''; e.hidden = !n;
        a.title = n ? 'Messages: ' + n + ' new' : 'Messages';
        a.setAttribute('aria-label', a.title);
      }).catch(function () { });
  }
  function jobMenu() {
    var rows = document.querySelectorAll('aside.side a[href*="tab=activity"]');
    for (var i = 0; i < rows.length; i++) rows[i].hidden = true;
  }
  function threads() {
    var t = document.querySelectorAll('.ms1-thread');
    for (var i = 0; i < t.length; i++) {
      var nl = t[i].querySelector('.ms1-newline');
      if (nl) t[i].scrollTop = Math.max(0, nl.offsetTop - t[i].offsetTop - 12); else t[i].scrollTop = t[i].scrollHeight;
    }
  }
  function go() {
    if (!stripLink()) { var n = 0, iv = setInterval(function () { if (stripLink() || ++n > 20) clearInterval(iv); }, 150); }
    jobMenu(); threads();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', go); else go();
  // the Overview is moved into place by job_shell.js and the job menu is folded into the rail after this runs
  window.addEventListener('load', function () { jobMenu(); threads(); setTimeout(function () { jobMenu(); threads(); }, 400); });
})();
