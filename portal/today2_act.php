<?php
// today2_act.php (pack TD1, 3 Nov 2026) - what the new Today (today2.js) posts to. JSON in, JSON out.
// Every call: an office login, POST only, the portal's own csrf token. Ticking a to-do off, adding one and the
// morning brief's suggestions go to todos.php as before; this file only does what is new on Today:
//   prefs     tile order, hidden tiles, who picks Your 3, focus mode (the owner may also set an office login's)
//   later     "Later" on one item, for the rest of today          unlater: put it back
//   pin       "Put in my 3" (a to-do: its own top flag; anything else: this login's pins)
//   outcome   one lead call's outcome (visit, noanswer, callback, notfit, close): log, stage, replied, the next to-do
//   remind    "Remind Winston": one email to the owner, at most once a day, listing what really waits on him
// Nothing here deletes anything or writes outside data/.
require_once __DIR__ . '/lib.php';
if (is_file(__DIR__ . '/lead_lib.php')) require_once __DIR__ . '/lead_lib.php';
require_once __DIR__ . '/today2_lib.php';
require_admin();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$out = function(array $a, $code = 200){ http_response_code($code); echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; };
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') $out(['ok' => false, 'error' => 'POST only.'], 405);
if (defined('PORTAL_TODAY2_OFF') && PORTAL_TODAY2_OFF) $out(['ok' => false, 'error' => 'The new Today is switched off.'], 404);
csrf_check();

$me = current_user();
if (!$me) $out(['ok' => false, 'error' => 'Sign in again.'], 403);
$meId = td2_uid($me);
$act = (string)($_POST['act'] ?? '');
$id = trim(mb_substr((string)($_POST['id'] ?? ''), 0, 160));
$strs = function($v, $max = 40){ $o = []; foreach ((array)$v as $x){ $x = trim((string)$x); if ($x !== '' && preg_match('/^[a-z]{2,10}$/', $x)) $o[] = $x; } return array_slice(array_values(array_unique($o)), 0, $max); };

// whose prefs: your own, or (owner only) an office login's
$forId = $meId;
$want = (string)($_POST['for'] ?? '');
if ($want !== '' && $want !== $meId){
  if (!td2_is_owner($me)) $out(['ok' => false, 'error' => 'Only the owner can change someone else\'s Today.'], 403);
  $okFor = false; foreach (td2_office_people() as $op) if ((string)$op['id'] === $want) $okFor = true;
  if (!$okFor) $out(['ok' => false, 'error' => 'No such login.'], 400);
  $forId = $want;
}

switch ($act){
  case 'prefs':
    $r = td2_prefs_mutate($forId, function($c) use ($strs){
      if (array_key_exists('order', $_POST)) $c['order'] = $strs($_POST['order']);
      if (array_key_exists('hidden', $_POST)) $c['hidden'] = $strs($_POST['hidden']);
      if (array_key_exists('pick', $_POST)) $c['pick'] = ($_POST['pick'] ?? '') === 'me' ? 'me' : 'portal';
      if (array_key_exists('focus', $_POST)) $c['focus'] = !empty($_POST['focus']) && $_POST['focus'] !== '0' ? date('Y-m-d') : '';
      return $c;
    });
    if ($r === null) $out(['ok' => false, 'error' => td2_prefs_all(true) === null ? 'The tile settings file (data/today_prefs.json) is damaged, so nothing was saved. Tell Web Developer.' : 'Could not save. Try again.'], 500);
    $out(['ok' => true]);

  case 'later':
  case 'unlater':
    if ($id === '') $out(['ok' => false, 'error' => 'Which one?'], 400);
    $r = td2_prefs_mutate($meId, function($c) use ($id, $act){
      $today = date('Y-m-d');
      $ids = (($c['later']['date'] ?? '') === $today) ? array_values(array_map('strval', (array)($c['later']['ids'] ?? []))) : [];
      $ids = array_values(array_diff($ids, [$id]));
      if ($act === 'later') $ids[] = $id;
      $c['later'] = ['date' => $today, 'ids' => array_slice($ids, -200)];
      return $c;
    });
    if ($r === null) $out(['ok' => false, 'error' => td2_prefs_all(true) === null ? 'The tile settings file (data/today_prefs.json) is damaged, so nothing was saved. Tell Web Developer.' : 'Could not save. Try again.'], 500);
    $out(['ok' => true]);

  case 'pin':
    if ($id === '') $out(['ok' => false, 'error' => 'Which one?'], 400);
    $on = !empty($_POST['on']) && $_POST['on'] !== '0';
    if (str_starts_with($id, 'todo:') && function_exists('todo_update')){
      $tid = substr($id, 5);
      $cur = str_starts_with($tid, 'fu:') ? ['job' => substr($tid, 3), 'lead' => ''] : (function_exists('todo_get') ? todo_get($tid) : null);
      $mine = $cur && (function_exists('wt_todo_mine') ? wt_todo_mine($cur) : true);
      if (!$mine) $out(['ok' => false, 'error' => 'Not yours to change.'], 403);
      if (!str_starts_with($tid, 'fu:')){
        [$t, $err] = todo_update($tid, ['top' => $on ? '1' : '0']);
        if (!$t) $out(['ok' => false, 'error' => $err], 400);
        $out(['ok' => true]);
      }
    }
    $r = td2_prefs_mutate($meId, function($c) use ($id, $on){
      $p = array_values(array_diff(array_map('strval', (array)($c['pins'] ?? [])), [$id]));
      if ($on) $p[] = $id;
      $c['pins'] = array_slice($p, -30);
      return $c;
    });
    if ($r === null) $out(['ok' => false, 'error' => td2_prefs_all(true) === null ? 'The tile settings file (data/today_prefs.json) is damaged, so nothing was saved. Tell Web Developer.' : 'Could not save. Try again.'], 500);
    $out(['ok' => true]);

  case 'outcome':
    $lead = trim((string)($_POST['lead'] ?? ''));
    if ($lead === '' || !preg_match('/^[A-Za-z0-9_-]{3,80}$/', $lead)) $out(['ok' => false, 'error' => 'Which lead?'], 400);
    [$ok, $msg, $extra] = td2_lead_outcome($lead, (string)($_POST['outcome'] ?? ''), [
      'when' => (string)($_POST['when'] ?? ''), 'time' => (string)($_POST['time'] ?? ''), 'reason' => (string)($_POST['reason'] ?? ''),
      'text' => !empty($_POST['text']) && $_POST['text'] !== '0', 'todo' => (string)($_POST['todo'] ?? ''),
    ], $me);
    if (!$ok) $out(['ok' => false, 'error' => $msg], 400);
    $out(['ok' => true, 'msg' => $msg] + $extra);

  case 'remind':
    if (td2_is_owner($me)) $out(['ok' => false, 'error' => 'This one is for the office login.'], 400);
    [$ok, $msg] = td2_remind_owner($me);   // the list is worked out on the server: what really waits on the owner
    if (!$ok) $out(['ok' => false, 'error' => $msg], 400);
    $out(['ok' => true, 'msg' => $msg]);
}
$out(['ok' => false, 'error' => 'Unknown action.'], 400);
