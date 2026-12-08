<?php
// prompts_lib.php (pack v4.1, 2026-10-05) - what the portal can work out about a job by itself, so the owner gets
// prompted instead of having to remember. Two places use it:
//   - the job Overview (overview41_inc.php): the stage bar and the "Do next" list
//   - Today (one line in today.php): the "Needs a push" card, the prompts from every job in one place
// It reads job records and to-dos. The only thing it writes is data/ov41_hide.json, the "not now" list for Today.
// Nothing here sends anything to anybody: a Nudge or Remind is a ready-made email the owner sends himself.
// Switch off: delete overview41_inc.php (the old Overview comes back) and this file (Today loses the card).

if (defined('OV41_LIB')) return;
define('OV41_LIB', true);
const OV41_VERSION = '4.3';
if (!function_exists('contract_get') && is_file(__DIR__ . '/contract_lib.php')) require_once __DIR__ . '/contract_lib.php';
if (!function_exists('mc_can') && is_file(__DIR__ . '/money_contract.php')) require_once __DIR__ . '/money_contract.php';

// ---------------------------------------------------------------- small helpers
function ov41_ts($s){ if ($s === null || $s === '') return 0; if (is_numeric($s)) return (int)$s; $t = strtotime((string)$s); return $t ?: 0; }
function ov41_since($ts){ return $ts ? (int)floor((strtotime('today') - strtotime(date('Y-m-d', $ts))) / 86400) : null; }
function ov41_md($ts){ return $ts ? date('M j', $ts) : ''; }
function ov41_dmd($ts){ return $ts ? date('D M j', $ts) : ''; }
function ov41_first($name){ $n = trim((string)$name); if ($n === '') return ''; $n = preg_replace('/\s+(and|&)\s+.*/i', '', $n); return trim(explode(' ', $n)[0]); }
function ov41_jobshort($job){ $n = (string)($job['name'] ?? ''); $p = strpos($n, ' - '); return $p !== false ? trim(substr($n, 0, $p)) : $n; }
function ov41_owner_first(){ $f = function_exists('user_first_name') ? (string)user_first_name() : ''; return $f !== '' ? $f : 'Winston'; }
function ov41_mailto($to, $subject, $body){ return 'mailto:' . rawurlencode((string)$to) . '?subject=' . rawurlencode($subject) . '&body=' . rawurlencode($body); }
function ov41_client_url($job){ return (defined('PORTAL_BASE_URL') ? PORTAL_BASE_URL : '') . '/' . (string)($job['slug'] ?? '') . '?k=' . urlencode((string)($job['clientkey'] ?? '')); }
function ov41_u($slug, $tab){ return 'admin.php?job=' . urlencode((string)$slug) . '&tab=' . $tab; }

// a schedule line done by us (empty, or the brand) rather than somebody we are waiting on
function ov41_is_ours($who){ $w = strtolower(trim((string)$who)); return $w === '' || str_contains($w, 'wallaby') || $w === 'us' || $w === 'gc' || $w === 'general contractor'; }

// the team member a schedule line's "who" means: by name first, then by the first word of the role
function ov41_team_match(array $job, $who){
  $w = strtolower(trim((string)$who)); if ($w === '') return null;
  foreach (($job['team'] ?? []) as $m){
    $n = strtolower(trim((string)($m['name'] ?? '')));
    if ($n !== '' && ($n === $w || str_contains($w, $n) || str_contains($n, $w))) return $m;
  }
  $first = (string)(preg_split('/[\s,\-\/]+/', $w)[0] ?? '');
  if (strlen($first) > 3){
    foreach (($job['team'] ?? []) as $m){ $r = strtolower(trim((string)($m['role'] ?? ''))); if ($r !== '' && str_starts_with($r, $first)) return $m; }
    foreach (($job['team'] ?? []) as $m){ $c = strtolower(trim((string)($m['company'] ?? ''))); if ($c !== '' && str_starts_with($c, $first)) return $m; }
  }
  return null;
}

