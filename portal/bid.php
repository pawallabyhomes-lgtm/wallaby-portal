<?php
// bid.php - the sub's side of a bid request (pack 3.0). Keyless: the token in the link is the only
// credential, it names one partner on one request, and it dies a few days after the due date.
// Four short steps in plain words, English or Spanish: the job, a site visit, your price, anything else.
// One price for the whole job is enough; anyone can price each item instead.
// Shows the town only. Never the client, the address, dollar amounts (other than the sub's own), other subs or other vendors.
// bid.php?preview=<request>&as=<n> lets a signed-in office user see exactly what sub n sees. Nothing is saved in a preview.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/bid_lib.php';
require_once __DIR__ . '/bid2_lib.php';

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
$ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? ($_SERVER['REMOTE_ADDR'] ?? '');

// simple per-IP rate limit: 120 hits per 10 minutes
$rl = DATA_DIR . '/bids/.rl-' . substr(hash('sha256', (string)$ip), 0, 16);
$hits = is_file($rl) && time() - filemtime($rl) < 600 ? (int)file_get_contents($rl) : 0;
if ($hits > 120){ http_response_code(429); exit('Too many requests. Try again in a few minutes.'); }
if (!is_dir(DATA_DIR . '/bids')) @mkdir(DATA_DIR . '/bids', 0755, true);
@file_put_contents($rl, (string)($hits + 1));

$preview = isset($_GET['preview']);
$raw = '';
if ($preview){
  if (!function_exists('is_admin') || !is_admin()){ http_response_code(404); exit('Not found.'); }
  $r = load_bid((string)$_GET['preview']); $ri = (int)($_GET['as'] ?? 0);
  if ($r && function_exists('user_can_open_job')){ $j = load_job($r['job']); if (!$j || !user_can_open_job($j)) $r = null; }
  if (!$r || !isset($r['recipients'][$ri])){ $r = null; $ri = -1; }
} else {
  $raw = (string)($_GET['t'] ?? $_POST['t'] ?? '');
  [$r, $ri] = bid_find_by_token($raw);
}

// ---------------------------------------------------------------- the words, both languages
$TX = [
 'en' => [
  'job_title' => '{trade} job, {town}', 'where' => 'A home in {town}', 'from' => 'from {brand}',
  'steps' => ['The job', 'Site visit', 'Your price', 'Anything else?'], 'step_of' => 'Step {n} of {m}',
  'due' => 'Price due', 'files' => 'Drawings and photos', 'files_tap' => 'Tap one to open it.', 'next' => 'Next', 'back' => 'Back',
  'what_need' => 'What we need', 'items_n' => 'items',
  'visit_q' => 'Do you want to see the site?', 'visit_hint' => 'Pick a time. You meet {me} there.', 'no_visit' => 'I don\'t need a visit', 'none_fit' => 'None of these times work',
  'booked' => 'Booked: {slot}.', 'booked_b' => '{me} knows. {me} will text you the address.', 'taken' => 'taken', 'taken_now' => 'Sorry, someone just took that time. Pick another one.',
  'visit_no_done' => 'OK, no visit.', 'visit_other_done' => 'OK. {me} will call you to find a time.', 'visit_text' => 'Site visit: {walk}', 'visit_call' => 'Call {me} to set a time.',
  'price_q' => 'What is your price for the whole job?', 'price_hint' => 'One number is fine. Put in everything you will do.', 'each_instead' => 'Price each item instead', 'one_instead' => 'Give one price instead',
  'each_q' => 'Price each item', 'each_hint' => 'For each item, tap one. Then type your price.', 'in' => 'I do it', 'out' => 'Not me', 'others' => 'Someone else', 'yes' => 'Yes', 'no' => 'No',
  'extra' => 'extra, not in your total', 'per' => '$ per {unit}', 'lump' => '$ for this item', 'measure' => 'You measure this one. How much?', 'how_much' => 'How many {unit}', 'total' => 'Your total',
  'more_q' => 'Anything else?', 'skip' => 'You can skip all of this.', 'start_q' => 'When can you start?', 'start_q_sup' => 'When can you have it?', 'not_q' => 'What is not in your price?', 'not_ph' => 'Example: the sealer',
  'photo_q' => 'A photo of your quote', 'add_photo' => '+ Add a photo or PDF', 'send' => 'Send my price',
  'need_price' => 'Type your price first.', 'need_line' => 'Put a price on at least one item.',
  'done_t' => 'Thanks! We got your price.', 'done_s' => '{me} will call you if you get the job. You can change your price until {due}.', 'change' => 'Change my price',
  'how_one' => 'One price for the whole job', 'how_lines' => 'Priced item by item', 'your_files' => 'Files you sent', 'start' => 'Start', 'not_in' => 'Not in your price', 'visit' => 'Site visit',
  'call' => 'Call {me}', 'not_me' => 'Not for me', 'not_me_q' => 'Tell us this job is not for you?', 'why' => 'Why? You can skip this.',
  'r_booked' => 'Too busy', 'r_far' => 'Too far', 'r_scope' => 'Not my kind of work', 'not_me_yes' => 'Yes, not for me', 'not_me_no' => 'Go back',
  'not_me_done' => 'Thanks for telling us. We will ask you next time.',
  'ask_q' => 'Have a question?', 'ask_ph' => 'Type your question', 'ask_send' => 'Send question', 'ask_done' => 'Sent. {me} will answer you.',
  'only' => 'Only {brand} sees your price.', 'until' => 'This link works until {until}.',
  'closed_t' => 'This job is closed', 'closed_s' => 'Prices were due {due}. Still want to price it? Call {me}.', 'arch_s' => 'Questions? Call {me}.',
  'declined_t' => 'You told us this one is not for you.', 'declined_s' => 'Changed your mind? Call {me}.',
  'sent_ok' => 'Thanks! We got your price.', 'preview' => 'Preview. This is what {name} sees. Nothing you tap here is saved.',
 ],
 'es' => [
  'job_title' => 'Trabajo de {trade}, {town}', 'where' => 'Una casa en {town}', 'from' => 'de {brand}',
  'steps' => ['El trabajo', 'Visita', 'Su precio', '¿Algo más?'], 'step_of' => 'Paso {n} de {m}',
  'due' => 'Precio para', 'files' => 'Planos y fotos', 'files_tap' => 'Toque uno para abrirlo.', 'next' => 'Siguiente', 'back' => 'Atrás',
  'what_need' => 'Lo que necesitamos', 'items_n' => 'partes',
  'visit_q' => '¿Quiere ver el sitio?', 'visit_hint' => 'Escoja una hora. Se ve con {me} allá.', 'no_visit' => 'No necesito visita', 'none_fit' => 'Ninguna hora me sirve',
  'booked' => 'Reservado: {slot}.', 'booked_b' => '{me} ya sabe. {me} le manda la dirección por texto.', 'taken' => 'ocupado', 'taken_now' => 'Perdón, alguien acaba de tomar esa hora. Escoja otra.',
  'visit_no_done' => 'Está bien, sin visita.', 'visit_other_done' => 'Está bien. {me} le llama para buscar una hora.', 'visit_text' => 'Visita: {walk}', 'visit_call' => 'Llame a {me} para escoger una hora.',
  'price_q' => '¿Cuál es su precio por todo el trabajo?', 'price_hint' => 'Un solo número está bien. Incluya todo lo que va a hacer.', 'each_instead' => 'Mejor precio por cada parte', 'one_instead' => 'Mejor un solo precio',
  'each_q' => 'Precio por cada parte', 'each_hint' => 'En cada parte, toque una. Luego escriba su precio.', 'in' => 'Lo hago', 'out' => 'No', 'others' => 'Otro lo hace', 'yes' => 'Sí', 'no' => 'No',
  'extra' => 'extra, no va en su total', 'per' => '$ por {unit}', 'lump' => '$ por esta parte', 'measure' => 'Esta la mide usted. ¿Cuánto?', 'how_much' => 'Cuántos {unit}', 'total' => 'Su total',
  'more_q' => '¿Algo más?', 'skip' => 'Puede saltar todo esto.', 'start_q' => '¿Cuándo puede empezar?', 'start_q_sup' => '¿Cuándo lo puede tener?', 'not_q' => '¿Qué no incluye su precio?', 'not_ph' => 'Ejemplo: el sellador',
  'photo_q' => 'Una foto de su cotización', 'add_photo' => '+ Agregar foto o PDF', 'send' => 'Mandar mi precio',
  'need_price' => 'Primero escriba su precio.', 'need_line' => 'Ponga precio a una parte por lo menos.',
  'done_t' => '¡Gracias! Recibimos su precio.', 'done_s' => '{me} le llama si le damos el trabajo. Puede cambiar su precio hasta el {due}.', 'change' => 'Cambiar mi precio',
  'how_one' => 'Un solo precio por todo', 'how_lines' => 'Precio por cada parte', 'your_files' => 'Archivos que mandó', 'start' => 'Empieza', 'not_in' => 'No incluye', 'visit' => 'Visita',
  'call' => 'Llamar a {me}', 'not_me' => 'No es para mí', 'not_me_q' => '¿Avisarnos que este trabajo no es para usted?', 'why' => '¿Por qué? Puede saltar esto.',
  'r_booked' => 'Muy ocupado', 'r_far' => 'Muy lejos', 'r_scope' => 'No es mi tipo de trabajo', 'not_me_yes' => 'Sí, no es para mí', 'not_me_no' => 'Regresar',
  'not_me_done' => 'Gracias por avisar. Le preguntamos la próxima vez.',
  'ask_q' => '¿Tiene una pregunta?', 'ask_ph' => 'Escriba su pregunta', 'ask_send' => 'Mandar pregunta', 'ask_done' => 'Enviada. {me} le contesta.',
  'only' => 'Solo {brand} ve su precio.', 'until' => 'Este enlace sirve hasta el {until}.',
  'closed_t' => 'Este trabajo ya cerró', 'closed_s' => 'Los precios eran para el {due}. ¿Todavía quiere dar precio? Llame a {me}.', 'arch_s' => '¿Preguntas? Llame a {me}.',
  'declined_t' => 'Nos dijo que este trabajo no es para usted.', 'declined_s' => '¿Cambió de opinión? Llame a {me}.',
  'sent_ok' => '¡Gracias! Recibimos su precio.', 'preview' => 'Vista previa. Esto es lo que ve {name}. Nada se guarda.',
 ],
];

