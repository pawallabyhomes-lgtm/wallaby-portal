<?php
// lead_lib.php - Roofing CRM leads (v1, 2026-09-09), and since pack A2 (2026-10-06) every website lead.
// JSON files under portal/data/leads/; private photos outside the docroot.
// No Composer, no DB. Soft-deletes go to data/_trash via portal_trash when available.
//
// A2: every form on Pools, Homes, Backyard Homes, Deck Builder and Land Works lands here too (Odoo keeps its
// copy). Roofing leads (id roof-...) work exactly as before. Website leads (id lead-...) carry 'site', 'group'
// (customer or trade), 'forms' (each form they sent), 'web' (the pages they looked at, from Matomo) and are
// seen by the owner plus anyone switched on for that site on the Analytics screen. See the A2 block at the end.

const LEAD_STAGES = ['new','contacted','measured','quoted','contract_sent','won','lost'];
const LEAD_LOST_REASONS = [
  'price' => 'Price',
  'went_with_another' => 'Went with another roofer',
  'insurance_denied' => 'Insurance denied',
  'not_selling_yet' => 'Not selling yet',
  'no_response' => 'No response',
  'out_of_area' => 'Out of area',
  'other' => 'Other',
];

function lead_private_root(){
  if (defined('PORTAL_PRIVATE_DIR')) return rtrim(PORTAL_PRIVATE_DIR, '/') . '/leads';
  return dirname(__DIR__, 2) . '/wallaby-portal-private/leads';
}

function lead_private_dir($id){
  return lead_private_root() . '/' . $id;
}

