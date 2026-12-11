<?php
// apply_upload.php - receives one video answer from the applicant's phone, in chunks.
// No login. The only key is the applicant's private token, which also expires.
//
// Chunked on purpose: a 90 second video is 8 to 20 MB, and shared hosting PHP limits plus a phone
// on a weak signal make one big POST the least reliable way to move it. Chunks retry cheaply.
//
// POST apply_upload.php?t=<token>&q=<1..N>&seq=<0..>&last=<0|1>&secs=<int>&mime=<webm|mp4>
// Body is the raw chunk. Replies JSON.

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/applicant_lib.php';

const APPLY_MAX_ANSWER_BYTES = 60 * 1024 * 1024;   // one answer
const APPLY_MAX_CHUNK_BYTES  = 6 * 1024 * 1024;    // one POST

function apply_up_out($code, $payload){
  http_response_code($code);
  header('Content-Type: application/json; charset=UTF-8');
  header('X-Robots-Tag: noindex, nofollow');
  header('Cache-Control: private, no-store');
  echo json_encode($payload, JSON_UNESCAPED_SLASHES);
  exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') apply_up_out(405, ['ok'=>false, 'error'=>'POST only']);

$token = (string)($_GET['t'] ?? '');
$a = applicant_by_token($token);
if (!$a) apply_up_out(403, ['ok'=>false, 'error'=>'This link is not valid any more.']);

$q = (int)($_GET['q'] ?? 0);
if ($q < 1 || $q > applicant_question_count($a)) apply_up_out(400, ['ok'=>false, 'error'=>'Bad question number']);

$seq  = max(0, (int)($_GET['seq'] ?? 0));
$last = ((string)($_GET['last'] ?? '0')) === '1';
$secs = (int)($_GET['secs'] ?? 0);
$mime = (stripos((string)($_GET['mime'] ?? ''), 'mp4') !== false) ? 'video/mp4' : 'video/webm';

$body = file_get_contents('php://input');
if ($body === false) $body = '';
if (strlen($body) > APPLY_MAX_CHUNK_BYTES) apply_up_out(413, ['ok'=>false, 'error'=>'Chunk too large']);

$dir = applicant_private_dir($a['id']);
if (!is_dir($dir) && !@mkdir($dir, 0750, true)) apply_up_out(500, ['ok'=>false, 'error'=>'Storage not available']);

$part = $dir . '/.part-q' . $q . '-' . substr(preg_replace('/[^a-f0-9]/', '', $token), 0, 12) . '.tmp';

// seq 0 starts a fresh take, so a re-record never lands on top of the previous attempt.
if ($seq === 0 && is_file($part)) @unlink($part);

if (is_file($part) && filesize($part) + strlen($body) > APPLY_MAX_ANSWER_BYTES){
  @unlink($part);
  apply_up_out(413, ['ok'=>false, 'error'=>'That answer is too long. Keep it under 90 seconds.']);
}

if ($body !== ''){
  $fh = @fopen($part, $seq === 0 ? 'wb' : 'ab');
  if (!$fh) apply_up_out(500, ['ok'=>false, 'error'=>'Could not save']);
  if (flock($fh, LOCK_EX)){
    fwrite($fh, $body);
    fflush($fh);
    flock($fh, LOCK_UN);
  }
  fclose($fh);
  @chmod($part, 0640);
}

if (!$last){
  apply_up_out(200, ['ok'=>true, 'received'=>(int)@filesize($part), 'done'=>false]);
}

if (!is_file($part) || filesize($part) < 1024){
  @unlink($part);
  apply_up_out(400, ['ok'=>false, 'error'=>'That recording did not come through. Please try again.']);
}

// Reload rather than trusting the copy we fetched before the upload: another answer may have
// finished in between, and this is a read-modify-write on the same record.
$fresh = load_applicant($a['id']) ?: $a;
$fresh['token'] = $a['token'];
if (!applicant_store_video($fresh, $q, $part, $mime, $secs)){
  @unlink($part);
  apply_up_out(500, ['ok'=>false, 'error'=>'Could not store that answer']);
}

$count = applicant_video_count($fresh);
$total = applicant_question_count($fresh);
$wasDone = !empty($fresh['video_done']);
if ($count >= $total) $fresh['video_done'] = true;

applicant_log($fresh, 'video', 'Recorded answer ' . $q . ' of ' . $total . '.', 'applicant', $fresh['contact']['name'] ?: 'Applicant');

if (($fresh['stage'] ?? 'new') === 'new') applicant_set_stage($fresh, 'video');

save_applicant($fresh);

// Tell the office once, when the whole set is in, not once per answer.
if (!$wasDone && $count >= $total && function_exists('portal_notify')){
  $who = $fresh['contact']['name'] ?: 'An applicant';
  $base = defined('PORTAL_BASE_URL') ? rtrim((string)PORTAL_BASE_URL, '/') : '';
  $cta = $base !== '' ? [$base . '/applicants.php?id=' . rawurlencode($fresh['id']), 'Watch the answers'] : null;
  portal_notify(
    'Video interview complete - ' . $who,
    $who . ' finished all ' . $total . " video answers for " . $fresh['role'] . ".\n"
      . 'Phone: ' . ($fresh['contact']['phone'] ?: '-') . "\n"
      . 'Applicant: ' . $fresh['id'] . "\n",
    [
      'heading' => 'Wallaby Homes',
      'sub' => 'Video interview complete',
      'intro' => $who . ' recorded all ' . $total . ' answers. They are ready to watch in the portal.',
      'rows' => [
        'Name' => $fresh['contact']['name'] ?: '-',
        'Phone' => $fresh['contact']['phone'] ?: '-',
        'Role' => $fresh['role'],
        applicant_role_text($fresh, 'truck') => $fresh['truck'] ?: '-',
        applicant_role_text($fresh, 'years') => $fresh['years'] ?: '-',
        'Answers' => $count . ' of ' . $total,
      ],
      'cta' => $cta,
    ]
  );
}

apply_up_out(200, [
  'ok' => true,
  'done' => true,
  'q' => $q,
  'count' => $count,
  'total' => $total,
  'all_done' => $count >= $total,
]);
