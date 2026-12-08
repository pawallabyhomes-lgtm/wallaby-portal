<?php
// sv_cal.php - Pack SV1 (2026-10-07): the private calendar feed of site visits.
// Apple Calendar (iPhone, Mac, iCloud) and Google Calendar subscribe to  webcal://wallabyhomes.com/portal/sv_cal.php?k=<key>
// No login: the key is the password, so it lives outside every website (wallaby-secure/sitevisit-cal-key.php) and a
// wrong or missing key gets the same 404 as a page that is not there. "Make a new link" on Site visits changes it.
//   sv_cal.php?k=<key>             every booked visit (from 30 days ago) and the times still held open
//   sv_cal.php?k=<key>&one=<id>    one visit as an invite (the email's "Add to calendar" when no calendar is subscribed)
require_once __DIR__ . '/lib.php';
if (!function_exists('sv_enabled') || !sv_enabled() || !sv_key_ok((string)($_GET['k'] ?? ''))){
  http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('Not found.');
}
if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
try { sv_sync(); } catch (Throwable $e){ }
$one = (string)($_GET['one'] ?? '');
header('Content-Type: text/calendar; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
if ($one !== ''){
  foreach (sv_requests() ?? [] as $r) foreach ($r['bookings'] as $b) if (sv_uid($b['key']) === $one || $b['key'] === $one){
    header('Content-Disposition: attachment; filename="site-visit.ics"');
    echo sv_ics_one($b, $r, 'PUBLISH'); exit;
  }
  http_response_code(404); exit;
}
header('Content-Disposition: inline; filename="wallaby-site-visits.ics"');
echo sv_ics_feed();
sv_feed_seen();
