<?php
// ct1.php - CT1 (3 Dec 2026): the forms of the client text alerts. POST only.
//   act=pace    the client (their page) or the office (the Client page tab) sets how often a client is texted
//   act=job     the office switches texts on or off for one job (the job Overview, under the conversation)
//   act=retry   the office clears "Stopped by text" after a client texted START
//   act=master  the owner switches texts to clients on or off for every job (Messages page)
require_once __DIR__ . '/lib.php';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST'){ http_response_code(405); header('Allow: POST'); exit('Not allowed.'); }
if (!function_exists('ct1_on') || !ct1_on()){ header('Location: admin.php', true, 303); exit; }
csrf_check();
$act = is_string($_POST['act'] ?? null) ? $_POST['act'] : '';
$slug = is_string($_POST['j'] ?? null) ? $_POST['j'] : '';
$go = function($url){ header('Location: ' . $url, true, 303); exit; };

if ($act === 'master'){
  if (!is_admin() || !function_exists('user_can') || !user_can('portal_settings')){ http_response_code(403); exit('Not allowed.'); }
  $on = !empty($_POST['on']);
  $r = ct1_edit(function(&$s) use ($on){
    $s['on'] = $on;
    if (!$on) foreach ($s['jobs'] as $sl => $c) if (is_array($c)){ unset($s['jobs'][$sl]['q'], $s['jobs'][$sl]['snap']); }   // off: nothing waits, and back on starts from what is there then
    return true;
  });
  $go('messages.php?ct1=' . ($r === true ? '1' : '0') . '#ct1-set');
}

if (!valid_slug($slug) || !($job = load_job($slug))){ http_response_code(400); exit('Not allowed.'); }

// the office may change a job it can open
$office = is_admin() && (!function_exists('user_can_open_job') || user_can_open_job($job));

if ($act === 'job' || $act === 'retry'){
  if (!$office){ http_response_code(403); exit('Not allowed.'); }
  $by = function_exists('portal_actor_name') ? portal_actor_name() : 'Owner';
  if ($act === 'job'){
    $on = !empty($_POST['on']);
    $r = ct1_edit(function(&$s) use ($slug, $on, $by){
      $c = is_array($s['jobs'][$slug] ?? null) ? $s['jobs'][$slug] : [];
      $c['on'] = $on; $c['by'] = $by; $c['at'] = time(); unset($c['why'], $c['q'], $c['snap']);   // on: the next look takes note of what is there; off: nothing waits
      $s['jobs'][$slug] = $c; return true;
    });
  } else {
    $n = (string)(int)($_POST['n'] ?? 0);
    if (!in_array($n, function_exists('mc1_ct1_ns') ? mc1_ct1_ns($job) : ['1', '2'], true)){ http_response_code(400); exit('Not allowed.'); }   // MC1: Client 3 and on
    $phone = ''; foreach (ct1_people($job) as $pp) if ((string)$pp['n'] === $n) $phone = $pp['phone'];
    $r = ct1_edit(function(&$s) use ($slug, $phone){ if ($phone === '' || !isset($s['jobs'][$slug]['byph'][$phone]['stopped'])) return false; unset($s['jobs'][$slug]['byph'][$phone]['stopped']); return true; });
  }
  $go('admin.php?job=' . rawurlencode($slug) . '&tab=overview' . ($r === null ? '&ct1=0' : '') . '#ct1');
}

if ($act === 'pace'){
  $n = (string)(int)($_POST['n'] ?? 0); $pace = is_string($_POST['pace'] ?? null) ? $_POST['pace'] : '';
  if (!in_array($n, function_exists('mc1_ct1_ns') ? mc1_ct1_ns($job) : ['1', '2'], true) || !in_array($pace, ['now', 'day', 'off'], true)){ http_response_code(400); exit('Not allowed.'); }   // MC1: Client 3 and on
  $k = is_string($_POST['k'] ?? null) ? $_POST['k'] : '';
  $by = '';
  if ($office) $by = 'office';
  else {
    // the client: their own key, signed in as a client of this job, and (two clients) only their own line
    $u = function_exists('current_user') ? current_user() : null;
    $keyOk = !empty($job['clientkey']) && hash_equals((string)$job['clientkey'], $k);
    if (!$keyOk || !$u || !function_exists('job_user_allowed') || !job_user_allowed($job, 'client', $u)){ http_response_code(403); exit('Not allowed.'); }
    if (function_exists('tc1_has2') && tc1_has2($job)){
      $me = function_exists('tc1_viewer') ? tc1_viewer($job) : null;
      if (!$me || (string)$me['n'] !== $n){ http_response_code(403); exit('Not allowed.'); }
    } elseif ($n !== '1'){ http_response_code(403); exit('Not allowed.'); }
    $by = 'client';
  }
  // the choice belongs to this client's phone number (a new client on the job starts afresh; a number put back gets its choice back)
  $phone = ''; foreach (ct1_people($job) as $pp) if ((string)$pp['n'] === $n) $phone = $pp['phone'];
  if ($phone === ''){ $go($office && ($_POST['back'] ?? '') === 'preview' ? 'admin.php?job=' . rawurlencode($slug) . '&tab=client&texts=0#ct1' : rtrim((string)PORTAL_BASE_URL, '/') . '/' . rawurlencode($slug) . '?k=' . rawurlencode($k) . '&texts=0#ct1'); }
  $r = ct1_edit(function(&$s) use ($slug, $n, $pace, $by, $phone){
    ct1_set_choice($s, $slug, $phone, function(&$pc) use ($pace, $by){ $pc['pace'] = $pace; $pc['by'] = $by; $pc['at'] = time(); });
    if ($pace === 'off') unset($s['jobs'][$slug]['q'][$n]);   // No texts: what was waiting for them goes too
    return true;
  });
  $res = $r === true ? '1' : '0';
  if (($_POST['back'] ?? '') === 'preview' && $office) $go('admin.php?job=' . rawurlencode($slug) . '&tab=client&texts=' . $res . '#ct1');
  $go(rtrim((string)PORTAL_BASE_URL, '/') . '/' . rawurlencode($slug) . '?k=' . rawurlencode($k) . '&texts=' . $res . '#ct1');
}

http_response_code(400); exit('Not allowed.');
