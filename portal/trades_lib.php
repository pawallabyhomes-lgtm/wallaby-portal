<?php
// trades_lib.php - TRADES pack (Nov 2026): a won bid becomes a scope, the scope becomes a subcontract, the sub reads
// and signs it on their phone, Winston countersigns, the dates land on the Schedule and the homeowner's page, the sub
// says "I'm done" from the same page, Winston signs off, the final lien waiver comes in, and QuickBooks shows paid.
//
// Data: $job['trades'][] (one record per awarded trade). Created by trades_on_award() (hooked into bid_award) or by
// trades_create_manual() for a sub hired without a bid. Private files (signed PDFs, done photos, waivers) live under
// job_private_dir($slug)/trades/<trade id>/ - outside every docroot, served only by trades.php (owner) and the sub's
// token link (trades_sub.php). The subcontract wording is data/trades/template.json, seeded from trades_template.json
// (shipped with this file) the first time it is needed; Winston edits it under Setup > Subcontract template.
//
// Four stages everywhere: 1 Bidding, 2 Contract, 3 On site, 4 Done and paid. Internal stage values:
//   awarded -> contract_draft -> contract_sent -> sub_signed -> booked -> working -> done_claimed -> signed_off -> paid
// Nothing here writes to QuickBooks. Paid comes from the v3.5 costs ledger (purchases on the job's QuickBooks customer
// whose vendor is the sub) or from Winston marking a payment by hand.

if (defined('TRADES_VERSION')) return;   // already loaded from another path (the installer's read-only run)
define('TRADES_VERSION', 'TR1');

const TRADES_STAGES = ['awarded', 'contract_draft', 'contract_sent', 'sub_signed', 'booked', 'working', 'done_claimed', 'signed_off', 'paid'];
const TRADES_BIG = ['awarded' => 2, 'contract_draft' => 2, 'contract_sent' => 2, 'sub_signed' => 2, 'booked' => 3, 'working' => 3, 'done_claimed' => 4, 'signed_off' => 4, 'paid' => 4];
const TRADES_BIG_LABELS = [1 => 'Bidding', 2 => 'Contract', 3 => 'On site', 4 => 'Done and paid'];
const TRADES_PAY_DAYS = 10;
const TRADES_NUDGE_DAYS = [2, 5];
const TRADES_SUB_DOCS = ['coi' => 'Insurance certificate', 'wc' => 'Workers comp certificate or TN exemption', 'w9' => 'W-9'];

/* ------------------------------------------------------------------ small helpers */
function tr_id(){ return 'tr-' . date('ymd') . '-' . substr(bin2hex(random_bytes(3)), 0, 5); }
function tr_valid_id($id){ return is_string($id) && preg_match('/^tr-\d{6}-[a-f0-9]{5}$/', $id) === 1; }
function tr_money($v){ if ($v === null || $v === '') return null; $v = str_replace([',', '$', ' '], '', (string)$v); return is_numeric($v) ? round((float)$v, 2) : null; }
function tr_fmt0($v){ return $v === null ? '' : ((float)$v < 0 ? '-' : '') . '$' . number_format(abs((float)$v), 0); }
function tr_fmt2($v){ return $v === null ? '' : ((float)$v < 0 ? '-' : '') . '$' . number_format(abs((float)$v), 2); }
function tr_h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function tr_clean($s, $n = 400){ return trim(mb_substr(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$s), 0, $n)); }
function tr_ymd($s){ $s = trim((string)$s); if ($s === '') return ''; $t = strtotime($s); return $t ? date('Y-m-d', $t) : ''; }
function tr_nice($ymd, $year = false){ $t = $ymd ? strtotime($ymd) : 0; return $t ? date($year ? 'M j, Y' : 'M j', $t) : ''; }
function tr_range($a, $b){
  $a = tr_ymd($a); $b = tr_ymd($b);
  if ($a === '' && $b === '') return '';
  if ($a === '' || $b === '' || $a === $b) return tr_nice($a ?: $b);
  if (date('m', strtotime($a)) === date('m', strtotime($b))) return date('M j', strtotime($a)) . ' to ' . date('j', strtotime($b));
  return tr_nice($a) . ' to ' . tr_nice($b);
}
function tr_first($name){ $w = preg_split('/\s+/', trim((string)$name)); return $w[0] ?? ''; }
// TR1.4: how a sub is named in a sentence. Their contact's first name when the partner card has one, else the company
// without "LLC" or a bracket ("Email The Concrete Gentlemen", never "Email The"). tr_hi() is for email greetings: "Hi there".
function tr_who($t){ $c = trim((string)($t['contact'] ?? '')); if ($c !== '') return tr_first($c);
  $n = trim(preg_replace('/\s*\([^)]*\)\s*$/', '', trim((string)($t['partner_name'] ?? ''))));
  $n = trim(preg_replace('/[\s,]+(llc|l\.l\.c|inc|incorporated|corp|ltd)\.?$/i', '', $n));
  if (!preg_match('/&\s*co\.?$/i', $n)) $n = trim(preg_replace('/[\s,]+co\.?$/i', '', $n));
  return $n !== '' ? $n : 'the sub'; }
function tr_hi($t){ $c = trim((string)($t['contact'] ?? '')); return $c !== '' ? tr_first($c) : 'there'; }
function tr_actor(){ return function_exists('portal_actor_name') ? portal_actor_name() : 'Winston'; }
function tr_owner_ok(){ return function_exists('user_can') ? user_can('bid_award') : (function_exists('is_admin') && is_admin()); }
function tr_staff_ok(){ return function_exists('user_can') ? user_can('bid_send') : (function_exists('is_admin') && is_admin()); }
function tr_base(){ return defined('PORTAL_BASE_URL') ? rtrim(PORTAL_BASE_URL, '/') : ''; }
function tr_portal_url(){ return tr_base(); }   // TR1.3: PORTAL_BASE_URL IS the portal folder (bid.php, sign_room.php, signin.php links all use it)

/* TR1.3: the contract code (PDF engine, saved signature, branded email) is loaded by the job page but not by lib.php,
   so trades.php and the sub's page load it themselves. Library files only: nothing in them runs on load. */
function tr_load_contract_libs(){
  static $done = false; if ($done) return; $done = true;
  if (!function_exists('contract_font_fix') && is_file(__DIR__ . '/contract_sign.php')) require_once __DIR__ . '/contract_sign.php';
  if (!function_exists('cx4_mail') && is_file(__DIR__ . '/cx_sign.php')) require_once __DIR__ . '/cx_sign.php';
}

/* TR1.3: v1.7 Unapproved partners (Trade partners). Nothing is sent to them, they are not added to a job team, and
   their trade link is switched off, the same as their bid links. */
function tr_partner_blocked($t){
  if (($t['partner'] ?? '') !== '' && function_exists('partner_bid_blocked') && partner_bid_blocked($t['partner'])) return true;
  if (($t['email'] ?? '') !== '' && function_exists('partner_email_bid_blocked') && partner_email_bid_blocked($t['email'])) return true;
  return false;
}
function tr_blocked_msg($t){ return ($t['partner_name'] ?: 'This sub') . ' is marked Unapproved on Trade partners, so nothing can be sent to them. Lift the block there (Owner), or give this trade to someone else.'; }
function tr_private_dir($slug, $tid){ $d = job_private_dir($slug) . '/trades/' . $tid; if (!is_dir($d)) @mkdir($d, 0750, true); return $d; }
function tr_data_dir(){ $d = (defined('DATA_DIR') ? DATA_DIR : __DIR__ . '/data') . '/trades'; if (!is_dir($d)) @mkdir($d, 0750, true); return $d; }

/* ------------------------------------------------------------------ records */
function trades_all($job){ $out = []; foreach (($job['trades'] ?? []) as $t) if (is_array($t) && !empty($t['id'])) $out[] = $t; return $out; }
function trade_get($job, $tid){ foreach (($job['trades'] ?? []) as $t) if (($t['id'] ?? '') === $tid) return $t; return null; }
function trade_put(&$job, $t){
  $t['updated'] = time();
  foreach (($job['trades'] ?? []) as $k => $x) if (($x['id'] ?? '') === $t['id']){ $job['trades'][$k] = $t; return; }
  $job['trades'][] = $t;
}
function trade_log(&$t, $type, $text, $who = ''){
  $t['activity'][] = ['ts' => time(), 'type' => $type, 'text' => $text, 'who' => $who !== '' ? $who : tr_actor()];
  if (count($t['activity']) > 120) $t['activity'] = array_slice($t['activity'], -120);
}
function trade_blank(){
  return ['id' => tr_id(), 'created' => time(), 'updated' => time(), 'trade' => '', 'bid' => '', 'partner' => '', 'partner_name' => '',
    'contact' => '', 'email' => '', 'phone' => '', 'stage' => 'awarded', 'price' => null, 'allowance' => null, 'start' => '', 'end' => '',
    'scope' => [], 'attachments' => [], 'pay' => ['mode' => 'end', 'days' => TRADES_PAY_DAYS, 'draws' => []], 'contract' => ['template' => 'subcontract-v1', 'overrides' => [], 'version' => 0],
    'token_hash' => '', 'vendor' => '', 'client_visible' => true, 'client_label' => '', 'client_note' => '', 'sched_key' => '',
    'done' => [], 'lang' => 'en', 'activity' => [], 'nudged' => [], 'opened' => 0, 'paid_total' => 0.0];
}
function trade_find_by_bid($job, $bidId){ foreach (trades_all($job) as $t) if (($t['bid'] ?? '') === $bidId) return $t; return null; }

/* ------------------------------------------------------------------ the award hook (called from bid_award) */
function trades_on_award($r, $i, $jobIn = null){
  if (!is_array($r) || empty($r['job'])) return null;
  $job = load_job($r['job']); if (!$job) return null;
  $rc = $r['recipients'][$i] ?? null; if (!$rc) return null;
  $t = trade_find_by_bid($job, $r['id']) ?: trade_blank();
  $t['trade'] = (string)($r['trade'] ?? ''); $t['bid'] = (string)$r['id'];
  $t['partner'] = (string)($rc['partner'] ?? ''); $t['partner_name'] = (string)($rc['name'] ?? '');
  $t['email'] = (string)($rc['email'] ?? '');
  $P = ($t['partner'] !== '' && function_exists('load_partner')) ? load_partner($t['partner']) : null;
  if ($P){ $t['contact'] = (string)($P['contact']['name'] ?? ''); $t['phone'] = (string)($P['contact']['phone'] ?? ''); if ($t['email'] === '') $t['email'] = (string)($P['contact']['email'] ?? ''); if (!empty($P['lang'])) $t['lang'] = $P['lang'] === 'es' ? 'es' : 'en'; }
  $t['price'] = round((float)($r['awarded_amount'] ?? ($rc['bid']['total'] ?? 0)), 2);
  $t['vendor'] = $t['vendor'] !== '' ? $t['vendor'] : ($P['company'] ?? $t['partner_name']);
  $t['scope'] = trades_scope_from_bid($r, $rc);
  $t['awarded_ts'] = (int)($r['awarded_ts'] ?? 0) ?: time();   // TR1.4: the day it was awarded, even when the contract is made later
  $late = time() - $t['awarded_ts'] > 6 * 3600;
  $st = trim((string)($rc['bid']['start'] ?? ''));   // TR1.4: on a late award, words like "in 2 weeks" would count from today, so only a real date is used
  $real = preg_match('/^\d{4}-\d{1,2}-\d{1,2}$|\d{1,2}\/\d{1,2}|\b(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?\s+\d{1,2}\b/i', $st) === 1;
  $t['start'] = (!$late || $real) ? (tr_ymd($st) ?: $t['start']) : $t['start'];
  if ($t['client_label'] === '') $t['client_label'] = trades_client_label_guess($t['trade']);
  $t['allowance'] = trades_allowance_guess($job, $t);
  $t['stage'] = 'awarded';
  $t['pay'] = ['mode' => 'end', 'days' => TRADES_PAY_DAYS, 'draws' => [['label' => 'Work complete, Wallaby sign-off, final lien waiver in', 'amount' => $t['price'], 'status' => 'not_due', 'paid_date' => '', 'by' => '', 'waiver' => '']]];
  trade_log($t, 'award', 'Awarded to ' . $t['partner_name'] . ' at ' . tr_fmt0($t['price']) . ($late ? ' on ' . tr_nice(date('Y-m-d', $t['awarded_ts'])) . ', before Subcontracts was on. Contract made from their bid today' : ' from their bid'));
  trades_build_contract($job, $t);   // stage -> contract_draft
  trade_put($job, $t);
  trades_sched_sync($job, $t);
  save_job($job);
  return $t;
}
// A sub hired without a bid request (your crane company at the usual rate): same record, scope typed in.
function trades_create_manual(&$job, $trade, $partnerId, $price, $start = '', $end = '', $scopeText = ''){
  $t = trade_blank(); $t['trade'] = tr_clean($trade, 80); $t['partner'] = (string)$partnerId;
  $P = ($t['partner'] !== '' && function_exists('load_partner')) ? load_partner($t['partner']) : null;
  if ($P && function_exists('partner_is_unapproved') && partner_is_unapproved($P)) return null;   // TR1.3: v1.7 Unapproved partner, trades.php says so
  if ($P){ $t['partner_name'] = (string)(($P['company'] ?? '') ?: ($P['contact']['name'] ?? '')); $t['contact'] = (string)($P['contact']['name'] ?? ''); $t['email'] = (string)($P['contact']['email'] ?? ''); $t['phone'] = (string)($P['contact']['phone'] ?? ''); $t['vendor'] = (string)($P['company'] ?? $t['partner_name']); }
  $t['price'] = tr_money($price) ?? 0.0; $t['start'] = tr_ymd($start); $t['end'] = tr_ymd($end);
  $t['scope'] = [['code' => 'A1', 'title' => $t['trade'], 'included' => tr_clean($scopeText, 2000), 'excluded' => '', 'price' => $t['price'], 'bid_text' => '', 'from' => '', 'edited' => true, 'alt' => false, 'in' => true]];
  $t['client_label'] = trades_client_label_guess($t['trade']);
  $t['pay'] = ['mode' => 'end', 'days' => TRADES_PAY_DAYS, 'draws' => [['label' => 'Work complete, Wallaby sign-off, final lien waiver in', 'amount' => $t['price'], 'status' => 'not_due', 'paid_date' => '', 'by' => '', 'waiver' => '']]];
  trade_log($t, 'award', 'Added by hand: ' . $t['partner_name'] . ' at ' . tr_fmt0($t['price']));
  trades_build_contract($job, $t);
  trade_put($job, $t); trades_sched_sync($job, $t);
  return $t;
}

