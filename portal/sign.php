<?php
require_once __DIR__ . '/lib.php';
require_admin();
$job = load_job($_GET['j'] ?? '');
if (!$job){ exit('Job not found.'); }
if (function_exists('user_can_open_job') && !user_can_open_job($job)){ http_response_code(403); exit(!empty($job['archived']) ? 'This job is archived. Only an owner login can open it or bring it back.' : 'This job is not yours to open.'); }   // ARC1
$b = job_brand($job);
$isPermit = ($_GET['t'] ?? '') === 'permit';
if ($isPermit && empty($job['permitkey'])){ $job['permitkey'] = bin2hex(random_bytes(3)); save_job($job); }
$url = PORTAL_BASE_URL . '/' . $job['slug'] . ($isPermit ? '?p=' . $job['permitkey'] : '');
$short = preg_replace('#^https?://#', '', $url);
$title = $isPermit ? 'SCAN FOR PROJECT PERMITTING' : 'SCAN FOR THIS PROJECT';
$sub = $isPermit ? 'Permitted plans &nbsp;&bull;&nbsp; Approvals &nbsp;&bull;&nbsp; Inspection documents' : 'Plans &nbsp;&bull;&nbsp; Photos &nbsp;&bull;&nbsp; Schedule &nbsp;&bull;&nbsp; Documents';
$stripB = $isPermit ? 'PERMITTED DOCUMENTS - ALWAYS THE CURRENT SET' : 'BUILD FROM THE LATEST REVISION ONLY';
$stripS = $isPermit ? 'For inspection and permitting review. When documents are updated, this same code opens the new set.' : 'This page always has the current set. When plans change, this same code gets the new files.';
?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>QR Sign - <?=esc($job['name'])?></title>
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:Helvetica,Arial,sans-serif;background:#777;color:#111;display:flex;flex-direction:column;align-items:center;padding:20px}
.tools{margin-bottom:14px}
.tools button{padding:10px 18px;font-size:15px;font-weight:700;border:0;border-radius:8px;background:#111;color:#fff;cursor:pointer}
.page{width:8.5in;height:11in;background:#fff;padding:.4in;display:flex}
.frame{flex:1;border:4px solid #111;display:flex;flex-direction:column}
.head{border-bottom:3px double #111;padding:.32in .4in;display:flex;justify-content:space-between;align-items:center;gap:.3in}
.head .co{font-size:20pt;font-weight:800;letter-spacing:3px}
.head .addr{font-size:13pt;font-weight:600;text-align:right;letter-spacing:.5px}
.head .addr .lbl{font-size:9.5pt;color:#333;letter-spacing:1.5px}
.mid{flex:1;display:flex;flex-direction:column;align-items:center;justify-content:flex-start;text-align:center;padding:.42in .2in .2in}
h2{font-size:30pt;font-weight:800;letter-spacing:2px}
.sub{font-size:12.5pt;color:#333;margin-top:10px;letter-spacing:.5px}
.qrbox{margin-top:.4in;border:2px solid #111;outline:1px solid #111;outline-offset:5px;padding:.25in;background:#fff}
.url{font-family:Menlo,Consolas,monospace;font-size:14pt;font-weight:700;margin-top:.28in}
.bot{border-top:3px double #111;display:flex}
.bot .cell{padding:.22in .35in;flex:1}
.bot .cell + .cell{border-left:1px solid #111;flex:0 0 2.7in;display:flex;flex-direction:column;justify-content:center}
.bot b{font-size:12.5pt;letter-spacing:.8px}
.bot .small{font-size:10pt;color:#333;margin-top:5px;line-height:1.5}
.bot .ph{font-size:15pt;font-weight:800;margin-top:4px}
.bot .lbl{font-size:9.5pt;color:#333;letter-spacing:1.5px;text-transform:uppercase}
@media print{
  @page{size:letter portrait;margin:.35in}
  html,body{margin:0;padding:0;background:#fff}
  body{display:block}
  .tools{display:none}
  .page{width:100%;height:9.3in;padding:0;margin:0;overflow:hidden;page-break-inside:avoid;page-break-after:avoid}
}
</style>
</head>
<body>
<div class="tools"><button onclick="window.print()">Print this sign</button></div>
<div class="page"><div class="frame">
  <div class="head">
    <div class="co"><?=strtoupper(esc($b['name']))?></div>
    <div class="addr"><span class="lbl"><?=$isPermit ? 'PERMITTING' : 'JOB SITE'?></span><br><?=esc($job['name'])?></div>
  </div>
  <div class="mid">
    <h2><?=$title?></h2>
    <div class="sub"><?=$sub?></div>
    <div class="qrbox"><div id="qr"></div></div>
    <div class="url"><?=esc($short)?></div>
  </div>
  <div class="bot">
    <div class="cell"><b><?=$stripB?></b><div class="small"><?=$stripS?></div></div>
    <div class="cell"><div class="lbl">Questions? Call or text</div><div class="ph"><?=esc($b['phone'])?></div></div>
  </div>
</div></div>
<script src="qrcode.min.js"></script>
<script>
new QRCode(document.getElementById('qr'), {text: <?=json_encode($url)?>, width: 360, height: 360, colorDark: '#111111', correctLevel: QRCode.CorrectLevel.H});
</script>
</body>
</html>
