<?php
/* ==========================================================================
   cx_lib.php  -  pack CX1, 2026-10-07; updates CX2 and CX3 the same day
   --------------------------------------------------------------------------
   "Contract documents": step 5 of the contract builder.

   What the client signs against, as a short set of lettered exhibit slots
   that fill themselves from the job's files, plus a separate list of files
   shared for reference only (never part of the agreement).

     - The agreement template declares its slots (cx_slots). The Pool
       Installation Agreement keeps its own A (Notice to Owner) and B (Product
       Schedule), C is built from the signed quote, and the drawings and the
       equipment schedule follow as D, E and F.
     - Every job has standard folders (Survey, Schematic drawings, Contract
       document, Photos; cx_std_folders). The Contract document folder is the
       contract set, kind by kind: where it holds civil drawings, only those are
       offered for the civil exhibit, and a newer set elsewhere on the job is a
       warning, never a swap. A kind it does not hold uses the newest set on the
       job, as before. An empty folder changes nothing.
     - The equipment schedule (F) can be built from the signed quote (update CX2,
       Winston 7 Oct): every quote line is listed in step 5, the equipment comes
       pre-ticked, Winston ticks or unticks per job and can reword any line (a
       description that names a model, say). It is printed in the agreement by
       name and description, never with prices. A PDF can still be used instead.
     - Each file carries a few details, set in Documents, never in step 5:
       what it is (kind), issued date, sealed by, a one-line note, and which
       newer file replaces it. Until they are set, kind and issued date are
       worked out from the folder and the file name, and "older" from dates.
     - The contract stores what was picked as vals['CX'] (JSON). At Generate,
       every exhibit file is fingerprinted (SHA-256) and a frozen copy is kept
       outside the web root, so the agreement, the client page and the PDF
       always point at the exact file signed against.
     - The agreement's Section 3 list and its order of precedence are written
       from the picked exhibits, so nobody retypes them.
     - CX2 also redraws step 4, the payment schedule (cx_pay.php, cx_pay.js,
       cx_pay.css): a share bar on top and the money first on every row.
     - CX3 (Winston 7 Oct, afternoon): Exhibit B prints only the column for the
       pool on the quote, with its model and lead time (cx_doc_blocks, called from
       contract_render); paragraphs the template marks "ack" (the driveway, the
       site cameras) are ticked by each signer before the Sign button works,
       with initials printed under them in the signed copy (cx_ack_*).
     - CX4 (Winston 7 Oct, evening): the signing experience (cx_sign.php,
       sign_room.php, cx_mysig.php): a sign-now card on the client's home page,
       a signing room with a checklist and a receipt, real emails, his saved
       signature on the contractor block, and signatures and dates in the
       signature blocks of the signed copy.
     - CX5 (Winston 8 Oct, picks A, D2, T2, P1; cx_terms.php, cx_book.js):
       Exhibit C is every line of the signed quote in its own words; step 5
       sets, per job, who repairs the driveway and access route and when work
       on site starts (both written into the agreement); the client's own
       proposal can be an exhibit; summary cards in the signing room; and the
       agreement, the drawings and the proposal as one download.

   contract_ui.php, contract_lib.php, admin.php and job.php call into this file
   through function_exists() guards only. Deleting it (with cx_step.js,
   cx_step.css, cx_api.php, cx_file.php and the cx_pay files) puts the portal
   back as it was.
   ========================================================================== */

if (!function_exists('cx_kinds')) {

if (!defined('CX_PACK')) define('CX_PACK', 'cx6');
if (is_file(__DIR__ . '/cx_pay.php')) require_once __DIR__ . '/cx_pay.php';   // CX2: step 4, the payment schedule
if (is_file(__DIR__ . '/cx_terms.php')) require_once __DIR__ . '/cx_terms.php';   // CX5: Exhibit C from the quote, the driveway and the timing per job, the one download
if (!defined('CX_OFFICE_PHONE')) define('CX_OFFICE_PHONE', '(629) 231-1117');

/* ------------------------------------------------------------------ kinds */
function cx_kinds(){
  return [
    'civil'         => 'Civil drawings',
    'landscape'     => 'Landscape drawings',
    'schematic'     => 'Schematic drawings',
    'architectural' => 'Architectural drawings',
    'structural'    => 'Structural drawings',
    'survey'        => 'Survey',
    'geotech'       => 'Geotechnical',
    'equipment'     => 'Equipment schedule',
    'city'          => 'City, permit or BZA',
    'proposal'      => 'Proposal',
    'photo'         => 'Photo or sketch',
    'other'         => 'Other',
  ];
}
// Kinds that can never be an exhibit: they can only be shared for reference. CX5 (P1): the client's own proposal (the
// one in the proposal folder, cx_suggest_ref) can be an exhibit now, added by hand in step 5; it is still pre-ticked for
// reference and never attached by itself, and a consultant's fee proposal is never offered.
function cx_no_exhibit_kinds(){ return ['photo']; }
// What an added exhibit is called in the agreement.
function cx_extra_name($kind){ return $kind === 'proposal' ? 'Building proposal' : (cx_kinds()[$kind] ?? 'Document'); }

/* ------------------------------------------------------------------ slots
   Declared per agreement template. 'fixed' slots are printed in the agreement
   itself; 'generated' comes from the signed quote; the rest fill from files.
   'order' is the order of precedence after "this Agreement" ('added' = the
   exhibits added by hand, in letter order). */
function cx_slots($cid){
  $all = [
    'pool_install' => [
      'letters' => true,
      'slots' => [
        ['letter' => 'A', 'key' => 'notice',  'label' => 'Notice to Owner',   'fixed' => true, 'name' => 'Notice to Owner',
         'sub' => 'The Tennessee lien notice, printed in the agreement.'],
        ['letter' => 'B', 'key' => 'product', 'label' => 'Product Schedule',  'fixed' => true, 'name' => 'Product Schedule', 'shell' => true,
         'sub' => 'The shell, its maker and its warranty, printed in the agreement.'],
        ['letter' => 'C', 'key' => 'scope',   'label' => 'Scope and price',   'generated' => 'quote', 'name' => 'Installation Proposal'],
        ['letter' => 'D', 'key' => 'civil',   'label' => 'Civil drawings',     'kind' => 'civil',     'upload' => true],
        ['letter' => 'E', 'key' => 'land',    'label' => 'Landscape drawings', 'kind' => 'landscape', 'upload' => true],
        ['letter' => 'F', 'key' => 'equip',   'label' => 'Equipment schedule', 'kind' => 'equipment', 'upload' => true, 'optional' => true, 'quote_list' => true],
      ],
      'order' => ['product', 'civil', 'land', 'scope', 'equip', 'added'],
      'statutory' => 'notice',
      // the two sentences of Section 3 this pack rewrites, exactly as the template has them
      'consists_old' => 'This Agreement consists of this document, Exhibit A (Notice to Owner), Exhibit B (Product Schedule), the Installation Proposal, the permitted drawings, and any Change Order.',
      'order_old'    => 'If they conflict, they are read in this order, the earlier prevailing over the later: a signed Change Order; this Agreement; Exhibit B; the permitted drawings; the Installation Proposal; the approved portal proposal. Exhibit A is a statutory notice and is not affected by this order of precedence.',
      'order_tail'   => 'the approved portal proposal',
    ],
  ];
  if (isset($all[$cid])) return $all[$cid];
  return ['letters' => false, 'slots' => [], 'order' => ['added']];
}
function cx_slot_by_key($cfg, $key){ foreach ($cfg['slots'] as $s) if ($s['key'] === $key) return $s; return null; }
function cx_file_slots($cfg){ return array_values(array_filter($cfg['slots'], fn($s) => !empty($s['kind']))); }
function cx_slot_kinds($cfg){ return array_values(array_unique(array_map(fn($s) => $s['kind'], cx_file_slots($cfg)))); }
function cx_next_letters($cfg){
  $last = 'A'; foreach ($cfg['slots'] as $s) if (strcmp($s['letter'], $last) > 0) $last = $s['letter'];
  if (!$cfg['slots']) $last = chr(ord('A') - 1);
  $out = []; for ($i = 1; $i <= 18; $i++) { $c = ord($last) + $i; if ($c > ord('Z')) break; $out[] = chr($c); }
  return $out;
}

/* ------------------------------------------------------------------ dates */
function cx_ymd($s){
  $s = trim((string)$s);
  if ($s === '') return '';
  if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return $s;
  $t = strtotime($s);
  return $t ? date('Y-m-d', $t) : '';
}
function cx_nice_date($ymd, $long = false){
  if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string)$ymd, $m)) return '';
  $t = mktime(12, 0, 0, (int)$m[2], (int)$m[3], (int)$m[1]);
  return date($long ? 'j F Y' : 'j M Y', $t);
}
// A drawing's date is usually in its file name: 09092026 (MMDDYYYY) or 083126 (MMDDYY).
function cx_date_from_name($s){
  $s = (string)$s;
  if (preg_match('/(?<!\d)(0[1-9]|1[0-2])([0-2]\d|3[01])(20\d\d)(?!\d)/', $s, $m) && checkdate((int)$m[1], (int)$m[2], (int)$m[3])) return sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]);
  if (preg_match('/(?<!\d)(0[1-9]|1[0-2])([0-2]\d|3[01])(2\d)(?!\d)/', $s, $m) && checkdate((int)$m[1], (int)$m[2], 2000 + (int)$m[3])) return sprintf('%04d-%02d-%02d', 2000 + (int)$m[3], $m[1], $m[2]);
  return '';
}

/* ------------------------------------------------------------------ files
   One row per file on a non-internal section. The file name is the id: every
   shared section stores into the same data/<slug>/files folder, so names are
   unique across folders and survive a document being moved between folders. */
function cx_guess_kind($sec, $it){
  $file = (string)($it['file'] ?? ''); $label = (string)($it['label'] ?? '');
  $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
  $folder = strtolower((string)($sec['name'] ?? ''));
  $name = $label . ' ' . str_replace(['_', '-'], ' ', $file);
  $type = (string)($it['type'] ?? '');
  $cityFolder = (bool)preg_match('/permit|city|bza|zoning|hearing/', $folder);
  if ($type === 'img' || $type === 'video' || in_array($ext, ['heic', 'jpg', 'jpeg', 'png', 'webp', 'gif', 'mp4', 'mov'], true)) return $cityFolder ? 'city' : 'photo';
  if (preg_match('/proposal/', $folder)) return 'proposal';
  if (preg_match('/\bproposal\b/i', $name)) return 'proposal';              // a consultant's fee proposal is not a drawing, and never an exhibit
  // the name says what a drawing set is, wherever it was filed (a civil set copied into a permit folder is still civil)
  if (preg_match('/\bcivil\b/i', $name)) return 'civil';
  if (preg_match('/\bLS\b|landscape|tree coverage/i', $name)) return 'landscape';
  if (preg_match('/\bsurvey\b/i', $name)) return 'survey';
  if (preg_match('/geotech/i', $name)) return 'geotech';
  if (preg_match('/equipment schedule/i', $name)) return 'equipment';
  if (preg_match('/\bschematic/i', $name)) return 'schematic';
  if (preg_match('/civil|grading|drainage/', $folder)) return 'civil';
  if (preg_match('/landscape/', $folder)) return 'landscape';
  if (preg_match('/schematic/', $folder)) return 'schematic';
  if (preg_match('/architect/', $folder)) return 'architectural';
  if (preg_match('/photo/', $folder)) return 'photo';
  if (preg_match('/structur/', $folder)) return 'structural';
  if (preg_match('/survey/', $folder)) return 'survey';
  if (preg_match('/geotech|soil/', $folder)) return 'geotech';
  if (preg_match('/equipment|exhibit/', $folder)) return 'equipment';
  if ($cityFolder) return 'city';
  return 'other';
}
function cx_type_tag($it){
  $ext = strtolower(pathinfo((string)($it['file'] ?? ''), PATHINFO_EXTENSION));
  if (($it['type'] ?? '') === 'img' || in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'heic'], true)) return 'IMG';
  if (in_array($ext, ['dwg', 'dxf'], true)) return 'DWG';
  if ($ext === 'pdf') return 'PDF';
  if (in_array($ext, ['mp4', 'mov'], true)) return 'VIDEO';
  return strtoupper($ext ?: 'FILE');
}

/* ------------------------------------------------------------------ standard folders (Winston, 7 Oct)
   Every job has these, in this order. Each is tagged 'std' so the portal finds it after a rename. They can be
   renamed or hidden, not deleted. 'match' finds a folder a job already has, so it is tagged instead of doubled. */
