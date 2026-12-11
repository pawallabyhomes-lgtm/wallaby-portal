<?php
// bid_lib.php - Bid-out engine (pack v1.3, 2026-09-11).
//
// One request = one job + one trade + a scope sheet + the drawings to share + the
// partners asked. Each partner gets a private token link (bid.php?t=...), prices the
// scope line by line (In / Out / By others), and the office compares everybody on
// the SAME scope with plug numbers for the lines a bidder left out. Award writes the
// price onto the job. Nothing here touches quotes, contracts or Odoo.
//
// Storage (flat JSON, same as the rest of the portal):
//   data/bids.json                     flat array of request ids
//   data/bids/<id>/request.json        the request, recipients, bids, plugs, activity
//   data/scope_templates/<trade>.json  the office's saved scope sheet per trade
//   <private>/bids/<id>/<partner>/     files a bidder attaches (outside the docroot)
//
// Depends on lib.php (jobs, mail, esc) and partner_lib.php (partners, docs).

require_once __DIR__ . '/partner_lib.php';

const BID_PRICE_AS   = ['lump' => 'One price', 'unit' => 'Price per unit', 'yesno' => 'Yes / no'];
const BID_LINE_STATUS = ['in' => 'In', 'out' => 'Out', 'others' => 'By others'];
const BID_REQ_STATUS  = ['draft', 'open', 'awarded', 'closed'];
const BID_RCPT_STATUS = ['sent' => 'Sent, not opened', 'opened' => 'Opened, no bid yet', 'bid' => 'Bid in', 'declined' => 'Declined', 'late' => 'No reply by due date'];
const BID_DECLINE_REASONS = ['booked' => 'Booked out', 'far' => 'Too far', 'scope' => 'Not my scope', 'other' => 'Other'];
const BID_LINK_GRACE_DAYS = 3;      // the link keeps working this long after the due date
const BID_NUDGE_UNOPENED_DAYS = 2;  // first nudge when not opened after this many days
const BID_NUDGE_MAX = 2;

// ---------------------------------------------------------------- paths + ids

function bids_index_file(){ return DATA_DIR . '/bids.json'; }
function bid_data_dir(){ return DATA_DIR . '/bids'; }
function bid_dir($id){ return bid_data_dir() . '/' . $id; }
function bid_private_root(){ return rtrim(PORTAL_PRIVATE_DIR, '/') . '/bids'; }
function bid_private_dir($id, $partner = ''){ return bid_private_root() . '/' . $id . ($partner !== '' ? '/' . $partner : ''); }
function bid_templates_dir(){ return DATA_DIR . '/scope_templates'; }

function bid_valid_id($id){ return (bool)preg_match('/^bid-\d{8}-[a-z0-9]{4,8}$/', (string)$id); }
function bid_new_id($ts = null){
  $ts = $ts ?: time();
  $idx = bids_index();
  do { $id = 'bid-' . date('Ymd', $ts) . '-' . substr(bin2hex(random_bytes(3)), 0, 4); } while (in_array($id, $idx, true));
  return $id;
}

