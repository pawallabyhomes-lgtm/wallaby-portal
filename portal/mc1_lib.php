<?php
/* mc1_lib.php (pack MC1, 4 Dec 2026; MC1.1 5 Dec; MC1.2 8 Dec) - any number of clients on a job, a "who gets this" picker, and the crew site card
   on its own page.

   Winston, 4 Dec 2026: some jobs have three or more owners (two people on the deed plus a family member who runs the
   project). Every one needs the portal and must be able to sign. Not every client wants every message. And the Job
   details page has a box his assistant's browser reads as a password box, so it stops there.
   He picked Option B on the canvas https://claude.ai/artifact/KWfv7XTgt9aowp8erNERix (one list, one row open) and
   said yes to the three suggestions: an unticked client still sees the message on the shared client page; "Urgent:
   text it now" reaches ticked clients only ("No texts" always wins); automatic emails and texts go only to the
   clients set to "Gets messages".

   THE DATA. job.json gains `clients`: [{id, name, legal, email, phone, role, msgs}, ...].
     id     c1, c2, c3 ... never reused (`clients_seq` keeps the highest one). Today's Client 1 is c1 and Client 2 is
            c2, so links already sent with &me=c1 / &me=c2 keep working.
     role   owner (Owner on deed) or contact (Contact only). msgs: true = "Gets messages by default".
     The first one in the list is Client 1, the main contact.
   On every save the old keys are written too, as a copy: Client 1 into client / client_email / client_phone and
   Client 2 into client2 / client2_email / client2_phone. Odoo, QuickBooks, the CRM and every old reader keep working,
   and with MC1 off TC1 shows Client 1 and Client 2 exactly as before. A job that has no list yet (an old job, or one
   made by Odoo or a web lead) gets one built from the old keys when it is read.

   WHERE IT IS ON. data/mc1.json {"mode": "off" | "test" | "on"}. No file = off: every page exactly as before MC1.
     test  only jobs whose name starts with "TEST" (the dummy job Winston makes) use MC1; every real job runs as today.
     on    every job (install step 2, after the job files are backed up and each job's list is written).
   Off switch for the whole pack: define('PORTAL_MC1_OFF', true); in config.php (TC1 takes over again, nothing lost).

   MC1.1 (Winston, 4 Dec 11:12 pm, after trying the TEST job): Job details saves by itself as each field is left (no
   Save button to find at the foot of the page), and "Gets messages" is one switch for both email and text: the text
   lists and the client's text card follow it, and waiting texts go when it is switched off.

   MC1.2 (Winston, 8 Dec, Option B on the same canvas): the conversation box. Under each message you sent, a short
   "You · 11:52 am · Sent to 2" that opens one row per client (opened or not yet, texted or when the text goes); a
   "Today" line between days; "Sent to Nathan and Rachel." after a send, never email addresses. Opens are kept per
   client (data/<job>/mc1-opens.json, by each message's own id `mid`, stamped in msgs.php when that client opens
   Messages; outside job.json, so no office save can undo it), so the "opened" email names
   who opened it and each client's own "new message" count on their page is right.

   Hooks: tc1_lib.php hands each of its functions to the mc1_ one when the job uses MC1, so every place TC1 reaches
   (sign-in, emails, contracts, Share, Updates, bids, the Jobs list, the client card, CT1 texts) works for any number
   of clients. The rest are anchored one-line hooks listed in FOR-WEB-DEVELOPER.md. */

if (PHP_SAPI !== 'cli' && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === basename(__FILE__)){ http_response_code(404); exit('Not found.'); }   // a library, never a page

if (!function_exists('mc1_on')) {

if (!defined('MC1_VERSION')) define('MC1_VERSION', 'MC1.2');
if (!defined('MC1_MAX')) define('MC1_MAX', 8);   // the most clients one job can hold

function mc1_on(){ return !(defined('PORTAL_MC1_OFF') && PORTAL_MC1_OFF) && function_exists('tc1_on') && tc1_on(); }
function mc1_e($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function mc1_norm($e){ return strtolower(trim((string)$e)); }
function mc1_valid($e){ $e = trim((string)$e); return $e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) !== false; }
function mc1_first($name){ $w = preg_split('/\s+/', trim((string)$name)); return (string)($w[0] ?? ''); }
function mc1_and(array $names){ $n = array_values(array_filter(array_map('strval', $names), fn($x) => trim($x) !== '')); if (count($n) < 2) return (string)($n[0] ?? ''); $last = array_pop($n); return implode(', ', $n) . ' and ' . $last; }

/* ------------------------------------------------------------------ where it is on */
function mc1_cfg_file(){ return DATA_DIR . '/mc1.json'; }
function mc1_mode(){
  if (isset($GLOBALS['MC1_MODE_FORCE'])) return (string)$GLOBALS['MC1_MODE_FORCE'];   // the installer's read-only check, on a copy
  static $m = null; if ($m !== null) return $m;
  $j = is_file(mc1_cfg_file()) ? json_decode((string)@file_get_contents(mc1_cfg_file()), true) : null;
  $m = (is_array($j) && in_array($j['mode'] ?? '', ['test', 'on'], true)) ? (string)$j['mode'] : 'off';
  return $m;
}
function mc1_is_test_job($job){ return is_array($job) && (bool)preg_match('/^\s*TEST\b/', (string)($job['name'] ?? '')); }
function mc1_on_job($job){
  if (!is_array($job) || !mc1_on()) return false;
  $m = mc1_mode();
  return $m === 'on' || ($m === 'test' && mc1_is_test_job($job));
}

/* ------------------------------------------------------------------ the list */
function mc1_one($c, $id){
  $c = is_array($c) ? $c : [];
  $s = fn($k, $max) => trim(mb_substr((string)(is_scalar($c[$k] ?? '') ? ($c[$k] ?? '') : ''), 0, $max));
  return ['id' => $id, 'name' => $s('name', 120), 'legal' => $s('legal', 160), 'email' => $s('email', 160), 'phone' => $s('phone', 40),
          'role' => (($c['role'] ?? 'owner') === 'contact') ? 'contact' : 'owner', 'msgs' => !array_key_exists('msgs', $c) || !empty($c['msgs'])];
}
function mc1_old2_has($job){ foreach (['client2', 'client2_email', 'client2_phone'] as $k) if (trim((string)($job[$k] ?? '')) !== '') return true; return false; }
// The job's clients, in order. The stored list, kept equal to the old keys for Client 1 and Client 2 (MC1 writes them on
// every save, so a difference means another screen changed them, and the old keys win); else built from the old keys.
function mc1_clients($job){
  if (!is_array($job)) return [];
  $list = []; $seen = [];
  foreach ((array)($job['clients'] ?? []) as $c){
    $id = (is_array($c) && is_scalar($c['id'] ?? '')) ? (string)($c['id'] ?? '') : '';
    if (!preg_match('/^c[1-9][0-9]{0,3}$/', $id) || isset($seen[$id])) continue;
    $seen[$id] = 1; $list[] = mc1_one($c, $id);
    if (count($list) >= 50) break;   // a list edited by hand past 8 is still read whole (only adding stops at 8)
  }
  $o1 = ['name' => trim((string)($job['client'] ?? '')), 'email' => trim((string)($job['client_email'] ?? '')), 'phone' => trim((string)($job['client_phone'] ?? ''))];
  $o2 = ['name' => trim((string)($job['client2'] ?? '')), 'email' => trim((string)($job['client2_email'] ?? '')), 'phone' => trim((string)($job['client2_phone'] ?? ''))];
  $has1 = implode('', $o1) !== ''; $has2 = mc1_old2_has($job);
  if (!$list){
    if ($has1 || $has2) $list[] = mc1_one($o1, 'c1');
    if ($has2) $list[] = mc1_one($o2, 'c2');
    return $list;
  }
  // Review 1, S1 / review 2, nit 1: another screen (TC1, while MC1 was off or in test mode) may have changed Client 1 or 2.
  // A changed name or email alone is the same person; a person moved from another place in the list (a swap) is found
  // by email and keeps their id, legal name, role and choice; anyone else is a new client (new id, nothing inherited).
  $seq = mc1_seq($job, $list); $used = [];
  $nm = fn($n) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string)$n)));
  $take = function($c, $o) use (&$used){ $used[$c['id']] = 1; foreach (['name', 'email', 'phone'] as $k) $c[$k] = $o[$k]; return $c; };
  $find = function($o, $k) use ($list, &$used, &$seq, $nm, $take){
    // first by email anywhere in the list, when the names agree too (the same person, or one moved from another
    // place); an email typed by mistake onto someone else never carries that person's id or legal name (review 3, S1)
    if (mc1_norm($o['email']) !== '') foreach ($list as $d) if (!isset($used[$d['id']]) && mc1_norm($d['email']) === mc1_norm($o['email']) && ($nm($d['name']) === $nm($o['name']) || $nm($d['name']) === '' || $nm($o['name']) === '')) return $take($d, $o);
    // then the one in this place, when it is plainly the same person (same email or name, or one side blank)
    $c = $list[$k] ?? null;
    if ($c !== null && !isset($used[$c['id']])){
      $same = mc1_norm($c['email']) === mc1_norm($o['email']) || $nm($c['name']) === $nm($o['name']) || ($c['email'] . $c['name']) === '' || ($o['email'] . $o['name']) === '';
      if ($same) return $take($c, $o);
    }
    $seq++; return mc1_one($o, 'c' . $seq);
  };
  $out = [$find($o1, 0)];
  if ($has2) $out[] = $find($o2, 1);
  foreach ($list as $i => $c){
    if (isset($used[$c['id']])) continue;
    if ($i === 1 && !$has2 && ($c['name'] . $c['email'] . $c['phone']) === ''){ $out[] = $c; continue; }   // a Client 2 with none of the three (review 1, B2) was not taken off
    if ($i <= 1) continue;   // replaced, or taken off on the TC1 screen
    $out[] = $c;
  }
  $list = $out;
  return $list;
}
function mc1_seq($job, $list = null){
  $n = (int)($job['clients_seq'] ?? 0);
  foreach (($list ?? (array)($job['clients'] ?? [])) as $c) if (is_array($c) && preg_match('/^c(\d+)$/', (string)($c['id'] ?? ''), $m)) $n = max($n, (int)$m[1]);
  return max($n, mc1_old2_has($job) ? 2 : 1);
}
// TC1's shape of a person, plus id, legal, role, msgs. 'ok' = an email the portal can use for this person (a second
// client with the same email as an earlier one is not a second inbox).
function mc1_people($job){
  $out = []; $seen = [];
  foreach (mc1_clients($job) as $i => $c){
    $ok = mc1_valid($c['email']) && !isset($seen[mc1_norm($c['email'])]);
    if ($ok) $seen[mc1_norm($c['email'])] = 1;
    $out[] = ['n' => $i + 1, 'id' => $c['id'], 'name' => $c['name'], 'legal' => $c['legal'], 'email' => $c['email'], 'ok' => $ok, 'phone' => $c['phone'],
              'first' => mc1_first($c['name']), 'role' => $c['role'], 'msgs' => $c['msgs']];
  }
  return $out;
}
function mc1_person($job, $id){ foreach (mc1_people($job) as $p) if ($p['id'] === (string)$id) return $p; return null; }
function mc1_person_by_email($job, $email){ $e = mc1_norm($email); if ($e === '') return null; foreach (mc1_people($job) as $p) if ($p['ok'] && mc1_norm($p['email']) === $e) return $p; return null; }
function mc1_is_client_email($job, $email){ return mc1_person_by_email($job, $email) !== null; }
function mc1_names($job, $first = false){ $n = []; foreach (mc1_people($job) as $p){ $v = $first ? $p['first'] : $p['name']; if ($v !== '') $n[] = $v; } return mc1_and($n); }
function mc1_two_signins($job){ return count(array_filter(mc1_people($job), fn($p) => $p['ok'])) >= 2; }

// Writes the list onto the job, and the old keys as a copy of Client 1 and Client 2.
function mc1_store(array &$job, array $list){
  $list = array_values($list);
  $job['clients'] = array_map(fn($c) => ['id' => $c['id'], 'name' => $c['name'], 'legal' => $c['legal'], 'email' => $c['email'], 'phone' => $c['phone'], 'role' => $c['role'], 'msgs' => (bool)$c['msgs']], $list);
  $job['clients_seq'] = mc1_seq($job, $list);
  $c1 = $list[0] ?? ['name' => '', 'email' => '', 'phone' => ''];
  $job['client'] = $c1['name']; $job['client_email'] = $c1['email']; $job['client_phone'] = $c1['phone'];
  if (isset($list[1])){ $job['client2'] = $list[1]['name']; $job['client2_email'] = $list[1]['email']; $job['client2_phone'] = $list[1]['phone']; }
  else unset($job['client2'], $job['client2_email'], $job['client2_phone']);
}

