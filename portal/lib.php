<?php
require_once __DIR__ . '/config.php';

date_default_timezone_set('America/Chicago');

const DATA_DIR = __DIR__ . '/data';

// ---------------------------------------------------------------------------
// INTERNAL-ONLY SECTIONS
// A section whose visibility is 'owner' is for Winston alone. Job pages are
// keyless on purpose (the slug is the street address on the yard sign), so
// hiding a heading protects nothing while the files sit at a guessable web
// address. Internal files are therefore kept OUTSIDE the web root completely.
// Nothing in this folder can be requested from a browser at all, whatever any
// .htaccess file does or stops doing, and ifile.php is the only way in.
const PORTAL_PRIVATE_DIR = __DIR__ . '/../../wallaby-portal-private';

// Named logins, roles and permissions. Safe to load here: it only touches
// DATA_DIR and lib.php's own helpers at call time, never at include time.
require_once __DIR__ . '/users_lib.php';

// PH2: photos the right way up (previews follow the photo's Exif Orientation), and the Rotate button.
if (is_file(__DIR__ . '/photo_lib.php')) require_once __DIR__ . '/photo_lib.php';

// v2.7: unread counts, delivery records and documents on client messages.
if (is_file(__DIR__ . '/msgs_lib.php')) require_once __DIR__ . '/msgs_lib.php';

// v2.6: moving documents between folders, and which folders each team member may upload into.
if (is_file(__DIR__ . '/docfolders_lib.php')) require_once __DIR__ . '/docfolders_lib.php';

// v3.4: to-dos, templates, suggestions and the client's "What we need from you" block.
if (is_file(__DIR__ . '/todos_lib.php')) require_once __DIR__ . '/todos_lib.php';

// CP2a (3 Nov 2026): the client home, "The Journey": brand defaults, each job's own copy, stable schedule ids.
if (is_file(__DIR__ . '/cph_lib.php')) require_once __DIR__ . '/cph_lib.php';

// TRADES (2026-11-02): a won bid becomes a scope and a subcontract the sub signs on their phone; the homeowner's schedule follows.
if (is_file(__DIR__ . '/trades_lib.php')) require_once __DIR__ . '/trades_lib.php';

// SIGNIN (2026-10-15): clients, team members and inspectors sign in by an emailed one-time link; a code before a signature.
if (is_file(__DIR__ . '/signin_lib.php')) require_once __DIR__ . '/signin_lib.php';

// TC1 (6 Nov 2026): a second client on a job (Job details side by side; both sign in, both are emailed, each signs on their own phone).
if (is_file(__DIR__ . '/tc1_lib.php')) require_once __DIR__ . '/tc1_lib.php';
// MC1 (4 Dec 2026): any number of clients on a job, a who-gets-this picker, the crew site card on its own page (data/mc1.json: off | test | on).
if (is_file(__DIR__ . '/mc1_lib.php')) require_once __DIR__ . '/mc1_lib.php';

// CB1 (11 Nov 2026): "Client & brief" on the team page, and View on every file.
if (is_file(__DIR__ . '/cb1_lib.php')) require_once __DIR__ . '/cb1_lib.php';

// DP1 (20 Nov 2026): drag the schedule bars, Add to my calendar that updates, and Zelle and QuickBooks on Payments.
if (is_file(__DIR__ . '/dp1_lib.php')) require_once __DIR__ . '/dp1_lib.php';

// SM1 (23 Nov 2026): move a job from stage to stage on the Jobs page.
if (is_file(__DIR__ . '/sm1_lib.php')) require_once __DIR__ . '/sm1_lib.php';

// MS1 (2 Dec 2026): the client conversation on the Overview, the Messages page, a text when a client writes.
if (is_file(__DIR__ . '/ms1_lib.php')) require_once __DIR__ . '/ms1_lib.php';

// CT1 (3 Dec 2026): text alerts to clients, through MS1's Quo key.
if (is_file(__DIR__ . '/ct1_lib.php')) require_once __DIR__ . '/ct1_lib.php';

// v3.5: job costs (owner only) and the read-only QuickBooks link.
if (is_file(__DIR__ . '/costs_lib.php')) require_once __DIR__ . '/costs_lib.php';
if (is_file(__DIR__ . '/qb_lib.php')) require_once __DIR__ . '/qb_lib.php';
if (is_file(__DIR__ . '/qb2_lib.php')) require_once __DIR__ . '/qb2_lib.php';   // QB2: a QuickBooks invoice paid in full marks its linked payment paid

// v3.8: the Wallaby Crew phone app: crew_api.php, the crew screens, the Job details site card, the Logins crew card.
if (is_file(__DIR__ . '/crew_lib.php')) require_once __DIR__ . '/crew_lib.php';
if (is_file(__DIR__ . '/analytics_lib.php')) require_once __DIR__ . '/analytics_lib.php';   // A1: website analytics (the owner, plus anyone the owner switches on)
if (is_file(__DIR__ . '/em1_lib.php')) require_once __DIR__ . '/em1_lib.php';   // EM1: email subjects, each person's own link, recipients, sign-ins
if (is_file(__DIR__ . '/mcp_lib.php')) require_once __DIR__ . '/mcp_lib.php';   // API1: the Claude connector (mcp.php) and its card on Logins
if (is_file(__DIR__ . '/core/access.php')) require_once __DIR__ . '/core/access.php';   // CORE 1: the one rulebook for who sees what (read the top of core/access.php)
if (is_file(__DIR__ . '/rl1_lib.php')) require_once __DIR__ . '/rl1_lib.php';   // RL1: team roles (Setup > Team roles); a person's role decides their page, uploads and team emails

// Email Winston a notification in the house style (branded HTML + plain-text fallback).
// $o: heading, sub, intro, rows (label=>value), message (quoted block), cta ([url, label])
function portal_notify($subject, $plainText, $o = []){
  $to = $o['to'] ?? 'info@wallabyhomes.com';
  $heading = $o['heading'] ?? 'Wallaby Homes';
  if (function_exists('em1_subject')) $subject = em1_subject($subject, 'A message from ' . $heading);   // EM1: never an email with no subject
  $sub = $o['sub'] ?? 'Job portal notification';
  $html = '<!doctype html><html><body style="margin:0;background:#f4f3ef;padding:24px 0"><center>'
    . '<table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fff;border:1px solid #e6e4dd;border-radius:10px;overflow:hidden">'
    . '<tr><td style="background:#1d4e89;padding:18px 22px"><div style="font:700 18px/1.2 Arial,sans-serif;color:#fff">' . esc($heading) . '</div>'
    . '<div style="font:13px/1.4 Arial,sans-serif;color:#aecdf0;margin-top:3px">' . esc($sub) . '</div></td></tr>'
    . '<tr><td style="padding:18px 22px;font:14px/1.7 Arial,sans-serif;color:#23271f">';
  if (!empty($o['intro'])) $html .= nl2br(esc($o['intro'])) . '<br><br>';
  if (!empty($o['rows'])){
    $html .= '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="font:14px/1.7 Arial,sans-serif;color:#23271f">';
    foreach ($o['rows'] as $l => $v){
      $html .= '<tr><td style="padding:4px 14px 4px 0;color:#6b7468;white-space:nowrap;vertical-align:top">' . esc($l) . '</td><td style="padding:4px 0;font-weight:600;color:#1b2a22">' . esc($v) . '</td></tr>';
    }
    $html .= '</table>';
  }
  if (!empty($o['message'])){
    $html .= '<pre style="margin:12px 0 0;padding:12px 14px;background:#f4f3ef;border:1px solid #e6e4dd;border-radius:8px;font:13px/1.6 Menlo,Consolas,monospace;color:#23271f;white-space:pre-wrap;word-break:break-word">' . esc($o['message']) . '</pre>';
  }
  if (!empty($o['cta'])){
    $html .= '<br><a href="' . esc($o['cta'][0]) . '" style="display:inline-block;background:#b08850;color:#fff;text-decoration:none;font:600 15px/1 Arial,sans-serif;padding:13px 26px;border-radius:6px">' . esc($o['cta'][1]) . ' &rarr;</a>';
  }
  if (!empty($o['note'])) $html .= '<br><br><span style="font:12px/1.6 Arial,sans-serif;color:#9aa295">' . esc($o['note']) . '</span>';
  if (!empty($o['sig'])){   // v1.7: Winston's signature on client-facing emails
    if (!function_exists('portal_signature_html') && is_file(__DIR__ . '/signature_lib.php')) require_once __DIR__ . '/signature_lib.php';
    if (function_exists('portal_signature_html')){ $html .= portal_signature_html(); $plainText .= "\n\n" . portal_signature_text(); }
  }
  $html .= '</td></tr>'
    . '<tr><td style="padding:12px 22px;background:#faf9f6;border-top:1px solid #eee;font:11px/1.6 Arial,sans-serif;color:#9aa295">WallabyPortal &middot; ' . esc(date('M j, Y g:i A')) . '</td></tr>'
    . '</table></center></body></html>';
  $b = md5(uniqid('', true));
  $body = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n" . $plainText . "\r\n"
        . "--$b\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n" . $html . "\r\n--$b--\r\n";
  $ctype = 'multipart/alternative; boundary="' . $b . '"';
  // EM1: a document attached (a group update): the text and the page in one part, the file in the next
  $ap = (string)($o['attach'] ?? '');
  if ($ap !== '' && is_file($ap)){
    $mx = 'mix-' . md5(uniqid('', true));
    $an = preg_replace('/[^A-Za-z0-9._ -]+/', '-', (string)($o['attach_name'] ?? basename($ap)));
    $at = preg_match('#^[a-z]+/[a-z0-9.+-]+$#i', (string)($o['attach_type'] ?? '')) ? (string)$o['attach_type'] : 'application/octet-stream';
    $body = "--$mx\r\nContent-Type: multipart/alternative; boundary=\"$b\"\r\n\r\n" . $body . "\r\n"
          . "--$mx\r\nContent-Type: $at; name=\"$an\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$an\"\r\n\r\n"
          . chunk_split(base64_encode((string)file_get_contents($ap))) . "--$mx--\r\n";
    $ctype = 'multipart/mixed; boundary="' . $mx . '"';
  }
  $smtpOn = defined('PORTAL_SMTP_HOST') && PORTAL_SMTP_HOST !== '' && defined('PORTAL_SMTP_PASS') && PORTAL_SMTP_PASS !== '';
  $fromEmail = !empty($o['from']) && filter_var($o['from'], FILTER_VALIDATE_EMAIL)
    ? $o['from']
    : ($smtpOn
      ? ((defined('PORTAL_SMTP_FROM') && PORTAL_SMTP_FROM !== '') ? PORTAL_SMTP_FROM : (defined('PORTAL_SMTP_USER') ? PORTAL_SMTP_USER : 'office@wallabyhomes.com'))
      : portal_from_office());   // v1.4: one sender everywhere (config PORTAL_SMTP_FROM wins)
  $fromName = $heading !== '' ? $heading : 'WallabyPortal';
  $headers = "From: " . $fromName . " <" . $fromEmail . ">\r\n"
           . "MIME-Version: 1.0\r\n"
           . "Content-Type: " . $ctype . "\r\n"
           . "Message-ID: <" . $b . "@wallabyhomes.com>\r\n"
           . "Date: " . date('r') . "\r\n"
           . "X-Mailer: WallabyPortal\r\n"
           . "X-Auto-Response-Suppress: All\r\n"
           . "Auto-Submitted: auto-generated\r\n";
  if (!empty($o['replyto']) && filter_var($o['replyto'], FILTER_VALIDATE_EMAIL)) $headers .= "Reply-To: " . $o['replyto'] . "\r\n";
  // If authenticated SMTP is configured (e.g. Google Workspace), send through it so the mail is
  // DKIM-signed by the real provider and lands in inboxes. Otherwise fall back to the host's mail().
  if ($smtpOn){
    $sent = portal_smtp_send($to, $subject, $body, $headers, $fromEmail);
    if ($sent !== null) return $sent;
  }
  // -f sets the envelope sender so SPF aligns with the From domain -> passes DMARC.
  return @mail($to, function_exists('em1_subject_header') ? em1_subject_header($subject) : $subject, $body, rtrim($headers, "\r\n"), '-f ' . $fromEmail);
}

