<?php
// cx_api.php (pack CX1) - the contract documents step's small endpoint. Office logins only.
//
//   GET  ?a=thumb&j=<slug>&f=<file>         the first-page picture of a PDF on the job (made once, then kept)
//   POST  a=thumb_save  j, csrf, f, img      a first page drawn by the owner's browser, kept for next time
//   POST  a=upload      j, csrf, kind, file  a PDF for an exhibit slot, saved to Documents with that kind
//
// Same door as docmove.php: is_admin() plus the session CSRF token on every write, and every
// write goes through save_job(). Nothing here can be reached by a client, team member or inspector.

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/cx_lib.php';
portal_session();
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$fail = function ($code, $msg) {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode(['ok' => false, 'error' => $msg]);
  exit;
};
if (!is_admin()) $fail(403, 'Sign in first.');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$a = (string)($method === 'POST' ? ($_POST['a'] ?? '') : ($_GET['a'] ?? ''));
$slug = (string)($method === 'POST' ? ($_POST['j'] ?? '') : ($_GET['j'] ?? ''));
$job = valid_slug($slug) ? load_job($slug) : null;
if (!$job) $fail(404, 'That job was not found.');
if (function_exists('user_can_open_job') && !user_can_open_job($job)) $fail(403, 'That job is not one of yours.');

// find a shared (non-internal) item by file name
$find = function ($job, $file) {
  foreach (($job['sections'] ?? []) as $si => $sec) {
    if (sec_is_internal($sec)) continue;
    foreach (($sec['items'] ?? []) as $ii => $it) if (($it['file'] ?? '') === $file) return [$si, $ii];
  }
  return [null, null];
};

if ($method !== 'POST') {
  session_write_close();   // drawing a page of a 25 MB set must not hold up Save in the same browser
  if ($a !== 'thumb') $fail(400, 'Unknown request.');
  $file = basename((string)($_GET['f'] ?? ''));
  [$si, $ii] = $find($job, $file);
  if ($si === null || !preg_match('/\.pdf$/i', $file)) $fail(404, 'No picture.');
  $dir = sec_files_dir($job['slug'], $job['sections'][$si]);
  $it = $job['sections'][$si]['items'][$ii];
  $tn = (string)($it['cx']['thumb'] ?? '');
  if ($tn === '' || !is_file("$dir/$tn")) {
    // make it on the server if this host can; otherwise answer 404 and the browser draws it
    $tn = cx_thumb_name($file);
    if (!is_file("$dir/$file") || filesize("$dir/$file") === 0 || !cx_thumb_make("$dir/$file", "$dir/$tn")) $fail(404, 'No picture yet.');
    job_update($job['slug'], function (&$j) use ($si, $ii, $file, $tn) {
      if (($j['sections'][$si]['items'][$ii]['file'] ?? '') !== $file) return false;
      $j['sections'][$si]['items'][$ii]['cx']['thumb'] = $tn;
      return true;
    });
  }
  header('Content-Type: image/jpeg');
  header('Cache-Control: private, max-age=86400');
  header('Content-Length: ' . filesize("$dir/$tn"));
  readfile("$dir/$tn");
  exit;
}

csrf_check();
header('Content-Type: application/json; charset=utf-8');

