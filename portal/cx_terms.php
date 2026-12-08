<?php
/* cx_terms.php (pack CX5) - what this agreement says for this job, and the agreement as one download.
   Winston's picks on 8 Oct 2026 (A, D2, T2, P1):

     - Exhibit C is the signed quote, line by line and in its own words (the old one printed the pool line and a
       total). A snapshot of the quote is kept with each version at Generate (vals CX_SCOPE), so a version always
       prints the quote it was made from.
     - D2: per job in step 5, who repairs the access route and the driveway. "We repair it" replaces the driveway
       paragraph in Section 10 with one that says the repair is part of the Work and names what is restored, drops
       the Section 20 line about access damage, and changes the client's driveway tick.
     - T2: per job in step 5, the planned start on site and when the Shell is ordered. It prints in Section 14 and
       in the table at the top of the agreement, and Section 14 no longer says the Shell is ordered at signing.
     - P1: the client's own proposal can be an exhibit (G on a pool job), below everything else in Section 3.
     - Room design A: summary cards above the agreement in the signing room (cx5_room_cards).
     - One download: a summary page at the front of the agreement PDF, and in the browser (cx_book.js with the
       portal's own copy of pdf-lib) the agreement, the drawings and the proposal joined into one PDF, the
       signature certificate last.

   Everything here keys off what a version carries. A version generated before this pack has no CX_SCOPE and no
   access or timing in its CX record, so it prints, shows and signs exactly as it did.
   Loaded by cx_lib.php. Nothing here runs on its own. All new wording is a draft for the attorney.
   CX5_WORDING is kept with every version made with this pack (vals CX5_W). Change it whenever any wording in this
   file changes: a version made from the older wording is then "updated, call the office" in the room and cannot be
   released, the same way CX3's template fingerprint works, so nothing signed ever reads differently from what was sent. */