// Minimal authenticated SMTP sender (STARTTLS on 587, or implicit TLS on 465). Returns true/false on
// send outcome, or null when SMTP is not configured so the caller falls back to mail(). Credentials come
// only from config.php constants that the account owner fills in; they are never hard-coded here.
function portal_smtp_send($to, $subject, $body, $headers, $fromEmail){
  $port = defined('PORTAL_SMTP_PORT') ? (int)PORTAL_SMTP_PORT : 587;   // v1.4: default, so setting a host alone cannot crash mail
  $pfx = $port === 465 ? 'ssl://' : 'tcp://';
  $fp = @stream_socket_client($pfx . PORTAL_SMTP_HOST . ':' . $port, $en, $es, 12);
  if (!$fp) return false;
  stream_set_timeout($fp, 12);
  $read = function() use ($fp){
    $code = '';
    while (($l = fgets($fp, 1024)) !== false){
      $code = substr($l, 0, 3);
      if (strlen($l) < 4 || $l[3] !== '-') break;
    }
    return $code;
  };
  $say = function($cmd) use ($fp){ fwrite($fp, $cmd . "\r\n"); };
  if ($read() !== '220'){ fclose($fp); return false; }
  $say('EHLO wallabyhomes.com'); if ($read() !== '250'){ fclose($fp); return false; }
  if ($port !== 465){
    $say('STARTTLS'); if ($read() !== '220'){ fclose($fp); return false; }
    if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)){ fclose($fp); return false; }
    $say('EHLO wallabyhomes.com'); if ($read() !== '250'){ fclose($fp); return false; }
  }
  $say('AUTH LOGIN'); if ($read() !== '334'){ fclose($fp); return false; }
  $say(base64_encode(PORTAL_SMTP_USER)); if ($read() !== '334'){ fclose($fp); return false; }
  $say(base64_encode(PORTAL_SMTP_PASS)); if ($read() !== '235'){ fclose($fp); return false; }
  $say('MAIL FROM:<' . $fromEmail . '>'); if ($read() !== '250'){ fclose($fp); return false; }
  $say('RCPT TO:<' . $to . '>'); if ($read() !== '250'){ fclose($fp); return false; }
  $say('DATA'); if ($read() !== '354'){ fclose($fp); return false; }
  // EM1: the headers end with a line break of their own, so "\r\nTo:" made a blank line: the mail program took it as
  // the end of the headers, and To and Subject became part of the message. Every SMTP email had no subject.
  $data = function_exists('em1_smtp_data') ? em1_smtp_data($headers, $to, $subject, $body)
    : rtrim((string)$headers, "\r\n") . "\r\nTo: " . $to . "\r\nSubject: " . $subject . "\r\n\r\n" . $body;
  $data = preg_replace('/\r?\n/', "\r\n", $data);
  $data = preg_replace('/^\./m', '..', $data);
  fwrite($fp, $data . "\r\n.\r\n");
  $okc = $read();
  $say('QUIT'); fclose($fp);
  return $okc === '250';
}
function esc($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function portal_session(){
  if (session_status() === PHP_SESSION_NONE){
    // Secure so the session cookie is never sent over plain http. Kept conditional
    // so a local http test rig still works; the live portal is always https.
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
          || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443);
    // v1.4: a session that has sat idle for 12 hours is over. Shared laptops, tablets left in trucks.
    $idle = defined('PORTAL_SESSION_IDLE_HOURS') ? max(1, (int)PORTAL_SESSION_IDLE_HOURS) : 12;
    // EM1 (Winston, 9 Dec 2026: signed out twice in an hour): the server's own clean-up deleted idle sessions in its
    // default folder after 24 minutes. The portal keeps its sessions in its own folder, cleaned on its own clock,
    // and the sign-in cookie lasts the same 12 hours on the device (renewed on every visit), so closing the browser
    // does not sign you out either.
    if (function_exists('em1_session_dir') && ($sd = em1_session_dir()) !== '') @ini_set('session.save_path', $sd);
    @ini_set('session.gc_maxlifetime', (string)($idle * 3600 + 3600));
    @ini_set('session.gc_probability', '1');
    @ini_set('session.gc_divisor', '200');
    session_set_cookie_params(['lifetime'=>$idle * 3600,'path'=>'/','httponly'=>true,'samesite'=>'Lax','secure'=>$https]);
    session_name('WALLABYPORTAL');
    session_start();
    if (!headers_sent() && isset($_COOKIE[session_name()])) setcookie(session_name(), session_id(), ['expires'=>time() + $idle * 3600,'path'=>'/','httponly'=>true,'samesite'=>'Lax','secure'=>$https]);
    if (!empty($_SESSION['wp_last']) && time() - (int)$_SESSION['wp_last'] > $idle * 3600){ $_SESSION = []; session_regenerate_id(true); }
    $_SESSION['wp_last'] = time();
  }
}

function is_admin(){ portal_session(); return !empty($_SESSION['wp_admin']); }

function require_admin(){
  if (!is_admin()){ header('Location: admin.php'); exit; }
  // Someone still on a temporary password goes to account.php and nowhere else.
  user_gate_password_change();
}

function csrf_token(){
  portal_session();
  if (empty($_SESSION['wp_csrf'])) $_SESSION['wp_csrf'] = bin2hex(random_bytes(16));
  return $_SESSION['wp_csrf'];
}

function csrf_check(){
  portal_session();
  if (($_POST['csrf'] ?? '') !== ($_SESSION['wp_csrf'] ?? 'x')){
    // v1.4: an upload bigger than the server allows arrives as an EMPTY form, which used to read as a
    // stale form. Say what actually happened.
    $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($len > 0 && empty($_POST) && empty($_FILES)){
      http_response_code(413);
      exit('That upload was too big for the server (limit ' . ini_get('post_max_size') . ' per upload). Go back and try a smaller file, or split it into two uploads.');
    }
    http_response_code(400); exit('Bad request (stale form). Go back and refresh.');
  }
}

function slugify($s){
  $s = strtolower(trim($s));
  $s = preg_replace('/[^a-z0-9]+/', '-', $s);
  $s = trim(preg_replace('/-+/', '-', $s), '-');
  return substr($s ?: 'job', 0, 60);
}

function valid_slug($s){ return (bool)preg_match('/^[a-z0-9][a-z0-9-]{0,60}$/', $s); }

function jobs_index(){
  $f = DATA_DIR . '/jobs.json';
  if (!file_exists($f)) return [];
  $j = json_decode(file_get_contents($f), true);
  return is_array($j) ? $j : [];
}

function save_jobs_index($list){
  if (!is_dir(DATA_DIR)) mkdir(DATA_DIR, 0755, true);
  portal_write_json(DATA_DIR . '/jobs.json', array_values($list));   // v1.4: atomic
}

function load_job($slug){
  if (!valid_slug($slug)) return null;
  $f = DATA_DIR . "/$slug/job.json";
  if (!file_exists($f)) return null;
  $j = json_decode(file_get_contents($f), true);
  return is_array($j) ? $j : null;
}

