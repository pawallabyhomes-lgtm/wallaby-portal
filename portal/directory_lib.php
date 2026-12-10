<?php
// directory_lib.php - one directory for everyone the office works with (pack v1.5).
//
// Before v1.5 there were two address books that did not know about each other: the Team roster
// (People, under Setup) that fed a job's team, and Trade partners (v1.2) that held the
// subcontractor applications, paperwork and bid history. From v1.5 the partner record is the
// only record. Every partner has a kind:
//
//   trade         a sub: excavation, concrete, pavers, roofing. Carries trades, paperwork
//                 (COI, workers comp, W-9, licence, agreement), stage, and shows up in bid-outs.
//   professional  a design pro: engineer, architect, surveyor, geotech, landscape designer,
//                 inspector. Carries a discipline instead of trades, no paperwork chase,
//                 never in a bid-out. Still picked onto job teams like anyone else.
//
// "Team member" is not a kind. It means someone from the directory was added to a job.
//
// The old roster functions in lib.php (roster_all, roster_get, roster_upsert, roster_delete)
// now hand off to the dir_roster_* functions below, so admin.php's team picker and the
// "Someone new" form keep working without knowing anything changed. The first time any of
// them runs, dir_migrate_roster() folds data/roster.json into partner records once and
// leaves a stamp so it never runs twice.
//
// Paperwork audit: dir_audit_rows() and dir_audit_zip() build the pack the workers comp
// auditor asks for: one spreadsheet of every trade partner, what they were paid in the
// period, whether their certificates were current, and a folder per partner with the files.