function bids_index(){
  $f = bids_index_file();
  if (!is_file($f)) return [];
  $j = json_decode((string)file_get_contents($f), true);
  return is_array($j) ? array_values(array_filter($j, 'bid_valid_id')) : [];
}
function save_bids_index($list){
  if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
  file_put_contents(bids_index_file(), json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
}
function load_bid($id){
  if (!bid_valid_id($id)) return null;
  $f = bid_dir($id) . '/request.json';
  if (!is_file($f)) return null;
  $r = json_decode((string)file_get_contents($f), true);
  return is_array($r) ? $r : null;
}
function save_bid($r){
  $id = $r['id'] ?? '';
  if (!bid_valid_id($id)) return false;
  $d = bid_dir($id);
  if (!is_dir($d)) @mkdir($d, 0755, true);
  $r['updated'] = time();
  $ok = file_put_contents($d . '/request.json', json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false;
  if ($ok){
    $idx = bids_index();
    if (!in_array($id, $idx, true)){ $idx[] = $id; save_bids_index($idx); }
  }
  return $ok;
}
function bids_all(){
  $out = [];
  foreach (bids_index() as $id){ $r = load_bid($id); if ($r) $out[] = $r; }
  usort($out, fn($a, $b) => ((int)($b['created'] ?? 0)) <=> ((int)($a['created'] ?? 0)));
  return $out;
}
function bid_log(&$r, $type, $text, $who = ''){
  if ($who === '') $who = function_exists('portal_actor_name') ? portal_actor_name() : 'Office';
  $r['activity'] ??= [];
  $r['activity'][] = ['ts' => time(), 'date' => date('M j, Y g:i A'), 'type' => $type, 'text' => $text, 'who' => $who];
  if (count($r['activity']) > 250) $r['activity'] = array_slice($r['activity'], -250);
}

// ---------------------------------------------------------------- money

function bid_money($s){
  $s = trim((string)$s);
  if ($s === '') return null;
  $neg = str_starts_with($s, '-') || str_starts_with($s, '(');
  $n = preg_replace('/[^0-9.]/', '', $s);
  if ($n === '' || $n === '.') return null;
  $v = round((float)$n, 2);
  return $neg ? -$v : $v;
}
function bid_fmt($v, $blank = '-'){
  if ($v === null || $v === '') return $blank;
  return '$' . number_format((float)$v, 2);
}
function bid_fmt0($v, $blank = '-'){
  if ($v === null || $v === '') return $blank;
  return '$' . number_format((float)$v, 0);
}
function bid_qty($s){
  $n = preg_replace('/[^0-9.]/', '', (string)$s);
  return ($n === '' || $n === '.') ? null : (float)$n;
}

// ---------------------------------------------------------------- scope sheets

function bid_template_key($trade){
  $k = strtolower(trim((string)$trade));
  $k = preg_replace('/[^a-z0-9]+/', '-', $k);
  return trim($k, '-') ?: 'other';
}

/** The seeded scope sheets. The office edits and re-saves these from the screen. */
function bid_default_lines($trade){
  $L = function($t, $q = '', $u = 'ea', $as = 'lump', $req = true, $opt = false){ return ['text' => $t, 'qty' => $q, 'unit' => $u, 'price_as' => $as, 'required' => $req, 'optional' => $opt]; };
  $k = bid_template_key($trade);
  $sets = [
    'concrete-flatwork' => [
      $L('Remove existing surface and haul off'),
      $L('Grade and compact base, 4 in crusher run', '', 'sq ft', 'unit'),
      $L('Form, pour and broom-finish 4 in slab, 4000 psi, fiber mesh', '', 'sq ft', 'unit'),
      $L('Expansion and control joints, saw cut'),
      $L('Level the area to drawing grades'),
      $L('Cure and seal', '', 'sq ft', 'unit', false, true),
    ],
    'pavers-hardscape' => [
      $L('Excavate to depth and haul off', '', 'sq ft', 'unit'),
      $L('Base, 6 in compacted crusher run', '', 'sq ft', 'unit'),
      $L('Bedding sand and pavers, laid to pattern on drawings', '', 'sq ft', 'unit'),
      $L('Edge restraint', '', 'lf', 'unit'),
      $L('Level the area to drawing grades'),
      $L('Polymeric sand and compaction'),
      $L('Sealer', '', 'sq ft', 'unit', false, true),
    ],
    'drywall-paint' => [
      $L('Prime and two coats, walls and ceilings', '', 'sq ft', 'unit'),
      $L('Trim, doors and casings, semi-gloss', '', 'lf', 'unit'),
      $L('Patch and sand existing drywall'),
      $L('Masking and floor protection', '', 'ea', 'yesno'),
      $L('Paint supplied by you (yes) or by us (no)', '', 'ea', 'yesno'),
    ],
    'framing' => [
      $L('Wall framing per plans, labor and fasteners', '', 'sq ft', 'unit'),
      $L('Roof framing or trusses set', '', 'sq ft', 'unit'),
      $L('Sheathing and house wrap', '', 'sq ft', 'unit'),
      $L('Lumber supplied by you (yes) or by us (no)', '', 'ea', 'yesno'),
      $L('Crane or lift if needed'),
    ],
    'excavation-site-work' => [
      $L('Mobilization and demobilization'),
      $L('Strip and stockpile topsoil', '', 'cu yd', 'unit'),
      $L('Cut and fill to drawing grades', '', 'cu yd', 'unit'),
      $L('Haul off spoil', '', 'load', 'unit'),
      $L('Trenching for utilities', '', 'lf', 'unit'),
      $L('Erosion control, silt fence', '', 'lf', 'unit'),
    ],
  ];
  if (isset($sets[$k])) return $sets[$k];
  return [
    $L('Full scope as drawn, labor and materials'),
    $L('Demolition and haul off'),
    $L('Materials supplied by you (yes) or by us (no)', '', 'ea', 'yesno'),
  ];
}

/** Clean a posted scope sheet into stable lines with ids. */
function bid_clean_lines($rows){
  $out = [];
  $n = 0;
  foreach ((array)$rows as $row){
    if (!is_array($row)) continue;
    $t = trim(mb_substr((string)($row['text'] ?? ''), 0, 200));
    if ($t === '') continue;
    $as = (string)($row['price_as'] ?? 'lump');
    if (!isset(BID_PRICE_AS[$as])) $as = 'lump';
    $id = preg_replace('/[^a-z0-9]/', '', (string)($row['id'] ?? ''));
    if ($id === '') $id = 'l' . substr(bin2hex(random_bytes(3)), 0, 5);
    $out[] = [
      'id' => $id,
      'text' => $t,
      'qty' => trim(mb_substr((string)($row['qty'] ?? ''), 0, 20)),
      'unit' => trim(mb_substr((string)($row['unit'] ?? ''), 0, 12)),
      'price_as' => $as,
      'required' => !empty($row['required']),
      'optional' => !empty($row['optional']),
    ];
    $es = trim(mb_substr((string)($row['text_es'] ?? ''), 0, 240));   // v3.0: the line in Spanish, kept only when there is one
    if ($es !== '') $out[count($out) - 1]['text_es'] = $es;
    if (++$n >= 40) break;
  }
  return $out;
}
function bid_template_get($trade){
  $f = bid_templates_dir() . '/' . bid_template_key($trade) . '.json';
  if (is_file($f)){
    $j = json_decode((string)file_get_contents($f), true);
    if (is_array($j) && !empty($j['lines'])) return bid_clean_lines($j['lines']);
  }
  if (str_starts_with((string)$trade, 'price:')){   // v1.6: a fresh item list for a supplier price request
    return bid_clean_lines([['text' => 'First item: replace with what you need, e.g. Crushed stone 57', 'qty' => '20', 'unit' => 'ton', 'price_as' => 'unit', 'required' => 1], ['text' => 'Second item', 'qty' => '1', 'unit' => 'ea', 'price_as' => 'unit', 'required' => 1], ['text' => 'Delivery to site', 'qty' => '1', 'unit' => 'trip', 'price_as' => 'lump', 'required' => 0]]);
  }
  return bid_clean_lines(bid_default_lines($trade));
}
function bid_template_save($trade, $lines){
  $d = bid_templates_dir();
  if (!is_dir($d)) @mkdir($d, 0755, true);
  $rec = ['trade' => trim((string)$trade), 'lines' => bid_clean_lines($lines), 'updated' => time()];
  return file_put_contents($d . '/' . bid_template_key($trade) . '.json', json_encode($rec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false;
}

/** Every trade the office can bid to: the partners' trades plus the seeded sheets. */
function bid_trades(){
  $set = ['Concrete / flatwork', 'Pavers / hardscape', 'Drywall / paint', 'Framing', 'Excavation / site work'];
  foreach (partners_visible() as $P){ if (function_exists('dir_is_professional') && dir_is_professional($P)) continue; if (function_exists('dir_kind') && dir_kind($P) === 'supplier') continue; foreach (($P['trades'] ?? []) as $t){ $t = trim(function_exists('tl_show') ? tl_show($t) : (string)$t); if ($t !== '' && !in_array($t, $set, true) && (!function_exists('bid2_clean_trade_word') || bid2_clean_trade_word($t))) $set[] = $t; } }   // v3.0: no fragments like "and paint", no supplier words
  if (is_dir(bid_templates_dir())) foreach (glob(bid_templates_dir() . '/*.json') as $f){
    $j = json_decode((string)file_get_contents($f), true);
    $t = trim((string)($j['trade'] ?? '')); if ($t !== '' && !str_starts_with($t, 'price:') && !in_array($t, $set, true)) $set[] = $t;   // v1.6: item sheets for suppliers are not trades
  }
  natcasesort($set);
  return array_values($set);
}

// ---------------------------------------------------------------- partners for a request

function bid_partner_areas($P){ return partner_split_list($P['service_areas'] ?? ''); }
function bid_partner_anywhere($P){
  foreach (bid_partner_areas($P) as $a) if (stripos($a, 'anywhere') !== false || stripos($a, 'middle tn') !== false) return true;
  return false;
}
function bid_partner_coi_ok($P){
  $d = $P['docs']['coi'] ?? [];
  if (empty($d['ok'])) return false;
  $exp = (int)($d['expires'] ?? 0);
  return !($exp && $exp < time());
}
function bid_partner_trade_match($P, $trade){
  $tid = function_exists('tl_find') ? tl_find($trade) : '';
  $t = strtolower(trim(function_exists('tl_show') ? tl_show($trade) : (string)$trade));
  foreach (($P['trades'] ?? []) as $x){
    if ($tid !== '' && tl_find($x) === $tid) return true;   // TX1: an id and a trade's name (old names too) are the same trade
    $x = strtolower(trim(function_exists('tl_show') ? tl_show($x) : (string)$x));
    if ($x === $t) return true;
    // "Concrete / flatwork" vs "concrete": match on the first word when the office typed a short trade
    $tw = preg_split('/[^a-z0-9]+/', $t)[0] ?? ''; $xw = preg_split('/[^a-z0-9]+/', $x)[0] ?? '';
    if ($tw !== '' && strlen($tw) >= 4 && $tw === $xw) return true;
  }
  return false;
}

/**
 * Who should get this request. Returns rows of [partner, on (pre-ticked), why (plain English)].
 * Only approved / active partners are offered; vetted ones show greyed so the office can approve them first.
 */
function bid_match_partners($trade, $area = '', $requireCoi = false, $mode = 'bid', $cat = ''){
  $rows = [];
  $price = ($mode === 'price');
  foreach (partners_visible() as $P){
    $pk = function_exists('dir_kind') ? dir_kind($P) : 'trade';
    // v1.5/v1.6: bid-outs go to trades, price requests go to suppliers, professionals get neither
    if ($price ? $pk !== 'supplier' : $pk !== 'trade') continue;
    if (!empty($P['no_bids'])) continue;   // v3.0: the office's own card is never offered
    $stage = $P['stage'] ?? 'applied';
    // v1.7: Not approved (applied, reviewing, vetted) can be ticked with an amber tag; Unapproved show greyed and can never be ticked
    $blocked = function_exists('partner_is_unapproved') && partner_is_unapproved($P);
    if (!$blocked && !in_array($stage, ['approved', 'active', 'vetted', 'applied', 'reviewing'], true)) continue;
    if (!$blocked && !empty($P['dupe_of'])) continue;
    if ($cat !== '' && function_exists('cat_of') && !in_array($cat, cat_of($P), true)) continue;
    // v2.0.2: the trade may be one of the Setup > Categories names; anyone filed in that category matches too
    $inCat = false;
    if (!$price && function_exists('cat_slug') && function_exists('cat_of')){ $cid = cat_slug($trade); if ($cid !== 'cat' && in_array($cid, cat_of($P), true)) $inCat = true; }
    if (!$price && !$inCat && !bid_partner_trade_match($P, $trade)) continue;
    $why = []; $on = true;
    $tier = function_exists('partner_tier') ? partner_tier($P) : (in_array($stage, ['approved', 'active'], true) ? 'approved' : 'not_approved');
    if ($blocked){
      $rows[] = ['partner' => $P, 'on' => false, 'why' => partner_unapproved_summary($P), 'tier' => 'unapproved', 'blocked' => true];
      continue;
    }
    if ($tier !== 'approved'){ $why[] = 'not yet approved'; $on = false; }
    $areas = bid_partner_areas($P);
    if ($area !== '' && $areas && !bid_partner_anywhere($P)){
      $hit = false; foreach ($areas as $a) if (stripos($a, $area) !== false || stripos($area, $a) !== false) $hit = true;
      if (!$hit){ $why[] = 'usually works in ' . implode(', ', array_slice($areas, 0, 2)); $on = false; }
    }
    if (!$price && !bid_partner_coi_ok($P)){
      $why[] = 'insurance not on file or expired';
      if ($requireCoi) $on = false;
    }
    $st = bid_partner_stats($P['id']);
    if ($st['sent'] > 0){
      if ($st['last_declined']) $why[] = 'declined the last request';
      $why[] = $st['replied'] . ' of ' . $st['sent'] . ' answered' . ($st['won'] ? ', won ' . $st['won'] : '');
    }
    if (!$why) $why[] = $price ? (trim((string)($P['supplier']['branch'] ?? '')) !== '' ? $P['supplier']['branch'] : 'supplier') . (trim((string)($P['supplier']['account'] ?? '')) !== '' ? ', account ' . $P['supplier']['account'] : '') : (($areas ? implode(', ', array_slice($areas, 0, 2)) : 'area not given') . ' - paperwork current');
    $rows[] = ['partner' => $P, 'on' => $on, 'why' => implode(' - ', $why), 'tier' => $tier, 'blocked' => false];
  }
  usort($rows, function($a, $b){
    $ord = ['approved' => 0, 'not_approved' => 1, 'unapproved' => 2];
    if (($ord[$a['tier']] ?? 1) !== ($ord[$b['tier']] ?? 1)) return ($ord[$a['tier']] ?? 1) <=> ($ord[$b['tier']] ?? 1);
    if ($a['on'] !== $b['on']) return $a['on'] ? -1 : 1;
    return strcasecmp($a['partner']['company'] ?: $a['partner']['contact']['name'], $b['partner']['company'] ?: $b['partner']['contact']['name']);
  });
  return $rows;
}
function bid_partner_label($P){
  $c = trim((string)($P['company'] ?? '')); $n = trim((string)($P['contact']['name'] ?? ''));
  return $c !== '' ? $c : ($n !== '' ? $n : 'Partner');
}
function bid_partner_first($P){
  $n = trim((string)($P['contact']['name'] ?? ''));
  if ($n === '') return 'there';
  return preg_split('/\s+/', $n)[0];
}

// ---------------------------------------------------------------- job files that may be shared

/** Every file on the job that is NOT in an internal-only section. Never offer internal files. */
function bid_job_files($job){
  $out = [];
  foreach (($job['sections'] ?? []) as $sec){
    if (sec_is_internal($sec)) continue;
    foreach (($sec['items'] ?? []) as $it){
      $f = (string)($it['file'] ?? ''); if ($f === '') continue;
      $out[] = ['sec' => (string)($sec['id'] ?? ''), 'secname' => (string)($sec['name'] ?? ''), 'file' => $f,
                'label' => (string)(($it['label'] ?? '') ?: $f), 'type' => (string)($it['type'] ?? 'doc'), 'size' => (int)($it['size'] ?? 0), 'rev' => (string)($it['rev'] ?? '')];
    }
  }
  return $out;
}
/** Absolute path of a shared file, re-checked against the live job so a file moved to internal since sending is refused. */
function bid_file_path($req, $i){
  $f = $req['files'][$i] ?? null; if (!$f) return null;
  $job = load_job($req['job'] ?? ''); if (!$job) return null;
  foreach (($job['sections'] ?? []) as $sec){
    if (($sec['id'] ?? '') !== $f['sec']) continue;
    if (sec_is_internal($sec)) return null;
    foreach (($sec['items'] ?? []) as $it) if (($it['file'] ?? '') === $f['file']){
      $p = sec_files_dir($job['slug'], $sec) . '/' . $f['file'];
      $real = realpath($p); $base = realpath(sec_files_dir($job['slug'], $sec));
      if ($real && $base && str_starts_with($real, $base) && is_file($real)) return $real;
    }
  }
  return null;
}

// ---------------------------------------------------------------- tokens

function bid_token_new(){ return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '='); }
function bid_token_hash($raw){ return hash('sha256', (string)$raw); }
function bid_link($raw){ return rtrim(PORTAL_BASE_URL, '/') . '/bid.php?t=' . rawurlencode($raw); }
/** v1.7: a link to an Unapproved partner is switched off (view, files and submit). Lifting the block switches it back on, unless it has expired. */
function bid_link_blocked($r, $ri){
  $pid = (string)($r['recipients'][$ri]['partner'] ?? '');
  return $pid !== '' && function_exists('partner_bid_blocked') && partner_bid_blocked($pid);
}
const BID_LINK_BLOCKED_MSG = 'This bid link is no longer active';
/** Find [request, recipient index] for a raw token. Scans open and recently closed requests. */
function bid_find_by_token($raw){
  $raw = trim((string)$raw);
  if ($raw === '' || strlen($raw) > 80 || !preg_match('/^[A-Za-z0-9_\-]+$/', $raw)) return [null, -1];
  $h = bid_token_hash($raw);
  foreach (bids_index() as $id){
    $r = load_bid($id); if (!$r) continue;
    foreach (($r['recipients'] ?? []) as $i => $rc) if (hash_equals((string)($rc['token_hash'] ?? ''), $h)) return [$r, $i];
  }
  return [null, -1];
}
function bid_due_ts($req){ return (int)strtotime(($req['due'] ?? '') . ' 23:59:59'); }
function bid_link_alive($req){
  if (($req['status'] ?? '') === 'draft') return false;
  $js = (string)($req['job'] ?? '');   // ARC1: a request on an archived job is closed (its drawings and the job go with it)
  if ($js !== '' && function_exists('acc_job_archived') && function_exists('valid_slug') && valid_slug($js) && function_exists('load_job') && acc_job_archived(load_job($js))) return false;
  $due = bid_due_ts($req);
  return $due > 0 && time() <= $due + BID_LINK_GRACE_DAYS * 86400;
}
function bid_due_label($req){ $t = bid_due_ts($req); return $t ? date('D j M', $t) : ''; }

// ---------------------------------------------------------------- create + send

function bid_blank(){
  return ['id' => '', 'status' => 'draft', 'created' => time(), 'updated' => time(), 'created_by' => '',
          'job' => '', 'job_name' => '', 'title' => '', 'trade' => '', 'area' => '', 'scope' => '', 'walk' => '', 'due' => '',
          'lines' => [], 'files' => [], 'recipients' => [], 'plugs' => [], 'awarded_to' => -1, 'awarded_amount' => null, 'activity' => [],
          'mode' => 'bid', 'cat' => ''];   // v1.6: mode bid (trades price the work) or price (suppliers price the materials)
}
/** v1.6: is this a price request to suppliers rather than a bid-out to trades? */
function bid_is_price($r){ return (($r['mode'] ?? 'bid') === 'price'); }
function bid_noun($r, $cap = false){ $n = bid_is_price($r) ? 'price' : 'bid'; return $cap ? ucfirst($n) : $n; }
/**
 * Build a request from the Bid-this-out form. $partnerIds are the ticked partners.
 * Returns [request, rawTokens (index => raw)]. Nothing is emailed here.
 */
function bid_create($job, array $in, array $lines, array $fileIdx, array $partnerIds){
  $r = bid_blank();
  $r['id'] = bid_new_id();
  $r['created_by'] = function_exists('portal_actor_name') ? portal_actor_name() : 'Office';
  $r['job'] = (string)$job['slug'];
  $r['job_name'] = (string)($job['name'] ?? $job['slug']);
  $r['mode'] = (($in['mode'] ?? '') === 'price') ? 'price' : 'bid';   // v1.6
  $r['cat'] = trim(mb_substr((string)($in['cat'] ?? ''), 0, 40));
  if ($r['mode'] === 'price' && function_exists('cat_name') && trim((string)($in['trade'] ?? '')) === '') $in['trade'] = cat_name($r['cat']);
  $r['trade'] = trim(mb_substr((string)($in['trade'] ?? ''), 0, 60));
  $r['area'] = trim(mb_substr((string)($in['area'] ?? ''), 0, 60)) ?: 'Middle TN';
  $r['scope'] = trim(mb_substr((string)($in['scope'] ?? ''), 0, 1500));
  $r['walk'] = trim(mb_substr((string)($in['walk'] ?? ''), 0, 120));
  $due = trim((string)($in['due'] ?? ''));
  $r['due'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) ? $due : date('Y-m-d', strtotime('+7 days'));
  $r['title'] = trim(mb_substr((string)($in['title'] ?? ''), 0, 120)) ?: ($r['trade'] . ', ' . $r['job_name']);
  $r['lines'] = bid_clean_lines($lines);
  $all = bid_job_files($job);
  foreach ($fileIdx as $i){ $i = (int)$i; if (isset($all[$i])) $r['files'][] = $all[$i]; }
  $raw = [];
  foreach (array_unique(array_map('strval', $partnerIds)) as $pid){
    $P = load_partner($pid); if (!$P || !partner_can_see($P)) continue;
    if (function_exists('partner_is_unapproved') && partner_is_unapproved($P)) continue;   // v1.7: never an Unapproved partner, whatever the form posted
    $email = trim((string)($P['contact']['email'] ?? ''));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) continue;
    $t = bid_token_new();
    $r['recipients'][] = ['partner' => $pid, 'name' => bid_partner_label($P), 'email' => $email, 'token_hash' => bid_token_hash($t),
                          'status' => 'sent', 'sent' => 0, 'opened' => 0, 'views' => [], 'nudges' => [], 'bid' => null, 'history' => [],
                          'declined_reason' => '', 'questions' => []];
    $raw[count($r['recipients']) - 1] = $t;
  }
  return [$r, $raw];
}

/** The email one partner receives. Returns [subject, plainText, htmlInner, cta]. */
function bid_request_email($r, $rc, $raw){
  $brand = function_exists('job_brand') ? (job_brand(load_job($r['job']) ?: ['brand' => 'homes'])['name'] ?? 'Wallaby Homes') : 'Wallaby Homes';
  $first = 'there';
  $P = load_partner($rc['partner']); if ($P) $first = bid_partner_first($P);
  $due = bid_due_label($r);
  $nf = count($r['files']);
  $price = bid_is_price($r);
  $subject = ($price ? 'Price request: ' : 'Bid request: ') . $r['trade'] . ', ' . $r['area'] . ', due ' . $due;
  $lines = [];
  $lines[] = 'Hi ' . $first . ',';
  $lines[] = '';
  $lines[] = $price ? 'We are pricing a job in ' . $r['area'] . ' and would like your price on the ' . strtolower($r['trade']) . ' below, delivered or collected.'
                    : 'We have a ' . strtolower($r['trade']) . ' job coming up at a private residence in ' . $r['area'] . ' and would like a price from you.';
  $lines[] = '';
  if ($r['scope'] !== '') $lines[] = 'Scope: ' . $r['scope'];
  $lines[] = 'Drawings: ' . $nf . ' file' . ($nf === 1 ? '' : 's') . ', open them from the link below (the link works until ' . date('D j M', bid_due_ts($r) + BID_LINK_GRACE_DAYS * 86400) . ').';
  if ($r['walk'] !== '') $lines[] = 'Site walk: ' . $r['walk'];
  $lines[] = ($price ? 'Prices due: ' : 'Bids due: ') . $due;
  $lines[] = '';
  $lines[] = $price ? 'Please price each item through the link (a couple of minutes), tell us the lead time, and note anything you cannot supply. If it is not something you carry, a quick "no thanks" on the same page helps us too.'
                    : 'Please price it line by line through the link (about five minutes on your phone), tell us how soon you could start, and mark anything you would leave out. If it is not one for you, a quick "no thanks" on the same page helps us too.';
  $lines[] = '';
  $lines[] = 'Thanks,';
  $lines[] = (function_exists('portal_actor_name') ? portal_actor_name() : 'Winston Farzan');
  $lines[] = $brand;
  $plain = implode("\n", $lines) . "\n\n" . bid_link($raw) . "\n";
  $html = '';
  foreach ($lines as $l){ $html .= ($l === '' ? '<br>' : '<p style="margin:0 0 4px">' . esc($l) . '</p>'); }
  return [$subject, $plain, $html, [bid_link($raw), $price ? 'See the items and send your price' : 'View drawings and send your bid']];
}

/** Send to every recipient (one email each, nobody sees the others). Marks the request open. */
function bid_send(&$r, array $raw){
  if (function_exists('bid2_send')) return bid2_send($r, $raw);   // v3.0: the email Winston wrote, in the partner's language
  $sent = 0;
  $brand = function_exists('job_brand') ? (job_brand(load_job($r['job']) ?: ['brand' => 'homes'])['name'] ?? 'Wallaby Homes') : 'Wallaby Homes';
  foreach ($r['recipients'] as $i => &$rc){
    if (!isset($raw[$i]) || !empty($rc['sent'])) continue;
    if (function_exists('partner_bid_blocked') && partner_bid_blocked($rc['partner'] ?? '')) continue;   // v1.7
    [$subject, $plain, $htmlInner, $cta] = bid_request_email($r, $rc, $raw[$i]);
    $ok = bid_mail($rc['email'], $subject, $htmlInner, $plain, ['brand' => $brand, 'cta' => $cta, 'sub' => 'Bid request', 'note' => 'Only ' . $brand . ' sees your price. Reply through the button, not to this email.']);
    $rc['sent'] = time();
    $rc['send_ok'] = (bool)$ok;
    $sent++;
  }
  unset($rc);
  $r['status'] = 'open';
  bid_log($r, 'sent', 'Sent to ' . $sent . ' partner' . ($sent === 1 ? '' : 's') . ' for ' . $r['trade'] . ', due ' . bid_due_label($r));
  return $sent;
}

/** All outgoing partner email goes through here so a test rig can capture it. */
function bid_mail($to, $subject, $htmlInner, $plain, $o = []){
  if (function_exists('partner_email_bid_blocked') && partner_email_bid_blocked($to)){ $GLOBALS['BID_MAIL_BLOCKED'][] = ['to' => $to, 'subject' => $subject]; return false; }   // v1.7: never email an Unapproved partner
  if (function_exists('bid2_mail')) return bid2_mail($to, $subject, $htmlInner, $plain, $o);   // v3.0: charcoal and amber, safe in dark mode
  if (defined('BID_MAIL_CAPTURE') && BID_MAIL_CAPTURE){
    // test rigs only: keep the email in memory (and on disk when BID_MAIL_DUMP names a file) instead of sending
    $GLOBALS['BID_MAIL_LOG'][] = ['to' => $to, 'subject' => $subject, 'plain' => $plain, 'html' => $htmlInner, 'o' => $o];
    if (defined('BID_MAIL_DUMP') && BID_MAIL_DUMP !== '') @file_put_contents(BID_MAIL_DUMP, json_encode(['to' => $to, 'subject' => $subject, 'plain' => $plain]) . "\n", FILE_APPEND);
    return true;
  }
  if (!function_exists('portal_send_attach')) return false;
  return (bool)portal_send_attach($to, $subject, $htmlInner, $plain, $o);
}

// ---------------------------------------------------------------- the partner's side

function bid_mark_opened(&$r, $i, $ip = ''){
  $rc = &$r['recipients'][$i];
  $now = time();
  if (empty($rc['opened'])){ $rc['opened'] = $now; if (($rc['status'] ?? '') === 'sent') $rc['status'] = 'opened'; }
  $rc['views'][] = ['ts' => $now, 'ip' => substr((string)$ip, 0, 45)];
  if (count($rc['views']) > 60) $rc['views'] = array_slice($rc['views'], -60);
  unset($rc);
}

/**
 * A partner's bid from the keyless page. $post: lines[<id>][status|price], materials, labour, equipment,
 * total, start, valid_until, exclusions. Returns [ok, message].
 */
function bid_submit(&$r, $i, array $post, array $files = [], $ip = ''){
  if (!bid_link_alive($r)) return [false, 'This request has closed.'];
  $rc = &$r['recipients'][$i];
  if (($rc['status'] ?? '') === 'declined') return [false, 'You already said no to this one. Message us if that has changed.'];
  $bid = ['lines' => [], 'materials' => null, 'labour' => null, 'equipment' => null, 'total' => null, 'start' => '', 'valid_until' => '',
          'exclusions' => '', 'attachments' => [], 'submitted' => time(), 'ip' => substr((string)$ip, 0, 45), 'revision' => 1 + count($rc['history'] ?? [])];
  $sum = 0.0;
  foreach ($r['lines'] as $ln){
    $in = $post['lines'][$ln['id']] ?? [];
    $st = (string)($in['status'] ?? 'in'); if (!isset(BID_LINE_STATUS[$st])) $st = 'in';
    $price = bid_money($in['price'] ?? '');
    $yes = null;
    if ($ln['price_as'] === 'yesno'){ $yes = (($in['yes'] ?? '') === 'yes'); $price = bid_money($in['price'] ?? ''); }
    $amount = null;
    if ($st === 'in'){
      if ($ln['price_as'] === 'unit'){
        $q = bid_qty($ln['qty']); $amount = ($price !== null && $q !== null) ? round($price * $q, 2) : $price;
      } else $amount = $price;
      // An In line with no figure means "included in another line". That is allowed: the total is
      // what gets compared, and In says they are doing the work. Out and By others are the gaps.
    }
    if ($amount !== null && !$ln['optional'] && $st === 'in') $sum += $amount;
    $bid['lines'][$ln['id']] = ['status' => $st, 'price' => $price, 'amount' => $amount, 'yes' => $yes, 'note' => trim(mb_substr((string)($in['note'] ?? ''), 0, 300))];
  }
  foreach (['materials', 'labour', 'equipment'] as $k) $bid[$k] = bid_money($post[$k] ?? '');
  $bid['total'] = bid_money($post['total'] ?? '');
  if ($bid['total'] === null) $bid['total'] = round($sum, 2);
  if ($bid['total'] <= 0) return [false, 'Please give us your total bid.'];
  $bid['lines_sum'] = round($sum, 2);
  $bid['start'] = trim(mb_substr((string)($post['start'] ?? ''), 0, 60));
  $bid['valid_until'] = trim(mb_substr((string)($post['valid_until'] ?? ''), 0, 40));
  $bid['exclusions'] = trim(mb_substr((string)($post['exclusions'] ?? ''), 0, 2000));
  // attachments (their own quote on letterhead, photos) - outside the docroot
  if ($files){
    $dir = bid_private_dir($r['id'], $rc['partner']);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $allowed = ['pdf', 'jpg', 'jpeg', 'png', 'heic', 'webp', 'xlsx', 'docx'];
    $n = is_array($files['name'] ?? null) ? count($files['name']) : 0;
    for ($k = 0; $k < $n && count($bid['attachments']) < 6; $k++){
      if (($files['error'][$k] ?? 1) !== UPLOAD_ERR_OK) continue;
      if (($files['size'][$k] ?? 0) > 20 * 1048576) continue;
      $orig = (string)$files['name'][$k];
      $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
      if (!in_array($ext, $allowed, true)) continue;
      $base = preg_replace('/[^A-Za-z0-9._-]+/', '-', pathinfo($orig, PATHINFO_FILENAME));
      $name = 'r' . $bid['revision'] . '-' . substr(bin2hex(random_bytes(3)), 0, 5) . '-' . substr($base, 0, 60) . '.' . $ext;
      $ok = is_uploaded_file($files['tmp_name'][$k]) ? move_uploaded_file($files['tmp_name'][$k], $dir . '/' . $name) : @copy($files['tmp_name'][$k], $dir . '/' . $name);
      if ($ok){ @chmod($dir . '/' . $name, 0600); $bid['attachments'][] = ['file' => $name, 'label' => $orig, 'size' => (int)filesize($dir . '/' . $name)]; }
    }
  }
  if (!empty($rc['bid'])) $rc['history'][] = $rc['bid'];
  $rc['bid'] = $bid;
  $rc['status'] = 'bid';
  $rc['replied'] = time();
  unset($rc);
  bid_log($r, 'bid', $r['recipients'][$i]['name'] . ' sent a bid of ' . bid_fmt0($bid['total']), $r['recipients'][$i]['name']);
  return [true, 'Thanks, your bid is in.'];
}

function bid_decline(&$r, $i, $reason, $note = ''){
  if (!bid_link_alive($r)) return false;
  $rc = &$r['recipients'][$i];
  if (!isset(BID_DECLINE_REASONS[$reason])) $reason = 'other';
  $rc['status'] = 'declined';
  $rc['declined_reason'] = $reason;
  $rc['declined_note'] = trim(mb_substr((string)$note, 0, 300));
  $rc['replied'] = time();
  $name = $rc['name'];
  unset($rc);
  bid_log($r, 'declined', $name . ' declined (' . BID_DECLINE_REASONS[$reason] . ')', $name);
  return true;
}

function bid_question(&$r, $i, $text){
  $text = trim(mb_substr((string)$text, 0, 800));
  if ($text === '') return false;
  $r['recipients'][$i]['questions'][] = ['ts' => time(), 'text' => $text, 'answer' => '', 'answered' => 0];
  bid_log($r, 'question', $r['recipients'][$i]['name'] . ' asked: ' . $text, $r['recipients'][$i]['name']);
  return true;
}

// ---------------------------------------------------------------- leveling

/**
 * Line up every bid on the same scope.
 * Returns ['lines' => [line_id => ['line', 'cells' => [i => ['status','amount','plug','source']], 'plug_default']],
 *          'totals' => [i => ['as_bid', 'leveled', 'optional', 'plugged' => n]], 'lowest' => i|null]
 */
function bid_level($r){
  $out = ['lines' => [], 'totals' => [], 'lowest' => null];
  $bidders = [];
  foreach ($r['recipients'] as $i => $rc) if (($rc['status'] ?? '') === 'bid' && !empty($rc['bid'])) $bidders[$i] = $rc['bid'];
  foreach ($bidders as $i => $b) $out['totals'][$i] = ['as_bid' => (float)($b['total'] ?? 0), 'leveled' => (float)($b['total'] ?? 0), 'optional' => 0.0, 'plugged' => 0, 'gaps' => []];
  foreach ($r['lines'] as $ln){
    $id = $ln['id'];
    $inPrices = [];
    foreach ($bidders as $i => $b){ $c = $b['lines'][$id] ?? null; if ($c && $c['status'] === 'in' && $c['amount'] !== null) $inPrices[] = (float)$c['amount']; }
    sort($inPrices);
    $median = null;
    if ($inPrices){ $n = count($inPrices); $median = $n % 2 ? $inPrices[intdiv($n, 2)] : round(($inPrices[$n / 2 - 1] + $inPrices[$n / 2]) / 2, 2); }
    $row = ['line' => $ln, 'cells' => [], 'plug_default' => $median];
    foreach ($bidders as $i => $b){
      $c = $b['lines'][$id] ?? ['status' => 'out', 'amount' => null, 'price' => null, 'yes' => null, 'note' => ''];
      $cell = ['status' => $c['status'], 'amount' => $c['amount'], 'price' => $c['price'] ?? null, 'yes' => $c['yes'] ?? null, 'note' => $c['note'] ?? '', 'plug' => null, 'source' => ''];
      if ($ln['optional']){
        if ($c['status'] === 'in' && $c['amount'] !== null) $out['totals'][$i]['optional'] += (float)$c['amount'];
      } elseif ($c['status'] !== 'in' || ($c['amount'] === null && ($c['price'] ?? null) !== null) || ($ln['price_as'] === 'yesno' && ($c['yes'] ?? null) === false)){   // v3.0: "I do it" with no figure is included (one price for the job); a rate with no amount, or a No, is a gap
        // a gap: the office's plug wins, else the median of the others' prices for this line
        $plug = null; $src = '';
        if (isset($r['plugs'][$id]) && $r['plugs'][$id]['amount'] !== null){ $plug = (float)$r['plugs'][$id]['amount']; $src = 'your plug'; }
        elseif ($median !== null){ $plug = $median; $src = count($inPrices) > 1 ? 'median of the other bids' : 'the other bid'; }
        $cell['plug'] = $plug; $cell['source'] = $src;
        if ($plug !== null){ $out['totals'][$i]['leveled'] += $plug; $out['totals'][$i]['plugged']++; }
        $out['totals'][$i]['gaps'][] = $ln['text'];
      }
      $row['cells'][$i] = $cell;
    }
    $out['lines'][$id] = $row;
  }
  $low = null;
  foreach ($out['totals'] as $i => $t) if ($low === null || $t['leveled'] < $out['totals'][$low]['leveled']) $low = $i;
  $out['lowest'] = $low;
  return $out;
}
function bid_set_plug(&$r, $lineId, $amount, $note = ''){
  $lineId = preg_replace('/[^a-z0-9]/', '', (string)$lineId);
  $v = bid_money($amount);
  if ($v === null) unset($r['plugs'][$lineId]);
  else $r['plugs'][$lineId] = ['amount' => $v, 'note' => trim(mb_substr((string)$note, 0, 120)), 'ts' => time()];
}

// ---------------------------------------------------------------- award

function bid_award(&$r, $i, $notifyOthers = false){
  $rc = $r['recipients'][$i] ?? null;
  if (!$rc || ($rc['status'] ?? '') !== 'bid') return [false, 'That partner has not sent a bid.'];
  if (($r['status'] ?? '') === 'awarded') return [false, 'This request is already awarded to ' . ($r['recipients'][$r['awarded_to']]['name'] ?? 'someone') . '. Close and reopen it to change that.'];
  $r['status'] = 'awarded';
  $r['awarded_to'] = $i;
  $r['awarded_amount'] = (float)($rc['bid']['total'] ?? 0);
  $r['awarded_ts'] = time();
  bid_log($r, 'award', 'Awarded to ' . $rc['name'] . ' at ' . bid_fmt0($r['awarded_amount']));
  // the price lands on the job
  $job = load_job($r['job']);
  if ($job){
    $job['costs'] ??= [];
    $job['costs'][] = ['ts' => time(), 'date' => date('M j, Y'), 'trade' => $r['trade'], 'partner' => $rc['partner'], 'partner_name' => $rc['name'],
                       'amount' => $r['awarded_amount'], 'request' => $r['id'], 'start' => (string)($rc['bid']['start'] ?? '')];
    log_activity($job, 'bid', 'You awarded the ' . strtolower($r['trade']) . ' work to ' . $rc['name'] . ' at ' . bid_fmt0($r['awarded_amount']), 'You');
    save_job($job);
    if (function_exists('trades_on_award')) trades_on_award($r, $i, $job);   // TRADES: the award becomes a trade with a scope and a drafted subcontract
  }
  $brand = $job ? (job_brand($job)['name'] ?? 'Wallaby Homes') : 'Wallaby Homes';
  $who = function_exists('portal_actor_name') ? portal_actor_name() : 'Winston';
  $P = load_partner($rc['partner']);
  $first = $P ? bid_partner_first($P) : 'there';
  $plain = "Hi $first,\n\nGood news, your bid of " . bid_fmt0($r['awarded_amount']) . " for the " . strtolower($r['trade']) . " work in " . $r['area'] . " is the one we are going with. We will be in touch to confirm the start and get you the address and any paperwork.\n\nThanks,\n$who\n$brand";
  if (bid_is_price($r)) $plain = "Hi $first,\n\nThanks, we are going with your price of " . bid_fmt0($r['awarded_amount']) . " for the " . strtolower($r['trade']) . " for the job in " . $r['area'] . ". We will be in touch to confirm the order and the delivery.\n\nThanks,\n$who\n$brand";
  bid_mail($rc['email'], (bid_is_price($r) ? 'We are going with your price: ' : 'You have the job: ') . $r['trade'] . ', ' . $r['area'], nl2br(esc($plain)), $plain, ['brand' => $brand, 'sub' => bid_is_price($r) ? 'Order confirmed' : 'Bid awarded']);
  $n = 0;
  if ($notifyOthers){
    foreach ($r['recipients'] as $k => $o){
      if ($k === $i || !in_array($o['status'] ?? '', ['bid', 'opened', 'sent'], true)) continue;
      $OP = load_partner($o['partner']); $of = $OP ? bid_partner_first($OP) : 'there';
      $p2 = "Hi $of,\n\nThanks for looking at the " . strtolower($r['trade']) . " work in " . $r['area'] . ". We have gone another way on this one. We appreciate the time and will keep you on the list for the next one.\n\nThanks,\n$who\n$brand";
      bid_mail($o['email'], 'Thanks for your bid: ' . $r['trade'] . ', ' . $r['area'], nl2br(esc($p2)), $p2, ['brand' => $brand, 'sub' => 'Bid request closed']);
      $n++;
    }
    if ($n) bid_log($r, 'closed', 'Told ' . $n . ' other partner' . ($n === 1 ? '' : 's') . ' we went another way');
  }
  return [true, 'Awarded to ' . $rc['name'] . ' at ' . bid_fmt0($r['awarded_amount']) . '. Added to the job.' . ($n ? ' The other ' . $n . ' have been thanked.' : '')];
}

function bid_close(&$r, $why = ''){
  $r['status'] = 'closed';
  bid_log($r, 'closed', 'Closed' . ($why !== '' ? ': ' . $why : ''));
}

// ---------------------------------------------------------------- nudges

/** Who is due a reminder on this request right now. Returns recipient indexes with the reason. */
function bid_nudges_due($r){
  if (($r['status'] ?? '') !== 'open') return [];
  $now = time(); $due = bid_due_ts($r);
  if (!$due || $now > $due) return [];
  $out = [];
  foreach ($r['recipients'] as $i => $rc){
    if (!in_array($rc['status'] ?? '', ['sent', 'opened'], true)) continue;
    if (count($rc['nudges'] ?? []) >= BID_NUDGE_MAX) continue;
    $last = $rc['nudges'] ? max(array_column($rc['nudges'], 'ts')) : (int)$rc['sent'];
    if ($now - $last < 86400) continue;   // never two in one day
    if (($rc['status'] ?? '') === 'sent' && $now - (int)$rc['sent'] >= BID_NUDGE_UNOPENED_DAYS * 86400) $out[$i] = 'not opened';
    elseif (($rc['status'] ?? '') === 'opened' && $due - $now <= 86400) $out[$i] = 'opened, no bid, due tomorrow';
  }
  return $out;
}
function bid_send_nudge(&$r, $i, $why = 'reminder', $raw = null){
  if (function_exists('partner_bid_blocked') && partner_bid_blocked($r['recipients'][$i]['partner'] ?? '')) return false;   // v1.7: no reminders to an Unapproved partner
  $rc = &$r['recipients'][$i];
  $P = load_partner($rc['partner']); $first = $P ? bid_partner_first($P) : 'there';
  $job = load_job($r['job']); $brand = $job ? (job_brand($job)['name'] ?? 'Wallaby Homes') : 'Wallaby Homes';
  $who = function_exists('portal_actor_name') ? portal_actor_name() : 'Winston';
  // The original link cannot be recovered from the hash, so a nudge carries a fresh token. The old one stops working.
  $t = $raw ?: bid_token_new();
  $rc['token_hash'] = bid_token_hash($t);
  if (function_exists('bid2_nudge_plain')) $plain = bid2_nudge_plain($r, $first, $who, $brand, bid_link($t), (string)($rc['lang'] ?? 'en')); else   // v3.0: plain words
  $plain = "Hi $first,\n\nQuick reminder on the " . strtolower($r['trade']) . " bid for " . $r['area'] . ": bids are due " . bid_due_label($r) . ". The drawings and the bid form are at the link below, it takes about five minutes on a phone. If it is not one for you, the \"no thanks\" button on the same page is all we need.\n\nThanks,\n$who\n$brand\n\n" . bid_link($t) . "\n";
  $ok = bid_mail($rc['email'], 'Reminder: ' . $r['trade'] . ' ' . bid_noun($r) . ' due ' . bid_due_label($r), nl2br(esc($plain)), $plain, ['brand' => $brand, 'cta' => [bid_link($t), bid_is_price($r) ? 'Open the price request' : 'Open the bid'], 'sub' => bid_noun($r, true) . ' reminder']);
  $rc['nudges'][] = ['ts' => time(), 'why' => $why, 'ok' => (bool)$ok];
  $name = $rc['name'];
  unset($rc);
  bid_log($r, 'nudge', 'Reminder sent to ' . $name . ' (' . $why . ')', 'Portal');
  return (bool)$ok;
}
/** Run automatic nudges at most every 6 hours. Called from bids.php on load; safe to call from cron. */
function bid_run_nudges($force = false){
  $stamp = bid_data_dir() . '/.nudged';
  if (!$force && is_file($stamp) && time() - (int)filemtime($stamp) < 6 * 3600) return 0;
  if (!is_dir(bid_data_dir())) @mkdir(bid_data_dir(), 0755, true);
  @touch($stamp);
  $n = 0;
  foreach (bids_index() as $id){
    $r = load_bid($id); if (!$r || ($r['status'] ?? '') !== 'open') continue;
    $due = bid_nudges_due($r);
    if (!$due){
      // past due: mark the silent ones so the board says so
      if (bid_due_ts($r) && time() > bid_due_ts($r)){
        $ch = false;
        foreach ($r['recipients'] as &$rc) if (in_array($rc['status'] ?? '', ['sent', 'opened'], true)){ $rc['status'] = 'late'; $ch = true; }
        unset($rc);
        if ($ch) save_bid($r);
      }
      continue;
    }
    foreach ($due as $i => $why){ bid_send_nudge($r, $i, $why); $n++; }
    save_bid($r);
  }
  return $n;
}

// ---------------------------------------------------------------- partner stats + history

function bid_partner_stats($pid){
  $s = ['sent' => 0, 'replied' => 0, 'bids' => 0, 'won' => 0, 'declined' => 0, 'hours' => [], 'last_declined' => false];
  $lastTs = 0;
  foreach (bids_index() as $id){
    $r = load_bid($id); if (!$r || ($r['status'] ?? '') === 'draft') continue;
    foreach ($r['recipients'] as $i => $rc){
      if (($rc['partner'] ?? '') !== $pid) continue;
      $s['sent']++;
      $st = $rc['status'] ?? '';
      if (in_array($st, ['bid', 'declined'], true)){ $s['replied']++; if (!empty($rc['sent']) && !empty($rc['replied'])) $s['hours'][] = ($rc['replied'] - $rc['sent']) / 3600; }
      if ($st === 'bid') $s['bids']++;
      if ($st === 'declined') $s['declined']++;
      if (($r['awarded_to'] ?? -1) === $i) $s['won']++;
      if ((int)$rc['sent'] > $lastTs){ $lastTs = (int)$rc['sent']; $s['last_declined'] = ($st === 'declined'); }
    }
  }
  $s['avg_hours'] = $s['hours'] ? round(array_sum($s['hours']) / count($s['hours']), 1) : null;
  unset($s['hours']);
  return $s;
}
function bid_partner_history($pid){
  $out = [];
  foreach (bids_all() as $r){
    foreach ($r['recipients'] as $i => $rc){
      if (($rc['partner'] ?? '') !== $pid) continue;
      $st = $rc['status'] ?? 'sent';
      $txt = (($r['status'] ?? '') === 'draft') ? 'Draft, not sent' : (BID_RCPT_STATUS[$st] ?? $st);   // v3.0
      if ($st === 'bid') $txt = 'Bid in, ' . bid_fmt0($rc['bid']['total'] ?? null);
      if (($r['awarded_to'] ?? -1) === $i) $txt = 'Awarded, ' . bid_fmt0($r['awarded_amount']);
      elseif (($r['status'] ?? '') === 'awarded' && $st === 'bid') $txt = 'Bid in, went another way';
      $out[] = ['id' => $r['id'], 'title' => $r['title'], 'job' => $r['job'], 'status' => $txt, 'ts' => (int)($rc['sent'] ?: $r['created'])];
    }
  }
  return $out;
}

// ---------------------------------------------------------------- office-facing summaries

function bid_counts($r){
  $c = ['sent' => 0, 'opened' => 0, 'bid' => 0, 'declined' => 0, 'late' => 0];
  foreach ($r['recipients'] as $rc){ $s = $rc['status'] ?? 'sent'; if (isset($c[$s])) $c[$s]++; }
  $c['total'] = count($r['recipients']);
  $c['replied'] = $c['bid'] + $c['declined'];
  return $c;
}

/**
 * The assistant card. Rule-based today; when BID_ASSIST_PROVIDER is set in config.php the
 * same facts are handed to that provider (hook only, nothing is called in this version).
 * Returns ['text' => plain English, 'actions' => [[label, act, args]], 'facts' => ...].
 */
function bid_assist($r){
  $c = bid_counts($r); $lv = bid_level($r);
  $bits = []; $actions = [];
  if ($c['bid'] === 0){
    $bits[] = $c['total'] . ' partner' . ($c['total'] === 1 ? '' : 's') . ' asked, no bids yet.';
    if ($c['opened']) $bits[] = $c['opened'] . ' opened it but have not priced it.';
    if ($c['sent']) $bits[] = $c['sent'] . ' have not opened it.';
    if ($c['declined']) $bits[] = $c['declined'] . ' declined.';
  } else {
    $names = []; foreach ($lv['totals'] as $i => $t) $names[$i] = $r['recipients'][$i]['name'];
    $low = $lv['lowest'];
    $asLow = null; foreach ($lv['totals'] as $i => $t) if ($asLow === null || $t['as_bid'] < $lv['totals'][$asLow]['as_bid']) $asLow = $i;
    $bits[] = $c['bid'] . ' bid' . ($c['bid'] === 1 ? ' is' : 's are') . ' in.';
    if ($asLow !== null && $low !== null && $asLow !== $low){
      $bits[] = $names[$asLow] . ' looks cheapest at ' . bid_fmt0($lv['totals'][$asLow]['as_bid']) . ' but left out ' . implode(', ', array_slice($lv['totals'][$asLow]['gaps'], 0, 2)) . '. On the same scope ' . $names[$low] . ' is lowest at ' . bid_fmt0($lv['totals'][$low]['leveled']) . '.';
    } elseif ($low !== null){
      $bits[] = $names[$low] . ' is lowest at ' . bid_fmt0($lv['totals'][$low]['leveled']) . ($lv['totals'][$low]['plugged'] ? ' after plugging ' . $lv['totals'][$low]['plugged'] . ' line' . ($lv['totals'][$low]['plugged'] === 1 ? '' : 's') : ($lv['totals'][$low]['gaps'] ? ', with ' . count($lv['totals'][$low]['gaps']) . ' gap' . (count($lv['totals'][$low]['gaps']) === 1 ? '' : 's') . ' not plugged yet' : ' with no gaps')) . '.';
    }
    $noPlug = [];
    foreach ($lv['lines'] as $id => $row){
      foreach ($row['cells'] as $i => $cell) if ($cell['status'] !== 'in' && $cell['plug'] === null && !$row['line']['optional']) $noPlug[$row['line']['text']] = true;
    }
    if ($noPlug){ $bits[] = 'No price from anyone for: ' . implode(', ', array_slice(array_keys($noPlug), 0, 2)) . '. Set a plug so the totals compare.'; }
    $ex = [];
    foreach ($r['recipients'] as $i => $rc) if (($rc['status'] ?? '') === 'bid' && trim((string)($rc['bid']['exclusions'] ?? '')) !== '') $ex[] = $rc['name'] . ': "' . mb_substr($rc['bid']['exclusions'], 0, 90) . '"';
    if ($ex) $bits[] = 'Not in their price. ' . implode(' ', array_slice($ex, 0, 2));
    if ($c['opened'] || $c['sent']) $bits[] = ($c['opened'] + $c['sent']) . ' still to answer.';
  }
  $q = [];
  foreach ($r['recipients'] as $i => $rc) foreach (($rc['questions'] ?? []) as $qq) if (empty($qq['answered'])) $q[] = $rc['name'] . ' asked: "' . mb_substr($qq['text'], 0, 90) . '"';
  if ($q) $bits[] = implode(' ', array_slice($q, 0, 2));
  foreach (bid_nudges_due($r) as $i => $why) $actions[] = ['Nudge ' . $r['recipients'][$i]['name'], 'nudge', ['i' => $i]];
  return ['text' => implode(' ', $bits), 'actions' => $actions, 'provider' => defined('BID_ASSIST_PROVIDER') ? BID_ASSIST_PROVIDER : ''];
}

/** For the Today screen: what needs a look. */
function bid_attention(){
  $out = ['due_week' => [], 'replies' => 0, 'silent' => [], 'open' => 0];
  foreach (bids_index() as $id){
    $r = load_bid($id); if (!$r || ($r['status'] ?? '') !== 'open') continue;
    $out['open']++;
    $c = bid_counts($r);
    $out['replies'] += $c['bid'];
    $due = bid_due_ts($r);
    if ($due && $due - time() < 7 * 86400) $out['due_week'][] = $r;
    if ($c['replied'] === 0 && !empty($r['recipients']) && time() - (int)$r['created'] > 3 * 86400) $out['silent'][] = $r;
  }
  return $out;
}

// v3.0: plain words, Spanish, visit times, the email Winston writes, the check before Send
if (is_file(__DIR__ . '/bid2_lib.php')) require_once __DIR__ . '/bid2_lib.php';
