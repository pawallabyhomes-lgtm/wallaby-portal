<?php
// todos_inc.php (pack v3.4) - included by portal_nav() in lib.php, right after v3.3's library include, so it runs
// on every OWNER screen and never on a client, team, inspector or crew page. It hands todos.js what the screen
// needs (window.WP_TODOS) and loads todos.css / todos.js. Which screen that is:
//   today.php                  the to-do list at the top of Today (today.php calls todos_today_render() for the box)
//   admin.php?job=X&tab=todos  the job's To-dos page: the box is printed here, hidden, and todos.js moves it into
//                              the main pane, the same trick v2.5 uses for the Overview
//   admin.php?job=X (overview) the "Next step" line inside the job header
//   admin.php (Jobs)           nothing to draw; jobs_shell_inc.php carries the next step per job itself
//   todos.php?screen=templates the templates editor
// Fails open: with no todos.js the portal is exactly as it was.
// Switch off: ?classic=1 for one page load, or define('PORTAL_TODOS_OFF', true) in config.php.
if (!function_exists('todos_enabled') || !todos_enabled()) return;
if (!empty($_GET['classic'])) return;
if (!function_exists('todos_ui_config')) return;

$__tpage = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
$__tjob = (isset($GLOBALS['job']) && is_array($GLOBALS['job']) && !empty($GLOBALS['job']['slug'])) ? $GLOBALS['job'] : null;
$__ttab = (string)($_GET['tab'] ?? '');
$__tcfg = todos_ui_config($__tjob, $__tpage);
$__tcfg['tab'] = $__ttab;
$__tcfg['dueCount'] = todos_due_count();
$__tcfg['sugCount'] = count(todo_suggestions_visible());
if ($__tpage === 'today.php'){
  $__tcfg['todos'] = todos_visible();
  $__tcfg['suggestions'] = todo_suggestions_visible();
  $__tcfg['jobs'] = [];
  foreach (wt_slugs() as $__s){ $__j = wt_job_summary($__s); if ($__j['exists'] && !$__j['archived']) $__tcfg['jobs'][] = ['slug' => $__s, 'name' => $__j['name'], 'client' => $__j['client'], 'stage' => $__j['stage']]; }
}
$__tvj = @filemtime(__DIR__ . '/todos.js') ?: 1;
$__tvc = @filemtime(__DIR__ . '/todos.css') ?: 1;
?>
<script>window.WP_TODOS=<?=json_encode($__tcfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)?>;</script>
<link rel="stylesheet" href="todos.css?v=<?=$__tvc?>">
<script src="todos.js?v=<?=$__tvj?>" defer></script>
<?php if ($__tjob && $__ttab === 'todos'){ ?>
<div id="wt-page" class="wt-calm" hidden><noscript><p>The To-dos page needs JavaScript switched on.</p></noscript></div>
<?php } ?>
