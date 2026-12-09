<?php
// partner_lib.php - Trade partners / subcontractor applications (v1.2, 2026-09-09).
// The wallabyhomes.com subcontractor form used to land in Odoo. It now lands here:
// JSON under portal/data/partners/, private files (COI, W-9, work samples) outside the docroot.
// Same shape and style as lead_lib.php so the office learns one screen.

const PARTNER_STAGES = ['applied','reviewing','vetted','approved','active','declined','inactive'];
const PARTNER_DECLINE_REASONS = [
  'no_insurance' => 'No insurance / COI',
  'no_license' => 'No licence for the trade',
  'out_of_area' => 'Out of area',
  'rates' => 'Rates too high',
  'no_response' => 'No response',
  'not_needed' => 'Trade not needed right now',
  'other' => 'Other',
];
// Compliance checklist shown on every partner. Keys are stable; labels can change.
const PARTNER_DOCS = [
  'coi' => 'Certificate of insurance (GL)',
  'wc' => 'Workers comp certificate or exemption',
  'w9' => 'W-9',
  'license' => 'Trade licence',
  'agreement' => 'Subcontractor agreement signed',
];

// v1.5: kinds, the roster bridge, paperwork chasing and the audit pack live here
if (is_file(__DIR__ . '/directory_lib.php')) require_once __DIR__ . '/directory_lib.php';
if (is_file(__DIR__ . '/tradelist_lib.php')) require_once __DIR__ . '/tradelist_lib.php';   // TX1: the one trade list