/* ------------------------------------------------------------------ who gets an email "to the client" right now */
// A form with the picker sets the people ticked, for this request and this job only. Nothing set = the clients with
// "Gets messages" (the automatic emails and texts: payments, quotes, reminders, new photos).
function mc1_pick_set($job, array $ids){ $GLOBALS['MC1_PICK'] = ['slug' => (string)($job['slug'] ?? ''), 'ids' => array_values(array_unique(array_map('strval', $ids)))]; }
function mc1_pick_clear(){ unset($GLOBALS['MC1_PICK']); }
function mc1_pick_for($job){ $p = $GLOBALS['MC1_PICK'] ?? null; return (is_array($p) && is_array($job) && $p['slug'] === (string)($job['slug'] ?? '')) ? $p['ids'] : null; }
// The picker's ticks from a posted form (only when the form carried the picker). Returns the ids, or null.
function mc1_pick_post($job, $post, $field = 'mc1_to'){
  if (!mc1_on_job($job) || empty($post['mc1_form'])) return null;
  $valid = array_column(mc1_people($job), 'id'); $ids = [];
  foreach ((array)($post[$field] ?? []) as $v) if (is_string($v) && in_array($v, $valid, true)) $ids[] = $v;
  mc1_pick_set($job, $ids);
  return $ids;
}
// The signers of an agreement or an approval, as the people to tell (texts, the "please sign" email).
function mc1_pick_signers($job, $signers){
  if (!mc1_on_job($job)) return;
  $ids = [];
  foreach ((array)$signers as $s){ $p = mc1_person_by_email($job, is_array($s) ? ($s['email'] ?? '') : ''); if ($p) $ids[] = $p['id']; }
  mc1_pick_set($job, $ids);
}
function mc1_recipients($job){
  $pick = mc1_pick_for($job); $out = [];
  foreach (mc1_people($job) as $p) if ($pick !== null ? in_array($p['id'], $pick, true) : $p['msgs']) $out[] = $p;
  return $out;
}
function mc1_emails($job){ $o = []; foreach (mc1_recipients($job) as $p) if ($p['ok']) $o[] = $p['email']; return $o; }
function mc1_emails_text($job){ return mc1_and(mc1_emails($job)); }
// A link to the client page, made personal for one client (&me=<id>): opened on a new device it emails that person
// their own sign-in link, never another client's.
function mc1_own_link($job, $s, $id){
  $k = (string)($job['clientkey'] ?? ''); if ($k === '' || !is_string($s) || $id === '') return $s;
  return preg_replace('/(\?k=' . preg_quote($k, '/') . ')(?![&\w])/', '$1&me=' . $id, $s) ?? $s;
}
function mc1_own_any($v, $job, $id){
  if (is_string($v)) return mc1_own_link($job, $v, $id);
  if (is_array($v)) foreach ($v as $k => $x) $v[$k] = mc1_own_any($x, $job, $id);
  return $v;
}
// Calls $send($person, $fix) for each recipient with a usable email. $fix turns Client 1's greeting into this person's
// and makes the client-page link their own. Returns how many sends said yes.
function mc1_each($job, callable $send){
  $all = mc1_people($job); $f1 = (string)($all[0]['first'] ?? ''); $n = 0;
  foreach (mc1_recipients($job) as $p){
    if (!$p['ok']) continue;
    $fix = function($v) use ($p, $f1, $job){ if ($p['n'] !== 1 && function_exists('tc1_swap_any')) $v = tc1_swap_any($v, $f1, $p['first']); return mc1_own_any($v, $job, $p['id']); };
    if ($send($p, $fix)) $n++;
  }
  return $n;
}
// lib.php portal_notify_client(), for a job on MC1: each recipient gets their own copy. false = nobody to email.
function mc1_notify_client($job, $subject, $plainText, $o){
  $any = false;
  mc1_each($job, function($p, $fix) use ($subject, $plainText, $o, &$any){
    $o2 = $fix($o); $o2['to'] = $p['email'];
    portal_notify($fix($subject), $fix($plainText), $o2);
    $any = true; return true;
  });
  return $any;
}

/* ------------------------------------------------------------------ CT1: who a text may go to */
function mc1_text_ok($job, $p){
  if (!mc1_on_job($job) || !is_array($p)) return true;
  $id = (string)($p['id'] ?? '');
  if ($id === ''){ foreach (mc1_people($job) as $q) if ((int)$q['n'] === (int)($p['n'] ?? 0)) $id = $q['id']; }
  $pick = mc1_pick_for($job);
  if ($pick !== null) return in_array($id, $pick, true);
  $q = mc1_person($job, $id);
  return $q ? (bool)$q['msgs'] : true;
}
// What one client gets from a message, in words, for the picker.
function mc1_gets_words($job, $p){
  $mail = !empty($p['ok']); $txt = 'none';
  if (function_exists('ct1_on') && ct1_on() && function_exists('ct1_state') && function_exists('ct1_people')){
    static $st = null; if ($st === null) $st = ct1_state();
    if (ct1_job_on($st, $job)){
      $cp = null; foreach (ct1_people($job) as $q) if ((int)$q['n'] === (int)$p['n']) $cp = $q;
      if (!$cp || $cp['phone'] === '') $txt = 'nophone';
      else {
        $c = ct1_job_cfg($st, (string)$job['slug'], $job); $n = (string)$p['n'];
        $txt = !empty($c['p'][$n]['stopped']) ? 'stopped' : ct1_pace($c, $n);
      }
    }
  }
  $t = ['now' => 'a text right away', 'day' => 'texts once a day at 5 pm (their choice)'];
  if ($mail) return isset($t[$txt]) ? 'Email, and ' . $t[$txt] : ('Email only' . ($txt === 'off' ? ' (they chose no texts)' : ($txt === 'stopped' ? ' (they replied STOP)' : ($txt === 'nophone' ? ' (no mobile number)' : ''))));
  return isset($t[$txt]) ? 'No email on file: ' . $t[$txt] . ' only' : 'No email or mobile on file';
}

/* ------------------------------------------------------------------ the picker */
function mc1_css(){
  static $done = false; if ($done) return ''; $done = true;
  return '<style>'
    . '.mc1-pick{border:1px solid #e0d8c8;border-radius:12px;overflow:hidden;background:#fff;margin:10px 0}'
    . '.mc1-ph{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:6px 14px;background:#fbf9f4;border-bottom:1px solid #e0d8c8}'
    . '.mc1-lb{font:500 12px/1.2 Jost,system-ui,sans-serif;letter-spacing:.1em;text-transform:uppercase;color:#6b6f64}'
    . '.mc1-all{min-height:44px;border:0;background:none;font:500 15px Jost,system-ui,sans-serif;color:#2c6437;text-decoration:underline;cursor:pointer;padding:0 4px}'
    . '.mc1-pr{display:flex;align-items:center;gap:12px;min-height:52px;padding:6px 14px;border-bottom:1px solid #eee7da;font-size:16px;cursor:pointer;margin:0;text-transform:none;letter-spacing:0;color:#23271f;font-weight:400}'
    . '.mc1-pr:last-child{border-bottom:0}.mc1-pr input{width:20px;height:20px;min-height:0;accent-color:#2c6437;flex:none;margin:0}'
    . '.mc1-pr .mc1-t{display:flex;flex-direction:column;min-width:0;line-height:1.3}.mc1-pr b{font-weight:500;color:#1b2a22}.mc1-pr small{color:#6b6f64;font-size:14px;margin-top:2px}'
    . '</style><script>document.addEventListener("click",function(e){var b=e.target.closest?e.target.closest("[data-mc1-all]"):null;if(!b)return;e.preventDefault();var w=b.closest("[data-mc1-pick]");if(w)[].forEach.call(w.querySelectorAll("input[type=checkbox]"),function(i){if(!i.disabled)i.checked=true;});});</script>';
}
// Should the picker show? On an MC1 job with two or more clients, or with one client who is set not to get messages.
function mc1_picker_wanted($job){
  if (!mc1_on_job($job)) return false;
  $p = mc1_people($job);
  return count($p) >= 2 || (count($p) === 1 && !$p[0]['msgs']);
}
// $ctx: msg (the conversation), note (the pinned note's email), update (Send an update)
function mc1_picker_html($job, $ctx = 'msg'){
  if (!mc1_picker_wanted($job)) return '';
  $head = ['msg' => 'Who gets this message', 'note' => 'Who gets the email about it'][$ctx] ?? 'Who gets this';
  $h = mc1_css() . '<div class="mc1-pick" data-mc1-pick><input type="hidden" name="mc1_form" value="1">'
     . '<div class="mc1-ph"><span class="mc1-lb">' . mc1_e($head) . '</span><button type="button" class="mc1-all" data-mc1-all>Tick everyone</button></div>';
  foreach (mc1_people($job) as $p){
    $h .= '<label class="mc1-pr"><input type="checkbox" name="mc1_to[]" value="' . mc1_e($p['id']) . '"' . ($p['msgs'] ? ' checked' : '') . '>'
        . '<span class="mc1-t"><b>' . mc1_e($p['name'] !== '' ? $p['name'] : 'Client ' . $p['n']) . '</b><small>' . mc1_e($p['msgs'] ? mc1_gets_words($job, $p) : 'Off by default. If ticked: ' . lcfirst(mc1_gets_words($job, $p))) . '</small></span></label>';
  }
  return $h . '</div>';
}

/* ------------------------------------------------------------------ the conversation: who each message went to */
// admin.php msg_reply, before the message is saved: the ticks become this request's recipients and are kept on it.
function mc1_msg_stamp($job, $msg, $post){
  if (!mc1_on_job($job) || !is_array($msg)) return $msg;
  $ids = mc1_pick_post($job, $post);
  if ($ids === null) $ids = array_column(array_filter(mc1_people($job), fn($p) => $p['msgs']), 'id');   // no picker on screen: the default
  $ids = array_values(array_unique(array_map('strval', $ids)));   // MC1.2: a repeated tick is one person
  mc1_pick_set($job, $ids);
  $msg['to'] = $ids; $names = [];
  $firsts = array_count_values(array_map(fn($p) => mb_strtolower($p['first']), mc1_people($job)));
  foreach (mc1_people($job) as $p) if (in_array($p['id'], $ids, true)) $names[] = ($p['first'] !== '' && ($firsts[mb_strtolower($p['first'])] ?? 0) < 2) ? $p['first'] : ($p['name'] !== '' ? $p['name'] : 'Client ' . $p['n']);   // two Nathans: full names
  $msg['to_names'] = $names;
  // MC1.2: who was emailed (ticked, with an email the portal can use), each one's full name (kept if they later come off
  // the job), and an empty "opened by" list that msgs.php fills in, one client at a time
  $msg['mail_ids'] = array_values(array_map(fn($p) => $p['id'], array_filter(mc1_people($job), fn($p) => $p['ok'] && in_array($p['id'], $ids, true))));
  $full = []; foreach (mc1_people($job) as $p) if (in_array($p['id'], $ids, true)) $full[$p['id']] = $p['name'] !== '' ? $p['name'] : 'Client ' . $p['n'];
  $msg['to_full'] = $full;
  $msg['on_ids'] = array_column(mc1_people($job), 'id');   // every client on the job when it was sent
  $msg['mid'] = bin2hex(random_bytes(6));   // its own id: who opened it and what its text did are kept against this, never its place in the list
  return $msg;
}
function mc1_msg_to_line($m){
  if (!is_array($m) || !isset($m['to']) || !is_array($m['to'])) return '';
  $n = array_values(array_filter(array_map('mc1_str', (array)($m['to_names'] ?? [])), fn($x) => $x !== ''));
  return $n ? '<b class="mc1-to" style="font-weight:500;color:#23271f">To ' . mc1_e(implode(', ', $n)) . '</b>' : '<b class="mc1-to" style="font-weight:500;color:#23271f">On their page only (nobody ticked)</b>';
}
// MC1.2: the green line after a send names people, never email addresses ("Sent to Nathan and Rachel.")
function mc1_reply_flash($job, $mailed){
  if (!mc1_on_job($job)) return '';
  $pick = mc1_pick_for($job);
  $ticked = array_values(array_filter(mc1_people($job), fn($p) => $pick !== null ? in_array($p['id'], $pick, true) : $p['msgs']));
  if (!$ticked) return 'Posted to their page. Nobody was ticked, so no email or text went.';
  $mailed = array_values(array_filter($ticked, fn($p) => $p['ok'])); $none = array_values(array_filter($ticked, fn($p) => !$p['ok']));
  $noneWords = $none ? mc1_and(mc1_short_names($job, $none)) . (count($none) === 1 ? ' has' : ' have') . ' no email on file' : '';
  if (!$mailed) return 'Posted to their page. ' . $noneWords . ', so no email went.';
  return 'Sent to ' . mc1_and(mc1_short_names($job, $mailed)) . '.' . ($noneWords !== '' ? ' ' . $noneWords . '.' : '');
}
// first names, or the full name where two clients on the job share a first name
function mc1_short_names($job, array $list){
  $firsts = array_count_values(array_map(fn($q) => mb_strtolower($q['first']), mc1_people($job))); $o = [];
  foreach ($list as $p) $o[] = ($p['first'] !== '' && ($firsts[mb_strtolower($p['first'])] ?? 0) < 2) ? $p['first'] : ($p['name'] !== '' ? $p['name'] : 'Client ' . $p['n']);
  return $o;
}

/* ------------------------------------------------------------------ MC1.2: the conversation box (Option B, 8 Dec) */
// Winston, 8 Dec, after trying the TEST job: the line under each message ("To ..., Emailed, not opened yet, Text
// waiting") was one long run-on, and the green line listed email addresses. He picked Option B on the canvas: a short
// "You · 11:52 am · Sent to 2" that opens a list with one row per client (opened or not, texted or when the text goes),
// a "Today" line between days, and "Sent to Nathan and Rachel." after a send. Opens are now kept per client, by each
// message's own id (mid), in data/<job>/mc1-opens.json, stamped when that client opens Messages on their page
// (msgs.php). That file has its own lock and no office screen writes it, so an office save made with an older copy of
// job.json (Send an update, Request approval, a reply) can never undo an "opened" (review rounds 10 and 11).

