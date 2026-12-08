<?php
// costs_inc.php (pack v3.5) - included by portal_nav() in lib.php right after v3.4's todos include, so it runs on every
// OWNER screen and never on a client, team, inspector or crew page. Only an owner login (see_cost) gets anything at all:
//   admin.php?job=X&tab=costs  the job's Costs page: the box is printed here, hidden, and costs.js moves it into the main pane
//   admin.php?job=X (overview) the "Expected margin" tile in the header stats
//   costs.php?screen=costs     Setup > Job costs (costs.php prints its own config)
// Fails open: with no costs.js the portal is exactly as it was. Off: ?classic=1, or define('PORTAL_COSTS_OFF', true).
if (!function_exists('costs_enabled') || !costs_enabled()) return;
if (!empty($_GET['classic'])) return;
if (!function_exists('wc_can') || !wc_can()) return;

$__cpage = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
$__cjob = (isset($GLOBALS['job']) && is_array($GLOBALS['job']) && !empty($GLOBALS['job']['slug'])) ? $GLOBALS['job'] : null;
$__ctab = (string)($_GET['tab'] ?? '');
if ($__cpage !== 'admin.php' && $__cpage !== 'costs.php') return;
if ($__cpage === 'admin.php' && !$__cjob) return;
$__cvj = @filemtime(__DIR__ . '/costs.js') ?: 1;
$__cvc = @filemtime(__DIR__ . '/costs.css') ?: 1;
if ($__cpage === 'admin.php'){
  if ($__ctab === 'costs' && function_exists('qb_pull_maybe')) qb_pull_maybe();
  $__ccfg = wc_ui_config($__cjob, $__cpage);
  $__ccfg['tab'] = $__ctab;
  if ($__ctab !== 'costs'){ // the overview only needs the one line
    $__ccfg['job'] = ['slug' => (string)$__cjob['slug'], 'name' => (string)($__cjob['name'] ?? ''), 'brief' => wc_margin_brief($__cjob)];
  }
?>
<script>window.WP_COSTS=<?=json_encode($__ccfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)?>;</script>
<?php } ?>
<link rel="stylesheet" href="costs.css?v=<?=$__cvc?>">
<script src="costs.js?v=<?=$__cvj?>" defer></script>
<?php if ($__cjob && $__ctab === 'costs'){ ?>
<div id="wc-page" hidden><noscript><p>The Costs page needs JavaScript switched on.</p></noscript></div>
<?php } ?>
