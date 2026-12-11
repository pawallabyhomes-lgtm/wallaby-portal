<?php
// trades_sub.php - the subcontractor's page, opened from the link in their email (TRADES pack). No password: the link
// carries a 48-character token that matches one trade on one job; a new token is issued at each step and the old one
// stops working. Phone first. Before signing: read the agreement, upload missing paperwork, sign. After signing: the job
// card, scope, plans, signed PDF, site rules, "I'm done" with photos, the punch list, the final lien waiver.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/trades_lib.php';
if (!function_exists('load_partner') && is_file(__DIR__ . '/partner_lib.php')) require_once __DIR__ . '/partner_lib.php';
if (!function_exists('load_bid') && is_file(__DIR__ . '/bid_lib.php')) require_once __DIR__ . '/bid_lib.php';
tr_load_contract_libs();   // TR1.3: branded emails and the PDF engine (lib.php does not load them)

// The plans the sub may open: the files the bid request offered (bid pack gate), else every file in a folder the team can see.
function trades_sub_plans($job, $t){
  $out = [];
  if (!empty($t['bid']) && function_exists('load_bid') && function_exists('bid_file_path')){
    $r = load_bid($t['bid']);
    if ($r){ foreach (($r['files'] ?? []) as $i => $f){ $p = bid_file_path($r, $i); if ($p) $out[] = ['label' => (string)(($f['label'] ?? '') ?: ($f['file'] ?? 'Plan')), 'path' => $p]; } return $out; }
  }
  foreach (($job['sections'] ?? []) as $sec){
    if (!in_array($sec['vis'] ?? 'all', ['all', 'team'], true)) continue;
    if (function_exists('acc_can_see_folder') && !acc_can_see_folder($sec, 'team')) continue;   // CORE2: what the team page shows (a switched-off folder is the office's only)
    foreach (($sec['items'] ?? []) as $it){ $f = (string)($it['file'] ?? ''); if ($f === '' || !preg_match('/\.(pdf|png|jpe?g)$/i', $f)) continue; $p = sec_files_dir($job['slug'], $sec) . '/' . $f; if (is_file($p)) $out[] = ['label' => (string)(($it['label'] ?? '') ?: $f), 'path' => $p]; }
  }
  return $out;
}

$tok = (string)($_GET['t'] ?? $_POST['t'] ?? '');
[$job, $t] = trades_find_by_token($tok);
$lang = (($_GET['lang'] ?? $_POST['lang'] ?? '') === 'es' || (($_GET['lang'] ?? '') === '' && ($t['lang'] ?? 'en') === 'es')) ? 'es' : 'en';
$L = function($en, $es) use ($lang){ return $lang === 'es' ? $es : $en; };
$self = 'trades_sub.php?t=' . rawurlencode($tok) . ($lang === 'es' ? '&lang=es' : '');
$msg = ''; $err = '';

if ($job && $t && tr_partner_blocked($t)){ $job = null; $t = null; }   // TR1.3: v1.7, an Unapproved partner's link is switched off, the same as their bid links
$trArch = $job && function_exists('acc_job_archived') && acc_job_archived($job);   // ARC1: an archived job is locked, the sub's page too
if ($trArch){
  http_response_code(404);
  echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Wallaby</title></head><body style="font-family:Jost,Arial,sans-serif;background:#f6f2ea;color:#23271f;padding:40px 20px;text-align:center"><h2>' . htmlspecialchars($L('This job is closed', 'Este trabajo ya cerró'), ENT_QUOTES, 'UTF-8') . '</h2><p>' . htmlspecialchars($L('Questions? Text Winston.', '¿Preguntas? Mándele un texto a Winston.'), ENT_QUOTES, 'UTF-8') . '</p></body></html>';
  exit;
}
if (!$job || !$t){
  http_response_code(404);
  echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Wallaby</title></head><body style="font-family:Jost,Arial,sans-serif;background:#f6f2ea;color:#23271f;padding:40px 20px;text-align:center"><h2>This link has expired</h2><p>Each email you get from Wallaby carries a fresh link. Open the newest one, or text Winston and he will send another.</p></body></html>';
  exit;
}
$slug = $job['slug'];
$P = ($t['partner'] !== '' && function_exists('load_partner')) ? load_partner($t['partner']) : null;
$docs = trades_docs_status($P);
if (!$t['opened'] && in_array($t['stage'], ['contract_sent'], true)){ $t['opened'] = time(); trade_log($t, 'opened', $t['partner_name'] . ' opened the contract', $t['partner_name']); log_activity($job, 'trade', $t['partner_name'] . ' opened their subcontract.', $t['partner_name']); trade_put($job, $t); save_job($job); }
if (($t['lang'] ?? '') !== $lang && isset($_GET['lang'])){ $t['lang'] = $lang; trade_put($job, $t); save_job($job); }