// "Not now" on Today: data/ov41_hide.json holds {"slug|key": until_ts}
function ov41_hide_file(){ return (defined('DATA_DIR') ? DATA_DIR : __DIR__ . '/data') . '/ov41_hide.json'; }
function ov41_hidden_all(){
  static $c = null; if ($c !== null) return $c;
  $f = ov41_hide_file(); $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : [];
  $c = []; if (is_array($j)) foreach ($j as $k => $v) if ((int)$v > time()) $c[(string)$k] = (int)$v;
  return $c;
}
function ov41_is_hidden($slug, $key){ return isset(ov41_hidden_all()[$slug . '|' . $key]); }
function ov41_hide($slug, $key, $days = 7){
  $slug = (string)$slug; $key = preg_replace('/[^a-z0-9:_\-]/i', '', (string)$key);
  if ($key === '' || ($slug !== '' && function_exists('valid_slug') && !valid_slug($slug) && $slug !== '_')) return false;
  $f = ov41_hide_file(); if (!is_dir(dirname($f))) @mkdir(dirname($f), 0755, true);
  $lock = @fopen(dirname($f) . '/.ov41-hide.lock', 'c'); if ($lock) flock($lock, LOCK_EX);
  $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : []; if (!is_array($j)) $j = [];
  foreach ($j as $k => $v) if ((int)$v <= time()) unset($j[$k]);
  $j[$slug . '|' . $key] = time() + max(1, min(60, (int)$days)) * 86400;
  $ok = function_exists('portal_write_json') ? portal_write_json($f, $j) : (bool)file_put_contents($f, json_encode($j), LOCK_EX);
  if ($lock){ flock($lock, LOCK_UN); fclose($lock); }
  return $ok;
}

// is the job under way (worth prompting about at all)?
function ov41_active(array $job){
  if (!empty($job['archived']) || !empty($job['notnow'])) return false;
  if ((string)($job['quote']['status'] ?? '') === 'approved') return true;
  foreach (($job['contracts'] ?? []) as $c) if (!empty($c['versions'])) return true;
  foreach (($job['schedule'] ?? []) as $r) if (in_array((string)($r['status'] ?? ''), ['now', 'done'], true)) return true;
  return false;
}

