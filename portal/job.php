<?php
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/quote_lib.php';

// ---------- v13.1: per-section file order (newest first by default) ----------
if (!function_exists('sec_sort_mode')){
  function sec_sort_mode($sec){
    $m = $sec['sort'] ?? 'new';
    return in_array($m, ['new','old','az'], true) ? $m : 'new';
  }
  // Returns the same rows with their ORIGINAL keys, so every edit/delete/approval form
  // that posts the array index keeps working. 'old' is the pre-v13.1 upload order.
  function sec_sorted_items($items, $mode){
    $items = is_array($items) ? $items : [];
    if ($mode === 'old') return $items;
    if ($mode === 'az'){
      uasort($items, fn($a, $b) => strnatcasecmp((($a['label'] ?? '') ?: ($a['file'] ?? '')), (($b['label'] ?? '') ?: ($b['file'] ?? ''))));
      return $items;
    }
    return array_reverse($items, true);
  }
}
if (is_file(__DIR__ . '/roof_lib.php')) require_once __DIR__ . '/roof_lib.php';   // roofing line, optional
if (is_file(__DIR__ . '/layout_lib.php')) require_once __DIR__ . '/layout_lib.php'; // client page block order, optional
// Client page blocks are captured, then printed in the owner's chosen order (2026-09-07).
// For crew / team / inspector views the blocks print straight through, as before.
$CLB = []; $clCapture = false;
function clb_begin(){ global $clCapture; if ($clCapture) ob_start(); }
function clb_end($key){ global $clCapture, $CLB; if ($clCapture) $CLB[$key] = ob_get_clean(); }
$slug = $_REQUEST['j'] ?? '';
$job = load_job($slug);
// short/personal link: /portal/<code> lands here as ?j=<code>. If it's not a real job,
// try to resolve it as a short code -> real job + the right audience key (+ member id).
if (!$job){
  $lnk = link_resolve($slug);
  if ($lnk){
    $job = load_job($lnk['slug'] ?? '');
    if ($job){
      $aud = $lnk['aud'] ?? '';
      if ($aud === 'client'){ $_REQUEST['k'] = $_GET['k'] = $job['clientkey'] ?? ''; }
      elseif ($aud === 'permit'){ $_REQUEST['p'] = $_GET['p'] = $job['permitkey'] ?? ''; if (!empty($lnk['member'])) $_REQUEST['me'] = $_GET['me'] = $lnk['member']; }   // RL1: an inspector's own link names them
      elseif ($aud === 'team'){ $_REQUEST['t'] = $_GET['t'] = $job['teamkey'] ?? ''; if (!empty($lnk['member'])) $_REQUEST['me'] = $_GET['me'] = $lnk['member']; }
    }
  }
}
if (!$job){ http_response_code(404); exit('Job not found. Check the link or call the office.'); }
$b = job_brand($job);
if (is_file(__DIR__ . '/contract_sign.php')) require_once __DIR__ . '/contract_sign.php';   // v2.3: contracts are read and signed on this page
$files = 'cfile.php?j=' . rawurlencode($job['slug']) . '&f=';   // v1.4: files go through the gate; the data folder no longer answers direct requests
$isClient = !empty($job['clientkey']) && hash_equals($job['clientkey'], (string)($_REQUEST['k'] ?? ''));
$isPermit = !$isClient && !empty($job['permitkey']) && hash_equals($job['permitkey'], (string)($_REQUEST['p'] ?? ''));
$isTeam = !$isClient && !$isPermit && !empty($job['teamkey']) && hash_equals($job['teamkey'], (string)($_REQUEST['t'] ?? ''));
portal_require_job_login($job);
if (function_exists('cph_open')) $job = cph_open($job);   // CP2a: a Pools or Homes job copies its brand's client-home defaults once, if it has not yet, and schedule tasks get stable ids. Never marks the job updated.
if ($isTeam && is_file(__DIR__ . '/team_ident.php')){ require_once __DIR__ . '/team_ident.php'; team_ident_early($job); }   // v2.4: know the team member from their login, personal link or this device
$owner = is_admin(); // resolve before any output (session must start before headers are sent)
$canFiles = $isClient || $isPermit || $isTeam || $owner;
if ($canFiles){
  portal_session();
  $_SESSION['wp_files'][$job['slug']] = [
    'c' => $isClient, 'p' => $isPermit, 't' => $isTeam, 'o' => $owner,
  ];
}
$teamUrl = $isTeam ? PORTAL_BASE_URL . '/' . $job['slug'] . '?t=' . urlencode($job['teamkey']) : '';
$qErr = '';
$isRoof = (($job['brand'] ?? '') === 'roof') && function_exists('roof_render_client');
if ($isClient && $isRoof && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['act'] ?? '') === 'quote_approve'){
  // Roofing only: the client confirms the house before anything can be signed.
  // An independent crew goes out on this one, so the confirmation is recorded
  // with the same identity and timestamp as the signature.
  if (empty($_POST['prop_ok'])){ $qErr = 'Please confirm this is your house first.'; }
  else {
    $job['property_check']['client_confirmed'] = ['name' => trim(mb_substr($_POST['name'] ?? '', 0, 80)), 'date' => date('M j, Y g:i A'), 'iso' => date('c'),
      'ip' => preg_match('/^[0-9a-fA-F:.]+$/', (string)($_SERVER['REMOTE_ADDR'] ?? '')) ? $_SERVER['REMOTE_ADDR'] : '', 'ua' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200), 'address' => (string)($job['property_check']['address'] ?? '')];
    save_job($job);
    $qErr = quote_client_post($job, $b);
  }
} elseif ($isClient) $qErr = quote_client_post($job, $b);
if ($isRoof && !empty($job['quote']['approval']) && empty($job['roof']['synced'])){ roof_sync_after_approval($job); $job['roof']['synced'] = true; save_job($job); }
$qOk = isset($_GET['qok']);

$msgSent = false; $msgErr = '';
// v1.4: every client and team form carries the session token, like the office screens do
function job_csrf_ok(){ portal_session(); return hash_equals((string)($_SESSION['wp_csrf'] ?? 'x'), (string)($_POST['csrf'] ?? '')); }
if ($isClient && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['act'] ?? '') === 'client_msg' && job_csrf_ok()){
  if (($_POST['company'] ?? '') !== ''){ /* honeypot: bots fill this, humans never see it */ }
  else {
    $text = trim($_POST['message'] ?? '');
    $name = trim(mb_substr($_POST['name'] ?? '', 0, 80));
    if ($name === '' && function_exists('tc1_viewer')) $name = (string)(tc1_viewer($job)['name'] ?? '');   // TC1: a message with no name typed is from the client signed in
    if ($text === ''){ $msgErr = 'Type a message first.'; }
    elseif (mb_strlen($text) > 3000){ $msgErr = 'That message is too long. Please keep it under 3000 characters.'; }
    else {
      $re = trim(mb_substr($_POST['re'] ?? '', 0, 120));
      $job['messages'] ??= [];
      $job['messages'][] = ['text'=>mb_substr($text, 0, 3000), 'name'=>$name, 'date'=>date('M j, Y g:i A'), 'from'=>'client', 're'=>$re];
      log_activity($job, 'message', ($name !== '' ? $name : 'The client') . ' sent a message', $name);
      save_job($job);
      portal_notify(
        'Portal message - ' . $job['name'],
        "New message on the job portal.\n\nJob: {$job['name']}\nFrom: " . ($name !== '' ? $name : 'client') . "\nSent: " . date('M j, Y g:i A') . "\n\n" . $text . "\n\nOpen the job: " . PORTAL_BASE_URL . "/admin.php?job=" . urlencode($job['slug']),
        [
          'heading' => $b['name'],
          'sub' => 'New message from your client',
          'rows' => array_filter(['Job' => $job['name'], 'From' => ($name !== '' ? $name : 'Client'), 'About' => ($re !== '' ? $re : null), 'Sent' => date('M j, Y g:i A')]),
          'message' => $text,
          'cta' => [PORTAL_BASE_URL . '/admin.php?job=' . urlencode($job['slug']), 'Open this job in the portal'],
        ]
      );
      if (function_exists('ms1_client_wrote')) ms1_client_wrote($job, $name, $text);   // MS1: a text to the owner's phone, sent after this page has answered
      header('Location: ' . PORTAL_BASE_URL . '/' . $job['slug'] . '?k=' . urlencode($job['clientkey']) . '&sent=1'); exit;
    }
  }
}
$msgSent = isset($_GET['sent']);

// client approves a flagged document (typed name + drawn signature)
$apErr = '';
if ($isClient && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['act'] ?? '') === 'client_approve' && job_csrf_ok()){
  $secId = $_POST['sec'] ?? ''; $file = $_POST['file'] ?? '';
  $name = trim(mb_substr($_POST['name'] ?? '', 0, 80));
  $sig = $_POST['sig'] ?? '';
  if ($name === ''){ $apErr = 'Type your name first.'; }
  elseif (!preg_match('#^data:image/png;base64,[A-Za-z0-9+/=]+$#', $sig) || strlen($sig) > 400000){ $apErr = 'Please draw your signature in the box.'; }
  else {
    $png = base64_decode(substr($sig, 22));
    if (substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n"){ $apErr = 'The signature did not come through. Please try again.'; }
    else {
      $done = false;
      foreach ($job['sections'] as $si => $sec2){
        if ($sec2['id'] !== $secId) continue;
        if (sec_is_internal($sec2)) continue;   // an internal section is not signable from a shared link
        if (!acc_can_open_file($job, (string)$file, ['client'])) continue;   // CORE2: the client signs only what the rulebook lets them open (their folders, an agreement released to them, a document sent to them)
        foreach ($sec2['items'] as $ii => $it2){
          $multi = !empty($it2['signers']) && is_array($it2['signers']);
          $remaining = $multi ? count($it2['signers']) - count($it2['approvals'] ?? []) : 0;
          if ($it2['file'] === $file && !empty($it2['sig_req']) && (empty($it2['approval']) || ($multi && $remaining > 0))){
            if (!empty($it2['open_until']) && strtotime($it2['open_until']) < strtotime('today')){ $apErr = 'This document is no longer open for signature. Please contact us and we will re-issue it.'; break 2; }
            if (function_exists('cx_ack_check') && ($cxAck = cx_ack_check($it2, $_POST, $job)) !== ''){ $apErr = $cxAck; break 2; }   // CX3: every item ticked, and the wording it was made from, or no signature is taken
            if (!empty($it2['contract']) && function_exists('si_sign_check') && ($siErr = si_sign_check($job, $_POST)) !== ''){ $apErr = $siErr; break 2; }   // SIGNIN: the 6-digit code emailed to the signer, before an agreement is signed
            if (function_exists('mc1_sign_own_line') && ($mc1Err = mc1_sign_own_line($job, $it2, $_POST)) !== ''){ $apErr = $mc1Err; break 2; }   // MC1: a client signs their own line
            $dir = DATA_DIR . '/' . $job['slug'] . '/files';
            $sf = 'sig-' . bin2hex(random_bytes(4)) . '.png';
            file_put_contents("$dir/$sf", $png); @chmod("$dir/$sf", 0644);
            // A signature is only worth what you can prove about it. The typed
            // name is what they wrote; everything after it is what the portal
            // KNOWS - the account they had to sign in as, when it happened to
            // the second, where from, and a fingerprint of the exact file they
            // agreed to, so a later regeneration cannot be confused with this.
            $signer = function_exists('current_user') ? current_user() : null;
            $apath  = $dir . '/' . $it2['file'];
            $approvalRec = [
              'name'  => $name,
              'date'  => date('M j, Y g:i A'),
              'sig'   => $sf,
              'uid'   => $signer['id'] ?? '',
              'email' => $signer['email'] ?? '',
              'uname' => $signer['name'] ?? '',
              'role'  => $signer['role'] ?? '',
              'iso'   => date('c'),
              'ip'    => preg_match('/^[0-9a-fA-F:.]+$/', (string)($_SERVER['REMOTE_ADDR'] ?? '')) ? $_SERVER['REMOTE_ADDR'] : '',
              'ua'    => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200),
              'doc'   => is_file($apath) ? hash_file('sha256', $apath) : ($it2['sha256'] ?? ''),
            ];
            if (function_exists('cx_ack_record')) $approvalRec = cx_ack_record($it2, $approvalRec, $_POST);   // CX3: the ticks are kept with the signature
            if (function_exists('si_sign_record')) $approvalRec = si_sign_record($job, $approvalRec, $_POST);   // SIGNIN: the identity check is kept with the signature
            if ($multi){
              // Every titleholder signs. Each signature is recorded on its own; the
              // document counts as approved only when the last one is in.
              $sidx = (int)($_POST['signer'] ?? -1);
              $signerName = $it2['signers'][$sidx]['name'] ?? '';
              foreach (($it2['approvals'] ?? []) as $prev) if ((int)($prev['signer_idx'] ?? -1) === $sidx){ $apErr = 'That person has already signed.'; break 3; }
              $approvalRec['signer_idx'] = $sidx; $approvalRec['signer'] = $signerName;
              $job['sections'][$si]['items'][$ii]['approvals'][] = $approvalRec;
              $left = count($it2['signers']) - count($job['sections'][$si]['items'][$ii]['approvals']);
              if ($left <= 0){
                // every signer is in: the headline approval names all of them, first to last
                $allNames = [];
                foreach ($job['sections'][$si]['items'][$ii]['approvals'] as $ar) if (!empty($ar['name'])) $allNames[] = $ar['name'];
                $job['sections'][$si]['items'][$ii]['approval'] = $approvalRec + ['all' => true, 'count' => count($it2['signers'])];
                $job['sections'][$si]['items'][$ii]['approval']['name'] = implode(' and ', $allNames);
                $job['sections'][$si]['items'][$ii]['approval']['last_signer'] = $approvalRec['name'];
              }
              log_activity($job, 'approval', $name . ' signed ' . ($it2['label'] ?: $it2['file']) . ($left > 0 ? ' (' . $left . ' signature' . ($left > 1 ? 's' : '') . ' still to come)' : ' (all signatures in)'), $name);
            } else {
              $job['sections'][$si]['items'][$ii]['approval'] = $approvalRec;
              log_activity($job, 'approval', $name . ' approved ' . ($it2['label'] ?: $it2['file']), $name);
            }
            if (!empty($it2['contract']) && !empty($job['sections'][$si]['items'][$ii]['approval']) && function_exists('contract_finalise_signed')){
              // v2.3: every titleholder has signed - stamp the signed PDF with its certificate page now
              $fin = contract_finalise_signed($job, $si, $ii);
              if (!empty($fin['ok'])) log_activity($job, 'upload', 'Signed PDF produced: ' . $job['sections'][$si]['items'][$ii]['label'] . ' (' . (int)$fin['pages'] . ' pages)', 'Portal');
              else log_activity($job, 'upload', 'Signed PDF could NOT be produced: ' . ($fin['error'] ?? 'unknown') . ' - signatures are on file, regenerate from the Contracts tab', 'Portal');
            }
            save_job($job);
            $lbl = $it2['label'] ?: $it2['file'];
            if (!(function_exists('cx4_after_sign') && cx4_after_sign($job, $si, $ii, $b)))   // CX4: agreements send one "fully signed" email, and the signed copy to the client
            portal_notify(
              'Approved: ' . $lbl . ' - ' . $job['name'],
              "The client approved a document.\n\nJob: {$job['name']}\nDocument: $lbl\nApproved by: $name\nWhen: " . date('M j, Y g:i A') . "\n\nSignature is on file in the portal.",
              [
                'heading' => $b['name'],
                'sub' => 'Document approved by your client',
                'rows' => ['Job' => $job['name'], 'Document' => $lbl, 'Approved by' => $name, 'When' => date('M j, Y g:i A')],
                'cta' => [PORTAL_BASE_URL . '/admin.php?job=' . urlencode($job['slug']), 'Open this job in the portal'],
                'note' => 'The drawn signature is stored with the job record.',
              ]
            );
            $done = true; break 2;
          }
        }
      }
      if ($done && function_exists('cx4_room_return') && ($cxRet = cx4_room_return($job, $_POST)) !== ''){ header('Location: ' . $cxRet); exit; }   // CX4: back to the signing room's receipt
      if ($done){ header('Location: ' . PORTAL_BASE_URL . '/' . $job['slug'] . '?k=' . urlencode($job['clientkey']) . '&approved=1'); exit; }
      if (empty($apErr)) $apErr = 'That document is not awaiting approval anymore.';
    }
  }
}
if ($isClient && function_exists('cx4_room_error')) cx4_room_error($job, $_POST, $apErr);   // CX4: a client's signature from the room that was not taken goes back to the room, with the reason
$apDone = isset($_GET['approved']);

