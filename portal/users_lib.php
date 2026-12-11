<?php
// users_lib.php - named portal logins, roles and permissions.
//
// Built 2026-08-06 to the locked spec in Website/_PORTAL/PORTAL-USERS-SPEC.md.
//
// THE TWO RULES THAT KEEP THE DOOR OPEN FOR A THIRD PERSON LATER:
//   1. the role is a STRING on the user ('owner' / 'staff'), never an is_owner boolean
//   2. every permission question is asked as user_can('publish_quote'), never as a
//      comparison against a role. Adding a third role is then one entry in PORTAL_CAPS.
//
// SAFETY: PORTAL_PASSCODE in config.php stays as a break-glass OWNER login forever.
// A passcode session always has every capability, so a forgotten password can never
// lock Winston out of his own portal.

// ---------------------------------------------------------------- roles + caps

const PORTAL_ROLES = ['owner' => 'Owner', 'staff' => 'Staff', 'sales' => 'Sales', 'client' => 'Client', 'crew' => 'Crew', 'team' => 'Team', 'inspector' => 'Inspector'];

// Roles that come in through the admin door (admin.php, roof.php, quote.php ...).
// Sales (added 2026-09-07 for the roofing line) is an admin-door role that is
// scoped to its own jobs by user_can_open_job() - see below.
const PORTAL_ADMIN_ROLES = ['owner', 'staff', 'sales'];

// The whole permission system. Ask by action, never by role.
const PORTAL_CAPS = [
  'owner' => [
    'delete_job'      => true,
    'delete_file'     => true,
    'publish_quote'   => true,
    'manage_users'    => true,
    'edit_catalog'    => true,   // Services + Prices
    'portal_settings' => true,
    'see_internal'    => true,   // sections marked "Internal only (just me)"
    'all_jobs'        => true,   // every job in the portal, every brand
    'build_quote'     => true,   // measure a roof, build and save a draft quote
    'see_cost'        => true,   // base costs, margins, Costing sections
    'roof_leads'      => true,   // Roofing CRM board
    'create_job'      => true,   // convert a lead into a portal job
    'partners'        => true,   // Trade partners board (subcontractor applications, COI, W-9)
    'applicants'      => true,   // Applicants board (job applications and their video answers)
    'bid_send'        => true,   // bid a job out to trade partners, compare, nudge
    'bid_award'       => true,   // award a bid: the price lands on the job
  ],
  'staff' => [
    'delete_job'      => false,
    'delete_file'     => false,
    'publish_quote'   => false,
    'manage_users'    => false,
    'edit_catalog'    => false,
    'portal_settings' => false,
    'see_internal'    => false,  // staff never see an internal section or its files
    'all_jobs'        => true,
    'build_quote'     => true,
    'see_cost'        => true,
    'roof_leads'      => true,
    'create_job'      => true,
    'partners'        => true,
    'applicants'      => true,
    'bid_send'        => true,
    'bid_award'       => false,
  ],
  // A salesperson: their own jobs, in their brand, retail prices only. They can
  // measure a roof and build a draft quote; publishing stays with the owner.
  'sales' => [
    'delete_job'=>false,'delete_file'=>false,'publish_quote'=>false,
    'manage_users'=>false,'edit_catalog'=>false,'portal_settings'=>false,'see_internal'=>false,
    'all_jobs'=>false,'build_quote'=>true,'see_cost'=>false,
    'roof_leads'=>true,'create_job'=>true,'partners'=>false,'applicants'=>false,'bid_send'=>false,'bid_award'=>false,
  ],
  'client' => [
    'delete_job'=>false,'delete_file'=>false,'publish_quote'=>false,
    'manage_users'=>false,'edit_catalog'=>false,'portal_settings'=>false,'see_internal'=>false,
    'all_jobs'=>false,'build_quote'=>false,'see_cost'=>false,
  ],
  'crew' => [
    'delete_job'=>false,'delete_file'=>false,'publish_quote'=>false,
    'manage_users'=>false,'edit_catalog'=>false,'portal_settings'=>false,'see_internal'=>false,
    'all_jobs'=>false,'build_quote'=>false,'see_cost'=>false,
  ],
  'team' => [
    'delete_job'=>false,'delete_file'=>false,'publish_quote'=>false,
    'manage_users'=>false,'edit_catalog'=>false,'portal_settings'=>false,'see_internal'=>false,
    'all_jobs'=>false,'build_quote'=>false,'see_cost'=>false,
  ],
  'inspector' => [
    'delete_job'=>false,'delete_file'=>false,'publish_quote'=>false,
    'manage_users'=>false,'edit_catalog'=>false,'portal_settings'=>false,'see_internal'=>false,
    'all_jobs'=>false,'build_quote'=>false,'see_cost'=>false,
  ],
];
const PORTAL_JOB_ROLES = ['client','crew','team','inspector'];

// Plain English, shown on the greyed button and on the server-side refusal page.
// A blocked action is never hidden - a hidden button just looks broken.
const PORTAL_CAP_REASONS = [
  'delete_job'      => 'Only the owner can delete a job. Ask Winston if this one needs to go.',
  'delete_file'     => 'Only the owner can delete a file. Ask Winston if this one needs to go.',
  'publish_quote'   => "Winston publishes quotes - he'll get a note that this one is ready.",
  'manage_users'    => 'Only the owner can add or change portal logins.',
  'edit_catalog'    => 'Only the owner can change Services and Prices.',
  'portal_settings' => 'Only the owner can change the portal settings.',
  'see_internal'    => 'Only the owner can see sections marked "Internal only".',
  'all_jobs'        => 'Sales logins only see the jobs they are on.',
  'build_quote'     => 'Only the office can build a quote.',
  'see_cost'        => 'Costs and margins are not shown on a Sales login.',
  'roof_leads'      => 'Roofing leads are for the office and sales team.',
  'create_job'      => 'Only the office or sales can turn a lead into a job.',
  'partners'        => 'Trade partner applications are for the office.',
  'applicants'      => 'Job applications and interview videos are for the office.',
  'bid_send'        => 'Bid requests are sent by the office.',
  'bid_award'       => "Winston awards bids - he'll see this one is ready.",
];

const USER_TEMP_DAYS = 7;    // a temporary password expires after a week
const USER_MIN_PW    = 10;   // minimum length of a password someone chooses

// ---------------------------------------------------------------- the store

function users_file(){ return DATA_DIR . '/users.json'; }

