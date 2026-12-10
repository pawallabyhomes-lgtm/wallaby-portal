<?php
// cthumb.php (CP1.1, 3 Nov 2026) - the first-page preview picture of a job's PDF.
//
// The server cannot draw PDFs (no Imagick or Ghostscript), so the client's browser draws page 1 once with pdf.js
// (clientdocs.js) and sends the picture here; after that every visit shows it straight away.
//   GET  cthumb.php?j=<slug>&f=<file.pdf>   the picture, or 404 if there is none yet
//   POST j, f, csrf, thumb (a JPEG)          keep it (the first one wins; a picture is never replaced)
// Who may read one: exactly who may open that PDF on the job page. The same session flags cfile.php checks
// (set by job.php for the client, the inspector and the team), or the office; the PDF must be listed in a folder that
// person can see (not Internal only, not switched off, the client's folders for the client, the inspector's for the
// inspector). Who may send one: only the client's page draws previews, so only a client session or the office may
// (a team or inspector session gets 403; it may still read). Pictures live in data/<slug>/thumbs/, which the web
// server never serves directly.
require_once __DIR__ . '/lib.php';

function cth_out($code, $msg){ http_response_code($code); header('Content-Type: text/plain; charset=utf-8'); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff'); exit($msg); }

$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$slug = (string)($isPost ? ($_POST['j'] ?? '') : ($_GET['j'] ?? ''));
$file = (string)($isPost ? ($_POST['f'] ?? '') : ($_GET['f'] ?? ''));
if (!valid_slug($slug) || $file === '' || strlen($file) > 200 || $file !== basename($file) || $file[0] === '.'
    || strpbrk($file, "/\\\0") !== false || strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'pdf') cth_out(404, 'Not found.');

portal_session();
$admin = function_exists('is_admin') && is_admin();
$flags = $_SESSION['wp_files'][$slug] ?? null;
$flags = is_array($flags) ? $flags : [];
if (!$admin && empty($flags['c']) && empty($flags['p']) && empty($flags['t']) && empty($flags['o'])) cth_out(403, 'Sign in to the job page first.');
if ($isPost && !$admin && empty($flags['c']) && empty($flags['o'])) cth_out(403, 'Not allowed.');   // CP1.1: the team and the inspector may look, not set the picture the client sees

$job = load_job($slug);
if (!$job) cth_out(404, 'Not found.');
if (!$admin && function_exists('rl1_file_flags')) $flags = rl1_file_flags($job, $flags);   // RL1: a role that changed while they were signed in counts at once

// may this person see this PDF? (mirrors job.php's folder rules and cfile.php's audience check)
$ok = false;
foreach (($job['sections'] ?? []) as $sec){
  if (sec_is_internal($sec)) continue;
  $listed = false;
  foreach (($sec['items'] ?? []) as $it){ if (($it['file'] ?? '') === $file){ $listed = true; break; } }
  if (!$listed) continue;
  $vis = (string)($sec['vis'] ?? 'all');
  $shown = (($sec['shown'] ?? 'show') !== 'hide');
  if ($admin || !empty($flags['o'])){ $ok = true; break; }
  if (!$shown) continue;
  if (!empty($flags['c']) && in_array($vis, ['all', 'client', 'team'], true)){ $ok = true; break; }
  if (!empty($flags['t']) && in_array($vis, ['all', 'team'], true)){ $ok = true; break; }
  if (!empty($flags['p']) && $vis === 'permit'){ $ok = true; break; }
}
if (!$ok) cth_out(404, 'Not found.');

$dir = DATA_DIR . '/' . $slug . '/thumbs';
$path = $dir . '/' . $file . '.jpg';

if (!$isPost){
  if (!is_file($path)) cth_out(404, 'No preview yet.');
  header('Content-Type: image/jpeg');
  header('X-Content-Type-Options: nosniff');
  header("Content-Security-Policy: default-src 'none'");
  header('Cache-Control: private, max-age=86400');
  header('X-Robots-Tag: noindex, nofollow');
  header('Content-Length: ' . filesize($path));
  readfile($path);
  exit;
}

// ---- POST: keep a new preview
$tok = (string)($_SESSION['wp_csrf'] ?? '');
if ($tok === '' || !hash_equals($tok, (string)($_POST['csrf'] ?? ''))) cth_out(403, 'This page is out of date. Reload it and try again.');
$sfs = (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
if ($sfs !== '' && !in_array($sfs, ['same-origin', 'none'], true)) cth_out(403, 'Not allowed.');
if (is_file($path)) { header('Content-Type: application/json'); echo json_encode(['ok' => true, 'kept' => 'already']); exit; }   // the first one wins

$up = $_FILES['thumb'] ?? null;
if (!is_array($up) || ($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($up['tmp_name'] ?? ''))) cth_out(400, 'No picture.');
$size = (int)filesize($up['tmp_name']);
if ($size <= 0 || $size > 300 * 1024) cth_out(413, 'That picture is too big.');
$info = @getimagesize($up['tmp_name']);
if (!$info || ($info[2] ?? 0) !== IMAGETYPE_JPEG) cth_out(415, 'Only a JPEG picture.');
$w = (int)$info[0]; $h = (int)$info[1];
if ($w < 16 || $h < 16 || $w > 1000 || $h > 1000) cth_out(415, 'That picture is the wrong size.');

if (!is_dir($dir) && !@mkdir($dir, 0755, true)) cth_out(500, 'Could not keep it.');
$real = realpath($dir); $base = realpath(DATA_DIR . '/' . $slug);
if (!$real || !$base || $real !== $base . DIRECTORY_SEPARATOR . 'thumbs') cth_out(500, 'Could not keep it.');

// re-draw it with GD when the server has it, so only plain picture data is ever stored
$tmp = $real . '/.' . bin2hex(random_bytes(6)) . '.tmp';
$saved = false;
if (function_exists('imagecreatefromjpeg') && function_exists('imagejpeg')){
  $im = @imagecreatefromjpeg($up['tmp_name']);
  if ($im){ $saved = @imagejpeg($im, $tmp, 82); imagedestroy($im); }
  if (!$saved) cth_out(415, 'Only a JPEG picture.');
} else {
  $saved = @move_uploaded_file($up['tmp_name'], $tmp);
}
if (!$saved || !is_file($tmp)){ @unlink($tmp); cth_out(500, 'Could not keep it.'); }
@chmod($tmp, 0644);
if (is_file($path)){ @unlink($tmp); } elseif (!@rename($tmp, $path)){ @unlink($tmp); cth_out(500, 'Could not keep it.'); }
header('Content-Type: application/json');
echo json_encode(['ok' => true]);