$clientUpErr = '';
$clientUp = isset($_GET['up']) && $isClient ? (int)$_GET['up'] : 0;
if ($isClient && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['act'] ?? '') === 'client_upload' && job_csrf_ok()){
  $sec_i = null;
  foreach ($job['sections'] as $k2 => $s2) if (($s2['id'] ?? '') === ($_POST['sec'] ?? '')){ $sec_i = $k2; break; }
  $svis = $sec_i !== null ? ($job['sections'][$sec_i]['vis'] ?? 'all') : '';
  $sshown = $sec_i !== null && (($job['sections'][$sec_i]['shown'] ?? 'show') !== 'hide');
  if ($sec_i === null || !$sshown || in_array($svis, ['owner','permit']) || !acc_can_upload_to($job['sections'][$sec_i], 'client')){   // CORE2: only a folder on the client's page
    $clientUpErr = 'That section is not open for uploads.';
  } else {
    $dir = DATA_DIR . '/' . $job['slug'] . '/files';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $errs = []; $saved = 0; $names = [];
    $who = trim($job['client'] ?? '') !== '' ? $job['client'] : 'Client';
    if (function_exists('tc1_viewer_name')) $who = tc1_viewer_name($job, $who);   // TC1: the client who is signed in
    if (!empty($_FILES['files'])){
      $F = $_FILES['files'];
      $n = is_array($F['name']) ? count($F['name']) : 0;
      for ($k2=0; $k2<$n; $k2++){
        if ($F['error'][$k2] === UPLOAD_ERR_NO_FILE) continue;
        $orig = $F['name'][$k2];
        if ($F['error'][$k2] !== UPLOAD_ERR_OK){ $errs[] = "$orig: upload failed (file may be over the server size limit)"; continue; }
        $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        if (!in_array($ext, PORTAL_ALLOWED_EXT)){ $errs[] = "$orig: file type .$ext not allowed"; continue; }
        if ($F['size'][$k2] > PORTAL_MAX_UPLOAD_MB * 1048576){ $errs[] = "$orig: bigger than " . PORTAL_MAX_UPLOAD_MB . " MB"; continue; }
        $try = stored_filename($dir, $orig);
        if (!move_uploaded_file($F['tmp_name'][$k2], "$dir/$try")){ $errs[] = "$orig: could not save"; continue; }
        @chmod("$dir/$try", 0644);
        $lbl = trim(mb_substr($_POST['label'] ?? '', 0, 120));
        $item = ['file'=>$try,
                 'label'=>$lbl !== '' ? $lbl : preg_replace('/[-_]+/',' ', preg_replace('/\.[^.]+$/', '', clean_filename($orig))),
                 'rev'=>trim(mb_substr($_POST['rev'] ?? '', 0, 40)), 'date'=>date('M j, Y'), 'ts'=>time(),
                 'size'=>filesize("$dir/$try"), 'type'=>item_kind($ext), 'by'=>$who];
        $th = make_thumb($dir, $try);
        if ($th) $item['thumb'] = $th;
        $job['sections'][$sec_i]['items'][] = $item;
        $names[] = $item['label'];
        $saved++;
      }
      if ($saved){ log_activity($job, 'upload', $who . ' uploaded ' . $saved . ' document' . ($saved>1?'s':'') . ' to ' . ($job['sections'][$sec_i]['name'] ?? 'a section'), $who); save_job($job); }
    }
    if ($errs){ $clientUpErr = implode(' / ', $errs); }
    if ($saved){
      $secName = $job['sections'][$sec_i]['name'];
      $plain = "New document" . ($saved > 1 ? 's' : '') . " from the client.\n\nJob: {$job['name']}\nSection: $secName\nUploaded by: $who\nFiles: " . implode(', ', $names) . "\nWhen: " . date('M j, Y g:i A');
      $o = [
        'heading' => $b['name'],
        'sub' => 'New document from your client',
        'rows' => ['Job' => $job['name'], 'Section' => $secName, 'Uploaded by' => $who, 'Files' => implode(', ', $names), 'When' => date('M j, Y g:i A')],
        'cta' => [PORTAL_BASE_URL . '/admin.php?job=' . urlencode($job['slug']) . '&tab=files', 'Open this job in the portal'],
      ];
      portal_notify('Client upload - ' . $secName . ' - ' . $job['name'], $plain, $o);
      if ($clientUpErr === ''){ header('Location: ' . PORTAL_BASE_URL . '/' . $job['slug'] . '?k=' . urlencode($job['clientkey']) . '&up=' . $saved . '#sec-' . preg_replace('/[^a-z0-9]/', '', $job['sections'][$sec_i]['id'])); exit; }
    }
    if ($clientUpErr === '' && !$saved){ $clientUpErr = 'No file was chosen. Tap the upload box, pick your files, then hit Upload.'; }
  }
}

// ---- project team actions: notes, document uploads, contact details (team link only) ----
$teamErr = ''; $me = null; $meIdx = -1;
if ($isTeam && $_SERVER['REQUEST_METHOD'] === 'POST' && job_csrf_ok()){
  $tact = $_POST['act'] ?? '';
  // v1.4: the login says who this is. The dropdown is only a fallback for a member with no login yet.
  $meLogin = function_exists('current_user') ? current_user() : null;
  $memberPost = (string)($_POST['member'] ?? '');
  if ($meLogin && !empty($meLogin['email'])) foreach (($job['team'] ?? []) as $tm) if ((!function_exists('rl1_on_team') || rl1_on_team($tm)) && strcasecmp(trim((string)($tm['email'] ?? '')), trim((string)$meLogin['email'])) === 0){ $memberPost = (string)($tm['id'] ?? $memberPost); break; }
  foreach (($job['team'] ?? []) as $ti => $tm){
    if (function_exists('rl1_on_team') && !rl1_on_team($tm)) continue;   // RL1: an inspector's card never posts on the team page
    if (($tm['id'] ?? '') === $memberPost){ $me = $tm; $meIdx = $ti; break; }
  }

  if ($tact === 'team_msg' && ($_POST['company_hp'] ?? '') === ''){
    $text = trim($_POST['message'] ?? '');
    if (!$me){ $teamErr = 'Pick your name first so everyone knows who is writing.'; }
    elseif ($text === ''){ $teamErr = 'Type a note first.'; }
    elseif (mb_strlen($text) > 3000){ $teamErr = 'Keep notes under 3000 characters.'; }
    else {
      $job['teammsgs'] ??= [];
      $job['teammsgs'][] = ['text'=>mb_substr($text, 0, 3000), 'name'=>$me['name'], 'date'=>date('M j, Y g:i A'), 'from'=>'team'];
      log_activity($job, 'note', $me['name'] . ' left a team note', $me['name']);
      save_job($job);
      $who = $me['name'] . (($me['role'] ?? '') !== '' ? ' (' . $me['role'] . ')' : '');
      $plain = "New note on the team portal.\n\nJob: {$job['name']}\nFrom: $who\nSent: " . date('M j, Y g:i A') . "\n\n" . $text . "\n\nOpen the team page: $teamUrl";
      $o = [
        'heading' => $b['name'],
        'sub' => 'New note from the project team',
        'rows' => ['Job' => $job['name'], 'From' => $who, 'Sent' => date('M j, Y g:i A')],
        'message' => $text,
        'cta' => [$teamUrl, 'Open the team page'],
      ];
      portal_notify('Team note - ' . $job['name'], $plain, $o + ['cta' => [PORTAL_BASE_URL . '/admin.php?job=' . urlencode($job['slug']) . '&tab=team', 'Open this job in the portal']]);
      portal_notify_team($job, 'Team note - ' . $job['name'], $plain, $o, trim($me['email'] ?? ''));
      header('Location: ' . $teamUrl . '&sent=1#teamnotes'); exit;
    }
  }

  if ($tact === 'team_info'){
    if (!$me){ $teamErr = 'Pick your name first, then fill in your details.'; }
    else {
      $em = trim(mb_substr($_POST['email'] ?? '', 0, 120));
      if ($em !== '' && !filter_var($em, FILTER_VALIDATE_EMAIL)){ $teamErr = 'That email address does not look right.'; }
      else {
        $job['team'][$meIdx]['company'] = trim(mb_substr($_POST['co'] ?? '', 0, 120));
        $job['team'][$meIdx]['phone'] = trim(mb_substr($_POST['phone'] ?? '', 0, 40));
        $job['team'][$meIdx]['email'] = $em;
        save_job($job);
        header('Location: ' . $teamUrl . '&saved=1#teamdir'); exit;
      }
    }
  }

  if ($tact === 'team_upload'){
    $sec_i = null;
    foreach ($job['sections'] as $k2 => $s2) if (($s2['id'] ?? '') === ($_POST['sec'] ?? '')){ $sec_i = $k2; break; }
    $svis = $sec_i !== null ? ($job['sections'][$sec_i]['vis'] ?? 'all') : '';
    if (!$me){ $teamErr = 'Pick your name in the upload box first, so the document is credited to you.'; }
    elseif (function_exists('rl1_can_upload') && !rl1_can_upload($me)){ $teamErr = 'Your role on this job does not upload documents. Call the office if you need to send one.'; }   // RL1
    elseif ($sec_i === null || (($job['sections'][$sec_i]['shown'] ?? 'show') === 'hide') || in_array($svis, ['owner','permit']) || !acc_can_upload_to($job['sections'][$sec_i], 'team')){ $teamErr = 'That section is not open for team uploads.'; }   // CORE2: only a folder on the team page (never Client only)
    elseif (function_exists('docf_team_can_upload') && !docf_team_can_upload($job, (string)($me['id'] ?? ''), (string)($_POST['sec'] ?? ''))){ $teamErr = 'That folder is not the one set aside for you. Your documents go in ' . docf_my_folder_names($job, (string)($me['id'] ?? '')) . '.'; }  // v2.6
    else {
      $dir = DATA_DIR . '/' . $job['slug'] . '/files';
      if (!is_dir($dir)) mkdir($dir, 0755, true);
      $errs = []; $saved = 0; $names = [];
      if (!empty($_FILES['files'])){
        $F = $_FILES['files'];
        $n = is_array($F['name']) ? count($F['name']) : 0;
        for ($k2=0; $k2<$n; $k2++){
          if ($F['error'][$k2] === UPLOAD_ERR_NO_FILE) continue;
          $orig = $F['name'][$k2];
          if ($F['error'][$k2] !== UPLOAD_ERR_OK){ $errs[] = "$orig: upload failed (file may be over the server size limit)"; continue; }
          $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
          if (!in_array($ext, PORTAL_ALLOWED_EXT)){ $errs[] = "$orig: file type .$ext not allowed"; continue; }
          if ($F['size'][$k2] > PORTAL_MAX_UPLOAD_MB * 1048576){ $errs[] = "$orig: bigger than " . PORTAL_MAX_UPLOAD_MB . " MB"; continue; }
          $try = stored_filename($dir, $orig);
          if (!move_uploaded_file($F['tmp_name'][$k2], "$dir/$try")){ $errs[] = "$orig: could not save"; continue; }
          @chmod("$dir/$try", 0644);
          $lbl = trim(mb_substr($_POST['label'] ?? '', 0, 120));
          $item = ['file'=>$try,
                   'label'=>$lbl !== '' ? $lbl : preg_replace('/[-_]+/',' ', preg_replace('/\.[^.]+$/', '', clean_filename($orig))),
                   'rev'=>trim(mb_substr($_POST['rev'] ?? '', 0, 40)), 'date'=>date('M j, Y'), 'ts'=>time(),
                   'size'=>filesize("$dir/$try"), 'type'=>item_kind($ext), 'by'=>$me['name']];
          $th = make_thumb($dir, $try);
          if ($th) $item['thumb'] = $th;
          $job['sections'][$sec_i]['items'][] = $item;
          $names[] = $item['label'];
          $saved++;
        }
        if ($saved){ log_activity($job, 'upload', $me['name'] . ' uploaded ' . $saved . ' document' . ($saved>1?'s':'') . ' to ' . ($job['sections'][$sec_i]['name'] ?? 'a section'), $me['name']); save_job($job); }
      }
      if ($errs){ $teamErr = implode(' / ', $errs); }
      if ($saved){
        $secName = $job['sections'][$sec_i]['name'];
        $who = $me['name'] . (($me['role'] ?? '') !== '' ? ' (' . $me['role'] . ')' : '');
        $plain = "New document" . ($saved > 1 ? 's' : '') . " on the team portal.\n\nJob: {$job['name']}\nSection: $secName\nUploaded by: $who\nFiles: " . implode(', ', $names) . "\nWhen: " . date('M j, Y g:i A') . "\n\nSee it here: $teamUrl";
        $o = [
          'heading' => $b['name'],
          'sub' => 'New document on the team portal',
          'rows' => ['Job' => $job['name'], 'Section' => $secName, 'Uploaded by' => $who, 'Files' => implode(', ', $names), 'When' => date('M j, Y g:i A')],
          'cta' => [$teamUrl, 'Open the team page'],
        ];
        portal_notify('Team upload - ' . $secName . ' - ' . $job['name'], $plain, $o + ['cta' => [PORTAL_BASE_URL . '/admin.php?job=' . urlencode($job['slug']) . '&tab=files', 'Open this job in the portal']]);
        portal_notify_team($job, 'New document - ' . $secName . ' - ' . $job['name'], $plain, $o, trim($me['email'] ?? ''));
        if ($teamErr === ''){ header('Location: ' . $teamUrl . '&up=' . $saved . '#sec-' . preg_replace('/[^a-z0-9]/', '', $job['sections'][$sec_i]['id'])); exit; }
      }
      if ($teamErr === '' && !$saved){ $teamErr = 'No file was chosen. Tap the upload box, pick your files, then hit Upload.'; }
    }
  }
}
$teamSent = $isTeam && isset($_GET['sent']);
$teamSaved = $isTeam && isset($_GET['saved']);
$teamUp = $isTeam ? (int)($_GET['up'] ?? 0) : 0;

// Log + notify when anyone opens a portal page. Skips the owner (Winston himself when signed into admin).
// Throttle: a new "visit" counts after a 30-min gap for the same viewer; logged to the activity feed every visit,
// and Winston is emailed at most once per person per day so refreshes never spam him.
if (!$owner && $_SERVER['REQUEST_METHOD'] === 'GET' && ($isTeam || $isClient || $isPermit)){
  if ($isClient){
    $vkey = 'client';
    $vname = trim($job['client'] ?? '') !== '' ? $job['client'] : 'The owner';
    if (function_exists('tc1_viewer_name')) $vname = tc1_viewer_name($job, $vname);   // TC1: the client who opened it
    $pageLabel = 'homeowner page';
  } elseif ($isPermit){
    $vkey = 'permit'; $vname = 'Inspector / permitting'; $pageLabel = 'permitting page';
    if (function_exists('rl1_inspectors')){   // RL1: the person on the inspector page, by their sign-in (never by the link, which anyone can edit), one visit record each
      $__iu = function_exists('current_user') ? current_user() : null; $__ie = strtolower(trim((string)($__iu['email'] ?? '')));
      if ($__ie !== '') foreach (rl1_inspectors($job) as $__it){
        if (strtolower(trim((string)($__it['email'] ?? ''))) === $__ie){ $vname = (string)$__it['name']; $vkey = 'permit:' . (string)($__it['id'] ?? ''); break; }
      }
    }
  } else {
    $vkey = 'team'; $vname = 'A team member'; $pageLabel = 'team page';
    $mid = (string)($_GET['me'] ?? '');
    if ($mid !== ''){ foreach (($job['team'] ?? []) as $tm){ if (($tm['id'] ?? '') === $mid){ $vname = $tm['name']; $vkey = 'team:' . $mid; break; } } }
  }
  $now = time();
  $job['views'] ??= [];
  $rec = $job['views'][$vkey] ?? ['ts' => 0, 'nd' => ''];
  if ($now - ($rec['ts'] ?? 0) > 1800){
    $rec['ts'] = $now;
    log_activity($job, 'view', $vname . ' opened the ' . $pageLabel, $vname);
    $today = date('Y-m-d');
    // v2.0: ON unless config.php says PORTAL_NOTIFY_VIEWS = false. (v1.4 turned this off in favour of
    // a digest that v1.7 then deleted, so for a week nobody was told about any login at all.)
    if (($rec['nd'] ?? '') !== $today && (!defined('PORTAL_NOTIFY_VIEWS') || PORTAL_NOTIFY_VIEWS)){
      $rec['nd'] = $today;
      if (!function_exists('portal_owner_emails') && is_file(__DIR__ . '/digest.php')) require_once __DIR__ . '/digest.php';
      foreach (function_exists('portal_owner_emails') ? portal_owner_emails() : ['info@wallabyhomes.com'] as $ownerTo)
      portal_notify('Portal opened - ' . $vname . ' - ' . $job['name'],
        $vname . " just opened the portal.\n\nWho: {$vname}\nPage: {$pageLabel}\nJob: {$job['name']}\nOpened: " . date('M j, Y g:i A') . "\n\n(At most one email per person per day; every visit is in the Activity log.)",
        [
          'heading' => $b['name'],
          'sub' => 'Someone opened the portal',
          'rows' => ['Who' => $vname, 'Page' => ucfirst($pageLabel), 'Job' => $job['name'], 'Opened' => date('M j, Y g:i A')],
          'cta' => [PORTAL_BASE_URL . '/admin.php?job=' . urlencode($job['slug']) . '&tab=activity', 'See the activity log'],
          'replyto' => 'info@wallabyhomes.com',
          'to' => $ownerTo,
        ]
      );
    }
    $job['views'][$vkey] = $rec;
    // keep the legacy last-view fields the admin screen already shows
    if ($isClient){ $job['client_last_view_ts'] = $now; $job['client_last_view'] = date('M j, Y g:i A'); }
    elseif ($isTeam){ $job['team_last_view_ts'] = $now; $job['team_last_view'] = date('M j, Y g:i A'); }
    save_job($job);
  }
}
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8">

