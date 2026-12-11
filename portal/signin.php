<?php
// signin.php (pack SIGNIN, 2026-10-15)
//   ?t=<token>       - the one-time link from the "Your link to ..." email. A GET shows a page that presses its own
//                      button; the POST spends the link, signs the person in, remembers this device, and sends them
//                      to their page. A used or old link gets a plain page.
//   POST act=code    - from the signing room: emails the signer their 6-digit code. JSON. Needs the client key of
//                      the job, the signed-in person and the page's own form token.
//   POST act=signout - from a project page: forget this device (clears the remembered cookie and the session).
require_once __DIR__ . '/lib.php';
if (!function_exists('si_token_take')){ http_response_code(500); exit('Sign-in is not installed. Call the office.'); }
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

function si_page($title, $body, $code = 200){
  http_response_code($code);
  header('X-Robots-Tag: noindex, nofollow');
  $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
  echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . $e($title) . '</title>';
  echo '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@600&family=Jost:wght@400;500;600&display=swap">';
  echo '<style>body{margin:0;background:#f6f2ea;font:16px/1.55 Jost,system-ui,sans-serif;color:#23271f}.w{max-width:440px;margin:40px auto;padding:0 16px}.card{background:#fff;border:1px solid #e0d8c8;border-radius:16px;padding:26px 22px}h1{font-family:"Cormorant Garamond",Georgia,serif;font-size:30px;line-height:1.1;color:#1b2a22;margin:0 0 8px;font-weight:600}p{color:#6b6f64;font-size:15px;margin:0 0 12px}a.btn{display:block;text-align:center;background:#2c6437;color:#fff;text-decoration:none;border-radius:10px;padding:13px 18px;font-weight:600;margin-top:12px}</style></head><body><div class="w"><div class="card">';
  echo '<h1>' . $e($title) . '</h1>' . $body . '</div></div></body></html>';
  exit;
}

$act = (string)($_POST['act'] ?? '');

if ($act === 'code'){
  header('Content-Type: application/json'); header('Cache-Control: no-store');
  portal_session();
  $job = load_job((string)($_POST['j'] ?? ''));
  $okKey = $job && !empty($job['clientkey']) && hash_equals((string)$job['clientkey'], (string)($_POST['k'] ?? ''));
  $okCsrf = hash_equals((string)($_SESSION['wp_csrf'] ?? 'x'), (string)($_POST['csrf'] ?? ''));
  $u = current_user();
  if (!$okKey || !$okCsrf){ http_response_code(403); exit(json_encode(['ok' => false, 'err' => 'This page has gone stale. Reload it and try again.'])); }
  if (!$u){ http_response_code(401); exit(json_encode(['ok' => false, 'err' => 'You are not signed in any more. Reload the page, sign in, and try again.'])); }
  if (!empty($u['passcode'])) exit(json_encode(['ok' => true, 'to' => '', 'skip' => true, 'err' => '']));
  if (!job_user_allowed($job, 'client', $u)){ http_response_code(403); exit(json_encode(['ok' => false, 'err' => 'This login cannot sign for this project. Call the office.'])); }
  $r = function_exists('tc1_code_send') ? tc1_code_send($job, $u, $_POST) : si_code_send($job, $u);   // TC1: to the person signing
  exit(json_encode($r));
}

if ($act === 'signout'){
  portal_session();
  $base = rtrim(PORTAL_BASE_URL, '/');
  if (!hash_equals((string)($_SESSION['wp_csrf'] ?? 'x'), (string)($_POST['csrf'] ?? ''))){ header('Location: ' . $base . '/'); exit; }   // a stale form: nothing happens
  $u = current_user();
  if ($u && !empty($u['id']) && !si_is_office($u)) si_remember_revoke($u['id']);   // every device, not just this one
  si_remember_clear();
  $_SESSION = []; session_regenerate_id(true);
  $back = (string)($_POST['back'] ?? '');
  if (!(str_starts_with($back, $base . '/') || preg_match('#^/[A-Za-z0-9_./?&=%+-]*$#', $back))) $back = $base . '/';
  header('Location: ' . $back); exit;
}

$token = (string)($_GET['t'] ?? $_POST['t'] ?? '');
if ($token === '') si_page('Nothing to open here', '<p>This page only works from the button in a "Your link to ..." email.</p>', 404);
$gone = '<p>A sign-in link works once, for ' . SI_LINK_MINUTES . ' minutes. Open your project link again and we email you a fresh one, or type your email on its sign-in screen.</p><p>Questions? Call the office at ' . $e(si_office_tel()) . '.</p>';

// A GET only looks: mail scanners open links before people do, and a link that logs you in on a GET could be hidden in a picture.
// The page presses its own button; a person with scripts off presses it.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST'){
  $peek = si_token_peek($token);
  if (!$peek) si_page('That link has been used, or has run out', $gone, 410);
  $job = load_job((string)($peek['slug'] ?? ''));
  $what = ($peek['kind'] ?? '') === 'client' ? 'project page' : ((($peek['kind'] ?? '') === 'inspector') ? 'permitting page' : 'team page');
  si_page('Opening your ' . $what, '<p>' . ($job && empty($job['archived']) ? 'For <b>' . $e($job['name'] ?? '') . '</b>. ' : '') . 'One moment.</p>'
    . '<form method="post" id="si-go"><input type="hidden" name="t" value="' . $e($token) . '"><button type="submit" style="width:100%;background:#2c6437;color:#fff;border:0;border-radius:10px;padding:13px 18px;font:inherit;font-weight:600;cursor:pointer;min-height:48px">Open my ' . $e($what) . '</button></form>'
    . '<script>document.getElementById("si-go").submit();</script>', 200);
}

$rec = si_token_take($token);
if (!$rec) si_page('That link has been used, or has run out', $gone, 410);
$u = user_by_id((string)($rec['uid'] ?? ''));
if (!$u || empty($u['active'])) si_page('That login is not available', '<p>Call the office at ' . $e(si_office_tel()) . ' and we will sort it out.</p>', 403);
if (si_is_office($u)) si_page('Office logins use a password', '<p>This address belongs to an office login, which signs in with its password on the portal. Links are for clients, team members and inspectors.</p>', 403);

$job = load_job((string)($rec['slug'] ?? ''));
$kind = (string)($rec['kind'] ?? 'client'); if ($kind === 'crew') $kind = 'team';
$p = $job ? si_person_for_link($job, $kind, (string)($rec['member'] ?? '')) : null;
if (!$job || !$p || si_norm($p['email']) !== si_norm($u['email'] ?? '')) si_page('That link no longer matches the job', '<p>The job or the email on it has changed since the link was sent. Open your project link again and ask for a fresh one, or call the office at ' . $e(si_office_tel()) . '.</p>', 410);
if (function_exists('acc_job_archived') && acc_job_archived($job)) si_page('This project page is closed', '<p>The project is finished or on hold, so its page is no longer open. Need something from it? Call the office at ' . $e(si_office_tel()) . '.</p>', 403);   // ARC1
if (!job_user_allowed($job, $kind, $u)) si_page('That link cannot open this page', '<p>Call the office at ' . $e(si_office_tel()) . '.</p>', 403);

portal_login_user($u);
si_remember_set($u);
header('Location: ' . si_page_url($job, $p));   // always the page's address as it is now, with its current key
exit;
