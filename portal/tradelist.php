<?php
// tradelist.php - change TX1 (9 Dec 2026): the ONE trade list, for anyone to read.
//
//   GET https://portal.wallabyhomes.com/tradelist.php     -> {version, groups (View A), stages (View B), trades}
//
// The website's trade partner form (wallabyhomes.com/subcontractors.html) draws its trade chips from this, so the
// website and the portal read the same file (trades.json) and can never drift apart. Read only, no sign-in, nothing
// private in it. Browsers on wallabyhomes.com may read it from their own page (CORS).
require_once __DIR__ . '/tradelist_lib.php';

$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
header('Vary: Origin');   // the answer is cached in public, and the CORS header depends on who asks
if (in_array($origin, ['https://wallabyhomes.com', 'https://www.wallabyhomes.com'], true)){
  header('Access-Control-Allow-Origin: ' . $origin);
  header('Access-Control-Allow-Methods: GET');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS'){ http_response_code(204); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET'){ http_response_code(405); header('Allow: GET'); exit; }

$d = tl_public();
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');
if (!$d['trades']){ http_response_code(503); header('Cache-Control: no-store'); echo json_encode(['ok' => false, 'error' => 'The trade list is not available right now.']); exit; }
header('Cache-Control: public, max-age=300');
echo json_encode(['ok' => true] + $d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
