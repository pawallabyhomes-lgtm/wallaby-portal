<?php
// roof_img.php - streams the cached aerial / street-view picture of a roofing job.
// v13.0.1, 2026-09-08. The pictures live at data/<slug>/roof-aerial.jpg and
// roof-street.jpg, outside the files/ area, so the data/.htaccess gatekeeper keeps
// them off the open web. Who may see them: anyone through the admin door (owner,
// staff, sales on their own job) and the client, signed in on their project page (FD1: the key alone no longer works).
require_once __DIR__ . '/lib.php';
$slug = (string)($_GET['j'] ?? '');
$t = (($_GET['t'] ?? '') === 'street') ? 'street' : 'aerial';
$job = load_job($slug);
if (!$job){ http_response_code(404); exit('Not found.'); }
$ok = false;
if (is_admin()){ $ok = !function_exists('user_can_open_job') || user_can_open_job($job); }
if (!$ok && portal_job_flag((string)$job['slug'], 'c')) $ok = true;   // FD1: the client's own sign-in on this job, never the key in the address
if (!$ok){ http_response_code(403); exit('Not yours.'); }
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // FD1: the picture never holds the session open
$f = DATA_DIR . '/' . $job['slug'] . '/roof-' . $t . '.jpg';
if (!is_file($f)){ http_response_code(404); exit('Not found.'); }
header('Content-Type: image/jpeg');
header('Content-Length: ' . filesize($f));
header('Cache-Control: private, max-age=86400');
header('X-Robots-Tag: noindex');
readfile($f);
