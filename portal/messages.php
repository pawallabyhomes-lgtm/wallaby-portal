<?php
// messages.php - MS1 (2 Dec 2026): every client conversation in one place, the ones waiting on a reply first.
// Office logins only; a Sales login sees its own jobs (user_job_slugs). A reply posts to admin.php's own msg_reply
// action, which emails the client and comes back here. The owner sets the text alert at the foot of the page.
//   messages.php?count=1   how many jobs have a new client message (JSON, for the count on the menu)
require_once __DIR__ . '/lib.php';
require_admin();
if (!function_exists('ms1_on') || !ms1_on()){ header('Location: today.php'); exit; }
$slugs = function_exists('user_job_slugs') ? user_job_slugs(jobs_index()) : jobs_index();

if (isset($_GET['count'])){
  header('Content-Type: application/json'); header('Cache-Control: no-store');
  echo json_encode(['n' => ms1_new_jobs($slugs)]); exit;
}

$isOwner = function_exists('user_can') && user_can('portal_settings');
$note = ''; $noteBad = false;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'){
  csrf_check();
  $act = is_string($_POST['act'] ?? null) ? $_POST['act'] : '';
  // Mark as read on a job's Overview: any office login that may open the job
  if ($act === 'ms1_seen'){
    $sj = is_string($_POST['job'] ?? null) ? $_POST['job'] : '';
    if ($sj !== '' && in_array($sj, $slugs, true)){ ms1_mark_seen($sj, (int)($_POST['n'] ?? 0)); header('Location: ' . (($_POST['back'] ?? '') === 'ov' ? 'admin.php?job=' . rawurlencode($sj) . '&tab=overview#ms1' : 'messages.php?job=' . rawurlencode($sj))); exit; }
    header('Location: messages.php'); exit;
  }
  if ($isOwner && $act === 'ms1_save'){
    $to = ms1_e164($_POST['to'] ?? '');
    if ($to === ''){ $note = 'That phone number does not look right. Use ten digits, like 615-555-0100.'; $noteBad = true; }
    else {
      $okCfg = ms1_cfg_save(['on' => !empty($_POST['on']), 'to' => $to]);
      $key = trim((string)($_POST['key'] ?? '')); $okKey = true;
      if ($key !== '') $okKey = ms1_key_save($key);
      if (!$okCfg){ $note = 'Could not save. Tell Claude.'; $noteBad = true; }
      elseif (!$okKey && ($key === '' || strlen($key) > 200 || preg_match('/\s/', $key))){ $note = 'The number is saved, but that key does not look right (a key has no spaces). Copy it again from Quo and paste it in.'; $noteBad = true; }
      elseif (!$okKey){ $note = 'The number is saved, but the key could not be saved on the server. Ask Web Developer to add it to config.php as MS1_QUO_KEY.'; $noteBad = true; }
      else $note = 'Saved.';
    }
  } elseif ($isOwner && $act === 'ms1_test'){
    [$ready, $why] = ms1_ready();
    if (!$ready){ $note = 'No test text was sent. ' . $why; $noteBad = true; }
    else {
      $c = ms1_cfg();
      session_write_close();   // the call to Quo can take seconds: do not hold this login's other pages meanwhile
      [$ok, $said] = ms1_send($c['to'], 'Wallaby Portal: test text. A client message will arrive like this, with a link to reply.');
      ms1_log_edit(function(&$rows) use ($c, $ok, $said){ $rows[] = ['t' => time(), 'slug' => '', 'n' => 0, 'to4' => substr($c['to'], -4), 'ok' => $ok ? 1 : 0, 'why' => $ok ? 'test sent' : 'test: ' . $said]; });
      if ($ok) $note = 'Test text sent to ' . ms1_nice($c['to']) . '. It should arrive within a minute.';
      else { $note = 'The test text did not go: ' . $said . '.'; $noteBad = true; }
    }
  }
  portal_session();
  $_SESSION['ms1_note'] = [$note, $noteBad];
  header('Location: messages.php' . ($isOwner && in_array($act, ['ms1_save', 'ms1_test'], true) ? '#ms1-alert' : '')); exit;
}
portal_session();
if (!empty($_SESSION['ms1_note'])){ [$note, $noteBad] = $_SESSION['ms1_note']; unset($_SESSION['ms1_note']); }
// only a reply's own notice is shown (and used up) here; any other page's notice waits for its own page
$flash = (string)($_SESSION['wp_flash'] ?? ''); if (preg_match('/^(Sent\.|Sent to [^@]+$|Posted to their page|Type a reply)/', $flash)) unset($_SESSION['wp_flash']); else $flash = '';   // MC1.2: Sent to Nathan and Rachel.

$threads = ms1_threads($slugs);
$open = is_string($_GET['job'] ?? null) ? $_GET['job'] : '';
if ($open !== '' && !in_array($open, array_column($threads, 'slug'), true)) $open = '';
$sel = $open !== '' ? $open : ($threads[0]['slug'] ?? '');
$job = $sel !== '' ? load_job($sel) : null;
$new = $job ? ms1_new_count($job) : 0;
$waiting = count(array_filter($threads, fn($t) => !$t['mine']));
// opening a conversation is what marks it seen. The first one shows by itself on a wide screen but not on a phone,
// so only one that was asked for counts; a reply marks it seen as well (admin.php msg_reply).
if ($job && $open !== '' && (int)($job['msgs_seen_n'] ?? -1) !== count($job['messages'] ?? [])) ms1_mark_seen($sel, count($job['messages'] ?? []));