/* ------------------------------------------------------------------ TR1.4: bids awarded before Subcontracts was installed */
// Such a bid is 'awarded' with awarded_to set, but no trade was ever made from it (the award hook did not exist yet), and
// bid_award() will not run twice. Returns the winner's index when a contract can still be made from their bid, else null.
function trades_old_award($job, $r){
  if (!is_array($r) || ($r['status'] ?? '') !== 'awarded' || ($r['job'] ?? '') !== ($job['slug'] ?? '') || empty($r['id'])) return null;
  if (trade_find_by_bid($job, (string)$r['id'])) return null;
  $i = $r['awarded_to'] ?? null; if (!is_int($i) && !(is_string($i) && ctype_digit($i))) return null; $i = (int)$i;
  $rc = $r['recipients'][$i] ?? null;
  return (is_array($rc) && ($rc['status'] ?? '') === 'bid') ? $i : null;
}
// Makes the trade and the draft contract from the award already on the bid. Sends nothing: bid_award() is not run again,
// so no email goes to anyone and the price is not added to the job's costs a second time.
function trades_from_old_award(&$job, $r){
  $i = trades_old_award($job, $r);
  if ($i === null) return [null, 'That bid request has no award waiting for a contract. Nothing was changed.'];
  $rc = $r['recipients'][$i];
  if ((function_exists('partner_bid_blocked') && partner_bid_blocked($rc['partner'] ?? '')) || (function_exists('partner_email_bid_blocked') && partner_email_bid_blocked((string)($rc['email'] ?? '')))) return [null, ($rc['name'] ?? 'That sub') . ' is marked Unapproved on Trade partners, so no contract can be made for them. Lift the block there first (Owner). Nothing was changed.'];
  if (!trades_on_award($r, $i)) return [null, 'The contract could not be made from that bid. Nothing was changed.'];
  $job = load_job($job['slug']);
  $t = $job ? trade_find_by_bid($job, (string)$r['id']) : null;
  if (!$t) return [null, 'The contract could not be made from that bid. Nothing was changed.'];
  return [$t, 'Contract drafted from ' . ($rc['name'] ?? 'their') . '\'s bid. Nothing has been sent. Read it and send.'];
}
// The bid request a trade came from, while it still exists (a deleted request leaves no dead link)
function trades_bid_href($t){
  $b = (string)($t['bid'] ?? ''); if ($b === '' || !function_exists('load_bid')) return '';
  return load_bid($b) ? 'bids.php?id=' . rawurlencode($b) : '';
}
// On the bid request, next to the winner's Awarded chip: open the subcontract, or make it for an older award
function trades_bid_card_link($r){
  if (!is_array($r) || empty($r['job']) || empty($r['id']) || !function_exists('load_job')) return '';
  if (function_exists('user_can') && !user_can('bid_send')) return '';
  $job = load_job((string)$r['job']); if (!$job) return '';
  $t = trade_find_by_bid($job, (string)$r['id']);
  if ($t) return ' <a class="btn sm" href="trades.php?job=' . tr_h(rawurlencode($job['slug'])) . '&amp;t=' . tr_h(rawurlencode($t['id'])) . '">Open the subcontract</a>';
  if (trades_old_award($job, $r) !== null && tr_owner_ok()) return ' <a class="btn sm dark" href="trades.php?job=' . tr_h(rawurlencode($job['slug'])) . '&amp;v=fromaward&amp;bid=' . tr_h(rawurlencode((string)$r['id'])) . '">Make the subcontract</a>';
  return '';
}

/* ------------------------------------------------------------------ scope from the bid */
function trades_scope_from_bid($r, $rc){
  $out = []; $n = 0;
  foreach (($r['lines'] ?? []) as $ln){
    $b = $rc['bid']['lines'][$ln['id']] ?? null; if (!$b) continue;
    $st = (string)($b['status'] ?? 'in');
    if ($st !== 'in') continue;                           // Out / By others are not their scope
    $n++;
    $amount = $b['amount'] ?? $b['price'] ?? null;
    $title = tr_clean($ln['text'] ?? '', 1200);   // TR1.4: the whole bid line (was cut at 160 characters, mid-word)
    $qty = trim((string)($ln['qty'] ?? '')); $unit = trim((string)($ln['unit'] ?? ''));
    if ($qty !== '' && $unit !== '' && $unit !== 'ea' && !preg_match('/\d/', $title)) $title .= ', ' . $qty . ' ' . $unit;
    $note = tr_clean($b['note'] ?? '', 300);
    $yes = $b['yes'] ?? null;
    if (($ln['price_as'] ?? '') === 'yesno' && $yes !== null) $note = ($yes ? 'Yes' : 'No') . ($note !== '' ? '. ' . $note : '');
    $out[] = ['code' => 'A' . $n, 'title' => $title, 'included' => $note, 'excluded' => '', 'price' => $amount !== null ? round((float)$amount, 2) : null,
              'bid_text' => $title, 'from' => (string)$ln['id'], 'edited' => false, 'alt' => !empty($ln['optional']), 'in' => empty($ln['optional'])];
  }
  $ex = tr_clean($rc['bid']['exclusions'] ?? '', 2000);
  if ($ex !== '' && $out) $out[0]['excluded'] = $ex;
  // the awarded total is the price even when the lines do not add up; the gap goes on a plain line so nothing is hidden
  $sum = 0.0; $priced = 0; foreach ($out as $s){ if ($s['in'] && $s['price'] !== null){ $sum += $s['price']; $priced++; } }
  $total = round((float)($r['awarded_amount'] ?? ($rc['bid']['total'] ?? 0)), 2);
  if ($out && abs($sum - $total) > 0.5){
    $out[] = ['code' => 'A' . (count($out) + 1), 'title' => $priced ? 'Balance of the bid (items priced together)' : 'Full scope as bid, one price', 'included' => 'Everything in their bid of ' . tr_fmt0($total) . ' not listed above.', 'excluded' => '', 'price' => round($total - $sum, 2), 'bid_text' => '', 'from' => '', 'edited' => false, 'alt' => false, 'in' => true];
  }
  if (!$out) $out[] = ['code' => 'A1', 'title' => 'Full scope as bid', 'included' => 'The work described in the bid request, as drawn.', 'excluded' => $ex, 'price' => $total, 'bid_text' => '', 'from' => '', 'edited' => false, 'alt' => false, 'in' => true];
  return $out;
}
function trades_scope_total($t){ $s = 0.0; foreach (($t['scope'] ?? []) as $l) if (!empty($l['in']) && $l['price'] !== null) $s += (float)$l['price']; return round($s, 2); }
function trades_scope_matches_bid($t){ foreach (($t['scope'] ?? []) as $l){ if (!empty($l['edited'])) return false; if (!empty($l['alt']) && !empty($l['in'])) return false; } return abs(trades_scope_total($t) - (float)$t['price']) < 0.5; }
function trades_client_label_guess($trade){
  $m = [
    '/excavat|dig|site work|earth/i' => 'Dig the hole and prepare the site', '/crane/i' => 'Crane day: the pool is set in place',
    '/concrete|flatwork|hardscape|paver|coping/i' => 'Concrete, coping and hardscape', '/electric/i' => 'Electrical: pump, heater and bonding',
    '/plumb/i' => 'Plumbing and equipment set', '/fence|gate/i' => 'Pool fence and self-closing gate', '/landscap|turf|plant/i' => 'Landscaping',
    '/deck|carpent|fram/i' => 'Deck and carpentry', '/roof/i' => 'Roofing', '/paint|drywall/i' => 'Drywall and paint', '/tile/i' => 'Tile',
  ];
  foreach ($m as $re => $lb) if (preg_match($re, (string)$trade)) return $lb;
  return ucfirst(trim((string)$trade)) ?: 'Trade work';
}
function trades_allowance_guess($job, $t){
  // the quote's cost lines: the v3.5 costs page reads job.quote.base[].cost; match by trade words
  $words = array_filter(preg_split('/[^a-z]+/', strtolower((string)$t['trade'])), fn($w) => strlen($w) > 3);
  $best = null;
  foreach (($job['quote']['base'] ?? []) as $ln){
    $lab = strtolower((string)($ln['label'] ?? ($ln['name'] ?? ''))); $cost = tr_money($ln['cost'] ?? null);
    if ($cost === null || $cost <= 0) continue;
    foreach ($words as $w) if (str_contains($lab, $w)){ $best = $cost; break 2; }
  }
  return $best;
}

/* ------------------------------------------------------------------ the subcontract wording */
function trades_template_path(){ return tr_data_dir() . '/template.json'; }
function trades_template_load(){
  $p = trades_template_path();
  if (!is_file($p) && is_file(__DIR__ . '/trades_template.json')){ @copy(__DIR__ . '/trades_template.json', $p); @chmod($p, 0640); }
  $d = is_file($p) ? json_decode((string)file_get_contents($p), true) : null;
  if (!is_array($d) || empty($d['sections'])){ $d = json_decode((string)@file_get_contents(__DIR__ . '/trades_template.json'), true); }
  return is_array($d) ? $d : ['id' => 'subcontract-v1', 'title' => 'Subcontract Agreement', 'sections' => []];
}
function trades_template_save($d){ return function_exists('portal_write_json') ? portal_write_json(trades_template_path(), $d) : (bool)@file_put_contents(trades_template_path(), json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); }
function trades_template_fp($d){ return substr(hash('sha256', json_encode($d['sections'] ?? [])), 0, 8); }
function trades_merge_fields($job, $t){
  $P = ($t['partner'] !== '' && function_exists('load_partner')) ? load_partner($t['partner']) : null;
  $legal = (string)(($P['legal_name'] ?? '') ?: ($P['company'] ?? '') ?: $t['partner_name']);
  $addr = trim((string)($job['address'] ?? ($job['site']['address'] ?? ($job['name'] ?? ''))));
  return ['SUB_LEGAL_NAME' => $legal, 'SUB_SIGNER' => (string)($t['contact'] ?: $t['partner_name']), 'JOB_ADDRESS' => $addr, 'JOB_NAME' => (string)($job['name'] ?? ''),
          'PRICE' => tr_fmt2($t['price']), 'WINDOW' => tr_range($t['start'], $t['end']) ?: 'to be agreed', 'DATE' => date('F j, Y'), 'PAY_DAYS' => (string)($t['pay']['days'] ?? TRADES_PAY_DAYS),
          'NON_SOLICIT_MONTHS' => '18', 'TRADE' => (string)$t['trade'], 'CONTRACTOR' => 'FWF Construction LLC', 'SIGNATORY' => 'Farbod Farzan, Member', 'LICENSE' => 'Tennessee General Contractor License #75052'];
}
function trades_apply($text, $f){ return preg_replace_callback('/\{\{([A-Z_]+)\}\}/', fn($m) => $f[$m[1]] ?? $m[0], (string)$text); }
function trades_sections($job, $t){
  $tpl = trades_template_load(); $f = trades_merge_fields($job, $t); $out = [];
  foreach (($tpl['sections'] ?? []) as $s){
    $id = (string)($s['id'] ?? ''); if ($id === '') continue;
    $body = array_key_exists($id, $t['contract']['overrides'] ?? []) ? (string)$t['contract']['overrides'][$id] : (string)($s['body'] ?? '');
    $out[] = ['id' => $id, 'title' => trades_apply($s['title'] ?? '', $f), 'body' => trades_apply($body, $f), 'edited' => array_key_exists($id, $t['contract']['overrides'] ?? [])];
  }
  return $out;
}
function trades_build_contract(&$job, &$t){
  $tpl = trades_template_load();
  $t['contract']['template'] = (string)($tpl['id'] ?? 'subcontract-v1');
  $t['contract']['tpl_fp'] = trades_template_fp($tpl);
  $t['contract']['version'] = (int)($t['contract']['version'] ?? 0) + 1;
  if (in_array($t['stage'], ['awarded', 'contract_draft'], true)) $t['stage'] = 'contract_draft';
  trade_log($t, 'draft', 'Contract draft ' . $t['contract']['version'] . ' built from the scope');
}
function trades_contract_is_standard($t){ return empty($t['contract']['overrides']) && ($t['pay']['mode'] ?? 'end') === 'end' && count($t['pay']['draws'] ?? []) === 1; }