// ---------------------------------------------------------------- the prompts for one job
// Each prompt: id, kind 'prompt', key, title, sub, chip, cls, score, late, go {label, href, primary}
function ov41_prompts(array $job, array $opts = []){
  $slug = (string)($job['slug'] ?? ''); $out = []; $today = strtotime('today');
  $active = ov41_active($job);
  $add = function(array $p) use (&$out, $slug){ $p['id'] = 'p:' . $p['key']; $p['kind'] = 'prompt'; $p['slug'] = $slug; $out[] = $p + ['late' => false, 'soon' => false, 'chip' => '', 'cls' => 'plain', 'sub' => '']; };

  // 1. a contract was made and never sent
  $anyVersions = false;
  foreach (($job['contracts'] ?? []) as $id => $c){
    if (!is_array($c) || empty($c['versions']) || !is_array($c['versions'])) continue;
    $anyVersions = true;
    if (!empty($c['released'])) continue;
    $last = null; foreach ($c['versions'] as $v) if (is_array($v) && ($last === null || (int)($v['ts'] ?? 0) > (int)($last['ts'] ?? 0))) $last = $v;
    $def = function_exists('contract_get') ? contract_get((string)$id) : null;
    $title = $def['title'] ?? 'contract';
    $d = ov41_since((int)($last['ts'] ?? 0)) ?? 0;
    $add(['key' => 'contract:' . preg_replace('/[^a-z0-9_]/i', '', (string)$id), 'title' => 'Send the ' . $title,
      'sub' => 'Version ' . (int)($last['v'] ?? 1) . ' was made ' . ov41_md((int)($last['ts'] ?? 0)) . ' and never sent to the client.',
      'chip' => $d >= 3 ? $d . ' days' : 'Ready', 'cls' => $d >= 3 ? 'late' : 'soon', 'late' => $d >= 3, 'score' => 1000 + min($d, 99),
      'go' => ['label' => 'Open contract', 'href' => ov41_u($slug, 'contracts'), 'primary' => true]]);
  }
  // 2. the quote was approved and no build contract has been made yet
  if (!$anyVersions && (string)($job['quote']['status'] ?? '') === 'approved' && function_exists('contract_available')){
    $build = false; foreach ((array)contract_available((string)($job['brand'] ?? '')) as $cid => $def) if (!empty($def['needs_quote'])) $build = true;
    if ($build){
      $at = ov41_ts($job['quote']['approval']['date'] ?? ''); $d = ov41_since($at) ?? 0;
      $add(['key' => 'makecontract', 'title' => 'Make the build contract', 'sub' => 'The quote was approved' . ($at ? ' ' . ov41_md($at) : '') . '. Nothing has been sent to sign yet.',
        'chip' => $d >= 3 ? $d . ' days' : 'Next', 'cls' => $d >= 3 ? 'late' : 'soon', 'late' => $d >= 3, 'score' => 950 + min($d, 49),
        'go' => ['label' => 'Open contracts', 'href' => ov41_u($slug, 'contracts'), 'primary' => true]]);
    }
  }
  // 3. a contract exists and the payment schedule is empty
  if (function_exists('mc_can') && mc_can($job)){
    $add(['key' => 'payments', 'title' => 'Set up payments from the contract', 'sub' => 'No payment schedule yet, so nothing shows to collect. One press makes the draws from the contract.',
      'chip' => 'Money', 'cls' => 'soon', 'score' => 560, 'go' => ['label' => 'Set up payments', 'href' => ov41_u($slug, 'money'), 'primary' => true]]);
  }
  // 4. messages and notes nobody has opened (Today already has its own card for these)
  if (empty($opts['today'])){
    $ms = $job['messages'] ?? [];
    if ($ms && count($ms) > (int)($job['msgs_seen_n'] ?? 0) && (end($ms)['from'] ?? 'client') !== 'owner'){
      $n = count($ms) - (int)($job['msgs_seen_n'] ?? 0);
      $ms1p = function_exists('ms1_on') && ms1_on();   // MS1: the conversation is on this page now
      $add(['key' => 'msgs', 'title' => $n . ' new client message' . ($n === 1 ? '' : 's'), 'sub' => $ms1p ? 'Read and reply in the conversation on this page.' : 'Open Updates to read and reply.', 'chip' => 'New', 'cls' => 'late', 'score' => 990,
        'go' => ['label' => $ms1p ? 'Reply' : 'Open', 'href' => $ms1p ? ov41_u($slug, 'overview') . '#ms1' : ov41_u($slug, 'updates'), 'primary' => true]]);
    }
    $tm = $job['teammsgs'] ?? [];
    if ($tm && count($tm) > (int)($job['team_seen_n'] ?? 0) && (end($tm)['from'] ?? 'team') !== 'owner'){
      $n = count($tm) - (int)($job['team_seen_n'] ?? 0);
      $add(['key' => 'notes', 'title' => $n . ' new team note' . ($n === 1 ? '' : 's'), 'sub' => 'On the Team screen.', 'chip' => 'New', 'cls' => 'soon', 'score' => 600,
        'go' => ['label' => 'Open', 'href' => ov41_u($slug, 'team'), 'primary' => false]]);
    }
    if ((string)($job['quote']['status'] ?? '') === 'draft'){
      $add(['key' => 'quotedraft', 'title' => 'The quote is still a draft', 'sub' => 'Your client cannot see it until you publish it.', 'chip' => 'Draft', 'cls' => 'soon', 'score' => 700,
        'go' => ['label' => 'Open quote', 'href' => 'quote.php?job=' . urlencode($slug), 'primary' => true]]);
    }
  }
  // 5. schedule lines whose dates have gone by and still are not marked done
  $past = [];
  foreach (($job['schedule'] ?? []) as $i => $r){
    $st = (string)($r['status'] ?? '');
    if ($st === 'done') continue;
    if ($st === 'now' && !ov41_is_ours($r['who'] ?? '')) continue;   // those show one by one as "waiting on"
    $end = ov41_ts($r['end'] ?? '') ?: ov41_ts($r['start'] ?? '');
    if ($end && $end < $today - 86400) $past[] = (string)($r['title'] ?? 'Step');
  }
  if ($past){
    $n = count($past);
    $add(['key' => 'dates', 'title' => $n . ' schedule step' . ($n === 1 ? ' is' : 's are') . ' past ' . ($n === 1 ? 'its dates' : 'their dates'),
      'sub' => implode(', ', array_slice($past, 0, 3)) . ($n > 3 ? ' and ' . ($n - 3) . ' more' : '') . '. Mark them done or give them new dates.',
      'chip' => 'Schedule', 'cls' => 'plain', 'score' => 520, 'go' => ['label' => 'Fix dates', 'href' => ov41_u($slug, 'sched'), 'primary' => false]]);
  }
  // 6. a job under way with no to-do list at all
  if (empty($opts['today']) && $active && function_exists('todos_all') && (!function_exists('todos_enabled') || todos_enabled())){
    $has = false; foreach (todos_all() as $t) if ($t['job'] === $slug){ $has = true; break; }
    if (!$has) $add(['key' => 'template', 'title' => 'Load a to-do list for this job', 'sub' => 'Pick a checklist and its dates fill in from the schedule. The stages then show at the top of this page.',
      'chip' => 'Set up', 'cls' => 'plain', 'score' => 150, 'go' => ['label' => 'Choose a list', 'href' => ov41_u($slug, 'todos'), 'primary' => false]]);
  }
  // 7. the client has not heard from the office in two weeks
  if ($active && trim((string)($job['client'] ?? '')) !== ''){
    $last = 0;
    foreach (($job['sends'] ?? []) as $s) $last = max($last, ov41_ts($s['date'] ?? ''));
    foreach (($job['messages'] ?? []) as $m) if (($m['from'] ?? '') === 'owner') $last = max($last, ov41_ts($m['date'] ?? ''));
    if (!$last){ foreach (($job['activity'] ?? []) as $a) if (($a['type'] ?? '') === 'send') $last = max($last, (int)($a['ts'] ?? 0)); }
    $d = ov41_since($last);
    if ($last && $d !== null && $d >= 14){
      $add(['key' => 'update', 'title' => 'The client last heard from you ' . ov41_md($last), 'sub' => 'A two-line update keeps them in the loop while things move.',
        'chip' => 'Suggestion', 'cls' => 'auto', 'score' => 120, 'go' => ['label' => 'Send an update', 'href' => ov41_u($slug, 'updates'), 'primary' => false]]);
    }
  }
  return $out;
}

