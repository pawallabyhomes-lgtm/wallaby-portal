<?php
// signin_lib.php (pack SIGNIN, 2026-10-15) - "Email me my link": how a client, a team member or an inspector gets
// into their project page, and how a client proves who they are when they sign.
//
// Why: since the sign-in wall went up (about 1 Sep 2026) every project page asked for a password. Clients got an
// automatic "set your password" email; team members never did, nothing was ever created for them, and the Logins
// screen could not make a Team login either. Nobody on a team card has opened a team page since 31 Aug.
//
// How it works now (Winston's pick A, 15 Oct):
//   - the sign-in screen asks for one thing, the email on file. If it matches the client, a team card or the
//     inspector on that job, a one-time link goes to that email. The link signs them in and this device stays
//     signed in (a signed cookie, 400 days). No password to make, forget or reset.
//   - a personal link (client link, a team member's own link, the inspector link) emails the link by itself the
//     first time it is opened with nobody signed in, once a day, so most people never type anything.
//   - office logins (owner, staff, sales) keep their passwords; the password form is still on the screen, folded.
//   - signing: before a signature is taken, a 6-digit code is emailed to the signer's address and typed in.
//     The certificate records it ("Identity check"). That is the same method the e-signature services use.
//   - what used to vanish is now written down: someone opening a link and not getting in is on the job's Activity
//     (once per 30 min per page), an email nobody on the job uses gets an Activity line, an email to the owner
//     (once a day per address) and a to-do on Today.
//
// Nothing here grants access the link keys did not already grant: the link kind (client / team / inspector) still
// comes from the key in the address, and job_user_allowed() still decides whether this person may open this page.

const SI_LINK_MINUTES = 60;       // a sign-in link works once, for an hour
const SI_CODE_MINUTES = 10;       // a signing code works for 10 minutes
const SI_CODE_TRIES   = 5;        // wrong codes before a new one is needed
const SI_REMEMBER_DAYS = 400;     // how long a device stays signed in
const SI_AUTO_HOURS   = 24;       // a personal link emails its sign-in link by itself at most this often

function si_on(){ return !(defined('PORTAL_SIGNIN_OFF') && PORTAL_SIGNIN_OFF); }   // off switch: define('PORTAL_SIGNIN_OFF', true) in config.php

function si_dir(){
  $d = DATA_DIR . '/.signin';
  if (!is_dir($d)) @mkdir($d, 0700, true);
  if (!is_file($d . '/index.html')) @file_put_contents($d . '/index.html', '');
  if (mt_rand(1, 50) === 1) foreach (glob($d . '/*.json') ?: [] as $old) if (filemtime($old) < time() - 2 * 86400) @unlink($old);   // sweep, now and then
  return $d;
}
// A random secret of its own, made once (never derived from the owner passcode: a signed cookie in a client's browser must not be a way to guess it).
function si_secret(){
  static $k = null; if ($k !== null) return $k;
  $f = si_dir() . '/secret';
  if (!is_file($f) || filesize($f) < 32){ @file_put_contents($f, bin2hex(random_bytes(32)), LOCK_EX); @chmod($f, 0600); }
  $k = (string)@file_get_contents($f);
  if (strlen($k) < 32) $k = hash('sha256', __DIR__ . '|' . (defined('PORTAL_PASSCODE') ? (string)PORTAL_PASSCODE : '') . '|wp-signin-fallback');   // the folder is not writable: still works, less good
  return $k;
}
function si_https(){ return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443); }
function si_norm($e){ return strtolower(trim((string)$e)); }
function si_ip(){ $ip = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ($_SERVER['REMOTE_ADDR'] ?? '0')); return preg_match('/^[0-9a-fA-F:.]+$/', $ip) ? $ip : '0'; }   // behind Cloudflare every visitor shares a few edge addresses
// A small counter on disk: true while under $max hits in $window seconds for $key.
function si_hit($key, $max, $window){
  $f = si_dir() . '/h-' . hash('sha256', $key) . '.json';
  $now = time();
  $d = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
  if (!is_array($d) || $now - (int)($d['first'] ?? 0) > $window) $d = ['first' => $now, 'n' => 0];
  $d['n'] = (int)$d['n'] + 1;
  @file_put_contents($f, json_encode($d), LOCK_EX);
  return $d['n'] <= $max;
}
function si_first($name){ $w = preg_split('/\s+/', trim((string)$name)); return (string)($w[0] ?? ''); }
// m•••@gmail.com - enough to recognise your own address, not enough to learn someone else's
function si_mask($email){
  $email = si_norm($email); $at = strpos($email, '@');
  if ($at === false) return '';
  $u = substr($email, 0, $at); $d = substr($email, $at);
  $dm = preg_replace('/^(@.)[^.]*(\.[^.]+)$/', '$1•••$2', $d);
  return (strlen($u) <= 1 ? $u : $u[0] . str_repeat('•', min(5, max(2, strlen($u) - 1)))) . $dm;
}
function si_office_tel(){ return defined('CX4_OFFICE_TEL') ? CX4_OFFICE_TEL : '629-231-1117'; }

// ---------------------------------------------------------------- who is on a job

