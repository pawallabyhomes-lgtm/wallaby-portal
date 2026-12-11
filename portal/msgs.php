<?php
// msgs.php (pack v2.7) - two small jobs around client messages.
//
//   POST a=seen   j, k          the client opened their Messages. Marks them read, stamps each
//                               message with when it was opened, and tells Winston once.
//                               Authenticated by the client's own job key, same as the page itself.
//   GET  a=list   j             owner only. Every message with its delivery record, plus the
//                               documents that could be attached to one.
//
// Nothing here can post a message. Sending still goes through admin.php's own reply form, so there
// is exactly one way to message a client and no second path to keep in step.

require_once __DIR__ . '/lib.php';
portal_session();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$out = function ($d, $code = 200) {
  http_response_code($code);
  echo json_encode($d);
  exit;
};

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$slug = (string)($method === 'POST' ? ($_POST['j'] ?? '') : ($_GET['j'] ?? ''));
$job = $slug !== '' ? load_job($slug) : null;
if (!$job) $out(['ok' => false, 'error' => 'That job was not found.'], 404);

$owner = function_exists('is_admin') && is_admin() && (!function_exists('user_can_open_job') || user_can_open_job($job));   // ARC1: an office login that may open this job (an archived job is the owner's only)

// ---------------------------------------------------------------- the client opened their messages

if ($method === 'POST' && ($_POST['a'] ?? '') === 'seen') {
  $key = (string)($_POST['k'] ?? '');
  $okKey = !empty($job['clientkey']) && hash_equals((string)$job['clientkey'], $key);
  if (!$okKey || !($owner || portal_job_flag($job, 'c'))) $out(['ok' => false, 'error' => 'Not your page.'], 403);   // FD1: the key and the client's own sign-in, never the key alone

  // Winston looking at the client page as himself must not mark the client's messages as read.
  if ($owner) $out(['ok' => true, 'skipped' => 'owner preview', 'unread' => wmsg_unread($job)]);

  $mc1S = function_exists('mc1_seen_locked') ? mc1_seen_locked($job) : null;   // MC1.2: an MC1 job, under the job's lock on a fresh copy: the count, this client's own "opened", Activity, one write
  if ($mc1S !== null){ $job = $mc1S['job']; $n = (int)$mc1S['n']; } else $n = wmsg_mark_seen($job);
  if ($n) {
    $who = $mc1S !== null ? (string)$mc1S['who'] : (trim((string)($job['client'] ?? '')) !== '' ? $job['client'] : 'Your client');
    if ($mc1S === null){ log_activity($job, 'view', $who . ' opened ' . ($n === 1 ? 'your message' : 'your messages'), $who);
    save_job($job); }
    $b = function_exists('job_brand') ? job_brand($job) : ['name' => 'Wallaby'];
    portal_notify(
      'Message opened - ' . $who . ' - ' . $job['name'],
      $who . " opened " . ($n === 1 ? 'your message' : "your $n messages") . " on the project page.\n\n"
        . "Job: {$job['name']}\nOpened: " . date('M j, Y g:i A'),
      [
        'heading' => $b['name'],
        'sub' => 'Your client opened your message',
        'rows' => ['Who' => $who, 'Job' => $job['name'], 'Opened' => date('M j, Y g:i A')],
        'cta' => [PORTAL_BASE_URL . '/admin.php?job=' . urlencode($job['slug']) . '&tab=updates', 'Open the job'],
        'replyto' => 'info@wallabyhomes.com',
      ]
    );
  } elseif ($mc1S === null) {   // MC1.2: an MC1 job was written (or left alone) under the lock above
    save_job($job);
  }
  $out(['ok' => true, 'read' => $n, 'unread' => wmsg_unread($job)]);
}

// ---------------------------------------------------------------- the owner checking up

if ($method === 'GET' && ($_GET['a'] ?? '') === 'list') {
  if (!$owner) $out(['ok' => false, 'error' => 'Sign in as the owner first.'], 403);
  $msgs = [];
  foreach (($job['messages'] ?? []) as $i => $m) {
    $msgs[] = [
      'i'      => $i,
      'from'   => (string)($m['from'] ?? 'client'),
      'date'   => (string)($m['date'] ?? ''),
      'status' => wmsg_status_line($m),
      'doc'    => !empty($m['doc']) ? (string)($m['doc']['label'] ?? '') : '',
    ];
  }
  $out([
    'ok' => true,
    'slug' => (string)$job['slug'],
    'clientEmail' => trim((string)($job['client_email'] ?? '')),
    'client' => (string)($job['client'] ?? ''),
    'unread' => wmsg_unread($job),
    'seenAt' => (string)($job['client_seen_at'] ?? ''),
    'messages' => $msgs,
    'docs' => wmsg_client_docs($job),
  ]);
}

$out(['ok' => false, 'error' => 'Unknown action.'], 400);
