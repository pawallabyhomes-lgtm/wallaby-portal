<?php
/* ==========================================================================
   contract_lib.php  -  v2, 2026-09-07
   --------------------------------------------------------------------------
   Turns a stored contract template plus the facts of one job into a finished
   contract the client can read and sign on the portal.

   v2 adds, without changing any v1 function signature:
     - five templates (pool install, pool design, pre-construction,
       Residential Construction, Roof Replacement)
     - per-contract draw schedules: 2 or 5 draws, editable milestone wording,
       presets, and a "paid in full at signing" mode that swaps the draw table
       and the sentences that refer to it (exact-string swaps, tested)
     - attached documents (Exhibits) listed by title, revision, date and
       fingerprint, and the approved proposal's line items as an exhibit
     - money and percent formatting for the new fields, brand-aware entity
       fields for the roofing line

   THE ONE RULE THIS FILE EXISTS TO ENFORCE
   A contract must never reach a client with a blank left in it. Every function
   below that can produce a document refuses to do so if anything is unfilled.
   ========================================================================== */

if (!defined('CONTRACT_DIR')) define('CONTRACT_DIR', __DIR__ . '/data/contracts');
if (!defined('CONTRACT_PRESETS_FILE')) define('CONTRACT_PRESETS_FILE', (defined('DATA_DIR') ? DATA_DIR : __DIR__ . '/data') . '/contract_presets.json');
if (is_file(__DIR__ . '/cx_lib.php')) require_once __DIR__ . '/cx_lib.php';   // CX1: contract documents (exhibit slots, reference files, fingerprints)

/* --------------------------------------------------------------------------
   THE CONTRACT LIBRARY
   -------------------------------------------------------------------------- */
function contract_defs(){
  return [
    'pool_design' => [
      'title' => 'Pool Design & Permitting Agreement',
      'file'  => 'pool-design-permitting.json',
      'blurb' => 'Signature 02 on a pool job. Design fee paid in full up front.',
      'stage' => 2, 'brands' => ['pools'], 'draws' => 0, 'needs_quote' => false,
    ],
    'pool_install' => [
      'title' => 'Pool Installation Agreement',
      'file'  => 'pool-installation.json',
      'blurb' => 'Signature 03 on a pool job. The build contract. Price and scope come from the signed quote.',
      'stage' => 3, 'brands' => ['pools'], 'draws' => 5, 'needs_quote' => true,
      'full_swaps' => [
        'The contract price is payable in five draws. Each draw is earned when the trigger for it has occurred, and is invoiced then.'
          => 'The contract price is payable in full on signing, and no Work is scheduled until it is received.',
        'Draw 5 is payable on Handover, and the warranty period in Section 18 runs from that date.'
          => 'The warranty period in Section 18 runs from the date of Handover.',
      ],
      'count_swaps' => ['The contract price is payable in five draws.' => 'The contract price is payable in the draws set out below.', 'Draw 5 is payable on Handover' => 'The final draw is payable on Handover', 'from draw 5' => 'from the final draw'],
      'proposal_exhibit' => ['letter' => 'C', 'title' => 'Installation Proposal', 'before' => 'Signatures'],
    ],
    'preconstruction' => [
      'title' => 'Pre-Construction Agreement',
      'file'  => 'preconstruction.json',
      'blurb' => 'Stage 1 on a Homes job. Consulting and coordination fee.',
      'stage' => 1, 'brands' => ['homes'], 'draws' => 0, 'needs_quote' => false,
    ],
    'res_build' => [
      'title' => 'Residential Construction Agreement',
      'file'  => 'residential-construction.json',
      'blurb' => 'The build contract for any Homes job: custom home, addition, remodel, DADU. Schedules carry the project specifics.',
      'stage' => 3, 'brands' => ['homes'], 'draws' => 5, 'needs_quote' => true,
      'full_swaps' => [
        'The contract price is payable in five draws. Each draw is earned when the trigger for it has occurred, and is invoiced then. The trigger descriptions are written for a full build; on a remodel or an addition, a stage that does not arise is treated as reached when the corresponding stage of the Project is reached, and Contractor will say which in the invoice.'
          => 'The contract price is payable in full on signing, and no Work is scheduled until it is received.',
        'Draw 5 is payable on Handover, and the warranty period in Section 18 runs from that date.'
          => 'The warranty period in Section 18 runs from the date of Handover.',
      ],
      'count_swaps' => ['The contract price is payable in five draws.' => 'The contract price is payable in the draws set out below.', 'Draw 5 is payable on Handover' => 'The final draw is payable on Handover', 'from draw 5' => 'from the final draw'],
      'proposal_exhibit' => ['letter' => 'C', 'title' => 'Inclusions from the approved proposal', 'after' => 'Exhibit C'],
    ],
    'roof_replace' => [
      'title' => 'Roof Replacement Agreement',
      'file'  => 'roofing.json',
      'blurb' => 'Roofing only: the shingle covering and its named components. Two draws. Everything else is a separate agreement.',
      'stage' => 3, 'brands' => ['roof'], 'draws' => 2, 'needs_quote' => true,
      'full_swaps' => [
        'The contract price is payable in two draws. Each draw is earned when the trigger for it has occurred, and is invoiced then.'
          => 'The contract price is payable in full on Completion, and is invoiced then.',
      ],
      'count_swaps' => ['The contract price is payable in two draws.' => 'The contract price is payable in the draws set out below.', 'draw 2 is payable' => 'the final draw is payable', 'from draw 2' => 'from the final draw', 'payment of draw 2' => 'payment of the final draw'],
      'proposal_exhibit' => ['letter' => 'C', 'title' => 'Materials Schedule, from the approved quote', 'after' => 'Exhibit C'],
    ],
  ];
}