// the client signed in on this request, if they are one of this job's clients (never an office login)
function mc1_viewer($job){
  if (!mc1_on_job($job) || !function_exists('current_user')) return null;
  $u = current_user(); if (!$u || !empty($u['passcode'])) return null;
  if (function_exists('si_is_office') && si_is_office($u)) return null;
  return mc1_person_by_email($job, (string)($u['email'] ?? ''));
}
// Per-client opens: data/<job>/mc1-opens.json = {mid: {client id: when}}, read once per page, written under its own lock.
function mc1_opens_file($slug){ return DATA_DIR . '/' . $slug . '/mc1-opens.json'; }
function mc1_opens($slug, $set = null){
  static $c = []; $slug = (string)$slug;
  if ($set !== null){ $c[$slug] = $set; return $set; }
  if (!isset($c[$slug])){ $f = mc1_opens_file($slug); $j = ($slug !== '' && is_file($f)) ? json_decode((string)@file_get_contents($f), true) : null; $c[$slug] = is_array($j) ? $j : []; }
  return $c[$slug];
}
// stamps $cid on each of $mids that does not have it yet; returns how many were new (0 = nothing written)
function mc1_opens_add($slug, array $mids, $cid){
  $slug = (string)$slug; $cid = (string)$cid;
  if ($cid === '' || !$mids || !function_exists('valid_slug') || !valid_slug($slug) || !is_dir(DATA_DIR . '/' . $slug)) return 0;
  $lock = @fopen(DATA_DIR . '/' . $slug . '/.mc1opens.lock', 'c'); if (!$lock) return 0;
  flock($lock, LOCK_EX);
  try {
    $f = mc1_opens_file($slug); $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null; $d = is_array($d) ? $d : [];
    $stamp = date('M j, Y g:i A'); $n = 0;
    foreach ($mids as $mid){ $mid = mc1_str($mid); if ($mid === '' || (is_array($d[$mid] ?? null) && isset($d[$mid][$cid]))) continue; if (!is_array($d[$mid] ?? null)) $d[$mid] = []; $d[$mid][$cid] = $stamp; $n++; }
    if ($n && !portal_write_json($f, $d)) return 0;
    mc1_opens($slug, $d);
    return $n;
  } finally { flock($lock, LOCK_UN); fclose($lock); }
}
// msgs.php, the client opened their Messages: each message you sent since MC1.2 gets this client's own "opened" time.
// null = not an MC1 job, or the person is not one of its clients (the job-wide count runs alone, as before).
function mc1_seen_by($job){
  $v = mc1_viewer($job); if (!$v) return null;
  $mids = [];
  foreach ((array)($job['messages'] ?? []) as $m) if (is_array($m) && ($m['from'] ?? 'client') === 'owner' && mc1_str($m['mid'] ?? '') !== '') $mids[] = mc1_str($m['mid']);
  return ['n' => mc1_opens_add((string)($job['slug'] ?? ''), $mids, $v['id']), 'who' => $v['name'] !== '' ? $v['name'] : 'Your client'];
}
// msgs.php on an MC1 job: the client opened their Messages. This client's own "opened" goes in mc1-opens.json (above);
// then, under the job's lock on a fresh copy of job.json: the job-wide count (wmsg_mark_seen, as before) and the
// Activity line, one write (none if nothing changed). Without the lock (rare) it writes as msgs.php always did, still
// naming the client who opened it. null = not an MC1 job (msgs.php then runs as before). Returns ['job', 'n', 'who'].
function mc1_seen_locked(array $job){
  if (!mc1_on_job($job) || !function_exists('wmsg_mark_seen') || !function_exists('load_job') || !function_exists('save_job')) return null;
  $slug = (string)($job['slug'] ?? ''); if (!function_exists('valid_slug') || !valid_slug($slug)) return null;
  $s = mc1_seen_by($job);
  $apply = function(array $j) use ($s){
    $before = json_encode($j);
    $n0 = wmsg_mark_seen($j); $n = max((int)$n0, $s ? (int)$s['n'] : 0);
    $who = $s ? (string)$s['who'] : (trim((string)($j['client'] ?? '')) !== '' ? (string)$j['client'] : 'Your client');
    if ($n && function_exists('log_activity')) log_activity($j, 'view', $who . ' opened ' . ($n === 1 ? 'your message' : 'your messages'), $who);
    if (json_encode($j) !== $before) save_job($j);
    return ['job' => $j, 'n' => $n, 'who' => $who];
  };
  $lock = @fopen(DATA_DIR . '/' . $slug . '/.lock', 'c');
  if (!$lock) return $apply($job);
  flock($lock, LOCK_EX);
  try { $fresh = load_job($slug); return $apply(is_array($fresh) ? $fresh : $job); }
  finally { flock($lock, LOCK_UN); fclose($lock); }
}
// admin.php msg_reply on an MC1 job: "emailed" is written onto the message under the job's lock, on a fresh copy (the
// emails take seconds; a client's reply or anything else written meanwhile is kept). The message is found by its mid.
// false = not an MC1 job or no lock (admin.php then writes as before).
function mc1_record_locked(array &$job, $mailed, $to){
  if (!mc1_on_job($job) || !function_exists('wmsg_record') || !function_exists('load_job') || !function_exists('save_job')) return false;
  $slug = (string)($job['slug'] ?? ''); if (!function_exists('valid_slug') || !valid_slug($slug)) return false;
  $mine = $job['messages'][count((array)($job['messages'] ?? [])) - 1] ?? null; if (!is_array($mine)) return false;
  $lock = @fopen(DATA_DIR . '/' . $slug . '/.lock', 'c'); if (!$lock) return false;
  flock($lock, LOCK_EX);
  try {
    $fresh = load_job($slug); if (!$fresh) return false;
    $mid = mc1_str($mine['mid'] ?? '');
    $same = fn($m) => is_array($m) && ($m['from'] ?? null) === 'owner' && ($mid !== '' ? mc1_str($m['mid'] ?? '') === $mid : (($m['date'] ?? null) === ($mine['date'] ?? null) && ($m['text'] ?? null) === ($mine['text'] ?? null)));
    $idx = null; $ms = (array)($fresh['messages'] ?? []);
    for ($i = count($ms) - 1; $i >= 0; $i--) if ($same($ms[$i] ?? null)){ $idx = $i; break; }
    if ($idx !== null){ wmsg_record($fresh, $idx, $mailed, $to); if (!save_job($fresh)) return false; }   // (gone meanwhile: nothing to write)
    $job = $fresh;
    return true;
  } finally { flock($lock, LOCK_UN); fclose($lock); }
}
// the client page's "new message" count, for the client signed in: messages since MC1.2 they have not opened themselves,
// plus older ones past the job-wide count. $fallback (the job-wide count) when the viewer is not a client of this job.
function mc1_unread_for($job, $fallback){
  $v = mc1_viewer($job); if (!$v) return $fallback;
  $seen = (int)($job['client_seen_n'] ?? 0); $n = 0;
  foreach ((array)($job['messages'] ?? []) as $i => $m){
    if (!is_array($m) || ($m['from'] ?? 'client') !== 'owner') continue;
    $mid = mc1_str($m['mid'] ?? '');
    if ($mid !== ''){
      if (isset($m['on_ids']) && is_array($m['on_ids']) && !in_array($v['id'], array_map('mc1_str', $m['on_ids']), true)) continue;   // sent before they were on the job
      if (!isset(((array)(mc1_opens((string)($job['slug'] ?? ''))[$mid] ?? []))[$v['id']])) $n++;
    }
    elseif ((int)$i >= $seen) $n++;
  }
  return $n;
}
function mc1_str($v){ return is_scalar($v) ? (string)$v : ''; }   // a hand-damaged value reads as empty, never as a warning
function mc1_ts($date){ $date = mc1_str($date); return function_exists('ms1_ts') ? ms1_ts($date) : ((int)strtotime($date) ?: 0); }
function mc1_clock($date){ $t = mc1_ts($date); return $t ? strtolower(date('g:i a', $t)) : mc1_str($date); }
// "11:58 am" today, else MS1's "Yesterday 3:20 pm" / "Nov 28 3:20 pm"
function mc1_when_short($date){
  $t = mc1_ts($date); if (!$t) return mc1_str($date);
  $d0 = strtotime('today'); if ($t >= $d0 && $t < $d0 + 86400) return strtolower(date('g:i a', $t));
  return function_exists('ms1_when') ? ms1_when(mc1_str($date)) : date('M j g:i a', $t);
}
function mc1_day_words($t){
  $d0 = strtotime('today');
  if ($t >= $d0 && $t < $d0 + 86400) return 'Today';
  if ($t >= $d0 - 86400 && $t < $d0) return 'Yesterday';
  return date(date('Y', $t) === date('Y') ? 'D, M j' : 'M j, Y', $t);
}
function mc1_sent_css(){
  static $done = false; if ($done) return ''; $done = true;
  return '<style>'
    . '.mc1-day{display:flex;align-items:center;gap:10px;font:500 12px/1.2 Jost,system-ui,sans-serif;letter-spacing:.08em;text-transform:uppercase;color:#6b6f64;margin:2px 0}'
    . '.mc1-day:before,.mc1-day:after{content:"";flex:1;height:1px;background:#eee7da}'
    . '.ms1-meta .mc1-sent{display:block}.ms1-msg>.ms1-meta:has(>.mc1-sent){align-self:stretch;min-width:0}'   // the list may use the whole width of the thread
    . '.mc1-sent>summary{display:flex;flex-wrap:wrap;justify-content:flex-end;width:fit-content;max-width:100%;box-sizing:border-box;margin:-11px 0 -11px auto;align-items:center;column-gap:5px;row-gap:0;min-height:44px;cursor:pointer;list-style:none;color:#6b6f64;border-radius:6px;text-align:right}'
    . '.mc1-sent>summary::-webkit-details-marker{display:none}.mc1-sent>summary:focus-visible{outline:2px solid #1b2a22;outline-offset:2px}'
    . '.mc1-w{white-space:nowrap;display:inline-flex;align-items:center;gap:5px}'
    . '.mc1-sl{color:#2c6437;font-weight:500;text-decoration:underline;text-underline-offset:3px;text-decoration-thickness:1px}'
    . '.mc1-sent>summary svg{flex:none;color:#2c6437;transition:transform .15s}.mc1-sent[open]>summary svg{transform:rotate(180deg)}'
    . '.mc1-sbox{container-type:inline-size;margin:8px 0 2px auto;width:100%;max-width:480px;box-sizing:border-box;background:#fbf9f4;border:1px solid #e9e2d4;border-radius:10px;padding:2px 14px;text-align:left}'
    . '.mc1-lr{display:grid;grid-template-columns:1fr 1fr;gap:4px 12px;align-items:center;min-height:38px;padding:5px 0;border-bottom:1px solid #eee7da;font-size:14px;line-height:1.3;color:#4a4e45}'
    . '.mc1-lr:last-of-type{border-bottom:0}.mc1-lr b{grid-column:1 / -1;font-weight:500;color:#1b2a22;overflow-wrap:anywhere}'
    . '.mc1-c{display:inline-flex;align-items:center;gap:5px}.mc1-c svg{flex:none}.mc1-c.ok{color:#1f4a28}.mc1-c.warn{color:#8a2f24;font-weight:500}.mc1-c.off{color:#6b6f64}'
    . '.mc1-span{grid-column:1 / -1;color:#6b6f64}.mc1-fn{margin:2px 0 8px;font-size:13px;line-height:1.35;color:#6b6f64}'
    // two columns (name above) by default; three only where the box is wide enough and the browser can measure it
    . '@supports (container-type:inline-size){@container (min-width:441px){.mc1-lr{grid-template-columns:minmax(0,1fr) 10em 11.5em}.mc1-lr b{grid-column:auto}.mc1-span{grid-column:2 / 4}}}'
    . '</style>';
}
// ms1_chat_html, before each message: a "Today" / "Yesterday" / "Mon, Dec 1" line when the day changes ('' = none)
function mc1_day_line($job, $m, &$day){
  if (!mc1_on_job($job) || !is_array($m)) return '';
  $t = mc1_ts($m['date'] ?? ''); if (!$t) return '';
  $d = date('Y-m-d', $t); if ($d === $day) return '';
  $day = $d;
  return mc1_sent_css() . '<div class="mc1-day" role="separator"><span>' . mc1_e(mc1_day_words($t)) . '</span></div>';
}
function mc1_icon($k){
  $p = ['mail' => '<rect x="3" y="5" width="18" height="14" rx="2"></rect><path d="m3 7 9 6 9-6"></path>',
        'open' => '<path d="M3 10l9-6 9 6v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path><path d="m3 10 9 6 9-6"></path>',
        'text' => '<path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z"></path>',
        'down' => '<path d="m6 9 6 6 6-6"></path>'][$k] ?? '';
  return '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}
// What CT1 did with each message's text, kept per message past CT1's own 300-row log (data/mc1-texts.json:
// "slug|mid" => phone => [1 sent / 0 failed, when]). Written by CT1's send (ct1_lib.php C9), for messages of MC1 jobs
// only (CT1 names them by number; the number is turned into the message's own id at once); entries over 400 days go.
function mc1_texts_file(){ return DATA_DIR . '/mc1-texts.json'; }
function mc1_texts_read(){ $j = is_file(mc1_texts_file()) ? json_decode((string)@file_get_contents(mc1_texts_file()), true) : null; return is_array($j) ? $j : []; }
function mc1_text_record($slug, $mis, $phone, $ok){
  try {
    $slug = (string)$slug; $phone = (string)$phone; $mis = array_values(array_filter(array_map('intval', (array)$mis), fn($x) => $x > 0));
    if (!$mis || $slug === '' || $phone === '' || !function_exists('load_job')) return;   // a photo or schedule text: no message to keep it for
    $job = load_job($slug); if (!$job || !mc1_on_job($job)) return;
    $mids = []; foreach ($mis as $mi){ $mid = mc1_str($job['messages'][$mi - 1]['mid'] ?? ''); if ($mid !== '') $mids[] = $mid; }
    if (!$mids) return;
    $lock = @fopen(DATA_DIR . '/.mc1texts.lock', 'c'); if (!$lock) return;
    flock($lock, LOCK_EX);
    try {
      $d = mc1_texts_read(); $now = time();
      foreach ($mids as $mid){ $k = $slug . '|' . $mid;
        $old = $d[$k][$phone] ?? null; if (is_array($old) && !empty($old[0]) && !$ok) continue;   // a later failure never hides a text that went
        $d[$k][$phone] = [$ok ? 1 : 0, $now]; }
      foreach ($d as $k => $by){ if (!is_array($by)){ unset($d[$k]); continue; } foreach ($by as $ph => $r) if (!is_array($r) || (int)($r[1] ?? 0) < $now - 400 * 86400) unset($d[$k][$ph]); if (!$d[$k]) unset($d[$k]); }
      if (function_exists('portal_write_json')) portal_write_json(mc1_texts_file(), $d);
    } finally { flock($lock, LOCK_UN); fclose($lock); }
  } catch (\Throwable $e){ }
}
// When a waiting text goes, in words: "Text at 5 pm", "Text tomorrow 8 am", "Text in a few minutes"
function mc1_text_when($it, $pace, $now){
  $d = function_exists('ct1_item_due') ? (int)ct1_item_due($it, $pace) : 0;
  if (!$d) return 'Text waiting';
  if (empty($it['u']) && function_exists('ct1_quiet')){ $g = 0; while (ct1_quiet($d) && $g++ < 48) $d = ((int)floor($d / 3600) + 1) * 3600; }   // nothing goes 8 pm to 8 am
  if ($d <= $now + 300) return 'Text in a few minutes';
  $clock = preg_replace('/:00(?= )/', '', strtolower(date('g:i a', $d)));
  $d0 = strtotime('today');
  if ($d < $d0 + 86400) return 'Text at ' . $clock;
  if ($d < $d0 + 2 * 86400) return 'Text tomorrow ' . $clock;
  return 'Text ' . date('M j', $d) . ' ' . $clock;
}
// What happened to the text of message $i, for each client ticked on it: id => [words, ok | wait | warn | off]
function mc1_text_states($job, $i, $m){
  $out = []; $okPh = []; $badPh = [];
  if (!function_exists('ct1_on') || !ct1_on() || !function_exists('ct1_people') || !function_exists('ct1_read') || !function_exists('ct1_job_cfg') || !function_exists('ct1_pace')) return $out;
  static $S = null, $K = null, $ready = null; if ($S === null){ $S = ct1_read(); $K = mc1_texts_read(); $ready = function_exists('ct1_ready') ? (bool)(ct1_ready()[0] ?? true) : true; }   // read once per page
  $slug = (string)($job['slug'] ?? ''); $mi = (int)$i + 1; $now = time();
  $mid = mc1_str($m['mid'] ?? '');
  if ($mid !== '') foreach ((array)($K[$slug . '|' . $mid] ?? []) as $ph => $r) if (is_array($r)){ if (!empty($r[0])) $okPh[(string)$ph] = 1; else $badPh[(string)$ph] = 1; }   // the lasting record
  $logs = array_values(array_filter((array)($S['log'] ?? []), 'is_array'));
  $rolled = count($logs) >= 300 && mc1_ts($m['date'] ?? '') > 0 && mc1_ts($m['date'] ?? '') < (int)($logs[0]['t'] ?? 0);   // CT1's log no longer reaches back to this message
  $c = ct1_job_cfg($S, $slug, $job);
  $jobOn = !empty($S['on']) && !empty($c['on']) && empty($job['archived']);
  foreach ((array)($S['log'] ?? []) as $r){
    if (!is_array($r) || ($r['slug'] ?? '') !== $slug || !in_array($mi, array_map('intval', (array)($r['mi'] ?? [])), true)) continue;
    if (!empty($r['ok'])) $okPh[(string)($r['to'] ?? '')] = 1; else $badPh[(string)($r['to'] ?? '')] = 1;
  }
  $ids = array_values(array_filter(array_map('mc1_str', (array)($m['to'] ?? [])), fn($x) => $x !== ''));
  $cp = []; foreach (ct1_people($job) as $q) $cp[(int)$q['n']] = $q;
  $firstOf = []; foreach (mc1_people($job) as $p) $firstOf[(int)$p['n']] = $p['first'] !== '' ? $p['first'] : 'Client ' . $p['n'];
  foreach (mc1_people($job) as $p){
    if (!in_array($p['id'], $ids, true)) continue;
    $n = (string)$p['n']; $q = $cp[(int)$p['n']] ?? null; $ph = $q ? (string)$q['phone'] : '';
    if ($ph !== '' && isset($okPh[$ph])){ $out[$p['id']] = ['Texted', 'ok']; continue; }
    $wait = null; foreach ((array)($c['q'][$n] ?? []) as $it) if (is_array($it) && (int)($it['mi'] ?? 0) === $mi){ $wait = $it; break; }
    if ($wait && $jobOn){ $out[$p['id']] = [$ready ? mc1_text_when($wait, ct1_pace($c, $n), $now) : 'Text waiting', 'wait']; continue; }
    if ($ph !== '' && isset($badPh[$ph])){ $out[$p['id']] = ['Text did not go', 'warn']; continue; }
    if ($q && !empty($q['same'])){ $out[$p['id']] = ['Same mobile as ' . ($firstOf[(int)$q['same']] ?? 'another client'), 'off']; continue; }
    if ($ph === ''){ $out[$p['id']] = ['No mobile on file', 'off']; continue; }
    if (!$jobOn || $rolled) continue;   // texts off for this job, or too old to know: nothing to say
    if (!empty($c['p'][$n]['stopped'])) $out[$p['id']] = ['Replied STOP', 'off'];
    elseif (ct1_pace($c, $n) === 'off') $out[$p['id']] = ['No texts (their choice)', 'off'];
    else $out[$p['id']] = ['No text sent', 'off'];
  }
  return $out;
}
// ms1_chat_html, the line under a message on an MC1 job: the client's "Nathan · 9:14 am", or yours: "You · 11:52 am ·
// Sent to 2" that opens one row per client. null = not an MC1 job (the line stays as MS1 made it).
function mc1_msg_meta($job, $m, $i, $who, $meta){
  if (!mc1_on_job($job) || !is_array($m)) return null;
  $time = mc1_clock($m['date'] ?? '');
  if (($m['from'] ?? 'client') !== 'owner') return mc1_e($who) . ' · ' . mc1_e($time) . (str_ends_with((string)$meta, ' · Text alert sent') ? ' · Text alert sent' : '');
  $css = mc1_sent_css(); $head = 'You · ' . mc1_e($time);
  if (!isset($m['to']) || !is_array($m['to'])){   // sent before MC1 kept who got it: the old words, shorter
    $b = '';
    if (isset($m['emailed'])) $b = !empty($m['emailed']) ? ' · Emailed' . (!empty($m['read_at']) ? ', opened ' . mc1_e(mc1_when_short($m['read_at'])) : ', not opened yet') : ' · <b class="ms1-warn">Not emailed</b>';
    return $css . $head . $b . (function_exists('ct1_msg_meta') ? ct1_msg_meta($job, $i) : '');
  }
  $ids = array_values(array_unique(array_filter(array_map('mc1_str', $m['to']), fn($x) => $x !== '')));
  $mid = mc1_str($m['mid'] ?? ''); $tracked = $mid !== ''; $rb = $tracked ? (array)(mc1_opens((string)($job['slug'] ?? ''))[$mid] ?? []) : [];
  $mailIds = (isset($m['mail_ids']) && is_array($m['mail_ids'])) ? array_map('mc1_str', $m['mail_ids']) : null;   // null: sent before MC1.2
  $onIds = (isset($m['on_ids']) && is_array($m['on_ids'])) ? array_map('mc1_str', $m['on_ids']) : null;   // null: sent before MC1.2
  $full = is_array($m['to_full'] ?? null) ? $m['to_full'] : [];
  $mailKnown = isset($m['emailed']); $emailed = !empty($m['emailed']);
  $tx = mc1_text_states($job, $i, $m);
  $people = mc1_people($job); $rows = []; foreach ($people as $p) $rows[$p['id']] = $p;
  // a client ticked then taken off the job: their name from the message (MC1.2), else from "To ..." (MC1.0 / MC1.1)
  $gone = array_values(array_filter($ids, fn($id) => !isset($rows[$id])));
  $left = array_map('mc1_str', (array)($m['to_names'] ?? []));
  foreach (mc1_short_names($job, array_values(array_filter($people, fn($p) => in_array($p['id'], $ids, true)))) as $nm){ $k = array_search($nm, $left, true); if ($k !== false) unset($left[$k]); }
  $left = array_values($left);
  foreach ($gone as $id) $rows[$id] = ['id' => $id, 'name' => mc1_str($full[$id] ?? '') !== '' ? mc1_str($full[$id]) : ((count($gone) === 1 && count($left) === 1 && $left[0] !== '') ? $left[0] : 'A client'), 'gone' => true];
  $cell = fn($w, $cls, $ic) => '<span class="mc1-c' . ($cls !== '' ? ' ' . $cls : '') . '">' . mc1_icon($ic) . mc1_e($w) . '</span>';
  $list = ''; $nOpen = 0; $warnText = false; $one = null;
  foreach ($rows as $id => $p){
    $id = (string)$id; $ticked = in_array($id, $ids, true); $nm = $p['name'] !== '' ? $p['name'] : 'Client ' . ($p['n'] ?? '');
    $at = mc1_str($rb[$id] ?? '');
    if ($ticked){ $one = $p; if ($at !== '') $nOpen++; }
    $r = '<div class="mc1-lr" role="listitem"><b>' . mc1_e($nm) . '</b>';
    if (!empty($p['gone'])){ $list .= $r . '<span class="mc1-span">No longer on this job' . ($at !== '' ? ' (opened ' . mc1_e(mc1_when_short($at)) . ')' : '') . '</span></div>'; continue; }
    if (!$ticked && $at === ''){ $list .= $r . '<span class="mc1-span">' . ($onIds !== null && !in_array($id, $onIds, true) ? 'Added to the job after this was sent.' : 'Not ticked. Page only, no email or text.') . '</span></div>'; continue; }
    if ($at !== '') $r .= $cell('Opened ' . mc1_when_short($at), 'ok', 'open');
    elseif ($mailIds !== null && !in_array($id, $mailIds, true)) $r .= $cell('No email on file', 'off', 'mail');
    elseif ($mailKnown && !$emailed) $r .= $cell('Not emailed', 'warn', 'mail');
    elseif ($mailIds === null && empty($p['ok'])) $r .= $cell('No email on file', 'off', 'mail');
    else $r .= $cell($tracked ? 'Not opened yet' : 'Emailed', '', 'mail');
    if (!$ticked) $r .= '<span class="mc1-c off">Not ticked</span>';
    elseif (isset($tx[$id])){ $r .= $cell($tx[$id][0], $tx[$id][1] === 'wait' ? '' : $tx[$id][1], 'text'); if ($tx[$id][1] === 'warn') $warnText = true; }
    else $r .= '<span></span>';
    $list .= $r . '</div>';
  }
  $nT = count($ids);
  if (!$nT) $sum = 'On their page only';
  elseif ($nT === 1) $sum = 'Sent to ' . ($one ? mc1_short_names($job, [$one + ['first' => '', 'n' => 0]])[0] : '1');
  else $sum = 'Sent to ' . $nT;
  if ($nT && $tracked && $nOpen) $sum .= ' · ' . ($nOpen === $nT ? ($nT === 1 ? 'Opened' : 'All opened') : $nOpen . ' opened');
  elseif (!$tracked && !empty($m['read_at'])) $sum .= ' · Opened';
  $w = [];   // each part stays on one line; a narrow column wraps between parts, never inside one, and no line starts with a dot
  if ($nT && $mailKnown && !$emailed) $w[] = 'Not emailed';
  if ($warnText) $w[] = 'A text did not go';
  $warn = ''; foreach ($w as $k => $x) $warn .= '<span class="mc1-w"><b class="ms1-warn">' . $x . '</b>' . ($k < count($w) - 1 ? ' ·' : '') . '</span>';
  $foot = (!$tracked && !empty($m['read_at'])) ? '<p class="mc1-fn">Opened ' . mc1_e(mc1_when_short($m['read_at'])) . '. The portal did not keep who opened it before Dec 8.</p>' : '';
  return $css . '<details class="mc1-sent"><summary><span class="mc1-w">' . $head . ' ·</span><span class="mc1-w"><span class="mc1-sl">' . mc1_e($sum) . '</span>' . ($warn === '' ? mc1_icon('down') : ' ·') . '</span>' . ($warn !== '' ? $warn . mc1_icon('down') : '') . '</summary>'
    . '<div class="mc1-sbox" role="list">' . $list . $foot . '</div></details>';
}

/* ------------------------------------------------------------------ Job details: the list (Option B) and the save */
// One row's summary: name, tags, and the line under it (redrawn after each save).
function mc1_row_who_html($p){
  $n = (string)$p['n'];
  $tags = '<span class="mc1-tag ' . ($p['role'] === 'contact' ? 'mc1-con">Contact only' : 'mc1-own">Owner on deed') . '</span>' . ((int)$p['n'] === 1 ? '<span class="mc1-tag mc1-main">Main contact</span>' : '');
  $sub = implode(' · ', array_filter([$p['email'], $p['phone'], $p['msgs'] ? 'Gets email and texts' : 'No email or texts unless you tick ' . ($p['first'] !== '' ? $p['first'] : 'them')]));
  return '<b data-mc1-name>' . mc1_e($p['name'] !== '' ? $p['name'] : 'Client ' . $n) . '</b>' . $tags . '<div class="mc1-sub">' . mc1_e($sub) . '</div>';
}
// MC1.1: the whole Job details form saves by itself as each field is left (a select or a tick at once), one save at a
// time, the newest values always sent last. The "Save details" button goes; Enter in a box saves too. Only on MC1 jobs
// (this prints inside mc1_details_html), so every other job keeps its Save button exactly as before.
function mc1_autosave_js(){
  return '<style>.mc1-saved{position:fixed;left:50%;top:14px;transform:translateX(-50%);z-index:9999;background:#1b2a22;color:#fff;border-radius:10px;padding:10px 18px;'
    . 'font:500 15px Jost,system-ui,sans-serif;box-shadow:0 6px 20px rgba(0,0,0,.18);opacity:0;pointer-events:none;transition:opacity .2s;max-width:92vw;text-align:center}'
    . '.mc1-saved.show{opacity:1}.mc1-saved.warn{background:#7a5a25}.mc1-saved.bad{background:#9b2c22}</style>'
    . '<script>(function(){var s=document.currentScript,f=s.closest("form");if(!f||!window.fetch||!window.FormData)return;'
    . 'function nobtn(){var btn=[].filter.call(f.querySelectorAll("button"),function(b){return (b.getAttribute("type")||"submit")==="submit";}).pop();'
    . 'if(btn&&!btn.hidden){btn.hidden=true;var p=document.createElement("p");p.className="mc1-note";p.setAttribute("data-mc1-autonote","");p.textContent="Changes save by themselves as you go.";btn.parentNode.appendChild(p);}}'
    . 'if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",nobtn);else nobtn();'
    . 'var st=document.createElement("div");st.className="mc1-saved";st.setAttribute("role","status");st.setAttribute("aria-live","polite");document.body.appendChild(st);'
    . 'var busy=false,again=false,dirty=false,dead=false,nameIn=f.querySelector("input[name=name]"),name0=nameIn?nameIn.value:"",stamp=f.querySelector("input[name=mc1_stamp]"),pg=f.querySelector("input[name=mc1_page]");'
    . 'if(pg)pg.value=(Date.now().toString(36)+Math.random().toString(36).slice(2,10)).replace(/[^a-z0-9]/g,"").slice(0,20);'   // this page, so its own saves never look like someone else's
    . 'function show(t,c,keep){st.textContent=t;st.className="mc1-saved show "+(c||"");clearTimeout(st._t);if(!keep)st._t=setTimeout(function(){st.className="mc1-saved";},2200);}'
    . 'function body(){var fd=new FormData(f);fd.append("mc1_auto","1");return fd;}'
    // sent at once and with keepalive, so a save started as the page is left still reaches the server
    . 'function save(){if(dead)return;if(busy){again=true;return;}busy=true;again=false;dirty=false;show("Saving...","",true);'
    . '[].forEach.call(f.querySelectorAll("[data-mc1-row].mc1-gone"),function(r){r.setAttribute("data-mc1-sent","1");});'   // a row taken off leaves the page only once its take-off was sent
    . 'fetch(f.getAttribute("action")||location.href,{method:"POST",body:body(),credentials:"same-origin",keepalive:true,headers:{"Accept":"application/json"}})'
    . '.then(function(r){var ct=r.headers.get("content-type")||"";if(ct.indexOf("json")<0||!r.ok){var e=new Error("answer");e.answer=r.status===400?"stale":"out";throw e;}return r.json();})'
    . '.then(function(d){busy=false;'
    . 'if(!d||!d.ok){dirty=true;if(d&&d.stale)dead=true;show("Not saved. "+((d&&d.note)||"Please try again."),"bad",true);return;}'
    . 'if(stamp&&d.stamp)stamp.value=d.stamp;'
    . 'Object.keys(d.refill||{}).forEach(function(k){["name","legal","email","phone"].forEach(function(x){var i=f.querySelector("input[name=\"mc1_c["+k+"]["+x+"]\"]");if(i)i.value=d.refill[k][x]||"";});});'
    . 'Object.keys(d.ids||{}).forEach(function(k){var i=f.querySelector("input[name=\"mc1_c["+k+"][id]\"]");if(i)i.value=d.ids[k];});'
    . 'Object.keys(d.kept||{}).forEach(function(k){var i=f.querySelector("input[name=\"mc1_c["+k+"][email]\"]");if(i)i.value=d.kept[k];});'
    . '[].forEach.call(f.querySelectorAll("[data-mc1-row].mc1-gone[data-mc1-sent]"),function(r){r.parentNode.removeChild(r);});'
    . '[].forEach.call(f.querySelectorAll("[data-mc1-row]"),function(r){var i=r.querySelector("input[name$=\"[id]\"]"),w=r.querySelector("[data-mc1-who]");if(i&&w&&d.who&&d.who[i.value])w.innerHTML=d.who[i.value];});'
    . 'if(d.reload||(nameIn&&nameIn.value!==name0)){if(!again&&!dirty){location.reload();return;}}'
    . 'if(d.note)show("Saved. "+d.note,"warn",true);else show("Saved","");if(again||dirty)save();})'
    . '.catch(function(e){busy=false;dirty=true;'
    . 'if(e&&e.answer==="stale"){dead=true;show("Not saved: this page is out of date. Reload the page, then make the change again.","bad",true);return;}'
    . 'if(e&&e.answer==="out"){dead=true;show("Not saved: you are signed out. Reload the page and sign in, then make the change again.","bad",true);return;}'
    . 'show("Not saved yet: no connection. Trying again...","bad",true);setTimeout(function(){if(dirty&&!busy)save();},4000);});}'
    // leaving the page: anything not yet sent goes now (keepalive), whatever is in flight
    . 'f.addEventListener("focusin",function(e){var t=e.target;if(t&&(t.tagName==="INPUT"||t.tagName==="TEXTAREA"))t._mc1v=t.value;});'
    . 'function flush(){var a=document.activeElement;if(a&&f.contains(a)&&a._mc1v!==undefined&&a.value!==a._mc1v){dirty=true;a._mc1v=a.value;}if(dead||!(dirty||again))return;dirty=false;again=false;try{fetch(f.getAttribute("action")||location.href,{method:"POST",body:body(),credentials:"same-origin",keepalive:true});}catch(x){}}'
    . 'f.addEventListener("change",function(e){if(e.target.closest&&e.target.closest("[data-mc1-tpl]"))return;dirty=true;save();});'
    . 'f.addEventListener("mc1:save",function(){dirty=true;save();});f.addEventListener("submit",function(e){e.preventDefault();dirty=true;save();});'
    . 'window.addEventListener("pagehide",flush);document.addEventListener("visibilitychange",function(){if(document.visibilityState==="hidden")flush();});'
    . 'window.addEventListener("beforeunload",function(e){if(!dead&&(busy||dirty)){e.preventDefault();e.returnValue="";}});})();</script>';
}
// admin.php job_update, after the save: a save made by the page itself (mc1_auto) gets a short answer instead of the
// whole page: the ids given to new clients, each row's summary, and any note (an email that was not taken).
function mc1_autosave_reply($job, $note, $saved = true){
  if (empty($_POST['mc1_auto']) || !mc1_on() || !is_array($job)) return;
  unset($_SESSION['wp_flash']);
  $on = mc1_on_job($job); $who = [];
  if ($on) foreach (mc1_people($job) as $p) $who[$p['id']] = mc1_row_who_html($p);
  $note = trim(preg_replace('/\)\s*\(/', ' ', trim((string)$note)), " ()");
  if (!headers_sent()){ header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); }
  echo json_encode(['ok' => $saved !== false, 'note' => $saved === false ? 'The server could not write the job file. Tell Web Developer.' : $note,
    'ids' => (object)($GLOBALS['MC1_NEWIDS'] ?? []), 'kept' => (object)($GLOBALS['MC1_KEPT'] ?? []), 'refill' => (object)($GLOBALS['MC1_REFILL'] ?? []), 'who' => (object)$who,
    'stamp' => $on ? mc1_form_stamp($job) : '',
    'reload' => !$on || !empty($GLOBALS['MC1_BEHIND'])], JSON_UNESCAPED_SLASHES);
  exit;
}
// What Job details shows, in one short fingerprint (review 7, S1): a page drawn before someone else changed any of it
// is not allowed to put its old values back.
function mc1_form_stamp($job){
  $c = array_map(fn($p) => [$p['id'], $p['name'], $p['legal'], $p['email'], $p['phone'], $p['role'], $p['msgs']], mc1_people($job));
  $b = $job['brief'] ?? null; if (is_array($b)) unset($b['updated']);
  return substr(sha1(json_encode([(string)($job['name'] ?? ''), (string)($job['brand'] ?? ''), (string)($job['stage'] ?? ''), (string)($job['client_address'] ?? ''), $c, $b, $job['team_sees'] ?? null])), 0, 16);
}
// admin.php job_update, before anything is changed: an auto-save from a page that is behind is refused, unless this
// very page made the last change (its own earlier save, still on its way back to it).
function mc1_autosave_stale($job){
  if (empty($_POST['mc1_auto']) || !mc1_on_job($job)) return;
  $st = is_string($_POST['mc1_stamp'] ?? null) ? $_POST['mc1_stamp'] : '';
  $pg = is_string($_POST['mc1_page'] ?? null) ? $_POST['mc1_page'] : '';
  if ($st === '' || hash_equals(mc1_form_stamp($job), $st)) return;
  // this very page made the last change, and nothing else has changed Job details since (review 8, S1: a stage move
  // or Won / Lost from the Jobs page in between makes the page stale like any other)
  if ($pg !== '' && hash_equals((string)($job['mc1_last_page'] ?? ''), $pg) && hash_equals((string)($job['mc1_last_stamp'] ?? ''), mc1_form_stamp($job))) return;
  unset($_SESSION['wp_flash']);
  if (!headers_sent()){ header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); }
  echo json_encode(['ok' => false, 'stale' => true, 'note' => 'This job was changed in another window, or by someone else. Reload the page to see it, then make your change again.']);
  exit;
}
// admin.php job_update, just before the job is written: an auto-save notes the fingerprint it leaves behind, so its
// own next save (still on its way) is told apart from a change made anywhere else.
function mc1_autosave_mark(array &$job){
  if (!mc1_on_job($job)) return;
  if (!empty($_POST['mc1_auto']) && !empty($job['mc1_last_page'])) $job['mc1_last_stamp'] = mc1_form_stamp($job);
  else unset($job['mc1_last_page'], $job['mc1_last_stamp']);
}
// MC1.1: "Gets messages" is one switch for email and text. A client set to No gets no text unless ticked on a message.
function mc1_text_off($job, $p){
  if (!is_array($p) || !mc1_on_job($job)) return false;
  $id = (string)($p['id'] ?? ''); $q = $id !== '' ? mc1_person($job, $id) : null;
  if (!$q) foreach (mc1_people($job) as $x) if ((int)$x['n'] === (int)($p['n'] ?? 0)) $q = $x;
  return $q !== null && !$q['msgs'];
}
// After a save that switched a client to "No", what was waiting to be texted to them goes (CT1 keeps it by position).
function mc1_drop_texts($job, array $ids){
  if (!$ids || !function_exists('ct1_edit') || !function_exists('ct1_on') || !ct1_on()) return;
  $ns = []; foreach (mc1_people($job) as $p) if (in_array($p['id'], $ids, true)) $ns[] = (string)$p['n'];
  if (!$ns) return;
  $slug = (string)($job['slug'] ?? '');
  ct1_edit(function(&$s) use ($slug, $ns){ $hit = false; foreach ($ns as $n) if (isset($s['jobs'][$slug]['q'][$n])){ unset($s['jobs'][$slug]['q'][$n]); $hit = true; } return $hit; });
}
function mc1_details_html($job){
  if (!mc1_on_job($job)) return '';
  $people = mc1_people($job); if (!$people) $people = [mc1_one([], '') + ['n' => 1, 'first' => '', 'ok' => false]];
  $e = 'mc1_e';
  $h = '<style>'
     . '.mc1-list{display:flex;flex-direction:column;gap:10px;margin:6px 0 12px}'
     . '.mc1-row{background:#fff;border:1px solid #e0d8c8;border-radius:12px;padding:12px 16px}.mc1-row.mc1-open{border:1.5px solid #2c6437}'
     . '.mc1-sum{display:flex;align-items:center;gap:14px}.mc1-num{width:30px;height:30px;border-radius:15px;background:#ece4d6;color:#1b2a22;font:600 14px Jost,system-ui,sans-serif;display:inline-flex;align-items:center;justify-content:center;flex:none}'
     . '.mc1-open .mc1-num{background:#e7f0e6}.mc1-who{flex:1 1 auto;min-width:0}.mc1-who b{font-weight:600;font-size:17px;color:#1b2a22;margin-right:6px}'
     . '.mc1-tag{display:inline-flex;align-items:center;height:26px;padding:0 10px;border-radius:6px;font:500 13px Jost,system-ui,sans-serif;margin:2px 6px 2px 0;vertical-align:middle}'
     . '.mc1-own{background:#e7f0e6;color:#1f4a28}.mc1-con{background:#ece9e3;color:#4f5249}.mc1-main{background:#f3ead8;color:#6b4e1f}'
     . '.mc1-sub{font-size:14px;color:#6b6f64;margin-top:3px;overflow-wrap:anywhere}'
     . '.mc1-btn2{min-height:44px;padding:0 18px;border:1px solid #e0d8c8;border-radius:12px;background:#fff;font:500 15px Jost,system-ui,sans-serif;color:#1b2a22;cursor:pointer;flex:none}'
     . '.mc1-edit{margin-top:12px}.mc1-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:4px 14px}.mc1-grid label,.mc1-sel label{margin-top:8px}'
     . '.mc1-grid input,.mc1-sel select{width:100%;box-sizing:border-box}.mc1-sel{display:flex;flex-wrap:wrap;gap:4px 18px;align-items:flex-end}.mc1-sel>div{flex:0 1 240px}'
     . '.mc1-foot{display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin-top:12px}.mc1-rm{min-height:44px;border:0;background:none;font:400 14px Jost,system-ui,sans-serif;color:#6b6f64;text-decoration:underline;cursor:pointer;padding:0 4px}'
     . '.mc1-add{min-height:44px;padding:0 18px;border:1.5px dashed #c9b48c;border-radius:12px;background:#fbf9f4;font:500 16px Jost,system-ui,sans-serif;color:#2c6437;cursor:pointer}'
     . '.mc1-gone{display:none}.mc1-note{color:#6b6f64;font-size:14px;margin:4px 0 0}'
     . '@media(max-width:760px){.mc1-grid{grid-template-columns:minmax(0,1fr)}}'
     . '</style>';
  $h .= '<input type="hidden" name="mc1_form" value="1"><input type="hidden" name="mc1_stamp" value="' . mc1_e(mc1_form_stamp($job)) . '"><input type="hidden" name="mc1_page" value="">'
     . '<p class="mc1-note" style="margin:0 0 6px">Client 1 is the main contact. The job name and "Hi ..." in messages use Client 1.</p><div class="mc1-list" data-mc1-list>';
  $row = function($p, $k, $tpl) use ($e){
    $n = $tpl ? '' : (string)$p['n'];
    $f = 'mc1_c[' . $k . ']';
    $id = 'mc1-' . $k;
    return '<div class="mc1-row' . ($tpl ? ' mc1-open' : '') . '" data-mc1-row' . ($tpl ? ' data-mc1-tpl hidden' : '') . '>'
      . '<input type="hidden" name="' . $f . '[id]" value="' . $e($tpl ? '' : $p['id']) . '"' . ($tpl ? ' disabled' : '') . '><input type="hidden" name="' . $f . '[rm]" value="" data-mc1-rmv' . ($tpl ? ' disabled' : '') . '>'
      . ($tpl ? '<input type="hidden" name="' . $f . '[tmp]" value="" data-mc1-tmp disabled>' : '')
      . '<div class="mc1-sum"><span class="mc1-num" data-mc1-num>' . $e($n !== '' ? $n : '+') . '</span><div class="mc1-who" data-mc1-who>' . ($tpl ? '<b data-mc1-name>New client</b><div class="mc1-sub"></div>' : mc1_row_who_html($p)) . '</div>'
      . '<button type="button" class="mc1-btn2" data-mc1-edit aria-expanded="' . ($tpl ? 'true' : 'false') . '">' . ($tpl ? 'Done' : 'Edit') . '</button></div>'
      . '<div class="mc1-edit" data-mc1-panel>'
      . '<div class="mc1-grid">'
      . '<div><label for="' . $id . '-n">Name</label><input type="text" id="' . $id . '-n" name="' . $f . '[name]" value="' . $e($tpl ? '' : $p['name']) . '" maxlength="120" autocomplete="off" placeholder="e.g. Nathan Cole"' . ($tpl ? ' disabled' : '') . '></div>'
      . '<div><label for="' . $id . '-l">Legal name (for contracts)</label><input type="text" id="' . $id . '-l" name="' . $f . '[legal]" value="' . $e($tpl ? '' : $p['legal']) . '" maxlength="160" autocomplete="off" placeholder="As on the deed"' . ($tpl ? ' disabled' : '') . '></div>'
      . '<div><label for="' . $id . '-e">Email</label><input type="text" id="' . $id . '-e" name="' . $f . '[email]" value="' . $e($tpl ? '' : $p['email']) . '" maxlength="160" inputmode="email" autocomplete="off" placeholder="name@example.com"' . ($tpl ? ' disabled' : '') . '></div>'
      . '<div><label for="' . $id . '-p">Phone</label><input type="text" id="' . $id . '-p" name="' . $f . '[phone]" value="' . $e($tpl ? '' : $p['phone']) . '" maxlength="40" inputmode="tel" autocomplete="off" placeholder="(615) 555-0100"' . ($tpl ? ' disabled' : '') . '></div>'
      . '</div><div class="mc1-sel">'
      . '<div><label for="' . $id . '-r">Role</label><select id="' . $id . '-r" name="' . $f . '[role]"' . ($tpl ? ' disabled' : '') . '><option value="owner"' . (($tpl || $p['role'] !== 'contact') ? ' selected' : '') . '>Owner on deed</option><option value="contact"' . (!$tpl && $p['role'] === 'contact' ? ' selected' : '') . '>Contact only</option></select></div>'
      . '<div><label for="' . $id . '-m">Gets messages (email and text)</label><select id="' . $id . '-m" name="' . $f . '[msgs]"' . ($tpl ? ' disabled' : '') . '><option value="1"' . (($tpl || $p['msgs']) ? ' selected' : '') . '>Yes</option><option value="0"' . (!$tpl && !$p['msgs'] ? ' selected' : '') . '>No</option></select></div>'
      . '</div><div class="mc1-foot">' . ((!$tpl && (int)$p['n'] === 1) ? '<span class="mc1-note" style="margin:0">To change the main contact, take Client 1 off and add them again.</span>' : '') . '<button type="button" class="mc1-rm" data-mc1-rm>' . ((!$tpl && (int)$p['n'] === 1) ? 'Take Client 1 off this job' : 'Take off this job') . '</button></div>'
      . '</div></div>';
  };
  foreach ($people as $k => $p) $h .= $row($p, $k, false);
  $h .= '</div>' . $row(null, '__K__', true);
  $h .= '<div class="mc1-foot" style="margin-top:0"><button type="button" class="mc1-add" data-mc1-add>+ Add another client</button><span class="mc1-note" style="margin:0">Each client signs in with their own email. Up to ' . MC1_MAX . ' on one job.</span></div>';
  $h .= '<p class="mc1-note" data-mc1-msg role="status"></p>';
  $h .= '<script>(function(){var s=document.currentScript,root=s.parentNode,list=root.querySelector("[data-mc1-list]"),tpl=root.querySelector("[data-mc1-tpl]"),add=root.querySelector("[data-mc1-add]"),msg=root.querySelector("[data-mc1-msg]");if(!list||!tpl)return;var max=' . MC1_MAX . ',k=1000;'
     . 'function rows(){return [].filter.call(list.querySelectorAll("[data-mc1-row]"),function(r){return !r.classList.contains("mc1-gone");});}'
     . 'function renum(){rows().forEach(function(r,i){var n=r.querySelector("[data-mc1-num]");if(n)n.textContent=i+1;});add.hidden=rows().length>=max;}'
     . 'function open(r,on){var p=r.querySelector("[data-mc1-panel]"),b=r.querySelector("[data-mc1-edit]");p.hidden=!on;r.classList.toggle("mc1-open",on);b.textContent=on?"Done":"Edit";b.setAttribute("aria-expanded",on?"true":"false");}'
     . 'list.querySelectorAll("[data-mc1-row]").forEach(function(r){open(r,false);});'
     . 'list.addEventListener("click",function(e){var r=e.target.closest("[data-mc1-row]");if(!r)return;'
     . 'if(e.target.closest("[data-mc1-edit]")){var on=r.querySelector("[data-mc1-panel]").hidden;rows().forEach(function(x){if(x!==r)open(x,false);});open(r,on);if(on){var i=r.querySelector("input[type=text]");if(i)i.focus();}}'
     . 'else if(e.target.closest("[data-mc1-rm]")){var nb=r.querySelector("[data-mc1-name]"),nm=nb?nb.textContent:"";if(!window.confirm("Take "+(nm&&nm!=="New client"?nm:"this client")+" off this job?"))return;r.querySelector("[data-mc1-rmv]").value="1";r.classList.add("mc1-gone");renum();msg.textContent="";var fm=root.closest("form");if(fm)fm.dispatchEvent(new CustomEvent("mc1:save"));}});'
     . 'list.addEventListener("input",function(e){if(!e.target.name||e.target.name.indexOf("[name]")<0)return;var r=e.target.closest("[data-mc1-row]"),b=r&&r.querySelector("[data-mc1-name]");if(b)b.textContent=e.target.value||"New client";});'
     . 'add.addEventListener("click",function(){if(rows().length>=max)return;var c=tpl.cloneNode(true);c.removeAttribute("hidden");c.removeAttribute("data-mc1-tpl");k++;'
     . '[].forEach.call(c.querySelectorAll("[name],[id],[for]"),function(el){["name","id","for"].forEach(function(a){var v=el.getAttribute(a);if(v)el.setAttribute(a,v.replace("__K__",k));});el.disabled=false;});'
     . 'var tk=c.querySelector("[data-mc1-tmp]");if(tk)tk.value=(Date.now().toString(36)+Math.random().toString(36).slice(2,10)).replace(/[^a-z0-9]/g,"").slice(0,20);'
     . 'rows().forEach(function(x){open(x,false);});list.appendChild(c);open(c,true);renum();var i=c.querySelector("input[type=text]");if(i)i.focus();});renum();})();</script>';
  $h .= mc1_autosave_js();
  $h .= '<div><label for="mc1-addr">Address (all clients)</label><input type="text" id="mc1-addr" name="client_address" value="' . $e($job['client_address'] ?? '') . '" placeholder="Street, city, state, zip" style="width:100%;box-sizing:border-box"></div>';
  return $h;
}
// Why an email cannot be a client's, or ''. $taken: the emails already given to earlier clients on this save.
function mc1_email_problem($em, array $taken){
  if (!mc1_valid($em)) return 'it did not look right';
  if (isset($taken[mc1_norm($em)])) return 'another client on this job already has it. Each person needs their own email to sign in and to sign';
  if (function_exists('user_by_email') && ($ou = user_by_email($em)) && in_array((string)($ou['role'] ?? ''), defined('PORTAL_ADMIN_ROLES') ? PORTAL_ADMIN_ROLES : ['owner', 'staff', 'sales'], true)) return 'it is an office login. A client needs their own email to sign in and to sign';
  return '';
}
// The Job details save. Returns a note for the "saved" message.
function mc1_save_post(&$job, $post){
  if (!mc1_on_job($job) || empty($post['mc1_form']) || !is_array($post['mc1_c'] ?? null)) return '';
  $old = mc1_clients($job); $byId = []; foreach ($old as $c) $byId[$c['id']] = $c;
  $seq = $old ? mc1_seq($job, $old) : (int)($job['clients_seq'] ?? 0); $list = []; $taken = []; $notes = []; $over = 0; $added = []; $used = [];
  $GLOBALS['MC1_NEWIDS'] = []; $GLOBALS['MC1_KEPT'] = []; $GLOBALS['MC1_REFILL'] = []; $GLOBALS['MC1_BEHIND'] = false;
  $pgId = (!empty($post['mc1_auto']) && is_string($post['mc1_page'] ?? null) && preg_match('/^[a-z0-9]{8,24}$/', $post['mc1_page'])) ? $post['mc1_page'] : '';
  if ($pgId !== '') $job['mc1_last_page'] = $pgId; else unset($job['mc1_last_page']);
  $tmpMap = is_array($job['clients_tmp'] ?? null) ? $job['clients_tmp'] : []; $posted = [];
  foreach ($post['mc1_c'] as $rk => $row){
    if (!is_array($row)) continue;
    $str = fn($k, $max) => trim(mb_substr(is_string($row[$k] ?? null) ? $row[$k] : '', 0, $max));
    $raw = $str('id', 8); $id = $raw; if (!isset($byId[$id]) || isset($used[$id])) $id = '';
    $tmp = $str('tmp', 24); if (!preg_match('/^[a-z0-9]{8,24}$/', $tmp)) $tmp = '';
    // a new row sent again (its answer was lost, or the page was left mid-save): the client it already made
    if ($id === '' && $raw === '' && $tmp !== '' && isset($tmpMap[$tmp]) && isset($byId[(string)$tmpMap[$tmp]]) && !isset($used[(string)$tmpMap[$tmp]])) $id = (string)$tmpMap[$tmp];
    if ($id !== '') $posted[$id] = 1;
    if ($str('rm', 2) === '1') continue;   // taken off: only ever by its own "Take off" (review 6, S1)
    if ($id === '' && preg_match('/^c[1-9][0-9]{0,3}$/', $raw)){   // this client was taken off on another screen: not brought back
      $GLOBALS['MC1_BEHIND'] = true; $notes[] = (($str('name', 120) !== '') ? $str('name', 120) : 'A client') . ' was taken off on another screen, so this change was not kept.'; continue; }
    $c = ['name' => $str('name', 120), 'legal' => $str('legal', 160), 'email' => $str('email', 160), 'phone' => $str('phone', 40),
          'role' => $str('role', 10) === 'contact' ? 'contact' : 'owner', 'msgs' => $str('msgs', 2) !== '0'];
    if ($c['name'] . $c['legal'] . $c['email'] . $c['phone'] === ''){   // an empty row
      if ($id === '') continue;
      // a client whose boxes were all cleared stays as they were: only "Take off this job" takes a client off (review 7, S2)
      $kc = $byId[$id]; $used[$id] = 1; $list[] = $kc; if ($kc['email'] !== '') $taken[mc1_norm($kc['email'])] = 1;
      if (is_string($rk) || is_int($rk)) $GLOBALS['MC1_REFILL'][(string)$rk] = ['name' => $kc['name'], 'legal' => $kc['legal'], 'email' => $kc['email'], 'phone' => $kc['phone']];
      $notes[] = ($kc['name'] !== '' ? $kc['name'] : 'That client') . ' was not cleared: a client needs a name or an email. To take them off, use "Take off this job".';
      continue;
    }
    if ($c['name'] === '' && $c['legal'] !== '') $c['name'] = $c['legal'];   // review 1, B2: the legal name stands in for the name
    if (count($list) >= max(MC1_MAX, count($old))){ $over++; continue; }
    $label = $c['name'] !== '' ? $c['name'] : 'Client ' . (count($list) + 1);
    if ($c['email'] !== '' && ($why = mc1_email_problem($c['email'], $taken)) !== ''){
      $prev = $id !== '' ? (string)$byId[$id]['email'] : '';
      $keep = ($prev !== '' && mc1_email_problem($prev, $taken) === '') ? $prev : '';
      $notes[] = $label . '\'s email was not saved: ' . $why . '.' . ($keep !== '' ? ' The one already saved is kept.' : '');
      $c['email'] = $keep; if (is_string($rk) || is_int($rk)) $GLOBALS['MC1_KEPT'][(string)$rk] = $keep;   // the box shows what is kept
    }
    if ($c['name'] === '' && $c['email'] === '' && $id === ''){ $notes[] = 'A new client with no name was not saved. Add a name.'; continue; }   // review 1, B2 (a client already on the job, phone only, stays: review 2, B1)
    if ($c['email'] !== ''){
      $taken[mc1_norm($c['email'])] = 1;
      $also = [];
      foreach ((array)($job['team'] ?? []) as $tm) if (mc1_norm($tm['email'] ?? '') === mc1_norm($c['email'])) $also[] = 'on the Team tab (' . (trim((string)($tm['name'] ?? '')) ?: 'a team card') . ')';
      if (mc1_norm($job['permit_email'] ?? '') === mc1_norm($c['email'])) $also[] = 'the inspector\'s';
      if ($also) $notes[] = 'Note: ' . $label . '\'s email is also ' . implode(' and ', $also) . '. Whoever uses it sees the client page and can sign as ' . $label . '.';
    }
    if ($id === ''){ $seq++; $id = 'c' . $seq; $added[] = $label; if ($tmp !== '') $tmpMap[$tmp] = $id; }
    if ($raw !== $id && (is_string($rk) || is_int($rk))) $GLOBALS['MC1_NEWIDS'][(string)$rk] = $id;
    $used[$id] = 1;
    $list[] = mc1_one($c, $id);
  }
  if ($over) $notes[] = 'Only ' . max(MC1_MAX, count($old)) . ' clients fit on one job. ' . $over . ' more were not saved.';
  // a client this page did not send at all (added on another screen after the page was drawn) stays, where it was
  foreach ($old as $i => $c) if (!isset($posted[$c['id']]) && !isset($used[$c['id']])){ array_splice($list, min($i, count($list)), 0, [$c]); $used[$c['id']] = 1; $GLOBALS['MC1_BEHIND'] = true; }
  $gone = []; foreach ($old as $c) if (!isset($used[$c['id']])) $gone[] = $c['name'] !== '' ? $c['name'] : ($c['email'] !== '' ? $c['email'] : ($c['phone'] !== '' ? $c['phone'] : 'a client'));
  $job['clients_tmp'] = array_slice($tmpMap, -30, null, true);
  $job['clients_seq'] = $seq;
  mc1_store($job, $list);
  $off = []; foreach ($list as $c) if (!$c['msgs'] && isset($byId[$c['id']]) && $byId[$c['id']]['msgs']) $off[] = $c['id'];
  mc1_drop_texts($job, $off);   // MC1.1: switched to No: nothing more waits to be texted to them
  if (function_exists('log_activity')){
    if ($added) log_activity($job, 'note', 'Added ' . (count($added) > 1 ? 'clients' : 'a client') . ': ' . mc1_and($added), '');
    if ($gone) log_activity($job, 'note', 'Took ' . mc1_and(array_filter($gone)) . ' off this job as ' . (count($gone) > 1 ? 'clients' : 'a client'), '');
  }
  return $notes ? ' (' . implode(' ', $notes) . ')' : '';
}

