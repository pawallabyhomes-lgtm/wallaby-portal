<?php
// v.php?c=<CODE> - the short link we email and text to a job applicant (IV1, 10 Dec 2026).
// Resolves the code to the applicant and sends them straight to the video recorder.
// It replaces wallabyhomes.com/v/CODE, which stopped working when the portal moved to its own address.
// Nothing else is exposed: a wrong code looks exactly like an expired one, so it cannot be used to test codes.

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/applicant_lib.php';

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('Cache-Control: private, no-store');

$c = $_GET['c'] ?? '';
$code = is_string($c) ? strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $c)) : '';
$ip = applicant_code_ip();
$a = ($code !== '' && applicant_code_try_ok($ip)) ? applicant_by_code($code) : null;
if ($a){
  $to = applicant_video_url($a);
  if ($to === '') $to = 'apply_video.php?t=' . rawurlencode((string)($a['token'] ?? ''));   // no base address set: stay on this site
  header('Location: ' . $to, true, 302); exit;
}
if ($code !== '') applicant_code_miss($ip);   // only a code that was tried counts towards the limit

// No code, unknown code, or expired: one honest page, never a hint about which.
http_response_code(404);
header('Content-Type: text/html; charset=UTF-8');
?><!doctype html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>This link has expired · Wallaby Homes</title>
<style>
body{margin:0;min-height:100vh;display:grid;place-items:center;background:#10120b;color:#f4f1e6;
 font-family:'Jost',-apple-system,BlinkMacSystemFont,Arial,sans-serif;padding:28px;text-align:center}
.w{max-width:420px;display:flex;flex-direction:column;gap:16px}
h1{font-family:'Cormorant Garamond',Georgia,serif;font-size:31px;font-weight:600;margin:0;line-height:1.1}
p{color:#c8c6bb;font-size:15.5px;line-height:1.6;margin:0}
a{display:block;background:#2c6437;color:#fff;text-decoration:none;padding:16px;border-radius:10px;font-size:17px;font-weight:500}
</style></head><body><div class="w">
<h1>This link has expired</h1>
<p>Interview links stay open for three weeks. If you still want the job, give us a call and we will send you a new one.</p>
<a href="tel:+16292311117">629-231-1117</a>
</div></body></html>