function cx_std_folders(){
  return [
    ['key' => 'survey',    'name' => 'Survey',             'vis' => 'team',   'match' => '/^\s*surveys?\b/i'],
    ['key' => 'schematic', 'name' => 'Schematic drawings', 'vis' => 'team',   'match' => '/^\s*schematics?\b/i'],
    ['key' => 'contract',  'name' => 'Contract document',  'vis' => 'client', 'shown' => 'hide', 'match' => '/^\s*contracts?\s+(documents?|docs?|files?)\s*$/i'],
    ['key' => 'photos',    'name' => 'Photos',             'vis' => 'all',    'match' => '/^\s*((progress|site|job)\s+)?photos?\s*$/i'],
  ];
}
function cx_std_new_section($d){
  $s = ['id' => bin2hex(random_bytes(4)), 'name' => $d['name'], 'items' => [], 'std' => $d['key']];
  if ($d['vis'] !== 'all') $s['vis'] = $d['vis'];
  $s['shown'] = $d['shown'] ?? 'show';
  return $s;
}
// Bring one job up to the standard set. Changes $job; returns what it did, one plain line per change.
function cx_std_apply(&$job){
  $did = [];
  if (!isset($job['sections']) || !is_array($job['sections'])) $job['sections'] = [];
  foreach (cx_std_folders() as $d) {
    $have = null;
    foreach ($job['sections'] as $i => $sec) if (($sec['std'] ?? '') === $d['key']) { $have = $i; break; }
    if ($have !== null) continue;
    foreach ($job['sections'] as $i => $sec) if (empty($sec['std']) && ($sec['vis'] ?? 'all') !== 'owner' && preg_match($d['match'], (string)($sec['name'] ?? ''))) { $have = $i; break; }
    if ($have !== null) {
      $job['sections'][$have]['std'] = $d['key'];
      $did[] = 'use "' . $job['sections'][$have]['name'] . '" as its ' . $d['name'] . ' folder';   // who sees it stays as set
      continue;
    }
    $job['sections'][] = cx_std_new_section($d);
    $did[] = 'add ' . $d['name'];
  }
  return $did;
}
// Add the missing standard folders to a saved job, under the job's lock, WITHOUT marking it as updated
// (the Jobs list sorts by that, and adding empty folders is not news). Returns what it did.
function cx_std_fix($slug){
  if (!function_exists('valid_slug') || !valid_slug($slug) || !defined('DATA_DIR')) return [];
  $dir = DATA_DIR . '/' . $slug;
  if (!is_dir($dir)) return [];
  $lock = @fopen("$dir/.lock", 'c');
  if (!$lock) return [];
  flock($lock, LOCK_EX);
  $did = [];
  $job = load_job($slug);
  if ($job) { $did = cx_std_apply($job); if ($did && !portal_write_json("$dir/job.json", $job)) $did = []; }
  flock($lock, LOCK_UN); fclose($lock);
  return $did;
}
// A new job: the standard folders first, then the template's own, less any the standard set already covers.
function cx_std_new_job($new){
  $rest = [];
  foreach (($new['sections'] ?? []) as $sec) {
    $dup = false;
    foreach (cx_std_folders() as $d) if (preg_match($d['match'], (string)($sec['name'] ?? ''))) $dup = true;
    if (!$dup) $rest[] = $sec;
  }
  $std = array_map('cx_std_new_section', cx_std_folders());
  $new['sections'] = array_merge($std, $rest);
  return $new;
}

/* The contract set: the standard Contract document folder (tagged std=contract), or a shared folder named
   "Contract document", with or without the s, or "Contract docs" / "Contract files". Empty or not. */
function cx_set_folder($job){
  $byName = null;
  foreach (($job['sections'] ?? []) as $sec) {
    if (function_exists('sec_is_internal') && sec_is_internal($sec)) continue;
    if (($sec['vis'] ?? 'all') === 'owner') continue;
    $hit = ['id' => (string)($sec['id'] ?? ''), 'name' => trim((string)($sec['name'] ?? '')), 'n' => count($sec['items'] ?? [])];
    if (($sec['std'] ?? '') === 'contract') return $hit;
    if ($byName === null && preg_match('/^\s*contracts?\s+(documents?|docs?|files?)\s*$/i', (string)($sec['name'] ?? ''))) $byName = $hit;
  }
  return $byName;
}
function cx_set_name($job){ $s = cx_set_folder($job); return $s ? $s['name'] : 'Contract document'; }

function cx_files_raw($job){
  $out = [];
  foreach (($job['sections'] ?? []) as $si => $sec) {
    if (function_exists('sec_is_internal') && sec_is_internal($sec)) continue;
    if (($sec['vis'] ?? 'all') === 'owner') continue;
    foreach (($sec['items'] ?? []) as $ii => $it) {
      $file = (string)($it['file'] ?? '');
      if ($file === '' || !empty($it['contract'])) continue;   // never offer a contract as its own exhibit
      if (preg_match('/^(thumb_|cxthumb_|sig-)/', $file)) continue;
      $cx = is_array($it['cx'] ?? null) ? $it['cx'] : [];
      $kindSet = isset($cx['kind']) && isset(cx_kinds()[$cx['kind']]);
      $kind = $kindSet ? $cx['kind'] : cx_guess_kind($sec, $it);
      $issuedSet = !empty($cx['issued']) && cx_ymd($cx['issued']) !== '';
      $fromName = $issuedSet ? '' : cx_date_from_name($file . ' ' . ($it['label'] ?? ''));
      $issued = $issuedSet ? cx_ymd($cx['issued']) : ($fromName ?: cx_ymd($it['date'] ?? ''));
      $issuedSrc = $issuedSet ? 'set' : ($fromName !== '' ? 'name' : 'upload');
      $uploaded = !empty($it['ts']) ? date('Y-m-d', (int)$it['ts']) : cx_ymd($it['date'] ?? '');
      $out[$file] = [
        'id' => $file, 'sec' => (string)($sec['id'] ?? ''), 'si' => $si, 'ii' => $ii,
        'folder' => (string)($sec['name'] ?? ''), 'vis' => (string)($sec['vis'] ?? 'all'),
        'title' => trim((string)($it['label'] ?? '')) !== '' ? trim((string)$it['label']) : $file,
        'rev' => (string)($it['rev'] ?? ''), 'by' => (string)($it['by'] ?? ''),
        'kind' => $kind, 'kind_set' => $kindSet,
        'issued' => $issued, 'issued_set' => $issuedSet, 'issued_src' => $issuedSrc, 'uploaded' => $uploaded,
        'sealed_by' => trim((string)($cx['sealed_by'] ?? '')),
        'note' => trim((string)($cx['note'] ?? '')),
        'replaced_by' => (string)($cx['replaced_by'] ?? ''),     // '' = work it out, 'none' = current, else a file id
        'thumb' => (string)($cx['thumb'] ?? ''), 'img_thumb' => (string)($it['thumb'] ?? ''),
        'type' => cx_type_tag($it), 'size' => (int)($it['size'] ?? 0), 'sha256' => (string)($it['sha256'] ?? ''),
      ];
    }
  }
  return $out;
}

/* Older and newer. An explicit "replaced by" wins; "not replaced" wins; otherwise a
   file is older when another file of the same kind carries a later issued date. */
function cx_files($job){
  static $memo = [];
  $key = md5(serialize($job['sections'] ?? []) . '|' . ($job['slug'] ?? ''));
  if (isset($memo[$key])) return $memo[$key];
  if (count($memo) > 8) $memo = [];
  $rows = cx_files_raw($job);
  $set = cx_set_folder($job); $setId = $set ? $set['id'] : null;
  $byKind = []; $setKinds = [];
  foreach ($rows as $id => &$r) {
    $byKind[$r['kind']][] = $id; $r['empty'] = ($r['type'] === 'PDF' && $r['size'] === 0);
    $r['in_set'] = $setId !== null && $r['sec'] === $setId;
    if ($r['in_set']) $setKinds[$r['kind']] = true;
  }
  unset($r);
  // a kind the folder holds is "pinned": only the folder's files of that kind can be exhibits (an empty file counts, so it shows)
  foreach ($rows as $id => &$r) { $r['pinned'] = isset($setKinds[$r['kind']]); $r['set_mode'] = $r['pinned']; }
  unset($r);
  foreach ($rows as $id => &$r) {
    $r['older'] = false; $r['newer'] = ''; $r['older_why'] = ''; $r['newer_out'] = '';
    if ($r['replaced_by'] === 'none') continue;
    if ($r['replaced_by'] !== '' && isset($rows[$r['replaced_by']])) {
      $n = $r['replaced_by']; $seen = [$id => 1];
      while (isset($rows[$n]) && $rows[$n]['replaced_by'] !== '' && $rows[$n]['replaced_by'] !== 'none' && isset($rows[$rows[$n]['replaced_by']]) && !isset($seen[$n])) { $seen[$n] = 1; $n = $rows[$n]['replaced_by']; }
      $r['older'] = true; $r['newer'] = $n; $r['older_why'] = 'replaced';
      continue;
    }
    if (in_array($r['kind'], ['photo', 'proposal', 'other', 'city'], true) || $r['issued'] === '') continue;
    // inside the contract set, only the set's own files can make a file older (the folder is the decision);
    // a newer set outside it is kept as newer_out, a warning in the step
    $best = ''; $out = '';
    foreach ($byKind[$r['kind']] as $o) {
      if ($o === $id || $rows[$o]['issued'] <= $r['issued'] || $rows[$o]['empty']) continue;
      if ($rows[$o]['replaced_by'] !== '' && $rows[$o]['replaced_by'] !== 'none') continue;
      if ($r['in_set'] && !$rows[$o]['in_set']) { if ($rows[$o]['type'] === 'PDF' && ($out === '' || cx_rank($rows[$o]) > cx_rank($rows[$out]))) $out = $o; continue; }
      if ($best === '' || cx_rank($rows[$o]) > cx_rank($rows[$best])) $best = $o;
    }
    if ($best !== '') { $r['older'] = true; $r['newer'] = $best; $r['older_why'] = 'dates'; }
    if ($out !== '' && $r['replaced_by'] !== 'none') $r['newer_out'] = $out;
  }
  unset($r);
  return $memo[$key] = $rows;
}
// Newest first; at the same date a sealed set beats an unsealed one, then the earlier upload (the original, not a re-upload).
function cx_rank($r){ return $r['issued'] . '|' . ($r['sealed_by'] !== '' ? '1' : '0') . '|' . (99999999 - (int)str_replace('-', '', $r['uploaded'] ?: '0')); }
function cx_of_kind($rows, $kind){
  $l = array_values(array_filter($rows, fn($r) => $r['kind'] === $kind));
  usort($l, fn($a, $b) => strcmp(cx_rank($b), cx_rank($a)));
  return $l;
}
function cx_recommended($rows, $kind){
  $l = array_values(array_filter(cx_of_kind($rows, $kind), fn($r) => !$r['older'] && !$r['empty'] && $r['type'] === 'PDF' && (!$r['pinned'] || $r['in_set'])));   // drawing slots take PDFs only; a kind the Contract document folder holds, only from the folder
  foreach ($l as $r) if ($r['sealed_by'] !== '') return $r;
  return $l[0] ?? null;
}

/* ------------------------------------------------------------------ the equipment schedule, from the signed quote
   Every line of the signed quote: the base lines (less the shell, which is Exhibit B), the upgrades folded into the
   price, the options the client ticked, and the lines added after signing. Keys: q:<quote id> or x:<hash of label>. */
