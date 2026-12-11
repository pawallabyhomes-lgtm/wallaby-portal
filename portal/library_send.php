<?php
// library_send.php (v3.3) - the one place a library document or a pack goes out from.
//
// Called by the Library and Packs screens, and by the "Send documents" card the library layer
// adds to a job. It never touches the existing invite or the existing update email: those still
// run through admin.php exactly as they did.
//
// POST:
//   csrf        required
//   pack        a pack id, or blank
//   docs[]      document ids (a pack seeds them, you can tick more or fewer)
//   to_mode     job | email
//   job         a job slug            (to_mode=job)
//   to_email    a typed address       (to_mode=email)
//   to_name     a name for that address, optional
//   subject     required
//   body        the message, simple html
//   test        1 = send it to info@wallabyhomes.com instead, nothing is logged against the client
//   copy        1 = also put the documents on the client's page (only means anything with a job)
//   back        where to return to, a portal page
//
// Always redirects back with ?lib_msg= so every screen reports the same way.

require_once __DIR__ . '/library_lib.php';

portal_session();
require_admin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST'){ header('Location: library.php'); exit; }
csrf_check();

// Where we go afterwards. Only ever a page inside the portal.
$back = (string)($_POST['back'] ?? 'library.php');
if (!preg_match('~^[a-z0-9_]+\.php(\?[A-Za-z0-9_\-=&%\.]*)?$~', $back)) $back = 'library.php';

function lib_back($back, $msg){
  $sep = strpos($back, '?') === false ? '?' : '&';
  header('Location: ' . $back . $sep . 'lib_msg=' . rawurlencode($msg));
  exit;
}

// ---------------------------------------------------------------- what is going

$packId = trim((string)($_POST['pack'] ?? ''));
$pack = $packId !== '' ? lib_pack($packId) : null;
if ($packId !== '' && !$pack) lib_back($back, 'That pack is not there any more. Nothing was sent.');

$docIds = array_values(array_filter((array)($_POST['docs'] ?? []), 'is_string'));
if (!$docIds && $pack) $docIds = (array)($pack['docs'] ?? []);
$docs = lib_docs_by_ids($docIds);
$docIds = array_map(fn($d) => $d['id'], $docs);

$total = lib_total_size($docs);
if ($total > LIB_MAX_ATTACH){
  lib_back($back, 'That is ' . human_size($total) . ' of attachments and the limit is ' . human_size(LIB_MAX_ATTACH) . '. Take one off and send the rest.');
}

// ---------------------------------------------------------------- who it goes to

$isTest = !empty($_POST['test']);
$mode = ($_POST['to_mode'] ?? 'job') === 'email' ? 'email' : 'job';
$job = null;
$toEmail = '';
$toName = '';
$brandName = 'Wallaby Homes';
$ctx = ['brand' => 'Wallaby Homes', 'phone' => '629-231-1117'];

if ($mode === 'job'){
  $slug = (string)($_POST['job'] ?? '');
  if (!valid_slug($slug)) lib_back($back, 'That job does not look right. Nothing was sent.');
  $job = load_job($slug);
  if (!$job) lib_back($back, 'That job is not there any more. Nothing was sent.');
  if (function_exists('user_can_open_job') && !user_can_open_job($job)) lib_back($back, 'That job is not yours to open. Nothing was sent.');   // ARC1: an archived job is the owner's only (and Sales, its own jobs)
  $toEmail = trim((string)($job['client_email'] ?? ''));
  $toName = trim((string)($job['client'] ?? ''));
  $bd = job_brand($job);
  $brandName = (string)($bd['name'] ?? 'Wallaby Homes');
  $ctx = [
    'client_name' => $toName,
    'address'     => (string)($job['name'] ?? ''),
    'brand'       => $brandName,
    'phone'       => (string)($bd['phone'] ?? '629-231-1117'),
  ];
  if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)){
    lib_back($back, 'There is no client email saved on that job yet. Add it under Job details, then send.');
  }
} else {
  $toEmail = trim((string)($_POST['to_email'] ?? ''));
  $toName = trim((string)($_POST['to_name'] ?? ''));
  if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)){
    lib_back($back, 'That email address does not look right. Nothing was sent.');
  }
  if ($pack && ($pack['brand'] ?? 'both') === 'pools') $brandName = 'Wallaby Pools';
  $ctx = ['client_name' => $toName, 'brand' => $brandName, 'phone' => '629-231-1117'];
}

// ---------------------------------------------------------------- what it says