// ---------------------------------------------------------------- everything on the job's "Do next" list
// Returns ['stages' => [...], 'current' => name, 'items' => [...], 'hasStages' => bool]
// v4.3: "Holds up the permit". A to-do carries it itself (todos_lib.php, gate); a schedule line we wait on is marked on
// the job (ov41_gates, by title). The permit target comes from the job's to-do list key days, else a schedule line
// called "Permit issued" (or approved).
function ov41_sched_gate(array $job, $title){ $g = $job['ov41_gates'] ?? []; return is_array($g) && !empty($g['s:' . mb_strtolower(trim((string)$title))]); }
function ov41_permit_target(array $job){
  $d = (string)($job['todo_tpl']['anchors']['permit'] ?? '');
  if ($d !== '' && ($ts = strtotime($d))) return $ts;
  foreach (($job['schedule'] ?? []) as $r){
    if ((string)($r['status'] ?? '') === 'done') continue;
    if (!preg_match('/\bpermit\b.*\b(issued|approved)\b|^\s*(building )?permit\s*$/i', (string)($r['title'] ?? ''))) continue;
    $ts = ov41_ts(($r['end'] ?? '') ?: ($r['start'] ?? '')); if ($ts) return $ts;
  }
  return 0;
}
function ov41_model(array $job){
  $slug = (string)($job['slug'] ?? ''); $today = strtotime('today');
  $items = []; $stageStat = []; $order = [];

  // ---- to-dos (and the Jobs page follow-up, which todos_visible() hands back as a to-do)
  $todos = [];
  if (function_exists('todos_visible') && (!function_exists('todos_enabled') || todos_enabled())) $todos = todos_visible(['job' => $slug, 'done' => true]);
  if (!empty($job['todo_tpl']['id']) && function_exists('todo_template_get') && ($tp = todo_template_get((string)$job['todo_tpl']['id']))){
    foreach ($tp['stages'] as $s){ $nm = (string)($s['name'] ?? ''); if ($nm !== '' && !in_array($nm, $order, true)) $order[] = $nm; }
  }
  $byAge = $todos; usort($byAge, fn($a, $b) => ($a['created_ts'] ?? 0) <=> ($b['created_ts'] ?? 0));
  foreach ($byAge as $t) if (($t['stage'] ?? '') !== '' && !in_array($t['stage'], $order, true)) $order[] = $t['stage'];
  foreach ($order as $nm) $stageStat[$nm] = ['total' => 0, 'done' => 0, 'open' => 0, 'late' => 0];
  foreach ($todos as $t){
    $st = (string)($t['stage'] ?? ''); if ($st === '' || !isset($stageStat[$st])) continue;
    $stageStat[$st]['total']++;
    if (!empty($t['done'])) $stageStat[$st]['done']++; else { $stageStat[$st]['open']++; if (($t['days'] ?? null) !== null && $t['days'] < 0) $stageStat[$st]['late']++; }
  }
  $current = '';
  foreach ($order as $nm) if ($stageStat[$nm]['open'] > 0){ $current = $nm; break; }
  if ($current === '' && $order) $current = end($order);

  $people = function_exists('wt_actor') ? wt_actor() : ['id' => '', 'name' => ''];
  foreach ($todos as $t){
    if (!empty($t['done'])) continue;
    $days = $t['days'] ?? null; $due = ov41_ts($t['due'] ?? '');
    $isClient = ($t['wait'] ?? '') === 'client';
    $isWait = !$isClient && ($t['wait'] ?? '') !== '';
    $it = ['id' => 't:' . $t['id'], 'todoId' => $t['id'], 'stage' => (string)($t['stage'] ?? '') !== '' && isset($stageStat[$t['stage']]) ? $t['stage'] : $current,
      'title' => (string)$t['title'], 'late' => $days !== null && $days < 0, 'soon' => $days !== null && $days >= 0 && $days <= 7];
    if (preg_match('/^t_[a-f0-9]{10}$/', (string)$t['id'])){ $it['gk'] = 'todo:' . $t['id']; $it['gate'] = !empty($t['gate']); }   // v4.3
    if ($days === null){ $chip = 'No date'; $cls = 'plain'; }
    elseif ($days < 0){ $chip = abs($days) . ' day' . (abs($days) === 1 ? '' : 's') . ' late'; $cls = 'late'; }
    elseif ($days === 0){ $chip = 'Today'; $cls = 'soon'; }
    elseif ($days <= 7){ $chip = 'Due ' . ov41_dmd($due); $cls = 'soon'; }
    else { $chip = 'Due ' . ov41_md($due); $cls = 'plain'; }
    $subBits = [];
    if ($isClient){
      $it['kind'] = 'client';
      if (stripos($it['title'], 'client') === false) $it['title'] = 'Client: ' . lcfirst($it['title']);
      $subBits[] = !empty($t['client_vis']) ? 'On their to-do list' : 'Only you can see this one';
      $ctl = function_exists('wt_client_title') ? wt_client_title($t) : (string)$t['title'];   // v4.2: the words the client reads
      if (!empty($t['client_vis']) && $ctl !== (string)$t['title']) $subBits[] = 'they see "' . $ctl . '"';
      if (($t['nudge'] ?? '') !== '') $subBits[] = 'reminded ' . ov41_md(ov41_ts($t['nudge']));
      $cls = $days !== null && $days < 0 ? 'late' : 'cl';
      if ($days !== null && $days >= 0) $chip = 'By ' . ov41_md($due);
      $email = trim((string)($job['client_email'] ?? ''));
      if ($email !== '' && function_exists('tc1_has2') && tc1_has2($job) && count(tc1_emails($job)) > 1) $email = implode(',', tc1_emails($job));   // TC1: the reminder opens addressed to both
      if ($email !== '' && !empty($t['client_vis'])){
        $it['nudge'] = ['label' => 'Remind client', 'href' => ov41_mailto($email, 'A quick reminder: ' . $ctl,
          'Hi ' . ((function_exists('tc1_has2') && tc1_has2($job) ? tc1_names($job, true) : ov41_first($job['client'] ?? '')) ?: 'there') . ",\n\nA quick reminder about this one: " . $ctl . ($due ? ' (by ' . date('l M j', $due) . ')' : '') . ".\n\nIt's on your project page here:\n" . ov41_client_url($job) . "\n\nThanks,\n" . ov41_owner_first())];
      }
      $it['score'] = $days !== null && $days < 0 ? 850 + min(abs($days), 99) : ($days === null ? 280 : 340 - min($days, 60));
    } elseif ($isWait){
      $it['kind'] = 'wait';
      $subBits[] = defined('WT_WAIT') ? (WT_WAIT[$t['wait']] ?? 'Waiting on someone') : 'Waiting on someone';
      $it['score'] = $days !== null && $days < 0 ? 800 + min(abs($days), 99) : ($days === null ? 380 : 420 - min($days, 60));
      $cls = $days !== null && $days < 0 ? 'late' : 'wait';
      $it['tickToo'] = true;
    } else {
      $it['kind'] = 'todo';
      if (($t['who'] ?? '') !== '' && ($t['who'] ?? '') !== $people['id'] && ($t['who_name'] ?? '') !== '') $subBits[] = 'For ' . $t['who_name'];
      if (!empty($t['follow'])) $subBits[] = 'Jobs page follow-up';
      $it['score'] = $days === null ? 200 : ($days < 0 ? 900 + min(abs($days), 99) : ($days === 0 ? 650 : ($days <= 7 ? 500 - $days : 260 - min($days, 60))));
    }
    if (($t['note'] ?? '') !== '') $subBits[] = mb_substr((string)$t['note'], 0, 120);
    $it['sub'] = implode(' · ', $subBits); $it['chip'] = $chip; $it['cls'] = $cls;
    $items[] = $it;
  }

  // ---- schedule lines we are waiting on somebody else for
  foreach (($job['schedule'] ?? []) as $i => $r){
    if ((string)($r['status'] ?? '') !== 'now' || ov41_is_ours($r['who'] ?? '')) continue;
    $start = ov41_ts($r['start'] ?? ''); $end = ov41_ts($r['end'] ?? '');
    $waited = $start ? max(0, ov41_since($start)) : null;
    $over = $end && $end < $today - 86400;
    $sub = trim((string)($r['who'] ?? ''));
    if ($over) $sub .= ($sub !== '' ? '. ' : '') . 'Was due ' . ov41_md($end) . '.';
    if (!empty($r['nudged'])) $sub .= ' Last nudged ' . ov41_md(ov41_ts($r['nudged'])) . '.';
    $it = ['id' => 's:' . $i, 'kind' => 'wait', 'sched' => (int)$i, 'schedTitle' => (string)($r['title'] ?? ''), 'stage' => $current, 'gk' => 'sched:' . $i, 'gate' => ov41_sched_gate($job, $r['title'] ?? ''),
      'title' => (string)($r['title'] ?? 'Waiting'), 'sub' => trim($sub), 'chip' => $over ? ov41_since($end) . ' days overdue' : ($waited !== null ? 'Waiting ' . $waited . ' day' . ($waited === 1 ? '' : 's') : 'Waiting'),
      'cls' => $over ? 'late' : 'wait', 'late' => $over, 'soon' => false, 'score' => $over ? 800 + min(ov41_since($end) ?? 0, 99) : 400 + min((int)$waited, 99) / 2];
    $m = ov41_team_match($job, $r['who'] ?? '');
    if ($m && trim((string)($m['email'] ?? '')) !== ''){
      $it['nudge'] = ['label' => 'Nudge', 'href' => ov41_mailto(trim((string)$m['email']), 'Checking in: ' . ($r['title'] ?? '') . ', ' . ov41_jobshort($job),
        'Hi ' . (ov41_first($m['name'] ?? '') ?: 'there') . ",\n\nJust checking in on the " . strtolower((string)($r['title'] ?? 'work')) . ' for ' . ov41_jobshort($job) . ". Any update on timing?\n\nThanks,\n" . ov41_owner_first())];
    }
    $items[] = $it;
  }

  // ---- things the client has to sign or approve
  $email = trim((string)($job['client_email'] ?? ''));
  if ($email !== '' && function_exists('tc1_has2') && tc1_has2($job) && count(tc1_emails($job)) > 1) $email = implode(',', tc1_emails($job));   // TC1: addressed to both
  foreach (($job['sections'] ?? []) as $sec){
    foreach (($sec['items'] ?? []) as $k => $doc){
      if (empty($doc['sig_req']) || !empty($doc['approval'])) continue;
      $sent = ov41_ts($doc['sent'] ?? ($doc['date'] ?? '')); $d = ov41_since($sent) ?? 0;
      $label = (string)(($doc['label'] ?? '') ?: ($doc['file'] ?? 'a document'));
      $left = !empty($doc['signers']) ? max(0, count($doc['signers']) - count($doc['approvals'] ?? [])) : 1;
      $it = ['id' => 'g:' . ($sec['id'] ?? '') . ':' . $k, 'kind' => 'client', 'stage' => $current, 'title' => 'Client: sign ' . $label,
        'sub' => 'Sent ' . ov41_md($sent) . ($left > 1 ? ', ' . $left . ' signatures to go' : '') . '. Ticks itself when they sign.',
        'chip' => $d . ' day' . ($d === 1 ? '' : 's'), 'cls' => $d > 7 ? 'late' : 'cl', 'late' => $d > 7, 'soon' => false, 'score' => $d > 7 ? 840 + min($d, 99) : 360];
      if ($email !== '') $it['nudge'] = ['label' => 'Remind client', 'href' => ov41_mailto($email, 'Ready for your signature: ' . $label,
        'Hi ' . ((function_exists('tc1_has2') && tc1_has2($job) ? tc1_names($job, true) : ov41_first($job['client'] ?? '')) ?: 'there') . ",\n\n" . $label . " is ready for you to read and sign on your project page:\n" . ov41_client_url($job) . "\n\nAny questions, just call or text.\n\nThanks,\n" . ov41_owner_first())];
      $items[] = $it;
    }
  }
  if ((string)($job['quote']['status'] ?? '') === 'published'){
    $sent = ov41_ts($job['quote']['published_ts'] ?? ($job['quote']['published'] ?? '')); $d = ov41_since($sent) ?? 0;
    $it = ['id' => 'q:quote', 'kind' => 'client', 'stage' => $current, 'title' => 'Client: approve the quote', 'sub' => 'Published ' . ov41_md($sent) . '. Ticks itself when they approve.',
      'chip' => $d . ' day' . ($d === 1 ? '' : 's'), 'cls' => $d > 14 ? 'late' : 'cl', 'late' => $d > 14, 'soon' => false, 'score' => $d > 14 ? 830 + min($d, 99) : 360];
    if ($email !== '') $it['nudge'] = ['label' => 'Remind client', 'href' => ov41_mailto($email, 'Your proposal from ' . (function_exists('job_brand') ? (job_brand($job)['name'] ?? 'Wallaby') : 'Wallaby'),
      'Hi ' . ((function_exists('tc1_has2') && tc1_has2($job) ? tc1_names($job, true) : ov41_first($job['client'] ?? '')) ?: 'there') . ",\n\nJust checking you saw your proposal. It's on your project page here:\n" . ov41_client_url($job) . "\n\nHappy to walk you through it.\n\nThanks,\n" . ov41_owner_first())];
    $items[] = $it;
  }

  // ---- what the portal works out
  foreach (ov41_prompts($job) as $p){ $p['stage'] = $current; $items[] = $p; }

  usort($items, fn($a, $b) => ($b['score'] <=> $a['score']) ?: strcmp((string)$a['title'], (string)$b['title']));
  $stages = [];
  foreach ($order as $nm) $stages[] = ['name' => $nm, 'total' => $stageStat[$nm]['total'], 'done' => $stageStat[$nm]['done'], 'open' => $stageStat[$nm]['open'], 'late' => $stageStat[$nm]['late'], 'now' => $nm === $current];
  $pt = ov41_permit_target($job);   // v4.3
  return ['stages' => $stages, 'current' => $current, 'hasStages' => count($stages) > 0, 'items' => array_values($items),
    'permit' => $pt ? ['date' => date('Y-m-d', $pt), 'label' => 'Permit target ' . date('M j', $pt)] : null];
}