// ---- v1.4: every record write is atomic. Write to a temp file beside the target, then rename,
// so a crash or a full disk can never leave half a job.json behind. rename() replaces in one step.
function portal_write_json($path, $data){
  $dir = dirname($path);
  if (!is_dir($dir)) @mkdir($dir, 0755, true);
  $tmp = $path . '.' . bin2hex(random_bytes(3)) . '.tmp';
  $json = json_encode($data, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
  if ($json === false) return false;
  if (file_put_contents($tmp, $json, LOCK_EX) === false){ @unlink($tmp); return false; }
  @chmod($tmp, 0644);
  if (!@rename($tmp, $path)){ @unlink($tmp); return false; }
  return true;
}
// ---- v1.4: change a job under a lock. Read, change, write while nobody else can, so two people
// saving the same job at the same moment cannot overwrite each other. $mutate gets the job by
// reference and returns false to abandon the change. Returns the saved job or null.
function job_update($slug, callable $mutate){
  if (!valid_slug($slug)) return null;
  $dir = DATA_DIR . "/$slug";
  if (!is_dir($dir)) return null;
  $lock = fopen("$dir/.lock", 'c');
  if (!$lock) return null;
  flock($lock, LOCK_EX);
  $job = load_job($slug);
  $out = null;
  if ($job && $mutate($job) !== false && save_job($job)) $out = $job;
  flock($lock, LOCK_UN); fclose($lock);
  return $out;
}

function save_job($job){
  $slug = $job['slug'];
  if (!valid_slug($slug)) return false;
  $dir = DATA_DIR . "/$slug";
  if (!is_dir("$dir/files")) mkdir("$dir/files", 0755, true);
  $job['updated'] = date('M j, Y');
  $job['updated_ts'] = time();   // v1.4: a real timestamp next to the display date, so lists can sort
  return portal_write_json("$dir/job.json", $job);
}

function job_brand($job){
  $b = PORTAL_BRANDS[$job['brand'] ?? 'homes'] ?? PORTAL_BRANDS['homes'];
  return $b;
}

function human_size($bytes){
  if ($bytes >= 1048576) return round($bytes/1048576, 1) . ' MB';
  if ($bytes >= 1024) return round($bytes/1024) . ' KB';
  return $bytes . ' B';
}

function item_kind($ext){
  $ext = strtolower($ext);
  if (in_array($ext, ['jpg','jpeg','png','webp','gif'])) return 'img';
  if (in_array($ext, ['mp4','mov'])) return 'video';
  if ($ext === 'heic') return 'file';
  return 'pdf';
}

// Uploads are stored with a random suffix so their web address cannot be guessed. That is
// good for privacy and terrible for a client trying to find the file again in Downloads, so
// the download link carries the label back as the filename.
function dl_name($it){
  $file = (string)($it['file'] ?? '');
  $lbl  = trim((string)($it['label'] ?? ''));
  $ext  = strtolower(pathinfo($file, PATHINFO_EXTENSION));
  if ($lbl === '') return $file !== '' ? $file : 'download';
  $lbl = trim(preg_replace('/\s+/', ' ', preg_replace('/[^\w\-. ]+/u', '', $lbl)));
  if ($lbl === '') return $file !== '' ? $file : 'download';
  if ($ext !== '' && strtolower(substr($lbl, -(strlen($ext) + 1))) !== '.' . $ext) $lbl .= '.' . $ext;
  return $lbl;
}

function clean_filename($name){
  $name = preg_replace('/[^\w.\- ]+/', '', basename($name));
  $name = str_replace(' ', '-', trim($name));
  return $name !== '' ? $name : ('file-' . bin2hex(random_bytes(3)));
}

// store uploads under a name that ends in a short random code, so a file's web address
// can't be guessed even if someone knows the job link and the original filename
function stored_filename($dir, $orig){
  $fn = clean_filename($orig);
  $ext = strtolower(pathinfo($fn, PATHINFO_EXTENSION));
  $base = substr(preg_replace('/\.[^.]+$/', '', $fn), 0, 80);
  do { $try = $base . '-' . bin2hex(random_bytes(3)) . ($ext !== '' ? ".$ext" : ''); }
  while (file_exists("$dir/$try"));
  return $try;
}

// Make a small thumbnail for jpg/png/webp; returns thumb filename or null.
// PH2: photo_thumb() turns it the way the photo says (phones save sideways and say so in the file).
function make_thumb($dir, $file){
  if (function_exists('photo_thumb')) return photo_thumb($dir, $file);
  return null;
}

function status_label($s){
  return ['done'=>'Done','now'=>'Happening now','next'=>'Up next','todo'=>'To do'][$s] ?? 'Up next';
}

// ---- Gantt timeline: render the schedule as water-filled bars with a countdown ----
// Reads schedule items that carry dates: tasks have start+end (YYYY-MM-DD), milestones
// carry a single date + 'milestone'=>true. 'who' picks the trade icon. Returns '' if
// nothing is dated (caller then shows the plain list).
function render_gantt($job){
  $items = $job['schedule'] ?? [];
  $dated = []; $dates = [];
  foreach ($items as $it){
    $ms = !empty($it['milestone']);
    $s = trim($it['start'] ?? ''); $e = trim($it['end'] ?? '');
    if ($ms){ $d = $s !== '' ? $s : $e; if ($d === '' || !strtotime($d)) continue; $dated[] = ['ms'=>true,'s'=>$d,'e'=>$d,'it'=>$it]; $dates[] = $d; }
    else {
      if ($s === '' && $e === '') continue;
      if ($s === '') $s = $e; if ($e === '') $e = $s;
      if (!strtotime($s) || !strtotime($e)) continue;
      if (strtotime($e) < strtotime($s)) [$s,$e] = [$e,$s];
      $dated[] = ['ms'=>false,'s'=>$s,'e'=>$e,'it'=>$it]; $dates[] = $s; $dates[] = $e;
    }
  }
  if (!$dated) return '';
  $today = date('Y-m-d'); $dates[] = $today;
  $minT = min(array_map('strtotime', $dates)) - 4*86400;
  $maxT = max(array_map('strtotime', $dates)) + 4*86400;
  $span = max(1, $maxT - $minT);
  $pct = function($d) use ($minT, $span){ return max(0, min(100, (strtotime($d) - $minT) / $span * 100)); };
  $daysTo = function($d){ return (int)ceil((strtotime($d) - strtotime('today')) / 86400); };

  // split tasks vs milestones; milestones render in the overlay lane
  $tasks = array_values(array_filter($dated, fn($x)=>!$x['ms']));
  $miles = array_values(array_filter($dated, fn($x)=>$x['ms']));

  // countdown = nearest FUTURE milestone (or task end if no future milestone)
  $future = [];
  foreach ($miles as $m){ $dd = $daysTo($m['s']); if ($dd >= 0) $future[] = ['d'=>$m['s'],'n'=>$dd,'label'=>$m['it']['title']]; }
  if (!$future) foreach ($tasks as $t){ $dd = $daysTo($t['e']); if ($dd >= 0) $future[] = ['d'=>$t['e'],'n'=>$dd,'label'=>$t['it']['title']]; }
  usort($future, fn($a,$b)=>$a['n'] <=> $b['n']);

  // month bands across the range
  $months = [];
  $cur = strtotime(date('Y-m-01', $minT));
  while ($cur <= $maxT){
    $mStart = max($cur, $minT); $mEnd = min(strtotime('+1 month', $cur) - 1, $maxT);
    $l = ($mStart - $minT) / $span * 100; $w = ($mEnd - $mStart) / $span * 100;
    if ($w > 3) $months[] = ['l'=>$l, 'w'=>$w, 'name'=>date('F', $cur)];
    $cur = strtotime('+1 month', $cur);
  }

  ob_start(); ?>
  <div class="gantt">
    <?php if ($future){ $f = $future[0]; ?>
    <div class="gcount">
      <span class="gtag">Next deadline</span>
      <span class="gmain"><b><?=$f['n']?> day<?=$f['n']==1?'':'s'?></b> to <?=esc($f['label'])?> <span class="gdate">&middot; <?=esc(date('M j', strtotime($f['d'])))?></span></span>
      <?php if (isset($future[1])){ $g=$future[1]; ?><span class="gthen">then <?=esc($g['label'])?> in <?=$g['n']?> days</span><?php } ?>
    </div>
    <?php } ?>
    <div class="gscroll"><div class="ggrid">
      <div class="gaxis"><div class="gcorner">Task</div><div class="gmonths">
        <?php foreach ($months as $m) echo '<div class="gmo" style="left:'.round($m['l'],2).'%;width:'.round($m['w'],2).'%">'.esc($m['name']).'</div>'; ?>
      </div></div>
      <?php foreach ($tasks as $t){ $it = $t['it'];
        $st = in_array($it['status'] ?? '', ['done','now','next','todo']) ? $it['status'] : 'next';
        $l = $pct($t['s']); $w = max(2.0, $pct($t['e']) - $l);
        $cls = $st==='done'?'done':($st==='next'?'next':($st==='todo'?'todo':''));
      ?>
      <div class="gtrow">
        <div class="gtl"><?=role_icon($it['who'] ?? $it['title'], 'gic')?><div class="gtx"><div class="gn"><?=esc($it['title'])?></div><?php if(($it['who']??'')!=='') echo '<div class="gw">'.esc($it['who']).'</div>'; ?></div></div>
        <div class="gtt">
          <div class="gbar <?=$cls?>" style="left:<?=round($l,2)?>%;width:<?=round($w,2)?>%"><div class="gfill"></div><?php if($cls===''||$cls==='next'||$cls==='todo') echo '<div class="gshim"></div>'; ?><div class="glab"><?=esc($it['when'] ?? '')?></div></div>
          <?php if($st==='done'){ ?><div class="gcele" style="left:<?=round($pct($t['e']),2)?>%"><div class="gring"></div><div class="gchk"><svg viewBox="0 0 24 24"><path d="M5 13l4 4 10-11"/></svg></div></div><?php } ?>
        </div>
      </div>
      <?php } ?>
      <div class="goverlay">
        <div class="gtoday" style="left:<?=round($pct($today),2)?>%"><span class="gpill">Today &middot; <?=esc(date('M j'))?></span></div>
        <?php foreach ($miles as $m){ $dd=$daysTo($m['s']); ?>
        <div class="gmstone" style="left:<?=round($pct($m['s']),2)?>%"><div class="gdia"></div><div class="gml"><?=esc($m['it']['title'])?> &middot; <?=esc(date('M j', strtotime($m['s'])))?></div><?php if($dd>=0) echo '<div class="gmd">in '.$dd.' day'.($dd==1?'':'s').'</div>'; ?></div>
        <?php } ?>
      </div>
    </div></div>
  </div>
  <?php
  return ob_get_clean();
}

// ---- money: payment schedule + change orders ----
function money_num($s){
  $s = preg_replace('/[^0-9.\-]/', '', (string)$s);
  return $s === '' || !is_numeric($s) ? 0.0 : round((float)$s, 2);
}

function money_fmt($v){
  $s = number_format((float)$v, 2);
  if (substr($s, -3) === '.00') $s = substr($s, 0, -3);
  return '$' . $s;
}

function money_totals($job){
  $m = $job['money'] ?? [];
  $contract = (float)($m['contract'] ?? 0);
  $co = 0.0; $paid = 0.0;
  foreach (($m['changes'] ?? []) as $c){
    $co += (float)($c['amount'] ?? 0);
    if (($c['status'] ?? 'due') === 'paid') $paid += (float)($c['amount'] ?? 0);
  }
  foreach (($m['payments'] ?? []) as $p) if (($p['status'] ?? 'due') === 'paid') $paid += (float)($p['amount'] ?? 0);
  $total = $contract + $co;
  return ['contract'=>$contract, 'co'=>$co, 'total'=>$total, 'paid'=>$paid, 'balance'=>$total - $paid];
}

function money_has($job){
  $m = $job['money'] ?? [];
  return !empty($m['contract']) || !empty($m['changes']) || !empty($m['payments']);
}

// email the client (only when a client email is saved on the job)
function portal_notify_client($job, $subject, $plainText, $o = []){
  if (function_exists('ct1_email_event')) ct1_email_event($job, $subject, $plainText, $o);   // CT1: the client emails that also make a text
  if (function_exists('tc1_notify_client') && ($tc1 = tc1_notify_client($job, $subject, $plainText, $o)) !== null) return $tc1;   // TC1: each client, by their own first name
  $to = trim($job['client_email'] ?? '');
  if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
  $o['to'] = $to;
  portal_notify($subject, $plainText, $o);
  return true;
}

// email every team member who has an email saved (optionally skipping one address,
// e.g. the person who just did the thing)
function portal_notify_team($job, $subject, $plainText, $o = [], $skipEmail = ''){
  $sent = 0;
  foreach (($job['team'] ?? []) as $tm){
    $to = trim($tm['email'] ?? '');
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) continue;
    if ($skipEmail !== '' && strcasecmp($to, $skipEmail) === 0) continue;
    if (function_exists('rl1_gets_mail') && !rl1_gets_mail($tm)) continue;   // RL1: their role does not get the team emails (an inspector, or a role set that way)
    $o2 = $o; $o2['to'] = $to;
    portal_notify($subject, $plainText, $o2);
    $sent++;
  }
  return $sent;
}

