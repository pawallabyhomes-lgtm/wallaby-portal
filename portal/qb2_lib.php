<?php
if (PHP_SAPI !== 'cli' && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === basename(__FILE__)){ http_response_code(404); exit('Not found.'); }   // a library, never a page
// qb2_lib.php - change QB2 (9 Dec 2026): a QuickBooks invoice paid in full marks its linked payment on the job's
// schedule paid.
//
// Winston, 9 Dec: the portal MATCHES an invoice to a payment by amount and SUGGESTS it; he CONFIRMS the link (one
// tap on the Money tab). Only a confirmed link ever marks a payment paid. No email goes to the client when it does
// (QuickBooks may send its own receipt); a line goes in the job's activity instead.
//
// Rules
//   - Reads only data/<slug>/payments.json, which the portal's own read-only QuickBooks link writes
//     (qb_pull_invoices in qb_lib.php), and only when it belongs to the QuickBooks customer picked for the job now.
//     Nothing is ever written to QuickBooks.
//   - "Paid" means: the invoice total is over $0, nothing is left owing, and a real payment is linked to it in
//     QuickBooks (paid_in, read from QuickBooks' Payment records). A balance of $0 from a credit memo or a write-off
//     is not paid. An invoice list from before QB2 has no paid_in, so nothing is marked until the next refresh.
//   - A payment is marked paid by itself only when the invoice total still equals both the amount it had when the
//     link was confirmed and the payment's own amount. Otherwise the Money tab says the amounts differ.
//   - Suggestions: only a unique amount match, only invoices of this job's own QuickBooks customer (not a parent or
//     another job's), never an invoice already linked on this or any other job, never an invoice whose number is
//     shared by another invoice in the list (old lists with no QuickBooks id).
//   - Nothing here ever sets a payment back to due. If QuickBooks later shows money owing again, or the invoice is
//     gone, the Money tab says so and Winston decides.
//   - If a payment with a link is set back to due by hand, the link is put on hold: QuickBooks does not mark it paid
//     again until Winston presses "Link again".
//   - In the background every change goes through job_update() (the portal's job lock).
//   - Off switch: define('PORTAL_QB2_OFF', true); in config.php (the Money tab and the pull work as before QB2).
//
// A link lives on the payment: $job['money']['payments'][i]['qb'] =
//   ['key' => QuickBooks id (digits) or 'doc:<number>', 'doc' => number, 'amount' => total when linked,
//    'linked' => time, 'by' => who linked it, 'hold' => true after a manual "Set back to due"]