// Everyone a link can be emailed to: the client, each team card with an email, the inspector.
// kind: client | team | inspector. role: the users.json role for that person. member: the team card id.
function si_people($job){
  // CORE3: the rulebook's one list (core/access.php acc_job_people), less the crew list (no sign-in link) and cards
  // whose role is missing (they open nothing). The same rows, in the same order, as the old copy below.
  if (function_exists('acc_job_people')){
    $rows = [];
    foreach (acc_job_people($job) as $p) if (in_array($p['kind'], ['client', 'team', 'inspector'], true))
      $rows[] = ['kind' => $p['kind'], 'role' => $p['role'], 'name' => $p['name'], 'email' => $p['email'], 'member' => $p['member']];
    return $rows;
  }
  $out = [];
  $ce = si_norm($job['client_email'] ?? '');
  if ($ce !== '' && filter_var($ce, FILTER_VALIDATE_EMAIL)) $out[] = ['kind' => 'client', 'role' => 'client', 'name' => trim((string)($job['client'] ?? '')) ?: 'Client', 'email' => $ce, 'member' => ''];
  if (function_exists('tc1_si_people')) $out = tc1_si_people($job, $out);   // TC1: Client 2 (member c2)
  foreach (($job['team'] ?? []) as $tm){
    $e = si_norm($tm['email'] ?? '');
    if ($e === '' || !filter_var($e, FILTER_VALIDATE_EMAIL)) continue;
    $pg = function_exists('rl1_page') ? rl1_page($tm) : 'team';   // RL1: a card whose role opens the inspector page; a missing role opens nothing
    if ($pg === 'none') continue;
    $k = $pg === 'inspector' ? 'inspector' : 'team';
    $out[] = ['kind' => $k, 'role' => $k, 'name' => trim((string)($tm['name'] ?? '')) ?: ($k === 'inspector' ? 'Inspector' : 'Team member'), 'email' => $e, 'member' => (string)($tm['id'] ?? '')];
  }
  $pe = si_norm($job['permit_email'] ?? '');
  if ($pe !== '' && filter_var($pe, FILTER_VALIDATE_EMAIL)) $out[] = ['kind' => 'inspector', 'role' => 'inspector', 'name' => 'Inspector / permitting', 'email' => $pe, 'member' => ''];
  return $out;
}
// The people on this job who use this email (a client can also be on the team card; both come back).
function si_match($job, $email){
  $email = si_norm($email); if ($email === '') return [];
  return array_values(array_filter(si_people($job), fn($p) => $p['email'] === $email));
}
// The person a link of this kind is for, when the link itself says who (client link, a personal team link, inspector link).
function si_person_for_link($job, $kind, $member = ''){
  if ($kind === 'inspector'){
    // RL1: several people can be on the inspector page. Their own link names them (&me=<card id>); the old permitting
    // address has no card (''). The shared inspector link with nobody named is only one person's when one person is on it.
    $ins = array_values(array_filter(si_people($job), fn($p) => $p['kind'] === 'inspector'));
    foreach ($ins as $p) if ($p['member'] === (string)$member) return $p;
    return ((string)$member === '' && count($ins) === 1) ? $ins[0] : null;
  }
  foreach (si_people($job) as $p){
    if ($kind === 'client' && $p['kind'] === 'client' && (!function_exists('tc1_on') || (string)$p['member'] === (function_exists('mc1_on_job') && mc1_on_job($job) ? mc1_si_member($job, (string)$member) : ((string)$member === 'c2' ? 'c2' : '')))) return $p;   // TC1: me=c2 is Client 2
    if ($kind === 'team' && $p['kind'] === 'team' && $member !== '' && $p['member'] === $member) return $p;
  }
  return null;
}
// The address of the page this person opens, with the right key.
function si_page_url($job, $person){
  $slug = rawurlencode((string)($job['slug'] ?? ''));
  $base = rtrim(PORTAL_BASE_URL, '/') . '/' . $slug;
  switch ($person['kind']){
    case 'client': return $base . '?k=' . urlencode((string)($job['clientkey'] ?? ''));
    case 'inspector': return $base . '?p=' . urlencode((string)($job['permitkey'] ?? '')) . ($person['member'] !== '' ? '&me=' . urlencode($person['member']) : '');   // RL1: their own inspector link
    default: return $base . '?t=' . urlencode((string)($job['teamkey'] ?? '')) . ($person['member'] !== '' ? '&me=' . urlencode($person['member']) : '');
  }
}
function si_page_label($kind){ return $kind === 'client' ? 'project page' : ($kind === 'inspector' ? 'permitting page' : 'team page'); }
function si_page_button($kind){ return $kind === 'client' ? 'Open my project page' : ($kind === 'inspector' ? 'Open the permitting page' : 'Open the team page'); }

// The users.json record for this person, made if it is new. A link person never needs a password: must_change is
// cleared so account.php never traps them, and a password they choose later still works on the folded form.
function si_user_for($person){
  if (!function_exists('user_ensure_job_person')) return null;
  $have = user_by_email($person['email']);
  // a login keeps the role it was made with (the engineer on one job can be the inspector's contact on another; job_user_allowed checks the email either way)
  $u = user_ensure_job_person($person['email'], $person['name'], ($have && in_array($have['role'] ?? '', PORTAL_JOB_ROLES, true)) ? $have['role'] : $person['role']);
  if (!$u) return null;
  if (!empty($u['must_change']) && empty($u['hash'])){
    user_update($u['id'], function($f){ if (empty($f['hash'])) $f['must_change'] = false; $f['link_user'] = true; return $f; });
    $u = user_by_id($u['id']);
  }
  return $u;
}

// ---------------------------------------------------------------- one-time sign-in links

