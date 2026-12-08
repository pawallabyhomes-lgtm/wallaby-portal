<?php
/* ==========================================================================
   contract_ui.php  -  v2, 2026-09-07
   --------------------------------------------------------------------------
   The Contracts tab on a job. Self-contained: admin.php includes this file
   and calls contract_ui_handle() for POSTs and contract_ui_render() for the
   screen. Nothing else in admin.php changes.

   v2: the contract is built FROM the signed quote. Price, scope, email and the
   proposal line items are pulled in; a build contract refuses to generate
   until the quote is signed (override available); a contract built from a
   quote that has since changed is flagged. Draw schedule is editable per job
   with presets and a paid-in-full mode. Every titleholder is a signer.
   Documents on the job can be attached as exhibits, fingerprinted. Roofing
   contracts pull the measurement and the property check.
   ========================================================================== */

require_once __DIR__ . '/contract_lib.php';
require_once __DIR__ . '/contract_pdf.php';
if (is_file(__DIR__ . '/contract_sign.php')) require_once __DIR__ . '/contract_sign.php';   // v2.3: on-page signing, signed PDF, withdraw, font self-heal
if (is_file(__DIR__ . '/contract_extras.php')) require_once __DIR__ . '/contract_extras.php';   // v3.7: lines added after the quote was signed

/* ------------------------------------------------------------------ helpers */

function contract_job_state($job, $id){
  $c = $job['contracts'][$id] ?? [];
  return [
    'vals'     => is_array($c['vals'] ?? null) ? $c['vals'] : [],
    'versions' => is_array($c['versions'] ?? null) ? $c['versions'] : [],
    'released' => $c['released'] ?? null,
    'signed'   => contract_signed_state($job, $c['released']['file'] ?? ''),
  ];
}

// What the client has done with the released file: null (nothing out), or
// ['done'=>bool, 'names'=>[...], 'left'=>n, 'date'=>..., 'expired'=>bool].
function contract_signed_state($job, $file){
  if ($file === '') return null;
  foreach (($job['sections'] ?? []) as $sec) foreach (($sec['items'] ?? []) as $it) {
    if (($it['file'] ?? '') !== $file) continue;
    $names = []; foreach (($it['approvals'] ?? []) as $ar) if (!empty($ar['name'])) $names[] = $ar['name'];
    if (!$names && !empty($it['approval']['name'])) $names[] = $it['approval']['name'];
    $n = !empty($it['signers']) ? count($it['signers']) : 1;
    $done = !empty($it['approval']);
    return ['done'=>$done, 'names'=>$names, 'left'=>$done ? 0 : max(0, $n - count($names)), 'date'=>(string)($it['approval']['date'] ?? ''),
            'expired'=>!$done && !empty($it['open_until']) && (strtotime((string)$it['open_until'] . ' 23:59:59') ?: PHP_INT_MAX) < time()];   // NX1: was (int)"2026-10-29" = 2026, so every open agreement read as closed
  }
  return null;
}

function contract_section_index(&$job, $internal){
  $name = $internal ? 'Contracts (internal)' : 'Contracts';
  $vis  = $internal ? 'owner' : 'client';
  foreach (($job['sections'] ?? []) as $i => $s){
    if (($s['name'] ?? '') === $name && ($s['vis'] ?? 'all') === $vis) return $i;
  }
  $job['sections'][] = ['id' => bin2hex(random_bytes(4)), 'name' => $name, 'items' => [], 'vis' => $vis, 'shown' => 'show'];
  return count($job['sections']) - 1;
}

function contract_brand_key($job){
  $k = (string)($job['brand'] ?? 'homes');
  return $k;
}

/* What the quote can tell us. */
function contract_quote_facts($job){
  $q = $job['quote'] ?? null;
  if (!is_array($q)) return ['status' => 'none'];
  $a = $q['approval'] ?? null;
  $f = ['status' => (string)($q['status'] ?? 'draft'), 'model' => (string)($q['model_label'] ?? ''), 'signed' => false];
  if (($q['status'] ?? '') === 'approved' && $a) {
    $f['signed'] = true; $f['total'] = (float)($a['total'] ?? 0); $f['name'] = (string)($a['name'] ?? ''); $f['date'] = (string)($a['date'] ?? '');
    $picked = [];
    foreach (($q['items'] ?? []) as $it) if (!empty($it['pre']) || in_array($it['id'] ?? '', $a['ids'] ?? [], true)) $picked[] = (string)$it['label'];
    $f['picked'] = $picked;
    $f['fp'] = contract_quote_fingerprint($job);
  }
  return $f;
}

function contract_prefill($job, $id, $saved){
  $def = contract_get($id);
  $qf  = contract_quote_facts($job);
  $out = [
    'DATE'             => date('j F Y'),
    'OWNER_LEGAL_NAME' => '',
    'OWNER_SURNAME'    => '',
    'PROPERTY_ADDRESS' => (string)((trim((string)($job['client_address'] ?? '')) !== '' ? $job['client_address'] : (trim((string)($job['address'] ?? '')) !== '' ? $job['address'] : ''))),   // v2.1: the job stores it as client_address; never fall back to the job title
    'PROJECT_DESCRIPTION' => '',
    'FEE'              => '',
    'RECITALS'         => '',
    'OWNER_EMAIL'      => (string)($job['client_email'] ?? ''),
    'PROJECT_TYPE'     => '',
    'START_DATE'       => '',
    'COMPLETION_DATE'  => '',
    'PRIOR_FEE_CREDIT' => '0',
    'SOLD_BY'          => (string)($job['sold_by'] ?? ''),
    'PAY_MODE'         => 'draws',
  ];
  foreach (contract_draw_defaults($id) as $k => $v) $out[$k] = $v . '%';
  if (!empty($qf['signed'])) {
    $out['FEE'] = contract_money($qf['total']);
    $desc = $qf['model'];
    if (!empty($qf['picked'])) $desc .= ($desc !== '' ? ', with ' : '') . implode(', ', array_slice($qf['picked'], 0, 6));
    $out['PROJECT_DESCRIPTION'] = $desc;
  }
  // roofing: brand constants and the measurement sheet
  if (($def['id'] ?? '') === 'roof_replace') {
    $out['ROOF_BRAND'] = defined('ROOF_BRAND') ? ROOF_BRAND : (PORTAL_BRANDS['roof']['name'] ?? 'Wallaby Roofing');
    $out['ROOF_EMAIL'] = defined('ROOF_EMAIL') ? ROOF_EMAIL : 'info@wallabyhomes.com';
    $out['ROOF_PHONE'] = defined('ROOF_PHONE') ? ROOF_PHONE : '629-231-1117';
    $rf = $job['roof'] ?? [];
    if (!empty($rf['sheet']['squares'])) $out['SQUARES'] = (string)$rf['sheet']['squares'];
    $out['SQ_RATE'] = (string)($rf['sq_rate'] ?? (defined('ROOF_SQ_RATE') ? ROOF_SQ_RATE : '300'));
    $out['DECK_SHEET_RATE'] = (string)($rf['deck_rate'] ?? (defined('ROOF_DECK_RATE') ? ROOF_DECK_RATE : '95'));
    $out['WARRANTY_YEARS'] = (string)($rf['warranty_years'] ?? '10');
    if (!empty($rf['sold_by'])) $out['SOLD_BY'] = (string)$rf['sold_by'];
    // the project line reads "Better · Architectural, limited lifetime in Weathered Wood, 15 squares, with Ridge vent"
    if (!empty($qf['signed'])) {
      $tierLabel = ''; $addons = [];
      foreach (($job['quote']['items'] ?? []) as $it) {
        if (!in_array($it['id'], $job['quote']['approval']['ids'] ?? [], true)) continue;
        if (!empty($it['tier'])) $tierLabel = (string)$it['label']; else $addons[] = (string)$it['label'];
      }
      $line = $tierLabel !== '' ? $tierLabel : 'Roof replacement';
      if (!empty($rf['colour'])) $line .= ' in ' . $rf['colour'];
      if (!empty($rf['sheet']['squares'])) $line .= ', ' . $rf['sheet']['squares'] . ' squares';
      if ($addons) $line .= ', with ' . implode(', ', array_slice($addons, 0, 6));
      $out['PROJECT_DESCRIPTION'] = $line;
    }
  }
  // a saved draw schedule, else the template's own rows
  if (empty($saved['DRAW_ROWS'])) $out['DRAW_ROWS'] = json_encode(contract_draw_rows_default($id));
  if (empty($saved['SIGNERS'])) {
    $s = [];
    if (!empty($job['client'])) $s[] = ['name' => '', 'email' => (string)($job['client_email'] ?? ''), 'hint' => (string)$job['client']];
    if (function_exists('tc1_signers_default')) $s = tc1_signers_default($job, $s);   // TC1: Client 2 on the signer list
    $out['SIGNERS'] = json_encode($s);
  }
  foreach ($saved as $k => $v) if ($v !== '' && $v !== null) $out[$k] = $v;
  if (function_exists('ce_fee_apply')) $out = ce_fee_apply($job, $out);   // v3.7: price = signed quote + lines added after it
  if (function_exists('cx_ensure')) $out = cx_ensure($job, $id, $out);   // CX1: the exhibits, the defaults until saved
  return $out;
}

