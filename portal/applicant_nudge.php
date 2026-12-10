<?php
// applicant_nudge.php - reminds applicants who applied but never recorded their video answers.
//
// Run by cPanel cron, once a day. Safe to run more than once a day: every applicant is stamped
// after each nudge and the gates below stop a second message going out the same day.
//
// WHAT IT WILL NOT DO, deliberately:
//   - never more than NUDGE_MAX_TOTAL reminders per applicant, ever (currently 1)
//   - never anyone who has recorded all the answers
//   - never anyone whose link has expired, because the message would be a lie
//   - never anyone we already moved past 'new' or 'video' (interviewed, hired, passed)
//   - never more than NUDGE_MAX_PER_RUN messages in one run, whatever the data says
//   - never anything at all when NUDGE_ENABLED is false
//
// The off switch is the first thing checked, for the same reason the SMS bridge has one: an
// automated messaging system that cannot be stopped is how a business sends a hundred texts it
// never meant to send.

declare(strict_types=1);

const NUDGE_ENABLED       = true;   // <- the off switch. Set false to stop all reminders.
const NUDGE_FIRST_HOURS   = 24;     // first reminder this long after applying
const NUDGE_SECOND_HOURS  = 72;     // second reminder this long after applying
const NUDGE_MAX_TOTAL     = 1;      // ONE reminder, ever. After that, silence is the filter.
const NUDGE_MAX_PER_RUN   = 25;     // hard ceiling per run, a runaway guard
const NUDGE_TEXT_ON_FIRST = true;   // text on reminder 1 only; email on both

$PORTAL = __DIR__;
require_once $PORTAL . '/lib.php';
require_once $PORTAL . '/applicant_lib.php';

$LOG = dirname(dirname($PORTAL)) . '/wallaby-secure/applicant-nudge.log';
if (!is_dir(dirname($LOG))) $LOG = $PORTAL . '/data/applicant-nudge.log';

function nudge_log(string $msg): void {
  global $LOG;
  @file_put_contents($LOG, date('c') . ' ' . $msg . "\n", FILE_APPEND | LOCK_EX);
}

$isCli = PHP_SAPI === 'cli';
// Dry run sends nothing and changes nothing. CLI: --dry. Browser: ?dry=1
$dry   = ($isCli && in_array('--dry', $argv ?? [], true)) || (!$isCli && isset($_GET['dry']));

if (!NUDGE_ENABLED){
  nudge_log('SKIPPED run: NUDGE_ENABLED is false');
  if ($isCli) echo "Reminders are switched off (NUDGE_ENABLED).\n";
  exit(0);
}

// Only the owner may poke this from a browser. Cron runs as CLI and skips the check.
if (!$isCli){
  require_admin();
  if (function_exists('user_can') && !user_can('applicants')){ http_response_code(403); exit('Owner only.'); }
  header('Content-Type: text/plain; charset=UTF-8');
}

$now      = time();
$total    = applicant_question_count();   // IV1: worked out again for each applicant below
$sent     = 0;
$examined = 0;
$report   = [];

