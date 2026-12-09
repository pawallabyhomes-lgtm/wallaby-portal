<?php
// qb2_lib.php - change QB2 (9 Dec 2026): a QuickBooks invoice paid in full marks its payment on the job's schedule
// paid.
//
// Winston, 9 Dec: the portal MATCHES an invoice to a payment by amount and SUGGESTS it; he CONFIRMS the link (one
// tap on the Money tab). Only a confirmed link ever marks a payment paid. No email goes to the client when it does
// (QuickBooks may send its own receipt); a line goes in the job's activity instead.
//
// Rules
//   - Reads only data/<slug>/payments.json, which the portal's own read-only QuickBooks link writes
//     (qb_pull_invoices in qb_lib.php), and only when it belongs to the QuickBooks customer picked for the job now.
//     Nothing is ever written to QuickBooks.
//   - A payment is marked paid when its linked invoice has a total over $0 and nothing left owing.
//   - Nothing here ever sets a payment back to due. If QuickBooks later shows money owing again, or the invoice is
//     gone, the Money tab says so and Winston decides.
//   - If Winston sets a QuickBooks-paid payment back to due, the link is put on hold: QuickBooks will not mark it
//     paid again until he links the invoice again.
//   - Off switch: define('PORTAL_QB2_OFF', true); in config.php (the Money tab and the pull work as before QB2).
//
// A link lives on the payment: $job['money']['payments'][i]['qb'] =
//   ['key' => QuickBooks id (digits) or 'doc:<number>', 'doc' => number, 'amount' => total, 'linked' => time,
//    'by' => who linked it, 'hold' => true after a manual "Set back to due"]

