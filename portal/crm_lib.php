<?php
// crm_lib.php - EspoCRM <-> Portal sync.
//
// EspoCRM is the system of record for sales (leads, deals). The Portal is where a
// deal becomes a delivered project. This module keeps the two in step:
//   PUSH  portal quote  ->  Espo Opportunity (amount, stage, close date, link back)
//   PULL  Espo Opportunity at a chosen stage -> a new portal project, pre-filled
//
// Secrets live in crm_config.php (not in this file, never in git):
//   define('CRM_BASE_URL', 'https://crm.wallabyhomes.com');
//   define('CRM_API_KEY',  '...');            // created + pasted by the owner
//   define('CRM_PULL_STAGE', 'Ready to Quote');
// Everything degrades safely: if the config is missing, crm_enabled() is false and
// no portal behaviour changes at all.

require_once __DIR__ . '/lib.php';
@include_once __DIR__ . '/crm_config.php';

function crm_enabled(){
  return defined('CRM_BASE_URL') && defined('CRM_API_KEY')
      && trim((string)CRM_BASE_URL) !== '' && trim((string)CRM_API_KEY) !== '';
}
function crm_pull_stage(){ return defined('CRM_PULL_STAGE') ? CRM_PULL_STAGE : 'Ready to Quote'; }
function crm_base(){ return rtrim((string)CRM_BASE_URL, '/'); }

// ---- low-level REST -------------------------------------------------------
// Returns [ok(bool), status(int), data(array|null), error(string)]
function crm_api($method, $path, $payload = null, $query = null){
  if (!crm_enabled()) return [false, 0, null, 'CRM is not configured yet.'];
  $url = crm_base() . '/api/v1/' . ltrim($path, '/');
  if ($query) $url .= '?' . http_build_query($query);

  $ch = curl_init($url);
  $headers = ['X-Api-Key: ' . CRM_API_KEY, 'Accept: application/json'];
  $opts = [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST  => strtoupper($method),
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_CONNECTTIMEOUT => 8,
    CURLOPT_FOLLOWLOCATION => false,
  ];
  if ($payload !== null){
    $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $opts[CURLOPT_POSTFIELDS] = $body;
    $headers[] = 'Content-Type: application/json';
    $headers[] = 'Content-Length: ' . strlen($body);
  }
  $opts[CURLOPT_HTTPHEADER] = $headers;
  curl_setopt_array($ch, $opts);

  $raw = curl_exec($ch);
  $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $cerr = curl_error($ch);
  curl_close($ch);

  if ($raw === false) return [false, $status, null, 'Could not reach the CRM: ' . $cerr];
  $data = json_decode($raw, true);
  if ($status === 401 || $status === 403) return [false, $status, $data, 'The CRM rejected the API key (' . $status . '). Check the API user has access to Opportunities and Contacts.'];
  if ($status >= 400) return [false, $status, $data, 'CRM returned ' . $status . '. ' . mb_substr(is_string($raw) ? $raw : '', 0, 200)];
  return [true, $status, $data, ''];
}

// Cheap connection probe for the settings screen.
function crm_ping(){
  [$ok, $st, $d, $err] = crm_api('GET', 'App/user');
  if (!$ok) return ['ok'=>false, 'msg'=>$err];
  $name = $d['user']['userName'] ?? ($d['user']['name'] ?? 'API user');
  return ['ok'=>true, 'msg'=>'Connected to ' . crm_base() . ' as ' . $name];
}

// ---- helpers --------------------------------------------------------------
function crm_link_of($job){ return PORTAL_BASE_URL . '/quote.php?job=' . urlencode($job['slug'] ?? ''); }

// portal quote lifecycle -> Espo Opportunity stage.
// NOTE: these are Espo's INTERNAL stage values, not the labels Winston sees.
// Internal -> label: Prospecting=Inquiry, Qualification=Site Visit,
// Ready to Quote=Ready to Quote, Proposal=Quoted, Negotiation=Contract Sent,
// Closed Won=Job Complete, Closed Lost=Lost. Sending a label that is not a
// real internal value makes Espo reject the whole update (validationFailure).
function crm_stage_for($job){
  $q = $job['quote'] ?? null;
  $s = $q['status'] ?? '';
  if ($s === 'approved') return 'Closed Won';   // shown as "Job Complete"
  if ($s === 'published') return 'Proposal';    // shown as "Quoted"
  return 'Ready to Quote';                      // quote still being drafted
}