/* ---------------------------------------------------------------- files for the sub */
if (isset($_GET['dl'])){
  $dir = tr_private_dir($slug, $t['id']); $f = basename((string)$_GET['dl']);
  $allowed = array_filter([$t['contract']['pdf'] ?? '', ...($t['done']['photos'] ?? [])]);
  if ($f === '' || !in_array($f, $allowed, true) || !is_file($dir . '/' . $f)){ http_response_code(404); exit('Not here.'); }
  $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
  header('Content-Type: ' . (['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'][$ext] ?? 'application/octet-stream'));
  header('Content-Disposition: inline; filename="' . $f . '"'); header('X-Content-Type-Options: nosniff'); readfile($dir . '/' . $f); exit;
}
if (isset($_GET['att'])){
  $p = ''; foreach (trades_attachments($t) as $a) if ($a['id'] === (string)$_GET['att']) $p = trades_attach_path($job, $t, $a);
  if ($p !== '' && is_file($p)){ $ext = strtolower(pathinfo($p, PATHINFO_EXTENSION)); header('Content-Type: ' . (['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'heic' => 'image/heic'][$ext] ?? 'application/octet-stream')); header('Content-Disposition: inline; filename="' . basename($p) . '"'); header('X-Content-Type-Options: nosniff'); readfile($p); exit; }
  http_response_code(404); exit('Not here.');
}
if (isset($_GET['plan'])){
  $k = (int)$_GET['plan']; $plans = trades_sub_plans($job, $t); $p = $plans[$k]['path'] ?? '';
  if ($p !== '' && is_file($p)){ $ext = strtolower(pathinfo($p, PATHINFO_EXTENSION)); header('Content-Type: ' . (['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg'][$ext] ?? 'application/octet-stream')); header('Content-Disposition: inline; filename="' . basename($p) . '"'); header('X-Content-Type-Options: nosniff'); readfile($p); exit; }
  http_response_code(404); exit('Not here.');
}
if (isset($_GET['waiver'])){
  header('Content-Type: text/plain; charset=UTF-8'); header('Content-Disposition: attachment; filename="Final-lien-waiver.txt"');
  echo trades_waiver_text($job, $t); exit;
}

/* ---------------------------------------------------------------- what the sub can do */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'){
  $act = (string)($_POST['act'] ?? '');
  if ($act === 'doc' && $P && function_exists('partner_store_file')){
    $k = (string)($_POST['kind'] ?? ''); $f = $_FILES['file'] ?? null;
    if (isset(TRADES_SUB_DOCS[$k]) && $f && ($f['error'] ?? 1) === UPLOAD_ERR_OK && ($f['size'] ?? 0) <= 15 * 1048576){
      $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
      if (in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'heic', 'webp'], true)){
        $okf = partner_store_file($P, ['name' => $k . '-' . preg_replace('/[^A-Za-z0-9._-]+/', '-', (string)$f['name']), 'path' => $f['tmp_name'], 'mime' => (string)$f['type'], 'tag' => $k === 'coi' ? 'insurance' : $k]);
        if ($okf){
          $exp = tr_ymd($_POST['expires'] ?? '');
          $P['docs'][$k] = ['ok' => true, 'expires' => $exp ? strtotime($exp) : null, 'note' => 'Uploaded by the sub from their contract page ' . date('M j, Y')];
          if (function_exists('partner_log')) partner_log($P, 'doc', TRADES_SUB_DOCS[$k] . ' uploaded from the subcontract page', $t['partner_name']);
          save_partner($P); $docs = trades_docs_status($P);
          trade_log($t, 'doc', TRADES_SUB_DOCS[$k] . ' uploaded', $t['partner_name']); log_activity($job, 'trade', $t['partner_name'] . ' uploaded their ' . strtolower(TRADES_SUB_DOCS[$k]) . '.', $t['partner_name']);
          trades_notify_owner($job, $t, $t['partner_name'] . ' uploaded ' . TRADES_SUB_DOCS[$k], $t['partner_name'] . ' uploaded their ' . strtolower(TRADES_SUB_DOCS[$k]) . ' from the subcontract page. Check it on their Trade partners card.');
          $msg = $L('Got it, thank you.', 'Recibido, gracias.');
        } else $err = $L('That file did not save. Try again.', 'Ese archivo no se guardó. Inténtalo de nuevo.');
      } else $err = $L('PDF or a photo, please.', 'PDF o una foto, por favor.');
    } else $err = $L('That file did not upload (15 MB max).', 'Ese archivo no se subió (máximo 15 MB).');
  } elseif ($act === 'sign'){
    if (empty($_POST['agree'])) $err = $L('Please tick the box that you have read the whole agreement.', 'Marca la casilla de que leíste todo el acuerdo.');
    else { [$g, $m] = trades_sub_sign($job, $t, (string)($_POST['name'] ?? ''), (string)($_POST['title'] ?? ''), (string)($_POST['sig'] ?? ''), (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? ''), $lang); if ($g) $msg = $m; else $err = $m; }
  } elseif ($act === 'done'){
    [$g, $m] = trades_claim_done($job, $t, (string)($_POST['note'] ?? ''), $_FILES['photos'] ?? []); if ($g) $msg = $m; else $err = $m;
  } elseif ($act === 'punch_done'){
    if (!empty($t['done']['punch']) && $t['stage'] === 'working'){
      foreach ($t['done']['punch'] as $k => $p) $t['done']['punch'][$k]['done'] = !empty($_POST['p'][$k]);
      $left = count(array_filter($t['done']['punch'], fn($p) => empty($p['done'])));
      if ($left === 0){ [$g, $m] = trades_claim_done($job, $t, $L('Punch list finished.', 'Lista de pendientes terminada.'), $_FILES['photos'] ?? []); $msg = $g ? $m : ''; $err = $g ? '' : $m; }
      else { trade_log($t, 'punch', count($t['done']['punch']) - $left . ' of ' . count($t['done']['punch']) . ' punch items ticked', $t['partner_name']); $msg = $L('Saved. ' . $left . ' left.', 'Guardado. Faltan ' . $left . '.'); }
    }
  } elseif ($act === 'waiver'){
    [$g, $m] = trades_waiver_store($job, $t, $_FILES['file'] ?? []); if ($g) $msg = $m; else $err = $m;
  }
  trade_put($job, $t); save_job($job);
}

$signed = in_array($t['stage'], ['sub_signed', 'booked', 'working', 'done_claimed', 'signed_off', 'paid'], true);
$big4 = ['Hired', 'Signed', 'On site', 'Paid']; $big4es = ['Contratado', 'Firmado', 'En obra', 'Pagado'];
$bigN = $t['stage'] === 'paid' ? 5 : (in_array($t['stage'], ['booked', 'working', 'done_claimed', 'signed_off'], true) ? 3 : ($signed ? 2 : 1));
$first = tr_hi($t);
$f = trades_merge_fields($job, $t);
$plans = trades_sub_plans($job, $t);
$tel = defined('PORTAL_OWNER_TEL') ? PORTAL_OWNER_TEL : '629-231-1117';
?><!doctype html><html lang="<?=$lang?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">
<title><?=tr_h($t['trade'])?> · Wallaby</title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@600&family=Jost:wght@400;500&display=swap" rel="stylesheet">
<style>
:root{--forest:#1b2a22;--green:#2c6437;--ivory:#f6f2ea;--paper:#fbf9f4;--sand:#ece4d6;--ink:#23271f;--muted:#6b6f64;--bronze:#b08850;--tand:#7a5a2a;--line:#e0d8c8;--red:#a33b2e;--pale:#e4eee6;--tan:#f3eadb}
*{box-sizing:border-box}body{margin:0;font-family:Jost,system-ui,sans-serif;background:var(--ivory);color:var(--ink);font-size:16px;line-height:1.45}
header{background:var(--paper);border-bottom:1px solid var(--line);padding:14px 18px;display:flex;justify-content:space-between;align-items:center}
header b{font-family:'Cormorant Garamond',serif;font-size:22px;color:var(--forest);font-weight:600;display:block;line-height:1.1}header small{font-size:12px;letter-spacing:.08em;text-transform:uppercase;font-weight:500;color:var(--muted)}
header a{color:var(--green);font-weight:500;text-decoration:none;min-height:44px;display:flex;align-items:center}
main{max-width:720px;margin:0 auto;padding:14px 16px 100px;display:flex;flex-direction:column;gap:12px}
.card{background:var(--paper);border:1px solid var(--line);border-radius:12px;padding:14px}.card.hot{border:2px solid var(--bronze)}
.lbl{font-size:12px;letter-spacing:.08em;text-transform:uppercase;font-weight:500;color:var(--muted);margin:0 0 6px}
.bar{display:grid;grid-template-columns:repeat(4,1fr);gap:4px;height:8px;margin-top:6px}.bar span{border-radius:6px;background:var(--sand)}.bar span.d{background:var(--green)}.bar span.c{background:var(--bronze)}
.bar4{display:grid;grid-template-columns:repeat(4,1fr);gap:4px;font-size:12px;color:var(--muted);margin-top:4px}.bar4 span.c{color:var(--tand);font-weight:500}
.btn{display:flex;align-items:center;justify-content:center;width:100%;height:48px;border:0;border-radius:12px;background:var(--green);color:#fff;font:inherit;font-size:16px;font-weight:500;cursor:pointer;text-decoration:none}
.btn.plain{background:#fff;color:var(--ink);border:1px solid var(--line)}.btn[disabled]{opacity:.5}
.row{display:flex;align-items:center;gap:12px;padding:10px 0;border-top:1px solid var(--line);text-decoration:none;color:var(--ink)}.row:first-of-type{border-top:0}.row b{display:block;font-weight:500}.row small{color:var(--muted)}.row .sp{flex:1;min-width:0}
.chip{display:inline-block;font-size:12px;letter-spacing:.04em;text-transform:uppercase;font-weight:500;padding:3px 8px;border-radius:6px;background:var(--sand);color:var(--muted)}.chip.g{background:var(--pale);color:var(--green)}.chip.r{background:#f4e3e0;color:var(--red)}.chip.b{background:var(--tan);color:var(--tand)}
input[type=text],input[type=date],textarea,input[type=file]{width:100%;border:1px solid var(--line);border-radius:6px;padding:10px;font:inherit;font-size:16px;background:#fff;min-height:44px}textarea{min-height:70px}
label.fl{display:block;font-size:12px;letter-spacing:.06em;text-transform:uppercase;font-weight:500;color:var(--muted);margin:8px 0 4px}
.ok{background:var(--pale);color:var(--green);border-radius:12px;padding:10px 14px}.bad{background:#f4e3e0;color:var(--red);border-radius:12px;padding:10px 14px}
.tabs{display:flex;gap:4px;border-bottom:1px solid var(--line);overflow:auto}.tabs a{padding:10px 8px;font-size:14px;color:var(--muted);text-decoration:none;white-space:nowrap;border-bottom:2px solid transparent;min-height:44px;display:flex;align-items:center}.tabs a.on{color:var(--forest);font-weight:500;border-bottom-color:var(--green)}
.doc{background:#fff;border:1px solid var(--line);border-radius:12px;padding:16px;max-height:60vh;overflow:auto}
<?=trades_contract_css()?>
.sigpad{border:1px dashed var(--bronze);border-radius:6px;background:#fff;height:130px;width:100%;touch-action:none}
.foot{position:fixed;left:0;right:0;bottom:0;background:var(--paper);border-top:1px solid var(--line);padding:10px 16px;display:flex;gap:8px}.foot a{flex:1;height:44px;border:1px solid var(--line);background:#fff;border-radius:12px;display:flex;align-items:center;justify-content:center;text-decoration:none;color:var(--ink);font-size:14px}
.pics{display:grid;grid-template-columns:repeat(3,1fr);gap:6px;margin:8px 0}.pics img{width:100%;aspect-ratio:1;object-fit:cover;border-radius:6px}
</style></head><body>
<header><div><b>Wallaby</b><small><?=tr_h($t['partner_name'])?></small></div><a href="trades_sub.php?t=<?=rawurlencode($tok)?>&lang=<?=$lang === 'es' ? 'en' : 'es'?>"><?=$lang === 'es' ? 'English' : 'Español'?></a></header>
<main>
<?php if ($msg) echo '<div class="ok">' . tr_h($msg) . '</div>'; if ($err) echo '<div class="bad">' . tr_h($err) . '</div>'; ?>

<section class="card">
  <div class="lbl"><?=$L('Your job', 'Tu trabajo')?></div>
  <div style="font-weight:500"><?=tr_h($t['client_label'] ?: $t['trade'])?> &middot; <?=tr_h($t['trade'])?></div>
  <div style="color:var(--muted);font-size:14px"><?=tr_h($f['JOB_ADDRESS'])?><?=$t['start'] ? ' · ' . tr_h(tr_range($t['start'], $t['end'])) : ''?> &middot; <?=tr_fmt0($t['price'])?></div>
  <div class="bar"><?php for ($i = 1; $i <= 4; $i++) echo '<span class="' . ($i < $bigN ? 'd' : ($i === $bigN ? 'c' : '')) . '"></span>'; ?></div>
  <div class="bar4"><?php for ($i = 1; $i <= 4; $i++) echo '<span class="' . ($i === $bigN ? 'c' : '') . '">' . ($lang === 'es' ? $big4es[$i - 1] : $big4[$i - 1]) . '</span>'; ?></div>
</section>

<?php /* ================= before signing: paperwork, the agreement, sign ================= */ if (!$signed){ ?>
<?php if ($t['stage'] !== 'contract_sent'){ ?><section class="card"><?=$L('This contract is not open for signing right now. Winston may have taken it back to change something; you will get a new email when it is ready.', 'Este contrato no está abierto para firmar ahora. Es posible que Winston lo haya retirado para cambiar algo; recibirás un correo nuevo cuando esté listo.')?></section><?php } else { ?>
<section class="card">
  <div class="lbl"><?=$L('Before you can sign', 'Antes de poder firmar')?></div>
  <?php foreach (TRADES_SUB_DOCS as $k => $lb){ $d = $P['docs'][$k] ?? []; $okd = !empty($d['ok']) && (empty($d['expires']) || (int)$d['expires'] >= time()); $lbs = $lang === 'es' ? ['coi' => 'Certificado de seguro', 'wc' => 'Compensación laboral o exención de TN', 'w9' => 'W-9'][$k] : $lb; ?>
  <div class="row"><span class="chip <?=$okd ? 'g' : 'b'?>"><?=$okd ? '&#10003;' : '+'?></span><div class="sp"><b><?=tr_h($lbs)?></b><small><?=$okd ? (!empty($d['expires']) ? $L('valid to ', 'válido hasta ') . tr_h(date('M j, Y', (int)$d['expires'])) : $L('on file', 'en archivo')) : $L('Upload a PDF or a photo', 'Sube un PDF o una foto')?></small>
    <?php if (!$okd){ ?><form method="post" enctype="multipart/form-data" style="margin-top:6px"><input type="hidden" name="t" value="<?=tr_h($tok)?>"><input type="hidden" name="lang" value="<?=$lang?>"><input type="hidden" name="act" value="doc"><input type="hidden" name="kind" value="<?=$k?>"><input type="file" name="file" accept=".pdf,image/*" required><?php if ($k !== 'w9'){ ?><label class="fl"><?=$L('Expires', 'Vence')?></label><input type="date" name="expires"><?php } ?><button class="btn plain" style="margin-top:6px;height:44px"><?=$L('Upload', 'Subir')?></button></form><?php } ?></div></div>
  <?php } ?>
</section>

<section class="card">
  <div class="lbl"><?=$L('The agreement', 'El acuerdo')?></div>
  <p style="margin:0 0 8px;color:var(--muted);font-size:14px"><?=$L('Read every section. The Sign button unlocks at the end. The wording is in English; the Spanish buttons are only to help you around the page.', 'Lee cada sección. El botón de firmar se activa al final. El texto del acuerdo está en inglés; los botones en español solo te ayudan a usar la página.')?></p>
  <div class="doc" id="doc"><?=(string)($t['contract']['snapshot'] ?? trades_contract_html($job, $t))?></div>
</section>

<section class="card hot">
  <div class="lbl"><?=$L('Sign for ', 'Firmar por ')?><?=tr_h($t['partner_name'])?></div>
  <form method="post" id="sf"><input type="hidden" name="t" value="<?=tr_h($tok)?>"><input type="hidden" name="lang" value="<?=$lang?>"><input type="hidden" name="act" value="sign"><input type="hidden" name="sig" id="sigdata">
    <label class="fl"><?=$L('Your full legal name', 'Tu nombre legal completo')?></label><input type="text" name="name" required value="<?=tr_h($t['contact'])?>">
    <label class="fl"><?=$L('Your title', 'Tu cargo')?></label><input type="text" name="title" value="Owner">
    <label class="fl"><?=$L('Draw your signature', 'Dibuja tu firma')?></label><canvas class="sigpad" id="sigpad" width="640" height="130"></canvas>
    <div style="display:flex;gap:8px;margin-top:6px"><button type="button" class="btn plain" style="width:auto;padding:0 14px;height:40px" onclick="trClear()"><?=$L('Clear', 'Borrar')?></button></div>
    <label style="display:flex;gap:10px;align-items:flex-start;margin:12px 0;font-size:14px"><input type="checkbox" name="agree" value="1" style="width:20px;height:20px;margin-top:2px"><?=$L('I have read the whole agreement and I am authorized to sign for ' . tr_h($t['partner_name']) . '.', 'He leído todo el acuerdo y estoy autorizado para firmar por ' . tr_h($t['partner_name']) . '.')?></label>
    <button type="button" class="btn" id="signbtn" disabled onclick="trSubmit()"><?=$L('Sign the subcontract', 'Firmar el subcontrato')?></button>
    <p style="margin:8px 0 0;color:var(--muted);font-size:14px"><?=$docs['ok'] ? $L('Unlocks once you have scrolled to the end of the agreement.', 'Se activa cuando llegues al final del acuerdo.') : $L('Unlocks once your paperwork above is uploaded and you have read to the end.', 'Se activa cuando subas tus documentos y leas hasta el final.')?> <?=$L('Wallaby signs after you. Then you both get the signed PDF.', 'Wallaby firma después de ti. Luego ambos reciben el PDF firmado.')?></p>
  </form>
</section>
<script>
(function(){var doc=document.getElementById('doc'),btn=document.getElementById('signbtn'),docsOk=<?=$docs['ok'] ? 'true' : 'false'?>,read=false;
function chk(){if(doc.scrollTop+doc.clientHeight>=doc.scrollHeight-24)read=true;btn.disabled=!(read&&docsOk);}doc.addEventListener('scroll',chk);setTimeout(chk,300);
var c=document.getElementById('sigpad'),x=c.getContext('2d'),d=false,has=false;x.lineWidth=2.4;x.lineCap='round';x.strokeStyle='#1b2a22';
function p(e){var r=c.getBoundingClientRect(),s=c.width/r.width,q=e.touches?e.touches[0]:e;return[(q.clientX-r.left)*s,(q.clientY-r.top)*s];}
function st(e){d=true;has=true;var q=p(e);x.beginPath();x.moveTo(q[0],q[1]);e.preventDefault();}function mv(e){if(!d)return;var q=p(e);x.lineTo(q[0],q[1]);x.stroke();e.preventDefault();}function en(){d=false;}
c.addEventListener('mousedown',st);c.addEventListener('mousemove',mv);window.addEventListener('mouseup',en);c.addEventListener('touchstart',st,{passive:false});c.addEventListener('touchmove',mv,{passive:false});c.addEventListener('touchend',en);
window.trClear=function(){x.clearRect(0,0,c.width,c.height);has=false;};
window.trSubmit=function(){if(!has){alert('<?=$L('Draw your signature first.', 'Primero dibuja tu firma.')?>');return;}document.getElementById('sigdata').value=c.toDataURL('image/png');document.getElementById('sf').submit();};})();
</script>
<?php } ?>

<?php /* ================= after signing: the job page ================= */ } else { ?>
<?php if ($t['stage'] === 'sub_signed'){ ?><section class="card"><div class="ok"><?=$L('Signed. Wallaby signs next; you will get the signed PDF by email.', 'Firmado. Wallaby firma después; recibirás el PDF firmado por correo.')?></div></section><?php } ?>

<?php if (in_array($t['stage'], ['booked', 'working'], true)){ $punch = $t['done']['punch'] ?? []; $open = array_filter($punch, fn($p) => empty($p['done'])); ?>
<section class="card hot">
  <?php if ($punch && $open){ ?>
  <div style="font-weight:500;font-size:16px"><?=$L('A few things to finish', 'Algunas cosas por terminar')?></div>
  <form method="post" enctype="multipart/form-data"><input type="hidden" name="t" value="<?=tr_h($tok)?>"><input type="hidden" name="lang" value="<?=$lang?>"><input type="hidden" name="act" value="punch_done">
    <?php foreach ($punch as $k => $p){ ?><label style="display:flex;gap:10px;align-items:flex-start;padding:8px 0;border-top:1px solid var(--line)"><input type="checkbox" name="p[<?=$k?>]" value="1"<?=!empty($p['done']) ? ' checked' : ''?> style="width:22px;height:22px;margin-top:1px"><?=tr_h($p['text'])?></label><?php } ?>
    <label class="fl"><?=$L('Photos of the fixes', 'Fotos de los arreglos')?></label><input type="file" name="photos[]" accept="image/*" multiple capture="environment">
    <button class="btn" style="margin-top:10px"><?=$L('Save what I ticked', 'Guardar lo marcado')?></button>
    <p style="margin:8px 0 0;color:var(--muted);font-size:14px"><?=$L('When every item is ticked, Winston is asked to come and sign off.', 'Cuando todo esté marcado, se le pide a Winston que venga a firmar la conformidad.')?></p>
  </form>
  <?php } else { ?>
  <div style="font-weight:500;font-size:16px"><?=$L('Finished the work?', '¿Terminaste el trabajo?')?></div>
  <p style="margin:4px 0 8px;color:var(--muted);font-size:14px"><?=$L('Add a few photos and tap the button. Winston comes to look, signs off, and your payment of ' . tr_fmt0(trades_owed($t)) . ' goes out within ' . (int)($t['pay']['days'] ?? TRADES_PAY_DAYS) . ' days. You will be asked for the final lien waiver then.', 'Agrega unas fotos y toca el botón. Winston viene a revisar, firma la conformidad y tu pago de ' . tr_fmt0(trades_owed($t)) . ' sale dentro de ' . (int)($t['pay']['days'] ?? TRADES_PAY_DAYS) . ' días. En ese momento se te pedirá la renuncia de gravamen final.')?></p>
  <form method="post" enctype="multipart/form-data"><input type="hidden" name="t" value="<?=tr_h($tok)?>"><input type="hidden" name="lang" value="<?=$lang?>"><input type="hidden" name="act" value="done">
    <input type="file" name="photos[]" accept="image/*" multiple capture="environment">
    <label class="fl"><?=$L('Anything Winston should know', 'Algo que Winston deba saber')?></label><textarea name="note"></textarea>
    <button class="btn" style="margin-top:10px" onclick="return confirm('<?=$L('Tell Winston the work is done?', '¿Avisar a Winston que el trabajo está terminado?')?>')"><?=$L("I'm done, ask Winston to sign off", 'Terminé, pedir a Winston la conformidad')?></button>
  </form>
  <?php } ?>
</section>
<?php } elseif ($t['stage'] === 'done_claimed'){ ?>
<section class="card"><div class="ok"><?=$L('Thanks, we have your done report. Winston comes to look and signs off, then the payment clock starts.', 'Gracias, recibimos tu reporte. Winston viene a revisar y firma la conformidad; luego empieza el plazo de pago.')?></div><?php if (!empty($t['done']['photos'])){ ?><div class="pics"><?php foreach ($t['done']['photos'] as $ph){ ?><img src="<?=tr_h($self)?>&dl=<?=rawurlencode($ph)?>" alt=""><?php } ?></div><?php } ?></section>
<?php } elseif ($t['stage'] === 'signed_off'){ ?>
<section class="card hot">
  <div style="font-weight:500;font-size:16px"><?=$L('Signed off. One step to payment.', 'Conformidad firmada. Un paso para el pago.')?></div>
  <p style="margin:4px 0 8px;color:var(--muted);font-size:14px"><?=$L('Your payment of ' . tr_fmt0(trades_owed($t)) . ' goes out by ' . tr_nice($t['pay']['due_by'] ?? '') . ', as soon as your final lien waiver is in. Download it, sign it, and upload a photo or scan.', 'Tu pago de ' . tr_fmt0(trades_owed($t)) . ' sale antes del ' . tr_nice($t['pay']['due_by'] ?? '') . ', en cuanto llegue tu renuncia de gravamen final. Descárgala, fírmala y sube una foto o escaneo.')?></p>
  <?php if (!empty($t['done']['waiver'])){ ?><div class="ok"><?=$L('Waiver received. Thank you.', 'Renuncia recibida. Gracias.')?></div><?php } else { ?>
  <a class="btn plain" href="<?=tr_h($self)?>&waiver=1" style="margin-bottom:8px"><?=$L('Download the waiver, filled in', 'Descargar la renuncia, ya llenada')?></a>
  <form method="post" enctype="multipart/form-data"><input type="hidden" name="t" value="<?=tr_h($tok)?>"><input type="hidden" name="lang" value="<?=$lang?>"><input type="hidden" name="act" value="waiver"><input type="file" name="file" accept=".pdf,image/*" required capture="environment"><button class="btn" style="margin-top:8px"><?=$L('Upload the signed waiver', 'Subir la renuncia firmada')?></button></form>
  <?php } ?>
</section>
<?php } elseif ($t['stage'] === 'paid'){ ?>
<section class="card"><div class="ok"><?=$L('Paid in full. Thank you for the work.', 'Pagado en su totalidad. Gracias por el trabajo.')?></div></section>
<?php } ?>

<section class="card">
  <div class="lbl"><?=$L('What you need', 'Lo que necesitas')?></div>
  <details class="row" style="display:block"><summary style="cursor:pointer"><?php $nsc = count(array_filter($t['scope'], fn($l) => !empty($l['in']))); ?><b><?=$L('The scope, ', 'El alcance, ')?><?=$nsc?> <?=$nsc === 1 ? $L('line', 'punto') : $L('lines', 'puntos')?></b><small><?=$L('What is in, what is not', 'Qué incluye y qué no')?></small></summary>
    <ul style="margin:8px 0 0;padding-left:18px;font-size:14px"><?php foreach ($t['scope'] as $l){ if (empty($l['in'])) continue; ?><li><b><?=tr_h($l['title'])?></b><?=$l['included'] !== '' ? '<br>' . tr_h($l['included']) : ''?><?=$l['excluded'] !== '' ? '<br><i>Not included: ' . tr_h($l['excluded']) . '</i>' : ''?></li><?php } ?></ul></details>
  <?php foreach (trades_attachments($t) as $a){ ?><a class="row" href="<?=tr_h($self)?>&att=<?=tr_h($a['id'])?>" target="_blank" rel="noopener"><div class="sp"><b><?=$L('Attachment', 'Anexo')?> <?=(int)$a['n']?> · <?=tr_h($a['label'])?></b><small><?=$a['note'] !== '' ? tr_h($a['note']) : $L('From Wallaby, for your work', 'De Wallaby, para tu trabajo')?><?=!empty($a['after_send']) ? ' · ' . $L('added after signing', 'agregado después de firmar') : ''?></small></div><span class="chip"><?=strtoupper(tr_h($a['ext']))?></span></a><?php } ?>
  <?php foreach ($plans as $k => $pf){ ?><a class="row" href="<?=tr_h($self)?>&plan=<?=$k?>" target="_blank" rel="noopener"><div class="sp"><b><?=tr_h($pf['label'])?></b><small><?=$L('Always the current set', 'Siempre la versión actual')?></small></div><span class="chip">PDF</span></a><?php } ?>
  <?php if (!empty($t['contract']['pdf'])){ ?><a class="row" href="<?=tr_h($self)?>&dl=<?=rawurlencode($t['contract']['pdf'])?>" target="_blank" rel="noopener"><div class="sp"><b><?=$L('Your signed contract', 'Tu contrato firmado')?></b><small>PDF<?=!empty($t['contract']['fwf_signed']['ts']) ? ', ' . tr_h(date('M j', (int)$t['contract']['fwf_signed']['ts'])) : ''?></small></div><span class="chip g">&#10003;</span></a><?php } ?>
</section>

<section class="card" style="font-size:14px;color:var(--muted)"><b style="color:var(--ink)"><?=$L('On site:', 'En obra:')?></b> <?=$L('work the hours Wallaby sets for the job. Park where Wallaby says, never on the driveway. The dumpster is yours to use. Broom-clean before you leave. Questions from the homeowner go to Winston, not you.', 'trabaja en el horario que fija Wallaby. Estaciona donde indique Wallaby, nunca en la entrada. Puedes usar el contenedor. Deja todo barrido antes de irte. Las preguntas del dueño van a Winston, no a ti.')?><?=$t['client_note'] !== '' ? ' ' . tr_h($t['client_note']) : ''?></section>
<?php } ?>
</main>
<div class="foot"><a href="sms:<?=tr_h(preg_replace('/[^0-9+]/', '', $tel))?>"><?=$L('Text Winston', 'Mensaje a Winston')?></a><a href="tel:<?=tr_h(preg_replace('/[^0-9+]/', '', $tel))?>"><?=$L('Call Winston', 'Llamar a Winston')?></a></div>
</body></html>
