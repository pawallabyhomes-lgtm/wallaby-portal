<?php
// cph_ics.php - pack CP2a (3 Nov 2026): "Add to my calendar" on the client home. The job's dated Schedule as a calendar
// file (.ics): every task and milestone with a date, as all-day events, named the way the client's page names them.
// Who may have it: exactly who may see the Schedule on the job page. That is the client or the project team (the
// session flags job.php sets when they open their page, the same ones cfile.php checks), or an office login that may
// open this job (user_can_open_job, as admin.php checks: sales only their own jobs). Anyone else, including an inspector,
// gets "not allowed". No address, no prices, no names of people.
require_once __DIR__ . '/lib.php';
if (!function_exists('cph_brand_ok') && is_file(__DIR__ . '/cph_lib.php')) require_once __DIR__ . '/cph_lib.php';

$deny = function($code, $msg){ http_response_code($code); header('Content-Type: text/plain; charset=utf-8'); header('X-Content-Type-Options: nosniff'); exit($msg); };
$slug = (string)($_GET['j'] ?? '');
if (!function_exists('valid_slug') || !valid_slug($slug)) $deny(404, 'Not found.');
portal_session();
$flags = $_SESSION['wp_files'][$slug] ?? null;
$page = is_array($flags) && (!empty($flags['c']) || !empty($flags['t']) || !empty($flags['o']));   // opened the job page as its client or team
$office = is_admin();
session_write_close();
$job = load_job($slug);
if (!$job){ if ($page || $office) $deny(404, 'Not found.'); $deny(403, 'Open your project page first, then press Add to my calendar again.'); }
if ($office && !$page && !(function_exists('user_can_open_job') && user_can_open_job($job))) $deny(403, 'This job is not one of yours.');
if (!$page && !$office) $deny(403, 'Open your project page first, then press Add to my calendar again.');
if (function_exists('acc_job_closed_to') && acc_job_closed_to($job, function_exists('current_user') ? current_user() : null)) $deny(404, 'Not found.');   // ARC1: an archived job is locked
if (!function_exists('cph_tasks')) $deny(404, 'Not found.');

$brand = function_exists('job_brand') ? (string)(job_brand($job)['name'] ?? 'Wallaby') : 'Wallaby';
$names = [];
if (cph_brand_ok($job)){ [$stops] = cph_stops(cph_home($job), cph_tasks($job)); foreach ($stops as $s) if ($s['id'] !== '') $names[$s['id']] = $s['label']; }
$host = (string)(parse_url(defined('PORTAL_BASE_URL') ? PORTAL_BASE_URL : '', PHP_URL_HOST) ?: 'portal.wallabyhomes.com');
$esc = fn($s) => str_replace(["\\", ";", ",", "\r\n", "\n", "\r"], ["\\\\", "\\;", "\\,", "\\n", "\\n", ""], (string)$s);
$fold = function($line){   // lines longer than 75 bytes go on as continuation lines (RFC 5545)
  $out = ''; $cur = '';
  foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) as $ch){
    if (strlen($cur . $ch) > 74){ $out .= $cur . "\r\n "; $cur = ''; }
    $cur .= $ch;
  }
  return $out . $cur . "\r\n";
};
$now = gmdate('Ymd\THis\Z');
$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Wallaby//Client portal CP2a//EN\r\nCALSCALE:GREGORIAN\r\nMETHOD:PUBLISH\r\n";
$ics .= $fold('X-WR-CALNAME:' . $esc($brand . ': your project'));
foreach (cph_tasks($job) as $t){
  if ($t['start'] === '') continue;
  $end = (new DateTimeImmutable($t['end'] . ' 00:00:00', cph_tz()))->modify('+1 day')->format('Ymd');
  $name = $names[$t['id']] ?? $t['title'];
  $uid = $slug . '-' . ($t['id'] !== '' ? $t['id'] : 'row' . $t['i'] . '-' . substr(md5($t['title']), 0, 8)) . '@' . $host;
  $ics .= "BEGIN:VEVENT\r\n" . $fold('UID:' . $uid) . 'DTSTAMP:' . $now . "\r\n"
    . 'DTSTART;VALUE=DATE:' . str_replace('-', '', $t['start']) . "\r\n" . 'DTEND;VALUE=DATE:' . $end . "\r\n"
    . $fold('SUMMARY:' . $esc($name . ' (' . $brand . ')'))
    . $fold('DESCRIPTION:' . $esc(($t['status'] === 'done' ? 'Done. ' : ($t['status'] === 'now' ? 'Happening now. ' : '')) . 'From your project page. Dates can move; your page always has the latest.'))
    . "TRANSP:TRANSPARENT\r\nEND:VEVENT\r\n";
}
$ics .= "END:VCALENDAR\r\n";
$file = strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $brand)) . '-schedule.ics';
header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $file . '"');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
echo $ics;
