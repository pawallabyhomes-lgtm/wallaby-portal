<?php
// intake.php - HMAC-signed intake for website forms: roofing leads (kind=roof, default),
// subcontractor applications (kind=contractor) from wallabyhomes.com/subcontractors.html,
// and since pack A2 (2026-10-06) every other website form (kind=lead) from all five sites.
// POST only. Body is JSON. Signature: X-Wallaby-Signature = hex HMAC-SHA256(body, INTAKE_SECRET).
// Also accepts X-Wallaby-Timestamp (unix) and X-Wallaby-Nonce (once, 5 min window).
// Never emails the customer. Notifies the office via portal_notify when a client enquiry lands.

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/lead_lib.php';
if (is_file(__DIR__ . '/partner_lib.php')) require_once __DIR__ . '/partner_lib.php';
if (is_file(__DIR__ . '/applicant_lib.php')) require_once __DIR__ . '/applicant_lib.php';
if (is_file(__DIR__ . '/roof_lib.php')) require_once __DIR__ . '/roof_lib.php';

function intake_out($code, $payload){
  http_response_code($code);
  header('Content-Type: application/json; charset=UTF-8');
  header('X-Robots-Tag: noindex, nofollow');
  header('Cache-Control: private, no-store');
  echo json_encode($payload, JSON_UNESCAPED_SLASHES);
  exit;
}

function intake_client_ip(){
  // Behind Cloudflare every request arrives from a Cloudflare edge address; use the real one when given.
  $ip = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''));
  return preg_match('/^[0-9a-fA-F:.]+$/', $ip) ? $ip : '0';
}

function intake_rate_ok($ip){
  $f = (defined('DATA_DIR') ? DATA_DIR : (__DIR__.'/data')) . '/intake-rate.json';
  $now = time();
  $data = is_file($f) ? json_decode((string)file_get_contents($f), true) : [];
  if (!is_array($data)) $data = [];
  $cut = $now - 3600;
  $hits = [];
  foreach (($data[$ip] ?? []) as $t) if ((int)$t > $cut) $hits[] = (int)$t;
  // A2: every site's forms now arrive from our own server's address, so the ceiling is per hour for all of them.
  // 120 an hour is far above any real day; bots still get 429 (the form e-mail and Odoo copy are unaffected).
  if (count($hits) >= 120){
    $data[$ip] = $hits;
    @file_put_contents($f, json_encode($data), LOCK_EX);
    @chmod($f, 0600);
    return false;
  }
  $hits[] = $now;
  $data[$ip] = $hits;
  // prune other IPs lightly
  foreach ($data as $k => $arr){
    if ($k === $ip) continue;
    $keep = array_values(array_filter((array)$arr, fn($t) => (int)$t > $cut));
    if ($keep) $data[$k] = $keep; else unset($data[$k]);
  }
  @file_put_contents($f, json_encode($data), LOCK_EX);
  @chmod($f, 0600);
  return true;
}

function intake_nonce_ok($nonce, $ts){
  $nonce = preg_replace('/[^A-Za-z0-9._-]/', '', (string)$nonce);
  if ($nonce === '' || strlen($nonce) > 80) return false;
  $f = (defined('DATA_DIR') ? DATA_DIR : (__DIR__.'/data')) . '/intake-nonce.json';
  $now = time();
  $data = is_file($f) ? json_decode((string)file_get_contents($f), true) : [];
  if (!is_array($data)) $data = [];
  $cut = $now - 600;
  foreach ($data as $k => $t) if ((int)$t < $cut) unset($data[$k]);
  if (isset($data[$nonce])) return false;
  $data[$nonce] = $ts;
  @file_put_contents($f, json_encode($data), LOCK_EX);
  @chmod($f, 0600);
  return true;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'){
  intake_out(405, ['ok'=>false, 'error'=>'POST only']);
}

$secret = defined('INTAKE_SECRET') ? (string)INTAKE_SECRET : '';
if ($secret === '' || $secret === 'PASTE-SECRET-HERE'){
  intake_out(503, ['ok'=>false, 'error'=>'Intake is not configured (INTAKE_SECRET)']);
}