if (!defined('PORTAL_DIRECTORY_LIB')){
  define('PORTAL_DIRECTORY_LIB', true);

  define('DIR_KINDS', ['trade' => 'Trade', 'professional' => 'Professional', 'supplier' => 'Supplier']);   // v1.6: suppliers
  if (is_file(__DIR__ . '/category_lib.php')) require_once __DIR__ . '/category_lib.php';
  define('DIR_DISCIPLINES', ['Civil engineering', 'Structural engineering', 'Survey', 'Architecture', 'Geotechnical',
                             'Landscape design', 'MEP engineering', 'Inspector', 'Designer', 'Other']);
  // What the audit needs from a trade partner. Licence and agreement are tracked but not chased.
  define('DIR_REQUIRED_DOCS', ['coi', 'wc', 'w9']);
  define('DIR_AUDIT_TAGS', ['insurance', 'w9', 'license', 'agreement']);

  // ------------------------------------------------------------------ kinds

  function dir_kind($P){ $k = (string)($P['kind'] ?? ''); return isset(DIR_KINDS[$k]) ? $k : 'trade'; }
  function dir_is_supplier($P){ return dir_kind($P) === 'supplier'; }
  /** Only trades carry paperwork, get chased, and go in the audit pack. */
  function dir_needs_docs($P){ return dir_kind($P) === 'trade'; }
  function dir_is_professional($P){ return dir_kind($P) === 'professional'; }
  function dir_kind_label($P){ return DIR_KINDS[dir_kind($P)]; }

  /** Guess the kind from a role or trade word: engineers, architects, surveyors and the like are professionals. */
  function dir_guess_kind($text){
    $r = strtolower(trim((string)$text));
    if ($r === '') return 'trade';
    if (preg_match('/supply|supplies|supplier|materials|rental|rentals|lumber|yard|store|retail|distributor|wholesale/', $r)) return 'supplier';   // v1.6
    if (preg_match('/engineer|architect|survey|geotech|soil|landscape design|designer|inspector|attorney|lawyer|structural|civil|\bpe\b|\bra\b|drafts|planner|consult/', $r)) return 'professional';
    if (function_exists('role_kind') && in_array(role_kind($r), ['survey', 'civil', 'geotech', 'architect', 'city'], true)) return 'professional';
    return 'trade';
  }

  /** Map a free-text role to one of the disciplines, or keep the role when nothing fits. */
  function dir_guess_discipline($text){
    $r = strtolower(trim((string)$text));
    if ($r === '') return '';
    if (preg_match('/survey/', $r)) return 'Survey';
    if (preg_match('/struct/', $r)) return 'Structural engineering';
    if (preg_match('/geo|soil/', $r)) return 'Geotechnical';
    if (preg_match('/civil|storm|drain|grading|site eng/', $r)) return 'Civil engineering';
    if (preg_match('/archit/', $r)) return 'Architecture';
    if (preg_match('/landscap/', $r)) return 'Landscape design';
    if (preg_match('/mep|mechanical|electrical eng|plumbing eng/', $r)) return 'MEP engineering';
    if (preg_match('/inspect/', $r)) return 'Inspector';
    if (preg_match('/design|draft|planner/', $r)) return 'Designer';
    return trim(mb_substr((string)$text, 0, 60));
  }

  function dir_display_name($P){
    $co = trim((string)($P['company'] ?? '')); $nm = trim((string)($P['contact']['name'] ?? ''));
    return $co !== '' ? $co : ($nm !== '' ? $nm : (string)($P['id'] ?? ''));
  }
  function dir_person_name($P){
    $nm = trim((string)($P['contact']['name'] ?? '')); $co = trim((string)($P['company'] ?? ''));
    return $nm !== '' ? $nm : $co;
  }
  /** The one-line "what they do": discipline for a professional, trades for a trade. */
  function dir_what($P){
    $t = array_values(array_filter(array_map('trim', (array)($P['trades'] ?? []))));
    if ($t) return implode(', ', array_slice($t, 0, 3));
    return trim((string)($P['contact']['role'] ?? ''));
  }

  /** Every record the office should see in the directory (not declined, not a flagged duplicate). */
  function dir_all($includeInactive = true){
    dir_migrate_roster();
    $out = [];
    foreach (partners_index() as $id){
      $P = load_partner($id); if (!$P) continue;
      if (!empty($P['dupe_of'])) continue;
      $st = $P['stage'] ?? 'applied';
      if ($st === 'declined') continue;
      if (!$includeInactive && $st === 'inactive') continue;
      $out[] = $P;
    }
    usort($out, fn($a, $b) => strcasecmp(dir_display_name($a), dir_display_name($b)));
    return $out;
  }

  // ------------------------------------------------------------------ roster bridge

  function dir_roster_stamp(){ return DATA_DIR . '/.roster-imported'; }

  /** The legacy roster id to partner id map written by the migration. */
  function dir_roster_map(){
    static $map = null;
    if ($map !== null) return $map;
    $map = [];
    $f = dir_roster_stamp();
    if (is_file($f)){ $j = json_decode((string)file_get_contents($f), true); if (is_array($j['map'] ?? null)) $map = $j['map']; }
    return $map;
  }

  /** A partner record in the shape the old roster code expects. */
  function dir_roster_shape($P){
    $trades = array_values(array_filter(array_map('trim', (array)($P['trades'] ?? []))));
    $role = trim((string)($P['contact']['role'] ?? ''));
    if ($role === '') $role = $trades[0] ?? '';
    return [
      'id' => (string)$P['id'],
      'name' => dir_person_name($P),
      'role' => $role,
      'company' => trim((string)($P['company'] ?? '')),
      'phone' => trim((string)($P['contact']['phone'] ?? '')),
      'email' => trim((string)($P['contact']['email'] ?? '')),
      'trade' => $trades[0] ?? '',
      'trades' => $trades,
      'kind' => dir_kind($P),
      'cats' => function_exists('cat_of') ? cat_of($P) : [],   // v1.6
      'stage' => (string)($P['stage'] ?? 'applied'),
      'notes' => (string)($P['notes'] ?? ''),
      'legacy_id' => (string)($P['roster_id'] ?? ''),
    ];
  }

  function dir_roster_all(){
    $out = [];
    foreach (dir_all(false) as $P) $out[] = dir_roster_shape($P);
    return $out;
  }

  /** Find a partner by partner id, or by the id the old roster gave them. */
  function dir_find_partner($id){
    $id = trim((string)$id);
    if ($id === '') return null;
    if (function_exists('partner_valid_id') && partner_valid_id($id)) return load_partner($id);
    $map = dir_roster_map();
    if (isset($map[$id])) return load_partner($map[$id]);
    foreach (partners_index() as $pid){ $P = load_partner($pid); if ($P && (string)($P['roster_id'] ?? '') === $id) return $P; }
    return null;
  }

  function dir_find_by_email($email){
    $e = partner_norm_email($email);
    if ($e === '') return null;
    foreach (partners_index() as $pid){ $P = load_partner($pid); if ($P && empty($P['dupe_of']) && partner_norm_email($P['contact']['email'] ?? '') === $e) return $P; }
    return null;
  }

  function dir_roster_get($id){
    dir_migrate_roster();
    $P = dir_find_partner($id);
    return $P ? dir_roster_shape($P) : null;
  }

  /**
   * Create or update a directory record from the old roster shape (name, role, company, phone,
   * email, trade, notes). Used by the job's "Someone new" form and by the picker when it
   * promotes a one-off name. Returns the roster shape with the partner id as 'id'.
   */
  function dir_roster_upsert($m){
    dir_migrate_roster();
    $id = trim((string)($m['id'] ?? ''));
    $P = $id !== '' ? dir_find_partner($id) : null;
    if (!$P && trim((string)($m['email'] ?? '')) !== '') $P = dir_find_by_email($m['email']);
    $isNew = false;
    if (!$P){
      $P = partner_blank();
      $P['stage'] = 'approved';          // typed in by the office: already someone they use
      $P['source'] = 'Office'; $P['source_detail'] = 'Added from a job team';
      $P['kind'] = dir_guess_kind(($m['role'] ?? '') . ' ' . ($m['trade'] ?? ''));
      $isNew = true;
    }
    $P['contact'] ??= ['name' => '', 'email' => '', 'phone' => ''];
    if (array_key_exists('name', $m)) $P['contact']['name'] = trim(mb_substr((string)$m['name'], 0, 120));
    if (array_key_exists('role', $m)) $P['contact']['role'] = trim(mb_substr((string)$m['role'], 0, 120));
    if (array_key_exists('company', $m)) $P['company'] = trim(mb_substr((string)$m['company'], 0, 120));
    if (array_key_exists('phone', $m)) $P['contact']['phone'] = trim(mb_substr((string)$m['phone'], 0, 40));
    if (array_key_exists('email', $m)) $P['contact']['email'] = trim(mb_substr((string)$m['email'], 0, 160));
    if (array_key_exists('kind', $m) && isset(DIR_KINDS[$m['kind']])) $P['kind'] = $m['kind'];
    if (array_key_exists('trade', $m)){
      $t = trim(mb_substr((string)$m['trade'], 0, 60));
      if ($t !== '' && !in_array($t, (array)($P['trades'] ?? []), true)) $P['trades'] = array_merge([$t], (array)($P['trades'] ?? []));
    }
    if (array_key_exists('notes', $m)) $P['notes'] = trim(mb_substr((string)$m['notes'], 0, 4000));
    if (empty($P['trades'])){
      // nothing typed for the trade: a professional gets their discipline from the role, a trade gets the role itself
      $role = trim((string)($P['contact']['role'] ?? ''));
      if ($role !== '') $P['trades'] = [dir_is_professional($P) ? dir_guess_discipline($role) : $role];
    }
    if ($isNew) partner_log($P, 'created', 'Added to the directory from a job team.', 'office');
    save_partner($P);
    return dir_roster_shape($P);
  }

  /** The old Remove button set. A directory record is never deleted from here; it goes Inactive. */
  function dir_roster_delete($id){
    $P = dir_find_partner($id);
    if (!$P) return false;
    if (function_exists('partner_set_stage')) partner_set_stage($P, 'inactive');
    else $P['stage'] = 'inactive';
    return (bool)save_partner($P);
  }

  /** Does this job team entry point at this partner? (partner id, legacy roster id, or same email) */
  function dir_team_entry_is($tm, $P){
    $rid = trim((string)($tm['roster_id'] ?? ''));
    if ($rid !== ''){
      if ($rid === (string)$P['id']) return true;
      if ($rid === (string)($P['roster_id'] ?? '') && $rid !== '') return true;
      $map = dir_roster_map(); if (isset($map[$rid]) && $map[$rid] === (string)$P['id']) return true;
    }
    $e = partner_norm_email($tm['email'] ?? '');
    return $e !== '' && $e === partner_norm_email($P['contact']['email'] ?? '');
  }

  /** Jobs this partner is on the team of, newest first: [['slug','name','archived','created']]. */
  function dir_partner_jobs($P){
    $out = [];
    foreach (jobs_index() as $slug){
      $j = load_job($slug); if (!$j) continue;
      foreach (($j['team'] ?? []) as $tm){
        if (dir_team_entry_is($tm, $P)){
          $out[] = ['slug' => $slug, 'name' => (string)($j['name'] ?? $slug), 'archived' => !empty($j['archived']), 'created' => (int)($j['created'] ?? 0), 'updated' => (int)($j['updated_ts'] ?? 0)];
          break;
        }
      }
    }
    usort($out, fn($a, $b) => $b['created'] <=> $a['created']);
    return $out;
  }

  /**
   * One-time fold of data/roster.json into the directory. Idempotent: a stamp file records the
   * id map. A roster member whose email already belongs to a partner is merged onto that partner
   * (roster id kept so their job teams keep syncing); everyone else becomes a new record at
   * Approved. The roster file is renamed roster-imported.json and kept as a backup.
   */
  function dir_migrate_roster(){
    static $done = false;
    if ($done) return 0;
    $done = true;
    $stamp = dir_roster_stamp();
    if (is_file($stamp)) return 0;
    $src = DATA_DIR . '/roster.json';
    if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
    $lock = @fopen(DATA_DIR . '/.roster-import.lock', 'c');
    if ($lock && !flock($lock, LOCK_EX | LOCK_NB)){ fclose($lock); return 0; }
    if (is_file($stamp)){ if ($lock){ flock($lock, LOCK_UN); fclose($lock); } return 0; }
    $list = [];
    if (is_file($src)){ $j = json_decode((string)file_get_contents($src), true); if (is_array($j)) $list = $j; }
    $map = []; $n = 0; $merged = 0;
    foreach ($list as $m){
      if (!is_array($m)) continue;
      $oid = trim((string)($m['id'] ?? '')); if ($oid === '') continue;
      $role = trim((string)($m['role'] ?? '')); $trade = trim((string)($m['trade'] ?? ''));
      $P = trim((string)($m['email'] ?? '')) !== '' ? dir_find_by_email($m['email']) : null;
      if ($P){
        // same person already applied or was added by hand: keep that record, remember the old id
        $P['roster_id'] = $oid;
        $P['contact']['role'] = $P['contact']['role'] ?? '';
        if ($P['contact']['role'] === '' && $role !== '') $P['contact']['role'] = $role;
        if (trim((string)($P['contact']['name'] ?? '')) === '') $P['contact']['name'] = trim((string)($m['name'] ?? ''));
        if (trim((string)($P['contact']['phone'] ?? '')) === '') $P['contact']['phone'] = trim((string)($m['phone'] ?? ''));
        if (trim((string)($P['company'] ?? '')) === '') $P['company'] = trim((string)($m['company'] ?? ''));
        $nt = trim((string)($m['notes'] ?? ''));
        if ($nt !== '' && strpos((string)($P['notes'] ?? ''), $nt) === false) $P['notes'] = trim(($P['notes'] ?? '') . "\n" . $nt);
        partner_log($P, 'system', 'Merged with the old People roster entry (' . $oid . ').', 'system', 'Upgrade');
        $merged++;
      } else {
        $P = partner_blank();
        $P['stage'] = 'approved';
        $P['source'] = 'People roster'; $P['source_detail'] = 'Imported by pack v1.5';
        $P['company'] = trim(mb_substr((string)($m['company'] ?? ''), 0, 120));
        $P['contact'] = [
          'name' => trim(mb_substr((string)($m['name'] ?? ''), 0, 120)),
          'email' => trim(mb_substr((string)($m['email'] ?? ''), 0, 160)),
          'phone' => trim(mb_substr((string)($m['phone'] ?? ''), 0, 40)),
          'role' => mb_substr($role, 0, 120),
        ];
        $P['kind'] = dir_guess_kind($role . ' ' . $trade);
        $what = $trade !== '' ? $trade : $role;
        if (dir_is_professional($P)) $what = dir_guess_discipline($what !== '' ? $what : $role);
        $P['trades'] = $what !== '' ? [mb_substr($what, 0, 60)] : [];
        $P['notes'] = trim(mb_substr((string)($m['notes'] ?? ''), 0, 4000));
        $P['roster_id'] = $oid;
        partner_log($P, 'created', 'Imported from the People roster.', 'system', 'Upgrade');
        $n++;
      }
      if (save_partner($P)) $map[$oid] = $P['id'];
    }
    @file_put_contents($stamp, json_encode(['when' => date('c'), 'created' => $n, 'merged' => $merged, 'map' => $map], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    if (is_file($src)) @rename($src, DATA_DIR . '/roster-imported.json');
    if ($lock){ flock($lock, LOCK_UN); fclose($lock); }
    return $n + $merged;
  }

  // ------------------------------------------------------------------ paperwork

  /** Required documents this trade partner is missing or has let expire: [key => label]. Professionals: none. */
  function dir_docs_missing($P){
    if (!dir_needs_docs($P)) return [];
    $out = [];
    foreach (DIR_REQUIRED_DOCS as $k){
      $d = $P['docs'][$k] ?? [];
      $lb = PARTNER_DOCS[$k] ?? $k;
      if (empty($d['ok'])){ $out[$k] = $lb; continue; }
      $exp = (int)($d['expires'] ?? 0);
      if ($exp && $exp < time()) $out[$k] = $lb . ' (expired ' . date('M j, Y', $exp) . ')';
    }
    return $out;
  }

  /** Approved or active trades with a hole in their paperwork: [['partner' => P, 'missing' => [k => label]]]. */
  function dir_missing_paperwork(){
    $out = [];
    foreach (dir_all(false) as $P){
      if (!dir_needs_docs($P)) continue;
      if (!in_array($P['stage'] ?? '', ['approved', 'active'], true)) continue;
      $m = dir_docs_missing($P);
      if ($m) $out[] = ['partner' => $P, 'missing' => $m];
    }
    return $out;
  }

  /** Email a partner asking for the paperwork they are missing. Returns [ok, message]. */
  function dir_request_docs(&$P, $keys = null){
    $to = trim((string)($P['contact']['email'] ?? ''));
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return [false, 'No email on file for ' . dir_display_name($P) . '.'];
    $missing = dir_docs_missing($P);
    if (is_array($keys) && $keys) $missing = array_intersect_key($missing, array_flip($keys));
    if (!$missing) return [false, 'Nothing is missing for ' . dir_display_name($P) . '.'];
    $first = trim((string)($P['contact']['name'] ?? ''));
    $first = $first !== '' ? preg_split('/\s+/', $first)[0] : 'there';
    $who = function_exists('portal_actor_name') ? portal_actor_name() : 'Winston';
    $office = function_exists('portal_from_office') ? portal_from_office() : 'info@wallabyhomes.com';
    $items = array_values($missing);
    $plain = "Hi $first,\n\nWe keep a current copy of every sub's paperwork on file for our insurance audit. For " . ($P['company'] ?: 'you') . " we still need:\n\n";
    foreach ($items as $it) $plain .= "  - " . $it . "\n";
    $plain .= "\nA reply to this email with the PDF attached is all it takes. If your insurance agent sends certificates, have them name Wallaby Homes / F.W.F Construction LLC as certificate holder and send it to $office.\n\nThanks,\n$who\nWallaby Homes";
    $html = '<p>Hi ' . esc($first) . ',</p><p>We keep a current copy of every sub\'s paperwork on file for our insurance audit. For <b>' . esc($P['company'] ?: 'you') . '</b> we still need:</p><ul>';
    foreach ($items as $it) $html .= '<li>' . esc($it) . '</li>';
    $html .= '</ul><p>A reply to this email with the PDF attached is all it takes. If your insurance agent sends certificates, have them name Wallaby Homes / F.W.F Construction LLC as certificate holder and send it to ' . esc($office) . '.</p><p>Thanks,<br>' . esc($who) . '<br>Wallaby Homes</p>';
    $subject = 'Paperwork we still need: ' . implode(', ', array_map(fn($k) => ['coi' => 'insurance certificate', 'wc' => 'workers comp', 'w9' => 'W-9'][$k] ?? $k, array_keys($missing)));
    $ok = function_exists('bid_mail') ? bid_mail($to, $subject, $html, $plain, ['brand' => 'Wallaby Homes', 'sub' => 'Paperwork request', 'replyto' => $office])
                                      : (function_exists('portal_send_attach') ? (bool)portal_send_attach($to, $subject, $html, $plain, ['brand' => 'Wallaby Homes', 'sub' => 'Paperwork request']) : false);
    if ($ok){
      partner_log($P, 'email', 'You asked for: ' . implode(', ', $items) . '.', 'office');
      $P['docs_requested'] = time();
      return [true, 'Asked ' . dir_display_name($P) . ' for ' . count($items) . ' item' . (count($items) === 1 ? '' : 's') . '.'];
    }
    return [false, 'The email did not go out.'];
  }

  // ------------------------------------------------------------------ audit pack

  /** Money awarded to this partner through bid-outs in the period (job costs carry the partner id). */
  function dir_partner_paid($P, $from, $to, &$jobsHit = []){
    $sum = 0.0;
    foreach (jobs_index() as $slug){
      $j = load_job($slug); if (!$j || empty($j['costs'])) continue;
      foreach ($j['costs'] as $c){
        if ((string)($c['partner'] ?? '') !== (string)$P['id']) continue;
        $ts = (int)($c['ts'] ?? 0);
        if ($ts < $from || $ts > $to) continue;
        $sum += (float)($c['amount'] ?? 0);
        $jobsHit[$slug] = (string)($j['name'] ?? $slug);
      }
    }
    return $sum;
  }

  /** One row per trade partner for the audit spreadsheet. $from/$to are timestamps. */
  function dir_audit_rows($from, $to){
    $rows = [];
    foreach (dir_all(true) as $P){
      if (!dir_needs_docs($P)) continue;
      $jobsHit = [];
      $paid = dir_partner_paid($P, $from, $to, $jobsHit);
      foreach (dir_partner_jobs($P) as $jb){
        // on the team of a job that was live at some point in the period
        $start = $jb['created']; $last = max($jb['updated'], $jb['created']);
        if ($start <= $to && $last >= $from) $jobsHit[$jb['slug']] = $jb['name'];
      }
      $d = $P['docs'] ?? [];
      $fmt = function($k) use ($d){
        $x = $d[$k] ?? []; if (empty($x['ok'])) return 'missing';
        $e = (int)($x['expires'] ?? 0);
        return $e ? (($e < time() ? 'expired ' : 'to ') . date('Y-m-d', $e)) : 'on file';
      };
      $files = 0; foreach (($P['files'] ?? []) as $f) if (in_array($f['tag'] ?? '', DIR_AUDIT_TAGS, true)) $files++;
      $rows[] = [
        'Company' => (string)($P['company'] ?? ''),
        'Contact' => (string)($P['contact']['name'] ?? ''),
        'Phone' => (string)($P['contact']['phone'] ?? ''),
        'Email' => (string)($P['contact']['email'] ?? ''),
        'Trades' => implode('; ', (function_exists('tl_show_all') ? tl_show_all($P['trades'] ?? []) : (array)($P['trades'] ?? []))),
        'Stage' => partner_stage_label($P['stage'] ?? 'applied'),
        'Jobs in period' => implode('; ', array_values($jobsHit)),
        'Awarded in period' => $paid > 0 ? number_format($paid, 2, '.', '') : '',
        'GL certificate' => $fmt('coi'),
        'Workers comp' => $fmt('wc'),
        'W-9' => $fmt('w9'),
        'Licence' => $fmt('license') . (trim((string)($P['license_number'] ?? '')) !== '' ? ' #' . $P['license_number'] : ''),
        'Agreement' => $fmt('agreement'),
        'Files in pack' => (string)$files,
        'Partner id' => (string)$P['id'],
      ];
    }
    return $rows;
  }

  function dir_audit_csv($rows){
    $fh = fopen('php://temp', 'w+');
    if ($rows) fputcsv($fh, array_keys($rows[0]), ',', '"', '\\');
    foreach ($rows as $r) fputcsv($fh, array_values($r), ',', '"', '\\');
    rewind($fh); $csv = stream_get_contents($fh); fclose($fh);
    return "\xEF\xBB\xBF" . $csv;
  }

  /** Build the zip. Returns [ok, pathOrMessage, fileCount]. Caller streams and unlinks it. */
  function dir_audit_zip($from, $to){
    if (!class_exists('ZipArchive')) return [false, 'ZipArchive is not available on this server.', 0];
    $rows = dir_audit_rows($from, $to);
    $tmp = tempnam(sys_get_temp_dir(), 'wpa'); @unlink($tmp); $tmp .= '.zip';
    $z = new ZipArchive();
    if ($z->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) return [false, 'Could not create the zip.', 0];
    $label = date('Y-m-d', $from) . ' to ' . date('Y-m-d', $to);
    $z->addFromString('paperwork-summary.csv', dir_audit_csv($rows));
    $readme = "Wallaby Homes / F.W.F Construction LLC - subcontractor paperwork pack\nPeriod: $label\nBuilt: " . date('Y-m-d H:i') . "\n\n"
      . "paperwork-summary.csv lists every trade partner on file with the state of their certificates and what was awarded to them in the period.\n"
      . "Each folder holds that partner's insurance certificates, workers comp, W-9, licence and signed agreement as uploaded to the portal.\n";
    $z->addFromString('README.txt', $readme);
    $count = 0; $used = [];
    foreach (dir_all(true) as $P){
      if (!dir_needs_docs($P)) continue;
      $files = array_values(array_filter((array)($P['files'] ?? []), fn($f) => in_array($f['tag'] ?? '', DIR_AUDIT_TAGS, true)));
      if (!$files) continue;
      $folder = preg_replace('/[^A-Za-z0-9 _-]+/', '', dir_display_name($P));
      $folder = trim($folder) !== '' ? trim($folder) : $P['id'];
      if (isset($used[$folder])) $folder .= ' ' . substr($P['id'], -4);
      $used[$folder] = true;
      $dir = partner_private_dir($P['id']);
      foreach ($files as $f){
        $path = $dir . '/' . basename((string)($f['file'] ?? ''));
        if (!is_file($path)) continue;
        $nm = ($f['tag'] ?? 'other') . '-' . date('Ymd', (int)($f['ts'] ?? 0)) . '-' . preg_replace('/^[0-9a-f]{8}_/', '', basename((string)($f['file'] ?? '')));
        $z->addFile($path, $folder . '/' . $nm);
        $count++;
      }
    }
    $z->close();
    return [true, $tmp, $count];
  }
}