// The whole agreement as HTML (the sub reads this on the page; the same HTML goes to the PDF with the certificate page)
function trades_contract_html($job, $t, $forPdf = false){
  $f = trades_merge_fields($job, $t);
  $h = '<div class="trc">';
  $h .= '<div class="trc-head"><div class="trc-k">' . tr_h($f['CONTRACTOR']) . ' &middot; ' . tr_h($f['LICENSE']) . '</div><h1>Subcontract Agreement</h1>';
  $h .= '<div class="trc-m">' . tr_h($f['TRADE']) . ' &middot; ' . tr_h($f['JOB_ADDRESS']) . ' &middot; ' . tr_h($f['PRICE']) . '</div></div>';
  $h .= '<p class="trc-p">This agreement is between <b>' . tr_h($f['CONTRACTOR']) . '</b> (Wallaby, the contractor) and <b>' . tr_h($f['SUB_LEGAL_NAME']) . '</b> (the subcontractor) for the ' . tr_h(strtolower($f['TRADE'])) . ' work at ' . tr_h($f['JOB_ADDRESS']) . ', dated ' . tr_h($f['DATE']) . '.</p>';
  $n = 0;
  foreach (trades_sections($job, $t) as $s){
    $n++;
    $h .= '<h2 class="trc-h">' . $n . '. ' . tr_h($s['title']) . '</h2>';
    foreach (preg_split('/\n\s*\n/', trim($s['body'])) as $para){ $para = trim($para); if ($para === '') continue; $h .= '<p class="trc-p">' . nl2br(tr_h($para)) . '</p>'; }
  }
  // Exhibit A, written out as points (TR1.4)
  $h .= '<h2 class="trc-h trc-ex">Exhibit A &middot; Scope of works and price</h2>' . trades_scope_doc_html($job, $t);
  // Exhibit B
  $h .= '<h2 class="trc-h trc-ex">Exhibit B &middot; Payment</h2>';
  $draws = $t['pay']['draws'] ?? [];
  if (($t['pay']['mode'] ?? 'end') === 'end' || count($draws) <= 1){
    $h .= '<p class="trc-p">One payment of the full subcontract price, <b>' . tr_h($f['PRICE']) . '</b>, within ' . tr_h($f['PAY_DAYS']) . ' days after Wallaby signs off the work as complete and the subcontractor\'s final lien waiver has been received. Paid by QuickBooks bank transfer or by check. No deposit and no retainage.</p>';
  } else {
    $h .= '<table class="trc-t"><tr><th>Draw</th><th>When it is due</th><th style="text-align:right">Amount</th></tr>';
    foreach ($draws as $k => $d) $h .= '<tr><td>' . ($k + 1) . '</td><td>' . tr_h($d['label']) . '</td><td style="text-align:right">' . tr_h(tr_fmt2($d['amount'])) . '</td></tr>';
    $h .= '</table><p class="trc-p">Each draw is paid within ' . tr_h($f['PAY_DAYS']) . ' days of Wallaby approving it, against a conditional lien waiver for that draw; the final draw against the final, unconditional waiver. Paid by QuickBooks bank transfer or by check.</p>';
  }
  $h .= '<h2 class="trc-h trc-ex">Dates on site</h2><p class="trc-p">' . tr_h($f['WINDOW']) . '. Wallaby confirms the start at least two working days ahead; the subcontractor tells Wallaby at once of anything that moves it.</p>';
  if (($ax = trades_attach_html($job, $t, true)) !== '') $h .= '<h2 class="trc-h trc-ex">Exhibit C &middot; Attachments</h2><p class="trc-p">The drawings and documents below are part of this agreement. Where the scope says "per Attachment 1", it means the one listed here. They are on the subcontractor\'s job page.</p>' . $ax;
  $h .= '<h2 class="trc-h trc-ex">Plans and documents</h2><p class="trc-p">The plans, survey and bid request on the project page as of the date of this agreement. Always work from the current set on the page.</p>';
  $h .= trades_contract_sig_html($job, $t);
  $h .= '</div>';
  return $h;
}
// TR1.4: Exhibit A as the contract reads it: one point per line, details as sub-points, what is not included listed after
function trades_scope_points($text){ $out = []; foreach (preg_split('/\r?\n/', (string)$text) as $p){ $p = trim(preg_replace('/^\s*([-*\x{2022}]|\d+[.)])\s+/u', '', $p)); if ($p !== '') $out[] = $p; } return $out; }
function trades_scope_doc_html($job, $t){
  $f = trades_merge_fields($job, $t); $in = array_values(array_filter($t['scope'] ?? [], fn($l) => !empty($l['in'])));
  $atts = trades_attachments($t);
  $h = '<p class="trc-p">The subcontractor will do the following work at ' . tr_h($f['JOB_ADDRESS']) . ($atts ? ', per the attachments in Exhibit C' : '') . ':</p><ol class="trc-ol">';
  foreach ($in as $l){
    $pr = $l['price'] !== null && abs((float)$l['price']) >= 0.005 ? tr_fmt2($l['price']) : 'included';   // a credit line shows its minus figure
    $h .= '<li><span class="trc-pr">' . tr_h($pr) . '</span><b class="trc-c">' . tr_h($l['code']) . '</b> ' . tr_h($l['title']);
    $pts = trades_scope_points($l['included']); if ($pts) $h .= '<ul class="trc-ul">' . implode('', array_map(fn($p) => '<li>' . tr_h($p) . '</li>', $pts)) . '</ul>';
    $h .= '</li>';
  }
  $h .= '</ol>';
  $ex = []; foreach ($in as $l) foreach (trades_scope_points(str_replace(';', "\n", (string)$l['excluded'])) as $p) $ex[] = $p;
  $out = array_filter($t['scope'] ?? [], fn($l) => empty($l['in']) && empty($l['alt']));
  foreach ($out as $l) $ex[] = $l['title'];
  if ($ex) $h .= '<p class="trc-p" style="margin-top:8px"><b>Not part of this subcontract:</b></p><ul class="trc-ul trc-no">' . implode('', array_map(fn($p) => '<li>' . tr_h($p) . '</li>', array_values(array_unique($ex)))) . '</ul>';
  $alts = array_filter($t['scope'] ?? [], fn($l) => !empty($l['alt']) && empty($l['in']));
  if ($alts) $h .= '<p class="trc-p trc-alt">Priced as alternates, NOT part of this agreement unless added by a signed change order: ' . tr_h(implode('; ', array_map(fn($l) => $l['title'] . ' ' . tr_fmt0($l['price']), $alts))) . '</p>';
  $h .= '<p class="trc-p trc-tot2"><span class="trc-pr">' . tr_h($f['PRICE']) . '</span>Subcontract price</p>';
  return $h;
}
// TR1.4: start the lines again from the awarded bid (full wording), for a draft not sent yet
function trades_scope_reload(&$job, &$t){
  if (!in_array($t['stage'], ['awarded', 'contract_draft'], true)) return [false, 'The scope is locked once the contract is out. Take it back first.'];
  $r = (($t['bid'] ?? '') !== '' && function_exists('load_bid')) ? load_bid((string)$t['bid']) : null;
  if (!$r) return [false, 'The bid request this came from is gone, so there is nothing to reload from.'];
  $i = null; $aw = $r['awarded_to'] ?? null;
  if ($aw !== null && ($r['recipients'][(int)$aw]['partner'] ?? null) === $t['partner']) $i = (int)$aw;
  else foreach (($r['recipients'] ?? []) as $k => $rc) if (($rc['partner'] ?? '') === $t['partner'] && ($rc['status'] ?? '') === 'bid'){ $i = $k; break; }
  if ($i === null) return [false, 'Their bid was not found on the bid request. Nothing was changed.'];
  $t['scope'] = trades_scope_from_bid($r, $r['recipients'][$i]);
  trades_build_contract($job, $t);
  trade_log($t, 'scope', 'Lines reloaded from the bid: ' . count($t['scope']) . ' lines, ' . tr_fmt0(trades_scope_total($t)));
  return [true, 'Lines reloaded from their bid, word for word. Your earlier edits to the lines are gone.'];
}
// TR1.4: the signature block on its own, so the signed PDF can print it onto the frozen copy that was sent
function trades_contract_sig_html($job, $t){
  $f = trades_merge_fields($job, $t); $h = '';
  $h .= '<h2 class="trc-h trc-ex">Signatures</h2><table class="trc-sig"><tr>';
  $ss = $t['contract']['sub_signed'] ?? null; $fs = $t['contract']['fwf_signed'] ?? null;
  $sigImg = function($fn) use ($job, $t){ $p = tr_private_dir($job['slug'], $t['id']) . '/' . $fn; return ($fn && is_file($p)) ? '<img src="data:image/png;base64,' . base64_encode((string)file_get_contents($p)) . '" style="height:44px;display:block;margin-top:10px" alt="">' : ''; };
  $h .= '<td><div class="trc-sl">Subcontractor &middot; ' . tr_h($f['SUB_LEGAL_NAME']) . '</div>' . ($ss ? $sigImg($ss['png'] ?? '') . '<div class="trc-sn" style="margin-top:4px">' . tr_h($ss['name']) . ', ' . tr_h($ss['title']) . '</div><div class="trc-sd">Signed on the portal ' . tr_h(date('M j, Y g:i A', (int)$ss['ts'])) . '</div>' : '<div class="trc-blank">&nbsp;</div><div class="trc-sd">Not yet signed</div>') . '</td>';
  $h .= '<td><div class="trc-sl">' . tr_h($f['CONTRACTOR']) . ' &middot; ' . tr_h($f['SIGNATORY']) . '</div>' . ($fs ? $sigImg($fs['png'] ?? '') . '<div class="trc-sn" style="margin-top:4px">' . tr_h($fs['name']) . '</div><div class="trc-sd">Signed on the portal ' . tr_h(date('M j, Y g:i A', (int)$fs['ts'])) . '</div>' : '<div class="trc-blank">&nbsp;</div><div class="trc-sd">Signs after the subcontractor</div>') . '</td></tr></table>';
  return $h;
}
function trades_contract_css(){
  return '.trc-ol{margin:4px 0 8px;padding-left:0;list-style:none}.trc-ol>li{margin:0 0 7px;padding:0 0 6px;border-bottom:1px solid #f0e9dc;overflow:hidden}.trc-c{color:#7a5a2a;font-weight:700;margin-right:2px}.trc-pr{float:right;margin-left:14px;white-space:nowrap;color:#23271f}.trc-ul{margin:3px 0 0 24px;padding-left:14px}.trc-ul li{margin:1px 0}.trc-no{margin-left:0}.trc-tot2{font-weight:700;border-top:1px solid #b08850;padding-top:6px;overflow:hidden}' . '.trc{font-family:Carlito,Calibri,Jost,Arial,sans-serif;color:#23271f;font-size:11.5pt;line-height:1.5}.trc-head{border-bottom:1px solid #b08850;padding-bottom:8px;margin-bottom:12px}.trc-k{font-size:9pt;letter-spacing:.08em;text-transform:uppercase;color:#6b6f64}.trc h1{font-size:20pt;margin:4px 0 2px;color:#1b2a22;font-weight:600}.trc-m{font-size:10pt;color:#6b6f64}.trc-h{font-size:12.5pt;margin:16px 0 4px;color:#1b2a22}.trc-ex{page-break-before:auto;border-top:1px solid #e0d8c8;padding-top:10px}.trc-p{margin:0 0 8px}.trc-t{width:100%;border-collapse:collapse;font-size:10.5pt;margin:4px 0 8px}.trc-t th{text-align:left;font-size:8.5pt;letter-spacing:.06em;text-transform:uppercase;color:#6b6f64;border-bottom:1px solid #e0d8c8;padding:4px 6px}.trc-t td{padding:5px 6px;border-bottom:1px solid #f0e9dc;vertical-align:top}.trc-tot td{font-weight:700;border-top:1px solid #b08850}.trc-alt{font-size:9.5pt;color:#6b6f64}.trc-sig{width:100%;margin-top:10px}.trc-sig td{width:50%;vertical-align:top;padding:8px 10px 8px 0}.trc-sl{font-size:8.5pt;letter-spacing:.06em;text-transform:uppercase;color:#6b6f64}.trc-sn{font-size:13pt;margin-top:22px;border-bottom:1px solid #23271f;padding-bottom:3px}.trc-blank{height:36px;border-bottom:1px solid #23271f;margin-top:14px}.trc-sd{font-size:9pt;color:#6b6f64;margin-top:3px}';
}

