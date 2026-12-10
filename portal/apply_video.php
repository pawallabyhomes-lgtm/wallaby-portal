<?php
// apply_video.php - the applicant's video interview, opened from the private link we text them.
// No login. The token is the key, and it expires. Nothing here can read any other record.
// Records in the phone browser with MediaRecorder; falls back to the phone's own camera app
// (a file input) on anything too old, so nobody is turned away by their handset.

require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/applicant_lib.php';

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('Cache-Control: private, no-store');

$token = (string)($_GET['t'] ?? '');
$a = applicant_by_token($token);

$L = [
  'en' => [
    'title' => 'Your video interview',
    'gone_h' => 'This link has expired',
    'gone_p' => 'Video links stay open for three weeks. If you still want the job, call us on 629-231-1117 and we will send you a new one.',
    'hi' => 'Hi',
    'lede' => 'Six short questions. Up to 90 seconds each, and you can re-record any answer as many times as you like before you send it. Nobody sees a take you did not keep.',
    'tip_h' => 'Two things that help',
    'tip1' => 'Find somewhere the wind is not hitting the phone.',
    'tip2' => 'Question 5 asks you to walk out to your truck, so save it for when you are near it.',
    'start' => 'Start',
    'resume' => 'Carry on where you left off',
    'allow' => 'Your phone will ask for camera and microphone. That is normal.',
    'q' => 'Question',
    'of' => 'of',
    'rec_start' => 'Tap to start',
    'rec_live' => 'Recording',
    'rec_saved' => 'Saved',
    'redo' => 'Re-record',
    'next' => 'Next',
    'finish' => 'Send',
    'sending' => 'Sending',
    'sent' => 'Sent',
    'flip' => 'Flip camera',
    'done_h' => 'All done',
    'done_p' => 'Thanks. Winston watches every one of these, usually the same day. If it looks like a fit you will hear from this number.',
    'err_cam' => 'We could not reach your camera. Check that the browser is allowed to use it, or use the button below to record with your phone camera instead.',
    'fallback' => 'Record with my phone camera instead',
    'fallback_hint' => 'Opens your normal camera app. Record your answer, then choose it.',
    'retry' => 'Try that again',
    'upload_fail' => 'That did not send. Check your signal and try again. Nothing is lost.',
    'too_long' => 'Ninety seconds is the limit, so that one stopped itself. Send it or record a shorter one.',
  ],
  'es' => [
    'title' => 'Su entrevista en video',
    'gone_h' => 'Este enlace ya venció',
    'gone_p' => 'Los enlaces duran tres semanas. Si todavía le interesa el puesto, llámenos al 629-231-1117 y le mandamos uno nuevo.',
    'hi' => 'Hola',
    'lede' => 'Seis preguntas cortas. Hasta 90 segundos cada una, y puede volver a grabar cualquier respuesta las veces que quiera antes de enviarla. Nadie ve una toma que usted no guardó.',
    'tip_h' => 'Dos cosas que ayudan',
    'tip1' => 'Busque un lugar donde el viento no le pegue al teléfono.',
    'tip2' => 'La pregunta 5 le pide caminar a su camioneta, así que déjela para cuando esté cerca de ella.',
    'start' => 'Empezar',
    'resume' => 'Seguir donde se quedó',
    'allow' => 'Su teléfono le va a pedir permiso para la cámara y el micrófono. Es normal.',
    'q' => 'Pregunta',
    'of' => 'de',
    'rec_start' => 'Toque para empezar',
    'rec_live' => 'Grabando',
    'rec_saved' => 'Guardado',
    'redo' => 'Grabar otra vez',
    'next' => 'Siguiente',
    'finish' => 'Enviar',
    'sending' => 'Enviando',
    'sent' => 'Enviado',
    'flip' => 'Cambiar cámara',
    'done_h' => 'Listo',
    'done_p' => 'Gracias. Winston ve todos estos videos, casi siempre el mismo día. Si encaja, le llamamos de este número.',
    'err_cam' => 'No pudimos usar su cámara. Revise que el navegador tenga permiso, o use el botón de abajo para grabar con la cámara de su teléfono.',
    'fallback' => 'Grabar con la cámara de mi teléfono',
    'fallback_hint' => 'Abre su aplicación de cámara normal. Grabe su respuesta y luego selecciónela.',
    'retry' => 'Intentar de nuevo',
    'upload_fail' => 'No se envió. Revise su señal e intente otra vez. No se perdió nada.',
    'too_long' => 'El límite son noventa segundos, así que se detuvo solo. Envíelo o grabe uno más corto.',
  ],
];

