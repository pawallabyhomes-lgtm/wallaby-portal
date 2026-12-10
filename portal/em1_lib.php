<?php
if (PHP_SAPI !== 'cli' && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === basename(__FILE__)){ http_response_code(404); exit('Not found.'); }   // a library, never a page
// em1_lib.php - change EM1 (Winston, 9 Dec 2026): portal emails and the people they go to.
//
// Found on a real job on 9 Dec: group updates and client messages arrived with no subject; the group update's
// portal button pointed at a short link that was not the person's own; the client message always went to every
// owner; a group update could not carry a document; every owner AND every team member was ticked by default; and
// office sign-ins kept dropping.
//
// What is here:
//   em1_client_url / em1_team_url   each person's own full link (the format client message emails already use)
//   em1_group_people                who a group update goes to, with each one's link; anyone without a working link
//                                   stops the whole send (nothing goes out)
//   em1_doc                         the document picked for a group update, attached to the email (Internal-only never)
//   em1_subject                     every email has a subject, on one line, safe for any mail program
//   em1_log_send                    a client message goes in "Sent history" too, so every email can be checked later
//   em1_session_dir                 where sign-ins are kept (portal_session in lib.php uses it)

/** Every email has a subject: one line, no control characters, never empty. */
function em1_subject($s, $fallback = 'A message from WallabyPortal'){
  $s = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1F\x7F]/', ' ', (string)$s)));
  if ($s === '') $s = trim(preg_replace('/\s+/u', ' ', (string)$fallback));
  if ($s === '') $s = 'A message from WallabyPortal';
  return mb_substr($s, 0, 200);
}
/** The subject as a mail header: plain ASCII as it is, anything else encoded so every mail program shows it right. */
function em1_subject_header($s){
  $s = em1_subject($s);
  if (preg_match('/^[\x20-\x7E]*$/', $s)) return $s;
  return function_exists('mb_encode_mimeheader') ? mb_encode_mimeheader($s, 'UTF-8', 'B', "\r\n") : $s;
}

/** The message portal_smtp_send hands the mail server: the headers, then To and Subject, then ONE blank line, then
 *  the body. The headers passed in may end with a line break of their own; before EM1 that made a second blank line
 *  in front of To and Subject, so mail programs read them as part of the message and showed no subject. */
function em1_smtp_data($headers, $to, $subject, $body){
  $subject = (string)$subject;
  // a subject already encoded by its caller (=?UTF-8?B?...?=) is kept, folded lines and all; anything else is cleaned
  $subj = preg_match('/^=\?[A-Za-z0-9-]+\?[BbQq]\?/', $subject) ? preg_replace('/[\r\n]+(?![ \t])/', ' ', $subject) : em1_subject_header($subject);
  $to = preg_replace('/[\r\n]+/', '', (string)$to);
  return rtrim((string)$headers, "\r\n") . "\r\nTo: " . $to . "\r\nSubject: " . $subj . "\r\n\r\n" . $body;
}

/** The client's own link: https://portal.wallabyhomes.com/<job>?k=<client key>. '' when there is no working key. */
function em1_client_url($job){
  $slug = (string)($job['slug'] ?? ''); $k = (string)($job['clientkey'] ?? '');
  if (!function_exists('valid_slug') || !valid_slug($slug) || !preg_match('/^[A-Za-z0-9_-]{6,80}$/', $k)) return '';
  return rtrim((string)PORTAL_BASE_URL, '/') . '/' . $slug . '?k=' . rawurlencode($k);
}
/** A team member's own link: the team page, opened as that person. '' when there is no working key or id. */
function em1_team_url($job, $tm){
  $insp = function_exists('rl1_is_inspector') && rl1_is_inspector($tm);   // RL1: an inspector's own link opens the inspector page
  $slug = (string)($job['slug'] ?? ''); $k = (string)($job[$insp ? 'permitkey' : 'teamkey'] ?? ''); $id = (string)($tm['id'] ?? '');
  if (!function_exists('valid_slug') || !valid_slug($slug) || !preg_match('/^[A-Za-z0-9_-]{6,80}$/', $k) || !preg_match('/^[A-Za-z0-9_-]{1,60}$/', $id)) return '';
  return rtrim((string)PORTAL_BASE_URL, '/') . '/' . $slug . ($insp ? '?p=' : '?t=') . rawurlencode($k) . '&me=' . rawurlencode($id);
}

/**
 * Who a group update goes to, from the ticks posted. Returns [people, no-link names, no-email names].
 * Each person: label (name and role, for Sent history), name, email, url, client (bool), first (first name).
 * The same tick fields as before: to_client (client 1), mc1_up[] (other clients, MC1), to_client2 (TC1), ids[] (team).
 */
