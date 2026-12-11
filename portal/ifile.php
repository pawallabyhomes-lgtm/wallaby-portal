<?php
// ifile.php - hands over a file that belongs to an "Internal only (just me)" section.
//
// Those files are stored outside the web root (see PORTAL_PRIVATE_DIR in lib.php),
// so there is no web address that reaches them and this script is the only door.
// It refuses anyone who is not signed in as the owner, including Joanna on a Staff
// login and including someone who is not signed in at all.
//
// Deny by default: every check below has to pass, and anything unexpected is a 404
// so this page never confirms whether a given file exists.

require_once __DIR__ . '/lib.php';

function ifile_stop($code, $msg){
  http_response_code($code);
  header('Content-Type: text/plain; charset=UTF-8');
  header('X-Robots-Tag: noindex, nofollow');
  header('Cache-Control: private, no-store');
  exit($msg);
}

$slug = (string)($_GET['j'] ?? '');
$name = basename((string)($_GET['f'] ?? ''));

// 2. the job and the filename have to look sane before anything touches the disk
if (!valid_slug($slug) || $name === '' || $name[0] === '.' || strpbrk($name, "/\\\0") !== false){
  ifile_stop(404, 'Not found.');
}

$job = load_job($slug);
if (!$job) ifile_stop(404, 'Not found.');

// 3. Find the file in the job record. Internal files stay owner-only and
//    live outside the web root. Other files live under data/<slug>/files/
//    and need a client/permit/team key or an owner session (same check as job.php).
// CORE2: the rulebook finds it (core/access.php): every folder that lists it, signatures of every signer included.
// A shared folder wins over an Internal one; only a file no shared folder lists is an Internal file.
$__hits = acc_file_hits($job, $name);
$publicSec = null;
foreach ($__hits as [$__s]) if (!sec_is_internal($__s)){ $publicSec = $__s; break; }
$internal = $__hits && !$publicSec;

$owner = user_can('see_internal') && (!function_exists('user_can_open_job') || user_can_open_job($job)); // false when nobody is signed in; ARC1: and the job is one this login may open

if ($internal){
  if (!$owner){
    ifile_stop(403, 'Not available. This file is in an internal section and only the owner can open it.');
  }
  $base = realpath(job_private_dir($slug));
  $path = $base === false ? false : realpath($base . '/' . $name);
  if ($base === false || $path === false || !is_file($path)
      || strncmp($path, $base . DIRECTORY_SEPARATOR, strlen($base) + 1) !== 0){
    ifile_stop(404, 'Not found.');
  }
} elseif ($publicSec){
  // FD1 (10 Dec 2026): a link key in the address (k=, p=, t=) no longer opens anything here. Only a browser that
  // came through the job page's sign-in wall (its session flags) or the office.
  portal_session();
  $sess = $_SESSION['wp_files'][$slug] ?? [];
  if (!$owner && is_array($sess) && function_exists('rl1_file_flags')) $sess = rl1_file_flags($job, $sess);   // RL1: a role that changed while they were signed in counts at once
  $auth = [
    'c' => !empty($sess['c']),
    'p' => !empty($sess['p']),
    't' => !empty($sess['t']),
    'o' => $owner || (!empty($sess['o']) && is_admin() && (!function_exists('user_can_open_job') || user_can_open_job($job))),   // CORE 2: the office pass counts only for an office login that may open this job
  ];
  // CORE 2: the one rulebook's answer (core/access.php), the same as every other file door
  $ok = $auth['o'] || (function_exists('acc_can_open_file') && acc_can_open_file($job, $name, acc_audiences_from_flags($auth)));
  if (!$ok){
    ifile_stop(403, 'Not available. Open your job page and sign in first, then try the link again.');
  }
  $base = realpath(__DIR__ . '/data/' . $slug . '/files');
  $path = $base === false ? false : realpath($base . '/' . $name);
  if ($base === false || $path === false || !is_file($path)
      || strncmp($path, $base . DIRECTORY_SEPARATOR, strlen($base) + 1) !== 0){
    ifile_stop(404, 'Not found.');
  }
} else {
  ifile_stop(404, 'Not found.');
}

// 5. serve it, as an exact type, never sniffed, never cached, never indexed
$types = [
  'pdf'=>'application/pdf', 'jpg'=>'image/jpeg', 'jpeg'=>'image/jpeg', 'png'=>'image/png',
  'webp'=>'image/webp', 'gif'=>'image/gif', 'heic'=>'image/heic',
  'mp4'=>'video/mp4', 'mov'=>'video/quicktime',
];
$ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$mime = $types[$ext] ?? 'application/octet-stream';
$disp = (isset($types[$ext]) && !isset($_GET['dl'])) ? 'inline' : 'attachment';

if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // FD1: a big file never holds the session open
header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: default-src \'none\'; img-src \'self\'; media-src \'self\'');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: private, no-store, max-age=0');
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . $disp . '; filename="' . preg_replace('/[^\x20-\x7e]|"/', '', $name) . '"');
readfile($path);