$lang = ($a && ($a['lang'] ?? 'en') === 'es') ? 'es' : 'en';
$t = $L[$lang];
$questions = $a ? applicant_questions($lang, $a) : [];
if ($a){
  $tip = applicant_role_text($a, 'tip_' . $lang); if ($tip !== '') $t['tip2'] = $tip;   // IV1: the tip matches this job's questions
  $t['lede'] = preg_replace('/^(Six|Seis)\b/u', applicant_count_word(count($questions), $lang, true), $t['lede']);   // IV1: "Seven short questions" for a seven-question job
}
$doneMap = [];
if ($a) foreach (($a['videos'] ?? []) as $v) $doneMap[(int)($v['q'] ?? 0)] = true;
$firstName = '';
if ($a){
  $parts = preg_split('/\s+/', trim((string)($a['contact']['name'] ?? '')));
  $firstName = $parts && $parts[0] !== '' ? $parts[0] : '';
}
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?><!doctype html>
<html lang="<?= $lang ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<title><?= $h($t['title']) ?> · Wallaby Homes</title>
<style>
:root{
  --forest:#2c6437; --forest-deep:#1f4a28; --paper:#fbf9f4; --sand:#ece4d6;
  --ink:#23271f; --muted:#6b6f64; --bronze:#b08850; --line:#e0d8c8; --red:#e2503c;
  --ui:"Jost","Helvetica Neue",-apple-system,BlinkMacSystemFont,Arial,sans-serif;
  --display:"Cormorant Garamond",Georgia,serif;
}
*{box-sizing:border-box}
html,body{margin:0; padding:0; height:100%}
body{
  background:#10120b; color:#f4f1e6; font-family:var(--ui); font-size:16px; line-height:1.55;
  -webkit-font-smoothing:antialiased; overscroll-behavior:none;
}
.shell{min-height:100%; min-height:100dvh; display:flex; flex-direction:column}
.pane{display:none; flex:1; flex-direction:column}
.pane.on{display:flex}