function em1_group_people($job, $post){
  $people = []; $nolink = []; $noemail = [];
  $ok = fn($e) => is_string($e) && trim($e) !== '' && filter_var(trim($e), FILTER_VALIDATE_EMAIL);
  $seen = [];
  $add = function($p) use (&$people, &$nolink, &$seen, &$noemail){
    $k = strtolower(trim($p['email']));
    if (isset($seen[$k])) { $noemail[] = $p['name'] . ' (same email as ' . $seen[$k] . ', sent once)'; return; }   // one email each
    $seen[$k] = $p['name'];
    if ($p['url'] === '') { $nolink[] = $p['name']; return; }
    $people[] = $p;
  };
  $cUrl = em1_client_url($job);
  $f1 = function_exists('tc1_first') ? tc1_first((string)($job['client'] ?? '')) : '';
  if (!empty($post['to_client'])){
    $nm = trim((string)($job['client'] ?? '')) !== '' ? trim((string)$job['client']) : 'The owner';
    $c1id = (function_exists('mc1_on_job') && mc1_on_job($job)) ? (string)(mc1_people($job)[0]['id'] ?? '') : '';
    if ($ok($job['client_email'] ?? '')) $add(['label' => $nm . ' (owner)', 'name' => $nm, 'email' => trim($job['client_email']), 'url' => em1_own($job, $cUrl, $c1id), 'client' => true, 'first' => $f1]);
    else $noemail[] = $nm;
  }
  if (function_exists('mc1_on_job') && mc1_on_job($job)){
    $want = array_filter((array)($post['mc1_up'] ?? []), 'is_string');
    foreach (array_slice(mc1_people($job), 1) as $p){
      if (!in_array($p['id'], $want, true)) continue;
      $nm = $p['name'] !== '' ? $p['name'] : 'Client ' . $p['n'];
      if (!$p['ok']) { $noemail[] = $nm; continue; }
      $add(['label' => $nm . ' (' . ($p['role'] === 'contact' ? 'contact' : 'owner') . ')', 'name' => $nm, 'email' => $p['email'], 'url' => em1_own($job, $cUrl, $p['id']), 'client' => true, 'first' => $p['first']]);
    }
  } elseif (function_exists('tc1_has2') && tc1_has2($job) && !empty($post['to_client2'])){
    $p = tc1_person($job, 2); $nm = $p['name'] !== '' ? $p['name'] : 'Client 2';
    if ($p['ok']) $add(['label' => $nm . ' (owner)', 'name' => $nm, 'email' => $p['email'], 'url' => $cUrl, 'client' => true, 'first' => $p['first']]);
    else $noemail[] = $nm;
  }
  $ids = array_filter((array)($post['ids'] ?? []), 'is_string');
  foreach ((array)($job['team'] ?? []) as $tm){
    if (!is_array($tm) || !in_array((string)($tm['id'] ?? ''), $ids, true)) continue;
    $nm = trim((string)($tm['name'] ?? '')) !== '' ? trim((string)$tm['name']) : 'A team member';
    if (!$ok($tm['email'] ?? '')) { $noemail[] = $nm; continue; }
    $add(['label' => $nm . (trim((string)($tm['role'] ?? '')) !== '' ? ' (' . trim($tm['role']) . ')' : ''), 'name' => $nm, 'email' => trim($tm['email']), 'url' => em1_team_url($job, $tm), 'client' => false, 'first' => '', 'insp' => function_exists('rl1_is_inspector') && rl1_is_inspector($tm)]);   // RL1: insp, the permitting page
  }
  return [$people, $nolink, $noemail];
}

/** A client's own link on a job with the client list: the client link with &me=<their id>, as client message emails
 *  have it (MC1), so the sign-in link goes straight to that person. */
function em1_own($job, $url, $id){
  if ($url === '' || $id === '' || !preg_match('/^c[1-9][0-9]{0,3}$/', (string)$id)) return $url;
  return function_exists('mc1_own_link') ? mc1_own_link($job, $url, $id) : $url;
}

/** The biggest file a group update attaches (a mail server takes about 25 MB once the file is encoded). */
function em1_attach_max(){ return 15 * 1024 * 1024; }
/**
 * The document picked for a group update ("sectionId|file", as the picker posts it). Any folder but Internal-only,
 * never an agreement waiting for a signature. Returns [doc or null, why not]; [null, ''] when none was picked.
 * doc: path, name (the download name), label, type, sec, file.
 */