// An office login (owner, staff, sales) never gets a link: they sign in with their password. A link in an inbox must not be an owner login.
function si_is_office($u){ return $u && in_array($u['role'] ?? '', PORTAL_ADMIN_ROLES, true); }
function si_token_issue($u, $job, $person){
  if (si_is_office($u)) return '';
  $token = bin2hex(random_bytes(32));
  $rec = ['uid' => (string)$u['id'], 'slug' => (string)($job['slug'] ?? ''), 'kind' => $person['kind'], 'member' => $person['member'],
          'exp' => time() + SI_LINK_MINUTES * 60, 'ip' => si_ip(), 'made' => time()];
  @file_put_contents(si_dir() . '/t-' . hash('sha256', $token) . '.json', json_encode($rec), LOCK_EX);
  return $token;
}
function si_token_file($token){
  $token = preg_replace('/[^a-f0-9]/', '', strtolower((string)$token));
  return strlen($token) === 64 ? si_dir() . '/t-' . hash('sha256', $token) . '.json' : '';
}
// Looks at a token without spending it (the landing page's GET). null when it is unknown or has run out.
function si_token_peek($token){
  $f = si_token_file($token); if ($f === '' || !is_file($f)) return null;
  $rec = json_decode((string)file_get_contents($f), true);
  return (is_array($rec) && time() <= (int)($rec['exp'] ?? 0)) ? $rec : null;
}
// Spends a token: the file is claimed by rename first, so two requests at the same moment cannot both win.
function si_token_take($token){
  $f = si_token_file($token); if ($f === '' || !is_file($f)) return null;
  $claim = $f . '.' . bin2hex(random_bytes(4)) . '.used';
  if (!@rename($f, $claim)) return null;
  $rec = json_decode((string)file_get_contents($claim), true);
  @unlink($claim);
  if (!is_array($rec) || time() > (int)($rec['exp'] ?? 0)) return null;
  return $rec;
}
function si_link_url_for($u, $job, $person){
  $t = si_token_issue($u, $job, $person);
  return $t === '' ? '' : rtrim(PORTAL_BASE_URL, '/') . '/signin.php?t=' . $t;
}
// For other code (the website's /login/ page): the sign-in link for this job's client, or $fallback if that is not possible.
function si_link_url($job, $kind = 'client', $member = '', $fallback = ''){
  if (!si_on()) return $fallback;
  $p = si_person_for_link($job, $kind, $member); if (!$p) return $fallback;
  $u = si_user_for($p); if (!$u || si_is_office($u)) return $fallback;
  $url = si_link_url_for($u, $job, $p);
  return $url === '' ? $fallback : $url;
}

// Emails this person their sign-in link. $how: 'asked' (they typed their email), 'auto' (their own link was opened),
// 'office' (Winston pressed Send). Returns '' on success or a short reason.
function si_send_link($job, $person, $how = 'asked'){
  if (!si_on()) return 'off';
  $u = si_user_for($person); if (!$u) return 'no account';
  if (empty($u['active'])) return 'turned off';
  if (si_is_office($u)) return 'office';   // an office address on a job (a test copy, or Winston on a team card): the office signs in with its password
  if ($how !== 'office'){
    // 3 links an hour and 6 a day to any one address, whoever asks; the office's own button is not counted
    if (!si_hit('link-h|' . $person['email'], 3, 3600) || !si_hit('link-d|' . $person['email'], 6, 86400)) return 'rate';
    if (function_exists('portal_reset_rate_ok') && !portal_reset_rate_ok($person['email'], si_ip())) return 'rate';
  }
  $url = si_link_url_for($u, $job, $person);
  if ($url === '') return 'office';
  $b = job_brand($job);
  $first = si_first($person['name']);
  $label = si_page_label($person['kind']);
  $intro = ($first !== '' && $person['kind'] !== 'inspector' ? "Hi $first,\n\n" : '')
         . "Here is your link to the $label for {$job['name']}.\n\n"
         . "It works once, for " . SI_LINK_MINUTES . " minutes. Open it on the phone or computer you will use, and that device stays signed in. No password to remember.";
  $plain = $intro . "\n\n" . si_page_button($person['kind']) . ": $url\n\nIf you did not ask for this, ignore it. The link only opens your own page.";
  $sent = portal_notify('Your link to ' . $job['name'], $plain, [
    'to' => $person['email'],
    'from' => function_exists('portal_from_office') ? portal_from_office() : null,
    'replyto' => 'info@wallabyhomes.com',
    'heading' => $b['name'] ?? 'Wallaby Homes',
    'sub' => 'Your ' . $label,
    'intro' => $intro,
    'cta' => [$url, si_page_button($person['kind'])],
    'note' => 'If you did not ask for this, ignore it. The link only opens your own page. Questions? Call the office at ' . si_office_tel() . '.',
    'sig' => $person['kind'] === 'client',
  ]);
  if ($sent === false) return 'mail';
  user_update($u['id'], function($f) use ($job){ $f['link_sent'] = (array)($f['link_sent'] ?? []); $f['link_sent'][(string)$job['slug']] = time(); $f['link_sent_last'] = time(); return $f; });
  job_update($job['slug'], function(&$j) use ($person, $how){
    $why = $how === 'auto' ? 'their link was opened with nobody signed in' : ($how === 'office' ? 'sent from the Logins screen' : 'they asked for it on the sign-in screen');
    log_activity($j, 'send', 'Sign-in link emailed to ' . $person['name'] . ' (' . si_page_label($person['kind']) . ') - ' . $why, $how === 'office' ? '' : 'Portal');
    return true;
  });
  return '';
}