function crm_find_contact_by_email($email){
  $email = trim((string)$email);
  if ($email === '') return null;
  [$ok,, $d] = crm_api('GET', 'Contact', null, [
    'maxSize' => 1,
    'where' => [[ 'type'=>'equals', 'attribute'=>'emailAddress', 'value'=>$email ]],
  ]);
  if (!$ok) return null;
  return $d['list'][0] ?? null;
}

// ---- PUSH: portal quote -> Espo Opportunity -------------------------------
// Creates the Opportunity the first time, then updates the SAME record forever
// (the id is stored on the job), so we never make duplicates.
function crm_push_job(&$job){
  if (!crm_enabled()) return ['ok'=>false, 'msg'=>'CRM is not configured yet.'];
  $q = $job['quote'] ?? null;
  if (!$q) return ['ok'=>false, 'msg'=>'This project has no quote to push yet.'];

  $amount = function_exists('quote_client_base') ? (float)quote_total($q, array_values(array_map(fn($i)=>$i['id'], array_filter(($q['items'] ?? []), fn($i)=>!empty($i['pre']))))) : 0.0;
  if ($amount <= 0 && function_exists('quote_client_base')) $amount = (float)quote_client_base($q);

  $fields = [
    'name'        => $job['name'] ?? ($job['client'] ?? 'Wallaby project'),
    'amount'      => round($amount, 2),
    'amountCurrency' => 'USD',
    'stage'       => crm_stage_for($job),
    'description' => trim(($q['model_label'] ?? '') . "\n" . crm_link_of($job)),
  ];
  if (!empty($q['expires'])) $fields['closeDate'] = date('Y-m-d', strtotime($q['expires']));

  $existing = $job['crm']['opportunity_id'] ?? '';
  if ($existing !== ''){
    [$ok,, $d, $err] = crm_api('PUT', 'Opportunity/' . rawurlencode($existing), $fields);
    if (!$ok) return ['ok'=>false, 'msg'=>$err];
    $job['crm']['last_push'] = date('c');
    return ['ok'=>true, 'msg'=>'Updated the deal in the CRM (' . money_fmt($amount) . ', ' . $fields['stage'] . ').', 'id'=>$existing];
  }

  // link the homeowner if we can match them by email
  $c = crm_find_contact_by_email($job['client_email'] ?? '');
  if ($c && !empty($c['id'])){
    $fields['contactId'] = $c['id'];
    if (!empty($c['accountId'])) $fields['accountId'] = $c['accountId'];
  }
  [$ok,, $d, $err] = crm_api('POST', 'Opportunity', $fields);
  if (!$ok) return ['ok'=>false, 'msg'=>$err];
  $id = $d['id'] ?? '';
  $job['crm'] = array_merge($job['crm'] ?? [], ['opportunity_id'=>$id, 'last_push'=>date('c')]);
  return ['ok'=>true, 'msg'=>'Created the deal in the CRM (' . money_fmt($amount) . ', ' . $fields['stage'] . ').', 'id'=>$id];
}

// ---- PULL: Espo Opportunity -> new portal project -------------------------
// Finds deals sitting in the chosen stage that do NOT yet have a portal project.
function crm_fetch_candidates($limit = 50){
  if (!crm_enabled()) return ['ok'=>false, 'msg'=>'CRM is not configured yet.', 'list'=>[]];
  [$ok,, $d, $err] = crm_api('GET', 'Opportunity', null, [
    'maxSize' => max(1, min(200, (int)$limit)),
    'orderBy' => 'createdAt', 'order' => 'desc',
    'where' => [[ 'type'=>'equals', 'attribute'=>'stage', 'value'=>crm_pull_stage() ]],
  ]);
  if (!$ok) return ['ok'=>false, 'msg'=>$err, 'list'=>[]];

  $linked = crm_linked_opportunity_ids();
  $out = [];
  foreach (($d['list'] ?? []) as $o){
    if (in_array($o['id'] ?? '', $linked, true)) continue;   // already has a portal project
    $out[] = $o;
  }
  return ['ok'=>true, 'msg'=>'', 'list'=>$out];
}