function contract_get($id){
  $d = contract_defs();
  return isset($d[$id]) ? ($d[$id] + ['id' => $id]) : null;
}

function contract_load($id){
  $def = contract_get($id);
  if (!$def) return null;
  $path = CONTRACT_DIR . '/' . $def['file'];
  if (!is_file($path)) return null;
  $doc = json_decode((string)file_get_contents($path), true);
  if (!is_array($doc) || empty($doc['blocks'])) return null;
  $doc['def'] = $def;
  return $doc;
}

function contract_available($brand = ''){
  $out = [];
  foreach (contract_defs() as $id => $def) {
    if (!is_file(CONTRACT_DIR . '/' . $def['file'])) continue;
    if ($brand !== '' && !empty($def['brands']) && !in_array($brand, $def['brands'], true)) continue;
    $out[$id] = $def + ['id' => $id];
  }
  return $out;
}

/* --------------------------------------------------------------------------
   WHAT NEEDS FILLING IN
   -------------------------------------------------------------------------- */
function contract_scan_fields($doc){
  $found = [];
  $eat = function($s) use (&$found) {
    if (preg_match_all('/\{\{([A-Z0-9_]+)\}\}/', (string)$s, $m)) foreach ($m[1] as $f) $found[$f] = true;
  };
  foreach (['footer', 'running_head', 'entity'] as $k) if (isset($doc[$k])) $eat($doc[$k]);
  foreach ($doc['blocks'] as $b) {
    if (($b['t'] ?? '') === 'table') {
      foreach (($b['rows'] ?? []) as $r) foreach (($r['cells'] ?? []) as $c) $eat($c['text'] ?? '');
    } else $eat($b['text'] ?? '');
  }
  return array_keys($found);
}

function contract_field_spec(){
  return [
    'DATE'             => ['label' => 'Agreement date', 'help' => 'Spelled out, so there is no 09/12 against 12/09 confusion.', 'auto' => 'date'],
    'OWNER_LEGAL_NAME' => ['label' => 'Owner full legal name', 'help' => 'Every person who holds title and will sign. Full legal names. "Keith" is not a legal name.', 'check' => 'legal_name'],
    'OWNER_SURNAME'    => ['label' => 'Owner surname', 'help' => 'Footer only. Two surnames: "Kozo / Bennett".', 'auto' => 'surname'],
    'PROPERTY_ADDRESS' => ['label' => 'Property address', 'help' => 'Street, city, state, ZIP.'],
    'PROJECT_DESCRIPTION' => ['label' => 'Project, one line', 'help' => 'Built from the quote. Edit if you want the wording different.'],
    'PROJECT_TYPE'     => ['label' => 'Project type', 'help' => 'Custom home, addition, remodel, detached accessory dwelling, outbuilding.'],
    'FEE'              => ['label' => 'Contract price', 'help' => 'From the signed quote. Formatted as currency for you.', 'check' => 'money'],
    'RECITALS'         => ['label' => 'Recitals', 'help' => 'Two or three sentences on what this owner is doing. No fees, sizes, cost figures or dates in it.', 'long' => true, 'check' => 'recitals'],
    'OWNER_EMAIL'      => ['label' => 'Owner email for notices', 'check' => 'email'],
    'START_DATE'       => ['label' => 'Approximate start', 'help' => 'Spelled out. It is an estimate; the contract says so.'],
    'COMPLETION_DATE'  => ['label' => 'Approximate completion', 'help' => 'Spelled out. It is an estimate; the contract says so.'],
    'PRIOR_FEE_CREDIT' => ['label' => 'Credit for a prior design or consulting fee', 'help' => 'Credited against draw 1. Type 0 if none.', 'check' => 'money'],
    'SOLD_BY'          => ['label' => 'Sold by', 'help' => 'The salesperson named on the contract. They have no authority to vary it.'],
    'SQUARES'          => ['label' => 'Roof area, squares', 'help' => 'From the measurement sheet, after pitch and before waste.', 'check' => 'number'],
    'SQ_RATE'          => ['label' => 'Per-square adjustment rate', 'help' => 'Added or credited per square beyond one square of difference at tear-off.', 'check' => 'money'],
    'DECK_SHEET_RATE'  => ['label' => 'Deck sheet rate', 'help' => 'Per sheet supplied and fastened, if the deck is unsound.', 'check' => 'money'],
    'WARRANTY_YEARS'   => ['label' => 'Workmanship warranty, years', 'help' => 'Set by the tier: 5, 10 or 15.', 'check' => 'number'],
    'ROOF_BRAND'       => ['label' => 'Roofing trading name', 'help' => 'From the brand settings.'],
    'ROOF_EMAIL'       => ['label' => 'Roofing notices email', 'check' => 'email'],
    'ROOF_PHONE'       => ['label' => 'Roofing telephone'],
  ] + contract_draw_spec();
}
function contract_draw_spec(){ $o = []; for ($i = 1; $i <= 10; $i++) $o['DRAW' . $i . '_PCT'] = ['label' => 'Draw ' . $i, 'group' => 'draws', 'check' => 'pct']; return $o; }
/* The draw fields a job actually uses: its edited rows if it has them, else the template's. */
function contract_draw_fields_for($id, $vals){
  $rows = contract_json_val($vals, 'DRAW_ROWS');
  if ($rows) { $o = []; for ($i = 1; $i <= count($rows); $i++) $o[] = 'DRAW' . $i . '_PCT'; return $o; }
  return contract_draw_fields($id);
}