// Someone typed an email on the sign-in screen. Same answer on screen whatever happened; the owner learns the rest.
function si_request_link($job, $kind, $typed){
  $email = si_norm($typed);
  $shown = $email !== '' ? $email : 'that address';
  $msg = "If $shown is on this project, your link is on its way. Check spam too. The link works once and only opens your own page.";
  if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) return $msg;
  if (function_exists('user_lockout_check')){ /* the password lockout is separate; links have their own rate limit */ }
  $hits = si_match($job, $email);
  if (!$hits){
    // CORE3: on a Team tab card whose role is missing: say so, not "not on this job"
    $roleGone = function_exists('acc_job_people') && array_filter(acc_job_people($job), fn($p) => $p['kind'] === 'none' && $p['email'] === $email);
    si_note_unknown($job, $kind, $email, (bool)$roleGone);
    return $msg;
  }
  // prefer the person whose kind matches the link they are holding; else the first match
  $pick = null; foreach ($hits as $h){ if ($h['kind'] === $kind || ($kind === 'crew' && $h['kind'] === 'team')) { $pick = $h; break; } }
  if (!$pick) $pick = $hits[0];
  si_send_link($job, $pick, 'asked');
  return $msg;
}

// An email nobody on this job uses: write it down where Winston will see it (Activity, Today, one email a day).
function si_note_unknown($job, $kind, $email, $roleGone = false){
  $slug = (string)($job['slug'] ?? '');
  // whoever is typing: 10 unknown addresses an hour from one connection, 30 an hour on one job, then silence (nothing written, nothing sent)
  if (!si_hit('unk-ip|' . si_ip() . '|' . $slug, 10, 3600) || !si_hit('unk-job|' . $slug, 30, 3600)) return;
  $f = si_dir() . '/u-' . hash('sha256', $email . '|' . $slug) . '.json';
  $d = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
  $fresh = time() - (int)($d['t'] ?? 0) > 86400;
  $d['n'] = (int)($d['n'] ?? 0) + 1; if ($fresh) $d['t'] = time();
  @file_put_contents($f, json_encode($d), LOCK_EX);
  if (!$fresh) return;   // the same address again today: counted, not repeated
  if (!si_hit('unk-day|' . $slug, 3, 86400)) return;   // at most 3 unknown addresses a day make it into Activity, the owner's inbox and Today
  $label = si_page_label($kind === 'crew' ? 'team' : $kind);
  job_update($slug, function(&$j) use ($email, $label, $roleGone){
    log_activity($j, 'view', $roleGone
      ? 'Someone asked for a sign-in link to the ' . $label . ' with ' . $email . '. That email is on a Team tab card whose role is missing (the card says Role missing), so it opens nothing. No link was sent. Pick a role on their card.'   // CORE3
      : 'Someone asked for a sign-in link to the ' . $label . ' with ' . $email . ', which is not on this job. No link was sent. If you know them, add that email to their card, or send them a link from Logins.', 'Portal');
    return true;
  });
  $b = job_brand($job);
  if (!function_exists('portal_owner_emails') && is_file(__DIR__ . '/digest.php')) require_once __DIR__ . '/digest.php';
  foreach (function_exists('portal_owner_emails') ? portal_owner_emails() : ['info@wallabyhomes.com'] as $to){
    portal_notify('Could not get in - ' . $email . ' - ' . $job['name'],
      $roleGone ? "Someone asked for a sign-in link to the $label of {$job['name']} using $email. That email is on a Team tab card whose role is missing (the card says Role missing), so it opens nothing. Nothing was sent and they are not in.\n\nTo let them in: open the job, Team tab, and pick a role on their card." :   // CORE3
      "Someone asked for a sign-in link to the $label of {$job['name']} using $email. That email is not on the job, so nothing was sent and they are not in.\n\nIf you know who it is: open the job, put that email on their card (Team tab, or Job details for the client), and they can ask again. Or send them a link yourself from Setup > Logins > People on jobs.\n\nWhen: " . date('M j, Y g:i A'),
      ['to' => $to, 'heading' => $b['name'] ?? 'Wallaby Homes', 'sub' => 'Someone could not get in',
       'rows' => ['Email used' => $email, 'Page' => ucfirst($label), 'Job' => $job['name'], 'When' => date('M j, Y g:i A')],
       'cta' => [rtrim(PORTAL_BASE_URL, '/') . '/users.php#people', 'Open Logins'],
       'replyto' => 'info@wallabyhomes.com']);
  }
  if (function_exists('todo_add') && function_exists('todos_enabled') && todos_enabled()){
    $GLOBALS['WT_ACTOR'] = ['id' => 'owner', 'name' => 'Portal', 'first' => 'Portal', 'role' => 'owner'];
    try { todo_add(['title' => 'Sign-in help: ' . $email . ' tried the ' . $label . ($roleGone ? ' and their card has no role' : ' and is not on the job'), 'job' => (string)$job['slug'], 'due' => date('Y-m-d'), 'who' => '', 'src_kind' => 'signin', 'src_label' => 'Sign-in screen',
                    'note' => ($roleGone ? 'Pick a role on their card (Team tab), then they can ask again.' : 'Add that email to their card so they can ask again, or send a link from Logins > People on jobs.') . ' Opened ' . date('M j, g:i A') . '.']); } catch (Throwable $e) {}   // CORE3
    unset($GLOBALS['WT_ACTOR']);
  }
}

// Someone opened a link and was not signed in. One Activity line per page per half hour, so a refresh is not ten lines.
function si_note_wall($job, $kind, $auto){
  $key = (string)$kind;
  $rec = $job['si_wall'][$key] ?? ['ts' => 0];   // its own map: the digest reads $job['views'] as real visits
  if (time() - (int)($rec['ts'] ?? 0) < 1800) return;
  job_update($job['slug'], function(&$j) use ($key, $kind, $auto){
    $j['si_wall'][$key] = ['ts' => time()];
    $label = si_page_label($kind === 'crew' ? 'team' : $kind);
    log_activity($j, 'view', 'Someone opened the ' . $label . ' link and was not signed in' . ($auto ? ' - a sign-in link was emailed to them' : ' - the sign-in screen asked for their email'), 'Portal');
    return true;
  });
}

