<?php
// dp1_api.php - pack DP1 (20 Nov 2026). POST only, from a page on this same site.
//   act=set    Winston or the office (owner or staff with all jobs, the same people who may change a client's page):
//              new dates for one or more schedule steps, from dragging the bars. Each change carries the dates the page
//              showed; if the job has changed since, nothing is written (409, "reload"). JSON in, JSON out.
//   act=sent   the client, with the job's own client key: "I've sent it" for one open QuickBooks invoice on the
//              Payments card. Writes job['dp1_sent'], one line in the job's activity, emails the office and puts a
//              to-do in To hand out. Once per invoice in 12 hours. Answers with a redirect back to the page.
//   act=zelle  the owner (portal settings): the Zelle details in Setup > Client portal. Redirects back.
require_once __DIR__ . '/lib.php';
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
$act = (string)($_POST['act'] ?? '');
$json = function($code, array $a){ http_response_code($code); header('Content-Type: application/json; charset=utf-8'); echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; };
$plain = function($code, $msg){ http_response_code($code); header('Content-Type: text/plain; charset=utf-8'); exit($msg); };
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST'){ header('Allow: POST'); $plain(405, 'Not allowed.'); }
if (!function_exists('dp1_on') || !dp1_on()) $plain(404, 'Not found.');
// the same site only (a form or a fetch from one of the portal's own pages)
$host = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
$from = (string)($_SERVER['HTTP_ORIGIN'] ?? '') !== '' ? (string)$_SERVER['HTTP_ORIGIN'] : (string)($_SERVER['HTTP_REFERER'] ?? '');
$fromHost = strtolower((string)parse_url($from, PHP_URL_HOST));
$sameSite = $host !== '' && $fromHost !== '' && $fromHost === $host;

/* ------------------------------------------------------------------ the bars */
if ($act === 'set'){
  portal_session();
  if (!is_admin()) $json(403, ['ok' => false, 'msg' => 'Sign in to the office first.']);
  if (!empty($_SESSION['wp_mustpw'])) $json(403, ['ok' => false, 'msg' => 'Set your new password first.']);
  if ($from !== '' && !$sameSite) $json(403, ['ok' => false, 'msg' => 'Not allowed.']);
  $tok = (string)($_SESSION['wp_csrf'] ?? '');
  if ($tok === '' || !hash_equals($tok, (string)($_POST['csrf'] ?? ''))) $json(403, ['ok' => false, 'msg' => 'This page is out of date. Reload it and try again.']);
  $slug = (string)($_POST['job'] ?? '');
  $job = valid_slug($slug) ? load_job($slug) : null;
  if (!$job) $json(404, ['ok' => false, 'msg' => 'That job was not found.']);
  if (!dp1_can_drag($job)) $json(403, ['ok' => false, 'msg' => 'Only Winston and the office can move the schedule.']);
  session_write_close();
  $changes = json_decode((string)($_POST['changes'] ?? ''), true);
  if (!is_array($changes)) $json(400, ['ok' => false, 'msg' => 'Nothing to save.']);
  $why = in_array((string)($_POST['why'] ?? ''), ['move', 'after', 'undo'], true) ? (string)$_POST['why'] : 'move';
  [$ok, $msg, $after, $code] = dp1_apply($slug, $changes, $why);
  $json($code, ['ok' => $ok, 'msg' => $msg, 'tasks' => $after]);
}