function em1_doc($job, $ref){
  $ref = (string)$ref;
  if ($ref === '') return [null, ''];
  if (strpos($ref, '|') === false) return [null, 'That document is not on this job any more. Pick it again.'];
  [$secId, $file] = explode('|', $ref, 2);
  $file = basename($file);
  if ($file === '' || $file[0] === '.') return [null, 'That document is not on this job any more. Pick it again.'];
  foreach ((array)($job['sections'] ?? []) as $sec){
    if (!is_array($sec) || (string)($sec['id'] ?? '') !== $secId) continue;
    if ((string)($sec['vis'] ?? 'all') === 'owner') return [null, 'A document in an Internal-only folder cannot be sent.'];
    foreach ((array)($sec['items'] ?? []) as $it){
      if (!is_array($it) || (string)($it['file'] ?? '') !== $file) continue;
      if (!empty($it['contract']) && !empty($it['sig_req']) && empty($it['approval'])) return [null, 'An agreement waiting for a signature is signed on the client\'s page, not sent by email.'];
      $dir = function_exists('sec_files_dir') ? sec_files_dir((string)$job['slug'], $sec) : (DATA_DIR . '/' . $job['slug'] . '/files');
      $path = $dir . '/' . $file;
      if (!is_file($path)) return [null, 'That document\'s file is missing. Upload it again.'];
      if (filesize($path) > em1_attach_max()) return [null, 'That document is over 15 MB, too big to attach to an email. Pick a smaller one, or send the update without it: people can open it on their own page.'];
      $label = (string)(($it['label'] ?? '') !== '' ? $it['label'] : $file);
      $name = function_exists('dl_name') ? dl_name($it) : $file;
      $name = preg_replace('/[^A-Za-z0-9._ -]+/', '-', (string)$name);
      $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
      if ($ext !== '' && !str_ends_with(strtolower($name), '.' . $ext)) $name .= '.' . $ext;
      return [['path' => $path, 'name' => $name, 'label' => $label, 'type' => em1_mime($ext), 'sec' => $secId, 'file' => $file], ''];
    }
    return [null, 'That document is not on this job any more. Pick it again.'];
  }
  return [null, 'That document is not on this job any more. Pick it again.'];
}
function em1_mime($ext){
  $t = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'heic' => 'image/heic',
        'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'zip' => 'application/zip', 'dwg' => 'application/octet-stream', 'dxf' => 'application/octet-stream',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
  return $t[strtolower((string)$ext)] ?? 'application/octet-stream';
}

/** "Sent history" on the Updates tab: one line for an email that went out, under the job's lock. */
function em1_log_send($slug, array $row, $activity = ''){
  if (!function_exists('job_update')) return;
  $row += ['subject' => '', 'body' => '', 'date' => date('M j, Y g:i A'), 'count' => 0, 'to' => []];
  $who = '';
  if ($activity !== '' && function_exists('portal_actor_name')) $who = (string)portal_actor_name();
  job_update((string)$slug, function(&$j) use ($row, $activity, $who){
    $j['sends'] ??= []; $j['sends'][] = $row;
    if ($activity !== '' && function_exists('log_activity')) log_activity($j, 'send', $activity, $who !== '' ? $who : 'You');
    return true;
  });
}
/** Who a client message was emailed to, by name, from what admin.php's send kept on it. */
function em1_msg_names($job, $msg){
  if (is_array($msg) && isset($msg['mail_ids']) && is_array($msg['mail_ids'])){
    $out = [];
    foreach ($msg['mail_ids'] as $id) $out[] = (string)($msg['to_full'][$id] ?? $id);
    return $out;
  }
  $out = [];
  if (trim((string)($job['client_email'] ?? '')) !== '') $out[] = trim((string)($job['client'] ?? '')) !== '' ? trim((string)$job['client']) : 'The client';
  if (function_exists('tc1_has2') && tc1_has2($job)){ $p = tc1_person($job, 2); if ($p['ok']) $out[] = $p['name'] !== '' ? $p['name'] : 'Client 2'; }
  return $out;
}

/**
 * Where sign-ins are kept. The server's own clean-up deletes idle sessions in its default folder after 24 minutes
 * (php.ini's session.gc_maxlifetime), long before the portal's own 12 hours, so Winston was signed out twice in an
 * hour. The portal keeps its sessions in its own folder in wallaby-secure instead. '' = use the server's default.
 */
function em1_session_dir(){
  $d = defined('PORTAL_SESSION_DIR') ? (string)PORTAL_SESSION_DIR : (__DIR__ . '/../../wallaby-secure/sessions');
  if ($d === '') return '';
  if (!is_dir($d)) { $old = umask(0077); @mkdir($d, 0700, true); umask($old); }
  if (is_dir($d) && is_writable($d)) return $d;
  // review S4: falling back would bring the 24-minute sign-outs back, so it is written in the PHP error log (once a
  // day at most)
  $flag = sys_get_temp_dir() . '/wallaby-em1-sessions-warned-' . date('Ymd');
  if (!is_file($flag)) { @touch($flag); error_log('WallabyPortal EM1: the sessions folder ' . $d . ' is missing or not writable by ' . (function_exists('posix_geteuid') ? (string)posix_geteuid() : 'php') . '; sign-ins fall back to the server default (24-minute clean-up). Create it as the web user, mode 700.'); }
  return '';
}
