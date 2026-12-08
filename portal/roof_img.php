<?php
// roof_img.php - streams the cached aerial / street-view picture of a roofing job.
// v13.0.1, 2026-09-08. The pictures live at data/<slug>/roof-aerial.jpg and
// roof-street.jpg, outside the files/ area, so the data/.htaccess gatekeeper keeps
// them off the open web. Who may see them: anyone through the admin door (owner,
// staff, sales on their own job) and the client, by the job's client key.
require_once __DIR__ . '/lib.php';
$slug = (string)($_GET['j'] ?? '');
$t = (($_GET['t'] ?? '') === 'street') ? 'street' : 'aerial';
$job = load_job($slug);
if (!$job){ http_response_code(404); exit('Not found.'); }
$ok = false;
if (is_admin()){ $ok = !function_exists('user_can_open_job') || user_can_open_job($job); }
if (!$ok && !empty($job['clientkey']) && hash_equals((string)$job['clientkey'], (string)($_GET['k'] ?? ''))) $ok = true;
if (!$ok){ http_response_code(403); exit('Not yours.'); }
$f = DATA_DIR . '/' . $job['slug'] . '/roof-' . $t . '.jpg';
if (!is_file($f)){ http_response_code(404); exit('Not found.'); }
header('Content-Type: image/jpeg');
header('Content-Length: ' . filesize($f));
header('Cache-Control: private, max-age=86400');
header('X-Robots-Tag: noindex');
readfile($f);
