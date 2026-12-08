<?php
// partner_file.php - serves a private partner document (COI, W-9, work sample) outside the web root.
// Deny by default. Requires a signed-in admin with partners (same door as ifile.php).

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/partner_lib.php';

function partner_file_stop($code, $msg){
  http_response_code($code);
  header('Content-Type: text/plain; charset=UTF-8');
  header('X-Robots-Tag: noindex, nofollow');
  header('Cache-Control: private, no-store');
  exit($msg);
}

require_admin();
if (!user_can('partners')) partner_file_stop(403, 'Not available.');

$id = (string)($_GET['id'] ?? '');
$name = basename((string)($_GET['f'] ?? ''));
if (!partner_valid_id($id) || $name === '' || $name[0] === '.' || strpbrk($name, "/\\\0") !== false){
  partner_file_stop(404, 'Not found.');
}

$p = load_partner($id);
if (!$p || !partner_can_see($p)) partner_file_stop(404, 'Not found.');

$base = realpath(partner_private_dir($id));
$path = $base === false ? false : realpath($base . '/' . $name);
if ($base === false || $path === false || !is_file($path)
    || strncmp($path, $base . DIRECTORY_SEPARATOR, strlen($base) + 1) !== 0){
  partner_file_stop(404, 'Not found.');
}

$types = [
  'pdf'=>'application/pdf', 'jpg'=>'image/jpeg', 'jpeg'=>'image/jpeg', 'png'=>'image/png',
  'webp'=>'image/webp', 'gif'=>'image/gif', 'heic'=>'image/heic',
  'mp4'=>'video/mp4', 'mov'=>'video/quicktime',
];
$ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$mime = $types[$ext] ?? 'application/octet-stream';
$disp = (isset($types[$ext]) && !isset($_GET['dl'])) ? 'inline' : 'attachment';

header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: default-src \'none\'; img-src \'self\'; media-src \'self\'');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: private, no-store, max-age=0');
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . $disp . '; filename="' . preg_replace('/[^\x20-\x7e]|"/', '', $name) . '"');
readfile($path);