// ---------------------------------------------------------------- the remembered device

function si_remember_set($u){
  if (headers_sent()) return false;
  if (in_array($u['role'] ?? '', PORTAL_ADMIN_ROLES, true)) return false;   // office logins are never remembered this way
  $exp = time() + SI_REMEMBER_DAYS * 86400;
  $p = rtrim(strtr(base64_encode(json_encode(['u' => (string)$u['id'], 'x' => $exp, 'v' => (int)($u['rm_ver'] ?? 0), 'h' => substr(hash('sha256', (string)($u['email'] ?? '')), 0, 12)])), '+/', '-_'), '=');
  $val = $p . '.' . hash_hmac('sha256', $p, si_secret());
  return setcookie('wp_rm', $val, ['expires' => $exp, 'path' => '/', 'secure' => si_https(), 'httponly' => true, 'samesite' => 'Lax']);
}
function si_remember_clear(){ if (!headers_sent()) setcookie('wp_rm', '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']); }
function si_remember_user(){
  $raw = (string)($_COOKIE['wp_rm'] ?? '');
  if ($raw === '' || strpos($raw, '.') === false) return null;
  [$p, $sig] = explode('.', $raw, 2);
  if (!hash_equals(hash_hmac('sha256', $p, si_secret()), $sig)) return null;
  $d = json_decode((string)base64_decode(strtr($p, '-_', '+/')), true);
  if (!is_array($d) || time() > (int)($d['x'] ?? 0)) return null;
  $u = user_by_id((string)($d['u'] ?? ''));
  if (!$u || empty($u['active']) || in_array($u['role'] ?? '', PORTAL_ADMIN_ROLES, true)) return null;
  if (substr(hash('sha256', (string)($u['email'] ?? '')), 0, 12) !== ($d['h'] ?? '')) return null;   // the email on the account changed: start again
  if ((int)($d['v'] ?? 0) !== (int)($u['rm_ver'] ?? 0)) return null;   // signed out everywhere since this cookie was made
  return $u;
}
// Every remembered device of this login stops working (a shared iPad, a lost phone, "Sign out everywhere").
function si_remember_revoke($uid){ user_update((string)$uid, function($f){ $f['rm_ver'] = (int)($f['rm_ver'] ?? 0) + 1; return $f; }); }
// Nobody signed in, but this device was remembered: sign them in quietly.
function si_login_remembered(){
  if (function_exists('current_user') && current_user()) return false;
  $u = si_remember_user(); if (!$u) return false;
  portal_login_user($u);
  return true;
}

// ---------------------------------------------------------------- the gate (replaces portal_require_job_login's body)

function si_require_job_login($job){
  portal_session();
  $_SESSION['wp_return'] = $_SERVER['REQUEST_URI'] ?? 'job.php';
  $kind = job_link_kind($job);
  $member = (string)($_GET['me'] ?? $_REQUEST['me'] ?? '');
  $act = (string)($_POST['act'] ?? '');
  $msg = ''; $err = ''; $auto = '';

  si_login_remembered();

  if ($act === 'job_link'){
    if (($_POST['company'] ?? '') !== '') $msg = si_request_link($job, $kind, '');   // honeypot: a bot filled the hidden box
    else $msg = si_request_link($job, $kind, (string)($_POST['email'] ?? ''));
  }
  if ($act === 'job_forgot'){
    $msg = user_forgot_password($_POST['email'] ?? '');
  }
  if ($act === 'job_login'){
    [$u, $lerr] = user_attempt_login($_POST['email'] ?? '', $_POST['password'] ?? '');
    if ($lerr) $err = $lerr;
    elseif (!job_user_allowed($job, $kind, $u)) $err = 'That login cannot open this page. Call the office if you need access.';
    else {
      portal_login_user($u);
      if (!in_array($u['role'] ?? '', PORTAL_ADMIN_ROLES, true) && !empty($_POST['remember'])) si_remember_set($u);
      header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'job.php'));
      exit;
    }
  }

  $u = current_user();
  // Someone still on a temporary password (an office login read out on the phone) chooses their own first.
  // A link person has no password at all, so there is nothing to change: they go straight in.
  if ($u && !empty($u['must_change']) && !empty($u['hash']) && !in_array($u['role'] ?? '', PORTAL_ADMIN_ROLES, true)){
    header('Location: account.php?first=1'); exit;
  }
  if ($u && job_user_allowed($job, $kind, $u)) return $kind;

  // A link that says who it is for (the client link, a personal team link, the inspector link) emails the sign-in
  // link by itself the first time it is opened with nobody signed in, at most once a day per person per job.
  if ($act === '' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && si_on() && !isset($_GET['sicheck'])){   // sicheck: the installer's own web check, nothing sent or logged
    $p = si_person_for_link($job, $kind, $member);
    if ($p && function_exists('tc1_auto_skip') && tc1_auto_skip($job, $kind, $member)) $p = null;   // TC1: two clients share the client link, so it asks who rather than emailing one of them
    if ($p){
      $pu = function_exists('user_by_email') ? user_by_email($p['email']) : null;
      $last = (int)(($pu['link_sent'][(string)$job['slug']] ?? 0));
      $isOffice = $pu && in_array($pu['role'] ?? '', PORTAL_ADMIN_ROLES, true);
      if (!$isOffice && time() - $last > SI_AUTO_HOURS * 3600){
        if (si_send_link($job, $p, 'auto') === ''){ $auto = $p['email']; $GLOBALS['SI_AUTO_FRESH'] = true; }
      } elseif (!$isOffice){ $auto = $p['email']; $GLOBALS['SI_AUTO_FRESH'] = false; }   // sent within the day: say so, rather than mailing again
    }
    si_note_wall($job, $kind, $auto !== '');
  }

  http_response_code(401);
  header('X-Robots-Tag: noindex, nofollow');
  si_wall_html($job, $kind, $msg, $err, $auto);
  exit;
}

