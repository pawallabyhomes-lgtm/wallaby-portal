<?php
/* ==========================================================================
   money_contract.php  -  pack v3.9, 2026-10-05
   --------------------------------------------------------------------------
   "Set up payments from the contract." A build contract (pool, home build,
   roofing) already carries the price and the draw schedule. Until now the
   Payments tab had to be typed in again by hand, so a signed job could sit at
   $0 (100 Sample Rd did). This fills it from the newest generated
   contract in one press:

     - Contract amount = the contract price;
     - one payment per draw, in order: "Payment 1 of 4 (28%)", due "On signing
       this Agreement", and so on. Amounts are rounded to the dollar and the
       last payment takes the rounding, so they add up to the price exactly;
     - paid in full: one payment for the whole price.

   It only offers itself while the payment schedule is empty, and it never
   touches change orders, paid payments or QuickBooks. admin.php calls it
   through function_exists() guards, so deleting this file takes the box away
   and changes nothing else.
   ========================================================================== */

if (!function_exists('mc_source')) {

/* The newest generated build contract on this job, as the numbers Payments needs. Null when there is none. */
function mc_source($job){
  if (!function_exists('contract_get')) return null;
  $best = null;
  foreach (($job['contracts'] ?? []) as $id => $c) {
    $def = contract_get($id);
    if (!$def || empty($def['needs_quote'])) continue;            // build contracts only
    foreach (($c['versions'] ?? []) as $ver) {
      if (!is_array($ver) || !is_array($ver['vals'] ?? null)) continue;
      if ($best === null || (int)($ver['ts'] ?? 0) > (int)$best['ver']['ts']) $best = ['id' => $id, 'def' => $def, 'ver' => $ver];
    }
  }
  if (!$best) return null;
  $vals = $best['ver']['vals'];
  $fee = mc_num($vals['FEE'] ?? '');
  if ($fee <= 0) return null;

  $rows = [];
  if (($vals['PAY_MODE'] ?? 'draws') === 'full') {
    $rows[] = ['label' => 'Paid in full', 'amount' => $fee, 'due' => $best['id'] === 'roof_replace' ? 'On Completion' : 'On signing this Agreement'];
  } else {
    $draws = json_decode((string)($vals['DRAW_ROWS'] ?? ''), true);
    if (!is_array($draws) || !$draws) return null;
    $n = count($draws); $sum = 0; $i = 0;
    $cx6Am = function_exists('cx6_draw_amounts') ? cx6_draw_amounts($vals) : null;   // CX6: the same dollars as the agreement (to 18 with the tick)
    foreach ($draws as $d) {
      $i++;
      $field = (string)($d['field'] ?? ('DRAW' . $i . '_PCT'));
      $pct = (float)preg_replace('/[^0-9.]/', '', (string)($vals[$field] ?? ''));
      $amt = $i < $n ? round($fee * $pct / 100) : round($fee - $sum, 2);   // the last one takes the rounding
      if (is_array($cx6Am) && isset($cx6Am[$i - 1]['amt'])) $amt = $cx6Am[$i - 1]['amt'];   // CX6
      $sum += $amt;
      $pctTxt = rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.');
      $rows[] = [
        'label'  => 'Payment ' . $i . ' of ' . $n . ($pctTxt !== '' ? ' (' . $pctTxt . '%)' : ''),
        'amount' => $amt,
        'due'    => trim(mb_substr((string)($d['trigger'] ?? ''), 0, 120)),
        'pct'    => $pct,
      ];
    }
    $pctTotal = array_sum(array_column($rows, 'pct'));
    if (abs($pctTotal - 100) > 0.01) return null;                      // a schedule that does not add up is not used
  }

  $signed = false;
  foreach (($job['sections'] ?? []) as $sec) foreach (($sec['items'] ?? []) as $it) {
    if (($it['contract'] ?? '') !== $best['id'] || (int)($it['cver'] ?? 0) !== (int)($best['ver']['v'] ?? 0)) continue;
    $need = count($it['signers'] ?? []);
    if (!empty($it['signed']) || ($need > 0 && count($it['approvals'] ?? []) >= $need)) $signed = true;
  }
  return [
    'id' => $best['id'], 'title' => (string)($best['def']['title'] ?? 'Contract'), 'v' => (int)($best['ver']['v'] ?? 0),
    'ts' => (int)($best['ver']['ts'] ?? 0), 'signed' => $signed, 'fee' => $fee, 'rows' => $rows,
  ];
}

function mc_num($s){
  if (function_exists('money_num')) return (float)money_num((string)$s);
  return (float)preg_replace('/[^0-9.]/', '', (string)$s);
}

/* Only while the payment schedule is empty. */
function mc_can($job){
  return empty($job['money']['payments']) && mc_source($job) !== null;
}

/* Fill Payments. Returns the message for the flash. */
function mc_apply(&$job){
  $src = mc_source($job);
  if (!$src) return 'No generated build contract with a price and a payment schedule on this job yet.';
  if (!empty($job['money']['payments'])) return 'The payment schedule already has payments in it, so nothing was changed.';
  $old = (float)($job['money']['contract'] ?? 0);
  $job['money']['contract'] = $src['fee'];
  $job['money']['payments'] = [];
  foreach ($src['rows'] as $r) {
    $job['money']['payments'][] = ['label' => $r['label'], 'amount' => $r['amount'], 'due' => $r['due'], 'status' => 'due',
                                   'from' => $src['id'] . ' v' . $src['v']];
  }
  if (function_exists('log_activity')) {
    log_activity($job, 'money', 'Payments set up from the ' . $src['title'] . ' v' . $src['v'] . ': ' . mc_fmt($src['fee']) . ' in ' . count($src['rows']) . ' payment' . (count($src['rows']) === 1 ? '' : 's') . '.',
      function_exists('portal_actor_name') ? portal_actor_name() : 'Owner');
  }
  save_job($job);
  return 'Payments set up from the ' . $src['title'] . ' v' . $src['v'] . ': ' . mc_fmt($src['fee']) . ' in ' . count($src['rows']) . ' payment' . (count($src['rows']) === 1 ? '' : 's') . '.'
       . ($old > 0 && abs($old - $src['fee']) > 0.005 ? ' The contract amount was ' . mc_fmt($old) . ' and is now ' . mc_fmt($src['fee']) . '.' : '');
}

function mc_fmt($v){
  if (function_exists('money_fmt')) return money_fmt($v);
  return '$' . number_format((float)$v, (fmod((float)$v, 1.0) != 0.0) ? 2 : 0);
}

/* The box at the top of Payments. */
function mc_box($job, $csrf){
  if (!mc_can($job)) return;
  $src = mc_source($job);
  $e = function($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
  echo '<div class="card" id="mcBox" style="border:1px solid #cfdcc9;background:#f3f7f1">'
     . '<div class="ct">Set up payments from the contract</div>'
     . '<p class="muted" style="margin:2px 0 10px">The ' . $e($src['title']) . ' v' . $src['v']
     . ($src['ts'] ? ', generated ' . $e(date('M j, Y', $src['ts'])) : '') . ($src['signed'] ? ', signed' : ', not signed yet')
     . ', sets the price at <b>' . $e(mc_fmt($src['fee'])) . '</b> in ' . count($src['rows']) . ' payment' . (count($src['rows']) === 1 ? '' : 's')
     . '. One press puts them on this page and on the client\'s page. You can still edit or remove any of them afterwards.</p>'
     . '<table style="width:100%;border-collapse:collapse;font-size:14px;margin-bottom:10px">';
  foreach ($src['rows'] as $r) {
    echo '<tr><td style="padding:6px 8px;border-top:1px solid #dfe6da"><b style="color:var(--forest)">' . $e($r['label']) . '</b>'
       . ($r['due'] !== '' ? '<br><span class="muted">Due: ' . $e($r['due']) . '</span>' : '') . '</td>'
       . '<td style="padding:6px 8px;border-top:1px solid #dfe6da;text-align:right;white-space:nowrap;font-weight:600;color:var(--forest)">' . $e(mc_fmt($r['amount'])) . '</td></tr>';
  }
  echo '</table>'
     . '<form method="post" style="margin:0"><input type="hidden" name="act" value="pay_from_contract">'
     . '<input type="hidden" name="csrf" value="' . $e($csrf) . '"><input type="hidden" name="job" value="' . $e($job['slug'] ?? '') . '">'
     . '<button class="small" style="background:#2c6437;color:#fff">Set up these payments</button></form>'
     . '</div>';
}

}
