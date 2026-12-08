<?php
// bfile.php - serves ONE drawing to ONE bidder by token (pack v1.3).
// Gates, in order: valid token, request still alive, file listed on that request, file still in a
// non-internal section of the live job, realpath inside that section's folder. Anything else is 404
// so the page never confirms a file exists. Every view is logged on the request.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/bid_lib.php';

header('X-Robots-Tag: noindex, nofollow');
$deny = function(){ http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('Not found.'); };

$raw = (string)($_GET['t'] ?? '');
[$r, $ri] = bid_find_by_token($raw);
if (!$r || $ri < 0 || !bid_link_alive($r)) $deny();
if (bid_link_blocked($r, $ri)){ http_response_code(403); header('Content-Type: text/plain; charset=utf-8'); exit(BID_LINK_BLOCKED_MSG . '.'); }   // v1.7: Unapproved partner
$fi = (int)($_GET['f'] ?? -1);
if (!isset($r['files'][$fi])) $deny();
$path = bid_file_path($r, $fi);
if (!$path) $deny();

$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$types = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'heic' => 'image/heic',
          'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'dwg' => 'application/octet-stream', 'dxf' => 'application/octet-stream', 'zip' => 'application/zip'];
$ct = $types[$ext] ?? 'application/octet-stream';
$inline = in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4'], true);

$ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? ($_SERVER['REMOTE_ADDR'] ?? '');
$r['recipients'][$ri]['views'][] = ['ts' => time(), 'ip' => substr((string)$ip, 0, 45), 'file' => $fi];
if (count($r['recipients'][$ri]['views']) > 60) $r['recipients'][$ri]['views'] = array_slice($r['recipients'][$ri]['views'], -60);
if (empty($r['recipients'][$ri]['opened'])){ $r['recipients'][$ri]['opened'] = time(); if (($r['recipients'][$ri]['status'] ?? '') === 'sent') $r['recipients'][$ri]['status'] = 'opened'; }
save_bid($r);

$name = preg_replace('/[^A-Za-z0-9._ -]+/', '-', (string)($r['files'][$fi]['label'] ?: basename($path)));
if (!str_ends_with(strtolower($name), '.' . $ext)) $name .= '.' . $ext;
header('Content-Type: ' . $ct);
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: default-src \'none\'; img-src \'self\'; media-src \'self\'; style-src \'unsafe-inline\'');
header('Cache-Control: private, no-store');
$clean = null;   // v3.1: photos go to subs with no location data (GPS in a drone or camera photo shows where the house is)
if (is_file(__DIR__ . '/bid2_img.php')){ require_once __DIR__ . '/bid2_img.php'; $clean = bid2_img_clean($path, $ext); if ($clean === false) $deny(); }
header('Content-Length: ' . ($clean !== null ? strlen($clean) : filesize($path)));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"');
if ($clean !== null) echo $clean; else readfile($path);
