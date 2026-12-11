<?php
// IV1 (10 Dec 2026): interview links sent before IV1 were portal.wallabyhomes.com/v/CODE. The web server sends any
// address it does not know here, so pass those on to v.php, which checks the code. Nothing else changes.
$ivp = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
if (preg_match('#^/v/([A-Za-z0-9]{4,12})/?$#', $ivp, $ivm)){ header('Location: /v.php?c=' . strtoupper($ivm[1]), true, 302); exit; }
// Someone opened /portal/ with no job name - send them to the main site.
header('Location: https://wallabyhomes.com/', true, 302);
exit;
