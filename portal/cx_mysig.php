<?php
/* cx_mysig.php (pack CX4) - saves Winston's signature for contracts (drawn once in step 5, Contract documents).
   It goes on the contractor block of every agreement he releases, dated the day he releases it (his pick 2B).
   Owner only: the same permission as releasing a contract. POST only, with the page's session token. */
require_once __DIR__ . '/lib.php';
require_admin();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (function_exists('user_can') && !user_can('publish_quote')) { http_response_code(403); echo json_encode(['ok' => false, 'error' => 'Only the owner can save the contract signature.']); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { http_response_code(405); echo json_encode(['ok' => false, 'error' => 'POST only.']); exit; }
portal_session();
if (!hash_equals((string)($_SESSION['wp_csrf'] ?? 'x'), (string)($_POST['csrf'] ?? ''))) { http_response_code(400); echo json_encode(['ok' => false, 'error' => 'The page has expired. Reload it and try again.']); exit; }
if (is_file(__DIR__ . '/contract_lib.php')) require_once __DIR__ . '/contract_lib.php';   // loads cx_lib.php, which loads cx_sign.php
if (!function_exists('cx4_mysig_save')) { http_response_code(500); echo json_encode(['ok' => false, 'error' => 'The signing update is not installed.']); exit; }
$e = cx4_mysig_save((string)($_POST['sig'] ?? ''));
if ($e !== '') { http_response_code(400); echo json_encode(['ok' => false, 'error' => $e]); exit; }
if (function_exists('log_activity_global')) log_activity_global('Contract signature saved');
echo json_encode(['ok' => true, 'img' => cx4_datauri(cx4_mysig_path())]);
