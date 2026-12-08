<?php
// library_lib.php (v3.3) - the document library and the packs built out of it.
//
// A DOCUMENT is a PDF you send clients: a brochure, a guide, a one pager. It lives in
// data/library/ and is described in data/library.json. data/ is denied by .htaccess, so a
// document is only ever served through library_file.php, which checks the login first.
//
// A PACK is a named bundle: some documents plus the subject and words you would have typed
// anyway. Sending a pack is picking who, then pressing send.
//
// Nothing here touches the quote engine, the contracts, or the existing invite. The existing
// data/brochure/<brand>.pdf path still works exactly as it did, so the old invite card keeps
// attaching what it always attached until Winston retires it.
//
// Every function is prefixed lib_ and guarded by function_exists so a second include is safe.

require_once __DIR__ . '/lib.php';

if (!defined('LIB_MAX_ATTACH')) define('LIB_MAX_ATTACH', 10 * 1024 * 1024); // 10 MB of attachments per email
if (!defined('LIB_MAX_DOC'))    define('LIB_MAX_DOC', 10 * 1024 * 1024);    // one document, the same ceiling: a PDF bigger than this could never be emailed anyway
if (!defined('LIB_SENDS_CAP'))  define('LIB_SENDS_CAP', 500);

if (!function_exists('lib_dir')) {

function lib_dir(){
  $d = DATA_DIR . '/library';
  if (!is_dir($d)) @mkdir($d, 0755, true);
  return $d;
}

function lib_json_path(){ return DATA_DIR . '/library.json'; }

function lib_load(){
  $f = lib_json_path();
  $d = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
  if (!is_array($d)) $d = [];
  $d['docs']  = isset($d['docs'])  && is_array($d['docs'])  ? array_values($d['docs'])  : [];
  $d['packs'] = isset($d['packs']) && is_array($d['packs']) ? array_values($d['packs']) : [];
  return $d;
}

function lib_save($d){
  if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
  $d['docs']  = array_values($d['docs']  ?? []);
  $d['packs'] = array_values($d['packs'] ?? []);
  file_put_contents(lib_json_path(), json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
}

function lib_docs(){ $d = lib_load(); return $d['docs']; }
function lib_packs(){ $d = lib_load(); return $d['packs']; }

function lib_doc($id){
  foreach (lib_docs() as $x) if (($x['id'] ?? '') === $id) return $x;
  return null;
}
function lib_pack($id){
  foreach (lib_packs() as $p) if (($p['id'] ?? '') === $id) return $p;
  return null;
}

function lib_new_id($prefix){ return $prefix . '_' . bin2hex(random_bytes(5)); }

function lib_doc_path($doc){
  $f = (string)($doc['file'] ?? '');
  if ($f === '' || strpbrk($f, "/\\") !== false) return '';
  $p = lib_dir() . '/' . $f;
  return is_file($p) ? $p : '';
}

// The documents a pack points at, in the pack's own order, skipping any that were deleted.
function lib_pack_docs($pack){
  $out = [];
  foreach ((array)($pack['docs'] ?? []) as $id){
    $d = lib_doc($id);
    if ($d) $out[] = $d;
  }
  return $out;
}

function lib_docs_by_ids($ids){
  $out = [];
  foreach ((array)$ids as $id){
    $d = lib_doc($id);
    if ($d) $out[] = $d;
  }
  return $out;
}

function lib_total_size($docs){
  $n = 0;
  foreach ($docs as $d) $n += (int)($d['size'] ?? 0);
  return $n;
}

// brand filter: a document marked 'both' suits every job; otherwise it has to match.
function lib_doc_suits($doc, $brand){
  $b = (string)($doc['brand'] ?? 'both');
  if ($b === '' || $b === 'both') return true;
  return $b === (string)$brand;
}

// ---------------------------------------------------------------- adding and editing

// Moves an uploaded PDF into the library. $tmp is the tmp_name from $_FILES.
// Returns [doc|null, error string].
function lib_add_doc($tmp, $origName, $title, $note, $brand){
  if (!is_uploaded_file($tmp) && !is_file($tmp)) return [null, 'No file arrived. Try the upload again.'];
  $size = (int)@filesize($tmp);
  if ($size <= 0) return [null, 'That file came through empty.'];
  if ($size > LIB_MAX_DOC) return [null, 'That file is ' . human_size($size) . '. The limit for one document is ' . human_size(LIB_MAX_DOC) . '.'];
  $ext = strtolower(pathinfo((string)$origName, PATHINFO_EXTENSION));
  if ($ext !== 'pdf') return [null, 'The library takes PDFs only. That one is a .' . ($ext === '' ? 'file with no extension' : $ext) . '.'];
  // a real PDF starts %PDF-
  $fh = @fopen($tmp, 'rb');
  $head = $fh ? (string)fread($fh, 5) : '';
  if ($fh) fclose($fh);
  if (strpos($head, '%PDF') !== 0) return [null, 'That does not look like a PDF inside, whatever it is named.'];

  $dir = lib_dir();
  $fn = stored_filename($dir, clean_filename((string)$origName));
  $ok = @is_uploaded_file($tmp) ? @move_uploaded_file($tmp, "$dir/$fn") : @copy($tmp, "$dir/$fn");
  if (!$ok) return [null, 'The file could not be saved into the library folder.'];
  @chmod("$dir/$fn", 0644);

  $title = trim((string)$title);
  if ($title === '') $title = preg_replace('/\.pdf$/i', '', (string)$origName);
  $doc = [
    'id'    => lib_new_id('d'),
    'title' => mb_substr($title, 0, 120),
    'note'  => mb_substr(trim((string)$note), 0, 300),
    'brand' => in_array($brand, ['pools', 'homes', 'both'], true) ? $brand : 'both',
    'file'  => $fn,
    'size'  => (int)filesize("$dir/$fn"),
    'added' => date('Y-m-d'),
    'sent'  => 0,
    'last'  => '',
  ];
  $d = lib_load();
  $d['docs'][] = $doc;
  lib_save($d);
  return [$doc, ''];
}

function lib_update_doc($id, $fields){
  $d = lib_load();
  foreach ($d['docs'] as &$x){
    if (($x['id'] ?? '') !== $id) continue;
    if (isset($fields['title'])) $x['title'] = mb_substr(trim((string)$fields['title']), 0, 120);
    if (isset($fields['note']))  $x['note']  = mb_substr(trim((string)$fields['note']), 0, 300);
    if (isset($fields['brand']) && in_array($fields['brand'], ['pools', 'homes', 'both'], true)) $x['brand'] = $fields['brand'];
    unset($x);
    lib_save($d);
    return true;
  }
  return false;
}

// Soft delete: the PDF goes to data/_trash the same way a job document does, and the
// document comes out of every pack that pointed at it.
function lib_delete_doc($id){
  $d = lib_load();
  $keep = [];
  $gone = null;
  foreach ($d['docs'] as $x){
    if (($x['id'] ?? '') === $id) { $gone = $x; continue; }
    $keep[] = $x;
  }
  if (!$gone) return false;
  $p = lib_doc_path($gone);
  if ($p !== '' && function_exists('portal_trash')) @portal_trash($p);
  $d['docs'] = $keep;
  foreach ($d['packs'] as &$pk){
    $pk['docs'] = array_values(array_filter((array)($pk['docs'] ?? []), fn($x) => $x !== $id));
  }
  unset($pk);
  lib_save($d);
  return true;
}

function lib_save_pack($pack){
  $d = lib_load();
  $id = (string)($pack['id'] ?? '');
  $row = [
    'id'      => $id !== '' ? $id : lib_new_id('p'),
    'name'    => mb_substr(trim((string)($pack['name'] ?? '')), 0, 80),
    'docs'    => array_values(array_filter((array)($pack['docs'] ?? []), fn($x) => lib_doc($x) !== null)),
    'subject' => mb_substr(trim((string)($pack['subject'] ?? '')), 0, 200),
    'body'    => invite_clean_html(mb_substr((string)($pack['body'] ?? ''), 0, 8000)),
    'brand'   => in_array(($pack['brand'] ?? 'both'), ['pools', 'homes', 'both'], true) ? $pack['brand'] : 'both',
    'sent'    => 0,
    'last'    => '',
  ];
  if ($row['name'] === '') return [null, 'Give the pack a name.'];
  $found = false;
  foreach ($d['packs'] as &$p){
    if (($p['id'] ?? '') !== $row['id']) continue;
    $row['sent'] = (int)($p['sent'] ?? 0);
    $row['last'] = (string)($p['last'] ?? '');
    $p = $row;
    $found = true;
    break;
  }
  unset($p);
  if (!$found) $d['packs'][] = $row;
  lib_save($d);
  return [$row, ''];
}

function lib_delete_pack($id){
  $d = lib_load();
  $before = count($d['packs']);
  $d['packs'] = array_values(array_filter($d['packs'], fn($p) => ($p['id'] ?? '') !== $id));
  if (count($d['packs']) === $before) return false;
  lib_save($d);
  return true;
}

// ---------------------------------------------------------------- the send log

function lib_sends_path(){ return DATA_DIR . '/library-sends.json'; }

function lib_sends(){
  $f = lib_sends_path();
  $l = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
  return is_array($l) ? $l : [];
}

function lib_log_send($row){
  $l = lib_sends();
  $l[] = $row;
  if (count($l) > LIB_SENDS_CAP) $l = array_slice($l, -LIB_SENDS_CAP);
  file_put_contents(lib_sends_path(), json_encode($l, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
}

// counts on the documents and the pack, so the library can say "sent 9 times, last Tuesday"
function lib_bump_sent($docIds, $packId = ''){
  $d = lib_load();
  $today = date('Y-m-d');
  foreach ($d['docs'] as &$x){
    if (in_array(($x['id'] ?? ''), (array)$docIds, true)){
      $x['sent'] = (int)($x['sent'] ?? 0) + 1;
      $x['last'] = $today;
    }
  }
  unset($x);
  if ($packId !== ''){
    foreach ($d['packs'] as &$p){
      if (($p['id'] ?? '') === $packId){
        $p['sent'] = (int)($p['sent'] ?? 0) + 1;
        $p['last'] = $today;
      }
    }
    unset($p);
  }
  lib_save($d);
}

function lib_sends_for_doc($id, $limit = 8){
  $out = [];
  foreach (array_reverse(lib_sends()) as $r){
    if (in_array($id, (array)($r['doc_ids'] ?? []), true)) $out[] = $r;
    if (count($out) >= $limit) break;
  }
  return $out;
}

// ---------------------------------------------------------------- merge fields

function lib_tokens($text, $ctx = []){
  $first = trim((string)($ctx['first_name'] ?? ''));
  $full  = trim((string)($ctx['client_name'] ?? ''));
  if ($first === '' && $full !== ''){ $bits = preg_split('/\s+/', $full); $first = $bits[0]; }
  if ($first === '') $first = 'there';
  $map = [
    '{{first_name}}'  => $first,
    '{{client_name}}' => $full !== '' ? $full : $first,
    '{{address}}'     => (string)($ctx['address'] ?? ''),
    '{{brand}}'       => (string)($ctx['brand'] ?? 'Wallaby Homes'),
    '{{phone}}'       => (string)($ctx['phone'] ?? ''),
    '{{date}}'        => (string)($ctx['date'] ?? ''),
  ];
  return strtr((string)$text, $map);
}

// ---------------------------------------------------------------- the email itself

// The branded shell, in the portal's own colours rather than the old blue.
function lib_email_html($brandName, $sub, $innerHtml, $cta = null, $note = ''){
  $btn = '';
  if ($cta && ($cta[0] ?? '') !== ''){
    $btn = '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:22px auto 6px"><tr>'
         . '<td style="border-radius:9px;background:#2c6437"><a href="' . esc($cta[0]) . '" style="display:inline-block;padding:13px 26px;color:#ffffff;font-weight:700;text-decoration:none;font-family:Arial,sans-serif">'
         . esc($cta[1] ?? 'Open') . '</a></td></tr></table>';
  }
  return '<!DOCTYPE html><html><body style="margin:0;padding:0;background:#f2efe9">'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:26px 12px">'
    . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:14px;overflow:hidden">'
    . '<tr><td style="background:#1b2a22;padding:22px 28px;font-family:Arial,Helvetica,sans-serif">'
    . '<div style="color:#f6f2ea;font-size:21px;font-weight:800">' . esc($brandName) . '</div>'
    . ($sub !== '' ? '<div style="color:#b7c3b4;font-size:13px;margin-top:3px">' . esc($sub) . '</div>' : '')
    . '</td></tr>'
    . '<tr><td style="font-size:0;line-height:5px;height:5px">'
    . '<span style="display:inline-block;width:25%;height:5px;background:#2c6437"></span>'
    . '<span style="display:inline-block;width:25%;height:5px;background:#d8b878"></span>'
    . '<span style="display:inline-block;width:25%;height:5px;background:#b08850"></span>'
    . '<span style="display:inline-block;width:25%;height:5px;background:#1b2a22"></span></td></tr>'
    . '<tr><td style="padding:26px 28px;font-family:Georgia,serif;color:#23271f;font-size:16px;line-height:1.6">' . $innerHtml . $btn
    . ($note !== '' ? '<p style="font-family:Arial,sans-serif;font-size:12.5px;color:#6b6f64;margin-top:18px">' . esc($note) . '</p>' : '')
    . '</td></tr></table></td></tr></table></body></html>';
}

// Sends one email with any number of PDF attachments.
// $attach = list of ['path'=>..., 'name'=>...]. Returns true on handover to SMTP or mail().
function lib_mail($to, $subject, $htmlInner, $plain, $attach = [], $o = []){
  $brand = $o['brand'] ?? 'Wallaby Homes';
  $from = (defined('PORTAL_SMTP_FROM') && PORTAL_SMTP_FROM !== '') ? PORTAL_SMTP_FROM : 'winston@wallabyhomes.com';
  $replyto = $o['replyto'] ?? 'info@wallabyhomes.com';
  $html = lib_email_html($brand, (string)($o['sub'] ?? ''), $htmlInner, $o['cta'] ?? null, (string)($o['note'] ?? ''));

  $bAlt = 'alt-' . bin2hex(random_bytes(8));
  $bMix = 'mix-' . bin2hex(random_bytes(8));
  $alt = "--$bAlt\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $plain . "\r\n\r\n"
       . "--$bAlt\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $html . "\r\n\r\n--$bAlt--\r\n";

  $real = [];
  foreach ((array)$attach as $a){
    $p = (string)($a['path'] ?? '');
    if ($p !== '' && is_file($p)) $real[] = $a;
  }

  if (!$real){
    $body = $alt;
    $ctype = 'multipart/alternative; boundary="' . $bAlt . '"';
  } else {
    $body = "--$bMix\r\nContent-Type: multipart/alternative; boundary=\"$bAlt\"\r\n\r\n" . $alt . "\r\n";
    foreach ($real as $a){
      $name = (string)($a['name'] ?? basename($a['path']));
      $name = str_replace(['"', "\r", "\n"], '', $name);
      $body .= "--$bMix\r\nContent-Type: application/pdf; name=\"$name\"\r\n"
             . "Content-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$name\"\r\n\r\n"
             . chunk_split(base64_encode((string)file_get_contents($a['path'])));
    }
    $body .= "--$bMix--\r\n";
    $ctype = 'multipart/mixed; boundary="' . $bMix . '"';
  }

  $hdrs = "From: " . $brand . " <" . $from . ">\r\n"
    . "Reply-To: " . $replyto . "\r\n"
    . "MIME-Version: 1.0\r\n"
    . "Content-Type: " . $ctype . "\r\n"
    . "Message-ID: <" . bin2hex(random_bytes(12)) . "@wallabyhomes.com>\r\n"
    . "Date: " . date('r') . "\r\n"
    . "X-Mailer: WallabyPortal";

  if (defined('PORTAL_SMTP_HOST') && defined('PORTAL_SMTP_PASS') && PORTAL_SMTP_HOST !== '' && PORTAL_SMTP_PASS !== ''){
    return portal_smtp_send($to, $subject, $body, $hdrs, $from);
  }
  return @mail($to, $subject, $body, $hdrs, '-f' . $from);
}

// The attachment name a client sees: the document's title, not the stored filename.
function lib_attach_name($doc){
  $t = trim((string)($doc['title'] ?? 'Document'));
  $t = preg_replace('/[^A-Za-z0-9 \-]+/', '', $t);
  $t = trim(preg_replace('/\s+/', '-', $t), '-');
  if ($t === '') $t = 'Document';
  return $t . '.pdf';
}

// ---------------------------------------------------------------- copy onto the client's page

// Puts the documents into a section on the job, creating it if it is not there, and never
// adding the same title twice. Caller saves the job.
function lib_copy_to_job(&$job, $docs, $sectionName = 'Brochures'){
  $added = [];
  if (!$docs) return $added;
  $si = -1;
  foreach (($job['sections'] ?? []) as $i => $sc){
    if (strcasecmp((string)($sc['name'] ?? ''), $sectionName) === 0){ $si = $i; break; }
  }
  if ($si < 0){
    $job['sections'][] = ['id' => bin2hex(random_bytes(4)), 'name' => $sectionName, 'items' => [], 'vis' => 'client'];
    $si = count($job['sections']) - 1;
  }
  $fdir = DATA_DIR . '/' . $job['slug'] . '/files';
  if (!is_dir($fdir)) @mkdir($fdir, 0755, true);

  foreach ($docs as $doc){
    $src = lib_doc_path($doc);
    if ($src === '') continue;
    $label = (string)($doc['title'] ?? 'Document');
    $have = false;
    foreach (($job['sections'][$si]['items'] ?? []) as $it){
      if (strcasecmp((string)($it['label'] ?? ''), $label) === 0) $have = true;
    }
    if ($have) continue;
    $fn = stored_filename($fdir, lib_attach_name($doc));
    if (!@copy($src, "$fdir/$fn")) continue;
    @chmod("$fdir/$fn", 0644);
    $job['sections'][$si]['items'][] = [
      'file'  => $fn,
      'label' => $label,
      'rev'   => '',
      'date'  => date('M j, Y'),
      'size'  => (int)filesize("$fdir/$fn"),
      'type'  => item_kind('pdf'),
    ];
    $added[] = $label;
  }
  return $added;
}

// ---------------------------------------------------------------- who we can send to

// Every job that has a client email saved, newest first, for the recipient picker.
function lib_recipients(){
  $out = [];
  foreach (jobs_index() as $row){
    $slug = (string)($row['slug'] ?? '');
    if ($slug === '') continue;
    $job = load_job($slug);
    if (!$job) continue;
    $em = trim((string)($job['client_email'] ?? ''));
    if ($em === '' || !filter_var($em, FILTER_VALIDATE_EMAIL)) continue;
    $out[] = [
      'slug'  => $slug,
      'job'   => (string)($job['name'] ?? $slug),
      'name'  => (string)($job['client'] ?? ''),
      'email' => $em,
      'brand' => (string)($job['brand'] ?? 'homes'),
    ];
  }
  return $out;
}

} // function_exists guard
