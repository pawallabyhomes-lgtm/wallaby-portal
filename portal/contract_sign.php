<?php
/* contract_sign.php - v2.3 (2026-09-18)
   Contracts are READ AND SIGNED ON THE CLIENT'S PAGE, not downloaded first.

   What lives here (nothing else in the portal is rewritten for this):
     contract_font_fix()            - heals the PDF engine's font index when it points at a
                                      folder that does not exist on this server. The 18 Sep
                                      blank PDF was exactly that: installed-fonts.json still
                                      named /tmp/ct/fontdir from the machine it was built on,
                                      so Carlito was never embedded and every viewer showed
                                      symbols. Called before every PDF is written.
     contract_item_vals($job,$it)   - the exact merge values a released contract was built from
     contract_inline_html($job,$it) - the contract as a page fragment for the client's job page
     contract_signed_pdf_write()    - the contract + a signature certificate page -> PDF, written
                                      only once every titleholder has signed
     contract_withdraw(&$job,$id)   - takes an unsigned contract back off the client page

   Self-contained: requires contract_lib.php (the wording) and the same Dompdf that
   contract_pdf.php uses, with the same options. */

if (!defined('CONTRACT_HOME')) define('CONTRACT_HOME', '/home/wallabyh/wallaby-contracts');
require_once __DIR__ . '/contract_lib.php';

