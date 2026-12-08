<?php
// ho1_lib.php (pack HO1, 5 Nov 2026) - Today: hand out and change to-dos.
// Winston, 5 Nov: on Celine's Today he could look at her to-dos but not change them, and a to-do on Today had only
// Done, Later and the star. He wants everything new to come to him first, to hand out what Celine should do, and to
// change, move, note, time, finish or delete any to-do from his Today or hers. He picked Option A, the hand-out tray
// (canvas "Portal Today: 3 Redesigns", page Round 4), and agreed to: a short fixed list of tags, "Give Claude's picks",
// Celine sending back (not deleting) what he gave her, and new website leads still going straight to her Calls.
//
// Loaded by todos_lib.php (one anchored line at its end), so every page that knows to-dos knows this. It adds to
// each to-do, in data/todos.json, only when people use it:
//   at        a time of day, "HH:MM" (the day stays in due)
//   tags      a few words from HO1_TAGS (tapped, never typed)
//   handout   true while it waits in the owner's "To hand out" (who is then empty)
//   sug_who   who Claude (or the sender) thinks should get it
//   given_by  the login that gave it to someone else, and given_ts when
//   back      {by, by_id, ts, reason, note} when an office login sent it back to the owner
// Old to-dos read as: no time, no tags, already handed out. Nothing here deletes anything or sends anything to a client.
// Off switch: define('PORTAL_HO1_OFF', true) in config.php (Today goes back to TD1's buttons; saved times and tags stay
// in the file, unused).

if (PHP_SAPI !== 'cli' && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === basename(__FILE__)){ http_response_code(404); exit('Not found.'); }   // a library, never a page
if (defined('HO1_LIB')) return;
define('HO1_LIB', true);
const HO1_VERSION = 'HO1';
const HO1_TAGS = ['call' => 'Call', 'email' => 'Email', 'order' => 'Order', 'paperwork' => 'Paperwork', 'permit' => 'Permit', 'site' => 'Site', 'social' => 'Social'];
const HO1_BACK_REASONS = ['needs' => 'He needs to do it', 'notmine' => 'Not my kind of job', 'noreach' => "Can't reach them", 'other' => 'Something else', 'added' => 'Added for you'];
// the tags that usually mean the office does it (Claude's pick when nobody said who)
const HO1_OFFICE_TAGS = ['call', 'email', 'social', 'paperwork'];

function ho1_off(){ return defined('PORTAL_HO1_OFF') && PORTAL_HO1_OFF; }

function ho1_clean_at($a){
  $a = trim((string)$a);
  if (preg_match('/^(\d{1,2}):(\d{2})$/', $a, $m) && (int)$m[1] < 24 && (int)$m[2] < 60) return sprintf('%02d:%02d', (int)$m[1], (int)$m[2]);
  return '';
}
function ho1_clean_tags($raw){
  $raw = is_array($raw) ? $raw : preg_split('/[\s,]+/', (string)$raw);
  $out = [];
  foreach ((array)$raw as $g){ $g = strtolower(trim((string)$g)); if (isset(HO1_TAGS[$g]) && !in_array($g, $out, true)) $out[] = $g; }
  return $out;
}
// "10:00" -> "10 am", "14:30" -> "2:30 pm"
function ho1_clock($at){ $t = $at !== '' ? strtotime('2000-01-01 ' . $at) : false; return $t ? (date('i', $t) === '00' ? date('g a', $t) : date('g:i a', $t)) : ''; }

// every owner login id, and the ids a to-do of the owner can carry ("" and "owner" are the passcode login's)
function ho1_owner_ids(){
  $ids = ['owner' => true];
  if (function_exists('users_all')) foreach ((array)users_all() as $u) if (($u['role'] ?? '') === 'owner') $ids[(string)($u['id'] ?? '')] = true;
  unset($ids['']);
  return $ids;
}
function ho1_is_owner_id($id){ $id = (string)$id; return $id !== '' && isset(ho1_owner_ids()[$id]); }
function ho1_actor_owner(){ $a = wt_actor(); return ($a['role'] ?? '') === 'owner'; }
function ho1_owner_first(){
  if (function_exists('users_all')) foreach ((array)users_all() as $u) if (($u['role'] ?? '') === 'owner' && !empty($u['active'])){ $f = trim(explode(' ', trim((string)($u['name'] ?? '')))[0]); if ($f !== '') return $f; }
  return 'Winston';
}
// the owner's own login id when there is one (named login), else "owner"
function ho1_owner_main_id(){
  if (function_exists('users_all')) foreach ((array)users_all() as $u) if (($u['role'] ?? '') === 'owner' && !empty($u['active'])) return (string)$u['id'];
  return 'owner';
}
function ho1_first_of($id){
  $id = (string)$id; if ($id === '') return '';
  if ($id === 'owner') return ho1_owner_first();
  $p = function_exists('wt_person') ? wt_person($id) : null;
  return $p ? (string)$p['first'] : '';
}