// The sign-in screen. One box: the email on file. The password form is there for the office, folded.
function si_wall_html($job, $kind, $msg, $err, $auto){
  $b = job_brand($job);
  $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
  $label = si_page_label($kind === 'crew' ? 'team' : $kind);
  $title = $kind === 'client' ? 'Open your project page' : ($kind === 'inspector' ? 'Open the permitting page' : 'Open the team page');
  $tel = si_office_tel();
  $typed = (string)($_POST['email'] ?? '');
  echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">';
  echo '<title>' . $e($title) . '</title>';
  echo '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@600&family=Jost:wght@400;500;600&display=swap">';
  echo '<style>body{margin:0;background:#f6f2ea;font:16px/1.55 Jost,system-ui,sans-serif;color:#23271f}';
  echo '.w{max-width:440px;margin:40px auto;padding:0 16px}.card{background:#fff;border:1px solid #e0d8c8;border-radius:16px;padding:26px 22px}';
  echo '.brand{font:600 13px/1 Jost,sans-serif;letter-spacing:.12em;text-transform:uppercase;color:#b08850;margin:0 0 10px}';
  echo 'h1{font-family:"Cormorant Garamond",Georgia,serif;font-size:30px;line-height:1.1;color:#1b2a22;margin:0 0 8px;font-weight:600}';
  echo 'p{color:#6b6f64;font-size:15px;margin:0 0 12px}label{display:block;font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#6b6f64;margin:14px 0 5px}';
  echo 'input{width:100%;box-sizing:border-box;padding:12px 13px;border:1px solid #cdbfa8;border-radius:10px;font:inherit;font-size:16px;min-height:46px}';
  echo 'button{margin-top:12px;background:#2c6437;color:#fff;border:0;border-radius:10px;padding:13px 18px;font:inherit;font-weight:600;width:100%;cursor:pointer;min-height:48px}';
  echo 'button.ghost{background:#fff;color:#1b2a22;border:1px solid #e0d8c8}.msg{background:#eef5ee;border:1px solid #bcd6bc;padding:11px 13px;border-radius:10px;color:#1d4020;font-size:14px;margin:0 0 12px}';
  echo '.err{background:#f8ecea;border:1px solid #dcb4ac;padding:11px 13px;border-radius:10px;color:#7c2d21;font-size:14px;margin:0 0 12px}';
  echo '.auto{background:#faf4e8;border:1px solid #e3d2ad;padding:13px 14px;border-radius:12px;margin:0 0 14px}.auto b{display:block;color:#1b2a22;font-size:16px;margin-bottom:3px}.auto span{color:#6b6f64;font-size:14px}';
  echo 'details{margin-top:18px;border-top:1px solid #e0d8c8;padding-top:12px}summary{cursor:pointer;color:#6b6f64;font-size:14px}summary::-webkit-details-marker{color:#b08850}';
  echo '.hp{position:absolute;left:-5000px;width:1px;height:1px;overflow:hidden}.foot{margin-top:16px;font-size:13px;color:#6b6f64}a{color:#1b2a22}</style></head><body><div class="w"><div class="card">';
  echo '<div class="brand">' . $e($b['name'] ?? 'Wallaby') . '</div><h1>' . $e($title) . '</h1>';
  if ($msg) echo '<div class="msg">' . $e($msg) . '</div>';
  if ($err) echo '<div class="err">' . $e($err) . '</div>';
  if ($auto !== '' && !$msg){
    $fresh = !empty($GLOBALS['SI_AUTO_FRESH']);
    echo '<div class="auto"><b>' . ($fresh ? 'We just emailed your sign-in link to ' : 'We emailed your sign-in link to ') . $e(si_mask($auto)) . ($fresh ? '' : ' earlier today') . '</b><span>Open that email on this device and tap the button. The link works once, for ' . SI_LINK_MINUTES . ' minutes. Check spam if it is not there' . ($fresh ? ' in a minute' : '') . '.</span></div>';
    echo '<p>Different email, or the link has run out? Type the email we have on file and we send a fresh one.</p>';
  } else {
    echo '<p>This ' . $e($label) . ' is for the people on the job. Type the email we have on file and we email you a link that opens it. No password to remember.</p>';
  }
  echo '<form method="post" autocomplete="on"><input type="hidden" name="act" value="job_link">';
  echo '<div class="hp" aria-hidden="true"><label>Company</label><input type="text" name="company" tabindex="-1" autocomplete="off"></div>';
  echo '<label for="si-email">Email on file</label><input type="email" name="email" id="si-email" autocomplete="email" inputmode="email" required value="' . $e($typed) . '">';
  echo '<button>Email me my link</button></form>';
  echo '<details' . ($err !== '' ? ' open' : '') . '><summary>Office login, or you set a password? Sign in here</summary>';
  echo '<form method="post"><input type="hidden" name="act" value="job_login">';
  echo '<label for="si-e2">Email</label><input type="email" name="email" id="si-e2" autocomplete="username" required>';
  echo '<label for="si-pw">Password</label><input type="password" name="password" id="si-pw" autocomplete="current-password" required>';
  echo '<label style="text-transform:none;letter-spacing:0;font-size:14px;display:flex;gap:8px;align-items:center;margin-top:12px"><input type="checkbox" name="remember" value="1" style="width:auto;min-height:0"> Keep me signed in on this device</label>';
  echo '<button class="ghost">Sign in</button></form>';
  echo '<form method="post" style="margin-top:10px"><input type="hidden" name="act" value="job_forgot"><label for="si-e3">Forgot the password?</label><input type="email" name="email" id="si-e3" placeholder="Email on file" required><button class="ghost">Email me a reset link</button></form>';
  echo '</details>';
  echo '<div class="foot">Not sure which email we have? Call the office at ' . $e($tel) . '. We never look it up from a form.</div>';
  echo '</div></div></body></html>';
}