function contract_collect_post($id){
  $doc = contract_load($id);
  $out = [];
  foreach (contract_scan_fields($doc) as $f) $out[$f] = isset($_POST['f_' . $f]) ? (string)$_POST['f_' . $f] : '';
  foreach (contract_meta_fields() as $f) if (isset($_POST['f_' . $f])) $out[$f] = (string)$_POST['f_' . $f];
  $out['NO_QUOTE'] = !empty($_POST['f_NO_QUOTE']) ? '1' : '';
  $out['LEGAL_OK'] = !empty($_POST['f_LEGAL_OK']) ? '1' : '';   // v2.2: owner confirmed the signer name is the legal name
  if (function_exists('ce_collect')) ce_collect($out);   // v3.7: read the added lines off the form
  if (function_exists('cx_collect')) cx_collect($out, $id);   // CX1: the exhibits and reference files off step 5
  // signers -> legal name + surname, derived so the two can never disagree
  $signers = json_decode((string)($out['SIGNERS'] ?? '[]'), true);
  if (is_array($signers)) {
    $names = []; $surs = [];
    foreach ($signers as $s) { $n = trim((string)($s['name'] ?? '')); if ($n === '') continue; $names[] = $n; $p = preg_split('/\s+/', $n); $surs[] = end($p); }
    if ($names) { $out['OWNER_LEGAL_NAME'] = implode(' and ', $names); $out['OWNER_SURNAME'] = implode(' / ', array_unique($surs)); }
  }
  // draw rows -> renumber fields in order
  $rows = json_decode((string)($out['DRAW_ROWS'] ?? '[]'), true);
  if (is_array($rows)) {
    $clean = []; $n = 0;
    foreach ($rows as $r) { $n++; $clean[] = ['field' => 'DRAW' . $n . '_PCT', 'trigger' => trim((string)($r['trigger'] ?? '')), 'what' => trim((string)($r['what'] ?? ''))]; $out['DRAW' . $n . '_PCT'] = (string)($r['pct'] ?? ($out['DRAW' . $n . '_PCT'] ?? '')); }
    $out['DRAW_ROWS'] = json_encode($clean);
    for ($i = $n + 1; $i <= 10; $i++) unset($out['DRAW' . $i . '_PCT']);
  }
  return $out;
}

/* The files on this job that may be attached as exhibits: anything not in an
   internal-only section. Returns rows the picker and the renderer both use. */
function contract_attachable($job){
  $out = [];
  foreach (($job['sections'] ?? []) as $sec) {
    if (($sec['vis'] ?? 'all') === 'owner') continue;
    if (function_exists('sec_is_internal') && sec_is_internal($sec)) continue;
    foreach (($sec['items'] ?? []) as $it) {
      if (!empty($it['contract'])) continue;   // never attach a contract to itself
      $out[] = ['sec' => $sec['id'], 'secname' => $sec['name'], 'file' => $it['file'], 'label' => $it['label'] ?: $it['file'], 'rev' => (string)($it['rev'] ?? ''), 'date' => (string)($it['date'] ?? ''), 'type' => (string)($it['type'] ?? ''), 'sha256' => (string)($it['sha256'] ?? '')];
    }
  }
  return $out;
}

/* Fingerprint every attached document at generation time, so what the client
   signs against is the file as it was that day. */
/* v3.9: the folders a document can be filed under on the Contracts form, in the job's own order:
   every folder the client can see (internal and owner-only folders are never attached). The Type
   column on Attached Documents is the folder the document lives in, unless another one is picked. */
function contract_exhibit_folders($job){
  $out = [];
  foreach (($job['sections'] ?? []) as $sec) {
    if (($sec['vis'] ?? 'all') === 'owner') continue;
    if (function_exists('sec_is_internal') && sec_is_internal($sec)) continue;
    $n = trim((string)($sec['name'] ?? ''));
    if ($n !== '' && !in_array($n, $out, true)) $out[] = $n;
  }
  return $out;
}

function contract_exhibits_resolve($job, $vals){
  if (function_exists('cx_resolve') && function_exists('cx_record') && cx_record($vals)) return cx_resolve($job, $vals);   // CX1
  $list = contract_json_val($vals, 'EXHIBITS');
  if (!$list) return $vals;
  $all = [];
  foreach (contract_attachable($job) as $a) $all[$a['sec'] . '|' . $a['file']] = $a;
  $out = [];
  foreach ($list as $e) {
    $k = ($e['sec'] ?? '') . '|' . ($e['file'] ?? '');
    $a = $all[$k] ?? null;
    if (!$a) continue;
    $a['type'] = (string)($e['type'] ?? '');
    if (!in_array($a['type'], contract_exhibit_folders($job), true)) $a['type'] = (string)$a['secname'];   // v3.9: an old fixed label becomes the document's own folder
    if ($a['sha256'] === '' && function_exists('sec_files_dir')) {
      foreach ($job['sections'] as $sec) if ($sec['id'] === $a['sec']) { $p = sec_files_dir($job['slug'], $sec) . '/' . $a['file']; if (is_file($p)) $a['sha256'] = hash_file('sha256', $p); }
    }
    $out[] = $a;
  }
  $vals['EXHIBITS'] = json_encode($out);
  return $vals;
}