function partner_private_root(){
  if (defined('PORTAL_PRIVATE_DIR')) return rtrim(PORTAL_PRIVATE_DIR, '/') . '/partners';
  return dirname(__DIR__, 2) . '/wallaby-portal-private/partners';
}
function partner_private_dir($id){ return partner_private_root() . '/' . $id; }
function partner_data_dir(){ return (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/data')) . '/partners'; }
function partners_index_file(){ return (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/data')) . '/partners.json'; }

function partner_valid_id($id){
  return (bool)preg_match('/^sub-\d{8}-[a-z0-9]{4}$/', (string)$id);
}

function partner_new_id($ts = null){
  $ts = $ts ?? time();
  $day = date('Ymd', $ts);
  for ($i = 0; $i < 40; $i++){
    $id = 'sub-' . $day . '-' . substr(bin2hex(random_bytes(3)), 0, 4);
    if (!is_file(partner_data_dir() . '/' . $id . '/partner.json')) return $id;
  }
  return 'sub-' . $day . '-' . substr(bin2hex(random_bytes(4)), 0, 4);
}

function partners_index(){
  $f = partners_index_file();
  if (!is_file($f)) return [];
  $j = json_decode((string)file_get_contents($f), true);
  return is_array($j) ? array_values($j) : [];
}

function save_partners_index($list){
  $dir = dirname(partners_index_file());
  if (!is_dir($dir)) @mkdir($dir, 0755, true);
  $tmp = partners_index_file() . '.tmp';
  file_put_contents($tmp, json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
  @chmod($tmp, 0644);
  rename($tmp, partners_index_file());
}

function load_partner($id){
  if (!partner_valid_id($id)) return null;
  $f = partner_data_dir() . '/' . $id . '/partner.json';
  if (!is_file($f)) return null;
  $j = json_decode((string)file_get_contents($f), true);
  return is_array($j) ? $j : null;
}

function save_partner($p){
  $id = (string)($p['id'] ?? '');
  if (!partner_valid_id($id)) return false;
  $dir = partner_data_dir() . '/' . $id;
  if (!is_dir($dir)) @mkdir($dir, 0755, true);
  $p['updated'] = time();
  $tmp = $dir . '/partner.json.tmp';
  $ok = file_put_contents($tmp, json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false;
  if (!$ok){ @unlink($tmp); return false; }
  @chmod($tmp, 0644);
  rename($tmp, $dir . '/partner.json');
  $idx = partners_index();
  if (!in_array($id, $idx, true)){ $idx[] = $id; save_partners_index($idx); }
  return true;
}

function partner_blank($id = null){
  $now = time();
  $id = $id ?: partner_new_id($now);
  $docs = [];
  foreach (PARTNER_DOCS as $k => $lb) $docs[$k] = ['ok'=>false, 'expires'=>null, 'note'=>''];
  return [
    'id' => $id,
    'stage' => 'applied',
    'created' => $now,
    'updated' => $now,
    'source' => '',
    'source_detail' => '',
    'company' => '',
    'kind' => 'trade',            // v1.5: trade | professional | supplier (v1.6)
    'cats' => [],                 // v1.6: category ids from data/categories.json
    'supplier' => ['account' => '', 'rep' => '', 'branch' => ''],   // v1.6: what matters with a yard or a rental desk
    'roster_id' => '',            // v1.5: id this person had in the old People roster, if any
    'contact' => ['name'=>'','email'=>'','phone'=>'','role'=>''],
    'trades' => [],
    'service_areas' => '',
    'experience' => '',
    'crew_size' => '',
    'equipment' => '',
    'rates' => '',
    'licensed_insured' => '',
    'license_number' => '',
    'workers_comp' => '',
    'w9' => '',
    'work_link' => '',
    'start' => '',
    'sms_opt_in' => false,
    'message' => '',
    'fields' => [],
    'files' => [],
    'docs' => $docs,
    'rating' => 0,
    'assigned_to' => '',
    'follow_up' => null,
    'decline_reason' => '',
    'notes' => '',
    'activity' => [],
    'dupe_of' => '',
    'unapproved' => null,         // v1.7: [reason, note, by, ts, prev_stage] when the office blocks them from bids
  ];
}

function partner_log(&$p, $type, $text, $side = 'office', $who = ''){
  if ($who === '' || $who === 'You'){
    $who = function_exists('portal_actor_name') ? portal_actor_name() : '';
    $first = function_exists('user_first_name') ? user_first_name() : '';
    if ($first !== '' && str_starts_with($text, 'You ')) $text = $first . substr($text, 3);
  }
  if (!in_array($side, ['office','client','system'], true)) $side = 'office';
  $p['activity'] ??= [];
  $p['activity'][] = ['ts'=>time(), 'date'=>date('M j, Y g:i A'), 'type'=>$type, 'text'=>$text, 'who'=>$who, 'side'=>$side];
  if (count($p['activity']) > 250) $p['activity'] = array_slice($p['activity'], -250);
}

function partner_norm_phone($s){
  $d = preg_replace('/\D+/', '', (string)$s);
  if (strlen($d) === 11 && $d[0] === '1') $d = substr($d, 1);
  return $d;
}
function partner_norm_email($e){ return strtolower(trim((string)$e)); }

/** Duplicates by email or phone, any age. A returning applicant should land on the same card. */
function partner_find_dupes($p){
  $id = (string)($p['id'] ?? '');
  $email = partner_norm_email($p['contact']['email'] ?? '');
  $phone = partner_norm_phone($p['contact']['phone'] ?? '');
  $hits = [];
  foreach (partners_index() as $oid){
    if ($oid === $id) continue;
    $o = load_partner($oid); if (!$o) continue;
    if (!empty($o['dupe_of'])) continue;
    $why = [];
    if ($email !== '' && $email === partner_norm_email($o['contact']['email'] ?? '')) $why[] = 'email';
    if ($phone !== '' && strlen($phone) >= 10 && $phone === partner_norm_phone($o['contact']['phone'] ?? '')) $why[] = 'phone';
    if ($why) $hits[] = ['id'=>$oid, 'why'=>$why, 'stage'=>$o['stage'] ?? '', 'name'=>$o['contact']['name'] ?? '', 'company'=>$o['company'] ?? ''];
  }
  return $hits;
}

function partner_stage_label($stage){
  $map = ['applied'=>'Applied', 'reviewing'=>'Reviewing', 'vetted'=>'Vetted', 'approved'=>'Approved',
          'active'=>'Active', 'declined'=>'Declined', 'inactive'=>'Inactive'];
  return $map[$stage] ?? $stage;
}

function partner_can_see($p, $u = null){
  if (!function_exists('user_can')) return true;
  return user_can('partners', $u);
}

function partners_visible($u = null){
  $out = [];
  foreach (partners_index() as $id){
    $P = load_partner($id); if (!$P) continue;
    if (!partner_can_see($P, $u)) continue;
    $out[] = $P;
  }
  usort($out, fn($a,$b) => ((int)($b['created'] ?? 0)) <=> ((int)($a['created'] ?? 0)));
  return $out;
}

/** Split "Roofing, Framing; Concrete" into a clean list. */
function partner_split_list($s){
  $parts = preg_split('/\s*[,;|\n]+\s*/', (string)$s);
  $out = [];
  foreach ($parts as $x){ $x = trim(mb_substr($x, 0, 60)); if ($x !== '' && !in_array($x, $out, true)) $out[] = $x; }
  return array_slice($out, 0, 25);
}

/** True when a website form value means yes. */
function partner_yes($v){
  $v = strtolower(trim((string)$v));
  return in_array($v, ['yes','y','1','true','on'], true) || str_starts_with($v, 'yes');
}

/**
 * Create a partner record from the website form (via intake.php) or an office entry.
 * $in accepts the website field names (Company, Name, Trades, ...) and lower-case portal names.
 * $opts: notify (bool), source_side office|client|system
 */
function partner_create(array $in, array $opts = []){
  $f = is_array($in['fields'] ?? null) ? $in['fields'] : [];
  $pick = function($keys, $max = 200) use ($in, $f){
    foreach ((array)$keys as $k){
      if (isset($in[$k]) && is_scalar($in[$k]) && trim((string)$in[$k]) !== '') return trim(mb_substr((string)$in[$k], 0, $max));
      if (isset($f[$k]) && is_scalar($f[$k]) && trim((string)$f[$k]) !== '') return trim(mb_substr((string)$f[$k], 0, $max));
    }
    return '';
  };
  $p = partner_blank();
  $p['source'] = trim(mb_substr((string)($in['source'] ?? 'Website'), 0, 80));
  $p['source_detail'] = trim(mb_substr((string)($in['source_detail'] ?? ($in['page'] ?? '')), 0, 200));
  $p['company'] = $pick(['company','Company'], 120);
  $p['contact'] = [
    'name'  => $pick(['name','Name'], 120),
    'email' => $pick(['email','Email'], 160),
    'phone' => $pick(['phone','Phone'], 40),
  ];
  $side = $opts['source_side'] ?? 'client';
  if ($side !== 'office' && function_exists('tl_find')){
    // TX1 (Winston, 9 Dec 2026): an application or the API stores trade ids from the one list and nothing else.
    // The old form's chip names read as their trade; anything else, and the "Other trade not listed" box, goes to a
    // review note for a person to sort. Before TX1 the free text was split on commas into trades, which is what
    // filled the board's filter with fragments.
    $ids = []; $unknown = [];
    $words = array_slice(array_values(array_unique(array_filter(array_map(fn($x) => trim(mb_substr($x, 0, 80)), preg_split('/\s*[,;|\n]+\s*/u', $pick(['trades','Trades'], 2000))), 'strlen'))), 0, 80);   // all 52 ids fit
    foreach ($words as $t){ $id = tl_find($t); if ($id !== '') $ids[] = $id; else $unknown[] = $t; }
    $p['trades'] = tl_sort(array_values(array_unique($ids)));
    $other = trim(implode(', ', array_filter([$pick(['TradesOther', 'trade_other'], 300), implode(', ', $unknown)], 'strlen')));   // what they typed comes first
    if ($other !== ''){ $p['trade_other'] = mb_substr($other, 0, 300); $p['trade_review'] = 'other'; }
    elseif (!$p['trades']) $p['trade_review'] = 'none';
  } else {
    $trades = partner_split_list($pick(['trades','Trades'], 600));
    $other = $pick(['TradesOther'], 200);
    if ($other !== '') foreach (partner_split_list($other) as $t) if (!in_array($t, $trades, true)) $trades[] = $t;
    $p['trades'] = function_exists('tl_resolve_keep') ? tl_resolve_keep($trades) : $trades;   // TX1: typed by the office: a trade's name becomes its id
  }
  if (isset($in['kind']) && in_array($in['kind'], ['trade', 'professional', 'supplier'], true)) $p['kind'] = $in['kind'];   // suppliers v1.6
  elseif ($side !== 'office' && $p['trades'] && function_exists('tl_kind_for')) $p['kind'] = tl_kind_for($p['trades']);   // TX1: a supplier's or a professional's trades say so
  $p['contact']['role'] = $pick(['role','Role','title'], 120);
  if (function_exists('cat_of')){   // v1.6: categories from the form, else from the trade words
    $want = is_array($in['cats'] ?? null) ? array_values(array_intersect(array_map('strval', $in['cats']), array_column(cat_all(), 'id'))) : [];
    if ($want) $p['cats'] = $want; else cat_autofill($p);
  }
  if (($opts['source_side'] ?? '') === 'office' && empty($in['stage'])) $p['stage'] = 'approved';   // v1.5: typed in by the office means already someone you use
  $p['service_areas'] = $pick(['service_areas','ServiceAreas'], 400);
  $p['experience'] = $pick(['experience','Experience'], 120);
  $p['crew_size'] = $pick(['crew_size','CrewSize'], 60);
  $eq = $pick(['equipment','Equipment'], 400); $eqo = $pick(['EquipmentOther'], 200);
  $p['equipment'] = trim($eq . ($eqo !== '' ? ($eq !== '' ? ', ' : '') . $eqo : ''));
  $p['rates'] = $pick(['rates','Rates'], 200);
  $p['licensed_insured'] = $pick(['licensed_insured','LicensedInsured'], 80);
  $p['license_number'] = $pick(['license_number','LicenseNumber'], 60);
  $p['workers_comp'] = $pick(['workers_comp','WorkersComp'], 80);
  $p['w9'] = $pick(['w9','W9'], 80);
  $p['work_link'] = $pick(['work_link','WorkLink'], 300);
  $p['start'] = $pick(['start','StartAvailability'], 80);
  $p['sms_opt_in'] = partner_yes($pick(['sms_opt_in','SmsOptIn','Consent'], 40));
  $p['message'] = trim(mb_substr((string)($in['message'] ?? ($f['Details'] ?? '')), 0, 4000));
  if (!empty($in['assigned_to'])) $p['assigned_to'] = (string)$in['assigned_to'];

  // Pre-tick the checklist from what they said. The office still verifies the paperwork.
  if ($p['w9'] !== '' && partner_yes($p['w9'])) $p['docs']['w9']['note'] = 'Applicant says W-9 ready';
  if ($p['licensed_insured'] !== '') $p['docs']['coi']['note'] = 'Applicant: ' . $p['licensed_insured'];
  if ($p['workers_comp'] !== '') $p['docs']['wc']['note'] = 'Applicant: ' . $p['workers_comp'];
  if ($p['license_number'] !== '') $p['docs']['license']['note'] = 'Number given: ' . $p['license_number'];

  // Keep every raw answer too, capped, so nothing the form sent is lost.
  $n = 0;
  foreach ($f as $k => $v){
    if (!is_string($k) || (!is_string($v) && !is_numeric($v))) continue;
    $k = trim(mb_substr(preg_replace('/[^A-Za-z0-9 _\/-]/', '', $k), 0, 40));
    $v = trim(mb_substr((string)$v, 0, 500));
    if ($k === '' || $v === '') continue;
    $p['fields'][$k] = $v;
    if (++$n >= 40) break;
  }

  $dupes = partner_find_dupes($p);
  if ($dupes){
    $p['dupe_of'] = $dupes[0]['id'];
    partner_log($p, 'system', 'Possible duplicate of ' . $dupes[0]['id'] . ' (' . implode(', ', $dupes[0]['why']) . ').', 'system', 'Intake');
  }
  if (!empty($p['trade_review'])) partner_log($p, 'system', $p['trade_review'] === 'other' ? 'Trade words to sort (not on the trade list): ' . $p['trade_other'] : 'No trade given. Ask on the first call.', 'system', 'Intake');   // TX1
  partner_log($p, 'created', 'Application received from ' . ($p['source'] !== '' ? $p['source'] : 'portal') . '.', $side === 'client' ? 'client' : 'system', $side === 'office' ? '' : 'Intake');

  if (!save_partner($p)) return null;

  $notify = array_key_exists('notify', $opts) ? (bool)$opts['notify'] : ($side === 'client');
  if ($notify && function_exists('portal_notify')){
    $who = $p['contact']['name'] !== '' ? $p['contact']['name'] : 'Someone';
    $co = $p['company'] !== '' ? $p['company'] : $who;
    $subj = 'New trade partner application - ' . $co;
    $plain = $who . ($p['company'] !== '' ? ' (' . $p['company'] . ')' : '') . " applied to work with Wallaby.\n"
      . 'Trades: ' . (implode(', ', array_map(fn($t) => function_exists('tl_show') ? tl_show($t) : $t, $p['trades'])) ?: '-') . "\n"
      . (!empty($p['trade_other']) ? 'Other trade typed (to sort on the board): ' . $p['trade_other'] . "\n" : (($p['trade_review'] ?? '') === 'none' ? "No trade given.\n" : ''))
      . 'Phone: ' . ($p['contact']['phone'] ?: '-') . "\n"
      . 'Email: ' . ($p['contact']['email'] ?: '-') . "\n"
      . 'Areas: ' . ($p['service_areas'] ?: '-') . "\n"
      . 'Partner: ' . $p['id'] . "\n";
    if ($p['message'] !== '') $plain .= "\n" . $p['message'] . "\n";
    $base = defined('PORTAL_BASE_URL') ? rtrim((string)PORTAL_BASE_URL, '/') : '';
    $cta = $base !== '' ? [$base . '/partners.php?id=' . rawurlencode($p['id']), 'Open application'] : null;
    portal_notify($subj, $plain, [
      'heading' => 'Wallaby Homes',
      'sub' => 'New trade partner application',
      'intro' => 'A subcontractor application just landed in the portal.',
      'rows' => [
        'Company' => $p['company'] ?: '-',
        'Name' => $p['contact']['name'] ?: '-',
        'Trades' => implode(', ', function_exists('tl_show_all') ? tl_show_all($p['trades']) : $p['trades']) ?: '-',
        'Other trade typed (to sort)' => ($p['trade_other'] ?? '') !== '' ? $p['trade_other'] : ((($p['trade_review'] ?? '') === 'none') ? 'No trade given' : '-'),
        'Phone' => $p['contact']['phone'] ?: '-',
        'Email' => $p['contact']['email'] ?: '-',
        'Service areas' => $p['service_areas'] ?: '-',
        'Licensed / insured' => $p['licensed_insured'] ?: '-',
        'Partner id' => $p['id'],
      ],
      'message' => $p['message'] !== '' ? $p['message'] : null,
      'cta' => $cta,
    ]);
  }
  return $p;
}

/** Store one file under the private partners dir. $file: name, mime, data (raw) or path; tag optional (insurance|work|w9|other). */
function partner_store_file(&$p, array $file){
  $id = (string)($p['id'] ?? '');
  if (!partner_valid_id($id)) return false;
  $dir = partner_private_dir($id);
  if (!is_dir($dir)) @mkdir($dir, 0750, true);
  $name = basename((string)($file['name'] ?? 'file.pdf'));
  $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name);
  if ($name === '' || $name[0] === '.') $name = 'file.pdf';
  $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
  $allowed = defined('PORTAL_ALLOWED_EXT') ? PORTAL_ALLOWED_EXT : ['jpg','jpeg','png','webp','gif','heic','pdf','mp4','mov'];
  if (!in_array($ext, $allowed, true)) $name .= '.bin';
  $tag = (string)($file['tag'] ?? '');
  if ($tag === ''){
    if (str_starts_with($name, 'insurance-')) $tag = 'insurance';
    elseif (str_starts_with($name, 'work-')) $tag = 'work';
    elseif (stripos($name, 'w9') !== false || stripos($name, 'w-9') !== false) $tag = 'w9';
    elseif (preg_match('/coi|insur|certificate|liabilit|acord|workers?[ -]?comp/i', $name)) $tag = 'insurance';   // v1.5: a COI named by the applicant
    elseif (preg_match('/licen[cs]e/i', $name)) $tag = 'license';
    elseif (preg_match('/agreement|contract/i', $name)) $tag = 'agreement';
    elseif (str_starts_with((string)($file['mime'] ?? ''), 'image/')) $tag = 'work';
    else $tag = 'other';
  }
  $safe = substr(bin2hex(random_bytes(4)), 0, 8) . '_' . $name;
  $path = $dir . '/' . $safe;
  if (isset($file['data'])){
    if (@file_put_contents($path, $file['data']) === false) return false;
  } elseif (!empty($file['path']) && is_file($file['path'])){
    if (!@copy($file['path'], $path)) return false;
  } else return false;
  @chmod($path, 0640);
  $p['files'][] = [
    'file' => $safe, 'name' => $name, 'tag' => $tag,
    'mime' => (string)($file['mime'] ?? 'application/octet-stream'),
    'bytes' => (int)@filesize($path), 'ts' => time(),
    // v1.5: keep what came with the file exactly: the name they gave it, a checksum, and where it came from
    'orig' => (string)($file['name'] ?? ''), 'sha256' => (string)@hash_file('sha256', $path), 'source' => (string)($file['source'] ?? 'office'),
    'given_ts' => (int)($file['ts'] ?? 0),
  ];
  if ($tag === 'insurance' && empty($p['docs']['coi']['note'])) $p['docs']['coi']['note'] = 'Applicant attached insurance file';
  return true;
}

function partner_set_stage(&$p, $stage, $reason = ''){
  if (!in_array($stage, PARTNER_STAGES, true)) return false;
  $prev = $p['stage'] ?? '';
  $p['stage'] = $stage;
  $p['decline_reason'] = $stage === 'declined' ? $reason : '';
  partner_log($p, 'stage', 'Stage ' . partner_stage_label($prev) . ' to ' . partner_stage_label($stage)
    . ($stage === 'declined' && $reason !== '' ? ' (' . (PARTNER_DECLINE_REASONS[$reason] ?? $reason) . ')' : '') . '.', 'office');
  return true;
}

// ---------------------------------------------------------------- approval tiers (v1.7, 2026-10-16)
// Three tiers, separate from the stage so the pipeline history is kept:
//   approved      stage approved / active. Pre-ticked on bid requests.
//   not_approved  everyone else (applied, reviewing, vetted...). Can still be added to bids, amber tag.
//   unapproved    a deliberate block set by the office ($p['unapproved'] is set). Never sent a bid.
// Only the Owner role can lift an Unapproved block.
const PARTNER_UNAPPROVE_REASONS = [
  'bad_attitude' => 'Bad attitude',
  'hard_to_work_with' => 'Hard to work with',
  'poor_communication' => 'Annoying / poor communication',
  'no_response' => 'No response',
  'no_insurance' => 'No insurance / COI',
  'quality' => 'Quality issues',
  'other' => 'Other',
];

function partner_is_unapproved($p){ return is_array($p) && !empty($p['unapproved']) && is_array($p['unapproved']); }

function partner_tier($p){
  if (partner_is_unapproved($p)) return 'unapproved';
  return in_array($p['stage'] ?? '', ['approved', 'active'], true) ? 'approved' : 'not_approved';
}
function partner_tier_label($t){ return ['approved' => 'Approved', 'not_approved' => 'Not approved', 'unapproved' => 'Unapproved'][$t] ?? $t; }

function partner_unapproved_reason_label($p){
  $k = (string)($p['unapproved']['reason'] ?? '');
  return PARTNER_UNAPPROVE_REASONS[$k] ?? $k;
}

/** One line for tooltips and banners: reason, the note, when and who. */
function partner_unapproved_summary($p){
  if (!partner_is_unapproved($p)) return '';
  $u = $p['unapproved'];
  return partner_unapproved_reason_label($p) . ': "' . (string)($u['note'] ?? '') . '" (' . date('M j, Y', (int)($u['ts'] ?? 0)) . ', ' . (string)($u['by'] ?? '') . ')';
}

/** True when this partner id must never receive a bid or price request. Unknown ids are not blocked here (callers already skip them). */
function partner_bid_blocked($pid){
  $P = load_partner((string)$pid);
  return $P ? partner_is_unapproved($P) : false;
}

/** Last line of defence for the mailers: is this address on an Unapproved partner? */
function partner_email_bid_blocked($email){
  $e = partner_norm_email($email);
  if ($e === '') return false;
  foreach (partners_index() as $id){
    $P = load_partner($id); if (!$P || !partner_is_unapproved($P)) continue;
    if (partner_norm_email($P['contact']['email'] ?? '') === $e) return true;
  }
  return false;
}

/** Set the block. Reason and note are required. Returns [ok, message]. */
function partner_unapprove(&$p, $reason, $note, $who = ''){
  $reason = (string)$reason; $note = trim(mb_substr((string)$note, 0, 500));
  if (!isset(PARTNER_UNAPPROVE_REASONS[$reason])) return [false, 'Pick a reason.'];
  if ($note === '') return [false, 'Add a note saying why.'];
  if ($who === '') $who = function_exists('portal_actor_name') ? portal_actor_name() : 'Office';
  $p['unapproved'] = ['reason' => $reason, 'note' => $note, 'by' => $who, 'ts' => time(), 'prev_stage' => (string)($p['stage'] ?? '')];
  partner_log($p, 'unapproved', 'Unapproved (' . PARTNER_UNAPPROVE_REASONS[$reason] . '): "' . $note . '"', 'office', $who);
  return [true, 'Unapproved. They are greyed out and cannot be added to bid requests.'];
}

/** Lift the block. Owner only (the caller checks the role too). Keeps a history line. */
function partner_reapprove(&$p, $who = ''){
  if (!partner_is_unapproved($p)) return [false, 'They are not unapproved.'];
  if ($who === '') $who = function_exists('portal_actor_name') ? portal_actor_name() : 'Owner';
  $p['unapproved_history'] ??= [];
  $p['unapproved_history'][] = $p['unapproved'] + ['lifted_by' => $who, 'lifted_ts' => time()];
  $old = partner_unapproved_reason_label($p);
  $p['unapproved'] = null;
  partner_log($p, 'unapproved', 'Unapproved block lifted (was: ' . $old . ').', 'office', $who);
  return [true, 'Block lifted. They are back to ' . partner_tier_label(partner_tier($p)) . '.'];
}

/** v1.7: is this directory person Unapproved? Looks up by roster / partner id first, then by email. Returns the partner or null. */
function partner_team_block($rosterId = '', $email = ''){
  $rosterId = trim((string)$rosterId);
  if ($rosterId !== ''){
    $P = function_exists('dir_find_partner') ? dir_find_partner($rosterId) : load_partner($rosterId);
    if ($P && partner_is_unapproved($P)) return $P;
  }
  $e = partner_norm_email($email);
  if ($e !== ''){
    foreach (partners_index() as $id){
      $P = load_partner($id);
      if ($P && partner_is_unapproved($P) && partner_norm_email($P['contact']['email'] ?? '') === $e) return $P;
    }
  }
  return null;
}
/** Words for a disabled picker row or a refusal. */
function partner_team_block_text($P){ return 'Unapproved (' . partner_unapproved_reason_label($P) . '), cannot be added to a job team'; }

function partner_counts_by_tier($list){
  $c = ['approved' => 0, 'not_approved' => 0, 'unapproved' => 0];
  foreach ($list as $P) $c[partner_tier($P)]++;
  return $c;
}

/**
 * One-time migration (idempotent): Brentwood Concrete LLC, Declined (Other), becomes Unapproved.
 * Safe to run more than once; does nothing if the partner is missing or already unapproved.
 * Returns a plain status string. Run from tools/migrate_unapproved.php.
 */
function partner_migrate_unapproved_v17($who = 'Winston Farzan'){
  $out = [];
  $todo = [['id' => 'sub-20261006-233c', 'reason' => 'no_response', 'note' => 'Never replied to the Mason driveway bid']];
  foreach ($todo as $t){
    $p = load_partner($t['id']);
    if (!$p){ $out[] = $t['id'] . ': not found, skipped'; continue; }
    if (partner_is_unapproved($p)){ $out[] = $t['id'] . ': already unapproved, nothing to do'; continue; }
    $was = partner_stage_label($p['stage'] ?? '') . (($p['decline_reason'] ?? '') !== '' ? ' (' . (PARTNER_DECLINE_REASONS[$p['decline_reason']] ?? $p['decline_reason']) . ')' : '');
    [$ok, $msg] = partner_unapprove($p, $t['reason'], $t['note'], $who);
    if ($ok){ partner_log($p, 'system', 'Moved from ' . $was . ' to Unapproved by the v1.7 migration.', 'system', 'Portal'); save_partner($p); }
    $out[] = $t['id'] . ' (' . ($p['company'] ?? '') . '): ' . ($ok ? 'was ' . $was . ', now Unapproved' : 'failed: ' . $msg);
  }
  return $out;
}

/** Checklist summary: [done, total, expiring soon list]. */
function partner_docs_status($p){
  $done = 0; $total = 0; $warn = [];
  if (function_exists('dir_needs_docs') && !dir_needs_docs($p)) return [0, 0, []];   // v1.5/v1.6: no paperwork chase for professionals or suppliers
  foreach (PARTNER_DOCS as $k => $lb){
    $total++;
    $d = $p['docs'][$k] ?? [];
    if (!empty($d['ok'])) $done++;
    $exp = (int)($d['expires'] ?? 0);
    if ($exp && $exp < time() + 30 * 86400) $warn[] = $lb . ($exp < time() ? ' expired' : ' expires ' . date('M j', $exp));
  }
  return [$done, $total, $warn];
}

function partner_soft_delete($id){
  if (!partner_valid_id($id)) return false;
  $dir = partner_data_dir() . '/' . $id;
  if (function_exists('portal_trash')) portal_trash($dir);
  else { foreach (glob($dir . '/*') ?: [] as $f) @unlink($f); @rmdir($dir); }
  $priv = partner_private_dir($id);
  if (is_dir($priv)){ if (function_exists('portal_trash')) portal_trash($priv); }
  $idx = array_values(array_filter(partners_index(), fn($x) => $x !== $id));
  save_partners_index($idx);
  return true;
}

function partner_counts_by_stage($list = null){
  $list = $list ?? partners_visible();
  $c = array_fill_keys(PARTNER_STAGES, 0);
  foreach ($list as $P){ $s = $P['stage'] ?? 'applied'; if (isset($c[$s])) $c[$s]++; }
  return $c;
}

/** Applications waiting on the office (applied/reviewing), newest first, plus expiring paperwork on active partners. */
function partner_attention(){
  $out = ['new'=>[], 'expiring'=>[]];
  foreach (partners_visible() as $P){
    $s = $P['stage'] ?? 'applied';
    if (in_array($s, ['applied','reviewing'], true)) $out['new'][] = $P;
    elseif (in_array($s, ['approved','active'], true)){
      [, , $warn] = partner_docs_status($P);
      if ($warn) $out['expiring'][] = ['partner'=>$P, 'warn'=>$warn];
    }
  }
  return $out;
}