/* ------------------------------------------------------------------ admin.php: Updates, Share, the portal invite */
// Updates: Client 1's tick box starts ticked only when Client 1 gets messages.
function mc1_c1_default_on($job){ if (!mc1_on_job($job)) return true; $p = mc1_people($job); return !$p || $p[0]['msgs']; }
// Updates: one tick box for each client after Client 1, ticked to start when they get messages.
function mc1_group_row($job){
  $f1 = (string)(mc1_people($job)[0]['first'] ?? '');
  $h = '';
  foreach (array_slice(mc1_people($job), 1) as $p){
    $has = $p['ok'];
    $h .= '<label class="snk ' . ($has ? '' : 'noemail') . '"><input type="checkbox" name="mc1_up[]" value="' . mc1_e($p['id']) . '" ' . ($has ? ($p['msgs'] ? 'checked' : '') : 'disabled') . '>'
        . '<span class="snki"><svg viewBox="0 0 24 24"><path d="M3 11l9-7 9 7"/><path d="M5 10v10h14V10"/><path d="M10 20v-6h4v6"/></svg></span>'
        . '<span><b style="color:var(--forest)">' . mc1_e($p['name'] !== '' ? $p['name'] : 'Client ' . $p['n']) . '</b> <span style="color:#7a5a25;font-weight:600;font-size:13px">&middot; ' . ($p['role'] === 'contact' ? 'Contact' : 'Owner') . '</span>' . ($has ? ' <span class="muted">&middot; ' . mc1_e($p['email']) . '</span>' : '') . '</span>'
        . ($has ? '' : '<span class="no">no email - add under Job details</span>') . '</label>';
  }
  if ($h !== '' && $f1 !== '') $h .= '<div class="muted" style="font-size:14px;margin:-2px 0 8px 46px">Each client gets the same words. Only "Hi ' . mc1_e($f1) . '," changes to their own first name.</div>';
  return $h;
}
function mc1_group_send($job, $post, $subject, $message, $mkPlain, $bd, &$sent, &$names, &$skipped){
  $want = array_filter((array)($post['mc1_up'] ?? []), 'is_string');
  $f1 = (string)(mc1_people($job)[0]['first'] ?? '');
  foreach (array_slice(mc1_people($job), 1) as $p){
    if (!in_array($p['id'], $want, true)) continue;
    $label = ($p['name'] !== '' ? $p['name'] : 'Client ' . $p['n']) . ' (' . ($p['role'] === 'contact' ? 'contact' : 'owner') . ')';
    if (!$p['ok']){ $skipped[] = ($p['name'] !== '' ? $p['name'] : 'Client ' . $p['n']) . ' (no email)'; continue; }
    $url = short_url($job['links']['client'] ?? '');
    $sw = fn($s) => function_exists('tc1_swap_hi') ? tc1_swap_hi($s, $f1, $p['first']) : $s;
    portal_notify($sw($subject), $sw($mkPlain($url, true)), [
      'to' => $p['email'], 'heading' => $bd['name'], 'sub' => 'Project update - ' . $job['name'],
      'intro' => $sw($message), 'cta' => [$url, 'Open your project portal'],
      'note' => 'Everything for your project lives in the portal - documents, updates and messages. This is your private link; it opens straight to your page.',
      'replyto' => 'info@wallabyhomes.com',
    ]);
    $sent++; $names[] = $label;
  }
}
// Share: an "Email this to ..." button for each client after Client 1 (who = their id).
function mc1_share_button($job, $csrf){
  $h = '';
  foreach (array_slice(mc1_people($job), 1) as $p){
    $nm = $p['name'] !== '' ? $p['name'] : 'Client ' . $p['n'];
    if (!$p['ok']){ $h .= ' <span class="muted">add ' . mc1_e($nm) . '\'s email under Job details to send this to them too</span>'; continue; }
    $h .= ' <form method="post" style="display:inline;margin:0" onsubmit="return confirm(\'Email this link to ' . mc1_e(addslashes($p['email'])) . ' now?\');">'
        . '<input type="hidden" name="act" value="share_send"><input type="hidden" name="csrf" value="' . mc1_e($csrf) . '">'
        . '<input type="hidden" name="job" value="' . mc1_e($job['slug']) . '"><input type="hidden" name="who" value="' . mc1_e($p['id']) . '">'
        . '<button class="small" type="submit">Email this to ' . mc1_e($nm) . '</button></form>';
  }
  return $h;
}
function mc1_share_who($job, $lnks, $who){
  $p = mc1_person($job, $who);
  if (!$p || (int)$p['n'] === 1) return null;
  return [$p['ok'] ? $p['email'] : '', $p['name'], (string)($lnks['client'] ?? ''), 'Open your project page',
          'Your quote, your drawings and every document for the job live on that page. The first time, type your email on it and we email you a link that signs you in.'];
}
// The portal invite (Send tab): Client 1 gets the original; then each other client set to get messages.
// Returns the names it went to ('' = none).
function mc1_invite_also($job, $subject, $msg, $url, $bd, $attach, $an){
  $f1 = (string)(mc1_people($job)[0]['first'] ?? ''); $sentTo = [];
  foreach (array_slice(mc1_people($job), 1) as $p){
    if (!$p['ok'] || !$p['msgs']) continue;
    $html = function_exists('tc1_swap_hi') ? tc1_swap_hi($msg, $f1, $p['first']) : $msg;
    $plain = trim(preg_replace('/\n{3,}/', "\n\n", strip_tags(preg_replace('/<(br|\/p|\/div|\/li)\s*\/?\s*>/i', "\n", $html))));
    $setUrl = $url;
    if (function_exists('user_ensure_job_person') && function_exists('user_issue_reset_token')){
      $ju = user_ensure_job_person($p['email'], $p['name'] !== '' ? $p['name'] : 'Client', 'client');
      if ($ju){ $tok = user_issue_reset_token($ju); $setUrl = rtrim(PORTAL_BASE_URL, '/') . '/account.php?reset=' . urlencode($tok); }
    }
    $plain .= "\n\nSet your password (one-time link, a few hours): " . $setUrl . "\nThen open your project page: " . $url;
    $ok = portal_send_attach($p['email'], function_exists('tc1_swap_hi') ? tc1_swap_hi($subject, $f1, $p['first']) : $subject, $html, $plain, [
      'brand' => $bd['name'], 'sub' => 'Your project page - ' . $job['name'], 'cta' => [$setUrl, 'Set your password'],
      'note' => 'This link sets your password once and expires in a few hours. Call the office if you need it resent.',
      'replyto' => 'info@wallabyhomes.com', 'attach' => $attach, 'attach_name' => $an, 'sig' => true,
    ]);
    if ($ok) $sentTo[] = $p['name'] !== '' ? $p['name'] : $p['email'];
  }
  return mc1_and($sentTo);
}
// library_send.php: the brochure, to each other client set to get messages, with their own name in it.
function mc1_library_also($job, $raw, $ctx, $attach, $opts){
  if (!function_exists('lib_mail') || !function_exists('lib_tokens')) return '';
  $sentTo = [];
  foreach (array_slice(mc1_people($job), 1) as $p){
    if (!$p['ok'] || !$p['msgs']) continue;
    $ctx2 = $ctx; $ctx2['client_name'] = $p['name']; unset($ctx2['first_name']);
    $subject = lib_tokens($raw[0], $ctx2); $html = lib_tokens(invite_clean_html($raw[1]), $ctx2);
    if ($subject === '' || trim(strip_tags($html)) === '') continue;
    $plain = trim(preg_replace('/\n{3,}/', "\n\n", strip_tags(preg_replace('/<(br|\/p|\/div|\/li)\s*\/?\s*>/i', "\n", $html))));
    if (!empty($raw[2])) $plain .= "\n\nAttached: " . $raw[2];
    if (!empty($opts['cta'][0])) $plain .= "\n\nYour project page: " . $opts['cta'][0];
    if (lib_mail($p['email'], $subject, $html, $plain, $attach, $opts)) $sentTo[] = $p['name'] !== '' ? $p['name'] : $p['email'];
  }
  return mc1_and($sentTo);
}
// nx_lib.php reminders: each recipient, by their own first name.
function mc1_nx_mail($job, $subject, $html, $plain, $brand){
  return mc1_each($job, fn($p, $fix) => nx_mail($p['email'], $fix($subject), $fix($html), $fix($plain), $brand)) > 0;
}

