<?php
// nx_api.php - pack NX1 (4 Nov 2026): the office's buttons for "Your next steps" and the reminder emails.
//   POST act=reopen      the owner (publish_quote) reopens a released agreement whose signing window closed: the same
//                        version, 14 more days, and the client gets the usual "Please sign" email (cx4_release_notify)
//   POST act=job_remind  owner or office staff: this job's reminder emails follow Setup, or are on, or are off
//   POST act=settings    the owner (portal_settings): reminder emails on or off for every job that follows Setup
//   GET  act=preview     owner or office staff: the reminder email this job's client would get, as a page, sent to nobody
// The office session's own token and the same site, like cph_api.php. Answers by going back to the page it came from.
require_once __DIR__ . '/lib.php';
if (!function_exists('cph_brand_ok') && is_file(__DIR__ . '/cph_lib.php')) require_once __DIR__ . '/cph_lib.php';
require_once __DIR__ . '/nx_lib.php';
if (is_file(__DIR__ . '/contract_sign.php')) require_once __DIR__ . '/contract_sign.php';
if (is_file(__DIR__ . '/cx_lib.php')) require_once __DIR__ . '/cx_lib.php';
if (is_file(__DIR__ . '/cx_sign.php')) require_once __DIR__ . '/cx_sign.php';
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
portal_session();
if (!is_admin()){ http_response_code(403); exit('Sign in to the office first.'); }
if (!empty($_SESSION['wp_mustpw'])){ http_response_code(403); exit('Set your new password first.'); }
$back = function($url, $msg = ''){ if ($msg !== '') $_SESSION['wp_flash'] = $msg; header('Location: ' . $url, true, 303); exit; };
$act = (string)($_REQUEST['act'] ?? '');
$slug = (string)($_REQUEST['job'] ?? '');

if ($act === 'preview' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'){
  $job = valid_slug($slug) ? load_job($slug) : null;
  if (!$job){ http_response_code(404); exit('Job not found.'); }
  if (function_exists('cph_can_edit') && !cph_can_edit($job)){ http_response_code(403); exit('Only Winston and the office can see this.'); }
  $items = array_values(array_filter(nx_actions($job), fn($a) => !empty($a['remind'])));
  header('Content-Type: text/html; charset=utf-8');
  if (!$items){ echo '<!doctype html><meta charset="utf-8"><title>Reminder email</title><body style="font:16px/1.5 Arial,sans-serif;padding:24px;color:#23271f;background:#f4f3ef"><p>Nothing is waiting on this client right now, so there is no reminder to send.</p></body>'; exit; }
  [$subject, $html] = nx_email_parts($job, $items);
  $to = function_exists('tc1_emails_text') && tc1_has2($job) ? tc1_emails_text($job) : trim((string)($job['client_email'] ?? ''));   // TC1
  echo '<div style="font:15px/1.5 Arial,sans-serif;background:#fdf8ee;border-bottom:1px solid #e9d7ad;padding:12px 18px;color:#5b4a2a"><b>Preview only, nothing was sent.</b> To: ' . nx_e($to !== '' ? $to : 'no client email saved') . ' &middot; Subject: ' . nx_e($subject) . '</div>' . $html;
  exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST'){ http_response_code(405); header('Allow: POST'); exit('Not allowed.'); }
$host = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
$from = (string)($_SERVER['HTTP_ORIGIN'] ?? '') !== '' ? (string)$_SERVER['HTTP_ORIGIN'] : (string)($_SERVER['HTTP_REFERER'] ?? '');
if ($from !== '' && strtolower((string)parse_url($from, PHP_URL_HOST)) !== $host){ http_response_code(403); exit('Not allowed.'); }
$tok = (string)($_SESSION['wp_csrf'] ?? '');
if ($tok === '' || !hash_equals($tok, (string)($_POST['csrf'] ?? ''))){ http_response_code(403); exit('This page is out of date. Go back, reload it and try again.'); }

if ($act === 'settings'){
  if (!function_exists('user_can') || !user_can('portal_settings')){ http_response_code(403); exit('Only the owner can change the portal settings.'); }
  $on = (string)($_POST['remind'] ?? '') === '1';
  nx_settings_save($on);
  if ($on) nx_remind_wake();
  $back('cph_setup.php?nx=1#nx-reminders');
}

$job = valid_slug($slug) ? load_job($slug) : null;
if (!$job){ http_response_code(404); exit('Job not found.'); }
$adminUrl = 'admin.php?job=' . rawurlencode($slug);

if ($act === 'job_remind'){
  if (function_exists('cph_can_edit') && !cph_can_edit($job)){ http_response_code(403); exit('Only Winston and the office can change this.'); }
  $v = (string)($_POST['v'] ?? '');
  if (!in_array($v, ['', 'on', 'off'], true)) $v = '';
  cph_job_write($slug, function(&$j) use ($v){
    $j['nx'] = is_array($j['nx'] ?? null) ? $j['nx'] : [];
    if ($v === '') unset($j['nx']['remind']); else $j['nx']['remind'] = $v;
    log_activity($j, 'note', 'Reminder emails for this job: ' . ($v === '' ? 'same as Setup' : $v), '');
    return true;
  });
  if ($v === 'on') nx_remind_wake();
  $back($adminUrl . '&tab=client', 'Reminder emails for this job: ' . ($v === '' ? 'same as Setup > Client portal (' . (nx_settings()['remind'] ? 'on' : 'off') . ').' : $v . '.'));
}

if ($act === 'reopen'){
  if (function_exists('user_can') && !user_can('publish_quote')){ http_response_code(403); exit('Only the owner can reopen an agreement.'); }
  if (function_exists('user_can_open_job') && !user_can_open_job($job)){ http_response_code(403); exit('This job is not yours to open.'); }   // ARC1
  $cid = (string)($_POST['cid'] ?? '');
  if (!preg_match('/^[a-z0-9_-]{1,60}$/i', $cid)) $back($adminUrl . '&tab=contracts', 'Nothing was changed: that agreement was not found.');
  [$ok, $msg] = nx_reopen($slug, $cid, 14);
  $tab = (string)($_POST['back'] ?? '') === 'client' ? 'client' : 'contracts';
  $back($adminUrl . '&tab=' . $tab . ($tab === 'contracts' ? '&c=' . rawurlencode($cid) : ''), $ok ? $msg : 'Not reopened. ' . $msg);
}

http_response_code(400); exit('Not allowed.');