// ---------------------------------------------------------------- Today: the "Needs a push" card
function ov41_today_model(array $slugs){
  $rows = []; $quotes = []; $now = time();
  foreach ($slugs as $s){
    $job = function_exists('load_job') ? load_job($s) : null; if (!$job || !empty($job['archived'])) continue;
    $name = (string)($job['name'] ?? $s);
    if ((string)($job['quote']['status'] ?? '') === 'published'){
      $sent = ov41_ts($job['quote']['published_ts'] ?? ($job['quote']['published'] ?? ''));
      if ($sent && $now - $sent > 30 * 86400) $quotes[] = ['slug' => $s, 'name' => $name, 'sent' => $sent];
    }
    if (!ov41_active($job)) continue;
    foreach (ov41_prompts($job, ['today' => true]) as $p){
      if (ov41_is_hidden($s, $p['key'])) continue;
      $p['job'] = $name; $p['jobHref'] = 'admin.php?job=' . urlencode($s); $rows[] = $p;
    }
    // waiting on somebody, past the date they gave us
    foreach (($job['schedule'] ?? []) as $i => $r){
      if ((string)($r['status'] ?? '') !== 'now' || ov41_is_ours($r['who'] ?? '')) continue;
      $end = ov41_ts($r['end'] ?? ''); if (!$end || $end >= strtotime('today') - 86400) continue;
      $key = 'wait:' . $i; if (ov41_is_hidden($s, $key)) continue;
      $start = ov41_ts($r['start'] ?? ''); $waited = $start ? max(0, ov41_since($start)) : 0;
      $p = ['id' => 'p:' . $key, 'kind' => 'wait', 'key' => $key, 'slug' => $s, 'sched' => (int)$i, 'schedTitle' => (string)($r['title'] ?? ''), 'job' => $name, 'jobHref' => 'admin.php?job=' . urlencode($s),
        'title' => (string)($r['title'] ?? 'Waiting'), 'sub' => trim((string)($r['who'] ?? '')) . '. Was due ' . ov41_md($end) . '.' . (!empty($r['nudged']) ? ' Last nudged ' . ov41_md(ov41_ts($r['nudged'])) . '.' : '') . (ov41_sched_gate($job, $r['title'] ?? '') ? ' Holds up the permit.' : ''),
        'chip' => ov41_since($end) . ' days overdue', 'cls' => 'late', 'late' => true, 'score' => 800 + min(ov41_since($end) ?? 0, 99)];
      $m = ov41_team_match($job, $r['who'] ?? '');
      if ($m && trim((string)($m['email'] ?? '')) !== '') $p['nudge'] = ['label' => 'Nudge', 'href' => ov41_mailto(trim((string)$m['email']), 'Checking in: ' . ($r['title'] ?? '') . ', ' . ov41_jobshort($job),
        'Hi ' . (ov41_first($m['name'] ?? '') ?: 'there') . ",\n\nJust checking in on the " . strtolower((string)($r['title'] ?? 'work')) . ' for ' . ov41_jobshort($job) . ". Any update on timing?\n\nThanks,\n" . ov41_owner_first())];
      $rows[] = $p;
    }
  }
  if ($quotes && !ov41_is_hidden('_', 'quotes')){
    usort($quotes, fn($a, $b) => $a['sent'] <=> $b['sent']);
    $n = count($quotes);
    $rows[] = ['id' => 'p:quotes', 'kind' => 'prompt', 'key' => 'quotes', 'slug' => '_', 'job' => '', 'jobHref' => '',
      'title' => $n . ' quote' . ($n === 1 ? '' : 's') . ' out over 30 days with no answer', 'sub' => 'Oldest ' . ov41_md($quotes[0]['sent']) . ': ' . implode(', ', array_map(fn($q) => $q['name'], array_slice($quotes, 0, 3))) . ($n > 3 ? ' and ' . ($n - 3) . ' more' : '') . '. Follow up, or mark them lost.',
      'chip' => 'Oldest ' . ov41_md($quotes[0]['sent']), 'cls' => 'soon', 'late' => false, 'score' => 540, 'go' => ['label' => 'Review quotes', 'href' => 'admin.php', 'primary' => false],
      'list' => array_map(fn($q) => ['name' => $q['name'], 'href' => 'admin.php?job=' . urlencode($q['slug']), 'sent' => ov41_md($q['sent'])], $quotes)];
  }
  usort($rows, fn($a, $b) => ($b['score'] <=> $a['score']) ?: strcmp((string)$a['title'], (string)$b['title']));
  return array_values($rows);
}

// today.php calls this once, just above the to-do list. todos.js draws the card in its place in the list.
function ov41_today_push(array $slugs){
  if (!empty($_GET['classic'])) return;
  $rows = ov41_today_model($slugs);
  $cfg = ['v' => OV41_VERSION, 'csrf' => function_exists('csrf_token') ? csrf_token() : '', 'rows' => $rows, 'endpoint' => 'overview41_act.php'];
  $vj = @filemtime(__DIR__ . '/push41.js') ?: 1; $vc = @filemtime(__DIR__ . '/ov41.css') ?: 1;
  echo '<script>window.WP_PUSH=' . json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . ';</script>';
  echo '<link rel="stylesheet" href="ov41.css?v=' . (int)$vc . '"><script src="push41.js?v=' . (int)$vj . '"></script>';
}
