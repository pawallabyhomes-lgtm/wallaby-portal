/* cx_pay.js (update CX2, 2026-10-07; CX5 8 Oct: step 5 can reword a draw, and hears when the draws change; CX6 8 Oct: draws in multiples of 18) - step 4 of the contract builder, the payment schedule, design C.
 *
 * A share bar across the top, one colour per draw, and the same colour on each draw's number below it.
 * Every row puts the share and the dollars first, then the milestone words, then the move and remove
 * buttons. The form fields are the ones the page always had: f_DRAW_ROWS (JSON rows of trigger, what, pct)
 * and f_PAY_MODE (draws or full). Presets save through the page's own hidden preset form.
 */
(function () {
  'use strict';
  var D = window.CXP_DATA, box = document.getElementById('cxpay');
  if (!D || !box) return;
  var fRows = document.getElementById('f_DRAW_ROWS'), fMode = document.getElementById('f_PAY_MODE');
  if (!fRows || !fMode) return;
  var $ = function (id) { return document.getElementById(id); };
  var listEl = $('cxp-rows'), barEl = $('cxp-bar'), totEl = $('cxp-tot'), undoEl = $('cxp-undo');
  var COLORS = ['#2c6437', '#7a5a25', '#3d6b78', '#8e4f2b', '#4f7d57', '#5f6b2a', '#4a5868', '#6b4a6e'];
  var FEE = Number(D.fee) || 0;
  var R18 = !!D.r18, r18Box = document.getElementById('cxp-r18'), r18Hid = document.getElementById('cx6_r18');   // CX6: draws in multiples of 18
  var rows = [];
  try { rows = JSON.parse(fRows.value || '[]'); } catch (e) { rows = []; }
  if (!Array.isArray(rows)) rows = [];
  rows = rows.map(function (r, i) {
    r = r || {};
    return { trigger: String(r.trigger || ''), what: String(r.what || ''), pct: r.pct == null ? String((D.pcts || [])[i] || '') : String(r.pct) };
  });
  var mode = fMode.value === 'full' ? 'full' : 'draws';
  var removed = null;

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function num(v) { var n = parseFloat(String(v).replace(/[^0-9.]/g, '')); return isNaN(n) ? 0 : n; }
  function money(n) { return '$' + Math.round(n).toLocaleString('en-US'); }   // whole dollars, as the builder always showed them
  function pctText(n) { return (Math.round(n * 100) / 100) + '%'; }
  function color(i) { return COLORS[i % COLORS.length]; }
  function total() { var t = 0; rows.forEach(function (r) { t += num(r.pct); }); return t; }
  // CX6: every draw in dollars, as the agreement and the payments page will have them (cx6_draw_amounts in cx_terms.php):
  // to the nearest 18 with the tick on, else to the dollar; the last takes what is left. Null until the shares make 100%.
  function amounts() {
    var n = rows.length, sum = 0, out = [];
    if (!n || FEE <= 0 || Math.abs(total() - 100) >= 0.005) return null;
    rows.forEach(function (r, i) {
      var raw = FEE * num(r.pct) / 100, a = i < n - 1 ? (R18 ? Math.round(raw / 18) * 18 : Math.round(raw)) : Math.round((FEE - sum) * 100) / 100;
      sum += a; out.push({ raw: raw, amt: a });
    });
    return out;
  }
  function cents(n) { var c = Math.round(n * 100) / 100; return '$' + c.toLocaleString('en-US', { minimumFractionDigits: (c % 1) ? 2 : 0, maximumFractionDigits: 2 }); }
  function sync() {
    fRows.value = JSON.stringify(rows.map(function (r) { return { trigger: r.trigger, what: r.what, pct: r.pct }; }));
    fMode.value = mode;
    try { window.dispatchEvent(new CustomEvent('cxp:rows')); } catch (e) {}   // CX5: step 5 checks the words of the draw due on signing
  }

  var ICON_UP = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 15 6-6 6 6"/></svg>';
  var ICON_DN = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';
  var ICON_BIN = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16"/><path d="M10 11v6M14 11v6"/><path d="M6 7l1 12a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2l1-12"/><path d="M9 7V4h6v3"/></svg>';
  var ICON_OK = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5 10 17l9-10"/></svg>';
  var ICON_WARN = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><path d="M12 6v8"/><path d="M12 18.5v.01"/></svg>';

  /* the bar, the total and the amounts: redrawn on every keystroke without touching the inputs */
  function paint() {
    var t = total(), scale = Math.max(t, 100), segs = '', bw = barEl.clientWidth || 600;
    rows.forEach(function (r, i) {
      var p = num(r.pct); if (p <= 0) return;
      var w = p / scale * 100, px = bw * w / 100;   // the label shrinks to the number, then to nothing, as the piece gets narrow
      var label = px >= 74 ? (i + 1) + ' · ' + pctText(p) : (px >= 22 ? String(i + 1) : '');
      segs += '<span class="cxp-segm" style="width:' + w + '%;background:' + color(i) + '" title="Draw ' + (i + 1) + ', ' + pctText(p) + '">' + label + '</span>';
    });
    if (t < 100 - 0.005) segs += '<span class="cxp-segm left" style="width:' + ((100 - t) / scale * 100) + '%">' + (bw * (100 - t) / scale >= 110 ? pctText(100 - t) + ' to place' : '') + '</span>';
    barEl.innerHTML = segs;
    barEl.className = 'cxp-bar' + (t > 100.005 ? ' over' : '');
    var tone, txt;
    if (!rows.length) { tone = 'warn'; txt = ICON_WARN + 'No draws yet. Add one, or switch to Paid in full'; }
    else if (Math.abs(t - 100) < 0.005) {
      var am0 = amounts(), last = am0 ? am0[am0.length - 1].amt : 0;
      if (R18 && am0 && (last < 0 || (last !== 0 && num(rows[rows.length - 1].pct) === 0))) { tone = 'over'; txt = ICON_WARN + 'Rounded to 18, the last draw would be ' + cents(last) + '. Change the shares, or untick Round to 18'; }   // CX6: never a draw below zero, never money on a 0% draw
      else if (R18 && am0 && Math.abs(last / 18 - Math.round(last / 18)) > 1e-9) { tone = 'warn'; txt = ICON_WARN + '100% of ' + money(FEE) + ' · the price is not a multiple of 18, so the last draw is ' + cents(last); }
      else { tone = 'ok'; txt = ICON_OK + '100%' + (FEE > 0 ? ' of ' + money(FEE) : '') + (R18 && am0 ? ' · every draw a multiple of 18' : '') + ' · ready'; }
    }
    else if (t < 100) { tone = 'warn'; txt = ICON_WARN + pctText(t) + ' placed · ' + pctText(100 - t) + ' still to place'; }
    else { tone = 'over'; txt = ICON_WARN + pctText(t) + ' · ' + pctText(t - 100) + ' too much'; }
    totEl.className = 'cxp-tot ' + tone; totEl.innerHTML = txt;
    var am = amounts();
    Array.prototype.forEach.call(listEl.querySelectorAll('[data-amt]'), function (el) {
      var i = +el.getAttribute('data-amt'); el.textContent = FEE > 0 ? (am ? cents(am[i].amt) : money(FEE * num(rows[i] ? rows[i].pct : 0) / 100)) : '';
    });
    Array.prototype.forEach.call(listEl.querySelectorAll('[data-r18]'), function (el) {   // CX6: say what the rounding did
      var i = +el.getAttribute('data-r18'), a = am && am[i];
      el.textContent = (R18 && a && i < am.length - 1 && Math.abs(a.amt - a.raw) > 0.004) ? 'Rounded from ' + cents(a.raw) : (R18 && a && i === am.length - 1 && am.length > 1 ? 'What is left' : '');
      el.title = (R18 && a && i < am.length - 1) ? pctText(num(rows[i].pct)) + ' is ' + cents(a.raw) + ', rounded to ' + cents(a.amt) + ' (' + Math.round(a.amt / 18).toLocaleString('en-US') + ' × 18)' : '';
    });
    sync();
  }
  function grow(t) { if (!t.offsetWidth) return; t.style.height = 'auto'; t.style.height = (t.scrollHeight + 2) + 'px'; }
  function growAll() { Array.prototype.forEach.call(listEl.querySelectorAll('textarea'), grow); }
  function render() {
    listEl.innerHTML = rows.map(function (r, i) {
      var n = i + 1;
      return '<div class="cxp-row">' +
        '<span class="cxp-n" style="background:' + color(i) + '" aria-hidden="true">' + n + '</span>' +
        '<div class="cxp-money"><span class="cxp-pct"><input class="cdraw" inputmode="decimal" value="' + esc(String(r.pct).replace(/\s*%\s*$/, '')) + '" data-i="' + i + '" data-k="pct" aria-label="Draw ' + n + ', share in percent"><b aria-hidden="true">%</b></span>' +
        '<span class="cxp-amt" data-amt="' + i + '"></span><span class="cxp-r18n" data-r18="' + i + '"></span></div>' +
        '<div class="cxp-words"><input type="text" value="' + esc(r.trigger) + '" data-i="' + i + '" data-k="trigger" placeholder="When it is due, e.g. On signing this Agreement" aria-label="Draw ' + n + ', when it is due">' +
        '<textarea rows="1" data-i="' + i + '" data-k="what" placeholder="What must have happened" aria-label="Draw ' + n + ', what must have happened">' + esc(r.what) + '</textarea></div>' +
        '<div class="cxp-move">' +
        '<button type="button" data-up="' + i + '"' + (i === 0 ? ' disabled' : '') + ' aria-label="Move draw ' + n + ' up" title="Move up">' + ICON_UP + '</button>' +
        '<button type="button" data-dn="' + i + '"' + (i === rows.length - 1 ? ' disabled' : '') + ' aria-label="Move draw ' + n + ' down" title="Move down">' + ICON_DN + '</button>' +
        '<button type="button" class="del" data-del="' + i + '" aria-label="Remove draw ' + n + '" title="Remove">' + ICON_BIN + '</button></div></div>';
    }).join('') || '<p class="cxp-empty">No draws. Add one below, or switch to Paid in full.</p>';
    growAll();
    undoEl.innerHTML = removed ? 'Draw ' + (removed.i + 1) + ' removed. <button type="button" class="cxp-btn ghost" id="cxp-undobtn">Undo</button>' : '';
    paint();
  }
  function setMode(m) {
    mode = m === 'full' ? 'full' : 'draws';
    Array.prototype.forEach.call(box.querySelectorAll('.cxp-mode'), function (b) { b.setAttribute('aria-pressed', String(b.getAttribute('data-m') === mode)); });
    $('drawsBox').hidden = mode === 'full';
    $('fullBox').hidden = mode !== 'full';
    sync();
  }

  listEl.addEventListener('input', function (e) {
    var t = e.target, i = t.getAttribute('data-i'), k = t.getAttribute('data-k');
    if (i == null || !rows[+i]) return;
    if (k === 'what') { if (/\n/.test(t.value)) t.value = t.value.replace(/\s*\n\s*/g, ' '); grow(t); }
    rows[+i][k] = t.value;
    paint();
  });
  // Enter in a milestone box must not submit the contract form
  listEl.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target.matches('input, textarea')) e.preventDefault(); });
  listEl.addEventListener('click', function (e) {
    var b = e.target.closest('button'); if (!b || b.disabled) return;
    var focusSel = null;
    if (b.hasAttribute('data-del')) { var d = +b.getAttribute('data-del'); removed = { i: d, row: rows.splice(d, 1)[0] }; }
    else if (b.hasAttribute('data-up')) { var u = +b.getAttribute('data-up'); rows.splice(u - 1, 0, rows.splice(u, 1)[0]); removed = null; focusSel = u - 1 === 0 ? '[data-dn="0"]' : '[data-up="' + (u - 1) + '"]'; }
    else if (b.hasAttribute('data-dn')) { var w = +b.getAttribute('data-dn'); rows.splice(w + 1, 0, rows.splice(w, 1)[0]); removed = null; focusSel = w + 1 === rows.length - 1 ? '[data-up="' + (w + 1) + '"]' : '[data-dn="' + (w + 1) + '"]'; }
    else return;
    render();
    if (focusSel) { var f = listEl.querySelector(focusSel); if (f) f.focus(); }
  });
  undoEl.addEventListener('click', function (e) {
    if (!e.target.closest('#cxp-undobtn') || !removed) return;
    rows.splice(Math.min(removed.i, rows.length), 0, removed.row); removed = null; render();
  });
  $('cxp-add').addEventListener('click', function () {
    rows.push({ trigger: '', what: '', pct: '' }); removed = null; render();
    var f = listEl.querySelector('[data-k="pct"][data-i="' + (rows.length - 1) + '"]'); if (f) f.focus();
  });
  Array.prototype.forEach.call(box.querySelectorAll('.cxp-mode'), function (b) { b.addEventListener('click', function () { setMode(b.getAttribute('data-m')); }); });
  $('cxp-preset').addEventListener('change', function (e) {
    var v = e.target.value; if (v === '') return;
    if (v === '__default') { rows = (D.def || []).map(function (r) { return { trigger: r.trigger, what: r.what, pct: '' }; }); setMode('draws'); }
    else {
      var p = (D.presets || [])[+v]; if (!p) return;
      if (p.mode === 'full') { setMode('full'); return; }
      rows = (p.rows || []).map(function (r) { return { trigger: r.trigger || '', what: r.what || '', pct: r.pct || '' }; }); setMode('draws');
    }
    removed = null; render();
  });
  /* save as a preset: name it here (no pop-up), then the page's own preset form is sent */
  var saveBox = $('cxp-savebox'), saveBtn = $('cxp-save');
  saveBtn.addEventListener('click', function () {
    saveBox.hidden = !saveBox.hidden; saveBtn.setAttribute('aria-expanded', String(!saveBox.hidden));
    if (!saveBox.hidden) $('cxp-name').focus();
  });
  $('cxp-savecancel').addEventListener('click', function () { saveBox.hidden = true; saveBtn.setAttribute('aria-expanded', 'false'); });
  $('cxp-name').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); $('cxp-saveok').click(); } });
  $('cxp-saveok').addEventListener('click', function () {
    var n = $('cxp-name').value.trim(), msg = $('cxp-savemsg');
    if (!n) { msg.className = 'cxp-small err'; msg.textContent = 'Give the preset a name first.'; $('cxp-name').focus(); return; }
    var pf = document.getElementById('presetForm');
    if (!pf) { msg.className = 'cxp-small err'; msg.textContent = 'The preset form is missing from this page. Reload and try again.'; return; }
    sync();
    $('pf_name').value = n; $('pf_rows').value = fRows.value; $('pf_mode').value = mode;
    pf.submit();
  });
  // CX5: step 5's "Use this wording" rewords a draw (the one due on signing, when the shell is ordered later)
  window.addEventListener('cxp:setwhat', function (e) { var d = e.detail || {}, i = +d.i; if (!rows[i] || typeof d.what !== 'string') return; rows[i].what = d.what; removed = null; render(); });
  // v3.7: the amounts follow the lines added after the quote was signed
  window.addEventListener('ce:fee', function (e) { var n = +e.detail; if (n > 0) { FEE = n; paint(); } });

  if (r18Box) r18Box.addEventListener('change', function () { R18 = r18Box.checked; if (r18Hid) r18Hid.value = R18 ? '1' : '0'; paint(); });   // CX6

  setMode(mode);
  render();
  // the boxes fit their words once the fonts and the page width have settled, and again when the width changes
  window.addEventListener('load', growAll);
  var rt = null; window.addEventListener('resize', function () { clearTimeout(rt); rt = setTimeout(function () { growAll(); paint(); }, 120); });
  window.cxPay = { rows: function () { return rows; }, total: total, amounts: amounts };   // for tests
})();
