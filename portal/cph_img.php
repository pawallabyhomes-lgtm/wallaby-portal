<?php
// cph_img.php - pack CP2a (3 Nov 2026): serves a brand's default photo uploaded on Setup > Client portal. The photos sit
// in data/client_home/ (the data folder is never served directly). Only someone signed in to the office, or someone who
// has opened a job page (client, team, inspector), gets one; only names the upload step makes are served.
require_once __DIR__ . '/lib.php';
if (!function_exists('cph_brand_ok') && is_file(__DIR__ . '/cph_lib.php')) require_once __DIR__ . '/cph_lib.php';
$deny = function($code){ http_response_code($code); header('Content-Type: text/plain; charset=utf-8'); exit($code === 403 ? 'Not allowed.' : 'Not found.'); };
$f = (string)($_GET['f'] ?? '');
if (!function_exists('cph_hero_name_ok') || !cph_hero_name_ok($f)) $deny(404);
portal_session();
$ok = is_admin() || !empty($_SESSION['wp_files']);
session_write_close();
if (!$ok) $deny(403);
$p = cph_hero_dir() . '/' . $f;
if (!is_file($p)) $deny(404);
header('Content-Type: image/jpeg');
header('Content-Length: ' . filesize($p));
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: default-src \'none\'');
header('Cache-Control: private, max-age=86400');
readfile($p);