function lead_data_dir(){
  return (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/data')) . '/leads';
}

function leads_index_file(){
  return (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/data')) . '/leads.json';
}

function lead_valid_id($id){
  return (bool)preg_match('/^(roof|lead)-\d{8}-[a-z0-9]{4}$/', (string)$id);   // A2: lead- for website leads
}

function lead_new_id($ts = null, $prefix = 'roof'){
  $ts = $ts ?? time();
  $prefix = $prefix === 'lead' ? 'lead' : 'roof';
  $day = date('Ymd', $ts);
  for ($i = 0; $i < 40; $i++){
    $id = $prefix . '-' . $day . '-' . substr(bin2hex(random_bytes(3)), 0, 4);
    if (!is_file(lead_data_dir() . '/' . $id . '/lead.json')) return $id;
  }
  return $prefix . '-' . $day . '-' . substr(bin2hex(random_bytes(4)), 0, 4);
}

function leads_index(){
  $f = leads_index_file();
  if (!is_file($f)) return [];
  $j = json_decode((string)file_get_contents($f), true);
  return is_array($j) ? array_values($j) : [];
}

function save_leads_index($list){
  $dir = dirname(leads_index_file());
  if (!is_dir($dir)) @mkdir($dir, 0755, true);
  $tmp = leads_index_file() . '.tmp';
  file_put_contents($tmp, json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
  @chmod($tmp, 0644);
  rename($tmp, leads_index_file());
}

function load_lead($id){
  if (!lead_valid_id($id)) return null;
  $f = lead_data_dir() . '/' . $id . '/lead.json';
  if (!is_file($f)) return null;
  $j = json_decode((string)file_get_contents($f), true);
  return is_array($j) ? $j : null;
}

function save_lead($lead){
  $id = (string)($lead['id'] ?? '');
  if (!lead_valid_id($id)) return false;
  $dir = lead_data_dir() . '/' . $id;
  if (!is_dir($dir)) @mkdir($dir, 0755, true);
  $lead['updated'] = time();
  $tmp = $dir . '/lead.json.tmp';
  $ok = file_put_contents($tmp, json_encode($lead, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false;
  if (!$ok){ @unlink($tmp); return false; }
  @chmod($tmp, 0644);
  rename($tmp, $dir . '/lead.json');
  $idx = leads_index();
  if (!in_array($id, $idx, true)){ $idx[] = $id; save_leads_index($idx); }
  if (function_exists('lead_summary_put')) lead_summary_put($lead);   // A2: the quick list behind the menu count
  return true;
}

function lead_blank($id = null, $site = 'roof'){
  $now = time();
  $id = $id ?: lead_new_id($now);
  return [
    'id' => $id,
    'brand' => 'roof',
    'site' => $site,          // A2: roof, pools, homes, dadu, deck or land (LEAD_SITES)
    'group' => 'customer',    // A2: customer or trade
    'replied' => 0,           // A2: when somebody first answered them (0 = waiting for a reply)
    'stage' => 'new',
    'created' => $now,
    'updated' => $now,
    'source' => '',
    'source_detail' => '',
    'contact' => ['name'=>'','email'=>'','phone'=>''],
    'property' => ['address'=>'','city'=>'','state'=>'','zip'=>'','lat'=>null,'lng'=>null,'formatted'=>''],
    'enquiry' => ['message'=>'','page'=>'','matomo'=>'','fields'=>[]],
    'photos' => [],
    'measurement' => null,
    'assigned_to' => '',
    'quote_due' => $now + 86400,
    'follow_up' => null,
    'lost_reason' => '',
    'job' => '',
    'notes' => '',
    'activity' => [],
    'dupe_of' => '',
  ];
}

function lead_log(&$lead, $type, $text, $side = 'office', $who = ''){
  if ($who === '' || $who === 'You'){
    $who = function_exists('portal_actor_name') ? portal_actor_name() : '';
    $first = function_exists('user_first_name') ? user_first_name() : '';
    if ($first !== '' && str_starts_with($text, 'You ')) $text = $first . substr($text, 3);
  }
  if (!in_array($side, ['office','client','system'], true)) $side = 'office';
  $lead['activity'] ??= [];
  $lead['activity'][] = [
    'ts' => time(),
    'date' => date('M j, Y g:i A'),
    'type' => $type,
    'text' => $text,
    'who' => $who,
    'side' => $side,
  ];
  if (count($lead['activity']) > 250) $lead['activity'] = array_slice($lead['activity'], -250);
}

function lead_norm_phone($p){
  $d = preg_replace('/\D+/', '', (string)$p);
  if (strlen($d) === 11 && $d[0] === '1') $d = substr($d, 1);
  return $d;
}

function lead_norm_email($e){
  return strtolower(trim((string)$e));
}

function lead_norm_addr($a){
  $a = strtolower(trim(preg_replace('/\s+/', ' ', (string)$a)));
  $a = preg_replace('/[^a-z0-9 #.\-]/', '', $a);
  return $a;
}

/** Find likely duplicates by email, phone, or property address. Skips self and already-duped rows. */
function lead_find_dupes($lead, $withinDays = 90){
  $id = (string)($lead['id'] ?? '');
  $email = lead_norm_email($lead['contact']['email'] ?? '');
  $phone = lead_norm_phone($lead['contact']['phone'] ?? '');
  $addr  = lead_norm_addr($lead['property']['address'] ?? ($lead['property']['formatted'] ?? ''));
  $cut = time() - max(1, (int)$withinDays) * 86400;
  $hits = [];
  foreach (leads_index() as $oid){
    if ($oid === $id) continue;
    $o = load_lead($oid); if (!$o) continue;
    if (!empty($o['dupe_of'])) continue;
    if ((int)($o['created'] ?? 0) < $cut) continue;
    $why = [];
    if ($email !== '' && $email === lead_norm_email($o['contact']['email'] ?? '')) $why[] = 'email';
    if ($phone !== '' && strlen($phone) >= 10 && $phone === lead_norm_phone($o['contact']['phone'] ?? '')) $why[] = 'phone';
    $oa = lead_norm_addr($o['property']['address'] ?? ($o['property']['formatted'] ?? ''));
    if ($addr !== '' && $oa !== '' && $addr === $oa) $why[] = 'address';
    if ($why) $hits[] = ['id'=>$oid, 'why'=>$why, 'stage'=>$o['stage'] ?? '', 'name'=>$o['contact']['name'] ?? ''];
  }
  return $hits;
}

function lead_stage_label($stage, $lead = null){
  $map = [
    'new' => 'New', 'contacted' => 'Contacted', 'measured' => 'Measured',
    'quoted' => 'Quoted', 'contract_sent' => 'Contract sent', 'won' => 'Won', 'lost' => 'Lost',
  ];
  // A2: a website lead gets a site visit, not a roof measurement
  if ($stage === 'measured' && $lead !== null && (is_array($lead) ? lead_site($lead) : (string)$lead) !== 'roof') return 'Site visit';
  return $map[$stage] ?? $stage;
}

function lead_can_see($lead, $u = null){
  // A2: a website lead is seen by the owner and by anyone switched on for that site (Analytics screen)
  if (function_exists('lead_site') && lead_site($lead) !== 'roof') return lead_site_allowed(lead_site($lead), $u);
  if (!function_exists('user_can')) return true;
  if (!user_can('roof_leads', $u)) return false;
  if (user_can('all_jobs', $u)) return true;
  $u = $u ?? (function_exists('current_user') ? current_user() : null);
  $uid = is_array($u) ? (string)($u['id'] ?? ($u['email'] ?? '')) : '';
  $asg = (string)($lead['assigned_to'] ?? '');
  if ($asg === '' || $asg === $uid) return true;
  // Sales with roof_leads may still see unassigned + own
  return $asg === $uid;
}

function leads_visible($u = null){
  $out = [];
  foreach (leads_index() as $id){
    $L = load_lead($id); if (!$L) continue;
    if (!lead_can_see($L, $u)) continue;
    $out[] = $L;
  }
  usort($out, fn($a,$b) => ((int)($b['created'] ?? 0)) <=> ((int)($a['created'] ?? 0)));
  return $out;
}

/**
 * Create a lead from intake or office form.
 * $opts: notify (bool, default true for client-side sources), source_side office|client|system
 */
function lead_create(array $in, array $opts = []){
  $lead = lead_blank();
  $lead['source'] = trim(mb_substr((string)($in['source'] ?? 'manual'), 0, 80));
  $lead['source_detail'] = trim(mb_substr((string)($in['source_detail'] ?? ''), 0, 200));
  $lead['contact'] = [
    'name'  => trim(mb_substr((string)($in['name'] ?? ($in['contact']['name'] ?? '')), 0, 120)),
    'email' => trim(mb_substr((string)($in['email'] ?? ($in['contact']['email'] ?? '')), 0, 160)),
    'phone' => trim(mb_substr((string)($in['phone'] ?? ($in['contact']['phone'] ?? '')), 0, 40)),
  ];
  $lead['property'] = [
    'address'   => trim(mb_substr((string)($in['street'] ?? ($in['address'] ?? ($in['property']['address'] ?? ''))), 0, 200)),
    'city'      => trim(mb_substr((string)($in['city'] ?? ($in['property']['city'] ?? '')), 0, 80)),
    'state'     => trim(mb_substr((string)($in['state'] ?? ($in['property']['state'] ?? '')), 0, 40)),
    'zip'       => trim(mb_substr((string)($in['zip'] ?? ($in['property']['zip'] ?? '')), 0, 20)),
    'lat'       => null,
    'lng'       => null,
    'formatted' => '',
  ];
  $lead['enquiry'] = [
    'message' => trim(mb_substr((string)($in['message'] ?? ($in['enquiry']['message'] ?? '')), 0, 4000)),
    'page'    => trim(mb_substr((string)($in['page'] ?? ($in['enquiry']['page'] ?? '')), 0, 300)),
    'matomo'  => trim(mb_substr((string)($in['matomo'] ?? ($in['enquiry']['matomo'] ?? '')), 0, 300)),
    'fields'  => [],
  ];
  // Structured answers from the website form (Reason, Roof age, Timeline, Preferred contact, Consent, ...)
  $fieldsIn = $in['fields'] ?? ($in['enquiry']['fields'] ?? []);
  if (is_array($fieldsIn)){
    $n = 0;
    foreach ($fieldsIn as $k => $v){
      if (!is_string($k) || (!is_string($v) && !is_numeric($v))) continue;
      $k = trim(mb_substr(preg_replace('/[^A-Za-z0-9 _\/-]/', '', $k), 0, 40));
      $v = trim(mb_substr((string)$v, 0, 500));
      if ($k === '' || $v === '') continue;
      $lead['enquiry']['fields'][$k] = $v;
      if (++$n >= 30) break;
    }
  }
  if (!empty($in['assigned_to'])) $lead['assigned_to'] = (string)$in['assigned_to'];

  $dupes = lead_find_dupes($lead);
  if ($dupes){
    $lead['dupe_of'] = $dupes[0]['id'];
    lead_log($lead, 'system', 'Possible duplicate of ' . $dupes[0]['id'] . ' (' . implode(', ', $dupes[0]['why']) . ').', 'system', 'Intake');
  }

  $side = $opts['source_side'] ?? 'client';
  lead_log($lead, 'created', 'Lead created from ' . ($lead['source'] !== '' ? $lead['source'] : 'portal') . '.', $side === 'client' ? 'client' : 'system', $side === 'office' ? '' : 'Intake');

  if (!save_lead($lead)) return null;

  $notify = array_key_exists('notify', $opts) ? (bool)$opts['notify'] : ($side === 'client');
  if ($notify && function_exists('portal_notify')){
    $who = $lead['contact']['name'] !== '' ? $lead['contact']['name'] : 'Someone';
    $subj = 'New roofing enquiry - ' . ($lead['property']['address'] !== '' ? $lead['property']['address'] : $who);
    $plain = $who . " asked about a roof.\n"
      . 'Phone: ' . ($lead['contact']['phone'] ?: '-') . "\n"
      . 'Email: ' . ($lead['contact']['email'] ?: '-') . "\n"
      . 'Address: ' . ($lead['property']['address'] ?: '-') . "\n"
      . 'Lead: ' . $lead['id'] . "\n";
    if ($lead['enquiry']['message'] !== '') $plain .= "\n" . $lead['enquiry']['message'] . "\n";
    $base = defined('PORTAL_BASE_URL') ? rtrim((string)PORTAL_BASE_URL, '/') : '';
    $cta = $base !== '' ? [$base . '/leads.php?id=' . rawurlencode($lead['id']), 'Open lead'] : null;
    portal_notify($subj, $plain, [
      'heading' => defined('ROOF_BRAND') ? ROOF_BRAND : 'Wallaby Roofing',
      'sub' => 'New website enquiry',
      'intro' => 'A roofing enquiry just landed in the portal.',
      'rows' => [
        'Name' => $lead['contact']['name'] ?: '-',
        'Phone' => $lead['contact']['phone'] ?: '-',
        'Email' => $lead['contact']['email'] ?: '-',
        'Address' => $lead['property']['address'] ?: '-',
        'Lead id' => $lead['id'],
      ],
      'message' => $lead['enquiry']['message'] !== '' ? $lead['enquiry']['message'] : null,
      'cta' => $cta,
    ]);
  }
  return $lead;
}

/** Store one photo under the private leads dir. $photo: name, mime, data (raw bytes) or path. */
function lead_store_photo(&$lead, array $photo){
  $id = (string)($lead['id'] ?? '');
  if (!lead_valid_id($id)) return false;
  $dir = lead_private_dir($id);
  if (!is_dir($dir)) @mkdir($dir, 0750, true);
  $name = basename((string)($photo['name'] ?? 'photo.jpg'));
  $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name);
  if ($name === '' || $name[0] === '.') $name = 'photo.jpg';
  $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
  $allowed = defined('PORTAL_ALLOWED_EXT') ? PORTAL_ALLOWED_EXT : ['jpg','jpeg','png','webp','gif','heic','pdf','mp4','mov'];
  if (!in_array($ext, $allowed, true)) $name .= '.bin';
  $safe = substr(bin2hex(random_bytes(4)), 0, 8) . '_' . $name;
  $path = $dir . '/' . $safe;
  if (isset($photo['data'])){
    if (@file_put_contents($path, $photo['data']) === false) return false;
  } elseif (!empty($photo['path']) && is_file($photo['path'])){
    if (!@copy($photo['path'], $path)) return false;
  } else return false;
  @chmod($path, 0640);
  $lead['photos'][] = [
    'file' => $safe,
    'name' => $name,
    'mime' => (string)($photo['mime'] ?? 'application/octet-stream'),
    'bytes' => (int)@filesize($path),
    'ts' => time(),
  ];
  return true;
}

function lead_set_stage(&$lead, $stage, $lostReason = ''){
  if (!in_array($stage, LEAD_STAGES, true)) return false;
  $prev = $lead['stage'] ?? '';
  $lead['stage'] = $stage;
  if ($stage === 'lost') $lead['lost_reason'] = $lostReason;
  else $lead['lost_reason'] = '';
  if ($stage !== 'new' && empty($lead['replied'])) $lead['replied'] = time();   // A2: moved on = somebody answered
  lead_log($lead, 'stage', 'Stage ' . lead_stage_label($prev, $lead) . ' to ' . lead_stage_label($stage, $lead)
    . ($stage === 'lost' && $lostReason !== '' ? ' (' . (LEAD_LOST_REASONS[$lostReason] ?? $lostReason) . ')' : '') . '.', 'office');
  return true;
}

/**
 * Measure a lead property: geocode + optional solar + cache images under private leads dir.
 * Offline-safe: if Google helpers missing or no key, stores a manual stub.
 */
function lead_measure(&$lead, array $opts = []){
  $addr = trim((string)($lead['property']['formatted'] ?? ''));
  if ($addr === '') $addr = trim((string)($lead['property']['address'] ?? ''));
  if ($addr === '' && !empty($opts['address'])) $addr = trim((string)$opts['address']);
  if ($addr === '') return ['ok'=>false, 'error'=>'No address on this lead.'];

  $meas = ['source'=>'manual', 'address'=>$addr, 'checked_ts'=>time(), 'planes'=>[], 'squares'=>null, 'error'=>''];

  if (function_exists('roof_geocode') && function_exists('roof_ready') && roof_ready()){
    $geo = roof_geocode($addr);
    if (!empty($geo['ok'])){
      $lead['property']['lat'] = $geo['lat'];
      $lead['property']['lng'] = $geo['lng'];
      $lead['property']['formatted'] = $geo['formatted'] ?? $addr;
      $meas['lat'] = $geo['lat']; $meas['lng'] = $geo['lng'];
      $meas['formatted'] = $geo['formatted'] ?? $addr;
      $meas['precise'] = !empty($geo['precise']);
      $meas['source'] = 'geocode';
      // Cache aerial / street under private leads dir (not job DATA_DIR).
      if (function_exists('roof_aerial_url') && function_exists('roof_streetview_url') && function_exists('roof_http_get')){
        $pc = [
          'aerial' => roof_aerial_url($geo['lat'], $geo['lng']),
          'streetview' => roof_streetview_url($meas['formatted']),
        ];
        $pdir = lead_private_dir($lead['id']);
        if (!is_dir($pdir)) @mkdir($pdir, 0750, true);
        foreach (['aerial'=>'roof-aerial.jpg','streetview'=>'roof-street.jpg'] as $k=>$fn){
          $src = (string)($pc[$k] ?? '');
          if ($src === '' || strpos($src, 'https://') !== 0) continue;
          $r = roof_http_get($src, 20);
          if ((int)$r['code'] === 200 && strlen($r['body']) > 2000){
            if (@file_put_contents($pdir . '/' . $fn, $r['body']) !== false){
              @chmod($pdir . '/' . $fn, 0640);
              $meas[$k] = 'lead_file.php?id=' . rawurlencode($lead['id']) . '&f=' . rawurlencode($fn);
            }
          }
        }
      }
      if (!empty($opts['solar']) && function_exists('roof_solar') && function_exists('roof_sheet_from_solar')){
        $sol = roof_solar($geo['lat'], $geo['lng']);
        if (!empty($sol['ok'])){
          $sheet = roof_sheet_from_solar($sol['raw']);
          $meas = array_merge($meas, $sheet);
          $meas['source'] = 'solar';
        } else {
          $meas['error'] = (string)($sol['error'] ?? 'Solar lookup failed');
        }
      }
    } else {
      $meas['error'] = (string)($geo['error'] ?? 'Geocode failed');
    }
  } elseif (!empty($opts['manual'])){
    $meas = array_merge($meas, $opts['manual']);
    $meas['source'] = 'manual';
  }

  $lead['measurement'] = $meas;
  if (($lead['stage'] ?? '') === 'new' || ($lead['stage'] ?? '') === 'contacted'){
    $lead['stage'] = 'measured';
  }
  lead_log($lead, 'measure', 'Measurement stored (' . ($meas['source'] ?? 'manual') . ').', 'office');
  return ['ok'=>true, 'measurement'=>$meas];
}

/**
 * Convert lead to a portal job once. Refuses if already converted or duplicate job slug collision handled.
 * Requires create_job cap when called from UI (caller checks). Brand roof, template roof.
 */
function lead_convert_to_job(&$lead, &$err = null){
  $err = null;
  if (!empty($lead['job'])){
    $err = 'This lead already became job "' . $lead['job'] . '".';
    return null;
  }
  if (!function_exists('save_job') || !function_exists('save_jobs_index') || !function_exists('jobs_index') || !function_exists('slugify')){
    $err = 'Job helpers are not loaded.';
    return null;
  }

  $nameFrom = trim((string)($lead['property']['formatted'] ?? ''));
  if ($nameFrom === '') $nameFrom = trim((string)($lead['property']['address'] ?? ''));
  if ($nameFrom === '') $nameFrom = trim((string)($lead['contact']['name'] ?? ''));
  if ($nameFrom === '') $nameFrom = $lead['id'];

  $slug = slugify($nameFrom);
  $idx = jobs_index();
  while (in_array($slug, $idx, true)) $slug .= '-' . substr(bin2hex(random_bytes(2)), 0, 3);

  $job = [
    'name' => $nameFrom,
    'slug' => $slug,
    'brand' => 'roof',
    'created' => date('M j, Y'),
    'stage' => 'quote',
    'client' => (string)($lead['contact']['name'] ?? ''),
    'client_email' => (string)($lead['contact']['email'] ?? ''),
    'client_phone' => (string)($lead['contact']['phone'] ?? ''),
    'client_address' => (string)($lead['property']['address'] ?? ($lead['property']['formatted'] ?? '')),
    'clientkey' => bin2hex(random_bytes(6)),
    'teamkey' => bin2hex(random_bytes(6)),
    'permitkey' => bin2hex(random_bytes(6)),
    'sections' => [],
    'schedule' => [],
    'team' => [],
    'activity' => [],
    'address' => (string)($lead['property']['formatted'] ?? ($lead['property']['address'] ?? '')),
    'roof_lead' => $lead['id'],
  ];

  $tpl = (defined('PORTAL_TEMPLATES') && isset(PORTAL_TEMPLATES['roof']))
    ? PORTAL_TEMPLATES['roof']
    : ['secs' => [
        ['Quote & proposal', 'client'],
        ['Roof Replacement Agreement', 'client'],
        ['Site photos', 'all'],
        ['Measurements & aerials', 'team'],
        ['Insurance', 'team'],
        ['Progress photos', 'all'],
        ['Handover documents', 'client'],
      ]];
  foreach ($tpl['secs'] as $ts){
    $sec = ['id'=>bin2hex(random_bytes(4)), 'name'=>$ts[0], 'items'=>[]];
    if (($ts[1] ?? 'all') !== 'all') $sec['vis'] = $ts[1];
    $job['sections'][] = $sec;
  }

  if (function_exists('user_claim_job')){
    try { user_claim_job($job); } catch (Throwable $e) { /* job stands */ }
  }

  $idx[] = $slug;
  save_jobs_index($idx);
  save_job($job);

  if (function_exists('log_activity')){
    try {
      log_activity($job, 'crm', 'Converted from roofing lead ' . $lead['id'], 'Roofing CRM');
      save_job($job);
    } catch (Throwable $e) { /* job stands */ }
  }
  if (function_exists('ensure_job_links')){
    try { ensure_job_links($job); } catch (Throwable $e) { /* ok */ }
  }

  // Hand the measurement to the job in the shape the Roof tab (roof.php / roof_lib.php v13) reads:
  // images in DATA_DIR/<slug>/ served by roof_img.php, property_check as roof_property_check_build makes it,
  // and the solar sheet at $job['roof']['sheet'].
  $m = $lead['measurement'] ?? null;
  if (is_array($m) && !empty($m['lat']) && !empty($m['lng'])){
    $geo = ['lat'=>$m['lat'], 'lng'=>$m['lng'], 'formatted'=>$m['formatted'] ?? ($lead['property']['formatted'] ?? $job['address']), 'precise'=>!empty($m['precise']), 'place_id'=>''];
    $pc = function_exists('roof_property_check_build')
      ? roof_property_check_build($job, $geo)
      : ['address'=>$geo['formatted'], 'lat'=>$geo['lat'], 'lng'=>$geo['lng'], 'precise'=>$geo['precise'], 'checked_ts'=>time()];
    // Reuse the pictures already fetched for the lead rather than paying Google again.
    if (defined('DATA_DIR')){
      $srcDir = lead_private_dir($lead['id']);
      $dstDir = DATA_DIR . '/' . $slug;
      if (!is_dir($dstDir)) @mkdir($dstDir, 0755, true);
      foreach (['aerial'=>'roof-aerial.jpg','streetview'=>'roof-street.jpg'] as $k=>$fn){
        if (is_file($srcDir . '/' . $fn) && !is_file($dstDir . '/' . $fn)){
          if (@copy($srcDir . '/' . $fn, $dstDir . '/' . $fn)){
            @chmod($dstDir . '/' . $fn, 0644);
            $pc[$k] = 'roof_img.php?j=' . rawurlencode($slug) . '&t=' . ($k === 'aerial' ? 'aerial' : 'street') . '&v=' . time();
          }
        }
      }
    }
    $job['property_check'] = $pc;
    if (($m['source'] ?? '') === 'solar' && !empty($m['planes'])){
      $sheet = $m;
      foreach (['source','address','checked_ts','error','aerial','streetview','formatted','precise','lat','lng'] as $drop) unset($sheet[$drop]);
      $job['roof'] = is_array($job['roof'] ?? null) ? $job['roof'] : [];
      $job['roof']['sheet'] = $sheet;
    }
    save_job($job);
  }

  $lead['job'] = $slug;
  if (!in_array($lead['stage'] ?? '', ['won','lost'], true)) $lead['stage'] = 'quoted';
  lead_log($lead, 'convert', 'Converted to job ' . $slug . '.', 'office');
  save_lead($lead);
  return $job;
}

function lead_soft_delete($id){
  $lead = load_lead($id); if (!$lead) return false;
  $path = lead_data_dir() . '/' . $id . '/lead.json';
  if (function_exists('portal_trash')) portal_trash($path);
  else {
    $t = (defined('DATA_DIR') ? DATA_DIR : (__DIR__.'/data')) . '/_trash';
    if (!is_dir($t)) @mkdir($t, 0755, true);
    @rename($path, $t . '/lead-' . $id . '-' . time() . '.json');
  }
  $idx = array_values(array_filter(leads_index(), fn($x) => $x !== $id));
  save_leads_index($idx);
  if (function_exists('lead_summary_drop')) lead_summary_drop($id);   // A2
  if (function_exists('lead_trash_note')) lead_trash_note($lead);     // A2: so the Odoo import never brings it back
  return true;
}

function lead_quote_due_open(){
  $now = time();
  $out = [];
  foreach (leads_visible() as $L){
    if (in_array($L['stage'] ?? '', ['won','lost'], true)) continue;
    if (!empty($L['job'])) continue;
    $due = (int)($L['quote_due'] ?? 0);
    if ($due && $due <= $now + 86400) $out[] = $L;
  }
  usort($out, fn($a,$b) => ((int)($a['quote_due'] ?? 0)) <=> ((int)($b['quote_due'] ?? 0)));
  return $out;
}

function lead_counts_by_stage($leads = null){
  $leads = $leads ?? leads_visible();
  $c = array_fill_keys(LEAD_STAGES, 0);
  foreach ($leads as $L){
    $s = $L['stage'] ?? 'new';
    if (!isset($c[$s])) $c[$s] = 0;
    $c[$s]++;
  }
  return $c;
}

// ============================================================================================================
// A2 (2026-10-06): every website form is a lead here too. Winston: "every website form also creates a lead in
// the portal" (Odoo keeps getting its copy). One model with the roofing leads above; what differs:
//   - id lead-YYYYMMDD-xxxx, 'site' (pools, homes, dadu, deck, land), 'group' (customer or trade)
//   - the same person sending another form on the same site joins their open lead (email first, then phone)
//   - 'forms': every form they sent; 'web': the pages they looked at before and after, from Matomo
//   - 'replied': 0 means waiting for a reply (the menu count)
//   - who sees them: the owner, plus anyone switched on for that site on the Analytics screen
// Nothing here e-mails anybody: the website already e-mails info@ for every form.
// ============================================================================================================

if (!defined('LEAD_SITES')) define('LEAD_SITES', [
  'pools' => ['name' => 'Wallaby Pools',            'short' => 'Pools',          'mtm' => 1, 'brand' => 'pools', 'host' => 'wallabypools.com',            'odoo' => 'Wallaby Pools',            'job' => 'pool job'],
  'homes' => ['name' => 'Wallaby Homes',            'short' => 'Homes',          'mtm' => 2, 'brand' => 'homes', 'host' => 'wallabyhomes.com',            'odoo' => 'Wallaby Homes',            'job' => 'Homes job'],
  'dadu'  => ['name' => 'Nashville Backyard Homes', 'short' => 'Backyard Homes', 'mtm' => 3, 'brand' => 'homes', 'host' => 'nashvillebackyardhomes.com',  'odoo' => 'Nashville Backyard Homes', 'job' => 'Homes job'],
  'deck'  => ['name' => 'Deck Builder Nashville',   'short' => 'Deck Builder',   'mtm' => 4, 'brand' => 'homes', 'host' => 'deckbuildernashvilletn.com',  'odoo' => 'Wallaby Decks',            'job' => 'Homes job'],
  'land'  => ['name' => 'Wallaby Land Works',       'short' => 'Land Works',     'mtm' => 5, 'brand' => 'homes', 'host' => 'wallabylandworks.com',        'odoo' => 'Wallaby Land Works',       'job' => 'Homes job'],
  'roof'  => ['name' => 'Wallaby Roofing',          'short' => 'Roofing',        'mtm' => 2, 'brand' => 'roof',  'host' => 'wallabyhomes.com',            'odoo' => 'Wallaby Roofing',          'job' => 'roof job'],
]);

function lead_site($lead){
  $s = is_array($lead) ? (string)($lead['site'] ?? '') : '';
  return ($s !== '' && isset(LEAD_SITES[$s])) ? $s : 'roof';
}
function lead_site_info($lead){ return LEAD_SITES[is_array($lead) ? lead_site($lead) : (isset(LEAD_SITES[(string)$lead]) ? (string)$lead : 'roof')]; }
function lead_is_site($lead){ return lead_site($lead) !== 'roof'; }

// May this login see website leads of this site? Owner always; others only when switched on for the site.
function lead_site_allowed($site, $u = null){
  $u = $u ?? (function_exists('current_user') ? current_user() : null);
  if (!$u) return false;
  $mtm = (int)(LEAD_SITES[$site]['mtm'] ?? 0);
  if (function_exists('an_sites_for')) return in_array($mtm, an_sites_for($u), true);
  return ($u['role'] ?? '') === 'owner' || !empty($u['passcode']);
}
// The website sites this login may see (keys of LEAD_SITES, roof never listed here).
function lead_sites_for($u = null){
  $out = [];
  foreach (LEAD_SITES as $k => $s) if ($k !== 'roof' && lead_site_allowed($k, $u)) $out[] = $k;
  return $out;
}
// Who may see the browsing history (pages before the form): the same switch as Analytics, for that site.
function lead_can_see_web($lead, $u = null){
  $mtm = (int)(lead_site_info($lead)['mtm'] ?? 0);
  return function_exists('an_sites_for') && in_array($mtm, an_sites_for($u), true);
}

function lead_waiting($lead){
  return lead_is_site($lead) && ($lead['stage'] ?? 'new') === 'new' && empty($lead['replied']) && empty($lead['job']) && empty($lead['deleted']);
}

// ---------------------------------------------------------------- the quick list (data/leads-summary.json)
// One small row per lead so the menu count and the list never open every lead file. Rebuilt from the leads
// themselves when it is missing or out of date, so deleting it is always safe.

function lead_summary_file(){ return (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/data')) . '/leads-summary.json'; }

function lead_summary_row($L){
  $f = (array)($L['forms'] ?? []); $last = $f ? $f[count($f) - 1] : [];
  return [
    'id' => (string)$L['id'], 'site' => lead_site($L), 'group' => (string)($L['group'] ?? 'customer'),
    'stage' => (string)($L['stage'] ?? 'new'), 'created' => (int)($L['created'] ?? 0),
    'last' => (int)($last['ts'] ?? ($L['created'] ?? 0)), 'replied' => (int)($L['replied'] ?? 0),
    'name' => (string)($L['contact']['name'] ?? ''), 'email' => (string)($L['contact']['email'] ?? ''), 'phone' => (string)($L['contact']['phone'] ?? ''),
    'address' => (string)($L['property']['address'] ?? ''), 'nforms' => max(1, count($f)),
    'form' => (string)($last['form'] ?? (lead_site($L) === 'roof' ? (string)($L['enquiry']['fields']['Service'] ?? 'Roof replacement') : ($L['source'] ?? ''))),
    'via' => (string)($L['web']['via'] ?? ''), 'via_key' => (string)($L['web']['via_key'] ?? ''), 'job' => (string)($L['job'] ?? ''),
    'asg' => (string)($L['assigned_to'] ?? ''), 'dupe_of' => (string)($L['dupe_of'] ?? ''), 'vid' => (string)($L['web']['vid'] ?? ''),
    'mtm' => (int)($L['web']['site_id'] ?? 0), 'odoo' => (int)($L['odoo']['lead_id'] ?? 0), 'quote_due' => (int)($L['quote_due'] ?? 0),
    'odoo_ids' => array_values(array_unique(array_filter(array_merge([(int)($L['odoo']['lead_id'] ?? 0)], array_map(fn($x) => (int)($x['odoo'] ?? 0), $f))))),
    'vids' => array_values(array_unique(array_filter(array_merge([(string)($L['web']['vid'] ?? ''), lead_parse_matomo_url($L['enquiry']['matomo'] ?? '')[0]], array_map(fn($x) => (string)($x['vid'] ?? ''), $f))))),
  ];
}

function lead_summary_all(){
  static $memo = null;
  $f = lead_summary_file();
  $mt = is_file($f) ? (int)@filemtime($f) . ':' . (int)@filesize($f) : '';
  if ($memo !== null && $memo[0] === $mt) return $memo[1];
  $j = $mt !== '' ? json_decode((string)@file_get_contents($f), true) : null;
  $ok = is_array($j) && (int)($j['v'] ?? 0) === 4 && is_array($j['rows'] ?? null) && (int)($j['n'] ?? -1) === count(leads_index());
  if (!$ok){
    $rows = [];
    foreach (leads_index() as $id){ $L = load_lead($id); if ($L) $rows[$id] = lead_summary_row($L); }
    $j = ['v' => 4, 'n' => count(leads_index()), 'rows' => $rows];
    lead_summary_write($j);
    clearstatcache();
    $mt = is_file($f) ? (int)@filemtime($f) . ':' . (int)@filesize($f) : '';
  }
  $memo = [$mt, $j['rows']];
  return $j['rows'];
}

function lead_summary_write($j){
  if (function_exists('portal_write_json')) return portal_write_json(lead_summary_file(), $j);
  return @file_put_contents(lead_summary_file(), json_encode($j), LOCK_EX) !== false;
}

function lead_summary_lock($fn){
  $lf = (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/data')) . '/.leads-summary.lock';
  $h = @fopen($lf, 'c');
  if ($h) flock($h, LOCK_EX);
  try { return $fn(); } finally { if ($h){ flock($h, LOCK_UN); fclose($h); } }
}

function lead_summary_put($L){
  lead_summary_lock(function() use ($L){
    $f = lead_summary_file();
    $j = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    if (!is_array($j) || (int)($j['v'] ?? 0) !== 4 || !is_array($j['rows'] ?? null)) return;   // rebuilt on next read
    $j['rows'][(string)$L['id']] = lead_summary_row($L);
    $j['n'] = count(leads_index());
    lead_summary_write($j);
  });
}

function lead_summary_drop($id){
  lead_summary_lock(function() use ($id){
    $f = lead_summary_file();
    $j = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    if (!is_array($j) || !is_array($j['rows'] ?? null)) return;
    unset($j['rows'][(string)$id]);
    $j['n'] = count(leads_index());
    lead_summary_write($j);
  });
}

// Rows this login may see, newest activity first. $f: site, group, stage ('open' = not won/lost), q (search).
function leads_rows($u = null, array $f = []){
  $u = $u ?? (function_exists('current_user') ? current_user() : null);
  $sites = array_flip(lead_sites_for($u));
  $roof = function_exists('user_can') ? user_can('roof_leads', $u) : true;
  $q = strtolower(trim((string)($f['q'] ?? '')));
  $qd = preg_replace('/\D+/', '', $q);
  $out = [];
  foreach (lead_summary_all() as $r){
    if ($r['site'] === 'roof'){
      if (!$roof) continue;
      if (!lead_can_see(['site' => 'roof', 'assigned_to' => $r['asg']], $u)) continue;
    } elseif (!isset($sites[$r['site']])) continue;
    if (!empty($f['site']) && $r['site'] !== $f['site']) continue;
    if (!empty($f['group']) && $r['group'] !== $f['group']) continue;
    $st = (string)($f['stage'] ?? '');
    if ($st === 'open' && in_array($r['stage'], ['won', 'lost'], true)) continue;
    if ($st !== '' && $st !== 'open' && $st !== 'all' && $r['stage'] !== $st) continue;
    if ($q !== ''){
      $hay = strtolower($r['name'] . ' ' . $r['email'] . ' ' . $r['address'] . ' ' . $r['form']);
      $hit = strpos($hay, $q) !== false || (strlen($qd) >= 4 && strpos(preg_replace('/\D+/', '', $r['phone']), $qd) !== false);
      if (!$hit) continue;
    }
    $r['waiting'] = $r['site'] !== 'roof' && $r['stage'] === 'new' && !$r['replied'] && $r['job'] === '';
    $out[] = $r;
  }
  usort($out, fn($a, $b) => max($b['last'], $b['created']) <=> max($a['last'], $a['created']));
  return $out;
}

function lead_waiting_count($u = null){
  static $memo = [];
  $k = (string)(($u ?? (function_exists('current_user') ? current_user() : null))['id'] ?? '');
  if (isset($memo[$k])) return $memo[$k];
  $n = 0; foreach (leads_rows($u, ['stage' => 'new']) as $r) if ($r['waiting']) $n++;
  return $memo[$k] = $n;
}

// ---------------------------------------------------------------- reading a website form

// "New pool inquiry, wallabypools.com (Contact page)" -> "Pool inquiry (Contact page)"
function lead_form_label($subject, $site = ''){
  $s = trim((string)$subject);
  if ($s === '') return 'Website form';
  $s = preg_replace('/\b(?:www\.)?[a-z0-9-]+\.(?:com|net|org)(?:\/[A-Za-z0-9\/._-]*)?/i', '', $s);
  $s = preg_replace('/^\s*new\s+/i', '', $s);
  $s = preg_replace('/\s*,\s*(?=\(|$)/', ' ', $s);
  $s = preg_replace('/\s*,\s*,/', ',', $s);
  $s = trim(preg_replace('/\s+/', ' ', $s), " ,-");
  $s = preg_replace_callback('/\b[A-Z]{3,}\b/', fn($m) => strtolower($m[0]), $s);   // ROOF REPLACEMENT -> roof replacement
  $s = str_replace(['DADU', 'dadu'], 'DADU', $s);
  return $s === '' ? 'Website form' : mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1);
}

// Trade or job, not a customer: partnership inquiries, subcontractors, people looking for work.
function lead_group_for(array $fields, $form){
  $f = strtolower((string)$form);
  if (preg_match('/partnership|subcontractor|trade partner|job application|work opportunit/', $f)) return 'trade';
  foreach ($fields as $k => $v){
    $k = strtolower((string)$k); $v = strtolower((string)$v);
    if ($k === 'partnershiptype' && $v !== '') return 'trade';
    if ($k === 'role' && preg_match('/subcontractor|trade|partner/', $v)) return 'trade';
  }
  return 'customer';
}

// The open lead of the same person on the same site: email first, then phone. '' when none.
function lead_find_same_person($site, $email, $phone, $exceptId = ''){
  $email = lead_norm_email($email); $phone = lead_norm_phone($phone);
  $byPhone = '';
  foreach (lead_summary_all() as $r){
    if ($r['site'] !== $site || $r['id'] === $exceptId || $r['dupe_of'] !== '') continue;
    if ($email !== '' && lead_norm_email($r['email']) === $email) return $r['id'];
    if ($byPhone === '' && strlen($phone) >= 10 && lead_norm_phone($r['phone']) === $phone) $byPhone = $r['id'];
  }
  return $byPhone;
}

// Pull the Matomo visitor id and site out of the profile link submit.php sends (also in Odoo descriptions).
function lead_parse_matomo_url($u){
  $u = (string)$u; $vid = ''; $sid = 0;
  if (preg_match('/[?&]visitorId=([0-9a-f]{16})\b/i', $u, $m)) $vid = strtolower($m[1]);
  if (preg_match('/[?&]idSite=(\d+)/i', $u, $m)) $sid = (int)$m[1];
  return [$vid, $sid];
}

/**
 * A website form arrives (intake.php, kind=lead). Creates a lead, or joins the person's lead on the same site.
 * $in: name, email, phone, street, message, page, matomo, source, fields[], meta{site, form, mtm_vid, mtm_site,
 *      referer, requested}. $photos: name, mime, data (raw) or path. Returns the lead, with '_merged' => true
 * when it joined an existing one. Never e-mails anybody.
 */
function lead_intake_site(array $in, array $photos = []){
  $meta = is_array($in['meta'] ?? null) ? $in['meta'] : [];
  $site = (string)($meta['site'] ?? '');
  if (!isset(LEAD_SITES[$site]) || $site === 'roof') return null;
  $now = time();
  $fields = [];
  if (is_array($in['fields'] ?? null)){
    $n = 0;
    foreach ($in['fields'] as $k => $v){
      if (!is_string($k) || (!is_string($v) && !is_numeric($v))) continue;
      $k = trim(mb_substr(preg_replace('/[^A-Za-z0-9 _\/-]/', '', $k), 0, 40));
      $v = trim(mb_substr((string)$v, 0, 500));
      if ($k === '' || $v === '' || in_array($k, ['Name', 'Phone', 'Email', 'Address', 'Details'], true)) continue;
      $fields[$k] = $v;
      if (++$n >= 30) break;
    }
  }
  $form = lead_form_label((string)($meta['form'] ?? ''), $site);
  if (($meta['requested'] ?? '') !== '' && stripos($form, 'request') === false && stripos($form, 'download') === false) $form .= ' (asked for ' . mb_substr((string)$meta['requested'], 0, 80) . ')';
  [$vid, $sid] = lead_parse_matomo_url($in['matomo'] ?? '');
  if (preg_match('/^[0-9a-f]{16}$/i', (string)($meta['mtm_vid'] ?? ''))){ $vid = strtolower((string)$meta['mtm_vid']); $sid = (int)($meta['mtm_site'] ?? $sid); }
  if (!$sid) $sid = (int)LEAD_SITES[$site]['mtm'];
  $message = trim(mb_substr((string)($in['message'] ?? ''), 0, 4000));
  $page = trim(mb_substr((string)($in['page'] ?? ''), 0, 300));
  $entry = ['ts' => $now, 'site' => $site, 'form' => $form, 'page' => $page, 'message' => mb_substr($message, 0, 600), 'fields' => $fields,
    'referer' => trim(mb_substr((string)($meta['referer'] ?? ''), 0, 300)), 'vid' => $vid];

  $email = trim(mb_substr((string)($in['email'] ?? ''), 0, 160));
  $phone = trim(mb_substr((string)($in['phone'] ?? ''), 0, 40));
  $same = lead_find_same_person($site, $email, $phone);
  if ($same !== '' && ($L = load_lead($same))){
    $L['forms'][] = $entry;
    if (count($L['forms']) > 50) $L['forms'] = array_slice($L['forms'], -50);
    foreach (['name' => trim(mb_substr((string)($in['name'] ?? ''), 0, 120)), 'email' => $email, 'phone' => $phone] as $k => $v)
      if ($v !== '' && trim((string)($L['contact'][$k] ?? '')) === '') $L['contact'][$k] = $v;
    $addr = trim(mb_substr((string)($in['street'] ?? ''), 0, 200));
    if ($addr !== '' && trim((string)($L['property']['address'] ?? '')) === '') $L['property']['address'] = $addr;
    foreach ($fields as $k => $v) $L['enquiry']['fields'][$k] = $v;
    if ($vid !== '' && empty($L['web']['vid'])){ $L['web']['vid'] = $vid; $L['web']['site_id'] = $sid; }
    if (!in_array($L['stage'] ?? 'new', ['won'], true)) $L['replied'] = 0;   // they wrote again: waiting for a reply
    lead_log($L, 'form', 'Sent another form: ' . $form . '.', 'client', 'Website');
    if (!empty($meta['files_skipped'])) lead_log($L, 'files', (int)$meta['files_skipped'] . ' file(s) were too big for the portal copy. They are in the website e-mail and in Odoo.', 'system', 'Website');
    $L['web']['checked'] = 0;   // look at the pages again
    $nP = 0; foreach ($photos as $ph){ if (is_array($ph) && lead_store_photo($L, $ph)) $nP++; }
    if (!save_lead($L)) return null;
    $L['_merged'] = true; $L['_photos'] = $nP;
    return $L;
  }

  $L = lead_blank(lead_new_id($now, 'lead'), $site);
  $L['brand'] = (string)LEAD_SITES[$site]['brand'];
  $L['group'] = lead_group_for($fields, (string)($meta['form'] ?? ''));
  $L['source'] = 'Website';
  $L['source_detail'] = LEAD_SITES[$site]['host'];
  $L['contact'] = ['name' => trim(mb_substr((string)($in['name'] ?? ''), 0, 120)), 'email' => $email, 'phone' => $phone];
  $L['property']['address'] = trim(mb_substr((string)($in['street'] ?? ''), 0, 200));
  $L['enquiry'] = ['message' => $message, 'page' => $page, 'matomo' => trim(mb_substr((string)($in['matomo'] ?? ''), 0, 300)), 'fields' => $fields];
  $L['quote_due'] = 0;   // the 24-hour quote clock is a roofing thing
  $L['forms'] = [$entry];
  $L['web'] = ['vid' => $vid, 'site_id' => $sid, 'checked' => 0, 'via' => '', 'via_key' => '', 'visits' => []];
  $L['odoo'] = [];
  lead_log($L, 'created', 'Form came in from ' . LEAD_SITES[$site]['host'] . ': ' . $form . '. Odoo gets its own copy.', 'client', 'Website');
  if (!empty($meta['files_skipped'])) lead_log($L, 'files', (int)$meta['files_skipped'] . ' file(s) were too big for the portal copy. They are in the website e-mail and in Odoo.', 'system', 'Website');
  if (!save_lead($L)) return null;
  $nP = 0; foreach ($photos as $ph){ if (is_array($ph) && lead_store_photo($L, $ph)) $nP++; }
  if ($nP) save_lead($L);
  $L['_photos'] = $nP;
  return $L;
}

// Somebody answered them (button on the screen, a note, or a stage move).
function lead_mark_replied(&$lead, $text = ''){
  if (empty($lead['replied'])) $lead['replied'] = time();
  if (($lead['stage'] ?? 'new') === 'new') $lead['stage'] = 'contacted';
  lead_log($lead, 'replied', $text !== '' ? $text : 'You replied.', 'office');
}

// Other portal records for the same person (by email or phone): other leads, jobs, trade partners, applicants.
function lead_related($lead){
  $email = lead_norm_email($lead['contact']['email'] ?? ''); $phone = lead_norm_phone($lead['contact']['phone'] ?? '');
  if ($email === '' && strlen($phone) < 10) return [];
  $same = function($e, $p) use ($email, $phone){ return ($email !== '' && lead_norm_email($e) === $email) || (strlen($phone) >= 10 && lead_norm_phone($p) === $phone); };
  $out = [];
  foreach (lead_summary_all() as $r){
    if ($r['id'] === ($lead['id'] ?? '') || !$same($r['email'], $r['phone'])) continue;
    if (!lead_can_see(['site' => $r['site'], 'assigned_to' => $r['asg']])) continue;
    $out[] = ['kind' => 'lead', 'label' => (LEAD_SITES[$r['site']]['short'] ?? 'Lead') . ' lead: ' . ($r['form'] !== '' ? $r['form'] : $r['id']), 'url' => 'leads.php?id=' . rawurlencode($r['id'])];
  }
  if (function_exists('jobs_index') && function_exists('load_job')){
    foreach (jobs_index() as $slug){
      $j = load_job(is_array($slug) ? (string)($slug['slug'] ?? '') : (string)$slug); if (!$j) continue;
      if (function_exists('user_can_open_job') && !user_can_open_job($j)) continue;
      if ($same($j['client_email'] ?? '', $j['client_phone'] ?? '') || (function_exists('mc1_on_job') && mc1_on_job($j) && array_filter(array_slice(mc1_people($j), 1), fn($mc1Q) => $same($mc1Q['email'], $mc1Q['phone'])))) $out[] = ['kind' => 'job', 'label' => 'Job: ' . (string)($j['name'] ?? $j['slug']), 'url' => 'admin.php?job=' . rawurlencode((string)$j['slug'])];   // MC1: any client
    }
  }
  if (function_exists('partners_index') && function_exists('load_partner') && function_exists('user_can') && user_can('partners')){
    foreach (partners_index() as $id){ $p = load_partner($id); if (!$p || !empty($p['deleted'])) continue;
      if ($same($p['contact']['email'] ?? '', $p['contact']['phone'] ?? '')) $out[] = ['kind' => 'partner', 'label' => 'Trade partner: ' . (trim((string)($p['company'] ?? '')) ?: (string)($p['contact']['name'] ?? '')), 'url' => 'partners.php?id=' . rawurlencode((string)$id)]; }
  }
  return array_slice($out, 0, 8);
}

/**
 * Make a portal job from a website lead, the same way Ready to Quote makes one from Odoo: named after the
 * address, stage quote, no sections yet. Links both ways. Refuses a second time.
 */
function lead_convert_site_job(&$lead, &$err = null){
  $err = null;
  if (!empty($lead['job'])){ $err = 'This lead already became job "' . $lead['job'] . '".'; return null; }
  if (!function_exists('save_job') || !function_exists('save_jobs_index') || !function_exists('jobs_index') || !function_exists('slugify')){ $err = 'Job helpers are not loaded.'; return null; }
  $brand = (string)(lead_site_info($lead)['brand'] ?? 'homes');
  if (defined('PORTAL_BRANDS') && !isset(PORTAL_BRANDS[$brand])) $brand = isset(PORTAL_BRANDS['homes']) ? 'homes' : (string)array_key_first(PORTAL_BRANDS);
  $nameFrom = trim((string)($lead['property']['address'] ?? ''));
  if ($nameFrom === '') $nameFrom = trim((string)($lead['contact']['name'] ?? ''));
  if ($nameFrom === '') $nameFrom = (string)$lead['id'];
  $base = slugify($nameFrom); if ($base === '' || (function_exists('valid_slug') && !valid_slug($base))) $base = 'job';
  $taken = array_flip(array_map('strval', jobs_index()));
  $slug = $base; for ($n = 2; isset($taken[$slug]) && $n < 200; $n++) $slug = $base . '-' . $n;
  if (isset($taken[$slug])) $slug = $base . '-' . substr(bin2hex(random_bytes(3)), 0, 4);
  $job = [
    'name' => $nameFrom, 'slug' => $slug, 'brand' => $brand, 'created' => time(), 'updated' => time(), 'stage' => 'quote',
    'client' => (string)($lead['contact']['name'] ?? ''), 'client_email' => (string)($lead['contact']['email'] ?? ''),
    'client_phone' => (string)($lead['contact']['phone'] ?? ''), 'client_address' => (string)($lead['property']['address'] ?? ''),
    'clientkey' => bin2hex(random_bytes(6)), 'teamkey' => bin2hex(random_bytes(6)), 'permitkey' => bin2hex(random_bytes(6)),
    'sections' => [], 'schedule' => [], 'team' => [], 'activity' => [],
    'lead' => (string)$lead['id'],
  ];
  if (!empty($lead['odoo']['lead_id'])) $job['odoo'] = ['lead_id' => (int)$lead['odoo']['lead_id'], 'title' => (string)($lead['odoo']['title'] ?? ''), 'value' => 0, 'pulled' => time()];
  if (function_exists('user_claim_job')){ try { user_claim_job($job); } catch (Throwable $e) { /* job stands */ } }
  $idx = jobs_index(); if (!in_array($slug, $idx, true)){ $idx[] = $slug; save_jobs_index($idx); }
  if (function_exists('cph_new_job')) $job = cph_new_job($job);   // CP2a: a Pools or Homes job copies its brand's client-home defaults now
  if (!save_job($job)){ $err = 'The job could not be saved.'; return null; }
  try { if (function_exists('log_activity')){ log_activity($job, 'crm', 'Made from website lead ' . $lead['id'] . ' (' . lead_site_info($lead)['short'] . ')', 'Leads'); save_job($job); } } catch (Throwable $e) { /* job stands */ }
  try { if (function_exists('ensure_job_links')) ensure_job_links($job); } catch (Throwable $e) { /* job stands */ }
  $lead['job'] = $slug;
  if (!in_array($lead['stage'] ?? '', ['won', 'lost', 'quoted', 'contract_sent'], true)) $lead['stage'] = 'quoted';
  if (empty($lead['replied'])) $lead['replied'] = time();
  lead_log($lead, 'convert', 'Made it a job: ' . $slug . '.', 'office');
  save_lead($lead);
  return $job;
}

// ---------------------------------------------------------------- the pages they looked at (Matomo)

// Turn Matomo's visits into what the lead page shows. Newest first.
function lead_web_shape(array $visits, $siteHost){
  $out = [];
  foreach (array_slice($visits, 0, 12) as $v){
    if (!is_array($v)) continue;
    $pages = []; $form = false;
    foreach ((array)($v['actionDetails'] ?? []) as $a){
      if (($a['type'] ?? '') === 'event' && ($a['eventCategory'] ?? '') === 'Lead'){ $form = true; $pages[] = ['form' => 1, 'path' => function_exists('an_path') ? an_path('', (string)($a['url'] ?? '')) : '']; continue; }
      if (($a['type'] ?? '') !== 'action') continue;
      $path = function_exists('an_path') ? an_path('', (string)($a['url'] ?? '')) : (string)parse_url((string)($a['url'] ?? ''), PHP_URL_PATH);
      if (strpos($path, '/portal/') === 0) continue;
      $pages[] = ['path' => $path, 'name' => function_exists('an_page_name') ? an_page_name($path) : $path, 'secs' => (int)($a['timeSpent'] ?? 0)];
      if (count($pages) >= 30) break;
    }
    $out[] = [
      'ts' => (int)($v['firstActionTimestamp'] ?? ($v['serverTimestamp'] ?? 0)),
      'via' => function_exists('an_via') ? an_via($v) : (string)($v['referrerName'] ?? ''),
      'via_key' => (string)($v['referrerType'] ?? ''),
      'secs' => (int)($v['visitDuration'] ?? 0),
      'city' => trim((string)($v['city'] ?? '') . ((string)($v['regionCode'] ?? '') !== '' && (string)($v['city'] ?? '') !== '' ? ', ' . $v['regionCode'] : '')),
      'device' => (string)($v['deviceType'] ?? ''),
      'form' => $form, 'pages' => $pages,
    ];
  }
  return $out;
}

// Refresh the lead's browsing history from Matomo (one call). Kept on the lead so the page opens fast and the
// history survives if Matomo ever trims old visits. Best effort: on any trouble the old copy stays.
function lead_web_refresh(&$lead, $force = false, $timeout = 30){
  $vid = (string)($lead['web']['vid'] ?? '');
  if (!preg_match('/^[0-9a-f]{16}$/', $vid) || !function_exists('an_api_bulk')) return false;
  $checked = (int)($lead['web']['checked'] ?? 0);
  if (!$force && $checked && time() - $checked < 1800) return false;
  $sid = (int)($lead['web']['site_id'] ?? 0) ?: (int)(lead_site_info($lead)['mtm'] ?? 0);
  $res = an_api_bulk([['method' => 'Live.getLastVisitsDetails', 'idSite' => $sid, 'segment' => 'visitorId==' . $vid, 'filter_limit' => 12]], null, $err, (int)$timeout);
  if (!is_array($res) || !isset($res[0]) || !is_array($res[0]) || (($res[0]['result'] ?? '') === 'error')) return false;
  $lead['web']['visits'] = lead_web_shape($res[0], (string)(lead_site_info($lead)['host'] ?? ''));
  $lead['web']['checked'] = time();
  lead_web_set_via($lead);
  return true;
}

// How they found us: the referrer of the visit in which they sent their first form (else their first visit).
function lead_web_set_via(&$lead){
  $visits = (array)($lead['web']['visits'] ?? []);
  $pick = null;
  foreach ($visits as $v) if (!empty($v['form'])) $pick = $v;   // newest first, so the last match is the earliest form visit
  if (!$pick && $visits) $pick = $visits[count($visits) - 1];
  if ($pick){ $lead['web']['via'] = (string)$pick['via']; $lead['web']['via_key'] = (string)$pick['via_key']; }
}

// The same for many leads in one Matomo request (the Odoo import and the list).
function lead_web_refresh_many(array $ids, $max = 40){
  if (!function_exists('an_api_bulk')) return 0;
  $calls = []; $map = [];
  foreach ($ids as $id){
    $L = load_lead($id); if (!$L) continue;
    $vid = (string)($L['web']['vid'] ?? ''); if (!preg_match('/^[0-9a-f]{16}$/', $vid)) continue;
    $sid = (int)($L['web']['site_id'] ?? 0) ?: (int)(lead_site_info($L)['mtm'] ?? 0);
    $calls[] = ['method' => 'Live.getLastVisitsDetails', 'idSite' => $sid, 'segment' => 'visitorId==' . $vid, 'filter_limit' => 12];
    $map[] = $id;
    if (count($calls) >= $max) break;
  }
  if (!$calls) return 0;
  $res = an_api_bulk($calls, null, $err);
  if (!is_array($res)) return 0;
  $n = 0;
  foreach ($map as $i => $id){
    $v = $res[$i] ?? null; if (!is_array($v) || (($v['result'] ?? '') === 'error')) continue;
    $L = load_lead($id); if (!$L) continue;
    $L['web']['visits'] = lead_web_shape($v, (string)(lead_site_info($L)['host'] ?? ''));
    $L['web']['checked'] = time();
    lead_web_set_via($L);
    if (save_lead($L)) $n++;
  }
  return $n;
}

// A short line about the visits: "3 visits in 6 days, 7 pages, about 11 minutes"
function lead_web_summary($lead){
  $v = (array)($lead['web']['visits'] ?? []);
  if (!$v) return '';
  $pages = 0; $secs = 0; $first = PHP_INT_MAX; $last = 0;
  foreach ($v as $x){ foreach ((array)$x['pages'] as $p) if (empty($p['form'])) $pages++; $secs += (int)$x['secs']; $first = min($first, (int)$x['ts']); $last = max($last, (int)$x['ts']); }
  $days = $first < PHP_INT_MAX ? max(1, (int)ceil(($last - $first) / 86400)) : 1;
  $n = count($v);
  $t = $n . ' visit' . ($n === 1 ? '' : 's') . ($n > 1 ? ' in ' . $days . ' day' . ($days === 1 ? '' : 's') : '') . ', ' . $pages . ' page' . ($pages === 1 ? '' : 's');
  if ($secs >= 60) $t .= ', about ' . (int)round($secs / 60) . ' minute' . ((int)round($secs / 60) === 1 ? '' : 's') . ' in all';
  return $t;
}

// "Also in Odoo": find the Odoo lead by email once and remember it. Owner and staff only (they see Odoo).
function lead_odoo_link(&$lead){
  if (!empty($lead['odoo']['url'])) return (string)$lead['odoo']['url'];
  if (!empty($lead['odoo']['lead_id']) && function_exists('odoo_lead_url')) return (string)odoo_lead_url((int)$lead['odoo']['lead_id']);
  $email = trim((string)($lead['contact']['email'] ?? ''));
  if ($email === '' || !empty($lead['odoo']['looked'])) return '';
  $lead['odoo']['looked'] = time();
  if (!function_exists('odoo_call') && is_file(__DIR__ . '/odoo_lib.php')) require_once __DIR__ . '/odoo_lib.php';
  if (!function_exists('odoo_call') || (function_exists('odoo_enabled') && !odoo_enabled())) return '';
  try { $r = odoo_call('crm.lead', 'search_read', [[['email_from', '=ilike', $email]]], ['fields' => ['id', 'name'], 'limit' => 1, 'order' => 'id desc'], $e); }
  catch (Throwable $e) { return ''; }
  if (!is_array($r) || !$r) return '';
  $lead['odoo']['lead_id'] = (int)$r[0]['id']; $lead['odoo']['title'] = (string)$r[0]['name'];
  $lead['odoo']['url'] = function_exists('odoo_lead_url') ? (string)odoo_lead_url((int)$r[0]['id']) : '';
  return (string)$lead['odoo']['url'];
}

// A2: remember what was deleted (Odoo ids, site, e-mail, phone) so "Check Odoo again" never brings a deleted lead back.
function lead_trash_file(){ return (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/data')) . '/leads-deleted.json'; }
function lead_trash_list(){
  $f = lead_trash_file();
  $j = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
  return is_array($j) ? $j : [];
}
function lead_trash_note($L){
  if (!is_array($L)) return;
  $row = lead_summary_row($L);
  $list = lead_trash_list();
  $list[] = ['id' => $row['id'], 'site' => $row['site'], 'email' => lead_norm_email($row['email']), 'phone' => lead_norm_phone($row['phone']), 'odoo_ids' => $row['odoo_ids'], 'ts' => time()];
  if (count($list) > 2000) $list = array_slice($list, -2000);
  if (function_exists('portal_write_json')) portal_write_json(lead_trash_file(), $list);
  else @file_put_contents(lead_trash_file(), json_encode($list), LOCK_EX);
}