/* ------------------------------------------------------------------ signing in */
// signin_lib.php si_people(): every client after Client 1 (member = their id), right after Client 1.
function mc1_si_people($job, $out){
  $rows = [];
  foreach (array_slice(mc1_people($job), 1) as $p) if ($p['ok']) $rows[] = ['kind' => 'client', 'role' => 'client', 'name' => $p['name'] !== '' ? $p['name'] : 'Client ' . $p['n'], 'email' => mc1_norm($p['email']), 'member' => $p['id']];
  // Client 1's own row is made by signin_lib from client_email (MC1 keeps that equal to Client 1)
  $out = array_values(array_filter($out, fn($r) => !(($r['kind'] ?? '') === 'client' && ($r['member'] ?? '') !== '')));
  $at = 0; foreach ($out as $i => $r) if (($r['kind'] ?? '') === 'client') $at = $i + 1;
  array_splice($out, $at, 0, $rows);
  return $out;
}
// signin_lib.php si_person_for_link(): which client row a &me=<id> link is for ('' = Client 1's row).
function mc1_si_member($job, $member){
  $member = (string)$member; if ($member === '') return '';
  $p = mc1_person($job, $member);
  return ($p && (int)$p['n'] !== 1) ? $p['id'] : '';
}

/* ------------------------------------------------------------------ contracts and approvals */
// A new contract's signer list: every Owner on deed, with their legal name filled in (Winston can still change it).
function mc1_signers_default($job){
  $s = [];
  foreach (mc1_people($job) as $p) if ($p['role'] === 'owner') $s[] = ['name' => $p['legal'], 'email' => $p['ok'] ? $p['email'] : '', 'hint' => $p['name']];
  if (!$s && ($p = mc1_people($job))) $s[] = ['name' => $p[0]['legal'], 'email' => $p[0]['ok'] ? $p[0]['email'] : '', 'hint' => $p[0]['name']];
  return $s;
}
// The contract form: a "Who signs" tick list above the signer lines; a tick adds that client's line, untick takes it off.
function mc1_signer_picker_html($job){
  if (!mc1_on_job($job)) return '';
  $people = mc1_people($job); if (count($people) < 2) return '';
  $data = array_map(fn($p) => ['name' => $p['legal'] !== '' ? $p['legal'] : '', 'hint' => $p['name'], 'email' => $p['ok'] ? $p['email'] : ''], $people);
  $h = mc1_css() . '<div class="mc1-pick" data-mc1-pick data-mc1-signpick style="margin:0 0 12px"><div class="mc1-ph"><span class="mc1-lb">Who signs this agreement</span></div>';
  foreach ($people as $i => $p){
    $h .= '<label class="mc1-pr"><input type="checkbox" data-mc1-si="' . $i . '"' . ($p['ok'] ? '' : ' disabled') . '><span class="mc1-t"><b>' . mc1_e($p['legal'] !== '' ? $p['legal'] : ($p['name'] !== '' ? $p['name'] : 'Client ' . $p['n'])) . '</b>'
        . '<small>' . mc1_e(($p['role'] === 'contact' ? 'Contact only' : 'Owner on deed') . ($p['legal'] === '' ? ' · no legal name on Job details yet' : '') . ($p['ok'] ? '' : ' · no email on Job details')) . '</small></span></label>';
  }
  $h .= '</div><script>(function(){var w=document.currentScript.previousElementSibling,P=' . json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';'
     . 'function sg(){return window.MC1_SG?window.MC1_SG.list():[];}function low(s){return String(s||"").trim().toLowerCase();}'
     . 'function sync(){var l=sg();[].forEach.call(w.querySelectorAll("[data-mc1-si]"),function(c){var p=P[+c.getAttribute("data-mc1-si")];c.checked=!!p.email&&l.some(function(s){return low(s.email)===low(p.email);});});}'
     . 'w.addEventListener("change",function(e){var c=e.target;if(!c.hasAttribute("data-mc1-si")||!window.MC1_SG)return;var p=P[+c.getAttribute("data-mc1-si")],l=sg().filter(function(s){return (s.name||s.email)&&low(s.email)!==low(p.email);});'
     . 'if(c.checked)l.push({name:p.name,email:p.email,hint:p.hint});window.MC1_SG.set(l);});'
     . 'if(window.MC1_SG)sync();else document.addEventListener("DOMContentLoaded",sync);document.addEventListener("input",function(e){if(e.target.closest&&e.target.closest("#signers"))sync();});document.addEventListener("click",function(e){if(e.target.closest&&e.target.closest("#signers"))setTimeout(sync,0);});})();</script>';
  return $h;
}
// "Request client approval" on a file: who signs (ticked to start: every Owner on deed).
function mc1_sigreq_picker_html($job){
  if (!mc1_picker_wanted($job)) return '';   // two or more clients, or one set to "Gets messages: No" (review 1, S2)
  $people = mc1_people($job);
  $h = mc1_css() . '<div class="mc1-pick" data-mc1-pick style="margin:0 0 8px"><input type="hidden" name="mc1_form" value="1"><div class="mc1-ph"><span class="mc1-lb">Who signs</span><button type="button" class="mc1-all" data-mc1-all>Tick everyone</button></div>';
  foreach ($people as $p) $h .= '<label class="mc1-pr"><input type="checkbox" name="mc1_sign[]" value="' . mc1_e($p['id']) . '"' . ($p['role'] === 'owner' && $p['ok'] ? ' checked' : '') . ($p['ok'] ? '' : ' disabled') . '>'
      . '<span class="mc1-t"><b>' . mc1_e($p['name'] !== '' ? $p['name'] : 'Client ' . $p['n']) . '</b><small>' . mc1_e(($p['role'] === 'contact' ? 'Contact only' : 'Owner on deed') . ($p['ok'] ? '' : ' · no email on Job details')) . '</small></span></label>';
  return $h . '</div>';
}
// admin.php item_sigreq: the people ticked become the file's signers (each signs their own line), and only they are
// emailed and texted. Returns the signer list ([] = the old single approval, as before MC1).
function mc1_sigreq_signers($job, $post){
  if (!mc1_picker_wanted($job) || empty($post['mc1_form'])) return [];
  $want = array_filter((array)($post['mc1_sign'] ?? []), 'is_string'); $s = []; $ids = [];
  foreach (mc1_people($job) as $p) if ($p['ok'] && in_array($p['id'], $want, true)){ $s[] = ['name' => $p['legal'] !== '' ? $p['legal'] : $p['name'], 'email' => $p['email'], 'cid' => $p['id']]; $ids[] = $p['id']; }
  mc1_pick_set($job, $ids);
  return count(mc1_people($job)) >= 2 ? $s : [];   // one client: the single approval as before, emailed to them when ticked
}
// The message after "Request client approval" on an MC1 job: who was emailed, or that nobody was.
function mc1_sigreq_flash($job){
  if (!mc1_on_job($job)) return '';
  $to = array_values(array_filter(mc1_recipients($job), fn($p) => $p['ok']));
  if (!$to) return 'Approval requested. The client page now shows a sign-off box under this document. Nobody with an email was ticked, so no email went.';
  return 'Approval requested. The client page now shows a sign-off box under this document, and ' . mc1_and(array_map(fn($p) => $p['name'] !== '' ? $p['name'] : $p['email'], $to)) . (count($to) > 1 ? ' were' : ' was') . ' emailed a link to it.';
}
// ct1.php: the client numbers a text choice may be posted for (Client 3 and on on an MC1 job; 1 and 2 as before).
function mc1_ct1_ns($job){
  if (!mc1_on_job($job) || !function_exists('ct1_people')) return ['1', '2'];
  return array_values(array_map(fn($q) => (string)$q['n'], ct1_people($job)));
}
// job.php, a file approval with several signers: the signed-in client's own line is chosen for them...
function mc1_own_line_idx($job, $signers){
  if (!mc1_on_job($job) || !function_exists('current_user')) return null;
  $u = current_user(); $me = mc1_norm($u['email'] ?? ''); if ($me === '' || !empty($u['passcode'])) return null;
  foreach ((array)$signers as $i => $s) if (mc1_norm($s['email'] ?? '') === $me) return (int)$i;
  return null;
}
// ...and a client cannot sign another client's line (contracts have their own 6-digit-code check).
function mc1_sign_own_line($job, $it, $post){
  if (!mc1_on_job($job) || !is_array($it) || empty($it['signers']) || !empty($it['contract']) || !function_exists('current_user')) return '';
  $u = current_user(); if (!$u || !empty($u['passcode']) || in_array((string)($u['role'] ?? ''), defined('PORTAL_ADMIN_ROLES') ? PORTAL_ADMIN_ROLES : ['owner', 'staff', 'sales'], true)) return '';
  $me = mc1_norm($u['email'] ?? ''); $idx = (int)($post['signer'] ?? -1);
  $line = mc1_norm($it['signers'][$idx]['email'] ?? '');
  if ($line === '' || $line === $me || !mc1_is_client_email($job, $me)) return '';
  $who = trim((string)($it['signers'][$idx]['name'] ?? '')) ?: 'That person';
  return $who . ' signs this from their own email link. You are signed in as ' . ($u['name'] ?? $u['email'] ?? 'someone else') . '. Pick your own name to sign.';
}
// The signers of an agreement grouped by the inbox their email goes to ('me' = that client's id for their own link).
function mc1_signer_groups($job, $it){
  if (!function_exists('cx4_signers')) return [];
  $c1 = trim((string)($job['client_email'] ?? '')); $g = [];
  foreach (cx4_signers($it, $job) as $s){
    $p = mc1_person_by_email($job, $it['signers'][$s['idx']]['email'] ?? '');
    $em = $p ? $p['email'] : $c1;
    if (!mc1_valid($em)) continue;
    $k = mc1_norm($em);
    $me = $p ? $p['id'] : (string)(mc1_people($job)[0]['id'] ?? 'c1');
    if (!isset($g[$k])) $g[$k] = ['email' => $em, 'names' => [], 'idxs' => [], 'left' => [], 'me' => $me];
    $g[$k]['names'][] = $s['name']; $g[$k]['idxs'][] = (int)$s['idx'];
    if (empty($s['ap'])) $g[$k]['left'][] = $s;
  }
  return $g;
}
// cx4_release_notify(): each signer inbox gets its own "Please sign", with its own link, even when only one client
// signs (TC1 sent a lone signer's email to Client 1). null = nothing for MC1 to do (the original email runs).
function mc1_release_notify($job, $cid, $ver, $days){
  if (!function_exists('cx4_find_item')) return null;
  $hit = cx4_find_item($job, $cid, $ver); if (!$hit) return null;
  $it = $job['sections'][$hit[0]]['items'][$hit[1]];
  $groups = mc1_signer_groups($job, $it);
  if (!$groups) return null;
  $b = function_exists('job_brand') ? job_brand($job) : ['name' => 'Wallaby'];
  $title = cx4_title($it); $signers = cx4_signers($it, $job);
  $all = cx4_names_and(array_map(fn($s) => $s['name'], $signers));
  $until = date('M j', strtotime('+' . max(1, (int)$days) . ' days'));
  $nTicks = function_exists('cx_ack_items') ? count(cx_ack_items($cid)) : 0;
  $many = count($groups) > 1; $any = false;
  foreach ($groups as $grp){
    $hi = cx4_names_and(array_map('cx4_first', $grp['names'])) ?: 'there';
    $url = function_exists('tc1_room_url_for') ? tc1_room_url_for($job, $it, $grp) : cx4_room_url($job, $cid, $ver);
    $parts = [cx4_email_p('Hi ' . cx4_h($hi) . '. Your ' . cx4_h($title) . ' is ready on your project page. Please sign it by <b>' . cx4_h($until) . '</b>. It takes about 10 minutes.'), cx4_email_steps($nTicks)];
    if (count($signers) > 1) $parts[] = cx4_email_p('<span style="color:#6b6f64">Everyone on the agreement signs: ' . cx4_h($all) . '.' . ($many ? ' You each sign on your own phone or computer, whenever suits you. When you sign, a 6-digit code comes to your own email.' : '') . '</span>');
    if (count($signers) > 1) $parts[] = cx4_email_chips($signers);
    $html = cx4_email_html($b['name'] ?? 'Wallaby', 'Please sign your ' . $title, $parts, [$url, 'Read and sign']);
    $text = "Hi $hi.\n\nYour $title is ready on your project page. Please sign it by $until. It takes about 10 minutes: read it, " . ($nTicks ? "tick $nTicks boxes, " : '') . "then sign.\n"
          . (count($signers) > 1 ? "\nEveryone on the agreement signs: $all." . ($many ? ' You each sign on your own phone or computer, whenever suits you. When you sign, a 6-digit code comes to your own email.' : '') . "\n" : '')
          . "\nRead and sign: $url\n\nQuestions? Call the office at " . CX4_OFFICE_TEL . '.';
    if (cx4_mail($grp['email'], 'Please sign your ' . $title, $html, $text, $b['name'] ?? 'Wallaby')) $any = true;
  }
  return $any;
}
// Fully signed: the signed copy to every signer who is a client, and every client set to get messages (once each).
function mc1_signed_to($job, $it, $to1){
  $o = [];
  $add = function($e) use (&$o){ $e = trim((string)$e); if (mc1_valid($e) && !isset($o[mc1_norm($e)])) $o[mc1_norm($e)] = $e; };
  foreach ((array)($it['signers'] ?? []) as $s){ $p = mc1_person_by_email($job, $s['email'] ?? ''); if ($p) $add($p['email']); }
  foreach (mc1_people($job) as $p) if ($p['msgs'] && $p['ok']) $add($p['email']);
  if (!$o) $add($to1);
  return array_values($o);
}