// move a file or folder into a hidden holding area instead of deleting it outright,
// so accidental deletes can be restored on request
function portal_trash($srcPath){
  if (!file_exists($srcPath)) return false;
  $t = DATA_DIR . '/_trash';
  if (!is_dir($t)){
    mkdir($t, 0755, true);
    @file_put_contents($t . '/.htaccess', "Require all denied\n");
  }
  $dest = $t . '/' . date('Ymd-His') . '-' . basename($srcPath);
  $n = 1;
  while (file_exists($dest)) $dest = $t . '/' . date('Ymd-His') . '-' . (++$n) . '-' . basename($srcPath);
  return @rename($srcPath, $dest) ? $dest : false;
}

// Is this section internal (owner only)?
function sec_is_internal($sec){ return (($sec['vis'] ?? 'all') === 'owner'); }

// Where a job's internal files live, outside every web root.
function job_private_dir($slug){ return PORTAL_PRIVATE_DIR . '/' . $slug; }

// The folder that holds a given section's uploaded files.
function sec_files_dir($slug, $sec){
  return sec_is_internal($sec) ? job_private_dir($slug) : (DATA_DIR . '/' . $slug . '/files');
}

// The address the owner's own screens use for one of a section's files.
// Internal files have no web address, so they are fetched through ifile.php.
function sec_file_url($slug, $sec, $file){
  if (sec_is_internal($sec)){
    return 'ifile.php?j=' . urlencode($slug) . '&f=' . urlencode($file);
  }
  // v1.4: shared files go through cfile.php too. The data folder no longer answers direct requests,
  // so a link only works for someone the job page has already let in.
  return 'cfile.php?j=' . urlencode($slug) . '&f=' . rawurlencode($file);
}

// Move one file between the public folder and the private one. Returns true on
// success. rename() is atomic on the same disk; the copy is a fallback.
function sec_move_one($from, $to){
  if (!is_file($from)) return true;               // nothing to move is not a failure
  $dir = dirname($to);
  if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return false;
  if (@rename($from, $to)) return true;
  if (@copy($from, $to)){ @unlink($from); return true; }
  return false;
}

// Move every file belonging to a section when its visibility changes to or from
// internal. Returns [] on success, or a list of filenames that would not move.
// THE CALLER MUST TREAT A NON-EMPTY RESULT AS A REFUSAL and leave the section's
// visibility alone, so a section is never marked internal while its files are
// still sitting at a public address.
function sec_relocate_files($slug, $sec, $toInternal){
  $pub  = DATA_DIR . '/' . $slug . '/files';
  $priv = job_private_dir($slug);
  $from = $toInternal ? $pub : $priv;
  $to   = $toInternal ? $priv : $pub;
  $failed = [];
  foreach (($sec['items'] ?? []) as $it){
    foreach ([($it['file'] ?? ''), ($it['thumb'] ?? ''), ($it['approval']['sig'] ?? '')] as $n){
      if ($n === '') continue;
      $n = basename($n);
      if (!sec_move_one("$from/$n", "$to/$n")) $failed[] = $n;
    }
  }
  return $failed;
}

// section templates for new jobs: name => [ [section name, visibility], ... ]
const PORTAL_TEMPLATES = [
  'blank' => ['label' => 'Blank - I will add my own sections', 'secs' => []],
  'quoting' => ['label' => 'Quoting package - brochure, layout, proposal', 'secs' => [
    ['Quote & proposal', 'client'], ['Proposed contract', 'client'], ['Brochure', 'client'],
    ['Site layout', 'client'], ['Site photos', 'all'],
  ]],
  'design' => ['label' => 'Design & permitting - survey, civil, landscape, geotech', 'secs' => [
    ['Survey', 'team'], ['Civil - grading & drainage', 'team'], ['Landscape design', 'team'],
    ['Geotechnical', 'team'], ['Site photos & reference', 'all'],
    ['Permitted plans & county documents', 'permit'],
  ]],
  'pool' => ['label' => 'Pool job', 'secs' => [
    ['Quote & contract', 'client'], ['Design & renders', 'all'], ['Permitted plans', 'permit'],
    ['Progress photos', 'all'], ['Hardscape & decking', 'all'], ['Handover documents', 'client'],
  ]],
  'home' => ['label' => 'Home build / renovation', 'secs' => [
    ['Quote & contract', 'client'], ['Architectural plans', 'all'], ['Framing & structural', 'all'],
    ['Trusses', 'all'], ['Windows & doors', 'all'], ['Permitted plans', 'permit'],
    ['Progress photos', 'all'], ['Selections & finishes', 'client'],
  ]],
  'deck' => ['label' => 'Deck / outdoor project', 'secs' => [
    ['Quote & contract', 'client'], ['Design', 'all'], ['Permitted plans', 'permit'],
    ['Progress photos', 'all'], ['Handover documents', 'client'],
  ]],
  'roof' => ['label' => 'Roof replacement', 'secs' => [
    ['Quote & proposal', 'client'], ['Roof Replacement Agreement', 'client'],
    ['Site photos', 'all'], ['Measurements & aerials', 'team'],
    ['Insurance', 'team'], ['Progress photos', 'all'], ['Handover documents', 'client'],
  ]],
];

// ============================================================
// v12 data layer: role icons, roster, short/personal links,
// activity log, document versions
// ============================================================

// Which trade a role string belongs to (keyword match), used to pick an icon.
function role_kind($role){
  $r = strtolower((string)$role);
  if (preg_match('/survey/', $r)) return 'survey';
  if (preg_match('/civil|grad|storm|drain/', $r)) return 'civil';
  if (preg_match('/geo|soil|geotech/', $r)) return 'geotech';
  if (preg_match('/landscap|garden|planting/', $r)) return 'landscape';
  if (preg_match('/archit/', $r)) return 'architect';
  if (preg_match('/city|permit|inspect|hearing|county|metro/', $r)) return 'city';
  if (preg_match('/owner|client|homeowner/', $r)) return 'owner';
  if (preg_match('/contractor|builder|gc|wallaby|point of contact/', $r)) return 'gc';
  return 'pro';
}

// Compact inline SVG icon for a role/trade. Stroke = currentColor so it inherits colour.
function role_icon($role, $cls = 'role'){
  $k = role_kind($role);
  $paths = [
    'survey'    => '<circle cx="12" cy="12" r="7.5"/><line x1="12" y1="1.5" x2="12" y2="5"/><line x1="12" y1="19" x2="12" y2="22.5"/><line x1="1.5" y1="12" x2="5" y2="12"/><line x1="19" y1="12" x2="22.5" y2="12"/><circle cx="12" cy="12" r="1.6" fill="currentColor" stroke="none"/>',
    'civil'     => '<path d="M3 20h18"/><path d="M4 20l7-13 3 6 2-3 4 10"/><circle cx="11" cy="7" r="1.3" fill="currentColor" stroke="none"/>',
    'geotech'   => '<rect x="4" y="3.5" width="16" height="17" rx="2"/><line x1="4" y1="9" x2="20" y2="9"/><line x1="4" y1="14" x2="20" y2="14"/><line x1="12" y1="3.5" x2="12" y2="20.5"/>',
    'landscape' => '<path d="M12 21v-8"/><path d="M12 13c0-4 3-7 7-7 0 4-3 7-7 7z"/><path d="M12 15c0-3-2.5-5-6-5 0 3 2.5 5 6 5z"/>',
    'architect' => '<path d="M4 21V7l8-4 8 4v14"/><path d="M9 21v-6h6v6"/><line x1="4" y1="21" x2="20" y2="21"/>',
    'city'      => '<path d="M3 9l9-5 9 5"/><path d="M4 9v11h16V9"/><line x1="8" y1="20" x2="8" y2="12"/><line x1="12" y1="20" x2="12" y2="12"/><line x1="16" y1="20" x2="16" y2="12"/>',
    'owner'     => '<path d="M3 11l9-7 9 7"/><path d="M5 10v10h14V10"/><path d="M10 20v-6h4v6"/>',
    'gc'        => '<path d="M4 15a8 8 0 0 1 16 0"/><line x1="2.5" y1="15" x2="21.5" y2="15"/><line x1="2.5" y1="18.5" x2="21.5" y2="18.5"/><path d="M12 4v3"/><path d="M9 7h6"/>',
    'pro'       => '<circle cx="12" cy="8" r="3.5"/><path d="M5 20a7 7 0 0 1 14 0"/>',
  ];
  $p = $paths[$k] ?? $paths['pro'];
  return '<span class="' . esc($cls) . '" data-role="' . esc($k) . '" title="' . esc($role) . '">'
    . '<svg viewBox="0 0 24 24" aria-hidden="true">' . $p . '</svg></span>';
}