// ---------------------------------------------------------------- the to-do record (todos_lib.php calls these)
const HO1_KEYS = ['at', 'tags', 'handout', 'sug_who', 'given_by', 'given_ts', 'back', 'next_id'];
function ho1_norm(array $t){
  if (ho1_off()){ $o = []; foreach (HO1_KEYS as $k) if (array_key_exists($k, $t)) $o[$k] = $t[$k]; return $o; }   // switched off: kept as stored, never dropped
  $b = is_array($t['back'] ?? null) ? $t['back'] : null;
  return [
    'at'       => ho1_clean_at($t['at'] ?? ''),
    'tags'     => ho1_clean_tags($t['tags'] ?? []),
    'handout'  => !empty($t['handout']),
    'sug_who'  => (string)($t['sug_who'] ?? ''),
    'given_by' => (string)($t['given_by'] ?? ''),
    'given_ts' => (int)($t['given_ts'] ?? 0),
    'back'     => $b ? ['by' => (string)($b['by'] ?? ''), 'by_id' => (string)($b['by_id'] ?? ''), 'ts' => (int)($b['ts'] ?? 0), 'reason' => (string)($b['reason'] ?? 'other'), 'note' => (string)($b['note'] ?? '')] : null,
    'next_id'  => (string)($t['next_id'] ?? ''),   // a repeating to-do: the copy its last "done" made (Undo takes it away)
  ];
}
// form or API input: at, tags, and (owner only) handout = 1 puts it back in To hand out, 0 takes it out
function ho1_from_input(array $in, array $t){
  if (ho1_off()) return $t;
  if (array_key_exists('at', $in)) $t['at'] = ho1_clean_at($in['at']);
  if (array_key_exists('tags', $in)) $t['tags'] = ho1_clean_tags($in['tags']);
  if (array_key_exists('handout', $in) && ho1_actor_owner()){
    $on = in_array((string)$in['handout'], ['1', 'true', 'on', 'yes'], true);
    $t['handout'] = $on;
    if ($on){ if ((string)($t['who'] ?? '') !== '') $t['sug_who'] = (string)$t['who']; $t['who'] = ''; $t['who_name'] = ''; $t['top'] = false; $t['given_by'] = ''; $t['given_ts'] = 0; }
  }
  $atIn = array_key_exists('at', $in) && trim((string)$in['at']) !== '';
  if (array_key_exists('due', $in) && (string)($t['due'] ?? '') === '' && !$atIn) $t['at'] = '';   // "No date" on purpose: no time either
  elseif ((string)($t['at'] ?? '') !== '' && (string)($t['due'] ?? '') === '') $t['due'] = date('Y-m-d');   // a time that arrives without a day: today
  return $t;
}
// the id a change is recorded under: Claude (the API) acts for the owner
function ho1_actor_id(array $a){ return (string)$a['id'] === 'api' ? ho1_owner_main_id() : (string)$a['id']; }
// a new to-do: what Claude adds, and what an office login adds for the owner, waits in To hand out
function ho1_on_add(array $t, array $a, array $in = []){
  if (ho1_off() || !empty($t['done']) || (string)($t['wait'] ?? '') !== '') return $t;
  if (!empty($in['ho1_direct'])) return $t;   // a booked site visit from a call outcome goes straight on the owner's Today (TD1's promise)
  $kind = (string)($t['src']['kind'] ?? '');
  $who = (string)($t['who'] ?? '');
  if (array_key_exists('handout', $in) && ($a['role'] ?? '') === 'owner' && $kind !== 'api') return $t;   // the owner said himself
  if ($kind === 'api'){
    $t['sug_who'] = $who !== '' ? $who : wt_clean((string)($in['who'] ?? ''), 60);   // Claude may name the person ("Celine")
    $t['who'] = ''; $t['who_name'] = ''; $t['handout'] = true; $t['top'] = false;
    return $t;
  }
  if (($a['role'] ?? '') !== 'owner' && ($who === '' || ho1_is_owner_id($who))){   // an office login adding one for the owner, or for nobody
    $t['sug_who'] = $who !== '' ? $who : ho1_owner_main_id(); $t['who'] = ''; $t['who_name'] = ''; $t['handout'] = true; $t['top'] = false;
    $t['back'] = ['by' => (string)$a['first'], 'by_id' => (string)$a['id'], 'ts' => time(), 'reason' => 'added', 'note' => ''];
    return $t;
  }
  if ($who !== '' && $who !== (string)$a['id'] && !(($a['role'] ?? '') === 'owner' && ho1_is_owner_id($who))){ $t['given_by'] = ho1_actor_id($a); $t['given_ts'] = time(); }
  return $t;
}
// a changed to-do: who it is for changed
function ho1_on_update(array $before, array $n){
  if (ho1_off()) return $n;
  $a = wt_actor();
  $office = ($a['role'] ?? '') !== 'owner';
  // the office login's Today shows titles with the amounts taken out: saving that back must never cut them from the real title
  if ($office && (string)$n['title'] !== (string)$before['title']){
    if (!function_exists('td2_scrub') && is_file(__DIR__ . '/today2_lib.php')) require_once __DIR__ . '/today2_lib.php';
    if (function_exists('td2_scrub') && (string)$n['title'] === td2_scrub((string)$before['title'])) $n['title'] = (string)$before['title'];
  }
  // what the owner gave stays "given by the owner" whatever an office login does with it (so it can never be deleted by them)
  $keepGiver = $office && ho1_is_owner_id((string)($before['given_by'] ?? ''));
  $was = (string)($before['who'] ?? ''); $now = (string)($n['who'] ?? '');
  if ($now === $was) return $n;
  if ($now === '' && ($a['role'] ?? '') !== 'owner' && (string)($n['wait'] ?? '') === ''){
    // an office login taking their name off it (the job page's "nobody"): it goes to the owner's To hand out, not into thin air
    $n['sug_who'] = ho1_owner_main_id(); $n['handout'] = true; $n['top'] = false;
    if (!$keepGiver){ $n['given_by'] = ''; $n['given_ts'] = 0; }
    $n['back'] = ['by' => (string)$a['first'], 'by_id' => (string)$a['id'], 'ts' => time(), 'reason' => 'needs', 'note' => ''];
    return $n;
  }
  if ($now === '') return $n;
  if (($a['role'] ?? '') !== 'owner' && ho1_is_owner_id($now)){
    // an office login giving it to the owner: it waits in his To hand out, marked as from them
    $n['sug_who'] = $now; $n['who'] = ''; $n['who_name'] = ''; $n['handout'] = true; $n['top'] = false;
    $n['back'] = ['by' => (string)$a['first'], 'by_id' => (string)$a['id'], 'ts' => time(), 'reason' => 'needs', 'note' => ''];
    return $n;
  }
  $wasTray = !empty($before['handout']);
  $n['handout'] = false; $n['back'] = null;
  if ($keepGiver) return $n;
  if ($office && $wasTray){ $n['given_by'] = ho1_owner_main_id(); $n['given_ts'] = time(); return $n; }   // taken from the owner's tray: still his to delete
  $self = $now === (string)$a['id'] || (!$office && ho1_is_owner_id($now));   // the owner taking it himself
  $n['given_by'] = $self ? '' : ho1_actor_id($a); $n['given_ts'] = $self ? 0 : time();
  return $n;
}
// may this login delete this to-do? The owner always; an office login not what the owner gave them (they send it back)
function ho1_delete_refusal($t){
  if (ho1_off() || !is_array($t) || ho1_actor_owner()) return '';
  $boss = ho1_owner_first();
  if (!empty($t['handout'])) return 'This one waits in ' . $boss . "'s To hand out. Only he can delete it.";
  $gb = (string)($t['given_by'] ?? '');
  if ($gb !== '' && ho1_is_owner_id($gb)) return $boss . ' gave you this one. Send it back instead of deleting it.';
  return '';
}
function ho1_may_delete($t){ return ho1_delete_refusal($t) === ''; }
// ticking a tray item done or not is the owner's (the office never sees the tray)
function ho1_tick_refusal($t){
  if (ho1_off() || !is_array($t) || ho1_actor_owner() || empty($t['handout'])) return '';
  return 'This one waits in ' . ho1_owner_first() . "'s To hand out.";
}
// a change from an office Today: a title with an amount the office cannot see is the owner's to reword
function ho1_update_refusal($t, array $in, $from = ''){
  if (ho1_off() || !is_array($t) || ho1_actor_owner() || $from !== 'today' || !array_key_exists('title', $in)) return '';
  $real = (string)($t['title'] ?? ''); $new = trim((string)$in['title']);
  if ($new === '' || $new === $real) return '';
  if (!function_exists('td2_scrub') && is_file(__DIR__ . '/today2_lib.php')) require_once __DIR__ . '/today2_lib.php';
  if (!function_exists('td2_scrub')) return '';
  $seen = td2_scrub($real);
  if ($seen !== $real && $new !== $seen) return 'This title has an amount you cannot see here. Ask ' . ho1_owner_first() . ' to change the words, or add a note.';
  return '';
}
// Undo of "done" on a repeating to-do: the next copy that "done" made goes again, if nobody has touched it (todos_lib.php)
function ho1_undo_next(array $list, $i){
  if (ho1_off() || !isset($list[$i])) return $list;
  $nid = (string)($list[$i]['next_id'] ?? ''); if ($nid === '') return $list;
  foreach ($list as $j => $x){
    if ((string)($x['id'] ?? '') !== $nid) continue;
    // untouched: not done, and not changed since it was made (a note, a new day or a new name all move updated_ts).
    // Its notes are the original's, carried over when it was made, so they say nothing about it being touched.
    if (empty($x['done']) && (int)($x['updated_ts'] ?? 0) <= (int)($x['created_ts'] ?? 0) + 2) unset($list[$j]);
    break;
  }
  $list[$i]['next_id'] = '';
  return array_values($list);
}