/* ------------------------------------------------------------------ the office screens and bids */
function mc1_shell_cfg($job){
  $p = mc1_people($job); if (count($p) < 2) return [];
  $more = []; foreach (array_slice($p, 2) as $q) $more[] = ['name' => $q['name'], 'tel' => $q['phone'], 'email' => $q['ok'] ? $q['email'] : ''];
  return ['client2' => $p[1]['name'], 'client2Tel' => $p[1]['phone'], 'client2Email' => $p[1]['ok'] ? $p[1]['email'] : '', 'clientsMore' => $more];
}
function mc1_jobs_row($j){
  $p = mc1_people($j); if (count($p) < 2) return [];
  $more = []; foreach (array_slice($p, 2) as $q) $more[] = ['name' => $q['name'], 'phone' => $q['phone'], 'email' => $q['ok'] ? $q['email'] : ''];
  return ['client2' => $p[1]['name'], 'phone2' => $p[1]['phone'], 'email2' => $p[1]['ok'] ? $p[1]['email'] : '', 'more' => $more];
}
// Bids to trade partners: every client's name, legal name, email and phone are private.
function mc1_bid_src($job){ $o = []; foreach (array_slice(mc1_people($job), 1) as $p) $o[] = $p['name']; foreach (mc1_people($job) as $p) $o[] = $p['legal']; return array_values(array_filter($o)); }
function mc1_bid_emails($job){ $o = []; foreach (mc1_people($job) as $p) if ($p['email'] !== '') $o[] = $p['email']; return $o; }
// every client's phone after Client 1, except the one TC1 already checks (client2_phone): so a Client 3 who moved up to
// Client 2 before the next save is still covered (review 4, nit 1)
function mc1_bid_phones($job){ $t2 = preg_replace('/\D/', '', (string)($job['client2_phone'] ?? '')); $o = []; foreach (array_slice(mc1_people($job), 1) as $p){ $d = preg_replace('/\D/', '', $p['phone']); if (strlen($d) >= 7 && $d !== $t2) $o[] = $d; } return $o; }
// The client home (CP2a): greet the person signed in.
function mc1_viewer_first($job, $fallback){
  if (!mc1_on_job($job) || !function_exists('tc1_viewer')) return $fallback;
  $v = tc1_viewer($job); return ($v && $v['first'] !== '') ? $v['first'] : $fallback;
}

