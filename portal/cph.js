/* cph.js - pack CP2a (3 Nov 2026): The Journey, the client home.
   1. On any page that draws the home (the client's page, Winston's preview): the countdown counts up, the road opens on
      the stop happening now, Day by day drags sideways with a mouse, the video plays from its big button, Add files
      opens CP1's own picker.
   2. On the Client page tab (Way A): Edit this page / Done editing, labels saved in place, the Showing switches, drag to
      reorder, and the pickers (photo, video, countdown day, stops). Every change goes to cph_api.php, which sends the page
      back drawn again, so Done editing shows exactly what the client sees.
   3. On Setup > Client portal (Way C): the same, for each brand's defaults.
   Respects prefers-reduced-motion: the page is drawn finished; nothing animates when motion is turned down. */
(function () {
  'use strict';
  var RM = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return [].slice.call((r || document).querySelectorAll(s)); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function el(tag, cls, html) { var e = document.createElement(tag); if (cls) e.className = cls; if (html != null) e.innerHTML = html; return e; }

  /* ------------------------------------------------------------------ 1. the home */
  function dragScroll(sc) {
    var down = false, x0 = 0, s0 = 0, moved = false;
    sc.addEventListener('pointerdown', function (e) { if (e.pointerType !== 'mouse' || e.button !== 0) return; down = true; moved = false; x0 = e.clientX; s0 = sc.scrollLeft; });
    window.addEventListener('pointermove', function (e) { if (!down) return; var dx = e.clientX - x0; if (Math.abs(dx) > 3) { moved = true; sc.classList.add('cph-grabbing'); } sc.scrollLeft = s0 - dx; });
    window.addEventListener('pointerup', function () { if (!down) return; down = false; sc.classList.remove('cph-grabbing'); });
    sc.addEventListener('click', function (e) { if (moved) { e.preventDefault(); e.stopPropagation(); moved = false; } }, true);
  }
  function wireHome(home, still) {
    if (!home || home.__cph) return; home.__cph = 1;
    if (!RM && !still) $$('[data-cph-n]', home).forEach(function (n) {
      var to = +n.getAttribute('data-cph-n'); if (!(to > 1)) return;
      var step = Math.max(1, Math.ceil(to / 30)), k = 0; n.textContent = '0';
      var t = setInterval(function () { k += step; if (k >= to) { clearInterval(t); n.textContent = String(to); } else n.textContent = String(k); }, 45);
    });
    function roadView() {
      $$('[data-cph-road]', home).forEach(function (sc) {
        if (sc.scrollWidth <= sc.clientWidth + 4 || sc.__seen) return; sc.__seen = 1;
        var now = $('.cph-sl-now', sc) || $$('.cph-sl-done', sc).pop(); if (!now) return;
        sc.scrollLeft = Math.max(0, now.offsetLeft - sc.clientWidth / 2);
      });
    }
    roadView(); window.addEventListener('resize', roadView);
    document.addEventListener('click', function () { setTimeout(roadView, 0); });   // the Overview may only now be on screen
    $$('[data-cph-drag]', home).forEach(dragScroll);
    $$('.cph-vwrap', home).forEach(function (w) {
      var v = $('video', w), b = $('.cph-play', w); if (!v || !b) return;
      b.addEventListener('click', function () { if (home.closest('.cph-editing')) return; v.controls = true; b.hidden = true; var p = v.play(); if (p && p.catch) p.catch(function () { b.hidden = false; }); });
      v.addEventListener('play', function () { b.hidden = true; v.controls = true; });
    });
    home.addEventListener('click', function (e) {
      var a = e.target.closest('[data-cph-jump]');
      if (a && !home.closest('.cph-editing')) { var t = $('[data-cph-block="' + a.getAttribute('data-cph-jump') + '"]', home); if (t) { e.preventDefault(); t.scrollIntoView({ behavior: RM ? 'auto' : 'smooth', block: 'start' }); } return; }
      var add = e.target.closest('[data-cph-add]'); if (!add) return;
      e.preventDefault(); if (home.classList.contains('cph-preview')) return;
      // CP1's own Add files (its button on All documents, else on Photos); with no files yet, the first folder's screen
      var cd = $('.wps-view[data-v="docs"] .cd-add') || $('.wps-view[data-v="photos"] .cd-add');
      if (cd) { cd.click(); return; }
      var f = $('.wps-nav [data-go^="f-"]') || $('[data-go="docs"]'); if (f) f.click();
    });
  }

  /* ------------------------------------------------------------------ editing helpers */
  function makeToast(root) {
    var t = $('[data-cph-toast]', root);
    if (!t) { t = el('div', 'cph-toast'); t.setAttribute('role', 'status'); t.setAttribute('aria-live', 'polite'); t.hidden = true; root.appendChild(t); }
    return function (m, bad) { t.textContent = m; t.hidden = false; t.classList.toggle('bad', !!bad); clearTimeout(t.__t); t.__t = setTimeout(function () { t.hidden = true; }, bad ? 6500 : 1800); };
  }
  function postTo(url, csrf, fields, file, say) {
    var fd = new FormData(); fd.append('csrf', csrf);
    Object.keys(fields).forEach(function (k) { var v = fields[k]; fd.append(k, (v !== null && typeof v === 'object') ? JSON.stringify(v) : (v == null ? '' : String(v))); });
    if (file) fd.append('photo', file);
    return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json().catch(function () { return { ok: false, msg: 'The portal did not answer as expected. Reload the page and try again.' }; }); })
      .then(function (j) { if (say && !fields.quiet) say(j && j.msg ? j.msg : (j && j.ok ? 'Saved.' : 'Not saved.'), !(j && j.ok)); return j || { ok: false }; })
      .catch(function () { if (say) say('Could not reach the portal. Check the connection and try again.', true); return { ok: false }; });
  }
  // a label edited in place: Enter (or leaving it) saves, Escape puts it back; the two longer fields take new lines
  function editInPlace(node, multi, save, max) {
    if (node.classList.contains('cph-now')) return;
    var was = node.textContent, ph = node.querySelector('.cph-ph');
    if (ph) node.textContent = '';
    node.classList.add('cph-now');
    node.setAttribute('contenteditable', 'plaintext-only');
    if (node.contentEditable !== 'plaintext-only') node.setAttribute('contenteditable', 'true');
    node.focus();
    try { var r = document.createRange(); r.selectNodeContents(node); var s = window.getSelection(); s.removeAllRanges(); s.addRange(r); } catch (x) {}
    var finished = false;
    function end(keep) {
      if (finished) return; finished = true;
      node.removeEventListener('keydown', kd); node.removeEventListener('blur', bl); node.removeEventListener('input', lim);
      node.removeAttribute('contenteditable'); node.classList.remove('cph-now');
      var v = ((multi ? node.innerText : node.textContent) || '').replace(/ /g, ' ').replace(/\r/g, '').replace(/\n{3,}/g, '\n\n').trim();
      if (!keep || v === (ph ? '' : was).trim()) { node.textContent = was; if (ph) { node.textContent = ''; node.appendChild(ph); } return; }
      save(v, function () { node.textContent = was; });
    }
    function kd(e) {
      if (e.key === 'Escape') { e.preventDefault(); end(false); node.blur(); return; }
      if (e.key === 'Enter' && (!multi || e.metaKey || e.ctrlKey)) { e.preventDefault(); end(true); node.blur(); }
    }
    function bl() { end(true); }
    function lim() {   // a stop name stops at 30 characters while typing
      if (!max || node.textContent.length <= max) return;
      node.textContent = node.textContent.slice(0, max);
      try { var r2 = document.createRange(); r2.selectNodeContents(node); r2.collapse(false); var s2 = window.getSelection(); s2.removeAllRanges(); s2.addRange(r2); } catch (x) {}
    }
    node.addEventListener('keydown', kd); node.addEventListener('blur', bl); node.addEventListener('input', lim);
  }
  // drag one row of a list (pointer), dropping it where the pointer is; keyboard: arrow keys
  function dragRow(item, e, rowsOf, host, after, horizontal) {
    var r = item.getBoundingClientRect(), ox = e.clientX - r.left, oy = e.clientY - r.top;
    var ph = el('div', 'cph-dropph'); ph.style.height = r.height + 'px'; if (horizontal) { ph.style.width = r.width + 'px'; ph.style.display = 'inline-block'; }
    item.parentNode.insertBefore(ph, item);
    item.classList.add('cph-dragging'); item.style.width = r.width + 'px'; item.style.left = r.left + 'px'; item.style.top = r.top + 'px';
    function mv(ev) {
      item.style.left = (ev.clientX - ox) + 'px'; item.style.top = (ev.clientY - oy) + 'px';
      var best = null, bd = 1e9, before = true;
      rowsOf().forEach(function (b) {
        if (b === item) return; var q = b.getBoundingClientRect();
        var cx = q.left + q.width / 2, cy = q.top + q.height / 2;
        var d = horizontal ? Math.hypot(ev.clientX - cx, (ev.clientY - cy) * 2) : Math.abs(ev.clientY - cy);
        if (d < bd) { bd = d; best = b; before = horizontal ? (ev.clientY < q.top || (ev.clientY <= q.bottom && ev.clientX < cx)) : ev.clientY < cy; }
      });
      if (best) best.parentNode.insertBefore(ph, before ? best : best.nextSibling);
      if (ev.clientY < 60) window.scrollBy(0, -18); else if (ev.clientY > window.innerHeight - 60) window.scrollBy(0, 18);
    }
    function up() {
      document.removeEventListener('pointermove', mv); document.removeEventListener('pointerup', up); document.removeEventListener('pointercancel', up);
      ph.parentNode.insertBefore(item, ph); ph.remove();
      item.classList.remove('cph-dragging'); item.style.width = item.style.left = item.style.top = '';
      after();
    }
    document.addEventListener('pointermove', mv); document.addEventListener('pointerup', up); document.addEventListener('pointercancel', up);
  }
  function keyMove(item, e, rowsOf, after) {
    if (['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'].indexOf(e.key) < 0) return false;
    e.preventDefault();
    var rows = rowsOf(), i = rows.indexOf(item), up = e.key === 'ArrowUp' || e.key === 'ArrowLeft';
    var j = up ? i - 1 : i + 1; if (j < 0 || j >= rows.length) return true;
    var other = rows[j]; other.parentNode.insertBefore(item, up ? other : other.nextSibling);
    after(); return true;
  }
  function modal(title, intro, body, foot) {
    var m = el('div', 'cph-modal'); m.setAttribute('role', 'dialog'); m.setAttribute('aria-modal', 'true');
    var c = el('div', 'cph-mcard', '<button type="button" class="cph-mx" aria-label="Close">&times;</button><h2>' + esc(title) + '</h2>' + (intro ? '<p class="cph-mi">' + esc(intro) + '</p>' : ''));
    m.appendChild(c); if (body) c.appendChild(body); if (foot) c.appendChild(foot);
    function close() { m.remove(); document.removeEventListener('keydown', kd); }
    function kd(e) { if (e.key === 'Escape') close(); }
    m.addEventListener('click', function (e) { if (e.target === m || e.target.closest('.cph-mx')) close(); });
    document.addEventListener('keydown', kd);
    document.body.appendChild(m);
    var f = c.querySelector('.on, button:not(.cph-mx), input'); if (f) f.focus();
    return close;
  }

  /* ------------------------------------------------------------------ 2. the Client page tab (Way A) */
  function editor(root) {
    var slug = root.getAttribute('data-cph-slug'), csrf = root.getAttribute('data-cph-csrf'), who = root.getAttribute('data-cph-who') || 'the client';
    var frame = $('[data-cph-frame]', root), banner = $('[data-cph-banner]', root), toggle = $('[data-cph-toggle]', root);
    var say = makeToast(root), editing = false, lastHtml = null, closeM = null;
    function home() { return $('[data-cph-home]', frame); }
    function data() { try { return JSON.parse($('[data-cph-data]', frame).textContent) || {}; } catch (e) { return {}; } }
    function unpair(h) { $$('.cph-two', h).forEach(function (w) { while (w.firstChild) w.parentNode.insertBefore(w.firstChild, w); w.remove(); }); }
    function swap(html, keepFocus) {
      var t = el('div'); t.innerHTML = html; var n = t.querySelector('[data-cph-home]'); if (!n) return;
      lastHtml = html; n.classList.add('cph-still');
      var old = home(); old.parentNode.replaceChild(n, old);
      if (editing) unpair(n);
      wireHome(n, true);
      if (keepFocus) { var g = $('[data-cph-block="' + keepFocus + '"] [data-cph-grip]', n); if (g) g.focus(); }
    }
    function post(fields, keepFocus) {
      fields.job = slug;
      return postTo('cph_api.php', csrf, fields, null, say).then(function (j) { if (j && j.html) swap(j.html, keepFocus); return j; });
    }
    function setEditing(on) {
      editing = on; root.classList.toggle('cph-editing', on); if (banner) banner.hidden = !on;
      if (toggle) { toggle.textContent = on ? 'Done editing' : 'Edit this page'; toggle.setAttribute('aria-pressed', on ? 'true' : 'false'); }
      if (closeM) { closeM(); closeM = null; }
      if (on) { unpair(home()); return; }
      if (lastHtml) swap(lastHtml);                    // the page as the client sees it, as drawn after the last change
      else post({ act: 'render', quiet: 1 });          // nothing changed: draw it again to put the side-by-side pairs back
    }
    if (toggle) toggle.addEventListener('click', function () { setEditing(!editing); });
    function blocks() { return $$('[data-cph-block]', home()); }
    function saveLayout(focusKey) {
      var bs = blocks();
      post({ act: 'layout', order: bs.map(function (b) { return b.getAttribute('data-cph-block'); }), hidden: bs.filter(function (b) { return b.classList.contains('cph-off'); }).map(function (b) { return b.getAttribute('data-cph-block'); }) }, focusKey);
    }
    frame.addEventListener('click', function (e) {
      if (!editing) { if (e.target.closest('[data-go], [data-cph-add]')) e.preventDefault(); return; }
      var ed = e.target.closest('[data-cph-ed]');
      if (ed) {
        e.preventDefault(); e.stopPropagation();
        var field = ed.getAttribute('data-cph-ed');
        editInPlace(ed, field === 'line' || field === 'vc', function (v, undo) { post({ act: 'label', field: field, value: v }).then(function (j) { if (!j.ok) undo(); }); }, /^stop:/.test(field) ? 30 : 0);
        return;
      }
      var sw = e.target.closest('[data-cph-sw]');
      if (sw) { e.preventDefault(); var b = sw.closest('[data-cph-block]'); b.classList.toggle('cph-off'); saveLayout(); return; }
      var pk = e.target.closest('[data-cph-pick]');
      if (pk) { e.preventDefault(); pick(pk.getAttribute('data-cph-pick')); return; }
      if (e.target.closest('a[href], button, video')) e.preventDefault();   // while editing, nothing on the page navigates or plays
    }, true);
    frame.addEventListener('pointerdown', function (e) {
      var g = e.target.closest('[data-cph-grip]'); if (!g || !editing || e.button > 0) return;
      e.preventDefault(); var b = g.closest('[data-cph-block]');
      dragRow(b, e, blocks, home(), function () { saveLayout(b.getAttribute('data-cph-block')); }, false);
    });
    frame.addEventListener('keydown', function (e) {
      var g = e.target.closest('[data-cph-grip]'); if (!g || !editing) return;
      var b = g.closest('[data-cph-block]');
      keyMove(b, e, blocks, function () { saveLayout(b.getAttribute('data-cph-block')); });
    });

    function pick(kind) {
      var d = data(), body, close;
      if (kind === 'hero') {
        body = el('div', 'cph-pgrid');
        var none = el('button', d.hero ? '' : 'on', '<span class="cph-pnone">The ' + esc(d.brand === 'pools' ? 'Wallaby Pools' : 'Wallaby Homes') + ' photo</span>Use the brand photo'); none.type = 'button';
        none.addEventListener('click', function () { close(); post({ act: 'hero', file: '' }); }); body.appendChild(none);
        (d.photos || []).forEach(function (p) {
          var b = el('button', p.file === d.hero ? 'on' : '', '<img src="' + esc(p.url) + '" alt="" loading="lazy"><span>' + esc(p.label) + '</span>'); b.type = 'button';
          b.addEventListener('click', function () { close(); post({ act: 'hero', file: p.file }); }); body.appendChild(b);
        });
        close = closeM = modal('Change the photo', (d.photos || []).length ? 'Pick one of this job\'s photos for the top of ' + who + '\'s page. Only photos ' + who + ' can already see are listed.' : 'This job has no photos ' + who + ' can see yet. Add some under Documents, then pick one here.', body);
      } else if (kind === 'video') {
        body = el('div', 'cph-plist');
        var nv = el('button', d.video ? '' : 'on', '<span class="cph-dot"></span><span>No video<small>The video card stays off the page.</small></span>'); nv.type = 'button';
        nv.addEventListener('click', function () { close(); post({ act: 'video', file: '' }); }); body.appendChild(nv);
        (d.videos || []).forEach(function (v) {
          var b = el('button', v.file === d.video ? 'on' : '', '<span class="cph-dot"></span><span>' + esc(v.label) + '<small>' + esc(v.folder + (v.date ? ' · ' + v.date : '')) + '</small></span>'); b.type = 'button';
          b.addEventListener('click', function () { close(); post({ act: 'video', file: v.file }); }); body.appendChild(b);
        });
        close = closeM = modal('Pick a video', 'A crane day, a time-lapse: one video ' + who + ' can play and save. Only videos in folders ' + who + ' can see are listed.', body);
      } else if (kind === 'countdown') {
        body = el('div', 'cph-plist');
        // CP2a.3: "Picked for you" is the task called like the job's last stop name or the countdown words (Swim day, Your
        // keys), on the road or not; with none, the office's own last date. cph_countdown has the rule.
        var nm = (d.cd_names || []).map(esc), g = nm.join(' or ');
        var auto = el('button', d.cd ? '' : 'on', '<span class="cph-dot"></span><span>' + (nm.length ? 'Picked for you: the ' + nm[0] + ' task' : 'Picked for you: the last date on your own Schedule')
          + '<small>' + (nm.length ? 'The task called ' + g + ' in this job\'s Schedule, on the road or not. It follows that task\'s date when the Schedule changes, and until it has a date the page says Dates to come. With no task called ' + g + ', it is the last date on your own Schedule (a trade partner\'s row only when nothing else has a date).'
                           : 'It follows the Schedule\'s dates when they change (a trade partner\'s row only when nothing else has a date).') + '</small></span>'); auto.type = 'button';
        auto.addEventListener('click', function () { close(); post({ act: 'countdown', task: '' }); }); body.appendChild(auto);
        // a finished task, or one whose day has already gone (Chicago time), is not something to count down to; the current pick always shows
        var dated = (d.tasks || []).filter(function (t) { return t.date && t.id && ((t.status !== 'done' && !(d.today && t.date < d.today)) || t.id === d.cd); });
        dated.sort(function (a, b) { return (b.ms - a.ms) || (a.date < b.date ? -1 : a.date > b.date ? 1 : 0); });
        dated.forEach(function (t) {
          var b = el('button', t.id === d.cd ? 'on' : '', '<span class="cph-dot"></span><span>' + esc(t.title) + '<small>' + esc((t.ms ? 'Milestone · ' : '') + t.when) + '</small></span>'); b.type = 'button';
          b.addEventListener('click', function () {
            close();
            post({ act: 'countdown', task: t.id }).then(function (j) {   // then the words, right there, ready to change to match
              var w = j && j.ok ? $('[data-cph-ed="cd"]', home()) : null; if (!w) return;
              w.scrollIntoView({ block: 'center' });
              editInPlace(w, false, function (v, undo) { post({ act: 'label', field: 'cd', value: v }).then(function (j2) { if (!j2.ok) undo(); }); });
            });
          }); body.appendChild(b);
        });
        close = closeM = modal('The countdown counts to', dated.length ? 'Pick the day the big number counts down to. Milestones first. Finished tasks and days already gone are not listed. After you pick, the words under the number open so you can change them to match.' : 'Nothing still to come on this job\'s Schedule has a date yet. Leave it on Picked for you: the page says "Dates to come" until there is a date.', body);
      } else if (kind === 'stops') {
        var tasks = (d.tasks || []).filter(function (t) { return t.id; }), max = d.max || 10;
        body = el('div');
        if (!tasks.length) { body.innerHTML = '<p class="cph-mi">This job\'s Schedule has no tasks yet. Add them under Schedule, then pick the stops here.</p>'; close = closeM = modal('Choose the stops', '', body); return; }
        var photos = d.photos || [];
        var opts = '<option value="">No photo</option>' + photos.map(function (p) { return '<option value="' + esc(p.file) + '">' + esc(p.label) + '</option>'; }).join('');
        var tb = el('table', 'cph-stops', '<thead><tr><th>Stop</th><th>Schedule task</th><th>Name ' + esc(who) + ' sees</th><th>Photo bubble</th></tr></thead><tbody></tbody>');
        tasks.forEach(function (t) {
          var tr = el('tr', t.stop ? '' : 'cph-no', '<td><input type="checkbox" aria-label="Make ' + esc(t.title) + ' a stop"' + (t.stop ? ' checked' : '') + '></td><td><span class="cph-st">' + esc(t.title) + '</span><small>' + esc((t.ms ? 'Milestone' : '') + (t.ms && t.when ? ' · ' : '') + (t.when || 'No date')) + '</small></td><td><input type="text" maxlength="30" aria-label="Name for ' + esc(t.title) + '" value="' + esc(t.label) + '"></td><td><select aria-label="Photo for ' + esc(t.title) + '">' + opts + '</select></td>');
          tr.setAttribute('data-cph-id', t.id); $('select', tr).value = t.photo || '';
          tb.tBodies[0].appendChild(tr);
        });
        body.appendChild(tb);
        var foot = el('div', 'cph-mfoot', '<span class="cph-mcount"></span><span style="display:flex;gap:10px;flex-wrap:wrap"><button type="button" class="cph-btn cph-ghost" data-cph-auto2>Use the automatic stops</button><button type="button" class="cph-btn" data-cph-save>Save the stops</button></span>');
        function count() { var n = $$('input[type=checkbox]:checked', tb).length; $('.cph-mcount', foot).textContent = n + ' of up to ' + max + ' stops' + (n > max ? '. Untick ' + (n - max) + ' to save.' : ''); $('[data-cph-save]', foot).disabled = n > max; $$('tr', tb.tBodies[0]).forEach(function (tr) { tr.classList.toggle('cph-no', !$('input[type=checkbox]', tr).checked); }); }
        tb.addEventListener('change', count); count();
        $('[data-cph-auto2]', foot).addEventListener('click', function () { close(); post({ act: 'stops', reset: 1 }); });
        $('[data-cph-save]', foot).addEventListener('click', function () {
          var list = $$('tr', tb.tBodies[0]).filter(function (tr) { return $('input[type=checkbox]', tr).checked; }).map(function (tr) { return { task_id: tr.getAttribute('data-cph-id'), label: $('input[type=text]', tr).value, photo: $('select', tr).value }; });
          close(); post({ act: 'stops', stops: list });
        });
        close = closeM = modal('Choose the stops', 'Tick the Schedule tasks that are stops on ' + who + '\'s road (3 to 10 reads best), give each the name ' + who + ' sees, and add a photo bubble if you like. They go on the road in date order, 30 characters a name at most.', body, foot);
      }
    }
  }

  /* ------------------------------------------------------------------ 3. Setup > Client portal (Way C) */
  function setup(root) {
    var csrf = root.getAttribute('data-cph-csrf'), say = makeToast(root);
    function card(brand) { return $('[data-cph-brand="' + brand + '"]', root); }
    function post(brand, fields, file, after) {
      fields.brand = brand;
      return postTo('cph_api.php', csrf, fields, file, say).then(function (j) {
        if (j && j.html) { var t = el('div'); t.innerHTML = j.html; var n = t.firstElementChild, old = card(brand); if (n && old) old.parentNode.replaceChild(n, old); if (after) after(n); }
        return j;
      });
    }
    function names(c) { return $$('[data-cph-bstop]', c).map(function (x) { return x.textContent.trim(); }); }
    function rows(c) { return $$('.cph-brow', c); }
    function saveLayout(c, focusKey) {
      var rs = rows(c);
      post(c.getAttribute('data-cph-brand'), { act: 'b_layout', order: rs.map(function (r) { return r.getAttribute('data-cph-k'); }), hidden: rs.filter(function (r) { return r.classList.contains('cph-off'); }).map(function (r) { return r.getAttribute('data-cph-k'); }) }, null,
        function (n) { if (focusKey) { var g = $('.cph-brow[data-cph-k="' + focusKey + '"] [data-cph-bgrip]', n); if (g) g.focus(); } });
    }
    function saveStops(c, list, then) { return post(c.getAttribute('data-cph-brand'), { act: 'b_stops', names: list }, null, then); }
    root.addEventListener('click', function (e) {
      var c = e.target.closest('[data-cph-brand]'); if (!c) return;
      var brand = c.getAttribute('data-cph-brand'), t;
      if ((t = e.target.closest('[data-cph-bed]'))) { e.preventDefault(); var f = t.getAttribute('data-cph-bed'); editInPlace(t, false, function (v, undo) { post(brand, { act: 'b_label', field: f, value: v }).then(function (j) { if (!j.ok) undo(); }); }); return; }
      if ((t = e.target.closest('[data-cph-bstop]'))) { e.preventDefault(); var i = +t.getAttribute('data-cph-bstop'); editInPlace(t, false, function (v, undo) { var l = names(c); l[i] = v; saveStops(c, l).then(function (j) { if (!j.ok) undo(); }); }, 30); return; }
      if ((t = e.target.closest('[data-cph-bstop-x]'))) { e.preventDefault(); var l = names(c); l.splice(+t.getAttribute('data-cph-bstop-x'), 1); saveStops(c, l); return; }
      if ((t = e.target.closest('[data-cph-bstop-add]'))) { e.preventDefault(); var l2 = names(c); l2.push('New stop'); saveStops(c, l2, function (n) { var all = $$('[data-cph-bstop]', n), last = all[all.length - 1]; if (last) last.click(); }); return; }
      if ((t = e.target.closest('[data-cph-bsw]'))) { e.preventDefault(); t.closest('.cph-brow').classList.toggle('cph-off'); saveLayout(c); return; }
      if ((t = e.target.closest('[data-cph-bhero-reset]'))) { e.preventDefault(); post(brand, { act: 'b_hero_reset' }); return; }
    });
    root.addEventListener('change', function (e) {
      var inp = e.target.closest('[data-cph-bhero]'); if (!inp || !inp.files || !inp.files[0]) return;
      var c = inp.closest('[data-cph-brand]'), f = inp.files[0];
      if (!/^image\//.test(f.type)) { say('That is not a photo. Pick a JPG, PNG or WebP picture.', true); inp.value = ''; return; }
      if (f.size > 15 * 1048576) { say('That photo is over 15 MB. Pick a smaller one.', true); inp.value = ''; return; }
      say('Uploading the photo...');
      post(c.getAttribute('data-cph-brand'), { act: 'b_hero' }, f);
    });
    root.addEventListener('pointerdown', function (e) {
      var g = e.target.closest('[data-cph-bgrip], [data-cph-cgrip]'); if (!g || e.button > 0) return;
      e.preventDefault(); var c = g.closest('[data-cph-brand]');
      if (g.hasAttribute('data-cph-bgrip')) { var r = g.closest('.cph-brow'); dragRow(r, e, function () { return rows(c); }, null, function () { saveLayout(c, r.getAttribute('data-cph-k')); }, false); }
      else { var ch = g.closest('.cph-chip'); dragRow(ch, e, function () { return $$('.cph-chip', c); }, null, function () { saveStops(c, names(c)); }, true); }
    });
    root.addEventListener('keydown', function (e) {
      var g = e.target.closest('[data-cph-bgrip], [data-cph-cgrip]'); if (!g) return;
      var c = g.closest('[data-cph-brand]');
      if (g.hasAttribute('data-cph-bgrip')) { var r = g.closest('.cph-brow'); keyMove(r, e, function () { return rows(c); }, function () { saveLayout(c, r.getAttribute('data-cph-k')); }); }
      else { var ch = g.closest('.cph-chip'); keyMove(ch, e, function () { return $$('.cph-chip', c); }, function () { saveStops(c, names(c)); }); }
    });
  }

  function start() {
    $$('[data-cph-home]').forEach(function (h) { wireHome(h, false); });
    $$('[data-cph-editor]').forEach(editor);
    $$('[data-cph-setup]').forEach(setup);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
