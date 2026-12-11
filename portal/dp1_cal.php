<?php
// dp1_cal.php - pack DP1 (20 Nov 2026): the client's calendar subscription ("Add to my calendar", iPhone, Mac, Outlook
// or Google). A calendar app asks for this address on its own every so often, without signing in, so the address
// carries a token made from the job's client key (dp1_cal_token): anyone without the client's link cannot work it out,
// and a new client key gives a new address. What it holds is what cph_ics.php gives: the dated steps as all-day
// events, named the way the client's page names them. No address, no prices, no names of people. Read only.
require_once __DIR__ . '/lib.php';
$deny = function($code, $msg){ http_response_code($code); header('Content-Type: text/plain; charset=utf-8'); header('X-Content-Type-Options: nosniff'); exit($msg); };
if (!function_exists('dp1_on') || !dp1_on()) $deny(404, 'Not found.');
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) $deny(405, 'Not allowed.');
$slug = (string)($_GET['j'] ?? ''); $t = (string)($_GET['t'] ?? '');
if (!function_exists('valid_slug') || !valid_slug($slug) || !preg_match('/^[a-f0-9]{32}$/', $t)) $deny(404, 'Not found.');
$job = load_job($slug);
$want = $job ? dp1_cal_token($job) : '';
if ($want === '' || !hash_equals($want, $t)) $deny(404, 'Not found.');
if (function_exists('acc_job_archived') && acc_job_archived($job)) $deny(404, 'Not found.');   // ARC1: an archived job's calendar stops (a calendar app asks with no login, so nobody gets it)
$ics = dp1_ics($job);
header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: inline; filename="schedule.ics"');
header('Cache-Control: private, max-age=900');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;
echo $ics;
