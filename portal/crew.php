<?php
// crew.php (pack v3.8) - the owner's crew screens, and the actions behind the Logins crew card and the Job details site card.
//   GET  ?screen=today   Crew today: who is on which site, since when, hours, photos, and what needs a look
//   GET  ?screen=tasks   Task times: every finished task with who, where, how long, its photo; the long ones; the crew's own
//   GET  ?screen=week    Timesheets: the week per person, day by day, with the export and your own hourly rate
//        &export=csv     the week as a spreadsheet (timesheets or tasks)
//   POST act=...         crew_add / crew_reset / crew_off / crew_on / crew_phone (Logins), site_set / site_clear (Job details,
//                        JSON), owner_rate, tpl_add. Office login + csrf + owner, every one.
// Owner only, like Job costs. Off: define('PORTAL_CREW_OFF', true).
require_once __DIR__ . '/lib.php';
require_admin();
if (!function_exists('crew_enabled') || !crew_enabled()){ http_response_code(404); exit('Not found.'); }
if (!crew_can_see()){ http_response_code(403); exit('The crew screens are the owner\'s.'); }

$e = 'wk_esc';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if ($isPost){
  csrf_check();
  $act = (string)($_POST['act'] ?? '');
  $json = function($arr, $code = 200){ http_response_code($code); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); echo json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; };
  $back = function($to, $flash = '', $err = '', $temp = null){ if ($flash !== '') $_SESSION['wk_flash'] = $flash; if ($err !== '') $_SESSION['wk_err'] = $err; if ($temp) $_SESSION['wk_temp'] = $temp; header('Location: ' . $to); exit; };
  $id = (string)($_POST['id'] ?? '');
  $crewUser = function($id){ $u = function_exists('user_by_id') ? user_by_id($id) : null; return ($u && ($u['role'] ?? '') === 'crew') ? $u : null; };
  switch ($act){
    case 'crew_add':
      [$u, $pw, $err] = wk_crew_create($_POST['name'] ?? '', $_POST['phone'] ?? '', $_POST['email'] ?? '');
      if (!$u) $back('users.php#crew', '', $err);
      $back('users.php#crew', 'Crew login made for ' . $u['name'] . '.', '', ['new' => true, 'name' => $u['name'], 'pw' => $pw, 'login' => $u['phone'] !== '' ? wk_phone_fmt($u['phone']) : $u['email']]);
    case 'crew_reset':
      $u = $crewUser($id); if (!$u) $back('users.php#crew', '', 'No such crew login.');
      [$u2, $pw, $err] = user_reset_password($id);
      if (!$u2) $back('users.php#crew', '', $err ?: 'Could not reset it.');
      wk_tokens_revoke_user($id);
      $back('users.php#crew', '', '', ['new' => false, 'name' => $u['name'], 'pw' => $pw, 'login' => wk_phone($u['phone'] ?? '') !== '' ? wk_phone_fmt($u['phone']) : (string)($u['email'] ?? '')]);
    case 'crew_off': case 'crew_on':
      $u = $crewUser($id); if (!$u) $back('users.php#crew', '', 'No such crew login.');
      $err = user_set_active($id, $act === 'crew_on');
      if ($err !== '') $back('users.php#crew', '', $err);
      if ($act === 'crew_off') wk_tokens_revoke_user($id);
      $back('users.php#crew', $act === 'crew_on' ? $u['name'] . ' can sign in to the app again.' : $u['name'] . ' is turned off and signed out of the app. Their hours and photos stay where they are.');
    case 'crew_phone':
      $u = $crewUser($id); if (!$u) $back('users.php#crew', '', 'No such crew login.');
      $err = wk_crew_set_phone($id, $_POST['phone'] ?? '');
      $back('users.php#crew', $err === '' ? 'Phone number saved for ' . $u['name'] . '.' : '', $err);
    case 'site_set':
      [$site, $err] = wk_site_save((string)($_POST['job'] ?? ''), $_POST);
      if (!$site) $json(['ok' => false, 'error' => $err], 400);
      $json(['ok' => true, 'site' => $site]);
    case 'site_clear':
      [, $err] = wk_site_save((string)($_POST['job'] ?? ''), ['clear' => 1]);
      if ($err !== '') $json(['ok' => false, 'error' => $err], 400);
      $json(['ok' => true, 'site' => null]);
    case 'owner_rate':
      $err = wk_owner_rate_save($_POST['rate'] ?? '');
      $wk = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['week'] ?? '')) ? (string)$_POST['week'] : '';
      $back('crew.php?screen=week' . ($wk ? '&week=' . $wk : ''), $err === '' ? 'Your time now counts at $' . rtrim(rtrim(number_format(wk_owner_rate(), 2), '0'), '.') . ' an hour. Days already on a job keep the rate they went in at.' : '', $err);
    case 'tpl_add':
      $err = wk_task_to_template((string)($_POST['task'] ?? ''), (string)($_POST['tpl'] ?? ''), (string)($_POST['stage'] ?? ''));
      $wk = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['week'] ?? '')) ? (string)$_POST['week'] : '';
      $back('crew.php?screen=tasks' . ($wk ? '&week=' . $wk : ''), $err === '' ? 'Added to the template. The next job that uses it gets it as a to-do.' : '', $err);
    default:
      http_response_code(400); exit('Unknown action.');
  }
}