function users_all(){
  $f = users_file();
  if (!is_file($f)) return [];
  $j = json_decode((string)file_get_contents($f), true);
  return is_array($j) ? $j : [];
}

function save_users($list){
  if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
  $tmp = users_file() . '.tmp';
  file_put_contents($tmp, json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
  @chmod($tmp, 0600);
  rename($tmp, users_file());
  @chmod(users_file(), 0600);
}

// The lock file lives in data/ and is named to end in .json so the existing
// deny rule covers it. It is always empty; only its lock matters.
function users_lock_file(){ return DATA_DIR . '/users.lock.json'; }

/**
 * THE ONLY SAFE WAY TO CHANGE A USER.
 *
 * Fixed 2026-08-06 after a reproduced lost-update bug. The old code read the whole
 * file, handed a COPY of a record to the caller, and later wrote that copy back
 * wholesale. Anything the caller was holding from earlier in the request - an old
 * password hash, an old must_change flag - was written back over newer values,
 * silently undoing a password change. A chosen password could simply stop working.
 *
 * This reads the record FRESH inside an exclusive lock, applies the change to that
 * fresh copy, and writes while still holding the lock. A stale snapshot can no
 * longer overwrite anything.
 */
function user_update($id, callable $mutate){
  if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
  $lock = @fopen(users_lock_file(), 'c');
  if ($lock) { @chmod(users_lock_file(), 0600); flock($lock, LOCK_EX); }
  try {
    $list = users_all();                 // fresh read, inside the lock
    $out  = null;
    foreach ($list as $i => $u){
      if (($u['id'] ?? '') === $id){
        $list[$i] = $mutate($u);         // mutate the FRESH record, never a snapshot
        $out = $list[$i];
        break;
      }
    }
    if ($out !== null) save_users($list);
    return $out;
  } finally {
    if ($lock){ flock($lock, LOCK_UN); fclose($lock); }
  }
}

// Append a brand new user under the same lock.
function user_append($user){
  $lock = @fopen(users_lock_file(), 'c');
  if ($lock) { @chmod(users_lock_file(), 0600); flock($lock, LOCK_EX); }
  try {
    $list = users_all();
    foreach ($list as $u) if (user_norm_email($u['email'] ?? '') === user_norm_email($user['email'] ?? '')) return null;
    $list[] = $user;
    save_users($list);
    return $user;
  } finally {
    if ($lock){ flock($lock, LOCK_UN); fclose($lock); }
  }
}

function user_norm_email($e){ return strtolower(trim((string)$e)); }

function user_by_email($e){
  $e = user_norm_email($e);
  if ($e === '') return null;
  foreach (users_all() as $u) if (user_norm_email($u['email'] ?? '') === $e) return $u;
  return null;
}

function user_by_id($id){
  foreach (users_all() as $u) if (($u['id'] ?? '') === $id) return $u;
  return null;
}

// NOTE: there is deliberately no "save this whole user record" function.
// One existed and it was the bug: a caller holding a record from earlier in the
// request would write it back wholesale and silently revert a newer password.
// Change a user ONLY through user_update() with a mutator, or user_append().

// At least one ACTIVE owner with a password = the portal has real logins.
// Until then the shared passcode carries on exactly as it always has.
function users_live(){
  foreach (users_all() as $u){
    if (($u['role'] ?? '') === 'owner' && !empty($u['active']) && !empty($u['hash'])) return true;
  }
  return false;
}

function users_count_active(){
  $n = 0; foreach (users_all() as $u) if (!empty($u['active'])) $n++;
  return $n;
}

// ---------------------------------------------------------------- passwords

// Readable on the phone: no 0/O, no 1/l/I, no ambiguous pairs.
function user_temp_password(){
  $a = 'ABCDEFGHJKLMNPQRSTUVWXYZ'; $b = 'abcdefghijkmnpqrstuvwxyz'; $d = '23456789';
  $out = '';
  for ($i = 0; $i < 3; $i++) $out .= $a[random_int(0, strlen($a) - 1)];
  for ($i = 0; $i < 4; $i++) $out .= $b[random_int(0, strlen($b) - 1)];
  $out .= '-';
  for ($i = 0; $i < 4; $i++) $out .= $d[random_int(0, strlen($d) - 1)];
  return $out;
}

function user_new_id(){ return 'u_' . bin2hex(random_bytes(5)); }

// Create a user and return [$user, $tempPassword]. The plain password is returned
// ONCE, right here, and is never stored or retrievable afterwards.
function user_create($name, $email, $role, $extra = []){
  $name  = trim(mb_substr((string)$name, 0, 80));
  $email = user_norm_email($email);
  $role  = isset(PORTAL_CAPS[$role]) ? $role : 'staff';
  if ($name === '')  return [null, null, 'Give them a name.'];
  if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return [null, null, 'That does not look like an email address.'];
  if (user_by_email($email)) return [null, null, 'Someone already uses that email address.'];
  $temp = user_temp_password();
  $u = [
    'id'           => user_new_id(),
    'name'         => $name,
    'email'        => $email,
    'role'         => $role,
    'hash'         => password_hash($temp, PASSWORD_BCRYPT),
    'must_change'  => true,
    'temp_expires' => time() + (USER_TEMP_DAYS * 86400),
    'active'       => true,
    'created'      => time(),
    'last_login'   => 0,
  ];
  $u = user_apply_sales_fields($u, $extra);
  if (!user_append($u)) return [null, null, 'Someone already uses that email address.'];
  return [$u, $temp, ''];
}

function user_reset_password($id){
  $temp = user_temp_password();
  $u = user_update($id, function($fresh) use ($temp){
    $fresh['hash']         = password_hash($temp, PASSWORD_BCRYPT);
    $fresh['must_change']  = true;
    $fresh['temp_expires'] = time() + (USER_TEMP_DAYS * 86400);
    return $fresh;
  });
  if (!$u) return [null, null, 'No such person.'];
  return [$u, $temp, ''];
}

// Someone setting their OWN password. Clears the forced-change flag.
function user_set_own_password($id, $plain){
  $u = user_by_id($id); if (!$u) return 'No such person.';
  $plain = (string)$plain;
  if (strlen($plain) < USER_MIN_PW) return 'Make it at least ' . USER_MIN_PW . ' characters long.';
  if (preg_match('/^\s|\s$/', $plain)) return 'It cannot start or end with a space.';
  user_update($id, function($fresh) use ($plain){
    $fresh['hash']         = password_hash($plain, PASSWORD_BCRYPT);
    $fresh['must_change']  = false;
    $fresh['temp_expires'] = 0;
    return $fresh;
  });
  return '';
}

// ---------------------------------------------------------------- sales fields (2026-09-07)
// brand: which brand's jobs a Sales login can see ('' = the roofing brand if
// defined, else any). commission_pct / commission_basis are a note for the
// owner's own bookkeeping; the portal never pays anyone.
const USER_COMMISSION_BASES = ['contract' => 'of the contract price', 'gross' => 'of gross profit'];

function user_apply_sales_fields($u, $extra){
  if (array_key_exists('brand', $extra)){
    $b = (string)$extra['brand'];
    $u['brand'] = (defined('PORTAL_BRANDS') && isset(PORTAL_BRANDS[$b])) ? $b : '';
  }
  if (array_key_exists('commission_pct', $extra)){
    $pct = (float)str_replace(['%',','], '', (string)$extra['commission_pct']);
    $u['commission_pct'] = max(0, min(100, round($pct, 2)));
  }
  if (array_key_exists('commission_basis', $extra)){
    $cb = (string)$extra['commission_basis'];
    $u['commission_basis'] = isset(USER_COMMISSION_BASES[$cb]) ? $cb : 'contract';
  }
  return $u;
}

function user_set_sales_fields($id, $extra){
  $u = user_by_id($id); if (!$u) return 'No such person.';
  user_update($id, function($fresh) use ($extra){ return user_apply_sales_fields($fresh, $extra); });
  return '';
}

// The brand a user is scoped to. Owner/staff: '' (every brand). Sales with no
// brand set: the roofing brand when the portal has one, so a new Sales login
// lands in the right place without an extra click.
function user_brand($u = null){
  $u = $u ?? current_user();
  if (!$u) return '';
  if (($u['role'] ?? '') !== 'sales') return '';
  $b = (string)($u['brand'] ?? '');
  if ($b !== '') return $b;
  return (defined('PORTAL_BRANDS') && isset(PORTAL_BRANDS['roof'])) ? 'roof' : '';
}

function user_set_active($id, $on){
  $u = user_by_id($id); if (!$u) return 'No such person.';
  // Never leave the portal with no working owner login.
  if (!$on && ($u['role'] ?? '') === 'owner'){
    $others = 0;
    foreach (users_all() as $o){
      if (($o['id'] ?? '') !== $id && ($o['role'] ?? '') === 'owner' && !empty($o['active'])) $others++;
    }
    if ($others === 0) return 'That is the only owner login. Turning it off would lock the portal down to the break-glass passcode.';
  }
  user_update($id, function($fresh) use ($on){ $fresh['active'] = (bool)$on; return $fresh; });
  return '';
}

function user_set_role($id, $role){
  if (!isset(PORTAL_CAPS[$role])) return 'Unknown role.';
  $u = user_by_id($id); if (!$u) return 'No such person.';
  if (($u['role'] ?? '') === 'owner' && $role !== 'owner'){
    $others = 0;
    foreach (users_all() as $o){
      if (($o['id'] ?? '') !== $id && ($o['role'] ?? '') === 'owner' && !empty($o['active'])) $others++;
    }
    if ($others === 0) return 'That is the only owner. Make someone else an owner first.';
  }
  user_update($id, function($fresh) use ($role){ $fresh['role'] = $role; return $fresh; });
  return '';
}

// ---------------------------------------------------------------- logging in

// Returns [$user, $errorMessage]. Deliberately vague on failure: never say
// whether it was the address or the password that was wrong.
// ---- v1.4: five wrong passwords for one address (or from one IP) and that door closes for 15 minutes.
function user_lockout_file($key){ return DATA_DIR . '/.lock-' . substr(hash('sha256', strtolower((string)$key)), 0, 20); }
function user_lockout_check($email){
  $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? ($_SERVER['REMOTE_ADDR'] ?? '');
  foreach ([user_norm_email($email), 'ip:' . $ip] as $k){
    $f = user_lockout_file($k);
    if (!is_file($f)) continue;
    $d = json_decode((string)file_get_contents($f), true) ?: [];
    if (($d['n'] ?? 0) >= 5 && time() - (int)($d['t'] ?? 0) < 900) return 'Too many wrong tries. Wait 15 minutes and try again, or use "Forgot your password?".';
  }
  return '';
}
function user_lockout_note($email, $ok){
  $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? ($_SERVER['REMOTE_ADDR'] ?? '');
  foreach ([user_norm_email($email), 'ip:' . $ip] as $k){
    $f = user_lockout_file($k);
    if ($ok){ @unlink($f); continue; }
    $d = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    if (time() - (int)($d['t'] ?? 0) > 900) $d = ['n' => 0];
    $d['n'] = (int)($d['n'] ?? 0) + 1; $d['t'] = time();
    @file_put_contents($f, json_encode($d), LOCK_EX);
  }
}

function user_attempt_login($email, $plain){
  $bad = 'That email address and password do not match. Try again.';
  $locked = user_lockout_check($email);
  if ($locked !== '') return [null, $locked];
  $u = user_by_email($email);
  // No such address: still burn the same work a real check costs, so the response
  // time cannot be used to find out which addresses exist.
  if (!$u){ password_hash((string)$plain, PASSWORD_BCRYPT); user_lockout_note($email, false); return [null, $bad]; }
  if (empty($u['active'])) return [null, 'That login has been turned off. Ask Winston to turn it back on.'];
  if (empty($u['hash']) || !password_verify((string)$plain, $u['hash'])){ user_lockout_note($email, false); return [null, $bad]; }
  user_lockout_note($email, true);
  if (!empty($u['must_change']) && !empty($u['temp_expires']) && time() > $u['temp_expires']){
    return [null, 'That temporary password has expired. Ask Winston to reset it.'];
  }
  return [$u, ''];
}

function portal_login_user($u){
  portal_session();
  session_regenerate_id(true);              // a session id captured before login is now useless
  $staff = in_array($u['role'] ?? '', PORTAL_ADMIN_ROLES, true);
  $_SESSION['wp_admin']  = $staff ? 1 : 0;  // job viewers never get the admin door
  $_SESSION['wp_uid']    = $u['id'];
  $_SESSION['wp_name']   = $u['name'];
  $_SESSION['wp_role']   = $u['role'];
  $_SESSION['wp_mustpw'] = !empty($u['must_change']) ? 1 : 0;
  unset($_SESSION['wp_csrf']);              // fresh token for the new session
  unset($_SESSION['wp_files']);             // FD1: the job pages someone else opened in this browser are not this person's
  // Touch ONLY last_login. Writing the whole record here is what silently reverted
  // a password change: this request is holding the record as it looked at login.
  user_update($u['id'], function($fresh){ $fresh['last_login'] = time(); return $fresh; });
}

function portal_login_passcode(){
  portal_session();
  session_regenerate_id(true);
  $_SESSION['wp_admin']  = 1;
  $_SESSION['wp_uid']    = '';              // no user record - break-glass
  $_SESSION['wp_name']   = 'Owner';
  $_SESSION['wp_role']   = 'owner';         // the passcode is always full owner
  $_SESSION['wp_mustpw'] = 0;
  unset($_SESSION['wp_csrf']);
}

// The person driving this session, or null if nobody is logged in.
// A break-glass passcode session returns a synthetic owner.
function current_user(){
  portal_session();
  $id = $_SESSION['wp_uid'] ?? '';
  if ($id === ''){
    if (empty($_SESSION['wp_admin'])) return null;
    return ['id'=>'', 'name'=>'Owner', 'email'=>'', 'role'=>'owner', 'passcode'=>true, 'active'=>true];
  }
  $u = user_by_id($id);
  if (!$u || empty($u['active'])){        // turned off or deleted mid-session
    portal_session(); $_SESSION = []; return null;
  }
  $u['passcode'] = false;
  return $u;
}

function user_role(){ $u = current_user(); return $u ? ($u['role'] ?? 'staff') : ''; }

function user_display_name(){ $u = current_user(); return $u ? ($u['name'] ?? 'Owner') : ''; }

function user_first_name(){
  $n = trim(user_display_name());
  if ($n === '') return '';
  $p = preg_split('/\s+/', $n);
  return $p[0];
}

// ---------------------------------------------------------------- permissions

function user_can($cap, $u = null){
  $u = $u ?? current_user();
  if (!$u) return false;
  $role = $u['role'] ?? 'staff';
  if (!isset(PORTAL_CAPS[$role])) return false;
  return !empty(PORTAL_CAPS[$role][$cap]);
}

// ---------------------------------------------------------------- job scoping (2026-09-07)
// Which jobs may this person open through the admin door? Owner and staff: all
// of them. Sales: only jobs in their brand that carry their user id (set when
// they create the job or are assigned on the roof tab) or their email.
function user_can_open_job($job, $u = null){
  $u = $u ?? current_user();
  if (!$u || !is_array($job)) return false;
  if (function_exists('acc_job_closed_to') && acc_job_closed_to($job, $u)) return false;   // ARC1: an archived job is the owner's only
  if (!empty($u['passcode']) || user_can('all_jobs', $u)) return true;
  if (($u['role'] ?? '') !== 'sales') return false;
  $brand = user_brand($u);
  if ($brand !== '' && (string)($job['brand'] ?? '') !== $brand) return false;
  $uid = (string)($u['id'] ?? '');
  if ($uid !== '' && (string)($job['sales_uid'] ?? '') === $uid) return true;
  $email = user_norm_email($u['email'] ?? '');
  if ($email !== '' && user_norm_email($job['sales_email'] ?? '') === $email) return true;
  return false;
}

// Filter a list of slugs down to the ones this person may open. Loads each job,
// so pass it the index, not every job in memory.
function user_job_slugs($slugs, $u = null){
  $u = $u ?? current_user();
  if ($u && function_exists('acc_archive_ok') && acc_archive_ok($u)) return array_values((array)$slugs);   // ARC1: the owner sees every job, archived ones too
  if ($u && !function_exists('acc_archive_ok') && (!empty($u['passcode']) || user_can('all_jobs', $u))) return array_values((array)$slugs);
  // ARC1: staff now have every job read once to leave archived ones out. Pages ask this once per row (the Jobs page,
  // Today), so the answer is kept for the rest of this request: same login, same list, same answer.
  static $memo = [];
  $key = (string)($u['id'] ?? '') . '|' . (string)($u['role'] ?? '') . '|' . (string)($u['email'] ?? '') . '|' . md5(json_encode(array_values((array)$slugs)));
  if (isset($memo[$key])) return $memo[$key];
  $out = [];
  foreach ((array)$slugs as $s){
    $j = function_exists('load_job') ? load_job($s) : null;
    if ($j && user_can_open_job($j, $u)) $out[] = $s;
  }
  if (count($memo) > 20) $memo = [];
  return $memo[$key] = $out;
}

// Stamp the current Sales login onto a job they just created or measured, so
// it stays theirs. No-op for owner/staff (they see everything anyway).
function user_claim_job(&$job, $u = null){
  $u = $u ?? current_user();
  if (!$u || ($u['role'] ?? '') !== 'sales') return false;
  if (!empty($job['sales_uid'])) return false;
  $job['sales_uid'] = (string)($u['id'] ?? '');
  $job['sales_email'] = user_norm_email($u['email'] ?? '');
  $job['sales_name'] = (string)($u['name'] ?? '');
  return true;
}

// Every active Sales login, for an "assign a salesperson" select.
function users_sales(){
  $out = [];
  foreach (users_all() as $u) if (($u['role'] ?? '') === 'sales' && !empty($u['active'])) $out[] = $u;
  usort($out, fn($a, $b) => strcasecmp($a['name'] ?? '', $b['name'] ?? ''));
  return $out;
}

function cap_reason($cap){
  return PORTAL_CAP_REASONS[$cap] ?? 'Only the owner can do that.';
}

// THE SERVER-SIDE REFUSAL. Every blocked action calls this before doing anything.
// Hiding a button is not security; this is.
function require_cap($cap){
  if (user_can($cap)) return;
  http_response_code(403);
  $reason = cap_reason($cap);
  $who    = user_display_name();
  header('Content-Type: text/html; charset=utf-8');
  echo '<!doctype html><html><head><meta charset="utf-8">'
     . '<meta name="viewport" content="width=device-width,initial-scale=1">'
     . '<title>Not your call</title><style>'
     . 'body{margin:0;background:#f6f2ea;font:16px/1.6 system-ui,Segoe UI,Roboto,sans-serif;color:#23271f}'
     . '.w{max-width:520px;margin:60px auto;background:#fff;border:1px solid #e0d8c8;border-radius:12px;padding:26px}'
     . 'h1{font-size:21px;margin:0 0 10px;color:#1b2a22}'
     . 'a{color:#1b2a22}</style></head><body><div class="w">'
     . '<h1>That one is not yours to do</h1><p>' . esc($reason) . '</p>'
     . '<p style="color:#6b6f64;font-size:14px">Signed in as ' . esc($who !== '' ? $who : 'nobody') . '.</p>'
     . '<p><a href="admin.php">Back to Jobs</a></p></div></body></html>';
  exit;
}

// ---- rendering helpers so a block looks the same everywhere -----------------

// Put on a <button>: greys it out and explains why on hover and to a screen reader.
function cap_attr($cap){
  if (user_can($cap)) return '';
  return ' disabled aria-disabled="true" title="' . esc(cap_reason($cap)) . '"';
}

// The visible reason under a greyed control.
function cap_note($cap){
  if (user_can($cap)) return '';
  return '<div class="capnote">&#128274; ' . esc(cap_reason($cap)) . '</div>';
}

function cap_css(){
  static $done = false; if ($done) return ''; $done = true;
  return '<style id="portal-cap-css">'
    . '.capnote{margin:6px 0 0;font-size:13px;line-height:1.45;color:#6b6f64;background:#f6f2ea;'
    . 'border:1px solid #e0d8c8;border-radius:8px;padding:7px 10px;max-width:460px}'
    . 'button[disabled],.btn[disabled],button[aria-disabled="true"]{opacity:.5;cursor:not-allowed;filter:grayscale(1)}'
    . 'fieldset.caplock{border:0;padding:0;margin:0;min-width:0}'
    // The Services and Prices save bars are a flex row. Let the reason drop onto
    // its own line on a phone instead of being squeezed into a thin column.
    . '.savebar{flex-wrap:wrap}.savebar>span{flex:1 1 240px;min-width:0}'
    . '@media(max-width:620px){.savebar>span{flex:1 1 100%}}'
    . 'fieldset.caplock[disabled] input,fieldset.caplock[disabled] select,fieldset.caplock[disabled] textarea'
    . '{background:#f2efe8;color:#6b6f64;cursor:not-allowed}'
    . '</style>';
}

// ---------------------------------------------------------------- forced change

// Somebody on a temporary password goes to account.php and nowhere else.
function user_gate_password_change(){
  portal_session();
  if (empty($_SESSION['wp_admin'])) return;
  if (empty($_SESSION['wp_mustpw'])) return;
  $self = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
  if ($self === 'account.php') return;
  header('Location: account.php?first=1'); exit;
}

// ---------------------------------------------------------------- attribution

// Who to write on an Activity line. Explicit non-person values ('CRM sync',
// 'Odoo', a client's name) are passed straight through untouched.
function portal_actor_name(){
  $n = user_display_name();
  return $n !== '' ? $n : 'Owner';
}

// ---------------------------------------------------------------- page shell
// A small self-contained shell for the two screens this feature adds (users.php
// and account.php). Same tokens and same look as services.php / package_prices.php,
// which also carry their own CSS because the portal has no shared stylesheet.
function portal_simple_head($title){ ?>
<!DOCTYPE html><html lang="en"><head>
<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
<title><?=esc($title)?></title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<?php if (is_file(__DIR__ . '/portal_theme.css')) echo '<link rel="stylesheet" href="portal_theme.css?v=' . filemtime(__DIR__ . '/portal_theme.css') . '">'; ?>
<style>
:root{--forest:#1b2a22;--ivory:#f6f2ea;--paper:#fbf9f4;--sand:#ece4d6;--ink:#23271f;--muted:#6b6f64;--line:#e0d8c8;--bronze:#b08850;--gold:#d8b878;--red:#a33b2e;--green:#2c6437}
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:'Jost',sans-serif;background:var(--paper);color:var(--ink)}
main{max-width:820px;margin:0 auto;padding:18px 16px 90px}
h2{font-family:'Cormorant Garamond',serif;color:var(--forest);font-size:22px;margin:20px 0 4px}
h3{font-family:'Cormorant Garamond',serif;color:var(--forest);font-size:18px;margin:0 0 8px;font-weight:600}
.intro{font-size:14px;color:var(--muted);line-height:1.6;max-width:660px}
.card{background:#fff;border:1px solid var(--line);border-radius:14px;padding:16px;margin:12px 0 16px;box-shadow:0 1px 3px rgba(27,42,34,.05)}
label{display:block;font-size:11px;letter-spacing:.5px;text-transform:uppercase;color:var(--muted);margin-bottom:4px}
input[type=text],input[type=email],input[type=password],select{width:100%;border:1px solid var(--line);border-radius:9px;padding:11px 10px;font:inherit;font-size:15px;background:var(--paper);min-height:44px}
button,.btn{display:inline-block;background:var(--bronze);color:#fff;border:0;border-radius:9px;padding:12px 18px;font:inherit;font-size:15px;font-weight:600;cursor:pointer;text-decoration:none;min-height:44px}
button.ghost,.btn.ghost{background:transparent;color:var(--forest);border:1px solid var(--line)}
button.small{padding:8px 12px;font-size:14px;min-height:38px}
button.danger{background:#fff;color:var(--red);border:1px solid #dcb4ac}
button:focus-visible,input:focus-visible,select:focus-visible,a:focus-visible{outline:2px solid var(--gold);outline-offset:2px}
.urow{display:flex;gap:12px;align-items:flex-start;flex-wrap:wrap;padding:14px 0;border-top:1px solid #f0ece2}
.urow:first-of-type{border-top:0}
.uwho{flex:1 1 240px;min-width:0}
.uwho .n{font-weight:600;color:var(--forest);font-size:16px}
.uwho .e{color:var(--muted);font-size:13.5px;word-break:break-all}
.uacts{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.tag{display:inline-block;border-radius:999px;padding:2px 10px;font-size:12px;font-weight:600;letter-spacing:.3px}
.tag.owner{background:#f3e3c3;color:#7a5a25}.tag.staff{background:#dbe7f5;color:#1d4e89}.tag.sales{background:#e6efe6;color:#2c6437}
.tag.off{background:#f2efe8;color:#6b6f64}
.flash{background:#eef5ee;border:1px solid #bcd6bc;border-left:4px solid var(--green);border-radius:10px;padding:11px 14px;font-size:14px;color:#1d4020;line-height:1.55;margin:12px 0}
.err{background:#f8ecea;border:1px solid #dcb4ac;border-left:4px solid var(--red);border-radius:10px;padding:11px 14px;font-size:14px;color:#7c2d21;line-height:1.55;margin:12px 0}
.tempbox{background:#fdf7e8;border:2px solid var(--gold);border-radius:12px;padding:16px;margin:12px 0}
.tempbox .pw{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:26px;font-weight:700;color:var(--forest);letter-spacing:1px;background:#fff;border:1px solid var(--line);border-radius:9px;padding:12px 14px;margin:10px 0;display:inline-block;user-select:all;word-break:break-all}
.note{background:#faf7f0;border:1px dashed var(--line);border-radius:10px;padding:11px 14px;font-size:13.5px;color:var(--muted);line-height:1.6;margin:10px 0}
@media(max-width:620px){.uacts{width:100%}.uacts form{flex:1 1 auto}.uacts button{width:100%}}
</style></head><body>
<?php }


// ---------------------------------------------------------------- job login wall (2026-08-31)
const USER_RESET_HOURS = 4;
const USER_RESET_PER_EMAIL = 5;
const USER_RESET_PER_IP = 10;
const USER_RESET_GENERIC = 'If that email is on a portal account, we sent a link. Check your inbox (and spam). If you do not remember the email, call the office.';

function portal_from_office(){ return (defined('PORTAL_SMTP_FROM') && PORTAL_SMTP_FROM !== '') ? PORTAL_SMTP_FROM : 'info@wallabyhomes.com'; }   // v1.4: one sender everywhere

function portal_client_ip(){
  $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
  return preg_match('/^[0-9a-fA-F:.]+$/', $ip) ? $ip : '0';
}

function portal_reset_rate_file(){ return DATA_DIR . '/reset-rate.json'; }

function portal_reset_rate_ok($email, $ip){
  $f = portal_reset_rate_file();
  $now = time();
  $data = is_file($f) ? json_decode((string)file_get_contents($f), true) : [];
  if (!is_array($data)) $data = [];
  $cut = $now - 3600;
  $email = user_norm_email($email);
  $emHits = [];
  foreach (($data['e'] ?? []) as $k => $arr){
    $keep = array_values(array_filter((array)$arr, fn($t) => (int)$t > $cut));
    if ($keep) $emHits[$k] = $keep;
  }
  $ipHits = [];
  foreach (($data['i'] ?? []) as $k => $arr){
    $keep = array_values(array_filter((array)$arr, fn($t) => (int)$t > $cut));
    if ($keep) $ipHits[$k] = $keep;
  }
  $eCount = count($emHits[$email] ?? []);
  $iCount = count($ipHits[$ip] ?? []);
  if ($eCount >= USER_RESET_PER_EMAIL || $iCount >= USER_RESET_PER_IP){
    $data = ['e'=>$emHits,'i'=>$ipHits];
    @file_put_contents($f, json_encode($data), LOCK_EX);
    @chmod($f, 0600);
    return false;
  }
  $emHits[$email][] = $now;
  $ipHits[$ip][] = $now;
  $data = ['e'=>$emHits,'i'=>$ipHits];
  @file_put_contents($f, json_encode($data), LOCK_EX);
  @chmod($f, 0600);
  return true;
}

function user_ensure_job_person($email, $name, $role){
  $email = user_norm_email($email);
  $role = in_array($role, PORTAL_JOB_ROLES, true) ? $role : 'client';
  if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return null;
  $u = user_by_email($email);
  if ($u){
    if (in_array($u['role'] ?? '', PORTAL_ADMIN_ROLES, true)) return $u;
    if (($u['role'] ?? '') !== $role){
      user_update($u['id'], function($fresh) use ($role){
        if (!in_array($fresh['role'] ?? '', PORTAL_ADMIN_ROLES, true)) $fresh['role'] = $role;
        return $fresh;
      });
      $u = user_by_id($u['id']);
    }
    return $u;
  }
  $name = trim(mb_substr((string)$name, 0, 80));
  if ($name === '') $name = ucfirst($role);
  $u = [
    'id' => user_new_id(),
    'name' => $name,
    'email' => $email,
    'role' => $role,
    'hash' => '',
    'must_change' => true,
    'temp_expires' => 0,
    'active' => true,
    'created' => time(),
    'last_login' => 0,
  ];
  return user_append($u);
}

function user_issue_reset_token($u){
  $token = bin2hex(random_bytes(32));
  $hash = hash('sha256', $token);
  $exp = time() + (USER_RESET_HOURS * 3600);
  user_update($u['id'], function($fresh) use ($hash, $exp){
    $fresh['reset_hash'] = $hash;
    $fresh['reset_exp'] = $exp;
    return $fresh;
  });
  return $token;
}

function user_by_reset_token($token){
  $token = preg_replace('/[^a-f0-9]/', '', strtolower((string)$token));
  if (strlen($token) !== 64) return null;
  $h = hash('sha256', $token);
  foreach (users_all() as $u){
    if (!empty($u['reset_hash']) && hash_equals((string)$u['reset_hash'], $h)
        && !empty($u['reset_exp']) && time() <= (int)$u['reset_exp']
        && !empty($u['active'])) return $u;
  }
  return null;
}

function user_clear_reset($id){
  user_update($id, function($fresh){
    unset($fresh['reset_hash'], $fresh['reset_exp']);
    return $fresh;
  });
}

function user_send_reset_mail($u, $token, $kind = 'reset'){
  $url = rtrim(PORTAL_BASE_URL, '/') . '/account.php?reset=' . urlencode($token);
  $hours = USER_RESET_HOURS;
  $sub = $kind === 'set' ? 'Set your Wallaby portal password' : 'Reset your Wallaby portal password';
  $plain = "Use this link to " . ($kind === 'set' ? 'set' : 'reset') . " your portal password. It works once and expires in {$hours} hours.\n\n{$url}\n\nIf you did not ask for this, you can ignore it. Call the office if you need help.";
  $b = job_brand(['brand'=>'homes']);
  portal_notify($sub, $plain, [
    'to' => $u['email'],
    'from' => portal_from_office(),
    'heading' => $b['name'] ?? 'Wallaby Homes',
    'sub' => $kind === 'set' ? 'Set your password' : 'Reset your password',
    'intro' => 'This link works once and expires in ' . $hours . ' hours.',
    'cta' => [$url, $kind === 'set' ? 'Set password' : 'Reset password'],
    'note' => 'If you did not ask for this, ignore the email and call the office.',
  ]);
}

function user_forgot_password($email){
  $email = user_norm_email($email);
  $generic = USER_RESET_GENERIC;
  if (!portal_reset_rate_ok($email !== '' ? $email : 'blank', portal_client_ip())){
    return $generic;
  }
  if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return $generic;
  $u = user_by_email($email);
  if ($u && !empty($u['active'])){
    $token = user_issue_reset_token($u);
    user_send_reset_mail($u, $token, 'reset');
  }
  return $generic;
}

function job_link_kind($job){
  if (!empty($job['clientkey']) && hash_equals($job['clientkey'], (string)($_REQUEST['k'] ?? ''))) return 'client';
  if (!empty($job['permitkey']) && hash_equals($job['permitkey'], (string)($_REQUEST['p'] ?? ''))) return 'inspector';
  if (!empty($job['teamkey']) && hash_equals($job['teamkey'], (string)($_REQUEST['t'] ?? ''))) return 'team';
  return 'crew';
}

function job_email_for_kind($job, $kind){
  if ($kind === 'client') return user_norm_email($job['client_email'] ?? '');
  return '';
}

/**
 * FD1 (10 Dec 2026): has the person signed in here been let into this job's page as a client (c), inspector (p) or
 * team member (t)? The job page sets these flags only after its sign-in wall. A link key in the address alone is never
 * a sign-in, so every door that serves a job's files or takes a client's press asks this instead of comparing keys.
 * The flag must also still be true of the person: someone taken off the job, or a second person signed in on the
 * same browser, is refused at once. Office logins, and a browser with no login at all (the sign-in switched off),
 * go by the flag alone, as the job page does.
 */
function portal_job_flag($job, $flag){
  if (!is_array($job) || ($slug = (string)($job['slug'] ?? '')) === '') return false;
  if (function_exists('portal_session')) portal_session();
  $f = $_SESSION['wp_files'][$slug] ?? null;
  if (!is_array($f) || empty($f[$flag])) return false;
  $kind = ['c' => 'client', 'p' => 'inspector', 't' => 'team'][$flag] ?? '';
  $u = function_exists('current_user') ? current_user() : null;
  if (function_exists('acc_job_closed_to') && acc_job_closed_to($job, $u)) return false;   // ARC1: a pass from before the job was archived counts for nothing
  if ($kind !== '' && $u && !in_array($u['role'] ?? '', PORTAL_ADMIN_ROLES, true) && empty($u['passcode']) && !job_user_allowed($job, $kind, $u)) return false;
  return true;
}

function job_user_allowed($job, $kind, $u){
  if (!$u) return false;
  if (function_exists('acc_job_closed_to') && acc_job_closed_to($job, $u)) return false;   // ARC1: an archived job is locked to everyone but the owner
  $role = $u['role'] ?? '';
  if (in_array($role, ['owner','staff'], true) || !empty($u['passcode'])) return true;
  if ($role === 'sales') return user_can_open_job($job, $u);   // their own jobs, any link kind
  if ($role !== $kind && !(function_exists('si_on') && si_on() && in_array($role, PORTAL_JOB_ROLES, true))) return false;   // SIGNIN: one person can be the engineer on one job and the inspector's contact on another; the email checks below decide
  $email = user_norm_email($u['email'] ?? '');
  // CORE3: the rulebook's one list of people decides (core/access.php acc_job_people), the same list the sign-in links
  // come from. The lines below are the old copy, used only if the rulebook is missing.
  if (function_exists('acc_person_on_job')) return acc_person_on_job($job, $email, (string)$kind);
  if ($kind === 'client'){
    $want = user_norm_email($job['client_email'] ?? '');
    if (function_exists('tc1_is_client2_email') && tc1_is_client2_email($job, $email)) return true;   // TC1: Client 2 opens the client page too
    return $want !== '' && $email === $want;
  }
  if ($kind === 'team'){
    foreach (($job['team'] ?? []) as $tm){
      if (function_exists('rl1_on_team') && !rl1_on_team($tm)) continue;   // RL1: an inspector's card opens the inspector page, not the team page
      if (user_norm_email($tm['email'] ?? '') === $email && $email !== '') return true;
    }
    return false;
  }
  if ($kind === 'inspector'){
    // Scoped like everyone else. A job with no permitting address on it does not
    // mean "any inspector may read it" - it means nobody has been given it yet.
    $want = user_norm_email($job['permit_email'] ?? '');
    if ($want !== '' && $email === $want) return true;
    // RL1: the people on the Team tab whose role opens the inspector page (a building inspector, the city's contact)
    if ($email !== '' && function_exists('rl1_inspectors')) foreach (rl1_inspectors($job) as $tm) if (user_norm_email($tm['email'] ?? '') === $email) return true;
    return false;
  }
  if ($kind === 'crew'){
    // Crew see only the jobs they are on. This used to return true for every
    // job in the portal, which meant one crew login could open all of them.
    foreach (($job['team'] ?? []) as $tm){
      if (function_exists('rl1_on_team') && !rl1_on_team($tm)) continue;   // RL1: not the inspector's page
      if ($email !== '' && user_norm_email($tm['email'] ?? '') === $email) return true;
    }
    foreach (($job['crew'] ?? []) as $cm){
      $ce = is_array($cm) ? ($cm['email'] ?? '') : $cm;
      if ($email !== '' && user_norm_email($ce) === $email) return true;
    }
    return false;
  }
  return false;
}

function portal_maybe_send_setpw($job, $kind){
  $email = job_email_for_kind($job, $kind);
  if ($kind === 'team'){
    return;
  }
  if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) return;
  $name = $kind === 'client' ? (string)($job['client'] ?? 'Client') : ucfirst($kind);
  $u = user_ensure_job_person($email, $name, $kind);
  if (!$u) return;
  if (!empty($u['hash']) && empty($u['must_change'])) return;
  $last = (int)($u['setpw_sent'] ?? 0);
  if ($last && (time() - $last) < 86400) return;
  if (!portal_reset_rate_ok($email, portal_client_ip())) return;
  $token = user_issue_reset_token($u);
  user_update($u['id'], function($fresh){ $fresh['setpw_sent'] = time(); return $fresh; });
  user_send_reset_mail($u, $token, 'set');
}

function portal_job_login_html($job, $kind, $msg, $err){
  $b = job_brand($job);
  $title = esc($b['name'] ?? 'Wallaby') . ' portal';
  $next = htmlspecialchars($_SERVER['REQUEST_URI'] ?? 'job.php', ENT_QUOTES, 'UTF-8');
  echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">';
  echo '<title>Sign in</title>';
  echo '<style>body{margin:0;background:#f6f2ea;font:16px/1.55 Jost,system-ui,sans-serif;color:#23271f}';
  echo '.w{max-width:420px;margin:48px auto;background:#fff;border:1px solid #e0d8c8;border-radius:14px;padding:28px 24px}';
  echo 'h1{font-family:Georgia,serif;font-size:26px;color:#1b2a22;margin:0 0 8px}';
  echo 'p{color:#6b6f64;font-size:15px}label{display:block;font-size:12px;letter-spacing:.4px;text-transform:uppercase;margin:12px 0 4px}';
  echo 'input{width:100%;box-sizing:border-box;padding:12px;border:1px solid #e0d8c8;border-radius:9px;font:inherit}';
  echo 'button{margin-top:14px;background:#b08850;color:#fff;border:0;border-radius:9px;padding:12px 18px;font:inherit;font-weight:600;width:100%;cursor:pointer}';
  echo '.msg{background:#eef5ee;border:1px solid #bcd6bc;padding:10px 12px;border-radius:9px;color:#1d4020;font-size:14px}';
  echo '.err{background:#f8ecea;border:1px solid #dcb4ac;padding:10px 12px;border-radius:9px;color:#7c2d21;font-size:14px}';
  echo 'a{color:#1b2a22}</style></head><body><div class="w">';
  echo '<h1>Sign in</h1><p>This project page is only for people on the job. Use the email we have on file.</p>';
  if ($msg) echo '<p class="msg">'.esc($msg).'</p>';
  if ($err) echo '<p class="err">'.esc($err).'</p>';
  echo '<form method="post"><input type="hidden" name="act" value="job_login">';
  echo '<label>Email</label><input type="email" name="email" autocomplete="username" required>';
  echo '<label>Password</label><input type="password" name="password" autocomplete="current-password" required>';
  echo '<button>Sign in</button></form>';
  echo '<form method="post" style="margin-top:18px"><input type="hidden" name="act" value="job_forgot">';
  echo '<label>Forgot password</label><input type="email" name="email" placeholder="Email on file" required>';
  echo '<button class="ghost" style="background:#fff;color:#1b2a22;border:1px solid #e0d8c8">Email me a reset link</button></form>';
  echo '<p style="margin-top:16px;font-size:13px">If you do not remember the email, call the office. We will not look it up from a form.</p>';
  echo '</div></body></html>';
}

/**
 * ARC1 (10 Dec 2026): an archived job is locked. Anyone but an owner login gets this short page instead of the sign-in
 * wall: no sign-in box, no link emailed, nothing about the job (not its name or address). An owner who is not signed in
 * can sign in to the office from here.
 */
function portal_job_closed_page($job){
  if (function_exists('portal_session')) portal_session();
  http_response_code(403);
  header('X-Robots-Tag: noindex, nofollow');
  header('Cache-Control: no-store');
  header('Content-Type: text/html; charset=utf-8');
  $b = function_exists('job_brand') ? job_brand($job) : [];
  $e = function($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
  $brand = (string)($b['name'] ?? 'Wallaby');
  $phone = (string)($b['phone'] ?? '');
  $tel = (string)($b['tel'] ?? '') !== '' ? (string)$b['tel'] : preg_replace('/\D+/', '', $phone);
  echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
     . '<meta name="robots" content="noindex,nofollow"><title>' . $e($brand) . '</title></head>'
     . '<body style="margin:0;background:#f6f2ea;color:#1b2a22;font:17px/1.5 Jost,Arial,sans-serif">'
     . '<main style="max-width:460px;margin:14vh auto 0;padding:28px 24px;background:#fff;border:1px solid #e4dccb;border-radius:14px">'
     . '<h1 style="font-size:22px;margin:0 0 10px">This project page is closed</h1>'
     . '<p style="margin:0 0 14px">The project is finished or on hold, so its page is no longer open.</p>'
     . '<p style="margin:0">Need something from it? Call ' . $e($brand) . ($tel !== '' ? ' at <a href="tel:' . $e($tel) . '" style="color:#1b2a22;font-weight:600">' . $e($phone) . '</a>' : '') . '.</p>'
     . '<p style="margin:22px 0 0;font-size:14px"><a href="admin.php" style="color:#6b6a5f">Office sign-in</a></p>'
     . '</main></body></html>';
  exit;
}

function portal_require_job_login($job){
  if (function_exists('acc_job_closed_to') && acc_job_closed_to($job, function_exists('current_user') ? current_user() : null)) portal_job_closed_page($job);   // ARC1: locked, before any sign-in wall or email
  if (function_exists('si_require_job_login') && function_exists('si_on') && si_on()) return si_require_job_login($job);   // SIGNIN: email-me-my-link, no password for job pages
  portal_session();
  $_SESSION['wp_return'] = $_SERVER['REQUEST_URI'] ?? 'job.php';
  $kind = job_link_kind($job);
  $act = (string)($_POST['act'] ?? '');
  $msg = ''; $err = '';

  if ($act === 'job_forgot'){
    $msg = user_forgot_password($_POST['email'] ?? '');
  }

  if ($act === 'job_login'){
    [$u, $lerr] = user_attempt_login($_POST['email'] ?? '', $_POST['password'] ?? '');
    if ($lerr) $err = $lerr;
    elseif (!job_user_allowed($job, $kind, $u)) $err = 'That login cannot open this page. Call the office if you need access.';
    else {
      portal_login_user($u);
      header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'job.php'));
      exit;
    }
  }

  $u = current_user();
  if ($u && !empty($u['must_change']) && !in_array($u['role'] ?? '', PORTAL_ADMIN_ROLES, true)){
    header('Location: account.php?first=1'); exit;
  }
  if ($u && job_user_allowed($job, $kind, $u)) return $kind;

  if ($act === '' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'){
    portal_maybe_send_setpw($job, $kind);
  }

  http_response_code(401);
  header('X-Robots-Tag: noindex, nofollow');
  portal_job_login_html($job, $kind, $msg, $err);
  exit;
}