function bp_head($title, $lang){ ?>
<!DOCTYPE html><html lang="<?=$lang?>" class="l-<?=$lang?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"><meta name="robots" content="noindex, nofollow"><meta name="color-scheme" content="light only">
<title><?=bid2_e($title)?></title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<script>document.documentElement.classList.add('js')</script>
<style>
:root{color-scheme:light only;--forest:#1b2a22;--ivory:#f6f2ea;--paper:#fbf9f4;--sand:#ece4d6;--ink:#23271f;--muted:#5f645a;--line:#e0d8c8;--bronze:#b08850;--gold:#d8b878;--red:#a33b2e;--green:#2c6437;--ok-bg:#e8f1e7;--ok-line:#bcd6bc;--warn-bg:#f8eed8;--warn-line:#e6cf9c;--bad-bg:#f6e6e2;--bad-line:#dcb4ac}
*{box-sizing:border-box}
html,body{background:var(--ivory)}
body{margin:0;color:var(--ink);font-family:Jost,'Avenir Next','Segoe UI',system-ui,sans-serif;font-weight:400;font-size:17px;line-height:1.5;-webkit-text-size-adjust:100%}
main{max-width:540px;margin:0 auto;padding:14px 16px calc(40px + env(safe-area-inset-bottom))}
html.l-en .es,html.l-es .en{display:none!important}
.brandrow{display:flex;justify-content:space-between;align-items:center;gap:8px}
.brand{font-family:'Cormorant Garamond',serif;font-weight:600;font-size:14px;letter-spacing:.1em;text-transform:uppercase;color:var(--bronze)}
.lang{display:inline-flex;border:1px solid var(--line);border-radius:999px;overflow:hidden;background:var(--paper)}
.lang a{font-size:14px;padding:7px 12px;color:var(--muted);text-decoration:none;min-height:36px;display:inline-flex;align-items:center}
html.l-en .lang a[data-l=en],html.l-es .lang a[data-l=es]{background:var(--forest);color:var(--ivory)}
h1{font-family:'Cormorant Garamond',serif;font-weight:600;font-size:30px;line-height:1.1;color:var(--forest);margin:10px 0 2px}
.pr{font-size:15px;color:var(--muted)}
.banner{background:var(--warn-bg);border:1px solid var(--warn-line);color:#6e5320;border-radius:10px;padding:9px 12px;font-size:14px;margin:0 0 10px}
.flash{background:var(--ok-bg);border:1px solid var(--ok-line);color:var(--green);border-radius:12px;padding:11px 13px;font-size:16px;margin:12px 0}
.err{background:var(--bad-bg);border:1px solid var(--bad-line);color:var(--red);border-radius:12px;padding:11px 13px;font-size:16px;margin:12px 0}
.steps{display:grid;grid-template-columns:repeat(var(--m,4),1fr);gap:4px;margin:14px 0 8px}
.steps span{display:flex;flex-direction:column;align-items:center;gap:3px;font-size:12.5px;color:var(--muted);text-align:center;line-height:1.2}
.steps i{font-style:normal;width:28px;height:28px;border-radius:50%;display:grid;place-items:center;background:var(--sand);color:var(--muted);font-weight:600;font-size:14px}
.steps span.on{color:var(--forest);font-weight:600}.steps span.on i{background:var(--forest);color:var(--ivory)}.steps span.done i{background:var(--green);color:var(--ivory)}
html:not(.js) .steps{display:none}
.card{background:#fff;border:1px solid var(--line);border-radius:14px;padding:14px;margin:10px 0}
.card.ok{background:var(--ok-bg);border-color:var(--ok-line);color:var(--green)}
.q{display:block;font-weight:600;font-size:19px;color:var(--ink);line-height:1.3;margin:0 0 4px}
.small{font-size:14px;color:var(--muted)}
.duebox{display:flex;justify-content:space-between;align-items:baseline;gap:8px;background:var(--bad-bg);border:1px solid var(--bad-line);border-radius:10px;padding:8px 12px;margin-bottom:8px}
.duebox span{color:var(--muted);font-size:15px}.duebox b{color:var(--red);font-size:18px}
.chunk b{display:block;font-weight:600;margin-top:8px}
.chunk ul{margin:4px 0 6px;padding-left:22px}
.chunk li{margin:4px 0;line-height:1.45}
.doc{display:flex;justify-content:space-between;gap:8px;align-items:center;padding:10px 0;border-top:1px solid var(--line);font-size:15px}
.doc:first-of-type{border-top:0}
.doc a,.doc span.open{color:var(--forest);font-weight:500;text-decoration:none;border:1px solid var(--line);border-radius:9px;padding:7px 12px;min-height:40px;display:inline-flex;align-items:center;white-space:nowrap}
.opts{display:grid;gap:8px}
.opts.two{grid-template-columns:1fr 1fr}
.optb,.opts button{display:flex;align-items:center;justify-content:center;text-align:center;min-height:54px;border:1px solid var(--line);background:var(--paper);border-radius:12px;font:inherit;font-size:17px;cursor:pointer;padding:8px;color:var(--ink);width:100%}
.opts button[aria-pressed=true]{background:var(--forest);color:var(--ivory);border-color:var(--forest)}
.opts button.taken,.opts button:disabled{opacity:.45;text-decoration:line-through;cursor:not-allowed}
.vh{position:absolute;opacity:0;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}
.optb{position:relative}
input.vh:checked + .optb{background:var(--forest);color:var(--ivory);border-color:var(--forest)}
input.vh:focus-visible + .optb{outline:2px solid var(--bronze);outline-offset:2px}
.booked{background:var(--ok-bg);border:1px solid var(--ok-line);border-radius:10px;padding:10px 12px;font-size:16px;color:var(--green);margin-top:10px}
.moneyin{display:flex;align-items:center;gap:6px;border:2px solid var(--forest);border-radius:12px;padding:6px 12px;background:var(--paper)}
.moneyin span{font-family:'Cormorant Garamond',serif;font-size:36px;color:var(--forest)}

input[type=text],textarea{width:100%;border:1px solid var(--line);border-radius:10px;padding:10px 11px;font:inherit;font-size:17px;background:var(--paper);min-height:48px;color:var(--ink)}
textarea{min-height:90px}
input:focus,textarea:focus{outline:2px solid var(--bronze);outline-offset:1px}
.moneyin input[type=text]{border:0;background:transparent;font-family:'Cormorant Garamond',serif;font-size:40px;font-weight:600;color:var(--forest);width:100%;min-width:0;min-height:0;outline:none;padding:2px 0;font-variant-numeric:lining-nums tabular-nums}
.moneyin:focus-within{outline:2px solid var(--bronze);outline-offset:2px}
.big,h1{font-variant-numeric:lining-nums}
.lab{display:block;font-weight:600;font-size:16px;margin:16px 0 6px;color:var(--ink)}
.linkbtn{display:inline-block;background:none;border:0;color:var(--bronze);font:inherit;font-weight:500;cursor:pointer;padding:10px 0;font-size:16px;text-decoration:underline;text-underline-offset:3px}
.ln{padding:12px 0;border-top:1px solid var(--line)}
.ln:first-of-type{border-top:0}
.ln .t{font-size:16px;font-weight:500;line-height:1.4}
.qq{display:inline-block;margin-top:4px;font-size:13px;color:var(--muted);border:1px solid var(--line);border-radius:999px;padding:1px 9px}
.qq.opt{border-color:var(--warn-line);background:var(--warn-bg);color:#7a5a1c}
.io{display:grid;grid-template-columns:repeat(3,1fr);gap:5px;margin:8px 0 6px}
.io.two{grid-template-columns:1fr 1fr}
.io .optb{min-height:44px;font-size:15px;border-radius:10px;padding:4px}
.io input.vh[value=out]:checked + .optb,.io input.vh[value=no]:checked + .optb{background:#5b4632;border-color:#5b4632}
.io input.vh[value=others]:checked + .optb{background:#4a5a63;border-color:#4a5a63}
.pin{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:8px;align-items:center}
.pin.two{grid-template-columns:minmax(0,1fr) minmax(0,1fr)}
.pin .eq{font-size:14px;color:var(--muted);white-space:nowrap;font-variant-numeric:tabular-nums}
.ln.off .pin{display:none}
.sumrow{display:flex;justify-content:space-between;font-size:18px;font-weight:600;border-top:2px solid var(--line);margin-top:6px;padding-top:10px;font-variant-numeric:tabular-nums}
#mode-one:checked ~ .sec-lines,#mode-lines:checked ~ .sec-one{display:none}
.filebtn{display:flex;align-items:center;justify-content:center;border:1px dashed var(--bronze);color:var(--bronze);background:transparent;border-radius:12px;min-height:52px;cursor:pointer;font-size:16px;margin-top:4px}
.fname{font-size:14px;color:var(--muted);margin-top:6px}
.bigbtn{display:block;width:100%;min-height:56px;border:0;border-radius:12px;background:var(--forest);color:var(--ivory);font:inherit;font-size:18px;font-weight:600;cursor:pointer;margin:12px 0 0;text-align:center;text-decoration:none;line-height:56px;padding:0 12px}
.bigbtn.ghost{background:transparent;color:var(--forest);border:1px solid var(--line)}
.nav{display:grid;grid-template-columns:1fr 1.6fr;gap:8px;align-items:end}
html:not(.js) .nav{display:none}
html.js section[data-step]:not(.on){display:none}
.foot{border-top:1px solid var(--line);margin-top:18px;padding-top:12px;display:grid;gap:6px;justify-items:center;text-align:center}
.foot .callbtn{display:flex;align-items:center;justify-content:center;width:100%;min-height:50px;border:1px solid var(--line);background:#fff;border-radius:12px;color:var(--forest);font-weight:600;text-decoration:none;font-size:17px}
.foot details{width:100%}
.foot summary{list-style:none;cursor:pointer;color:var(--muted);text-decoration:underline;text-underline-offset:3px;padding:10px 0;font-size:16px}
.foot summary::-webkit-details-marker{display:none}
.box{border:1px solid var(--line);background:#fff;border-radius:12px;padding:12px;text-align:left;margin-top:4px}
.box.bad{border-color:var(--bad-line);background:var(--bad-bg)}
.box .g2{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:10px}
.box .g2 button{min-height:50px;border-radius:12px;font:inherit;font-size:16px;cursor:pointer;border:1px solid var(--line);background:#fff;color:var(--forest)}
.box .g2 button.dark{background:var(--forest);color:var(--ivory);border-color:var(--forest)}
.chips{display:flex;flex-wrap:wrap;gap:6px;margin-top:8px}
.chips .optb{min-height:40px;font-size:15px;padding:4px 12px;border-radius:999px;width:auto}
.dl{display:grid;grid-template-columns:auto 1fr;gap:4px 12px;font-size:16px;margin:10px 0 0;color:var(--ink)}
.dl dt{color:var(--muted)}.dl dd{margin:0;min-width:0;overflow-wrap:anywhere}
.big{font-family:'Cormorant Garamond',serif;font-size:44px;font-weight:600;color:var(--forest);margin:4px 0;font-variant-numeric:lining-nums tabular-nums;line-height:1.1}
.msg{min-height:0}
</style></head><body><main>
<?php }

// the strings, with fill-ins, in one or both languages
function bp_vars($r, $lang, $extra = []){
  $b = bid2_brand($r);
  $v = ['{trade}' => $lang === 'es' ? bid2_trade_es($r) : strtolower((string)$r['trade']), '{town}' => (string)$r['area'], '{brand}' => $b['name'], '{me}' => bid2_me($r),
        '{due}' => bid2_due($r, $lang), '{until}' => bid2_until($r, $lang), '{walk}' => (string)($r['walk'] ?? '')];
  return $extra + $v;
}
function bp_t($k, $lang, $extra = []){ global $TX, $r; return strtr($TX[$lang][$k] ?? $TX['en'][$k] ?? $k, bp_vars($r, $lang, $extra)); }
/** Both languages as two spans; CSS shows the one in use. */
function bp_tt($k, $extra = [], $extraEs = null){
  $en = bp_t($k, 'en', $extra); $es = bp_t($k, 'es', $extraEs ?? $extra);
  if ($en === $es) return bid2_e($en);
  return '<span class="en">' . bid2_e($en) . '</span><span class="es">' . bid2_e($es) . '</span>';
}
/** Attribute pair for placeholders: data-en / data-es, the page swaps them. */
function bp_ph($k, $lang, $extra = [], $extraEs = null){
  $en = bp_t($k, 'en', $extra); $es = bp_t($k, 'es', $extraEs ?? $extra);
  return ' placeholder="' . bid2_e($lang === 'es' ? $es : $en) . '" data-en="' . bid2_e($en) . '" data-es="' . bid2_e($es) . '"';
}
function bp_cap($s){ return mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1); }

// ---------------------------------------------------------------- a link that is not right
if (!$r || $ri < 0){
  http_response_code(404);
  $lang = bid2_lang((string)($_GET['lang'] ?? 'en'));
  bp_head('Price request', $lang);
  echo '<div class="brand">Wallaby</div><h1><span class="en">This link is not right</span><span class="es">Este enlace no sirve</span></h1>'
     . '<p class="en">It may be cut short, or a newer email replaced it. Open our latest email, or call us and we will send a new one.</p>'
     . '<p class="es">Puede estar cortado, o un correo nuevo lo reemplazó. Abra nuestro último correo, o llámenos y le mandamos uno nuevo.</p></main></body></html>';
  exit;
}

// v1.7: the partner is Unapproved, so the link no longer works (view and submit). Neutral words, no reason given.
if (!$preview && bid_link_blocked($r, $ri)){
  http_response_code(403);
  if (($_POST['ajax'] ?? '') === '1'){ header('Content-Type: application/json'); exit(json_encode(['ok' => false, 'error' => BID_LINK_BLOCKED_MSG . '.'])); }
  bp_head('Price request', 'en');
  echo '<div class="brand">Wallaby</div><h1>' . bid2_e(BID_LINK_BLOCKED_MSG) . '</h1><p>If you have a question about this job, please call our office.</p></main></body></html>';
  exit;
}

$rc = $r['recipients'][$ri];
$P = load_partner((string)$rc['partner']);
$b = bid2_brand($r);
$alive = $preview ? true : bid_link_alive($r);
$lang = isset($_GET['lang']) ? bid2_lang((string)$_GET['lang']) : (isset($_POST['lang']) ? bid2_lang((string)$_POST['lang']) : bid2_partner_lang($P));
$isPrice = bid_is_price($r);
$base = $preview ? ['preview' => $r['id'], 'as' => $ri] : ['t' => $raw];
$url = function(array $q = []) use ($base, &$lang){ return 'bid.php?' . http_build_query($base + ['lang' => $lang] + $q); };
$err = ''; $sticky = null;
$notifyUrl = rtrim(PORTAL_BASE_URL, '/') . '/bids.php?id=' . $r['id'];

// ---------------------------------------------------------------- what the sub did
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !$preview){
  $act = (string)($_POST['act'] ?? '');
  $ajax = (($_POST['ajax'] ?? '') === '1');
  $done = '';
  $phone = (string)($P['contact']['phone'] ?? '');
  if (!$alive){ $err = 'closed'; }
  elseif ($act === 'book'){
    [$good, $why, $slot] = bid2_book($r, $ri, (string)($_POST['slot'] ?? ''));
    if ($good){
      save_bid($r);
      if (!function_exists('sv_owns_visit_mail') || !sv_owns_visit_mail()) portal_notify('Site visit booked: ' . $rc['name'] . ', ' . bid2_slot_label($slot), $rc['name'] . ' booked a site visit for ' . $r['title'] . ' on ' . bid2_slot_label($slot) . ".\nText them the address." . ($phone !== '' ? "\nPhone: " . $phone : ''),
        ['heading' => 'Site visit booked', 'sub' => $r['title'], 'rows' => ['Sub' => $rc['name'], 'When' => bid2_slot_label($slot), 'Phone' => $phone ?: '-'], 'note' => 'Text them the address. The page never shows it.', 'cta' => [$notifyUrl, 'Open the request']]);
      $done = 'booked';
    } else $err = $why === 'taken' ? 'taken' : 'gone';
    if ($ajax){ header('Content-Type: application/json'); echo json_encode(['ok' => $good, 'why' => $why, 'en' => $good ? bp_t('booked', 'en', ['{slot}' => bid2_slot_label($slot, 'en')]) . ' ' . bp_t('booked_b', 'en') : bp_t('taken_now', 'en'), 'es' => $good ? bp_t('booked', 'es', ['{slot}' => bid2_slot_label($slot, 'es')]) . ' ' . bp_t('booked_b', 'es') : bp_t('taken_now', 'es')]); exit; }
  }
  elseif ($act === 'visit'){
    $kind = (($_POST['kind'] ?? '') === 'other_time') ? 'other_time' : 'no_need';
    if (bid2_visit_other($r, $ri, $kind)){
      save_bid($r);
      if ($kind === 'other_time' && (!function_exists('sv_owns_visit_mail') || !sv_owns_visit_mail())) portal_notify('Needs another visit time: ' . $rc['name'], $rc['name'] . ' wants to see the site for ' . $r['title'] . ' but none of the times work. Call them.' . ($phone !== '' ? "\nPhone: " . $phone : ''),
        ['heading' => 'Site visit: call them', 'sub' => $r['title'], 'rows' => ['Sub' => $rc['name'], 'Phone' => $phone ?: '-'], 'cta' => [$notifyUrl, 'Open the request']]);
      $done = $kind === 'other_time' ? 'visit_other' : 'visit_no';
    }
    if ($ajax){ header('Content-Type: application/json'); echo json_encode(['ok' => $done !== '', 'en' => bp_t($done === 'visit_other' ? 'visit_other_done' : 'visit_no_done', 'en'), 'es' => bp_t($done === 'visit_other' ? 'visit_other_done' : 'visit_no_done', 'es')]); exit; }
  }
  elseif ($act === 'bid'){
    [$good, $why] = bid2_submit($r, $ri, $_POST, $_FILES['files'] ?? [], $ip);
    if ($good){
      save_bid($r);
      $bb = $r['recipients'][$ri]['bid'];
      portal_notify('Price in: ' . $rc['name'] . ', ' . $r['trade'] . ', ' . bid_fmt0($bb['total']),
        $rc['name'] . ' sent a price of ' . bid_fmt0($bb['total']) . ' for ' . $r['title'] . ".\n\nOpen it: " . $notifyUrl,
        ['heading' => 'Price received', 'sub' => $r['title'], 'rows' => ['Sub' => $rc['name'], 'Price' => bid_fmt0($bb['total']), 'How' => $bb['mode'] === 'one' ? 'One price' : 'Item by item', 'Start' => $bb['start'] ?: '-', 'Not included' => $bb['exclusions'] ?: '-'], 'cta' => [$notifyUrl, 'Compare the prices']]);
      $done = 'sent';
    } else { $err = $why; $sticky = $_POST; }
  }
  elseif ($act === 'decline'){
    $reason = (string)($_POST['reason'] ?? 'other');
    if (bid_decline($r, $ri, $reason, '')){
      save_bid($r);
      portal_notify('Not for them: ' . $rc['name'] . ', ' . $r['trade'], $rc['name'] . ' said ' . $r['title'] . ' is not for them (' . (BID_DECLINE_REASONS[$r['recipients'][$ri]['declined_reason']] ?? '') . ').',
        ['heading' => 'Said no thanks', 'sub' => $r['title'], 'cta' => [$notifyUrl, 'Open the request']]);
      $done = 'declined';
    }
  }
  elseif ($act === 'question'){
    $q = trim((string)($_POST['text'] ?? ''));
    if ($q !== '' && bid_question($r, $ri, $q)){
      save_bid($r);
      portal_notify('Question from ' . $rc['name'] . ': ' . $r['trade'], $rc['name'] . ' asked on ' . $r['title'] . ":\n\n" . $q,
        ['heading' => 'Question from a sub', 'sub' => $r['title'], 'message' => $q, 'cta' => [$notifyUrl, 'Answer it']]);
      $done = 'asked';
    }
  }
  if ($done !== '' && $err === ''){ header('Location: ' . $url(['m' => $done]) . ($done === 'booked' || $done === 'visit_no' || $done === 'visit_other' ? '#visit' : '')); exit; }
  $rc = $r['recipients'][$ri];
} elseif (!$preview){
  bid_mark_opened($r, $ri, $ip);
  save_bid($r);
  $rc = $r['recipients'][$ri];
}

$m = (string)($_GET['m'] ?? '');
$bid = $rc['bid'] ?? null;
$change = !empty($_GET['change']) || $sticky !== null;
$tradeEn = bp_cap(strtolower((string)$r['trade']));
bp_head($tradeEn . ' job, ' . $r['area'] . ' - ' . $b['name'], $lang);
$tel = $b['tel'] !== '' ? $b['tel'] : preg_replace('/[^0-9+]/', '', $b['phone']);
?>
<?php if ($preview){ ?><div class="banner"><?=bp_tt('preview', ['{name}' => $rc['name']])?></div><?php } ?>
<div class="brandrow"><span class="brand"><?=bid2_e($b['name'])?></span>
  <span class="lang" role="group" aria-label="Language"><a href="<?=bid2_e($url(['lang' => 'en']))?>" data-l="en" lang="en">English</a><a href="<?=bid2_e($url(['lang' => 'es']))?>" data-l="es" lang="es">Español</a></span></div>
<h1><?php if ($isPrice){ ?><span class="en"><?=bid2_e($r['trade'])?></span><span class="es"><?=bid2_e(bp_cap(bid2_trade_es($r)))?></span><?php } else { ?><span class="en"><?=bid2_e(bp_t('job_title', 'en', ['{trade}' => $tradeEn]))?></span><span class="es"><?=bid2_e(bp_t('job_title', 'es'))?></span><?php } ?></h1>
<div class="pr"><?=bp_tt('where')?> &middot; <?=bp_tt('from')?></div>

<?php
$flashKey = ['sent' => 'sent_ok', 'asked' => 'ask_done', 'visit_no' => 'visit_no_done', 'visit_other' => 'visit_other_done'][$m] ?? '';
if ($flashKey !== '' && $m !== 'sent'){ ?><div class="flash"><?=bp_tt($flashKey)?></div><?php }
if ($err !== '' && !in_array($err, ['closed', 'declined'], true)){ ?><div class="err"><?=bp_tt(['need_price' => 'need_price', 'need_line' => 'need_line', 'taken' => 'taken_now', 'gone' => 'taken_now'][$err] ?? 'need_price')?></div><?php }

// ---------------------------------------------------------------- closed / said no
$foot = function() use ($r, $b, $tel, $url, $preview, $alive, $rc, $raw, $lang){
  ?>
  <div class="foot">
    <?php if ($b['phone'] !== ''){ ?><a class="callbtn" href="tel:<?=bid2_e($tel)?>"><?=bp_tt('call')?>: <?=bid2_e($b['phone'])?></a><?php } ?>
    <?php if ($alive && ($rc['status'] ?? '') !== 'declined'){ ?>
    <details><summary><?=bp_tt('ask_q')?></summary>
      <form method="post" action="<?=bid2_e($url())?>" class="box"<?=$preview ? ' onsubmit="return false"' : ''?>><input type="hidden" name="t" value="<?=bid2_e($raw)?>"><input type="hidden" name="act" value="question"><input type="hidden" name="lang" value="<?=$lang?>">
        <textarea name="text" maxlength="800" required aria-label="Question"<?=bp_ph('ask_ph', $lang)?>></textarea>
        <button class="bigbtn"><?=bp_tt('ask_send')?></button></form></details>
    <?php if (($rc['status'] ?? '') !== 'bid'){ ?>
    <details class="notme"><summary><?=bp_tt('not_me')?></summary>
      <form method="post" action="<?=bid2_e($url())?>" class="box bad"<?=$preview ? ' onsubmit="return false"' : ''?>><input type="hidden" name="t" value="<?=bid2_e($raw)?>"><input type="hidden" name="act" value="decline"><input type="hidden" name="lang" value="<?=$lang?>">
        <div class="q" style="font-size:17px"><?=bp_tt('not_me_q')?></div>
        <div class="small"><?=bp_tt('why')?></div>
        <div class="chips"><?php foreach (['booked' => 'r_booked', 'far' => 'r_far', 'scope' => 'r_scope'] as $rk => $rl){ ?><label><input class="vh" type="radio" name="reason" value="<?=$rk?>"><span class="optb"><?=bp_tt($rl)?></span></label><?php } ?></div>
        <div class="g2"><button type="button" onclick="this.closest('details').open=false"><?=bp_tt('not_me_no')?></button><button class="dark"><?=bp_tt('not_me_yes')?></button></div></form></details>
    <?php } ?>
    <?php } ?>
    <p class="small" style="margin:6px 0 0"><?=bp_tt('only')?> <?=$alive ? bp_tt('until') : ''?></p>
  </div>
  <?php
};

if (!$alive){ ?>
  <?php $bpArch = function_exists('acc_job_archived') && acc_job_archived(load_job((string)($r['job'] ?? ''))); /* ARC1: the job is archived, not past its due day */ ?>
  <div class="card"><div class="q"><?=bp_tt('closed_t')?></div><p><?=bp_tt($bpArch ? 'arch_s' : 'closed_s')?></p></div>
  <?php $foot(); ?></main></body></html><?php exit; }
if (($rc['status'] ?? '') === 'declined'){ ?>
  <div class="card ok"><div class="q" style="color:inherit"><?=$m === 'declined' ? bp_tt('not_me_done') : bp_tt('declined_t')?></div><?php if ($m !== 'declined'){ ?><p style="margin:4px 0 0"><?=bp_tt('declined_s')?></p><?php } ?></div>
  <?php $foot(); ?></main></body></html><?php exit; }

// ---------------------------------------------------------------- their price is in
if ($bid && !$change){
  $one = (($bid['mode'] ?? '') === 'one' || !empty($bid['office']));
  $vis = $rc['visit'] ?? null; $vsl = $vis && ($vis['kind'] ?? '') === 'booked' ? bid2_slot_find($r, (string)$vis['slot']) : null;
  ?>
  <div class="card ok"><div class="q" style="color:inherit"><?=bp_tt('done_t')?></div>
    <div class="big"><?=bid2_e(bid_fmt0($bid['total']))?></div>
    <p style="margin:0"><?=bp_tt('done_s')?></p>
    <p class="small" style="margin:6px 0 0;color:inherit"><?=bp_tt($one ? 'how_one' : 'how_lines')?></p>
    <dl class="dl">
      <?php if (($bid['start_key'] ?? '') !== ''){ ?><dt><?=bp_tt('start')?></dt><dd><span class="en"><?=bid2_e(BID2_STARTS[$bid['start_key']])?></span><span class="es"><?=bid2_e(BID2_STARTS_ES[$bid['start_key']])?></span></dd><?php } elseif (($bid['start'] ?? '') !== ''){ ?><dt><?=bp_tt('start')?></dt><dd><?=bid2_e($bid['start'])?></dd><?php } ?>
      <?php if (trim((string)($bid['exclusions'] ?? '')) !== ''){ ?><dt><?=bp_tt('not_in')?></dt><dd><?=bid2_e($bid['exclusions'])?></dd><?php } ?>
      <?php if ($vsl){ ?><dt><?=bp_tt('visit')?></dt><dd><span class="en"><?=bid2_e(bid2_slot_label($vsl, 'en'))?></span><span class="es"><?=bid2_e(bid2_slot_label($vsl, 'es'))?></span></dd><?php } ?>
      <?php if (!empty($bid['attachments'])){ ?><dt><?=bp_tt('your_files')?></dt><dd><?php foreach ($bid['attachments'] as $at){ ?><div>&#128206; <?=bid2_e($at['label'])?></div><?php } ?></dd><?php } ?>
    </dl>
  </div>
  <a class="bigbtn ghost" href="<?=bid2_e($url(['change' => 1]))?>"><?=bp_tt('change')?></a>
  <?php $foot(); ?>
  <script>
  (function(){ var h = document.documentElement; document.querySelectorAll('.lang a').forEach(function(a){ a.addEventListener('click', function(e){ e.preventDefault(); var l = a.getAttribute('data-l'); h.className = h.className.replace(/\bl-(en|es)\b/, 'l-' + l); h.lang = l; try { history.replaceState(null, '', a.href); } catch(x){} }); }); })();
  </script>
  </main></body></html><?php exit;
}

// ---------------------------------------------------------------- the form, four short steps
$pricing = bid2_pricing($r);
$prev = $sticky ?? null;
if ($prev === null && $bid){
  $prev = ['mode' => ($bid['mode'] ?? 'one') === 'lines' ? 'lines' : 'one', 'total' => $bid['total'], 'start' => $bid['start_key'] ?? '', 'exclusions' => $bid['exclusions'] ?? '', 'lines' => []];
  foreach (($bid['lines'] ?? []) as $lid => $c) $prev['lines'][$lid] = ['status' => $c['status'], 'price' => $c['price'], 'qty' => $c['qty'] ?? '', 'yes' => ($c['yes'] === false ? 'no' : 'yes')];
}
$mode = $pricing === 'either' ? ((($prev['mode'] ?? '') === 'lines') ? 'lines' : 'one') : ($pricing === 'lines' ? 'lines' : 'one');
$slots = $isPrice ? [] : bid2_slots_open($r, (string)$rc['partner']);
$hasVisit = !$isPrice && ($slots || trim((string)$r['walk']) !== '');
$steps = $hasVisit ? ['job', 'visit', 'price', 'more'] : ['job', 'price', 'more'];
$stepNames = ['job' => 0, 'visit' => 1, 'price' => 2, 'more' => 3];
$startAt = $sticky !== null ? array_search('price', $steps, true) : (in_array($m, ['booked', 'visit_no', 'visit_other'], true) ? 1 : ($change ? array_search('price', $steps, true) : 0));
$visit = $rc['visit'] ?? null;
$fmtNum = function($v){ return $v === null || $v === '' ? '' : rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.'); };
?>
<div class="steps" style="--m:<?=count($steps)?>" aria-hidden="true"><?php foreach ($steps as $k => $s){ ?><span data-dot="<?=$k?>"><i><?=$k + 1?></i><span class="en"><?=bid2_e($TX['en']['steps'][$stepNames[$s]])?></span><span class="es"><?=bid2_e($TX['es']['steps'][$stepNames[$s]])?></span></span><?php } ?></div>

<form method="post" action="<?=bid2_e($url())?>" enctype="multipart/form-data" id="bidform" novalidate<?=$preview ? ' data-preview="1"' : ''?>>
<input type="hidden" name="t" value="<?=bid2_e($raw)?>"><input type="hidden" name="act" value="bid"><input type="hidden" name="lang" value="<?=$lang?>" id="langf">

<section data-step="0">
  <div class="card">
    <div class="duebox"><span><?=bp_tt('due')?></span><b><span class="en"><?=bid2_e(bid2_due($r, 'en'))?></span><span class="es"><?=bid2_e(bid2_due($r, 'es'))?></span></b></div>
    <?php foreach (['en', 'es'] as $L){ ?><div class="<?=$L?>"><?php foreach (bid2_plain($r, $L) as $ch){ ?><div class="chunk"><?php if ($ch['h'] !== ''){ ?><b><?=bid2_e($ch['h'])?></b><?php } ?><ul><?php foreach ($ch['items'] as $it){ ?><li><?=bid2_e($it)?></li><?php } ?></ul></div><?php } ?></div><?php } ?>
    <?php if ($isPrice && $r['lines']){ ?><div class="chunk"><b><?=bp_tt('what_need')?></b><ul><?php foreach ($r['lines'] as $ln){ $ql = bid2_line_qty_label($ln); ?><li><span class="en"><?=bid2_e(bid2_line_text($ln, 'en'))?><?=$ql !== '' ? ', ' . bid2_e($ql) : ''?></span><span class="es"><?=bid2_e(bid2_line_text($ln, 'es'))?><?=$ql !== '' ? ', ' . bid2_e(bid2_line_qty_label($ln, 'es')) : ''?></span></li><?php } ?></ul></div><?php } ?>
  </div>
  <?php if ($r['files']){ ?>
  <div class="card"><div class="q"><?=bp_tt('files')?></div><div class="small"><?=bp_tt('files_tap')?></div>
    <?php foreach ($r['files'] as $i => $f){ ?><div class="doc"><span><?=$f['type'] === 'img' ? '&#128247;' : '&#128196;'?> <?=bid2_e($f['label'])?></span><?php if ($preview){ ?><span class="open">Open</span><?php } else { ?><a href="bfile.php?t=<?=rawurlencode($raw)?>&amp;f=<?=$i?>" target="_blank" rel="noopener"><span class="en">Open</span><span class="es">Abrir</span></a><?php } ?></div><?php } ?>
  </div>
  <?php } ?>
</section>

<?php if ($hasVisit){ ?>
<section data-step="1" id="visit">
  <div class="card">
    <?php if ($slots){ ?>
    <div class="q"><?=bp_tt('visit_q')?></div><div class="small" style="margin-bottom:10px"><?=bp_tt('visit_hint')?></div>
    <div class="opts" id="slots">
      <?php foreach ($slots as $s){ $dis = !$s['mine'] && !$s['free']; ?>
      <button type="submit" form="visitf" name="slot" value="<?=bid2_e($s['id'])?>" aria-pressed="<?=$s['mine'] ? 'true' : 'false'?>"<?=$dis ? ' disabled class="taken"' : ''?> data-slot="<?=bid2_e($s['id'])?>"><span class="en"><?=bid2_e(bid2_slot_label($s, 'en'))?></span><span class="es"><?=bid2_e(bid2_slot_label($s, 'es'))?></span><?=$dis && !$s['past'] ? ' <span class="small">(' . bp_tt('taken') . ')</span>' : ''?></button>
      <?php } ?>
      <button type="submit" form="visitno" aria-pressed="<?=($visit['kind'] ?? '') === 'no_need' ? 'true' : 'false'?>" data-visit="no_need"><?=bp_tt('no_visit')?></button>
    </div>
    <div class="msg" id="visitmsg" aria-live="polite"><?php
      $mineS = null; foreach ($slots as $s) if ($s['mine']) $mineS = $s;
      if ($mineS){ ?><div class="booked"><span class="en"><?=bid2_e(bp_t('booked', 'en', ['{slot}' => bid2_slot_label($mineS, 'en')]) . ' ' . bp_t('booked_b', 'en'))?></span><span class="es"><?=bid2_e(bp_t('booked', 'es', ['{slot}' => bid2_slot_label($mineS, 'es')]) . ' ' . bp_t('booked_b', 'es'))?></span></div><?php }
      elseif (($visit['kind'] ?? '') === 'other_time'){ ?><div class="booked"><?=bp_tt('visit_other_done')?></div><?php }
      elseif (($visit['kind'] ?? '') === 'no_need'){ ?><div class="booked"><?=bp_tt('visit_no_done')?></div><?php } ?></div>
    <button type="submit" form="visitother" class="linkbtn" data-visit="other_time"><?=bp_tt('none_fit')?></button>
    <?php } else { ?>
    <div class="q"><?=bp_tt('visit_text')?></div><p class="small" style="margin:4px 0 0"><?=bp_tt('visit_call')?></p>
    <?php } ?>
  </div>
</section>
<?php } ?>

<section data-step="<?=$hasVisit ? 2 : 1?>">
  <?php if ($pricing === 'either'){ ?>
  <input type="radio" class="vh" name="mode" value="one" id="mode-one"<?=$mode === 'one' ? ' checked' : ''?>>
  <input type="radio" class="vh" name="mode" value="lines" id="mode-lines"<?=$mode === 'lines' ? ' checked' : ''?>>
  <?php } else { ?><input type="hidden" name="mode" value="<?=$mode?>"><?php } ?>
  <?php if ($pricing !== 'lines'){ ?>
  <div class="sec-one">
    <div class="card"><label class="q" for="total"><?=bp_tt('price_q')?></label><div class="small" style="margin-bottom:8px"><?=bp_tt('price_hint')?></div>
      <div class="moneyin"><span>$</span><input type="text" inputmode="decimal" id="total" name="total" value="<?=bid2_e($fmtNum($prev['total'] ?? ''))?>" placeholder="0" autocomplete="off"></div></div>
    <?php if ($pricing === 'either' && $r['lines']){ ?><label for="mode-lines" class="linkbtn" role="button"><?=bp_tt('each_instead')?></label><?php } ?>
  </div>
  <?php } ?>
  <?php if ($pricing !== 'one' && $r['lines']){ ?>
  <div class="sec-lines">
    <div class="card"><div class="q"><?=bp_tt('each_q')?></div><div class="small"><?=bp_tt('each_hint')?></div>
    <?php foreach ($r['lines'] as $n => $ln){
      $id = $ln['id']; $pv = $prev['lines'][$id] ?? [];
      $st = (string)($pv['status'] ?? 'in'); if (!isset(BID_LINE_STATUS[$st])) $st = 'in';
      $q = bid_qty($ln['qty']); $meas = bid2_line_measure($ln); $ql = bid2_line_qty_label($ln); $qlEs = bid2_line_qty_label($ln, 'es');
      $uEn = bid2_unit($ln['unit'], 'en'); $uEs = bid2_unit($ln['unit'], 'es');
      $uEn1 = preg_replace('/s$/', '', $uEn); $uEs1 = $uEs;
    ?>
      <div class="ln<?=$st !== 'in' && $ln['price_as'] !== 'yesno' ? ' off' : ''?>" data-as="<?=$ln['price_as']?>" data-q="<?=$q !== null ? bid2_e($q) : ''?>" data-opt="<?=$ln['optional'] ? 1 : 0?>">
        <div class="t"><span class="en"><?=($n + 1) . '. ' . bid2_e(bid2_line_text($ln, 'en'))?></span><span class="es"><?=($n + 1) . '. ' . bid2_e(bid2_line_text($ln, 'es'))?></span></div>
        <?php if ($ql !== ''){ ?><span class="qq"><span class="en"><?=bid2_e($ql)?></span><span class="es"><?=bid2_e($qlEs)?></span></span> <?php } ?><?php if ($ln['optional']){ ?><span class="qq opt"><?=bp_tt('extra')?></span><?php } ?>
        <?php if ($ln['price_as'] === 'yesno'){ $yn = ($pv['yes'] ?? 'yes') === 'no' ? 'no' : 'yes'; ?>
        <div class="io two" role="radiogroup">
          <label><input class="vh" type="radio" name="lines[<?=bid2_e($id)?>][yes]" value="yes"<?=$yn === 'yes' ? ' checked' : ''?>><span class="optb"><?=bp_tt('yes')?></span></label>
          <label><input class="vh" type="radio" name="lines[<?=bid2_e($id)?>][yes]" value="no"<?=$yn === 'no' ? ' checked' : ''?>><span class="optb"><?=bp_tt('no')?></span></label>
        </div>
        <?php } else { ?>
        <div class="io" role="radiogroup">
          <?php foreach (['in', 'out', 'others'] as $sv){ ?><label><input class="vh st" type="radio" name="lines[<?=bid2_e($id)?>][status]" value="<?=$sv?>"<?=$st === $sv ? ' checked' : ''?>><span class="optb"><?=bp_tt($sv)?></span></label><?php } ?>
        </div>
        <?php if ($meas){ ?>
          <div class="pin two"><input type="text" inputmode="decimal" class="qy" name="lines[<?=bid2_e($id)?>][qty]" value="<?=bid2_e($fmtNum($pv['qty'] ?? ''))?>" aria-label="How much"<?=bp_ph('how_much', $lang, ['{unit}' => $uEn], ['{unit}' => $uEs])?>><input type="text" inputmode="decimal" class="px" name="lines[<?=bid2_e($id)?>][price]" value="<?=bid2_e($fmtNum($pv['price'] ?? ''))?>" aria-label="Price"<?=bp_ph('per', $lang, ['{unit}' => $uEn1], ['{unit}' => $uEs1])?>></div>
          <div class="small"><?=bp_tt('measure')?> <span class="eq"></span></div>
        <?php } elseif ($ln['price_as'] === 'unit'){ ?>
          <div class="pin"><input type="text" inputmode="decimal" class="px" name="lines[<?=bid2_e($id)?>][price]" value="<?=bid2_e($fmtNum($pv['price'] ?? ''))?>" aria-label="Price"<?=bp_ph('per', $lang, ['{unit}' => $uEn1], ['{unit}' => $uEs1])?>><span class="eq"></span></div>
        <?php } else { ?>
          <div class="pin"><input type="text" inputmode="decimal" class="px" name="lines[<?=bid2_e($id)?>][price]" value="<?=bid2_e($fmtNum($pv['price'] ?? ''))?>" aria-label="Price"<?=bp_ph('lump', $lang)?>><span class="eq"></span></div>
        <?php } ?>
        <?php } ?>
      </div>
    <?php } ?>
      <div class="sumrow"><span><?=bp_tt('total')?></span><span id="eachtotal">$0</span></div>
    </div>
    <?php if ($pricing === 'either'){ ?><label for="mode-one" class="linkbtn" role="button"><?=bp_tt('one_instead')?></label><?php } ?>
  </div>
  <?php } ?>
  <div class="err" id="priceerr" hidden></div>
</section>

<section data-step="<?=$hasVisit ? 3 : 2?>">
  <div class="card"><div class="q"><?=bp_tt('more_q')?></div><div class="small"><?=bp_tt('skip')?></div>
    <div class="lab"><?=bp_tt($isPrice ? 'start_q_sup' : 'start_q')?></div>
    <div class="opts two"><?php foreach (BID2_STARTS as $sk => $sl){ ?><label><input class="vh" type="radio" name="start" value="<?=$sk?>"<?=($prev['start'] ?? '') === $sk ? ' checked' : ''?>><span class="optb"><span class="en"><?=bid2_e($sl)?></span><span class="es"><?=bid2_e(BID2_STARTS_ES[$sk])?></span></span></label><?php } ?></div>
    <label class="lab" for="excl"><?=bp_tt('not_q')?></label>
    <input type="text" id="excl" name="exclusions" maxlength="2000" value="<?=bid2_e($prev['exclusions'] ?? '')?>"<?=bp_ph('not_ph', $lang)?>>
    <div class="lab"><?=bp_tt('photo_q')?></div>
    <?php if (!empty($bid['attachments'])){ foreach ($bid['attachments'] as $at){ ?><div class="fname">&#128206; <?=bid2_e($at['label'])?></div><?php } } ?>
    <label class="filebtn"><input type="file" name="files[]" accept="image/*,.pdf,.heic" multiple class="vh" id="filein"><?=bp_tt('add_photo')?></label>
    <div class="fname" id="fnames"></div>
  </div>
  <button class="bigbtn" id="sendbtn"<?=$preview ? ' type="button"' : ''?>><?=bp_tt('send')?> <span id="sendv"></span></button>
</section>

<div class="nav"><button type="button" class="bigbtn ghost" id="back"><?=bp_tt('back')?></button><button type="button" class="bigbtn" id="next"><?=bp_tt('next')?> &rarr;</button></div>
</form>
<?php if ($hasVisit && $slots){ ?>
<form method="post" action="<?=bid2_e($url())?>" id="visitf"><input type="hidden" name="t" value="<?=bid2_e($raw)?>"><input type="hidden" name="act" value="book"><input type="hidden" name="lang" value="<?=$lang?>"></form>
<form method="post" action="<?=bid2_e($url())?>" id="visitno"><input type="hidden" name="t" value="<?=bid2_e($raw)?>"><input type="hidden" name="act" value="visit"><input type="hidden" name="kind" value="no_need"><input type="hidden" name="lang" value="<?=$lang?>"></form>
<form method="post" action="<?=bid2_e($url())?>" id="visitother"><input type="hidden" name="t" value="<?=bid2_e($raw)?>"><input type="hidden" name="act" value="visit"><input type="hidden" name="kind" value="other_time"><input type="hidden" name="lang" value="<?=$lang?>"></form>
<?php } ?>
<?php $foot(); ?>
<script>
(function(){
  var h = document.documentElement, f = document.getElementById('bidform'), preview = f.hasAttribute('data-preview');
  var lang = '<?=$lang?>', step = <?=(int)$startAt?>, secs = [].slice.call(document.querySelectorAll('section[data-step]')), dots = document.querySelectorAll('[data-dot]');
  var TX = <?=json_encode(['need_price' => [bp_t('need_price', 'en'), bp_t('need_price', 'es')], 'need_line' => [bp_t('need_line', 'en'), bp_t('need_line', 'es')]], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG)?>;
  function setLang(l){
    lang = l; h.className = h.className.replace(/\bl-(en|es)\b/, 'l-' + l); h.lang = l;
    document.querySelectorAll('input[name=lang]').forEach(function(i){ i.value = l; });
    document.querySelectorAll('[data-en][data-es]').forEach(function(el){ el.placeholder = el.getAttribute('data-' + l); });
  }
  document.querySelectorAll('.lang a').forEach(function(a){ a.addEventListener('click', function(e){ e.preventDefault(); setLang(a.getAttribute('data-l')); try { history.replaceState(null, '', a.href); } catch(x){} }); });
  setLang(lang);
  function money(v){ return '$' + Math.round(v).toLocaleString('en-US'); }
  function num(x){ var v = parseFloat(String(x || '').replace(/[^0-9.]/g, '')); return isNaN(v) ? null : v; }
  function mode(){ var m = f.querySelector('input[name=mode]:checked') || f.querySelector('input[name=mode]'); return m ? m.value : 'one'; }
  function eachTotal(){
    var t = 0;
    document.querySelectorAll('.ln').forEach(function(ln){
      var as = ln.getAttribute('data-as'), st = ln.querySelector('input.st:checked'), px = ln.querySelector('.px'), eq = ln.querySelector('.eq');
      if (as === 'yesno' || !px) return;
      var on = st && st.value === 'in'; ln.classList.toggle('off', !on);
      var p = num(px.value), q = ln.getAttribute('data-q') !== '' ? num(ln.getAttribute('data-q')) : null, a = null;
      var qy = ln.querySelector('.qy'); if (qy) q = num(qy.value);
      if (as === 'unit'){ a = (p !== null && q !== null) ? p * q : null; } else a = p;
      if (eq) eq.textContent = (as === 'unit' && a !== null) ? '= ' + money(a) : '';
      if (on && a !== null && ln.getAttribute('data-opt') !== '1') t += a;
    });
    return t;
  }
  function price(){ return mode() === 'lines' ? eachTotal() : (num((document.getElementById('total') || {}).value) || 0); }
  function sync(){ var pe = document.getElementById('priceerr'); if (pe && !pe.hidden && price() > 0) pe.hidden = true; var e = document.getElementById('eachtotal'); var et = eachTotal(); if (e) e.textContent = money(et); var p = price(); document.getElementById('sendv').textContent = p > 0 ? '· ' + money(p) : ''; }
  f.addEventListener('input', sync); f.addEventListener('change', sync); sync();
  function show(n){
    step = Math.max(0, Math.min(secs.length - 1, n));
    secs.forEach(function(s, i){ s.classList.toggle('on', i === step); });
    dots.forEach(function(d, i){ d.className = i === step ? 'on' : (i < step ? 'done' : ''); });
    document.getElementById('back').style.visibility = step ? 'visible' : 'hidden';
    document.getElementById('next').style.display = step === secs.length - 1 ? 'none' : '';
  }
  function priceOk(){
    var e = document.getElementById('priceerr'); e.hidden = true;
    if (price() > 0) return true;
    e.textContent = TX[mode() === 'lines' ? 'need_line' : 'need_price'][lang === 'es' ? 1 : 0]; e.hidden = false; return false;
  }
  var priceStep = secs.findIndex(function(s){ return s.querySelector('.sec-one, .sec-lines'); });
  document.getElementById('next').addEventListener('click', function(){ if (step === priceStep && !priceOk()) return; show(step + 1); window.scrollTo(0, 0); });
  document.getElementById('back').addEventListener('click', function(){ show(step - 1); window.scrollTo(0, 0); });
  f.addEventListener('keydown', function(e){ if (e.key === 'Enter' && e.target.tagName === 'INPUT'){ e.preventDefault(); } });
  f.addEventListener('submit', function(e){ if (preview){ e.preventDefault(); return; } if (!priceOk()){ e.preventDefault(); show(priceStep); return; } var b = document.getElementById('sendbtn'); setTimeout(function(){ b.disabled = true; }, 0); });
  var fi = document.getElementById('filein'); if (fi) fi.addEventListener('change', function(){ document.getElementById('fnames').textContent = [].map.call(fi.files, function(x){ return '📎 ' + x.name; }).join('   '); });
  // site visit: book without leaving the page
  document.querySelectorAll('#slots button, [data-visit]').forEach(function(b){ b.addEventListener('click', function(e){
    e.preventDefault(); if (preview || b.disabled) return;
    var fm = document.getElementById(b.getAttribute('form') || 'visitother'), fd = new FormData(fm);
    if (b.hasAttribute('data-slot')) fd.set('slot', b.getAttribute('data-slot'));
    fd.set('ajax', '1'); fd.set('lang', lang);
    fetch(fm.action, {method: 'POST', body: fd, credentials: 'same-origin'}).then(function(r){ return r.json(); }).then(function(j){
      var msg = document.getElementById('visitmsg');
      if (j.ok){
        document.querySelectorAll('#slots button').forEach(function(x){ x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
        msg.innerHTML = '<div class="booked"><span class="en"></span><span class="es"></span></div>';
      } else {
        if (b.hasAttribute('data-slot')){ b.disabled = true; b.classList.add('taken'); }
        msg.innerHTML = '<div class="err" style="margin:10px 0 0"><span class="en"></span><span class="es"></span></div>';
      }
      msg.querySelector('.en').textContent = j.en; msg.querySelector('.es').textContent = j.es;
    }).catch(function(){ fm.submit(); });
  }); });
  show(step);
})();
</script>
</main></body></html>