// ---------------------------------------------------------------- GET
$screen = in_array($_GET['screen'] ?? 'today', ['today', 'tasks', 'week'], true) ? (string)($_GET['screen'] ?? 'today') : 'today';
$weekStart = wk_week_start();
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['week'] ?? '')) && ($t = strtotime((string)$_GET['week']))) $weekStart = wk_week_start($t);
$wkKey = date('Y-m-d', $weekStart);
$prevKey = date('Y-m-d', strtotime('-7 days', $weekStart)); $nextKey = date('Y-m-d', strtotime('+7 days', $weekStart));
$isThisWeek = $weekStart === wk_week_start();
$jobFilter = (string)($_GET['job'] ?? ''); if ($jobFilter !== '' && !valid_slug($jobFilter)) $jobFilter = '';

if (($_GET['export'] ?? '') === 'csv'){
  if ($screen === 'tasks'){
    $d = wk_task_week($weekStart, $jobFilter);
    $rows = [['Task', 'Job', 'Who', 'Day', 'Finished', 'Minutes', 'Added by crew', 'Usual (minutes)', 'Note']];
    foreach ($d['rows'] as $r) $rows[] = [$r['title'], (string)($r['job_name'] ?? $r['job']), $r['name'], date('D M j', (int)$r['finished']), wk_clock($r['finished']), (string)round($r['seconds'] / 60), !empty($r['custom']) ? 'yes' : '', $r['avg'] !== null ? (string)round($r['avg'] / 60) : '', (string)($r['note'] ?? '')];
    $fh = fopen('php://temp', 'r+'); foreach ($rows as $r){ foreach ($r as &$c){ $c = (string)$c; if ($c !== '' && strpbrk($c[0], '=+-@') !== false) $c = "'" . $c; } unset($c); fputcsv($fh, $r, ',', '"', ''); } rewind($fh); $csv = stream_get_contents($fh); fclose($fh);
    $name = 'task-times-week-of-' . $wkKey . '.csv';
  } else { $csv = wk_timesheet_csv($weekStart); $name = 'timesheets-week-of-' . $wkKey . '.csv'; }
  header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $name . '"'); header('Cache-Control: no-store');
  echo $csv; exit;
}

$flash = $_SESSION['wk_flash'] ?? ''; $err = $_SESSION['wk_err'] ?? ''; unset($_SESSION['wk_flash'], $_SESSION['wk_err']);
$csrf = csrf_token();
$titles = ['today' => 'Crew today', 'tasks' => 'Task times', 'week' => 'Timesheets'];
portal_simple_head($titles[$screen]);
portal_nav($screen === 'tasks' ? 'tasktimes' : 'crewtoday');
$tab = function($k, $label) use ($screen, $wkKey, $isThisWeek){ $href = 'crew.php?screen=' . $k . ($k !== 'today' && !$isThisWeek ? '&week=' . $wkKey : ''); return '<a href="' . wk_esc($href) . '"' . ($screen === $k ? ' aria-current="page" class="on"' : '') . '>' . $label . '</a>'; };
$weekNav = function($scr) use ($prevKey, $nextKey, $isThisWeek, $jobFilter){ $j = $jobFilter !== '' ? '&job=' . rawurlencode($jobFilter) : '';
  return '<nav class="wk-weeknav" aria-label="Week"><a class="wk-btn" href="crew.php?screen=' . $scr . '&week=' . $prevKey . $j . '">&larr; Week before</a>' . ($isThisWeek ? '' : '<a class="wk-btn" href="crew.php?screen=' . $scr . $j . '">This week</a><a class="wk-btn" href="crew.php?screen=' . $scr . '&week=' . $nextKey . $j . '">Week after &rarr;</a>') . '</nav>'; };