// Give Claude's picks: many at once, one summary email per person instead of one each
function ho1_handout_batch(array $list){
  if (ho1_off() || !ho1_actor_owner()) return [null, 'Only the owner hands out.'];
  $a = wt_actor(); $done = []; $per = [];
  $GLOBALS['HO1_QUIET'] = true;
  try {
    $ids = ['owner' => true]; foreach (wt_people() as $p) $ids[(string)$p['id']] = true;
    foreach (array_slice($list, 0, 200) as $x){
      if (!is_array($x)) continue;
      foreach (['who', 'tid', 'sid', 'key'] as $f) if (isset($x[$f]) && !is_string($x[$f])) continue 2;   // plain words only
      $who = (string)($x['who'] ?? ''); if ($who === '' || !isset($ids[$who])) continue;   // a real login (a stale page never lands one on nobody)
      if (($x['sid'] ?? '') !== ''){ [$t, $err] = todo_suggestion_accept((string)$x['sid'], ['who' => $who]); }
      elseif (($x['tid'] ?? '') !== ''){ $cur = todo_get((string)$x['tid']); if (!$cur || empty($cur['handout'])) continue; [$t, $err] = todo_update((string)$x['tid'], ['who' => $who, 'handout' => '0']); }
      else continue;
      if (!$t || empty($t['id'])) continue;
      $done[] = ['key' => (string)($x['key'] ?? ''), 'tid' => (string)$t['id'], 'who' => (string)$t['who']];
      if ((string)$t['who'] !== '' && (string)$t['who'] !== (string)$a['id'] && !ho1_is_owner_id((string)$t['who'])) $per[(string)$t['who']][] = $t;
    }
  } finally { unset($GLOBALS['HO1_QUIET']); }
  foreach ($per as $pid => $ts){
    $p = wt_person($pid); if (!$p || $p['email'] === '' || !filter_var($p['email'], FILTER_VALIDATE_EMAIL) || !function_exists('portal_notify')) continue;
    $base = defined('PORTAL_BASE_URL') ? rtrim(PORTAL_BASE_URL, '/') : '';
    $rows = []; $lines = [];
    foreach (array_slice($ts, 0, 20) as $i => $t){ $js = wt_job_summary($t['job']); $w = $t['title'] . ($t['job'] !== '' ? ' (' . $js['name'] . ')' : '') . ($t['due'] !== '' ? ', ' . date('D M j', strtotime($t['due'])) . ($t['at'] !== '' ? ' ' . ho1_clock($t['at']) : '') : ''); $rows['To-do ' . ($i + 1)] = $w; $lines[] = '- ' . $w; }
    $n = count($ts);
    try { portal_notify($a['first'] . ' gave you ' . $n . ' to-do' . ($n === 1 ? '' : 's'), $a['name'] . ' put ' . $n . ' to-do' . ($n === 1 ? '' : 's') . " on your list.\n\n" . implode("\n", $lines) . "\n\nOpen Today: " . $base . '/today.php',
      ['to' => $p['email'], 'heading' => 'WallabyPortal', 'sub' => $n . ' to-do' . ($n === 1 ? '' : 's') . ' on your list', 'rows' => $rows + ['From' => $a['name']], 'cta' => [$base . '/today.php', 'Open Today']]); } catch (Throwable $e){}
  }
  return [$done, ''];
}
// an office login sends one of their to-dos back to the owner, with a reason
function ho1_send_back($id, $reason, $note){
  $a = wt_actor(); $id = (string)$id; $hit = null; $err = '';
  $reason = isset(HO1_BACK_REASONS[$reason]) && $reason !== 'added' ? $reason : 'other';
  $note = wt_clean($note, 600);
  $boss = ho1_owner_first();
  $ok = wt_mutate(wt_file(), function($list) use ($id, $a, $reason, $note, $boss, &$hit, &$err){
    foreach ($list as $i => $t){
      if (($t['id'] ?? '') !== $id) continue;
      $t = wt_norm($t);
      if ($t['done']){ $err = 'That one is already done.'; return false; }
      if ($t['who'] !== (string)$a['id']){ $err = 'Only the person it is for can send it back.'; return false; }
      $t['sug_who'] = ($t['given_by'] !== '' && ho1_is_owner_id($t['given_by'])) ? $t['given_by'] : ho1_owner_main_id();
      $t['who'] = ''; $t['who_name'] = ''; $t['handout'] = true; $t['top'] = false;
      $t['back'] = ['by' => (string)$a['first'], 'by_id' => (string)$a['id'], 'ts' => time(), 'reason' => $reason, 'note' => $note];
      $words = 'Sent back to ' . $boss . ': ' . HO1_BACK_REASONS[$reason] . ($note !== '' ? '. ' . $note : '');
      $ns = (array)$t['notes']; $ns[] = ['id' => wt_id('n'), 'ts' => time(), 'who' => (string)$a['name'], 'text' => $words];
      $t['notes'] = array_values($ns); $t['note'] = $words; $t['updated_ts'] = time();
      $list[$i] = $t; $hit = $t;
      return $list;
    }
    $err = 'That to-do is not there any more.';
    return false;
  });
  if (!$ok || !$hit) return [null, $err !== '' ? $err : 'Could not save. Try again.'];
  $line = 'Sent back to ' . $boss . ': ' . $hit['title'] . ' (' . HO1_BACK_REASONS[$reason] . ')';
  if ($hit['job'] !== '') wt_log($hit['job'], $line);
  elseif ($hit['lead'] !== '') wt_lead_log($hit['lead'], 'todo', $line);
  return [$hit, ''];
}