/* ------------------------------------------------------------------ send, sign, countersign */
function trades_token_new(&$t){ $tok = bin2hex(random_bytes(24)); $t['token_hash'] = hash('sha256', $tok); return $tok; }
function trades_find_by_token($tok){
  if (!preg_match('/^[a-f0-9]{48}$/', (string)$tok)) return [null, null];
  $h = hash('sha256', $tok);
  foreach (jobs_index() as $slug){ $job = load_job($slug); if (!$job) continue; foreach (trades_all($job) as $t) if (hash_equals((string)$t['token_hash'], $h)) return [$job, $t]; }
  return [null, null];
}
function trades_sub_url($tok){ return tr_portal_url() . '/trades_sub.php?t=' . $tok; }
function trades_checks($job, $t){
  $P = ($t['partner'] !== '' && function_exists('load_partner')) ? load_partner($t['partner']) : null;
  $docs = trades_docs_status($P);
  if (tr_partner_blocked($t)) return [['approved', false, tr_blocked_msg($t)]];   // TR1.3
  return [
    ['scope', trades_scope_matches_bid($t), trades_scope_matches_bid($t) ? 'Scope matches their bid, ' . count(array_filter($t['scope'], fn($l) => !empty($l['in']))) . ' lines, nothing added or dropped.' : 'The scope was edited or differs from the bid. Read it before sending.'],
    ['docs', $docs['ok'], $docs['ok'] ? 'Paperwork is in and in date: ' . implode(', ', $docs['have']) . '.' : 'Paperwork missing: ' . implode(', ', $docs['missing']) . '. The sub is asked for it on the signing page.'],
    ['terms', trades_contract_is_standard($t), trades_contract_is_standard($t) ? 'Standard contract, your usual terms, one payment at the end.' : 'This contract has edited terms or split draws.'],
  ];
}
function trades_docs_status($P){
  $have = []; $missing = []; $exp = [];
  foreach (TRADES_SUB_DOCS as $k => $lb){
    $d = $P['docs'][$k] ?? [];
    $ok = !empty($d['ok']); $e = (int)($d['expires'] ?? 0);
    if ($ok && $e && $e < time()){ $ok = false; $exp[] = $lb; }
    if ($ok) $have[] = $lb; else $missing[] = $lb;
  }
  $un = is_array($P) && function_exists('partner_is_unapproved') && partner_is_unapproved($P);   // TR1.3
  if ($un) array_unshift($missing, 'Unapproved');
  return ['ok' => !$missing, 'have' => $have, 'missing' => $missing, 'expired' => $exp, 'unapproved' => $un];
}
function trades_send(&$job, &$t, $byWhom = ''){
  if (tr_partner_blocked($t)) return [false, tr_blocked_msg($t)];   // TR1.3
  if ($t['email'] === '' || !filter_var($t['email'], FILTER_VALIDATE_EMAIL)) return [false, 'The sub has no email address on their Trade partners card. Add one, then send.'];
  if (abs(trades_scope_total($t) - (float)$t['price']) > 0.5) return [false, 'The scope lines add up to ' . tr_fmt0(trades_scope_total($t)) . ' but the price is ' . tr_fmt0($t['price']) . '. Fix one of them, then send.'];
  if (!in_array($t['stage'], ['awarded', 'contract_draft', 'contract_sent'], true)) return [false, 'This contract has already been signed.'];
  $tok = trades_token_new($t);
  $t['contract']['sent'] = time(); $t['contract']['sent_by'] = $byWhom ?: tr_actor();
  $t['contract']['snapshot'] = trades_contract_html($job, $t);   // what they will sign, frozen
  $t['contract']['snapshot_sha'] = hash('sha256', $t['contract']['snapshot']);
  $t['stage'] = 'contract_sent'; $t['nudged'] = [];
  $url = trades_sub_url($tok);
  $first = tr_hi($t);
  $brand = function_exists('job_brand') ? (job_brand($job)['name'] ?? 'Wallaby Homes') : 'Wallaby Homes';
  $plain = "Hi $first,\n\nYour subcontract for the " . strtolower($t['trade']) . " work at " . ($job['name'] ?? 'the job') . " is ready to read and sign. It is built from your bid of " . tr_fmt0($t['price']) . ".\n\nOpen it here, read it on your phone, upload any paperwork we are missing, and sign:\n$url\n\nNothing is final until we have both signed. Questions, reply to this email or text me.\n\nThanks,\n" . tr_actor() . "\n$brand";
  $sent = trades_mail($t['email'], 'Your subcontract to sign: ' . $t['trade'] . ', ' . ($job['name'] ?? ''), $plain, $url, 'Read and sign', $brand);
  trade_log($t, 'sent', 'Contract sent to ' . $t['partner_name'] . ($sent ? '' : ' (email could not be sent, give them the link)'));
  log_activity($job, 'trade', 'You sent ' . $t['partner_name'] . ' their subcontract for ' . strtolower($t['trade']) . ' at ' . tr_fmt0($t['price']), 'You');
  $t['last_link'] = $url;   // kept so Winston can copy it if the email bounced; it is the only copy of the plain token
  return [true, 'Sent to ' . $t['partner_name'] . '. They read and sign it on their phone; you get an email when they do.'];
}
function trades_mail($to, $subject, $plain, $url = '', $button = '', $brand = 'Wallaby Homes'){
  if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
  if (function_exists('partner_email_bid_blocked') && partner_email_bid_blocked($to)){ $GLOBALS['TRADES_MAIL_BLOCKED'][] = ['to' => $to, 'subject' => $subject]; return false; }   // TR1.3
  tr_load_contract_libs();
  if (function_exists('cx4_email_html') && function_exists('cx4_mail')){
    $parts = array_map(fn($p) => '<p style="margin:0 0 12px">' . nl2br(tr_h($p)) . '</p>', array_filter(preg_split('/\n\s*\n/', str_replace($url, '', $plain))));
    $html = cx4_email_html($brand, $subject, $parts, $url !== '' ? [$url, $button ?: 'Open'] : null, 'WallabyPortal');
    return cx4_mail($to, $subject, $html, $plain, $brand);
  }
  return portal_notify($subject, $plain, ['to' => $to, 'heading' => $brand, 'sub' => 'Subcontract', 'intro' => $plain, 'cta' => $url !== '' ? [$url, $button ?: 'Open'] : null, 'sig' => true]);
}
function trades_notify_owner($job, $t, $subject, $text){
  $to = defined('PORTAL_OWNER_EMAIL') ? PORTAL_OWNER_EMAIL : 'winston@wallabyhomes.com';
  $link = tr_portal_url() . '/trades.php?job=' . rawurlencode($job['slug']) . '&t=' . rawurlencode($t['id']);
  return portal_notify($subject, $text . "\n\n" . $link, ['to' => $to, 'heading' => 'WallabyPortal', 'sub' => 'Trades', 'intro' => $text, 'cta' => [$link, 'Open the trade']]);
}
function trades_sub_sign(&$job, &$t, $name, $title, $pngDataUri, $ip = '', $lang = 'en'){
  if ($t['stage'] !== 'contract_sent') return [false, 'This contract is not open for signing.'];
  $name = tr_clean($name, 80); $title = tr_clean($title, 60);
  if (strlen($name) < 3) return [false, 'Please type your full legal name.'];
  $P = ($t['partner'] !== '' && function_exists('load_partner')) ? load_partner($t['partner']) : null;
  $docs = trades_docs_status($P);
  if (!$docs['ok']) return [false, 'Please upload ' . implode(' and ', $docs['missing']) . ' first.'];
  $png = trades_png_from_datauri($pngDataUri);
  if ($png === '') return [false, 'Please draw your signature in the box.'];
  $dir = tr_private_dir($job['slug'], $t['id']);
  $fn = 'sig-sub-' . time() . '.png';
  if (@file_put_contents($dir . '/' . $fn, $png) === false) return [false, 'Could not save the signature. Try again.'];
  @chmod($dir . '/' . $fn, 0640);
  $t['contract']['sub_signed'] = ['name' => $name, 'title' => $title ?: 'Owner', 'ts' => time(), 'ip' => substr((string)$ip, 0, 45), 'png' => $fn, 'lang' => $lang === 'es' ? 'es' : 'en', 'sha' => (string)($t['contract']['snapshot_sha'] ?? '')];
  $t['stage'] = 'sub_signed';
  trade_log($t, 'signed', $name . ' signed for ' . $t['partner_name'], $name);
  log_activity($job, 'trade', $t['partner_name'] . ' signed their subcontract for ' . strtolower($t['trade']) . '. Your signature is next.', $t['partner_name']);
  trades_notify_owner($job, $t, $t['partner_name'] . ' signed: ' . $t['trade'] . ', ' . ($job['name'] ?? ''), $name . ' signed the subcontract for ' . strtolower($t['trade']) . ' at ' . tr_fmt0($t['price']) . ". Countersign with one tap on the Trades tab.");
  return [true, 'Signed. Wallaby signs next; you both get the PDF.'];
}
function trades_fwf_sign(&$job, &$t, $pngDataUri = ''){
  if ($t['stage'] !== 'sub_signed') return [false, 'The sub has not signed yet.'];
  $png = trades_png_from_datauri($pngDataUri);
  tr_load_contract_libs();
  if ($png === '' && function_exists('cx4_mysig_has') && cx4_mysig_has()) $png = (string)@file_get_contents(cx4_mysig_path());
  if ($png === '') return [false, 'Draw your signature, or save your contract signature first (Contract documents, step 5).'];
  $dir = tr_private_dir($job['slug'], $t['id']);
  $fn = 'sig-fwf-' . time() . '.png'; @file_put_contents($dir . '/' . $fn, $png); @chmod($dir . '/' . $fn, 0640);
  $t['contract']['fwf_signed'] = ['name' => 'Farbod Farzan, Member', 'by' => tr_actor(), 'ts' => time(), 'png' => $fn];
  $t['stage'] = 'booked';
  trade_log($t, 'countersigned', 'Countersigned for FWF Construction LLC');
  $pdf = trades_pdf_write($job, $t);
  if ($pdf['ok']){ $t['contract']['pdf'] = $pdf['file']; $t['contract']['pdf_sha'] = $pdf['sha256']; trades_file_into_documents($job, $t, $pdf['path']); }
  else trade_log($t, 'pdf', 'Signed PDF could not be made: ' . $pdf['error'] . ' (press Make the PDF again later)');
  trades_sched_sync($job, $t);
  trades_team_add($job, $t);
  log_activity($job, 'trade', 'You countersigned ' . $t['partner_name'] . '\'s subcontract. ' . ucfirst(strtolower($t['trade'])) . ' is booked' . ($t['start'] ? ' for ' . tr_range($t['start'], $t['end']) : '') . '.', 'You');
  // the sub gets the PDF link
  $tok = trades_token_new($t);
  $first = tr_hi($t);
  $brand = function_exists('job_brand') ? (job_brand($job)['name'] ?? 'Wallaby Homes') : 'Wallaby Homes';
  $url = trades_sub_url($tok); $t['last_link'] = $url;
  trades_mail($t['email'], 'Fully signed: ' . $t['trade'] . ', ' . ($job['name'] ?? ''), "Hi $first,\n\nBoth sides have signed your subcontract for the " . strtolower($t['trade']) . " work" . ($t['start'] ? ', on site ' . tr_range($t['start'], $t['end']) : '') . ". Your page has the signed PDF, the scope, the plans and the site rules, and when the work is done you tell us from there:\n$url\n\nThanks,\n" . tr_actor() . "\n$brand", $url, 'Open your job page', $brand);
  return [true, 'Signed both ways. ' . ($pdf['ok'] ? 'The signed PDF is under Documents and the sub has it.' : 'The PDF could not be made yet: ' . $pdf['error'])];
}
/* ------------------------------------------------------------------ attachments (TR1.1)
   Drawings and documents for ONE sub: a marked-up plan showing where the work goes, a photo, a spec sheet.
   Kept in the trade's private folder, numbered Attachment 1, 2, 3 so the scope can say "per Attachment 1".
   The sub sees them on their page; the ones in before the contract went out are listed in it as Exhibit C. */
