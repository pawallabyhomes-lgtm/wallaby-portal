<?php
// test rig router: mirrors the live Caddy setup (portal at the root, /<slug> -> job.php?j=<slug>, data/tests/tools denied)
$u = parse_url($_SERVER['REQUEST_URI']); $p = $u['path']; $doc = __DIR__ . '/var/www/portal';
if (preg_match('#^/(data|tests|tools)(/|$)|/\.|\.(bak[^/]*|old|orig|sql|log|zip|tar\.gz)$#', $p)){ http_response_code(403); echo 'denied'; return true; }
if ($p === '/') { header('Location: /admin.php'); return true; }
if ($p === '/rigas'){ chdir($doc); require $doc . '/lib.php'; $u = user_by_email((string)($_GET['e'] ?? '')); if (!$u){ echo 'no user'; return true; } portal_session(); session_regenerate_id(true); $_SESSION = []; portal_login_user($u); echo 'as ' . $u['role']; return true; }
if ($p === '/rigcsrf'){ chdir($doc); require $doc . '/lib.php'; portal_session(); echo csrf_token(); return true; }
if (preg_match('#^/([a-z0-9][a-z0-9-]*)/?$#', $p, $m) && !is_file($doc . $p)){ $_GET['j'] = $m[1]; $_REQUEST['j'] = $m[1]; $_SERVER['SCRIPT_NAME'] = '/job.php'; chdir($doc); require $doc . '/job.php'; return true; }
if (is_file($doc . $p)){ if (str_ends_with($p, '.php')){ $_SERVER['SCRIPT_NAME'] = $p; $_SERVER['PHP_SELF'] = $p; chdir($doc); require $doc . $p; return true; } $ext = pathinfo($p, PATHINFO_EXTENSION); $types = ['css' => 'text/css', 'js' => 'text/javascript', 'png' => 'image/png', 'svg' => 'image/svg+xml', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'pdf' => 'application/pdf']; header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream')); readfile($doc . $p); return true; }
http_response_code(404); echo 'rig 404';