// ---- team roster ----
// v1.5: the roster is the directory (Trade partners). These functions hand off to directory_lib.php
// so the job team picker and the "Someone new" form keep working unchanged. The legacy code below
// only runs if the directory library is missing.
if (is_file(__DIR__ . '/partner_lib.php')) require_once __DIR__ . '/partner_lib.php';
if (is_file(__DIR__ . '/directory_lib.php')) require_once __DIR__ . '/directory_lib.php';
function roster_all(){
  if (function_exists('dir_roster_all')) return dir_roster_all();
  $f = DATA_DIR . '/roster.json';
  if (!file_exists($f)) return [];
  $j = json_decode(file_get_contents($f), true);
  return is_array($j) ? $j : [];
}
function save_roster($list){
  if (!is_dir(DATA_DIR)) mkdir(DATA_DIR, 0755, true);
  file_put_contents(DATA_DIR . '/roster.json', json_encode(array_values($list), JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), LOCK_EX);
}
function roster_get($id){
  if (function_exists('dir_roster_get')) return dir_roster_get($id);
  foreach (roster_all() as $m) if (($m['id'] ?? '') === $id) return $m;
  return null;
}
// create or update a roster member; returns the saved member (with id)
function roster_upsert($m){
  if (function_exists('dir_roster_upsert')) return dir_roster_upsert($m);
  $list = roster_all();
  $id = $m['id'] ?? '';
  $row = [
    'id' => $id !== '' ? $id : bin2hex(random_bytes(4)),
    'name' => trim(mb_substr($m['name'] ?? '', 0, 120)),
    'role' => trim(mb_substr($m['role'] ?? '', 0, 120)),
    'company' => trim(mb_substr($m['company'] ?? '', 0, 120)),
    'phone' => trim(mb_substr($m['phone'] ?? '', 0, 40)),
    'email' => trim(mb_substr($m['email'] ?? '', 0, 160)),
  ];
  // Trade and notes are only ever edited on the People screen. Every other caller
  // rebuilds the row without them (promoting a one-off into the roster, for instance),
  // so carry the saved values forward rather than blanking them.
  $prev = [];
  if ($id !== '') foreach ($list as $ex) if (($ex['id'] ?? '') === $id){ $prev = $ex; break; }
  $row['trade'] = array_key_exists('trade', $m)
    ? trim(mb_substr((string)$m['trade'], 0, 60))   : (string)($prev['trade'] ?? '');
  $row['notes'] = array_key_exists('notes', $m)
    ? trim(mb_substr((string)$m['notes'], 0, 2000)) : (string)($prev['notes'] ?? '');
  $found = false;
  foreach ($list as $i => $ex){ if (($ex['id'] ?? '') === $row['id']){ $list[$i] = $row; $found = true; break; } }
  if (!$found) $list[] = $row;
  save_roster($list);
  return $row;
}
function roster_delete($id){
  if (function_exists('dir_roster_delete')) return dir_roster_delete($id);
  $list = array_values(array_filter(roster_all(), fn($m) => ($m['id'] ?? '') !== $id));
  save_roster($list);
}
// after editing a roster member, push their details onto every job they're on
// (team entries carry roster_id; manual one-off members have none and are left alone)
function sync_roster_member_to_jobs($member){
  $rid = $member['id'] ?? '';
  if ($rid === '') return 0;
  $touched = 0;
  foreach (jobs_index() as $slug){
    $job = load_job($slug);
    if (!$job || empty($job['team'])) continue;
    $changed = false;
    foreach ($job['team'] as $i => $tm){
      $trid = (string)($tm['roster_id'] ?? '');
      if ($trid !== '' && ($trid === $rid || $trid === (string)($member['legacy_id'] ?? ''))){
        foreach (['name','role','company','phone','email'] as $f) $job['team'][$i][$f] = $member[$f] ?? '';
        $changed = true;
      }
    }
    if ($changed){ save_job($job); $touched++; }
  }
  return $touched;
}
// turn a roster member into a team entry for a job (own id per job, remembers roster_id)
function team_entry_from_roster($member){
  return [
    'id' => bin2hex(random_bytes(4)),
    'roster_id' => $member['id'] ?? '',
    'name' => $member['name'] ?? '', 'role' => $member['role'] ?? '',
    'company' => $member['company'] ?? '', 'phone' => $member['phone'] ?? '', 'email' => $member['email'] ?? '',
  ];
}

// ---- people directory: everyone who has ever been on ANY job team ----
// The roster is the saved address book, but plenty of pros get typed straight
// onto a job as a one-off and never make it into the roster. This walks the
// roster AND every job team, folds duplicates together, and hands back one
// clean list so a pro used on an earlier job can be picked again here.

// names get typed slightly differently job to job, so compare them loosely
function pd_norm_name($n){
  $n = strtolower(trim((string)$n));
  $n = str_replace(['.', ',', "'"], '', $n);
  $n = preg_replace('/\s+/', ' ', $n);
  return $n;
}

function people_directory(){
  $people = [];      // list of entries
  $byRoster = [];    // roster id  -> index in $people
  $byEmail  = [];    // lower email -> index
  $byName   = [];    // normalized name -> index

  $blank = ['key'=>'','roster_id'=>'','saved'=>false,'name'=>'','role'=>'',
            'company'=>'','phone'=>'','email'=>'','jobs'=>[],'kind'=>'','trades'=>[]];

  // fill any blank field from a later copy so we end up with the fullest record
  $absorb = function(&$e, $src){
    foreach (['role','company','phone','email'] as $f){
      if (($e[$f] ?? '') === '' && trim((string)($src[$f] ?? '')) !== '') $e[$f] = trim($src[$f]);
    }
    if (($e['name'] ?? '') === '' && trim((string)($src['name'] ?? '')) !== '') $e['name'] = trim($src['name']);
  };
  $register = function($i, $e) use (&$byEmail, &$byName){
    $em = strtolower(trim((string)($e['email'] ?? '')));
    if ($em !== '' && !isset($byEmail[$em])) $byEmail[$em] = $i;
    $nn = pd_norm_name($e['name'] ?? '');
    if ($nn !== '' && !isset($byName[$nn])) $byName[$nn] = $i;
  };

  // 1. the saved roster comes first - these are the canonical records
  foreach (roster_all() as $m){
    $rid = $m['id'] ?? '';
    if ($rid === '') continue;
    $e = $blank;
    $e['key'] = 'r:' . $rid;  $e['roster_id'] = $rid;  $e['saved'] = true;
    foreach (['name','role','company','phone','email'] as $f) $e[$f] = trim((string)($m[$f] ?? ''));
    $e['kind'] = (string)($m['kind'] ?? ''); $e['trades'] = (array)($m['trades'] ?? []); $e['cats'] = (array)($m['cats'] ?? []);   // v1.6
    $people[] = $e;
    $i = count($people) - 1;
    $byRoster[$rid] = $i;
    if (!empty($m['legacy_id'])) $byRoster[$m['legacy_id']] = $i;   // v1.5: team entries still carrying the old roster id
    $register($i, $e);
  }

  // 2. then everyone sitting on a job team
  foreach (jobs_index() as $slug){
    $job = load_job($slug);
    if (!$job || empty($job['team'])) continue;
    $label = trim((string)($job['name'] ?? '')) !== '' ? $job['name'] : $slug;
    if (!empty($job['archived']) && function_exists('acc_archive_ok') && !acc_archive_ok(function_exists('current_user') ? current_user() : null)) $label = 'an archived job';   // ARC1: an archived job's name is the owner's only
    foreach ($job['team'] as $tm){
      $name = trim((string)($tm['name'] ?? ''));
      if ($name === '') continue;
      $rid = trim((string)($tm['roster_id'] ?? ''));
      $em  = strtolower(trim((string)($tm['email'] ?? '')));
      $nn  = pd_norm_name($name);

      $i = null;
      if ($rid !== '' && isset($byRoster[$rid]))      $i = $byRoster[$rid];
      elseif ($em !== '' && isset($byEmail[$em]))     $i = $byEmail[$em];
      elseif ($nn !== '' && isset($byName[$nn]))      $i = $byName[$nn];

      if ($i === null){
        $e = $blank;
        // key points at the exact team entry we copied them from
        $e['key'] = 'j:' . $slug . ':' . ($tm['id'] ?? '');
        $e['name'] = $name;
        $people[] = $e;
        $i = count($people) - 1;
      }
      $absorb($people[$i], $tm);
      $register($i, $people[$i]);
      if (!in_array($label, $people[$i]['jobs'], true)) $people[$i]['jobs'][] = $label;
    }
  }

  // most-used pros float to the top, then alphabetical
  usort($people, function($a, $b){
    $d = count($b['jobs']) <=> count($a['jobs']);
    return $d !== 0 ? $d : strcasecmp($a['name'], $b['name']);
  });
  return $people;
}

// look a person up by the key people_directory() handed out
function person_by_key($key){
  foreach (people_directory() as $p) if ($p['key'] === $key) return $p;
  return null;
}

// is this person already on this job? (matches on roster id, email, or name)
function team_has_person($job, $p){
  foreach (($job['team'] ?? []) as $t){
    $rid = trim((string)($t['roster_id'] ?? ''));
    if ($rid !== '' && $rid === ($p['roster_id'] ?? '')) return true;
    $em = strtolower(trim((string)($t['email'] ?? '')));
    if ($em !== '' && $em === strtolower(trim((string)($p['email'] ?? '')))) return true;
    $nn = pd_norm_name($t['name'] ?? '');
    if ($nn !== '' && $nn === pd_norm_name($p['name'] ?? '')) return true;
  }
  return false;
}

// ---- short links + personal (auto-identifying) links ----
// data/links.json: { "<code>": {"slug":..,"aud":"client|permit|team","member":"<teamId>"?} }
function links_all(){
  $f = DATA_DIR . '/links.json';
  if (!file_exists($f)) return [];
  $j = json_decode(file_get_contents($f), true);
  return is_array($j) ? $j : [];
}
function save_links($map){
  if (!is_dir(DATA_DIR)) mkdir(DATA_DIR, 0755, true);
  file_put_contents(DATA_DIR . '/links.json', json_encode($map, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), LOCK_EX);
}
function link_resolve($code){
  $code = strtolower(preg_replace('/[^a-z0-9]/i', '', (string)$code));
  $m = links_all();
  return $m[$code] ?? null;
}
// unambiguous 4-char code (no 0/o/1/l/i), grown if space is tight; unique across the map
function gen_link_code($map){
  $alpha = 'abcdefghjkmnpqrstuvwxyz23456789';
  for ($len = 4; $len <= 7; $len++){
    for ($try = 0; $try < 60; $try++){
      $c = '';
      for ($i = 0; $i < $len; $i++) $c .= $alpha[random_int(0, strlen($alpha) - 1)];
      if (!isset($map[$c])) return $c;
    }
  }
  return bin2hex(random_bytes(4));
}
// make sure a job has short codes for client/permit/team + one personal code per team member.
// returns [$job (with $job['links'] cache), $changedBool]. Idempotent.
function ensure_job_links($job){
  $map = links_all();
  $slug = $job['slug'];
  // reverse index: existing target -> code, for this slug
  $rev = [];
  foreach ($map as $code => $t){
    if (($t['slug'] ?? '') !== $slug) continue;
    $key = ($t['aud'] ?? '') . '|' . ($t['member'] ?? '');
    $rev[$key] = $code;
  }
  $changed = false;
  $need = [['client',''], ['permit',''], ['team','']];
  foreach (($job['team'] ?? []) as $tm) $need[] = [(function_exists('rl1_is_inspector') && rl1_is_inspector($tm)) ? 'permit' : 'team', $tm['id'] ?? ''];   // RL1: an inspector's own link opens the inspector page
  $links = ['members' => []];
  foreach ($need as [$aud, $member]){
    $key = "$aud|$member";
    if (empty($rev[$key])){
      $code = gen_link_code($map);
      $map[$code] = array_filter(['slug' => $slug, 'aud' => $aud, 'member' => $member], fn($v) => $v !== '');
      $rev[$key] = $code;
      $changed = true;
    }
    $code = $rev[$key];
    if ($member === '') $links[$aud] = $code; else $links['members'][$member] = $code;
  }
  if ($changed) save_links($map);
  $job['links'] = $links;
  return [$job, $changed];
}
function short_url($code){ return PORTAL_BASE_URL . '/' . $code; }

