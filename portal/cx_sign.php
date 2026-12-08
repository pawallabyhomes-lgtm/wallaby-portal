<?php
/* cx_sign.php (pack CX4) - how a client signs an agreement on the portal.
   Winston's pick on 7 Oct 2026: a mix of design A (the sign-now card on the home page) and design C (a signing room
   of its own, ending in a receipt), with 1B (every owner signs on the same login, one after the other, usually on
   the same phone) and 2B (his saved signature goes on the contractor block when he releases the agreement).

   What lives here:
     - the emails: "Please sign" at release, "Your agreement is signed" to the client and one "Fully signed" to the
       office when the last owner signs (the per-signature office emails stop for agreements);
     - the gold card on the client's home page and the small card in the Contracts folder (both open the room);
     - the room's links, its return after signing and its error path (the signing itself is still job.php's
       client_approve: the same checks, the same record, the same signed PDF);
     - Winston's saved signature (saved from step 5) and the stamp it leaves on a released agreement;
     - the signatures and dates printed in the agreement's signature blocks, and a contractor row on the certificate.
   Loaded by cx_lib.php. Nothing here runs on its own. */

if (!function_exists('cx4_room_url')) {

if (!defined('CX4_SIG_DOCS')) define('CX4_SIG_DOCS', ['pool_install', 'pool_design', 'preconstruction']);   // agreements whose signature blocks are filled in
if (!defined('CX4_OFFICE_TEL')) define('CX4_OFFICE_TEL', '(629) 231-1117');

function cx4_h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/* ------------------------------------------------------------------ the room's address, and finding the item */
function cx4_room_url($job, $cid, $ver, $extra = []){
  $q = ['j' => (string)($job['slug'] ?? ''), 'k' => (string)($job['clientkey'] ?? ''), 'c' => (string)$cid, 'v' => (int)$ver] + $extra;
  return PORTAL_BASE_URL . '/sign_room.php?' . http_build_query($q);
}
function cx4_project_url($job){ return PORTAL_BASE_URL . '/' . rawurlencode((string)($job['slug'] ?? '')) . '?k=' . urlencode((string)($job['clientkey'] ?? '')); }
// The released agreement on the client's page for this contract and version: [section index, item index] or null.
function cx4_find_item($job, $cid, $ver){
  $hit = null;
  foreach (($job['sections'] ?? []) as $si => $sec) {
    if (function_exists('sec_is_internal') && sec_is_internal($sec)) continue;
    foreach (($sec['items'] ?? []) as $ii => $it)
      if (($it['contract'] ?? '') === (string)$cid && (int)($it['cver'] ?? 0) === (int)$ver && !empty($it['sig_req'])) $hit = [$si, $ii];
  }
  return $hit;
}
// Every agreement waiting on, or signed by, the client: [[si, ii, item], ...] in page order.
function cx4_items($job){
  $out = [];
  foreach (($job['sections'] ?? []) as $si => $sec) {
    if (function_exists('sec_is_internal') && sec_is_internal($sec)) continue;
    foreach (($sec['items'] ?? []) as $ii => $it) if (!empty($it['contract']) && !empty($it['sig_req'])) $out[] = [$si, $ii, $it];
  }
  return $out;
}

/* ------------------------------------------------------------------ who signs, and where they are up to */
function cx4_signers($it, $job = null){
  $list = [];
  if (!empty($it['signers']) && is_array($it['signers'])) foreach ($it['signers'] as $i => $s) $list[] = ['idx' => (int)$i, 'name' => trim((string)($s['name'] ?? '')) ?: 'Owner ' . ($i + 1)];
  if (!$list) $list[] = ['idx' => -1, 'name' => trim((string)($job['client'] ?? '')) ?: 'You'];
  $aps = !empty($it['signers']) ? (array)($it['approvals'] ?? []) : (!empty($it['approval']) ? [$it['approval']] : []);
  foreach ($list as &$s) {
    $s['ap'] = null;
    foreach ($aps as $a) if ((!empty($it['signers']) && (int)($a['signer_idx'] ?? -2) === $s['idx']) || empty($it['signers'])) { $s['ap'] = $a; break; }
  }
  unset($s);
  return $list;
}
function cx4_when($ap, $withTime = true){
  $t = strtotime((string)($ap['iso'] ?? '')) ?: strtotime((string)($ap['date'] ?? ''));
  return $t ? date($withTime ? 'M j, Y, g:i A' : 'M j, Y', $t) : '';
}
function cx4_first($name){ $w = preg_split('/\s+/', trim((string)$name)); return $w[0] ?? ''; }
function cx4_names_and($names){
  $names = array_values(array_filter(array_map('trim', $names)));
  if (count($names) <= 1) return $names[0] ?? '';
  return implode(', ', array_slice($names, 0, -1)) . ' and ' . end($names);
}
function cx4_state($job, $it){
  $signers = cx4_signers($it, $job);
  $done = count(array_filter($signers, fn($s) => !empty($s['ap'])));
  $expired = !empty($it['open_until']) && strtotime((string)$it['open_until']) < strtotime('today') && empty($it['approval']);
  $stale = empty($it['approval']) && function_exists('cx_item_stale') && cx_item_stale($job, $it);
  return ['signers' => $signers, 'done' => $done, 'total' => count($signers), 'complete' => !empty($it['approval']), 'expired' => $expired, 'stale' => $stale,
          'until' => !empty($it['open_until']) ? date('M j', strtotime((string)$it['open_until'])) : '', 'superseded' => cx4_superseded($job, $it)];
}
// An unsigned agreement that is no longer the one on release (a newer version, or the same one sent again, came after it).
function cx4_superseded($job, $it){
  if (!empty($it['approval']) || empty($it['contract'])) return false;
  if (!empty($it['cx4_replaced'])) return true;   // a newer version was released after this one (marked at release)
  $rel = $job['contracts'][(string)$it['contract']]['released'] ?? null;
  if (!is_array($rel) || (string)($rel['file'] ?? '') === '') return false;
  return (string)($it['file'] ?? '') !== (string)$rel['file'];
}
function cx4_superseded_msg(){ return 'A newer version of this agreement has been sent to you, so this one cannot be signed. Please sign the newest version, from the card on your project page.'; }
function cx4_title($it){
  $d = function_exists('contract_get') ? contract_get((string)($it['contract'] ?? '')) : null;
  $t = (string)($d['title'] ?? '');
  if ($t === '') $t = preg_replace('/(\s+[\x{2014}-]+\s+|,\s+)(please read and sign|signed)$/u', '', (string)($it['label'] ?? 'Agreement'));
  return $t;
}

/* ------------------------------------------------------------------ Winston's saved signature (2B) */
function cx4_mysig_path(){ return (defined('DATA_DIR') ? DATA_DIR : __DIR__ . '/data') . '/_contract_signature.png'; }
function cx4_mysig_has(){ return is_file(cx4_mysig_path()) && filesize(cx4_mysig_path()) > 100; }
function cx4_png_ok($png){
  if (!is_string($png) || substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n" || strlen($png) >= 400000) return false;
  $sz = function_exists('getimagesizefromstring') ? @getimagesizefromstring($png) : [100, 50, IMAGETYPE_PNG];
  return is_array($sz) && (int)($sz[2] ?? 0) === IMAGETYPE_PNG && $sz[0] >= 40 && $sz[1] >= 20 && $sz[0] <= 6000 && $sz[1] <= 3000;
}
function cx4_datauri($path){
  if (!is_file($path)) return '';
  $b = (string)@file_get_contents($path);
  return cx4_png_ok($b) ? 'data:image/png;base64,' . base64_encode($b) : '';
}
function cx4_mysig_save($dataUri){
  if (!preg_match('#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', (string)$dataUri, $m)) return 'Draw your signature in the box first.';
  $png = base64_decode($m[1]);
  if (!cx4_png_ok($png)) return 'The signature did not come through. Draw it again.';
  $tmp = cx4_mysig_path() . '.tmp';
  if (@file_put_contents($tmp, $png) === false || !@rename($tmp, cx4_mysig_path())) return 'Could not save the signature on the server.';
  @chmod(cx4_mysig_path(), 0600);
  return '';
}
// At release: Winston's signature is copied into this job's files and stamped on the released item with today's date.
function cx4_on_release(&$job, $si, $cid){
  if (!cx4_mysig_has()) return;
  $items = $job['sections'][$si]['items'] ?? [];
  if (!$items) return;
  $ii = array_key_last($items);
  $dir = DATA_DIR . '/' . $job['slug'] . '/files';
  if (!is_dir($dir)) @mkdir($dir, 0755, true);
  $f = 'sig-contractor-' . bin2hex(random_bytes(4)) . '.png';
  if (!@copy(cx4_mysig_path(), $dir . '/' . $f)) return;
  @chmod($dir . '/' . $f, 0644);
  $u = function_exists('current_user') ? current_user() : null;
  $job['sections'][$si]['items'][$ii]['csig'] = ['sig' => $f, 'iso' => date('c'), 'by' => (string)($u['name'] ?? ''), 'sha256' => hash_file('sha256', $dir . '/' . $f)];
  // every older version of this agreement still waiting for signature is replaced by this one, for good
  foreach (($job['sections'] ?? []) as $sx => $sec) foreach (($sec['items'] ?? []) as $ix => $ot)
    if (!($sx === $si && $ix === $ii) && ($ot['contract'] ?? '') === (string)$cid && !empty($ot['sig_req']) && empty($ot['approval']) && empty($ot['cx4_replaced'])) $job['sections'][$sx]['items'][$ix]['cx4_replaced'] = date('c');
}
// Release is refused until Winston has saved his signature (cx_release_check calls this).
function cx4_release_needs_sig(){ return cx4_mysig_has() ? '' : 'Not released. Save your signature for contracts first. It is at the bottom of step 5, Contract documents, and goes on every agreement you send.'; }

/* ------------------------------------------------------------------ signatures and dates in the agreement */
// vals['CX_SIGS']: the names in each owner block, and once signed, the drawn signatures and dates.
function cx4_sig_vals($vals, $job, $it){
  if (!in_array((string)($it['contract'] ?? ''), CX4_SIG_DOCS, true)) return $vals;
  $dir = DATA_DIR . '/' . ($job['slug'] ?? '') . '/files';
  $o = [];
  foreach (cx4_signers($it, $job) as $s) {
    $row = ['name' => $s['name']];
    if ($s['ap']) { $row['img'] = cx4_datauri($dir . '/' . ($s['ap']['sig'] ?? '')); $row['when'] = cx4_when($s['ap']); }
    $o[] = $row;
  }
  $c = null;
  if (!empty($it['csig']['sig'])) { $t = strtotime((string)($it['csig']['iso'] ?? '')); $c = ['img' => cx4_datauri($dir . '/' . $it['csig']['sig']), 'when' => $t ? date('M j, Y', $t) : '']; }
  $vals['CX_SIGS'] = json_encode(['o' => $o, 'c' => $c], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  return $vals;
}
function cx4_sig_names_from_vals($vals){
  $out = [];
  $sg = json_decode((string)($vals['SIGNERS'] ?? ''), true);
  if (is_array($sg)) foreach ($sg as $s) if (trim((string)($s['name'] ?? '')) !== '') $out[] = ['name' => trim((string)$s['name'])];
  return $out;
}
function cx4_is_sig_table($b, $who){
  if (($b['t'] ?? '') !== 'table' || count((array)($b['rows'] ?? [])) !== 3) return false;
  $h = strtoupper(trim((string)($b['rows'][0]['cells'][0]['text'] ?? '')));
  $s = (string)($b['rows'][2]['cells'][0]['text'] ?? '');
  if (strpos($s, 'Signature:') !== 0) return false;
  return $who === 'c' ? strpos($h, 'CONTRACTOR') === 0 : strpos($h, 'OWNER') === 0;
}
// The signature blocks with names, and when signed, the signature and its date. Groups start at each CONTRACTOR block.
function cx4_sig_blocks($doc, $blocks, $vals){
  $id = (string)($doc['def']['id'] ?? '');
  if (!in_array($id, CX4_SIG_DOCS, true)) return $blocks;
  $sg = json_decode((string)($vals['CX_SIGS'] ?? ''), true);
  $owners = is_array($sg['o'] ?? null) ? $sg['o'] : cx4_sig_names_from_vals($vals);
  $con = is_array($sg['c'] ?? null) ? $sg['c'] : null;
  if (!$owners && !$con) return $blocks;
  $out = []; $k = 0; $lastOwner = null;
  $fill = function($b, $who, $o) {
    if ($who === 'c') {
      if (!empty($o['img'])) $b['rows'][1]['cells'][0] = ['text' => '', 'cx_img' => $o['img']];
      if (!empty($o['when'])) $b['rows'][2]['cells'][1]['text'] = 'Date: ' . $o['when'];
      return $b;
    }
    $c0 = $b['rows'][2]['cells'][0];
    if (!empty($o['img'])) {
      $b['rows'][1]['cells'][0] = ['text' => '', 'cx_img' => $o['img']];
      $c0['text'] = $o['name'] . ', signed on the portal'; $c0['bronze'] = false;
      $b['rows'][2]['cells'][1]['text'] = 'Date: ' . ($o['when'] ?? '');
    } else { $c0['text'] = 'Signature: ' . $o['name']; $c0['bronze'] = true; }
    $b['rows'][2]['cells'][0] = $c0;
    return $b;
  };
  $n = count($blocks);
  for ($i = 0; $i < $n; $i++) {
    $b = $blocks[$i];
    if (cx4_is_sig_table($b, 'c')) {
      // the owners still without a block in the previous group get one after its last owner block
      $k = 0; $lastOwner = null;
      if ($con) $b = $fill($b, 'c', $con);
      $out[] = $b; continue;
    }
    if (cx4_is_sig_table($b, 'o')) {
      $isLastOwner = !isset($blocks[$i + 1]) || !cx4_is_sig_table($blocks[$i + 1], 'o');
      // skip spacers between owner blocks when looking ahead
      if (!$isLastOwner) { $out[] = isset($owners[$k]) ? $fill($b, 'o', $owners[$k]) : $b; $k++; continue; }
      $j = $i + 1; while (isset($blocks[$j]) && ($blocks[$j]['t'] ?? '') === 'p' && trim((string)($blocks[$j]['text'] ?? '')) === '') $j++;
      if (isset($blocks[$j]) && cx4_is_sig_table($blocks[$j], 'o')) { $out[] = isset($owners[$k]) ? $fill($b, 'o', $owners[$k]) : $b; $k++; continue; }
      $out[] = isset($owners[$k]) ? $fill($b, 'o', $owners[$k]) : $b; $k++;
      // more owners than blocks: one more block each, after the last
      while (isset($owners[$k])) {
        $extra = $b; $extra['rows'][0]['cells'][0]['text'] = 'OWNER (titleholder ' . ($k + 1) . ')';
        $extra['rows'][1]['cells'][0] = ['text' => '']; $extra['rows'][2]['cells'][1]['text'] = 'Date';
        $out[] = ['t' => 'p', 'text' => ''];
        $out[] = $fill($extra, 'o', $owners[$k]); $k++;
      }
      continue;
    }
    $out[] = $b;
  }
  return $out;
}

/* ------------------------------------------------------------------ the certificate: the contractor's signature */
function cx4_cert_contractor($job, $it){
  if (empty($it['csig']['sig'])) return '';
  $img = cx4_datauri(DATA_DIR . '/' . ($job['slug'] ?? '') . '/files/' . $it['csig']['sig']);
  $t = strtotime((string)($it['csig']['iso'] ?? ''));
  return '<table class="cx-t cx-cert"><colgroup><col style="width:28%"><col style="width:72%"></colgroup>'
    . '<tr><td class="cx-shade cx-b">Contractor</td><td class="cx-b">FWF Construction LLC, by Farbod Farzan, Member</td></tr>'
    . '<tr><td class="cx-shade">Signed</td><td>When the agreement was sent for signature' . ($t ? ', ' . cx4_h(date('M j, Y g:i A', $t)) . ' &nbsp;(' . cx4_h(date('c', $t)) . ')' : '') . '</td></tr>'
    . (!empty($it['csig']['by']) ? '<tr><td class="cx-shade">Sent by</td><td>' . cx4_h($it['csig']['by']) . '</td></tr>' : '')
    . '<tr><td class="cx-shade">Signature</td><td>' . ($img ? '<img src="' . $img . '" style="height:52pt">' : '<i>no image on file</i>') . '</td></tr>'
    . '</table>';
}

/* ------------------------------------------------------------------ emails */
function cx4_mail($to, $subject, $html, $text, $fromName){
  $to = trim((string)$to);
  if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
  $bnd = md5(uniqid('', true));
  $body = "--$bnd\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n" . $text . "\r\n"
        . "--$bnd\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n" . $html . "\r\n--$bnd--\r\n";
  $smtpOn = defined('PORTAL_SMTP_HOST') && PORTAL_SMTP_HOST !== '' && defined('PORTAL_SMTP_PASS') && PORTAL_SMTP_PASS !== '';
  $from = $smtpOn ? ((defined('PORTAL_SMTP_FROM') && PORTAL_SMTP_FROM !== '') ? PORTAL_SMTP_FROM : (defined('PORTAL_SMTP_USER') ? PORTAL_SMTP_USER : 'office@wallabyhomes.com'))
                  : (function_exists('portal_from_office') ? portal_from_office() : 'info@wallabyhomes.com');
  $headers = 'From: ' . preg_replace('/[\r\n<>"]/', '', (string)$fromName) . ' <' . $from . ">\r\n" . "MIME-Version: 1.0\r\n"
           . "Content-Type: multipart/alternative; boundary=\"$bnd\"\r\n" . 'Message-ID: <' . $bnd . "@wallabyhomes.com>\r\n" . 'Date: ' . date('r') . "\r\n"
           . "X-Mailer: WallabyPortal\r\nAuto-Submitted: auto-generated\r\n";
  if ($smtpOn && function_exists('portal_smtp_send')) { $s = portal_smtp_send($to, $subject, $body, $headers, $from); if ($s !== null) return $s; }
  return @mail($to, $subject, $body, $headers, '-f ' . $from);
}
// The portal's look in an email: ivory head with the brand in a serif, a bronze rule, a forest-green button.
function cx4_email_html($brand, $title, $parts, $button = null, $foot = ''){
  $h = '<!doctype html><html><body style="margin:0;background:#f4f3ef;padding:24px 0"><center>'
     . '<table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#ffffff;border:1px solid #e6e4dd;border-radius:12px;overflow:hidden">'
     . '<tr><td style="background:#fbf9f4;border-bottom:2px solid #b08850;padding:16px 24px;font:600 24px/1.2 Georgia,\'Times New Roman\',serif;color:#1b2a22">' . cx4_h($brand) . '</td></tr>'
     . '<tr><td style="padding:22px 24px 8px;font:16px/1.6 Arial,Helvetica,sans-serif;color:#23271f">'
     . '<div style="font:600 24px/1.25 Georgia,\'Times New Roman\',serif;color:#1b2a22;margin:0 0 12px">' . cx4_h($title) . '</div>';
  foreach ($parts as $p) $h .= $p;
  if ($button) $h .= '<div style="margin:20px 0 6px"><a href="' . cx4_h($button[0]) . '" style="display:inline-block;background:#2c6437;color:#ffffff;text-decoration:none;font:600 16px/1 Arial,Helvetica,sans-serif;padding:15px 28px;border-radius:10px">' . cx4_h($button[1]) . '</a></div>';
  $h .= '</td></tr><tr><td style="padding:14px 24px 18px;font:14px/1.6 Arial,Helvetica,sans-serif;color:#6b6f64">' . ($foot !== '' ? $foot : 'Questions? Call the office at ' . CX4_OFFICE_TEL . '.') . '</td></tr>'
     . '</table></center></body></html>';
  return $h;
}
function cx4_email_p($html){ return '<p style="margin:0 0 12px">' . $html . '</p>'; }
function cx4_email_chips($signers){
  $o = '<div style="margin:4px 0 12px">';
  foreach ($signers as $s) {
    $done = !empty($s['ap']);
    $o .= '<span style="display:inline-block;margin:0 6px 6px 0;padding:4px 10px;border-radius:6px;font:600 14px/1.4 Arial,Helvetica,sans-serif;'
        . ($done ? 'background:#e8f1e8;color:#2c6437">&#10003; ' : 'background:#f7eedb;color:#7a5a25">&#9675; ') . cx4_h($s['name']) . '</span>';
  }
  return $o . '</div>';
}
function cx4_email_steps($nTicks){
  $cells = [['1', 'Read it'], ['2', $nTicks ? 'Tick ' . $nTicks . ' box' . ($nTicks === 1 ? '' : 'es') : 'Check your details'], ['3', 'Sign']];
  $o = '<table role="presentation" cellpadding="0" cellspacing="6" width="100%" style="margin:4px 0 10px"><tr>';
  foreach ($cells as $c) $o .= '<td width="33%" style="background:#fbf9f4;border:1px solid #e0d8c8;border-radius:8px;padding:8px 6px;text-align:center;font:14px/1.4 Arial,Helvetica,sans-serif;color:#23271f"><div style="font:600 18px/1.2 Arial,Helvetica,sans-serif;color:#2c6437">' . $c[0] . '</div>' . cx4_h($c[1]) . '</td>';
  return $o . '</tr></table>';
}
// At release (replaces the old one-line notice). To the client's email on the job.
function cx4_release_notify($job, $cid, $ver, $days){
  if (function_exists('ct1_contract_released')) ct1_contract_released($job, $cid, $ver);   // CT1: a text to the clients
  if (function_exists('tc1_release_notify') && ($tc1 = tc1_release_notify($job, $cid, $ver, $days)) !== null) return $tc1;   // TC1: each signer with their own email gets their own link
  $to = trim((string)($job['client_email'] ?? ''));
  if ($to === '') return false;
  $hit = cx4_find_item($job, $cid, $ver);
  if (!$hit) return false;
  $it = $job['sections'][$hit[0]]['items'][$hit[1]];
  $b = function_exists('job_brand') ? job_brand($job) : ['name' => 'Wallaby'];
  $title = cx4_title($it);
  $signers = cx4_signers($it, $job);
  $names = array_map(fn($s) => $s['name'], $signers);
  $hi = cx4_names_and(array_map('cx4_first', $names)) ?: 'there';
  $until = date('M j', strtotime('+' . max(1, (int)$days) . ' days'));
  $nTicks = function_exists('cx_ack_items') ? count(cx_ack_items($cid)) : 0;
  $url = cx4_room_url($job, $cid, $ver);
  $parts = [cx4_email_p('Hi ' . cx4_h($hi) . '. Your ' . cx4_h($title) . ' is ready on your project page. Please sign it by <b>' . cx4_h($until) . '</b>. It takes about 10 minutes.'), cx4_email_steps($nTicks)];
  if (count($signers) > 1) { $parts[] = cx4_email_p('<span style="color:#6b6f64">' . (count($signers) === 2 ? 'You both sign' : 'You each sign') . ', one after the other, on the same phone or computer:</span>'); $parts[] = cx4_email_chips($signers); }
  $html = cx4_email_html($b['name'] ?? 'Wallaby', 'Please sign your ' . $title, $parts, [$url, 'Read and sign']);
  $text = "Hi $hi.\n\nYour $title is ready on your project page. Please sign it by $until. It takes about 10 minutes: read it, " . ($nTicks ? "tick $nTicks boxes, " : '') . "then sign.\n"
        . (count($signers) > 1 ? "\nEach of you signs, one after the other, on the same phone or computer: " . cx4_names_and($names) . ".\n" : '')
        . "\nRead and sign: $url\n\nQuestions? Call the office at " . CX4_OFFICE_TEL . '.';
  return cx4_mail($to, 'Please sign your ' . $title, $html, $text, $b['name'] ?? 'Wallaby');
}
// After a signature on an agreement. Returns true when it handled the emails (so job.php sends none of its own).
function cx4_after_sign($job, $si, $ii, $b){
  $it = $job['sections'][$si]['items'][$ii] ?? null;
  if (!$it || empty($it['contract'])) return false;
  if (empty($it['approval'])){ if (function_exists('tc1_your_turn')) tc1_your_turn($job, $it); return true; }   // more owners to sign: no email to the office yet, one when it is complete (TC1: the one still to sign, on their own email, hears)
  $title = cx4_title($it);
  $signers = cx4_signers($it, $job);
  $rows = [];
  foreach ($signers as $s) $rows[$s['name']] = cx4_when($s['ap']);
  if (empty($it['signed_at'])) {
    // every owner signed, but the signed PDF could not be made: tell the office, and promise the client nothing yet
    if (function_exists('portal_notify')) {
      $txt = "Every owner has signed: $title\n\nJob: {$job['name']}\n"; foreach ($rows as $n => $w) $txt .= "$n: $w\n";
      $txt .= "\nThe signed PDF could NOT be made, so the client has not been sent a copy. The signatures are safe on the job. The job's activity log has the reason.\n\nTo try again, open the signing room (it tries each time it is opened, at most every 5 minutes, and emails the client their copy when it works): " . cx4_room_url($job, $it['contract'], (int)($it['cver'] ?? 0));
      portal_notify('Signed, but no signed PDF: ' . $title . ' - ' . $job['name'], $txt, [
        'heading' => $b['name'] ?? 'Wallaby', 'sub' => 'Every owner has signed. The signed PDF could not be made.', 'rows' => ['Job' => $job['name'], 'Document' => $title] + $rows,
        'cta' => [PORTAL_BASE_URL . '/admin.php?job=' . urlencode($job['slug']), 'Open this job in the portal'],
        'note' => 'The client has not been sent a copy yet. The signatures are safe on the job; the activity log has the reason. Opening the signing room tries again, and emails the client their copy when it works.']);
    }
    return true;
  }
  // the office: one email, fully signed
  if (function_exists('portal_notify')) {
    $txt = "Fully signed: $title\n\nJob: {$job['name']}\n"; foreach ($rows as $n => $w) $txt .= "$n: $w\n";
    portal_notify('Fully signed: ' . $title . ' - ' . $job['name'], $txt, [
      'heading' => $b['name'] ?? 'Wallaby', 'sub' => 'Every owner has signed', 'rows' => ['Job' => $job['name'], 'Document' => $title] + $rows,
      'cta' => [PORTAL_BASE_URL . '/admin.php?job=' . urlencode($job['slug']), 'Open this job in the portal'],
      'note' => 'The signed PDF, with its signature certificate, is in the job\'s Contracts folder.']);
  }
  // the client: their signed copy
  $to = trim((string)($job['client_email'] ?? ''));
  if ($to === '' && function_exists('tc1_has2') && tc1_has2($job)) $to = (string)(tc1_emails($job)[0] ?? '');   // TC1: Client 1 has no email, Client 2 still gets the copy
  if ($to !== '') {
    $url = cx4_room_url($job, $it['contract'], (int)($it['cver'] ?? 0));
    $list = '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 6px;font:15px/1.7 Arial,Helvetica,sans-serif;color:#23271f">';
    foreach ($rows as $n => $w) $list .= '<tr><td style="padding:2px 16px 2px 0;color:#2c6437">&#10003; ' . cx4_h($n) . '</td><td style="padding:2px 0;font-weight:600">' . cx4_h($w) . '</td></tr>';
    if (!empty($it['csig']['iso']) && ($t = strtotime((string)$it['csig']['iso']))) $list .= '<tr><td style="padding:2px 16px 2px 0;color:#2c6437">&#10003; ' . cx4_h($b['name'] ?? 'Wallaby') . '</td><td style="padding:2px 0;font-weight:600">' . cx4_h(date('M j, Y', $t)) . '</td></tr>';
    $list .= '</table>';
    $html = cx4_email_html($b['name'] ?? 'Wallaby', 'Your ' . $title . ' is signed', [cx4_email_p('Thank you. Every owner has signed, and your signed copy is ready on your project page.'), $list,
      cx4_email_p('<span style="color:#6b6f64">Your signed copy has a signature page at the end showing who signed and when. It stays on your project page.</span>')], [$url, 'Download your signed agreement']);
    $text = "Thank you. Every owner has signed your $title.\n\n"; foreach ($rows as $n => $w) $text .= "$n: $w\n";
    $text .= "\nDownload your signed agreement: $url\n\nQuestions? Call the office at " . CX4_OFFICE_TEL . '.';
    foreach ((function_exists('tc1_signed_to') ? tc1_signed_to($job, $it, $to) : [$to]) as $to1) cx4_mail($to1, 'Your signed ' . $title, $html, $text, $b['name'] ?? 'Wallaby');   // TC1: every client and signer
  }
  return true;
}

// Every owner signed but the signed PDF failed: try again (at most every 5 minutes), and on success send the emails.
// Only for agreements released with CX4 (they carry csig) and never one whose wording has changed since: the signed copy is
// made from the template as it is now, so an older one is left alone.
function cx4_finalise_retry(&$job, $si, $ii, $b){
  $it = $job['sections'][$si]['items'][$ii] ?? null;
  if (!$it || empty($it['approval']) || !empty($it['signed_at']) || empty($it['csig']) || !function_exists('contract_finalise_signed')) return false;
  if (function_exists('cx_item_stale') && cx_item_stale($job, $it)) return false;
  if ((int)($it['cx4_fin_try'] ?? 0) > time() - 300) return false;
  $job['sections'][$si]['items'][$ii]['cx4_fin_try'] = time();
  $fin = contract_finalise_signed($job, $si, $ii);
  if (function_exists('log_activity')) log_activity($job, 'upload', !empty($fin['ok']) ? 'Signed PDF produced on a later try: ' . cx4_title($it) : 'Signed PDF still could NOT be produced: ' . ($fin['error'] ?? 'unknown'), 'Portal');
  save_job($job);
  if (empty($fin['ok'])) return false;
  cx4_after_sign($job, $si, $ii, $b);
  return true;
}

/* ------------------------------------------------------------------ job.php: back to the room after signing */
function cx4_room_return($job, $post){
  if (empty($post['cx_room'])) return '';
  $cid = (string)($post['cx_c'] ?? ''); $ver = (int)($post['cx_v'] ?? 0);
  if ($cid === '' || !cx4_find_item($job, $cid, $ver)) return '';
  $sidx = isset($post['signer']) ? (int)$post['signer'] : -1;
  return cx4_room_url($job, $cid, $ver, ['done' => $sidx]);
}
function cx4_room_error($job, $post, $err){
  if (empty($post['cx_room']) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || (string)($post['act'] ?? '') !== 'client_approve') return;
  if (empty($job['clientkey']) || !hash_equals((string)$job['clientkey'], (string)($_REQUEST['k'] ?? ''))) return;   // only ever back to the client, on the client's own link
  if ((string)$err === '') $err = 'The page had timed out, so your signature was not sent. Please sign again.';
  $cid = (string)($post['cx_c'] ?? ''); $ver = (int)($post['cx_v'] ?? 0);
  if ($cid === '') return;
  header('Location: ' . cx4_room_url($job, $cid, $ver, ['err' => mb_substr((string)$err, 0, 240), 'as' => (int)($post['signer'] ?? -1)]));
  exit;
}

/* ------------------------------------------------------------------ the client's page: cards */
function cx4_css(){
  static $done = false; if ($done) return ''; $done = true;
  return '<style>'
    . '.cx4c{background:#f7eedb;border:1px solid #d8b878;border-radius:12px;padding:18px 20px;margin:0 0 18px;display:flex;flex-direction:column;gap:12px;color:#23271f;font-family:Jost,system-ui,sans-serif}'
    . '.cx4c.ok{background:#e8f1e8;border-color:#b9d6bd}.cx4c.plain{background:#fff;border-color:#e0d8c8}'
    . '.cx4c h2{font:600 26px/1.15 "Cormorant Garamond",Georgia,serif;color:#1b2a22;margin:0;text-wrap:balance}'
    . '.cx4c .cx4-top{display:flex;gap:14px;align-items:center}'
    . '.cx4c .cx4-ring{flex:0 0 52px;width:52px;height:52px;border-radius:999px;display:inline-flex;align-items:center;justify-content:center;position:relative;font:600 14px/1 Jost,sans-serif}'
    . '.cx4c .cx4-ring::after{content:"";position:absolute;inset:6px;border-radius:999px;background:#fff}.cx4c .cx4-ring b{position:relative;z-index:1}'
    . '.cx4c .cx4-sub{font-size:15px;color:#6b6f64}'
    . '.cx4c .cx4-chips{display:flex;gap:8px;flex-wrap:wrap}'
    . '.cx4c .cx4-chip{display:inline-flex;align-items:center;gap:6px;font-size:14px;font-weight:600;padding:4px 10px;border-radius:6px;background:#fff;color:#7a5a25;border:1px solid #e9d7ad}'
    . '.cx4c .cx4-chip.ok{background:#fff;color:#2c6437;border-color:#b9d6bd}'
    . '.cx4c .cx4-btn{align-self:flex-start;display:inline-flex;align-items:center;justify-content:center;min-height:46px;background:#2c6437;color:#fff;border-radius:12px;padding:12px 22px;font:600 16px/1 Jost,sans-serif;text-decoration:none}'
    . '.cx4c .cx4-btn:hover{background:#245430}.cx4c .cx4-btn:focus-visible{outline:2px solid #1b2a22;outline-offset:2px}'
    . '.cx4c .cx4-rows{display:grid;grid-template-columns:auto 1fr;gap:4px 16px;font-size:15px}.cx4c .cx4-rows span{color:#6b6f64}'
    . '@media (max-width:560px){.cx4c .cx4-btn{align-self:stretch}.cx4c h2{font-size:23px}}'
    . '</style>';
}
function cx4_ring($done, $total){
  $pct = $total ? round($done / $total * 100) : 0;
  return '<span class="cx4-ring" style="background:conic-gradient(#2c6437 0 ' . $pct . '%,#e9dcc0 0 100%)" aria-label="' . $done . ' of ' . $total . ' signed"><b>' . $done . '/' . $total . '</b></span>';
}
function cx4_chips($st){
  $o = '<div class="cx4-chips">';
  foreach ($st['signers'] as $s) $o .= !empty($s['ap']) ? '<span class="cx4-chip ok">&#10003; ' . cx4_h($s['name']) . ': signed ' . cx4_h(cx4_when($s['ap'], false)) . '</span>' : '<span class="cx4-chip">&#9675; ' . cx4_h($s['name']) . ': to sign</span>';
  return $o . '</div>';
}
// The card at the top of the client's home page (printed at the top of <main>; the side-menu layout puts it on Home).
function cx4_home_card($job, $b){
  $items = cx4_items($job);
  if (!$items) return;
  $html = '';
  foreach ($items as [$si, $ii, $it]) {
    $st = cx4_state($job, $it); $title = cx4_title($it);
    if ($st['superseded']) continue;   // a newer version is on its way, or already here
    $url = cx4_room_url($job, $it['contract'], (int)($it['cver'] ?? 0));
    if ($st['complete']) {
      $t = strtotime((string)($it['approval']['iso'] ?? '')) ?: 0;
      if ($t && $t < strtotime('-120 days')) continue;   // a signed agreement leaves the home page after four months; it stays in Documents
      $html .= '<div class="cx4c ok" data-cx4-signed><div class="cx4-top">' . cx4_ring($st['total'], $st['total']) . '<div><h2>Your ' . cx4_h($title) . ' is signed</h2><div class="cx4-sub">Signed by ' . cx4_h(cx4_names_and(array_map(fn($s) => $s['name'], $st['signers']))) . '</div></div></div>'
             . '<a class="cx4-btn" href="' . cx4_h($url) . '">See it and download your copy</a></div>';
    } elseif ($st['expired']) {
      $html .= '<div class="cx4c plain"><h2>' . cx4_h($title) . '</h2><div class="cx4-sub">This agreement was open for signature until ' . cx4_h($st['until']) . ' and has closed. Call the office at ' . CX4_OFFICE_TEL . ' and we will send it again.</div></div>';
    } elseif ($st['stale']) {
      $html .= '<div class="cx4c plain"><h2>' . cx4_h($title) . '</h2><div class="cx4-sub">' . cx4_h(function_exists('cx_stale_msg') ? cx_stale_msg() : 'This agreement has been updated. Call the office.') . '</div></div>';
    } else {
      $html .= '<div class="cx4c" data-cx4-wait><div class="cx4-top">' . cx4_ring($st['done'], $st['total']) . '<div><h2>Your ' . cx4_h($title) . ' is ready to sign</h2><div class="cx4-sub">'
             . ($st['until'] !== '' ? 'Open until ' . cx4_h($st['until']) . ' &middot; ' : '') . 'about 10 minutes</div></div></div>'
             . ($st['total'] > 1 ? cx4_chips($st) : '')
             . '<a class="cx4-btn" href="' . cx4_h($url) . '">' . ($st['done'] ? 'Continue in the signing room' : 'Open the signing room') . '</a></div>';
    }
  }
  if ($html !== '') echo cx4_css() . '<div class="cx4-home">' . $html . '</div>';
}
// In the Contracts folder, in place of the old inline form: the same status and a way into the room.
function cx4_room_card($job, $sec, $it){
  $st = cx4_state($job, $it); $title = cx4_title($it);
  if ($st['superseded']) { echo cx4_css() . '<div class="cx4c plain"><h2>' . cx4_h($title) . '</h2><div class="cx4-sub">A newer version replaced this one. Please sign the newest version.</div></div>'; return; }
  $url = cx4_room_url($job, $it['contract'], (int)($it['cver'] ?? 0));
  echo cx4_css() . '<div class="cx4c' . ($st['stale'] ? ' plain' : '') . '"><div class="cx4-top">' . cx4_ring($st['done'], $st['total']) . '<div><h2>' . cx4_h($title) . '</h2><div class="cx4-sub">'
     . ($st['stale'] ? cx4_h(function_exists('cx_stale_msg') ? cx_stale_msg() : '') : (($st['until'] !== '' ? 'Open for signature until ' . cx4_h($st['until']) . '. ' : '') . 'You read and sign it in the signing room.')) . '</div></div></div>'
     . (!$st['stale'] && $st['total'] > 1 ? cx4_chips($st) : '')
     . (!$st['stale'] ? '<a class="cx4-btn" href="' . cx4_h($url) . '">' . ($st['done'] ? 'Continue in the signing room' : 'Open the signing room') . '</a>' : '') . '</div>';
}

} // function_exists guard
