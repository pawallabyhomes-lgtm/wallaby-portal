<?php
// todos.php (pack v3.4; N1 2026-10-07: notes on to-dos, to-dos on leads, the Note / To-do write box) - two jobs:
//   POST  the endpoint todos.js talks to (add, tick, change, remove, suggestions, templates). JSON in, JSON out,
//         every call behind the office login and the portal's own csrf token.
//   GET   ?screen=templates   the To-do templates screen (Setup rail).
// Nothing here sends anything to a client, writes to QuickBooks or deletes a file outright.
require_once __DIR__ . '/lib.php';
require_admin();
if (!function_exists('todos_enabled') || !todos_enabled()){ http_response_code(404); exit('Not found.'); }

$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

if ($isPost){
  csrf_check();
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  $out = fn($arr) => print(json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  $bad = function($msg, $code = 400) use ($out){ http_response_code($code); $out(['ok' => false, 'error' => $msg]); exit; };
  $act = (string)($_POST['act'] ?? '');
  $id = (string)($_POST['id'] ?? '');
  // the fields a form or the page may send for a to-do
  $fields = function() { $in = []; foreach (['title', 'job', 'lead', 'stage', 'due', 'who', 'wait', 'client_vis', 'client_title', 'gate', 'note', 'repeat', 'top', 'nudge', 'at', 'tags', 'handout'] as $k) if (array_key_exists($k, $_POST)) $in[$k] = (string)$_POST[$k]; return $in; };
  // a to-do on a job this login cannot open is not theirs to touch
  // N1: a to-do on a lead is theirs when they may see that lead (wt_todo_mine)
  $dec = fn($t) => (is_array($t) && function_exists('wt_decorate')) ? wt_decorate($t) : $t;   // N1: names and days on the answer
  // ARC1: a job named in the request must be one this login may open (an archived job is the owner's only; Sales, its own)
  $jobOk = function($slug){ $slug = function_exists('wt_slug') ? wt_slug((string)$slug) : (string)$slug; return $slug === '' || in_array($slug, wt_slugs(), true); };
  $mine = function($t){ if (!$t) return false; if (function_exists('wt_todo_mine')) return wt_todo_mine($t); if ($t['job'] === '') return wt_can('all_jobs'); return in_array($t['job'], wt_slugs(), true); };

  switch ($act){
    case 'add':
      if (!$jobOk($_POST['job'] ?? '')) $bad('That job is not yours to open.', 403);   // ARC1
      [$t, $err] = todo_add($fields() + ['src_kind' => 'manual', 'src_label' => 'Added by ' . wt_actor()['first']]);
      if (!$t) $bad($err);
      $out(['ok' => true, 'todo' => $dec($t), 'next' => $t['job'] !== '' ? todos_next_for_job($t['job']) : null]); break;
    case 'done':
    case 'undone':
      $cur = str_starts_with($id, 'fu:') ? ['job' => substr($id, 3)] : todo_get($id);
      if (!$mine($cur)) $bad('Not yours to tick.', 403);
      if (function_exists('ho1_tick_refusal') && ($ho1Msg = ho1_tick_refusal($cur)) !== '') $bad($ho1Msg, 403);   // HO1: the owner's To hand out is his to tick
      $ho1Next = ($act === 'undone' && is_array($cur)) ? (string)($cur['next_id'] ?? '') : '';   // HO1: Undo of done may take the next copy away
      [$t, $err, $next] = todo_set_done($id, $act === 'done') + [null, '', null];
      if (!$t) $bad($err);
      $out(['ok' => true, 'todo' => $dec($t), 'made' => $dec($next), 'gone' => ($ho1Next !== '' && !todo_get($ho1Next)) ? $ho1Next : '', 'next' => $t['job'] !== '' ? todos_next_for_job($t['job']) : null]); break;
    case 'update':
      $cur = str_starts_with($id, 'fu:') ? ['job' => substr($id, 3)] : todo_get($id);
      if (!$mine($cur)) $bad('Not yours to change.', 403);
      if (array_key_exists('job', $_POST) && !$jobOk($_POST['job'])) $bad('That job is not yours to open.', 403);   // ARC1: never moved onto a job this login may not open
      if (function_exists('ho1_update_refusal') && ($ho1Msg = ho1_update_refusal($cur, $fields(), (string)($_POST['ho1_from'] ?? ''))) !== '') $bad($ho1Msg, 403);   // HO1: a title with an amount the office cannot see
      [$t, $err] = todo_update($id, $fields());
      if (!$t) $bad($err);
      $out(['ok' => true, 'todo' => $dec($t), 'next' => $t['job'] !== '' ? todos_next_for_job($t['job']) : null]); break;
    case 'trash':
      $cur = str_starts_with($id, 'fu:') ? ['job' => substr($id, 3)] : todo_get($id);
      if (!$mine($cur)) $bad('Not yours to remove.', 403);
      if (function_exists('ho1_delete_refusal') && ($ho1Msg = ho1_delete_refusal($cur)) !== '') $bad($ho1Msg, 403);   // HO1: what the owner gave, or what waits in his To hand out
      [$t, $err] = todo_trash($id) + [null, ''];
      if (!$t) $bad($err);
      $out(['ok' => true, 'todo' => $t]); break;
    case 'restore':
      if (function_exists('wt_read') && function_exists('wt_trash_file')){ $was = null; foreach (wt_read(wt_trash_file(), true) as $x) if ((string)($x['id'] ?? '') === $id) $was = wt_norm($x); if ($was && !$mine($was)) $bad('Not yours.', 403); }   // HO1: ask before putting it back, not after
      [$t, $err] = todo_restore($id);
      if (!$t) $bad($err);
      if (!$mine($t)) $bad('Not yours.', 403);
      $out(['ok' => true, 'todo' => $dec($t)]); break;
    case 'note_add':   // N1: a note on one to-do
      $cur = str_starts_with($id, 'fu:') ? ['job' => substr($id, 3)] : todo_get($id);
      if (!$mine($cur)) $bad('Not yours to change.', 403);
      [$t, $err] = todo_note_add($id, (string)($_POST['text'] ?? ''));
      if (!$t) $bad($err);
      $out(['ok' => true, 'todo' => $dec($t), 'replaced' => $t['replaced'] ?? '', 'next' => $t['job'] !== '' ? todos_next_for_job($t['job']) : null]); break;
    case 'note':       // N1: the write box in Note mode (note + optional next step, on a job or a lead)
      $in = []; foreach (['job', 'lead', 'text', 'about', 'next_title', 'next_due', 'next_who', 'tick'] as $k) if (array_key_exists($k, $_POST)) $in[$k] = (string)$_POST[$k];
      if (!empty($in['tick']) && (string)($in['about'] ?? '') !== '' && function_exists('ho1_tick_refusal') && ($ho1Msg = ho1_tick_refusal(todo_get((string)$in['about']))) !== '') $bad($ho1Msg, 403);   // HO1: the note box cannot tick a tray item either
      [$r, $err] = todo_note_and_next($in);
      if (!$r) $bad($err);
      $out(['ok' => true] + $r); break;
    case 'sendback':   // HO1: the office sends one of their to-dos back to the owner, with a reason
      $cur = todo_get($id);
      if (!function_exists('ho1_send_back') || ho1_off()) $bad('Not found.', 404);
      if (!$cur || !$mine($cur)) $bad('Not yours to send back.', 403);
      [$t, $err] = ho1_send_back($id, (string)($_POST['reason'] ?? ''), (string)($_POST['text'] ?? ''));
      if (!$t) $bad($err);
      $out(['ok' => true, 'todo' => $dec($t)]); break;
    case 'handout_batch':   // HO1: Give Claude's picks (the owner only), one summary email per person
      if (!function_exists('ho1_handout_batch') || ho1_off()) $bad('Not found.', 404);
      $items = json_decode((string)($_POST['items'] ?? ''), true);
      if (!is_array($items)) $bad('Nothing to hand out.');
      [$done, $err] = ho1_handout_batch($items);
      if ($done === null) $bad($err, 403);
      $out(['ok' => true, 'done' => $done]); break;
    case 'list':
      $job = (string)($_POST['job'] ?? '');
      $out(['ok' => true, 'todos' => todos_visible($job !== '' ? ['job' => $job, 'done' => true] : []), 'suggestions' => todo_suggestions_visible()]); break;
    case 'sug_accept':
      if (!in_array($id, array_map(fn($x) => (string)($x['id'] ?? ''), todo_suggestions_visible()), true)) $bad('That suggestion is not yours to accept.', 403);   // ARC1: only one this login can see (never one on an archived job)
      $over = []; foreach (['title', 'due', 'who', 'client_vis'] as $k) if (array_key_exists($k, $_POST)) $over[$k] = (string)$_POST[$k];
      [$t, $err] = todo_suggestion_accept($id, $over);
      if (!$t) $bad($err);
      $out(['ok' => true, 'todo' => $t]); break;
    case 'sug_dismiss':
      [$s, $err] = todo_suggestion_dismiss($id);
      if (!$s) $bad($err);
      $out(['ok' => true]); break;
    case 'tpl_apply':
      if (!wt_can('all_jobs')) $bad('Owner or staff only.', 403);
      if (!$jobOk($_POST['job'] ?? '')) $bad('That job is not yours to open.', 403);   // ARC1
      $anch = []; foreach (array_keys(WT_ANCHORS) as $k) if (!empty($_POST['a_' . $k])) $anch[$k] = (string)$_POST['a_' . $k];
      [$n, $err] = todo_template_apply((string)($_POST['tpl'] ?? ''), (string)($_POST['job'] ?? ''), $anch);
      if (!$n) $bad($err ?: 'That template has no steps.');
      $job = wt_slug((string)($_POST['job'] ?? ''));
      $out(['ok' => true, 'n' => $n, 'todos' => todos_visible(['job' => $job, 'done' => true]), 'tpl' => ($j = load_job($job)) ? ($j['todo_tpl'] ?? null) : null, 'next' => todos_next_for_job($job)]); break;
    case 'tpl_save':
      if (!wt_can('all_jobs')) $bad('Owner or staff only.', 403);
      $raw = json_decode((string)($_POST['tpl'] ?? ''), true);
      if (!is_array($raw)) $bad('The template did not come through. Try again.');
      [$t, $err] = todo_template_save($raw);
      if (!$t) $bad($err);
      $out(['ok' => true, 'tpl' => $t, 'templates' => todo_templates_all()]); break;
    case 'tpl_trash':
      if (!wt_can('all_jobs')) $bad('Owner or staff only.', 403);
      [$t, $err] = todo_template_trash($id);
      if (!$t) $bad($err);
      $out(['ok' => true, 'templates' => todo_templates_all()]); break;
    case 'tpl_from_job':
      if (!wt_can('all_jobs')) $bad('Owner or staff only.', 403);
      if (!$jobOk($_POST['job'] ?? '')) $bad('That job is not yours to open.', 403);   // ARC1
      [$t, $err] = todo_template_from_job((string)($_POST['job'] ?? ''), wt_clean($_POST['name'] ?? '', 80), wt_clean($_POST['kind'] ?? 'other', 20), (string)($_POST['into'] ?? ''));
      if (!$t) $bad($err);
      $out(['ok' => true, 'tpl' => $t, 'templates' => todo_templates_all()]); break;
    case 'tpl_list':
      $out(['ok' => true, 'templates' => todo_templates_all()]); break;
    default:
      $bad('Unknown action.');
  }
  exit;
}

// ---------------------------------------------------------------- GET: the Templates screen
$screen = (string)($_GET['screen'] ?? 'templates');
if ($screen !== 'templates'){ header('Location: today.php'); exit; }
if (!wt_can('all_jobs')){ http_response_code(403); exit('Owner or staff only.'); }
$templates = todo_templates_all();
$jobs = [];
foreach (wt_slugs() as $s){ $js = wt_job_summary($s); if ($js['exists'] && !$js['archived']) $jobs[] = ['slug' => $s, 'name' => $js['name'], 'client' => $js['client'], 'stage' => $js['stage']]; }
portal_simple_head('To-do templates');
portal_nav('todotpl');
?>
<script>window.WP_TPL=<?=json_encode(['templates' => $templates, 'jobs' => $jobs, 'anchors' => WT_ANCHORS], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)?>;</script>
<main class="wt-main">
  <div id="wt-templates"><noscript><p>The templates screen needs JavaScript switched on.</p></noscript></div>
</main>
</body></html>
