<?php
// quote_signed.php - pack v3.6 (2026-09-28). The signed-quote PDF, for the office.
//   GET  ?job=<slug>&dl=1     download the signed PDF
//   GET  ?job=<slug>&view=1   open it in the browser
//   POST act=make             make it (a quote signed before v3.6 has none yet), file it in
//                             Documents > Signed documents, then download it
// Office logins only. The client gets the same file from their own Documents.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/quote_lib.php';
require_once __DIR__ . '/quote_signed_lib.php';
require_admin();

$slug = (string)($_REQUEST['job'] ?? '');
$job = valid_slug($slug) ? load_job($slug) : null;
if (!$job) { header('Location: admin.php'); exit; }
if (function_exists('user_can_open_job') && !user_can_open_job($job)) { http_response_code(403); exit('Not your job.'); }
$back = 'quote.php?job=' . rawurlencode($job['slug']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
  csrf_check();
  if (($_POST['act'] ?? '') === 'make') {
    $r = qs_make_pdf($job, '');
    if (!empty($r['ok'])) {
      if (!empty($r['made'])) save_job($job);
      header('Location: quote_signed.php?job=' . rawurlencode($job['slug']) . '&dl=1', true, 303);
      exit;
    }
    $_SESSION['wp_flash'] = 'The signed PDF could not be made: ' . ($r['error'] ?? 'unknown problem') . ' Nothing was changed.';
  }
  header('Location: ' . $back, true, 303);
  exit;
}

$f = qs_pdf_file($job);
if ($f === '') { $_SESSION['wp_flash'] = 'There is no signed PDF for this quote yet. Press Download PDF to make it.'; header('Location: ' . $back); exit; }
$path = DATA_DIR . '/' . $job['slug'] . '/files/' . $f;
$name = 'Signed quote - ' . preg_replace('/[^A-Za-z0-9 .,&()\-]+/', '', (string)($job['name'] ?? 'job')) . '.pdf';
header('Content-Type: application/pdf');
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . (!empty($_GET['view']) ? 'inline' : 'attachment') . '; filename="' . str_replace('"', '', $name) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);
