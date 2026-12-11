<?php
// costs.php (pack v3.5) - owner only.
//   POST  the endpoint costs.js talks to (lines, costs by hand, hours, counting a QuickBooks purchase on a job, the job's
//         QuickBooks customer, importing a report file). JSON in, JSON out, behind the office login + csrf + see_cost.
//   GET   ?screen=costs   Setup > Job costs: the QuickBooks link, the report import, purchases with no job, every job's margin.
// Nothing here writes to QuickBooks.
require_once __DIR__ . '/lib.php';
require_admin();
if (!function_exists('costs_enabled') || !costs_enabled()){ http_response_code(404); exit('Not found.'); }
if (!wc_can()){ http_response_code(403); exit('Owner only.'); }

$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if ($isPost){
  csrf_check();
  header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
  $out = fn($arr) => print(json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  $bad = function($msg, $code = 400) use ($out){ http_response_code($code); $out(['ok' => false, 'error' => $msg]); exit; };
  $act = (string)($_POST['act'] ?? '');
  $slug = wc_slug((string)($_POST['job'] ?? ''));
  $needJob = function() use ($slug, $bad){ if ($slug === '') $bad('Which job?'); $j = load_job($slug); if (!$j) $bad('No such job.', 404); if (function_exists('user_can_open_job') && !user_can_open_job($j)) $bad('This job is not yours to open.', 403); return $j; };   // ARC1: an archived job is the owner's only
  $fresh = function($job) { return ['summary' => wc_summary($job), 'unassigned' => wc_unassigned((string)$job['slug']), 'hours' => wc_load_or_blank((string)$job['slug'])['hours'], 'settings' => wc_load_or_blank((string)$job['slug'])['settings']]; };
  $f = fn($k, $d = '') => array_key_exists($k, $_POST) ? (string)$_POST[$k] : $d;
  // ARC1: a purchase already counted on a job this login may not open (an archived job) stays where it is
  $rowOk = function($key) use ($bad){ $r = function_exists('wc_ledger') ? (wc_ledger()['rows'][(string)$key] ?? null) : null; $cur = is_array($r) ? (string)($r['job'] ?? '') : ''; if ($cur !== '' && ($cj = load_job($cur)) && function_exists('user_can_open_job') && !user_can_open_job($cj)) $bad('That purchase is on a job you cannot open.', 403); };
  if (in_array($act, ['assign', 'row_move', 'unassign'], true)) $rowOk($f('key'));
  switch ($act){
    case 'seed':      $job = $needJob(); [$n, $err] = wc_reseed($slug); if ($err) $bad($err); $out(['ok' => true, 'n' => $n] + $fresh($job)); break;
    case 'line_add':  $job = $needJob(); [$l, $err] = wc_line_add($slug, $_POST); if (!$l) $bad($err); $out(['ok' => true, 'line' => $l] + $fresh($job)); break;
    case 'line_update': $job = $needJob(); [$l, $err] = wc_line_update($slug, $f('id'), array_intersect_key($_POST, array_flip(['label', 'planned', 'cat', 'note']))); if (!$l) $bad($err); $out(['ok' => true, 'line' => $l] + $fresh($job)); break;
    case 'line_remove': $job = $needJob(); [$l, $note] = wc_line_remove($slug, $f('id')); if (!$l) $bad($note ?: 'No such line.'); $out(['ok' => true, 'line' => $l, 'note' => $note] + $fresh($job)); break;
    case 'manual_add': $job = $needJob(); [$m, $err] = wc_manual_add($slug, $_POST); if (!$m) $bad($err); $out(['ok' => true, 'entry' => $m] + $fresh($job)); break;
    case 'manual_remove': $job = $needJob(); [$m, $err] = wc_manual_remove($slug, $f('id')); if (!$m) $bad($err); $out(['ok' => true, 'entry' => $m] + $fresh($job)); break;
    case 'manual_move': $job = $needJob(); if (!wc_manual_move($slug, $f('id'), $f('line'))) $bad('No such line.'); $out(['ok' => true] + $fresh($job)); break;
    case 'hours_add': $job = $needJob(); [$h, $err] = wc_hours_add($slug, $_POST); if (!$h) $bad($err); $out(['ok' => true, 'entry' => $h] + $fresh($job)); break;
    case 'hours_remove': $job = $needJob(); [$h, $err] = wc_hours_remove($slug, $f('id')); if (!$h) $bad($err); $out(['ok' => true, 'entry' => $h] + $fresh($job)); break;
    case 'assign':    $job = $needJob(); [$r, $err] = wc_assign($f('key'), $slug, $f('line')); if (!$r) $bad($err); $out(['ok' => true, 'row' => $r] + $fresh($job)); break;
    case 'row_move':  $job = $needJob(); if (!wc_row_move($f('key'), $f('line'))) $bad('Not found.'); $out(['ok' => true] + $fresh($job)); break;
    case 'unassign':  if ($slug !== '') $needJob();   // ARC1: the job must be one this login may open
                      [$r, $err] = wc_unassign($f('key'), $f('overhead') === '1', $slug, $f('undo') === '1'); if (!$r) $bad($err); $job = $slug !== '' ? load_job($slug) : null; $out(['ok' => true, 'row' => $r] + ($job ? $fresh($job) : ['unassigned' => wc_unassigned()])); break;
    case 'settings':  $job = $needJob(); [$s, $note] = wc_job_settings($slug, array_intersect_key($_POST, array_flip(['qb_customer', 'qb_customer_id', 'start', 'labor_rate']))); if (!$s) $bad($note); $out(['ok' => true, 'settings' => $s, 'note' => $note] + $fresh($job)); break;
    case 'rate':      wc_settings_save(['labor_rate' => wc_num($f('labor_rate')) ?: 50]); $out(['ok' => true, 'labor_rate' => wc_settings()['labor_rate']]); break;
    case 'import':
      $up = $_FILES['file'] ?? null;
      if (!$up || ($up['error'] ?? 1) !== UPLOAD_ERR_OK) $bad('Pick the exported file first.');
      if (($up['size'] ?? 0) > 15 * 1024 * 1024) $bad('That file is over 15 MB.');
      [$n, $err] = wc_import_file((string)$up['tmp_name'], (string)$up['name']);
      if (!$n) $bad($err);
      $out(['ok' => true, 'import' => $n, 'overview' => wc_overview()]); break;
    case 'overview':  $out(['ok' => true, 'overview' => wc_overview()]); break;
    case 'customers': if (!function_exists('qb_connected') || !qb_connected()) $bad('QuickBooks is not connected.'); [$c, $err] = qb_customers(); if ($c === null) $bad($err); $out(['ok' => true, 'customers' => $c]); break;
    default: $bad('Unknown action.');
  }
  exit;
}

// ---------------------------------------------------------------- GET: Setup > Job costs
$screen = (string)($_GET['screen'] ?? 'costs');
if ($screen !== 'costs'){ header('Location: today.php'); exit; }
if (function_exists('qb_pull_maybe')) qb_pull_maybe();
$ov = wc_overview();
$flash = null;
if (isset($_GET['qb'])){
  $m = (string)($_GET['msg'] ?? '');
  $flash = match ((string)$_GET['qb']) {
    'setup' => ['ok', 'The app is saved. Now press Connect QuickBooks and approve it once on Intuit\'s screen.'],
    'connected' => ['ok', 'QuickBooks is connected.' . (isset($_GET['n']) ? ' ' . (int)$_GET['n'] . ' new transactions came in.' : '') . ($m ? ' ' . $m : '')],
    'pulled' => ['ok', 'Pulled from QuickBooks: ' . (int)($_GET['n'] ?? 0) . ' new transactions.'],
    'disconnected' => ['ok', 'The QuickBooks link is off.' . (isset($_GET['n']) && (int)$_GET['n'] > 0 ? ' ' . (int)$_GET['n'] . ' sandbox transactions were removed; they were Intuit\'s practice data, not yours.' : ' Nothing already counted on a job was touched.')],
    'error' => ['bad', $m ?: 'Something went wrong.'],
    default => null,
  };
}
$cfg = wc_ui_config(null, 'costs.php');
$cfg['overview'] = $ov;
$cfg['qb'] = ['app' => function_exists('qb_app') && qb_app() !== null, 'connected' => function_exists('qb_connected') && qb_connected(), 'redirect' => function_exists('qb_redirect_uri') ? qb_redirect_uri() : '', 'tokens' => function_exists('qb_tokens') ? (($t = qb_tokens()) ? ['company' => (string)($t['company'] ?? ''), 'since' => date('M j, Y', (int)($t['connected'] ?? time())), 'refresh_expires' => date('M j, Y', (int)($t['refresh_expires'] ?? 0))] : null) : null];
$cfg['flash'] = $flash;
portal_simple_head('Job costs');
portal_nav('costs');
?>
<script>window.WP_COSTS_SETUP=<?=json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)?>;</script>
<main class="wt-main wc-main">
  <div id="wc-setup"><noscript><p>The Job costs screen needs JavaScript switched on.</p></noscript></div>
</main>
</body></html>