function trades_attachments($t){ $out = []; foreach (($t['attachments'] ?? []) as $a) if (is_array($a) && !empty($a['id']) && !empty($a['file'])) $out[] = $a; return $out; }
function trades_attach_path($job, $t, $a){ $f = basename((string)($a['file'] ?? '')); return $f === '' ? '' : tr_private_dir($job['slug'], $t['id']) . '/' . $f; }
function trades_attach_add(&$job, &$t, array $up, $label = '', $note = ''){
  if (in_array((int)($up['error'] ?? 0), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) return [false, 'That file is bigger than this server accepts (' . ini_get('upload_max_filesize') . '). Export it smaller and try again.'];   // TR1.3
  if (empty($up['tmp_name']) || !is_uploaded_file($up['tmp_name']) || (int)($up['error'] ?? 1) !== 0) return [false, 'No file came through. Pick a PDF, a photo or a drawing and try again.'];
  if ((int)$up['size'] > 25 * 1024 * 1024) return [false, 'That file is over 25 MB. Export it smaller and try again.'];
  $orig = (string)($up['name'] ?? 'file'); $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
  if (!in_array($ext, ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'heic'], true)) return [false, 'PDF, PNG, JPG, WEBP or HEIC only.'];
  $fi = new finfo(FILEINFO_MIME_TYPE); $mime = (string)$fi->file($up['tmp_name']);
  if (!in_array($mime, ['application/pdf', 'image/png', 'image/jpeg', 'image/webp', 'image/heic', 'image/heif'], true)) return [false, 'That file is not really a PDF or a picture.'];
  $n = count(trades_attachments($t)) + 1; $max = 0; foreach (trades_attachments($t) as $a) $max = max($max, (int)($a['n'] ?? 0)); $n = $max + 1;
  $id = tr_id('att'); $file = 'attachment-' . $n . '-' . $id . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
  $dest = tr_private_dir($job['slug'], $t['id']) . '/' . $file;
  if (!@move_uploaded_file($up['tmp_name'], $dest)) return [false, 'The server could not save the file.'];
  @chmod($dest, 0640);
  $label = tr_clean($label, 120); if ($label === '') $label = tr_clean(preg_replace('/\.[a-z0-9]+$/i', '', $orig), 120) ?: 'Attachment ' . $n;
  $a = ['id' => $id, 'n' => $n, 'label' => $label, 'note' => tr_clean($note, 600), 'file' => $file, 'orig' => tr_clean($orig, 160), 'ext' => $ext === 'jpeg' ? 'jpg' : $ext, 'added' => time(), 'by' => tr_actor(), 'after_send' => !in_array($t['stage'], ['awarded', 'contract_draft'], true)];
  $t['attachments'][] = $a;
  trade_log($t, 'attach', 'Attachment ' . $n . ' added: ' . $label . ($a['after_send'] ? ' (after the contract went out)' : ''));
  trade_put($job, $t); save_job($job);
  return [true, 'Attachment ' . $n . ' is on, "' . $label . '". Refer to it in the scope as "per Attachment ' . $n . '".'];
}
function trades_attach_remove(&$job, &$t, $aid){
  $keep = []; $gone = null;
  foreach (trades_attachments($t) as $a){ if ($a['id'] === $aid) $gone = $a; else $keep[] = $a; }
  if (!$gone) return [false, 'That attachment is not here.'];
  if (!in_array($t['stage'], ['awarded', 'contract_draft'], true) && empty($gone['after_send'])) return [false, 'Attachment ' . $gone['n'] . ' is part of the contract that went out. Take the contract back first, or add a newer attachment beside it.'];
  $p = trades_attach_path($job, $t, $gone); if ($p && is_file($p)) @unlink($p);
  $t['attachments'] = $keep; trade_log($t, 'attach', 'Attachment ' . $gone['n'] . ' removed: ' . $gone['label']);
  trade_put($job, $t); save_job($job);
  return [true, 'Attachment ' . $gone['n'] . ' removed.'];
}
function trades_attach_html($job, $t, $forContract = true){
  $rows = array_filter(trades_attachments($t), fn($a) => !$forContract || empty($a['after_send']));
  if (!$rows) return '';
  $h = '<table class="trc-t"><tr><th style="width:110px">Attachment</th><th>What it shows</th></tr>';
  foreach ($rows as $a) $h .= '<tr><td>Attachment ' . (int)$a['n'] . '</td><td><b>' . tr_h($a['label']) . '</b>' . ($a['note'] !== '' ? '<br>' . tr_h($a['note']) : '') . '<br><span style="color:#6b6f66;font-size:9pt">' . strtoupper(tr_h($a['ext'])) . ', added ' . tr_h(date('M j, Y', (int)$a['added'])) . '</span></td></tr>';
  return $h . '</table>';
}

function trades_png_from_datauri($d){
  $d = (string)$d; if (!str_starts_with($d, 'data:image/png;base64,')) return '';
  $png = base64_decode(substr($d, 22), true);
  if ($png === false || strlen($png) < 200 || strlen($png) > 400000 || substr($png, 1, 3) !== 'PNG') return '';
  return $png;
}
function trades_withdraw(&$job, &$t){
  if (!in_array($t['stage'], ['contract_sent'], true)) return [false, 'Only a contract that is out and unsigned can be taken back.'];
  $t['stage'] = 'contract_draft'; $t['token_hash'] = ''; $t['last_link'] = ''; unset($t['contract']['snapshot'], $t['contract']['snapshot_sha']);
  trade_log($t, 'withdrawn', 'Taken back before signing');
  return [true, 'Taken back. The sub\'s link no longer works. Edit and send again when ready.'];
}