// A4 (2026-11-24): one size rule end to end. Each website form sends up to 40 MB of files to the portal
// (wallaby-secure/portal-intake-lib.php on the website server), about 54 MB once base64-encoded inside the JSON,
// so the body limit is 60 MB. Measured on a copy of this portal (PHP 8.3): a 53 MB body peaks at 111 MB with the
// two unset() lines below; before A4 a 39 MB body peaked at 120 MB of the 128 MB limit. So this request gets 256 MB.
define('INTAKE_MAX_BODY', 60 * 1024 * 1024);
@ini_set('memory_limit', '256M');
if (function_exists('set_time_limit')) @set_time_limit(120);   // a disabled function does not exist in PHP 8

$clen = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($clen > INTAKE_MAX_BODY) intake_out(413, ['ok'=>false, 'error'=>'Body too large (60MB max)']);

$body = file_get_contents('php://input');
if ($body === false) intake_out(400, ['ok'=>false, 'error'=>'Empty body']);
if (strlen($body) > INTAKE_MAX_BODY) intake_out(413, ['ok'=>false, 'error'=>'Body too large (60MB max)']);

$ts = (int)($_SERVER['HTTP_X_WALLABY_TIMESTAMP'] ?? 0);
$nonce = (string)($_SERVER['HTTP_X_WALLABY_NONCE'] ?? '');
$sig = (string)($_SERVER['HTTP_X_WALLABY_SIGNATURE'] ?? '');
$sig = strtolower(preg_replace('/[^a-f0-9]/', '', $sig));
// Signature covers timestamp + nonce + body (see portal-intake-lib.php), so neither can be swapped after the fact.
$expect = hash_hmac('sha256', $ts . "\n" . $nonce . "\n" . $body, $secret);
if ($sig === '' || !hash_equals($expect, $sig)){
  intake_out(401, ['ok'=>false, 'error'=>'Bad signature']);
}

$now = time();
if ($ts < $now - 300 || $ts > $now + 60){
  intake_out(401, ['ok'=>false, 'error'=>'Timestamp outside 5 minute window']);
}
if (!intake_nonce_ok($nonce, $ts)){
  intake_out(401, ['ok'=>false, 'error'=>'Nonce reused or invalid']);
}

$ip = intake_client_ip();
if (!intake_rate_ok($ip)){
  intake_out(429, ['ok'=>false, 'error'=>'Rate limited']);
}

$payload = json_decode($body, true);
unset($body);   // A4: the raw body is not needed after this; free it before the files are decoded
if (!is_array($payload)) intake_out(400, ['ok'=>false, 'error'=>'JSON body required']);

$leadIn = is_array($payload['lead'] ?? null) ? $payload['lead'] : $payload;
$photos = is_array($payload['photos'] ?? null) ? $payload['photos'] : [];
$kind = (string)($payload['kind'] ?? ($leadIn['kind'] ?? 'roof'));
unset($payload);   // A4: $leadIn and $photos hold what is needed

// ---- Subcontractor / trade partner application (v1.2) ----
if ($kind === 'contractor'){
  if (!function_exists('partner_create')) intake_out(503, ['ok'=>false, 'error'=>'partner_lib.php missing']);
  $leadIn['source'] = $leadIn['source'] ?? 'Website';
  $P = partner_create($leadIn, ['source_side'=>'client', 'notify'=>true]);
  if (!$P) intake_out(500, ['ok'=>false, 'error'=>'Could not save application']);
  $nFile = 0;
  foreach ($photos as $ph){
    if (!is_array($ph)) continue;
    if (!empty($ph['data']) && is_string($ph['data']) && empty($ph['path'])){
      $raw = base64_decode($ph['data'], true);
      if ($raw === false) continue;
      $ph['data'] = $raw;
    }
    $ph['source'] = 'website';   // v1.5
    if (partner_store_file($P, $ph)) $nFile++;
  }
  if ($nFile) save_partner($P);
  intake_out(200, ['ok'=>true, 'id'=>$P['id'], 'kind'=>'contractor', 'dupe_of'=>$P['dupe_of'] ?? '', 'files'=>$nFile]);
}

