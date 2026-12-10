<?php
// cfile.php - the one door to a job's shared files (pack v1.4).
//
// Until now everything a client could see (drawings, photos, signed contracts, signature images)
// was served straight from data/<slug>/files/ by the web server, protected only by the random
// suffix in the file name. The job page had a login wall; the files did not. From v1.4 the data
// folder refuses direct requests (.htaccess) and this script serves a file only when the person
// asking has already been let into that job: an office session, or a job-page session whose
// audience flag was set by job.php (client / inspector / team). Internal-only sections keep
// their own door (ifile.php) outside the docroot; nothing here can reach them.
require_once __DIR__ . '/lib.php';

$deny = function($code = 404){ http_response_code($code); header('Content-Type: text/plain; charset=utf-8'); exit($code === 403 ? 'Sign in to the job page first, then try the link again.' : 'Not found.'); };

$slug = (string)($_GET['j'] ?? '');
$file = basename((string)($_GET['f'] ?? ''));
if (!valid_slug($slug) || $file === '' || $file[0] === '.') $deny();

portal_session();
$flags = $_SESSION['wp_files'][$slug] ?? null;
$allowed = is_admin() || ($flags && (!empty($flags['c']) || !empty($flags['p']) || !empty($flags['t']) || !empty($flags['o'])));
if (!$allowed){
  // A job login exists but this job's flags were never set (deep link straight to a file). Send them to the page, which sets them.
  $deny(403);
}

// Belt and braces: the file must be listed on a non-internal section of the job. Crew never get files at all.
$job = load_job($slug);
if (!$job) $deny();
// RL1: a role can change while someone is signed in; the team and inspector flags are checked against the job as it is now
if (!is_admin() && $flags && function_exists('rl1_file_flags')){
  $flags = rl1_file_flags($job, $flags);
  if (empty($flags['c']) && empty($flags['p']) && empty($flags['t']) && empty($flags['o'])) $deny(403);
}
$listed = null; $vis = 'all'; $secShown = true;
foreach (($job['sections'] ?? []) as $sec){
  if (sec_is_internal($sec)) continue;
  foreach (($sec['items'] ?? []) as $it){
    if (($it['file'] ?? '') === $file || ($it['thumb'] ?? '') === $file){ $listed = $it; $vis = $sec['vis'] ?? 'all'; $secShown = (($sec['shown'] ?? 'show') !== 'hide'); break 2; }
    foreach (($it['approvals'] ?? []) as $ap) if (($ap['sig'] ?? '') === $file){ $listed = $it; $vis = $sec['vis'] ?? 'all'; $secShown = (($sec['shown'] ?? 'show') !== 'hide'); break 3; }
    if (($it['approval']['sig'] ?? '') === $file){ $listed = $it; $vis = $sec['vis'] ?? 'all'; $secShown = (($sec['shown'] ?? 'show') !== 'hide'); break 2; }
  }
}
// signature PNGs and contract PDFs written by the office may sit outside the item list; the office can always fetch them
if (!$listed && !is_admin()) $deny();
// audience check mirrors job.php: client-only sections are for the client (and office), inspector sections for the inspector
if (!is_admin() && $flags){
  // RL1: someone who only has the inspector page gets only its folders (set to Inspector, and switched on), as on the page itself
  if (!empty($flags['p']) && empty($flags['c']) && empty($flags['t']) && empty($flags['o']) && ($vis !== 'permit' || !$secShown)) $deny();
  if ($vis === 'client' && empty($flags['c'])) $deny();
  // MS2 (9 Dec 2026): an inspector document Winston sent to the client in a message opens for the client; nothing else
  if ($vis === 'permit' && empty($flags['p']) && !(!empty($flags['c']) && function_exists('wmsg_sent_to_client') && wmsg_sent_to_client($job, $file))) $deny();
}

$base = realpath(DATA_DIR . '/' . $slug . '/files');
$path = $base ? realpath($base . '/' . $file) : false;
if (!$base || !$path || !str_starts_with($path, $base . DIRECTORY_SEPARATOR) || !is_file($path)) $deny();

$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$types = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'heic' => 'image/heic',
          'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'dwg' => 'application/octet-stream', 'dxf' => 'application/octet-stream', 'zip' => 'application/zip',
          'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
$ct = $types[$ext] ?? 'application/octet-stream';
$inline = in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4'], true) && !isset($_GET['dl']);
$name = $listed ? (function_exists('dl_name') ? dl_name($listed) : $file) : $file;
$name = preg_replace('/[^A-Za-z0-9._ -]+/', '-', (string)$name);
if (!str_ends_with(strtolower($name), '.' . $ext)) $name .= '.' . $ext;

header('Content-Type: ' . $ct);
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: default-src \'none\'; img-src \'self\'; media-src \'self\'; style-src \'unsafe-inline\'');
header('Cache-Control: private, max-age=300');
header('X-Robots-Tag: noindex, nofollow');
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"');
// Range support so videos scrub and big PDFs open page by page on a phone
$size = filesize($path);
if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)){
  $start = $m[1] !== '' ? (int)$m[1] : 0; $end = $m[2] !== '' ? (int)$m[2] : $size - 1;
  if ($start <= $end && $end < $size){
    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    header('Content-Length: ' . ($end - $start + 1));
    $fp = fopen($path, 'rb'); fseek($fp, $start); $left = $end - $start + 1;
    while ($left > 0 && !feof($fp)){ $chunk = fread($fp, min(65536, $left)); echo $chunk; $left -= strlen($chunk); }
    fclose($fp); exit;
  }
}
header('Accept-Ranges: bytes');
readfile($path);
