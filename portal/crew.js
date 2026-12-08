/* crew.js (pack v3.8) - the owner's side of the Wallaby Crew app, in the office portal.
   1. The two rail items (Crew today, Task times) get their own icons; rail.js would give Crew today the sun of Today.
   2. Job details: the "Site for the Crew app" card is moved under the job's own details form, and it finds the job
      address on the map (Geoapify, the form kit's key), reads a pasted Google Maps pin, and saves through crew.php.
   3. Crew today refreshes itself every two minutes while it is on screen.
   Fails open: without this file the portal is exactly as it was. */
(function () {
  'use strict';
  var C = window.WP_CREW || {};

  // ---------- 1. rail icons ----------
  var ICON = {
    crew: '<circle cx="6" cy="5.4" r="2.3"/><path d="M2 13.4c.5-2.3 2-3.4 4-3.4s3.5 1.1 4 3.4"/><path d="M10.4 3.6h4M12.4 3.6v5.2M10.8 8.8h3.2"/>',
    timer: '<circle cx="8" cy="9" r="5.2"/><path d="M8 9V6.2M6.4 1.8h3.2M12.2 4.4l1-1"/>'
  };
  function svg(k) { return '<svg class="wp-ic" width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + ICON[k] + '</svg>'; }
  function railIcons() {
    var links = document.querySelectorAll('a[href^="crew.php"]');
    Array.prototype.forEach.call(links, function (a) {
      var k = /screen=tasks/.test(a.getAttribute('href') || '') ? 'timer' : 'crew';
      var ic = a.querySelector('.navicon');
      if (ic && (a.classList.contains('wp-nav') || a.closest('header.bar'))) ic.innerHTML = svg(k);
    });
  }

  // ---------- 2. the site card on Job details ----------
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function parsePin(s) {
    s = String(s || '').trim(); var m;
    if ((m = s.match(/!3d(-?\d{1,2}\.\d+)!4d(-?\d{1,3}\.\d+)/))) return [+m[1], +m[2]];
    if ((m = s.match(/@(-?\d{1,2}\.\d+),\s*(-?\d{1,3}\.\d+)/))) return [+m[1], +m[2]];
    if ((m = s.match(/[?&](?:q|ll|query|destination)=(-?\d{1,2}\.\d+)(?:,|%2C)\s*(-?\d{1,3}\.\d+)/i))) return [+m[1], +m[2]];
    if ((m = s.match(/^\(?\s*(-?\d{1,2}\.\d+)\s*[, ]\s*(-?\d{1,3}\.\d+)\s*\)?$/))) return [+m[1], +m[2]];
    return null;
  }
  function zoomFor(r) { return r <= 100 ? 17 : (r <= 250 ? 16 : (r <= 600 ? 15 : 14)); }
  function site() {
    var S = C.site; var card = document.getElementById('wk-site');
    if (!S || !card) return;
    // put it under the job's own details form (the one that posts act=job_update), else at the top of the content
    var slot = document.getElementById('mc1-site-slot');   // MC1: the card's own page
    var anchor = slot ? null : document.querySelector('form input[name="act"][value="job_update"]');
    var form0 = anchor ? anchor.form : null;
    if (slot) slot.appendChild(card);
    else if (form0 && form0.parentNode) form0.parentNode.insertBefore(card, form0.nextSibling);
    else { var main = document.querySelector('main') || document.body; main.insertBefore(card, main.firstChild); }
    card.hidden = false;
    if (card.parentElement && card.parentElement.closest('.card, .wj-card, .wk-card')) card.classList.add('wk-flat');   // already inside a card: no second box
    if (location.hash === '#wk-site') setTimeout(function () { card.scrollIntoView({ block: 'start' }); }, 60);

    var f = card.querySelector('[data-siteform]'), msg = card.querySelector('[data-msg]'), found = card.querySelector('[data-found]');
    var fpin = f.maplink || f.pin;   // MC1: the map box is "maplink" on an MC1 job
    var map = card.querySelector('[data-map]'), feet = card.querySelector('[data-feet]'), state = card.querySelector('[data-state]');
    function say(t, bad) { msg.textContent = t || ''; msg.className = 'wk-msg' + (bad ? ' wk-bad' : ''); }
    function showMap(lat, lng) {
      if (!S.key || !isFinite(lat) || !isFinite(lng)) { map.hidden = true; return; }
      var r = parseInt(f.radius.value, 10) || S.radius;
      map.onerror = function () { map.hidden = true; };
      map.onload = function () { map.hidden = false; };
      map.src = 'https://maps.geoapify.com/v1/staticmap?style=osm-bright-smooth&width=600&height=240&center=lonlat:' + lng + ',' + lat +
        '&zoom=' + zoomFor(r) + '&marker=lonlat:' + lng + ',' + lat + ';color:%232c6437;size:medium&apiKey=' + encodeURIComponent(S.key);
    }
    function setPoint(lat, lng, src, area, label) {
      f.lat.value = (+lat).toFixed(6); f.lng.value = (+lng).toFixed(6); f.src.value = src; if (area != null) f.area.value = area;
      found.textContent = label || ('Pin at ' + f.lat.value + ', ' + f.lng.value);
      showMap(+lat, +lng);
    }
    if (S.site) showMap(S.site.lat, S.site.lng);
    f.radius.addEventListener('input', function () { var r = parseInt(f.radius.value, 10); feet.textContent = r ? Math.round(r * 3.281) + ' ft' : ''; });
    fpin.addEventListener('change', function () {
      var p = parsePin(fpin.value);
      if (p) { setPoint(p[0], p[1], 'pin', '', 'Pin read: ' + p[0].toFixed(6) + ', ' + p[1].toFixed(6)); say(''); }
      else if (fpin.value.trim()) say('That pin could not be read. Paste the numbers, like 36.1627, -86.7816, or the Google Maps link.', true);
    });
    card.querySelector('[data-geocode]').addEventListener('click', function () {
      var q = f.address.value.trim(); if (!q) { say('Type the address first.', true); return; }
      if (!S.key) { say('The map lookup is not set up. Paste a Google Maps pin instead.', true); return; }
      say('Looking it up...');
      var url = 'https://api.geoapify.com/v1/geocode/search?format=json&limit=1&filter=countrycode:us&bias=proximity:-86.7816,36.1627&text=' + encodeURIComponent(q) + '&apiKey=' + encodeURIComponent(S.key);
      fetch(url).then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); }).then(function (j) {
        var hit = j && j.results && j.results[0];
        if (!hit || !isFinite(hit.lat) || !isFinite(hit.lon)) { say('No match for that address. Check it, or paste a Google Maps pin.', true); return; }
        setPoint(hit.lat, hit.lon, 'address', hit.city || hit.county || '', 'Found: ' + (hit.formatted || q));
        say('Found it. Check the map, then press Save the site.');
      }).catch(function () { say('The map lookup did not answer. Paste a Google Maps pin instead.', true); });
    });
    function post(data, done) {
      var fd = new FormData(); Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
      fd.append('csrf', S.csrf); fd.append('job', S.job);
      fetch('crew.php', { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The portal did not answer. Refresh and try again.' }; }); })
        .then(done).catch(function () { done({ ok: false, error: 'The portal did not answer. Check the connection and try again.' }); });
    }
    f.addEventListener('submit', function (ev) {
      ev.preventDefault();
      if (!f.lat.value && fpin.value.trim()) { var p = parsePin(fpin.value); if (p) setPoint(p[0], p[1], 'pin', '', ''); }
      if (!f.lat.value || !f.lng.value) { say('Find the address first, or paste a Google Maps pin.', true); return; }
      say('Saving...');
      post({ act: 'site_set', lat: f.lat.value, lng: f.lng.value, radius: f.radius.value, note: f.note.value, address: f.address.value, area: f.area.value, src: f.src.value || 'pin' }, function (j) {
        if (!j.ok) { say(j.error || 'Could not save.', true); return; }
        S.site = j.site;
        state.innerHTML = 'Set: ' + esc(j.site.address || (j.site.lat + ', ' + j.site.lng)) + ', ' + j.site.radius + ' m (' + Math.round(j.site.radius * 3.281) + ' ft) around the pin.';
        say('Saved. The crew on this job see it the next time the app opens.');
      });
    });
    var clr = card.querySelector('[data-clear]');
    if (clr) clr.addEventListener('click', function () {
      if (!window.confirm('Clear the site? This job stops showing in the Crew app until a site is set again.')) return;
      post({ act: 'site_clear' }, function (j) {
        if (!j.ok) { say(j.error || 'Could not clear it.', true); return; }
        S.site = null; f.lat.value = ''; f.lng.value = ''; map.hidden = true; found.textContent = '';
        state.innerHTML = '<span class="wk-tag wk-tag-left">Not set</span> This job does not show in the Crew app yet.';
        clr.remove(); say('Cleared.');
      });
    });
  }

  // ---------- 3. Crew today keeps itself fresh ----------
  function refresh() {
    var scr = new URLSearchParams(location.search).get('screen') || 'today';
    if (C.page !== 'crew.php' || scr !== 'today') return;
    setInterval(function () { if (document.visibilityState === 'visible' && !document.querySelector('input:focus, select:focus, textarea:focus')) location.reload(); }, 120000);
  }

  function go() { try { railIcons(); } catch (e) { } try { site(); } catch (e) { } try { refresh(); } catch (e) { } }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', go); else go();
})();