// ---- activity feed (one running log per job) ----
function log_activity(&$job, $type, $text, $who = ''){
  // Attribution. '' and 'You' mean "whoever is driving this session", so every one of
  // the existing call sites picks up a real name without being touched. Anything else
  // ('CRM sync', 'Odoo', a client's name) is a deliberate label and passes through.
  if ($who === '' || $who === 'You'){
    $who = function_exists('portal_actor_name') ? portal_actor_name() : '';
    // "You uploaded 3 files" reads wrong in someone else's log. Name the person.
    $first = function_exists('user_first_name') ? user_first_name() : '';
    if ($first !== '' && str_starts_with($text, 'You ')) $text = $first . substr($text, 3);
  }
  $job['activity'] ??= [];
  $job['activity'][] = ['ts'=>time(), 'date'=>date('M j, Y g:i A'), 'type'=>$type, 'text'=>$text, 'who'=>$who];
  if (count($job['activity']) > 250) $job['activity'] = array_slice($job['activity'], -250);
}

// ---- document versions: group a section's docs by label, newest = current ----
// normalise a label so "Survey (Rev B)" and "Survey" group together
function version_key($label){
  $l = strtolower(trim((string)$label));
  // strip a trailing revision/version suffix, but only when it stands on its own
  // (a separator before it) so we never chew into a real word like "Survey"
  $l = preg_replace('/[\s\-_(]+(?:rev(?:ision)?\.?\s*[a-z0-9][a-z0-9.]*|v(?:ersion)?\.?\s*[0-9][0-9.]*)\)?\s*$/i', '', $l);
  return trim($l);
}
// input: array of doc items (append order = chronological). output: array of
// ['current'=>item, 'older'=>[items newest-first]] groups, in first-seen order.
function group_document_versions($docs){
  $groups = []; $order = [];
  foreach ($docs as $it){
    $k = version_key($it['label'] ?? $it['file'] ?? '');
    if (!isset($groups[$k])){ $groups[$k] = []; $order[] = $k; }
    $groups[$k][] = $it;
  }
  $out = [];
  foreach ($order as $k){
    $items = $groups[$k];
    $current = array_pop($items);           // last = newest
    $out[] = ['current' => $current, 'older' => array_reverse($items)];
  }
  return $out;
}


// ============================================================
// v13: client invite templates + branded email with attachment
// ============================================================

function invite_default_template(){
  return [
    'id' => 'invite',
    'name' => 'Client invite - quote intro',
    'subject' => '{{brand}} - your project page for {{address}}',
    'html' => '<p>Hi {{first_name}},</p><p>Lovely talking with you today. Looking forward to seeing you <b>{{date}}</b> at your property.</p><p>Attached is our brochure with an overview of our products and how we work.</p><p>I have also set up a private project page for you. Your quote, site layout and documents will all live there, and you can open it any time with the button below. No password needed.</p><p>Talk soon,<br>Winston Farzan<br>{{brand}}<br>{{phone}}</p>',
  ];
}
function templates_all(){
  $f = DATA_DIR . '/templates.json';
  if (is_file($f)){ $t = json_decode(file_get_contents($f), true); if (is_array($t) && $t) return $t; }
  return [invite_default_template()];
}
function save_templates($list){
  if (!is_dir(DATA_DIR)) mkdir(DATA_DIR, 0755, true);
  file_put_contents(DATA_DIR . '/templates.json', json_encode(array_values($list), JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), LOCK_EX);
}
function template_get($id){ foreach (templates_all() as $t) if (($t['id'] ?? '') === $id) return $t; return null; }
function template_new_id($name){
  $b = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(trim((string)$name))), '-');
  if ($b === '') $b = 'template';
  $ids = [];
  foreach (templates_all() as $t) $ids[] = $t['id'] ?? '';
  $id = $b; $n = 2;
  while (in_array($id, $ids, true)) $id = $b . '-' . $n++;
  return $id;
}

// keep only simple formatting tags from the rich-text editor
function invite_clean_html($h){
  $h = preg_replace('/<\s*(script|style)[^>]*>.*?<\s*\/\s*\1\s*>/is', '', (string)$h);
  $h = strip_tags($h, '<p><div><br><b><strong><i><em><u><a><ul><ol><li>');
  $h = preg_replace_callback('/<a\b[^>]*>/i', function($m){
    if (preg_match('/href\s*=\s*("([^"]*)"|\'([^\']*)\')/i', $m[0], $hm)){
      $url = ($hm[2] ?? '') !== '' ? $hm[2] : ($hm[3] ?? '');
      if (preg_match('#^https?://#i', $url)) return '<a href="' . esc($url) . '" style="color:#1d4e89">';
    }
    return '<a>';
  }, $h);
  $h = preg_replace('/<(p|div|ul|ol|li|b|strong|i|em|u)\b[^>]*>/i', '<$1>', $h);
  return trim($h);
}

// branded email (banner + stripe + button) with optional PDF attachment.
// Uses authenticated SMTP when configured in config.php, plain mail() otherwise.
function portal_send_attach($to, $subject, $htmlInner, $plain, $o = []){
  $brand = $o['brand'] ?? 'Wallaby Homes';
  if (function_exists('em1_subject')) $subject = em1_subject($subject, 'A message from ' . $brand);   // EM1: never an email with no subject
  $from = portal_from_office();   // v1.4: one sender everywhere
  $replyto = $o['replyto'] ?? $from;
  $cta = $o['cta'] ?? null; $sub = $o['sub'] ?? ''; $note = $o['note'] ?? '';
  $btn = $cta ? '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:22px auto 6px"><tr><td style="border-radius:9px;background:#1d4e89"><a href="' . esc($cta[0]) . '" style="display:inline-block;padding:13px 26px;color:#ffffff;font-weight:700;text-decoration:none;font-family:Arial,sans-serif">' . esc($cta[1]) . '</a></td></tr></table>' : '';
  $sigH = '';   // v1.7: Winston's signature on client-facing emails
  if (!empty($o['sig'])){
    if (!function_exists('portal_signature_html') && is_file(__DIR__ . '/signature_lib.php')) require_once __DIR__ . '/signature_lib.php';
    if (function_exists('portal_signature_html')){ $sigH = portal_signature_html(); $plain .= "\n\n" . portal_signature_text(); }
  }
  $html = '<!DOCTYPE html><html><body style="margin:0;padding:0;background:#f2efe9">'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:26px 12px">'
    . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:14px;overflow:hidden">'
    . '<tr><td style="background:#1d4e89;padding:22px 28px;font-family:Arial,Helvetica,sans-serif"><div style="color:#ffffff;font-size:21px;font-weight:800">' . esc($brand) . '</div>'
    . ($sub !== '' ? '<div style="color:#bcd2ec;font-size:13px;margin-top:3px">' . esc($sub) . '</div>' : '') . '</td></tr>'
    . '<tr><td style="font-size:0;line-height:5px;height:5px"><span style="display:inline-block;width:25%;height:5px;background:#2e7d32"></span><span style="display:inline-block;width:25%;height:5px;background:#c9a227"></span><span style="display:inline-block;width:25%;height:5px;background:#1d4e89"></span><span style="display:inline-block;width:25%;height:5px;background:#5b4a8a"></span></td></tr>'
    . '<tr><td style="padding:26px 28px;font-family:Georgia,serif;color:#26303a;font-size:16px;line-height:1.6">' . $htmlInner . $btn
    . ($note !== '' ? '<p style="font-family:Arial,sans-serif;font-size:12.5px;color:#6b7683;margin-top:18px">' . esc($note) . '</p>' : '')
    . $sigH
    . '</td></tr></table></td></tr></table></body></html>';
  $bAlt = 'alt-' . bin2hex(random_bytes(8)); $bMix = 'mix-' . bin2hex(random_bytes(8));
  $alt = "--$bAlt\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $plain . "\r\n\r\n"
       . "--$bAlt\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $html . "\r\n\r\n--$bAlt--\r\n";
  $attachPath = $o['attach'] ?? '';
  if ($attachPath !== '' && is_file($attachPath)){
    $an = $o['attach_name'] ?? basename($attachPath);
    $body = "--$bMix\r\nContent-Type: multipart/alternative; boundary=\"$bAlt\"\r\n\r\n" . $alt . "\r\n"
      . "--$bMix\r\nContent-Type: application/pdf; name=\"$an\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$an\"\r\n\r\n"
      . chunk_split(base64_encode(file_get_contents($attachPath))) . "--$bMix--\r\n";
    $ctype = 'multipart/mixed; boundary="' . $bMix . '"';
  } else { $body = $alt; $ctype = 'multipart/alternative; boundary="' . $bAlt . '"'; }
  $hdrs = "From: " . $brand . " <" . $from . ">\r\n"
    . "Reply-To: " . $replyto . "\r\n"
    . "MIME-Version: 1.0\r\n"
    . "Content-Type: " . $ctype . "\r\n"
    . "Message-ID: <" . bin2hex(random_bytes(12)) . "@wallabyhomes.com>\r\n"
    . "Date: " . date('r') . "\r\n"
    . "X-Mailer: WallabyPortal";
  if (defined('PORTAL_SMTP_HOST') && defined('PORTAL_SMTP_PASS') && PORTAL_SMTP_HOST !== '' && PORTAL_SMTP_PASS !== ''){
    return portal_smtp_send($to, $subject, $body, $hdrs, $from);
  }
  return @mail($to, function_exists('em1_subject_header') ? em1_subject_header($subject) : $subject, $body, $hdrs, '-f' . $from);
}