/* Fields that are NOT typed on the form: they are carried as JSON in vals and
   consumed by the renderer. Never validated as blanks. */
function contract_meta_fields(){ return ['PAY_MODE', 'DRAW_ROWS', 'SIGNERS', 'EXHIBITS', 'PROPOSAL', 'QUOTE_FP']; }

/* --------------------------------------------------------------------------
   DRAWS
   -------------------------------------------------------------------------- */
function contract_draw_defaults($id = ''){
  $def = $id ? contract_get($id) : null;
  $n = $def['draws'] ?? 5;
  if ($n === 2) return ['DRAW1_PCT' => 40, 'DRAW2_PCT' => 60];
  if ($n === 0) return [];
  return ['DRAW1_PCT'=>10,'DRAW2_PCT'=>30,'DRAW3_PCT'=>25,'DRAW4_PCT'=>25,'DRAW5_PCT'=>10];
}
function contract_draw_fields($id = ''){
  if ($id === '') return ['DRAW1_PCT','DRAW2_PCT','DRAW3_PCT','DRAW4_PCT','DRAW5_PCT'];
  return array_keys(contract_draw_defaults($id));
}

/* The draw table as the template wrote it: trigger and description per row,
   read straight out of the document so the form starts from the real words. */
function contract_draw_rows_default($id){
  $doc = contract_load($id);
  $rows = [];
  if (!$doc) return $rows;
  foreach ($doc['blocks'] as $b){
    if (($b['t'] ?? '') !== 'table') continue;
    foreach (($b['rows'] ?? []) as $r){
      $cells = $r['cells'] ?? [];
      $share = '';
      foreach ($cells as $c) if (preg_match('/\{\{DRAW(\d)_PCT\}\}/', (string)($c['text'] ?? ''), $m)) $share = 'DRAW' . $m[1] . '_PCT';
      if ($share === '') continue;
      $rows[] = ['field' => $share, 'trigger' => (string)($cells[1]['text'] ?? ''), 'what' => (string)($cells[2]['text'] ?? '')];
    }
    if ($rows) return $rows;
  }
  return $rows;
}

/* Presets: a named draw schedule that can be applied to any contract with the
   same number of draws. Stored in data/contract_presets.json. */