/* ------------------------------------------------------------------ the crew site card, on its own page */
// Which tab of the job the "Site for the Crew app" card is printed on. On an MC1 job it has its own page (tab=site),
// so Job details has no map-pin box on it (the assistant's browser reads a PIN box as a password box).
function mc1_site_tab($job){ return mc1_on_job($job) ? 'site' : 'setup'; }
function mc1_site_link_html($job){
  if (!mc1_on_job($job) || !function_exists('crew_enabled') || !crew_enabled() || !function_exists('crew_can_see') || !crew_can_see() || !function_exists('wk_site')) return '';
  $s = wk_site($job);
  $state = $s ? 'Set: ' . ($s['address'] !== '' ? $s['address'] : ($s['lat'] . ', ' . $s['lng'])) . ', ' . (int)($s['radius'] ?? 80) . ' m circle.' . (trim((string)($s['note'] ?? '')) !== '' ? ' A note for the crew is saved.' : '') : 'Not set yet. The Crew app shows this job once the site is set.';
  return '<div style="background:#fbf9f4;border:1px solid #e0d8c8;border-radius:12px;padding:14px 16px;margin:14px 0;display:flex;align-items:center;gap:14px;flex-wrap:wrap">'
       . '<div style="flex:1 1 260px"><div class="ct" style="font-size:17px">Site for the Crew app</div><div class="muted" style="font-size:14px;margin-top:2px">' . mc1_e($state) . '</div></div>'
       . '<a class="btn ghost small" style="min-height:44px;display:inline-flex;align-items:center" href="admin.php?job=' . rawurlencode((string)$job['slug']) . '&amp;tab=site">Open the crew site page</a></div>';
}
function mc1_site_page_html($job){
  if (!mc1_on_job($job)) return '';
  return '<div class="abar gray" style="margin-top:4px"><span class="ico">&#128205;</span>Site for the Crew app</div>'
       . '<p style="margin:8px 0 12px"><a href="admin.php?job=' . rawurlencode((string)$job['slug']) . '&amp;tab=setup" style="display:inline-flex;align-items:center;min-height:44px;color:#2c6437;font-weight:500;text-decoration:none">&larr; Back to Job details</a></p>'
       . '<div id="mc1-site-slot"></div>'
       . ((!function_exists('crew_enabled') || !crew_enabled()) ? '<p class="muted">The Crew app is switched off on this portal.</p>' : '');
}