/* ------------------------------------------------------------------ the signed PDF */
function trades_certificate_html($job, $t){
  $ss = $t['contract']['sub_signed'] ?? []; $fs = $t['contract']['fwf_signed'] ?? [];
  $dir = tr_private_dir($job['slug'], $t['id']);
  $img = function($fn) use ($dir){ $p = $dir . '/' . $fn; return ($fn && is_file($p)) ? '<img src="data:image/png;base64,' . base64_encode((string)file_get_contents($p)) . '" style="height:54px">' : ''; };
  $h = '<div style="page-break-before:always"></div><div class="trc"><div class="trc-head"><div class="trc-k">Signature certificate</div><h1>How this agreement was signed</h1><div class="trc-m">Subcontract Agreement &middot; ' . tr_h($t['trade']) . ' &middot; ' . tr_h($job['name'] ?? '') . '</div></div>';
  $h .= '<table class="trc-t"><tr><th>Who</th><th>Signed as</th><th>When</th><th>Signature</th></tr>';
  $h .= '<tr><td>' . tr_h($t['partner_name']) . '</td><td>' . tr_h(($ss['name'] ?? '') . ', ' . ($ss['title'] ?? '')) . '<br><span style="color:#6b6f64;font-size:9pt">on the Wallaby portal, link emailed to ' . tr_h($t['email']) . ', from ' . tr_h($ss['ip'] ?? '') . '</span></td><td>' . tr_h(!empty($ss['ts']) ? date('M j, Y g:i A T', (int)$ss['ts']) : '') . '</td><td>' . $img($ss['png'] ?? '') . '</td></tr>';
  $h .= '<tr><td>FWF Construction LLC</td><td>' . tr_h($fs['name'] ?? '') . '<br><span style="color:#6b6f64;font-size:9pt">pressed by ' . tr_h($fs['by'] ?? '') . ', signed in to the portal</span></td><td>' . tr_h(!empty($fs['ts']) ? date('M j, Y g:i A T', (int)$fs['ts']) : '') . '</td><td>' . $img($fs['png'] ?? '') . '</td></tr></table>';
  $h .= '<p class="trc-p" style="font-size:9.5pt;color:#6b6f64">Document fingerprint (SHA-256 of the agreement text as sent): ' . tr_h($t['contract']['snapshot_sha'] ?? '') . '. Both parties agreed to sign electronically; this record is kept by Wallaby with the signature images and the time of each signature.</p></div>';
  return $h;
}
function trades_pdf_write($job, $t){
  tr_load_contract_libs();   // TR1.3: defines CONTRACT_HOME the same way the client contracts do
  $home = defined('CONTRACT_HOME') ? CONTRACT_HOME : '/home/wallabyh/wallaby-contracts';
  if (!is_file($home . '/vendor/autoload.php')) return ['ok' => false, 'error' => 'The PDF library is not installed on the server.'];
  if (!class_exists('DOMDocument')) return ['ok' => false, 'error' => 'The PDF engine needs the PHP xml extension on this server (php-xml). Ask Web Developer, then press Make the signed PDF.'];
  // TR1.4: print the frozen copy the sub signed (the text the fingerprint is of), with the signed signature block in
  // place of the blank one; only a contract with no frozen copy is built fresh
  $snap = (string)($t['contract']['snapshot'] ?? ''); $mark = '<h2 class="trc-h trc-ex">Signatures</h2>'; $at = $snap !== '' ? strrpos($snap, $mark) : false;
  $body = $at !== false ? substr($snap, 0, $at) . trades_contract_sig_html($job, $t) . '</div>' : trades_contract_html($job, $t);
  $html = '<!doctype html><html><head><meta charset="utf-8"><style>@page{margin:54pt 48pt 60pt}body{margin:0}' . trades_contract_css() . '</style></head><body>' . $body . trades_certificate_html($job, $t) . '</body></html>';
  if (function_exists('contract_font_fix')) contract_font_fix();
  require_once $home . '/vendor/autoload.php';
  try {
    $o = new \Dompdf\Options();
    $o->set('fontDir', $home . '/fonts'); $o->set('fontCache', $home . '/fonts'); $o->set('tempDir', sys_get_temp_dir()); $o->set('chroot', [$home]);
    $o->set('isRemoteEnabled', false); $o->set('isPhpEnabled', false); $o->set('isHtml5ParserEnabled', true); $o->set('defaultFont', 'carlito'); $o->set('defaultPaperSize', 'letter');
    $pdf = new \Dompdf\Dompdf($o); $pdf->loadHtml($html, 'UTF-8'); $pdf->setPaper('letter', 'portrait'); $pdf->render();
    if (function_exists('contract_pdf_furniture')) contract_pdf_furniture($pdf, 'FWF Construction LLC  •  Subcontract Agreement  •  ' . $t['trade'], ($job['name'] ?? '') . '  •  SIGNED COPY');
    $bytes = $pdf->output();
  } catch (\Throwable $e){ return ['ok' => false, 'error' => 'The PDF engine stopped: ' . mb_substr($e->getMessage(), 0, 160)]; }
  if (strlen($bytes) < 1000 || substr($bytes, 0, 4) !== '%PDF') return ['ok' => false, 'error' => 'The PDF engine returned nothing usable.'];
  $dir = tr_private_dir($job['slug'], $t['id']);
  $fn = 'Subcontract-' . preg_replace('/[^A-Za-z0-9]+/', '-', $t['partner_name']) . '-SIGNED.pdf';
  $tmp = $dir . '/' . $fn . '.part';
  if (@file_put_contents($tmp, $bytes) === false || !@rename($tmp, $dir . '/' . $fn)) return ['ok' => false, 'error' => 'Could not write the signed PDF.'];
  @chmod($dir . '/' . $fn, 0640);
  return ['ok' => true, 'file' => $fn, 'path' => $dir . '/' . $fn, 'sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes)];
}
// a copy into the job's Documents, in an owner-only "Subcontracts" folder (files live off the website, served by ifile.php)
function trades_file_into_documents(&$job, $t, $srcPath){
  $si = null;
  foreach (($job['sections'] ?? []) as $k => $s) if (strcasecmp(trim((string)($s['name'] ?? '')), 'Subcontracts') === 0){ $si = $k; break; }
  if ($si === null){ $job['sections'][] = ['name' => 'Subcontracts', 'vis' => 'owner', 'items' => []]; $si = array_key_last($job['sections']); }
  $sec = $job['sections'][$si];
  $dir = function_exists('sec_files_dir') ? sec_files_dir($job['slug'], $sec) : job_private_dir($job['slug']);
  if (!is_dir($dir)) @mkdir($dir, 0750, true);
  $fn = basename($srcPath);
  $dest = $dir . '/' . $fn; $n = 1; while (is_file($dest)){ $n++; $dest = $dir . '/' . preg_replace('/\.pdf$/i', '', $fn) . '-' . $n . '.pdf'; }
  if (!@copy($srcPath, $dest)) return false;
  @chmod($dest, 0640);
  $job['sections'][$si]['items'][] = ['file' => basename($dest), 'label' => 'Subcontract, ' . $t['partner_name'] . ' (' . $t['trade'] . '), signed', 'rev' => '', 'date' => date('M j, Y'), 'size' => (int)@filesize($dest), 'type' => function_exists('item_kind') ? item_kind('pdf') : 'pdf', 'trade' => $t['id']];
  return true;
}

/* ------------------------------------------------------------------ schedule and team */
function trades_sched_status($t){
  $st = $t['stage'];
  if (in_array($st, ['done_claimed', 'signed_off', 'paid'], true)) return ['done', 'Done'];
  $today = date('Y-m-d');
  if (in_array($st, ['booked', 'working'], true)){
    if ($t['start'] !== '' && $t['end'] !== '' && $t['start'] <= $today && $today <= $t['end']) return ['now', 'On site'];
    return ['next', 'Booked'];
  }
  if (in_array($st, ['awarded', 'contract_draft', 'contract_sent', 'sub_signed'], true)) return ['next', 'Being booked'];
  return ['todo', 'Planned'];
}
function trades_sched_sync(&$job, $t){
  if (empty($t['client_visible'])){ trades_sched_remove($job, $t); return; }
  [$status, $when] = trades_sched_status($t);
  $who = $t['partner_name'] !== '' ? $t['partner_name'] . ' · Wallaby trade partner' : ucfirst($t['trade']) . ' crew to be confirmed';
  $row = ['title' => $t['client_label'] ?: trades_client_label_guess($t['trade']), 'who' => $who, 'when' => $when, 'note' => (string)$t['client_note'], 'status' => $status, 'milestone' => false, 'start' => $t['start'], 'end' => $t['end'] ?: $t['start'], 'trade' => $t['id']];
  foreach (($job['schedule'] ?? []) as $k => $s){ if (($s['trade'] ?? '') === $t['id']){ $job['schedule'][$k] = array_merge($s, $row); return; } }
  if ($t['start'] === '' && $t['end'] === '') return;   // nothing to put on a calendar yet
  $job['schedule'][] = $row;
}
function trades_sched_remove(&$job, $t){ foreach (($job['schedule'] ?? []) as $k => $s) if (($s['trade'] ?? '') === $t['id']) unset($job['schedule'][$k]); $job['schedule'] = array_values($job['schedule'] ?? []); }
function trades_team_add(&$job, $t){
  if (function_exists('partner_team_block') && partner_team_block((string)($t['partner'] ?? ''), (string)($t['email'] ?? ''))) return;   // TR1.3: v1.7
  foreach (($job['team'] ?? []) as $m) if (strcasecmp((string)($m['email'] ?? ''), $t['email']) === 0 && $t['email'] !== '') return;
  $job['team'][] = ['name' => $t['contact'] ?: $t['partner_name'], 'role' => $t['trade'] . ' · ' . $t['partner_name'], 'email' => $t['email'], 'phone' => $t['phone'], 'added' => date('M j, Y'), 'trade' => $t['id']];
}

/* ------------------------------------------------------------------ the sub says done; Winston signs off; waiver; paid */
function trades_claim_done(&$job, &$t, $note = '', array $files = []){
  if (!in_array($t['stage'], ['booked', 'working'], true)) return [false, 'This job is not open for a done report.'];
  $dir = tr_private_dir($job['slug'], $t['id']); $photos = $t['done']['photos'] ?? [];
  $n = is_array($files['name'] ?? null) ? count($files['name']) : 0;
  for ($k = 0; $k < $n && count($photos) < 8; $k++){
    if (($files['error'][$k] ?? 1) !== UPLOAD_ERR_OK || ($files['size'][$k] ?? 0) > 15 * 1048576) continue;
    $ext = strtolower(pathinfo((string)$files['name'][$k], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'heic', 'webp'], true)) continue;
    $fn = 'done-' . time() . '-' . substr(bin2hex(random_bytes(3)), 0, 5) . '.' . $ext;
    $ok = is_uploaded_file($files['tmp_name'][$k]) ? move_uploaded_file($files['tmp_name'][$k], $dir . '/' . $fn) : @copy($files['tmp_name'][$k], $dir . '/' . $fn);
    if ($ok){ @chmod($dir . '/' . $fn, 0640); $photos[] = $fn; }
  }
  $t['done'] = array_merge($t['done'] ?? [], ['claimed' => time(), 'note' => tr_clean($note, 600), 'photos' => $photos]);
  $t['stage'] = 'done_claimed';
  trade_log($t, 'done', $t['partner_name'] . ' says the work is done' . ($photos ? ', ' . count($photos) . ' photo' . (count($photos) === 1 ? '' : 's') : ''), $t['partner_name']);
  log_activity($job, 'trade', $t['partner_name'] . ' says the ' . strtolower($t['trade']) . ' work is done. Go and sign off.', $t['partner_name']);
  trades_sched_sync($job, $t);
  trades_notify_owner($job, $t, $t['partner_name'] . ' says done: ' . $t['trade'] . ', ' . ($job['name'] ?? ''), $t['partner_name'] . ' says the ' . strtolower($t['trade']) . ' work is finished' . ($note !== '' ? ': "' . tr_clean($note, 200) . '"' : '.') . "\n\nGo and look, then sign off (or post a punch list) on the Trades tab.");
  return [true, 'Thanks. Winston will come and look, then sign off. Your payment clock starts then.'];
}
function trades_punch(&$job, &$t, $items){
  if ($t['stage'] !== 'done_claimed') return [false, 'Nothing to punch yet.'];
  $list = array_values(array_filter(array_map(fn($s) => tr_clean($s, 200), (array)$items), fn($s) => $s !== ''));
  if (!$list) return [false, 'Type at least one item.'];
  $t['done']['punch'] = array_map(fn($s) => ['text' => $s, 'done' => false], $list);
  $t['stage'] = 'working'; $t['done']['punched'] = time();
  trade_log($t, 'punch', 'Punch list posted: ' . count($list) . ' item' . (count($list) === 1 ? '' : 's'));
  trades_sched_sync($job, $t);
  $tok = trades_token_new($t); $url = trades_sub_url($tok); $t['last_link'] = $url;
  $first = tr_hi($t);
  trades_mail($t['email'], 'A few things to finish: ' . $t['trade'] . ', ' . ($job['name'] ?? ''), "Hi $first,\n\nThanks for the done report. Before we sign off there are " . count($list) . " things to finish:\n\n- " . implode("\n- ", $list) . "\n\nTick them off on your page when done and we will come back:\n$url\n\nThanks,\n" . tr_actor(), $url, 'Open your job page');
  return [true, 'Punch list sent to ' . $t['partner_name'] . '.'];
}
function trades_sign_off(&$job, &$t){
  if (!in_array($t['stage'], ['done_claimed', 'working', 'booked'], true)) return [false, 'Nothing to sign off.'];
  $t['done']['signed_off'] = time(); $t['done']['by'] = tr_actor();
  $t['stage'] = 'signed_off';
  foreach (($t['pay']['draws'] ?? []) as $k => $d) if (($d['status'] ?? '') === 'not_due') $t['pay']['draws'][$k]['status'] = 'due';
  $t['pay']['due_by'] = date('Y-m-d', time() + ((int)($t['pay']['days'] ?? TRADES_PAY_DAYS)) * 86400);
  trade_log($t, 'signoff', 'Work signed off. Payment due by ' . tr_nice($t['pay']['due_by']) . ' once the final lien waiver is in');
  log_activity($job, 'trade', 'You signed off ' . $t['partner_name'] . '\'s ' . strtolower($t['trade']) . ' work. Pay by ' . tr_nice($t['pay']['due_by']) . ' once their final lien waiver is in.', 'You');
  trades_sched_sync($job, $t);
  $tok = trades_token_new($t); $url = trades_sub_url($tok); $t['last_link'] = $url;
  $first = tr_hi($t);
  trades_mail($t['email'], 'Signed off, one step to payment: ' . $t['trade'] . ', ' . ($job['name'] ?? ''), "Hi $first,\n\nGood work. The " . strtolower($t['trade']) . " work is signed off. Your payment of " . tr_fmt0(trades_owed($t)) . " goes out within " . (int)($t['pay']['days'] ?? TRADES_PAY_DAYS) . " days, as soon as your final lien waiver is in. Your page has a waiver filled in for you to print, sign and upload (or a photo of it is fine):\n$url\n\nThanks,\n" . tr_actor(), $url, 'Upload the waiver');
  return [true, 'Signed off. ' . $t['partner_name'] . ' has been asked for the final lien waiver; pay by ' . tr_nice($t['pay']['due_by']) . '.'];
}
function trades_waiver_store(&$job, &$t, array $file){
  if ($t['stage'] !== 'signed_off') return [false, 'The final waiver comes after Wallaby signs the work off.'];
  if (($file['error'] ?? 1) !== UPLOAD_ERR_OK || ($file['size'] ?? 0) > 15 * 1048576) return [false, 'That file did not upload. Try again.'];
  $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
  if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'heic', 'webp'], true)) return [false, 'PDF or a photo, please.'];
  $dir = tr_private_dir($job['slug'], $t['id']); $fn = 'waiver-final-' . time() . '.' . $ext;
  $ok = is_uploaded_file($file['tmp_name']) ? move_uploaded_file($file['tmp_name'], $dir . '/' . $fn) : @copy($file['tmp_name'], $dir . '/' . $fn);
  if (!$ok) return [false, 'Could not save the file.'];
  @chmod($dir . '/' . $fn, 0640);
  $t['done']['waiver'] = $fn; $t['done']['waiver_ts'] = time();
  if (!empty($t['pay']['draws'])) $t['pay']['draws'][array_key_last($t['pay']['draws'])]['waiver'] = $fn;
  trade_log($t, 'waiver', 'Final lien waiver uploaded', $t['partner_name']);
  log_activity($job, 'trade', $t['partner_name'] . ' uploaded their final lien waiver. Pay by ' . tr_nice($t['pay']['due_by'] ?? '') . '.', $t['partner_name']);
  trades_notify_owner($job, $t, 'Lien waiver in: ' . $t['partner_name'] . ', ' . ($job['name'] ?? ''), $t['partner_name'] . ' uploaded the final lien waiver for the ' . strtolower($t['trade']) . ' work. Pay ' . tr_fmt0(trades_owed($t)) . ' by ' . tr_nice($t['pay']['due_by'] ?? '') . '.');
  return [true, 'Got it. Thank you.'];
}
function trades_waiver_text($job, $t){
  $f = trades_merge_fields($job, $t);
  return "FINAL UNCONDITIONAL WAIVER AND RELEASE OF LIEN\n\nProject: " . $f['JOB_ADDRESS'] . "\nContractor: FWF Construction LLC\nSubcontractor: " . $f['SUB_LEGAL_NAME'] . "\nWork: " . $f['TRADE'] . " under the Subcontract Agreement dated " . tr_nice($t['contract']['sent'] ? date('Y-m-d', (int)$t['contract']['sent']) : date('Y-m-d'), true) . "\n\nOn receipt of final payment of " . tr_fmt2(trades_owed($t)) . ", the undersigned waives and releases any lien or claim of lien, and any right to a lien, against the Project and the Owner's property for all labor, services, equipment and material furnished by the undersigned, its suppliers and its subcontractors through the date below, and confirms that all of its suppliers and subcontractors on this Project have been or will be paid in full from that payment.\n\nThis waiver is given in exchange for payment after the work was furnished and is not an advance waiver.\n\nSigned: ______________________________   Name and title: ______________________________   Date: ______________\n\nFor " . $f['SUB_LEGAL_NAME'];
}
function trades_mark_paid(&$job, &$t, $amount, $date = '', $by = 'hand'){
  if (!in_array($t['stage'], ['booked', 'working', 'done_claimed', 'signed_off'], true)) return [false, 'Nothing to pay yet: the contract is not signed both ways.'];
  $amount = tr_money($amount); if ($amount === null || $amount <= 0) return [false, 'Type the amount paid.'];
  $t['pay']['payments'][] = ['amount' => $amount, 'date' => tr_ymd($date) ?: date('Y-m-d'), 'by' => $by, 'who' => tr_actor(), 'ts' => time()];
  trades_recalc_paid($job, $t);
  trade_log($t, 'paid', tr_fmt0($amount) . ' marked paid' . ($by === 'hand' ? ' by hand' : ' from QuickBooks'));
  return [true, tr_fmt0($amount) . ' recorded. ' . ($t['stage'] === 'paid' ? 'Paid in full.' : tr_fmt0(trades_owed($t)) . ' still owed.')];
}
function trades_recalc_paid(&$job, &$t){
  $hand = 0.0; foreach (($t['pay']['payments'] ?? []) as $p) $hand += (float)$p['amount'];
  $qb = trades_qb_paid($job, $t);
  $t['paid_total'] = round($hand + $qb['total'], 2); $t['paid_qb'] = $qb['total']; $t['paid_qb_rows'] = $qb['n'];
  if ($t['paid_total'] + 0.5 >= (float)$t['price'] && in_array($t['stage'], ['signed_off', 'done_claimed', 'working', 'booked'], true)){
    $t['stage'] = 'paid'; $t['pay']['paid_ts'] = time();
    foreach (($t['pay']['draws'] ?? []) as $k => $d) $t['pay']['draws'][$k]['status'] = 'paid';
    trade_log($t, 'paid', 'Paid in full, ' . tr_fmt0($t['paid_total']));
    log_activity($job, 'trade', $t['partner_name'] . ' has been paid in full for ' . strtolower($t['trade']) . ', ' . tr_fmt0($t['paid_total']) . '.', 'You');
    trades_sched_sync($job, $t);
  }
}
function trades_owed($t){ return max(0.0, round((float)$t['price'] - (float)($t['paid_total'] ?? 0), 2)); }
// QuickBooks, read only: purchases already in the v3.5 costs ledger for this job whose vendor matches the sub
function trades_qb_paid($job, $t){
  if (!function_exists('wc_ledger') || !function_exists('costs_enabled') || !costs_enabled()) return ['total' => 0.0, 'n' => 0, 'rows' => []];
  $vendor = strtolower(trim((string)($t['vendor'] ?: $t['partner_name']))); if ($vendor === '') return ['total' => 0.0, 'n' => 0, 'rows' => []];
  $norm = fn($s) => trim(preg_replace('/\b(llc|inc|co|company|corp|ltd)\b\.?/', '', preg_replace('/[^a-z0-9 ]+/', ' ', strtolower((string)$s))));
  $v = $norm($vendor); $total = 0.0; $n = 0; $rows = [];
  try { $led = wc_ledger(); } catch (\Throwable $e){ return ['total' => 0.0, 'n' => 0, 'rows' => []]; }
  foreach ((array)$led as $row){
    if (!is_array($row)) continue;
    if (($row['job'] ?? '') !== ($job['slug'] ?? '')) continue;
    $vn = $norm($row['vendor'] ?? ($row['name'] ?? ''));
    if ($v === '' || $vn === '' || !(str_contains($vn, $v) || str_contains($v, $vn))) continue;
    $amt = (float)($row['amount'] ?? 0); if ($amt <= 0) continue;
    $total += $amt; $n++; $rows[] = ['date' => (string)($row['date'] ?? ''), 'amount' => $amt, 'memo' => (string)($row['memo'] ?? '')];
  }
  return ['total' => round($total, 2), 'n' => $n, 'rows' => $rows];
}