/* ------------------------------------------------------------------ actions */
function contract_ui_handle(&$job, $act){
  if (strpos($act, 'c_') !== 0) return '';
  $id = (string)($_POST['cid'] ?? '');
  if ($act === 'c_preset_save') return contract_ui_preset_save($job);
  if (!contract_get($id)) return 'Unknown contract.';
  $who = function_exists('portal_actor_name') ? portal_actor_name() : 'Owner';

  if ($act === 'c_save'){
    $job['contracts'][$id]['vals'] = contract_normalise($id, contract_collect_post($id));
    if (function_exists('ce_fee_apply')) $job['contracts'][$id]['vals'] = ce_fee_apply($job, $job['contracts'][$id]['vals']);   // v3.7
    save_job($job);
    return 'Saved. Nothing generated yet.';
  }

  if ($act === 'c_generate'){
    $vals = contract_normalise($id, contract_collect_post($id));
    $vals = contract_exhibits_resolve($job, $vals);
    $vals['PROPOSAL'] = json_encode(contract_proposal_rows($job));
    $vals['QUOTE_FP'] = contract_quote_fingerprint($job);
    if (function_exists('ce_fee_apply')) { $vals = ce_fee_apply($job, $vals); $vals = ce_proposal_apply($job, $vals); }   // v3.7: price and Exhibit C carry the added lines
    $job['contracts'][$id]['vals'] = $vals;

    $errs = contract_validate($id, $vals, $job);
    if ($errs){ save_job($job); return 'Not generated. ' . implode(' ', $errs); }
    if (!contract_pdf_ready()) { save_job($job); return 'Not generated. The PDF library is not installed on the server.'; }
    if (function_exists('cx_freeze') && cx_record($vals) && ($cxErr = cx_freeze($job, $id, $vals)) !== '') { save_job($job); return 'Not generated. ' . $cxErr; }   // CX1: fingerprint every exhibit and keep a frozen copy

    $si   = contract_section_index($job, true);
    $sec  = $job['sections'][$si];
    $dir  = sec_files_dir($job['slug'], $sec);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    if (!is_dir($dir)){ save_job($job); return 'Not generated. Could not open the private folder for this job.'; }

    $st  = contract_job_state($job, $id);
    $ver = count($st['versions']) + 1;
    $file = 'contract-' . $id . '-v' . $ver . '-' . bin2hex(random_bytes(3)) . '.pdf';
    if (function_exists('contract_font_fix')) contract_font_fix();   // v2.3: never write a PDF with a dead font path again
    $r = contract_pdf_write($id, $vals, $dir . '/' . $file);
    if (empty($r['ok'])){ save_job($job); return 'Not generated. ' . $r['error']; }

    $sha = hash_file('sha256', $dir . '/' . $file);
    $job['sections'][$si]['items'][] = [
      'file' => $file, 'label' => $r['title'] . ' — v' . $ver, 'date' => date('M j, Y'), 'size' => (int)$r['bytes'], 'type' => 'pdf',
      'by' => $who, 'contract' => $id, 'cver' => $ver, 'sha256' => $sha,
    ];
    $job['contracts'][$id]['versions'][] = [
      'v' => $ver, 'file' => $file, 'pages' => (int)$r['pages'], 'bytes' => (int)$r['bytes'], 'ts' => time(), 'by' => $who, 'sha256' => $sha,
      'sec' => $job['sections'][$si]['id'], 'quote_fp' => $vals['QUOTE_FP'], 'pay_mode' => $vals['PAY_MODE'] ?? 'draws',
      'vals' => $vals,   // v2.3: the exact values this version was built from, so the client page shows this version's text
    ];
    log_activity($job, 'upload', $r['title'] . ' v' . $ver . ' generated (not sent to the client)', $who);
    save_job($job);
    return $r['title'] . ' v' . $ver . ' generated, ' . $r['pages'] . ' pages. Only you can see it.';
  }

  if ($act === 'c_withdraw'){
    if (function_exists('user_can') && !user_can('publish_quote')) return 'Not withdrawn. ' . (function_exists('cap_reason') ? cap_reason('publish_quote') : 'Only the owner can do that.');
    return function_exists('contract_withdraw') ? contract_withdraw($job, $id) : 'Withdraw is not installed.';
  }

  if ($act === 'c_release'){
    // Releasing a contract for signature is the same call as publishing a quote: the owner's.
    if (function_exists('user_can') && !user_can('publish_quote')) return 'Not released. ' . (function_exists('cap_reason') ? cap_reason('publish_quote') : 'Only the owner can release a contract.');
    $ver = (int)($_POST['v'] ?? 0);
    $st  = contract_job_state($job, $id);
    $rec = null; foreach ($st['versions'] as $x) if ((int)$x['v'] === $ver) $rec = $x;
    if (!$rec) return 'That version does not exist.';
    if (function_exists('cx_release_check') && ($cxRel = cx_release_check($id, $rec)) !== '') return $cxRel;   // CX3: never release a version made from older wording
    if (($rec['quote_fp'] ?? '') !== contract_quote_fingerprint($job) && ($st['vals']['NO_QUOTE'] ?? '') !== '1') return 'Not released. The quote has changed since this version was generated. Generate a new version first.';

    $isrc = contract_section_index($job, true);
    $src  = sec_files_dir($job['slug'], $job['sections'][$isrc]) . '/' . $rec['file'];
    if (!is_file($src)) return 'The generated file is missing. Generate it again.';
    $idst = contract_section_index($job, false);
    $dst  = sec_files_dir($job['slug'], $job['sections'][$idst]);
    if (!is_dir($dst)) @mkdir($dst, 0755, true);
    $out  = stored_filename($dst, 'Contract-' . $id . '-v' . $ver . '.pdf');
    if (!@copy($src, $dst . '/' . $out)) return 'Could not put the contract on the client page. Nothing was changed.';
    @chmod($dst . '/' . $out, 0644);

    $def = contract_get($id);
    $signers = [];
    foreach (contract_json_val($st['vals'], 'SIGNERS') as $s) if (trim((string)($s['name'] ?? '')) !== '') $signers[] = ['name' => trim($s['name']), 'email' => trim((string)($s['email'] ?? ''))];
    $days = max(1, (int)($_POST['open_days'] ?? 14));
    $job['sections'][$idst]['items'][] = [
      'file' => $out, 'label' => $def['title'] . ' — please read and sign', 'date' => date('M j, Y'), 'size' => (int)$rec['bytes'], 'type' => 'pdf',
      'by' => $who, 'contract' => $id, 'cver' => $ver, 'sha256' => $rec['sha256'],
      'sig_req' => true, 'signers' => $signers, 'approvals' => [], 'open_until' => date('Y-m-d', strtotime("+$days days")),
      'sig_note' => (string)($_POST['sig_note'] ?? 'Please read this in full, then type your name and sign at the bottom.'),
    ];
    $job['sections'][$idst]['items'][array_key_last($job['sections'][$idst]['items'])]['label'] = $def['title'] . ', please read and sign';   // CX3: no long dash on the client's page
    if (function_exists('cx4_on_release')) cx4_on_release($job, $idst, $id);   // CX4: his saved signature on the contractor block, dated today
    $job['contracts'][$id]['released'] = ['v'=>$ver,'ts'=>time(),'file'=>$out,'by'=>$who,'signers'=>count($signers)];
    log_activity($job, 'send', $def['title'] . ' v' . $ver . ' released to the client for signature' . ($signers ? ' (' . count($signers) . ' signers)' : ''), $who);
    save_job($job);
    if (function_exists('mc1_pick_signers')) mc1_pick_signers($job, $signers);   // MC1: the texts go to the signers
    if (function_exists('cx4_release_notify')) cx4_release_notify($job, $id, $ver, $days);   // CX4: a real email, from the brand, with a Read and sign button
    else   // CX4
    if (function_exists('portal_notify_client')){
      portal_notify_client($job, 'Please sign: ' . $def['title'],
        "Your " . $def['title'] . " is ready on your project page. Please read it in full, then sign at the bottom. It is open for signature until " . date('M j', strtotime("+$days days")) . ".",
        ['sub' => 'A document needs your signature', 'rows' => ['Project' => $job['name'], 'Document' => $def['title']]]);
    }
    return $def['title'] . ' v' . $ver . ' is on the client page and ' . ($signers ? count($signers) . ' signature' . (count($signers) > 1 ? 's have' : ' has') : 'a signature has') . ' been requested.';
  }
  return '';
}