function cx_eq_lines($job, $vals){
  $q = $job['quote'] ?? null;
  if (!is_array($q) || ($q['status'] ?? '') !== 'approved' || empty($q['approval']) || !is_array($q['approval'])) return [];
  $a = $q['approval'];
  $out = [];
  $add = function($key, $label, $desc, $src, $id) use (&$out){
    $label = cx_eq_tidy($label);
    if ($label === '' || isset($out[$key])) return;
    $out[$key] = ['key' => $key, 'label' => $label, 'desc' => cx_eq_tidy($desc), 'src' => $src, 'id' => (string)$id];
  };
  foreach ((array)($a['base_snapshot'] ?? ($q['base'] ?? [])) as $b) if (is_array($b) && ($b['id'] ?? '') !== 'shell' && ($b['id'] ?? '') !== '') $add('q:' . $b['id'], $b['label'] ?? '', $b['desc'] ?? '', 'base', $b['id']);
  foreach ((array)($q['baseadds'] ?? []) as $b) if (is_array($b) && ($b['id'] ?? '') !== '') $add('q:' . $b['id'], $b['label'] ?? '', $b['desc'] ?? '', 'add', $b['id']);
  $ids = array_map('strval', (array)($a['ids'] ?? []));
  foreach ((array)($q['items'] ?? []) as $b) if (is_array($b) && in_array((string)($b['id'] ?? ''), $ids, true)) $add('q:' . $b['id'], $b['label'] ?? '', $b['desc'] ?? '', 'opt', $b['id']);
  if (function_exists('ce_rows')) foreach (ce_rows($vals) as $x) { $l = (string)($x['label'] ?? ''); $add('x:' . substr(md5(strtolower(trim($l))), 0, 10), $l, '', 'extra', ''); }
  $upgrade = false;
  foreach ($out as $l) if (in_array($l['id'], ['equip_eco', 'equip_salt', 'jandy_premium'], true)) $upgrade = true;
  foreach ($out as $k => $l) { $out[$k]['guess'] = cx_eq_guess($l['id'], $l['label'], $l['desc'], $upgrade); $out[$k]['models'] = cx_eq_model_words($l['label'] . ' ' . $l['desc']); }
  return array_values($out);
}
// Quote text as the agreement prints it: one line, and no dashes used as punctuation (house style: no em dashes).
// A hyphen inside a word (3-way, variable-speed) is kept.
function cx_eq_tidy($s){
  $s = trim(preg_replace('/\s+/u', ' ', (string)$s));
  $s = preg_replace('/\s*[\x{2014}\x{2013}]\s*|\s+-\s+/u', ', ', $s);
  return trim(preg_replace('/,\s*,/u', ',', $s), " ,");
}
// A word that looks like a model number (letters and digits together, HSL12, JXi400): shown as a flag in step 5.
function cx_eq_model_words($s){
  preg_match_all('/\b(?=[A-Za-z0-9-]*\d)(?=[A-Za-z0-9-]*[A-Za-z])[A-Za-z][A-Za-z0-9-]*\d[A-Za-z0-9-]*\b|\b\d+[A-Z][A-Za-z0-9-]*\b/u', (string)$s, $m);
  return array_values(array_unique(array_filter($m[0], fn($w) => strlen($w) >= 3)));
}
// Is a quote line a piece of equipment? Only a first guess: Winston ticks or unticks per job.
function cx_eq_guess($id, $label, $desc, $upgrade = false){
  if ($id === 'equipment') return !$upgrade;   // the standard package, unless an equipment upgrade replaces it
  if (in_array($id, ['equip_eco', 'equip_salt', 'jandy_premium', 'spa_manual', 'spa_auto', 'heat', 'heat50', 'heat70', 'heatgas', 'heatgaslp', 'aop', 'salt', 'lighting', 'mineral', 'frog_dispenser', 'additional_return', 'autofill', 'accessory', 'autocover', 'waterfeature'], true)) return true;
  if (in_array($id, ['cover', 'fire', 'waterline', 'deck_track', 'deck_timber', 'decking', 'coping', 'fencing', 'landscape', 'shell', 'crane', 'transport', 'storage', 'dumpster', 'toilet', 'excavation', 'plumbing', 'electrical'], true)) return false;
  $no = '/power supply|gas line|trench|drain|retaining|\bwall\b|\broad\b|erosion|staking|survey|clearing|site management|clean-up|fenc|\bdeck|coping|landscap|paver|excavat|crane|permit|grading|plumbing|electrical|toilet|dumpster|storage|transport|provision|construction cover|mobili[sz]/i';
  $yes = '/pump|filter|heater|heat pump|chlorinat|\bsalt\b|light|\bjets?\b|skimmer|\bcover\b|automation|controll?er|ionizer|ozone|\bUV\b|alarm|top-up|top up|auto ?fill|dispenser|return fitting|holder/i';
  if (preg_match($no, $label)) return false;
  if (preg_match($yes, $label)) return true;
  if (preg_match($no, $desc)) return false;
  return (bool)preg_match($yes, $desc);
}
function cx_eq_default($lines){
  return ['lines' => array_values(array_map(fn($l) => $l['key'], array_filter($lines, fn($l) => !empty($l['guess'])))), 'words' => new stdClass, 'names' => new stdClass, 'sub' => 1, 'ok' => 0];
}
// A saved list, checked against the quote as it is now. A ticked line that is no longer on the quote means it must be checked again.
function cx_eq_clean($raw, $lines){
  $keys = array_map(fn($l) => $l['key'], $lines);
  if (!is_array($raw)) return cx_eq_default($lines);
  $sel = []; $lost = false;
  foreach ((array)($raw['lines'] ?? []) as $k) { $k = (string)$k; if (in_array($k, $keys, true)) { if (!in_array($k, $sel, true)) $sel[] = $k; } else $lost = true; }
  // Winston's own wording for a line: the name (up to 120) and the words under it (up to 600). Blank means the quote's.
  $own = function($map, $max) use ($keys){
    $o = [];
    foreach ((array)$map as $k => $t) { $k = (string)$k; $t = trim(preg_replace('/\s+/u', ' ', (string)$t)); if (in_array($k, $keys, true) && $t !== '') $o[$k] = function_exists('mb_substr') ? mb_substr($t, 0, $max) : substr($t, 0, $max); }
    return $o ?: new stdClass;
  };
  return ['lines' => $sel, 'words' => $own($raw['words'] ?? [], 600), 'names' => $own($raw['names'] ?? [], 120), 'sub' => empty($raw['sub']) ? 0 : 1, 'ok' => (!$lost && !empty($raw['ok'])) ? 1 : 0];
}
// The printed lines: label and the words to print (the quote's description unless reworded), in quote order.
function cx_eq_print($lines, $eq){
  $out = []; $w = (array)($eq['words'] ?? []); $n = (array)($eq['names'] ?? []);
  foreach ($lines as $l) if (in_array($l['key'], (array)($eq['lines'] ?? []), true)) $out[] = ['label' => cx_eq_tidy($n[$l['key']] ?? $l['label']), 'text' => cx_eq_tidy($w[$l['key']] ?? $l['desc']), 'src' => $l['src']];
  return $out;
}

/* ------------------------------------------------------------------ Exhibit B, the product schedule (CX3)
   The signed quote decides the product line (Plungie precast or Little Pool Co fiberglass) and the shell model;
   only that column prints. Winston types the lead time; left empty it prints a sentence, never a blank. */
function cx_shell_slot($cfg){ foreach ($cfg['slots'] as $s) if (!empty($s['shell'])) return $s; return null; }
function cx_shell_quote($job){
  $q = $job['quote'] ?? null;
  if (!is_array($q)) return ['line' => '', 'model' => ''];
  $k = strtolower((string)($q['line'] ?? '') . ' ' . (string)($q['line_label'] ?? ''));
  $line = '';
  if (preg_match('/\btlpc\b|fiber|fibre|little pool/', $k)) $line = 'tlpc';
  elseif (preg_match('/plungie|precast|concrete/', $k)) $line = 'plungie';
  return ['line' => $line, 'model' => cx_eq_tidy($q['model_label'] ?? '')];
}
function cx_shell_clean($raw, $job){
  $qq = cx_shell_quote($job);
  $r = is_array($raw) ? $raw : [];
  $clip = function($v, $n){ $v = cx_eq_tidy($v); return function_exists('mb_substr') ? mb_substr($v, 0, $n) : substr($v, 0, $n); };
  $edited = !empty($r['edited']);
  $line = in_array($r['line'] ?? '', ['plungie', 'tlpc'], true) ? $r['line'] : '';
  $model = $clip($r['model'] ?? '', 120);
  if (!$edited) { if ($qq['line'] !== '') $line = $qq['line']; if ($qq['model'] !== '') $model = $qq['model']; }   // follows the quote until Winston changes it
  $lead = trim(preg_replace('/\s+/u', ' ', (string)($r['lead'] ?? '')));   // the lead time as typed: "6 - 8 weeks" stays a range
  $lead = function_exists('mb_substr') ? mb_substr($lead, 0, 80) : substr($lead, 0, 80);
  return ['line' => $line, 'model' => $model, 'lead' => $lead, 'edited' => $edited ? 1 : 0];
}
function cx_shell_line_name($l){ return $l === 'tlpc' ? 'Little Pool Co fiberglass' : ($l === 'plungie' ? 'Plungie precast concrete' : ''); }
function cx_shell_lead_default(){ return 'As Contractor confirms before the Shell is ordered. See Section 14.'; }
function cx_is_product_table($b){
  $h = $b['rows'][0]['cells'] ?? [];
  return count($h) === 3 && stripos((string)($h[1]['text'] ?? ''), 'Plungie') !== false && stripos((string)($h[2]['text'] ?? ''), 'Fiberglass') !== false;
}
// The product table with only the column for this pool, the model and the lead time filled in.
function cx_product_table($b, $sh){
  $keep = ($sh['line'] === 'tlpc') ? 2 : 1;
  $cols = (array)($b['cols'] ?? []);
  if (count($cols) === 3) $b['cols'] = [$cols[0], $cols[1] + $cols[2]];
  foreach ($b['rows'] as $ri => $r) {
    $c = (array)($r['cells'] ?? []);
    if (count($c) < 3) continue;
    $label = strtolower(trim((string)($c[0]['text'] ?? '')));
    $cell = $c[$keep];
    $m = cx_eq_tidy($sh['model'] ?? ''); $l = trim(preg_replace('/\s+/u', ' ', (string)($sh['lead'] ?? '')));
    if ($label === 'shell model') $cell['text'] = $m !== '' ? $m : 'As shown in the Installation Proposal';
    elseif (strpos($label, 'lead time') === 0) $cell['text'] = $l !== '' ? $l : cx_shell_lead_default();
    $b['rows'][$ri]['cells'] = [$c[0], $cell];
  }
  return $b;
}

/* ------------------------------------------------------------------ ticked before signing (CX3)
   A paragraph the template marks "ack" (the driveway, the site cameras) is ticked by every signer before the
   Sign button works. The ticks are kept with the signature, print on the certificate, and the signer's
   initials print under that paragraph in the signed copy. */
