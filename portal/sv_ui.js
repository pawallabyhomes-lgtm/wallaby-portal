// sv_ui.js (pack SV1, 2026-10-07) - on a bid request page: subs who booked a site visit go to the front of the grid
// (soonest visit first), and tapping a green time or a name in "Who's coming" brings that sub's card into view.
(function () {
  function cardOf(pid) {
    var band = document.querySelector('.sv-band[data-sv-booked="' + (window.CSS && CSS.escape ? CSS.escape(pid) : pid) + '"]');
    return band ? (band.closest('[data-sv-card]') || band.parentElement) : null;
  }
  function front() {
    var bands = Array.prototype.slice.call(document.querySelectorAll('.sv-band[data-sv-booked]'));
    var groups = new Map();
    bands.forEach(function (b, i) { var c = b.closest('[data-sv-card]') || b.parentElement; if (!c || !c.parentElement) return; var g = c.parentElement; if (!groups.has(g)) groups.set(g, []); groups.get(g).push({ c: c, k: b.getAttribute('data-sv-start') || ('~' + i) }); });
    groups.forEach(function (list, g) { list.sort(function (a, b) { return a.k < b.k ? -1 : a.k > b.k ? 1 : 0; }); for (var i = list.length - 1; i >= 0; i--) g.insertBefore(list[i].c, g.firstChild); });
  }
  document.addEventListener('click', function (e) {
    var t = e.target.closest('[data-sv-pid]'); if (!t) return;
    var c = cardOf(t.getAttribute('data-sv-pid')); if (!c) return;
    e.preventDefault();
    var still = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
    c.scrollIntoView({ behavior: still ? 'auto' : 'smooth', block: 'center' });
    c.classList.add('sv-flash'); setTimeout(function () { c.classList.remove('sv-flash'); }, 1600);
  });
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', front); else front();
})();