function contract_presets_load(){
  $p = is_file(CONTRACT_PRESETS_FILE) ? json_decode((string)file_get_contents(CONTRACT_PRESETS_FILE), true) : null;
  if (!is_array($p)) $p = [];
  return $p;
}
function contract_presets_save($list){
  $dir = dirname(CONTRACT_PRESETS_FILE);
  if (!is_dir($dir)) @mkdir($dir, 0755, true);
  return (bool)file_put_contents(CONTRACT_PRESETS_FILE, json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
}
function contract_presets_for($id){
  $def = contract_get($id); $n = (int)($def['draws'] ?? 0);
  $out = [];
  foreach (contract_presets_load() as $p) if ((int)($p['draws'] ?? 0) === $n || ($p['mode'] ?? '') === 'full') $out[] = $p;
  return $out;
}

/* --------------------------------------------------------------------------
   FORMATTING AND CHECKING
   -------------------------------------------------------------------------- */
function contract_money($v){
  $n = (float)preg_replace('/[^0-9.\-]/', '', (string)$v);
  return '$' . number_format($n, ($n == floor($n)) ? 0 : 2);
}
function contract_pct($v){
  $n = (float)preg_replace('/[^0-9.\-]/', '', (string)$v);
  return (($n == floor($n)) ? (string)(int)$n : rtrim(rtrim(number_format($n, 2), '0'), '.')) . '%';
}

function contract_normalise($id, $vals){
  $spec = contract_field_spec();
  $meta = contract_meta_fields();
  $out = [];
  foreach ($vals as $k => $v) {
    if (in_array($k, $meta, true)) { $out[$k] = is_string($v) ? $v : json_encode($v); continue; }
    $v = trim((string)$v);
    $chk = $spec[$k]['check'] ?? '';
    if ($chk === 'money') $v = ($v === '') ? '' : contract_money($v);
    if ($chk === 'pct')   $v = ($v === '') ? '' : contract_pct($v);
    if ($chk === 'number') $v = ($v === '') ? '' : rtrim(rtrim(number_format((float)preg_replace('/[^0-9.\-]/', '', $v), 1), '0'), '.');
    $out[$k] = $v;
  }
  return $out;
}

function contract_json_val($vals, $key, $default = []){
  $raw = $vals[$key] ?? '';
  if (is_array($raw)) return $raw;
  $j = json_decode((string)$raw, true);
  return is_array($j) ? $j : $default;
}

function contract_validate($id, $vals, $job = null){
  $doc = contract_load($id);
  $errs = [];
  if (!$doc) return ['That contract template is not on the server yet.'];
  $def    = $doc['def'];
  $needed = contract_scan_fields($doc);
  $spec   = contract_field_spec();
  $full   = (($vals['PAY_MODE'] ?? 'draws') === 'full');
  $tmplF  = array_values(array_intersect(contract_draw_fields($id), $needed));
  $drawF  = $tmplF ? contract_draw_fields_for($id, $vals) : [];
  // the rendered table has exactly the job's rows, so template draw fields beyond them are not blanks
  $needed = array_values(array_diff($needed, array_diff($tmplF, $drawF)));
  foreach ($drawF as $f) if (!in_array($f, $needed, true)) $needed[] = $f;

  foreach ($needed as $f) {
    if ($full && in_array($f, $drawF, true)) continue;   // the draw table is gone in paid-in-full mode
    $v = trim((string)($vals[$f] ?? ''));
    $label = $spec[$f]['label'] ?? $f;
    if ($v === '') { $errs[] = "$label is empty."; continue; }
    if (strpos($v, '{{') !== false) { $errs[] = "$label still contains a blank."; continue; }
    switch ($spec[$f]['check'] ?? '') {
      case 'legal_name':
        if (!preg_match('/\p{L}{2,}[\s.].*\p{L}{2,}/u', $v)) $errs[] = "$label looks like a first name only. Put the full legal name of everyone who will sign.";
        elseif ($job && strcasecmp($v, trim((string)($job['client'] ?? ''))) === 0 && ($vals['LEGAL_OK'] ?? '') !== '1') $errs[] = "$label is the same as the name you use for this client day to day. If that IS their full legal name, tick 'This is the full legal name' under the signers and generate again.";   // v2.2: a check, not a wall
        break;
      case 'email':  if (!filter_var($v, FILTER_VALIDATE_EMAIL)) $errs[] = "$label is not a valid email address."; break;
      case 'money':  if (!preg_match('/^\$[\d,]+(\.\d{2})?$/', $v)) $errs[] = "$label is not a money amount."; break;
      case 'pct':    if (!preg_match('/^[\d.]+%$/', $v)) $errs[] = "$label is not a percentage."; break;
      case 'number': if (!is_numeric($v)) $errs[] = "$label is not a number."; break;
      case 'recitals':
        if (preg_match('/\$\s?[\d,]/', $v)) $errs[] = 'The recitals contain a dollar figure. Fees belong in their own section, not the recitals.';
        if (str_word_count($v) < 12) $errs[] = 'The recitals are too short. Two or three full sentences.';
        break;
    }
  }

  if ($drawF && !$full) {
    $sum = 0;
    foreach ($drawF as $f) $sum += (float)preg_replace('/[^0-9.]/', '', (string)($vals[$f] ?? '0'));
    if (abs($sum - 100) > 0.001) $errs[] = 'The draws add up to ' . rtrim(rtrim(number_format($sum, 2), '0'), '.') . '%, not 100%. Fix them before generating.';
    $rows = contract_json_val($vals, 'DRAW_ROWS');
    foreach ($rows as $i => $r) {
      if (trim((string)($r['trigger'] ?? '')) === '' || trim((string)($r['what'] ?? '')) === '') $errs[] = 'Draw ' . ($i + 1) . ' has no milestone wording.';
    }
  }
  if ($full && !empty($def['draws']) && empty($def['full_swaps'])) $errs[] = 'This contract cannot be set to paid in full.';

  // A build contract must be built from a signed quote, unless you have said this job has none.
  if (!empty($def['needs_quote']) && $job && ($vals['NO_QUOTE'] ?? '') !== '1') {
    $q = $job['quote'] ?? null;
    if (!is_array($q) || ($q['status'] ?? '') !== 'approved' || empty($q['approval'])) {
      $errs[] = 'The quote on this job has not been signed. The ' . $def['title'] . ' takes its price and scope from the signed quote. Tick "This job has no portal quote" to override.';
    }
  }
  if (function_exists('cx_validate')) $errs = array_merge($errs, cx_validate($id, $vals, $job));   // CX1: no generating against an older set or an empty slot
  return $errs;
}

/* --------------------------------------------------------------------------
   FILLING IN
   -------------------------------------------------------------------------- */
function contract_apply($text, $vals){
  return preg_replace_callback('/\{\{([A-Z0-9_]+)\}\}/', function($m) use ($vals){
    return isset($vals[$m[1]]) && $vals[$m[1]] !== '' && !is_array($vals[$m[1]]) ? $vals[$m[1]] : $m[0];
  }, (string)$text);
}

/* Quote fingerprint: the thing the contract was built from. If it changes,
   the contract is stale and the UI says so. */
function contract_quote_fingerprint($job){
  $q = $job['quote'] ?? null;
  if (!is_array($q) || empty($q['approval'])) return '';
  $a = $q['approval'];
  return substr(hash('sha256', json_encode([$a['total'] ?? 0, $a['ids'] ?? [], $a['date'] ?? '', $a['name'] ?? ''])), 0, 16);
}

/* The approved proposal, as rows the exhibit renderer can print. */
function contract_proposal_rows($job){
  $q = $job['quote'] ?? null;
  if (!is_array($q) || empty($q['approval'])) return [];
  $a = $q['approval']; $ids = $a['ids'] ?? [];
  $rows = [];
  $baseLabel = trim(($q['model_label'] ?? '') !== '' ? $q['model_label'] : 'Base scope');
  $base = (float)($a['client_base'] ?? 0);
  if ($base > 0) $rows[] = ['label' => $baseLabel, 'price' => $base];
  foreach (($q['items'] ?? []) as $it) {
    $picked = !empty($it['pre']) || in_array($it['id'] ?? '', $ids, true);
    if (!$picked) continue;
    $rows[] = ['label' => (string)($it['label'] ?? ''), 'price' => (float)($it['price'] ?? 0)];
  }
  $rows[] = ['label' => 'Total, as approved on ' . (string)($a['date'] ?? ''), 'price' => (float)($a['total'] ?? 0), 'total' => true];
  return $rows;
}

/* --------------------------------------------------------------------------
   RENDERING
   -------------------------------------------------------------------------- */
function contract_render($id, $vals, $mode = 'final'){
  $doc = contract_load($id);
  if (!$doc) return ['ok' => false, 'error' => 'Contract template not found on the server.'];
  $def = $doc['def'];
  $vals = contract_normalise($id, $vals);
  $full = (($vals['PAY_MODE'] ?? 'draws') === 'full');
  $drawRows = contract_json_val($vals, 'DRAW_ROWS');
  $exhibits = contract_json_val($vals, 'EXHIBITS');
  $proposal = contract_json_val($vals, 'PROPOSAL');
  $swaps = ($full && !empty($def['full_swaps'])) ? $def['full_swaps'] : [];
  if (!$full && $drawRows && count($drawRows) !== (int)($def['draws'] ?? 0) && !empty($def['count_swaps'])) $swaps = $swaps + $def['count_swaps'];
  if (function_exists('cx_swaps')) { $cxSw = cx_swaps($def, $vals); if ($cxSw === false && $mode === 'preview') return ['ok' => false, 'error' => 'The agreement template has changed, so its Section 3 no longer matches the exhibits. Ask Claude to update cx_lib.php before generating.']; if (is_array($cxSw)) $swaps = $swaps + $cxSw; }   // CX1: Section 3 and the order of precedence, written from the exhibits (Generate is refused by cx_validate if the template changed; a version already out still reads)

  $body = ''; $bullets = []; $unfilled = [];
  $txt = function($s) use ($vals, &$unfilled, $mode, $swaps) {
    $s = (string)$s;
    if ($swaps) $s = strtr($s, $swaps);
    $s = contract_apply($s, $vals);
    if (preg_match_all('/\{\{([A-Z0-9_]+)\}\}/', $s, $m)) {
      foreach ($m[1] as $f) $unfilled[$f] = true;
      if ($mode === 'preview') $s = preg_replace('/(\{\{[A-Z0-9_]+\}\})/', "\x01$1\x02", $s);
    }
    $s = htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    return str_replace(["\x01", "\x02"], ['<span class="cx-blank">', '</span>'], $s);
  };
  $flush = function() use (&$bullets, &$body) { if ($bullets) { $body .= "<ul class=\"cx-ul\">\n" . implode("\n", $bullets) . "\n</ul>\n"; $bullets = []; } };

  $blocks = $doc['blocks'];
  if (function_exists('cx_doc_blocks')) $blocks = cx_doc_blocks($doc, $blocks, $vals, $mode);   // CX3: Exhibit B down to the pool's own column; initials under the ticked paragraphs
  // ---- inject the proposal exhibit and the attached-documents exhibit ----
  $extra = [];
  if ($proposal && !empty($def['proposal_exhibit'])) $extra['proposal'] = contract_proposal_block($def['proposal_exhibit'], $proposal, $vals);
  if (!empty($def['proposal_exhibit']) && function_exists('cx5_scope_block') && ($cx5Sc = cx5_scope_block($def, $vals)) !== null) $extra['proposal'] = $cx5Sc;   // CX5: Exhibit C is every line of the signed quote, in its own words
  if ($exhibits) $extra['docs'] = contract_exhibits_block($exhibits, $def);
  if (function_exists('cx_docs_block') && ($cxDocs = cx_docs_block($def, $vals)) !== null) $extra['docs'] = $cxDocs;   // CX1: the schedule of exhibits, with fingerprints
  $injectedAfter = false;

  foreach ($blocks as $bi => $b) {
    $t = $b['t'] ?? 'p';
    // Attached documents and the proposal go in front of the Signatures page.
    if ($t === 'hx' && stripos((string)($b['text'] ?? ''), 'Signatures') === 0) {
      $flush();
      if (!empty($extra['proposal']) && !$injectedAfter) { $body .= $extra['proposal']; }
      if (!empty($extra['docs'])) { $body .= $extra['docs']; }
    }
    if ($t !== 'b') $flush();
    switch ($t) {
      case 'title':
        $cls = 'cx-title' . (!empty($b['rule']) ? ' cx-rule' : '') . (!empty($b['muted']) ? ' cx-muted' : '');
        $st  = !empty($b['size']) ? ' style="font-size:' . (((int)$b['size']) / 2) . 'pt"' : '';
        $body .= "<p class=\"$cls\"$st>" . $txt($b['text'] ?? '') . "</p>\n"; break;
      case 'hx':
        $body .= '<h2 class="cx-exhibit">' . $txt($b['text'] ?? '') . "</h2>\n";
        // proposal exhibit placed right after its exhibit heading's intro paragraph is handled below
        break;
      case 'h':  $body .= '<h3 class="cx-h">' . $txt($b['text'] ?? '') . "</h3>\n"; break;
      case 'cx_html': $body .= (string)($b['html'] ?? ''); break;   // CX5: the summary page at the front of the PDF, written (and escaped) by cx_terms.php
      case 'b':  $bullets[] = '<li>' . $txt($b['text'] ?? '') . '</li>'; break;
      case 'table':
        if (contract_table_is_draws($b)) {
          if ($full) { $body .= "<p class=\"cx-p cx-b\">" . $txt(contract_full_sentence($def, $vals)) . "</p>\n"; break; }
          if ($drawRows) $b = contract_table_with_rows($b, $drawRows);
          if (function_exists('cx6_draw_table')) $b = cx6_draw_table($b, $vals);   // CX6: with the round-to-18 tick, every draw in dollars
        }
        $body .= contract_render_table($b, $txt);
        break;
      default:
        $s = trim((string)($b['text'] ?? ''));
        if ($s === '') { $body .= "<div class=\"cx-gap\"></div>\n"; break; }
        $cls = 'cx-p';
        if (!empty($b['bold']))    $cls .= ' cx-b';
        if (!empty($b['italics'])) $cls .= ' cx-i';
        if (!empty($b['bronze']))  $cls .= ' cx-bronze';
        if (!empty($b['align']))   $cls .= ' cx-' . $b['align'];
        $body .= "<p class=\"$cls\">" . $txt($b['text']) . "</p>\n";
        // proposal exhibit: drop it after the intro paragraph of the named exhibit
        if (!empty($extra['proposal']) && !$injectedAfter && !empty($def['proposal_exhibit']['after'])) {
          $prev = $blocks[$bi - 1] ?? null;
          if ($prev && ($prev['t'] ?? '') === 'hx' && stripos((string)$prev['text'], $def['proposal_exhibit']['after']) === 0) { $body .= $extra['proposal']; $injectedAfter = true; }
        }
    }
  }
  $flush();

  $missing = array_keys($unfilled);
  if ($mode !== 'preview' && $missing) {
    return ['ok' => false, 'missing' => $missing,
      'error' => 'Not generated. This contract still has ' . count($missing) . ' blank ' . (count($missing) === 1 ? 'field' : 'fields') . ': ' . implode(', ', $missing) . '. A contract reaching a client with a blank on it is worse than no contract.'];
  }
  return ['ok' => true, 'missing' => $missing, 'title' => $def['title'], 'html' => contract_page($doc, $body, $vals, $mode)];
}

function contract_table_is_draws($b){
  foreach (($b['rows'] ?? []) as $r) foreach (($r['cells'] ?? []) as $c) if (preg_match('/\{\{DRAW\d_PCT\}\}/', (string)($c['text'] ?? ''))) return true;
  return false;
}

/* Rebuild the draw table from the job's edited rows: same header row, same
   column widths, the trigger and description replaced, the share merge field
   kept so the percentage still comes from the field. */
function contract_table_with_rows($b, $rows){
  $head = null; $tmpl = null;
  foreach (($b['rows'] ?? []) as $r) {
    $isDraw = false;
    foreach (($r['cells'] ?? []) as $c) if (preg_match('/\{\{DRAW\d_PCT\}\}/', (string)($c['text'] ?? ''))) $isDraw = true;
    if ($isDraw) { if (!$tmpl) $tmpl = $r; } elseif (!$head) $head = $r;
  }
  if (!$tmpl) return $b;
  $out = $head ? [$head] : [];
  $n = 0;
  foreach ($rows as $r) {
    $n++;
    $row = $tmpl;
    $row['cells'][0]['text'] = (string)$n;
    $row['cells'][1]['text'] = (string)($r['trigger'] ?? '');
    $row['cells'][2]['text'] = (string)($r['what'] ?? '');
    $row['cells'][3]['text'] = '{{' . ($r['field'] ?? ('DRAW' . $n . '_PCT')) . '}}';
    $out[] = $row;
  }
  $b['rows'] = $out;
  return $b;
}

function contract_full_sentence($def, $vals){
  $fee = $vals['FEE'] ?? '{{FEE}}';
  if (($def['id'] ?? '') === 'roof_replace') return 'The contract price of ' . $fee . ' is payable in full on Completion, and is invoiced then.';
  return 'The contract price of ' . $fee . ' is payable in full on signing, and no Work is scheduled until it is received.';
}

function contract_proposal_block($cfg, $rows, $vals){
  $h = '';
  if (!empty($cfg['before'])) $h .= '<h2 class="cx-exhibit">Exhibit ' . htmlspecialchars($cfg['letter'] ?? 'C') . '  —  ' . htmlspecialchars($cfg['title']) . "</h2>\n"
     . '<p class="cx-p cx-i">The proposal Owner approved on Contractor’s project portal, line by line. It forms part of this Agreement under Section 3.</p>' . "\n";
  else $h .= '<p class="cx-p cx-i">' . htmlspecialchars($cfg['title']) . ':</p>' . "\n";
  $h = str_replace('  —  ', '. ', $h);   // CX3: "Exhibit C. Installation Proposal", like the other exhibit headings, without the long dash
  $h .= "<table class=\"cx-t\"><colgroup><col style=\"width:78%\"><col style=\"width:22%\"></colgroup>\n";
  $h .= '<tr><td class="cx-shade cx-b">Line item</td><td class="cx-shade cx-b cx-right">Price</td></tr>' . "\n";
  foreach ($rows as $r) {
    $cls = !empty($r['total']) ? ' class="cx-b"' : '';
    $h .= "<tr><td$cls>" . htmlspecialchars((string)($r['label'] ?? '')) . "</td><td class=\"cx-right" . (!empty($r['total']) ? ' cx-b' : '') . "\">" . htmlspecialchars(contract_money($r['price'] ?? 0)) . "</td></tr>\n";
  }
  return $h . "</table>\n";
}

function contract_exhibits_block($list, $def){
  $h = '<h2 class="cx-exhibit">Attached Documents</h2>' . "\n"
     . '<p class="cx-p cx-i">The documents scheduled below form part of this Agreement, at the revision and date stated, identified by file fingerprint. Each is available on Owner’s project page. Where a document is also scheduled in an Exhibit above, that Exhibit governs its order of precedence.</p>' . "\n";
  $h .= "<table class=\"cx-t\"><colgroup><col style=\"width:8%\"><col style=\"width:20%\"><col style=\"width:36%\"><col style=\"width:16%\"><col style=\"width:20%\"></colgroup>\n";
  $h .= '<tr><td class="cx-shade cx-b">#</td><td class="cx-shade cx-b">Type</td><td class="cx-shade cx-b">Title</td><td class="cx-shade cx-b">Revision · date</td><td class="cx-shade cx-b">Fingerprint</td></tr>' . "\n";
  $n = 0;
  foreach ($list as $e) {
    $n++;
    $h .= '<tr><td>' . $n . '</td><td>' . htmlspecialchars((string)($e['type'] ?? '')) . '</td><td>' . htmlspecialchars((string)($e['label'] ?? $e['file'] ?? '')) . '</td><td>'
       . htmlspecialchars(trim((string)($e['rev'] ?? '') . ' ' . (string)($e['date'] ?? ''))) . '</td><td style="font-family:ui-monospace,monospace;font-size:11px">' . htmlspecialchars(substr((string)($e['sha256'] ?? ''), 0, 16)) . '…</td></tr>' . "\n";
  }
  return $h . "</table>\n";
}

function contract_render_table($b, $txt){
  $cols = $b['cols'] ?? [];
  $tot  = array_sum($cols) ?: 1;
  $h = "<table class=\"cx-t\">\n";
  if ($cols) { $h .= "<colgroup>"; foreach ($cols as $w) $h .= '<col style="width:' . round($w / $tot * 100, 3) . '%">'; $h .= "</colgroup>\n"; }
  foreach (($b['rows'] ?? []) as $r) {
    $h .= "<tr>";
    foreach (($r['cells'] ?? []) as $c) {
      $cls = [];
      if (!empty($c['shade']))   $cls[] = 'cx-shade';
      if (!empty($c['bold']))    $cls[] = 'cx-b';
      if (!empty($c['italics'])) $cls[] = 'cx-i';
      if (!empty($c['bronze']))  $cls[] = 'cx-bronze';
      if (!empty($c['align']))   $cls[] = 'cx-' . $c['align'];
      $a = $cls ? ' class="' . implode(' ', $cls) . '"' : '';
      if (!empty($c['cx_img']) && strpos((string)$c['cx_img'], 'data:image/png;base64,') === 0) { $h .= "<td$a>" . '<img src="' . htmlspecialchars((string)$c['cx_img'], ENT_QUOTES, 'UTF-8') . '" alt="" style="height:38pt;max-width:100%"></td>'; continue; }   // CX4: a drawn signature in a signature block
      $h .= "<td$a>" . $txt($c['text'] ?? '') . '</td>';
    }
    $h .= "</tr>\n";
  }
  return $h . "</table>\n";
}

function contract_page($doc, $body, $vals, $mode){
  $head = htmlspecialchars(contract_apply($doc['running_head'] ?? '', $vals), ENT_QUOTES, 'UTF-8');
  $foot = htmlspecialchars(contract_apply($doc['footer'] ?? '', $vals), ENT_QUOTES, 'UTF-8');
  // ONLY the preview carries the warning banner (live fix of 2026-09-01): a client's PDF
  // must never contain the words "this cannot go to a client yet".
  $banner = ($mode === 'preview') ? '<div class="cx-warn">Your preview. Anything in bronze is still blank and this cannot go to a client yet.</div>' : '';
  return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
    . '<title>' . htmlspecialchars($doc['def']['title'], ENT_QUOTES, 'UTF-8') . '</title><style>' . contract_css($mode) . '</style></head><body><div class="cx-doc">'
    . $banner . '<div class="cx-run">' . $head . '</div>' . $body . '<div class="cx-foot">' . $foot . '</div></div></body></html>';
}

function contract_css($mode = 'final'){
  // The PDF is a legal document that has to sit on Letter paper and match the
  // Word template page for page. The screen version is a web page.
  if ($mode === 'pdf') return contract_css_pdf();
  return <<<CSS
:root{--ink:#23271F;--line:#D9D2C4;--sand:#F2EDE2;--bronze:#8A6D3B;--muted:#6B6F64}
*{box-sizing:border-box}
body{margin:0;background:#EDEAE3;color:var(--ink);font:14px/1.55 Calibri,Carlito,"Segoe UI",system-ui,sans-serif;-webkit-text-size-adjust:100%}
.cx-doc{max-width:8.5in;margin:24px auto;background:#fff;padding:0.9in 1in;box-shadow:0 1px 3px rgba(0,0,0,.12)}
.cx-run{font-size:11px;color:var(--muted);border-bottom:1px solid var(--line);padding-bottom:6px;margin-bottom:22px}
.cx-foot{font-size:11px;color:var(--muted);border-top:1px solid var(--line);padding-top:6px;margin-top:28px;text-align:center}
.cx-title{margin:0 0 4px;font-weight:700;font-size:17pt;line-height:1.25}
.cx-title.cx-muted{color:var(--muted);font-weight:400}
.cx-title.cx-rule{border-bottom:1.5px solid var(--ink);padding-bottom:8px;margin-bottom:16px}
.cx-h{margin:19px 0 7px;font-size:15px;font-weight:700}
.cx-exhibit{margin:34px 0 12px;padding-bottom:7px;font-size:16px;font-weight:700;border-bottom:1.5px solid var(--ink);page-break-before:always}
.cx-p{margin:0 0 9px}.cx-b{font-weight:700}.cx-i{font-style:italic}.cx-bronze{color:var(--bronze);font-weight:700}
.cx-right{text-align:right}.cx-center{text-align:center}.cx-gap{height:11px}
.cx-ul{margin:0 0 10px;padding-left:20px}.cx-ul li{margin:0 0 5px}
.cx-t{width:100%;border-collapse:collapse;margin:0 0 13px;font-size:13.5px;table-layout:fixed}
.cx-t td{border:1px solid var(--line);padding:6px 8px;vertical-align:top;word-wrap:break-word}
.cx-t .cx-shade{background:var(--sand)}
.cx-blank{background:#F6E9CF;color:var(--bronze);font-weight:700;padding:0 3px;border-radius:2px}
.cx-warn{background:#F6E9CF;border:1px solid var(--bronze);color:var(--bronze);padding:9px 12px;margin:0 0 20px;font-weight:700;font-size:13px}
@media print{body{background:#fff}.cx-doc{box-shadow:none;margin:0;padding:0;max-width:none}.cx-warn{display:none}.cx-t{page-break-inside:auto}.cx-t tr{page-break-inside:avoid}.cx-h,.cx-exhibit{page-break-after:avoid}}
@media(max-width:700px){.cx-doc{margin:0;padding:20px 16px}.cx-t{font-size:12.5px}.cx-t td{padding:5px 6px}}
CSS;
}

/* --------------------------------------------------------------------------
   Print measurements, matched to the Word template: Letter paper, 0.75in top
   and bottom, 1in left and right, 10pt Calibri at 1.36 line height. Keeping
   these the same is what stops the signed PDF and the Word file drifting apart
   in length.
   -------------------------------------------------------------------------- */
function contract_css_pdf(){
  return <<<CSS
@page { margin: 0.78in 1in 0.72in 1in; }
body { margin:0; color:#23271F; font-family: carlito, "DejaVu Sans", sans-serif;
       font-size:10pt; line-height:1.133; }
.cx-doc { margin:0; padding:0; background:#fff; }
.cx-run, .cx-foot { display:none; }
.cx-title { margin:0 0 3pt; font-weight:bold; font-size:12.5pt; line-height:1.2; }
.cx-title.cx-muted { color:#6B6F64; font-weight:normal; }
.cx-title.cx-rule { border-bottom:1.1pt solid #23271F; padding-bottom:5pt; margin-bottom:11pt; }
.cx-h { margin:12pt 0 5pt; font-size:11pt; font-weight:bold; page-break-after:avoid; }
.cx-exhibit { margin:0 0 8pt; padding-bottom:5pt; font-size:11.5pt; font-weight:bold;
              border-bottom:1.1pt solid #23271F; page-break-before:always;
              page-break-after:avoid; }
.cx-p { margin:0 0 6pt; text-align:left; }
.cx-b { font-weight:bold; } .cx-i { font-style:italic; }
.cx-bronze { color:#8A6D3B; font-weight:bold; }
.cx-right { text-align:right; } .cx-center { text-align:center; }
.cx-gap { height:6pt; }
.cx-ul { margin:0 0 6pt; padding-left:14pt; }
.cx-ul li { margin:0 0 3pt; }
.cx-t { width:100%; border-collapse:collapse; margin:0 0 8pt; font-size:9.5pt; }
.cx-t td { border:0.6pt solid #D9D2C4; padding:4.2pt 6.5pt; vertical-align:top; line-height:1.075; }
.cx-t .cx-shade { background-color:#F2EDE2; }
.cx-blank { color:#8A6D3B; font-weight:bold; }
.cx-warn { display:none; }
CSS;
}