/* ------------------------------------------------------------------ install step 2: write every job's list */
// Reads every job; with $write, writes `clients` (and clients_seq) onto each job that has none, through the portal's
// own locked job write. Returns counts only (never a job's name or a client's details).
function mc1_migrate_all($write){
  $r = ['jobs' => 0, 'one' => 0, 'two' => 0, 'none' => 0, 'had_list' => 0, 'written' => 0, 'lost' => 0, 'failed' => 0, 'gone' => 0];
  foreach ((array)jobs_index() as $slug){
    if (!is_string($slug)) continue;
    $job = load_job($slug); if (!is_array($job)) continue;
    $r['jobs']++;
    $list = mc1_clients($job); $n = count($list);
    if ($n === 0) $r['none']++; elseif ($n === 1) $r['one']++; else $r['two']++;
    if (is_array($job['clients'] ?? null) && $job['clients']){
      // a job that already has a list is not written. Count, for the record, stored clients that another screen
      // replaced or took off while MC1 was in test mode (review 3, S2: Client 3 moving up to Client 2 is not a loss)
      $r['had_list']++; $ids = array_column($list, 'id');
      foreach ($job['clients'] as $c) if (is_array($c) && is_scalar($c['id'] ?? '') && preg_match('/^c[1-9][0-9]{0,3}$/', (string)($c['id'] ?? '')) && !in_array((string)$c['id'], $ids, true)) $r['gone']++;
      continue;
    }
    // nothing lost: the list gives back exactly the old keys
    $copy = $job; mc1_store($copy, $list);
    foreach (['client', 'client_email', 'client_phone', 'client2', 'client2_email', 'client2_phone'] as $k) if (trim((string)($job[$k] ?? '')) !== trim((string)($copy[$k] ?? ''))) { $r['lost']++; break; }
    if (!$write || !$n) continue;
    $ok = function_exists('cph_job_write') ? cph_job_write($slug, function(&$j){ if (is_array($j['clients'] ?? null) && $j['clients']) return false; $l = mc1_clients($j); if (!$l) return false; mc1_store($j, $l); return true; }) : false;
    $back = load_job($slug);
    if ($ok && is_array($back['clients'] ?? null) && count($back['clients']) === $n) $r['written']++; else $r['failed']++;
  }
  return $r;
}

} // function_exists guard
