<?php
/* ==========================================================================
   contract_extras.php  -  pack v3.7, 2026-09-30
   --------------------------------------------------------------------------
   "Added after the quote was signed." A build contract takes its price and its
   Exhibit C line items from the signed quote. When the client agrees to
   something more after signing (Sample Rd: flag pavers over the deck, offered
   in the Building proposal but never put on the quote), it goes here instead of
   unlocking the quote and asking for a second signature:

     - each line (what, price) is listed on Exhibit C under the quote's lines,
       marked "Added after the quote was signed";
     - the contract price becomes the quote total plus the lines;
     - the draw amounts on the form follow the new price as you type.

   Stored on the contract's saved values as EXTRAS (JSON). The quote itself is
   never touched, and its fingerprint (the staleness check) is unchanged.
   Contracts typed by hand ("this job has no portal quote") ignore it: their
   price is whatever you typed.

   contract_ui.php calls these through function_exists() guards, so deleting
   this file puts the Contracts tab back exactly as it was.

   Update CX6 (8 Oct 2026): "Corrections to the signed quote." A line on the
   signed quote that was wrong (Sample Rd: the retaining wall was 72 ft, not
   38; the deck 352 sq ft, not 260) is corrected here: pick the line, type the
   corrected words and the price change, plus or minus. Exhibit C prints the
   corrected words marked Corrected, with what the signed quote said, and the
   contract price becomes the quote plus the corrections plus the additions.
   The quote itself is never touched. Stored as FIXES (cx6_fix_rows() in
   cx_terms.php reads them).
   ========================================================================== */