<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?=esc($job['name'])?> | <?=esc($b['name'])?></title>
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#1b2a22">
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<?php if (is_file(__DIR__ . '/portal_theme.css')) echo '<link rel="stylesheet" href="portal_theme.css?v=' . filemtime(__DIR__ . '/portal_theme.css') . '">'; ?>
<style>
:root{--forest:#1b2a22;--ivory:#f6f2ea;--paper:#fbf9f4;--sand:#ece4d6;--ink:#23271f;--muted:#6b6f64;--line:#e0d8c8;--bronze:#b08850;--gold:#d8b878}
<?php if (function_exists('client_note_css')) echo client_note_css(); ?>
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:'Jost',sans-serif;background:var(--paper);color:var(--ink);-webkit-font-smoothing:antialiased}
header{background:var(--forest);padding:16px 20px;display:flex;align-items:center;justify-content:space-between}
header .brand{font-family:'Cormorant Garamond',serif;color:var(--ivory);font-size:22px;font-weight:600}
header a.call{color:var(--gold);text-decoration:none;font-size:15px;font-weight:500;white-space:nowrap}
.job{background:var(--forest);color:var(--ivory);padding:4px 20px 26px;text-align:center}
.job .tag{display:inline-block;font-size:11px;letter-spacing:2.5px;text-transform:uppercase;color:var(--gold);border:1px solid rgba(216,184,120,.45);border-radius:20px;padding:5px 14px;margin-bottom:12px}
.job h1{font-family:'Cormorant Garamond',serif;font-weight:600;font-size:clamp(26px,6vw,38px);line-height:1.15}
.job p{color:#cfd6cd;font-size:14px;margin-top:6px}
main{max-width:840px;margin:0 auto;padding:22px 16px 10px}
h2{font-family:'Cormorant Garamond',serif;color:var(--forest);font-size:23px;margin:24px 0 10px}
.shead{display:flex;align-items:center;gap:10px;flex-wrap:wrap;background:#fff;color:var(--forest);border:1px solid var(--line);border-left:4px solid var(--forest);border-bottom:1px solid var(--line);border-radius:14px 14px 0 0;padding:13px 16px 11px;font-family:'Cormorant Garamond',serif;font-size:20px;font-weight:600;margin-top:22px;letter-spacing:.3px}
.shead.gold{border-left-color:var(--bronze)}
.shead.blue{border-left-color:#1d4e89}
.shead.purple{border-left-color:#5b4a8a}
.shead .tpill{font-family:'Jost',sans-serif;font-size:10.5px;letter-spacing:1.5px;text-transform:uppercase;background:#e7e2f2;color:#4a3b73;border-radius:20px;padding:3px 10px}
.shead .spill{font-family:'Jost',sans-serif;font-size:10.5px;letter-spacing:1.5px;text-transform:uppercase;background:#f3e3c3;color:#7a5a25;border-radius:20px;padding:3px 10px}
.sbody{background:#fff;border:1px solid var(--line);border-top:0;border-left:4px solid var(--forest);border-radius:0 0 14px 14px;padding:14px 14px 8px;box-shadow:0 1px 3px rgba(27,42,34,.06);margin-bottom:8px}
.shead.gold + .sbody{border-left-color:var(--bronze)}
.shead.blue + .sbody{border-left-color:#1d4e89}
.shead.purple + .sbody{border-left-color:#5b4a8a}
/* collapsible + per-person reorderable sections */
.sect{position:relative}
.shx{cursor:pointer;user-select:none}
.sx-ctrls{margin-left:auto;display:inline-flex;align-items:center;gap:8px;flex:0 0 auto}
.sx-grip{cursor:grab;color:#c3cbc6;display:inline-flex;align-items:center;padding:2px;touch-action:none}
.sx-grip svg{width:16px;height:16px;fill:currentColor}
.sx-grip:active{cursor:grabbing}
.sx-toggle{background:none;border:0;padding:2px;margin:0;cursor:pointer;color:var(--muted);display:inline-flex;align-items:center;transition:transform .18s}
.sx-toggle svg{width:18px;height:18px;stroke:currentColor;stroke-width:2.4;fill:none;stroke-linecap:round;stroke-linejoin:round}
.sect.collapsed .sx-toggle{transform:rotate(-90deg)}
.sect.collapsed > :not(.shead){display:none!important}
.sect.collapsed > .shead{border-radius:14px;border-bottom:1px solid var(--line)}
.sect.sx-drag{box-shadow:0 18px 50px rgba(0,0,0,.28);border-radius:14px;opacity:.97}
.sx-ph{border:2px dashed #c9d2cd;border-radius:14px;margin-top:22px;background:rgba(27,42,34,.03)}
.teambanner{background:#2e2749;color:#f1eefa;border-radius:14px;padding:16px 18px;margin-bottom:6px}
.teambanner .tbt{font-family:'Cormorant Garamond',serif;font-size:21px;font-weight:600;color:#e6ddf7}
.teambanner .tbs{font-size:14px;color:#c9c0e2;margin-top:4px;line-height:1.55}
.welcometip{position:relative;background:linear-gradient(180deg,#fff,#fbf7f0);border:1px solid var(--line);border-left:4px solid var(--bronze);border-radius:12px;padding:14px 42px 14px 16px;margin-bottom:12px;box-shadow:0 1px 3px rgba(27,42,34,.06)}
.welcometip .wth{font-family:'Cormorant Garamond',serif;font-size:18px;font-weight:600;color:var(--forest)}
.welcometip .wtb{font-size:13.5px;color:var(--muted);margin-top:3px;line-height:1.55}
.welcometip .wtx{position:absolute;top:7px;right:9px;background:none;border:0;font-size:21px;color:var(--muted);cursor:pointer;line-height:1;padding:2px 7px;border-radius:6px}
.welcometip .wtx:hover{color:var(--forest);background:var(--paper)}
.whoami{background:#f3f0fb;border:2px solid #5b4a8a;border-radius:14px;padding:16px 18px;margin:16px 0 6px;box-shadow:0 2px 10px rgba(91,74,138,.12)}
.whoami.attn{animation:whoamipulse 2.4s ease-in-out infinite}
@keyframes whoamipulse{0%,100%{box-shadow:0 0 0 0 rgba(91,74,138,0)}50%{box-shadow:0 0 0 7px rgba(91,74,138,.13)}}
.whoami .wa-head{display:flex;align-items:center;gap:10px;font-family:'Cormorant Garamond',serif;font-size:20px;font-weight:600;color:#3a2d63;margin-bottom:12px}
.whoami .wa-step{font-family:'Jost',sans-serif;font-size:10.5px;letter-spacing:1.5px;text-transform:uppercase;color:#fff;background:#5b4a8a;border-radius:20px;padding:3px 11px}
.whoami .wa-row{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.whoami label{font-weight:600;color:#4a3b73;font-size:15px}
.whoami select{flex:1;min-width:200px;padding:12px 14px;border:1.5px solid #b9abdd;border-radius:10px;font:inherit;font-size:16px;background:#fff;color:var(--ink)}
.whoami .wa-hint{font-size:12.5px;color:#7a6ea3;margin-top:9px;line-height:1.5}
.whoami.chosen{background:#f7f6fb;border-color:#ddd5ef;box-shadow:none;animation:none;padding:13px 16px}
.whoami.chosen .wa-head,.whoami.chosen .wa-row,.whoami.chosen .wa-hint{display:none}
.whoami .wa-signed{display:none;align-items:center;gap:8px;flex-wrap:wrap;font-size:15px;color:#3a2d63}
.whoami.chosen .wa-signed{display:flex}
.whoami .wa-signed .nm{font-weight:700}
.whoami .wa-change{background:none;border:0;padding:0;margin-left:4px;color:#7a6ea3;text-decoration:underline;cursor:pointer;font:inherit;font-size:13px}
.whoami .wa-signed .role{width:22px;height:22px;color:#5b4a8a;display:inline-flex;align-items:center;justify-content:center}
.whoami .wa-signed .role svg{width:15px;height:15px;stroke:currentColor;stroke-width:1.6;fill:none;stroke-linecap:round;stroke-linejoin:round}
.tdir{border-top:1px solid var(--line);padding:11px 0;display:flex;gap:12px;align-items:baseline;flex-wrap:wrap}
.tdir:first-of-type{border-top:0}
.tdir .tn{font-weight:600;color:var(--forest);font-size:15.5px;min-width:170px}
.tdir .tr{font-size:13px;color:#4a3b73;font-weight:600}
.tdir .tm2{font-size:13.5px;color:var(--muted)}
.tdir a{color:var(--bronze);text-decoration:none;font-weight:600}
/* desktop-first team directory: contact cards with role icons + tap-to-contact */
body.teamview main{max-width:1040px}
.teamgrid{display:grid;grid-template-columns:1fr;gap:10px;margin-top:2px}
@media(min-width:760px){.teamgrid{grid-template-columns:1fr 1fr}}
.tcard{display:flex;gap:12px;align-items:flex-start;background:#fff;border:1px solid var(--line);border-radius:12px;padding:13px 14px;position:relative}
/* owner-only inline controls on the team directory (only the logged-in owner sees these) */
.ownmenu{position:absolute;top:8px;right:8px}
.ownmenu>summary{list-style:none;cursor:pointer;color:var(--muted);font-size:20px;line-height:1;padding:1px 8px;border-radius:7px}
.ownmenu>summary::-webkit-details-marker{display:none}
.ownmenu>summary:hover{background:var(--paper)}
.ownpop{position:absolute;right:0;top:26px;background:#fff;border:1px solid var(--line);border-radius:12px;box-shadow:0 10px 26px rgba(27,42,34,.2);padding:12px;z-index:60;width:270px}
.ownpop .ol{font-size:12px;color:var(--muted);margin:6px 0 3px}
.ownpop input{width:100%;padding:8px 10px;border:1px solid var(--line);border-radius:8px;font:inherit;font-size:14px;background:var(--paper);margin-bottom:4px}
.ownpop button{width:100%;margin-top:4px}
.ownadd{background:#f3f0fb;border:1.5px dashed #b9abdd;border-radius:12px;margin-top:12px}
.ownadd>summary{list-style:none;cursor:pointer;font-weight:600;color:#4a3b73;padding:12px 14px}
.ownadd>summary::-webkit-details-marker{display:none}
.ownadd .ob{padding:0 14px 14px}
.ownadd .ock{display:flex;align-items:center;gap:9px;padding:7px 4px;border-radius:8px;cursor:pointer}
.ownadd .ock:hover{background:#fff}
.ownadd .ock input[type=checkbox]{width:auto;transform:scale(1.2)}
.ownadd .oi{width:28px;height:28px;border-radius:50%;border:1.5px solid #c3b7e0;background:#fff;display:flex;align-items:center;justify-content:center;color:#5b4a8a;flex:0 0 auto}
.ownadd .oi svg{width:14px;height:14px;stroke:currentColor;stroke-width:1.6;fill:none;stroke-linecap:round;stroke-linejoin:round}
.ownadd input[type=text]{width:100%;padding:9px 11px;border:1px solid var(--line);border-radius:8px;font:inherit;font-size:14px;background:#fff;margin-bottom:6px}
.ownbtn{background:#5b4a8a;color:#fff;border:0;border-radius:9px;padding:9px 14px;font:inherit;font-size:14px;font-weight:600;cursor:pointer}
.tcard .ic{flex:0 0 auto;width:38px;height:38px;border-radius:50%;border:1.5px solid #c3b7e0;background:#f3f0fb;display:flex;align-items:center;justify-content:center;color:#5b4a8a}
.tcard .ic svg{width:19px;height:19px;stroke:currentColor;stroke-width:1.6;fill:none;stroke-linecap:round;stroke-linejoin:round}
.tcard .tb{flex:1;min-width:0}
.tcard .tn{font-weight:600;color:var(--forest);font-size:16px;line-height:1.2}
.tcard .tr{font-size:13px;color:#4a3b73;font-weight:600;margin-top:1px}
.tcard .co{font-size:13px;color:var(--muted);margin-top:1px}
.tcard .acts{display:flex;gap:6px;margin-top:9px;flex-wrap:wrap}
.tcard .acts a{display:inline-flex;align-items:center;gap:6px;font-size:12.5px;font-weight:600;text-decoration:none;border:1px solid var(--line);border-radius:20px;padding:6px 12px;color:var(--forest)}
.tcard .acts a:hover{background:var(--paper)}
.tcard .acts a.call{border-color:#bcd6bc;color:#2c6437}
.tcard .acts a.mail{border-color:#c3b7e0;color:#4a3b73}
.tcard .acts .none{font-size:12.5px;color:#c0a468}
/* C2 upload animation overlay */
.uover{position:fixed;inset:0;background:rgba(27,42,34,.55);backdrop-filter:blur(2px);z-index:2000;display:none;align-items:center;justify-content:center}
.uover.on{display:flex}
.uover .ucard{background:#fff;border-radius:18px;padding:30px 34px;text-align:center;box-shadow:0 18px 50px rgba(0,0,0,.3)}
.uarc{position:relative;width:96px;height:96px;margin:0 auto}
.uarc .utrack{position:absolute;inset:0;border-radius:50%;border:2px solid rgba(27,42,34,.09)}
.uarc .uspin{position:absolute;inset:0;border-radius:50%;border:2px solid transparent;border-top-color:var(--bronze);border-right-color:var(--gold);animation:uspin 1.6s linear infinite}
.uarc .ucore{position:absolute;inset:15px;border-radius:50%;overflow:hidden;background:#eaf3f6;box-shadow:inset 0 0 0 1px rgba(255,255,255,.45)}
.uarc .ufill{position:absolute;left:0;right:0;bottom:0;height:40%;background:linear-gradient(180deg,#6ba7bd,#3f7d97);animation:ufill 3.4s ease-in-out infinite}
.uarc .uwl{position:absolute;left:-25%;top:-7px;width:150%;height:14px;background:#6ba7bd;border-radius:44%;animation:usway 3s ease-in-out infinite}
.uarc .ub{position:absolute;bottom:6px;width:5px;height:5px;border-radius:50%;background:rgba(255,255,255,.7);opacity:0}
.uarc .ub1{left:34%;animation:urise 2.4s ease-in infinite}
.uarc .ub2{left:54%;width:4px;height:4px;animation:urise 2.9s ease-in .6s infinite}
.uarc .ub3{left:66%;width:3px;height:3px;animation:urise 2.1s ease-in 1.1s infinite}
.uover .ucap{font-family:'Cormorant Garamond',serif;font-style:italic;font-size:19px;color:var(--forest);margin-top:16px}
@keyframes uspin{to{transform:rotate(360deg)}}
@keyframes ufill{0%,100%{height:30%}50%{height:74%}}
@keyframes usway{0%,100%{transform:rotate(0) translateY(0)}50%{transform:rotate(9deg) translateY(-3px)}}
@keyframes urise{0%{transform:translateY(0);opacity:0}15%{opacity:.8}80%{opacity:.5}100%{transform:translateY(-46px);opacity:0}}
.tupz{position:relative;border:1.5px dashed #b3a8d1;border-radius:10px;background:#faf9fd;padding:12px 14px;margin-top:10px}
.tupz.hover{background:#efeaf9;border-color:#5b4a8a}
.tupz input[type=file]{position:absolute;inset:0;width:100%;height:100%;opacity:0;cursor:pointer}
.tupz .dzt{font-weight:500;color:var(--muted);font-size:14px;pointer-events:none}
.tupz .dzt b{color:#5b4a8a;font-weight:600}
.tupz .dzn{color:#5b4a8a;font-weight:600;font-size:13.5px;margin-top:4px;pointer-events:none}
.tupbtn{background:#5b4a8a;color:#fff;border:0;border-radius:9px;padding:11px 16px;font:inherit;font-size:14.5px;font-weight:600;cursor:pointer;margin-top:8px}
.tuplbl{width:100%;padding:10px 12px;border:1px solid var(--line);border-radius:9px;font:inherit;font-size:15px;background:var(--paper);margin-top:8px}
.bub.team{background:#f1eefa;border:1px solid #d6cdeb;margin-right:auto}
.bub.team .bw{color:#4a3b73}
.sbody .set{border:1px solid var(--line);box-shadow:none;background:var(--paper)}
.sched{background:#fff;border:1px solid var(--line);border-top:0;border-left:4px solid var(--forest);border-radius:0 0 14px 14px;padding:6px 16px;margin-bottom:8px;box-shadow:0 1px 3px rgba(27,42,34,.06)}
.srow{display:flex;gap:14px;padding:13px 0;border-bottom:1px solid var(--line);align-items:flex-start}
.srow:last-child{border-bottom:0}
.dot{flex:0 0 14px;height:14px;border-radius:50%;margin-top:4px}
.done .dot{background:#2c6437}
.now .dot{background:var(--bronze);box-shadow:0 0 0 4px rgba(176,136,80,.25)}
.next .dot{background:var(--line)}
.srow .si{flex:1}
.srow .t{font-weight:600;color:var(--forest);font-size:16px}
.now .t{font-size:17px}
.srow .w{font-size:13px;color:var(--muted)}
.srow .n{font-size:14px;color:var(--ink);margin-top:2px}
/* ---- Gantt timeline on the page ---- */
.gantt{background:#fff;border:1px solid var(--line);border-radius:14px;overflow:hidden;margin-top:4px}
.gcount{display:flex;align-items:baseline;gap:12px;flex-wrap:wrap;padding:11px 16px;background:#fbf6ee;border-bottom:1px solid var(--line)}
.gcount .gtag{font-size:10px;letter-spacing:1.5px;text-transform:uppercase;color:var(--bronze);border:1px solid rgba(176,136,80,.4);border-radius:20px;padding:3px 9px}
.gcount .gmain{font-size:14px;color:var(--forest)}
.gcount .gmain b{font-family:'Cormorant Garamond',serif;font-size:20px;font-weight:600;color:var(--bronze)}
.gcount .gdate{color:var(--muted);font-size:12.5px}
.gcount .gthen{margin-left:auto;font-size:12px;color:var(--muted)}
.gscroll{overflow-x:auto}
.ggrid{min-width:640px;position:relative}
.gaxis{display:grid;grid-template-columns:180px 1fr;border-bottom:1px solid var(--line)}
.gaxis .gcorner{padding:9px 12px;font-size:10.5px;letter-spacing:1.3px;text-transform:uppercase;color:var(--muted);border-right:1px solid var(--line);align-self:center}
.gmonths{position:relative;height:34px}
.gmo{position:absolute;top:0;bottom:0;display:flex;align-items:center;justify-content:center;font-family:'Cormorant Garamond',serif;font-size:14px;color:var(--forest);border-left:1px solid var(--line)}
.gtrow{display:grid;grid-template-columns:180px 1fr;align-items:center;border-bottom:1px solid #f0ece2;min-height:48px}
.gtrow:last-child{border-bottom:0}
.gtl{padding:7px 12px;border-right:1px solid var(--line);display:flex;align-items:center;gap:9px}
.gic{flex:0 0 auto;width:28px;height:28px;border-radius:50%;border:1.5px solid rgba(176,136,80,.4);background:#fbf7f0;display:flex;align-items:center;justify-content:center;color:var(--bronze)}
.gic svg{width:15px;height:15px;stroke:currentColor;stroke-width:1.6;fill:none;stroke-linecap:round;stroke-linejoin:round}
.gtx .gn{font-size:13px;font-weight:600;color:var(--forest);line-height:1.2}
.gtx .gw{font-size:11px;color:var(--muted);margin-top:1px}
.gtt{position:relative;height:48px}
.gbar{position:absolute;top:50%;transform:translateY(-50%);height:21px;border-radius:11px;overflow:hidden;box-shadow:0 1px 3px rgba(27,42,34,.14)}
.gbar .gfill{position:absolute;inset:0;background:linear-gradient(180deg,#6ba7bd,#3f7d97)}
.gbar .gshim{position:absolute;inset:0;background:linear-gradient(115deg,transparent 40%,rgba(255,255,255,.4) 50%,transparent 60%);transform:translateX(-120%);animation:gshim 3.4s ease-in-out infinite}
@keyframes gshim{0%{transform:translateX(-140%)}60%,100%{transform:translateX(140%)}}
.gbar .glab{position:absolute;inset:0;display:flex;align-items:center;padding:0 9px;font-size:11px;font-weight:600;color:#fff;white-space:nowrap;text-shadow:0 1px 1px rgba(0,0,0,.18)}
.gbar.done .gfill{background:linear-gradient(180deg,#7fb08a,#2c6437)}
.gbar.next{box-shadow:none;border:1.5px dashed #9cc0cf}
.gbar.next .gfill{background:linear-gradient(180deg,#dcebf0,#bcd8e2)}
.gbar.next .glab{color:var(--forest);text-shadow:none}
.gbar.todo{box-shadow:none;border:1.5px dashed var(--bronze)}
.gbar.todo .gfill{background:linear-gradient(180deg,#f7ecd6,#eeddba)}
.gbar.todo .glab{color:#6f4f1c;text-shadow:none}
.gcele{position:absolute;top:50%;transform:translate(-50%,-50%);width:24px;height:24px}
.gcele .gring{position:absolute;inset:0;border-radius:50%;border:2px solid var(--gold);opacity:0;animation:gcring 3.6s ease-out infinite}
.gcele .gchk{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;color:#fff;background:#2c6437;border-radius:50%;box-shadow:0 2px 6px rgba(27,42,34,.3)}
.gcele .gchk svg{width:13px;height:13px;stroke:#fff;stroke-width:2.4;fill:none;stroke-linecap:round;stroke-linejoin:round}
@keyframes gcring{0%,4%{transform:scale(.5);opacity:0}12%{opacity:.9}55%{transform:scale(2.6);opacity:0}100%{opacity:0}}
.goverlay{position:absolute;left:180px;right:0;top:34px;bottom:0;pointer-events:none}
.gtoday{position:absolute;top:-2px;bottom:0;border-left:2px dashed var(--gold)}
.gtoday .gpill{position:absolute;top:-19px;left:-24px;background:var(--gold);color:#3a2c12;font-size:10px;font-weight:600;padding:2px 7px;border-radius:20px;white-space:nowrap}
.gmstone{position:absolute;bottom:5px;transform:translateX(-50%);text-align:center}
.gmstone .gdia{width:13px;height:13px;background:var(--bronze);transform:rotate(45deg);margin:0 auto;box-shadow:0 1px 3px rgba(27,42,34,.25);border:1.5px solid #fff}
.gmstone .gml{font-size:10px;color:var(--forest);font-weight:600;margin-top:5px;white-space:nowrap;background:#fff;padding:1px 5px;border-radius:4px;border:1px solid var(--line)}
.gmstone .gmd{font-size:9px;font-weight:600;color:#7a5a25;background:#f3e3c3;border-radius:20px;padding:1px 6px;margin-top:2px;display:inline-block}
.stat{font-size:11px;font-weight:600;letter-spacing:1.2px;text-transform:uppercase}
.done .stat{color:#2c6437}.now .stat{color:var(--bronze)}.next .stat{color:var(--muted)}
.set{display:flex;align-items:center;gap:14px;background:#fff;border:1px solid var(--line);border-radius:14px;padding:14px 16px;margin-bottom:10px;text-decoration:none;color:var(--ink);box-shadow:0 1px 3px rgba(27,42,34,.06)}
.set:active{transform:scale(.99)}
.set .icon{flex:0 0 44px;height:44px;border-radius:10px;background:var(--forest);color:var(--gold);display:flex;align-items:center;justify-content:center;font-size:19px}
.set .info{flex:1;min-width:0}
.set .info .name{font-weight:600;font-size:16px;color:var(--forest);word-break:break-word}
.set .info .meta{font-size:13px;color:var(--muted);margin-top:1px}
.set .info .meta b{color:var(--bronze);font-weight:600}
.set .dl{flex:0 0 auto;font-size:12px;font-weight:600;color:#fff;background:var(--bronze);border-radius:8px;padding:8px 12px;letter-spacing:.5px}
.set .pdfthumb{flex:0 0 46px;width:46px;height:58px;border-radius:7px;border:1px solid var(--line);background:#f5f1e8;display:flex;align-items:center;justify-content:center;overflow:hidden}
.set .pdfthumb canvas{width:100%;height:100%;object-fit:cover;object-position:top}
.set .pdfthumb .ph{font-size:10px;font-weight:700;color:#b23b2e;letter-spacing:.5px}
.verb{display:inline-block;font-size:10.5px;font-weight:600;color:#2c6437;background:#e6efe6;border-radius:20px;padding:1px 8px;margin-left:6px;vertical-align:middle;white-space:nowrap}
.olderv{margin:-4px 0 10px}
.olderv>summary{font-size:12.5px;color:var(--muted);cursor:pointer;padding:4px 0 4px 60px;list-style:none}
.olderv>summary::-webkit-details-marker{display:none}
.olderv>summary::before{content:'\25B8 ';color:var(--bronze)}
.olderv[open]>summary::before{content:'\25BE '}
.set.old{opacity:.85;box-shadow:none;background:var(--paper)}
.set.old .icon{background:#8a8f85}
.pics{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px;margin-bottom:10px}
.pics a{display:block;aspect-ratio:1;border-radius:10px;overflow:hidden;border:1px solid var(--line);background:#fff}
.pics img{width:100%;height:100%;object-fit:cover;display:block}
.pics .pic{position:relative;display:block}
.pics .pic a.dl{position:absolute;right:6px;bottom:6px;width:auto;height:auto;aspect-ratio:auto;display:inline-block;overflow:visible;border:0;border-radius:6px;background:rgba(27,42,34,.82);color:#fff;font-size:11px;font-weight:600;letter-spacing:.03em;padding:4px 8px;text-decoration:none}
.pics .pic a.dl:hover,.pics .pic a.dl:focus{background:rgba(27,42,34,.96)}
video{width:100%;border-radius:12px;border:1px solid var(--line);margin-bottom:10px;background:#000}
.updated{text-align:center;font-size:13px;color:var(--muted);margin:20px 0 4px}
.cml{text-align:right;margin:-4px 0 12px}
.cml a{font-size:13px;color:var(--bronze);font-weight:600;text-decoration:none}
.thread{margin-bottom:14px}
.bub{max-width:85%;border-radius:14px;padding:10px 14px;margin-bottom:10px;font-size:15px}
.bub .bm{white-space:pre-wrap;word-break:break-word}
.bub .bd{font-size:11.5px;margin-top:5px;opacity:.75}
.bub .re{display:inline-block;font-size:11px;font-weight:600;letter-spacing:.5px;background:rgba(176,136,80,.18);color:#7a5a25;border-radius:12px;padding:2px 9px;margin-bottom:6px}
.bub.client{background:#fff;border:1px solid var(--line);margin-right:auto}
.bub.owner{background:var(--forest);color:var(--ivory);margin-left:auto}
.bub.owner .re{background:rgba(216,184,120,.25);color:var(--gold)}
.bub .bw{font-size:12px;font-weight:600;margin-bottom:3px;color:var(--bronze)}
.bub.owner .bw{color:var(--gold)}
.apcard{background:#fff;border:2px solid var(--bronze);border-radius:14px;padding:14px 16px;margin-bottom:12px}
.apcard .apt{font-weight:600;color:var(--forest);font-size:16px}
.apcard .aps{font-size:13.5px;color:var(--muted);margin-top:3px}
.apok{background:#eef5ee;border:1px solid #bcd6bc;border-radius:14px;padding:12px 16px;margin-bottom:12px;font-size:14.5px;color:#25502a}
.apok b{color:#1d4020}
.apnote{margin-top:10px;background:var(--paper);border-left:3px solid var(--bronze);border-radius:0 10px 10px 0;padding:10px 13px;font-size:15px;color:#3a4238;white-space:pre-wrap;line-height:1.55}
.apnote .who{display:block;font-size:11px;color:var(--muted);letter-spacing:1.2px;text-transform:uppercase;margin-bottom:3px}
.appre{margin-top:12px}
.appre img{max-width:100%;max-height:340px;border:1px solid var(--line);border-radius:10px;display:block}
.appre .zoom{font-size:12px;color:var(--muted);margin-top:4px}
.apopen{display:inline-flex;align-items:center;gap:8px;margin-top:12px;padding:11px 15px;border:1.5px solid var(--bronze);border-radius:10px;background:var(--paper);text-decoration:none;color:var(--forest);font-weight:600;font-size:14.5px}
.sigwrap{margin-top:10px}
.sigrel{position:relative}
.sigwrap canvas{width:100%;height:150px;border:1px dashed var(--bronze);border-radius:10px;background:#fdfbf6;touch-action:none;display:block}
.sigghost{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;gap:10px;color:#d2c9b4;font-size:21px;font-weight:600;letter-spacing:1.5px;pointer-events:none;user-select:none}
.sigghost .x{font-size:26px;color:#c5bba3}
.sigwrap .sighint{font-size:12px;color:var(--muted);margin-top:4px}
.apbtn{background:var(--bronze);color:#fff;border:0;border-radius:9px;padding:12px 18px;font:inherit;font-size:15px;font-weight:600;cursor:pointer}
.apclear{background:transparent;border:1px solid var(--line);color:var(--muted);border-radius:9px;padding:6px 10px;font:inherit;font-size:13px;cursor:pointer}
.gbanner{background:#25502a;color:#fff;border-radius:10px;padding:12px 16px;margin-bottom:16px;font-size:15px;font-weight:500}
.moneycard{background:#fff;border:1px solid var(--line);border-top:0;border-left:4px solid var(--bronze);border-radius:0 0 14px 14px;padding:4px 16px 14px;margin-bottom:10px;box-shadow:0 1px 3px rgba(27,42,34,.06)}
.mline{display:flex;justify-content:space-between;gap:12px;padding:11px 0;border-bottom:1px solid var(--line);font-size:15px;align-items:baseline}
.mline b{color:var(--forest);white-space:nowrap}
.mline .md2{display:block;font-size:12.5px;color:var(--muted);margin-top:1px}
.mline.total{font-weight:600;font-size:16.5px}
.mline.total b{font-size:17px}
.ppill{font-size:10.5px;font-weight:600;letter-spacing:1px;border-radius:12px;padding:2px 8px;margin-right:4px}
.ppill.ok{background:#d9ead9;color:#1d4020}
.ppill.du{background:#f3e3c3;color:#7a5a25}
.msum{display:flex;gap:10px;flex-wrap:wrap;padding:14px 0 6px}
.msbox{flex:1;min-width:130px;background:var(--paper);border:1px solid var(--line);border-radius:10px;padding:10px 14px}
.msbox .k{font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.8px}
.msbox .v{font-size:22px;font-weight:600;color:var(--forest);font-family:'Cormorant Garamond',serif;margin-top:2px}
.msbox.paid{background:#eef5ee;border-color:#bcd6bc}.msbox.paid .v{color:#2c6437}
.msbox.bal{background:#fdf6ea;border-color:#e8d5ae}.msbox.bal .v{color:#8a6a3c}
footer{max-width:680px;margin:10px auto 0;padding:18px 16px 34px;border-top:1px solid var(--line);text-align:center;font-size:14px;color:var(--muted)}
footer a{color:var(--forest);font-weight:600;text-decoration:none}
footer .co{font-family:'Cormorant Garamond',serif;font-size:18px;color:var(--forest);margin-bottom:4px}
@media(max-width:420px){.pics{grid-template-columns:repeat(2,1fr)}}
</style>
</head>
<body class="<?= $isTeam ? 'teamview' : '' ?>">
<?php if (is_file(__DIR__ . '/shell_inc.php')) include __DIR__ . '/shell_inc.php';   // v2.4: side-menu layout for the client and team pages ?>
<header>
  <span class="brand"><?=esc($b['name'])?></span>
  <a class="call" href="tel:<?=esc($b['tel'])?>"><?=esc($b['phone'])?></a>
</header>

<div class="job">
  <span class="tag"><?=$isClient ? 'Client Portal' : ($isPermit ? 'Permitting &middot; Inspector' : ($isTeam ? 'Project Team' : 'Crew &middot; Job Site'))?></span>
  <h1><?=esc($job['name'])?></h1>
  <?php if ($isClient && !empty($job['client'])){ ?>
  <p style="color:var(--gold);font-size:15px;margin-top:8px">Prepared for <?=esc(function_exists('tc1_names_or') ? tc1_names_or($job, (string)$job['client']) : $job['client'])?></p>
  <?php } ?>
  <p><?=$isPermit ? 'Permitted plans and documents for this project, always the current set.' : ($isTeam ? 'Shared workspace for the project team: documents, key dates and notes, always current.' : 'Plans, photos and schedule for this project, always current.')?></p>
</div>

<main>
<?php if ($isTeam || $isClient){ $wtaud = $isTeam ? 'team' : 'client'; ?>
<div class="welcometip" id="welcometip" data-key="wpwelcome-<?=esc($job['slug'])?>-<?=$wtaud?>" style="display:none">
  <button type="button" class="wtx" aria-label="Dismiss">&times;</button>
  <div class="wth"><?=$isTeam ? 'Welcome to the project workspace' : 'Welcome to your project page'?></div>
  <div class="wtb"><?php if ($isTeam){ ?>Pick your name at the top, then upload documents to your section or leave a note for the group. We remember you on this device, so you only pick once - and everyone gets an email when something new lands.<?php } else { ?>Everything for your project lives here - plans, photos, the schedule and messages, always the current set. Tap any document to view or download it, and use the message box to reach us anytime.<?php } ?></div>
</div>
<script>(function(){var w=document.getElementById('welcometip');if(!w)return;try{if(!localStorage.getItem(w.dataset.key))w.style.display='block';}catch(e){w.style.display='block';}var x=w.querySelector('.wtx');x.addEventListener('click',function(){try{localStorage.setItem(w.dataset.key,'1');}catch(e){}w.style.display='none';});})();</script>
<?php } ?>
<?php if ($isClient && function_exists('cx4_home_card')) cx4_home_card($job, $b);   /* CX4: the sign-now card on the client's home page */ ?>
<?php if ($apDone){ ?><div class="gbanner">Approval recorded - thank you! <?=esc($b['name'])?> has been notified.</div><?php } ?>
<?php if ($apErr){ ?><div class="gbanner" style="background:#7c2d21"><?=esc($apErr)?></div><?php } ?>
<?php if ($isClient && $clientUp){ ?><div class="gbanner"><?=$clientUp?> document<?=$clientUp > 1 ? 's' : ''?> uploaded. <?=esc($b['name'])?> has been notified.</div><?php } ?>
<?php if ($clientUpErr){ ?><div class="gbanner" style="background:#7c2d21"><?=esc($clientUpErr)?></div><?php } ?>

<?php if ($isTeam){ ?>
  <?php if ($teamUp){ ?><div class="gbanner"><?=$teamUp?> document<?=$teamUp > 1 ? 's' : ''?> uploaded - thank you! <?=esc($b['name'])?> and the team have been notified by email.</div><?php } ?>
  <?php if ($teamSent){ ?><div class="gbanner">Note posted. <?=esc($b['name'])?> and the team have been notified.</div><?php } ?>
  <?php if ($teamSaved){ ?><div class="gbanner">Your details are saved. Thanks - now everyone can reach you.</div><?php } ?>
  <?php if ($teamErr){ ?><div class="gbanner" style="background:#7c2d21"><?=esc($teamErr)?></div><?php } ?>
  <div class="teambanner">
    <div class="tbt">Welcome, project team</div>
    <div class="tbs">One place for this project's documents. Upload yours to your section as you go (drag &amp; drop below), download what you need, and leave a note for the group. Everyone on the team plus <?=esc($b['name'])?> gets an email when something new lands - no more digging through email chains.</div>
  </div>
  <?php $__rl1Team = array_values(array_filter(($job['team'] ?? []), fn($t) => (!function_exists('rl1_on_team') || rl1_on_team($t))));   // RL1: the team page lists only people whose role opens it
  $meParam = ''; foreach ($__rl1Team as $tm){ if (($tm['id'] ?? '') === ($_GET['me'] ?? '')) $meParam = $tm['id']; }
  // v1.4: a signed-in team member is matched by email, so the "who are you" step is skipped
  $meLoginUser = function_exists('current_user') ? current_user() : null;
  if ($meLoginUser && !empty($meLoginUser['email'])) foreach ($__rl1Team as $tm) if (strcasecmp(trim((string)($tm['email'] ?? '')), trim((string)$meLoginUser['email'])) === 0){ $meParam = (string)$tm['id']; break; } ?>
  <div class="whoami" id="whoami" data-me="<?=esc($meParam)?>">
    <div class="wa-head"><span class="wa-step">Start here</span> Tell us who you are</div>
    <div class="wa-row">
      <label for="whosel">I am</label>
      <select id="whosel">
        <option value="">Choose your name&hellip;</option>
        <?php foreach ($__rl1Team as $tm){ ?>
        <option value="<?=esc($tm['id'])?>" data-name="<?=esc($tm['name'])?>" data-role="<?=esc(role_kind($tm['role'] ?? ''))?>"><?=esc($tm['name'])?><?=($tm['role'] ?? '') !== '' ? ' - ' . esc($tm['role']) : ''?></option>
        <?php } ?>
      </select>
    </div>
    <div class="wa-hint">This signs your uploads and notes with your name. We remember you on this device, so you only pick once.</div>
    <div class="wa-signed">
      <span class="role" id="wa-icon"></span>
      <span>You&rsquo;re signed in as <span class="nm" id="wa-nm"></span>.</span>
      <button type="button" class="wa-change" id="wa-change">Not you? Change</button>
    </div>
  </div>
  <?php
  // v2.9: one upload box at the top of the page. When this person has been given a folder of their
  // own, their document goes straight into it and the per-folder boxes further down are switched
  // off, so there is one place to upload and no way to pick the wrong folder. Two folders and they
  // are asked which. Anyone who has not been given a folder never sees this, and their page works
  // exactly as it always has.
  $myUpSecs = [];
  if ($meParam !== '' && function_exists('docf_member_folders') && function_exists('docf_sec_index') && (!function_exists('rl1_id_can_upload') || rl1_id_can_upload($job, $meParam))){   // RL1: no upload box for a role that does not upload
    foreach (docf_member_folders($job, $meParam) as $__fid){
      $__fi = docf_sec_index($job, $__fid);
      if ($__fi === null) continue;
      $__fs = $job['sections'][$__fi];
      if (!acc_can_upload_to($__fs, 'team')) continue;   // CORE2: they cannot see it, so they cannot fill it (the rulebook says)
      $myUpSecs[] = ['id' => (string)($__fs['id'] ?? ''), 'name' => (string)($__fs['name'] ?? 'Documents'), 'n' => count($__fs['items'] ?? [])];
    }
  }
  $topUpload = count($myUpSecs) > 0;
  if ($topUpload){ $__one = count($myUpSecs) === 1; ?>
  <form method="post" action="job.php" enctype="multipart/form-data" class="tupform" id="tuptop" style="margin:14px 0 4px;padding:16px;background:#f3f8f3;border:2px dashed #b9cdb9;border-radius:13px">
    <input type="hidden" name="act" value="team_upload">
    <input type="hidden" name="j" value="<?=esc($job['slug'])?>">
    <input type="hidden" name="t" value="<?=esc($job['teamkey'])?>">
    <input type="hidden" name="member" class="memberfield" value="<?=esc($meParam)?>">
    <div style="font-size:17px;font-weight:600;color:#23271f">Upload a document</div>
    <?php if ($__one){ ?>
    <input type="hidden" name="sec" value="<?=esc($myUpSecs[0]['id'])?>">
    <div style="font-size:14px;color:#4a4f44;margin-top:3px">Goes straight into <b>&ldquo;<?=esc($myUpSecs[0]['name'])?>&rdquo;</b> &middot; your folder on this job.</div>
    <?php } else { ?>
    <div style="font-size:14px;color:#4a4f44;margin-top:3px">Pick which of your folders it belongs in.</div>
    <div style="display:flex;flex-wrap:wrap;gap:9px;margin-top:11px">
      <?php foreach ($myUpSecs as $__k => $__s){ ?>
      <label style="flex:1 1 200px;display:flex;align-items:flex-start;gap:9px;background:#fff;border:1px solid <?=$__k === 0 ? '#2c6437' : '#e0d8c8'?>;border-radius:10px;padding:10px 12px;cursor:pointer">
        <input type="radio" name="sec" value="<?=esc($__s['id'])?>"<?=$__k === 0 ? ' checked' : ''?> style="margin:3px 0 0">
        <span><b style="display:block;font-size:14.5px;font-weight:500;color:#23271f"><?=esc($__s['name'])?></b><small style="display:block;font-size:12.5px;color:#5f6459;margin-top:2px"><?=(int)$__s['n']?> document<?=$__s['n'] === 1 ? '' : 's'?></small></span>
      </label>
      <?php } ?>
    </div>
    <?php } ?>
    <div class="tupz" style="margin-top:12px">
      <input type="file" name="files[]" multiple accept=".pdf,.dwg,.dxf,.zip,.heic,image/*,video/mp4,video/quicktime">
      <div class="dzt"><b>+ Choose your files</b> &middot; or drop them here &middot; up to <?=PORTAL_MAX_UPLOAD_MB?> MB each</div>
      <div class="dzn"></div>
    </div>
    <input type="text" name="label" class="tuplbl" placeholder='Label (optional, e.g. "Topographic survey - final")'>
    <div><button class="tupbtn">Upload</button></div>
  </form>
  <?php } ?>
<?php } ?>

<?php $clCapture = $isClient && function_exists('client_layout_order');
if ($clCapture){ clb_begin(); echo client_note_html($job); clb_end('note'); }
if ($clCapture && function_exists('todos_client_block_html')){ clb_begin(); echo todos_client_block_html($job); clb_end('todos'); }   // v3.4: client-visible to-dos, read only ?>
<?php clb_begin(); if (!empty($job['schedule']) && !$isPermit){
  $gantt = render_gantt($job); ?>
  <div class="shead" style="margin-top:6px"><?=$isTeam ? 'Key dates &amp; meetings' : 'Where we are'?></div>
  <?php if ($gantt !== ''){ if ($isClient && function_exists('trades_client_schedule_html')) echo trades_client_schedule_html($job); echo $gantt; if ($isClient && function_exists('trades_client_legend_html')) echo trades_client_legend_html($job); } else { ?>
  <div class="sched">
  <?php foreach ($job['schedule'] as $row){ $st = in_array($row['status'] ?? '', ['done','now','next','todo']) ? $row['status'] : 'next'; ?>
    <div class="srow <?=$st?>">
      <span class="dot"></span>
      <span class="si">
        <span class="stat"><?=esc(status_label($st))?></span><br>
        <span class="t"><?=esc($row['title'])?></span>
        <?php if (!empty($row['when'])) echo ' <span class="w">&middot; '.esc($row['when']).'</span>'; ?>
        <?php if (!empty($row['note'])) echo '<div class="n">'.esc($row['note']).'</div>'; ?>
      </span>
    </div>
  <?php } ?>
  </div>
  <?php } ?>
<?php } clb_end('schedule'); ?>

<?php clb_begin(); if ($isClient){ if (!empty($isRoof)) roof_render_client($job, $b, $files, $qErr, $qOk); else quote_render_client($job, $b, $files, $qErr, $qOk); } clb_end('quote'); ?>
<?php clb_begin(); $hasPdf = false; $secShownN = 0;
$pgAud = $isPermit ? 'inspector' : ($isClient ? 'client' : ($isTeam ? 'team' : 'crew'));   // CORE2: which page this is, for the rulebook
$pageOffice = $owner && (!function_exists('user_can_open_job') || user_can_open_job($job));   // CORE2: an office login that may open this job also sees switched-off folders
foreach ($job['sections'] as $sec){
  $vis = $sec['vis'] ?? 'all';
  $secShown = ($sec['shown'] ?? 'show') !== 'hide';
  // CORE2: the rulebook (core/access.php) decides which folders this page shows. Internal ("just me") is never on a
  // shared job page, for anybody, the owner included: he works on it in admin.php, and its files are not here at all.
  if (!acc_page_shows_folder($sec, $pgAud, $pageOffice)) continue;
  $canShareUpload = $secShown && !in_array($vis, ['owner','permit']);
  $teamUploadable = $isTeam && $canShareUpload && empty($topUpload) && (!function_exists('docf_team_can_upload') || docf_team_can_upload($job, (string)($_GET['me'] ?? ''), (string)($sec['id'] ?? ''))) && (!function_exists('rl1_id_can_upload') || rl1_id_can_upload($job, (string)($_GET['me'] ?? ''))); // RL1: not for a role that does not upload / v2.6: only their own folders / v2.9: off entirely once the one box at the top is doing the job
  $clientUploadable = $isClient && $canShareUpload;
  if (!$canFiles){ $sec['items'] = []; }
  // Logged-out visitors still see no section list. In-session Show keeps an empty
  // folder visible so the client or team can upload into it.
  if (!$canFiles && empty($sec['items']) && empty($sec['note'] ?? '')) continue;
  $secSort = sec_sort_mode($sec);
  $secSorted = sec_sorted_items($sec['items'], $secSort);
  $imgs = array_filter($secSorted, fn($x)=>($x['type'] ?? '')==='img');
  $vids = array_filter($secSorted, fn($x)=>($x['type'] ?? '')==='video');
  $docs = array_filter($sec['items'], fn($x)=>!in_array($x['type'] ?? '', ['img','video']));   // upload order: version grouping relies on it
  $shClass = $vis === 'client' ? 'gold' : ($vis === 'team' ? 'purple' : ($isPermit ? 'blue' : ''));
  $secShownN++;
?>
  <div class="shead <?=$shClass?>" id="sec-<?=preg_replace('/[^a-z0-9]/', '', $sec['id'])?>"><?=esc($sec['name'])?><?php if ($vis === 'client') echo '<span class="spill">Private to you</span>'; elseif ($vis === 'team') echo '<span class="tpill">Team</span>'; ?></div>
  <div class="sbody">
  <?php if (!empty($sec['note'])){ ?>
  <div class="apnote"><?=esc($sec['note'])?></div>
  <?php } ?>
  <?php if ($canFiles && empty($sec['items']) && !$teamUploadable && !$clientUploadable){ ?>
  <p class="muted" style="margin:0 0 10px">No files yet.</p>
  <?php } ?>
  <?php if ($imgs){ ?><div class="pics">
    <?php foreach ($imgs as $it){ $full = $files.$it['file']; $th = !empty($it['thumb']) ? $files.$it['thumb'] : $full; ?>
      <span class="pic" data-date="<?=esc($it['date'] ?? '')?>"><a href="<?=esc($full)?>" target="_blank"><img src="<?=esc($th)?>" alt="<?=esc($it['label'] ?? '')?>" loading="lazy"></a><a class="dl" href="<?=esc($full)?>" download="<?=esc(dl_name($it))?>">Download</a></span>
    <?php } ?>
  </div><?php } ?>
  <?php foreach ($vids as $it){ ?><video controls preload="none" src="<?=esc($files.$it['file'])?>"></video><?php } ?>
  <?php
  $docIcon = function($file){
    $x = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    if ($x === 'dwg' || $x === 'dxf') return '&#128208;'; // triangular ruler (CAD)
    if ($x === 'zip') return '&#128230;'; // package
    return '&#128196;'; // page
  };
  $docGroups = group_document_versions(array_values($docs));
  if (function_exists('sec_sort_doc_groups') && $secSort !== 'az') $docGroups = sec_sort_doc_groups($docGroups, $secSort);   // N1: by date, not by place in the list
  elseif ($secSort === 'new') $docGroups = array_reverse($docGroups);
  elseif ($secSort === 'az') usort($docGroups, fn($a, $b) => strnatcasecmp((($a['current']['label'] ?? '') ?: ($a['current']['file'] ?? '')), (($b['current']['label'] ?? '') ?: ($b['current']['file'] ?? ''))));
  foreach ($docGroups as $g){ $it = $g['current'];
    if ($isClient && !empty($it['contract']) && !empty($it['sig_req']) && empty($it['approval'])) continue;   // v2.3: an unsigned contract is read on the page below, not downloaded
    $ext = strtolower(pathinfo($it['file'], PATHINFO_EXTENSION)); $url = $files.$it['file'];
  ?>
  <a class="set" href="<?=esc($url)?>" download="<?=esc(dl_name($it))?>">
    <?php if ($ext === 'pdf'){ $hasPdf = true; ?><span class="pdfthumb" data-pdf="<?=esc($url)?>"><span class="ph">PDF</span></span><?php } else { ?><span class="icon"><?=$docIcon($it['file'])?></span><?php } ?>
    <span class="info">
      <span class="name"><?=esc($it['label'] ?: $it['file'])?><?php if ($g['older']) echo ' <span class="verb">Latest &middot; '.esc($it['date'] ?? '').'</span>'; ?></span>
      <span class="meta"><?php if (!empty($it['rev'])) echo '<b>'.esc($it['rev']).'</b> &middot; '; ?><?=esc($it['date'] ?? '')?> &middot; <?=esc(human_size($it['size'] ?? 0))?><?php if (!empty($it['by'])) echo ' &middot; by <b style="color:#4a3b73">'.esc($it['by']).'</b>'; ?><?php if (!empty($it['approval'])) echo ' &middot; <b style="color:#2c6437">APPROVED</b>'; ?></span>
    </span>
    <span class="dl">DOWNLOAD</span>
  </a>
  <?php if ($g['older']){ ?>
  <details class="olderv"><summary><?=count($g['older'])?> earlier version<?=count($g['older'])>1?'s':''?></summary>
    <?php foreach ($g['older'] as $ov){ ?>
    <a class="set old" href="<?=esc($files.$ov['file'])?>" download>
      <span class="icon"><?=$docIcon($ov['file'])?></span>
      <span class="info"><span class="name"><?=esc($ov['label'] ?: $ov['file'])?></span><span class="meta"><?php if (!empty($ov['rev'])) echo '<b>'.esc($ov['rev']).'</b> &middot; '; ?><?=esc($ov['date'] ?? '')?> &middot; <?=esc(human_size($ov['size'] ?? 0))?></span></span>
      <span class="dl">GET</span>
    </a>
    <?php } ?>
  </details>
  <?php } ?>
  <?php if ($isClient){ $lbl = trim(($it['label'] ?: $it['file']) . (!empty($it['rev']) ? ' (' . $it['rev'] . ')' : '')); ?>
  <div class="cml"><a href="#msgbox" onclick="cmt(<?=esc(json_encode($lbl))?>)">&#128172; Comment on this document</a></div>
  <?php } ?>
  <?php } ?>

<?php if ($isClient){ foreach ($sec['items'] as $it){
  $albl = trim(($it['label'] ?: $it['file']) . (!empty($it['rev']) ? ' (' . $it['rev'] . ')' : ''));
  $msigners = (!empty($it['signers']) && is_array($it['signers'])) ? $it['signers'] : [];
  $mdone = []; foreach (($it['approvals'] ?? []) as $ap) $mdone[(int)($ap['signer_idx'] ?? -1)] = $ap;
  $mleft = []; foreach ($msigners as $si2 => $sg) if (!isset($mdone[$si2])) $mleft[$si2] = $sg;
  $expired = !empty($it['open_until']) && strtotime($it['open_until']) < strtotime('today') && empty($it['approval']);
  if (!empty($it['approval'])){ $a = $it['approval']; ?>
  <div class="apok">&#10003; <b><?=esc($albl)?></b> <?php if ($msigners){ ?>signed by <?php $nn=[]; foreach ($mdone as $ap) $nn[] = '<b>' . esc($ap['name']) . '</b>'; echo implode(' and ', $nn); ?>. All signatures on file.<?php } else { ?>approved by <b><?=esc($a['name'])?></b> on <?=esc($a['date'])?>. Signature on file.<?php } ?></div>
<?php } elseif (!empty($it['sig_req']) && $expired){ ?>
  <div class="apcard"><div class="apt">&#9997;&#65039; <?=esc($albl)?></div><div class="aps">This document was open for signature until <?=esc(date('M j', strtotime($it['open_until'])))?> and has now closed. Message us below and we will re-issue it.</div></div>
<?php } elseif (!empty($it['sig_req']) && !empty($it['contract']) && function_exists('cx4_room_card')){ cx4_room_card($job, $sec, $it);   /* CX4: agreements are read and signed in the signing room */ ?>
<?php } elseif (!empty($it['sig_req'])){ ?>
    <?php if ($msigners && $mdone){ ?><div class="apok" style="margin-bottom:8px">&#10003; Signed so far: <?php $nn=[]; foreach ($mdone as $ap) $nn[] = '<b>' . esc($ap['name']) . '</b>'; echo implode(', ', $nn); ?>. Still to sign: <?php $nn=[]; foreach ($mleft as $sg) $nn[] = '<b>' . esc($sg['name']) . '</b>'; echo implode(', ', $nn); ?>.</div><?php } ?>
  <div class="apcard">
    <div class="apt">&#9997;&#65039; Your approval is requested: <?=esc($albl)?></div>
    <div class="aps">Review it below, then sign in the box to approve.</div>
    <?php if (!empty($it['sig_note'])){ ?>
    <div class="apnote"><span class="who">A note from <?=esc($b['name'])?></span><?=esc($it['sig_note'])?></div>
    <?php } ?>
    <?php if (($it['type'] ?? '') === 'img'){ $full = $files.$it['file']; $th = !empty($it['thumb']) ? $files.$it['thumb'] : $full; ?>
    <div class="appre">
      <a href="<?=esc($full)?>" target="_blank"><img src="<?=esc($th)?>" alt="<?=esc($albl)?>"></a>
      <div class="zoom">This is what you are approving. Tap the picture to see it full size.</div>
    </div>
    <?php } elseif (!empty($it['contract']) && function_exists('contract_inline_html') && ($cx = contract_inline_html($job, $it)) && !empty($cx['ok'])){ ?>
    <style><?=$cx['css']?> .cx-wrap{background:#fff;border:1px solid var(--line);border-radius:10px;padding:22px 24px;margin:12px 0;max-height:70vh;overflow:auto;font:14px/1.55 Calibri,Carlito,"Segoe UI",system-ui,sans-serif;color:#23271F} .cx-wrap .cx-doc{max-width:none;margin:0;padding:0;box-shadow:none;background:#fff} .cx-hint{font-size:12.5px;color:var(--muted);margin:2px 0 8px}</style>
    <div class="cx-hint">Read the whole agreement here. Scroll to the end, then sign below. Your signed copy, with a timestamped signature page, becomes available to download the moment everyone has signed.</div>
    <div class="cx-wrap"><div class="cx-doc"><?=$cx['body']?></div></div>
    <?php } else { ?>
    <a class="apopen" href="<?=esc($files.$it['file'])?>" target="_blank">&#128196; Open <?=esc($albl)?> and take a look</a>
    <?php } ?>
    <form method="post" action="job.php" class="apform">
      <input type="hidden" name="act" value="client_approve">
      <input type="hidden" name="csrf" value="<?=csrf_token()?>">
      <input type="hidden" name="j" value="<?=esc($job['slug'])?>">
      <input type="hidden" name="k" value="<?=esc($job['clientkey'])?>">
      <input type="hidden" name="sec" value="<?=esc($sec['id'])?>">
      <input type="hidden" name="file" value="<?=esc($it['file'])?>">
      <input type="hidden" name="sig" class="sigdata" value="">
      <?php if ($msigners){ ?>
      <select name="signer" class="signerpick" style="width:100%;padding:11px 12px;border:1px solid var(--line);border-radius:9px;font:inherit;font-size:16px;background:var(--paper);margin-top:10px">
        <?php $mc1Own = function_exists('mc1_own_line_idx') ? mc1_own_line_idx($job, $msigners) : null; foreach ($mleft as $si2 => $sg){ ?><option value="<?=(int)$si2?>"<?=$mc1Own === (int)$si2 ? ' selected' : ''?>><?=esc($sg['name'])?></option><?php } ?>
      </select>
      <input type="text" name="name" placeholder="Type your full name to confirm" value="<?=esc(($mc1Own ?? null) !== null && isset($mleft[$mc1Own]) ? $mleft[$mc1Own]['name'] : (reset($mleft)['name'] ?? ''))?>" style="width:100%;padding:11px 12px;border:1px solid var(--line);border-radius:9px;font:inherit;font-size:16px;background:var(--paper);margin-top:8px">
      <?php } else { ?>
      <input type="text" name="name" placeholder="Your full name" value="<?=esc(function_exists('tc1_viewer_name') ? tc1_viewer_name($job, (string)($job['client'] ?? '')) : ($job['client'] ?? ''))?>" style="width:100%;padding:11px 12px;border:1px solid var(--line);border-radius:9px;font:inherit;font-size:16px;background:var(--paper);margin-top:10px">
      <?php } ?>
      <?php if (function_exists('cx_ack_form')) cx_ack_form($job, $it);   /* CX3: the paragraphs the client ticks before signing */ ?>
      <div class="sigwrap">
        <div class="sigrel">
          <canvas class="sigpad" width="600" height="180"></canvas>
          <div class="sigghost"><span class="x">&#10007;</span> Sign here</div>
        </div>
        <div class="sighint">Sign above with your finger or mouse &nbsp;&middot;&nbsp; <button type="button" class="apclear sigclear">Clear</button></div>
      </div>
      <div class="sigerr" style="display:none;color:#7c2d21;font-size:13.5px;margin-top:6px">Please draw your signature first.</div>
      <div style="margin-top:10px"><button class="apbtn">I approve this document</button></div>
    </form>
  </div>
<?php } } } ?>
<?php if (function_exists('cx_client_block')) cx_client_block($job, $sec, $isClient, false);   /* CX1 */ ?>
<?php if ($teamUploadable || $clientUploadable){ ?>
  <form method="post" action="job.php" enctype="multipart/form-data" class="tupform">
    <input type="hidden" name="act" value="<?=$clientUploadable ? 'client_upload' : 'team_upload'?>">
    <input type="hidden" name="csrf" value="<?=csrf_token()?>">
    <input type="hidden" name="j" value="<?=esc($job['slug'])?>">
    <?php if ($clientUploadable){ ?><input type="hidden" name="k" value="<?=esc($job['clientkey'])?>"><?php } ?>
    <?php if ($teamUploadable){ ?><input type="hidden" name="t" value="<?=esc($job['teamkey'])?>"><input type="hidden" name="member" class="memberfield" value=""><?php } ?>
    <input type="hidden" name="sec" value="<?=esc($sec['id'])?>">
    <div class="tupz">
      <input type="file" name="files[]" multiple accept=".pdf,.dwg,.dxf,.zip,.heic,image/*,video/mp4,video/quicktime">
      <div class="dzt"><b>+ Add your documents to "<?=esc($sec['name'])?>"</b> &middot; drop them here or tap to choose &middot; up to <?=PORTAL_MAX_UPLOAD_MB?> MB each</div>
      <div class="dzn"></div>
    </div>
    <input type="text" name="label" class="tuplbl" placeholder='Label (optional, e.g. "Topographic survey - final")'>
    <div><button class="tupbtn">Upload</button></div>
  </form>
<?php } ?>
  </div><!-- /sbody -->
<?php }
  if (!$secShownN && $canFiles){ ?>
  <div class="shead">Documents</div>
  <div class="sbody"><p class="muted" style="margin:0">Nothing shared here yet. Plans, photos and paperwork will appear on this page as the job moves along.</p></div>
  <?php }
  clb_end('files'); ?>

<?php clb_begin(); if ($isClient && money_has($job)){ $m = $job['money'] ?? []; $tt = money_totals($job); ?>
  <div class="shead gold">Payments &amp; project total<span class="spill">Private to you</span></div>
  <div class="moneycard">
    <div class="msum">
      <div class="msbox"><div class="k">Project total</div><div class="v"><?=money_fmt($tt['total'])?></div></div>
      <div class="msbox paid"><div class="k">Paid so far</div><div class="v"><?=money_fmt($tt['paid'])?></div></div>
      <div class="msbox bal"><div class="k">Balance remaining</div><div class="v"><?=money_fmt($tt['balance'])?></div></div>
    </div>
    <?php if ($tt['contract'] > 0){ ?><div class="mline"><span>Contract</span><b><?=money_fmt($tt['contract'])?></b></div><?php } ?>
    <?php foreach (($m['changes'] ?? []) as $c){ if (($c['status'] ?? 'due') === 'paid') continue; $ca = (float)($c['amount'] ?? 0); ?>
    <div class="mline"><span>Change order &middot; <?=esc($c['desc'])?><span class="md2"><?=esc($c['date'] ?? '')?></span></span><b><?php if ($ca != 0.0){ echo '<span class="ppill du" style="margin-right:6px">UNPAID</span>' . ($ca > 0 ? '+' : '') . money_fmt($ca); } else echo 'No charge'; ?></b></div>
    <?php } ?>
    <div class="mline total" style="border-bottom:2px solid var(--forest)"><span>Project total</span><b><?=money_fmt($tt['total'])?></b></div>
    <?php foreach (($m['payments'] ?? []) as $p){ $paid = ($p['status'] ?? 'due') === 'paid'; ?>
    <div class="mline"><span><span class="ppill <?=$paid ? 'ok' : 'du'?>"><?=$paid ? 'PAID' : 'DUE'?></span> <?=esc($p['label'])?><span class="md2"><?=$paid ? 'Paid ' . esc($p['paid_date'] ?? '') : esc(($p['due'] ?? '') !== '' ? 'Due: ' . $p['due'] : '')?></span></span><b><?=money_fmt((float)$p['amount'])?></b></div>
    <?php } ?>
    <?php foreach (($m['changes'] ?? []) as $c){ if (($c['status'] ?? 'due') !== 'paid') continue; ?>
    <div class="mline"><span><span class="ppill ok">PAID</span> Change order &middot; <?=esc($c['desc'])?><span class="md2">Paid <?=esc($c['paid_date'] ?? '')?></span></span><b><?=money_fmt((float)$c['amount'])?></b></div>
    <?php } ?>
  </div>
<?php } clb_end('money'); ?>

<?php if ($isTeam && function_exists('cb1_section_html')) echo cb1_section_html($job, !empty($owner));   /* CB1: Client & brief, team page only */ ?>
<?php clb_begin(); if ($isTeam || $isClient){ ?>
  <div class="shead purple" id="teamdir">Project team<?php if ($isClient) echo '<span class="tpill">Your team</span>'; ?></div>
  <div class="sbody">
    <div class="teamgrid">
    <?php foreach (($job['team'] ?? []) as $i=>$tm){
      if (function_exists('rl1_on_team') && !rl1_on_team($tm)) continue;   // RL1: the city and the inspector are not on the project team list
      $tel = preg_replace('/[^0-9+]/', '', $tm['phone'] ?? '');
      $em = trim($tm['email'] ?? '');
    ?>
    <div class="tcard">
      <?=role_icon($tm['role'] ?? '', 'ic')?>
      <div class="tb">
        <div class="tn"><?=esc($tm['name'])?></div>
        <?php if (($tm['role'] ?? '') !== '') echo '<div class="tr">'.esc($tm['role']).'</div>'; ?>
        <?php if (($tm['company'] ?? '') !== '') echo '<div class="co">'.esc($tm['company']).'</div>'; ?>
        <div class="acts">
          <?php if ($tel !== ''){ ?><a class="call" href="tel:<?=esc($tel)?>"><svg viewBox="0 0 24 24" style="width:13px;height:13px;stroke:currentColor;stroke-width:2;fill:none"><path d="M4 4h4l2 5-2.5 1.5a11 11 0 005 5L20 13l1 4v3H18A15 15 0 013 5V4z"/></svg><?=esc($tm['phone'])?></a><?php } ?>
          <?php if ($em !== ''){ ?><a class="mail" href="mailto:<?=esc($em)?>"><svg viewBox="0 0 24 24" style="width:13px;height:13px;stroke:currentColor;stroke-width:2;fill:none"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/></svg>Email</a><?php } ?>
          <?php if ($tel === '' && $em === '') echo '<span class="none">Details not filled in yet</span>'; ?>
        </div>
      </div>
      <?php if ($owner){ ?>
      <details class="ownmenu"><summary title="Edit team member">&#8942;</summary>
        <div class="ownpop">
          <form method="post" action="admin.php">
            <input type="hidden" name="act" value="team_upd"><input type="hidden" name="csrf" value="<?=csrf_token()?>">
            <input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="return" value="job.php?j=<?=esc($job['slug'])?>&amp;t=<?=esc($job['teamkey'])?>"><input type="hidden" name="i" value="<?=$i?>">
            <div class="ol">Name</div><input type="text" name="name" value="<?=esc($tm['name'])?>">
            <div class="ol">Role</div><input type="text" name="role" value="<?=esc($tm['role'] ?? '')?>">
            <div class="ol">Company</div><input type="text" name="co" value="<?=esc($tm['company'] ?? '')?>">
            <div class="ol">Phone</div><input type="text" name="phone" value="<?=esc($tm['phone'] ?? '')?>">
            <div class="ol">Email</div><input type="text" name="email" value="<?=esc($tm['email'] ?? '')?>">
            <button class="tupbtn" style="margin-top:6px">Save</button>
          </form>
          <form method="post" action="admin.php" onsubmit="return confirm('Remove <?=esc(addslashes($tm['name']))?> from the team?')" style="margin-top:6px">
            <input type="hidden" name="act" value="team_del"><input type="hidden" name="csrf" value="<?=csrf_token()?>">
            <input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="return" value="job.php?j=<?=esc($job['slug'])?>&amp;t=<?=esc($job['teamkey'])?>"><input type="hidden" name="i" value="<?=$i?>">
            <button class="tupbtn" style="background:var(--red)">Remove from team</button>
          </form>
        </div>
      </details>
      <?php } elseif ($isTeam){ ?>
      <details class="ownmenu selfmenu" data-mid="<?=esc($tm['id'] ?? '')?>" style="display:none"><summary title="Edit your details">&#8942;</summary>
        <div class="ownpop">
          <form method="post" action="job.php">
            <input type="hidden" name="act" value="team_info">
            <input type="hidden" name="csrf" value="<?=csrf_token()?>">
            <input type="hidden" name="j" value="<?=esc($job['slug'])?>">
            <input type="hidden" name="t" value="<?=esc($job['teamkey'])?>">
            <input type="hidden" name="member" class="memberfield" value="">
            <div class="ol">Company</div><input type="text" name="co" value="<?=esc($tm['company'] ?? '')?>">
            <div class="ol">Phone</div><input type="text" name="phone" value="<?=esc($tm['phone'] ?? '')?>">
            <div class="ol">Email</div><input type="text" name="email" value="<?=esc($tm['email'] ?? '')?>">
            <button class="tupbtn" style="margin-top:6px">Save my details</button>
          </form>
        </div>
      </details>
      <?php } ?>
    </div>
    <?php } ?>
    </div>
    <?php if ($owner){
      $onJob = array_map(fn($t)=>$t['roster_id'] ?? '', $job['team'] ?? []);
      $avail = array_values(array_filter(roster_all(), fn($m)=> !in_array($m['id'], $onJob, true)));
    ?>
    <details class="ownadd">
      <summary>&#43; Add a team member <span style="font-weight:400;color:#7a6ea3;font-size:13px">(only you can see this)</span></summary>
      <div class="ob">
        <?php if ($avail){ ?>
        <form method="post" action="admin.php">
          <input type="hidden" name="act" value="team_add_roster"><input type="hidden" name="csrf" value="<?=csrf_token()?>">
          <input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="return" value="job.php?j=<?=esc($job['slug'])?>&amp;t=<?=esc($job['teamkey'])?>">
          <div class="ol" style="font-weight:600;color:#4a3b73;margin-bottom:4px">From your roster</div>
          <?php foreach ($avail as $m){ ?>
          <?php $unP = function_exists('partner_team_block') ? partner_team_block($m['id'] ?? '', $m['email'] ?? '') : null; // v1.7 ?>
          <label class="ock"<?=$unP ? ' style="opacity:.55;cursor:not-allowed" title="' . esc(partner_unapproved_summary($unP)) . '"' : ''?>><input type="checkbox" <?=$unP ? 'disabled' : 'name="ids[]" value="' . esc($m['id']) . '"'?>>
            <?=role_icon($m['role'] ?? '', 'oi')?>
            <span><b style="color:var(--forest)"><?=esc($m['name'])?></b><?php if(($m['role']??'')!=='') echo ' <span style="color:#4a3b73;font-size:13px">&middot; '.esc($m['role']).'</span>'; ?><?php if ($unP) echo ' <span style="color:#7c2d21;font-size:12.5px">&#9940; ' . esc(partner_team_block_text($unP)) . '</span>'; ?></span>
          </label>
          <?php } ?>
          <div style="margin-top:8px"><button class="ownbtn">Add selected</button></div>
        </form>
        <hr style="border:0;border-top:1px solid #ddd5ef;margin:12px 0">
        <?php } ?>
        <form method="post" action="admin.php">
          <input type="hidden" name="act" value="team_add"><input type="hidden" name="csrf" value="<?=csrf_token()?>">
          <input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="return" value="job.php?j=<?=esc($job['slug'])?>&amp;t=<?=esc($job['teamkey'])?>">
          <div class="ol" style="font-weight:600;color:#4a3b73;margin-bottom:4px">Or add a one-off</div>
          <input type="text" name="name" placeholder="Name (e.g. Sam Rivers)" required>
          <input type="text" name="role" placeholder="Role (e.g. Arborist)">
          <input type="text" name="email" placeholder="Email (optional)" inputmode="email">
          <div style="margin-top:4px"><button class="ownbtn">Add to team</button></div>
        </form>
      </div>
    </details>
    <?php } ?>
    <?php if ($isTeam){ ?>
    <details style="margin:10px 0 8px">
      <summary style="font-size:14px;color:#4a3b73;font-weight:600;cursor:pointer">Update your details (company, phone, email)</summary>
      <form method="post" action="job.php" style="margin-top:10px;background:var(--paper);border:1px solid var(--line);border-radius:12px;padding:14px">
        <input type="hidden" name="act" value="team_info">
        <input type="hidden" name="csrf" value="<?=csrf_token()?>">
        <input type="hidden" name="j" value="<?=esc($job['slug'])?>">
        <input type="hidden" name="t" value="<?=esc($job['teamkey'])?>">
        <input type="hidden" name="member" class="memberfield" value="">
        <p class="muted" style="font-size:13px;color:var(--muted);margin-bottom:8px">Pick your name at the top of the page first, then save your details here. Add your email to get notified when new documents land.</p>
        <input type="text" name="co" placeholder="Company (e.g. LT Design Studio)" style="width:100%;padding:10px 12px;border:1px solid var(--line);border-radius:9px;font:inherit;font-size:15px;background:#fff;margin-bottom:8px">
        <input type="text" name="phone" placeholder="Phone" inputmode="tel" style="width:100%;padding:10px 12px;border:1px solid var(--line);border-radius:9px;font:inherit;font-size:15px;background:#fff;margin-bottom:8px">
        <input type="text" name="email" placeholder="Email (for new-document notifications)" inputmode="email" style="width:100%;padding:10px 12px;border:1px solid var(--line);border-radius:9px;font:inherit;font-size:15px;background:#fff">
        <div style="margin-top:8px"><button class="tupbtn">Save my details</button></div>
      </form>
    </details>
    <?php } ?>
  </div>
<?php } clb_end('team'); ?>

<?php if ($isTeam){ ?>
  <div class="shead purple" id="teamnotes">Team notes</div>
  <div class="sbody">
<?php if (!empty($job['teammsgs'])){ ?>
  <div class="thread" style="margin-top:6px">
  <?php foreach ($job['teammsgs'] as $m){ $own = ($m['from'] ?? 'team') === 'owner'; ?>
    <div class="bub <?=$own ? 'owner' : 'team'?>">
      <div class="bw"><?=$own ? esc($b['name']) : esc($m['name'] ?? 'Team')?></div>
      <span class="bm"><?=esc($m['text'])?></span>
      <div class="bd"><?=esc($m['date'] ?? '')?></div>
    </div>
  <?php } ?>
  </div>
<?php } ?>
  <div style="background:var(--paper);border:1px solid var(--line);border-radius:12px;padding:16px;margin-top:4px">
    <form method="post" action="job.php">
      <input type="hidden" name="act" value="team_msg">
      <input type="hidden" name="csrf" value="<?=csrf_token()?>">
      <input type="hidden" name="j" value="<?=esc($job['slug'])?>">
      <input type="hidden" name="t" value="<?=esc($job['teamkey'])?>">
      <input type="hidden" name="member" class="memberfield" value="">
      <input type="text" name="company_hp" value="" style="display:none" tabindex="-1" autocomplete="off">
      <textarea name="message" rows="4" placeholder="A note for the group: a heads-up, a question, what you need from someone else..." style="width:100%;padding:11px 12px;border:1px solid var(--line);border-radius:9px;font:inherit;font-size:16px;background:#fff"></textarea>
      <div style="margin-top:10px"><button class="tupbtn">Post to the team</button></div>
      <p style="font-size:13px;color:var(--muted);margin-top:8px">Goes to everyone on the team and to <?=esc($b['name'])?> by email. Pick your name at the top of the page before posting.</p>
    </form>
  </div>
  </div><!-- /team notes sbody -->
<?php } ?>

<?php clb_begin(); if ($isClient){ ?>
  <div class="shead" id="msgbox">Messages</div>
  <div class="sbody">
<?php if (!empty($job['messages'])){ ?>
  <div class="thread">
  <?php foreach ($job['messages'] as $m){ $own = ($m['from'] ?? 'client') === 'owner'; ?>
    <div class="bub <?=$own ? 'owner' : 'client'?>">
      <div class="bw"><?=$own ? esc($b['name']) : esc($m['name'] !== '' ? $m['name'] : 'You')?></div>
      <?php if (!empty($m['re'])) echo '<span class="re">Re: ' . esc($m['re']) . '</span><br>'; ?>
      <span class="bm"><?=esc($m['text'])?></span>
      <?php // v2.7: a document sent with the message, downloadable right here
      if (!empty($m['doc']) && function_exists('wmsg_doc_url')){ $__du = wmsg_doc_url($job, $m['doc']);
        if ($__du !== ''){ ?><a class="bdoc" href="<?=esc($__du)?>" download="<?=esc($m['doc']['file'] ?? '')?>">&#128196; <?=esc($m['doc']['label'] ?? 'Document')?> <b>Download</b></a><?php } } ?>
      <div class="bd"><?=esc($m['date'] ?? '')?></div>
    </div>
  <?php } ?>
  </div>
<?php } ?>
  <div style="background:var(--paper);border:1px solid var(--line);border-radius:12px;padding:16px">
    <?php if ($msgSent){ ?>
      <p style="background:#eef5ee;border:1px solid #bcd6bc;color:#25502a;border-radius:9px;padding:10px 13px;font-size:14px;margin-bottom:10px">Message sent. We'll get back to you shortly.</p>
    <?php } elseif ($msgErr){ ?>
      <p style="background:#f8ecea;border:1px solid #dcb4ac;color:#7c2d21;border-radius:9px;padding:10px 13px;font-size:14px;margin-bottom:10px"><?=esc($msgErr)?></p>
    <?php } ?>
    <?php // v2.7: Winston looking at this page as the client must not type into the client's own box
    // by mistake. Doing that posts a message FROM the client TO Wallaby, and the client never sees it.
    if (!empty($owner)){ ?>
    <p style="background:#f8ecea;border:1px solid #dcb4ac;border-left:4px solid #a33b2e;color:#7c2d21;border-radius:9px;padding:11px 13px;font-size:14px;line-height:1.6;margin-bottom:10px">
      <b>You are looking at this as <?=esc(function_exists('tc1_names_or') ? tc1_names_or($job, 'the client') : (($job['client'] ?? '') !== '' ? $job['client'] : 'the client'))?>.</b>
      Anything typed in this box posts as a message <b>from them to you</b>, and they are never told about it.
      To message them, use <a href="admin.php?job=<?=esc($job['slug'])?>&amp;tab=updates" style="color:#7c2d21">Updates in your job console</a>.
    </p>
    <?php } ?>
    <form method="post" action="job.php">
      <input type="hidden" name="act" value="client_msg">
      <input type="hidden" name="csrf" value="<?=csrf_token()?>">
      <input type="hidden" name="j" value="<?=esc($job['slug'])?>">
      <input type="hidden" name="k" value="<?=esc($job['clientkey'])?>">
      <input type="text" name="company" value="" style="display:none" tabindex="-1" autocomplete="off">
      <input type="hidden" name="re" id="refield" value="">
      <div id="retag" style="display:none;font-size:13px;color:#7a5a25;background:#f3e3c3;border-radius:9px;padding:8px 12px;margin-bottom:8px">Commenting on: <b id="relabel"></b> &nbsp;<a href="#" onclick="cmtclear();return false" style="color:#7a5a25">clear</a></div>
      <input type="text" name="name" placeholder="Your name" style="width:100%;padding:11px 12px;border:1px solid var(--line);border-radius:9px;font:inherit;font-size:16px;background:var(--paper);margin-bottom:8px" value="<?=esc(function_exists('tc1_viewer_name') ? tc1_viewer_name($job, (string)($job['client'] ?? '')) : ($job['client'] ?? ''))?>">
      <textarea name="message" id="msgtext" rows="4" placeholder="Questions about the schedule, a selection, anything at all..." style="width:100%;padding:11px 12px;border:1px solid var(--line);border-radius:9px;font:inherit;font-size:16px;background:var(--paper)"></textarea>
      <div style="margin-top:10px"><button style="background:var(--bronze);color:#fff;border:0;border-radius:9px;padding:12px 18px;font:inherit;font-size:15px;font-weight:600;cursor:pointer">Send message</button></div>
      <p style="font-size:13px;color:var(--muted);margin-top:8px">Goes straight to <?=esc($b['name'])?>. Replies show up right here on this page. For anything urgent, call or text <?=esc($b['phone'])?>.</p>
    </form>
  </div>
  </div><!-- /msg sbody -->
  <script>
  function cmt(label){
    document.getElementById('refield').value = label;
    document.getElementById('relabel').textContent = label;
    document.getElementById('retag').style.display = 'block';
    document.getElementById('msgtext').focus();
  }
  function cmtclear(){
    document.getElementById('refield').value = '';
    document.getElementById('retag').style.display = 'none';
  }
  // signature pads for approval forms
  document.querySelectorAll('.apform').forEach(function(f){
    var cv = f.querySelector('.sigpad'), ctx = cv.getContext('2d'), drawing = false, strokes = 0;
    ctx.lineWidth = 2.5; ctx.lineCap = 'round'; ctx.strokeStyle = '#1b2a22';
    function pos(e){
      var r = cv.getBoundingClientRect();
      var t = e.touches ? e.touches[0] : e;
      return [(t.clientX - r.left) * (cv.width / r.width), (t.clientY - r.top) * (cv.height / r.height)];
    }
    var ghost = f.querySelector('.sigghost');
    function start(e){ e.preventDefault(); drawing = true; if (ghost) ghost.style.display = 'none'; var p = pos(e); ctx.beginPath(); ctx.moveTo(p[0], p[1]); }
    function move(e){ if (!drawing) return; e.preventDefault(); var p = pos(e); ctx.lineTo(p[0], p[1]); ctx.stroke(); strokes++; }
    function end(){ drawing = false; }
    cv.addEventListener('mousedown', start); cv.addEventListener('mousemove', move); window.addEventListener('mouseup', end);
    cv.addEventListener('touchstart', start, {passive:false}); cv.addEventListener('touchmove', move, {passive:false}); cv.addEventListener('touchend', end);
    f.querySelector('.sigclear').addEventListener('click', function(){ ctx.clearRect(0, 0, cv.width, cv.height); strokes = 0; if (ghost) ghost.style.display = 'flex'; });
    f.addEventListener('submit', function(e){
      if (strokes < 5){ e.preventDefault(); f.querySelector('.sigerr').style.display = 'block'; return; }
      f.querySelector('.sigdata').value = cv.toDataURL('image/png');
    });
  });
  </script>
<?php } clb_end('messages'); ?>
<?php if ($clCapture){ if (function_exists('cph_client_page') && cph_client_page($job, $b, $CLB)){ /* CP2a: The Journey, then the job's other blocks in their order (cph_view.php) */ } else { foreach (client_layout_order($job) as $clk) echo $CLB[$clk] ?? ''; } } ?>

<?php if ($isTeam){ ?>
  <script>
  (function(){
    var sel = document.getElementById('whosel'), KEY = 'wpteam-<?=esc($job['slug'])?>';
    var box = document.getElementById('whoami');
    var ICONS = {survey:'<circle cx="12" cy="12" r="7.5"/><line x1="12" y1="1.5" x2="12" y2="5"/><line x1="12" y1="19" x2="12" y2="22.5"/><line x1="1.5" y1="12" x2="5" y2="12"/><line x1="19" y1="12" x2="22.5" y2="12"/>',civil:'<path d="M3 20h18"/><path d="M4 20l7-13 3 6 2-3 4 10"/>',geotech:'<rect x="4" y="3.5" width="16" height="17" rx="2"/><line x1="4" y1="9" x2="20" y2="9"/><line x1="4" y1="14" x2="20" y2="14"/>',landscape:'<path d="M12 21v-8"/><path d="M12 13c0-4 3-7 7-7 0 4-3 7-7 7z"/><path d="M12 15c0-3-2.5-5-6-5 0 3 2.5 5 6 5z"/>',architect:'<path d="M4 21V7l8-4 8 4v14"/>',pro:'<circle cx="12" cy="8" r="3.5"/><path d="M5 20a7 7 0 0 1 14 0"/>'};
    function sync(){ document.querySelectorAll('.memberfield').forEach(function(f){ f.value = sel.value; }); }
    function refresh(){
      var opt = sel.options[sel.selectedIndex];
      if (sel.value && opt){
        box.classList.add('chosen'); box.classList.remove('attn');
        document.getElementById('wa-nm').textContent = opt.getAttribute('data-name') || opt.textContent;
        var r = opt.getAttribute('data-role') || 'pro';
        document.getElementById('wa-icon').innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true">' + (ICONS[r] || ICONS.pro) + '</svg>';
      } else {
        box.classList.remove('chosen'); box.classList.add('attn');
      }
      // reveal the 3-dot self-editor only on the signed-in member's own card
      document.querySelectorAll('.selfmenu').forEach(function(m){
        var on = sel.value && m.getAttribute('data-mid') === sel.value;
        m.style.display = on ? '' : 'none';
        if (!on){ m.removeAttribute('open'); }
      });
      sync();
    }
    // identity precedence: a personal link (?me / data-me) wins, else remembered on this device
    var pre = box.getAttribute('data-me') || '';
    try { if (!pre) pre = localStorage.getItem(KEY) || ''; } catch(e){}
    if (pre && sel.querySelector('option[value="' + pre + '"]')){ sel.value = pre; try { localStorage.setItem(KEY, pre); } catch(e){} }
    refresh();
    sel.addEventListener('change', function(){ try { localStorage.setItem(KEY, sel.value); } catch(e){} refresh(); });
    document.getElementById('wa-change').addEventListener('click', function(){ sel.value=''; try { localStorage.removeItem(KEY); } catch(e){} refresh(); sel.focus(); });
    // upload boxes: show picked files, highlight on drag, block empty or nameless submits
    document.querySelectorAll('.tupform').forEach(function(f){
      var dz = f.querySelector('.tupz'), inp = dz.querySelector('input[type=file]'), n = dz.querySelector('.dzn');
      inp.addEventListener('change', function(){
        n.textContent = inp.files.length ? (inp.files.length + ' file' + (inp.files.length > 1 ? 's' : '') + ' ready: ' + Array.from(inp.files).map(function(x){ return x.name; }).join(', ')) : '';
      });
      ['dragenter','dragover'].forEach(function(ev){ dz.addEventListener(ev, function(){ dz.classList.add('hover'); }); });
      ['dragleave','drop'].forEach(function(ev){ dz.addEventListener(ev, function(){ dz.classList.remove('hover'); }); });
      f.addEventListener('submit', function(e){
        sync();
        if (!sel.value){ e.preventDefault(); alertBar('Pick your name at the top of the page first.'); return; }
        if (!inp.files.length){ e.preventDefault(); n.textContent = 'Pick your files first: tap the dashed box above.'; dz.classList.add('hover'); return; }
        if (f.dataset.go) return;           // second pass: let the real submit through
        e.preventDefault();                 // first pass: show the animation, then submit
        var ov = document.getElementById('uover'); if (ov) ov.classList.add('on');
        f.dataset.go = '1';
        // force a paint, then submit — guarantees the overlay is visible even on fast uploads,
        // and it stays up through the whole upload + page reload on slow ones
        requestAnimationFrame(function(){ setTimeout(function(){ f.submit(); }, 850); });
      });
    });
    // note + details forms need a name too
    document.querySelectorAll('form').forEach(function(f){
      var a = f.querySelector('input[name=act]');
      if (!a || (a.value !== 'team_msg' && a.value !== 'team_info')) return;
      f.addEventListener('submit', function(e){
        sync();
        if (!sel.value){ e.preventDefault(); alertBar('Pick your name at the top of the page first.'); }
      });
    });
    function alertBar(msg){
      var d = document.createElement('div'); d.className = 'gbanner'; d.style.background = '#7c2d21';
      d.style.position = 'fixed'; d.style.top = '12px'; d.style.left = '50%'; d.style.transform = 'translateX(-50%)'; d.style.zIndex = '999'; d.style.maxWidth = '92vw';
      d.textContent = msg;
      document.body.appendChild(d);
      document.getElementById('whoami').scrollIntoView({behavior: 'smooth', block: 'center'});
      setTimeout(function(){ d.remove(); }, 3500);
    }
  })();
  </script>
<?php } ?>

  <p class="updated">Last updated <?=esc($job['updated'] ?? $job['created'] ?? '')?></p>
</main>

<?php if ($isTeam || $isClient){ $secAud = $isTeam ? 'team' : 'client'; ?>
<script>
(function(){
  var main = document.querySelector('main');
  if (!main || main.querySelector('.sects')) return;
  var LS = 'wpsect-<?=esc($job['slug'])?>-<?=$secAud?>';
  var heads = Array.prototype.slice.call(main.children).filter(function(el){ return el.classList && el.classList.contains('shead'); });
  if (heads.length < 2) return; // nothing to organize
  var pairs = heads.map(function(h){ var b = h.nextElementSibling; return [h, (b && !(b.classList && b.classList.contains('shead'))) ? b : null]; });
  var wrap = document.createElement('div'); wrap.className = 'sects';
  main.insertBefore(wrap, heads[0]);
  var sects = pairs.map(function(p){
    var sect = document.createElement('section'); sect.className = 'sect';
    var h = p[0], body = p[1];
    var key = h.id || ('s-' + (h.textContent || '').trim().toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 40));
    sect.setAttribute('data-key', key);
    wrap.appendChild(sect); sect.appendChild(h); if (body) sect.appendChild(body);
    return sect;
  });
  var state = {}; try { state = JSON.parse(localStorage.getItem(LS) || '{}') || {}; } catch(e){}
  if (state.order && state.order.length){
    var byKey = {}; sects.forEach(function(s){ byKey[s.getAttribute('data-key')] = s; });
    state.order.forEach(function(k){ if (byKey[k]) wrap.appendChild(byKey[k]); });
  }
  sects.forEach(function(s){ if (state.collapsed && state.collapsed[s.getAttribute('data-key')]) s.classList.add('collapsed'); });
  function save(){
    var order = [], collapsed = {};
    wrap.querySelectorAll(':scope > .sect').forEach(function(s){ var k = s.getAttribute('data-key'); order.push(k); if (s.classList.contains('collapsed')) collapsed[k] = 1; });
    try { localStorage.setItem(LS, JSON.stringify({order:order, collapsed:collapsed})); } catch(e){}
  }
  sects.forEach(function(s){
    var h = s.querySelector('.shead'); if (!h) return;
    h.classList.add('shx');
    var ctrls = document.createElement('span'); ctrls.className = 'sx-ctrls';
    var grip = document.createElement('span'); grip.className = 'sx-grip'; grip.title = 'Drag to reorder';
    grip.innerHTML = '<svg viewBox="0 0 24 24"><circle cx="9" cy="6" r="1.5"/><circle cx="15" cy="6" r="1.5"/><circle cx="9" cy="12" r="1.5"/><circle cx="15" cy="12" r="1.5"/><circle cx="9" cy="18" r="1.5"/><circle cx="15" cy="18" r="1.5"/></svg>';
    var chev = document.createElement('button'); chev.type = 'button'; chev.className = 'sx-toggle'; chev.setAttribute('aria-label', 'Minimize or expand this section');
    chev.innerHTML = '<svg viewBox="0 0 24 24"><path d="M6 9l6 6 6-6"/></svg>';
    ctrls.appendChild(grip); ctrls.appendChild(chev); h.appendChild(ctrls);
    chev.addEventListener('click', function(e){ e.stopPropagation(); s.classList.toggle('collapsed'); save(); });
    h.addEventListener('click', function(e){ if (e.target.closest('.sx-grip,a,button,input,select,textarea,label,summary')) return; s.classList.toggle('collapsed'); save(); });
    grip.addEventListener('pointerdown', function(e){ e.preventDefault(); startDrag(s, e); });
  });
  var dragging = null, ph = null;
  function startDrag(s, e){
    dragging = s; ph = document.createElement('div'); ph.className = 'sx-ph'; ph.style.height = s.offsetHeight + 'px';
    var rect = s.getBoundingClientRect(); dragging._w = rect.width; dragging._left = rect.left;
    s.parentNode.insertBefore(ph, s.nextSibling);
    s.classList.add('sx-drag'); s.style.position = 'fixed'; s.style.width = rect.width + 'px'; s.style.left = rect.left + 'px'; s.style.zIndex = 3000; s.style.pointerEvents = 'none';
    moveAt(e);
    document.addEventListener('pointermove', onMove); document.addEventListener('pointerup', onUp, {once:true});
  }
  function moveAt(e){ dragging.style.top = (e.clientY - 22) + 'px'; }
  function onMove(e){
    moveAt(e);
    var els = Array.prototype.slice.call(wrap.querySelectorAll(':scope > .sect')).filter(function(x){ return x !== dragging; });
    var after = null;
    for (var i = 0; i < els.length; i++){ var r = els[i].getBoundingClientRect(); if (e.clientY < r.top + r.height / 2){ after = els[i]; break; } }
    if (after) wrap.insertBefore(ph, after); else wrap.appendChild(ph);
  }
  function onUp(){
    document.removeEventListener('pointermove', onMove);
    dragging.classList.remove('sx-drag'); dragging.style.position = ''; dragging.style.top = ''; dragging.style.left = ''; dragging.style.width = ''; dragging.style.zIndex = ''; dragging.style.pointerEvents = '';
    if (ph){ wrap.insertBefore(dragging, ph); ph.remove(); }
    ph = null; dragging = null; save();
  }
})();
</script>
<?php } ?>

<footer>
  <div class="co"><?=esc($b['name'])?></div>
  Questions about this project? Call or text us at <a href="tel:<?=esc($b['tel'])?>"><?=esc($b['phone'])?></a>.<br>
  Licensed &amp; insured &middot; FWF Construction LLC, Nashville TN
</footer>
<?php if (!empty($hasPdf)){ ?>
<script src="pdf.min.js"></script>
<script>
(function(){
  var thumbs = document.querySelectorAll('.pdfthumb[data-pdf]');
  if (!thumbs.length || !window.pdfjsLib) return;
  pdfjsLib.GlobalWorkerOptions.workerSrc = 'pdf.worker.min.js';
  function render(el){
    if (el.dataset.done) return; el.dataset.done = '1';
    var url = el.getAttribute('data-pdf');
    pdfjsLib.getDocument(url).promise.then(function(pdf){ return pdf.getPage(1); }).then(function(page){
      var base = page.getViewport({scale:1});
      var v = page.getViewport({scale: 96 / base.width});
      var c = document.createElement('canvas'); c.width = v.width; c.height = v.height;
      return page.render({canvasContext: c.getContext('2d'), viewport: v}).promise.then(function(){ el.innerHTML=''; el.appendChild(c); });
    }).catch(function(){ /* keep the PDF placeholder if it can't render */ });
  }
  if ('IntersectionObserver' in window){
    var io = new IntersectionObserver(function(es){ es.forEach(function(e){ if (e.isIntersecting){ render(e.target); io.unobserve(e.target); } }); }, {rootMargin:'250px'});
    thumbs.forEach(function(t){ io.observe(t); });
  } else { thumbs.forEach(render); }
})();
</script>
<?php } ?>

<?php if ($isTeam || $isClient){ ?>
<div class="uover" id="uover" aria-hidden="true">
  <div class="ucard">
    <div class="uarc">
      <div class="utrack"></div>
      <div class="ucore"><div class="ufill"><div class="uwl"></div></div><span class="ub ub1"></span><span class="ub ub2"></span><span class="ub ub3"></span></div>
      <div class="uspin"></div>
    </div>
    <div class="ucap">Uploading your files&hellip;</div>
  </div>
</div>
<?php } ?>
<script>/* PORTAL_UPLOAD_SPINNER */
(function(){if(window.PORTAL_UPLOAD_SPINNER)return;window.PORTAL_UPLOAD_SPINNER=1;var css="#pus-ov{position:fixed;inset:0;z-index:99999;display:none;align-items:center;justify-content:center;flex-direction:column;gap:16px;background:rgba(20,32,26,.72)}#pus-ov.on{display:flex}#pus-w{width:64px;height:64px;border-radius:50%;border:6px solid rgba(201,162,75,.25);border-top-color:#c9a24b;animation:pus-spin 900ms linear infinite}#pus-t{color:#f4efe6;font:600 15px/1.35 system-ui,Segoe UI,Roboto,sans-serif;letter-spacing:.3px}@keyframes pus-spin{to{transform:rotate(360deg)}}";var s=document.createElement("style");s.textContent=css;document.head.appendChild(s);function build(){if(document.getElementById("pus-ov"))return;var ov=document.createElement("div");ov.id="pus-ov";var w=document.createElement("div");w.id="pus-w";var t=document.createElement("div");t.id="pus-t";t.textContent="Uploading, one moment...";ov.appendChild(w);ov.appendChild(t);document.body.appendChild(ov);}if(document.body)build();else document.addEventListener("DOMContentLoaded",build);function hasFile(f){try{var i=f.querySelectorAll("input[type=file]");for(var k=0;k<i.length;k++){if(i[k].files&&i[k].files.length)return true;}}catch(e){}return false;}function isUp(f){return (f.getAttribute&&/multipart/i.test(f.getAttribute("enctype")||""))||(f.querySelector&&f.querySelector("input[type=file]"));}document.addEventListener("submit",function(e){var f=e.target;if(!f||f.tagName!=="FORM")return;if(isUp(f)&&hasFile(f)){build();var ov=document.getElementById("pus-ov");if(ov)ov.classList.add("on");}},true);window.addEventListener("pageshow",function(){var ov=document.getElementById("pus-ov");if(ov)ov.classList.remove("on");});})();</script>
</body>
</html>