// ---------------------------------------------------------------- signing: the 6-digit code

function si_code_file($u, $job){ return si_dir() . '/c-' . hash('sha256', (string)$u['id'] . '|' . (string)($job['slug'] ?? '')) . '.json'; }
// Emails a fresh code to the signer. Returns ['ok'=>bool,'to'=>masked email,'err'=>text].
function si_code_send($job, $u, $to = ''){
  $email = si_norm($to !== '' ? $to : ($u['email'] ?? ''));   // TC1: the signer's own email when the agreement names one
  if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'to' => '', 'err' => 'There is no email on this login, so a code cannot be sent. Call the office at ' . si_office_tel() . '.'];
  $f = si_code_file($u, $job);
  $d = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
  $sent = array_values(array_filter((array)($d['sent'] ?? []), fn($t) => (int)$t > time() - 600));
  if (count($sent) >= 5) return ['ok' => false, 'to' => si_mask($email), 'err' => 'Five codes have gone to ' . si_mask($email) . ' in the last 10 minutes. Use the newest one, or wait a few minutes.'];
  $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
  $sent[] = time();
  @file_put_contents($f, json_encode(['h' => hash_hmac('sha256', $code, si_secret()), 'exp' => time() + SI_CODE_MINUTES * 60, 'tries' => 0, 'sent' => $sent, 'email' => $email]), LOCK_EX);
  $b = job_brand($job);
  $plain = "Your signing code is $code\n\nType it into the signing page for {$job['name']} to finish signing. It works for " . SI_CODE_MINUTES . " minutes.\n\nIf you are not signing anything right now, ignore this email and nothing happens.";
  $ok = portal_notify('Your signing code: ' . $code, $plain, [
    'to' => $email, 'from' => function_exists('portal_from_office') ? portal_from_office() : null, 'replyto' => 'info@wallabyhomes.com',
    'heading' => $b['name'] ?? 'Wallaby Homes', 'sub' => 'Your signing code',
    'intro' => "Your signing code for {$job['name']}:",
    'rows' => ['Code' => $code, 'Works for' => SI_CODE_MINUTES . ' minutes'],
    'note' => 'Type it into the signing page to finish. If you are not signing anything right now, ignore this email and nothing happens.',
  ]);
  if ($ok === false) return ['ok' => false, 'to' => si_mask($email), 'err' => 'The code could not be emailed. Try again in a minute, or call the office at ' . si_office_tel() . '.'];
  return ['ok' => true, 'to' => si_mask($email), 'err' => ''];
}
// Checks the code typed with the signature. '' when it is right; a reason when it is not. A right code is spent.
function si_sign_check($job, $post){
  if (!si_on()) return '';
  $u = function_exists('current_user') ? current_user() : null;
  if (!$u) return 'Please sign in again, then sign.';
  if (!empty($u['passcode'])) return '';   // the break-glass owner passcode has no email to send a code to
  $code = preg_replace('/\D/', '', (string)($post['si_code'] ?? ''));
  if (strlen($code) !== 6) return 'Type the 6-digit code we emailed you, then sign.';
  if (function_exists('tc1_sign_check_pre') && ($tc1E = tc1_sign_check_pre($job, $post)) !== '') return $tc1E;   // TC1: one signer's code never signs for another
  $f = si_code_file($u, $job);
  $d = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
  if (empty($d['h'])) return 'Press "Email me a code" first, then type the code and sign.';
  if (time() > (int)($d['exp'] ?? 0)){ @unlink($f); return 'That code has run out. Press "Email me a code" for a fresh one.'; }
  if ((int)($d['tries'] ?? 0) >= SI_CODE_TRIES){ @unlink($f); return 'Too many wrong codes. Press "Email me a code" for a fresh one.'; }
  if (!hash_equals((string)$d['h'], hash_hmac('sha256', $code, si_secret()))){
    $d['tries'] = (int)($d['tries'] ?? 0) + 1; @file_put_contents($f, json_encode($d), LOCK_EX);
    return 'That code is not right. Check the newest email, then try again.';
  }
  @unlink($f);
  $GLOBALS['SI_VERIFIED'] = ['email' => (string)($d['email'] ?? $u['email'] ?? ''), 'at' => date('c'), 'how' => 'code'];
  return '';
}
// Adds the identity check to the approval record job.php is about to save.
function si_sign_record($job, $rec, $post){
  if (!empty($GLOBALS['SI_VERIFIED'])) $rec['verified'] = $GLOBALS['SI_VERIFIED'];
  return $rec;
}
// The certificate row.
function si_cert_row($a){
  if (empty($a['verified']['email'])) return '';
  $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
  $t = strtotime((string)($a['verified']['at'] ?? '')) ?: 0;
  return '<tr><td class="cx-shade">Identity check</td><td>6-digit code emailed to ' . $e($a['verified']['email']) . ' and typed in' . ($t ? ' at ' . $e(date('M j, Y g:i:s A T', $t)) : '') . '</td></tr>';
}

// ---------------------------------------------------------------- the Logins screen: People on jobs