/* intro + done */
.card{flex:1; display:flex; flex-direction:column; justify-content:center; gap:18px; padding:32px 22px calc(32px + env(safe-area-inset-bottom)); max-width:520px; margin:0 auto; width:100%}
.logo{display:flex; align-items:center; gap:9px; font-family:var(--display); font-size:20px; font-weight:600}
.logo .mk{width:24px;height:24px;border-radius:5px;background:var(--forest); display:grid; place-items:center; font-family:var(--ui); font-size:12px; font-weight:600; color:#fff}
h1{font-family:var(--display); font-weight:600; font-size:33px; line-height:1.08; margin:0; text-wrap:balance}
p.lede{color:#c8c6bb; margin:0; font-size:15.5px}
.tips{background:rgba(255,255,255,.05); border-left:2px solid var(--bronze); border-radius:0 9px 9px 0; padding:14px 15px; display:flex; flex-direction:column; gap:7px}
.tips b{font-size:11px; letter-spacing:.14em; text-transform:uppercase; color:var(--bronze); font-weight:500}
.tips span{font-size:14px; color:#c8c6bb}
.btn{
  display:block; width:100%; border:0; cursor:pointer; font-family:var(--ui);
  font-size:17px; font-weight:500; background:var(--forest); color:#fff;
  padding:17px 20px; border-radius:11px; text-align:center; text-decoration:none;
}
.btn:active{background:var(--forest-deep)}
.btn[disabled]{opacity:.45; cursor:default}
.btn.ghost{background:rgba(255,255,255,.08); color:#f4f1e6}
.small{font-size:13px; color:#8e8d83; text-align:center}
.tick{width:64px;height:64px;border-radius:50%;background:var(--forest); display:grid; place-items:center; font-size:30px; margin:0 auto}

/* recorder */
.cam{position:relative; flex:1; display:flex; flex-direction:column; justify-content:space-between; overflow:hidden; background:#000}
#preview{position:absolute; inset:0; width:100%; height:100%; object-fit:cover; background:#000}
#preview.mirror{transform:scaleX(-1)}
.veil{position:absolute; inset:0; background:linear-gradient(180deg,rgba(0,0,0,.62) 0%,rgba(0,0,0,.1) 32%,rgba(0,0,0,.18) 58%,rgba(0,0,0,.82) 100%); pointer-events:none}
.top{position:relative; padding:calc(14px + env(safe-area-inset-top)) 18px 0; display:flex; justify-content:space-between; align-items:flex-start; gap:12px}
.count{font-size:11px; letter-spacing:.15em; text-transform:uppercase; color:rgba(255,255,255,.72); font-weight:500}
.pill{display:flex; align-items:center; gap:7px; font-size:13px; background:rgba(0,0,0,.45); padding:6px 11px; border-radius:999px; font-variant-numeric:tabular-nums}
.pill i{width:9px;height:9px;border-radius:50%;background:rgba(255,255,255,.45)}
.pill.live i{background:var(--red); animation:pulse 1.1s ease-in-out infinite}
@keyframes pulse{0%,100%{opacity:1}50%{opacity:.2}}
.qwrap{position:relative; margin:16px 18px; background:rgba(8,10,6,.66); backdrop-filter:blur(9px); -webkit-backdrop-filter:blur(9px); border:1px solid rgba(255,255,255,.14); border-radius:14px; padding:17px}
.qwrap .qn{font-size:11px; letter-spacing:.15em; text-transform:uppercase; color:var(--bronze); font-weight:500; margin-bottom:8px}
.qwrap .qt{font-family:var(--display); font-size:23px; line-height:1.22; font-weight:500}
.bot{position:relative; padding:14px 18px calc(20px + env(safe-area-inset-bottom)); display:flex; flex-direction:column; gap:13px}
.dots{display:flex; gap:5px; justify-content:center}
.dots i{height:3px; flex:1; max-width:34px; border-radius:2px; background:rgba(255,255,255,.22)}
.dots i.done{background:var(--bronze)}
.dots i.now{background:#fff}
.bar{height:3px; background:rgba(255,255,255,.18); border-radius:2px; overflow:hidden}
.bar span{display:block; height:100%; width:0; background:var(--bronze); border-radius:2px}
.state{display:flex; justify-content:space-between; font-size:12px; color:rgba(255,255,255,.62); font-variant-numeric:tabular-nums; min-height:18px}
.state .warn{color:#f0c26a}
.ctrls{display:flex; align-items:center; justify-content:space-between; gap:14px}
.shutter{width:74px;height:74px;border-radius:50%;border:3px solid rgba(255,255,255,.8); background:none; cursor:pointer; display:grid; place-items:center; padding:0; flex:0 0 auto}
.shutter i{width:52px;height:52px;border-radius:50%;background:var(--red); transition:border-radius .18s,width .18s,height .18s}
.shutter.live i{border-radius:8px; width:30px;height:30px}
.shutter[disabled]{opacity:.4}
.side{background:none; border:0; color:rgba(255,255,255,.78); font-family:var(--ui); font-size:13px; cursor:pointer; flex:1 1 0; min-width:72px; padding:10px 2px; line-height:1.3}
.side:disabled{opacity:.3}
.side.strong{color:#fff; font-weight:500}
.err{position:relative; margin:0 18px; background:rgba(163,59,46,.9); border-radius:10px; padding:13px 15px; font-size:14px; display:none}
.err.on{display:block}
.fb{margin-top:10px}
.fb input[type=file]{display:none}
.fb label{display:block; text-align:center; background:rgba(255,255,255,.12); padding:14px; border-radius:10px; font-size:15px; cursor:pointer}
@media (prefers-reduced-motion:reduce){*{animation-duration:.01ms !important; transition-duration:.01ms !important}}
</style>
</head>
<body>
<div class="shell">

<?php if (!$a): ?>
  <div class="pane on">
    <div class="card">
      <div class="logo"><span class="mk">W</span><span>Wallaby Homes</span></div>
      <h1><?= $h($t['gone_h']) ?></h1>
      <p class="lede"><?= $h($t['gone_p']) ?></p>
      <a class="btn" href="tel:6292311117">629-231-1117</a>
    </div>
  </div>
<?php else: ?>

  <div class="pane on" id="p-intro">
    <div class="card">
      <div class="logo"><span class="mk">W</span><span>Wallaby Homes</span></div>
      <h1><?= $h($t['hi']) ?><?= $firstName !== '' ? ' ' . $h($firstName) : '' ?>.</h1>
      <p class="lede"><?= $h($t['lede']) ?></p>
      <div class="tips">
        <b><?= $h($t['tip_h']) ?></b>
        <span><?= $h($t['tip1']) ?></span>
        <span><?= $h($t['tip2']) ?></span>
      </div>
      <button class="btn" id="begin"><?= $h(count($doneMap) ? $t['resume'] : $t['start']) ?></button>
      <p class="small"><?= $h($t['allow']) ?></p>
    </div>
  </div>

  <div class="pane" id="p-rec">
    <div class="cam">
      <video id="preview" playsinline autoplay muted></video>
      <div class="veil"></div>
      <div class="top">
        <span class="count"><?= $h($t['q']) ?> <b id="qn">1</b> <?= $h($t['of']) ?> <?= count($questions) ?></span>
        <span class="pill" id="pill"><i></i><span id="clock">0:00</span></span>
      </div>
      <div class="qwrap">
        <div class="qn" id="qkey"></div>
        <div class="qt" id="qtext"></div>
      </div>
      <div class="err" id="err"></div>
      <div class="bot">
        <div class="dots" id="dots"></div>
        <div class="bar"><span id="fill"></span></div>
        <div class="state"><span id="state"></span><span>1:30</span></div>
        <div class="ctrls">
          <button class="side" id="redo" disabled><?= $h($t['redo']) ?></button>
          <button class="shutter" id="shutter" aria-label="Record"><i></i></button>
          <button class="side strong" id="next" disabled><?= $h($t['next']) ?></button>
        </div>
        <div class="fb" id="fb" hidden>
          <input type="file" id="fbfile" accept="video/*" capture="environment">
          <label for="fbfile"><?= $h($t['fallback']) ?></label>
          <p class="small" style="margin-top:7px"><?= $h($t['fallback_hint']) ?></p>
        </div>
      </div>
    </div>
  </div>

  <div class="pane" id="p-done">
    <div class="card">
      <div class="tick">&#10003;</div>
      <h1 style="text-align:center"><?= $h($t['done_h']) ?></h1>
      <p class="lede" style="text-align:center"><?= $h($t['done_p']) ?></p>
    </div>
  </div>

<script>
const T = <?= json_encode($t, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) ?>;
const QS = <?= json_encode($questions, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) ?>;
const DONE = <?= json_encode(array_map('intval', array_keys($doneMap))) ?>;
const TOKEN = <?= json_encode((string)$a['token']) ?>;
const MAXSEC = <?= (int)APPLICANT_ANSWER_SECS ?>;
const $ = s => document.getElementById(s);

let stream=null, rec=null, chunks=[], blob=null, mime='video/webm';
let qi=0, facing='user', recording=false, t0=0, timer=null, elapsed=0, busy=false;
const done = new Set(DONE);

function paneShow(id){ document.querySelectorAll('.pane').forEach(p=>p.classList.toggle('on', p.id===id)); }
function fmt(s){ return Math.floor(s/60)+':'+String(Math.floor(s%60)).padStart(2,'0'); }
function showErr(m){ const e=$('err'); if(!m){e.classList.remove('on'); e.textContent=''; return;} e.textContent=m; e.classList.add('on'); }

function firstUnanswered(){
  for (let i=0;i<QS.length;i++) if(!done.has(QS[i].n)) return i;
  return QS.length;
}

function paintQ(){
  const q = QS[qi]; if(!q) return;
  $('qn').textContent = q.n;
  $('qkey').textContent = T.q + ' ' + q.n;
  $('qtext').textContent = q.text;
  $('dots').innerHTML = QS.map((x,i)=>`<i class="${i===qi?'now':(done.has(x.n)?'done':'')}"></i>`).join('');
  $('fill').style.width='0%'; $('clock').textContent='0:00'; elapsed=0;
  $('pill').classList.remove('live');
  $('shutter').classList.remove('live'); $('shutter').disabled=false;
  $('redo').disabled=true;
  $('next').disabled=true;
  $('next').textContent = (qi === QS.length-1) ? T.finish : T.next;
  $('state').textContent = T.rec_start;
  blob=null; showErr('');
}

async function openCamera(){
  if (stream) stream.getTracks().forEach(t=>t.stop());
  try{
    stream = await navigator.mediaDevices.getUserMedia({
      video:{ facingMode: facing, width:{ideal:1280}, height:{ideal:720}, frameRate:{ideal:30,max:30} },
      audio:{ echoCancellation:true, noiseSuppression:true }
    });
  }catch(e){
    showErr(T.err_cam); $('fb').hidden=false; $('shutter').disabled=true; return false;
  }
  const v=$('preview'); v.srcObject=stream; v.classList.toggle('mirror', facing==='user');
  try{ await v.play(); }catch(e){}
  return true;
}

function pickMime(){
  const want=['video/mp4','video/webm;codecs=vp9,opus','video/webm;codecs=vp8,opus','video/webm'];
  for(const m of want) if(window.MediaRecorder && MediaRecorder.isTypeSupported && MediaRecorder.isTypeSupported(m)) return m;
  return '';
}

function startRec(){
  if(!stream) return;
  chunks=[]; blob=null; showErr('');
  const m = pickMime();
  mime = m || 'video/webm';
  let opts = { videoBitsPerSecond: 1000000, audioBitsPerSecond: 64000 };
  if (m) opts.mimeType = m;
  try{ rec = new MediaRecorder(stream, opts); }
  catch(e){ try{ rec = new MediaRecorder(stream); }catch(e2){ showErr(T.err_cam); $('fb').hidden=false; return; } }
  rec.ondataavailable = ev => { if(ev.data && ev.data.size) chunks.push(ev.data); };
  rec.onstop = () => {
    blob = new Blob(chunks, {type: (rec.mimeType||mime).split(';')[0]});
    mime = blob.type || mime;
    $('redo').disabled=false; $('next').disabled=false;
    $('state').textContent = T.rec_saved + ' · ' + fmt(elapsed);
  };
  rec.start(250);
  recording=true; t0=Date.now();
  $('shutter').classList.add('live'); $('pill').classList.add('live');
  $('redo').disabled=true; $('next').disabled=true;
  $('state').textContent = T.rec_live;
  timer = setInterval(()=>{
    elapsed = (Date.now()-t0)/1000;
    $('clock').textContent = fmt(elapsed);
    $('fill').style.width = Math.min(100, elapsed/MAXSEC*100)+'%';
    if(elapsed >= MAXSEC){ stopRec(); $('state').textContent = T.too_long; }
  }, 200);
}

function stopRec(){
  if(!recording) return;
  recording=false; clearInterval(timer);
  try{ rec && rec.state!=='inactive' && rec.stop(); }catch(e){}
  $('shutter').classList.remove('live'); $('pill').classList.remove('live');
}

async function upload(){
  if(!blob || busy) return;
  busy=true;
  $('next').disabled=true; $('redo').disabled=true; $('shutter').disabled=true;
  const CH = 1024*1024;
  const total = Math.max(1, Math.ceil(blob.size/CH));
  const ext = (mime.indexOf('mp4')>-1) ? 'mp4' : 'webm';
  try{
    for(let i=0;i<total;i++){
      const part = blob.slice(i*CH, Math.min(blob.size,(i+1)*CH));
      const last = (i===total-1) ? 1 : 0;
      const url = 'apply_upload.php?t='+encodeURIComponent(TOKEN)
        +'&q='+QS[qi].n+'&seq='+i+'&last='+last
        +'&secs='+Math.round(elapsed)+'&mime='+ext;
      $('state').textContent = T.sending + ' ' + Math.round((i/total)*100) + '%';
      let r=null, tries=0;
      while(tries<3){
        try{
          r = await fetch(url,{method:'POST', body:part, headers:{'Content-Type':'application/octet-stream'}});
          if(r.ok) break;
        }catch(e){ r=null; }
        tries++; await new Promise(s=>setTimeout(s, 900*tries));
      }
      if(!r || !r.ok) throw new Error('chunk');
      if(last){
        const j = await r.json();
        if(!j.ok) throw new Error(j.error||'save');
        done.add(QS[qi].n);
      }
    }
    $('state').textContent = T.sent;
    busy=false;
    if(done.size >= QS.length){ finish(); return; }
    qi = firstUnanswered();
    if(qi>=QS.length){ finish(); return; }
    paintQ();
  }catch(e){
    busy=false;
    showErr(T.upload_fail);
    $('next').disabled=false; $('redo').disabled=false; $('shutter').disabled=false;
    $('state').textContent = T.rec_saved;
  }
}

function finish(){
  if(stream) stream.getTracks().forEach(t=>t.stop());
  paneShow('p-done');
}

$('begin').onclick = async () => {
  qi = firstUnanswered();
  if(qi >= QS.length){ finish(); return; }
  paneShow('p-rec');
  paintQ();
  await openCamera();
};
$('shutter').onclick = () => recording ? stopRec() : startRec();
$('redo').onclick = () => { blob=null; paintQ(); };
$('next').onclick = () => { if(recording) stopRec(); setTimeout(upload, 260); };

// Fallback: the phone's own camera app hands us a file, which we send the same way.
$('fbfile').onchange = ev => {
  const f = ev.target.files && ev.target.files[0];
  if(!f) return;
  blob = f; mime = f.type || 'video/mp4'; elapsed = 0;
  $('state').textContent = T.rec_saved;
  $('next').disabled=false; $('redo').disabled=false;
};

window.addEventListener('pagehide', () => { if(stream) stream.getTracks().forEach(t=>t.stop()); });
</script>
<?php endif; ?>
</div>
</body>
</html>
