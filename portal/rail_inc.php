<?php
// rail_inc.php (v3.2) - included by portal_nav() in lib.php right after the top bar prints, so it runs on
// EVERY owner screen (Jobs, a job, Today, Ready to Quote, Roofing leads, Trade partners, Applicants,
// Bid requests, Setup screens, your account, the quote builder). rail.js moves the top bar's own links into
// one rail down the left, the same rail the Jobs page got in v3.1, and inside a job it folds the job's own
// side menu into that rail so there is one left-hand column everywhere. Client, team, inspector and crew
// pages do not print this bar and are not touched.
// Switch off: add ?classic=1 to the address for one page load, or define('PORTAL_RAIL_OFF', true) in config.php.
if (defined('PORTAL_RAIL_OFF') && PORTAL_RAIL_OFF) return;
if (!empty($_GET['classic'])) return;
$__rs = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
// each file carries its OWN timestamp, so changing one of them alone still reaches the browser
$__rvj = @filemtime(__DIR__ . '/rail.js') ?: 1;
$__rvc = @filemtime(__DIR__ . '/rail.css') ?: 1;
$__rcfg = [
  'here' => (string)($here ?? ''),
  'page' => $__rs,
  // the quote builder already has a rail of its own inside the page, so the portal rail starts narrow there
  'compact' => $__rs === 'quote.php',
  'v' => '3.2',
  'b' => !(defined('PORTAL_RAIL_B_OFF') && PORTAL_RAIL_B_OFF),   // v4.0: menu Option B (section strip + light panel); define PORTAL_RAIL_B_OFF in config.php to go back
];
?>
<script>window.WP_RAIL=<?=json_encode($__rcfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)?>;</script>
<link rel="stylesheet" href="rail.css?v=<?=$__rvc?>">
<script src="rail.js?v=<?=$__rvj?>" defer></script>
<?php
