/* teamview.js (pack v2.8) - see the team page as any one of the team.
 *
 * Why this exists: v2.4 made the team page recognise whoever is looking at it, so nobody has to
 * pick their name twice. That was right for the team and wrong for Winston - it recognises HIM,
 * so "View as team" only ever showed him his own view and there was no way to check how the
 * landscape architect or the civil engineer sees the job.
 *
 * This adds a bar, visible ONLY to a signed-in owner, listing everyone on the job. Picking someone
 * reloads the page as them. It grants nothing: the team link is what gives access, and this only
 * decides whose name the page is drawn for. Nobody else ever sees this bar.
 */
(function () {
  'use strict';

  var C = window.WP_TEAMVIEW || null;
  if (!C || !C.owner || !C.team || !C.team.length) return;

  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };

  function go(id) {
    var u = new URL(location.href);
    if (id) u.searchParams.set('me', id); else u.searchParams.delete('me');
    location.href = u.toString();
  }

  function build() {
    if (document.querySelector('.tv-bar')) return;

    var bar = document.createElement('div');
    bar.className = 'tv-bar';

    var who = C.team.filter(function (t) { return t.id === C.me; })[0];
    var label = document.createElement('div');
    label.className = 'tv-lbl';
    label.innerHTML = '<strong>You are the owner, looking at the team page.</strong>' +
      '<small>' + (who ? 'Drawn as ' + esc(who.name) + (who.role ? ', ' + esc(who.role) : '') : 'Nobody picked yet, so this is the plain team view') + '</small>';
    bar.appendChild(label);

    var wrap = document.createElement('div');
    wrap.className = 'tv-pickwrap';

    var lab = document.createElement('label');
    lab.className = 'tv-sr';
    lab.setAttribute('for', 'tv-pick');
    lab.textContent = 'View this page as';
    wrap.appendChild(lab);

    var sel = document.createElement('select');
    sel.id = 'tv-pick';
    sel.className = 'tv-pick';

    var none = document.createElement('option');
    none.value = '';
    none.textContent = 'Whoever the page recognises (normally you)';
    if (!C.me) none.selected = true;
    sel.appendChild(none);

    C.team.forEach(function (t) {
      var o = document.createElement('option');
      o.value = t.id;
      o.textContent = t.name + (t.role ? ' - ' + t.role : '');
      if (t.id === C.me) o.selected = true;
      sel.appendChild(o);
    });
    sel.addEventListener('change', function () { go(sel.value); });
    wrap.appendChild(sel);
    bar.appendChild(wrap);

    var note = document.createElement('small');
    note.className = 'tv-note';
    note.textContent = 'Only you see this bar. It changes whose view is drawn, nothing else.';
    bar.appendChild(note);

    var host = document.querySelector('.wps-scr, .wps-main, main') || document.body;
    host.insertBefore(bar, host.firstChild);
  }

  // shell.js rebuilds the page, so wait for it.
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { setTimeout(build, 300); });
  else setTimeout(build, 300);
})();