/* ---------------------------------------------------------------- fonts */
function contract_font_fix(){
  $dir = CONTRACT_HOME . '/fonts';
  $idx = $dir . '/installed-fonts.json';
  if (!is_file($idx) || !is_writable($idx)) return false;
  $fam = json_decode((string)file_get_contents($idx), true);
  if (!is_array($fam)) return false;
  $changed = false;
  foreach ($fam as $family => $styles) {
    if (!is_array($styles)) continue;
    foreach ($styles as $style => $path) {
      $path = (string)$path;
      $ok = is_file($path . '.ttf') || is_file($path . '.ufm');
      if ($ok) continue;
      $local = $dir . '/' . basename($path);
      if (is_file($local . '.ttf') || is_file($local . '.ufm')) { $fam[$family][$style] = $local; $changed = true; }
    }
  }
  if ($changed) @file_put_contents($idx, json_encode($fam, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
  return $changed;
}

/* ---------------------------------------------------------------- values */
/* The values a released item was generated from: the version record carries a snapshot
   from v2.3 on; older versions fall back to the contract's current saved values. */
function contract_item_vals($job, $it){
  $id  = (string)($it['contract'] ?? '');
  $ver = (int)($it['cver'] ?? 0);
  if ($id === '') return null;
  foreach (($job['contracts'][$id]['versions'] ?? []) as $v) {
    if ((int)($v['v'] ?? 0) === $ver && !empty($v['vals']) && is_array($v['vals'])) return $v['vals'];
  }
  $vals = $job['contracts'][$id]['vals'] ?? null;
  if (!is_array($vals)) return null;
  if (function_exists('contract_exhibits_resolve')) $vals = contract_exhibits_resolve($job, $vals);
  if (empty($vals['PROPOSAL']) && function_exists('contract_proposal_rows')) $vals['PROPOSAL'] = json_encode(contract_proposal_rows($job));
  return $vals;
}

/* ---------------------------------------------------------------- inline page */
/* Returns ['ok'=>true,'css'=>..,'body'=>..,'title'=>..] - the document's own stylesheet and
   the inside of its .cx-doc box, ready to drop into the client's job page. */
function contract_inline_html($job, $it){
  $id = (string)($it['contract'] ?? '');
  $vals = contract_item_vals($job, $it);
  if ($id === '' || !$vals) return ['ok' => false, 'error' => 'The contract values for this document are missing.'];
  if (function_exists('cx_ack_vals')) $vals = cx_ack_vals($vals, $it);   // CX3: initials of whoever has signed so far
  if (function_exists('cx4_sig_vals')) $vals = cx4_sig_vals($vals, $job, $it);   // CX4: names, signatures and dates in the signature blocks
  $r = contract_render($id, $vals, 'final');
  if (empty($r['ok'])) return ['ok' => false, 'error' => $r['error'] ?? 'Could not render the contract.'];
  $html = $r['html'];
  $css  = preg_match('#<style>(.*?)</style>#s', $html, $m) ? $m[1] : '';
  $body = preg_match('#<div class="cx-doc">(.*)</div></body>#s', $html, $m) ? $m[1] : '';
  // the running head and footer are page furniture, not reading matter
  $body = preg_replace('#<div class="cx-run">.*?</div>#s', '', $body, 1);
  $body = preg_replace('#<div class="cx-foot">.*?</div>\s*$#s', '', $body, 1);
  // scope the sheet so it cannot restyle the job page around it
  $css = preg_replace('/(^|\})\s*body\s*\{[^}]*\}/s', '$1', $css);
  $css = preg_replace('/(^|\})\s*\*\s*\{[^}]*\}/s', '$1', $css);
  $css = preg_replace('/(^|\})\s*:root\s*\{/s', '$1 .cx-wrap{', $css);
  $css = preg_replace('/@media print\{[^{}]*(\{[^{}]*\}[^{}]*)*\}/s', '', $css);
  $css = preg_replace('/(^|[\s,}])\.cx-/', '$1.cx-wrap .cx-', $css);
  return ['ok' => true, 'css' => $css, 'body' => $body, 'title' => $r['title'] ?? ($it['label'] ?? 'Contract')];
}

/* ---------------------------------------------------------------- signed PDF */
function contract_sig_datauri($path){
  if (!is_file($path)) return '';
  $b = @file_get_contents($path);
  if ($b === false || substr($b, 0, 8) !== "\x89PNG\r\n\x1a\n") return '';
  return 'data:image/png;base64,' . base64_encode($b);
}

/* The certificate page: who signed, when to the second, from where, and the fingerprint of
   the exact document they saw. $approvals = the item's approvals (multi) or [approval]. */
function contract_certificate_html($job, $it, $approvals, $filesDir){
  $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
  $rows = '';
  if (function_exists('cx4_cert_contractor')) $rows .= cx4_cert_contractor($job, $it);   // CX4: the contractor's signature, applied when sent
  $n = 0;
  foreach ($approvals as $a) {
    $n++;
    $img = contract_sig_datauri($filesDir . '/' . ($a['sig'] ?? ''));
    $rows .= '<table class="cx-t cx-cert"><colgroup><col style="width:28%"><col style="width:72%"></colgroup>'
      . '<tr><td class="cx-shade cx-b">Signer ' . $n . '</td><td class="cx-b">' . $e($a['signer'] ?? $a['name'] ?? '') . '</td></tr>'
      . '<tr><td class="cx-shade">Typed name</td><td>' . $e($a['name'] ?? '') . '</td></tr>'
      . '<tr><td class="cx-shade">Signed</td><td>' . $e($a['date'] ?? '') . ($a['iso'] ?? '' ? ' &nbsp;(' . $e($a['iso']) . ')' : '') . '</td></tr>'
      . '<tr><td class="cx-shade">Signed in as</td><td>' . $e(trim(($a['uname'] ?? '') . ' ' . ($a['email'] ?? '' ? '<' . $a['email'] . '>' : ''))) . '</td></tr>'
      . (function_exists('si_cert_row') ? si_cert_row($a) : '')   // SIGNIN: the 6-digit code, emailed and typed in
      . '<tr><td class="cx-shade">From</td><td>' . $e($a['ip'] ?? '') . '</td></tr>'
      . '<tr><td class="cx-shade">Document fingerprint</td><td style="font-size:8pt">' . $e($a['doc'] ?? ($it['sha256'] ?? '')) . '</td></tr>'
      . (function_exists('cx_ack_cert_row') ? cx_ack_cert_row($it, $a) : '')   // CX3: what the signer ticked, and when
      . '<tr><td class="cx-shade">Signature</td><td>' . ($img ? '<img src="' . $img . '" style="height:52pt">' : '<i>no image on file</i>') . '</td></tr>'
      . '</table>';
  }
  if (isset($it['label'])) $it['label'] = preg_replace('/,\s+please read and sign$/u', '', (string)$it['label']);   // CX3: the certificate names the agreement, whichever way the label was written
  $when = date('j F Y, g:i A T');
  return '<div class="cx-exhibit">Signature certificate</div>'
    . '<p class="cx-p">This page records the electronic signatures collected on <b>' . $e(preg_replace('/\s+[—-]+\s+please read and sign$/u', '', (string)($it['label'] ?? 'this document'))) . '</b> for the project <b>' . $e($job['name'] ?? '') . '</b> through the FWF Construction LLC client portal. Each signer was signed in to the portal, typed their name and drew their signature on the document shown on their page. The document fingerprint is the SHA-256 of the file they saw.</p>'
    . $rows
    . '<p class="cx-p" style="font-size:8.5pt;color:#6B6F64">Certificate produced ' . $e($when) . '.</p>';
}

/* Builds the signed PDF to $path. Returns ['ok'=>true,'pages'=>n,'bytes'=>n,'sha256'=>..] or ['ok'=>false,'error'=>..]. */
function contract_signed_pdf_write($job, $it, $path){
  if (!is_file(CONTRACT_HOME . '/vendor/autoload.php')) return ['ok' => false, 'error' => 'The PDF library is not installed on the server.'];
  $id = (string)($it['contract'] ?? '');
  $vals = contract_item_vals($job, $it);
  if ($id === '' || !$vals) return ['ok' => false, 'error' => 'The contract values for this document are missing.'];
  if (function_exists('cx_ack_vals')) $vals = cx_ack_vals($vals, $it);   // CX3: initials in the signed copy
  if (function_exists('cx4_sig_vals')) $vals = cx4_sig_vals($vals, $job, $it);   // CX4: signatures and dates in the signed copy
  $r = contract_render($id, $vals, 'pdf');
  if (empty($r['ok'])) return ['ok' => false, 'error' => $r['error'] ?? 'Could not render the contract.'];

  $filesDir = defined('DATA_DIR') ? DATA_DIR . '/' . $job['slug'] . '/files' : dirname($path);
  $approvals = (!empty($it['approvals']) && is_array($it['approvals'])) ? $it['approvals'] : (!empty($it['approval']) ? [$it['approval']] : []);
  $cert = contract_certificate_html($job, $it, $approvals, $filesDir);
  $html = str_replace('</div></body>', $cert . '</div></body>', $r['html']);

  contract_font_fix();
  require_once CONTRACT_HOME . '/vendor/autoload.php';
  $o = new \Dompdf\Options();
  $o->set('fontDir',   CONTRACT_HOME . '/fonts');
  $o->set('fontCache', CONTRACT_HOME . '/fonts');
  $o->set('tempDir',   sys_get_temp_dir());
  $o->set('chroot',    [CONTRACT_HOME]);
  $o->set('isRemoteEnabled', false);
  $o->set('isPhpEnabled', false);
  $o->set('isHtml5ParserEnabled', true);
  $o->set('defaultFont', 'carlito');
  $o->set('defaultPaperSize', 'letter');
  try {   // CX4: if the PDF engine stops, say so; the signatures are still saved
  $dompdf = new \Dompdf\Dompdf($o);
  $dompdf->loadHtml($html, 'UTF-8');
  $dompdf->setPaper('letter', 'portrait');
  if (function_exists('cx5_pdf_watch')) cx5_pdf_watch($dompdf);   // CX5: note the page the signature certificate starts on
  $dompdf->render();
  if (function_exists('contract_pdf_furniture')) {
    $doc = contract_load($id);
    $head = contract_apply($doc['running_head'] ?? '', $vals);
    $foot = contract_apply($doc['footer'] ?? '', $vals) . '  •  SIGNED COPY';
    contract_pdf_furniture($dompdf, $head, $foot);
  }
  $bytes = $dompdf->output();
  } catch (\Throwable $cx4E) { return ['ok' => false, 'error' => 'The PDF engine stopped: ' . mb_substr($cx4E->getMessage(), 0, 200)]; }   // CX4
  if (strlen($bytes) < 1000 || substr($bytes, 0, 4) !== '%PDF') return ['ok' => false, 'error' => 'The PDF engine returned nothing usable.'];
  $tmp = $path . '.part';
  if (@file_put_contents($tmp, $bytes) === false) return ['ok' => false, 'error' => 'Could not write the signed PDF.'];
  if (!@rename($tmp, $path)) { @unlink($tmp); return ['ok' => false, 'error' => 'Could not place the signed PDF.']; }
  @chmod($path, 0644);
  return ['ok' => true, 'pages' => $dompdf->getCanvas()->get_page_count(), 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
}

/* Called from job.php the moment the last signature lands. Swaps the item's file for the signed
   copy (keeping the unsigned one on record) so the client's download is the signed document. */
function contract_finalise_signed(&$job, $si, $ii){
  $it = $job['sections'][$si]['items'][$ii] ?? null;
  if (!$it || empty($it['contract']) || empty($it['approval'])) return ['ok' => false, 'error' => 'Nothing to finalise.'];
  $dir = DATA_DIR . '/' . $job['slug'] . '/files';
  $base = preg_replace('/\.pdf$/i', '', (string)$it['file']);
  $out = $base . '-SIGNED.pdf';
  $r = contract_signed_pdf_write($job, $it, $dir . '/' . $out);
  if (empty($r['ok'])) return $r;
  $job['sections'][$si]['items'][$ii]['unsigned_file'] = $it['file'];
  $job['sections'][$si]['items'][$ii]['file']   = $out;
  $job['sections'][$si]['items'][$ii]['size']   = (int)$r['bytes'];
  $job['sections'][$si]['items'][$ii]['label']  = preg_replace('/\s+[—-]+\s+please read and sign$/u', '', (string)$it['label']) . ' — signed';
  $job['sections'][$si]['items'][$ii]['label'] = preg_replace('/(\s+[\x{2014}-]+\s+|,\s+)please read and sign$/u', '', (string)$it['label']) . ', signed';   // CX3: "Pool Installation Agreement, signed", no long dash
  $job['sections'][$si]['items'][$ii]['signed_sha256'] = $r['sha256'];
  $job['sections'][$si]['items'][$ii]['signed_at'] = date('c');
  if (function_exists('cx5_pdf_cert_page') && cx5_pdf_cert_page() > 1) $job['sections'][$si]['items'][$ii]['cx5_cert'] = cx5_pdf_cert_page();   // CX5: the one download moves the certificate to the end
  $id = (string)$it['contract'];
  if (isset($job['contracts'][$id]['released'])) {
    $job['contracts'][$id]['released']['signed_file'] = $out;
    $job['contracts'][$id]['released']['signed_at'] = date('c');
  }
  return $r;
}

/* ---------------------------------------------------------------- withdraw */
function contract_withdraw(&$job, $id){
  $rel = $job['contracts'][$id]['released'] ?? null;
  if (!$rel) return 'Nothing is on the client page for this contract.';
  $file = (string)($rel['file'] ?? '');
  foreach ($job['sections'] as $si => $sec) {
    foreach (($sec['items'] ?? []) as $ii => $it) {
      if (($it['file'] ?? '') !== $file && ($it['unsigned_file'] ?? '') !== $file) continue;
      if (!empty($it['approval'])) return 'That contract has already been signed. A signed contract is not withdrawn; issue a new version instead.';
      $dir = sec_files_dir($job['slug'], $sec);
      if (function_exists('portal_trash')) portal_trash($dir . '/' . $it['file']); else @unlink($dir . '/' . $it['file']);
      array_splice($job['sections'][$si]['items'], $ii, 1);
      unset($job['contracts'][$id]['released']);
      $who = function_exists('portal_actor_name') ? portal_actor_name() : 'Owner';
      $def = contract_get($id);
      log_activity($job, 'send', ($def['title'] ?? 'Contract') . ' v' . (int)($rel['v'] ?? 0) . ' withdrawn from the client page before signature', $who);
      save_job($job);
      return ($def['title'] ?? 'Contract') . ' taken off the client page. The generated version is still here; release it again or generate a new one.';
    }
  }
  unset($job['contracts'][$id]['released']);
  save_job($job);
  return 'The released file was already gone; the record has been cleared.';
}
