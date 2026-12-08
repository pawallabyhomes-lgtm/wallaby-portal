<?php
// bid_file.php - office-side gate for a file a bidder attached to their bid (pack v1.3).
// Files live outside the docroot under wallaby-portal-private/bids/<request>/<partner>/.
// Owner or Staff session with cap bid_send; the file must be listed on that bid; realpath containment.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/bid_lib.php';
require_admin();
if (!user_can('bid_send')){ http_response_code(403); exit('Not yours to open.'); }

$deny = function(){ http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('Not found.'); };
$r = load_bid((string)($_GET['id'] ?? ''));
if (!$r) $deny();
if (function_exists('user_can_open_job')){ $j = load_job($r['job']); if (!$j || !user_can_open_job($j)) $deny(); }
$i = (int)($_GET['i'] ?? -1); $fi = (int)($_GET['f'] ?? -1);
$rc = $r['recipients'][$i] ?? null;
if (!$rc) $deny();
$at = $rc['bid']['attachments'][$fi] ?? null;
if (!$at){ foreach (($rc['history'] ?? []) as $h) if (isset($h['attachments'][$fi])) $at = $h['attachments'][$fi]; }
if (!$at) $deny();
$dir = realpath(bid_private_dir($r['id'], $rc['partner']));
$path = $dir ? realpath($dir . '/' . basename((string)$at['file'])) : false;
if (!$dir || !$path || !str_starts_with($path, $dir) || !is_file($path)) $deny();

$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$types = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'heic' => 'image/heic',
          'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: default-src \'none\'; img-src \'self\'; style-src \'unsafe-inline\'');
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . (in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true) ? 'inline' : 'attachment') . '; filename="' . preg_replace('/[^A-Za-z0-9._ -]+/', '-', (string)$at['label']) . '"');
readfile($path);