if ($a === 'thumb_save') {
  $file = basename((string)($_POST['f'] ?? ''));
  [$si, $ii] = $find($job, $file);
  if ($si === null || !preg_match('/\.pdf$/i', $file)) $fail(404, 'That file is not on this job.');
  $img = (string)($_POST['img'] ?? '');
  if (!preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$#', $img, $m)) $fail(400, 'Not a picture.');
  $bin = base64_decode($m[1], true);
  if ($bin === false || strlen($bin) < 200 || strlen($bin) > 1500000 || substr($bin, 0, 3) !== "\xFF\xD8\xFF") $fail(400, 'Not a picture.');
  if (function_exists('imagecreatefromstring') && !@imagecreatefromstring($bin)) $fail(400, 'Not a picture.');
  $dir = sec_files_dir($job['slug'], $job['sections'][$si]);
  $tn = cx_thumb_name($file);
  if (@file_put_contents("$dir/$tn", $bin, LOCK_EX) === false) $fail(500, 'Could not save the picture.');
  @chmod("$dir/$tn", 0644);
  $ok = job_update($job['slug'], function (&$j) use ($si, $ii, $file, $tn) {
    if (($j['sections'][$si]['items'][$ii]['file'] ?? '') !== $file) return false;
    $j['sections'][$si]['items'][$ii]['cx']['thumb'] = $tn;
    return true;
  });
  echo json_encode(['ok' => (bool)$ok]);
  exit;
}

if ($a === 'upload') {
  $kind = (string)($_POST['kind'] ?? '');
  if (!isset(cx_kinds()[$kind]) || in_array($kind, cx_no_exhibit_kinds(), true)) $fail(400, 'That is not a kind of document an exhibit can be.');
  $F = $_FILES['file'] ?? null;
  if (!$F || ($F['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) $fail(400, 'The upload did not arrive. It may be over the server size limit.');
  $orig = (string)$F['name'];
  if (strtolower(pathinfo($orig, PATHINFO_EXTENSION)) !== 'pdf') $fail(400, 'Only a PDF can be attached here.');
  if ((int)$F['size'] > PORTAL_MAX_UPLOAD_MB * 1048576) $fail(400, 'That PDF is bigger than ' . PORTAL_MAX_UPLOAD_MB . ' MB.');
  if ((int)$F['size'] === 0) $fail(400, 'That PDF is empty.');
  $head = (string)@file_get_contents($F['tmp_name'], false, null, 0, 1024);
  if (strpos($head, '%PDF') === false) $fail(400, 'That file is not a PDF inside.');

  // the folder: the job's Contract document folder when it has one; else one already used for this kind,
  // else a hidden "Contract exhibits" folder for the client
  $rows = cx_files($job); $secId = '';
  $set = cx_set_folder($job);
  if ($set) $secId = $set['id'];
  else foreach ($rows as $r) if ($r['kind'] === $kind) { $secId = $r['sec']; break; }
  $lbl = cx_kinds()[$kind];
  $base = preg_replace('/[-_]+/', ' ', preg_replace('/\.[^.]+$/', '', clean_filename($orig)));
  $saved = null;
  $out = job_update($job['slug'], function (&$j) use (&$secId, $kind, $F, $orig, $base, &$saved) {
    $si = null;
    foreach ($j['sections'] as $k => $s) if (($s['id'] ?? '') === $secId && !sec_is_internal($s)) $si = $k;
    if ($si === null) {
      foreach ($j['sections'] as $k => $s) if (($s['name'] ?? '') === 'Contract exhibits' && !sec_is_internal($s)) $si = $k;
      if ($si === null) { $j['sections'][] = ['id' => bin2hex(random_bytes(4)), 'name' => 'Contract exhibits', 'items' => [], 'vis' => 'client', 'shown' => 'hide']; $si = count($j['sections']) - 1; }
    }
    $dir = sec_files_dir($j['slug'], $j['sections'][$si]);
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $try = stored_filename($dir, $orig);
    if (!move_uploaded_file($F['tmp_name'], "$dir/$try")) return false;
    @chmod("$dir/$try", 0644);
    $it = ['file' => $try, 'label' => $base, 'rev' => '', 'date' => date('M j, Y'), 'ts' => time(), 'size' => filesize("$dir/$try"), 'type' => 'pdf',
           'by' => function_exists('portal_actor_name') ? portal_actor_name() : 'Owner', 'cx' => ['kind' => $kind]];   // issued: the title block date is set in Documents, not guessed as today
    $tn = cx_thumb_name($try);
    if (cx_thumb_make("$dir/$try", "$dir/$tn")) $it['cx']['thumb'] = $tn;
    $j['sections'][$si]['items'][] = $it;
    log_activity($j, 'upload', 'You uploaded ' . $base . ' to ' . $j['sections'][$si]['name'] . ' for a contract exhibit');
    $saved = $try;
    return true;
  });
  if (!$out || !$saved) $fail(500, 'Could not save the PDF. Nothing was changed.');
  $d = cx_data($out, '', []);
  foreach ($d['files'] as $f) if ($f['id'] === $saved) { echo json_encode(['ok' => true, 'file' => $f, 'files' => $d['files'], 'set' => $d['set']]); exit; }   // all of them: older / newer can change
  $fail(500, 'Saved, but it could not be read back. Refresh the page.');
}

$fail(400, 'Unknown request.');