/* ------------------------------------------------------------------ where it stands: the four-stage bar and the one sentence */
function trades_big($t){ return TRADES_BIG[$t['stage']] ?? 2; }
function trades_sentence($job, $t){
  $n = $t['partner_name']; $f = tr_who($t);
  switch ($t['stage']){
    case 'awarded': case 'contract_draft': return [($t['bid'] ?? '') !== '' ? 'Contract drafted from ' . $n . '\'s bid. Read it and send.' : 'Contract drafted for ' . $n . '. Read it and send.', 'you'];
    case 'contract_sent':
      $d = !empty($t['contract']['sent']) ? (int)floor((time() - $t['contract']['sent']) / 86400) : 0;
      return [($t['opened'] ? $n . ' opened it' : 'Sent to ' . $n) . ($d >= 1 ? ', ' . $d . ' day' . ($d === 1 ? '' : 's') . ' ago' : ' today') . ', not signed yet.', 'sub'];
    case 'sub_signed': return [$f . ' has signed. Your signature is next.', 'you'];
    case 'booked': return ['Signed both ways. Booked' . ($t['start'] ? ' for ' . tr_range($t['start'], $t['end']) : '') . '.', ''];
    case 'working': return [!empty($t['done']['punch']) ? 'Punch list out: ' . count(array_filter($t['done']['punch'], fn($p) => empty($p['done']))) . ' item' . (count($t['done']['punch']) === 1 ? '' : 's') . ' left.' : 'On site now.', 'sub'];
    case 'done_claimed': return [$n . ' says the work is done. Go and sign off.', 'you'];
    case 'signed_off':
      $w = !empty($t['done']['waiver']);
      return [$w ? 'Signed off, waiver in. Pay ' . tr_fmt0(trades_owed($t)) . ' by ' . tr_nice($t['pay']['due_by'] ?? '') . '.' : 'Signed off. Waiting on their final lien waiver, then pay by ' . tr_nice($t['pay']['due_by'] ?? '') . '.', $w ? 'you' : 'sub'];
    case 'paid': return ['Paid in full ' . (!empty($t['pay']['paid_ts']) ? tr_nice(date('Y-m-d', (int)$t['pay']['paid_ts'])) : '') . '.', ''];
  }
  return ['', ''];
}
// Rows for the Trades tab: awarded trades plus open bid requests that have no trade yet
function trades_rows($job){
  $rows = [];
  foreach (trades_all($job) as $t){
    [$s, $who] = trades_sentence($job, $t);
    $P = ($t['partner'] !== '' && function_exists('load_partner')) ? load_partner($t['partner']) : null;
    $docs = trades_docs_status($P);
    $rows[] = ['kind' => 'trade', 'id' => $t['id'], 'trade' => $t['trade'], 'sub' => $t['partner_name'], 'big' => trades_big($t), 'done' => $t['stage'] === 'paid', 'sentence' => $s, 'who' => $who,
               'price' => $t['price'], 'allow' => $t['allowance'], 'start' => $t['start'], 'end' => $t['end'], 'docs' => $docs, 'stage' => $t['stage'], 't' => $t, 'sort' => $t['start'] ?: '9999'];
  }
  if (function_exists('bids_all')){
    foreach (bids_all() as $r){
      if (($r['job'] ?? '') !== ($job['slug'] ?? '')) continue;
      if (($r['status'] ?? '') === 'awarded' && trade_find_by_bid($job, $r['id'])) continue;
      if (($r['status'] ?? '') === 'awarded'){   // TR1.4: awarded before Subcontracts was on, so no trade yet: say so, offer to make it
        $oi = trades_old_award($job, $r); $rc = $oi !== null ? $r['recipients'][$oi] : null;
        $P = ($rc && !empty($rc['partner']) && function_exists('load_partner')) ? load_partner($rc['partner']) : null;
        $when = !empty($r['awarded_ts']) ? ' ' . tr_nice(date('Y-m-d', (int)$r['awarded_ts'])) : '';
        $rows[] = ['kind' => $rc ? 'oldaward' : 'bid', 'id' => (string)$r['id'], 'trade' => (string)$r['trade'], 'sub' => $rc ? (string)$rc['name'] : 'Awarded', 'big' => $rc ? 2 : 1, 'done' => false,
                   'sentence' => $rc ? 'Awarded' . $when . ', before Subcontracts was on, so there is no contract yet. Make it from their bid.' : 'Awarded' . $when . '. Open the bid request to see who.', 'who' => $rc ? 'you' : '',
                   'price' => isset($r['awarded_amount']) ? round((float)$r['awarded_amount'], 2) : null, 'allow' => null, 'start' => '', 'end' => '', 'docs' => $rc ? trades_docs_status($P) : null, 'stage' => $rc ? 'awarded_old' : 'bid_out', 'bid' => $r, 'sort' => '9997'];
        continue;
      }
      if (in_array($r['status'] ?? '', ['closed'], true)) continue;
      $c = function_exists('bid_counts') ? bid_counts($r) : ['bid' => 0, 'total' => 0, 'replied' => 0];
      $bids = []; foreach (($r['recipients'] ?? []) as $rc) if (($rc['status'] ?? '') === 'bid') $bids[] = (float)($rc['bid']['total'] ?? 0);
      sort($bids);
      $due = function_exists('bid_due_label') ? bid_due_label($r) : '';
      if ($bids) $s = count($bids) . ' bid' . (count($bids) === 1 ? '' : 's') . ' in at ' . implode(' and ', array_map('tr_fmt0', array_slice($bids, 0, 3))) . '. Pick one' . ($due ? ' by ' . $due : '') . '.';
      elseif (($r['status'] ?? '') === 'draft') $s = 'Bid request drafted, not sent yet.';
      else $s = 'Out to ' . count($r['recipients'] ?? []) . ' sub' . (count($r['recipients'] ?? []) === 1 ? '' : 's') . '. Nothing back yet' . ($due ? ', due ' . $due : '') . '.';
      $rows[] = ['kind' => 'bid', 'id' => (string)$r['id'], 'trade' => (string)$r['trade'], 'sub' => $bids ? count($bids) . (count($bids) === 1 ? ' bid in' : ' bids in') : 'No sub yet', 'big' => 1, 'done' => false, 'sentence' => $s, 'who' => $bids ? 'you' : 'sub',
                 'price' => null, 'allow' => null, 'start' => '', 'end' => '', 'docs' => null, 'stage' => $bids ? 'bids_in' : 'bid_out', 'bid' => $r, 'sort' => '9998'];
    }
  }
  usort($rows, fn($a, $b) => strcmp($a['sort'], $b['sort']));
  return $rows;
}
// TR1.4: where a row on the Trades tab goes
function trades_row_href($job, $r){
  if ($r['kind'] === 'bid') return 'bids.php?id=' . rawurlencode($r['id']);
  if ($r['kind'] === 'oldaward') return 'trades.php?job=' . rawurlencode($job['slug']) . '&v=fromaward&bid=' . rawurlencode($r['id']);
  return 'trades.php?job=' . rawurlencode($job['slug']) . '&t=' . rawurlencode($r['id']);
}
function trades_needs_you($job){
  $out = [];
  foreach (trades_rows($job) as $r){
    if ($r['who'] !== 'you') continue;
    if ($r['kind'] === 'bid') $out[] = ['text' => 'Pick the ' . strtolower($r['trade']) . ' sub', 'sub' => $r['sentence'], 'btn' => 'Compare', 'href' => 'bids.php?id=' . rawurlencode($r['id']), 'primary' => false];
    elseif ($r['kind'] === 'oldaward') $out[] = ['text' => 'Make ' . $r['sub'] . '\'s contract', 'sub' => $r['trade'] . ' · awarded' . (!empty($r['bid']['awarded_ts']) ? ' ' . tr_nice(date('Y-m-d', (int)$r['bid']['awarded_ts'])) : '') . ' at ' . tr_fmt0($r['price']) . ', no contract yet', 'btn' => 'Make it', 'href' => trades_row_href($job, $r), 'primary' => true];   // TR1.4
    else {
      $t = $r['t']; $href = 'trades.php?job=' . rawurlencode($job['slug']) . '&t=' . rawurlencode($t['id']);
      if (in_array($t['stage'], ['awarded', 'contract_draft'], true)) $out[] = ['text' => 'Send ' . $t['partner_name'] . ' their contract', 'sub' => $r['trade'] . ' · draft ready', 'btn' => 'Open', 'href' => $href . '&v=contract', 'primary' => true];
      elseif ($t['stage'] === 'sub_signed') $out[] = ['text' => 'Sign the ' . strtolower($r['trade']) . ' contract', 'sub' => $t['partner_name'] . ' signed ' . tr_nice(date('Y-m-d', (int)$t['contract']['sub_signed']['ts'])), 'btn' => 'Sign', 'href' => $href . '&v=sign', 'primary' => true];
      elseif ($t['stage'] === 'done_claimed') $out[] = ['text' => 'Sign off ' . strtolower($r['trade']), 'sub' => $t['partner_name'] . ' says done ' . tr_nice(date('Y-m-d', (int)$t['done']['claimed'])), 'btn' => 'Look', 'href' => $href, 'primary' => true];
      elseif ($t['stage'] === 'signed_off') $out[] = ['text' => 'Pay ' . $t['partner_name'] . ' ' . tr_fmt0(trades_owed($t)), 'sub' => 'by ' . tr_nice($t['pay']['due_by'] ?? '') . ', waiver is in', 'btn' => 'Open', 'href' => $href, 'primary' => false];
    }
  }
  return $out;
}
function trades_buyout($job){
  $locked = 0.0; $allow = 0.0; $n = 0; $under = 0.0; $toBuy = 0; $allHave = true;
  foreach (trades_rows($job) as $r){
    if ($r['kind'] === 'oldaward'){ $locked += (float)$r['price']; $n++; $allHave = false; continue; }   // TR1.4: awarded, price is on the job
    if ($r['kind'] === 'trade'){ $locked += (float)$r['price']; $n++; if ($r['allow'] !== null){ $allow += (float)$r['allow']; $under += (float)$r['allow'] - (float)$r['price']; } else $allHave = false; }
    else $toBuy++;
  }
  $quoteAllow = trades_quote_trade_allowance($job);
  // the quote's planned trade cost if the Costs page has one; else the sum of matched allowances, but only when every trade matched one
  $a = $quoteAllow !== null ? $quoteAllow : (($n && $allHave && $allow > 0) ? round($allow, 2) : null);
  return ['locked' => round($locked, 2), 'n' => $n, 'to_buy' => $toBuy, 'allow' => $a, 'under' => $a !== null ? round($quoteAllow !== null ? $quoteAllow - $locked : $under, 2) : 0];
}
function trades_quote_trade_allowance($job){
  if (function_exists('wc_summary')){ try { $s = wc_summary($job); if (is_array($s) && isset($s['planned']) && (float)$s['planned'] > 0) return round((float)$s['planned'], 2); } catch (\Throwable $e){} }
  return null;
}
function trades_sequence_warnings($job){
  $w = [];
  $rows = array_filter(trades_rows($job), fn($r) => $r['kind'] === 'trade');
  foreach ($rows as $r){
    $t = $r['t'];
    if ($t['stage'] === 'paid') continue;
    if (in_array($t['stage'], ['awarded', 'contract_draft', 'contract_sent', 'sub_signed'], true) && $t['start'] !== '' && strtotime($t['start']) < time() + 7 * 86400) $w[] = ucfirst($t['trade']) . ' starts ' . tr_nice($t['start']) . ' and the contract is not signed yet.';
    if (($t['stage'] === 'signed_off') && !empty($t['pay']['due_by']) && $t['pay']['due_by'] < date('Y-m-d') && trades_owed($t) > 0) $w[] = $t['partner_name'] . ' was due to be paid by ' . tr_nice($t['pay']['due_by']) . '.';
  }
  $open = array_filter(trades_rows($job), fn($r) => $r['kind'] === 'bid');
  foreach ($open as $r){ $b = $r['bid']; if (preg_match('/fence|gate/i', (string)$b['trade'])) foreach (($job['schedule'] ?? []) as $s) if (preg_match('/fill|start ?up|swim/i', (string)($s['title'] ?? '')) && !empty($s['start']) && strtotime($s['start']) < time() + 21 * 86400) $w[] = 'The fence has no sub yet and ' . $s['title'] . ' is planned ' . tr_nice(tr_ymd($s['start'])) . '. The fence has to be done first.'; }
  return array_values(array_unique($w));
}

