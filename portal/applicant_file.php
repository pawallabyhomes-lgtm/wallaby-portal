<?php
// applicant_file.php - serves a private applicant file (work photo, licence, resume, VIDEO ANSWER)
// from outside the web root. Deny by default. Signed-in office only, same door as ifile.php.
//
// Supports HTTP Range requests. That is not a nicety: Safari on iOS refuses to play a video at all
// unless the server answers 206 with a byte range, so without this the answers look broken on a phone.

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/applicant_lib.php';

function applicant_file_stop($code, $msg){
  http_response_code($code);
  header('Content-Type: text/plain; charset=UTF-8');
  header('X-Robots-Tag: noindex, nofollow');
  header('Cache-Control: private, no-store');
  exit($msg);
}

require_admin();
if (!user_can('applicants')) applicant_file_stop(403, 'Not available.');

$id = (string)($_GET['id'] ?? '');
$name = basename((string)($_GET['f'] ?? ''));
if (!applicant_valid_id($id) || $name === '' || $name[0] === '.' || strpbrk($name, "/\\\0") !== false){
  applicant_file_stop(404, 'Not found.');
}

$a = load_applicant($id);
if (!$a || !applicant_can_see($a)) applicant_file_stop(404, 'Not found.');

$base = realpath(applicant_private_dir($id));
$path = $base === false ? false : realpath($base . '/' . $name);
if ($base === false || $path === false || !is_file($path)
    || strncmp($path, $base . DIRECTORY_SEPARATOR, strlen($base) + 1) !== 0){
  applicant_file_stop(404, 'Not found.');
}

$types = [
  'jpg'=>'image/jpeg', 'jpeg'=>'image/jpeg', 'png'=>'image/png', 'webp'=>'image/webp',
  'gif'=>'image/gif', 'heic'=>'image/heic', 'pdf'=>'application/pdf',
  'mp4'=>'video/mp4', 'mov'=>'video/quicktime', 'webm'=>'video/webm',
];
$ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$mime = $types[$ext] ?? 'application/octet-stream';
$isMedia = isset($types[$ext]);
$disp = ($isMedia && !isset($_GET['dl'])) ? 'inline' : 'attachment';
$size = (int)filesize($path);
$fname = preg_replace('/[^\x20-\x7e]|"/', '', $name);

header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: default-src \'none\'; img-src \'self\'; media-src \'self\'');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: private, no-store, max-age=0');
header('Content-Disposition: ' . $disp . '; filename="' . $fname . '"');
header('Accept-Ranges: bytes');

$range = (string)($_SERVER['HTTP_RANGE'] ?? '');
$start = 0;
$end = $size - 1;

if ($range !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $m)){
  $sRaw = $m[1];
  $eRaw = $m[2];
  if ($sRaw === '' && $eRaw === ''){
    // "bytes=-" is meaningless; fall through and send the whole file.
  } elseif ($sRaw === ''){
    // suffix range: last N bytes
    $n = (int)$eRaw;
    if ($n <= 0) { http_response_code(416); header('Content-Range: bytes */' . $size); exit; }
    $start = max(0, $size - $n);
    $end = $size - 1;
  } else {
    $start = (int)$sRaw;
    $end = ($eRaw === '') ? ($size - 1) : (int)$eRaw;
    if ($end >= $size) $end = $size - 1;
    if ($start > $end || $start >= $size){
      http_response_code(416);
      header('Content-Range: bytes */' . $size);
      exit;
    }
  }
  http_response_code(206);
  header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
}

$length = $end - $start + 1;
header('Content-Length: ' . $length);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;

$fh = fopen($path, 'rb');
if (!$fh) applicant_file_stop(500, 'Could not open file.');
if ($start > 0) fseek($fh, $start);
$remaining = $length;
while ($remaining > 0 && !feof($fh)){
  $chunk = fread($fh, (int)min(262144, $remaining));
  if ($chunk === false || $chunk === '') break;
  echo $chunk;
  $remaining -= strlen($chunk);
  if (connection_aborted()) break;
  @flush();
}
fclose($fh);
