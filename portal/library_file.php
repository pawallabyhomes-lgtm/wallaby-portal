<?php
// library_file.php (v3.3) - the only way a library PDF is served.
//
// The files live in data/library/, and data/ is denied by its own .htaccess, so nothing in the
// library is reachable from the web except through here, signed in. Clients never use this
// address: what they get is the attachment on the email, and the copy that lands in a folder
// on their own job page.
//
//   library_file.php?id=d_xxxx        opens it in the browser
//   library_file.php?id=d_xxxx&dl=1   downloads it

require_once __DIR__ . '/library_lib.php';

portal_session();
require_admin();

$doc = lib_doc((string)($_GET['id'] ?? ''));
if (!$doc){ http_response_code(404); exit('Not found.'); }

$path = lib_doc_path($doc);
if ($path === ''){ http_response_code(404); exit('That document is listed but its file is missing from the library folder.'); }

$name = lib_attach_name($doc);
$disp = !empty($_GET['dl']) ? 'attachment' : 'inline';

header('Content-Type: application/pdf');
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . $disp . '; filename="' . $name . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');
readfile($path);
