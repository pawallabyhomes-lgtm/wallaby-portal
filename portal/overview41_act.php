<?php
// overview41_act.php (pack v4.1, 2026-10-05; v4.3 2026-10-06: what holds up the permit) - the few things the Overview and Today's "Needs a push" card change.
// Office login and the portal's csrf token on every change. JSON in, JSON out.
//   GET  act=model&job=SLUG          the job's Do next list again (after a to-do is added)
//   POST act=sched_done   job i title  a schedule line we were waiting on is done ("Got it")
//   POST act=sched_status job i title status   put it back (Undo)
//   POST act=sched_nudged job i title  remember the day a nudge email went out
//   POST act=hide         job key days "Not now" on Today, for a week
//   POST act=gate         job key on [title]   v4.3: mark or unmark "Holds up the permit". key is todo:ID (saved on the
//                         to-do) or sched:I with the line's title (saved on the job as ov41_gates, by title, so a schedule
//                         edit elsewhere never drops it)
// Schedule lines are matched by position AND title, so a line moved or renamed meanwhile is never changed by mistake.
// Nothing here sends email: a Nudge is a ready-made email the owner sends from his own mail.
require_once __DIR__ . '/lib.php';
require_admin();
if (is_file(__DIR__ . '/prompts_lib.php')) require_once __DIR__ . '/prompts_lib.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$out = function(array $a, $code = 200){ http_response_code($code); echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; };
if (!function_exists('ov41_model')) $out(['ok' => false, 'error' => 'Not installed.'], 404);

$slug = (string)($_REQUEST['job'] ?? '');
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$act = (string)($_REQUEST['act'] ?? '');
$mayOpen = function($s){
  if (!valid_slug($s)) return false;
  $list = function_exists('user_job_slugs') ? user_job_slugs(jobs_index()) : jobs_index();
  return in_array($s, (array)$list, true);
};

if (!$isPost){
  if ($act !== 'model' || !$mayOpen($slug)) $out(['ok' => false, 'error' => 'Not found.'], 404);
  $job = load_job($slug); if (!$job) $out(['ok' => false, 'error' => 'Not found.'], 404);
  $m = ov41_model($job);
  if (function_exists('wt_ov_enrich')) $m = wt_ov_enrich($m, $slug);   // N1: each to-do with its notes
  $out(['ok' => true, 'model' => $m]);
}

csrf_check();
if ($act === 'hide'){
  $key = (string)($_POST['key'] ?? '');
  if ($slug !== '_' && !$mayOpen($slug)) $out(['ok' => false, 'error' => 'Not your job.'], 403);
  $ok = ov41_hide($slug, $key, (int)($_POST['days'] ?? 7));
  $out(['ok' => (bool)$ok] + ($ok ? [] : ['error' => 'Could not save that. Try again.']));
}

// v4.3: Holds up the permit
if ($act === 'gate'){
  if (!$mayOpen($slug)) $out(['ok' => false, 'error' => 'Not your job.'], 403);
  $key = (string)($_POST['key'] ?? ''); $on = in_array((string)($_POST['on'] ?? ''), ['1', 'true', 'on', 'yes'], true);
  if (preg_match('/^todo:(t_[a-f0-9]{10})$/', $key, $m)){
    $t = function_exists('todo_get') ? todo_get($m[1]) : null;
    if (!$t || ($t['job'] ?? '') !== $slug) $out(['ok' => false, 'error' => 'That to-do is not on this job.'], 404);
    [$n, $e] = todo_update($m[1], ['gate' => $on ? '1' : '0']) + [null, ''];
    $out($n ? ['ok' => true, 'gate' => !empty($n['gate'])] : ['ok' => false, 'error' => $e ?: 'Could not save that. Try again.'], $n ? 200 : 409);
  }
  if (preg_match('/^sched:(\d+)$/', $key, $m)){
    $i = (int)$m[1]; $title = (string)($_POST['title'] ?? ''); $err = '';
    $res = job_update($slug, function(&$j) use ($i, $title, $on, &$err){
      if (!isset($j['schedule'][$i]) || (string)($j['schedule'][$i]['title'] ?? '') !== $title){ $err = 'That schedule line has changed. Reload the page.'; return false; }
      if (!isset($j['ov41_gates']) || !is_array($j['ov41_gates'])) $j['ov41_gates'] = [];
      $j['ov41_gates']['s:' . mb_strtolower(trim($title))] = $on ? 1 : 0;
      return true;
    });
    $out($res ? ['ok' => true, 'gate' => $on] : ['ok' => false, 'error' => $err ?: 'Could not save that. Try again.'], $res ? 200 : 409);
  }
  $out(['ok' => false, 'error' => 'That line cannot be marked.'], 400);
}

if (!in_array($act, ['sched_done', 'sched_status', 'sched_nudged'], true)) $out(['ok' => false, 'error' => 'Unknown action.'], 400);
if (!$mayOpen($slug)) $out(['ok' => false, 'error' => 'Not your job.'], 403);
$i =(int)($_POST['i'] ?? -1); $title = (string)($_POST['title'] ?? '');
$status = (string)($_POST['status'] ?? '');
if ($act === 'sched_status' && !in_array($status, ['now', 'next', 'todo', ''], true)) $out(['ok' => false, 'error' => 'Bad status.'], 400);
$prev = null; $err = '';
$res = job_update($slug, function(&$j) use ($act, $i, $title, $status, &$prev, &$err){
  if (!isset($j['schedule'][$i]) || (string)($j['schedule'][$i]['title'] ?? '') !== $title){ $err = 'That schedule line has changed. Reload the page.'; return false; }
  $row = &$j['schedule'][$i];
  $prev = (string)($row['status'] ?? '');
  if ($act === 'sched_done'){
    if ($prev === 'done') return false;
    $row['status'] = 'done'; $row['prev_status'] = $prev;
    log_activity($j, 'note', 'Marked done on the schedule: ' . $title);
  } elseif ($act === 'sched_status'){
    $row['status'] = $status; unset($row['prev_status']);
    log_activity($j, 'note', 'Put back on the schedule: ' . $title);
  } else {
    $row['nudged'] = date('Y-m-d');
  }
  return true;
});
if (!$res) $out(['ok' => false, 'error' => $err !== '' ? $err : ($act === 'sched_done' && $prev === 'done' ? 'Already done.' : 'Could not save that. Try again.')], 409);
$out(['ok' => true, 'prev' => $prev]);