function si_admin_people(){
  $rows = [];
  $byEmail = [];
  if (function_exists('users_all')) foreach (users_all() as $u) $byEmail[si_norm($u['email'] ?? '')] = $u;
  foreach ((function_exists('jobs_index') ? jobs_index() : []) as $slug){
    $j = load_job($slug); if (!$j || !empty($j['archived'])) continue;
    foreach (si_people($j) as $p){
      $u = $byEmail[$p['email']] ?? null;
      $rows[] = $p + ['slug' => (string)$j['slug'], 'job' => (string)($j['name'] ?? $slug), 'last_login' => (int)($u['last_login'] ?? 0),
                      'link_sent' => (int)($u['link_sent'][(string)$j['slug']] ?? 0), 'office' => $u && in_array($u['role'] ?? '', PORTAL_ADMIN_ROLES, true),
                      'has_pw' => $u && !empty($u['hash']), 'off' => $u && empty($u['active'])];
    }
  }
  return $rows;
}
function si_when($ts){
  if (!$ts) return 'never';
  $d = (int)floor((time() - $ts) / 86400);
  return $d === 0 ? 'today, ' . date('g:i A', $ts) : ($d === 1 ? 'yesterday' : ($d < 14 ? $d . ' days ago' : date('M j', $ts)));
}
function si_admin_card($csrf){
  $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
  $rows = si_admin_people();
  $byJob = []; foreach ($rows as $r) $byJob[$r['job']][] = $r;
  $h = '<h2 id="people" style="margin-top:28px">People on jobs</h2>';
  $h .= '<p class="intro">Clients, team members and inspectors do not have passwords. Their link emails them a one-time sign-in link, or they type their email on the sign-in screen. If someone says they cannot get in, press <b>Send sign-in link</b> here: it goes to the email on their card, and the job\'s Activity shows when they open it. An email that is not on a card cannot get in, so fix the card first (Team tab, or Job details for the client).</p>';
  $h .= '<div class="card">';
  if (!$rows) $h .= '<p class="intro">No clients, team members or inspectors with an email on any open job yet.</p>';
  foreach ($byJob as $job => $list){
    $h .= '<div style="font-weight:600;margin:14px 0 6px;font-size:15px">' . $e($job) . '</div>';
    foreach ($list as $r){
      $tag = $r['kind'] === 'client' ? 'Client' : ($r['kind'] === 'inspector' ? 'Inspector' : 'Team');
      $h .= '<div class="urow"><div class="uwho"><div class="n">' . $e($r['name']) . ' <span class="tag staff">' . $tag . '</span>'
          . ($r['office'] ? ' <span class="tag off">office login</span>' : '') . ($r['has_pw'] && !$r['office'] ? ' <span class="tag off">has a password too</span>' : '') . ($r['off'] ? ' <span class="tag off">turned off</span>' : '')
          . '</div><div class="e">' . $e($r['email']) . '</div><div class="e">Last signed in: ' . $e(si_when($r['last_login'])) . ($r['link_sent'] ? ' &middot; link sent ' . $e(si_when($r['link_sent'])) : '') . '</div></div>';
      $h .= '<div class="uacts">';
      if ($r['office']) $h .= '<span class="e">Signs in with their office password.</span>';
      else {
        $h .= '<form method="post" style="margin:0"><input type="hidden" name="act" value="u_sendlink"><input type="hidden" name="csrf" value="' . $e($csrf) . '"><input type="hidden" name="slug" value="' . $e($r['slug']) . '"><input type="hidden" name="kind" value="' . $e($r['kind']) . '"><input type="hidden" name="member" value="' . $e($r['member']) . '"><button class="ghost small">Send sign-in link</button></form>';
        if ($r['last_login']) $h .= '<form method="post" style="margin:0" onsubmit="return confirm(\'Sign ' . $e(addslashes($r['name'])) . ' out on every device they used? Their next visit emails them a fresh link.\')"><input type="hidden" name="act" value="u_rmreset"><input type="hidden" name="csrf" value="' . $e($csrf) . '"><input type="hidden" name="email" value="' . $e($r['email']) . '"><button class="ghost small">Sign out their devices</button></form>';
      }
      $h .= '</div></div>';
    }
  }
  $h .= '</div>';
  return $h;
}
function si_admin_post($post){
  $act = (string)($post['act'] ?? '');
  if ($act === 'u_rmreset'){
    $u = user_by_email(si_norm($post['email'] ?? ''));
    if ($u && !si_is_office($u)){ si_remember_revoke($u['id']); $_SESSION['wp_flash'] = $u['name'] . ' is signed out on every device. Their next visit emails them a fresh link.'; }
    else $_SESSION['wp_err'] = 'That login was not found.';
    return;
  }
  si_admin_sendlink($post);
}
function si_admin_sendlink($post){
  $job = load_job((string)($post['slug'] ?? ''));
  if (!$job){ $_SESSION['wp_err'] = 'That job was not found.'; return; }
  $p = si_person_for_link($job, (string)($post['kind'] ?? ''), (string)($post['member'] ?? ''));
  if (!$p){ $_SESSION['wp_err'] = 'That person is no longer on the job, or has no email on their card.'; return; }
  $r = si_send_link($job, $p, 'office');
  if ($r === '') $_SESSION['wp_flash'] = 'Sign-in link emailed to ' . $p['name'] . ' at ' . $p['email'] . '. It works once, for ' . SI_LINK_MINUTES . ' minutes. The job\'s Activity will show when they open it.';
  elseif ($r === 'office') $_SESSION['wp_err'] = $p['email'] . ' is an office login. They sign in with their password.';
  elseif ($r === 'turned off') $_SESSION['wp_err'] = 'That login is turned off. Turn it back on first.';
  else $_SESSION['wp_err'] = 'The link could not be emailed (' . $r . '). Try again in a minute.';
}