// Every Opportunity id already attached to a portal project.
function crm_linked_opportunity_ids(){
  $ids = [];
  foreach (glob(DATA_DIR . '/*', GLOB_ONLYDIR) as $dir){
    $f = $dir . '/job.json';
    if (!is_file($f)) continue;
    $j = json_decode(file_get_contents($f), true);
    $id = $j['crm']['opportunity_id'] ?? '';
    if ($id !== '') $ids[] = $id;
  }
  return $ids;
}

function crm_slugify($s){
  $s = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', (string)$s), '-'));
  return $s !== '' ? mb_substr($s, 0, 60) : 'project-' . bin2hex(random_bytes(3));
}

// Pull the full Opportunity (with contact details) and build a portal project.
function crm_create_job_from_opportunity($oppId, $brand = 'pools'){
  if (!crm_enabled()) return ['ok'=>false, 'msg'=>'CRM is not configured yet.'];
  [$ok,, $o, $err] = crm_api('GET', 'Opportunity/' . rawurlencode($oppId));
  if (!$ok) return ['ok'=>false, 'msg'=>$err];

  $clientName = $o['contactName'] ?? ($o['accountName'] ?? '');
  $email = ''; $addr = '';
  if (!empty($o['contactId'])){
    [$cok,, $c] = crm_api('GET', 'Contact/' . rawurlencode($o['contactId']));
    if ($cok && is_array($c)){
      if ($clientName === '') $clientName = trim(($c['firstName'] ?? '') . ' ' . ($c['lastName'] ?? ''));
      $email = $c['emailAddress'] ?? '';
      $parts = array_filter([
        $c['addressStreet'] ?? '', $c['addressCity'] ?? '',
        trim(($c['addressState'] ?? '') . ' ' . ($c['addressPostalCode'] ?? '')),
      ], fn($x)=>trim((string)$x) !== '');
      $addr = implode(', ', $parts);
    }
  }
  $title = trim((string)($o['name'] ?? ''));
  if ($title === '') $title = trim($clientName . ($addr !== '' ? ' - ' . $addr : ''));
  if ($title === '') $title = 'Project ' . substr($oppId, 0, 6);

  // Build the project EXACTLY the way admin.php's own "job_create" does, so a
  // CRM-pulled project is indistinguishable from one made by hand.
  $idx = function_exists('jobs_index') ? jobs_index() : [];
  $slug = function_exists('slugify') ? slugify($title) : crm_slugify($title);
  while (in_array($slug, $idx, true) || is_dir(DATA_DIR . '/' . $slug)){
    $slug .= '-' . substr(bin2hex(random_bytes(2)), 0, 3);
  }

  $job = [
    'name' => $title,
    'slug' => $slug,
    'brand' => in_array($brand, ['pools','homes'], true) ? $brand : 'homes',
    'created' => date('M j, Y'),
    'clientkey' => bin2hex(random_bytes(6)),
    'teamkey'   => bin2hex(random_bytes(6)),
    'schedule' => [],
    'sections' => [],
    'stage' => 'quote',                    // pulled from CRM = ready to quote
    'client' => $clientName,
    'client_email' => $email,
    'client_address' => $addr,
    'crm' => ['opportunity_id' => $oppId, 'pulled' => date('c')],
  ];
  // seed the same default sections a hand-made project gets
  if (defined('PORTAL_TEMPLATES')){
    $tpls = PORTAL_TEMPLATES;
    $tpl = $tpls['blank'] ?? null;
    if ($tpl && !empty($tpl['secs'])){
      foreach ($tpl['secs'] as $ts){
        $sec = ['id'=>bin2hex(random_bytes(4)), 'name'=>$ts[0], 'items'=>[]];
        if (($ts[1] ?? 'all') !== 'all') $sec['vis'] = $ts[1];
        $job['sections'][] = $sec;
      }
    }
  }
  save_job($job);
  // CRITICAL: without this the project never appears in the jobs list.
  if (function_exists('save_jobs_index')){ $idx[] = $slug; save_jobs_index($idx); }
  if (function_exists('log_activity')){
    log_activity($job, 'note', 'Project created from the CRM deal "' . $title . '"', 'CRM sync');
    save_job($job);
  }
  return ['ok'=>true, 'msg'=>'Created “' . $title . '” in the portal.', 'slug'=>$slug, 'job'=>$job];
}