?>
<main class="wt-main wk-main">
  <nav class="wk-tabs" aria-label="Crew screens"><?= $tab('today', 'Crew today') . $tab('tasks', 'Task times') . $tab('week', 'Timesheets') ?></nav>
  <?php if ($flash) echo '<div class="wk-flash" role="status">' . $e($flash) . '</div>'; if ($err) echo '<div class="wk-errbox" role="alert">' . $e($err) . '</div>'; ?>

<?php if ($screen === 'today'){
  $d = wk_today();
  $noSite = [];
  foreach ((array)jobs_index() as $s){ $s = is_array($s) ? (string)($s['slug'] ?? '') : (string)$s; if (!valid_slug($s)) continue; $j = load_job($s); if ($j && wk_job_in_progress($j) && !wk_site($j)) $noSite[] = $j; }
  $maxJob = $d['by_job'] ? max($d['by_job']) : 0;
  $statusTag = ['on' => ['wk-tag-on', 'On site'], 'left' => ['wk-tag-left', 'Left site'], 'off' => ['wk-tag-off', 'Off today']];
?>
  <header class="wk-head">
    <div><span class="wk-eyebrow"><?= $e(date('l, M j')) ?></span><h1>Crew today</h1></div>
    <a class="wk-btn" href="crew.php?screen=week&amp;export=csv">Export this week</a>
  </header>
  <div class="wk-tiles">
    <div class="wk-tile"><span>On site now</span><b><?= (int)$d['on'] ?><?= $d['total'] ? ' of ' . (int)$d['total'] : '' ?></b></div>
    <div class="wk-tile"><span>Hours today</span><b><?= $e(wk_dur($d['seconds'])) ?></b></div>
    <div class="wk-tile"><span>Photos today</span><b><?= (int)$d['photos'] ?></b></div>
    <div class="wk-tile"><span>To check</span><b class="<?= $d['check'] ? 'wk-warnnum' : '' ?>"><?= count($d['check']) ?></b></div>
  </div>
  <div class="wk-cols">
    <div class="wk-colmain">
      <section class="wk-card">
        <h2>Who is where</h2>
        <?php if (!$d['people']){ ?>
          <p class="wk-empty">Nobody has clocked in today. Crew show up here the moment they clock in on the app. Add crew on <a href="users.php#crew">Logins</a>.</p>
        <?php } else { ?>
        <div class="wk-tablewrap"><table class="wk-table wk-stack">
          <thead><tr><th scope="col">Crew</th><th scope="col">Job</th><th scope="col">In at</th><th scope="col">Hours</th><th scope="col">Photos</th><th scope="col">Status</th></tr></thead>
          <tbody>
          <?php foreach ($d['people'] as $r){ [$cls, $lbl] = $statusTag[$r['status']]; $off = $r['status'] === 'off'; ?>
            <tr>
              <td class="wk-who" data-l="Crew"><b><?= $e($r['name']) ?></b><?= $r['role'] === 'owner' ? ' <span class="wk-tag wk-tag-you">You</span>' : '' ?><?php if ($r['task'] !== '') echo '<small>Now: ' . $e($r['task']) . '</small>'; ?></td>
              <td data-l="Job" class="<?= $off ? 'wk-muted' : '' ?>"><?= $off ? 'Not clocked in' : ($r['job'] !== '' && valid_slug($r['job']) ? '<a href="admin.php?job=' . $e($r['job']) . '">' . $e($r['job_name']) . '</a>' : $e($r['job_name'])) ?></td>
              <td data-l="In at" class="wk-nw<?= $off ? ' wk-muted' : '' ?>"><?= $r['in'] ? $e(wk_clock($r['in'])) : '-' ?></td>
              <td data-l="Hours" class="wk-nw<?= $off ? ' wk-muted' : '' ?>"><?= $off ? '-' : $e(wk_dur($r['seconds'])) ?></td>
              <td data-l="Photos" class="<?= $off ? 'wk-muted' : '' ?>"><?= $off ? '-' : (int)$r['photos'] ?></td>
              <td data-l="Status"><span class="wk-tag <?= $cls ?>"><?= $lbl ?></span><?php foreach ($r['flags'] as $f) echo ' <span class="wk-tag wk-tag-warn">' . $e($f) . '</span>'; ?></td>
            </tr>
          <?php } ?>
          </tbody>
        </table></div>
        <?php } ?>
      </section>
      <section class="wk-card">
        <h2>Labor by job, this week</h2>
        <?php if (!$d['by_job']) echo '<p class="wk-empty">No hours on any job yet this week.</p>';
        foreach ($d['by_job'] as $slug => $sec){ $pct = $maxJob ? max(3, (int)round($sec / $maxJob * 100)) : 0; ?>
          <div class="wk-bar"><span class="wk-barname"><?= $e(wk_job_name($slug)) ?></span><span class="wk-bartrack" aria-hidden="true"><span style="width:<?= $pct ?>%"></span></span><b><?= $e(wk_dur($sec)) ?></b></div>
        <?php } ?>
        <p class="wk-note">Crew hours go on each job's Costs page at your labor rate. Your own time goes on its own line at $<?= $e(rtrim(rtrim(number_format(wk_owner_rate(), 2), '0'), '.')) ?> an hour (<a href="crew.php?screen=week">change</a>).</p>
      </section>
    </div>
    <aside class="wk-colside">
      <section class="wk-card">
        <h2>To check</h2>
        <?php if (!$d['check'] && !$noSite) echo '<p class="wk-empty">Nothing needs a look.</p>'; ?>
        <?php foreach ($d['check'] as $c){ ?>
          <div class="wk-check"><span class="wk-tag wk-tag-warn"><?= $e($c['tag']) ?></span><p><?= $e($c['text']) ?></p></div>
        <?php } ?>
        <?php if ($noSite){ ?>
          <div class="wk-check"><span class="wk-tag wk-tag-left">No site set</span>
          <p><?= count($noSite) ?> job<?= count($noSite) > 1 ? 's' : '' ?> in progress <?= count($noSite) > 1 ? 'do' : 'does' ?> not show in the app yet. Set the site on Job details:</p>
          <ul class="wk-list"><?php foreach (array_slice($noSite, 0, 8) as $j) echo '<li><a href="admin.php?job=' . $e($j['slug']) . '&amp;tab=setup#wk-site">' . $e($j['name'] ?? $j['slug']) . '</a></li>'; ?></ul></div>
        <?php } ?>
      </section>
    </aside>
  </div>

<?php } elseif ($screen === 'tasks'){
  $d = wk_task_week($weekStart, $jobFilter);
  $tpls = function_exists('todo_templates_all') ? todo_templates_all() : [];
  $jobsSeen = []; foreach (wk_tasks() as $t) if (!empty($t['done']) && valid_slug($t['job'])) $jobsSeen[$t['job']] = (string)($t['job_name'] ?? $t['job']);
  asort($jobsSeen);
?>
  <header class="wk-head">
    <div><span class="wk-eyebrow">Week of <?= $e(date('M j', $weekStart)) ?></span><h1>Task times</h1></div>
    <div class="wk-headacts">
      <form method="get" class="wk-filter"><input type="hidden" name="screen" value="tasks"><?php if (!$isThisWeek) echo '<input type="hidden" name="week" value="' . $e($wkKey) . '">'; ?>
        <label class="wk-sr" for="wk-job">Job</label>
        <select id="wk-job" name="job" onchange="this.form.submit()"><option value="">All jobs</option><?php foreach ($jobsSeen as $s => $n) echo '<option value="' . $e($s) . '"' . ($s === $jobFilter ? ' selected' : '') . '>' . $e($n) . '</option>'; ?></select>
        <noscript><button class="wk-btn">Show</button></noscript></form>
      <a class="wk-btn" href="crew.php?screen=tasks&amp;export=csv&amp;week=<?= $e($wkKey) ?><?= $jobFilter !== '' ? '&amp;job=' . $e(rawurlencode($jobFilter)) : '' ?>">Export</a>
    </div>
  </header>
  <?= $weekNav('tasks') ?>
  <div class="wk-cols">
    <div class="wk-colmain">
      <section class="wk-card">
        <?php if (!$d['rows']){ ?>
          <p class="wk-empty">No tasks finished <?= $isThisWeek ? 'yet this week' : 'that week' ?>. A task shows here when someone finishes it with its photo in the app.</p>
        <?php } else { ?>
        <div class="wk-tablewrap"><table class="wk-table wk-tasks wk-stack">
          <thead><tr><th scope="col">Task</th><th scope="col">Job</th><th scope="col">Who</th><th scope="col">Day</th><th scope="col">Took</th><th scope="col">Photo</th></tr></thead>
          <tbody>
          <?php foreach ($d['rows'] as $r){ $th = !empty($r['photo']['file']) ? wk_photo_url($r['job'], $r['photo'], true) : ''; $full = !empty($r['photo']['file']) ? wk_photo_url($r['job'], $r['photo']) : ''; ?>
            <tr>
              <td data-l="Task"><?= $e($r['title']) ?><?= !empty($r['custom']) ? ' <span class="wk-tag wk-tag-left">Added by crew</span>' : '' ?><?php if (!empty($r['note'])) echo '<small>' . $e($r['note']) . '</small>'; ?></td>
              <td data-l="Job"><?= valid_slug($r['job']) ? '<a href="admin.php?job=' . $e($r['job']) . '">' . $e($r['job_name'] ?? $r['job']) . '</a>' : $e($r['job_name'] ?? $r['job']) ?></td>
              <td data-l="Who"><?= $e(wk_first($r['name'])) ?></td>
              <td data-l="Day" class="wk-nw"><?= $e(date('D', (int)$r['finished'])) ?> <small class="wk-inline"><?= $e(wk_clock($r['finished'])) ?></small></td>
              <td data-l="Took" class="wk-nw<?= $r['over'] ? ' wk-over' : '' ?>"><b><?= $e(wk_dur($r['seconds'])) ?></b></td>
              <td data-l="Photo" class="wk-photo"><?php
                $heic = $th !== '' && empty($r['photo']['thumb']) && preg_match('/\.hei[cf]$/i', (string)$r['photo']['file']);   // a browser cannot draw a HEIC photo: link it instead
                if ($th !== '' && !$heic) echo '<a href="' . $e($full) . '" target="_blank" rel="noopener"><img class="wk-thumb" src="' . $e($th) . '" alt="Photo of ' . $e($r['title']) . '" loading="lazy" width="60" height="40"></a>';
                elseif ($heic) echo '<a href="' . $e($full) . '" target="_blank" rel="noopener">Photo (HEIC)</a>';
                else echo !empty($r['photo']['held']) ? '<span class="wk-tag wk-tag-warn">Held: not on this job</span>' : '-'; ?></td>
            </tr>
          <?php } ?>
          </tbody>
        </table></div>
        <?php } ?>
      </section>
    </div>
    <aside class="wk-colside">
      <section class="wk-card">
        <h2>Took longer than usual</h2>
        <?php if (!$d['long']) echo '<p class="wk-empty">Nothing ran long against the same task on your past jobs.</p>';
        foreach ($d['long'] as $r){ ?>
          <div class="wk-check"><p><b><?= $e($r['title']) ?>, <?= $e(wk_dur($r['seconds'])) ?></b><br><span class="wk-muted"><?= $e($r['job_name'] ?? '') ?>. Your last <?= (int)$r['n_past'] ?> jobs averaged <?= $e(wk_dur($r['avg'])) ?> for this.</span></p><span class="wk-tag wk-tag-warn"><?= $e(wk_dur($r['over'])) ?> over</span></div>
        <?php } ?>
      </section>
      <section class="wk-card">
        <h2>New tasks from the crew</h2>
        <?php if (!$d['new']) echo '<p class="wk-empty">No new tasks. When the crew type in a task that is not on any template, it shows here.</p>';
        $moreNew = max(0, count($d['new']) - 5);
        foreach (array_slice($d['new'], 0, 5) as $r){ ?>
          <div class="wk-check">
            <p><b><?= $e($r['title']) ?></b><br><span class="wk-muted">Not on your templates. <?= $e(wk_first($r['name'])) ?>, <?= $e($r['job_name'] ?? '') ?>.</span></p>
            <?php if ($tpls){ ?>
            <form method="post" class="wk-tplform">
              <input type="hidden" name="act" value="tpl_add"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="task" value="<?= $e($r['id']) ?>"><input type="hidden" name="week" value="<?= $e($wkKey) ?>"><input type="hidden" name="stage" value="Crew tasks">
              <label class="wk-sr" for="tpl-<?= $e($r['id']) ?>">Template to add it to</label>
              <select id="tpl-<?= $e($r['id']) ?>" name="tpl"><?php foreach ($tpls as $tp) echo '<option value="' . $e($tp['id']) . '">' . $e($tp['name']) . '</option>'; ?></select>
              <button class="wk-primary">Add to template</button>
            </form>
            <?php } else echo '<p class="wk-muted">Make a to-do template first (Setup, To-do templates).</p>'; ?>
          </div>
        <?php } if ($moreNew) echo '<p class="wk-muted">And ' . $moreNew . ' more. Add these first and the rest move up.</p>'; ?>
        <?php if ($d['new']) echo '<p class="wk-note">It goes in as a step in a "Crew tasks" stage. Move it where it belongs on the To-do templates screen.</p>'; ?>
      </section>
    </aside>
  </div>

<?php } else {
  $rows = wk_timesheet($weekStart);
  $days = []; for ($i = 0; $i < 7; $i++) $days[] = strtotime('+' . $i . ' days', $weekStart);
?>
  <header class="wk-head">
    <div><span class="wk-eyebrow">Week of <?= $e(date('M j', $weekStart)) ?></span><h1>Timesheets</h1></div>
    <a class="wk-btn" href="crew.php?screen=week&amp;export=csv&amp;week=<?= $e($wkKey) ?>">Export</a>
  </header>
  <?= $weekNav('week') ?>
  <section class="wk-card">
    <?php if (!$rows){ ?>
      <p class="wk-empty">No hours <?= $isThisWeek ? 'yet this week' : 'that week' ?>.</p>
    <?php } else { ?>
    <div class="wk-tablewrap"><table class="wk-table wk-sheet">
      <thead><tr><th scope="col">Person</th><?php foreach ($days as $dt) echo '<th scope="col" class="wk-num">' . $e(date('D', $dt)) . '<small>' . $e(date('M j', $dt)) . '</small></th>'; ?><th scope="col" class="wk-num">Total</th><th scope="col">Their check</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r){ ?>
        <tr>
          <td><b><?= $e($r['name']) ?></b><?= $r['role'] === 'owner' ? ' <span class="wk-tag wk-tag-you">You</span>' : '' ?><?php if ($r['open']) echo '<small><span class="wk-tag wk-tag-warn">' . (int)$r['open'] . ' missed clock-out' . ($r['open'] > 1 ? 's' : '') . '</span></small>'; if ($r['fixed']) echo '<small class="wk-muted">' . (int)$r['fixed'] . ' fixed afterwards</small>'; ?></td>
          <?php foreach ($r['days'] as $sec) echo '<td class="wk-num">' . ($sec ? $e(wk_dur($sec)) : '<span class="wk-muted">-</span>') . '</td>'; ?>
          <td class="wk-num"><b><?= $e(wk_dur($r['total'])) ?></b></td>
          <td><?= $r['role'] === 'owner' ? '<span class="wk-muted">-</span>' : ($r['confirmed'] ? '<span class="wk-tag wk-tag-on">Confirmed ' . $e(date('D g:i a', $r['confirmed'])) . '</span>' : '<span class="wk-tag wk-tag-off">Not yet</span>') ?></td>
        </tr>
      <?php } ?>
      </tbody>
    </table></div>
    <?php } ?>
  </section>
  <section class="wk-card wk-narrow">
    <h2>Your own time</h2>
    <p>When you clock in on the app yourself, your hours go on each job's Costs page on a line of their own, "Your time on site", at this rate. Crew hours go on Crew labor at the job's labor rate.</p>
    <form method="post" class="wk-rateform">
      <input type="hidden" name="act" value="owner_rate"><input type="hidden" name="csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="week" value="<?= $e($wkKey) ?>">
      <label for="wk-rate">Your hourly rate</label>
      <div class="wk-rate"><span aria-hidden="true">$</span><input id="wk-rate" type="text" name="rate" inputmode="decimal" value="<?= $e(rtrim(rtrim(number_format(wk_owner_rate(), 2, '.', ''), '0'), '.')) ?>"><span aria-hidden="true">an hour</span></div>
      <button class="wk-primary">Save</button>
    </form>
  </section>
<?php } ?>
</main>
</body></html>