function contract_ui_preset_save(&$job){
  $name = trim((string)($_POST['preset_name'] ?? ''));
  if ($name === '') return 'Give the preset a name.';
  $rows = json_decode((string)($_POST['f_DRAW_ROWS'] ?? '[]'), true);
  $mode = (($_POST['f_PAY_MODE'] ?? 'draws') === 'full') ? 'full' : 'draws';
  $list = contract_presets_load();
  $list = array_values(array_filter($list, fn($p) => ($p['name'] ?? '') !== $name));
  $list[] = ['name' => $name, 'mode' => $mode, 'draws' => $mode === 'full' ? 0 : count(is_array($rows) ? $rows : []), 'rows' => is_array($rows) ? $rows : []];
  return contract_presets_save($list) ? 'Preset "' . $name . '" saved.' : 'Could not save the preset.';
}

/* ------------------------------------------------------------------ preview (v2.1) */
// Answers admin.php?job=..&tab=contracts&c=..&preview=1 with the contract as a standalone page.
// Must run before admin.php prints anything: PHP's output buffer (4 KB) flushes early, so the old
// in-page version left the first part of the sidebar on screen and the document wedged inside it.
function contract_ui_preview($job){
  if (!isset($_GET['preview']) || (($_GET['tab'] ?? '') !== 'contracts')) return;
  $sel = (string)($_GET['c'] ?? '');
  if ($sel === '' || !contract_get($sel)) return;
  $st = contract_job_state($job, $sel);
  $vals = contract_prefill($job, $sel, $st['vals']);
  $vals['PROPOSAL'] = json_encode(contract_proposal_rows($job));
  $vals = contract_exhibits_resolve($job, $vals);
  if (function_exists('ce_proposal_apply')) $vals = ce_proposal_apply($job, $vals);   // v3.7
  $r = contract_render($sel, $vals, 'preview');
  while (ob_get_level()) ob_end_clean();
  if (!headers_sent()) header('Content-Type: text/html; charset=utf-8');
  echo $r['ok'] ? $r['html'] : '<p>' . esc($r['error']) . '</p>';
  exit;
}