// ---------------------------------------------------------------- Today (today2_lib.php calls these)
// a to-do with a time today moves up when its time comes, and waits behind the untimed ones until then
function ho1_time_score(array $t){
  if (ho1_off()) return 0;
  $at = (string)($t['at'] ?? ''); $due = (string)($t['due'] ?? '');
  if ($at === '' || $due !== date('Y-m-d')) return 0;
  $mins = (int)round(((strtotime($due . ' ' . $at) ?: time()) - time()) / 60);
  return $mins <= 30 ? 40 : -15;
}
// the office login's tiles follow the tags (Social, Paperwork, Follow-ups for a call)
function ho1_tile(array $t, $owner, $tile, $icon, $kind){
  if (ho1_off() || $owner || (string)($t['wait'] ?? '') !== '') return [$tile, $icon, $kind];
  $tags = (array)($t['tags'] ?? []);
  if (in_array('social', $tags, true)) return ['social', 'camera', $kind];
  if (in_array('paperwork', $tags, true)) return ['paper', 'shield', 'paper'];
  if (in_array('call', $tags, true) && $tile === 'todos') return ['follow', 'phone', $kind];
  return [$tile, $icon, $kind];
}
// who Claude would give it to: the sender's pick, else the office for calls, emails, social and paperwork, else the owner
function ho1_suggest(array $t, array $people, $ownerId){
  $office = null; foreach ($people as $p) if ($p['role'] === 'staff'){ $office = $p; break; }
  if (!$office) foreach ($people as $p) if ($p['role'] === 'sales'){ $office = $p; break; }
  $s = (string)($t['sug_who'] ?? ($t['who'] ?? ''));
  if ($s !== ''){
    if (ho1_is_owner_id($s)) return $ownerId;
    foreach ($people as $p) if ($p['id'] === $s || strcasecmp($p['first'], $s) === 0 || strcasecmp($p['name'], $s) === 0) return $p['id'];
  }
  if (!$office) return $ownerId;
  if (array_intersect(HO1_OFFICE_TAGS, (array)($t['tags'] ?? []))) return $office['id'];
  if (preg_match('/^(call|text|email|e-mail|send|post|chase|book|follow up|remind|ask)\b/i', trim((string)($t['title'] ?? '')))) return $office['id'];
  return $ownerId;
}
function ho1_when($ts){ return $ts ? date('D M j, g:i a', (int)$ts) : ''; }
// what the screen needs to show and change one to-do
function ho1_item(array $t, $viewerId, $viewerOwner){
  $notes = array_slice((array)($t['notes'] ?? []), -6);
  $gb = (string)($t['given_by'] ?? '');
  $b = is_array($t['back'] ?? null) ? $t['back'] : null;
  $who = (string)($t['who'] ?? '');
  return [
    'tid' => (string)$t['id'], 'title' => (string)$t['title'], 'job' => (string)($t['job'] ?? ''), 'lead' => (string)($t['lead'] ?? ''),
    'jobName' => (string)($t['job_name'] ?? ''), 'due' => (string)($t['due'] ?? ''), 'at' => (string)($t['at'] ?? ''), 'tags' => array_values((array)($t['tags'] ?? [])),
    'who' => $who, 'whoFirst' => $who !== '' ? ho1_first_of($who) : '', 'repeat' => (string)($t['repeat'] ?? ''), 'wait' => (string)($t['wait'] ?? ''), 'top' => !empty($t['top']),
    'notes' => array_map(fn($n) => ['who' => trim(explode(' ', (string)$n['who'])[0]), 'when' => ho1_when($n['ts']), 'text' => mb_substr((string)$n['text'], 0, 600)], $notes),
    'nNotes' => count((array)($t['notes'] ?? [])), 'moreNotes' => count((array)($t['notes'] ?? [])) > 6 || array_reduce((array)($t['notes'] ?? []), fn($c, $n) => $c || mb_strlen((string)$n['text']) > 600, false),
    'given' => $gb !== '' ? ho1_first_of($gb) : '', 'givenWhen' => ho1_when($t['given_ts'] ?? 0), 'fromBoss' => $gb !== '' && ho1_is_owner_id($gb),
    'back' => $b ? ['by' => (string)$b['by'], 'reason' => (string)(HO1_BACK_REASONS[$b['reason']] ?? ''), 'code' => (string)$b['reason'], 'note' => (string)$b['note'], 'when' => ho1_when($b['ts'])] : null,
    'src' => (string)($t['src']['label'] ?? ''), 'made' => trim((string)($t['created_by'] ?? '') . ($t['created_ts'] ? ', ' . ho1_when($t['created_ts']) : '')),
    'canDelete' => $viewerOwner || !($gb !== '' && ho1_is_owner_id($gb)),
    'canSendBack' => !$viewerOwner && $who !== '' && $who === (string)$viewerId,
    'titleLocked' => !$viewerOwner && function_exists('td2_scrub') && td2_scrub((string)$t['title']) !== (string)$t['title'],   // an amount the office cannot see: the owner rewords it
  ];
}
// "Fri 10 am", "Today 2 pm", "Tomorrow 9 am"
function ho1_when_chip($due, $at){
  $d = $due !== '' ? (int)round((strtotime($due) - strtotime('today')) / 86400) : null;
  $day = $d === null ? '' : ($d === 0 ? 'Today' : ($d === 1 ? 'Tomorrow' : date($d > 1 && $d < 7 ? 'D' : 'D M j', strtotime($due))));
  return trim($day . ' ' . ho1_clock($at));
}

