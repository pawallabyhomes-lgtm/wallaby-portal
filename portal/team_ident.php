<?php
// team_ident.php (v2.4) - remembers WHICH team member is on this device, so nobody re-picks their name.
//  - A personal link (?me=...) or a name picked once is kept in a signed, long-lived, HttpOnly cookie.
//  - The member's email is kept too, so the same person is recognised on every other job they are on.
//  - It only decides whose name goes on uploads and notes. It grants no access: the team link still does that.
// Used two ways: included by job.php (team_ident_early), and called by the page itself (POST) when a name is picked.

if (!function_exists('team_ident_secret')){
  function team_ident_secret(){
    $base = (defined('PORTAL_PASSCODE') ? (string)PORTAL_PASSCODE : '') . '|' . __DIR__ . '|wp-team-ident-v1';
    return hash('sha256', $base, true);
  }
  function team_ident_read(){
    $raw = (string)($_COOKIE['wp_tm'] ?? '');
    if ($raw === '' || strpos($raw, '.') === false) return ['e' => '', 'm' => []];
    [$p, $sig] = explode('.', $raw, 2);
    if (!hash_equals(hash_hmac('sha256', $p, team_ident_secret()), $sig)) return ['e' => '', 'm' => []];
    $d = json_decode((string)base64_decode(strtr($p, '-_', '+/')), true);
    if (!is_array($d)) return ['e' => '', 'm' => []];
    return ['e' => strtolower(trim((string)($d['e'] ?? ''))), 'm' => is_array($d['m'] ?? null) ? $d['m'] : []];
  }
  function team_ident_write(array $d){
    if (headers_sent()) return false;
    if (count($d['m']) > 40) $d['m'] = array_slice($d['m'], -40, null, true);
    $p = rtrim(strtr(base64_encode(json_encode(['e' => $d['e'], 'm' => $d['m']])), '+/', '-_'), '=');
    $val = $p . '.' . hash_hmac('sha256', $p, team_ident_secret());
    $empty = ($d['e'] === '' && !$d['m']);
    return setcookie('wp_tm', $empty ? '' : $val, [
      'expires' => $empty ? time() - 3600 : time() + 400 * 86400, 'path' => '/',
      'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'httponly' => true, 'samesite' => 'Lax',
    ]);
  }
  function team_ident_member(array $job, string $id){
    if ($id === '') return null;
    foreach (($job['team'] ?? []) as $tm){ if ((string)($tm['id'] ?? '') === $id) return (function_exists('rl1_on_team') && !rl1_on_team($tm)) ? null : $tm; }   // RL1: an inspector's card is not a team page identity
    return null;
  }
  function team_ident_by_email(array $job, string $email){
    $email = strtolower(trim($email)); if ($email === '') return null; $hit = null;
    foreach (($job['team'] ?? []) as $tm){ if (function_exists('rl1_on_team') && !rl1_on_team($tm)) continue; if (strtolower(trim((string)($tm['email'] ?? ''))) === $email){ if ($hit) return null; $hit = $tm; } } // two people sharing an email: do not guess (RL1: inspector cards are not team page identities)
    return $hit;
  }
  // Called by job.php before any output, on the team page. Works out who this is and makes ?me behave as if it was in the link.
  function team_ident_early(array $job){
    $slug = (string)($job['slug'] ?? ''); if ($slug === '') return '';
    $d = team_ident_read(); $before = $d;
    $tm = null;
    // v2.8.1: an explicit ?me= in the address now beats the login match below. Before this, a
    // signed-in owner was always recognised as himself, so the "view this page as" picker changed
    // the address and nothing else - it could never draw the page as anybody but Winston.
    $__asked = (string)($_GET['me'] ?? '');
    if ($__asked !== '') $tm = team_ident_member($job, $__asked);
    $__preview = ($tm && function_exists('is_admin') && is_admin());
    $u = (!$tm && function_exists('current_user')) ? current_user() : null;               // 0. the login says who this is
    if ($u){
      $tm = team_ident_by_email($job, (string)($u['email'] ?? ''));
      if (!$tm && trim((string)($u['name'] ?? '')) !== ''){ $hits = []; foreach (($job['team'] ?? []) as $x){ if (function_exists('rl1_on_team') && !rl1_on_team($x)) continue; if (strcasecmp(trim((string)($x['name'] ?? '')), trim((string)$u['name'])) === 0) $hits[] = $x; } if (count($hits) === 1) $tm = $hits[0]; }
    }
    if (!$tm) $tm = team_ident_member($job, (string)($_GET['me'] ?? ''));       // 1. personal link
    if (!$tm && isset($d['m'][$slug])) $tm = team_ident_member($job, (string)$d['m'][$slug]); // 2. remembered for this job
    if (!$tm && $d['e'] !== '') $tm = team_ident_by_email($job, $d['e']);      // 3. same person, another job
    if (!$tm){ if (isset($d['m'][$slug])){ unset($d['m'][$slug]); team_ident_write($d); } return ''; }
    // v2.8.1: an owner previewing someone else is looking, not claiming an identity. Remember nothing,
    // so his own team view is not left stuck as the landscape architect afterwards.
    if (!empty($__preview)){ $_GET['me'] = $_REQUEST['me'] = (string)$tm['id']; return (string)$tm['id']; }
    $d['m'][$slug] = (string)$tm['id'];
    $em = strtolower(trim((string)($tm['email'] ?? ''))); if ($em !== '') $d['e'] = $em;
    if ($d != $before || mt_rand(1, 20) === 1) team_ident_write($d);            // also refreshes the expiry now and then
    $_GET['me'] = $_REQUEST['me'] = (string)$tm['id'];
    return (string)$tm['id'];
  }
}

// ---- called directly by the page when someone picks (or un-picks) their name ----
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__){
  require_once __DIR__ . '/lib.php';
  header('Content-Type: application/json'); header('Cache-Control: no-store');
  if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'){ http_response_code(405); exit('{"ok":false}'); }
  $job = load_job((string)($_POST['j'] ?? ''));
  $okKey = $job && !empty($job['teamkey']) && hash_equals((string)$job['teamkey'], (string)($_POST['t'] ?? ''));
  if (!$okKey || !((is_admin() && (!function_exists('user_can_open_job') || user_can_open_job($job))) || portal_job_flag($job, 't'))){ http_response_code(403); exit('{"ok":false}'); }   // FD1: the team page's own sign-in, never the key alone
  $d = team_ident_read(); $slug = (string)$job['slug'];
  if (($_POST['act'] ?? '') === 'forget'){ unset($d['m'][$slug]); $d['e'] = ''; team_ident_write($d); exit('{"ok":true}'); }
  $tm = team_ident_member($job, (string)($_POST['member'] ?? ''));
  if (!$tm){ http_response_code(400); exit('{"ok":false}'); }
  $d['m'][$slug] = (string)$tm['id'];
  $em = strtolower(trim((string)($tm['email'] ?? ''))); $d['e'] = $em; // picking a name re-anchors the email too
  team_ident_write($d);
  exit('{"ok":true}');
}