function qb2_on(){ return !(defined('PORTAL_QB2_OFF') && PORTAL_QB2_OFF); }
function qb2_e($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function qb2_money($v){ return '$' . number_format((float)$v, 2); }

/** Which invoice: QuickBooks' own id when there is one (digits), else 'doc:' and its number; '' if neither. */
function qb2_key($inv){
  $q = (string)($inv['qid'] ?? '');
  if (preg_match('/^\d{1,12}$/', $q)) return $q;
  $d = mb_substr(trim((string)($inv['doc'] ?? '')), 0, 30);
  return $d !== '' ? 'doc:' . $d : '';
}
function qb2_name($inv){ $d = trim((string)($inv['doc'] ?? '')); return $d !== '' ? 'Invoice ' . $d : 'Invoice (no number)'; }
function qb2_is_paid($inv){ return (float)($inv['amount'] ?? 0) > 0.004 && (float)($inv['balance'] ?? 0) <= 0.004; }
function qb2_same_amount($a, $b){ return abs(round((float)$a, 2) - round((float)$b, 2)) < 0.005; }

/** The job's invoices from the portal's QuickBooks link, for the customer picked now. [list, why not, updated time or 0] */
function qb2_invoices($job){
  $slug = (string)($job['slug'] ?? '');
  if (!qb2_on() || !function_exists('qb_payments_load')) return [[], 'off', 0];
  $d = qb_payments_load($slug);
  if (!$d) return [[], 'none', 0];
  if (stripos((string)($d['source'] ?? ''), 'portal link') === false) return [[], 'old', 0];   // the August hand-made file
  $cur = function_exists('wc_load') ? trim((string)((wc_load($slug) ?: [])['settings']['qb_customer'] ?? '')) : '';
  if ($cur === '') return [[], 'none', 0];
  $norm = fn($x) => trim(preg_replace('/\s+/', ' ', strtolower((string)$x)));
  if ($norm($d['customer'] ?? '') !== $norm($cur)) return [[], 'other', 0];   // a file left from an earlier pick
  $upd = trim((string)($d['updated'] ?? ''));
  $u = $upd === '' ? 0 : (int)(strtotime($upd) ?: strtotime((string)preg_replace('/\s+[A-Za-z]{2,5}$/', '', $upd)));
  $out = [];
  foreach ((array)($d['invoices'] ?? []) as $inv) if (is_array($inv) && qb2_key($inv) !== '') $out[] = $inv;
  return [$out, '', $u];
}
function qb2_fresh($updated){ $days = defined('DP1_FRESH_DAYS') ? (int)DP1_FRESH_DAYS : 7; return $updated > 0 && $updated >= time() - $days * 86400; }
function qb2_find(array $invs, $key){ foreach ($invs as $inv) if (qb2_key($inv) === (string)$key) return $inv; return null; }

/** Invoice keys already linked to a payment on this job. */
function qb2_used($job){
  $u = [];
  foreach ((array)($job['money']['payments'] ?? []) as $p) if (!empty($p['qb']['key'])) $u[(string)$p['qb']['key']] = true;
  return $u;
}

/**
 * Suggestions by amount: [payment index => invoice key]. Only for a payment that is due, has an amount and no link,
 * and only when exactly one unlinked invoice has that amount and exactly one such payment has it too.
 */
function qb2_suggest($job, array $invs){
  $used = qb2_used($job);
  $free = array_values(array_filter($invs, fn($x) => !isset($used[qb2_key($x)])));
  $pays = [];
  foreach ((array)($job['money']['payments'] ?? []) as $i => $p){
    if (!empty($p['qb']) || ($p['status'] ?? 'due') === 'paid' || (float)($p['amount'] ?? 0) <= 0.004) continue;
    $pays[$i] = (float)$p['amount'];
  }
  $out = [];
  foreach ($pays as $i => $amt){
    $inv = array_values(array_filter($free, fn($x) => qb2_same_amount($x['amount'] ?? 0, $amt)));
    $twins = array_filter($pays, fn($a) => qb2_same_amount($a, $amt));
    if (count($inv) === 1 && count($twins) === 1) $out[$i] = qb2_key($inv[0]);
  }
  return $out;
}

/** Mark one payment paid because QuickBooks says its invoice is paid. Changes $job; returns the activity text. */
function qb2_mark_paid(&$job, $i, $inv){
  $p = &$job['money']['payments'][$i];
  $p['status'] = 'paid';
  $p['paid_date'] = date('M j, Y');
  $p['paid_by'] = 'QuickBooks';
  $label = (string)($p['label'] ?? 'Payment');
  unset($p);
  $text = 'QuickBooks shows ' . qb2_name($inv) . ' paid in full, so "' . $label . '" is marked paid. No email was sent.';
  if (function_exists('log_activity')) log_activity($job, 'payment', $text, 'QuickBooks');
  return $text;
}

/**
 * After a pull: mark paid every due payment on this job whose confirmed (not on hold) invoice is paid in full.
 * $list is the job's invoice list the pull has just written. Returns how many were marked.
 */
function qb2_sync($slug, array $list){
  if (!qb2_on() || !function_exists('load_job') || !function_exists('save_job')) return 0;
  $job = load_job($slug); if (!$job) return 0;
  $n = 0;
  foreach ((array)($job['money']['payments'] ?? []) as $i => $p){
    $q = $p['qb'] ?? null;
    if (!is_array($q) || empty($q['key']) || !empty($q['hold']) || ($p['status'] ?? 'due') === 'paid') continue;
    $inv = qb2_find($list, $q['key']);
    if ($inv && qb2_is_paid($inv)){ qb2_mark_paid($job, $i, $inv); $n++; }
  }
  if ($n){
    $fresh = load_job($slug);   // take the newest copy and change only these payments, so an edit made meanwhile is kept
    if (!$fresh) return 0;
    $m = 0;
    foreach ((array)($fresh['money']['payments'] ?? []) as $i => $p){
      $q = $p['qb'] ?? null;
      if (!is_array($q) || empty($q['key']) || !empty($q['hold']) || ($p['status'] ?? 'due') === 'paid') continue;
      $inv = qb2_find($list, $q['key']);
      if ($inv && qb2_is_paid($inv)){ qb2_mark_paid($fresh, $i, $inv); $m++; }
    }
    if ($m) save_job($fresh);
    $n = $m;
  }
  return $n;
}

/** The Money tab action "Confirm match" / "Link it". Changes $job; returns the message for the owner. */
function qb2_link(&$job, $i, $key){
  if (!qb2_on()) return 'The QuickBooks link is switched off.';
  $p = $job['money']['payments'][$i] ?? null;
  if (!is_array($p)) return 'That payment is not on the schedule any more. Nothing was linked.';
  if (!empty($p['qb']) && empty($p['qb']['hold'])) return 'That payment is already linked to invoice ' . (string)($p['qb']['doc'] ?? '') . '. Unlink it first.';
  [$invs, , $upd] = qb2_invoices($job);
  $inv = qb2_find($invs, (string)$key);
  if (!$inv) return 'That invoice is not in the QuickBooks list for this job. Nothing was linked.';
  $used = qb2_used($job); unset($used[(string)($p['qb']['key'] ?? '')]);
  if (isset($used[qb2_key($inv)])) return qb2_name($inv) . ' is already linked to another payment. Nothing was linked.';
  $who = function_exists('portal_actor_name') ? portal_actor_name() : '';
  $job['money']['payments'][$i]['qb'] = ['key' => qb2_key($inv), 'doc' => (string)($inv['doc'] ?? ''), 'amount' => round((float)($inv['amount'] ?? 0), 2), 'linked' => time(), 'by' => $who !== '' ? $who : 'You'];
  $label = (string)($p['label'] ?? 'Payment');
  if (function_exists('log_activity')) log_activity($job, 'payment', 'You linked QuickBooks ' . qb2_name($inv) . ' to "' . $label . '".');
  $msg = 'Linked ' . qb2_name($inv) . ' to "' . $label . '".';
  if (!qb2_same_amount($inv['amount'] ?? 0, $p['amount'] ?? 0)) $msg .= ' Note: the amounts differ (payment ' . qb2_money($p['amount'] ?? 0) . ', invoice ' . qb2_money($inv['amount'] ?? 0) . ').';
  if (($p['status'] ?? 'due') !== 'paid' && qb2_is_paid($inv)){
    if (qb2_fresh($upd)){ qb2_mark_paid($job, $i, $inv); $msg .= ' QuickBooks already shows it paid in full, so the payment is marked paid. No email was sent.'; }
    else $msg .= ' QuickBooks showed it paid, but that list is more than a week old, so the payment stays due until the next QuickBooks refresh.';
  } else {
    $msg .= ' When QuickBooks shows it paid in full, the payment is marked paid by itself. No email is sent.';
  }
  return $msg;
}

/** The Money tab action "Unlink". */
function qb2_unlink(&$job, $i){
  $p = $job['money']['payments'][$i] ?? null;
  if (!is_array($p) || empty($p['qb'])) return 'That payment has no QuickBooks invoice linked.';
  $doc = (string)($p['qb']['doc'] ?? '');
  unset($job['money']['payments'][$i]['qb']);
  if (function_exists('log_activity')) log_activity($job, 'payment', 'You unlinked QuickBooks invoice ' . $doc . ' from "' . (string)($p['label'] ?? 'Payment') . '".');
  return 'Unlinked. The payment keeps its paid or due mark as it is.';
}

/** Called by pay_mark when a payment is set back to due: a QuickBooks link goes on hold, so it is not marked paid again. */
function qb2_hold_on_unpaid(&$job, $i){
  if (empty($job['money']['payments'][$i]['qb'])) return '';
  $job['money']['payments'][$i]['qb']['hold'] = true;
  return ' QuickBooks will not mark it paid again unless you link the invoice again.';
}

/** The QuickBooks line under one payment on the Money tab (its styles come with the first one). '' when there is nothing to show. */
function qb2_row_html($job, $i, $csrf, array $ctx){
  $h = qb2_row_inner($job, $i, $csrf, $ctx);
  static $css = false;
  if ($h !== '' && !$css){ $css = true; $h = qb2_css() . $h; }
  return $h;
}
function qb2_row_inner($job, $i, $csrf, array $ctx){
  if (!qb2_on()) return '';
  [$invs, $why, $upd, $sug] = $ctx;
  $p = $job['money']['payments'][$i] ?? null; if (!is_array($p)) return '';
  $paid = ($p['status'] ?? 'due') === 'paid';
  $slug = qb2_e($job['slug'] ?? '');
  $hidden = '<input type="hidden" name="csrf" value="' . qb2_e($csrf) . '"><input type="hidden" name="job" value="' . $slug . '"><input type="hidden" name="i" value="' . (int)$i . '">';
  $q = $p['qb'] ?? null;
  if (is_array($q) && !empty($q['key'])){
    $inv = $why === '' ? qb2_find($invs, $q['key']) : null;
    $name = 'Invoice ' . ($q['doc'] !== '' ? $q['doc'] : '(no number)');
    if ($why !== '') $state = 'QuickBooks list not available right now';
    elseif (!$inv) $state = '<span class="qb2-warn">no longer in QuickBooks\' list for this job. Check it.</span>';
    elseif (qb2_is_paid($inv)) $state = 'paid in full in QuickBooks';
    else $state = qb2_money($inv['balance'] ?? 0) . ' still owed in QuickBooks';
    if ($inv && $paid && !qb2_is_paid($inv) && ($p['paid_by'] ?? '') === 'QuickBooks') $state = '<span class="qb2-warn">QuickBooks now shows ' . qb2_money($inv['balance'] ?? 0) . ' still owed. This payment stays marked paid. Check it.</span>';
    $hold = !empty($q['hold']) ? ' <span class="muted">(on hold: you set it back to due, so QuickBooks will not mark it paid)</span>' : '';
    $h = '<div class="qb2 qb2-on"><span class="qb2-l">QuickBooks:</span> <b>' . qb2_e($name) . '</b> &middot; ' . $state . $hold
       . '<form method="post" class="qb2-f"><input type="hidden" name="act" value="pay_qb_unlink">' . $hidden . '<button class="ghost small" title="Take the link off this payment">Unlink</button></form></div>';
    return $h;
  }
  if ($paid || $why !== '' || !$invs) return '';
  $used = qb2_used($job);
  $free = array_values(array_filter($invs, fn($x) => !isset($used[qb2_key($x)])));
  if (!$free) return '';
  $sk = $sug[$i] ?? '';
  $opts = '';
  if ($sk === '') $opts .= '<option value="">Pick an invoice</option>';
  foreach ($free as $inv){
    $k = qb2_key($inv);
    $st = qb2_is_paid($inv) ? 'paid' : (qb2_money($inv['balance'] ?? 0) . ' owed');
    $opts .= '<option value="' . qb2_e($k) . '"' . ($k === $sk ? ' selected' : '') . '>' . qb2_e(qb2_name($inv) . ' · ' . qb2_money($inv['amount'] ?? 0) . ' · ' . $st) . '</option>';
  }
  if ($sk !== ''){
    $inv = qb2_find($invs, $sk);
    $lead = '<span class="qb2-l">QuickBooks:</span> <b>' . qb2_e(qb2_name($inv)) . '</b> (' . qb2_money($inv['amount'] ?? 0) . ') looks like this payment.';
    $btn = 'Confirm match';
  } else {
    $lead = '<span class="qb2-l">QuickBooks:</span> link an invoice to this payment';
    $btn = 'Link it';
  }
  return '<div class="qb2 qb2-' . ($sk !== '' ? 'sug' : 'pick') . '">' . $lead
       . '<form method="post" class="qb2-f"><input type="hidden" name="act" value="pay_qb_link">' . $hidden
       . '<select name="inv" aria-label="QuickBooks invoice for ' . qb2_e($p['label'] ?? 'this payment') . '">' . $opts . '</select>'
       . '<button class="small">' . $btn . '</button></form></div>';
}

/** Worked out once per Money tab: [invoices, why not, updated, suggestions]. */
function qb2_ctx($job){
  [$invs, $why, $upd] = qb2_invoices($job);
  return [$invs, $why, $upd, $why === '' ? qb2_suggest($job, $invs) : []];
}

function qb2_css(){
  return '<style>.qb2{flex-basis:100%;display:flex;flex-wrap:wrap;align-items:center;gap:6px 8px;margin:4px 0 2px;padding:8px 10px;border-radius:10px;background:#fbf9f4;border:1px solid #e0d8c8;font-size:14px;color:#23271f}'
       . '.qb2-sug{background:#f0f5ee;border-color:#c9dcc4}.qb2-l{color:#6b6f64}.qb2-f{display:inline-flex;flex-wrap:wrap;gap:6px;align-items:center;margin:0 0 0 auto}'
       . '.qb2-f select{font:inherit;font-size:14px;min-height:36px;max-width:100%}.qb2-warn{color:#a33b2e;font-weight:600}</style>';
}