$subject = trim(mb_substr((string)($_POST['subject'] ?? ''), 0, 200));
$bodyRaw = mb_substr((string)($_POST['body'] ?? ''), 0, 8000);
if ($subject === '' && $pack) $subject = (string)($pack['subject'] ?? '');
if (trim($bodyRaw) === '' && $pack) $bodyRaw = (string)($pack['body'] ?? '');
$tc1Raw = [$subject, $bodyRaw];   // TC1: the words before the client's name goes in, for Client 2's copy
$subject = lib_tokens($subject, $ctx);
$html = lib_tokens(invite_clean_html($bodyRaw), $ctx);

if ($subject === '' || trim(strip_tags($html)) === ''){
  lib_back($back, 'Add a subject and a message before sending.');
}
if (!$docs){
  lib_back($back, 'Pick at least one document. Nothing was sent.');
}

$attach = [];
foreach ($docs as $d){
  $p = lib_doc_path($d);
  if ($p === '') lib_back($back, 'The file for "' . ($d['title'] ?? 'a document') . '" is missing from the library folder. Nothing was sent.');
  $attach[] = ['path' => $p, 'name' => lib_attach_name($d)];
}

$plain = trim(preg_replace('/\n{3,}/', "\n\n",
  strip_tags(preg_replace('/<(br|\/p|\/div|\/li)\s*\/?\s*>/i', "\n", $html))));

$titles = array_map(fn($d) => (string)$d['title'], $docs);
$plain .= "\n\nAttached: " . implode(', ', $titles);

$cta = null;
if ($job && !empty($job['links']['client'])){
  [$job, $ch] = ensure_job_links($job);
  if ($ch) save_job($job);
  $url = short_url($job['links']['client'] ?? '');
  if ($url !== ''){
    $cta = [$url, 'Open your project page'];
    $plain .= "\n\nYour project page: " . $url;
  }
}

$sendTo = $isTest ? 'info@wallabyhomes.com' : $toEmail;
$sent = lib_mail($sendTo, ($isTest ? '[TEST] ' : '') . $subject, $html, $plain, $attach, [
  'brand'   => $brandName,
  'sub'     => $job ? (string)($job['name'] ?? '') : '',
  'cta'     => $cta,
  'replyto' => 'info@wallabyhomes.com',
]);

if (!$sent){
  lib_back($back, 'The email could not be sent just now. Try once more, and if it keeps failing tell Claude.');
}
$tc1Lib = ($mode === 'job' && $job && function_exists('tc1_library_also')) ? tc1_library_also($job, [$tc1Raw[0], $tc1Raw[1], implode(', ', array_map(fn($d) => (string)$d['title'], $docs))], $ctx, $attach, ['brand' => $brandName, 'sub' => (string)($job['name'] ?? ''), 'cta' => $cta, 'replyto' => 'info@wallabyhomes.com'], $isTest) : '';   // TC1: Client 2's own copy
if ($tc1Lib !== '') $toName = trim(($toName !== '' ? $toName : 'the client') . ' and ' . $tc1Lib);

// ---------------------------------------------------------------- after a real send

if ($isTest){
  lib_back($back, 'Test sent to info@wallabyhomes.com with ' . count($docs) . ' attached. The client got nothing.');
}

$copied = [];
if ($job && !empty($_POST['copy'])){
  $copied = lib_copy_to_job($job, $docs, 'Brochures');
  if ($copied) log_activity($job, 'upload', 'Put ' . implode(', ', $copied) . ' on the client page', 'You');
}
if ($job){
  $job['sends'] ??= [];
  $job['sends'][] = [
    'subject' => $subject,
    'body'    => $plain,
    'date'    => date('M j, Y g:i A'),
    'count'   => 1,
    'to'      => [($toName !== '' ? $toName : 'Client') . ' (' . implode(', ', $titles) . ')'],
  ];
  log_activity($job, 'send', 'Sent ' . implode(', ', $titles) . ' to ' . ($toName !== '' ? $toName : 'the client'), 'You');
  save_job($job);
}

lib_bump_sent($docIds, $pack ? $pack['id'] : '');
lib_log_send([
  'when'     => date('Y-m-d H:i'),
  'to'       => $toEmail,
  'name'     => $toName,
  'subject'  => $subject,
  'doc_ids'  => $docIds,
  'docs'     => $titles,
  'pack'     => $pack ? (string)$pack['name'] : '',
  'job'      => $job ? (string)$job['slug'] : '',
  'by'       => function_exists('portal_actor_name') ? portal_actor_name() : '',
]);

$who = $toName !== '' ? $toName : $toEmail;
$msg = 'Sent ' . count($docs) . ' document' . (count($docs) > 1 ? 's' : '') . ' to ' . $who . '.';
if ($copied) $msg .= ' A copy is on their page in Brochures.';
lib_back($back, $msg);