/* ------------------------------------------------------------------ Today, the morning email, nudges */
function trades_attention(){
  $out = ['you' => [], 'unsigned' => [], 'due' => [], 'expiring' => []];
  foreach (jobs_index() as $slug){
    $job = load_job($slug); if (!$job || !empty($job['archived'])) continue;
    $name = (string)($job['name'] ?? $slug);
    foreach (trades_needs_you($job) as $n){ $n['job'] = $name; $n['slug'] = $slug; $out['you'][] = $n; }
    foreach (trades_all($job) as $t){
      if ($t['stage'] === 'contract_sent' && !empty($t['contract']['sent']) && time() - $t['contract']['sent'] >= 2 * 86400) $out['unsigned'][] = ['job' => $name, 'slug' => $slug, 't' => $t, 'days' => (int)floor((time() - $t['contract']['sent']) / 86400)];
      if ($t['stage'] === 'signed_off' && !empty($t['pay']['due_by']) && $t['pay']['due_by'] <= date('Y-m-d', time() + 3 * 86400) && trades_owed($t) > 0) $out['due'][] = ['job' => $name, 'slug' => $slug, 't' => $t];
      if (in_array($t['stage'], ['booked', 'working'], true) && $t['partner'] !== '' && function_exists('load_partner')){ $P = load_partner($t['partner']); if ($P && function_exists('partner_docs_status')){ [$d, $tt, $warn] = partner_docs_status($P); if ($warn) $out['expiring'][] = ['job' => $name, 'slug' => $slug, 't' => $t, 'warn' => $warn]; } }
    }
  }
  return $out;
}
function trades_digest_sections(){
  $a = trades_attention(); $lines = [];
  foreach ($a['you'] as $n) $lines[] = $n['job'] . ': ' . $n['text'];
  foreach ($a['unsigned'] as $u) $lines[] = $u['job'] . ': ' . $u['t']['partner_name'] . ' has not signed the ' . strtolower($u['t']['trade']) . ' contract, ' . $u['days'] . ' days';
  foreach ($a['due'] as $d) $lines[] = $d['job'] . ': pay ' . $d['t']['partner_name'] . ' ' . tr_fmt0(trades_owed($d['t'])) . ' by ' . tr_nice($d['t']['pay']['due_by']);
  foreach ($a['expiring'] as $e) $lines[] = $e['job'] . ': ' . $e['t']['partner_name'] . ', ' . implode(', ', $e['warn']);
  return $lines ? [['Trades needing you', $lines]] : [];
}
// automatic nudges to a sub who has not signed, at 2 and 5 days (per trade: off with $t['nudge_off'])
function trades_run_nudges(){
  $stamp = tr_data_dir() . '/nudges.stamp';
  if (is_file($stamp) && filemtime($stamp) > time() - 6 * 3600) return 0;
  @touch($stamp); $n = 0;
  foreach (jobs_index() as $slug){
    $job = load_job($slug); if (!$job || !empty($job['archived'])) continue;
    $changed = false;
    foreach (trades_all($job) as $t){
      if ($t['stage'] !== 'contract_sent' || !empty($t['nudge_off']) || empty($t['contract']['sent']) || empty($t['last_link'])) continue;
      $days = (int)floor((time() - $t['contract']['sent']) / 86400);
      foreach (TRADES_NUDGE_DAYS as $d){
        if ($days >= $d && !in_array($d, $t['nudged'] ?? [], true)){
          $first = tr_hi($t);
          trades_mail($t['email'], 'Still to sign: ' . $t['trade'] . ', ' . ($job['name'] ?? ''), "Hi $first,\n\nA reminder that your subcontract for the " . strtolower($t['trade']) . " work is waiting for your signature" . ($t['start'] ? ', with a start of ' . tr_nice($t['start']) : '') . ":\n" . $t['last_link'] . "\n\nIf anything in it needs a change, reply to this email first.\n\nThanks,\nWinston", $t['last_link'], 'Read and sign');
          $t['nudged'][] = $d; trade_log($t, 'nudge', 'Reminder sent, day ' . $d, 'Portal'); trade_put($job, $t); $changed = true; $n++;
        }
      }
    }
    if ($changed) save_job($job);
  }
  return $n;
}

/* ------------------------------------------------------------------ owner edits */
function trades_update_scope(&$job, &$t, array $post){
  if (!in_array($t['stage'], ['awarded', 'contract_draft'], true)) return [false, 'The scope is locked once the contract is out. Take it back first.'];
  $lines = []; $n = 0;
  foreach (($post['sc'] ?? []) as $k => $in){
    if (!is_array($in)) continue;
    $title = tr_clean(str_replace("\r\n", "\n", (string)($in['title'] ?? '')), 1200); if ($title === '') continue;
    $n++;
    $old = $t['scope'][$k] ?? null;
    $price = tr_money($in['price'] ?? '');
    $inc = tr_clean(str_replace("\r\n", "\n", (string)($in['included'] ?? '')), 2000); $exc = tr_clean($in['excluded'] ?? '', 2000);
    $isIn = !empty($in['in']);
    $edited = !$old || $old['title'] !== $title || ($old['included'] ?? '') !== $inc || ($old['excluded'] ?? '') !== $exc || (($old['price'] ?? null) === null) !== ($price === null) || abs((float)($old['price'] ?? 0) - (float)$price) > 0.005 || (!empty($old['alt']) && $isIn !== !empty($old['in']));
    $lines[] = ['code' => 'A' . $n, 'title' => $title, 'included' => $inc, 'excluded' => $exc, 'price' => $price, 'bid_text' => $old['bid_text'] ?? '', 'from' => $old['from'] ?? '', 'edited' => ($old['edited'] ?? false) || $edited, 'alt' => $old['alt'] ?? false, 'in' => $isIn];
  }
  if (!$lines) return [false, 'Keep at least one scope line.'];
  $t['scope'] = $lines;
  $p = tr_money($post['price'] ?? ''); if ($p !== null && $p > 0) $t['price'] = $p;
  $t['start'] = tr_ymd($post['start'] ?? $t['start']); $t['end'] = tr_ymd($post['end'] ?? $t['end']);
  if (($t['pay']['mode'] ?? 'end') === 'end' && !empty($t['pay']['draws'])) $t['pay']['draws'][0]['amount'] = $t['price'];
  trades_build_contract($job, $t);
  trade_log($t, 'scope', 'Scope edited: ' . count($lines) . ' lines, ' . tr_fmt0(trades_scope_total($t)));
  trades_sched_sync($job, $t);
  return [true, 'Saved. ' . (abs(trades_scope_total($t) - (float)$t['price']) > 0.5 ? 'The lines add up to ' . tr_fmt0(trades_scope_total($t)) . ' against a price of ' . tr_fmt0($t['price']) . '; fix one before sending.' : 'Lines and price agree.')];
}
function trades_update_terms(&$job, &$t, $sectionId, $text){
  if (!in_array($t['stage'], ['awarded', 'contract_draft'], true)) return [false, 'Terms are locked once the contract is out.'];
  $tpl = trades_template_load(); $found = null; foreach (($tpl['sections'] ?? []) as $s) if (($s['id'] ?? '') === $sectionId) $found = $s;
  if (!$found) return [false, 'No such section.'];
  $text = tr_clean($text, 6000);
  if ($text === '' || $text === trim((string)$found['body'])) unset($t['contract']['overrides'][$sectionId]); else $t['contract']['overrides'][$sectionId] = $text;
  trades_build_contract($job, $t);
  trade_log($t, 'terms', ($text === '' || $text === trim((string)$found['body']) ? 'Section reset to the template: ' : 'Section edited for this contract only: ') . $found['title']);
  return [true, 'Saved.'];
}
function trades_update_pay(&$job, &$t, array $post){
  if (!in_array($t['stage'], ['awarded', 'contract_draft'], true)) return [false, 'Payment terms are locked once the contract is out.'];
  $days = max(1, min(60, (int)($post['days'] ?? TRADES_PAY_DAYS)));
  $mode = ($post['mode'] ?? 'end') === 'split' ? 'split' : 'end';
  if ($mode === 'end'){ $t['pay'] = ['mode' => 'end', 'days' => $days, 'draws' => [['label' => 'Work complete, Wallaby sign-off, final lien waiver in', 'amount' => $t['price'], 'status' => 'not_due', 'paid_date' => '', 'by' => '', 'waiver' => '']]]; }
  else {
    $draws = []; $sum = 0.0;
    foreach (($post['dr'] ?? []) as $d){ if (!is_array($d)) continue; $lb = tr_clean($d['label'] ?? '', 120); $am = tr_money($d['amount'] ?? ''); if ($lb === '' || $am === null || $am <= 0) continue; $draws[] = ['label' => $lb, 'amount' => $am, 'status' => 'not_due', 'paid_date' => '', 'by' => '', 'waiver' => '']; $sum += $am; }
    if (count($draws) < 2) return [false, 'A split needs at least two draws. Or choose one payment at the end.'];
    if (abs($sum - (float)$t['price']) > 0.5) return [false, 'The draws add up to ' . tr_fmt0($sum) . ', the price is ' . tr_fmt0($t['price']) . '.'];
    $last = &$draws[array_key_last($draws)]; if ((float)$last['amount'] > 0.05 * (float)$t['price'] + 0.5 && stripos($last['label'], 'sign') === false) $last['label'] .= ' (final, on sign-off)'; unset($last);
    $t['pay'] = ['mode' => 'split', 'days' => $days, 'draws' => $draws];
  }
  trades_build_contract($job, $t);
  trade_log($t, 'pay', $mode === 'end' ? 'Payment: one payment at the end, within ' . $days . ' days' : 'Payment split into ' . count($t['pay']['draws']) . ' draws');
  return [true, 'Payment terms saved.'];
}
function trades_update_client(&$job, &$t, array $post){
  $t['client_visible'] = !empty($post['client_visible']);
  $t['client_label'] = tr_clean($post['client_label'] ?? '', 90) ?: trades_client_label_guess($t['trade']);
  $t['client_note'] = tr_clean($post['client_note'] ?? '', 200);
  $t['vendor'] = tr_clean($post['vendor'] ?? $t['vendor'], 80);
  $t['nudge_off'] = !empty($post['nudge_off']);
  trades_sched_sync($job, $t);
  return [true, 'Saved. ' . ($t['client_visible'] ? 'The homeowner sees "' . $t['client_label'] . '" on their schedule.' : 'Hidden from the homeowner\'s schedule.')];
}

/* ------------------------------------------------------------------ the homeowner's page (no prices, no bids, ever) */
function trades_client_schedule_html($job){
  $best = null;
  foreach (trades_all($job) as $t){
    if (empty($t['client_visible']) || $t['start'] === '' || !in_array($t['stage'], ['booked', 'working'], true)) continue;
    if ($t['end'] !== '' && $t['end'] < date('Y-m-d')) continue;
    if ($best === null || $t['start'] < $best['start']) $best = $t;
  }
  if (!$best) return '';
  $d = strtotime($best['start']); $days = (int)ceil(($d - strtotime('today')) / 86400);
  $when = $days <= 0 ? 'now' : ($days === 1 ? 'tomorrow' : date('l', $d) . ', ' . date('M j', $d));
  $len = ($best['end'] !== '' && $best['end'] !== $best['start']) ? ', ' . (int)round((strtotime($best['end']) - $d) / 86400 + 1) . ' days' : '';
  return '<div style="display:flex;align-items:center;gap:16px;background:#fbf9f4;border:1px solid #e0d8c8;border-radius:12px;padding:12px 16px;margin:8px 0 10px"><div style="width:52px;height:52px;border-radius:12px;background:#e4eee6;display:flex;flex-direction:column;align-items:center;justify-content:center;flex-shrink:0"><span style="font-size:11px;letter-spacing:.06em;text-transform:uppercase;font-weight:600;color:#2c6437">' . tr_h(date('D', $d)) . '</span><span style="font-family:\'Cormorant Garamond\',serif;font-weight:600;font-size:22px;color:#1b2a22;line-height:1">' . tr_h(date('j', $d)) . '</span></div><div><div style="font-weight:600">Next on site: ' . tr_h(strtolower($best['client_label'] ?: $best['trade'])) . ', ' . tr_h($when) . tr_h($len) . '</div><div style="font-size:14px;color:#6b6f64">' . tr_h($best['partner_name']) . ', a Wallaby trade partner.' . ($best['client_note'] !== '' ? ' ' . tr_h($best['client_note']) : '') . '</div></div></div>';
}
function trades_client_legend_html($job){
  $any = false; foreach (trades_all($job) as $t) if (!empty($t['client_visible'])) $any = true;
  if (!$any) return '';
  return '<div style="font-size:13px;color:#6b6f64;margin:8px 2px 0;line-height:1.6"><b style="color:#2c6437">Booked</b> means the crew has signed on with Wallaby for those dates. <b style="color:#7a5a2a">Being booked</b> means they are chosen and the paperwork is in progress. Every crew on your project works for Wallaby, is insured, and leaves the site clean each day. Anything you want changed, tell Winston, not the crew.</div>';
}
