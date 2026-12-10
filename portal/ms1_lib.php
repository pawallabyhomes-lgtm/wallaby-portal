<?php
// ms1_lib.php - MS1 (2 Dec 2026): the client conversation on the job Overview, one Messages page, a text when a client writes.
// Winston, 2 Dec: "it's a little bit difficult to find the portal conversations ... when I did receive a chat, I didn't
// get a notification anywhere. It would be great if I was sent a notification on my phone." He picked Option A (the
// conversation side by side with Do next on the Overview) and a text alert only, to his own cell.
//
//   - Overview: a "Conversation with the client" card next to Do next, with the reply box. Recent activity becomes Job
//     history (message lines left out, they are in the conversation). The Activity row leaves the job menu (ms1.js);
//     the page itself stays at tab=activity and is linked from Job history.
//   - messages.php: every client conversation this login may see, the ones waiting on a reply first.
//   - A text to the owner's phone through Quo when a client writes. Sent after the client's page has answered, so the
//     client never waits on it. Needs a Quo API key: MS1_QUO_KEY in config.php, or saved from the Messages page (kept
//     outside the web root). Without a key nothing is sent and the Messages page says so.
//
// Sending a reply still goes through admin.php's own msg_reply action (the one place that emails the client).
// Switch off: define('PORTAL_MS1_OFF', true) in config.php. Every page is then as before MS1.
if (PHP_SAPI !== 'cli' && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === basename(__FILE__)){ http_response_code(404); exit('Not found.'); }   // a library, never a page

const MS1_VERSION = '1.0';
const MS1_FROM_DEFAULT = '+16292311117';   // the Quo line the text comes from
const MS1_TO_DEFAULT = '+15125211759';     // Winston's cell (2 Dec 2026); changed on the Messages page
const MS1_PER_JOB_GAP = 60;                // seconds between two texts about the same job
const MS1_PER_HOUR = 30;                   // no more texts than this in any hour, whatever happens on the client pages

function ms1_on(){ return !(defined('PORTAL_MS1_OFF') && PORTAL_MS1_OFF); }
function ms1_h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// ---------------------------------------------------------------- settings
function ms1_cfg_file(){ return DATA_DIR . '/ms1.json'; }
function ms1_cfg(){
  $d = ['on' => true, 'to' => MS1_TO_DEFAULT];
  $j = is_file(ms1_cfg_file()) ? json_decode((string)file_get_contents(ms1_cfg_file()), true) : null;
  if (is_array($j)){ if (isset($j['on'])) $d['on'] = !empty($j['on']); if (isset($j['to']) && ms1_e164($j['to']) !== '') $d['to'] = ms1_e164($j['to']); }
  return $d;
}
function ms1_cfg_save(array $c){ return portal_write_json(ms1_cfg_file(), ['on' => !empty($c['on']), 'to' => ms1_e164($c['to'] ?? '') ?: MS1_TO_DEFAULT]); }
// a US number however it was typed, as +1XXXXXXXXXX (Quo takes nothing else); '' when it is not one
function ms1_e164($s){
  $s = trim((string)$s); $d = preg_replace('/\D+/', '', $s);
  if (strlen($d) === 10 && $d[0] >= '2') return '+1' . $d;
  if (strlen($d) === 11 && $d[0] === '1' && $d[1] >= '2') return '+' . $d;
  return '';
}
function ms1_nice($e164){ return preg_match('/^\+1(\d{3})(\d{3})(\d{4})$/', (string)$e164, $m) ? "$m[1]-$m[2]-$m[3]" : (string)$e164; }
function ms1_key_file(){ return (defined('PORTAL_PRIVATE_DIR') ? PORTAL_PRIVATE_DIR : dirname(__DIR__, 2) . '/wallaby-portal-private') . '/ms1-quo.key'; }
function ms1_key(){
  if (defined('MS1_QUO_KEY') && trim((string)MS1_QUO_KEY) !== '') return trim((string)MS1_QUO_KEY);
  $f = ms1_key_file();
  return (is_file($f) && is_readable($f)) ? trim((string)file_get_contents($f)) : '';
}
function ms1_key_in_config(){ return defined('MS1_QUO_KEY') && trim((string)MS1_QUO_KEY) !== ''; }
function ms1_key_save($k){
  $k = trim((string)$k);
  if ($k === '' || strlen($k) > 200 || preg_match('/\s/', $k)) return false;
  $f = ms1_key_file(); $dir = dirname($f);
  if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return false;
  $tmp = $f . '.' . bin2hex(random_bytes(3)) . '.tmp';
  $um = umask(0077); $w = @file_put_contents($tmp, $k . "\n", LOCK_EX); umask($um);   // never readable by anyone else, not even for a moment
  if ($w === false){ @unlink($tmp); return false; }
  @chmod($tmp, 0600);
  if (!@rename($tmp, $f)){ @unlink($tmp); return false; }
  return true;
}
function ms1_from(){ $f = defined('MS1_QUO_FROM') ? ms1_e164((string)MS1_QUO_FROM) : ''; return $f !== '' ? $f : MS1_FROM_DEFAULT; }
function ms1_url(){ return defined('MS1_QUO_URL') && (string)MS1_QUO_URL !== '' ? (string)MS1_QUO_URL : 'https://api.quo.com/v1/messages'; }
// [ready, why not]
function ms1_ready(){
  $c = ms1_cfg();
  if (!$c['on']) return [false, 'Text alerts are switched off.'];
  if (ms1_key() === '') return [false, 'No Quo API key has been added yet.'];
  if (!function_exists('curl_init')) return [false, 'This server cannot make the call to Quo (no curl).'];
  return [true, ''];
}