/* ------------------------------------------------------------------ screens */
function contract_ui_render($job, $csrf){
  if (function_exists('contract_pdf_ready') && !contract_pdf_ready()) echo '<div class="err" style="margin:0 0 12px">The PDF engine is not installed on this server, so contracts can be set up here but not generated yet. Ask for the engine to be installed before you need to send one.</div>';   // v1.4: say it up front
  $brand = contract_brand_key($job);
  $available = contract_available($brand);
  if (!$available) $available = contract_available();
  $sel = (string)($_GET['c'] ?? '');
  if ($sel !== '' && !isset($available[$sel])) $sel = '';
  $jq = urlencode($job['slug']);
  $qf = contract_quote_facts($job);

  // v2.1: the preview is answered by contract_ui_preview() BEFORE the page shell is sent (admin.php calls it
  // right after the job loads). This line is only a fallback if that early call is ever missing.
  if ($sel !== '' && isset($_GET['preview'])) contract_ui_preview($job);

  echo '<div class="abar gray" style="margin-top:4px"><span class="ico">&#128220;</span>Contracts <span class="sub">built from the signed quote, checked by you, then released</span></div>';

  // ---- 0. the journey strip ---------------------------------------------
  echo '<div class="card" style="padding:12px 16px"><div style="display:grid;gap:10px;grid-template-columns:repeat(auto-fit,minmax(200px,1fr))">';
  $step = function($k, $t, $d, $state){ echo '<div style="border:1px solid #e0d8c8;border-radius:10px;padding:10px 12px;background:' . ($state === 'done' ? '#eef5ee' : ($state === 'live' ? '#f3e3c3' : '#fbf9f4')) . '"><div style="font-size:11px;letter-spacing:.5px;text-transform:uppercase;color:#6b6f64;font-weight:700">' . $k . '</div><div style="font-family:Georgia,serif;font-size:17px;color:#1b2a22">' . esc($t) . '</div><div style="font-size:12.5px;color:#6b6f64">' . $d . '</div></div>'; };
  if (!empty($qf['signed'])) $step('Quote', 'Signed', esc($qf['name']) . ' &middot; ' . esc($qf['date']) . ' &middot; <b>' . esc(contract_money($qf['total'])) . '</b>', 'done');
  elseif (($qf['status'] ?? '') === 'published') $step('Quote', 'Published, unsigned', 'waiting on the client', 'live');
  else $step('Quote', 'Not published', 'build and publish the quote first', '');
  foreach ($available as $id => $def) {
    $st = contract_job_state($job, $id);
    if ($st['released'] && !empty($st['signed']['done'])) $step('Signature ' . str_pad((string)$def['stage'], 2, '0', STR_PAD_LEFT), $def['title'], 'signed by ' . esc(implode(' and ', $st['signed']['names'])) . ' &middot; ' . esc($st['signed']['date']), 'done');
    elseif ($st['released']) $step('Signature ' . str_pad((string)$def['stage'], 2, '0', STR_PAD_LEFT), $def['title'], 'v' . (int)$st['released']['v'] . ' released' . (!empty($st['signed']['expired']) ? ', signing window closed' : ($st['signed'] && $st['signed']['names'] ? ', ' . $st['signed']['left'] . ' still to sign' : ', waiting on the client')), 'live');
    elseif ($st['versions']) $step('Signature ' . str_pad((string)$def['stage'], 2, '0', STR_PAD_LEFT), $def['title'], 'v' . count($st['versions']) . ' generated, not released', 'live');
    else $step('Signature ' . str_pad((string)$def['stage'], 2, '0', STR_PAD_LEFT), $def['title'], 'not started', '');
  }
  echo '</div></div>';

  // ---- 1. which contract -------------------------------------------------
  echo '<div class="card"><h3 style="margin-top:0">Which contract?</h3><div style="display:grid;gap:12px;grid-template-columns:repeat(auto-fit,minmax(240px,1fr))">';
  foreach ($available as $id => $def){
    $st = contract_job_state($job, $id); $on = ($id === $sel);
    echo '<a href="admin.php?job=' . $jq . '&tab=contracts&c=' . urlencode($id) . '" style="text-decoration:none;color:inherit"><div style="border:1px solid ' . ($on ? '#2c6437' : '#e0d8c8') . ';background:' . ($on ? '#fff' : '#fbf9f4') . ';border-radius:11px;padding:14px 15px;height:100%">';
    echo '<div style="font-family:Georgia,serif;font-size:16px;color:#1b2a22;margin-bottom:4px">' . esc($def['title']) . '</div><div style="font-size:13px;color:#6b6f64;line-height:1.5">' . esc($def['blurb']) . '</div>';
    echo '<div style="margin-top:9px;padding-top:8px;border-top:1px solid #e0d8c8;font-size:12px;color:#6b6f64">' . ($def['draws'] ? $def['draws'] . ' draws or paid in full' : 'paid in full');
    if ($st['released'] && !empty($st['signed']['done'])) echo ' &middot; <b style="color:#2c6437">signed</b>'; elseif ($st['released']) echo ' &middot; <b style="color:#2c6437">released v' . (int)$st['released']['v'] . '</b>'; elseif ($st['versions']) echo ' &middot; <b style="color:#7a5a25">v' . count($st['versions']) . ' ready</b>';
    echo '</div></div></a>';
  }
  echo '</div></div>';
  if ($sel === '') return;

  $def   = $available[$sel];
  $doc   = contract_load($sel);
  $state = contract_job_state($job, $sel);
  $vals  = contract_prefill($job, $sel, $state['vals']);
  $fields = contract_scan_fields($doc);
  $spec  = contract_field_spec();
  $drawF = array_values(array_intersect(contract_draw_fields($sel), $fields));
  $meta  = contract_meta_fields();
  $plain = array_values(array_diff($fields, $drawF, $meta, ['OWNER_LEGAL_NAME', 'OWNER_SURNAME']));
  $fromQuote = ['FEE', 'PROJECT_DESCRIPTION', 'OWNER_EMAIL', 'PROPERTY_ADDRESS', 'SQUARES', 'ROOF_BRAND', 'ROOF_EMAIL', 'ROOF_PHONE'];
  $stale = $state['versions'] && (end($state['versions'])['quote_fp'] ?? '') !== ($qf['fp'] ?? '') && ($state['vals']['NO_QUOTE'] ?? '') !== '1';

  // ---- 2. quote gate + versions ------------------------------------------
  if (!empty($def['needs_quote'])) {
    if (!empty($qf['signed'])) {
      echo '<div class="flash" style="background:#eef5ee;border-color:#bcd6bc;color:#1d4020"><b>Built from the signed quote.</b> ' . esc($qf['name']) . ' approved ' . esc(contract_money($qf['total'])) . ' on ' . esc($qf['date']) . '. Price, project line and the proposal exhibit come from it.' . ($stale ? ' <b style="color:#7c2d21">The quote has changed since the last version was generated. Generate a new version before releasing.</b>' : '') . '</div>';
    } else {
      echo '<div class="flash" style="background:#f3e3c3;border-color:#ddc79a;color:#7a5a25"><b>Waiting on the quote.</b> This contract takes its price and scope from the signed quote, and this job\'s quote is ' . esc($qf['status'] === 'none' ? 'not started' : $qf['status']) . '. <a href="quote.php?job=' . $jq . '">Open the quote</a>, or tick "this job has no portal quote" below to type the figures yourself.</div>';
    }
  }
  if ($state['versions']){
    echo '<div class="card"><h3 style="margin-top:0">' . esc($def['title']) . '</h3>';
    $rel = $state['released'];
    if ($rel && !empty($rel['signed_file'])) echo '<div class="flash" style="background:#eef5ee;border-color:#bcd6bc;color:#1d4020"><b>v' . (int)$rel['v'] . ' is signed.</b> Released ' . esc(date('M j, Y g:i A', (int)$rel['ts'])) . ', signed ' . esc(date('M j, Y g:i A', strtotime($rel['signed_at']))) . '. The signed PDF with its signature certificate is on the client page.</div>';
    elseif ($rel) echo '<div class="flash" style="background:#eef5ee;border-color:#bcd6bc;color:#1d4020"><b>v' . (int)$rel['v'] . ' is on the client page, waiting for signature.</b> Released ' . esc(date('M j, Y g:i A', (int)$rel['ts'])) . '. The client reads and signs it on their page; the PDF becomes downloadable once everyone has signed.'
        . ' <form method="post" style="display:inline;margin-left:10px" onsubmit="return confirm(\'Take this contract off the client page? Their link to it stops working.\')"><input type="hidden" name="act" value="c_withdraw"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="job" value="' . esc($job['slug']) . '"><input type="hidden" name="cid" value="' . esc($sel) . '"><button class="small ghost" style="padding:3px 10px">Withdraw</button></form></div>';
    else echo '<div class="flash" style="background:#f3e3c3;border-color:#ddc79a;color:#7a5a25"><b>Only you can see these.</b> Nothing has been sent to the client.</div>';
    if ($rel && empty($rel['signed_file'])){ if (!function_exists('nx_actions') && is_file(__DIR__ . '/nx_lib.php')) require_once __DIR__ . '/nx_lib.php'; if (function_exists('nx_reopen_box')) echo nx_reopen_box($job, $sel, $csrf); }   // NX1: open until when, or Reopen for 14 days
    $isec = $job['sections'][contract_section_index($job, true)] ?? null;
    foreach (array_reverse($state['versions']) as $v){
      $url = $isec && function_exists('sec_file_url') ? sec_file_url($job['slug'], $isec, $v['file']) : '';
      $isRel = $rel && (int)$rel['v'] === (int)$v['v'];
      echo '<div style="display:flex;gap:12px;align-items:flex-start;border:1px solid #e0d8c8;border-radius:10px;padding:12px 13px;background:#fbf9f4;margin-bottom:9px"><span style="font-size:20px">&#128196;</span><div style="flex:1"><b style="color:#1b2a22">v' . (int)$v['v'] . '</b>';
      if ($isRel) echo ' <span style="background:#eef5ee;color:#2c6437;border:1px solid #bcd6bc;font-size:10.5px;font-weight:700;letter-spacing:.4px;text-transform:uppercase;padding:2px 7px;border-radius:20px">released</span>';
      if (($v['pay_mode'] ?? '') === 'full') echo ' <span style="font-size:11px;color:#6b6f64">paid in full</span>';
      echo '<div class="muted" style="font-size:12.5px;margin-top:3px">' . (int)$v['pages'] . ' pages &middot; ' . esc(human_size((int)$v['bytes'])) . ' &middot; ' . esc(date('M j, Y g:i A', (int)$v['ts'])) . ' by ' . esc($v['by']) . '<br><span style="font-family:ui-monospace,monospace;font-size:11.5px">sha256 ' . esc(substr($v['sha256'], 0, 16)) . '&hellip;</span></div></div><div style="display:flex;gap:7px;flex-wrap:wrap">';
      if ($url) echo '<a class="ghost small" href="' . esc($url) . '" target="_blank" style="text-decoration:none">Open the PDF</a>';
      if (!$rel){
        echo '<form method="post" onsubmit="return confirm(\'Put this contract on the client page and ask them to sign it?\')"><input type="hidden" name="act" value="c_release"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="job" value="' . esc($job['slug']) . '"><input type="hidden" name="cid" value="' . esc($sel) . '"><input type="hidden" name="v" value="' . (int)$v['v'] . '">'
           . '<select name="open_days" style="padding:6px 8px;border:1px solid #e0d8c8;border-radius:7px;font:inherit;font-size:13px"><option value="14">open 14 days</option><option value="7">open 7 days</option><option value="30">open 30 days</option></select> '
           . '<button class="small"' . ($stale ? ' disabled title="The quote changed. Generate a new version first."' : ((function_exists('user_can') && !user_can('publish_quote')) ? ' disabled title="' . esc(cap_reason('publish_quote')) . '"' : '')) . '>Release to the client</button></form>';
      }
      echo '</div></div>';
    }
    echo '</div>';
  }

  // ---- 3. the form -------------------------------------------------------
  $drawRows = contract_json_val($vals, 'DRAW_ROWS');
  $signers  = contract_json_val($vals, 'SIGNERS');
  $exSel    = contract_json_val($vals, 'EXHIBITS');
  $exKeys   = []; foreach ($exSel as $e) $exKeys[($e['sec'] ?? '') . '|' . ($e['file'] ?? '')] = $e;
  $presets  = contract_presets_for($sel);
  $inp = 'style="width:100%;padding:10px 11px;border:1px solid #e0d8c8;border-radius:8px;font:inherit;font-size:14.5px"';
  $lab = 'style="display:block;font-size:12px;color:#6b6f64;font-weight:600;margin-bottom:4px"';
  $tag = function($t, $ok = true){ return ' <span style="background:' . ($ok ? '#eef5ee' : '#f3e3c3') . ';color:' . ($ok ? '#2c6437' : '#7a5a25') . ';border:1px solid ' . ($ok ? '#bcd6bc' : '#dfc9a2') . ';font-size:10px;font-weight:700;letter-spacing:.4px;text-transform:uppercase;padding:1px 6px;border-radius:20px">' . $t . '</span>'; };
  $sech = function($t, $s = ''){ echo '<div style="margin:22px 0 10px;border-bottom:1px solid #e0d8c8;padding-bottom:6px"><span style="font-size:11.5px;letter-spacing:.6px;text-transform:uppercase;color:#6b6f64;font-weight:700">' . $t . '</span>' . ($s ? ' <span style="font-size:12px;color:#6b6f64">' . $s . '</span>' : '') . '</div>'; };

  echo '<form method="post" id="cform"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="job" value="' . esc($job['slug']) . '"><input type="hidden" name="cid" value="' . esc($sel) . '">';
  echo '<input type="hidden" name="f_DRAW_ROWS" id="f_DRAW_ROWS" value="' . esc(json_encode($drawRows)) . '"><input type="hidden" name="f_SIGNERS" id="f_SIGNERS" value="' . esc(json_encode($signers)) . '"><input type="hidden" name="f_EXHIBITS" id="f_EXHIBITS" value="' . esc(json_encode(array_values($exSel))) . '"><input type="hidden" name="f_PAY_MODE" id="f_PAY_MODE" value="' . esc($vals['PAY_MODE'] ?? 'draws') . '">';
  echo '<div class="card"><h3 style="margin-top:0">' . ($state['versions'] ? 'Change something and generate a new version' : 'Build the ' . esc($def['title'])) . '</h3>';
  if (!empty($def['needs_quote'])) echo '<label style="font-size:13px;color:#6b6f64"><input type="checkbox" name="f_NO_QUOTE" value="1"' . (($vals['NO_QUOTE'] ?? '') === '1' ? ' checked' : '') . '> This job has no portal quote. I will type the price and scope myself.</label>';

  // signers
  $sech('1 &middot; Parties and signers', 'every person on the deed signs; each gets their own signature line');
  if (function_exists('mc1_signer_picker_html')) echo mc1_signer_picker_html($job);   // MC1: who signs
  echo '<div id="signers"></div><button type="button" class="ghost small" id="addSigner">+ Add a titleholder</button><div class="muted" style="font-size:12px;margin-top:6px">The legal-name line on the contract is built from this list. The friendly name on the job is <b>' . esc($job['client'] ?? '') . '</b>; that is not a legal name.</div>'
     . '<label style="display:block;font-size:13px;color:#6b6f64;margin-top:8px"><input type="checkbox" name="f_LEGAL_OK" value="1"' . (($vals['LEGAL_OK'] ?? '') === '1' ? ' checked' : '') . '> This is the full legal name as it appears on the deed, even if it matches the friendly name</label>';

  // plain fields
  $sech('2 &middot; The facts', 'green = pulled in for you');
  echo '<div style="display:grid;gap:12px 18px;grid-template-columns:repeat(auto-fit,minmax(280px,1fr))">';
  foreach ($plain as $f){
    $s = $spec[$f] ?? []; $v = (string)($vals[$f] ?? ''); $auto = in_array($f, $fromQuote, true) && $v !== '';
    echo '<div' . (!empty($s['long']) ? ' style="grid-column:1/-1"' : '') . '><label ' . $lab . '>' . esc($s['label'] ?? $f) . ($auto ? $tag(in_array($f, ['FEE','PROJECT_DESCRIPTION'], true) ? 'from quote' : 'from job') : '') . '</label>';
    if (!empty($s['long'])) echo '<textarea name="f_' . $f . '" rows="4" ' . $inp . '>' . esc($v) . '</textarea>';
    else echo '<input name="f_' . $f . '" value="' . esc($v) . '" ' . $inp . ($f === 'FEE' && !empty($qf['signed']) ? ' readonly title="From the signed quote. Unlock the quote to change it."' : '') . '>';
    if (!empty($s['help'])) echo '<div class="muted" style="font-size:12px;margin-top:4px;line-height:1.45">' . esc($s['help']) . '</div>';
    echo '</div>';
  }
  echo '</div>';

  // proposal, read-only
  if (!empty($def['proposal_exhibit'])) {
    $rows = contract_proposal_rows($job);
    $sech('3 &middot; Scope from the signed quote', 'becomes Exhibit ' . esc($def['proposal_exhibit']['letter']) . ' &middot; read-only');
    if ($rows) { echo '<table style="width:100%;border-collapse:collapse;font-size:13.5px">'; foreach ($rows as $r) echo '<tr><td style="padding:6px 8px;border-top:1px solid #e0d8c8' . (!empty($r['total']) ? ';font-weight:700' : '') . '">' . esc($r['label']) . '</td><td style="padding:6px 8px;border-top:1px solid #e0d8c8;text-align:right' . (!empty($r['total']) ? ';font-weight:700' : '') . '">' . esc(contract_money($r['price'])) . '</td></tr>'; echo '</table>'; }
    else echo '<div class="muted" style="font-size:13px">No signed quote yet. The exhibit will fill itself when there is one.</div>';
  }
  if (function_exists('ce_editor')) ce_editor($job, $vals, $def);   // v3.7: the "Added after the quote was signed" box

  // draws
  if ($drawF){
    if (function_exists('cx_pay_render')) { cx_pay_render($sech, $sel, $vals, $drawF, $presets); } else {   // CX2: step 4 redrawn (share bar, money first); the old table below is the fallback
    $sech('4 &middot; Payment schedule', 'per job &middot; drag or use the arrows &middot; presets');
    echo '<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:8px"><span style="display:inline-flex;border:1px solid #e0d8c8;border-radius:7px;overflow:hidden"><button type="button" class="paymode small" data-m="draws">Progress draws</button><button type="button" class="paymode small" data-m="full">Paid in full</button></span>';
    echo '<select id="presetSel" style="padding:7px 9px;border:1px solid #e0d8c8;border-radius:7px;font:inherit;font-size:13px"><option value="">Preset…</option><option value="__default">Template default</option>';
    foreach ($presets as $p) echo '<option value="' . esc(json_encode($p)) . '">' . esc($p['name']) . '</option>';
    echo '</select><input id="presetName" placeholder="Save current as…" style="padding:7px 9px;border:1px solid #e0d8c8;border-radius:7px;font:inherit;font-size:13px;width:160px"><button type="button" class="ghost small" id="presetSave">Save preset</button></div>';
    echo '<div id="drawsBox"><table style="width:100%;border-collapse:collapse;font-size:13.5px" id="drawTable"><thead><tr style="background:#ece4d6"><th style="width:26px"></th><th style="text-align:left;padding:8px 9px;font-size:11px;letter-spacing:.5px;text-transform:uppercase;color:#6b6f64">Milestone</th><th style="text-align:right;padding:8px 9px;font-size:11px;letter-spacing:.5px;text-transform:uppercase;color:#6b6f64;width:90px">Share</th><th style="text-align:right;padding:8px 9px;font-size:11px;letter-spacing:.5px;text-transform:uppercase;color:#6b6f64;width:110px">Amount</th><th style="width:70px"></th></tr></thead><tbody></tbody></table>';
    echo '<div style="display:flex;justify-content:space-between;align-items:center;padding:8px 4px"><button type="button" class="ghost small" id="addDraw">+ Add a draw</button><span id="cdrawtot" style="font-weight:700"></span></div></div>';
    echo '<div id="fullBox" style="display:none;border:1px solid #dfc9a2;background:#f8f1e3;border-radius:9px;padding:12px 14px;font-size:14px">No draw table. The contract says the price is payable in full' . ($sel === 'roof_replace' ? ' on Completion' : ' on signing') . ', and the sentences that refer to a draw by number switch to their paid-in-full wording.</div>';
    echo '<div class="muted" style="font-size:12px;margin-top:6px">Milestone wording is yours per job. Shares must total 100%. The count is free: two draws, five, whatever the job needs.</div>';
    }   // CX2
  }

  // exhibits
  if (function_exists('cx_render_step')) { cx_render_step($job, $sel, $def, $vals, $csrf); } else {   // CX1: step 5 is Contract documents
  $att = contract_attachable($job);
  $sech('5 &middot; Attach documents', 'listed by title, revision, date and fingerprint &middot; the client downloads them from their page');
  if (!$att) echo '<div class="muted" style="font-size:13px">No documents on this job yet. Upload drawings to a client- or all-visible section and they will appear here.</div>';
  else {
    echo '<table style="width:100%;border-collapse:collapse;font-size:13.5px">';
    $exFolders = contract_exhibit_folders($job);   // v3.9: the dropdown lists this job's folders
    foreach ($att as $a) { $k = $a['sec'] . '|' . $a['file']; $on = isset($exKeys[$k]); $type = $exKeys[$k]['type'] ?? '';
      if ($exFolders && !in_array($type, $exFolders, true)) $type = (string)$a['secname'];   // v3.9: each document starts in its own folder
      echo '<tr class="exrow" data-sec="' . esc($a['sec']) . '" data-file="' . esc($a['file']) . '"><td style="padding:6px 8px;border-top:1px solid #e0d8c8;width:30px"><input type="checkbox" class="exchk"' . ($on ? ' checked' : '') . '></td><td style="padding:6px 8px;border-top:1px solid #e0d8c8">' . esc($a['label']) . '<div class="muted" style="font-size:12px">' . esc($a['secname']) . ($a['rev'] ? ' &middot; ' . esc($a['rev']) : '') . ' &middot; ' . esc($a['date']) . '</div></td><td style="padding:6px 8px;border-top:1px solid #e0d8c8;width:200px"><select class="extype" style="width:100%;padding:6px 8px;border:1px solid #e0d8c8;border-radius:7px;font:inherit;font-size:13px">';
      foreach (($exFolders ?: ['Architectural','Structural','Civil and site','Mechanical, electrical, plumbing','Energy code','Survey','Geotechnical','Specifications','Permit set','Measurement report','Insurance estimate','Other']) as $t) echo '<option' . ($t === $type ? ' selected' : '') . '>' . esc($t) . '</option>';   // v3.9
      echo '</select></td></tr>';
    }
    echo '</table>';
  }
  }   // CX1

  echo '<div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:18px"><button name="act" value="c_save" class="ghost">Save without generating</button><a class="ghost" href="admin.php?job=' . $jq . '&tab=contracts&c=' . urlencode($sel) . '&preview=1" target="_blank" style="text-decoration:none">Preview (from saved values)</a><button name="act" value="c_generate">Generate the PDF</button></div>';
  echo '</div></form>';

  // preset save posts separately so the main form is not submitted half-filled
  echo '<form method="post" id="presetForm" style="display:none"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="job" value="' . esc($job['slug']) . '"><input type="hidden" name="cid" value="' . esc($sel) . '"><input type="hidden" name="act" value="c_preset_save"><input type="hidden" name="preset_name" id="pf_name"><input type="hidden" name="f_DRAW_ROWS" id="pf_rows"><input type="hidden" name="f_PAY_MODE" id="pf_mode"></form>';
  ?>
<script>
(function(){
  var FEE = <?= json_encode((float)preg_replace('/[^0-9.]/', '', (string)($vals['FEE'] ?? '0'))) ?>;
  var DEF = <?= json_encode(contract_draw_rows_default($sel)) ?>;
  var esc = function(s){ return String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;'); };
  var money = function(n){ return '$' + Math.round(n).toLocaleString('en-US'); };
  /* ---- signers ---- */
  var sg = JSON.parse(document.getElementById('f_SIGNERS').value || '[]'), sgBox = document.getElementById('signers');
  if (!sg.length) sg = [{name:'', email:''}];
  function rs(){ sgBox.innerHTML = sg.map(function(s,i){ return '<div style="display:grid;grid-template-columns:1fr 1fr 40px;gap:8px;margin-bottom:8px"><input placeholder="Full legal name' + (s.hint ? ' (job says: ' + esc(s.hint) + ')' : '') + '" value="' + esc(s.name) + '" data-i="' + i + '" data-k="name" style="padding:9px 11px;border:1px solid #e0d8c8;border-radius:8px;font:inherit;font-size:14px"><input placeholder="Email" value="' + esc(s.email) + '" data-i="' + i + '" data-k="email" style="padding:9px 11px;border:1px solid #e0d8c8;border-radius:8px;font:inherit;font-size:14px"><button type="button" data-del="' + i + '" style="border:1px solid #e0d8c8;background:#fff;border-radius:8px;cursor:pointer">×</button></div>'; }).join(''); document.getElementById('f_SIGNERS').value = JSON.stringify(sg.map(function(s){ return {name:s.name, email:s.email}; })); }
  sgBox.addEventListener('input', function(e){ var t=e.target; if (t.dataset.i==null) return; sg[+t.dataset.i][t.dataset.k]=t.value; document.getElementById('f_SIGNERS').value = JSON.stringify(sg.map(function(s){ return {name:s.name, email:s.email}; })); });
  sgBox.addEventListener('click', function(e){ var b=e.target.closest('[data-del]'); if(!b) return; sg.splice(+b.dataset.del,1); if(!sg.length) sg=[{name:'',email:''}]; rs(); });
  document.getElementById('addSigner').addEventListener('click', function(){ sg.push({name:'',email:''}); rs(); });
  rs();
  window.MC1_SG = {list: function(){ return sg; }, set: function(a){ sg = (a && a.length) ? a : [{name:'', email:''}]; rs(); }};   // MC1: the Who signs ticks
  /* ---- draws ---- */
  var tb = document.querySelector('#drawTable tbody'), tot = document.getElementById('cdrawtot');
  if (tb) {
    var rows = JSON.parse(document.getElementById('f_DRAW_ROWS').value || '[]'), pcts = <?= json_encode(array_map(fn($f) => (string)($vals[$f] ?? ''), $drawF)) ?>;
    rows.forEach(function(r,i){ if (r.pct == null) r.pct = pcts[i] || ''; });
    var mode = document.getElementById('f_PAY_MODE').value || 'draws';
    function sync(){ document.getElementById('f_DRAW_ROWS').value = JSON.stringify(rows.map(function(r){ return {trigger:r.trigger, what:r.what, pct:r.pct}; })); }
    function num(v){ var n=parseFloat(String(v).replace(/[^0-9.]/g,'')); return isNaN(n)?0:n; }
    function rd(){
      tb.innerHTML = rows.map(function(r,i){ return '<tr><td style="color:#6b6f64;text-align:center;border-top:1px solid #e0d8c8">' + (i+1) + '</td><td style="padding:6px 9px;border-top:1px solid #e0d8c8"><input value="' + esc(r.trigger) + '" data-i="' + i + '" data-k="trigger" placeholder="Trigger" style="width:100%;padding:6px 8px;border:1px solid #e0d8c8;border-radius:7px;font:inherit;font-size:13.5px;font-weight:600;margin-bottom:4px"><input value="' + esc(r.what) + '" data-i="' + i + '" data-k="what" placeholder="What must have happened" style="width:100%;padding:6px 8px;border:1px solid #e0d8c8;border-radius:7px;font:inherit;font-size:12.5px;color:#6b6f64"></td><td style="padding:6px 9px;border-top:1px solid #e0d8c8;text-align:right"><input class="cdraw" value="' + esc(r.pct) + '" data-i="' + i + '" data-k="pct" style="width:70px;padding:6px 8px;border:1px solid #e0d8c8;border-radius:7px;font:inherit;font-size:14px;text-align:right;font-weight:600"> %</td><td style="padding:6px 9px;border-top:1px solid #e0d8c8;text-align:right;font-weight:600">' + money(FEE*num(r.pct)/100) + '</td><td style="border-top:1px solid #e0d8c8;white-space:nowrap;text-align:right"><button type="button" data-up="' + i + '" ' + (i===0?'disabled':'') + ' style="border:1px solid #e0d8c8;background:#fff;border-radius:6px;cursor:pointer">▲</button> <button type="button" data-dn="' + i + '" ' + (i===rows.length-1?'disabled':'') + ' style="border:1px solid #e0d8c8;background:#fff;border-radius:6px;cursor:pointer">▼</button> <button type="button" data-del="' + i + '" style="border:1px solid #e0d8c8;background:#fff;border-radius:6px;cursor:pointer">×</button></td></tr>'; }).join('');
      var t=0; rows.forEach(function(r){ t+=num(r.pct); }); var ok=Math.abs(t-100)<0.005;
      tot.style.color = ok ? '#2c6437' : '#7c2d21'; tot.textContent = rows.length + ' draw' + (rows.length===1?'':'s') + ' · ' + Math.round(t*100)/100 + '%' + (ok ? ' ✓' : ' — must be 100%');
      sync();
    }
    tb.addEventListener('input', function(e){ var t=e.target; if (t.dataset.i==null) return; rows[+t.dataset.i][t.dataset.k]=t.value; if (t.dataset.k==='pct'){ var i=+t.dataset.i; rd(); var f=tb.querySelectorAll('.cdraw')[i]; if(f){ f.focus(); f.setSelectionRange(f.value.length,f.value.length);} } else sync(); });
    tb.addEventListener('click', function(e){ var b=e.target.closest('button'); if(!b) return; if(b.dataset.del!=null){ rows.splice(+b.dataset.del,1); } else if(b.dataset.up!=null){ var i=+b.dataset.up; var r=rows.splice(i,1)[0]; rows.splice(i-1,0,r); } else if(b.dataset.dn!=null){ var j=+b.dataset.dn; var q=rows.splice(j,1)[0]; rows.splice(j+1,0,q); } rd(); });
    document.getElementById('addDraw').addEventListener('click', function(){ rows.push({trigger:'',what:'',pct:''}); rd(); });
    function setMode(m){ mode=m; document.getElementById('f_PAY_MODE').value=m; document.querySelectorAll('.paymode').forEach(function(b){ var on=b.dataset.m===m; b.style.background=on?'#2c6437':'transparent'; b.style.color=on?'#fff':'#23271f'; b.style.border='0'; }); document.getElementById('drawsBox').style.display = m==='full'?'none':''; document.getElementById('fullBox').style.display = m==='full'?'':'none'; }
    document.querySelectorAll('.paymode').forEach(function(b){ b.addEventListener('click', function(){ setMode(b.dataset.m); }); });
    document.getElementById('presetSel').addEventListener('change', function(e){ var v=e.target.value; if(!v) return; if(v==='__default'){ rows=DEF.map(function(r){ return {trigger:r.trigger, what:r.what, pct:''}; }); setMode('draws'); rd(); return; } var p=JSON.parse(v); if(p.mode==='full'){ setMode('full'); return; } rows=(p.rows||[]).map(function(r){ return {trigger:r.trigger||'', what:r.what||'', pct:r.pct||''}; }); setMode('draws'); rd(); });
    document.getElementById('presetSave').addEventListener('click', function(){ var n=document.getElementById('presetName').value.trim(); if(!n){ alert('Give the preset a name.'); return; } document.getElementById('pf_name').value=n; document.getElementById('pf_rows').value=document.getElementById('f_DRAW_ROWS').value; document.getElementById('pf_mode').value=mode; document.getElementById('presetForm').submit(); });
    setMode(mode); rd();
    window.addEventListener('ce:fee', function(e){ var n = +e.detail; if (n > 0) { FEE = n; rd(); } });   // v3.7: draw amounts follow the added lines
  }
  /* ---- exhibits ---- */
  function syncEx(){ var out=[]; document.querySelectorAll('.exrow').forEach(function(r){ if(r.querySelector('.exchk').checked) out.push({sec:r.dataset.sec, file:r.dataset.file, type:r.querySelector('.extype').value}); }); document.getElementById('f_EXHIBITS').value=JSON.stringify(out); }
  document.querySelectorAll('.exchk,.extype').forEach(function(el){ el.addEventListener('change', syncEx); });
  syncEx();
})();
</script>
<?php
}