// ============================================================================
// PORTAL NAV - one menu, every admin screen.
//
// Before this existed the portal had SIX different headers: admin.php had a
// real menu, and services.php, package_prices.php, crm.php, quote.php and
// odoo.php each had a bare bar with little more than a link back to Jobs. The
// business-wide screens (People, Services, Prices, CRM sync, Ready to Quote)
// were only reachable from the sidebar INSIDE a job, which is the wrong place
// for them - they are not job-scoped.
//
// This lives in lib.php because every admin page already requires it.
//
// It is deliberately self-contained: it ships its own CSS, because those pages
// do not share a stylesheet. Every colour is read from the existing token if
// the page defines one and falls back to the same literal value if not, so it
// looks identical everywhere without needing a CSS refactor.
//
//   portal_nav('jobs')      Jobs list
//   portal_nav('odoo')      Ready to Quote
//   portal_nav('people')    Team roster
//   portal_nav('services')  Services
//   portal_nav('prices')    Package prices
//   portal_nav('crm')       CRM sync
//   portal_nav('quote')     Quote builder
//   portal_nav()            a job page - nothing highlighted
//
// ADMIN ONLY. Never call this from a client or crew page.
// ============================================================================

function portal_nav_items() {
    $items = [
        // key         href                      icon              label
        ['today',    'today.php',              '&#9728;&#65039;', 'Today'],
        ['jobs',     'admin.php',              '&#128193;', 'Jobs'],
        ...((function_exists('crew_can_see') && crew_can_see()) ? [['crewtoday', 'crew.php?screen=today', '&#128119;', 'Crew today'], ['tasktimes', 'crew.php?screen=tasks', '&#9201;&#65039;', 'Task times']] : []),   // v3.8: the Crew app, owner only
        ['odoo',     'odoo.php',               '&#128229;', 'Pull from Odoo'],   // 2026-10-08: was "Ready to Quote", the same name as the My lists list
        ['leads',    'leads.php',              '&#127959;', (function_exists('lead_nav_label') ? lead_nav_label() : 'Leads')],   // A2: every website lead, with how many wait for a reply
        ...((function_exists('an_can_see') && an_can_see()) ? [['analytics', 'analytics.php', '&#128202;', 'Analytics']] : []),   // A1: website analytics
        ['partners', 'partners.php',           '&#129309;', 'Trade partners'],
        ['applicants','applicants.php',         '&#127916;', 'Applicants'],
        ['bids',     'bids.php',               '&#128203;', 'Bid requests'],
        ['subcontracts', 'trades.php',         '&#128221;', 'Subcontracts'],   // TRADES: every sub on every job, and the template (rail.js files it under Trades)
        ...((function_exists('sv_enabled') && sv_enabled()) ? [['sitevisits', 'sitevisits.php', '&#128197;', 'Site visits']] : []),   // SV1.1: every booked site visit and the calendar link, under Bid requests
        [null,       null,                     null,        null],   // divider
        // v1.5: People folded into the directory (Trade partners)
        ['categories', 'categories.php',     '&#127991;', 'Categories'],   // v1.6
        ['services', 'services.php',           '&#9998;',   'Services'],
        ['prices',   'package_prices.php',     '&#128181;', 'Prices'],
        ['todotpl',  'todos.php?screen=templates', '&#9745;', 'To-do templates'],   // v3.4 (CRM sync retired: every lead goes to Odoo now)
        ...((function_exists('rl1_roles') && user_can('portal_settings')) ? [['roles', 'roles.php', '&#128101;', 'Team roles']] : []),   // RL1: owner only
        ...((function_exists('cph_can_settings') && cph_can_settings()) ? [['clientportal', 'cph_setup.php', '&#128444;&#65039;', 'Client portal']] : []),   // CP2a: each brand's client home defaults, owner only
        ...((function_exists('costs_enabled') && costs_enabled()) ? [['costs', 'costs.php?screen=costs', '&#128200;', 'Job costs']] : []),   // v3.5, owner only (hidden below for staff and sales)
        ['users',    'users.php',              '&#128273;', 'Logins'],   // owner only
    ];
    // A blocked SCREEN is the one thing that is hidden rather than greyed: there is
    // nothing on it for Staff to see, and a greyed menu item on every screen is noise.
    // Every blocked ACTION stays visible and greyed, which is the rule that matters.
    if (!user_can('manage_users')) {
        $items = array_values(array_filter($items, fn($i) => ($i[0] ?? null) !== 'users'));
    }
    if (!user_can('see_cost')) {   // v3.5: costs and margins are the owner's
        $items = array_values(array_filter($items, fn($i) => ($i[0] ?? null) !== 'costs'));
    }
    // A Sales login (2026-09-07) works its own jobs: keeps Roofing leads, hides Ready to Quote / Services / Prices / CRM sync / Trade partners.
    if (defined('PORTAL_CAPS') && isset(PORTAL_CAPS['owner']['all_jobs']) && !user_can('all_jobs')) {
        $items = array_values(array_filter($items, fn($i) => !in_array($i[0] ?? null, ['odoo','services','prices','crm','todotpl','costs','partners','applicants','bids','sitevisits','subcontracts'], true)));   // TRADES: Sales logins do not see subcontracts
    }
    return $items;
}