/* ------------------------------------------------------------------ "I've sent it" (the client) */
if ($act === 'sent'){
  $slug = (string)($_POST['j'] ?? ''); $k = (string)($_POST['k'] ?? ''); $key = (string)($_POST['inv'] ?? $_POST['doc'] ?? '');
  if (!$sameSite) $plain(403, 'Not allowed.');
  if (!valid_slug($slug) || $k === '') $plain(400, 'Not allowed.');
  $job = load_job($slug);
  if (!$job || (string)($job['clientkey'] ?? '') === '' || !hash_equals((string)$job['clientkey'], $k)) $plain(403, 'Not allowed.');
  if (!portal_job_flag((string)$job['slug'], 'c')) $plain(403, 'Open your project page and sign in first.');   // FD1: the key alone is never a sign-in
  $back = (defined('PORTAL_BASE_URL') ? PORTAL_BASE_URL : '') . '/' . rawurlencode($slug) . '?k=' . rawurlencode($k) . '#cph-money';
  $go = function() use ($back){ header('Location: ' . $back, true, 303); exit; };   // whatever happens from here, the client lands back on the card
  if (mb_strlen($key) > 40) $go();
  [$open] = dp1_open_invoices($job);
  $inv = null; foreach ($open as $x) if (dp1_inv_key($x) === $key) $inv = $x;
  if (!$inv) $go();                                                     // paid since, or not this job's: nothing to do
  $name = trim((string)($job['client'] ?? ''));
  portal_session(); $me = function_exists('current_user') ? current_user() : null; session_write_close();
  if (is_array($me) && ($me['role'] ?? '') === 'client' && trim((string)($me['name'] ?? '')) !== '') $name = trim((string)$me['name']);   // TC1: the client who pressed it, by name
  $first = $name !== '' ? trim(explode(' ', $name)[0]) : '';
  $who = $name !== '' ? $name : 'The client';
  $amt = dp1_money((float)($inv['balance'] ?? 0)); $label = dp1_inv_name($inv);
  $fresh = false;
  job_update($slug, function(&$j) use ($key, $inv, $who, $amt, $label, &$fresh){
    $prev = dp1_sent_for($j, $inv);
    if ($prev && (int)$prev['ts'] > time() - 12 * 3600) return false;   // a double tap or the back button: checked under the job's lock
    $j['dp1_sent'] = array_slice(array_values(array_filter((array)($j['dp1_sent'] ?? []), 'is_array')), -29);
    $j['dp1_sent'][] = ['inv' => $key, 'doc' => (string)($inv['doc'] ?? ''), 'amount' => round((float)($inv['balance'] ?? 0), 2), 'ts' => time(), 'name' => $who, 'how' => 'zelle'];
    if (function_exists('log_activity')) log_activity($j, 'payment', $who . ' says they sent ' . $amt . ' by Zelle for ' . lcfirst($label) . '.', $who);
    $fresh = true;
    return true;
  });
  if (!$fresh) $go();
  $jobName = (string)($job['name'] ?? $slug); $when = date('M j, Y g:i A');
  if (function_exists('portal_notify')){
    @portal_notify('Zelle sent: ' . $who . ', ' . $amt . ' (' . lcfirst($label) . ')',
      $who . " pressed \"I've sent it\" on their project page:\n\n  " . $label . ', ' . $amt . " by Zelle\n\nJob: " . $jobName . "\nWhen: " . $when
      . "\n\nCheck the bank, then record the payment in QuickBooks. The client's Payments card says \"We'll confirm when it lands\" until QuickBooks shows the invoice paid.",
      ['heading' => 'Zelle payment sent', 'sub' => $jobName,
       'intro' => $who . " pressed \"I've sent it\" on their project page. Check the bank, then record the payment in QuickBooks. Their Payments card says \"We'll confirm when it lands\" until QuickBooks shows the invoice paid.",
       'rows' => ['Invoice' => $label, 'Amount' => $amt, 'Paid by' => 'Zelle', 'Job' => $jobName, 'When' => $when],
       'cta' => [(defined('PORTAL_BASE_URL') ? PORTAL_BASE_URL : '') . '/admin.php?job=' . rawurlencode($slug) . '&tab=client', 'Open this job']]);
  }
  if (function_exists('todo_add') && (!function_exists('todos_enabled') || todos_enabled())){
    $GLOBALS['WT_ACTOR'] = ['id' => 'client', 'name' => $who, 'first' => $first !== '' ? $first : 'Client', 'role' => 'client'];
    @todo_add(['title' => 'Check the bank for ' . ($first !== '' ? $first . "'s" : "the client's") . ' Zelle, ' . $amt . ' (' . lcfirst($label) . '), then record it in QuickBooks', 'job' => $slug, 'due' => date('Y-m-d'), 'src_kind' => 'client', 'src_label' => 'Payments card']);
    unset($GLOBALS['WT_ACTOR']);
  }
  $go();
}

/* ------------------------------------------------------------------ the Zelle details (Setup > Client portal) */
if ($act === 'zelle'){
  portal_session();
  $backTo = function($q){ header('Location: cph_setup.php?dp1=' . $q . '#dp1-zelle', true, 303); exit; };
  if (!is_admin()) $plain(403, 'Sign in to the office first.');
  if (!$sameSite) $plain(403, 'Not allowed.');
  if (!function_exists('cph_can_settings') || !cph_can_settings()) $plain(403, 'Only the owner can change the portal settings.');
  $tok = (string)($_SESSION['wp_csrf'] ?? '');
  if ($tok === '' || !hash_equals($tok, (string)($_POST['csrf'] ?? ''))) $plain(403, 'This page is out of date. Go back, reload it and try again.');
  [$ok, $msg] = dp1_settings_save($_POST);
  if (!$ok){ $_SESSION['dp1_err'] = $msg; $backTo('bad'); }
  unset($_SESSION['dp1_err']);
  $backTo('saved');
}

$plain(400, 'Unknown request.');