if (!function_exists('cx5_terms')) {

if (!defined('CX5_LEAD_DEFAULT')) define('CX5_LEAD_DEFAULT', '6 to 8 weeks');
if (!defined('CX5_WORDING')) define('CX5_WORDING', 'cx5-2026-10-08');
// The sentences this pack edits or finds, exactly as the template has them. If the template changes, step 5 says so
// and Generate is refused for the setting that needs them (cx5_checks); nothing is ever half applied.
if (!defined('CX5_T2_OLD')) define('CX5_T2_OLD', 'will place the order promptly once the draw due on signing has been paid');
if (!defined('CX5_T2_NEW')) define('CX5_T2_NEW', 'will place the order at the time set out above, once the draw due on signing has been paid');
if (!defined('CX5_D2_BULLET')) define('CX5_D2_BULLET', 'Repair of the access damage that Section 10 makes Owner');

function cx5_h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
// One line of typed text: spaces tidied, no merge-field braces, no full stop at the end (it goes inside a sentence).
function cx5_clip($s, $n){
  $s = trim(preg_replace('/\s+/u', ' ', str_replace(['{', '}'], '', (string)$s)));
  $s = rtrim($s, " .");
  return function_exists('mb_substr') ? mb_substr($s, 0, $n) : substr($s, 0, $n);
}
function cx5_wording_stale($vals){ return is_array($vals) && !empty($vals['CX5_W']) && (string)$vals['CX5_W'] !== CX5_WORDING; }
function cx5_lcfirst($s){ return function_exists('mb_strtolower') ? mb_strtolower(mb_substr($s, 0, 1)) . mb_substr($s, 1) : lcfirst($s); }

/* ------------------------------------------------------------------ the per-job terms, as saved in step 5 */
function cx5_access($rec){
  $a = (is_array($rec) && is_array($rec['access'] ?? null)) ? $rec['access'] : [];
  return ['mode' => (($a['mode'] ?? '') === 'ours') ? 'ours' : 'owner', 'text' => cx5_clip($a['text'] ?? '', 300)];
}
function cx5_timing($rec){
  $t = (is_array($rec) && is_array($rec['timing'] ?? null)) ? $rec['timing'] : [];
  return ['start' => cx5_clip($t['start'] ?? '', 60), 'lead' => cx5_clip($t['lead'] ?? '', 40)];
}
// What a record says, or null for a record saved before this pack (it then prints the template as it is).
function cx5_terms($rec){
  if (!is_array($rec) || (!isset($rec['access']) && !isset($rec['timing']))) return null;
  return ['access' => cx5_access($rec), 'timing' => cx5_timing($rec)];
}
function cx5_ours($t){ return is_array($t) && $t['access']['mode'] === 'ours'; }
function cx5_dated($t){ return is_array($t) && $t['timing']['start'] !== ''; }
function cx5_restore_hint(){ return 'the driveway, curbs, sidewalks, lawn, planting, irrigation and fences along the access route'; }

// "in early February 2027", "on February 8, 2027": the start as it reads inside a sentence.
function cx5_start_phrase($start){
  $s = trim((string)$start);
  if ($s === '') return '';
  $mon = 'January|February|March|April|May|June|July|August|September|October|November|December|Jan|Feb|Mar|Apr|Jun|Jul|Aug|Sept|Sep|Oct|Nov|Dec';
  if (preg_match('/^(early|mid|late|the|around|about|in|on|by|during)\b/i', $s, $m)) $s = strtolower($m[1]) . substr($s, strlen($m[1]));   // "EARLY February" reads "early February"
  if (preg_match('/^(in|on|by|during|around|about)\b/', $s)) return $s;
  if (preg_match('/^(' . $mon . ')\.?\s+\d{1,2}(st|nd|rd|th)?\b/i', $s)) return 'on ' . $s;
  return 'in ' . $s;
}
// Section 14, the new paragraph.
function cx5_t2_text($t){
  $tm = $t['timing'];
  $s = 'Work on site is planned to start ' . cx5_start_phrase($tm['start']) . ', once the permit has been issued (see Section 15). ';
  $s .= $tm['lead'] !== '' ? 'Contractor will order the Shell and the pool equipment about ' . $tm['lead'] . ' before the planned start, so that they arrive in time for it, '
                           : 'Contractor will order the Shell and the pool equipment in time for the planned start, ';
  return $s . 'and will confirm the start date with Owner in writing at least two weeks before work on site begins.';
}
// The row added to the table at the top of the agreement.
function cx5_t2_row_text($t){ return 'Planned to start ' . cx5_start_phrase($t['timing']['start']) . ', once the permit has been issued. See Section 14.'; }
// Exhibit B's lead time, when Winston left it empty and the job has a planned start.
function cx5_t2_lead_cell($t){ return $t['timing']['lead'] !== '' ? 'Ordered about ' . $t['timing']['lead'] . ' before the planned start. See Section 14.' : 'Ordered in time for the planned start. See Section 14.'; }
function cx5_t2_lead_short($t){ return $t['timing']['lead'] !== '' ? 'ordered about ' . $t['timing']['lead'] . ' before the planned start' : 'ordered in time for the planned start'; }
// Section 10, the driveway paragraph, when the repair is part of this job.
function cx5_d2_text($t){
  $what = $t['access']['text'] !== '' ? $t['access']['text'] : cx5_restore_hint();
  return 'Driveways and the access route. The crane, the delivery truck and Contractor’s equipment can crack or mark a driveway and rut a lawn on the way to the pool location, however carefully they are driven. '
    . 'On this Project, and despite anything in Section 2 or Section 20, repairing that damage is part of the Work and is included in the Contract Price. After the Work, Contractor will restore ' . $what
    . ' to a condition reasonably matching the photographs of the access route taken under this Section. '
    . 'This covers damage caused by the crane, the delivery truck or Contractor’s equipment along the agreed access route and where the crane is set up. '
    . 'It does not cover damage that the photographs show was already there, or damage caused by Owner or by others.';
}
function cx5_d2_ack(){ return 'I agree the route is photographed before the crane, and the contractor repairs it after.'; }

/* The blocks of the template as this job prints them (called from cx_doc_blocks for every block).
   Returns the blocks to print in its place: none, itself (perhaps changed), or a new paragraph and itself. */
function cx5_block($b, $t){
  $tx = (string)($b['text'] ?? '');
  if (cx5_ours($t)) {
    if (($b['ack'] ?? '') === 'driveway') { $b['text'] = cx5_d2_text($t); $b['ack_text'] = cx5_d2_ack(); return [$b]; }
    if (($b['t'] ?? '') === 'b' && strpos($tx, CX5_D2_BULLET) === 0) return [];
  }
  if (cx5_dated($t)) {
    if (($b['t'] ?? 'p') === 'p' && strpos($tx, CX5_T2_OLD) !== false) {
      $b['text'] = str_replace(CX5_T2_OLD, CX5_T2_NEW, $tx);
      return [['t' => 'p', 'text' => cx5_t2_text($t)], $b];
    }
    if (($b['t'] ?? '') === 'table' && cx5_is_top_table($b)) {
      $rows = $b['rows']; $last = end($rows);
      $row = $last; $row['cells'][0]['text'] = 'Start on site'; $row['cells'][1]['text'] = cx5_t2_row_text($t);
      $b['rows'][] = $row;
      return [$b];
    }
  }
  return [$b];
}
// The table at the top of the agreement: two columns, a "Contract Price" row.
function cx5_is_top_table($b){
  if (($b['t'] ?? '') !== 'table') return false;
  foreach ((array)($b['rows'] ?? []) as $r) if (count((array)($r['cells'] ?? [])) === 2 && trim((string)($r['cells'][0]['text'] ?? '')) === 'Contract Price') return true;
  return false;
}
// The tick the client gives for this version (cx_ack_items): the driveway tick changes with D2.
function cx5_ack_override($items, $vals){
  $t = cx5_terms(cx_record($vals));
  if (!cx5_ours($t)) return $items;
  foreach ($items as &$a) if ($a['key'] === 'driveway') $a['text'] = cx5_d2_ack();
  unset($a);
  return $items;
}
// Whether the template still says what each setting edits: ['d2' => bool, 't2' => bool].
function cx5_tpl_ok($cid){
  static $memo = [];
  if (isset($memo[$cid])) return $memo[$cid];
  $doc = function_exists('contract_load') ? contract_load((string)$cid) : null;
  $drv = false; $bul = false; $old = false; $top = false;
  foreach ((array)($doc['blocks'] ?? []) as $b) {
    $tx = (string)($b['text'] ?? '');
    if (($b['ack'] ?? '') === 'driveway') $drv = true;
    if (($b['t'] ?? '') === 'b' && strpos($tx, CX5_D2_BULLET) === 0) $bul = true;
    if (($b['t'] ?? 'p') === 'p' && strpos($tx, CX5_T2_OLD) !== false) $old = true;
    if (cx5_is_top_table($b)) $top = true;
  }
  return $memo[$cid] = ['d2' => $drv && $bul, 't2' => $old && $top];
}
// What the template must still say for a setting to work. [] when it does, else the parts that changed.
function cx5_tpl_gaps($cid, $t){
  if (!$t) return [];
  $ok = cx5_tpl_ok($cid); $out = [];
  if (cx5_ours($t) && !$ok['d2']) $out[] = 'Section 10 or 20';
  if (cx5_dated($t) && !$ok['t2']) $out[] = 'Section 14 or the table at the top';
  return $out;
}

/* ------------------------------------------------------------------ step 5: the checks for these settings
   Mirrored in cx_step.js. $vals are the contract's values (for the draw that is due on signing). */
function cx5_checks($cid, $rec, $vals, $job = null){
  $t = cx5_terms($rec); $out = [];
  $add = function($level, $title, $sub = '') use (&$out){ $out[] = ['level' => $level, 'title' => $title, 'sub' => $sub]; };
  if (cx5_ours($t)) {
    if ($t['access']['text'] === '') $add('block', 'Say what we repair', 'In Driveway and access route, type what you restore after the crane, for example: ' . cx5_restore_hint() . '.');
    else $add('ok', 'Driveway: we repair it', 'We restore ' . $t['access']['text'] . '.');
  }
  if (cx5_dated($t)) {
    $add('ok', 'Start on site: ' . $t['timing']['start'], $t['timing']['lead'] !== '' ? 'Shell ordered about ' . $t['timing']['lead'] . ' before the start' : 'Shell ordered in time for the start');
    if (!cx5_start_dated($t['timing']['start'])) $add('warn', 'The planned start has no month or year', 'Type it the way it should read in the agreement, for example Early February 2027.');
    $bl = trim((string)($rec['shell']['lead'] ?? ''));
    if ($bl !== '' && $t['timing']['lead'] !== '' && strcasecmp($bl, $t['timing']['lead']) !== 0) $add('warn', 'Check the shell lead time against the order date', 'Exhibit B says the lead time is ' . $bl . '. Section 14 orders the shell about ' . $t['timing']['lead'] . ' before the start. Make sure it arrives in time, or leave Exhibit B\'s lead time empty so it follows the start.');
  }
  if (cx5_dated($t) && ($d = cx5_draw_orders($vals)) !== null) $add('block', 'Draw ' . $d . ' says it orders the shell at signing', 'With a planned start, the shell is ordered later. Press Use this wording in Timing, or change the words of draw ' . $d . ' in step 4.');
  // what Exhibit C will print, checked against the agreement around it
  $sc = (is_array($job) && cx5_scope_slot($cid)) ? cx5_scope_snapshot($job, $vals, $cid) : null;
  if ($sc && !empty($sc['dp_inc'])) $add('warn', 'The quote includes design and permitting', 'Exhibit C will say so. The Recitals and Section 15 treat design and permitting as a separate agreement. Make the Recitals match before you send it.');
  if ($sc) { $sum = $sc['base']; foreach ($sc['opts'] as $o) $sum += $o['price']; if (abs($sum - $sc['total']) > 0.5) $add('warn', 'The quote lines do not add up to its total', 'The pool ' . cx5_money($sc['base']) . ' and the options come to ' . cx5_money($sum) . '; the signed total is ' . cx5_money($sc['total']) . '. Exhibit C prints both. Check the quote.'); }
  foreach (cx5_tpl_gaps($cid, $t) as $g) $add('block', 'The template wording has changed (' . $g . ')', 'This setting cannot be written into the agreement until cx_terms.php is updated. Ask Claude, or switch the setting back to standard.');
  return $out;
}
// The number of a draw due on signing whose words say the shell (or anything) is ordered then, else null.
function cx5_draw_orders($vals){
  if ((($vals['PAY_MODE'] ?? 'draws') === 'full')) return null;
  $rows = function_exists('contract_json_val') ? contract_json_val($vals, 'DRAW_ROWS') : [];
  $n = 0;
  foreach ((array)$rows as $r) {
    $n++;
    if (!preg_match('/\bsign(ing|ed)?\b/i', (string)($r['trigger'] ?? ''))) continue;   // due on signing ("design" is not)
    $w = preg_replace('/\bin order to\b/i', '', (string)($r['trigger'] ?? '') . ' ' . (string)($r['what'] ?? ''));
    if (preg_match('/\b(order|orders|ordered|ordering|factory)\b/i', $w) && !preg_match('/before the (planned )?start/i', $w)) return $n;   // "ordered about 6 to 8 weeks before the start" is the new wording
  }
  return null;
}
// A start Winston typed that names a month, a season or a year (so it reads as a time in the agreement).
function cx5_start_dated($s){ return (bool)preg_match('/\b(19|20)\d\d\b|\b(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\b|\b(spring|summer|fall|autumn|winter)\b/i', (string)$s); }
function cx5_draw_words($t){
  $lead = $t['timing']['lead'] !== '' ? $t['timing']['lead'] : CX5_LEAD_DEFAULT;
  return 'Holds the start date and the crane booking, and pays toward the Shell, which is ordered about ' . $lead . ' before the start';
}

/* ------------------------------------------------------------------ Exhibit C, from the signed quote
   The standard inclusions MIRROR qs_doc_html() in quote_signed_lib.php (and inclusionsHTML() in quote_lib.php):
   they are what the client saw and signed, so they are copied into the snapshot word for word. */
function cx5_std_inclusions($fiber){
  if ($fiber) $incl = [
    ['Structure & shell', ['Precision-moulded fibreglass shell with a colour-matched gelcoat finish and ceramic-core construction - strong, smooth and naturally algae-resistant', 'Non-corrosive composite fibreglass exoskeleton that reinforces the shell and lets it be installed in-ground, semi in-ground or fully above ground', 'On above-ground installs your equipment mounts neatly underneath the pool - saving yard space and keeping the plumbing hidden', '25-year structural warranty on the shell, plus a 7-year interior surface warranty']],
    ['Plumbing & circulation', ['AquaStar 7" fibreglass skimmer box, flush-fitted to the shell', 'Two AquaStar directional return jets for even circulation and fast water turnover', 'AquaStar 2" 3-way and 2-way valves for full control of flow and any future add-ons']],
    ['Equipment - Essentials package, included', ['1HP 230V variable-speed high-efficiency pump', 'Hayward SwimClear C100S cartridge filter', 'Spa Electrics Atom colour LED light with colour controller', 'Flippin Frog mineral sanitiser']],
    ['Start-up & chemicals', ['Salt / mineral start-up charge', 'Chlorine, stabiliser and full water-balancing chemicals (pH, alkalinity, calcium)', 'Complete first fill and water start-up - swim-ready at handover']],
  ];
  else $incl = [
    ['Structure & shell', ['Engineered pre-cast concrete shell, cast in a controlled factory and delivered and set complete by crane - no liner and no on-site joints to fail', 'Monolithic single-piece concrete construction with built-in bench seating', 'ecoFINISH interior coating in your choice of colour - Kona Coast, Sahara Sand, Mediterranean Blue, Blue Lagoon, Grey Reef or French Grey', '10-year structural warranty, built for a 30-year service life with normal care']],
    ['Plumbing & circulation', ['Skimmer box set in the best position for your pool - Plungie allows flexible skimmer locations', 'Directional return jets for even circulation and fast water turnover', '3-way and 2-way valves for full control of flow and any future add-ons', 'Built-in hydrostatic relief valve to protect the shell against ground water']],
    ['Equipment - standard package, included', ['High-efficiency circulation pump, sized to your pool', 'Hayward SwimClear C150S 150 sq ft cartridge filter', 'SP150 multi-colour LED light', 'In-line chlorinator / sanitiser to keep the water clean and clear']],
    ['Start-up & chemicals', ['Salt / mineral start-up charge', 'Chlorine, stabiliser and full water-balancing chemicals (pH, alkalinity, calcium)', 'Complete first fill and water start-up - swim-ready at handover']],
  ];
  $incl[] = ['Your care kit', ['Telescopic pole with wall & floor brush', 'Leaf skimmer net and vacuum head with hose', 'Water test kit']];
  $incl[] = ['Delivery, install & handover', ['Delivery, crane set and full installation - excavation, set, plumbing and equipment connection', 'Pool bonding and pad-to-pool electrical', 'On-site handover with a full demonstration of your equipment', 'A simple pool-care guide so you know exactly how to run your pool']];
  return $incl;
}
// Only agreements whose scope slot is built from the quote get the new Exhibit C.
function cx5_scope_slot($cid){
  if (!function_exists('cx_slots')) return null;
  foreach (cx_slots((string)$cid)['slots'] as $s) if (($s['generated'] ?? '') === 'quote') return $s;
  return null;
}
// The snapshot kept with the version: everything Exhibit C, the room and the summary page need.
function cx5_scope_snapshot($job, $vals, $cid){
  if (!cx5_scope_slot($cid) || (($vals['NO_QUOTE'] ?? '') === '1')) return null;
  $q = $job['quote'] ?? null;
  if (!is_array($q) || ($q['status'] ?? '') !== 'approved' || empty($q['approval']) || !is_array($q['approval'])) return null;
  $a = $q['approval'];
  $line = (string)($q['line_label'] ?? '');
  $fiber = (stripos($line . ' ' . ($q['line'] ?? ''), 'fiber') !== false || ($q['line'] ?? '') === 'tlpc');
  $ids = array_map('strval', (array)($a['ids'] ?? []));
  $opts = [];
  foreach ((array)($q['items'] ?? []) as $it) {
    if (!is_array($it) || !in_array((string)($it['id'] ?? ''), $ids, true)) continue;
    $opts[] = ['label' => (string)($it['label'] ?? ''), 'desc' => (string)($it['desc'] ?? ''), 'price' => (float)($it['price'] ?? 0), 'svc' => !empty($it['svc'])];
  }
  $adds = [];
  foreach ((array)($q['baseadds'] ?? []) as $x) if (is_array($x) && trim((string)($x['label'] ?? '')) !== '') $adds[] = ['label' => (string)$x['label'], 'desc' => (string)($x['desc'] ?? '')];
  $extra = function_exists('ce_rows') ? ce_rows($vals) : [];
  $total = (float)($a['total'] ?? 0);
  $sum = 0.0; foreach ($extra as $x) $sum += (float)$x['price'];
  $sc = ['v' => 1, 'date' => (string)($a['date'] ?? ''), 'line' => $line, 'fiber' => $fiber ? 1 : 0, 'model' => (string)($q['model_label'] ?? ''),
          'dp_inc' => (($a['dp_mode'] ?? ($q['dp']['mode'] ?? 'separate')) === 'included') ? 1 : 0,
          'base' => (float)($a['client_base'] ?? 0), 'total' => $total, 'incl' => cx5_std_inclusions($fiber), 'adds' => $adds, 'opts' => $opts,
          'extra' => $extra, 'price' => round($total + $sum, 2)];
  return function_exists('cx6_scope_fix') ? cx6_scope_fix($sc, $q, $vals) : $sc;   // CX6: corrections to the signed quote
}
function cx5_scope($vals){
  $s = json_decode((string)($vals['CX_SCOPE'] ?? ''), true);
  return (is_array($s) && !empty($s['v'])) ? $s : null;
}
function cx5_money($n){ return function_exists('contract_money') ? contract_money($n) : '$' . number_format((float)$n, ((float)$n == floor((float)$n)) ? 0 : 2); }
function cx5_long_date($s){ $t = strtotime((string)$s); return $t ? date('F j, Y', $t) : ''; }
function cx5_short_date($s){ $t = strtotime((string)$s); return $t ? date('M j, Y', $t) : ''; }
// The numbered lines of Exhibit C: C1, C2 ... across the upgrades, the options and the lines added after signing.
function cx5_scope_lines($sc, $letter = 'C'){
  $out = []; $n = 0;
  foreach ($sc['adds'] as $x) $out[] = ['no' => $letter . (++$n), 'label' => $x['label'], 'desc' => $x['desc'], 'price' => null, 'grp' => 'adds', 'was' => (string)($x['was'] ?? ''), 'was_desc' => (string)($x['was_desc'] ?? ''), 'fix' => $x['fix'] ?? null];
  foreach ($sc['opts'] as $x) $out[] = ['no' => $letter . (++$n), 'label' => $x['label'], 'desc' => $x['desc'], 'price' => $x['price'], 'grp' => 'opts', 'was' => (string)($x['was'] ?? ''), 'was_desc' => (string)($x['was_desc'] ?? ''), 'fix' => $x['fix'] ?? null];
  foreach ($sc['extra'] as $x) $out[] = ['no' => $letter . (++$n), 'label' => $x['label'], 'desc' => '', 'price' => $x['price'], 'grp' => 'extra', 'was' => '', 'was_desc' => '', 'fix' => null];
  return $out;
}
/* Exhibit C as printed (contract_render puts it in place of the old line-and-total table). Null when the version
   has no snapshot: it then prints the old way. */
function cx5_scope_block($def, $vals){
  $sc = cx5_scope($vals);
  if (!$sc) return null;
  $s = cx5_scope_slot((string)($def['id'] ?? ''));
  $L = $s ? (string)$s['letter'] : 'C';
  $h = 'cx5_h'; $date = cx5_long_date($sc['date']);
  $lines = cx5_scope_lines($sc, $L);
  $o = '<h2 class="cx-exhibit">Exhibit ' . $h($L) . '. Installation Proposal</h2>' . "\n";
  $o .= '<p class="cx-p cx-i">The proposal Owner approved and signed on Contractor’s project portal' . ($date !== '' ? ' on ' . $h($date) : '') . ', line by line and in its own words'
      . (!empty($sc['fixes']) ? ', with the corrections made to it' . ($sc['extra'] ? ' and the lines added to it' : '') . ' after it was signed' : ($sc['extra'] ? ', followed by the lines added to it after it was signed' : '')) . '. It sets out what the contract price includes. It forms part of this Agreement under Section 3.'
      . (!empty($sc['fixes']) ? ' Where a line is marked Corrected, the wording and the price set out in this Exhibit replace those in the proposal as signed.' : '') . '</p>' . "\n";   // CX6
  $o .= '<h3 class="cx-h">Your pool, delivered, set and installed</h3>' . "\n";
  $o .= '<p class="cx-p"><span class="cx-b">' . $h($sc['model']) . '</span>, complete installation' . ($sc['dp_inc'] ? ', with design and permitting included' : '') . '. Included with it:</p>' . "\n";
  $o .= "<table class=\"cx-t\"><colgroup><col style=\"width:27%\"><col style=\"width:73%\"></colgroup>\n";
  foreach ($sc['incl'] as $g) $o .= '<tr><td class="cx-shade cx-b">' . $h($g[0]) . '</td><td>' . implode('<br>', array_map(fn($x) => '&bull; ' . $h($x), (array)$g[1])) . "</td></tr>\n";
  $o .= "</table>\n";
  $eqL = '';   // the equipment exhibit, when this version has one
  $rows = json_decode((string)($vals['CX_ROWS'] ?? ''), true);
  if (is_array($rows)) foreach ((array)($rows['exhibits'] ?? []) as $e) if (($e['slot'] ?? '') === 'equip') $eqL = (string)$e['letter'];
  $o .= '<p class="cx-p">Warranty and service-life figures in this list are the manufacturer’s, given on the manufacturer’s terms (Section 19).' . ($eqL !== '' ? ' Where Exhibit ' . $h($eqL) . ' names the equipment, Exhibit ' . $h($eqL) . ' governs the equipment.' : '') . '</p>' . "\n";
  $row = function($l, $price) use ($h){
    $p = (($l['fix'] ?? null) !== null && $l['price'] !== null) ? $l['price'] + $l['fix'] : $l['price'];   // CX6: a corrected option at its corrected price
    return '<tr><td class="cx-b">' . $h($l['no']) . '</td><td><span class="cx-b">' . $h($l['label']) . '</span>' . (($l['was'] ?? '') !== '' ? ' <span class="cx-i">(Corrected. The signed proposal said: ' . $h(rtrim($l['was'], '. ')) . '.)</span>' : (($l['was_desc'] ?? '') !== '' ? ' <span class="cx-i">(Corrected. The signed proposal described it as: ' . $h(rtrim($l['was_desc'], '. ')) . '.)</span>' : (($l['fix'] ?? null) !== null ? ' <span class="cx-i">(Corrected.)</span>' : ''))) . (trim((string)$l['desc']) !== '' ? '<br>' . $h($l['desc']) : '') . '</td>'
      . ($price ? '<td class="cx-right">' . ($p > 0 ? $h(cx5_money($p)) : 'No charge') . '</td>' : '') . "</tr>\n";
  };
  $grp = function($g) use ($lines){ return array_values(array_filter($lines, fn($l) => $l['grp'] === $g)); };
  if ($ga = $grp('adds')) {
    $o .= '<h3 class="cx-h">Upgrades included in the price</h3>' . "\n" . '<p class="cx-p">Built into the price, at no cost on top of it. Where an upgrade replaces part of the standard package above, the equipment for example, the upgrade is what is installed.</p>' . "\n";
    $o .= "<table class=\"cx-t\"><colgroup><col style=\"width:8%\"><col style=\"width:92%\"></colgroup>\n";
    foreach ($ga as $l) $o .= $row($l, false);
    $o .= "</table>\n";
  }
  if ($go = $grp('opts')) {
    $o .= '<h3 class="cx-h">Options chosen on the proposal</h3>' . "\n" . "<table class=\"cx-t\"><colgroup><col style=\"width:8%\"><col style=\"width:72%\"><col style=\"width:20%\"></colgroup>\n";
    foreach ($go as $l) $o .= $row($l, true);
    $o .= "</table>\n";
  }
  if ($ge = $grp('extra')) {
    $o .= '<h3 class="cx-h">Added after the proposal was signed</h3>' . "\n" . "<table class=\"cx-t\"><colgroup><col style=\"width:8%\"><col style=\"width:72%\"><col style=\"width:20%\"></colgroup>\n";
    foreach ($ge as $l) $o .= $row($l, true);
    $o .= "</table>\n";
  }
  $o .= '<h3 class="cx-h">The price</h3>' . "\n" . "<table class=\"cx-t\"><colgroup><col style=\"width:78%\"><col style=\"width:22%\"></colgroup>\n";
  $o .= '<tr><td>Your pool, delivered, set and installed, with everything included above' . (!$go ? ': the proposal total, as approved' . ($date !== '' ? ' on ' . $h($date) : '') : '') . '</td><td class="cx-right">' . $h(cx5_money($sc['base'])) . "</td></tr>\n";
  foreach ($go as $l) $o .= '<tr><td>' . $h($l['no'] . '. ' . (($l['was'] ?? '') !== '' ? $l['was'] : $l['label'])) . '</td><td class="cx-right">' . ($l['price'] > 0 ? $h(cx5_money($l['price'])) : 'No charge') . "</td></tr>\n";   // CX6: as approved; the corrections follow
  $gf = array_values(array_filter($lines, fn($l) => $l['fix'] !== null));   // CX6: the corrections, in line order
  if (($ge || $gf) && $go) $o .= '<tr><td>Proposal total, as approved' . ($date !== '' ? ' on ' . $h($date) : '') . '</td><td class="cx-right">' . $h(cx5_money($sc['total'])) . "</td></tr>\n";
  foreach ($gf as $l) $o .= '<tr><td>' . $h($l['no'] . '. Corrected after the proposal was signed: ' . $l['label'] . ($l['was'] !== '' ? ' (the signed proposal said: ' . $l['was'] . ')' : '')) . '</td><td class="cx-right">' . $h(cx6_signed_money($l['fix'])) . "</td></tr>\n";
  if ($ge) {
    foreach ($ge as $l) $o .= '<tr><td>' . $h($l['no'] . '. Added after the proposal was signed: ' . $l['label']) . '</td><td class="cx-right">' . ($l['price'] > 0 ? $h(cx5_money($l['price'])) : 'No charge') . "</td></tr>\n";
  }
  $o .= '<tr><td class="cx-shade cx-b">Contract price</td><td class="cx-shade cx-b cx-right">' . $h(cx5_money($sc['price'])) . "</td></tr>\n";
  return $o . "</table>\n";
}

/* ------------------------------------------------------------------ the summary page (first page of the PDF) */
function cx5_names_and($names){
  $names = array_values(array_filter(array_map('trim', (array)$names), 'strlen'));
  if (count($names) <= 1) return $names[0] ?? '';
  return implode(', ', array_slice($names, 0, -1)) . ' and ' . end($names);
}
function cx5_summary_rows($doc, $vals){
  $rec = cx_record($vals); $t = cx5_terms($rec); $sc = cx5_scope($vals);
  $rows = [];
  $sh = (is_array($rec) && is_array($rec['shell'] ?? null)) ? $rec['shell'] : [];
  $model = trim((string)($sh['model'] ?? '')) !== '' ? (string)$sh['model'] : (string)($sc['model'] ?? '');
  $line = function_exists('cx_shell_line_name') ? cx_shell_line_name((string)($sh['line'] ?? '')) : '';
  if ($model !== '') $rows[] = ['Your pool', $model . ($line !== '' ? '. ' . ucfirst($line) : '') . '. Exhibit B.'];
  $fee = trim((string)($vals['FEE'] ?? ''));
  $c6 = function_exists('cx6_on') && cx6_on($vals);   // CX6: how the price is built, and the draws in dollars
  $parts = ($c6 && $sc) ? cx6_price_parts($sc) : [];
  if ($fee !== '' && $parts) {
    $bits = [];
    foreach ($parts as $pp) $bits[] = ($pp['kind'] === 'fix' ? 'corrected: ' : 'added after signing: ') . $pp['label'] . ', ' . cx6_signed_money($pp['amt']);
    $rows[] = ['Contract price', $fee . ', one fixed price: the proposal signed' . (($dd = cx5_long_date($sc['date'])) !== '' ? ' on ' . $dd : '') . ' (' . cx5_money($sc['total']) . '); ' . implode('; ', $bits) . '. Every line is in Exhibit C.'];
  }
  elseif ($fee !== '') $rows[] = ['Contract price', $fee . ', one fixed price.' . ($sc ? ' Every line it includes is in Exhibit C.' : '')];
  $am6 = ($c6 && function_exists('cx6_r18') && cx6_r18($vals)) ? cx6_draw_amounts($vals) : null;
  if (($vals['PAY_MODE'] ?? 'draws') === 'full') $rows[] = ['How it is paid', 'In full. Section 5.'];
  elseif ($am6) {
    $tr = cx5_lcfirst(trim((string)($am6[0]['trigger'] ?? '')));
    $rest = array_map(fn($a) => cx5_money($a['amt']), array_slice($am6, 1));
    $rows[] = ['How it is paid', count($am6) . ' draw' . (count($am6) === 1 ? '' : 's') . ': ' . cx5_money($am6[0]['amt']) . ($tr !== '' ? ' ' . $tr : '') . ($rest ? ', then ' . cx5_names_and($rest) . ' as the work reaches each stage' : '') . '. Section 5.'];
  }
  else {
    $dr = function_exists('contract_json_val') ? (array)contract_json_val($vals, 'DRAW_ROWS') : [];
    if ($dr) {
      $p1 = trim((string)($vals['DRAW1_PCT'] ?? ''));
      $tr = cx5_lcfirst(trim((string)($dr[0]['trigger'] ?? '')));
      $rows[] = ['How it is paid', count($dr) . ' draw' . (count($dr) === 1 ? '' : 's') . '. The first' . ($p1 !== '' ? ', ' . $p1 . ',' : '') . ($tr !== '' ? ' ' . $tr : '') . (count($dr) > 1 ? ', then the rest as the work reaches each stage' : '') . '. Section 5.'];
    }
  }
  if (cx5_dated($t)) {
    $rows[] = ['Start on site', ucfirst(cx5_start_phrase($t['timing']['start'])) . ', once the permit has been issued. Section 14.'];
    $rows[] = ['The shell', $t['timing']['lead'] !== '' ? 'Ordered about ' . $t['timing']['lead'] . ' before the start. Section 14.' : 'Ordered in time for the start. Section 14.'];
  }
  if ($t) $rows[] = ['Driveway and lawn', cx5_ours($t) ? 'We photograph the access route before the crane, and we repair the damage after: ' . ($t['access']['text'] !== '' ? $t['access']['text'] : cx5_restore_hint()) . '. Section 10.'
                                                   : 'Damage from the crane and the delivery trucks along the access route is yours to repair, unless we caused it by negligence. Section 10.'];
  // who signs, and once signed, when
  $sg = json_decode((string)($vals['CX_SIGS'] ?? ''), true);
  $done = []; $todo = [];
  if (is_array($sg) && is_array($sg['o'] ?? null)) foreach ($sg['o'] as $o) { if (!empty($o['when'])) $done[] = $o['name'] . ', ' . $o['when']; else $todo[] = (string)$o['name']; }
  else { $s = function_exists('contract_json_val') ? contract_json_val($vals, 'SIGNERS') : []; foreach ((array)$s as $x) if (trim((string)($x['name'] ?? '')) !== '') $todo[] = trim((string)$x['name']); }
  $con = (is_array($sg) && is_array($sg['c'] ?? null) && !empty($sg['c']['when'])) ? 'FWF Construction LLC, ' . $sg['c']['when'] : '';
  if ($done) $rows[] = ['Signed', implode('. ', $done) . ($con !== '' ? '. ' . $con : '') . '.' . ($todo ? ' Still to sign: ' . cx5_names_and($todo) . '.' : '')];
  elseif ($todo) $rows[] = ['To be signed by', cx5_names_and($todo) . ', and by FWF Construction LLC.'];
  return $rows;
}
function cx5_summary_html($doc, $vals){
  if (!cx5_scope($vals)) return '';   // only versions made with this pack
  $h = 'cx5_h';
  $title = (string)($doc['def']['title'] ?? ($doc['title'] ?? 'Agreement'));
  $ent = (string)($doc['entity'] ?? 'FWF Construction LLC');
  $who = trim((string)($vals['OWNER_LEGAL_NAME'] ?? '')); $where = trim((string)($vals['PROPERTY_ADDRESS'] ?? ''));
  $o = '<div style="page-break-after:always">'
     . '<p style="margin:0 0 4pt;font-size:8.5pt;letter-spacing:1.4pt;text-transform:uppercase;color:#8A6D3B;font-weight:bold">' . $h($ent) . '</p>'
     . '<p style="margin:0 0 2pt;font-size:19pt;font-weight:bold;color:#1B2A22;line-height:1.15">' . $h($title) . '</p>'
     . '<p style="margin:0 0 12pt;font-size:11pt;color:#6B6F64">At a glance' . ($who !== '' ? ', for ' . $h($who) : '') . ($where !== '' ? ' &bull; ' . $h($where) : '') . '</p>';
  $o .= '<table class="cx-t"><colgroup><col style="width:24%"><col style="width:76%"></colgroup>';
  $first = true;
  foreach (cx5_summary_rows($doc, $vals) as $r) { $o .= '<tr><td class="cx-shade cx-b"' . ($first ? ' style="width:24%"' : '') . '>' . $h($r[0]) . '</td><td' . ($first ? ' style="width:76%"' : '') . '>' . $h($r[1]) . '</td></tr>'; $first = false; }
  $o .= '</table>';
  $d = json_decode((string)($vals['CX_ROWS'] ?? ''), true);
  if (is_array($d) && !empty($d['exhibits'])) {
    $files = false;
    $o .= '<p class="cx-h" style="margin-top:14pt">What this agreement is made of</p><table class="cx-t"><colgroup><col style="width:11%"><col style="width:27%"><col style="width:62%"></colgroup>';
    $o .= '<tr><td class="cx-shade cx-b" style="width:11%">Exhibit</td><td class="cx-shade cx-b" style="width:27%">What it is</td><td class="cx-shade cx-b" style="width:62%">Where it is</td></tr>';
    foreach ($d['exhibits'] as $e) {
      $tag = !empty($d['letters']) ? (string)$e['letter'] : '#';
      if (!empty($e['file'])) {
        $files = true;
        $is = function_exists('cx_issued_text') ? cx_issued_text($e) : '';
        $o .= '<tr><td>' . $h($tag) . '</td><td>' . $h($e['name']) . '</td><td>A separate file: ' . $h($e['title']) . ($is !== '' ? ', issued ' . $h($is) : '') . (!empty($e['sealed_by']) ? ', sealed by ' . $h($e['sealed_by']) : '') . '. Fingerprint ' . $h(substr((string)($e['sha256'] ?? ''), 0, 8)) . '.</td></tr>';
      } else $o .= '<tr><td>' . $h($tag) . '</td><td>' . $h($e['name']) . '</td><td>Printed in this document</td></tr>';
    }
    $o .= '</table>';
    if ($files) $o .= '<p class="cx-p cx-i">The separate files are on Owner’s project page. Downloaded from there as one PDF, they follow the signature pages, each with its own cover page, and the signature certificate comes last.</p>';
  }
  $o .= '<p class="cx-p cx-i" style="color:#6B6F64;margin-top:10pt">This page is a summary for convenience and is not part of the terms. Where it differs from the Agreement or its Exhibits, they govern.</p>';
  return $o . '</div>';
}

/* ------------------------------------------------------------------ the signed PDF: where the certificate starts
   contract_signed_pdf_write() asks for this before it renders; the page goes on the item (cx5_cert) so the one
   download can put the certificate last, after the drawings. */
function cx5_pdf_watch($dompdf){
  $GLOBALS['cx5_cert_page'] = 0;
  $cbs = [];
  if (method_exists($dompdf, 'getCallbacks')) foreach ((array)$dompdf->getCallbacks() as $ev => $fs) foreach ((array)$fs as $f) $cbs[] = ['event' => $ev, 'f' => $f];
  $cbs[] = ['event' => 'begin_frame', 'f' => function($frame, $canvas, $fm = null){
    if (!empty($GLOBALS['cx5_cert_page'])) return;
    $n = $frame->get_node();
    if ($n instanceof DOMElement && $n->getAttribute('class') === 'cx-exhibit' && trim($n->textContent) === 'Signature certificate') $GLOBALS['cx5_cert_page'] = (int)$canvas->get_page_number();
  }];
  if (method_exists($dompdf, 'setCallbacks')) $dompdf->setCallbacks($cbs);
}
function cx5_pdf_cert_page(){ return (int)($GLOBALS['cx5_cert_page'] ?? 0); }

/* ------------------------------------------------------------------ the one download (cx_book.js)
   A list of the parts, in order, for the browser to fetch and join. $file is the agreement PDF the client has
   (the signed copy once signed). Nothing here reads a file: the sizes come from the records. */
function cx5_book($job, $it, $vals){
  if (!$it || empty($it['contract']) || empty($it['file']) || !is_array($vals)) return null;
  $d = json_decode((string)($vals['CX_ROWS'] ?? ''), true);
  if (!is_array($d)) return null;
  $slug = (string)$job['slug']; $cid = (string)$it['contract']; $ver = (int)($it['cver'] ?? 0);
  $rel = $job['contracts'][$cid]['released'] ?? null;
  if (!is_array($rel) || (int)($rel['v'] ?? 0) !== $ver) return null;   // the exhibit files are served for the version that is out only
  $title = function_exists('cx4_title') ? cx4_title($it) : 'Agreement';
  $signed = !empty($it['signed_at']);
  $addr = trim((string)($vals['PROPERTY_ADDRESS'] ?? ''));
  $foot = $title . ($addr !== '' ? ', ' . $addr : '');
  $bytes = (int)($it['size'] ?? 0);
  $parts = [['t' => 'pdf', 'u' => 'cfile.php?j=' . rawurlencode($slug) . '&f=' . rawurlencode((string)$it['file']) . '&dl=1', 'label' => 'the agreement', 'cert' => $signed ? (int)($it['cx5_cert'] ?? 0) : 0]];
  $n = 0;
  foreach ($d['exhibits'] as $e) {
    if (empty($e['file'])) continue;
    $n++;
    $is = function_exists('cx_issued_text') ? cx_issued_text($e) : '';
    $cover = ['t' => 'cover', 'l' => !empty($d['letters']) ? (string)$e['letter'] : (string)$n, 'n' => (string)$e['name'], 'title' => (string)($e['title'] ?? ''),
              'issued' => $is, 'sealed' => (string)($e['sealed_by'] ?? ''), 'fp' => substr((string)($e['sha256'] ?? ''), 0, 8), 'foot' => $foot, 'letters' => !empty($d['letters']) ? 1 : 0];
    if (strtolower((string)($e['ext'] ?? '')) !== 'pdf' || empty($e['frozen'])) { $cover['sep'] = 1; $parts[] = $cover; continue; }
    $parts[] = $cover;
    $parts[] = ['t' => 'pdf', 'u' => 'cx_file.php?j=' . rawurlencode($slug) . '&c=' . rawurlencode($cid) . '&v=' . $ver . '&x=' . rawurlencode((string)$e['letter']), 'label' => (!empty($d['letters']) ? 'Exhibit ' . $e['letter'] : $e['name'])];
    $bytes += (int)($e['bytes'] ?? 0);
  }
  if ($n === 0) return null;   // nothing to join: the agreement is the whole of it
  $nice = preg_replace('/[^A-Za-z0-9 ,.-]+/', ' ', $title . ($signed ? ', signed' : '') . ', with exhibits');
  $lib = 'pdf-lib.min.js?v=' . (is_file(__DIR__ . '/pdf-lib.min.js') ? substr(md5_file(__DIR__ . '/pdf-lib.min.js'), 0, 8) : 'cx5');
  return ['name' => trim(preg_replace('/\s+/', ' ', $nice)) . '.pdf', 'title' => $title, 'lib' => $lib, 'mb' => max(1, (int)round($bytes / 1048576)), 'signed' => $signed ? 1 : 0, 'parts' => $parts];
}
// The button. $label is what it says; the plain link (no JavaScript) downloads the agreement on its own.
function cx5_book_button($book, $it, $job, $label, $cls = 'cx5-bk'){
  if (!$book) return '';
  static $js = false;
  $href = 'cfile.php?j=' . rawurlencode((string)$job['slug']) . '&f=' . rawurlencode((string)$it['file']) . '&dl=1';
  $o = '<a class="' . cx5_h($cls) . '" href="' . cx5_h($href) . '" data-cx5-book="' . cx5_h(json_encode($book, JSON_UNESCAPED_SLASHES)) . '">'
     . '<span class="cx5-bk-t">' . cx5_h($label) . '</span><span class="cx5-bk-s">One PDF, about ' . (int)$book['mb'] . ' MB</span></a>'
     . '<span class="cx5-bk-msg" role="status" aria-live="polite"></span>';
  if (!$js) { $js = true; $v = is_file(__DIR__ . '/cx_book.js') ? substr(md5_file(__DIR__ . '/cx_book.js'), 0, 8) : 'cx5'; $o .= '<script src="cx_book.js?v=' . $v . '" defer></script>'; }
  return $o;
}

/* ------------------------------------------------------------------ the signing room, design A: cards first */
function cx5_room_cards($job, $it, $vals, $headExtra = ''){
  $sc = cx5_scope($vals);
  if (!$sc) return '';
  $h = 'cx5_h';
  $rec = cx_record($vals); $t = cx5_terms($rec);
  $d = json_decode((string)($vals['CX_ROWS'] ?? ''), true);
  $ex = []; if (is_array($d)) foreach ($d['exhibits'] as $e) $ex[(string)$e['slot']][] = $e;
  $slug = (string)$job['slug']; $cid = (string)$it['contract']; $ver = (int)$it['cver'];
  $url = function($e) use ($slug, $cid, $ver){ return 'cx_file.php?j=' . rawurlencode($slug) . '&c=' . rawurlencode($cid) . '&v=' . $ver . '&x=' . rawurlencode((string)$e['letter']) . '&view=1'; };
  $L = function($slot, $def) use ($ex){ return isset($ex[$slot][0]) ? (string)$ex[$slot][0]['letter'] : $def; };
  $sh = (is_array($rec) && is_array($rec['shell'] ?? null)) ? $rec['shell'] : [];
  $model = trim((string)($sh['model'] ?? '')) !== '' ? (string)$sh['model'] : (string)$sc['model'];
  $lineName = function_exists('cx_shell_line_name') ? cx_shell_line_name((string)($sh['line'] ?? '')) : '';
  $facts = [];
  if ($lineName !== '') $facts[] = ['Type', ucfirst($lineName) . ((($sh['line'] ?? '') === 'plungie') ? ', craned in as one piece' : '')];
  if (cx5_dated($t)) { $facts[] = ['Start on site', ucfirst(cx5_start_phrase($t['timing']['start'])) . ', once the permit is issued']; $facts[] = ['Shell ordered', $t['timing']['lead'] !== '' ? 'About ' . $t['timing']['lead'] . ' before the start' : 'In time for the start']; }
  elseif (trim((string)($sh['lead'] ?? '')) !== '') $facts[] = ['Lead time', (string)$sh['lead']];
  $facts[] = ['Shell warranty', 'From the manufacturer, in your handover pack'];
  $fx = ''; foreach ($facts as $f) $fx .= '<span>' . $h($f[0]) . '</span><b>' . $h($f[1]) . '</b>';
  $o = '<section class="rc" aria-label="What you are agreeing to">';
  $o .= '<div class="rc-head"><div><h2>What you are agreeing to</h2><p>The main points first. The full agreement is below, and it is what you sign.</p></div>' . ($headExtra !== '' ? '<div class="rc-dl">' . $headExtra . '</div>' : '') . '</div>';
  $o .= '<div class="rc-grid">';
  // your pool
  $o .= '<div class="rc-card rc-pool"><div class="rc-l"><i>' . $h($L('product', 'B')) . '</i>Your pool</div><div class="rc-pl"><span class="rc-art" aria-hidden="true"></span><div><div class="rc-t">' . $h($model) . '</div><div class="rc-facts">' . $fx . '</div></div></div><a class="rc-a" href="#rx-' . $h($L('product', 'B')) . '">Read Exhibit ' . $h($L('product', 'B')) . '</a></div>';
  if (!(function_exists('cx6_on') && cx6_on($vals))) {   // CX6: a version made before CX6 keeps the CX5 cards exactly
  // your price
  $draws = (($vals['PAY_MODE'] ?? 'draws') === 'full') ? [] : (array)(function_exists('contract_json_val') ? contract_json_val($vals, 'DRAW_ROWS') : []);
  $p1 = trim((string)($vals['DRAW1_PCT'] ?? ''));
  $pay = $draws ? 'Paid in ' . count($draws) . ' draw' . (count($draws) === 1 ? '' : 's') . ($p1 !== '' ? ', the first ' . $p1 . ' ' . cx5_lcfirst(trim((string)($draws[0]['trigger'] ?? 'on signing'))) : '') . '.' : 'Paid in full.';
  $o .= '<div class="rc-card rc-price"><div class="rc-l"><i>$</i>Your price</div><div class="rc-big">' . $h(trim((string)($vals['FEE'] ?? '')) !== '' ? $vals['FEE'] : cx5_money($sc['price'])) . '</div><div class="rc-s">One fixed price. ' . $h($pay) . '</div><a class="rc-a" href="#rs-5">See the payment schedule</a></div>';
  // what is included
  $lines = cx5_scope_lines($sc, $L('scope', 'C'));
  $li = '<li><b>Your pool, delivered, set and installed</b><span>' . $h($sc['model']) . '. Shell, plumbing, standard equipment, start-up, care kit, crane set and handover.</span></li>';
  foreach ($lines as $l) $li .= '<li' . ($l['grp'] === 'extra' ? ' class="rc-added"' : '') . '><b>' . $h($l['label']) . ($l['grp'] !== 'adds' ? ' <em>' . ($l['grp'] === 'extra' ? 'added after the quote, ' : '') . ($l['price'] > 0 ? $h(cx5_money($l['price'])) : 'no charge') . '</em>' : '') . '</b>' . (trim((string)$l['desc']) !== '' ? '<span>' . $h($l['desc']) . '</span>' : '') . '</li>';
  $n = count($lines) + 1;
  $o .= '<div class="rc-card rc-inc"><div class="rc-l"><i>' . $h($L('scope', 'C')) . '</i>What is included in your price</div><p class="rc-s">From the quote you signed' . (($dd = cx5_short_date($sc['date'])) !== '' ? ' on ' . $h($dd) : '') . ', every line in its own words.</p>'
     . '<ul class="rc-list" id="rc-list">' . $li . '</ul>'
     . ($n > 5 ? '<button type="button" class="rc-more" aria-expanded="false" aria-controls="rc-list" data-n="' . $n . '">See all ' . $n . ' lines</button>' : '')
     . '<div class="rc-tot"><span>Contract price</span><b>' . $h(cx5_money($sc['price'])) . '</b></div><a class="rc-a" href="#rx-' . $h($L('scope', 'C')) . '">Read Exhibit ' . $h($L('scope', 'C')) . '</a></div>';
  } else {
  // your price: CX6 design A, a receipt from the quote to the contract price
  $draws = (($vals['PAY_MODE'] ?? 'draws') === 'full') ? [] : (array)(function_exists('contract_json_val') ? contract_json_val($vals, 'DRAW_ROWS') : []);
  $p1 = trim((string)($vals['DRAW1_PCT'] ?? ''));
  $am = function_exists('cx6_draw_amounts') ? cx6_draw_amounts($vals) : null;
  $first = $am ? (function_exists('cx6_r18') && cx6_r18($vals) ? cx5_money($am[0]['amt']) : ($p1 !== '' ? $p1 . ' (' . cx5_money($am[0]['amt']) . ')' : cx5_money($am[0]['amt']))) : $p1;
  $pay = $draws ? 'Paid in ' . count($draws) . ' draw' . (count($draws) === 1 ? '' : 's') . ($first !== '' ? ', the first ' . $first . ' ' . cx5_lcfirst(trim((string)($draws[0]['trigger'] ?? 'on signing'))) : '') . '.' : 'Paid in full.';
  $feeTxt = trim((string)($vals['FEE'] ?? '')) !== '' ? (string)$vals['FEE'] : cx5_money($sc['price']);
  $parts = function_exists('cx6_price_parts') ? cx6_price_parts($sc) : [];
  $dd = cx5_short_date($sc['date']);
  if ($parts) {
    $rc = '<div class="rc-rcpt"><div class="rc-rl"><span>Quote you signed' . ($dd !== '' ? ', ' . $h($dd) : '') . '</span><b>' . $h(cx5_money($sc['total'])) . '</b></div>';
    $shown = count($parts) > 4 ? array_slice($parts, 0, 3) : $parts;
    foreach ($shown as $pp) $rc .= '<div class="rc-rl rc-' . ($pp['kind'] === 'fix' ? 'fx' : 'ad') . '"><span>' . ($pp['kind'] === 'fix' ? 'Corrected: ' : '+ ') . $h($pp['label']) . '</span><b>' . $h(function_exists('cx6_signed_money') && $pp['kind'] === 'fix' ? cx6_signed_money($pp['amt']) : cx5_money($pp['amt'])) . '</b></div>';
    if (count($parts) > 4) { $rest = 0.0; foreach (array_slice($parts, 3) as $pp) $rest += $pp['amt']; $rc .= '<div class="rc-rl rc-ad"><span>and ' . (count($parts) - 3) . ' more, listed below</span><b>' . $h(cx6_signed_money($rest)) . '</b></div>'; }
    $rc .= '<div class="rc-rl rc-rt"><span>Contract price</span><b>' . $h($feeTxt) . '</b></div></div>';
    $o .= '<div class="rc-card rc-price"><div class="rc-l"><i>$</i>Your price</div>' . $rc . '<div class="rc-s">One fixed price. ' . $h($pay) . '</div><a class="rc-a" href="#rs-5">See the payment schedule</a></div>';
  } else {
    $o .= '<div class="rc-card rc-price"><div class="rc-l"><i>$</i>Your price</div><div class="rc-big">' . $h($feeTxt) . '</div><div class="rc-s">One fixed price' . ($dd !== '' ? ', the quote you signed on ' . $h($dd) : '') . '. ' . $h($pay) . '</div><a class="rc-a" href="#rs-5">See the payment schedule</a></div>';
  }
  // what is included: what changed, what was added and what was chosen go first, never behind "See all"
  $lines = cx5_scope_lines($sc, $L('scope', 'C'));
  $top = ''; $rest = [];
  $fixL = array_values(array_filter($lines, fn($l) => ($l['fix'] ?? null) !== null));
  $addL = array_values(array_filter($lines, fn($l) => $l['grp'] === 'extra'));
  $optL = array_values(array_filter($lines, fn($l) => $l['grp'] === 'opts' && ($l['fix'] ?? null) === null));
  $item = function($l, $amt) use ($h){ return '<li><span class="rc-bn">' . $h($l['label']) . (($l['was'] ?? '') !== '' ? '<small>The quote you signed said: ' . $h($l['was']) . '</small>' : (($l['was_desc'] ?? '') !== '' ? '<small>The quote you signed described it as: ' . $h($l['was_desc']) . '</small>' : '')) . (trim((string)$l['desc']) !== '' ? '<small>' . $h($l['desc']) . '</small>' : '') . '</span><b>' . $amt . '</b></li>'; };
  if ($fixL) { $top .= '<div class="rc-box"><h4>Corrected since you signed the quote</h4><ul>'; foreach ($fixL as $l) $top .= $item($l, $h(cx6_signed_money($l['fix']))); $top .= '</ul></div>'; }
  if ($addL) { $top .= '<div class="rc-box"><h4>Added after you signed the quote</h4><ul>'; foreach ($addL as $l) $top .= $item($l, $h('+' . cx5_money($l['price']))); $top .= '</ul></div>'; }
  if ($optL) { $top .= '<div class="rc-box rc-opt"><h4>Options you chose on the quote</h4><ul>'; foreach ($optL as $l) $top .= $item($l, $l['price'] > 0 ? $h(cx5_money($l['price'])) : 'No charge'); $top .= '</ul></div>'; }
  $li = '<li><b>Your pool, delivered, set and installed</b><span>' . $h($sc['model']) . '. Shell, plumbing, standard equipment, start-up, care kit, crane set and handover.</span></li>';
  foreach ($lines as $l) { if ($l['grp'] !== 'adds' || ($l['fix'] ?? null) !== null) continue; $li .= '<li><b>' . $h($l['label']) . '</b>' . (trim((string)$l['desc']) !== '' ? '<span>' . $h($l['desc']) . '</span>' : '') . '</li>'; }
  $n = 1; foreach ($lines as $l) if ($l['grp'] === 'adds' && ($l['fix'] ?? null) === null) $n++;
  $o .= '<div class="rc-card rc-inc"><div class="rc-l"><i>' . $h($L('scope', 'C')) . '</i>What is included in your price</div>'
     . $top
     . '<p class="rc-s">' . ($top !== '' ? 'Everything else, from' : 'From') . ' the quote you signed' . ($dd !== '' ? ' on ' . $h($dd) : '') . ', every line in its own words.</p>'
     . '<ul class="rc-list" id="rc-list">' . $li . '</ul>'
     . ($n > 5 ? '<button type="button" class="rc-more" aria-expanded="false" aria-controls="rc-list" data-n="' . $n . '">See all ' . $n . ' lines</button>' : '')
     . '<div class="rc-tot"><span>Contract price</span><b>' . $h(cx5_money($sc['price'])) . '</b></div><a class="rc-a" href="#rx-' . $h($L('scope', 'C')) . '">Read Exhibit ' . $h($L('scope', 'C')) . '</a></div>';
  }
  // drawings and documents (the file exhibits)
  $files = [];
  if (is_array($d)) foreach ($d['exhibits'] as $e) if (!empty($e['file'])) $files[] = $e;
  if ($files) {
    $fl = '';
    foreach ($files as $e) $fl .= '<a class="rc-doc" href="' . $h($url($e)) . '" target="_blank" rel="noopener"><span class="rc-sheet" aria-hidden="true"><i>' . $h($e['letter']) . '</i></span><span class="rc-dt"><b>' . $h('Exhibit ' . $e['letter'] . '. ' . $e['name']) . '</b><span>' . $h($e['title']) . (!empty($e['sealed_by']) ? '. Sealed by ' . $h($e['sealed_by']) : '') . '</span><span class="rc-open">Open full size</span></span></a>';
    $o .= '<div class="rc-card rc-docs"><div class="rc-l"><i>' . $h($files[0]['letter']) . '</i>Your drawings and documents</div><div class="rc-docl">' . $fl . '</div><p class="rc-s">These are the exact files your agreement fingerprints. They are part of the agreement.</p></div>';
  }
  // equipment and the notice
  $side = '';
  if (isset($ex['equip'][0])) { $e = $ex['equip'][0]; $nEq = count((array)($e['lines'] ?? [])); $side .= '<div class="rc-mini"><div class="rc-l"><i>' . $h($e['letter']) . '</i>Equipment</div><p class="rc-s">' . ($nEq ? $nEq . ' item' . ($nEq === 1 ? '' : 's') . ', named and described.' : 'The equipment schedule.') . '</p><a class="rc-a" href="' . (!empty($e['file']) ? $h($url($e)) . '" target="_blank" rel="noopener' : '#rx-' . $h($e['letter'])) . '">See the list</a></div>'; }
  if (isset($ex['notice'][0])) { $e = $ex['notice'][0]; $side .= '<div class="rc-mini"><div class="rc-l"><i>' . $h($e['letter']) . '</i>Notice to Owner</div><p class="rc-s">Your lien rights, as Tennessee requires.</p><a class="rc-a" href="#rx-' . $h($e['letter']) . '">Read it</a></div>'; }
  if ($side !== '') $o .= '<div class="rc-card rc-side">' . $side . '</div>';
  // the driveway, when it is part of this job
  if (cx5_ours($t)) $o .= '<div class="rc-card rc-drive"><div class="rc-l"><i aria-hidden="true">&#10003;</i>Your driveway and lawn</div><div class="rc-t">We repair them after the crane</div><p class="rc-s">We photograph the access route before the crane comes in, and restore ' . $h($t['access']['text'] !== '' ? $t['access']['text'] : cx5_restore_hint()) . ' after. It is in the price.</p><a class="rc-a" href="#rs-10">Read Section 10</a></div>';
  $o .= '</div></section>';
  return $o;
}
// The agreement's headings get anchors, so the cards can link into it.
function cx5_room_anchors($body){
  $a = preg_replace_callback('#<h2 class="cx-exhibit">Exhibit ([A-Z])\.#', function($m){ return '<h2 class="cx-exhibit" id="rx-' . $m[1] . '">Exhibit ' . $m[1] . '.'; }, (string)$body);
  $b = is_string($a) ? preg_replace_callback('#<h3 class="cx-h">(\d{1,2})\.\s#', function($m){ return '<h3 class="cx-h" id="rs-' . $m[1] . '">' . $m[1] . '. '; }, $a) : null;
  return is_string($b) ? $b : (string)$body;   // never lose the agreement over an anchor
}
function cx5_room_css(){
  return '.rc{display:flex;flex-direction:column;gap:12px;margin:0 0 16px}'
    . '.rc-head{display:flex;justify-content:space-between;align-items:flex-end;gap:12px;flex-wrap:wrap}'
    . '.rc-head h2{font:600 26px/1.15 "Cormorant Garamond",Georgia,serif;color:var(--forest);margin:0}.rc-head p{margin:2px 0 0;color:var(--muted);font-size:15px}'
    . '.rc-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}'
    . '.rc-card{background:#fff;border:1px solid var(--line);border-radius:12px;padding:14px 16px;display:flex;flex-direction:column;gap:8px;min-width:0}'
    . '.rc-pool,.rc-docs{grid-column:span 2}.rc-inc{grid-column:1/-1;border-left:4px solid var(--bronze);background:linear-gradient(180deg,var(--paper),#fff)}.rc-drive{grid-column:1/-1;background:var(--greenBg);border-color:var(--greenLine)}'
    . '.rc-l{display:flex;align-items:center;gap:8px;font-size:12px;font-weight:600;letter-spacing:.1em;text-transform:uppercase;color:var(--muted)}'
    . '.rc-l i{font-style:normal;flex:0 0 28px;height:28px;border-radius:6px;background:var(--sand);color:#7a5a25;display:inline-flex;align-items:center;justify-content:center;font:600 18px/1 "Cormorant Garamond",Georgia,serif;letter-spacing:0}'
    . '.rc-t{font:600 22px/1.2 "Cormorant Garamond",Georgia,serif;color:var(--forest)}'
    . '.rc-big{font:600 34px/1.05 "Cormorant Garamond",Georgia,serif;color:var(--forest)}'
    . '.rc-s{font-size:14px;color:var(--muted);margin:0;line-height:1.45}'
    . '.rc-a{font-size:15px;font-weight:500;color:var(--green);margin-top:auto;min-height:32px;display:inline-flex;align-items:center}'
    . '.rc-pl{display:flex;gap:14px;align-items:flex-start}.rc-art{flex:0 0 92px;height:64px;border-radius:10px;background:linear-gradient(160deg,#cfe6ee,#7fb2c4 60%,#4e8aa0);box-shadow:inset 0 0 0 6px #e9e3d6}'
    . '.rc-facts{display:grid;grid-template-columns:auto 1fr;gap:3px 12px;font-size:14px;margin-top:4px}.rc-facts span{color:var(--muted)}.rc-facts b{font-weight:500}'
    . '.rc-list{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:2px 18px}'
    . '.rc-list li{position:relative;padding:6px 0 6px 26px;border-bottom:1px solid #efe9dc;font-size:15px;line-height:1.4}'
    . '.rc-list li::before{content:"\\2713";position:absolute;left:2px;top:6px;color:var(--green);font-weight:700}'
    . '.rc-list li b{display:block;font-weight:600}.rc-list li em{font-style:normal;font-weight:500;color:#7a5a25;font-size:14px}.rc-list li span{display:block;font-size:14px;color:var(--muted)}'
    . '.rc-list li.rc-added{background:var(--goldBg);border-radius:6px;padding-right:8px}'
    . '.rc-list.rc-cut li:nth-child(n+6){display:none}'
    . '.rc-more{align-self:flex-start;font:inherit;font-size:15px;font-weight:500;color:var(--green);background:#fff;border:1px solid var(--greenLine);border-radius:10px;min-height:44px;padding:8px 14px;cursor:pointer}'
    . '.rc-tot{display:flex;justify-content:space-between;align-items:baseline;border-top:2px solid var(--forest);padding-top:8px;font-size:16px;font-weight:600}.rc-tot b{font:600 24px/1 "Cormorant Garamond",Georgia,serif;color:var(--forest)}'
    . '.rc-docl{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px}'
    . '.rc-doc{display:flex;gap:12px;align-items:flex-start;text-decoration:none;color:var(--ink);border:1px solid var(--line);border-radius:10px;padding:10px;background:var(--paper);min-height:48px}'
    . '.rc-sheet{flex:0 0 46px;height:58px;border-radius:4px;background:#fff;border:1px solid #cfc5b2;box-shadow:3px 3px 0 #e6dfd1;display:flex;align-items:flex-end;justify-content:flex-end;padding:3px}.rc-sheet i{font-style:normal;font:600 16px/1 "Cormorant Garamond",Georgia,serif;color:#7a5a25}'
    . '.rc-dt{display:flex;flex-direction:column;min-width:0;font-size:14px;color:var(--muted)}.rc-dt b{font-size:15px;color:var(--ink);font-weight:600}.rc-open{color:var(--green);font-weight:500;margin-top:2px}'
    . '.rc-side{gap:12px}.rc-mini{display:flex;flex-direction:column;gap:4px}.rc-mini + .rc-mini{border-top:1px solid #efe9dc;padding-top:10px}'
    . '.rc-dl{display:flex;flex-wrap:wrap;gap:10px;align-items:center}'
    . '.cx5-bk{display:inline-flex;flex-direction:column;align-items:flex-start;gap:2px;background:#fff;border:1px solid var(--green);color:var(--green);border-radius:12px;padding:10px 16px;text-decoration:none;min-height:52px;justify-content:center}'
    . '.cx5-bk .cx5-bk-t{font-weight:600;font-size:16px}.cx5-bk .cx5-bk-s{font-size:14px;color:var(--muted)}'
    . '.cx5-bk.primary{background:var(--green);color:#fff;border-color:var(--green);width:100%;align-items:center;text-align:center}.cx5-bk.primary .cx5-bk-s{color:#d8ead8}'
    . '.cx5-bk[aria-busy="true"]{opacity:.75;pointer-events:none}.cx5-bk-msg{font-size:14px;color:var(--muted)}.cx5-bk-msg.err{color:var(--red)}'
    . '.sr-doc .cx-exhibit,.sr-doc .cx-h{scroll-margin-top:12px}'
    . '.rc-rcpt{display:grid;gap:4px;font-size:15px;margin-top:2px}.rc-rl{display:flex;justify-content:space-between;gap:10px;align-items:baseline}.rc-rl span{min-width:0}.rc-rl b{font-weight:600;white-space:nowrap;font-variant-numeric:tabular-nums}'
    . '.rc-rl.rc-ad,.rc-rl.rc-fx{color:#8a5a12}.rc-rl.rc-rt{border-top:2px solid var(--forest);padding-top:6px;margin-top:3px;color:var(--forest)}.rc-rl.rc-rt b{font:600 26px/1 "Cormorant Garamond",Georgia,serif}'
    . '.rc-box{background:#f6ecd8;border-radius:10px;padding:10px 12px}.rc-box.rc-opt{background:#eef5ee}.rc-box h4{margin:0 0 4px;font-size:13px;letter-spacing:.06em;text-transform:uppercase;color:#8a5a12;font-weight:600}.rc-box.rc-opt h4{color:#2c6437}'
    . '.rc-box ul{list-style:none;margin:0;padding:0;display:grid;gap:6px}.rc-box li{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:10px;align-items:baseline;font-size:15px}'
    . '.rc-box .rc-bn{font-weight:600}.rc-box small{display:block;font-weight:400;font-size:14px;color:var(--muted)}.rc-box li b{white-space:nowrap;font-variant-numeric:tabular-nums;color:#8a5a12}.rc-box.rc-opt li b{color:#2c6437}'
    . '@media (max-width:900px){.rc-grid{grid-template-columns:minmax(0,1fr)}.rc-pool,.rc-docs,.rc-inc,.rc-drive{grid-column:auto}.rc-list{grid-template-columns:minmax(0,1fr)}.rc-big{font-size:30px}.rc-pl{flex-direction:column;gap:8px}.rc-art{flex-basis:auto;width:100%;height:56px}.rc-dl,.rc-dl .cx5-bk{width:100%}}';
}

/* ================================================================== CX6 (8 Oct 2026, Winston's picks: A and A)
   - Draws in multiples of 18 (a tick per contract, vals DRAW_R18 '1' or '0'; on by default when the signed quote was
     rounded to 18). Each draw but the last is the nearest multiple of 18 to its share; the last takes what is left.
     With the tick on, Section 5 prints each draw in dollars ("Amount") and the payments page uses the same dollars.
   - Corrections to the signed quote (vals FIXES): a quote line whose words or price were wrong is corrected in the
     agreement, without unlocking the quote and asking for a second signature. Exhibit C prints the corrected words,
     marked Corrected with what the signed proposal said, and the price change; the contract price follows.
   - The price in the signing room is a receipt (the quote, each correction, each line added, the contract price),
     and anything added, corrected or chosen goes to the top of "What is included".
   A version made with CX6 keeps CX6_WORDING (vals CX6_W). Versions made before it print, show and sign as they did. */
if (!defined('CX6_WORDING')) define('CX6_WORDING', 'cx6-2026-10-08');
function cx6_on($vals){ return is_array($vals) && !empty($vals['CX6_W']); }
function cx6_wording_stale($vals){ return is_array($vals) && !empty($vals['CX6_W']) && (string)$vals['CX6_W'] !== CX6_WORDING; }
function cx6_signed_money($d){ $d = round((float)$d, 2); return ($d < 0 ? '-' : '+') . cx5_money(abs($d)); }
function cx6_signed_num($v){
  $s = str_replace(["\u{2212}", "\u{2013}"], '-', trim((string)$v));
  $neg = (strpos($s, '-') !== false) || preg_match('/^\(.*\)$/', $s);
  $n = (float)preg_replace('/[^0-9.]/', '', $s);
  return round($neg ? -$n : $n, 2);
}
function cx6_text($s, $n){
  $s = trim(preg_replace('/\s+/u', ' ', str_replace(['{', '}'], '', (string)$s)));
  return function_exists('mb_substr') ? mb_substr($s, 0, $n) : substr($s, 0, $n);
}

/* ------------------------------------------------------------------ corrections to the signed quote */
function cx6_fix_rows($vals){
  $raw = is_array($vals) ? ($vals['FIXES'] ?? '') : '';
  $list = is_array($raw) ? $raw : json_decode((string)$raw, true);
  if (!is_array($list)) return [];
  $out = []; $seen = [];
  foreach ($list as $r) {
    if (!is_array($r)) continue;
    $ref = (string)($r['ref'] ?? '');
    if (!preg_match('/^(add|opt):[A-Za-z0-9_\-]{1,80}$/', $ref) || isset($seen[$ref])) continue;
    $f = ['ref' => $ref, 'label' => cx6_text($r['label'] ?? '', 200), 'desc' => cx6_text($r['desc'] ?? '', 600), 'delta' => cx6_signed_num($r['delta'] ?? 0), 'was' => cx6_text($r['was'] ?? '', 200)];
    if ($f['label'] === '' && $f['desc'] === '' && $f['delta'] == 0) continue;   // a row never filled in
    $seen[$ref] = true; $out[] = $f;
    if (count($out) >= 20) break;
  }
  return $out;
}
// What a correction changes against the line as signed (words compared the way they are stored, spaces tidied).
function cx6_fix_changes($f, $line){
  $l = is_array($line) ? $line : [];
  return ['label' => $f['label'] !== '' && $f['label'] !== cx6_text($l['label'] ?? '', 200),
          'desc' => $f['desc'] !== '' && $f['desc'] !== cx6_text($l['desc'] ?? '', 600),
          'price' => (float)$f['delta'] != 0.0];
}
function cx6_fix_sum($vals){ $t = 0.0; foreach (cx6_fix_rows($vals) as $f) $t += $f['delta']; return round($t, 2); }
// The signed quote's lines a correction can point at: the upgrades in the price and the options chosen.
function cx6_quote_lines($job){
  $q = is_array($job) ? ($job['quote'] ?? null) : null;
  if (!is_array($q) || ($q['status'] ?? '') !== 'approved' || empty($q['approval']) || !is_array($q['approval'])) return [];
  $out = [];
  foreach ((array)($q['baseadds'] ?? []) as $x) if (is_array($x) && trim((string)($x['label'] ?? '')) !== '' && (string)($x['id'] ?? '') !== '')
    $out[] = ['ref' => 'add:' . $x['id'], 'label' => (string)$x['label'], 'desc' => (string)($x['desc'] ?? ''), 'group' => 'In the price'];
  $ids = array_map('strval', (array)($q['approval']['ids'] ?? []));
  foreach ((array)($q['items'] ?? []) as $it) if (is_array($it) && in_array((string)($it['id'] ?? ''), $ids, true))
    $out[] = ['ref' => 'opt:' . $it['id'], 'label' => (string)($it['label'] ?? ''), 'desc' => (string)($it['desc'] ?? ''), 'price' => (float)($it['price'] ?? 0), 'group' => 'Option chosen'];
  return array_values(array_filter($out, fn($l) => preg_match('/^(add|opt):[A-Za-z0-9_\-]{1,80}$/', $l['ref'])));
}
// The snapshot with the corrections applied: the corrected words in place, what the signed proposal said, the change.
function cx6_scope_fix($sc, $q, $vals){
  $fx = cx6_fix_rows($vals);
  if (!$fx) return $sc;
  $by = []; foreach ($fx as $f) $by[$f['ref']] = $f;
  $moved = 0.0; $n = 0;
  $apply = function(&$line, $f) use (&$moved, &$n){
    $ch = cx6_fix_changes($f, $line);
    if (!$ch['label'] && !$ch['desc'] && !$ch['price']) return;   // a correction that changes nothing is left out
    $oldL = (string)$line['label']; $oldD = (string)$line['desc'];
    if ($ch['label']) $line['label'] = $f['label'];
    if ($ch['desc']) $line['desc'] = $f['desc'];
    $line['was'] = $ch['label'] ? $oldL : '';                                  // the name as signed, when the name changed
    $line['was_desc'] = (!$ch['label'] && $ch['desc']) ? $oldD : '';            // else the description as signed, when that changed
    $line['fix'] = $f['delta'];
    $moved += $f['delta']; $n++;
  };
  $i = 0;
  foreach ((array)($q['baseadds'] ?? []) as $x) {
    if (!is_array($x) || trim((string)($x['label'] ?? '')) === '') continue;
    $ref = 'add:' . (string)($x['id'] ?? '');
    if (isset($by[$ref], $sc['adds'][$i])) { $apply($sc['adds'][$i], $by[$ref]); unset($by[$ref]); }
    $i++;
  }
  $ids = array_map('strval', (array)($q['approval']['ids'] ?? [])); $i = 0;
  foreach ((array)($q['items'] ?? []) as $it) {
    if (!is_array($it) || !in_array((string)($it['id'] ?? ''), $ids, true)) continue;
    $ref = 'opt:' . (string)$it['id'];
    if (isset($by[$ref], $sc['opts'][$i])) { $apply($sc['opts'][$i], $by[$ref]); unset($by[$ref]); }
    $i++;
  }
  if (!$n) return $sc;
  $sc['fixes'] = $n;
  $sc['fix_sum'] = round($moved, 2);
  $sc['price'] = round($sc['price'] + $moved, 2);
  return $sc;
}
// The price, built up line by line, for the room's receipt and the summary page.
function cx6_price_parts($sc){
  $out = [];
  foreach (cx5_scope_lines($sc) as $l) if ($l['fix'] !== null) $out[] = ['kind' => 'fix', 'label' => $l['label'], 'was' => $l['was'], 'amt' => (float)$l['fix']];
  foreach ((array)$sc['extra'] as $x) $out[] = ['kind' => 'add', 'label' => (string)$x['label'], 'was' => '', 'amt' => (float)$x['price']];
  return $out;
}

/* ------------------------------------------------------------------ draws in multiples of 18 */
function cx6_r18($vals){ return is_array($vals) && (string)($vals['DRAW_R18'] ?? '') === '1'; }
function cx6_round18($x){ return round(((float)$x) / 18) * 18; }
function cx6_fee($vals){ return (float)preg_replace('/[^0-9.]/', '', (string)($vals['FEE'] ?? '')); }
// Every draw in dollars, in order: to the nearest multiple of 18 with the tick on, else to the dollar, the last one
// taking what is left so they always add up to the price. Null when paid in full or the shares do not make 100%.
function cx6_draw_amounts($vals, $r18 = null){
  if (!is_array($vals) || (($vals['PAY_MODE'] ?? 'draws') === 'full')) return null;
  $rows = function_exists('contract_json_val') ? (array)contract_json_val($vals, 'DRAW_ROWS') : [];
  $fee = cx6_fee($vals);
  if (!$rows || $fee <= 0) return null;
  $r18 = $r18 === null ? cx6_r18($vals) : (bool)$r18;
  $rows = array_values($rows); $n = count($rows); $sum = 0.0; $pt = 0.0; $out = [];
  foreach ($rows as $i => $r) {
    $f = (string)($r['field'] ?? ('DRAW' . ($i + 1) . '_PCT'));
    $pct = (float)preg_replace('/[^0-9.]/', '', (string)($vals[$f] ?? ''));
    $pt += $pct; $raw = $fee * $pct / 100;
    $amt = $i < $n - 1 ? ($r18 ? cx6_round18($raw) : round($raw)) : round($fee - $sum, 2);
    $sum += $amt;
    $out[] = ['pct' => $pct, 'raw' => $raw, 'amt' => $amt, 'trigger' => (string)($r['trigger'] ?? '')];
  }
  return abs($pt - 100) >= 0.005 ? null : $out;   // the same test as step 4 (cx_pay.js)
}
// Section 5 with the tick on: the share column becomes the amount in dollars, with the contract price under it.
function cx6_draw_table($b, $vals){
  if (!cx6_on($vals) || !cx6_r18($vals)) return $b;
  $am = cx6_draw_amounts($vals);
  if (!$am || !is_array($b['rows'] ?? null)) return $b;
  $rows = $b['rows']; $k = 0; $tmpl = null;
  foreach ($rows as $ri => $r) {
    if (!isset($r['cells'][3])) continue;
    $c3 = (string)($r['cells'][3]['text'] ?? '');
    if (preg_match('/^\{\{DRAW\d+_PCT\}\}$/', $c3)) {
      if (!isset($am[$k])) return $b;
      $rows[$ri]['cells'][3]['text'] = cx5_money($am[$k]['amt']); $k++;
      if ($tmpl === null) $tmpl = $rows[$ri];
    } elseif ($c3 === 'Share') $rows[$ri]['cells'][3]['text'] = 'Amount';
  }
  if ($k !== count($am) || $tmpl === null) return $b;
  foreach ($tmpl['cells'] as $ci => $c) { $tmpl['cells'][$ci]['text'] = ''; $tmpl['cells'][$ci]['bold'] = true; $tmpl['cells'][$ci]['shade'] = true; unset($tmpl['cells'][$ci]['bronze']); }
  $tmpl['cells'][1]['text'] = 'Contract price';
  $tmpl['cells'][3]['text'] = cx5_money(cx6_fee($vals));
  $rows[] = $tmpl;
  $b['rows'] = $rows;
  return $b;
}
// The tick's starting point on a contract that has never been saved with it: on when the signed quote was rounded.
function cx6_r18_default($job){ return (is_array($job) && !empty($job['quote']['r18'])) ? '1' : '0'; }

/* ------------------------------------------------------------------ what step 5 says about all this */
function cx6_checks($cid, $vals, $job = null){
  $out = [];
  $add = function($level, $title, $sub = '') use (&$out){ $out[] = ['level' => $level, 'title' => $title, 'sub' => $sub]; };
  $fx = cx6_fix_rows($vals);
  if ($fx) {
    $lines = []; foreach (cx6_quote_lines($job) as $l) $lines[$l['ref']] = $l;
    $no = 0; $live = 0;
    foreach ($fx as $f) {
      $no++;
      if (!isset($lines[$f['ref']])) { $add('block', 'Correction ' . $no . ' points at a line that is not on the signed quote', 'Pick the quote line again in "Corrections to the signed quote", or remove the correction.'); continue; }
      $ch = cx6_fix_changes($f, $lines[$f['ref']]);
      if (!$ch['label'] && !$ch['desc'] && !$ch['price']) { $add('warn', 'Correction ' . $no . ' changes nothing, so it is left out', $lines[$f['ref']]['label'] . ' reads as signed, at the signed price. Change the words or the price, or remove the correction.'); continue; }
      if (!$ch['label'] && !$ch['desc']) $add('warn', 'Correction ' . $no . ' changes only the price', $lines[$f['ref']]['label'] . ' keeps the words the client signed. If the words were wrong too (a size, a length), type the corrected words so the client sees why the price moved.');
      $live++;
    }
    if (($vals['NO_QUOTE'] ?? '') === '1') $add('warn', 'The corrections are not used', 'This contract is set to "no portal quote", so its price is typed by hand and the corrections do not apply.');
    elseif ($live) $add('ok', $live . ' correction' . ($live === 1 ? '' : 's') . ' to the signed quote', 'Exhibit C prints the corrected words, marked Corrected, and the price changes by ' . cx6_signed_money(cx6_fix_sum($vals)) . '.');
  }
  if (cx6_r18($vals) && (($vals['PAY_MODE'] ?? 'draws') !== 'full')) {
    $fee = cx6_fee($vals); $am = cx6_draw_amounts($vals);
    if ($fee > 0 && abs(fmod($fee, 18)) > 0.001 && $am && end($am)['amt'] >= 0) $add('warn', 'The contract price is not a multiple of 18', 'At ' . cx5_money($fee) . ', every draw but the last is a multiple of 18 and the last one is ' . cx5_money(end($am)['amt']) . '. Make the price a multiple of 18 if every draw should be.');
    $lst = $am ? end($am) : null;
    if ($lst && ($lst['amt'] < 0 || ($lst['amt'] != 0 && $lst['pct'] == 0))) $add('block', 'Rounded to 18, the last draw would be ' . ($lst['amt'] < 0 ? '-' : '') . cx5_money(abs($lst['amt'])), 'Change the shares in step 4 so the last draw has a share of its own, or untick Round every draw to a multiple of 18.');
    elseif ($am && !($fee > 0 && abs(fmod($fee, 18)) > 0.001)) $add('ok', 'Draws in multiples of 18', implode(' · ', array_map(fn($a) => cx5_money($a['amt']), $am)));
  }
  return $out;
}

} // function_exists guard