function portal_nav_css() {
    static $done = false;
    if ($done) return;
    $done = true;
    ?>
<style id="portal-nav-css">
/* One nav, every screen. Tokens fall back to their own values so this works
   on pages that never defined :root. */
header.bar{background:var(--forest,#1b2a22);color:var(--ivory,#f6f2ea);
  padding:10px 18px;display:flex;align-items:center;justify-content:space-between;
  gap:14px;flex-wrap:wrap}
header.bar .t{font-family:'Cormorant Garamond',serif;font-size:20px;font-weight:600;
  color:var(--ivory,#f6f2ea);text-decoration:none;white-space:nowrap;flex:0 0 auto}
header.bar .t:hover{color:#fff}
header.bar .barnav{display:flex;align-items:center;gap:4px;flex-wrap:wrap;min-width:0}
header.bar .barnav a{color:var(--gold,#d8b878);text-decoration:none;font-size:14px;
  padding:8px 11px;border-radius:9px;line-height:1;white-space:nowrap;
  display:inline-flex;align-items:center;gap:6px;min-height:36px;box-sizing:border-box}
header.bar .barnav a:hover{background:rgba(255,255,255,.12);color:#fff}
/* v1.4: rarely used screens sit under Setup so the row fits one line on a laptop */
header.bar .barnav details.navmore{position:relative;display:inline-block}
header.bar .barnav details.navmore summary{list-style:none;cursor:pointer;color:var(--gold,#d8b878);font-size:14px;padding:8px 11px;border-radius:9px;min-height:36px;display:inline-flex;align-items:center;gap:6px;white-space:nowrap;user-select:none}
header.bar .barnav details.navmore summary::-webkit-details-marker{display:none}
header.bar .barnav details.navmore summary:hover,header.bar .barnav details.navmore[open] summary{background:rgba(255,255,255,.12);color:#fff}
header.bar .barnav details.navmore summary.on{background:var(--ivory,#f6f2ea);color:var(--forest,#1b2a22);font-weight:600}
header.bar .barnav details.navmore .navpop{position:absolute;left:0;top:110%;background:var(--forest,#1b2a22);border:1px solid rgba(246,242,234,.25);border-radius:10px;padding:6px;z-index:80;min-width:170px;display:flex;flex-direction:column;gap:2px;box-shadow:0 8px 24px rgba(0,0,0,.3)}
html body header.bar .barnav button.logout{background:transparent;color:var(--gold,#d8b878);border:1px solid rgba(216,184,120,.4);min-height:36px;padding:8px 12px;font-size:14px;border-radius:9px}
html body header.bar .barnav button.logout:hover{background:rgba(255,255,255,.12);color:#fff}
/* Where you are now. Same treatment the portal already used. */
header.bar .barnav a.on{background:var(--ivory,#f6f2ea);color:var(--forest,#1b2a22);font-weight:600}
/* Keyboard users could not see where they were. Now they can. */
header.bar .barnav a:focus-visible,header.bar .barnav button:focus-visible,header.bar .t:focus-visible{
  outline:2px solid var(--gold,#d8b878);outline-offset:2px}
header.bar .barnav .navsep{width:1px;height:20px;background:rgba(246,242,234,.22);
  margin:0 5px;flex:0 0 auto}
header.bar .barnav form{margin:0;display:inline-flex}
header.bar .barnav button.logout{background:transparent;color:var(--gold,#d8b878);
  border:1px solid rgba(216,184,120,.4);border-radius:9px;padding:8px 12px;font-size:14px;
  line-height:1;min-height:36px;cursor:pointer;margin-left:6px;white-space:nowrap}
header.bar .barnav button.logout:hover{background:rgba(255,255,255,.12);color:#fff}
header.bar .navicon{font-size:13px;line-height:1}

/* Phone. One sideways-scrolling row instead of the menu stacking rows deep,
   which is what the old tab row did at 390px. Bigger touch targets.

   Two things learned by actually looking at it on a 390px screen rather than
   trusting the markup: the brand text crowded the menu and the two overlapped,
   and justify-content:flex-end opened the row scrolled to the END, so Jobs and
   Ready to Quote - the two you actually use - started off-screen. The brand is
   dead weight on a phone anyway, so the full width now goes to the menu and it
   starts on the left at Jobs. Jobs is the way home. */
@media(max-width:760px){
  header.bar{padding:9px 10px;gap:0;flex-wrap:nowrap;align-items:center}
  header.bar .t{display:none}
  header.bar .barnav{flex-wrap:nowrap;overflow-x:auto;overflow-y:hidden;
    -webkit-overflow-scrolling:touch;scrollbar-width:none;
    width:100%;flex:1 1 auto;justify-content:flex-start;gap:2px}
  header.bar .barnav::-webkit-scrollbar{display:none}
  header.bar .barnav a,header.bar .barnav button.logout{min-height:40px;padding:10px 11px}
  header.bar .barnav .navsep{display:none}
}
</style>
    <?php
}

/**
 * The one admin header. $here highlights the screen you are on.
 */
function portal_nav($here = '') {
    portal_nav_css();
    echo cap_css();
    $tok = function_exists('csrf_token') ? csrf_token() : '';
    ?>
<header class="bar"><meta charset="utf-8">
  <a class="t" href="admin.php">WallabyPortal</a>
  <nav class="barnav" aria-label="Main">
    <?php
    // v1.4: People, Services, Prices, CRM sync and Logins live under one Setup menu.
    $setupKeys = ['categories', 'services', 'prices', 'crm', 'todotpl', 'roles', 'costs', 'users', 'clientportal'];   // v3.5; CP2a: Client portal; RL1: Team roles
    $main = []; $setup = [];
    foreach (portal_nav_items() as $it){ if ($it[0] !== null && in_array($it[0], $setupKeys, true)) $setup[] = $it; elseif ($it[0] !== null) $main[] = $it; }
    foreach ($main as $it):
        [$k, $href, $ico, $label] = $it;
        $on = ($here === $k); ?>
      <a href="<?= $href ?>"<?= $on ? ' class="on" aria-current="page"' : '' ?>><span
         class="navicon" aria-hidden="true"><?= $ico ?></span><?= $label ?></a>
    <?php endforeach;
    if ($setup){ $setupOn = in_array($here, $setupKeys, true); ?>
    <details class="navmore"><summary class="<?= $setupOn ? 'on' : '' ?>"><span class="navicon" aria-hidden="true">&#9881;&#65039;</span>Setup</summary><div class="navpop">
      <?php foreach ($setup as $it){ [$k, $href, $ico, $label] = $it; $on = ($here === $k); ?>
      <a href="<?= $href ?>"<?= $on ? ' class="on" aria-current="page"' : '' ?>><span class="navicon" aria-hidden="true"><?= $ico ?></span><?= $label ?></a>
      <?php } ?>
    </div></details>
    <?php } ?>
    <span class="navsep" aria-hidden="true"></span>
    <a href="account.php"<?= $here === 'account' ? ' class="on" aria-current="page"' : '' ?>><span
       class="navicon" aria-hidden="true">&#128100;</span><?= esc(user_first_name() ?: 'Account') ?></a>
    <form method="post" action="admin.php">
      <input type="hidden" name="act" value="logout">
      <input type="hidden" name="csrf" value="<?= esc($tok) ?>">
      <button type="submit" class="ghost small logout">Log out</button>
    </form>
  </nav>
</header>
<?php if (is_file(__DIR__ . '/rail_inc.php')) include __DIR__ . '/rail_inc.php';   // v3.2: one rail on every owner screen; ?classic=1 shows the top bar ?>
<?php if (function_exists('ms1_assets')) ms1_assets();   // MS1: the Messages link and the conversation's look ?>
<?php if (is_file(__DIR__ . '/library_inc.php')) include __DIR__ . '/library_inc.php';   // v3.3: the document library, its two rail links and the send-a-brochure card ?>
<?php if (is_file(__DIR__ . '/todos_inc.php')) include __DIR__ . '/todos_inc.php';   // v3.4: to-dos on Today, inside a job, and the templates screen ?>
<?php if (is_file(__DIR__ . '/costs_inc.php')) include __DIR__ . '/costs_inc.php';   // v3.5: the Costs page inside a job and the Overview margin tile (owner only) ?>
<?php if (is_file(__DIR__ . '/crew_inc.php')) include __DIR__ . '/crew_inc.php';   // v3.8: the crew rail icons and the Job details site card (owner only) ?>
    <?php
}

// ============ QUICKBOOKS PAYMENTS CARD (read only) ============
// Added 2026-08-06. Shows what QuickBooks already holds for a job: the invoices
// that make up the payment schedule, what has been paid and when, and what is
// still outstanding.
//
// THIS IS ONE DIRECTION ONLY. The portal NEVER writes to QuickBooks and holds no
// QuickBooks key or QuickBooks code. A separate refresh run outside the portal
// reads QuickBooks and drops a plain data/<slug>/payments.json here. If that file
// is missing, nothing renders at all.
//
// OWNER ONLY. Clients and crew must never see this. It is called from the money
// tab of admin.php, which already sits behind the is_admin() gate, and the
// function refuses a second time on its own so it can never leak if it is ever
// called from somewhere else.

function qb_payments_load($slug){
  $slug = (string)$slug;
  // Refuse anything that is not a plain slug, so no path can be walked.
  if ($slug === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $slug)) return null;
  if (strpos($slug, '..') !== false) return null;
  $f = DATA_DIR . "/$slug/payments.json";
  if (!is_file($f)) return null;
  $raw = file_get_contents($f);
  if ($raw === false || $raw === '') return null;
  $d = json_decode($raw, true);
  if (!is_array($d)) return null;
  if (!isset($d['invoices']) || !is_array($d['invoices'])) $d['invoices'] = [];
  return $d;
}

// Always two decimal places here, unlike money_fmt(), because these numbers get
// checked against QuickBooks to the cent.
function qb_money($v){ return '$' . number_format((float)$v, 2); }

function qb_payments_totals($d){
  $invoiced = 0.0; $outstanding = 0.0; $paid = 0.0; $paid_from_lines = 0.0; $n_pay = 0;
  foreach ($d['invoices'] as $inv){
    $amt = (float)($inv['amount'] ?? 0);
    $bal = (float)($inv['balance'] ?? 0);
    $invoiced    += $amt;
    $outstanding += $bal;
    $paid        += ($amt - $bal);
    foreach ((array)($inv['payments'] ?? []) as $p){ $paid_from_lines += (float)($p['amount'] ?? 0); $n_pay++; }
  }
  return [
    'invoiced'    => $invoiced,
    'paid'        => $paid,
    'outstanding' => $outstanding,
    // A cross-check, but ONLY when payment lines actually exist. QuickBooks does
    // not expose individual payment transactions through the connector we use, so
    // normally there are none and there is nothing to cross-check. Flagging that
    // as a mismatch would put a red warning on every card and train Winston to
    // ignore it, which would defeat the whole point of having the warning.
    'mismatch'    => ($n_pay > 0 && abs($paid - $paid_from_lines) >= 0.005),
    'paid_lines'  => $paid_from_lines,
    'n_pay'       => $n_pay,
  ];
}

function qb_payments_card($job){
  if (!is_admin()) return;                       // owner only, second gate
  $slug = is_array($job) ? ($job['slug'] ?? '') : $job;
  $d = qb_payments_load($slug);
  if ($d === null) return;                       // no file, no card
  $t = qb_payments_totals($d);
  $cust = trim((string)($d['customer'] ?? ''));
  $upd  = trim((string)($d['updated'] ?? ''));
  ?>
<div class="card" style="border-color:#cfd8cd;background:#fbfdfa">
  <div class="ct" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
    <span aria-hidden="true">&#128179;</span> Straight from QuickBooks
    <span class="pill" style="background:#e4ece4;color:#2c6437;font-weight:600">READ ONLY</span>
  </div>
  <p class="muted" style="margin-bottom:10px">
    What QuickBooks has invoiced for this job, what has been paid, and what is still owed.
    Only you see this - the client's page and the crew page do not show it.
    Nothing here is ever sent back to QuickBooks.
    <?php if ($cust !== ''){ ?><br>QuickBooks customer: <b><?=esc($cust)?></b><?php } ?>
  </p>

  <?php if ($upd !== ''){ ?>
  <p class="muted" style="margin:0 0 10px">Last updated <b><?=esc($upd)?></b>. Anything invoiced or paid since then will not be showing yet.</p>
  <?php } else { ?>
  <div class="flash" style="background:#f8ecea;border-color:#dcb4ac;color:#7c2d21">This file carries no update date, so there is no way to tell how old these numbers are. Run the refresh again.</div>
  <?php } ?>

  <div class="msum">
    <div class="msbox"><div class="k">Invoiced</div><div class="v"><?=qb_money($t['invoiced'])?></div></div>
    <div class="msbox paid"><div class="k">Paid</div><div class="v"><?=qb_money($t['paid'])?></div></div>
    <div class="msbox bal"><div class="k">Outstanding</div><div class="v"><?=qb_money($t['outstanding'])?></div></div>
  </div>

  <?php if (!$t['n_pay'] && $t['paid'] > 0.005){ ?>
  <p class="muted" style="margin:8px 0 0;font-size:12px">Paid comes from what each invoice still owes, so it is exact. QuickBooks does not hand over the individual payment dates through this connection, so the date each payment landed is not shown.</p>
  <?php } ?>

  <?php if ($t['mismatch']){ ?>
  <div class="flash" style="background:#f8ecea;border-color:#dcb4ac;color:#7c2d21;margin-top:10px">
    These do not add up. The payments listed below come to <?=qb_money($t['paid_lines'])?>, but the invoices say <?=qb_money($t['paid'])?> has been paid. Treat this card as wrong until the refresh has been run again.
  </div>
  <?php } ?>

  <?php if (!count($d['invoices'])){ ?>
  <p class="muted" style="padding:8px 0;margin:0">QuickBooks has this customer but no invoices on this job yet.</p>
  <?php } ?>

  <?php foreach ($d['invoices'] as $inv){
        $amt = (float)($inv['amount'] ?? 0);
        $bal = (float)($inv['balance'] ?? 0);
        $pd  = $amt - $bal;
        $st  = ($bal <= 0.005) ? 'paid' : (($pd > 0.005) ? 'part' : 'due');
        $lab = trim((string)($inv['label'] ?? ''));
        $doc = trim((string)($inv['doc'] ?? ''));
        $pays = (array)($inv['payments'] ?? []);
  ?>
  <div class="mrow">
    <span style="flex:1;min-width:190px">
      <b style="color:var(--forest)"><?=esc($lab !== '' ? $lab : ($doc !== '' ? 'Invoice ' . $doc : 'Invoice'))?></b>
      <?php if ($lab !== '' && $doc !== ''){ ?><span class="muted"> &middot; #<?=esc($doc)?></span><?php } ?>
      <br><span class="muted">
        <?php
          $bits = [];
          if (!empty($inv['date'])) $bits[] = 'Invoiced ' . $inv['date'];
          if (!empty($inv['due']))  $bits[] = 'due ' . $inv['due'];
          echo esc(implode(', ', $bits));
        ?>
      </span>
      <?php foreach ($pays as $p){ ?>
        <br><span class="muted">&#8226; Paid <?=esc(qb_money($p['amount'] ?? 0))?><?=!empty($p['date']) ? ' on ' . esc($p['date']) : ''?></span>
      <?php } ?>
    </span>
    <span style="font-weight:600;color:var(--forest)"><?=qb_money($amt)?></span>
    <?php if ($st === 'part'){ ?>
      <span class="muted" style="min-width:120px">Paid <?=qb_money($pd)?><br>Left <?=qb_money($bal)?></span>
      <span class="pill pilldue">PART PAID</span>
    <?php } elseif ($st === 'paid'){ ?>
      <span class="pill pillpaid">PAID</span>
    <?php } else { ?>
      <span class="muted" style="min-width:120px">Left <?=qb_money($bal)?></span>
      <span class="pill pilldue">DUE</span>
    <?php } ?>
  </div>
  <?php } ?>
</div>
  <?php
}