// $vals: the version's values, when the words the client ticks depend on them (CX5: the driveway tick under D2).
function cx_ack_items($cid, $vals = null){
  if ((string)$cid === '' || !function_exists('contract_load')) return [];
  $doc = contract_load((string)$cid);
  $out = [];
  foreach ((array)($doc['blocks'] ?? []) as $b) if (!empty($b['ack'])) $out[(string)$b['ack']] = ['key' => (string)$b['ack'], 'title' => (string)($b['ack_title'] ?? $b['ack']), 'where' => (string)($b['ack_where'] ?? ''), 'text' => (string)($b['ack_text'] ?? '')];
  $out = array_values($out);
  if (is_array($vals) && function_exists('cx5_ack_override')) $out = cx5_ack_override($out, $vals);
  return $out;
}
// A short fingerprint of a contract's template file. Kept with each version at Generate (CX_TPL), so a version made
// from older wording is never shown for signature under the new wording.
function cx_tpl_fp($cid){
  if (!function_exists('contract_get') || !defined('CONTRACT_DIR')) return '';
  $def = contract_get((string)$cid);
  $f = $def ? CONTRACT_DIR . '/' . ($def['file'] ?? '') : '';
  return ($f !== '' && is_file($f)) ? substr(hash_file('sha256', $f), 0, 16) : '';
}
// True when this agreement has paragraphs to tick and the version was generated from different wording.
function cx_version_stale($cid, $vals){
  if (function_exists('cx5_wording_stale') && cx5_wording_stale($vals)) return true;   // CX5: made from older CX5 wording (only versions made with CX5 carry it)
  if (function_exists('cx6_wording_stale') && cx6_wording_stale($vals)) return true;   // CX6: the same for the CX6 wording
  if (!cx_ack_items($cid)) return false;   // agreements without ticks behave as before
  $now = cx_tpl_fp($cid);
  return $now !== '' && (string)($vals['CX_TPL'] ?? '') !== $now;
}
function cx_item_stale($job, $it){
  if (empty($it['contract']) || !function_exists('contract_item_vals')) return false;
  $v = contract_item_vals($job, $it);
  return is_array($v) && cx_version_stale($it['contract'], $v);
}
function cx_stale_msg(){ return 'This agreement has been updated since it was sent to you, so it cannot be signed here. Please call the office at (629) 231-1117 and we will send you the new version.'; }
// Release refuses a version made from older wording (the same way it refuses one made before the quote changed).
function cx_release_check($cid, $rec){
  $vals = is_array($rec['vals'] ?? null) ? $rec['vals'] : [];
  if (cx_version_stale($cid, $vals)) return 'Not released. This version was generated before the wording of the agreement was last changed. Generate a new version first.';
  return function_exists('cx4_release_needs_sig') ? cx4_release_needs_sig() : '';   // CX4: his saved signature goes on every agreement he sends
}
function cx_initials($name){
  $w = preg_split('/[\s\-]+/u', trim((string)$name), -1, PREG_SPLIT_NO_EMPTY);
  $o = '';
  foreach ($w as $x) {
    if (in_array(strtolower($x), ['and', '&', '+'], true)) continue;   // "John and Jane Smith" is J.J.S., not J.A.J.S.
    $c = function_exists('mb_substr') ? mb_substr($x, 0, 1) : substr($x, 0, 1); if (preg_match('/\p{L}/u', $c)) $o .= (function_exists('mb_strtoupper') ? mb_strtoupper($c) : strtoupper($c)) . '.'; }
  return $o;
}
// The ticks on the client's signing form. Nothing is printed for a document that has none.
function cx_ack_form($job, $it){
  if (empty($it['contract'])) return;
  $items = cx_ack_items($it['contract'], function_exists('contract_item_vals') ? contract_item_vals($job, $it) : null);
  if (!$items) return;
  $h = function($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
  $id = 'cxack' . substr(md5((string)($it['file'] ?? '') . (string)($it['contract'] ?? '')), 0, 8);
  if (cx_item_stale($job, $it)) {   // made from older wording: no signing here, and the button stays off
    echo '<div class="cxack-stale" id="' . $id . '" style="border:1px solid #e3c9a0;background:#fbf3e4;color:#5b3d12;border-radius:10px;padding:12px 14px;margin:12px 0 4px;font-size:15px;line-height:1.45">' . $h(cx_stale_msg()) . '</div>';
    echo '<script>(function(){function go(){var w=document.getElementById(' . json_encode($id) . ');var f=w&&w.closest("form");if(!f)return;f.querySelectorAll(".apbtn").forEach(function(b){b.disabled=true;b.style.opacity=".5";});f.addEventListener("submit",function(e){e.preventDefault();});}if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",go);else go();})();</script>';
    return;
  }
  static $css = false;
  if (!$css) { $css = true; echo '<style>.cxack{border:1px solid var(--line,#e0d8c8);border-radius:10px;padding:10px 12px 12px;margin:12px 0 4px;background:#fff}.cxack legend{font-weight:700;font-size:15px;padding:0 6px}.cxack .cxack-i{display:flex;gap:12px;align-items:flex-start;padding:10px 6px;border-top:1px solid #efe9dc;font-size:15px;line-height:1.45;cursor:pointer;text-transform:none;letter-spacing:normal;color:#23271F;font-weight:400;margin:0}.cxack .cxack-i:first-of-type{border-top:0}.cxack .cxack-i input{flex:0 0 auto;width:24px;height:24px;margin:1px 0 0;accent-color:#2c6437}.cxack .cxack-i b{display:block;font-size:16px;font-weight:700}.cxack .cxack-i em{font-style:normal;color:#6b6f64;font-size:14px}.cxack-why{font-size:14px;color:#6b6f64;padding:4px 6px 0}</style>'; }
  echo '<fieldset class="cxack" id="' . $id . '"><legend>Before you sign, tick each of these</legend>';
  foreach ($items as $a) echo '<label class="cxack-i"><input type="checkbox" name="cx_ack[]" value="' . $h($a['key']) . '" required><span><b>' . $h($a['title']) . ($a['where'] !== '' ? ' <em>' . $h($a['where']) . '</em>' : '') . '</b>' . $h($a['text']) . '</span></label>';
  echo '<div class="cxack-why">Your initials print next to each of these in your signed copy.</div></fieldset>';
  // The Sign button comes after this in the page, so wait for the page before switching it off.
  echo '<script>(function(){function go(){var w=document.getElementById(' . json_encode($id) . ');if(!w)return;var f=w.closest("form"),b=f&&f.querySelector(".apbtn");function u(){var all=[].every.call(w.querySelectorAll("input[type=checkbox]"),function(c){return c.checked;});if(b){b.disabled=!all;b.style.opacity=all?"":".5";b.title=all?"":"Tick each item above first";}}w.addEventListener("change",u);u();var sp=f&&f.querySelector(".signerpick"),nm=f&&f.querySelector("input[name=name]");if(sp&&nm){var names=[].map.call(sp.options,function(o){return o.text;});sp.addEventListener("change",function(){if(nm.value===""||names.indexOf(nm.value)>=0)nm.value=sp.options[sp.selectedIndex].text;});}}if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",go);else go();})();</script>';
}
// Server side: every item ticked, or no signature is taken.
function cx_ack_check($it, $post, $job = null){
  // CX4: the person signing must be one of this document's signers (job.php takes the number as sent)
  if (!empty($it['signers']) && is_array($it['signers']) && !isset($it['signers'][(int)($post['signer'] ?? -1)])) return 'Please choose who is signing.';
  // CX4: only the agreement on release can be signed, never one a newer version replaced
  if (is_array($job) && function_exists('cx4_superseded') && cx4_superseded($job, $it)) return cx4_superseded_msg();
  $items = cx_ack_items($it['contract'] ?? '');
  if (!$items) return '';
  if (is_array($job) && cx_item_stale($job, $it)) return cx_stale_msg();
  $got = array_map('strval', (array)($post['cx_ack'] ?? []));
  foreach ($items as $a) if (!in_array($a['key'], $got, true)) return 'Please tick each item above the signature box before you sign.';
  return '';
}
function cx_ack_record($it, $rec, $post){
  $items = cx_ack_items($it['contract'] ?? '');
  if (!$items) return $rec;
  $rec['acks'] = [];
  foreach ($items as $a) $rec['acks'][$a['key']] = date('c');
  return $rec;
}
// The initials of everyone who has signed so far, for the paragraphs they ticked.
function cx_ack_vals($vals, $it){
  $aps = (!empty($it['approvals']) && is_array($it['approvals'])) ? $it['approvals'] : (!empty($it['approval']) ? [$it['approval']] : []);
  $map = [];
  foreach ($aps as $a) foreach ((array)($a['acks'] ?? []) as $k => $iso) {
    $t = strtotime((string)$iso);
    $who = trim((string)($a['signer'] ?? '')) !== '' ? $a['signer'] : ($a['name'] ?? '');   // the signer picked from the list, else the typed name
    $map[(string)$k][] = ['i' => cx_initials($who), 'd' => $t ? date('M j, Y', $t) : ''];   // American dates, as the rest of the portal
  }
  if ($map) $vals['CX_ACKS'] = json_encode($map, JSON_UNESCAPED_UNICODE);
  return $vals;
}
function cx_ack_line($b, $list){
  if ($list) {
    $p = [];
    foreach ($list as $x) { $i = (string)($x['i'] ?? ''); $d = (string)($x['d'] ?? ''); $p[] = $i !== '' ? $i . ($d !== '' ? ', ' . $d : '') : ($d !== '' ? 'signed ' . $d : 'signed'); }
    return ['t' => 'p', 'italics' => true, 'align' => 'right', 'text' => 'Ticked and initialed on the portal: ' . implode('; ', $p)];
  }
  return ['t' => 'p', 'italics' => true, 'align' => 'right', 'text' => 'Owner’s initials: ____________'];
}
function cx_ack_cert_row($it, $a){
  if (empty($a['acks']) || !is_array($a['acks'])) return '';
  $titles = []; foreach (cx_ack_items($it['contract'] ?? '') as $x) $titles[$x['key']] = $x['title'] . ($x['where'] !== '' ? ' (' . $x['where'] . ')' : '');
  $o = [];
  foreach ($a['acks'] as $k => $iso) { $t = strtotime((string)$iso); $o[] = htmlspecialchars($titles[$k] ?? $k, ENT_QUOTES, 'UTF-8') . ($t ? ', ' . date('M j, Y g:i A', $t) : ''); }
  return '<tr><td class="cx-shade">Ticked before signing</td><td>' . implode('<br>', $o) . '</td></tr>';
}

/* The blocks as this job prints them: Exhibit B down to its own column, initials under each ticked paragraph.
   Called from contract_render() for the preview, the generated PDF, the client page and the signed copy. */
function cx_doc_blocks($doc, $blocks, $vals, $mode = 'final'){
  $rec = cx_record($vals);
  $sh = (is_array($rec) && is_array($rec['shell'] ?? null) && in_array($rec['shell']['line'] ?? '', ['plungie', 'tlpc'], true)) ? $rec['shell'] + ['model' => '', 'lead' => ''] : null;
  $t5 = function_exists('cx5_terms') ? cx5_terms($rec) : null;   // CX5: the driveway and the timing for this job (null for a version made before)
  if ($sh && $t5 && cx5_dated($t5) && trim((string)$sh['lead']) === '') $sh['lead'] = cx5_t2_lead_cell($t5);
  $acks = json_decode((string)($vals['CX_ACKS'] ?? ''), true);
  if (!is_array($acks)) $acks = [];
  $out = [];
  foreach ($blocks as $b0) {
    foreach ($t5 ? cx5_block($b0, $t5) : [$b0] as $b) {
      if (($b['t'] ?? '') === 'table' && $sh && cx_is_product_table($b)) $b = cx_product_table($b, $sh);
      $out[] = $b;
      if (!empty($b['ack'])) $out[] = cx_ack_line($b, $acks[(string)$b['ack']] ?? []);
    }
  }
  if (function_exists('cx4_sig_blocks')) $out = cx4_sig_blocks($doc, $out, $vals);   // CX4: names, signatures and dates in the signature blocks
  // CX5: the summary page at the front of the PDF (only versions made with CX5 carry what it needs)
  if ($mode === 'pdf' && function_exists('cx5_summary_html') && ($sum = cx5_summary_html($doc, $vals)) !== '') array_unshift($out, ['t' => 'cx_html', 'html' => $sum]);
  return $out;
}

/* ------------------------------------------------------------------ the saved record
   vals['CX'] = {"v":1,"picks":{"civil":"<file>","land":"<file>","equip":"<file>"|"none"|null},
                 "extras":["<file>",..], "refs":["<file>",..]} */
function cx_record($vals){
  $raw = $vals['CX'] ?? '';
  $r = is_array($raw) ? $raw : json_decode((string)$raw, true);
  return is_array($r) ? $r : null;
}
function cx_defaults($job, $cid, $vals = []){
  $cfg = cx_slots($cid); $rows = cx_files($job);
  $picks = [];
  $eqL = cx_eq_lines($job, $vals); $eq = null;
  foreach (cx_file_slots($cfg) as $s) {
    if (!empty($s['quote_list']) && $eqL) { $picks[$s['key']] = '__quote'; $eq = cx_eq_default($eqL); continue; }   // built from the signed quote unless Winston chooses a PDF
    if (!empty($s['optional'])) { $r = cx_recommended($rows, $s['kind']); $picks[$s['key']] = $r ? $r['id'] : null; continue; }
    $r = cx_recommended($rows, $s['kind']); $picks[$s['key']] = $r ? $r['id'] : null;
  }
  $refs = [];
  foreach ($rows as $r) if (cx_suggest_ref($r)) $refs[] = $r['id'];
  // a contract saved before this pack attached documents the old way: carry them over
  $extras = [];
  $legacy = function_exists('contract_json_val') ? contract_json_val($vals, 'EXHIBITS') : [];
  $slotKinds = cx_slot_kinds($cfg);
  foreach ($legacy as $e) {
    $f = (string)($e['file'] ?? ''); if (!isset($rows[$f])) continue;
    $k = $rows[$f]['kind'];
    if (in_array($k, ['proposal', 'photo'], true)) { if (!in_array($f, $refs, true)) $refs[] = $f; continue; }   // as before CX5: an old list never attaches a proposal by itself
    if (in_array($k, $slotKinds, true)) continue;
    $extras[] = $f;
  }
  $out = ['v' => 1, 'cid' => $cid, 'picks' => $picks, 'extras' => $extras, 'refs' => $refs, 'fresh' => true];
  if ($eq) $out['eq'] = $eq;
  if (cx_shell_slot($cfg)) $out['shell'] = cx_shell_clean(null, $job);   // CX3: Exhibit B from the quote
  if (function_exists('cx5_terms') && cx_shell_slot($cfg)) { $out['access'] = ['mode' => 'owner', 'text' => '']; $out['timing'] = ['start' => '', 'lead' => CX5_LEAD_DEFAULT]; }   // CX5: standard until Winston changes them
  return $out;
}
// The record to use: the saved one, cleaned against the job's files, else the defaults.
// Pre-ticked for reference: the client's own proposal (the one in the proposal folder), not a consultant's fee proposal.
function cx_suggest_ref($r){ return $r['kind'] === 'proposal' && !$r['older'] && !$r['empty'] && preg_match('/proposal/i', $r['folder']); }
function cx_current($job, $cid, $vals){
  $rec = cx_record($vals);
  if (!$rec) return cx_defaults($job, $cid, $vals);
  return cx_clean($job, $cid, $rec, $vals);
}
function cx_clean($job, $cid, $rec, $vals = []){
  $cfg = cx_slots($cid); $rows = cx_files($job);
  $out = ['v' => 1, 'cid' => $cid, 'picks' => [], 'extras' => [], 'refs' => []];
  $slotKinds = cx_slot_kinds($cfg);
  $eqL = null;
  foreach (cx_file_slots($cfg) as $s) {
    $v = $rec['picks'][$s['key']] ?? null;
    if (!empty($s['quote_list'])) {
      $eqL = $eqL ?? cx_eq_lines($job, $vals);
      if ($eqL && is_array($rec['eq'] ?? null)) $out['eq'] = cx_eq_clean($rec['eq'], $eqL);   // the ticks and wording are kept while a PDF is tried, so coming back loses nothing
      elseif (!$eqL && is_array($rec['eq'] ?? null)) $out['eq'] = $rec['eq'];   // the quote is unlocked for a change: keep the list as it was for when it is signed again
      // undecided, or built from the quote: the quote list whenever there is a signed quote to build it from
      if ($eqL && ($v === '__quote' || $v === null || $v === '')) { $out['picks'][$s['key']] = '__quote'; $out['eq'] = cx_eq_clean($rec['eq'] ?? null, $eqL); continue; }
      if ($v === '__quote') { $out['picks'][$s['key']] = null; continue; }   // the quote is gone: back to undecided
      if ($v === '__pdf') { $out['picks'][$s['key']] = '__pdf'; continue; }   // Winston chose a PDF over the quote list, none picked yet
    }
    if ($v === 'none' && !empty($s['optional'])) { $out['picks'][$s['key']] = 'none'; continue; }
    $out['picks'][$s['key']] = (is_string($v) && isset($rows[$v]) && $rows[$v]['kind'] === $s['kind'] && $rows[$v]['type'] === 'PDF') ? $v : (is_string($v) && $v !== '' && $v !== 'none' ? '__missing:' . $v : null);
  }
  foreach ((array)($rec['extras'] ?? []) as $f) {
    $f = (string)$f;
    if (!isset($rows[$f]) || in_array($rows[$f]['kind'], cx_no_exhibit_kinds(), true) || in_array($rows[$f]['kind'], $slotKinds, true) || in_array($rows[$f]['type'], ['IMG', 'VIDEO'], true)) continue;
    if ($rows[$f]['kind'] === 'proposal' && !cx_suggest_ref($rows[$f])) continue;   // CX5: only the client's own proposal (the one in the proposal folder), never a consultant's fee proposal
    if (!in_array($f, $out['extras'], true) && count($out['extras']) < 12) $out['extras'][] = $f;
  }
  // CX5: the client's proposal is always the last exhibit, so it is last in the order of precedence whatever was added after it
  $out['extras'] = array_merge(array_values(array_filter($out['extras'], fn($f) => $rows[$f]['kind'] !== 'proposal')), array_values(array_filter($out['extras'], fn($f) => $rows[$f]['kind'] === 'proposal')));
  if (cx_shell_slot($cfg)) $out['shell'] = cx_shell_clean($rec['shell'] ?? null, $job);   // CX3
  if (function_exists('cx5_terms') && isset($rec['access'])) $out['access'] = cx5_access($rec);   // CX5: kept only once saved with CX5, so an older version prints as it did
  if (function_exists('cx5_terms') && isset($rec['timing'])) $out['timing'] = cx5_timing($rec);
  $used = array_merge(array_values(array_filter($out['picks'], 'is_string')), $out['extras']);
  foreach ((array)($rec['refs'] ?? []) as $f) {
    $f = (string)$f;
    if (isset($rows[$f]) && !in_array($f, $used, true) && !in_array($f, $out['refs'], true)) $out['refs'][] = $f;
  }
  return $out;
}

/* Read the step off the form: the component keeps the hidden cx_payload field current. */
function cx_collect(&$out, $cid = ''){
  if (isset($_POST['cx6_r18'])) $out['DRAW_R18'] = ((string)$_POST['cx6_r18'] === '1') ? '1' : '0';   // CX6: draws in multiples of 18 (step 4)
  if (!isset($_POST['cx_payload'])) return;
  $p = json_decode((string)$_POST['cx_payload'], true);
  if (!is_array($p)) return;
  $rec = ['v' => 1, 'cid' => (string)$cid, 'picks' => [], 'extras' => [], 'refs' => []];
  foreach ((array)($p['exhibits'] ?? []) as $e) {
    $slot = (string)($e['slot'] ?? '');
    if ($slot === 'added') { if (!empty($e['file_id'])) $rec['extras'][] = (string)$e['file_id']; continue; }
    if (isset($e['file_id'])) $rec['picks'][$slot] = (string)$e['file_id'];
    elseif (!empty($e['left_out'])) $rec['picks'][$slot] = 'none';
  }
  foreach ((array)($p['undecided'] ?? []) as $k) $rec['picks'][(string)$k] = null;
  foreach ((array)($p['refs'] ?? []) as $f) $rec['refs'][] = (string)$f;
  if (!empty($p['eqpdf'])) $rec['picks'][(string)$p['eqpdf']] = '__pdf';
  if (!empty($p['eqmode'])) $rec['picks'][(string)$p['eqmode']] = '__quote';   // Exhibit F built from the signed quote
  if (is_array($p['eq'] ?? null)) {   // the quote list, kept whichever way F is going
    $rec['eq'] = ['lines' => array_values(array_map('strval', (array)($p['eq']['lines'] ?? []))), 'words' => (object)array_map('strval', (array)($p['eq']['words'] ?? [])), 'names' => (object)array_map('strval', (array)($p['eq']['names'] ?? [])), 'sub' => empty($p['eq']['sub']) ? 0 : 1, 'ok' => empty($p['eq']['ok']) ? 0 : 1];
  }
  if (is_array($p['shell'] ?? null)) $rec['shell'] = ['line' => (string)($p['shell']['line'] ?? ''), 'model' => (string)($p['shell']['model'] ?? ''), 'lead' => (string)($p['shell']['lead'] ?? ''), 'edited' => empty($p['shell']['edited']) ? 0 : 1];   // CX3: Exhibit B
  if (function_exists('cx5_access') && is_array($p['access'] ?? null)) $rec['access'] = cx5_access(['access' => $p['access']]);   // CX5: the driveway (D2)
  if (function_exists('cx5_timing') && is_array($p['timing'] ?? null)) $rec['timing'] = cx5_timing(['timing' => $p['timing']]);   // CX5: the timing (T2)
  $out['CX'] = json_encode($rec, JSON_UNESCAPED_SLASHES);
  $out['EXHIBITS'] = '[]';   // the old picker is gone; CX is the record now
}

/* Make sure a contract's values carry a CX record (the defaults until it is saved). */
function cx_ensure($job, $cid, $vals){
  if (function_exists('cx6_r18_default') && !in_array((string)($vals['DRAW_R18'] ?? ''), ['0', '1'], true)) $vals['DRAW_R18'] = cx6_r18_default($job);   // CX6: on when the signed quote was rounded to 18
  if (cx_record($vals)) return $vals;
  $vals['CX'] = json_encode(cx_defaults($job, $cid, $vals), JSON_UNESCAPED_SLASHES);
  return $vals;
}

/* ------------------------------------------------------------------ the quote (slot C) */
function cx_quote($job, $vals){
  $q = $job['quote'] ?? null;
  $signed = is_array($q) && ($q['status'] ?? '') === 'approved' && !empty($q['approval']);
  $qt = $signed ? (float)($q['approval']['total'] ?? 0) : 0.0;
  $extras = function_exists('ce_rows') ? ce_rows($vals) : [];
  $add = 0.0; foreach ($extras as $e) $add += (float)($e['price'] ?? 0);
  $fix = function_exists('cx6_fix_sum') ? cx6_fix_sum($vals) : 0.0;   // CX6: corrections to the signed quote
  return ['signed' => $signed, 'quote' => $qt, 'extras' => $extras, 'added' => $add, 'fixed' => $fix, 'price' => $qt + $add + $fix,
          'date' => $signed ? (string)($q['approval']['date'] ?? '') : '', 'name' => $signed ? (string)($q['approval']['name'] ?? '') : '',
          'no_quote' => (($vals['NO_QUOTE'] ?? '') === '1')];
}
function cx_money($n){ return '$' . number_format((float)$n, ((float)$n == floor((float)$n)) ? 0 : 2); }

/* ------------------------------------------------------------------ the exhibits, lettered */
function cx_exhibit_list($job, $cid, $vals, $rec = null){
  $cfg = cx_slots($cid); $rows = cx_files($job); $rec = $rec ?: cx_current($job, $cid, $vals);
  $qq = cx_quote($job, $vals);
  $out = [];
  foreach ($cfg['slots'] as $s) {
    if (!empty($s['fixed'])) { $out[] = ['letter' => $s['letter'], 'slot' => $s['key'], 'name' => $s['name'], 'fixed' => true]; continue; }
    if (!empty($s['generated'])) { if ($qq['signed']) $out[] = ['letter' => $s['letter'], 'slot' => $s['key'], 'name' => $s['name'], 'generated' => 'quote']; continue; }
    $v = $rec['picks'][$s['key']] ?? null;
    if ($v === '__quote') { if (!empty($rec['eq']['lines'])) $out[] = ['letter' => $s['letter'], 'slot' => $s['key'], 'name' => $s['label'], 'generated' => 'equipment']; continue; }
    if (is_string($v) && isset($rows[$v])) $out[] = ['letter' => $s['letter'], 'slot' => $s['key'], 'name' => $s['label'], 'file_id' => $v];
  }
  $next = cx_next_letters($cfg); $n = 0;
  foreach ($rec['extras'] as $f) {
    if (!isset($rows[$f])) continue;
    $out[] = ['letter' => $cfg['letters'] ? ($next[$n] ?? '') : (string)($n + 1), 'slot' => 'added', 'name' => cx_extra_name($rows[$f]['kind']), 'file_id' => $f];
    $n++;
  }
  return $out;
}

/* ------------------------------------------------------------------ checks
   Blocks stop Generate. Warnings show but do not stop it. Mirrored in cx_step.js. */
function cx_checks($job, $cid, $vals, $rec = null){
  $cfg = cx_slots($cid); $rows = cx_files($job); $rec = $rec ?: cx_current($job, $cid, $vals);
  $qq = cx_quote($job, $vals); $out = [];
  $setName = cx_set_name($job);
  $add = function($level, $title, $sub = '') use (&$out){ $out[] = ['level' => $level, 'title' => $title, 'sub' => $sub]; };
  $outside = function($s, $f) use ($add, $setName){ $add('block', 'Exhibit ' . $s['letter'] . ' is not in ' . $setName, 'The ' . $setName . ' folder holds this job\'s ' . strtolower($s['label']) . '. Pick the set in it, or move ' . $f['title'] . ' into it.'); };
  $fixed = array_values(array_filter($cfg['slots'], fn($s) => !empty($s['fixed'])));
  if ($fixed) $add('ok', implode(' and ', array_map(fn($s) => $s['letter'], $fixed)) . ' are printed in the agreement', implode(', ', array_map(fn($s) => $s['label'], $fixed)));
  if ($shs = cx_shell_slot($cfg)) {   // CX3: Exhibit B, the product schedule
    $sh = cx_shell_clean($rec['shell'] ?? null, $job); $qs = cx_shell_quote($job);
    if ($sh['line'] === '') $add('block', 'Exhibit ' . $shs['letter'] . ' needs the pool type', 'Pick Plungie or Little Pool Co in Exhibit ' . $shs['letter'] . '.');
    elseif ($sh['model'] === '') $add('block', 'Exhibit ' . $shs['letter'] . ' needs the shell model', 'Type the pool model in Exhibit ' . $shs['letter'] . '.');
    elseif ($sh['edited'] && $qs['model'] !== '' && ($sh['model'] !== $qs['model'] || ($qs['line'] !== '' && $sh['line'] !== $qs['line']))) $add('warn', 'Exhibit ' . $shs['letter'] . ' is not the pool on the quote', 'The signed quote says ' . ($qs['line'] !== '' ? cx_shell_line_name($qs['line']) . ', ' : '') . $qs['model'] . '. Exhibit ' . $shs['letter'] . ' says ' . cx_shell_line_name($sh['line']) . ', ' . $sh['model'] . '.');
    else { $t5 = function_exists('cx5_terms') ? cx5_terms($rec) : null; $add('ok', 'Exhibit ' . $shs['letter'] . ': ' . $sh['model'], cx_shell_line_name($sh['line']) . ' · lead time ' . ($sh['lead'] !== '' ? $sh['lead'] : (($t5 && cx5_dated($t5)) ? cx5_t2_lead_short($t5) : 'as Contractor confirms before ordering'))); }   // CX5: with a planned start, the lead time follows it
  }
  foreach ($cfg['slots'] as $s) {
    if (!empty($s['fixed'])) continue;
    if (!empty($s['generated'])) {
      if ($qq['signed']) $add('ok', $s['label'] . ' from the signed quote', cx_money($qq['price']) . (($qq['added'] > 0 || $qq['fixed'] != 0) ? ' (quote ' . cx_money($qq['quote']) . ($qq['fixed'] != 0 ? ', corrections ' . ($qq['fixed'] < 0 ? '-' : '+') . cx_money(abs($qq['fixed'])) : '') . ($qq['added'] > 0 ? ', ' . cx_money($qq['added']) . ' added' : '') . ')' : ''));   // CX6: and the corrections
      elseif ($qq['no_quote']) $add('block', 'No signed quote for Exhibit ' . $s['letter'], 'This agreement defines the Work by the quote. Untick "no portal quote" and get the quote signed.');
      else $add('block', 'The quote is not signed', 'Exhibit ' . $s['letter'] . ' is built from the signed quote.');
      continue;
    }
    $v = $rec['picks'][$s['key']] ?? null;
    if (is_string($v) && strpos($v, '__missing:') === 0) { $add('block', 'Exhibit ' . $s['letter'] . ' file was deleted', 'Pick ' . strtolower($s['label']) . ' again.'); continue; }
    $f = (is_string($v) && isset($rows[$v])) ? $rows[$v] : null;
    if ($v === '__quote') {
      $n = count((array)($rec['eq']['lines'] ?? []));
      if ($n === 0) $add('block', 'Exhibit ' . $s['letter'] . ' has nothing ticked', 'Tick the equipment from the signed quote, or leave Exhibit ' . $s['letter'] . ' out.');
      elseif (empty($rec['eq']['ok'])) $add('warn', 'Check the equipment list', $n . ' line' . ($n === 1 ? '' : 's') . ' pre-ticked from the signed quote. Open Exhibit ' . $s['letter'] . ' and press These are right.');
      else $add('ok', $s['label'] . ' from the signed quote', $n . ' item' . ($n === 1 ? '' : 's') . ', no prices');
      continue;
    }
    if (!empty($s['optional'])) {
      if ($v === null || $v === '__pdf') $add('warn', $s['label'] . ' not decided', 'Upload it or leave it out.');
      elseif ($v === 'none') $add('warn', 'No ' . strtolower($s['label']), 'The equipment will not be listed in the agreement.');
      elseif ($f && $f['empty']) $add('block', 'Exhibit ' . $s['letter'] . ' is an empty file', 'Upload it again.');
      elseif ($f && $f['pinned'] && !$f['in_set']) $outside($s, $f);
      elseif ($f) $add('ok', $s['label'] . ' attached', $f['title']);
      continue;
    }
    $pinned = false; foreach ($rows as $r0) if ($r0['kind'] === $s['kind'] && $r0['in_set']) $pinned = true;
    if (!$f) { $add('block', 'Exhibit ' . $s['letter'] . ' has no ' . strtolower($s['label']), $pinned ? 'Put the ' . strtolower($s['label']) . ' in the ' . $setName . ' folder, or upload them here.' : 'The agreement defines the work by these drawings.'); continue; }
    if ($f['empty']) { $add('block', 'Exhibit ' . $s['letter'] . ' is an empty file', 'It is 0 bytes. Pick another or upload it again.'); continue; }
    if ($f['pinned'] && !$f['in_set']) { $outside($s, $f); continue; }
    if ($f['older']) {
      $n = $rows[$f['newer']] ?? null;
      if ($n && $f['in_set'] && !$n['in_set']) { $add('block', 'Exhibit ' . $s['letter'] . ' is an older set', 'It is replaced by ' . $n['title'] . ', in ' . $n['folder'] . '. Move that into the ' . $setName . ' folder and pick it.'); continue; }
      $add('block', 'Exhibit ' . $s['letter'] . ' is an older set', $n ? 'Use ' . $n['title'] . ', issued ' . cx_nice_date($n['issued']) . '.' . ($n['note'] !== '' ? ' ' . rtrim($n['note'], '.') . '.' : '') : 'A newer set exists.');
      continue;
    }
    if ($f['in_set']) {
      $add('ok', $s['label'] . ' from ' . $setName, $f['title']);
      $n = $rows[$f['newer_out']] ?? null;
      if ($n) $add('warn', 'Newer ' . strtolower($s['label']) . ' outside the folder', $n['title'] . ', issued ' . cx_nice_date($n['issued']) . ', in ' . $n['folder'] . '. The agreement uses the set in ' . $setName . '.');
      continue;
    }
    $add('ok', $s['label'] . ' are the latest' . ($f['sealed_by'] !== '' ? ' sealed' : '') . ' set', $f['title']);
  }
  $cad = false;
  foreach (array_merge($rec['refs'], $rec['extras']) as $id) if (isset($rows[$id]) && $rows[$id]['type'] === 'DWG') $cad = true;
  if ($cad) $add('warn', 'A CAD file is shared', 'The client probably cannot open a DWG. Share the PDF.');
  foreach ($rec['extras'] as $id) if (isset($rows[$id]) && $rows[$id]['pinned'] && !$rows[$id]['in_set']) $add('block', $rows[$id]['title'] . ' is not in ' . $setName, 'Move it into the ' . $setName . ' folder, or remove it from the exhibits.');
  foreach ($rec['extras'] as $id) if (isset($rows[$id]) && $rows[$id]['older']) $add('warn', $rows[$id]['title'] . ' is an older file', 'A newer one of its kind is in Documents.');
  // CX5 (P1): the client's proposal is either an exhibit, below everything else, or for reference only
  $next = cx_next_letters($cfg); $ni = 0;
  foreach ($rec['extras'] as $id) { if (!isset($rows[$id])) continue; $lt = $cfg['letters'] ? ($next[$ni] ?? '') : (string)($ni + 1); $ni++; if ($rows[$id]['kind'] === 'proposal') $add('ok', 'Exhibit ' . $lt . ': the building proposal is part of the agreement', 'Where it differs from the agreement or the other exhibits, they win (Section 3).'); }
  foreach ($rec['refs'] as $id) if (isset($rows[$id]) && $rows[$id]['kind'] === 'proposal') { $add('ok', 'Proposal shared for reference only', 'Not part of the agreement. To make it part, add it as an exhibit.'); break; }
  if (function_exists('cx5_checks')) foreach (cx5_checks($cid, $rec, $vals, $job) as $c) $out[] = $c;   // CX5: the driveway and the timing
  if (function_exists('cx6_checks')) foreach (cx6_checks($cid, $vals, $job) as $c) $out[] = $c;   // CX6: corrections to the quote, draws in 18s
  return $out;
}
function cx_blocks($job, $cid, $vals){
  $out = [];
  foreach (cx_checks($job, $cid, $vals) as $c) if ($c['level'] === 'block' && $c['title'] !== 'The quote is not signed') $out[] = $c['title'] . '. ' . $c['sub'];
  return $out;
}
// contract_validate() appends these. The unsigned quote is already its own error there.
function cx_validate($id, $vals, $job){
  if (!$job) return [];
  $cfg = cx_slots($id);
  if (!cx_record($vals)) return $cfg['slots'] ? ['Step 5 (Contract documents) did not come through with the form. Reload the page and generate again.'] : [];
  $errs = cx_blocks($job, $id, $vals);
  if (!empty($cfg['consists_old']) && function_exists('contract_load')) {
    $doc = contract_load($id); $txt = '';
    foreach (($doc['blocks'] ?? []) as $b) $txt .= "\n" . (string)($b['text'] ?? '');
    if (strpos($txt, $cfg['consists_old']) === false || strpos($txt, $cfg['order_old']) === false)
      $errs[] = 'The wording of Section 3 in the agreement template has changed, so the exhibit list cannot be written into it. Ask Claude to update cx_lib.php before generating.';
  }
  return $errs;
}

/* ------------------------------------------------------------------ resolve, freeze, print
   CX_ROWS (JSON on vals) is what the printed agreement and the client page read:
   [{letter, slot, name, file, title, issued, sealed_by, sha256, ext, frozen}] for file exhibits,
   [{letter, slot, name, fixed|generated}] for the rest. */
function cx_resolve($job, $vals, $cid = null){
  if ($cid === null) $cid = (string)(cx_record($vals)['cid'] ?? '');
  $rec = cx_current($job, $cid, $vals);
  $rows = cx_files($job);
  $list = [];
  $eqL = null;
  foreach (cx_exhibit_list($job, $cid, $vals, $rec) as $e) {
    if (($e['generated'] ?? '') === 'equipment') {
      $eqL = $eqL ?? cx_eq_lines($job, $vals);
      $q = $job['quote']['approval'] ?? [];
      $e += ['lines' => cx_eq_print($eqL, $rec['eq'] ?? []), 'sub' => !empty($rec['eq']['sub']), 'quote_date' => (string)($q['date'] ?? '')];
    }
    if (!empty($e['file_id']) && isset($rows[$e['file_id']])) {
      $r = $rows[$e['file_id']];
      $path = cx_file_path($job, $r);
      $sha = $r['sha256'] !== '' ? $r['sha256'] : (($path && is_file($path)) ? hash_file('sha256', $path) : '');
      $e += ['file' => $r['id'], 'title' => $r['title'], 'issued' => $r['issued'], 'issued_src' => $r['issued_src'], 'sealed_by' => $r['sealed_by'], 'sha256' => $sha,
             'ext' => strtolower(pathinfo($r['id'], PATHINFO_EXTENSION)), 'kind' => $r['kind']];
      unset($e['file_id']);
    }
    $list[] = $e;
  }
  $refs = [];
  foreach ($rec['refs'] as $f) if (isset($rows[$f])) $refs[] = ['file' => $f, 'title' => $rows[$f]['title'], 'kind' => $rows[$f]['kind'], 'issued' => $rows[$f]['issued']];
  $vals['CX_ROWS'] = json_encode(['cid' => $cid, 'letters' => cx_slots($cid)['letters'], 'exhibits' => $list, 'refs' => $refs], JSON_UNESCAPED_SLASHES);
  $vals['CX'] = json_encode($rec, JSON_UNESCAPED_SLASHES);
  $vals['EXHIBITS'] = '[]';
  if (function_exists('cx5_scope_snapshot')) {   // CX5: the signed quote, line by line, kept with the version for Exhibit C
    $sc = cx5_scope_snapshot($job, $vals, $cid);
    if ($sc) $vals['CX_SCOPE'] = json_encode($sc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); else unset($vals['CX_SCOPE']);
  }
  if (defined('CX6_WORDING')) $vals['CX6_W'] = CX6_WORDING;   // CX6: draws in 18s, corrections, the price as a receipt
  return $vals;
}
function cx_file_path($job, $r){
  $sec = $job['sections'][$r['si']] ?? null;
  if (!$sec || !function_exists('sec_files_dir')) return '';
  return sec_files_dir($job['slug'], $sec) . '/' . $r['id'];
}
function cx_frozen_dir($slug){ return (defined('PORTAL_PRIVATE_DIR') ? PORTAL_PRIVATE_DIR : __DIR__ . '/../../wallaby-portal-private') . '/' . $slug . '/cx-frozen'; }

/* At Generate: copy every exhibit file into the frozen store outside the web root, named by its
   own fingerprint, and record the fingerprint of the copy. Returns '' or an error. */
function cx_freeze(&$job, $cid, &$vals){
  $vals = cx_resolve($job, $vals, $cid);
  $data = json_decode((string)$vals['CX_ROWS'], true);
  $dir = cx_frozen_dir($job['slug']);
  if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return 'Could not open the frozen-copy folder for this job.';
  $rows = cx_files($job);
  foreach ($data['exhibits'] as &$e) {
    if (empty($e['file'])) continue;
    $r = $rows[$e['file']] ?? null; $src = $r ? cx_file_path($job, $r) : '';
    if (!$src || !is_file($src)) return 'The file for Exhibit ' . $e['letter'] . ' is missing from Documents.';
    if (filesize($src) === 0) return 'The file for Exhibit ' . $e['letter'] . ' is empty.';
    $sha = hash_file('sha256', $src);
    $dst = $dir . '/' . $sha . ($e['ext'] !== '' ? '.' . $e['ext'] : '');
    if (!is_file($dst)) {
      $tmp = $dst . '.' . bin2hex(random_bytes(3)) . '.tmp';
      if (!@copy($src, $tmp) || hash_file('sha256', $tmp) !== $sha) { @unlink($tmp); return 'Could not keep a copy of the file for Exhibit ' . $e['letter'] . '.'; }
      @chmod($tmp, 0600); @rename($tmp, $dst);
    }
    $e['sha256'] = $sha; $e['frozen'] = basename($dst); $e['bytes'] = filesize($dst);
  }
  unset($e);
  $data['frozen_at'] = time();
  $vals['CX_ROWS'] = json_encode($data, JSON_UNESCAPED_SLASHES);
  if (($fp = cx_tpl_fp($cid)) !== '') $vals['CX_TPL'] = $fp;   // CX3: the wording this version was made from
  if (defined('CX5_WORDING') && !empty($vals['CX_SCOPE'])) $vals['CX5_W'] = CX5_WORDING;   // CX5: and the wording cx_terms.php wrote into it
  return '';
}

/* The two Section 3 sentences, written from the exhibits. Added to contract_render()'s swaps. */
function cx_swaps($def, $vals){
  $data = json_decode((string)($vals['CX_ROWS'] ?? ''), true);
  $cid = (string)($def['id'] ?? ($data['cid'] ?? ''));
  $cfg = cx_slots($cid);
  if (!is_array($data) || empty($cfg['consists_old']) || empty($data['exhibits'])) return [];
  $by = []; foreach ($data['exhibits'] as $e) $by[$e['slot'] === 'added' ? 'added:' . $e['letter'] : $e['slot']] = $e;
  $names = [];
  foreach ($data['exhibits'] as $e) $names[] = 'Exhibit ' . $e['letter'] . ' (' . $e['name'] . ')';
  $consists = 'This Agreement consists of this document, ' . implode(', ', $names) . ', and any Change Order.';
  $dw = []; foreach (['civil', 'land'] as $k) if (isset($by[$k])) $dw[] = 'Exhibit ' . $by[$k]['letter'];
  if (count($dw) === 2) $consists .= ' Exhibits ' . substr($dw[0], 8) . ' and ' . substr($dw[1], 8) . ' together are the permitted drawings referred to in this Agreement.';
  elseif (count($dw) === 1) $consists .= ' ' . $dw[0] . ' contains the permitted drawings referred to in this Agreement.';
  foreach ($data['exhibits'] as $e) if (($e['slot'] ?? '') === 'added' && ($e['kind'] ?? '') === 'proposal')   // CX5 (P1): only versions with the proposal as an exhibit
    $consists .= ' Exhibit ' . $e['letter'] . ' describes how the Work is carried out. It adds nothing to the Work that Exhibit C does not include and does not change the contract price: an option or extra it offers is part of the Work only if Exhibit C lists it.';
  // the template must still say exactly what this replaces, or the agreement would contradict its own schedule
  if (function_exists('contract_load')) {
    $doc = contract_load($cid); $txt = '';
    foreach (($doc['blocks'] ?? []) as $b) $txt .= "\n" . (string)($b['text'] ?? '');
    if (strpos($txt, $cfg['consists_old']) === false || strpos($txt, $cfg['order_old']) === false) return false;
  }
  $order = ['a signed Change Order, the latest first', 'this Agreement'];
  foreach ($cfg['order'] as $k) {
    if ($k === 'added') { foreach ($data['exhibits'] as $e) if ($e['slot'] === 'added') $order[] = 'Exhibit ' . $e['letter']; continue; }
    if (isset($by[$k])) $order[] = 'Exhibit ' . $by[$k]['letter'];
  }
  if (!empty($cfg['order_tail'])) $order[] = $cfg['order_tail'];
  $s = 'If they conflict, they are read in this order, the earlier prevailing over the later: ' . implode('; ', $order) . '.';
  if (isset($by['civil'], $by['land'])) $s .= ' Where the civil drawings and the landscape drawings differ on a physical element, the civil drawings govern location and level, and the landscape drawings govern finish and species.';
  if (!empty($cfg['statutory']) && isset($by[$cfg['statutory']])) $s .= ' Exhibit ' . $by[$cfg['statutory']]['letter'] . ' is a statutory notice and is not affected by this order of precedence.';
  return [$cfg['consists_old'] => $consists, $cfg['order_old'] => $s];
}
// Short form for the packet panel.
function cx_order_short($cid, $exhibits){
  $cfg = cx_slots($cid); $by = []; foreach ($exhibits as $e) $by[$e['slot'] === 'added' ? 'added:' . $e['letter'] : $e['slot']] = $e;
  $l = [];
  foreach ($cfg['order'] as $k) {
    if ($k === 'added') { foreach ($exhibits as $e) if ($e['slot'] === 'added') $l[] = $e['letter']; continue; }
    if (isset($by[$k])) $l[] = $by[$k]['letter'];
  }
  return $l;
}

/* The printed schedule of exhibits, in place of the old "Attached Documents" table. */
function cx_docs_block($def, $vals){
  $data = json_decode((string)($vals['CX_ROWS'] ?? ''), true);
  if (!is_array($data)) return null;
  $h = function($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
  $files = array_values(array_filter($data['exhibits'], fn($e) => !empty($e['file'])));
  if (empty($data['letters'])) {
    if (!$files) return '';
    $o = '<h2 class="cx-exhibit">Attached Documents</h2>' . "\n"
       . '<p class="cx-p cx-i">The documents scheduled below form part of this Agreement, at the issue date stated, identified by file fingerprint. Each is a separate file, not reproduced in this document, and each is available on Owner’s project page.</p>' . "\n";
    $o .= "<table class=\"cx-t\"><colgroup><col style=\"width:7%\"><col style=\"width:20%\"><col style=\"width:41%\"><col style=\"width:16%\"><col style=\"width:16%\"></colgroup>\n";
    $o .= '<tr><td class="cx-shade cx-b">#</td><td class="cx-shade cx-b">What it is</td><td class="cx-shade cx-b">Document</td><td class="cx-shade cx-b">Issued</td><td class="cx-shade cx-b">Fingerprint</td></tr>' . "\n";
    foreach ($files as $e) $o .= '<tr><td>' . $h($e['letter']) . '</td><td>' . $h($e['name']) . '</td><td>' . $h($e['title']) . ($e['sealed_by'] !== '' ? '. Sealed by ' . $h($e['sealed_by']) : '') . '</td><td>' . $h(cx_issued_text($e)) . '</td><td style="font-family:ui-monospace,monospace">' . $h(substr((string)$e['sha256'], 0, 8)) . '</td></tr>' . "\n";
    return $o . "</table>\n";
  }
  $eqh = '';
  foreach ($data['exhibits'] as $e) {
    if (($e['generated'] ?? '') !== 'equipment' || empty($e['lines'])) continue;
    $qd = !empty($e['quote_date']) && strtotime((string)$e['quote_date']) ? ' on ' . date('j F Y', strtotime((string)$e['quote_date'])) : '';
    $added = false; foreach ($e['lines'] as $l) if (($l['src'] ?? '') === 'extra') $added = true;
    $eqh .= '<h2 class="cx-exhibit">Exhibit ' . $h($e['letter']) . '. Equipment Schedule</h2>' . "\n"
          . '<p class="cx-p cx-i">The equipment included in the Work, from the proposal Owner approved on the portal' . $qd . ($added ? ' and the lines added to it after it was approved' : '') . '. Each item is described by what it is and what it does. Prices are in the Installation Proposal, not here.</p>' . "\n"
          . "<table class=\"cx-t\"><colgroup><col style=\"width:9%\"><col style=\"width:91%\"></colgroup>\n";
    $i = 0;
    foreach ($e['lines'] as $l) { $i++; $eqh .= '<tr><td class="cx-b">' . $h($e['letter'] . $i) . '</td><td><span class="cx-b">' . $h($l['label']) . '</span>' . (trim((string)$l['text']) !== '' ? '<br>' . $h($l['text']) : '') . '</td></tr>' . "\n"; }
    $eqh .= "</table>\n";
    if (!empty($e['sub'])) $eqh .= '<p class="cx-p"><span class="cx-b">Substitutions.</span> Where an item is discontinued or unavailable when it is ordered, Contractor may install an item of equal or better function and quality, and will tell Owner before it is installed.</p>' . "\n";
  }
  $o = $eqh . '<h2 class="cx-exhibit">Schedule of Exhibits</h2>' . "\n"
     . '<p class="cx-p cx-i">These are the Exhibits listed in Section 3. Those marked as printed are part of this document. Each of the others is a separate file, not reproduced here, identified by its issue date and by its fingerprint, a code computed from the exact file: any change to the file changes the code. Each file is on Owner’s project page under “Part of your agreement”.</p>' . "\n";
  $o .= "<table class=\"cx-t\"><colgroup><col style=\"width:9%\"><col style=\"width:21%\"><col style=\"width:40%\"><col style=\"width:16%\"><col style=\"width:14%\"></colgroup>\n";
  $o .= '<tr><td class="cx-shade cx-b">Exhibit</td><td class="cx-shade cx-b">What it is</td><td class="cx-shade cx-b">Document</td><td class="cx-shade cx-b">Issued</td><td class="cx-shade cx-b">Fingerprint</td></tr>' . "\n";
  foreach ($data['exhibits'] as $e) {
    if (!empty($e['file'])) $o .= '<tr><td>' . $h($e['letter']) . '</td><td>' . $h($e['name']) . '</td><td>' . $h($e['title']) . ($e['sealed_by'] !== '' ? '. Sealed by ' . $h($e['sealed_by']) : '') . '</td><td>' . $h(cx_issued_text($e)) . '</td><td style="font-family:ui-monospace,monospace">' . $h(substr((string)$e['sha256'], 0, 8)) . '</td></tr>' . "\n";
    else $o .= '<tr><td>' . $h($e['letter']) . '</td><td>' . $h($e['name']) . '</td><td colspan="3">Printed in this Agreement' . (!empty($e['generated']) ? ', from the proposal Owner approved on the portal' : '') . '</td></tr>' . "\n";
  }
  return $o . "</table>\n";
}

/* ------------------------------------------------------------------ the step on the Contracts tab */
function cx_thumb_url($slug, $r){ return 'cx_api.php?a=thumb&j=' . rawurlencode($slug) . '&f=' . rawurlencode($r['id']) . ($r['thumb'] !== '' ? '&t=' . substr(md5($r['thumb']), 0, 6) : ''); }
function cx_meta($r){
  $p = [];
  if ($r['rev'] !== '') $p[] = $r['rev'];
  $p[] = 'Uploaded ' . cx_nice_date($r['uploaded']) . ($r['by'] !== '' ? ' by ' . $r['by'] : '');
  $p[] = $r['folder'];
  return implode(' · ', $p);
}
// The issue date as printed: a title-block date, or plainly the upload date when nobody has set one.
function cx_issued_text($e, $long = true){
  $d = cx_nice_date((string)($e['issued'] ?? ''), $long);
  if ($d === '') return '';
  return (($e['issued_src'] ?? 'set') === 'upload') ? $d . ' (upload date)' : $d;
}
function cx_data($job, $cid, $vals){
  $cfg = cx_slots($cid); $rows = cx_files($job); $qq = cx_quote($job, $vals);
  $rec = cx_current($job, $cid, $vals);
  $files = [];
  foreach ($rows as $r) {
    $files[] = [
      'id' => $r['id'], 'title' => $r['title'], 'kind' => $r['kind'], 'kindLabel' => cx_kinds()[$r['kind']] ?? 'Other', 'kindGuessed' => !$r['kind_set'],
      'type' => $r['type'], 'issued' => $r['issued'], 'issuedLabel' => cx_nice_date($r['issued']), 'issuedGuessed' => !$r['issued_set'], 'issuedSrc' => $r['issued_src'],
      'meta' => cx_meta($r), 'sealedBy' => $r['sealed_by'] ?: null, 'note' => $r['note'] ?: null,
      'older' => $r['older'], 'olderWhy' => $r['older_why'], 'newer' => $r['newer'] ?: null, 'empty' => $r['empty'],
      'url' => function_exists('sec_file_url') ? sec_file_url($job['slug'], $job['sections'][$r['si']], $r['id']) : '',
      'thumb' => $r['type'] === 'PDF' ? cx_thumb_url($job['slug'], $r) : ($r['img_thumb'] !== '' && function_exists('sec_file_url') ? sec_file_url($job['slug'], $job['sections'][$r['si']], $r['img_thumb']) : null),
      'folder' => $r['folder'], 'size' => $r['size'], 'suggest' => (bool)cx_suggest_ref($r),
      'inSet' => $r['in_set'], 'pinned' => $r['pinned'], 'newerOut' => $r['newer_out'] ?: null,
    ];
  }
  $released = null;
  $rel = $job['contracts'][$cid]['released'] ?? null;
  if ($rel) foreach (($job['contracts'][$cid]['versions'] ?? []) as $v) if ((int)$v['v'] === (int)$rel['v']) {
    $d = json_decode((string)($v['vals']['CX_ROWS'] ?? ''), true);
    $released = ['v' => (int)$rel['v'], 'exhibits' => is_array($d) ? $d['exhibits'] : []];
  }
  $slots = [];
  foreach ($cfg['slots'] as $s) $slots[] = $s;
  $def = function_exists('contract_get') ? contract_get($cid) : null;
  return [
    'job' => ['slug' => $job['slug'], 'name' => (string)($job['name'] ?? '')],
    'contract' => ['id' => $cid, 'title' => (string)($def['title'] ?? ''), 'stage' => str_pad((string)($def['stage'] ?? ''), 2, '0', STR_PAD_LEFT)],
    'letters' => (bool)$cfg['letters'], 'order' => $cfg['order'], 'nextLetters' => cx_next_letters($cfg),
    'quote' => ['signed' => $qq['signed'], 'price' => $qq['price'], 'quote' => $qq['quote'], 'added' => $qq['added'], 'fixed' => $qq['fixed'], 'date' => $qq['date'], 'noQuote' => $qq['no_quote']],   // CX6: fixed
    'slots' => $slots, 'files' => $files, 'set' => cx_set_folder($job),
    'saved' => $rec, 'kinds' => cx_kinds(), 'noExhibitKinds' => cx_no_exhibit_kinds(),
    'equip' => ['lines' => cx_eq_lines($job, $vals), 'date' => cx_nice_date(cx_ymd($qq['date']), true)],
    'shellQuote' => cx_shell_quote($job), 'shellLead' => cx_shell_lead_default(),
    'mysig' => function_exists('cx4_mysig_has') && cx4_mysig_has() ? cx4_datauri(cx4_mysig_path()) : '', 'mysigUrl' => 'cx_mysig.php', 'mysigOn' => function_exists('cx4_mysig_save') ? 1 : 0,   // CX4
    'released' => $released,
    'api' => 'cx_api.php', 'maxMb' => defined('PORTAL_MAX_UPLOAD_MB') ? PORTAL_MAX_UPLOAD_MB : 60,
    // CX5: the driveway and the timing for this job (only agreements with a product schedule: the pool install)
    'terms' => (function_exists('cx5_terms') && cx_shell_slot($cfg)) ? [
      'access' => cx5_access($rec), 'timing' => isset($rec['timing']) ? cx5_timing($rec) : ['start' => '', 'lead' => CX5_LEAD_DEFAULT],
      'restoreHint' => cx5_restore_hint(), 'leadDefault' => CX5_LEAD_DEFAULT, 'ack' => cx5_d2_ack(), 'tpl' => cx5_tpl_ok($cid),
      // the server-only checks on what Exhibit C will print (design and permitting in the quote; lines that do not add up)
      'quoteWarns' => array_values(array_map(fn($c) => [$c['title'], $c['sub']], array_filter(cx5_checks($cid, ['access' => ['mode' => 'owner'], 'timing' => ['start' => '']], $vals, $job), fn($c) => $c['level'] === 'warn'))),
      'cx6' => function_exists('cx6_checks') ? cx6_checks($cid, $vals, $job) : [],   // CX6: corrections and draws in 18s, as saved
    ] : null,
  ];
}
function cx_asset_v($f){ $p = __DIR__ . '/' . $f; return is_file($p) ? substr(md5_file($p), 0, 8) : CX_PACK; }

function cx_render_step($job, $cid, $def, $vals, $csrf){
  $data = cx_data($job, $cid, $vals);
  $ck = cx_checks($job, $cid, $vals);
  $n = 0; foreach ($ck as $c) if ($c['level'] !== 'ok') $n++;
  echo '<link rel="stylesheet" href="cx_step.css?v=' . cx_asset_v('cx_step.css') . '">';
  echo '<div class="cx-sechead" id="cx-sec5"><span class="cx-seclabel">5 &middot; Contract documents</span> <span class="cx-secsub">what the client signs against</span></div>';
  // A plain fallback for no-JS: what is attached, so the screen is never empty.
  echo '<div id="cx-root" class="cx" data-csrf="' . esc($csrf) . '"><noscript><p>Turn on JavaScript to choose the contract documents. ' . (int)$n . ' thing' . ($n === 1 ? '' : 's') . ' to decide.</p></noscript></div>';
  echo '<input type="hidden" name="cx_payload" id="cx-payload" value="' . esc(json_encode(['exhibits' => [], 'refs' => $data['saved']['refs']])) . '">';
  echo '<script>window.CX_DATA = ' . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>';
  echo '<script src="cx_step.js?v=' . cx_asset_v('cx_step.js') . '" defer></script>';
}

/* ------------------------------------------------------------------ Documents: the details form */
function cx_item_attached($job, $file){
  $out = [];
  foreach (($job['contracts'] ?? []) as $cid => $c) {
    $def = function_exists('contract_get') ? contract_get($cid) : null;
    foreach (($c['versions'] ?? []) as $v) {
      $d = json_decode((string)($v['vals']['CX_ROWS'] ?? ''), true);
      $hit = false;
      if (is_array($d)) foreach ($d['exhibits'] as $e) if (($e['file'] ?? '') === $file) $hit = true;
      foreach ((function_exists('contract_json_val') ? contract_json_val($v['vals'] ?? [], 'EXHIBITS') : []) as $e) if (($e['file'] ?? '') === $file) $hit = true;
      if ($hit) $out[] = 'Signature ' . str_pad((string)($def['stage'] ?? ''), 2, '0', STR_PAD_LEFT) . ', ' . ($def['title'] ?? $cid) . ' v' . (int)$v['v'];
    }
  }
  return $out;
}
function cx_item_form($job, $sec, $i, $it, $csrf){
  if (function_exists('sec_is_internal') && sec_is_internal($sec)) return;
  $rows = cx_files($job); $file = (string)($it['file'] ?? '');
  if (!isset($rows[$file])) return;
  $r = $rows[$file];
  $same = array_values(array_filter($rows, fn($o) => $o['kind'] === $r['kind'] && $o['id'] !== $file));
  $att = cx_item_attached($job, $file);
  $u = function($s){ return esc($s); };
  echo '<form method="post" class="cx-item" style="margin-top:10px;padding-top:8px;border-top:1px solid #e0d8c8">';
  echo '<div class="cx-item-h" style="font-size:12px;font-weight:600;letter-spacing:.08em;text-transform:uppercase;color:#6b6f64;margin-bottom:6px">For contracts</div>';
  echo '<input type="hidden" name="act" value="item_cx"><input type="hidden" name="csrf" value="' . $u($csrf) . '"><input type="hidden" name="job" value="' . $u($job['slug']) . '"><input type="hidden" name="sec" value="' . $u($sec['id']) . '"><input type="hidden" name="i" value="' . (int)$i . '"><input type="hidden" name="file" value="' . $u($file) . '">';
  echo '<div style="display:grid;gap:8px;grid-template-columns:repeat(auto-fit,minmax(170px,1fr))">';
  echo '<label style="font-size:14px">What it is<select name="cx_kind" style="width:100%;min-height:44px">';
  foreach (cx_kinds() as $k => $l) echo '<option value="' . $u($k) . '"' . ($k === $r['kind'] ? ' selected' : '') . '>' . $u($l) . '</option>';
  echo '</select></label>';
  echo '<label style="font-size:14px">Issued (title block date)<input type="date" name="cx_issued" value="' . $u($r['issued']) . '" style="width:100%;min-height:44px"></label>';
  echo '<label style="font-size:14px">Sealed by<input type="text" name="cx_sealed_by" maxlength="80" value="' . $u($r['sealed_by']) . '" placeholder="e.g. Caleb L. Paul, PE" style="width:100%;min-height:44px"></label>';
  echo '<label style="font-size:14px">Note, one short line<input type="text" name="cx_note" maxlength="80" value="' . $u($r['note']) . '" placeholder="e.g. Has the BZA French drain" style="width:100%;min-height:44px"></label>';
  echo '<label style="font-size:14px">Replaced by<select name="cx_replaced_by" style="width:100%;min-height:44px"><option value=""' . ($r['replaced_by'] === '' ? ' selected' : '') . '>Work it out from the dates</option><option value="none"' . ($r['replaced_by'] === 'none' ? ' selected' : '') . '>Nothing, this is current</option>';
  foreach ($same as $o) echo '<option value="' . $u($o['id']) . '"' . ($r['replaced_by'] === $o['id'] ? ' selected' : '') . '>' . $u($o['title'] . ($o['issued'] ? ', ' . cx_nice_date($o['issued']) : '')) . '</option>';
  echo '</select></label></div>';
  $hint = [];
  if (!$r['kind_set']) $hint[] = 'What it is was guessed from the folder';
  if (!$r['issued_set']) $hint[] = $r['issued_src'] === 'name' ? 'the date from the file name' : 'the date is the upload date';
  if ($r['older'] && $r['older_why'] === 'dates' && isset($rows[$r['newer']])) $hint[] = 'shown as older than ' . $rows[$r['newer']]['title'];
  if ($hint) echo '<div class="muted" style="font-size:14px;margin-top:6px">' . $u(ucfirst(implode(', ', $hint))) . '. Save to confirm.</div>';
  if ($att) echo '<div style="font-size:14px;margin-top:6px;color:#7a5a25"><b>Attached to ' . $u(implode('; ', $att)) . '.</b> The agreement keeps its own copy, so deleting or replacing this file does not change what was signed against.</div>';
  echo '<div style="margin-top:8px"><button class="small">Save contract details</button></div></form>';
  if ($att) echo '<script>(function(f){var d=f&&f.closest("details");if(!d)return;var x=d.querySelector(\'input[name="act"][value="item_del"]\');if(x&&x.form&&!x.form.dataset.cx){x.form.dataset.cx=1;x.form.addEventListener("submit",function(e){if(!confirm(' . json_encode('Attached to ' . implode('; ', $att) . '. The agreement keeps its own copy. Delete it from Documents anyway?', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT) . '))e.preventDefault();});}})(document.currentScript&&document.currentScript.previousElementSibling);</script>';
}
function cx_item_save(&$job, $sec_i, $i){
  $it = $job['sections'][$sec_i]['items'][$i] ?? null;
  if (!$it || (string)($it['file'] ?? '') !== (string)($_POST['file'] ?? '')) return 'That file moved or changed. Refresh and try again.';
  $kinds = cx_kinds();
  $k = (string)($_POST['cx_kind'] ?? '');
  $cx = is_array($it['cx'] ?? null) ? $it['cx'] : [];
  if (isset($kinds[$k])) $cx['kind'] = $k;
  $d = cx_ymd($_POST['cx_issued'] ?? '');
  if ($d !== '') $cx['issued'] = $d; else unset($cx['issued']);
  $clip = function($s){ $s = trim(preg_replace('/\s+/u', ' ', (string)$s)); return function_exists('mb_substr') ? mb_substr($s, 0, 80) : substr($s, 0, 80); };
  $cx['sealed_by'] = $clip($_POST['cx_sealed_by'] ?? '');
  $cx['note'] = $clip($_POST['cx_note'] ?? '');
  $rb = (string)($_POST['cx_replaced_by'] ?? '');
  $rows = cx_files_raw($job);
  if ($rb === '' || $rb === 'none' || (isset($rows[$rb]) && $rb !== $it['file'])) $cx['replaced_by'] = $rb;
  foreach (['sealed_by', 'note', 'replaced_by'] as $f) if (($cx[$f] ?? '') === '') unset($cx[$f]);
  $job['sections'][$sec_i]['items'][$i]['cx'] = $cx;
  if (function_exists('log_activity')) log_activity($job, 'note', 'You set the contract details on ' . (($it['label'] ?? '') ?: $it['file']) . ' (' . ($kinds[$cx['kind'] ?? ''] ?? 'Other') . ')');
  return 'Contract details saved.';
}

/* ------------------------------------------------------------------ thumbnails
   A first-page image for a PDF, stored next to the file as cxthumb_<name>.jpg and recorded on
   the item. Made on the server when it can (pdftoppm, Ghostscript or Imagick); otherwise the
   owner's browser draws it with the portal's own PDF viewer and sends it back once. */
function cx_thumb_renderer(){
  static $r = null;
  if ($r !== null) return $r;
  $r = '';
  if (defined('CX_NO_SERVER_THUMBS')) return $r;
  $can = function_exists('exec') && !in_array('exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true);
  if ($can) {
    foreach (['pdftoppm' => 'pdftoppm -v', 'gs' => 'gs --version'] as $k => $probe) {
      $o = []; $c = 1; @exec($probe . ' 2>&1', $o, $c);
      if ($c === 0 || ($k === 'pdftoppm' && $o && stripos(implode(' ', $o), 'pdftoppm') !== false)) { $r = $k; return $r; }
    }
  }
  if (class_exists('Imagick')) $r = 'imagick';
  return $r;
}
function cx_thumb_make($pdf, $out){
  $how = cx_thumb_renderer();
  if ($how === '') return false;
  $tmp = $out . '.' . bin2hex(random_bytes(3));
  if ($how === 'pdftoppm') {
    @exec('pdftoppm -f 1 -l 1 -scale-to 640 -jpeg -jpegopt quality=80 ' . escapeshellarg($pdf) . ' ' . escapeshellarg($tmp) . ' 2>&1', $o, $c);
    $g = glob($tmp . '*.jpg'); if ($c !== 0 || !$g) return false;
    @rename($g[0], $out); foreach (glob($tmp . '*') as $x) @unlink($x);
  } elseif ($how === 'gs') {
    @exec('gs -q -dSAFER -dBATCH -dNOPAUSE -dFirstPage=1 -dLastPage=1 -sDEVICE=jpeg -dJPEGQ=80 -r40 -sOutputFile=' . escapeshellarg($tmp . '.jpg') . ' ' . escapeshellarg($pdf) . ' 2>&1', $o, $c);
    if ($c !== 0 || !is_file($tmp . '.jpg')) return false;
    @rename($tmp . '.jpg', $out);
  } else {
    try { $im = new Imagick(); $im->setResolution(40, 40); $im->readImage($pdf . '[0]'); $im->setImageFormat('jpeg'); $im->thumbnailImage(640, 0); $im->writeImage($out); $im->clear(); }
    catch (Throwable $e) { return false; }
  }
  @chmod($out, 0644);
  return is_file($out) && filesize($out) > 200;
}
function cx_thumb_name($file){ return 'cxthumb_' . preg_replace('/\.[^.]+$/', '', $file) . '.jpg'; }

/* ------------------------------------------------------------------ the client page */
function cx_client_block($job, $sec, $isClient, $owner = false){
  if (!$isClient && !$owner) return;
  foreach (($sec['items'] ?? []) as $it) {
    if (empty($it['contract']) || empty($it['cver'])) continue;
    $cid = (string)$it['contract']; $ver = (int)$it['cver'];
    $rel = $job['contracts'][$cid]['released'] ?? null;
    if (!$rel || (int)$rel['v'] !== $ver) continue;
    $vals = null; foreach (($job['contracts'][$cid]['versions'] ?? []) as $v) if ((int)$v['v'] === $ver) $vals = $v['vals'] ?? null;
    $d = $vals ? json_decode((string)($vals['CX_ROWS'] ?? ''), true) : null;
    if (!is_array($d) || (empty($d['exhibits']) && empty($d['refs']))) continue;
    $base = 'cx_file.php?j=' . rawurlencode($job['slug']) . '&c=' . rawurlencode($cid) . '&v=' . $ver;
    $fee = trim((string)($vals['FEE'] ?? ''));   // the price as printed in this version
    $book = function_exists('cx5_book') ? cx5_book($job, $it, $vals) : null;   // CX5: everything as one PDF
    static $css = false;
    if (!$css) { $css = true; echo '<style>.cxa{margin:14px 0 6px}.cxa h4{font-family:"Cormorant Garamond",Georgia,serif;font-weight:600;font-size:22px;margin:16px 0 8px;color:#1b2a22}.cxa-row{display:flex;gap:12px;align-items:center;border:1px solid #e0d8c8;background:#fbf9f4;border-radius:12px;padding:10px 12px;margin:0 0 8px;color:#23271f;text-decoration:none}.cxa-l{flex:0 0 40px;height:40px;border-radius:6px;background:#ece4d6;color:#7a5a25;display:inline-flex;align-items:center;justify-content:center;font-family:"Cormorant Garamond",Georgia,serif;font-size:24px;font-weight:600}.cxa-i{flex:1 1 auto;min-width:0;display:flex;flex-direction:column}.cxa-t{font-weight:500;font-size:16px}.cxa-m{font-size:14px;color:#6b6f64}.cxa-d{flex:0 0 auto;font-size:14px;font-weight:600;color:#2c6437;min-height:44px;display:inline-flex;align-items:center;padding:0 12px;border:1px solid #bcd6bc;border-radius:12px;background:#fff}.cxa-tag{display:inline-block;font-size:14px;color:#7a5a25;background:#f6f2ea;border:1px solid #e0d8c8;border-radius:6px;padding:1px 8px;margin-top:3px}.cxa-foot{font-size:14px;color:#6b6f64;margin:8px 0 0}</style>'; }
    echo '<div class="cxa">';
    if (!empty($d['exhibits'])) echo '<h4>Part of your agreement</h4>';
    if ($book) echo '<style>.cxa-book{margin:0 0 10px}.cxa-book .cx5-bk{display:inline-flex;flex-direction:column;gap:2px;background:#2c6437;color:#fff;border-radius:12px;padding:10px 18px;text-decoration:none;min-height:52px;justify-content:center}.cxa-book .cx5-bk-t{font-weight:600;font-size:16px}.cxa-book .cx5-bk-s{font-size:14px;color:#d8ead8}.cxa-book .cx5-bk[aria-busy="true"]{opacity:.75;pointer-events:none}.cxa-book .cx5-bk-msg{display:block;font-size:14px;color:#6b6f64;margin-top:6px}.cxa-book .cx5-bk-msg.err{color:#a33b2e}</style>'
                 . '<div class="cxa-book">' . cx5_book_button($book, $it, $job, !empty($it['signed_at']) ? 'Download your signed agreement, with every exhibit' : 'Download the agreement, with every exhibit') . '</div>';   // CX5
    foreach ($d['exhibits'] as $e) {
      $tag = $d['letters'] ? $e['letter'] : '#';
      if (!empty($e['file'])) {
        echo '<a class="cxa-row" href="' . esc($base . '&x=' . rawurlencode($e['letter'])) . '" download><span class="cxa-l" aria-hidden="true">' . esc($tag) . '</span><span class="cxa-i"><span class="cxa-t">' . esc(($d['letters'] ? 'Exhibit ' . $e['letter'] . ', ' : '') . $e['name']) . '</span><span class="cxa-m">' . esc($e['title']) . (cx_issued_text($e, false) !== '' ? ' · issued ' . esc(cx_issued_text($e, false)) : '') . '</span></span><span class="cxa-d">Download</span></a>';
      } else {
        echo '<div class="cxa-row"><span class="cxa-l" aria-hidden="true">' . esc($tag) . '</span><span class="cxa-i"><span class="cxa-t">' . esc('Exhibit ' . $e['letter'] . ', ' . $e['name']) . '</span><span class="cxa-m">' . (($e['generated'] ?? '') === 'equipment' ? 'Printed in the agreement, from your quote · ' . count((array)($e['lines'] ?? [])) . ' item' . (count((array)($e['lines'] ?? [])) === 1 ? '' : 's') : (!empty($e['generated']) ? 'Printed in the agreement, from the quote you signed' . ($fee !== '' ? ' · contract price ' . esc($fee) : '') : 'Printed in the agreement')) . '</span></span></div>';
      }
    }
    if (!empty($d['refs'])) {
      echo '<h4>For your reference</h4>';
      foreach ($d['refs'] as $r) {
        echo '<a class="cxa-row" href="' . esc($base . '&r=' . rawurlencode($r['file'])) . '" download><span class="cxa-i"><span class="cxa-t">' . esc($r['title']) . '</span><span class="cxa-m">' . esc(cx_kinds()[$r['kind']] ?? 'Document') . '</span><span><span class="cxa-tag">Not part of the agreement</span></span></span><span class="cxa-d">Download</span></a>';
      }
    }
    echo '<p class="cxa-foot">These are the exact files your agreement refers to. If a drawing changes after you sign, the change comes to you as a change order to approve. Questions? Call the office at ' . esc(CX_OFFICE_PHONE) . '.</p>';
    echo '</div>';
  }
}

} // function_exists guard

// CX4: the signing experience (emails, the sign-now card, the signing room, the saved contractor signature)
if (is_file(__DIR__ . '/cx_sign.php')) require_once __DIR__ . '/cx_sign.php';