if (!function_exists('ce_rows')) {

/* The saved lines, cleaned: label text, positive price, at most 20. */
function ce_rows($vals){
  $raw = $vals['EXTRAS'] ?? '';
  $list = is_array($raw) ? $raw : json_decode((string)$raw, true);
  if (!is_array($list)) return [];
  $out = [];
  foreach ($list as $r) {
    if (!is_array($r)) continue;
    $label = trim(preg_replace('/\s+/u', ' ', (string)($r['label'] ?? '')));
    $label = function_exists('mb_substr') ? mb_substr($label, 0, 200) : substr($label, 0, 200);
    $ps = (string)($r['price'] ?? '');
    // additions only: a minus sign (a credit) counts as nothing here; credits go on a change order
    $price = strpos($ps, '-') !== false ? 0.0 : round((float)preg_replace('/[^0-9.]/', '', $ps), 2);
    if ($label === '' && $price <= 0) continue;          // an empty row the owner never filled in
    if ($label === '') $label = 'Additional work';
    $out[] = ['label' => $label, 'price' => $price];
    if (count($out) >= 20) break;
  }
  return $out;
}

function ce_sum($vals){
  $t = 0.0; foreach (ce_rows($vals) as $r) $t += $r['price'];
  return round($t, 2);
}

/* The signed quote's total, or null when this job's price does not come from a signed quote. */
function ce_quote_total($job, $vals){
  if (($vals['NO_QUOTE'] ?? '') === '1') return null;
  $q = $job['quote'] ?? null;
  if (!is_array($q) || ($q['status'] ?? '') !== 'approved' || empty($q['approval'])) return null;
  return (float)($q['approval']['total'] ?? 0);
}

/* Read the lines off the form (the hidden f_EXTRAS field). */
function ce_collect(&$out){
  if (isset($_POST['f_FIXES']) && function_exists('cx6_fix_rows')) {   // CX6: corrections to the signed quote
    $jf = json_decode((string)$_POST['f_FIXES'], true);
    $out['FIXES'] = json_encode(cx6_fix_rows(['FIXES' => is_array($jf) ? $jf : []]), JSON_UNESCAPED_UNICODE);
  }
  if (!isset($_POST['f_EXTRAS'])) return;
  $j = json_decode((string)$_POST['f_EXTRAS'], true);
  $out['EXTRAS'] = json_encode(ce_rows(['EXTRAS' => is_array($j) ? $j : []]));
}
// CX6: the price change of the corrections, 0 when there are none (or cx_terms.php is not loaded)
function ce_fix_sum($vals){ return function_exists('cx6_fix_sum') ? cx6_fix_sum($vals) : 0.0; }

/* The contract price: quote total + the lines. Applied on the form, on save, on preview and on generate, so
   the price can never drift from the signed quote plus what is written here. */
function ce_fee_apply($job, $vals){
  $qt = ce_quote_total($job, $vals);
  if ($qt === null) return $vals;
  $rows = ce_rows($vals);
  $vals['EXTRAS'] = json_encode($rows);
  $vals['FEE'] = contract_money(round($qt + ce_sum($vals) + ce_fix_sum($vals), 2));   // CX6: and the corrections
  return $vals;
}

/* Exhibit C: the quote's own lines, then the added lines, then the new total. */
function ce_proposal_apply($job, $vals){
  $qt = ce_quote_total($job, $vals);
  if ($qt === null) return $vals;
  $rows = ce_rows($vals);
  $fixes = function_exists('cx6_fix_rows') ? cx6_fix_rows($vals) : [];   // CX6
  if (!$rows && !$fixes) return $vals;
  $prop = json_decode((string)($vals['PROPOSAL'] ?? ''), true);
  if (!is_array($prop) || !$prop) $prop = function_exists('contract_proposal_rows') ? contract_proposal_rows($job) : [];
  if (!$prop) return $vals;
  $out = [];
  foreach ($prop as $r) {
    if (!empty($r['total'])) {
      // the quote's total stays on the page as a line, no longer the bottom line
      $lab = (string)($r['label'] ?? '');
      $lab = preg_replace('/^Total,/', 'Quote total,', $lab);
      $out[] = ['label' => $lab, 'price' => (float)($r['price'] ?? 0)];
      continue;
    }
    $out[] = $r;
  }
  if ($fixes) {   // CX6: what the corrections say, against the line as the client signed it
    $names = []; foreach ((function_exists('cx6_quote_lines') ? cx6_quote_lines($job) : []) as $l) $names[$l['ref']] = $l['label'];
    foreach ($fixes as $f) {
      $was = $names[$f['ref']] ?? '';
      $now = $f['label'] !== '' ? $f['label'] : $was;
      $out[] = ['label' => 'Corrected after the quote was signed: ' . $now . ($was !== '' && $was !== $now ? ' (the signed quote said: ' . $was . ')' : ''), 'price' => $f['delta']];
    }
  }
  foreach ($rows as $r) $out[] = ['label' => 'Added after the quote was signed: ' . $r['label'], 'price' => $r['price']];
  $out[] = ['label' => $fixes ? 'Contract price, the quote with the corrections' . ($rows ? ' and additions' : '') . ' above' : 'Contract price, the quote plus the additions above', 'price' => round($qt + ce_sum($vals) + ce_fix_sum($vals), 2), 'total' => true];
  $vals['PROPOSAL'] = json_encode($out);
  return $vals;
}

/* The box on the Contracts form, under "Scope from the signed quote". CX6: corrections first, then the additions,
   one running total under both. */
function ce_editor($job, $vals, $def){
  if (empty($def['needs_quote'])) return;
  $qt = ce_quote_total($job, $vals);
  if ($qt === null) return;   // no signed quote yet, or the price is typed by hand
  $rows = ce_rows($vals);
  // CX6: corrections only where Exhibit C is built from the quote (the pool agreement), which marks them line by line
  $fixes = (function_exists('cx6_fix_rows') && function_exists('cx5_scope_slot') && cx5_scope_slot((string)($def['id'] ?? ''))) ? cx6_fix_rows($vals) : null;
  $qlines = function_exists('cx6_quote_lines') ? cx6_quote_lines($job) : [];
  $e = function($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
  $box = 'margin-top:14px;border:1px solid #e0d8c8;border-radius:12px;padding:14px 16px;background:#fbf9f4';
  if ($fixes !== null) {
    echo '<div id="cfBox" style="' . $box . '">'
       . '<div style="font-size:14px;font-weight:600;color:#1b2a22">Corrections to the signed quote</div>'
       . '<div class="muted" style="font-size:13px;line-height:1.45;margin:2px 0 10px">A line on the signed quote that was wrong. Pick the line, type it the way it should read, and the price change (a minus for less). Exhibit C prints the corrected words, marked Corrected, with what the signed quote said, and the contract price follows. The quote itself stays as it was signed. Say in the Recitals that the quote was corrected.</div>'
       . '<input type="hidden" name="f_FIXES" id="f_FIXES" value="' . $e(json_encode($fixes, JSON_UNESCAPED_UNICODE)) . '">'
       . '<div id="cfRows"></div>'
       . '<button type="button" class="ghost small" id="cfAdd" style="margin-top:8px">+ Add a correction</button>'
       . '</div>';
  }
  echo '<div id="ceBox" style="' . $box . '">'
     . '<div style="font-size:14px;font-weight:600;color:#1b2a22">Added after the quote was signed</div>'
     . '<div class="muted" style="font-size:13px;line-height:1.45;margin:2px 0 10px">Anything the client agreed to after signing the quote. Each line goes on Exhibit C under the quote and is added to the contract price, and the payment amounts below follow it. Say in the Recitals how it was agreed.</div>'
     . '<input type="hidden" name="f_EXTRAS" id="f_EXTRAS" value="' . $e(json_encode($rows)) . '">'
     . '<div id="ceRows"></div>'
     . '<div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-top:8px"><button type="button" class="ghost small" id="ceAdd">+ Add a line</button><span id="ceTot" style="font-size:14px;color:#23271f"></span></div>'
     . '</div>';
  ?>
<script>
(function(){
  var QT = <?= json_encode(round($qt, 2)) ?>, QL = <?= json_encode($qlines, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var hid = document.getElementById('f_EXTRAS'), box = document.getElementById('ceRows'), tot = document.getElementById('ceTot');
  if (!hid || !box) return;
  var fhid = document.getElementById('f_FIXES'), fbox = document.getElementById('cfRows');
  var rows = []; try { rows = JSON.parse(hid.value || '[]') || []; } catch (e) { rows = []; }
  rows = rows.map(function(r){ return {label: String(r.label || ''), price: r.price ? String(r.price) : ''}; });
  var fixes = []; if (fhid) { try { fixes = JSON.parse(fhid.value || '[]') || []; } catch (e) { fixes = []; } }
  fixes = fixes.map(function(f){ return {ref: String(f.ref || ''), label: String(f.label || ''), desc: String(f.desc || ''), delta: f.delta ? String(f.delta) : ''}; });
  var byRef = {}; QL.forEach(function(l){ byRef[l.ref] = l; });
  var inp = 'padding:9px 11px;border:1px solid #e0d8c8;border-radius:8px;font:inherit;font-size:14px;min-width:0;width:100%;box-sizing:border-box';
  function esc(s){ return String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;'); }
  function num(v){ if (String(v).indexOf('-') > -1) return 0; var n = parseFloat(String(v).replace(/[^0-9.]/g,'')); return isNaN(n) ? 0 : n; }
  function snum(v){ var s = String(v == null ? '' : v).replace(/[−–]/g, '-'), n = parseFloat(s.replace(/[^0-9.]/g,'')); if (isNaN(n)) return 0; return Math.round((/-|^\(.*\)$/.test(s.trim()) ? -n : n) * 100) / 100; }
  function money(n){ var c = Math.round(n * 100) / 100; return '$' + Math.abs(c).toLocaleString('en-US', {minimumFractionDigits: (c % 1) ? 2 : 0, maximumFractionDigits: 2}); }
  function smoney(n){ return (n < 0 ? '-' : '+') + money(n); }
  function sum(){ var t = 0; rows.forEach(function(r){ t += num(r.price); }); return Math.round(t * 100) / 100; }
  function fsum(){ var t = 0, seen = {}; fixes.forEach(function(f){ if (f.ref && !seen[f.ref]) { seen[f.ref] = 1; t += snum(f.delta); } }); return Math.round(t * 100) / 100; }   // one correction per line, as saved
  function sync(){
    hid.value = JSON.stringify(rows.filter(function(r){ return r.label.trim() !== '' || num(r.price) > 0; }).map(function(r){ return {label: r.label.trim(), price: num(r.price)}; }));
    if (fhid) fhid.value = JSON.stringify(fixes.filter(function(f){ return f.ref; }).map(function(f){ return {ref: f.ref, label: f.label.trim(), desc: f.desc.trim(), delta: snum(f.delta)}; }));
    var s = sum(), fs = fsum(), t = Math.round((QT + s + fs) * 100) / 100;
    var neg = rows.some(function(r){ return String(r.price).indexOf('-') > -1; });
    var parts = ['Quote ' + money(QT)];
    if (fixes.some(function(f){ return f.ref; })) parts.push('corrections ' + smoney(fs));
    if (s > 0) parts.push('added ' + smoney(s));
    tot.innerHTML = (parts.length > 1 ? parts.join(' · ') + ' = <b>contract price ' + money(t) + '</b>' : 'Nothing corrected or added. The contract price is the quote, ' + money(QT) + '.')
      + (neg ? '<br><span style="color:#7c2d21">Additions only here. A price that goes down belongs in Corrections to the signed quote, or on a change order.</span>' : '');
    var fee = document.querySelector('input[name="f_FEE"]'); if (fee) fee.value = money(t);
    try { window.dispatchEvent(new CustomEvent('ce:fee', {detail: t})); } catch (e) {}
  }
  function draw(){
    box.innerHTML = rows.map(function(r, i){
      return '<div style="display:grid;grid-template-columns:1fr 140px 40px;gap:8px;margin-bottom:8px">'
        + '<input data-i="' + i + '" data-k="label" value="' + esc(r.label) + '" placeholder="What was added, for example: Flag pavers, mortar-set over the pool deck" style="' + inp + '">'
        + '<input data-i="' + i + '" data-k="price" value="' + esc(r.price) + '" placeholder="Price" inputmode="decimal" style="' + inp + ';text-align:right">'
        + '<button type="button" data-del="' + i + '" title="Remove this line" aria-label="Remove this line" style="border:1px solid #e0d8c8;background:#fff;border-radius:8px;cursor:pointer">&times;</button></div>';
    }).join('');
    if (fbox) fbox.innerHTML = fixes.map(function(f, i){
      var taken = {}; fixes.forEach(function(g, j){ if (j !== i && g.ref) taken[g.ref] = 1; });   // a line is corrected once
      var opts = '<option value="">Pick the line on the signed quote</option>' + QL.map(function(l){ var tk = taken[l.ref] && l.ref !== f.ref; return '<option value="' + esc(l.ref) + '"' + (l.ref === f.ref ? ' selected' : '') + (tk ? ' disabled' : '') + '>' + esc(l.label) + ' (' + esc(l.group) + ')' + (tk ? ', already corrected above' : '') + '</option>'; }).join('');
      var was = byRef[f.ref];
      return '<div class="cf-row" style="border:1px solid #e0d8c8;border-radius:10px;background:#fff;padding:10px;margin-bottom:8px;display:grid;gap:8px">'
        + '<div style="display:grid;grid-template-columns:1fr 40px;gap:8px"><select data-f="' + i + '" data-k="ref" aria-label="Correction ' + (i + 1) + ', the quote line" style="' + inp + '">' + opts + '</select>'
        + '<button type="button" data-fdel="' + i + '" title="Remove this correction" aria-label="Remove this correction" style="border:1px solid #e0d8c8;background:#fff;border-radius:8px;cursor:pointer;font-size:20px;line-height:1;color:#7c2d21">&times;</button></div>'
        + (was ? '<div class="muted" style="font-size:13px">The signed quote says: <b>' + esc(was.label) + '</b>' + (was.desc ? '. ' + esc(was.desc) : '') + '</div>' : '')
        + '<div style="display:grid;grid-template-columns:1fr 150px;gap:8px"><input data-f="' + i + '" data-k="label" value="' + esc(f.label) + '" placeholder="How the line should read, for example: Retaining wall, 38 ft, engineered" aria-label="Correction ' + (i + 1) + ', corrected name" style="' + inp + '">'
        + '<input data-f="' + i + '" data-k="delta" value="' + esc(f.delta) + '" placeholder="Change, e.g. -17,271" inputmode="decimal" aria-label="Correction ' + (i + 1) + ', price change" style="' + inp + ';text-align:right"></div>'
        + '<textarea data-f="' + i + '" data-k="desc" rows="2" placeholder="The corrected description" aria-label="Correction ' + (i + 1) + ', corrected description" style="' + inp + ';resize:vertical">' + esc(f.desc) + '</textarea></div>';
    }).join('');
    var cfa = document.getElementById('cfAdd'); if (cfa) cfa.style.display = fixes.length >= Math.min(20, QL.length) ? 'none' : '';   // CX6: one correction per quote line, 20 at most
    sync();
  }
  box.addEventListener('input', function(e){ var t = e.target; if (t.dataset.i == null) return; rows[+t.dataset.i][t.dataset.k] = t.value; sync(); });
  box.addEventListener('click', function(e){ var b = e.target.closest('[data-del]'); if (!b) return; rows.splice(+b.dataset.del, 1); draw(); });
  document.getElementById('ceAdd').addEventListener('click', function(){ rows.push({label: '', price: ''}); draw(); var l = box.querySelectorAll('input[data-k="label"]'); if (l.length) l[l.length - 1].focus(); });
  if (fbox) {
    fbox.addEventListener('input', function(e){ var t = e.target; if (t.dataset.f == null || t.dataset.k === 'ref') return; fixes[+t.dataset.f][t.dataset.k] = t.value; sync(); });
    fbox.addEventListener('change', function(e){
      var t = e.target; if (t.dataset.f == null || t.dataset.k !== 'ref') return;
      var f = fixes[+t.dataset.f], l = byRef[t.value]; f.ref = t.value;
      if (l) { if (!f.label.trim()) f.label = l.label; if (!f.desc.trim()) f.desc = l.desc || ''; }   // start from the signed words, so only what was wrong is retyped
      draw();
    });
    fbox.addEventListener('click', function(e){ var b = e.target.closest('[data-fdel]'); if (!b) return; fixes.splice(+b.dataset.fdel, 1); draw(); });
    document.getElementById('cfAdd').addEventListener('click', function(){ fixes.push({ref: '', label: '', desc: '', delta: ''}); draw(); var s = fbox.querySelectorAll('select'); if (s.length) s[s.length - 1].focus(); });
  }
  // Enter in these boxes must not submit the contract form
  [box, fbox].forEach(function(b){ if (b) b.addEventListener('keydown', function(e){ if (e.key === 'Enter' && e.target.matches('input')) e.preventDefault(); }); });
  draw();
})();
</script>
<?php
}
}
