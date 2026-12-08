<?php
// audit.php - the paperwork pack for the insurance audit (pack v1.5).
// GET from=YYYY-MM-DD&to=YYYY-MM-DD&what=zip|csv. Office only (partners capability).
// Streams one zip: paperwork-summary.csv plus a folder per trade partner with their
// certificates, W-9, licence and agreement. Nothing is written inside the docroot.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/partner_lib.php';
require_once __DIR__ . '/directory_lib.php';
require_admin();
require_cap('partners');

$from = strtotime((string)($_GET['from'] ?? '')) ?: strtotime('first day of january this year');
$to = strtotime((string)($_GET['to'] ?? '')) ?: time();
if ($to < $from){ $t = $to; $to = $from; $from = $t; }
$to = strtotime('tomorrow', $to) - 1;   // include the whole last day
$what = (($_GET['what'] ?? '') === 'csv') ? 'csv' : 'zip';
$stamp = date('Ymd', $from) . '-' . date('Ymd', $to);

if (function_exists('log_activity_global')) log_activity_global('audit', 'Built the paperwork pack for ' . date('M j, Y', $from) . ' to ' . date('M j, Y', $to));

if ($what === 'csv'){
  $csv = dir_audit_csv(dir_audit_rows($from, $to));
  header('Content-Type: text/csv; charset=utf-8');
  header('Content-Disposition: attachment; filename="paperwork-summary-' . $stamp . '.csv"');
  header('Cache-Control: no-store');
  header('X-Robots-Tag: noindex, nofollow');
  echo $csv;
  exit;
}

[$ok, $path, $count] = dir_audit_zip($from, $to);
if (!$ok){
  http_response_code(500);
  header('Content-Type: text/plain; charset=utf-8');
  exit($path);
}
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="paperwork-pack-' . $stamp . '.zip"');
header('Content-Length: ' . filesize($path));
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
readfile($path);
@unlink($path);
