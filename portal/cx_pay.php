<?php
/* ==========================================================================
   cx_pay.php  -  update CX2, 2026-10-07 (CX6, 8 Oct: the "Round every draw to a multiple of 18" tick)
   --------------------------------------------------------------------------
   Step 4 of the contract builder, the payment schedule, redrawn (design C,
   Winston 7 Oct): a share bar across the top shows how the price is split,
   and every draw puts its share and its dollar amount first, next to the
   milestone words, so there is no empty middle any more.

   Only the screen changes. The form still posts f_DRAW_ROWS and f_PAY_MODE
   exactly as before, presets still save through the page's own preset form,
   and the paid-in-full box is the same. contract_ui.php calls cx_pay_render()
   through a function_exists() guard; without this file the old table shows.
   ========================================================================== */
if (!function_exists('cx_pay_render')) {

function cx_pay_render($sech, $sel, $vals, $drawF, $presets){
  $sech('4 &middot; Payment schedule', 'per job &middot; presets &middot; shares must total 100%');
  $h = function($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
  $def = [];
  foreach ((function_exists('contract_draw_rows_default') ? contract_draw_rows_default($sel) : []) as $r) $def[] = ['trigger' => (string)($r['trigger'] ?? ''), 'what' => (string)($r['what'] ?? '')];
  // Every saved preset is offered, whatever its number of draws: the count is free per job, so a 4-draw preset
  // belongs on a template that starts with 5 (before CX2 a preset only showed when the counts matched).
  if (function_exists('contract_presets_load')) $presets = contract_presets_load();
  $pre = [];
  foreach ((array)$presets as $p) if (is_array($p)) $pre[] = ['name' => (string)($p['name'] ?? ''), 'mode' => (($p['mode'] ?? '') === 'full') ? 'full' : 'draws', 'rows' => array_values(array_map(fn($r) => ['trigger' => (string)($r['trigger'] ?? ''), 'what' => (string)($r['what'] ?? ''), 'pct' => (string)($r['pct'] ?? '')], array_filter((array)($p['rows'] ?? []), 'is_array')))];
  $data = [
    'fee' => (float)preg_replace('/[^0-9.]/', '', (string)($vals['FEE'] ?? '0')),
    'def' => $def, 'presets' => $pre,
    'pcts' => [],
    'r18' => ((string)($vals['DRAW_R18'] ?? '') === '1'),   // CX6: draws in multiples of 18
  ];
  // the share of every saved draw, not only the template's: a sixth draw added on this job keeps its share on reload
  $nRows = count(function_exists('contract_json_val') ? (array)contract_json_val($vals, 'DRAW_ROWS') : []);
  for ($i = 1; $i <= max($nRows, count((array)$drawF)); $i++) $data['pcts'][] = (string)($vals['DRAW' . $i . '_PCT'] ?? '');
  $v = function($f){ $p = __DIR__ . '/' . $f; return is_file($p) ? substr(md5_file($p), 0, 8) : 'cx2'; };
  echo '<link rel="stylesheet" href="cx_pay.css?v=' . $v('cx_pay.css') . '">';
  echo '<div class="cxp" id="cxpay">';
  echo '<div class="cxp-tools">';
  echo '<div class="cxp-seg" role="group" aria-label="How the price is paid"><button type="button" class="cxp-mode" data-m="draws" aria-pressed="true">Progress draws</button><button type="button" class="cxp-mode" data-m="full" aria-pressed="false">Paid in full</button></div>';
  echo '<label class="cxp-preset"><span>Preset</span><select id="cxp-preset"><option value="">Choose a preset</option><option value="__default">Template default</option>';
  foreach ($pre as $i => $p) echo '<option value="' . $i . '">' . $h($p['name']) . '</option>';
  echo '</select></label>';
  echo '<button type="button" class="cxp-btn" id="cxp-save" aria-expanded="false">Save as a preset</button>';
  echo '</div>';
  echo '<div class="cxp-savebox" id="cxp-savebox" hidden><label for="cxp-name">Name the preset</label><input id="cxp-name" type="text" maxlength="60" placeholder="e.g. Plungie, 4 draws">'
     . '<button type="button" class="cxp-btn go" id="cxp-saveok">Save the preset</button><button type="button" class="cxp-btn ghost" id="cxp-savecancel">Cancel</button>'
     . '<p class="cxp-small" id="cxp-savemsg">Saving a preset reloads this page. Save the contract first if you have changed anything above.</p></div>';
  echo '<div id="drawsBox">';
  echo '<div class="cxp-share"><div class="cxp-bar" id="cxp-bar" aria-hidden="true"></div><div class="cxp-ends"><span>Signing</span><span id="cxp-tot" role="status"></span><span>Completion</span></div></div>';
  echo '<label class="cxp-r18" for="cxp-r18"><input type="checkbox" id="cxp-r18"' . ($data['r18'] ? ' checked' : '') . '> <span><b>Round every draw to a multiple of 18</b><small>Each draw goes to the nearest 18 dollars and the last one takes what is left. The agreement then prints each draw in dollars.</small></span></label>'
     . '<input type="hidden" name="cx6_r18" id="cx6_r18" value="' . ($data['r18'] ? '1' : '0') . '">';   // CX6
  echo '<div class="cxp-rows" id="cxp-rows"></div>';
  echo '<div class="cxp-foot"><button type="button" class="cxp-btn" id="cxp-add">+ Add a draw</button><span class="cxp-undo" id="cxp-undo"></span></div>';
  echo '</div>';
  echo '<div id="fullBox" class="cxp-full" hidden><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="6" width="18" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 9v.01M18 15v.01"/></svg>'
     . '<span>No draw table. The contract says the price is payable in full' . ($sel === 'roof_replace' ? ' on Completion' : ' on signing') . ', and the sentences that refer to a draw by number switch to their paid-in-full wording.</span></div>';
  echo '<p class="cxp-note">Milestone wording is yours per job. The shares must add up to 100%. Two draws, five, whatever the job needs.</p>';
  echo '</div>';
  echo '<script>window.CXP_DATA = ' . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>';
  echo '<script src="cx_pay.js?v=' . $v('cx_pay.js') . '" defer></script>';
}

} // function_exists guard