// ---------------------------------------------------------------- the text
// One call to Quo. [sent, what Quo or the network said]. Never throws.
function ms1_send($to, $text){
  try {
    $key = ms1_key(); $to = ms1_e164($to);
    if ($key === '' || $to === '' || !function_exists('curl_init')) return [false, $key === '' ? 'no key' : ($to === '' ? 'no number' : 'no curl')];
    $ch = curl_init(ms1_url());
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 8,
      CURLOPT_HTTPHEADER => ['Authorization: ' . $key, 'Content-Type: application/json'],
      CURLOPT_POSTFIELDS => json_encode(['content' => (string)$text, 'from' => ms1_from(), 'to' => [$to]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    $out = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $err = curl_error($ch); curl_close($ch);
    if ($code >= 200 && $code < 300) return [true, 'sent'];
    if ($code === 0) return [false, 'could not reach Quo' . ($err !== '' ? ' (' . mb_substr($err, 0, 80) . ')' : '')];
    $why = [401 => 'Quo did not accept the key', 402 => 'the Quo account is out of credit', 403 => 'Quo refused the send (key or number not allowed)', 429 => 'Quo is rate limiting'][$code] ?? ('Quo answered ' . $code);
    $j = @json_decode((string)$out, true);
    if (is_array($j) && !empty($j['message']) && is_string($j['message'])) $why .= ': ' . mb_substr(preg_replace('/\s+/', ' ', $j['message']), 0, 120);
    return [false, $why];
  } catch (\Throwable $e){ return [false, 'error']; }
}
// the words of the text. No address of the page for one job: the link opens Messages, waiting ones first.
function ms1_text($jobName, $who, $text){
  $who = trim(preg_replace('/\s+/u', ' ', (string)$who)); $jobName = trim(preg_replace('/\s+/u', ' ', (string)$jobName));   // one line each: a name cannot lay out a text of its own
  if (mb_strlen($who) > 40) $who = rtrim(mb_substr($who, 0, 37)) . '...';
  $body = trim(preg_replace('/\s+/u', ' ', (string)$text));
  if (mb_strlen($body) > 150) $body = rtrim(mb_substr($body, 0, 147)) . '...';   // three dots, not the one-character mark: that one makes a text cost more
  if (mb_strlen($jobName) > 48) $jobName = rtrim(mb_substr($jobName, 0, 45)) . '...';
  $head = 'Wallaby Portal: ' . ($who !== '' ? $who : 'A client') . ($jobName !== '' ? ' (' . $jobName . ')' : '') . ' wrote: ';
  return $head . $body . ' Reply: ' . rtrim((string)PORTAL_BASE_URL, '/') . '/messages.php';
}

// ---------------------------------------------------------------- the log of texts (data/ms1-log.json, the last 300)
function ms1_log_file(){ return DATA_DIR . '/ms1-log.json'; }
function ms1_log_all(){ $j = is_file(ms1_log_file()) ? json_decode((string)file_get_contents(ms1_log_file()), true) : null; return is_array($j) ? array_values(array_filter($j, 'is_array')) : []; }
// reads, lets $fn change the list, writes; all under one lock so two clients writing at once cannot lose a line
function ms1_log_edit(callable $fn){
  $lock = @fopen(DATA_DIR . '/.ms1.lock', 'c'); if (!$lock) return null;
  flock($lock, LOCK_EX);
  $rows = ms1_log_all(); $r = $fn($rows);
  if ($r !== false) portal_write_json(ms1_log_file(), array_slice($rows, -300));
  flock($lock, LOCK_UN); fclose($lock);
  return $r;
}

// Called from job.php right after a client's message is saved. Queues the text for after the page has answered.
function ms1_client_wrote($job, $who, $text){
  try {
    if (!ms1_on() || !is_array($job)) return;
    $slug = (string)($job['slug'] ?? ''); $ms = (array)($job['messages'] ?? []); $n = count($ms); $last = $n ? end($ms) : null; $d = is_array($last) ? (string)($last['date'] ?? '') : '';
    $name = trim((string)$who) !== '' ? trim((string)$who) : (function_exists('tc1_first') ? (string)tc1_first($job['client'] ?? '') : '');
    register_shutdown_function('ms1_alert_now', $slug, (string)($job['name'] ?? ''), $name, (string)$text, $n, $d);
  } catch (\Throwable $e){ }
}
function ms1_alert_now($slug, $jobName, $who, $text, $n, $d = ''){
  try {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // let go of the client's session first, or their next page would wait on this
    if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();   // the client's browser has its answer; the rest is ours
    @ignore_user_abort(true);
    [$ready, $why] = ms1_ready();
    $c = ms1_cfg(); $now = time(); $go = $ready;
    // claim the send under the lock (two messages in the same second cannot both pass the gap)
    ms1_log_edit(function(&$rows) use ($slug, $n, $d, $now, $ready, $why, $c, &$go){
      $row = ['t' => $now, 'slug' => $slug, 'n' => (int)$n, 'd' => (string)$d, 'to4' => substr($c['to'], -4), 'ok' => 0, 'why' => $ready ? 'sending' : $why];
      if ($ready){
        $hour = 0; $lastJob = 0;
        foreach ($rows as $r){ if (empty($r['ok']) && empty($r['tried'])) continue; /* every call to Quo counts, the ones that failed too */ if (($r['t'] ?? 0) > $now - 3600) $hour++; if (($r['slug'] ?? '') === $slug) $lastJob = max($lastJob, (int)($r['t'] ?? 0)); }
        if ($lastJob > $now - MS1_PER_JOB_GAP){ $go = false; $row['why'] = 'held: a text about this job was sent or tried under a minute ago'; }
        elseif ($hour >= MS1_PER_HOUR){ $go = false; $row['why'] = 'held: ' . MS1_PER_HOUR . ' texts already went out in the last hour'; }
      }
      if ($go) $row['tried'] = 1;
      $rows[] = $row;
    });
    if (!$go) return;
    [$ok, $said] = ms1_send($c['to'], ms1_text($jobName, $who, $text));
    ms1_log_edit(function(&$rows) use ($slug, $n, $now, $ok, $said){
      for ($i = count($rows) - 1; $i >= 0; $i--) if (($rows[$i]['slug'] ?? '') === $slug && (int)($rows[$i]['n'] ?? 0) === (int)$n && (int)($rows[$i]['t'] ?? 0) === $now && ($rows[$i]['why'] ?? '') === 'sending'){ $rows[$i]['ok'] = $ok ? 1 : 0; $rows[$i]['why'] = $said; return true; }
      return false;
    });
  } catch (\Throwable $e){ }
}
// what happened to the text for message number $n (1-based count at the time) on this job: '' | 'sent' | the reason
function ms1_alert_for(array $log, $slug, $n, $d = ''){
  foreach ($log as $r) if (($r['slug'] ?? '') === $slug && (int)($r['n'] ?? 0) === (int)$n && (!isset($r['d']) || (string)$r['d'] === (string)$d)) return !empty($r['ok']) ? 'sent' : (string)($r['why'] ?? '');
  return '';
}

// ---------------------------------------------------------------- conversations
function ms1_ts($date){ $t = strtotime((string)$date); return $t ?: 0; }
// "10:31 am" today, "Yesterday 3:20 pm", "Nov 28" this year, "Nov 28, 2025" before
function ms1_when($date){
  $t = ms1_ts($date); if (!$t) return (string)$date;
  $d0 = strtotime('today'); $clock = strtolower(date('g:i a', $t));
  if ($t >= $d0 && $t < $d0 + 86400) return 'Today ' . $clock;
  if ($t >= $d0 - 86400 && $t < $d0) return 'Yesterday ' . $clock;
  return date(date('Y', $t) === date('Y') ? 'M j' : 'M j, Y', $t) . ' ' . $clock;
}
function ms1_new_count(array $job){
  $ms = $job['messages'] ?? []; if (!$ms) return 0;
  if ((end($ms)['from'] ?? 'client') === 'owner') return 0;
  return max(0, count($ms) - (int)($job['msgs_seen_n'] ?? 0));
}
function ms1_client_label(array $job){
  $n = function_exists('tc1_names_or') ? (string)tc1_names_or($job, '') : trim((string)($job['client'] ?? ''));
  return $n !== '' ? $n : 'Client';
}
// every conversation among $slugs: waiting on a reply first (newest first), then the rest (newest first)
function ms1_threads(array $slugs){
  $out = [];
  foreach ($slugs as $s){
    $j = load_job($s); if (!$j) continue;
    $ms = $j['messages'] ?? []; if (!$ms || !is_array($ms)) continue;
    $last = end($ms); if (!is_array($last)) continue;
    $out[] = ['slug' => (string)$s, 'job' => (string)($j['name'] ?? $s), 'client' => ms1_client_label($j), 'archived' => !empty($j['archived']),
      'last' => trim(preg_replace('/\s+/u', ' ', (string)($last['text'] ?? ''))), 'mine' => ($last['from'] ?? 'client') === 'owner',
      'when' => (string)($last['date'] ?? ''), 't' => ms1_ts($last['date'] ?? ''), 'new' => ms1_new_count($j), 'count' => count($ms)];
  }
  usort($out, function($a, $b){ $wa = $a['mine'] ? 1 : 0; $wb = $b['mine'] ? 1 : 0; return $wa <=> $wb ?: $b['t'] <=> $a['t']; });
  return $out;
}
function ms1_new_jobs(array $slugs){ $n = 0; foreach ($slugs as $s){ $j = load_job($s); if ($j && ms1_new_count($j) > 0) $n++; } return $n; }
// the office has seen this conversation (what opening Updates has always done)
// $drawn = how many messages the page showed: one that arrives while the page is being built stays new
function ms1_mark_seen($slug, $drawn){
  if (!function_exists('cph_job_write')) return;
  cph_job_write($slug, function(&$job) use ($drawn){ $n = max((int)($job['msgs_seen_n'] ?? 0), min((int)$drawn, count($job['messages'] ?? []))); if ((int)($job['msgs_seen_n'] ?? -1) === $n) return false; $job['msgs_seen_n'] = $n; return true; });
}
// where admin.php goes after msg_reply when the reply came from one of the MS1 boxes ('' = as before)
function ms1_back($job, $post){
  if (!ms1_on() || !is_array($job)) return '';
  $b = (string)($post['ms1_back'] ?? ''); $slug = rawurlencode((string)($job['slug'] ?? ''));
  if ($b === 'ov') return 'admin.php?job=' . $slug . '&tab=overview#ms1';
  if ($b === 'page') return 'messages.php?job=' . $slug . '#ms1-thread';
  return '';
}
// Job history on the Overview: the newest six lines that are not a message (those are in the conversation)
function ms1_history(array $job, $n = 6){
  $out = [];
  foreach (array_reverse($job['activity'] ?? []) as $a){ if (!is_array($a) || ($a['type'] ?? '') === 'message') continue; $out[] = $a; if (count($out) >= $n) break; }
  return $out;
}

// ---------------------------------------------------------------- the conversation, drawn (Overview card and Messages page)
// $o: back = 'ov' | 'page'; new = how many at the end are new to the office; flash = what the last send said
function ms1_chat_html(array $job, array $o = []){
  $h = 'ms1_h'; $slug = (string)($job['slug'] ?? ''); $ms = array_values(array_filter((array)($job['messages'] ?? []), 'is_array'));
  $new = max(0, min(count($ms), (int)($o['new'] ?? 0))); $firstNew = count($ms) - $new;
  $log = ms1_log_all(); $client = ms1_client_label($job);
  $html = '<div class="ms1-thread" tabindex="0" role="log" aria-label="Messages with ' . $h($client) . '">';
  if (!$ms) $html .= '<p class="ms1-empty">No messages yet. When the client writes from their page it shows here.</p>';
  foreach ($ms as $i => $m){
    $mine = ($m['from'] ?? 'client') === 'owner';
    if (function_exists('mc1_day_line')) $html .= mc1_day_line($job, $m, $mc1Day);   // MC1.2: a Today / Yesterday line when the day changes
    if ($new && $i === $firstNew) $html .= '<div class="ms1-newline" role="separator"><span>New</span></div>';
    $who = $mine ? 'You' : (trim((string)($m['name'] ?? '')) !== '' ? trim((string)$m['name']) : $client);
    $meta = $h($who) . ' · ' . $h(ms1_when($m['date'] ?? ''));
    if ($mine){
      if (function_exists('mc1_msg_to_line') && ($mc1T = mc1_msg_to_line($m)) !== '') $meta .= ' · ' . $mc1T;   // MC1: To Nathan, Rachel
      if (isset($m['emailed'])) $meta .= ' · ' . (!empty($m['emailed']) ? 'Emailed' : '<b class="ms1-warn">Not emailed</b>');
      if (!empty($m['read_at'])) $meta .= ', opened ' . $h(ms1_when($m['read_at']));
      elseif (isset($m['emailed'])) $meta .= ', not opened yet';
      if (function_exists('ct1_msg_meta')) $meta .= ct1_msg_meta($job, $i);   // CT1: Texted
    } else {
      $al = ms1_alert_for($log, $slug, $i + 1, (string)($m['date'] ?? ''));
      if ($al === 'sent') $meta .= ' · Text alert sent';
    }
    if (function_exists('mc1_msg_meta') && ($mc1M = mc1_msg_meta($job, $m, $i, $who, $meta)) !== null) $meta = $mc1M;   // MC1.2: You · 11:52 am · Sent to 2 (opens one row per client)
    $doc = '';
    if (!empty($m['doc']) && is_array($m['doc']) && function_exists('wmsg_doc_url')){
      $u = wmsg_doc_url($job, $m['doc']);
      $doc = '<div class="ms1-doc">' . ($u !== '' ? '<a href="' . $h($u) . '" target="_blank" rel="noopener">' . $h($m['doc']['label'] ?? 'Document') . '</a>' : $h($m['doc']['label'] ?? 'Document') . ' (no longer on their page)') . '</div>';
    }
    $html .= '<div class="ms1-msg' . ($mine ? ' ms1-mine' : '') . '">'
      . (trim((string)($m['re'] ?? '')) !== '' ? '<div class="ms1-re">About: ' . $h($m['re']) . '</div>' : '')
      . '<div class="ms1-b">' . nl2br($h($m['text'] ?? '')) . $doc . '</div><div class="ms1-meta">' . $meta . '</div></div>';
  }
  $html .= '</div>';
  $flash = trim((string)($o['flash'] ?? ''));
  if ($flash !== '') $html .= '<p class="ms1-flash" role="status">' . $h($flash) . '</p>';
  $hasEmail = trim((string)($job['client_email'] ?? '')) !== '' || (function_exists('tc1_has2') && tc1_has2($job) && function_exists('tc1_emails_text') && trim((string)tc1_emails_text($job)) !== '');
  if (!$hasEmail) $html .= '<p class="ms1-flash ms1-warn" role="note">This job has no client email, so the client is not told when you write. Add it on <a href="admin.php?job=' . rawurlencode($slug) . '&amp;tab=setup">Job details</a>.</p>';
  $docs = function_exists('wmsg_client_docs') ? wmsg_client_docs($job) : [];
  $html .= '<form method="post" action="admin.php" class="ms1-form"><input type="hidden" name="act" value="msg_reply"><input type="hidden" name="csrf" value="' . $h(csrf_token()) . '">'
    . '<input type="hidden" name="job" value="' . $h($slug) . '"><input type="hidden" name="ms1_back" value="' . $h(($o['back'] ?? 'ov') === 'page' ? 'page' : 'ov') . '">'
    . (($pk = function_exists('mc1_picker_html') ? mc1_picker_html($job, 'msg') : '') !== '' ? $pk . '<p class="ms1-pknote" style="margin:2px 0 8px;font-size:13px;color:#6b6f64">Only the people you tick get the email. The message also shows on the client page, which every client on this job shares.</p>' : '')   // MC1: who gets this message; EM1: the shared page
    . '<label class="ms1-lbl" for="ms1-reply-' . $h($slug) . '">Message the client</label>'
    . '<textarea id="ms1-reply-' . $h($slug) . '" name="reply" rows="2" maxlength="3000" required placeholder="It goes on their page and to their email."></textarea><div class="ms1-row">';
  if ($docs){
    $html .= '<label class="ms1-sr" for="ms1-doc-' . $h($slug) . '">Send a document with it</label><select id="ms1-doc-' . $h($slug) . '" name="doc"><option value="">No document with it</option>';
    $grp = '';
    foreach ($docs as $d){ if ($d['section'] !== $grp){ if ($grp !== '') $html .= '</optgroup>'; $grp = $d['section']; $html .= '<optgroup label="' . $h($grp) . '">'; } $html .= '<option value="' . $h($d['ref']) . '">' . $h($d['label']) . '</option>'; }
    $html .= '</optgroup></select>';
  }
  if (function_exists('ct1_now_box')) $html .= ct1_now_box($job);   // CT1: Urgent: text it now
  $html .= '<button type="submit" class="ms1-send">Send</button></div></form>';
  return $html;
}
// the card on the job Overview. Drawing it does NOT mark the conversation seen (opening a job for another reason must
// not clear "a client is waiting" for everyone): a reply does, Mark as read does, and so does opening it on Messages.
function ms1_overview_card(array $job, $flash = ''){
  if (!ms1_on()) return '';
  $new = ms1_new_count($job); $slug = (string)($job['slug'] ?? '');
  $f = (string)$flash; if (!preg_match('/^(Sent\.|Sent to [^@]+$|Posted to their page|Type a reply)/', $f)) $f = '';   // MC1.2: Sent to Nathan and Rachel.
  $read = $new ? '<form method="post" action="messages.php" class="ms1-readform"><input type="hidden" name="csrf" value="' . ms1_h(csrf_token()) . '"><input type="hidden" name="act" value="ms1_seen">'
    . '<input type="hidden" name="job" value="' . ms1_h($slug) . '"><input type="hidden" name="n" value="' . count($job['messages'] ?? []) . '"><input type="hidden" name="back" value="ov"><button type="submit" class="ms1-ghost ms1-read">Mark as read</button></form>' : '';
  return '<section class="ov41-card ms1-chat" id="ms1" aria-labelledby="ms1-h"><div class="ms1-head"><h2 id="ms1-h">Conversation with the client</h2>'
    . ($new ? '<span class="ms1-new">' . $new . ' new</span>' : '') . $read . '</div>'
    . ms1_chat_html($job, ['back' => 'ov', 'new' => $new, 'flash' => $f]) . (function_exists('ct1_office_box') ? ct1_office_box($job) : '') . '</section>';   // CT1: Texts to the client
}
// ms1.css and ms1.js on every office page (printed by portal_nav, after the rail)
function ms1_assets(){
  if (!ms1_on()) return;
  $vj = @filemtime(__DIR__ . '/ms1.js') ?: 1; $vc = @filemtime(__DIR__ . '/ms1.css') ?: 1;
  echo '<link rel="stylesheet" href="ms1.css?v=' . (int)$vc . '"><script src="ms1.js?v=' . (int)$vj . '" defer></script>';
}