$h = 'ms1_h';
portal_simple_head('Messages');
portal_nav('messages');
?>
<style>main{max-width:1180px}</style>
<main class="ms1-page<?=$open !== '' ? ' ms1-has-open' : ''?>">
<header class="ms1-top">
  <h1>Messages</h1>
  <p><?=$threads ? ($waiting ? $waiting . ' waiting on your reply' : 'Nothing is waiting on you') . '. ' . count($threads) . ' conversation' . (count($threads) === 1 ? '' : 's') . ' in all.' : 'No client has written yet. When one does, the conversation shows here.'?></p>
</header>
<?php if ($threads){ ?>
<div class="ms1-two">
  <nav class="ms1-list" aria-label="Conversations">
    <?php foreach ($threads as $t){ $on = $t['slug'] === $sel; ?>
    <a class="ms1-item<?=$on ? ' on' : ''?><?=!$t['mine'] ? ' ms1-wait' : ''?>" href="messages.php?job=<?=$h(rawurlencode($t['slug']))?>#ms1-thread"<?=$on ? ' aria-current="true"' : ''?>>
      <span class="ms1-i1"><strong><?=$h($t['client'])?></strong><?php if ($t['new']){ ?><em class="ms1-new"><?=(int)$t['new']?> new</em><?php } elseif (!$t['mine']){ ?><em class="ms1-tag">Waiting on you</em><?php } ?><small><?=$h(ms1_when($t['when']))?></small></span>
      <span class="ms1-i2"><?=$h($t['job'])?><?=$t['archived'] ? ' · archived' : ''?></span>
      <span class="ms1-i3"><?=$t['mine'] ? 'You: ' : ''?><?=$h(mb_strlen($t['last']) > 90 ? rtrim(mb_substr($t['last'], 0, 89)) . '…' : $t['last'])?></span>
    </a>
    <?php } ?>
  </nav>
  <section class="ms1-pane" id="ms1-thread" aria-labelledby="ms1-ph">
    <?php if ($job){ ?>
    <a class="ms1-backlink" href="messages.php?list=1">&lsaquo; All messages</a>
    <div class="ms1-head"><h2 id="ms1-ph"><?=$h(ms1_client_label($job))?></h2><?php if ($new){ ?><span class="ms1-new"><?=$new?> new</span><?php } ?>
      <a class="ms1-joblink" href="admin.php?job=<?=$h(rawurlencode($sel))?>&amp;tab=overview">Open the job</a></div>
    <p class="ms1-jobname"><?=$h($job['name'] ?? '')?></p>
    <?=ms1_chat_html($job, ['back' => 'page', 'new' => $new, 'flash' => $flash])?>
    <?php } ?>
  </section>
</div>
<?php } ?>

<?php if ($isOwner){ [$ready, $why] = ms1_ready(); $c = ms1_cfg(); $hasKey = ms1_key() !== ''; $log = array_slice(array_reverse(ms1_log_all()), 0, 5); ?>
<details class="ms1-alert" id="ms1-alert"<?=(!$ready || $note !== '') ? ' open' : ''?>>
  <summary><strong>Text alerts to your phone</strong> <span class="<?=$ready ? 'ms1-okline' : 'ms1-warn'?>"><?=$ready ? 'On. A text goes to ' . $h(ms1_nice($c['to'])) . ' when a client writes.' : 'Not sending yet. ' . $h($why)?></span></summary>
  <?php if ($note !== ''){ ?><p class="ms1-flash<?=$noteBad ? ' ms1-warn' : ''?>" role="status"><?=$h($note)?></p><?php } ?>
  <form method="post" action="messages.php" class="ms1-set">
    <input type="hidden" name="csrf" value="<?=$h(csrf_token())?>">
    <label class="ms1-check"><input type="checkbox" name="on" value="1"<?=$c['on'] ? ' checked' : ''?>> Text me when a client writes</label>
    <label for="ms1-to">Phone to text</label>
    <input id="ms1-to" type="tel" name="to" value="<?=$h(ms1_nice($c['to']))?>" inputmode="tel" autocomplete="off" required>
    <label for="ms1-key">Quo API key <?=ms1_key_in_config() ? '(set in config.php)' : ($hasKey ? '(saved; leave empty to keep it)' : '(needed once)')?></label>
    <input id="ms1-key" type="password" name="key" value="" autocomplete="off" placeholder="<?=$hasKey ? 'Saved' : 'Paste the key from Quo'?>"<?=ms1_key_in_config() ? ' disabled' : ''?>>
    <p class="ms1-help">The text comes from <?=$h(ms1_nice(ms1_from()))?>, your Quo line, and costs about a cent. In Quo: Settings, API, Generate API key. The key is kept on the server, outside the website, and is never shown again.</p>
    <div class="ms1-row"><button type="submit" name="act" value="ms1_save" class="ms1-send">Save</button><button type="submit" name="act" value="ms1_test" class="ms1-ghost">Send a test text</button></div>
  </form>
  <?php if ($log){ ?><div class="ms1-log"><h3>Last texts</h3><?php foreach ($log as $r){ ?><div><span><?=$h(ms1_when(date('M j, Y g:i A', (int)($r['t'] ?? 0))))?></span><span class="<?=!empty($r['ok']) ? '' : 'ms1-warn'?>"><?=!empty($r['ok']) ? 'Sent' : 'Not sent: ' . $h($r['why'] ?? '')?></span></div><?php } ?></div><?php } ?>
</details>
<?php } ?>
<?php if (function_exists('ct1_messages_section')) echo ct1_messages_section($isOwner);   // CT1: Texts to clients ?>
</main></body></html>
