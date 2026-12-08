<?php
// crew_api.php (pack v3.8) - the one door the Wallaby Crew phone app talks to.
//
// Every call is a POST to crew_api.php?act=<name>, JSON in (or multipart with a "data" field for the photo calls),
// JSON out. Every call except signin carries the sign-in token in the Authorization header ("Bearer <token>"; the
// X-Crew-Token header is read too, for hosts that drop Authorization). The token is never read from the address.
//
//   signin        {login, password}            login = phone number or email. -> {person, token, must_change, jobs}
//   set_password  {password}                   the person's own password (the app asks for it after a temporary one)
//   signout       {}                           forgets this phone's token
//   jobs          {}                           -> {jobs:[{slug,name,area,latitude,longitude,radius,note,todos:[{id,title,due}]}]}
//   clock_in      {session, job, at, coords}
//   task_start    {task, job, title, todo, at}
//   task_finish   multipart: data {task, job, at, seconds, note} + photo0 (JPEG or HEIC)
//   clock_out     multipart: data {session, job, at, coords} + photo0..2
//   fix_out       {session, at, source}        source = crew | suggested | camera
//   week_confirm  {week, at}
//
// Rules: a missing or bad token answers 404, the same as "no such page". Sign-in locks for 15 minutes after 5 misses.
// Every write is idempotent on its id, because the phone retries until it hears ok. Nothing is logged with a token in it.
// Off switch: define('PORTAL_CREW_OFF', true) in config.php -> 503 on every call; the phone keeps its queue and retries.
require_once __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');

$send = function($code, array $arr){ http_response_code($code); echo json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; };
$gone = function() use ($send){ usleep(250000); $send(404, ['ok' => false, 'error' => 'Not found.']); };

if (!function_exists('crew_enabled')) $gone();
if (!crew_enabled()) $send(503, ['ok' => false, 'off' => true, 'error' => 'The crew app is switched off in the portal right now. Your work is saved on the phone and goes in later.']);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') $gone();

$act = (string)($_GET['act'] ?? '');
if (!preg_match('/^[a-z_]{2,20}$/', $act)) $gone();

// ---- the body: JSON, or multipart with a JSON "data" field
$body = [];
$ctype = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
if (str_contains($ctype, 'multipart/form-data')){
  $j = json_decode((string)($_POST['data'] ?? ''), true);
  if (is_array($j)) $body = $j;
} else {
  $raw = (string)file_get_contents('php://input', false, null, 0, 65536);
  $j = json_decode($raw, true);
  if (is_array($j)) $body = $j;
}

// ---- who is calling
$token = '';
$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
if ($auth === '' && function_exists('apache_request_headers')){ foreach ((array)apache_request_headers() as $k => $v) if (strcasecmp($k, 'Authorization') === 0){ $auth = (string)$v; break; } }
if (preg_match('/^Bearer\s+([a-f0-9]{64})$/i', trim($auth), $m)) $token = strtolower($m[1]);
if ($token === ''){ $x = trim((string)($_SERVER['HTTP_X_CREW_TOKEN'] ?? '')); if (preg_match('/^[a-f0-9]{64}$/i', $x)) $token = strtolower($x); }

if ($act === 'signin'){
  if (!isset($body['login']) && isset($body['email']) && isset($body['code'])) $send(400, ['ok' => false, 'error' => 'This version of the app is out of date. Update it to sign in with your password.']);
  [$u, $err, $code] = wk_signin($body['login'] ?? '', $body['password'] ?? '');
  if (!$u) $send($code, ['ok' => false, 'error' => $err]);
  $tok = wk_token_issue($u);
  if ($tok === '') $send(500, ['ok' => false, 'error' => 'The portal could not sign you in just now. Try again in a minute.']);
  $send(200, ['ok' => true, 'person' => wk_person($u), 'token' => $tok, 'must_change' => !empty($u['must_change']), 'jobs' => wk_jobs_for($u)]);
}

$u = $token !== '' ? wk_token_user($token) : null;
if (!$u) $gone();

$files = [];
foreach (['photo0', 'photo1', 'photo2'] as $k) if (isset($_FILES[$k]) && is_array($_FILES[$k]) && !is_array($_FILES[$k]['name'] ?? null)) $files[$k] = $_FILES[$k];

try {
  switch ($act){
    case 'jobs':         $send(200, ['ok' => true, 'jobs' => wk_jobs_for($u), 'person' => wk_person($u), 'must_change' => !empty($u['must_change'])]);
    case 'clock_in':     [$c, $r] = wk_clock_in($u, $body); $send($c, $r);
    case 'task_start':   [$c, $r] = wk_task_start($u, $body); $send($c, $r);
    case 'task_finish':  [$c, $r] = wk_task_finish($u, $body, $files); $send($c, $r);
    case 'clock_out':    [$c, $r] = wk_clock_out($u, $body, $files); $send($c, $r);
    case 'fix_out':      [$c, $r] = wk_fix_out($u, $body); $send($c, $r);
    case 'week_confirm': [$c, $r] = wk_week_confirm($u, $body); $send($c, $r);
    case 'set_password': [$c, $r] = wk_set_password($u, $body, $token); $send($c, $r);
    case 'signout':      wk_token_revoke($token); $send(200, ['ok' => true]);
    default:             $gone();
  }
} catch (\Throwable $e){
  error_log('crew_api ' . $act . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
  $send(500, ['ok' => false, 'error' => 'Something went wrong in the portal. Your work is kept on the phone and goes in on the next try.']);
}