foreach (applicants_index() as $row){
  if ($sent >= NUDGE_MAX_PER_RUN) { nudge_log('STOPPED at per-run ceiling ' . NUDGE_MAX_PER_RUN); break; }

  // The index is a flat list of id strings on this server. Older/other builds store row
  // arrays. Accept both, because asking a string for ['id'] silently yields '' and the
  // whole loop skips every applicant without ever erroring.
  $id = is_array($row) ? (string)($row['id'] ?? '') : (string)$row;
  if ($id === '') continue;
  $a = load_applicant($id);
  if (!$a) continue;
  $examined++;
  $total = applicant_question_count($a);   // IV1: each job has its own number of questions
  $minEn = applicant_minutes_text($a, 'en'); $minEs = applicant_minutes_text($a, 'es');

  $why = '';
  $stage = (string)($a['stage'] ?? 'new');
  $done  = applicant_video_count($a);
  $times = (int)($a['reminded'] ?? 0);
  $ageH  = ($now - (int)($a['created'] ?? $now)) / 3600;
  $email = trim((string)($a['contact']['email'] ?? ''));
  $phone = trim((string)($a['contact']['phone'] ?? ''));

  if (!in_array($stage, ['new','video'], true))      $why = 'stage is ' . $stage;
  elseif ($done >= $total)                            $why = 'all answers recorded';
  elseif ($times >= NUDGE_MAX_TOTAL)                  $why = 'already reminded ' . $times . ' times';
  elseif ((int)($a['token_exp'] ?? 0) < $now)         $why = 'link expired';
  elseif ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $why = 'no usable email';
  else {
    $due = $times === 0 ? NUDGE_FIRST_HOURS : NUDGE_SECOND_HOURS;
    if ($ageH < $due) $why = sprintf('too early (%.0fh old, needs %dh)', $ageH, $due);
  }

  if ($why !== ''){ $report[] = "SKIP  $id  $why"; continue; }

  $round = $times + 1;
  if ($dry){ $report[] = "WOULD SEND  $id  reminder $round  ($done/$total recorded)"; $sent++; continue; }

  applicant_ensure_code($a);
  $link  = applicant_short_url($a);
  $name  = trim((string)($a['contact']['name'] ?? ''));
  $parts = preg_split('/\s+/', $name);
  $first = ($parts && $parts[0] !== '') ? $parts[0] : 'there';
  $es    = (($a['lang'] ?? 'en') === 'es');
  $left  = $total - $done;
  $role  = (string)($a['role'] ?? 'the role');

  $subject = $es
    ? ($done > 0 ? "Le faltan $left respuestas, $first" : "Su entrevista en video sigue esperando, $first")
    : ($done > 0 ? "You are $left answers from done, $first" : "Your video interview is still waiting, $first");

  $intro = $es
    ? ($done > 0
      ? "Ya grabó $done de $total. Le faltan $left y quedaría completa su solicitud para $role. Unos minutos desde su telefono, nada mas. Revisamos las solicitudes conforme llegan."
      : "Recibimos su solicitud para $role y todavia no hemos visto su video. Son $total preguntas cortas, $minEs desde su telefono. Sin aplicaciones y sin cita. Puede volver a grabar cualquier respuesta antes de enviarla. Revisamos las solicitudes conforme llegan.")
    : ($done > 0
      ? "You have recorded $done of $total. Another $left and your application is complete. It is a few minutes on your phone, nothing more. We review applications as they come in, so the sooner it is done the better."
      : "We have your application for $role and we have not seen your video yet. It is $total short questions, $minEn from your phone. No app to download and no appointment. You can re-record any answer before you send it. We review applications as they come in, so the sooner it is done the better.");

  $plain = ($es
    ? "Hola $first,\n\n$intro\n\n$link\n"
    : "Hi $first,\n\n$intro\n\n$link\n")
    . "\nWinston Farzan, Wallaby Homes, 629-231-1117\n";

  $ok = false;
  try {
    portal_notify($subject, $plain, [
      'to'      => $email,
      'from'    => 'careers@wallabyhomes.com',
      'replyto' => 'careers@wallabyhomes.com',
      'heading' => 'Wallaby Homes',
      'sub'     => $role,
      'intro'   => $intro,
      'cta'     => [$link, $es ? 'Grabar mis respuestas' : 'Record my answers'],
      'note'    => $es
        ? 'Este es el unico recordatorio que enviamos. Si ya no le interesa, ignore este mensaje.'
        : 'This is the only reminder we send. If you are no longer interested, just ignore it.',
    ]);
    $ok = true;
  } catch (Throwable $e) {
    nudge_log('EMAIL FAILED ' . $id . ' ' . $e->getMessage());
    $report[] = "FAIL  $id  email: " . $e->getMessage();
  }

  $texted = false;
  if ($ok && NUDGE_TEXT_ON_FIRST && $round === 1 && $phone !== ''){
    $quo = dirname(dirname($PORTAL)) . '/wallaby-secure/quo-lib.php';
    if (is_readable($quo)){
      try {
        require_once $quo;
        if (function_exists('quo_send_sms')){
          $body = $es
            ? "Winston de Wallaby Homes. Su entrevista en video sigue pendiente, $minEs desde su telefono: $link  Si ya no le interesa, ignore este mensaje."
            : "Winston at Wallaby Homes. Your video interview is still open, $minEn from your phone: $link  If you are no longer interested, just ignore this.";
          $r = quo_send_sms($phone, $body, 'nudge ' . $id);
          $texted = !empty($r['ok']);
          if (!$texted) nudge_log('SMS not sent ' . $id . ' ' . ($r['error'] ?? ''));
        }
      } catch (Throwable $e) { nudge_log('SMS FAILED ' . $id . ' ' . $e->getMessage()); }
    }
  }

  if ($ok){
    $a['reminded']   = $round;
    $a['reminded_at'] = $now;
    applicant_log($a, 'email',
      'Reminder ' . $round . ' of ' . NUDGE_MAX_TOTAL . ' sent (' . $done . '/' . $total . ' recorded)'
        . ($texted ? ' and texted.' : '.'),
      'system', 'Reminder');
    save_applicant($a);
    $sent++;
    nudge_log('SENT ' . $id . ' reminder ' . $round . ' recorded=' . $done . '/' . $total . ($texted ? ' +sms' : ''));
    $report[] = "SENT  $id  reminder $round  ($done/$total recorded)" . ($texted ? ' + text' : '');
  }
}

$line = ($dry ? 'DRY RUN' : 'RUN') . ": examined $examined, " . ($dry ? 'would send' : 'sent') . " $sent";
nudge_log($line);
if ($isCli || !$isCli){
  echo $line . "\n" . implode("\n", $report) . "\n";
}