// ---- Job application from the careers page (v1.9) ----
if ($kind === 'applicant'){
  if (!function_exists('applicant_create')) intake_out(503, ['ok'=>false, 'error'=>'applicant_lib.php missing']);
  $leadIn['source'] = $leadIn['source'] ?? 'Careers page';
  $A = applicant_create($leadIn, ['source_side'=>'client', 'notify'=>true]);
  if (!$A) intake_out(500, ['ok'=>false, 'error'=>'Could not save application']);
  $nFile = 0;
  foreach ($photos as $ph){
    if (!is_array($ph)) continue;
    if (!empty($ph['data']) && is_string($ph['data']) && empty($ph['path'])){
      $raw = base64_decode($ph['data'], true);
      if ($raw === false) continue;
      $ph['data'] = $raw;
    }
    if (applicant_store_file($A, $ph)) $nFile++;
  }
  if ($nFile) save_applicant($A);
  intake_out(200, ['ok'=>true, 'id'=>$A['id'], 'kind'=>'applicant', 'dupe_of'=>$A['dupe_of'] ?? '', 'files'=>$nFile, 'video_url'=>applicant_video_url($A)]);
}

// ---- Any other website form, from any Wallaby site (pack A2) ----
// Creates a website lead, or joins the same person's lead on that site. No e-mail: the website already sent one.
if ($kind === 'lead'){
  if (!function_exists('lead_intake_site')) intake_out(503, ['ok'=>false, 'error'=>'lead_lib.php is older than A2']);
  $raw = [];
  foreach ($photos as $ph){
    if (!is_array($ph)) continue;
    if (!empty($ph['data']) && is_string($ph['data']) && empty($ph['path'])){
      $bin = base64_decode($ph['data'], true);
      if ($bin === false) continue;
      $ph['data'] = $bin;
    }
    $raw[] = $ph;
  }
  $L = lead_intake_site($leadIn, $raw);
  if (!$L) intake_out(400, ['ok'=>false, 'error'=>'Could not save lead (unknown site?)']);
  $merged = !empty($L['_merged']); $nPh = (int)($L['_photos'] ?? 0);
  unset($L['_merged'], $L['_photos']);
  // The pages they looked at: the form's own Matomo hit landed a moment ago, so this is usually ready now.
  // Short timeout: the lead is already saved, this only fills in "found us via" and the pages.
  try { if (function_exists('lead_web_refresh') && lead_web_refresh($L, true, 8)) save_lead($L); } catch (Throwable $e) { /* the lead stands */ }
  intake_out(200, ['ok'=>true, 'id'=>$L['id'], 'kind'=>'lead', 'merged'=>$merged, 'photos'=>$nPh]);
}

$leadIn['source'] = $leadIn['source'] ?? 'Wallaby Roofing';
$created = lead_create($leadIn, ['source_side'=>'client', 'notify'=>true]);
if (!$created) intake_out(500, ['ok'=>false, 'error'=>'Could not save lead']);

$nPhoto = 0;
foreach ($photos as $ph){
  if (!is_array($ph)) continue;
  // Accept base64 data field from the website connector
  if (!empty($ph['data']) && is_string($ph['data']) && empty($ph['path'])){
    $raw = base64_decode($ph['data'], true);
    if ($raw === false) continue;
    $ph['data'] = $raw;
  }
  if (lead_store_photo($created, $ph)) $nPhoto++;
}
if ($nPhoto) save_lead($created);

// Optional mirror to Odoo (off by default)
if (defined('ROOF_MIRROR_TO_ODOO') && ROOF_MIRROR_TO_ODOO){
  $odooLib = '/home/wallabyh/wallaby-secure/odoo-feed-lib.php';
  if (is_readable($odooLib)){
    try {
      require_once $odooLib;
      if (function_exists('wlb_odoo_push')){
        wlb_odoo_push([
          'name' => $created['contact']['name'] ?? '',
          'email' => $created['contact']['email'] ?? '',
          'phone' => $created['contact']['phone'] ?? '',
          'street' => $created['property']['address'] ?? '',
          'message' => $created['enquiry']['message'] ?? '',
          'page' => $created['enquiry']['page'] ?? '',
          'matomo' => $created['enquiry']['matomo'] ?? '',
          'subject' => $created['source'] ?? 'Wallaby Roofing',
        ], 'Wallaby Roofing', []);
      }
    } catch (Throwable $e) { /* never break intake */ }
  }
}

intake_out(200, [
  'ok' => true,
  'id' => $created['id'],
  'dupe_of' => $created['dupe_of'] ?? '',
  'photos' => $nPhoto,
  'quote_due' => (int)$created['quote_due'],
]);