// today2_lib.php hands over the finished Today model; this adds what the hand-out tray and the to-do sheet need
function ho1_model(array $model, $viewer, $for, $owner){
  if (ho1_off() || !function_exists('todos_all')) return $model;
  $viewerOwner = function_exists('td2_is_owner') ? td2_is_owner($viewer) : (($viewer['role'] ?? '') === 'owner');
  $viewerId = function_exists('td2_uid') ? td2_uid($viewer) : (string)($viewer['id'] ?? 'owner');
  if ($viewerOwner && !empty($viewer['passcode'])) $viewerId = 'owner';
  $forId = function_exists('td2_uid') ? td2_uid($for) : $viewerId;
  $viewing = $forId !== $viewerId;
  $all = []; foreach (todos_all() as $t) $all[$t['id']] = $t;
  $people = function_exists('wt_people') ? wt_people() : [];
  $ownerId = $viewerOwner ? (($viewerId === 'owner' || $viewerId === '') ? ho1_owner_main_id() : $viewerId) : ho1_owner_main_id();
  $boss = ho1_owner_first();
  $canSee = function($t){ return function_exists('wt_todo_mine') ? wt_todo_mine($t) : true; };

  // every to-do on the page gets what the sheet and the menu need
  foreach ($model['items'] as &$it){
    $id = (string)($it['id'] ?? '');
    if (!preg_match('/^o?todo:(.+)$/', $id, $m)) continue;
    $t = $all[$m[1]] ?? null;
    if (!$t || !$canSee($t)) continue;
    $t = function_exists('wt_decorate') ? wt_decorate($t) : $t;
    $it['ho'] = ho1_item($t, $viewerId, $viewerOwner);
    if ($viewerOwner && !$owner) $GLOBALS['HO1_RAW'][$id] = ['title' => $it['ho']['title'], 'notes' => $it['ho']['notes']];   // put back after TD1's scrub (ho1_model_after)
    if ($t['at'] !== '' && $t['due'] !== '' && empty($it['late'])) $it['chip'] = ['text' => ho1_when_chip($t['due'], $t['at']), 'cls' => $t['due'] === date('Y-m-d') ? 'soon' : 'date'];
    if (!$viewerOwner && $it['ho']['fromBoss'] && $it['ho']['notes']){
      $last = end($it['ho']['notes']); if ($last && $last['who'] !== '' && strcasecmp($last['who'], $boss) === 0) $it['why'] = $boss . ': ' . $last['text'];
    }
  }
  unset($it);

  // the tray: what waits for the owner to hand out (his own Today only)
  $tray = [];
  if ($viewerOwner && !$viewing){
    foreach ($all as $t){
      if (empty($t['handout']) || !empty($t['done']) || !$canSee($t)) continue;
      $t = function_exists('wt_decorate') ? wt_decorate($t) : $t;
      $tray[] = ['key' => 't:' . $t['id'], 'kind' => 'todo', 'tid' => $t['id'], 'title' => $t['title'], 'job' => (string)($t['job_name'] ?? ''), 'slug' => $t['job'],
        'due' => $t['due'], 'at' => $t['at'], 'when' => ho1_when_chip($t['due'], $t['at']), 'late' => $t['due'] !== '' && $t['due'] < date('Y-m-d'), 'tags' => $t['tags'],
        'src' => (string)($t['src']['label'] ?? ''), 'suggest' => ho1_suggest($t, $people, $ownerId), 'back' => ho1_item($t, $viewerId, true)['back'], 'ts' => (int)(($t['back']['ts'] ?? 0) ?: $t['created_ts']),
        'ho' => ho1_item($t, $viewerId, true)];
    }
    if (function_exists('todo_suggestions_visible')) foreach (todo_suggestions_visible() as $s){
      if (($s['kind'] ?? 'todo') === 'cost' || ($s['id'] ?? '') === '') continue;
      $s2 = ['title' => $s['title'], 'sug_who' => $s['who'], 'tags' => []];
      $tray[] = ['key' => 's:' . $s['id'], 'kind' => 'sug', 'sid' => $s['id'], 'title' => $s['title'], 'job' => (string)($s['job_name'] ?? ''), 'slug' => $s['job'],
        'due' => $s['due'], 'at' => '', 'when' => ho1_when_chip($s['due'], ''), 'late' => false, 'tags' => [], 'src' => trim('From ' . ($s['src'] ?: 'Claude') . ($s['when'] !== '' ? ', ' . $s['when'] : '')),
        'why' => (string)($s['why'] ?? ''), 'suggest' => ho1_suggest($s2, $people, $ownerId), 'back' => null, 'ts' => (int)$s['ts']];
    }
    // sent back first, then the newest
    usort($tray, fn($a, $b) => ((int)!empty($b['back']) <=> (int)!empty($a['back'])) ?: ($b['ts'] <=> $a['ts']));
    // the morning brief's suggestions now sit in the tray; their tile would only repeat them
    if ($tray || function_exists('todo_suggestions_visible')){
      $model['tiles'] = array_values(array_filter((array)($model['tiles'] ?? []), fn($x) => ($x['key'] ?? '') !== 'claude'));
      $model['clear'] = array_values(array_filter((array)($model['clear'] ?? []), fn($x) => ($x['key'] ?? '') !== 'claude'));
    }
  }

  $pp = [];
  $rank = ['owner' => 0, 'staff' => 1, 'sales' => 2];
  usort($people, fn($x, $y) => ($rank[$x['role']] ?? 3) <=> ($rank[$y['role']] ?? 3));   // the office (staff) before sales
  foreach ($people as $p) $pp[] = ['id' => $p['id'], 'first' => $p['first'] !== '' ? $p['first'] : $p['name'], 'role' => $p['role'], 'me' => $p['id'] === $viewerId || ($viewerOwner && $p['id'] === $ownerId)];
  if (!array_filter($pp, fn($p) => $p['role'] === 'owner')) array_unshift($pp, ['id' => 'owner', 'first' => $boss, 'role' => 'owner', 'me' => $viewerOwner]);   // only the passcode login: "Me" still works
  $nextMon = date('Y-m-d', strtotime('next monday'));
  $model['ho1'] = [
    'v' => HO1_VERSION, 'tray' => $tray, 'people' => $pp, 'ownerId' => $ownerId, 'boss' => $boss, 'viewerOwner' => $viewerOwner, 'viewing' => $viewing,
    'forId' => $forId, 'forFirst' => (string)($model['me']['first'] ?? ''),
    'tags' => array_map(fn($k, $v) => ['key' => $k, 'name' => $v], array_keys(HO1_TAGS), HO1_TAGS),
    'reasons' => array_map(fn($k, $v) => ['key' => $k, 'name' => $v], array_keys(array_diff_key(HO1_BACK_REASONS, ['added' => 1])), array_diff_key(HO1_BACK_REASONS, ['added' => 1])),
    'repeat' => defined('WT_REPEAT') ? array_map(fn($k, $v) => ['key' => $k, 'name' => $v], array_keys(WT_REPEAT), WT_REPEAT) : [],
    'days' => ['today' => date('Y-m-d'), 'tomorrow' => date('Y-m-d', strtotime('tomorrow')), 'nextMon' => $nextMon, 'nextMonLabel' => date('D M j', strtotime($nextMon))],
    'now' => date('H:i'),
  ];
  return $model;
}
// after TD1's scrub: the owner looking at an office login's Today edits the real words in the sheet (the rows stay as she sees them)
function ho1_model_after(array $model, $viewer, $for, $owner){
  if (ho1_off() || $owner || empty($GLOBALS['HO1_RAW'])) return $model;
  foreach ($model['items'] as &$it){ $id = (string)($it['id'] ?? ''); if (isset($GLOBALS['HO1_RAW'][$id], $it['ho'])){ $it['ho']['title'] = $GLOBALS['HO1_RAW'][$id]['title']; $it['ho']['notes'] = $GLOBALS['HO1_RAW'][$id]['notes']; } }
  unset($it);
  $GLOBALS['HO1_RAW'] = [];
  return $model;
}
