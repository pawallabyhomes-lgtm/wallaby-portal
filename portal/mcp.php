<?php
// mcp.php - change API1 (9 Dec 2026): the portal's Claude connector. A remote MCP server, Streamable HTTP, JSON answers.
// Add it in Claude: Customize > Connectors > Add custom connector, URL https://portal.wallabyhomes.com/mcp.php,
// sign-in method "API key", sent as "Authorization: Bearer", with the key from Logins > Claude connector.
// What it may do and the safety rules: mcp_lib.php.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/mcp_lib.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
$json = function($code, $body, array $extra = []){
  http_response_code($code);
  foreach ($extra as $h) header($h);
  if ($body === null){ exit; }
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  exit;
};

if (!mcp_on()) $json(404, ['error' => 'Not found.']);

// A browser page that sends an Origin header must be ours or Claude's (no other web page may drive this with a key).
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
if ($origin !== ''){
  $host = strtolower((string)parse_url($origin, PHP_URL_HOST));
  $mine = strtolower((string)parse_url(defined('PORTAL_BASE_URL') ? PORTAL_BASE_URL : '', PHP_URL_HOST));
  if (!in_array($host, array_filter([$mine, 'claude.ai', 'claude.com']), true)) $json(403, ['error' => 'Forbidden origin.']);
}

$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
$sent = preg_match('/^Bearer\s+(\S+)$/i', trim($auth), $m) ? $m[1] : '';
if (!mcp_key_ok($sent)){
  usleep(250000);
  $json(401, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => 'Unauthorized: add the connector key from the portal (Logins > Claude connector) as an API key, sent as Authorization: Bearer.']],
        ['WWW-Authenticate: Bearer realm="Wallaby portal"']);
}

$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'DELETE') $json(204, null);                              // ending a session: nothing is kept, so nothing to end
if ($method !== 'POST') $json(405, ['error' => 'Use POST.'], ['Allow: POST, DELETE']);   // no event stream here

if (!mcp_rate_ok()) $json(429, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32002, 'message' => 'Too many calls this minute. Wait a moment.']], ['Retry-After: 30']);
mcp_touch();

$raw = (string)file_get_contents('php://input', false, null, 0, MCP_MAX_BODY + 1);
if (strlen($raw) > MCP_MAX_BODY) $json(413, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Request too large.']]);
$msg = json_decode($raw, true);
if (!is_array($msg)) $json(400, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']]);

// the connector acts as Claude, with the owner's reach; no browser session is started or read
$GLOBALS['WT_ACTOR'] = ['id' => 'api', 'name' => 'Claude', 'first' => 'Claude', 'role' => 'owner'];

if (array_is_list($msg)){   // a batch (the 2025-03-26 version allows them)
  if (!$msg || count($msg) > 20) $json(400, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Invalid batch']]);
  $out = [];
  foreach ($msg as $one){ $r = mcp_handle($one); if ($r !== null) $out[] = $r; }
  if (!$out) $json(202, null);
  $json(200, $out);
}
$r = mcp_handle($msg);
if ($r === null) $json(202, null);
$json(200, $r);
