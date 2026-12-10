<?php
// cx_file.php (pack CX1) - the files a released agreement refers to, for the client and the office.
//
//   ?j=<slug>&c=<contract>&v=<version>&x=<letter>   an exhibit: the FROZEN copy kept at Generate,
//                                                   named by its own fingerprint, outside the web root
//   ?j=<slug>&c=<contract>&v=<version>&r=<file>     a file shared for reference with that version
//
// Who: an office login allowed this job, or the client of that job once their job page has let them in.
// What: only the version that is out with the client (the office can open any version). A later
// change in Documents never reaches this door: exhibits come from the frozen copy, so the client
// always downloads exactly what their agreement fingerprints.

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/cx_lib.php';

$deny = function ($code = 404) {
  http_response_code($code);
  header('Content-Type: text/plain; charset=utf-8');
  exit($code === 403 ? 'Open your project page first, then try the link again.' : 'Not found.');
};
$slug = (string)($_GET['j'] ?? '');
$cid = (string)($_GET['c'] ?? '');
$ver = (int)($_GET['v'] ?? 0);
if (!valid_slug($slug) || !preg_match('/^[a-z_]{2,40}$/', $cid) || $ver < 1) $deny();
$job = load_job($slug);
if (!$job) $deny();

portal_session();
// The office: a login that may open this job. The client: only after their job page let them in (it sets this flag
// behind the job's own sign-in wall), exactly like cfile.php. A key in the address alone is never enough.
$office = is_admin() && (!function_exists('user_can_open_job') || user_can_open_job($job));
$client = function_exists('portal_job_flag') ? portal_job_flag($job, 'c') : !empty($_SESSION['wp_files'][$slug]['c']);   // CORE 2: the pass belongs to the person (FD1)
if (!$office && !$client) $deny(403);
session_write_close();   // a big download must not hold the session lock

$rel = $job['contracts'][$cid]['released'] ?? null;
if (!$office && (!$rel || (int)$rel['v'] !== $ver)) $deny();
$vals = null;
foreach (($job['contracts'][$cid]['versions'] ?? []) as $v) if ((int)($v['v'] ?? 0) === $ver) $vals = $v['vals'] ?? null;
$d = $vals ? json_decode((string)($vals['CX_ROWS'] ?? ''), true) : null;
if (!is_array($d)) $deny();

$path = ''; $name = '';
if (isset($_GET['x'])) {
  $x = (string)$_GET['x'];
  foreach ($d['exhibits'] as $e) if ((string)$e['letter'] === $x && !empty($e['frozen'])) {
    $p = cx_frozen_dir($slug) . '/' . basename((string)$e['frozen']);
    if (is_file($p) && hash_equals((string)$e['sha256'], substr(basename($p), 0, 64))) {
      $path = $p;
      $name = ($d['letters'] ? 'Exhibit ' . $e['letter'] . ' - ' : '') . $e['name'] . ' - ' . $e['title'];
    }
  }
} elseif (isset($_GET['r'])) {
  $r = basename((string)$_GET['r']);
  foreach ($d['refs'] as $ref) if ((string)$ref['file'] === $r) {
    foreach (($job['sections'] ?? []) as $sec) {
      if (sec_is_internal($sec)) continue;
      foreach (($sec['items'] ?? []) as $it) if (($it['file'] ?? '') === $r) { $path = sec_files_dir($slug, $sec) . '/' . $r; $name = (string)(($it['label'] ?? '') ?: $r); }
    }
  }
}
if ($path === '' || !is_file($path)) $deny();

$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$types = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'heic' => 'image/heic', 'dwg' => 'application/octet-stream', 'dxf' => 'application/octet-stream', 'zip' => 'application/zip', 'mp4' => 'video/mp4', 'mov' => 'video/quicktime'];
$name = trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Za-z0-9._, -]+/', ' ', $name)));
if ($name === '') $name = 'document';
if (!str_ends_with(strtolower($name), '.' . $ext)) $name .= '.' . $ext;
header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'");
header('Cache-Control: private, max-age=300');
header('X-Robots-Tag: noindex, nofollow');
header('Content-Disposition: ' . (isset($_GET['view']) && $ext === 'pdf' ? 'inline' : 'attachment') . '; filename="' . $name . '"');
header('Content-Length: ' . filesize($path));
readfile($path);