function qb2_on(){ return !(defined('PORTAL_QB2_OFF') && PORTAL_QB2_OFF); }
function qb2_e($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function qb2_money($v){ return '$' . number_format((float)$v, 2); }
function qb2_norm($x){ return trim(preg_replace('/\s+/', ' ', strtolower((string)$x))); }

/** Which invoice: QuickBooks' own id when there is one (digits), else 'doc:' and its number; '' if neither. */
function qb2_key($inv){
  $q = (string)($inv['qid'] ?? '');
  if (preg_match('/^\d{1,12}$/', $q)) return $q;
  $d = mb_substr(trim((string)($inv['doc'] ?? '')), 0, 30);
  return $d !== '' ? 'doc:' . $d : '';
}
function qb2_name($inv){ $d = trim((string)($inv['doc'] ?? '')); return $d !== '' ? 'Invoice ' . $d : 'Invoice (no number)'; }
function qb2_is_paid($inv){ return (float)($inv['amount'] ?? 0) > 0.004 && (float)($inv['balance'] ?? 0) <= 0.004 && !empty($inv['paid_in']); }
function qb2_same_amount($a, $b){ return abs(round((float)$a, 2) - round((float)$b, 2)) < 0.005; }
/** A short fingerprint of a payment as the page showed it, so a form never lands on a different payment. */
function qb2_fp($p){ return substr(sha1((string)($p['label'] ?? '') . '|' . number_format((float)($p['amount'] ?? 0), 2, '.', '') . '|' . (string)($p['due'] ?? '')), 0, 12); }

/** The job's invoices from the portal's QuickBooks link, for the customer picked now. [list, why not, updated time or 0, customer] */
function qb2_invoices($job){
  $slug = (string)($job['slug'] ?? '');
  if (!qb2_on() || !function_exists('qb_payments_load')) return [[], 'off', 0, ''];
  $d = qb_payments_load($slug);
  if (!$d) return [[], 'none', 0, ''];
  if (stripos((string)($d['source'] ?? ''), 'portal link') === false) return [[], 'old', 0, ''];   // the August hand-made file
  $cur = function_exists('wc_load') ? trim((string)((wc_load($slug) ?: [])['settings']['qb_customer'] ?? '')) : '';
  if ($cur === '') return [[], 'none', 0, ''];
  if (qb2_norm($d['customer'] ?? '') !== qb2_norm($cur)) return [[], 'other', 0, $cur];   // a file left from an earlier pick
  $upd = trim((string)($d['updated'] ?? ''));
  $u = $upd === '' ? 0 : (int)(strtotime($upd) ?: strtotime((string)preg_replace('/\s+[A-Za-z]{2,5}$/', '', $upd)));
  $all = []; $n = [];
  foreach ((array)($d['invoices'] ?? []) as $inv){ if (!is_array($inv)) continue; $k = qb2_key($inv); if ($k === '') continue; $all[] = $inv; $n[$k] = ($n[$k] ?? 0) + 1; }
  $out = array_values(array_filter($all, fn($x) => $n[qb2_key($x)] === 1));   // an invoice number shared by two invoices cannot be told apart: left out
  return [$out, '', $u, $cur];
}
function qb2_fresh($updated){ $days = defined('DP1_FRESH_DAYS') ? (int)DP1_FRESH_DAYS : 7; return $updated > 0 && $updated >= time() - $days * 86400; }
function qb2_find(array $invs, $key){ foreach ($invs as $inv) if (qb2_key($inv) === (string)$key) return $inv; return null; }

/** Invoice keys already linked to a payment on this job. */
function qb2_used($job){
  $u = [];
  foreach ((array)($job['money']['payments'] ?? []) as $p) if (!empty($p['qb']['key'])) $u[(string)$p['qb']['key']] = true;
  return $u;
}
/** Invoice keys linked on any OTHER job (a repeat client, or a parent and its sub-jobs, share one QuickBooks list). */
function qb2_used_elsewhere($slug){
  static $c = [];
  if (isset($c[$slug])) return $c[$slug];
  $u = [];
  foreach ((function_exists('jobs_index') ? jobs_index() : []) as $s){
    if ($s === $slug) continue;
    $j = function_exists('load_job') ? load_job($s) : null; if (!$j) continue;
    $u += qb2_used($j);
  }
  return $c[$slug] = $u;
}

/** Invoices this job may link: not linked here (except on payment $i) or on another job. */
function qb2_free($job, array $invs, $i = null){
  $used = qb2_used($job);
  if ($i !== null && !empty($job['money']['payments'][$i]['qb']['key'])) unset($used[(string)$job['money']['payments'][$i]['qb']['key']]);
  $else = qb2_used_elsewhere((string)($job['slug'] ?? ''));
  return array_values(array_filter($invs, fn($x) => !isset($used[qb2_key($x)]) && !isset($else[qb2_key($x)])));
}

/**
 * Suggestions by amount: [payment index => invoice key]. Only for a payment that is due, has an amount and no link;
 * only invoices of this job's own customer; only when exactly one such invoice has that amount and exactly one such
 * payment has it too.
 */
function qb2_suggest($job, array $invs, $cust = ''){
  $own = fn($x) => !array_key_exists('cust', $x) || $cust === '' || qb2_norm($x['cust']) === qb2_norm($cust);   // lists from before QB2 have no cust
  $free = array_values(array_filter(qb2_free($job, $invs), $own));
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

/** Should QuickBooks mark this payment paid now? */
function qb2_should_mark($p, $inv){
  $q = $p['qb'] ?? null;
  if (!is_array($q) || empty($q['key']) || !empty($q['hold']) || ($p['status'] ?? 'due') === 'paid' || !$inv || !qb2_is_paid($inv)) return false;
  return qb2_same_amount($inv['amount'] ?? 0, $q['amount'] ?? -1) && qb2_same_amount($inv['amount'] ?? 0, $p['amount'] ?? -1);
}

/** Mark one payment paid because QuickBooks says its invoice is paid. Changes $job; returns the activity text. */
function qb2_mark_paid(&$job, $i, $inv){
  $p = &$job['money']['payments'][$i];
  $on = (string)($inv['paid_on'] ?? '');
  $p['status'] = 'paid';
  $p['paid_date'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $on) ? date('M j, Y', strtotime($on . ' 12:00:00')) : date('M j, Y');
  $p['paid_by'] = 'QuickBooks';
  $label = (string)($p['label'] ?? 'Payment');
  unset($p);
  $text = 'QuickBooks shows ' . qb2_name($inv) . ' paid in full, so "' . $label . '" is marked paid. No email was sent.';
  if (function_exists('log_activity')) log_activity($job, 'payment', $text, 'QuickBooks');
  return $text;
}

/**
 * After a pull: mark paid every due payment on this job whose confirmed (not on hold) invoice is paid in full with
 * the amounts unchanged. $list is the job's invoice list the pull has just written. Returns how many were marked.
 */
function qb2_sync($slug, array $list){
  if (!qb2_on() || !function_exists('job_update')) return 0;
  $n = 0;
  job_update($slug, function(&$job) use ($list, &$n){
    foreach ((array)($job['money']['payments'] ?? []) as $i => $p){
      $inv = !empty($p['qb']['key']) ? qb2_find($list, $p['qb']['key']) : null;
      if (qb2_should_mark($p, $inv)){ qb2_mark_paid($job, $i, $inv); $n++; }
    }
    return $n > 0;   // nothing to change: nothing saved
  });
  return $n;
}

/** The Money tab action "Confirm match" / "Link it" / "Link again". Changes $job; returns the message for the owner. */
function qb2_link(&$job, $i, $key){
  if (!qb2_on()) return 'The QuickBooks link is switched off.';
  $p = $job['money']['payments'][$i] ?? null;
  if (!is_array($p)) return 'That payment is not on the schedule any more. Nothing was linked.';
  $held = !empty($p['qb']['hold']);
  if (!empty($p['qb']) && !$held) return 'That payment is already linked to ' . qb2_name(['doc' => $p['qb']['doc'] ?? '']) . '. Unlink it first.';
  if ($held && (string)$key !== (string)($p['qb']['key'] ?? '')) return 'That payment is on hold with ' . qb2_name(['doc' => $p['qb']['doc'] ?? '']) . '. Unlink it first to pick another invoice.';
  [$invs, , $upd] = qb2_invoices($job);
  $inv = qb2_find($invs, (string)$key);
  if (!$inv) return 'That invoice is not in the QuickBooks list for this job. Nothing was linked.';
  if (!$held && !in_array(qb2_key($inv), array_map('qb2_key', qb2_free($job, $invs, $i)), true)) return qb2_name($inv) . ' is already linked to another payment, on this job or another one. Nothing was linked.';
  $who = function_exists('portal_actor_name') ? portal_actor_name() : '';
  $amt = $held ? (float)($p['qb']['amount'] ?? 0) : round((float)($inv['amount'] ?? 0), 2);
  $job['money']['payments'][$i]['qb'] = ['key' => qb2_key($inv), 'doc' => (string)($inv['doc'] ?? ''), 'amount' => $amt, 'linked' => time(), 'by' => $who !== '' ? $who : 'You'];
  $label = (string)($p['label'] ?? 'Payment');
  if (function_exists('log_activity')) log_activity($job, 'payment', 'You linked QuickBooks ' . qb2_name($inv) . ' to "' . $label . '"' . ($held ? ' again' : '') . '.');
  $msg = ($held ? 'Linked again: ' : 'Linked ') . qb2_name($inv) . ' to "' . $label . '".';
  $p2 = $job['money']['payments'][$i];
  if (($p['status'] ?? 'due') === 'paid'){
    $msg .= ' The payment was already marked paid; the link only shows what QuickBooks says.';
  } elseif (!qb2_same_amount($inv['amount'] ?? 0, $p['amount'] ?? 0) || !qb2_same_amount($inv['amount'] ?? 0, $amt)){
    $msg .= ' The amounts differ (payment ' . qb2_money($p['amount'] ?? 0) . ', invoice ' . qb2_money($inv['amount'] ?? 0) . ' now' . (!qb2_same_amount($inv['amount'] ?? 0, $amt) ? ', ' . qb2_money($amt) . ' when it was first linked' : '') . '), so QuickBooks will not mark it paid by itself. Mark it paid by hand when it is right.';
  } elseif (qb2_is_paid($inv)){
    if (qb2_fresh($upd) && qb2_should_mark($p2, $inv)){ qb2_mark_paid($job, $i, $inv); $msg .= ' QuickBooks already shows it paid in full, so the payment is marked paid. No email was sent.'; }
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
  $name = qb2_name(['doc' => $p['qb']['doc'] ?? '']);
  unset($job['money']['payments'][$i]['qb']);
  if (function_exists('log_activity')) log_activity($job, 'payment', 'You unlinked QuickBooks ' . $name . ' from "' . (string)($p['label'] ?? 'Payment') . '".');
  return 'Unlinked. The payment keeps its paid or due mark as it is.';
}

/** Called by pay_mark when a payment is set back to due: a QuickBooks link goes on hold, so it is not marked paid again. */
function qb2_hold_on_unpaid(&$job, $i){
  if (empty($job['money']['payments'][$i]['qb'])) return '';
  $job['money']['payments'][$i]['qb']['hold'] = true;   // always, so switching QB2 back on later never marks it again
  return qb2_on() ? ' QuickBooks will not mark it paid again unless you press "Link again" under it.' : '';
}

/** Worked out once per Money tab: [invoices, why not, updated, suggestions, customer]. */
function qb2_ctx($job){
  [$invs, $why, $upd, $cust] = qb2_invoices($job);
  return [$invs, $why, $upd, $why === '' ? qb2_suggest($job, $invs, $cust) : [], $cust];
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
  $hidden = '<input type="hidden" name="csrf" value="' . qb2_e($csrf) . '"><input type="hidden" name="job" value="' . qb2_e($job['slug'] ?? '') . '"><input type="hidden" name="i" value="' . (int)$i . '"><input type="hidden" name="pfp" value="' . qb2_e(qb2_fp($p)) . '">';
  $asOf = $upd > 0 ? ' <span class="qb2-l">(QuickBooks as of ' . qb2_e(date('M j, g:i a', $upd)) . ')</span>' : '';
  $q = $p['qb'] ?? null;
  if (is_array($q) && !empty($q['key'])){
    $inv = $why === '' ? qb2_find($invs, $q['key']) : null;
    $name = qb2_name(['doc' => $q['doc'] ?? '']);
    if ($why === 'other') $state = '<span class="qb2-warn">the QuickBooks list on file is for a different customer. Pull again from Job costs.</span>';
    elseif ($why !== '') $state = 'no QuickBooks list for this job right now';
    elseif (!$inv) $state = '<span class="qb2-warn">no longer in QuickBooks\' list for this job. Check it.</span>';
    elseif ((float)($inv['amount'] ?? 0) <= 0.004) $state = '<span class="qb2-warn">voided or $0 in QuickBooks. Check it.</span>';
    elseif (qb2_is_paid($inv)) $state = qb2_money($inv['amount']) . ', paid in full in QuickBooks';
    elseif ((float)($inv['balance'] ?? 0) <= 0.004 && !array_key_exists('paid_in', $inv)) $state = qb2_money($inv['amount']) . ', nothing owing in QuickBooks; the payment itself is checked at the next QuickBooks refresh';
    elseif ((float)($inv['balance'] ?? 0) <= 0.004) $state = qb2_money($inv['amount']) . ', cleared in QuickBooks without that much money paid (a credit or a write-off), so it is not counted as paid';
    else $state = qb2_money($inv['amount']) . ', ' . qb2_money($inv['balance'] ?? 0) . ' still owed in QuickBooks';
    if ($inv && $paid && (float)($inv['balance'] ?? 0) > 0.004) $state = '<span class="qb2-warn">QuickBooks shows ' . qb2_money($inv['balance']) . ' still owed. This payment stays marked paid. Check it.</span>';
    if ($inv && !$paid && empty($q['hold']) && !(qb2_same_amount($inv['amount'] ?? 0, $q['amount'] ?? -1) && qb2_same_amount($inv['amount'] ?? 0, $p['amount'] ?? -1)))
      $state .= ' <span class="qb2-warn">The amounts differ (payment ' . qb2_money($p['amount'] ?? 0) . ', invoice ' . qb2_money($q['amount'] ?? 0) . ' when it was linked), so QuickBooks will not mark it paid by itself.</span>';
    $acts = '<form method="post" class="qb2-f"><input type="hidden" name="act" value="pay_qb_unlink">' . $hidden . '<button class="ghost small" title="Take the link off this payment">Unlink</button></form>';
    $hold = '';
    if (!empty($q['hold'])){
      $hold = ' <span class="qb2-l">On hold: you set it back to due, so QuickBooks will not mark it paid.</span>';
      $acts = '<form method="post" class="qb2-f"><input type="hidden" name="act" value="pay_qb_link"><input type="hidden" name="inv" value="' . qb2_e($q['key']) . '">' . $hidden . '<button class="small">Link again</button></form>' . $acts;
    }
    return '<div class="qb2 qb2-on"><span class="qb2-l">QuickBooks:</span> <b>' . qb2_e($name) . '</b> &middot; ' . $state . $hold . $asOf . $acts . '</div>';
  }
  if ($paid || $why !== '' || !$invs) return '';
  $free = qb2_free($job, $invs, $i);
  if (!$free) return '';
  $sk = $sug[$i] ?? '';
  $opts = $sk === '' ? '<option value="">Pick an invoice</option>' : '';
  foreach ($free as $inv){
    $k = qb2_key($inv);
    $st = qb2_is_paid($inv) ? 'paid' : ((float)($inv['balance'] ?? 0) <= 0.004 ? (array_key_exists('paid_in', $inv) ? 'cleared, not paid in money' : 'nothing owing') : qb2_money($inv['balance'] ?? 0) . ' owed');
    $opts .= '<option value="' . qb2_e($k) . '"' . ($k === $sk ? ' selected' : '') . '>' . qb2_e(qb2_name($inv) . ' · ' . qb2_money($inv['amount'] ?? 0) . ' · ' . $st) . '</option>';
  }
  if ($sk !== ''){
    $inv = qb2_find($invs, $sk);
    $lead = '<span class="qb2-l">QuickBooks:</span> <b>' . qb2_e(qb2_name($inv)) . '</b> (' . qb2_money($inv['amount'] ?? 0) . ') looks like this payment.'
          . (qb2_is_paid($inv) ? ' It is already paid in QuickBooks, so confirming marks this payment paid now.' : '');
    $btn = 'Confirm match';
  } else {
    $lead = '<span class="qb2-l">QuickBooks:</span> link an invoice to this payment';
    $btn = 'Link it';
  }
  return '<div class="qb2 qb2-' . ($sk !== '' ? 'sug' : 'pick') . '">' . $lead . $asOf
       . '<form method="post" class="qb2-f"><input type="hidden" name="act" value="pay_qb_link">' . $hidden
       . '<select name="inv" aria-label="QuickBooks invoice for ' . qb2_e($p['label'] ?? 'this payment') . '">' . $opts . '</select>'
       . '<button class="small">' . $btn . '</button></form></div>';
}

function qb2_css(){
  return '<style>.qb2{flex-basis:100%;display:flex;flex-wrap:wrap;align-items:center;gap:6px 8px;margin:4px 0 2px;padding:8px 10px;border-radius:10px;background:#fbf9f4;border:1px solid #e0d8c8;font-size:14px;color:#23271f}'
       . '.qb2-sug{background:#f0f5ee;border-color:#c9dcc4}.qb2-l{color:#6b6f64}.qb2-f{display:inline-flex;flex-wrap:wrap;gap:6px;align-items:center;margin:0 0 0 auto}'
       . '.qb2-f select{font:inherit;font-size:14px;min-height:44px;max-width:100%}.qb2-warn{color:#a33b2e;font-weight:600}</style>';
}
