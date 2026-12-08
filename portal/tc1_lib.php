<?php
/* tc1_lib.php (pack TC1, 6 Nov 2026) - two clients on one job.

   Winston, 6 Nov 2026: "Sometimes I need to have two clients instead of one" - a husband and wife, a mother and son,
   a father and daughter-in-law. He picked Option A, side by side: Job details holds Client 1 and Client 2, with one
   shared address. For contracts he picked "own phone each": each person signs from their own phone, with their own
   emailed link and their own 6-digit code.

   The second client lives on the job as three fields next to the first: client2, client2_email, client2_phone.
   Nothing else in the job record changes, and a job with one client works exactly as it did.

   What reads them:
     - Job details: Client 1 and Client 2 side by side, "+ Add a second client", the shared address below.
     - Signing in: Client 2's email opens the client page too ("Email me my link", Logins > People on jobs).
     - Email: everything the portal sends "to the client" goes to each client, greeted by their own first name
       (replies, approval requests, payments, quotes, nudges, updates, the portal link, brochures, reminders).
     - Contracts: both clients are on the signer list by default. When an agreement has signers with two different
       emails, each gets their own "Please sign" email and link, each signer's code goes to their own email (whoever's
       phone they sign on), the one still to sign hears when the other has signed, and everyone gets the signed copy.
     - The client page and Activity name the person who is actually signed in.
     - Bids to trade partners: Client 2's name, email and phone are kept out, like Client 1's.
   Odoo, QuickBooks and the CRM stay matched to Client 1.

   Off switch: define('PORTAL_TC1_OFF', true); in config.php. Everything then works as before, one client, and the
   second client's details stay saved on the job, unused, until it is switched back on. */

if (PHP_SAPI !== 'cli' && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === basename(__FILE__)){ http_response_code(404); exit('Not found.'); }   // a library, never a page

if (!function_exists('tc1_on')) {

if (!defined('TC1_VERSION')) define('TC1_VERSION', 'TC1.0');

function tc1_on(){ return !(defined('PORTAL_TC1_OFF') && PORTAL_TC1_OFF); }
function tc1_e($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function tc1_norm($e){ return strtolower(trim((string)$e)); }
function tc1_valid($e){ $e = trim((string)$e); return $e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) !== false; }
function tc1_first($name){ $w = preg_split('/\s+/', trim((string)$name)); return (string)($w[0] ?? ''); }

/* ------------------------------------------------------------------ who the clients are */
// True when the job has a second client (any of the three fields filled in) and TC1 is on.
function tc1_has2($job){
  if (!tc1_on() || !is_array($job)) return false;
  if (function_exists('mc1_on_job') && mc1_on_job($job)) return count(mc1_people($job)) > 1;   // MC1: two or more clients
  foreach (['client2', 'client2_email', 'client2_phone'] as $k) if (trim((string)($job[$k] ?? '')) !== '') return true;
  return false;
}
// Client 1 always, Client 2 when there is one. 'ok' = an email the portal can use for this person.
function tc1_people($job){
  if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_people($job);   // MC1: every client on the list
  $out = [];
  foreach ([1 => '', 2 => '2'] as $n => $k){
    if ($n === 2 && !tc1_has2($job)) continue;
    $name = trim((string)($job['client' . $k] ?? ''));
    $em = trim((string)($job['client' . $k . '_email'] ?? ''));
    $out[] = ['n' => $n, 'name' => $name, 'email' => $em, 'ok' => tc1_valid($em), 'phone' => trim((string)($job['client' . $k . '_phone'] ?? '')), 'first' => tc1_first($name)];
  }
  // one address twice is one person to email (Job details refuses it; an older record could still hold it)
  if (count($out) === 2 && $out[0]['ok'] && $out[1]['ok'] && tc1_norm($out[0]['email']) === tc1_norm($out[1]['email'])) $out[1]['ok'] = false;
  return $out;
}
function tc1_person($job, $n){ foreach (tc1_people($job) as $p) if ($p['n'] === (int)$n) return $p; return null; }
function tc1_emails($job){ if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_emails($job);   // MC1: the people this email goes to
  $o = []; foreach (tc1_people($job) as $p) if ($p['ok']) $o[] = $p['email']; return $o; }
function tc1_emails_text($job){ return implode(' and ', tc1_emails($job)); }
// "Nathan Fox and Sarah Fox" (or first names only). One client: just their name.
function tc1_names($job, $first = false){ if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_names($job, $first);   // MC1
  $n = []; foreach (tc1_people($job) as $p){ $v = $first ? $p['first'] : $p['name']; if ($v !== '') $n[] = $v; } return implode(' and ', $n); }
function tc1_names_or($job, $fallback){ $s = tc1_has2($job) ? tc1_names($job) : trim((string)($job['client'] ?? '')); return $s !== '' ? $s : $fallback; }
// Client 2's email (normalised) when it is one the portal can use, else ''.
function tc1_email2($job){ $p = tc1_person($job, 2); return ($p && $p['ok']) ? tc1_norm($p['email']) : ''; }
function tc1_is_client2_email($job, $email){ if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_is_client_email($job, $email);   // MC1: any client opens the client page
  $e = tc1_norm($email); return $e !== '' && $e === tc1_email2($job); }
// Both clients can sign in on their own (two usable, different emails).
function tc1_two_signins($job){ if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_two_signins($job);   // MC1: two or more clients who can sign in
  $p = tc1_people($job); return count($p) === 2 && $p[0]['ok'] && $p[1]['ok']; }

// The client who is signed in right now (matched by their email), or null. Only on a job with two clients, so a job
// with one client reads exactly as it did.
function tc1_viewer($job){
  if (!tc1_has2($job) || !function_exists('current_user')) return null;
  $u = current_user(); if (!$u || !empty($u['passcode'])) return null;
  $e = tc1_norm($u['email'] ?? ''); if ($e === '') return null;
  foreach (tc1_people($job) as $p) if ($p['ok'] && tc1_norm($p['email']) === $e) return $p;
  return null;
}
function tc1_viewer_name($job, $fallback){ $v = tc1_viewer($job); return ($v && $v['name'] !== '') ? $v['name'] : $fallback; }

/* ------------------------------------------------------------------ greetings */
// "Hi Nathan," written for Client 1, as "Hi Sarah," for Client 2. Only a greeting at a word boundary is changed,
// never a name anywhere else, and never "Hi Nathan and Sarah" (already for both).
function tc1_swap_hi($s, $from, $to){
  if (!is_string($s) || $from === '' || $to === '' || $from === $to) return $s;
  return preg_replace_callback('/\b(Hi|Hello|Dear|Hey|Thanks|Thank you)(\s+|&nbsp;)' . preg_quote($from, '/') . '(?!\s+and\b)(?=$|[\s,.!:;<&\-])/u',
    fn($m) => $m[1] . $m[2] . $to, $s) ?? $s;
}
function tc1_swap_any($v, $from, $to){
  if (is_string($v)) return tc1_swap_hi($v, $from, $to);
  if (is_array($v)) foreach ($v as $k => $x) $v[$k] = tc1_swap_any($x, $from, $to);
  return $v;
}
// Calls $send($person, $fix) for each client with a usable email; $fix(string) turns Client 1's greeting into this
// person's. Returns how many sends said yes.
function tc1_each($job, callable $send){
  if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_each($job, $send);   // MC1: the people ticked, or the ones who get messages
  $f1 = tc1_first($job['client'] ?? ''); $n = 0;
  foreach (tc1_people($job) as $p){
    if (!$p['ok']) continue;
    $fix = $p['n'] === 2 ? (fn($v) => tc1_swap_any($v, $f1, $p['first'])) : (fn($v) => $v);
    if ($send($p, $fix)) $n++;
  }
  return $n;
}

/* ------------------------------------------------------------------ lib.php: portal_notify_client */
// null = one client, the original path runs. Otherwise each client with an email gets their own copy.
function tc1_notify_client($job, $subject, $plainText, $o){
  if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_notify_client($job, $subject, $plainText, $o);   // MC1
  if (!tc1_has2($job)) return null;
  if (!tc1_emails($job)) return false;
  tc1_each($job, function($p, $fix) use ($subject, $plainText, $o){
    $o2 = $fix($o); $o2['to'] = $p['email'];
    portal_notify($fix($subject), $fix($plainText), $o2);
    return true;
  });
  return true;
}

/* ------------------------------------------------------------------ Job details: the form and the save */
function tc1_details_html($job){
  if (!tc1_on()) return '';
  if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_details_html($job);   // MC1: one list, one row open (Option B)
  $c1 = ['name' => (string)($job['client'] ?? ''), 'email' => (string)($job['client_email'] ?? ''), 'phone' => (string)($job['client_phone'] ?? '')];
  $c2 = ['name' => (string)($job['client2'] ?? ''), 'email' => (string)($job['client2_email'] ?? ''), 'phone' => (string)($job['client2_phone'] ?? '')];
  $open = tc1_has2($job);
  $col = function($n, $c, $k) {
    return '<div class="tc1-h"><span>Client ' . $n . '</span>' . ($n === 2 ? '<button type="button" class="tc1-rm" data-tc1-rm>Remove Client 2</button>' : '') . '</div>'
      . '<label for="tc1-n' . $n . '">Name</label><input type="text" id="tc1-n' . $n . '" name="client' . $k . '" value="' . tc1_e($c['name']) . '" autocomplete="off" placeholder="Full name">'
      . '<label for="tc1-e' . $n . '">Email</label><input type="text" id="tc1-e' . $n . '" name="client' . $k . '_email" value="' . tc1_e($c['email']) . '" inputmode="email" autocomplete="off" placeholder="name@example.com">'
      . '<label for="tc1-p' . $n . '">Phone</label><input type="text" id="tc1-p' . $n . '" name="client' . $k . '_phone" value="' . tc1_e($c['phone']) . '" inputmode="tel" autocomplete="off" placeholder="(615) 555-0100">';
  };
  $h = '<style>'
     . '.tc1-pair{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:14px;margin:4px 0 10px}'
     . '.tc1-col{background:#fff;border:1px solid #ecdcbf;border-radius:12px;padding:12px 14px 14px}'
     . '.tc1-col label{margin-top:10px}.tc1-col input{width:100%;box-sizing:border-box}'
     . '.tc1-h{display:flex;align-items:center;justify-content:space-between;gap:8px;min-height:44px;font:500 12px/1.2 Jost,system-ui,sans-serif;letter-spacing:.1em;text-transform:uppercase;color:#7a5a25}'
     . '.tc1-rm{font:500 14px/1 Jost,system-ui,sans-serif;letter-spacing:0;text-transform:none;background:none;border:0;color:#6b6f64;text-decoration:underline;cursor:pointer;min-height:44px;padding:0 4px}'
     . '.tc1-add{width:100%;height:100%;min-height:160px;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:6px;background:#fbf9f4;border:1.5px dashed #c9b48c;border-radius:12px;color:#2c6437;font:500 16px/1.3 Jost,system-ui,sans-serif;cursor:pointer;padding:14px}'
     . '.tc1-add small{color:#6b6f64;font-size:14px;font-weight:400}.tc1-add:hover{background:#f6f2ea}'
     . '.tc1-note{color:#6b6f64;font-size:14px;margin:8px 0 0}'
     . '@media (max-width:760px){.tc1-pair{grid-template-columns:minmax(0,1fr)}.tc1-add{min-height:64px}}'
     . '</style>';
  $h .= '<div class="tc1-pair" data-tc1-pair>';
  $h .= '<div class="tc1-col">' . $col(1, $c1, '') . '</div>';
  $h .= '<div class="tc1-col2" data-tc1-c2>';
  $h .= '<button type="button" class="tc1-add" data-tc1-add' . ($open ? ' hidden' : '') . '><span>+ Add a second client</span><small>A husband and wife, a parent and son. Both sign in, both get your emails, both sign.</small></button>';
  $h .= '<div class="tc1-col" data-tc1-f2' . ($open ? '' : ' hidden') . '>' . $col(2, $c2, '2') . '</div>';
  $h .= '</div></div>';
  $h .= '<div><label for="tc1-addr">Address' . ($open ? ' (both clients)' : '') . '</label><input type="text" id="tc1-addr" name="client_address" value="' . tc1_e($job['client_address'] ?? '') . '" placeholder="Street, city, state, zip" style="width:100%;box-sizing:border-box"></div>';
  $h .= '<p class="tc1-note" data-tc1-note>' . ($open
        ? 'Both clients get an email when you reply, request approval, or record a payment. Each signs in with their own email, and each signs contracts on their own phone.'
        : 'Client 1 gets an email when you reply, request approval, or record a payment.') . '</p>';
  $h .= '<script>(function(){var w=document.currentScript.parentNode;var add=w.querySelector("[data-tc1-add]"),f2=w.querySelector("[data-tc1-f2]"),rm=w.querySelector("[data-tc1-rm]"),note=w.querySelector("[data-tc1-note]");if(!add||!f2)return;'
     . 'add.addEventListener("click",function(){add.hidden=true;f2.hidden=false;var i=f2.querySelector("input");if(i)i.focus();});'
     . 'if(rm)rm.addEventListener("click",function(){[].forEach.call(f2.querySelectorAll("input"),function(i){i.value="";});f2.hidden=true;add.hidden=false;if(note)note.textContent="Client 2 comes off when you press Save details.";});'
     . '})();</script>';
  return $h;
}

// Why an email cannot be Client 2's, or '' when it can.
function tc1_email2_problem($job, $em){
  if (!tc1_valid($em)) return 'it did not look right';
  if (tc1_norm($em) === tc1_norm($job['client_email'] ?? '')) return 'it is the same as Client 1\'s. Each person needs their own email to sign in and to sign';
  if (function_exists('user_by_email') && ($ou = user_by_email($em)) && in_array((string)($ou['role'] ?? ''), defined('PORTAL_ADMIN_ROLES') ? PORTAL_ADMIN_ROLES : ['owner', 'staff', 'sales'], true)) return 'it is an office login. A client needs their own email to sign in and to sign';
  return '';
}
// Saves Client 2 from the Job details form, with the same checks as Client 1. Returns a note for the saved message.
function tc1_save_post(&$job, $post){
  if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_save_post($job, $post);   // MC1
  if (!tc1_on() || (!isset($post['client2']) && !isset($post['client2_email']) && !isset($post['client2_phone']))) return '';
  $had = tc1_has2($job);
  $name = trim(mb_substr((string)($post['client2'] ?? ''), 0, 120));
  $em = trim((string)($post['client2_email'] ?? ''));
  $ph = trim(mb_substr((string)($post['client2_phone'] ?? ''), 0, 40));
  $note = '';
  $prev = trim((string)($job['client2_email'] ?? ''));
  if ($em !== '' && ($why = tc1_email2_problem($job, $em)) !== ''){
    $note = ' (Client 2\'s new email was not saved: ' . $why . '.' . ($prev !== '' && tc1_email2_problem($job, $prev) === '' ? ' The one already saved is kept.' : '') . ')';
    $em = ($prev !== '' && tc1_email2_problem($job, $prev) === '') ? $prev : '';   // review 2, minor 3: never wipe the saved one
  }
  if ($em !== ''){
    $also = [];
    foreach ((array)($job['team'] ?? []) as $tm) if (tc1_norm($tm['email'] ?? '') === tc1_norm($em)) $also[] = 'on the Team tab (' . (trim((string)($tm['name'] ?? '')) ?: 'a team card') . ')';
    if (tc1_norm($job['permit_email'] ?? '') === tc1_norm($em)) $also[] = 'the inspector\'s';
    if ($also) $note .= ' (Note: Client 2\'s email is also ' . implode(' and ', $also) . '. Whoever uses it now sees the client page and can sign as Client 2.)';
  }
  if ($name === '' && $em === '' && $ph === ''){
    unset($job['client2'], $job['client2_email'], $job['client2_phone']);
    if ($had && function_exists('log_activity')) log_activity($job, 'note', 'Took the second client off this job', '');
    return $note;
  }
  $job['client2'] = $name; $job['client2_email'] = $em; $job['client2_phone'] = $ph;
  if (!$had && function_exists('log_activity')) log_activity($job, 'note', 'Added a second client: ' . ($name !== '' ? $name : $em), '');
  return $note;
}

/* ------------------------------------------------------------------ admin.php: Updates, Share, the portal invite */
// The Updates screen: a tick box for Client 2, under Client 1's.
function tc1_group_row($job){
  if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_group_row($job);   // MC1: a row for each client
  if (!tc1_has2($job)) return '';
  $p = tc1_person($job, 2); $has = $p['ok'];
  return '<label class="snk ' . ($has ? '' : 'noemail') . '"><input type="checkbox" name="to_client2" value="1" ' . ($has ? 'checked' : 'disabled') . '>'
       . '<span class="snki"><svg viewBox="0 0 24 24"><path d="M3 11l9-7 9 7"/><path d="M5 10v10h14V10"/><path d="M10 20v-6h4v6"/></svg></span>'
       . '<span><b style="color:var(--forest)">' . tc1_e($p['name'] !== '' ? $p['name'] : 'Client 2') . '</b> <span style="color:#7a5a25;font-weight:600;font-size:13px">&middot; Owner</span>' . ($has ? ' <span class="muted">&middot; ' . tc1_e($p['email']) . '</span>' : '') . '</span>'
       . ($has ? '' : '<span class="no">no email - add under Job details</span>') . '</label>'
       . ($has ? '<div class="muted" style="font-size:14px;margin:-2px 0 8px 46px">Client 2 gets the same words. ' . (($f1 = tc1_first($job['client'] ?? '')) !== '' ? 'Only "Hi ' . tc1_e($f1) . '," changes to their own first name.' : 'Only a greeting with Client 1\'s first name changes to theirs.') . '</div>' : '');
}
// The Updates screen's send, for Client 2 (the same email Client 1 gets, with Client 2's own greeting).
function tc1_group_send2($job, $post, $subject, $message, $mkPlain, $bd, &$sent, &$names, &$skipped){
  if (function_exists('mc1_on_job') && mc1_on_job($job)){ mc1_group_send($job, $post, $subject, $message, $mkPlain, $bd, $sent, $names, $skipped); return; }   // MC1
  if (!tc1_has2($job) || empty($post['to_client2'])) return;
  $p = tc1_person($job, 2);
  $label = ($p['name'] !== '' ? $p['name'] : 'Client 2') . ' (owner)';
  if (!$p['ok']){ $skipped[] = ($p['name'] !== '' ? $p['name'] : 'Client 2') . ' (no email)'; return; }
  $url = short_url($job['links']['client'] ?? '');
  $f1 = tc1_first($job['client'] ?? '');
  portal_notify(tc1_swap_hi($subject, $f1, $p['first']), tc1_swap_hi($mkPlain($url, true), $f1, $p['first']), [
    'to' => $p['email'], 'heading' => $bd['name'], 'sub' => 'Project update - ' . $job['name'],
    'intro' => tc1_swap_hi($message, $f1, $p['first']), 'cta' => [$url, 'Open your project portal'],
    'note' => 'Everything for your project lives in the portal - documents, updates and messages. This is your private link; it opens straight to your page.',
    'replyto' => 'info@wallabyhomes.com',
  ]);
  $sent++; $names[] = $label;
}
// The Share screen: who = client2.
function tc1_share_who($job, $lnks, $who = 'client2'){
  if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_share_who($job, $lnks, $who === 'client2' ? (string)(mc1_people($job)[1]['id'] ?? '') : $who);   // MC1: any client
  if ($who !== 'client2') return null;   // MC1: a client id from an MC1 screen never means Client 2 on a TC1 job
  if (!tc1_has2($job)) return null;
  $p = tc1_person($job, 2);
  return [$p['ok'] ? $p['email'] : '', $p['name'], (string)($lnks['client'] ?? ''), 'Open your project page',
          'Your quote, your drawings and every document for the job live on that page. The first time, type your email on it and we email you a link that signs you in.'];
}
function tc1_share_button($job, $csrf){
  if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_share_button($job, $csrf);   // MC1: one button per client
  if (!tc1_has2($job)) return '';
  $p = tc1_person($job, 2);
  if (!$p['ok']) return '<span class="muted">add Client 2\'s email under Job details to send this to them too</span>';
  return '<form method="post" style="display:inline;margin:0" onsubmit="return confirm(\'Email this link to ' . tc1_e(addslashes($p['email'])) . ' now?\');">'
       . '<input type="hidden" name="act" value="share_send"><input type="hidden" name="csrf" value="' . tc1_e($csrf) . '">'
       . '<input type="hidden" name="job" value="' . tc1_e($job['slug']) . '"><input type="hidden" name="who" value="client2">'
       . '<button class="small" type="submit">Email this to ' . tc1_e($p['name'] !== '' ? $p['name'] : 'Client 2') . '</button></form>';
}
// The portal invite (Send tab), for Client 2: the same email, their own greeting and their own set-a-password link.
// Returns Client 2's name when it went, else ''.
function tc1_invite_also($job, $subject, $msg, $url, $bd, $attach, $an){
  if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_invite_also($job, $subject, $msg, $url, $bd, $attach, $an);   // MC1
  if (!tc1_has2($job)) return '';
  $p = tc1_person($job, 2); if (!$p['ok']) return '';
  $f1 = tc1_first($job['client'] ?? '');
  $html = tc1_swap_hi($msg, $f1, $p['first']);
  $plain = trim(preg_replace('/\n{3,}/', "\n\n", strip_tags(preg_replace('/<(br|\/p|\/div|\/li)\s*\/?\s*>/i', "\n", $html))));
  $setUrl = $url;
  if (function_exists('user_ensure_job_person') && function_exists('user_issue_reset_token')){
    $ju = user_ensure_job_person($p['email'], $p['name'] !== '' ? $p['name'] : 'Client', 'client');
    if ($ju){ $tok = user_issue_reset_token($ju); $setUrl = rtrim(PORTAL_BASE_URL, '/') . '/account.php?reset=' . urlencode($tok); }
  }
  $plain .= "\n\nSet your password (one-time link, a few hours): " . $setUrl . "\nThen open your project page: " . $url;
  $ok = portal_send_attach($p['email'], tc1_swap_hi($subject, $f1, $p['first']), $html, $plain, [
    'brand' => $bd['name'], 'sub' => 'Your project page - ' . $job['name'],
    'cta' => [$setUrl, 'Set your password'],
    'note' => 'This link sets your password once and expires in a few hours. Call the office if you need it resent.',
    'replyto' => 'info@wallabyhomes.com', 'attach' => $attach, 'attach_name' => $an, 'sig' => true,
  ]);
  if (!$ok) return '';
  return $p['name'] !== '' ? $p['name'] : $p['email'];   // admin.php writes it on Activity and in Sent (review 1, S2)
}

/* ------------------------------------------------------------------ signing in */
// signin_lib.php si_people(): Client 2 joins the people a link can be emailed to, right after Client 1.
function tc1_si_people($job, $out){
  if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_si_people($job, $out);   // MC1: every client can be sent a sign-in link
  if (!tc1_has2($job)) return $out;
  $p = tc1_person($job, 2);
  if (!$p['ok']) return $out;
  $row = ['kind' => 'client', 'role' => 'client', 'name' => $p['name'] !== '' ? $p['name'] : 'Client 2', 'email' => tc1_norm($p['email']), 'member' => 'c2'];
  $at = 0; foreach ($out as $i => $r) if (($r['kind'] ?? '') === 'client') $at = $i + 1;
  array_splice($out, $at, 0, [$row]);
  return $out;
}
// A client link opened with nobody signed in emails its sign-in link by itself, to the one person it is for. With two
// clients the shared client link is for either, so it emails nobody and the screen asks for the email instead; a
// link marked for one of them (&me=c1 or &me=c2, as the signing emails carry) still emails that person.
function tc1_auto_skip($job, $kind, $member){
  return $kind === 'client' && ($member === '' || $member === null) && tc1_two_signins($job);
}

/* ------------------------------------------------------------------ contracts: who signs, and where their code goes */
// The default signer list for a new contract: Client 2 under Client 1 (the legal names are still typed by Winston).
function tc1_signers_default($job, $s){
  if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_signers_default($job);   // MC1: every Owner on deed, legal names filled in
  if (!tc1_has2($job)) return $s;
  $p = tc1_person($job, 2);
  if ($p['name'] === '' && !$p['ok']) return $s;
  $s[] = ['name' => '', 'email' => $p['ok'] ? $p['email'] : '', 'hint' => $p['name']];
  return $s;
}
// The agreement item for (contract id, version), as sign_room.php finds it. Without cx_sign.php: [] .
function tc1_item($job, $cid, $ver){
  if ((string)$cid === '') return [];
  $hit = [];
  foreach (($job['sections'] ?? []) as $sec){
    if (function_exists('sec_is_internal') && sec_is_internal($sec)) continue;
    foreach (($sec['items'] ?? []) as $it) if ((string)($it['contract'] ?? '') === (string)$cid && (int)($it['cver'] ?? 0) === (int)$ver && !empty($it['sig_req'])) $hit = $it;
  }
  return $hit;
}
// The job's clients' current emails (normalised), but only on a job where both clients can sign in. Otherwise [].
function tc1_client_set($job){
  if (!tc1_two_signins($job)) return [];
  $o = []; foreach (tc1_people($job) as $p) if ($p['ok']) $o[tc1_norm($p['email'])] = true;
  return $o;
}
// The distinct emails on an agreement's signer list that are one of the job's clients' current emails.
// (Review 1, B2: a signer email that is not a client of the job, a typo, or an old address, never counts.)
function tc1_signer_emails($job, $it){
  $cs = tc1_client_set($job); $o = [];
  if (!$cs) return $o;
  foreach ((array)($it['signers'] ?? []) as $s){ $e = trim((string)($s['email'] ?? '')); if (tc1_valid($e) && isset($cs[tc1_norm($e)])) $o[tc1_norm($e)] = $e; }
  return $o;
}
// "Own phone each": a job with two clients who can both sign in, and an agreement whose signers include both of them
// at their current emails. Anything else (every one-client job included) signs exactly as before.
function tc1_own_phone($job, $it){ return tc1_on() && is_array($it) && count(tc1_signer_emails($job, $it)) >= ((function_exists('mc1_on_job') && mc1_on_job($job)) ? 1 : 2); }   // MC1: a client's line always takes its code at that client's own email
// The email a signer's code goes to: in own-phone mode, a signer who is one of the clients gets it at their own
// email. '' = the signed-in person's own email, as before (a third signer, a signer with no email or another email).
function tc1_signer_email($job, $it, $idx){
  if (!tc1_own_phone($job, $it)) return '';
  $e = tc1_norm($it['signers'][(int)$idx]['email'] ?? '');
  return ($e !== '' && isset(tc1_client_set($job)[$e])) ? $e : '';
}
// A person on the job (client, team, inspector), never an office login (owner, staff, sales) or the owner passcode:
// their code goes to the signer's own email. Office logins keep their own email, as before.
function tc1_is_client_login($u){ return $u && empty($u['passcode']) && !in_array((string)($u['role'] ?? ''), defined('PORTAL_ADMIN_ROLES') ? PORTAL_ADMIN_ROLES : ['owner', 'staff', 'sales'], true); }
// The agreement item a signature post is for, found exactly as job.php's client_approve finds it: the section id
// (sec) and the file. (Review 1, B1: never the posted contract id, which job.php does not use.) [] when none.
function tc1_post_str($post, $k){ $v = $post[$k] ?? ''; return is_string($v) ? $v : ''; }
function tc1_item_by_post($job, $post){
  $sec = tc1_post_str($post, 'sec'); $file = tc1_post_str($post, 'file');
  if ($sec === '' || $file === '') return [];
  foreach (($job['sections'] ?? []) as $s){
    if ((string)($s['id'] ?? '') !== $sec) continue;
    if (function_exists('sec_is_internal') && sec_is_internal($s)) continue;
    foreach (($s['items'] ?? []) as $it){
      // the first item job.php would sign: this file, waiting for a signature (review 2, minor 1: job.php's own rule)
      $multi = !empty($it['signers']) && is_array($it['signers']);
      $remaining = $multi ? count($it['signers']) - count($it['approvals'] ?? []) : 0;
      if ((string)($it['file'] ?? '') === $file && !empty($it['sig_req']) && (empty($it['approval']) || ($multi && $remaining > 0))) return $it;
    }
  }
  return [];
}
// signin.php act=code: the code goes to the person signing (the "Signing as" choice), not to whoever is signed in.
// Whatever this sends, job.php checks the code against the item it really signs (tc1_sign_check_pre).
function tc1_code_send($job, $u, $post){
  $to = '';
  if (tc1_on() && tc1_is_client_login($u) && isset($post['signer'])){
    $it = tc1_item_by_post($job, $post) ?: tc1_item($job, tc1_post_str($post, 'cx_c'), (int)tc1_post_str($post, 'cx_v'));
    if ($it) $to = tc1_signer_email($job, $it, (int)$post['signer']);   // read as job.php reads it
    // codes asked on someone else's login for this inbox: at most 5 in 10 minutes per job (review 1, minor 3). A person
    // asking for their own code never counts here and never meets it (review 2: the other client cannot lock them out).
    if ($to !== '' && $to !== tc1_norm($u['email'] ?? '') && function_exists('si_hit') && !si_hit('tc1code|' . $to . '|' . (string)($job['slug'] ?? ''), 5, 600))
      return ['ok' => false, 'to' => function_exists('si_mask') ? si_mask($to) : '', 'err' => 'Five codes have already been sent to ' . (function_exists('si_mask') ? si_mask($to) : 'that email') . ' from this login in the last 10 minutes. Wait a few minutes, or sign on that person\'s own phone.'];
    // this login's own limit (signin_lib: 5 in 10 minutes), said in words that fit when the codes went to someone else (review 3)
    if (function_exists('si_code_file')){
      $cf = si_code_file($u, $job); $cd = is_file($cf) ? (json_decode((string)file_get_contents($cf), true) ?: []) : [];
      if (count(array_filter((array)($cd['sent'] ?? []), fn($t) => (int)$t > time() - 600)) >= 5)
        return ['ok' => false, 'to' => '', 'err' => 'Five codes have been asked for on this login in the last 10 minutes. Wait a few minutes, then try again.'];
    }
  }
  return si_code_send($job, $u, $to);
}
// job.php client_approve, before the code is checked: a code that went to one signer cannot sign for another.
function tc1_sign_check_pre($job, $post){
  if (!tc1_on() || !function_exists('current_user') || !function_exists('si_code_file')) return '';
  $u = current_user(); if (!tc1_is_client_login($u)) return '';
  $it = tc1_item_by_post($job, $post);
  if (!$it) return '';   // job.php finds nothing to sign either
  $idx = (int)($post['signer'] ?? -1);   // exactly as job.php reads it (review 3: any other reading can point at a different line)
  $want = tc1_signer_email($job, $it, $idx);
  if ($want === '') return '';
  $f = si_code_file($u, $job);
  $d = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
  $sent = tc1_norm($d['email'] ?? '');
  if ($sent === '' || $sent === $want) return '';
  $who = trim((string)($it['signers'][$idx]['name'] ?? '')) ?: 'this signer';
  $mask = function_exists('si_mask') ? si_mask($want) : $want;
  return 'That code went to ' . (function_exists('si_mask') ? si_mask($sent) : $sent) . '. ' . $who . ' needs their own code: press "Email me a code" and it goes to ' . $mask . '.';
}
// sign_room.php: who "Signing as" starts on. In own-phone mode, the signer whose email is the signed-in person's.
function tc1_room_first($job, $it, $left, $first){
  if (!tc1_own_phone($job, $it) || !function_exists('current_user')) return $first;
  $u = current_user(); $e = tc1_norm($u['email'] ?? ''); if ($e === '') return $first;
  foreach ($left as $s) if (tc1_norm($it['signers'][$s['idx']]['email'] ?? '') === $e) return $s;
  return $first;
}
function tc1_code_hint($job, $it){
  if (!tc1_own_phone($job, $it)) return '';
  $own = []; $other = false;
  foreach (cx4_signers($it, $job) as $s){ if (!empty($s['ap'])) continue; if (tc1_signer_email($job, $it, $s['idx']) !== '') $own[] = cx4_first($s['name']); else $other = true; }
  if (!$own) return '';
  return (count($own) > 1 ? 'Each of ' . cx4_names_and($own) . ' gets their own 6-digit code at their own email' : $own[0] . ' gets their own 6-digit code at their own email') . ($other ? '; anyone else gets it at the email of the person signed in' : '') . '. Type it here, then sign. It is recorded on the signature page.';
}
// sign_room.php: marks the "Signing as" choices whose code goes to their own email.
function tc1_option_attr($job, $it, $idx){ return tc1_signer_email($job, $it, $idx) !== '' ? ' data-tc1-own="1"' : ''; }
// The receipt after one signer, when the next one has their own email.
function tc1_receipt_note($job, $it, $next){
  if (!$next || tc1_signer_email($job, $it, $next['idx']) === '') return '';
  $f = tc1_first($next['name']) ?: 'They';
  return 'Not together right now? ' . $f . ' can sign later on any phone or computer, from the email we sent. ' . $f . '\'s code goes to ' . $f . '\'s own email.';
}

/* ------------------------------------------------------------------ contracts: the emails */
// The signers grouped by the inbox their email goes to. A signer with no email on the list goes to Client 1's email.
function tc1_signer_groups($job, $it){
  if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_signer_groups($job, $it);   // MC1
  if (!function_exists('cx4_signers')) return [];
  $c1 = trim((string)($job['client_email'] ?? ''));
  $c2 = tc1_email2($job);
  $g = [];
  foreach (cx4_signers($it, $job) as $s){
    $em = tc1_signer_email($job, $it, $s['idx']);   // a client's own current email, or '' (review 1, B2)
    if ($em === '') $em = $c1;
    if (!tc1_valid($em)) continue;
    $k = tc1_norm($em);
    if (!isset($g[$k])) $g[$k] = ['email' => $em, 'names' => [], 'idxs' => [], 'left' => [], 'me' => ($c2 !== '' && $k === $c2) ? 'c2' : 'c1'];
    $g[$k]['names'][] = $s['name']; $g[$k]['idxs'][] = (int)$s['idx'];
    if (empty($s['ap'])) $g[$k]['left'][] = $s;
  }
  return $g;
}
function tc1_room_url_for($job, $it, $grp){
  $x = ['me' => $grp['me']];
  if (!empty($grp['left'])) $x['as'] = (int)$grp['left'][0]['idx'];
  return cx4_room_url($job, (string)$it['contract'], (int)($it['cver'] ?? 0), $x);
}
// cx4_release_notify(): null = one inbox, the original email runs (one email, one after the other on one device).
// Otherwise each inbox gets its own "Please sign", with its own link. Returns true when at least one went.
function tc1_release_notify($job, $cid, $ver, $days){
  if (!tc1_on() || !function_exists('cx4_find_item')) return null;
  if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_release_notify($job, $cid, $ver, $days);   // MC1: each signer inbox, one or many
  $hit = cx4_find_item($job, $cid, $ver); if (!$hit) return null;
  $it = $job['sections'][$hit[0]]['items'][$hit[1]];
  if (!tc1_own_phone($job, $it)) return null;
  $groups = tc1_signer_groups($job, $it);
  if (count($groups) < 2) return null;
  $b = function_exists('job_brand') ? job_brand($job) : ['name' => 'Wallaby'];
  $title = cx4_title($it);
  $signers = cx4_signers($it, $job);
  $all = cx4_names_and(array_map(fn($s) => $s['name'], $signers));
  $until = date('M j', strtotime('+' . max(1, (int)$days) . ' days'));
  $nTicks = function_exists('cx_ack_items') ? count(cx_ack_items($cid)) : 0;
  $any = false;
  foreach ($groups as $grp){
    $hi = cx4_names_and(array_map('cx4_first', $grp['names'])) ?: 'there';
    $url = tc1_room_url_for($job, $it, $grp);
    $parts = [cx4_email_p('Hi ' . cx4_h($hi) . '. Your ' . cx4_h($title) . ' is ready on your project page. Please sign it by <b>' . cx4_h($until) . '</b>. It takes about 10 minutes.'), cx4_email_steps($nTicks),
              cx4_email_p('<span style="color:#6b6f64">Everyone on the agreement signs: ' . cx4_h($all) . '. You each sign on your own phone or computer, whenever suits you. When you sign, a 6-digit code comes to your own email.</span>'),
              cx4_email_chips($signers)];
    $html = cx4_email_html($b['name'] ?? 'Wallaby', 'Please sign your ' . $title, $parts, [$url, 'Read and sign']);
    $text = "Hi $hi.\n\nYour $title is ready on your project page. Please sign it by $until. It takes about 10 minutes: read it, " . ($nTicks ? "tick $nTicks boxes, " : '') . "then sign.\n"
          . "\nEveryone on the agreement signs: $all. You each sign on your own phone or computer, whenever suits you. When you sign, a 6-digit code comes to your own email.\n"
          . "\nRead and sign: $url\n\nQuestions? Call the office at " . CX4_OFFICE_TEL . '.';
    if (cx4_mail($grp['email'], 'Please sign your ' . $title, $html, $text, $b['name'] ?? 'Wallaby')) $any = true;
  }
  return $any;
}
// cx4_after_sign(), when more signers are still to come: each of them with their own inbox hears that one has signed.
function tc1_your_turn($job, $it){
  if (!tc1_own_phone($job, $it)) return;
  $aps = (array)($it['approvals'] ?? []); if (!$aps) return;
  $last = end($aps);
  $justIdx = (int)($last['signer_idx'] ?? -1);
  $justName = trim((string)($last['signer'] ?? '')) ?: trim((string)($last['name'] ?? ''));
  $groups = tc1_signer_groups($job, $it);
  if (count($groups) < 2) return;
  // the inbox of the person who just signed (their login's email), else the inbox of the line they signed (review 2, minor 4)
  $justKey = tc1_norm($last['email'] ?? '');
  if (!isset($groups[$justKey])){ $justKey = ''; foreach ($groups as $k => $grp) if (in_array($justIdx, $grp['idxs'], true)) $justKey = $k; }
  $b = function_exists('job_brand') ? job_brand($job) : ['name' => 'Wallaby'];
  $title = cx4_title($it);
  $signers = cx4_signers($it, $job);
  foreach ($groups as $k => $grp){
    if ($k === $justKey || empty($grp['left'])) continue;
    $hi = cx4_names_and(array_map(fn($s) => cx4_first($s['name']), $grp['left'])) ?: 'there';
    $url = tc1_room_url_for($job, $it, $grp);
    $who = cx4_first($justName) ?: 'One owner';
    $parts = [cx4_email_p('Hi ' . cx4_h($hi) . '. ' . cx4_h($who) . ' has signed your ' . cx4_h($title) . '. Your signature is the one still to come.'), cx4_email_chips($signers),
              cx4_email_p('<span style="color:#6b6f64">Sign on your own phone or computer. A 6-digit code comes to your own email when you sign.' . (!empty($it['open_until']) ? ' It is open for signature until ' . cx4_h(date('M j', strtotime((string)$it['open_until']))) . '.' : '') . '</span>')];
    $html = cx4_email_html($b['name'] ?? 'Wallaby', $who . ' has signed. Your turn.', $parts, [$url, 'Read and sign']);
    $text = "Hi $hi.\n\n$who has signed your $title. Your signature is the one still to come.\n\nSign on your own phone or computer. A 6-digit code comes to your own email when you sign."
          . (!empty($it['open_until']) ? ' It is open for signature until ' . date('M j', strtotime((string)$it['open_until'])) . '.' : '')
          . "\n\nRead and sign: $url\n\nQuestions? Call the office at " . CX4_OFFICE_TEL . '.';
    cx4_mail($grp['email'], $who . ' has signed: ' . $title, $html, $text, $b['name'] ?? 'Wallaby');
  }
}
// cx4_after_sign(), fully signed: the signed copy goes to every client and every signer with an email (once each).
function tc1_signed_to($job, $it, $to1){
  if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_signed_to($job, $it, $to1);   // MC1
  $o = [];
  $add = function($e) use (&$o){ $e = trim((string)$e); if (tc1_valid($e) && !isset($o[tc1_norm($e)])) $o[tc1_norm($e)] = $e; };
  $add($to1);
  if (tc1_has2($job)) foreach (tc1_emails($job) as $e) $add($e);
  return array_values($o);
}

/* ------------------------------------------------------------------ reminders and brochures */
// nx_lib.php: the reminder email, to each client, by their own first name. Returns true when one went.
function tc1_nx_mail($job, $subject, $html, $plain, $brand){
  if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_nx_mail($job, $subject, $html, $plain, $brand);   // MC1
  if (!tc1_has2($job)) return nx_mail(trim((string)$job['client_email']), $subject, $html, $plain, $brand);
  return tc1_each($job, fn($p, $fix) => nx_mail($p['email'], $fix($subject), $fix($html), $fix($plain), $brand)) > 0;
}
// library_send.php: the brochure email to the job's client, again for Client 2 with their own name in it.
// Returns Client 2's name when it went, else ''.
function tc1_library_also($job, $raw, $ctx, $attach, $opts, $isTest){
  if (!$isTest && function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_library_also($job, $raw, $ctx, $attach, $opts);   // MC1
  if ($isTest || !tc1_has2($job) || !function_exists('lib_mail') || !function_exists('lib_tokens')) return '';
  $p = tc1_person($job, 2); if (!$p['ok']) return '';
  $ctx2 = $ctx; $ctx2['client_name'] = $p['name']; unset($ctx2['first_name']);
  $subject = lib_tokens($raw[0], $ctx2);
  $html = lib_tokens(invite_clean_html($raw[1]), $ctx2);
  if ($subject === '' || trim(strip_tags($html)) === '') return '';
  $plain = trim(preg_replace('/\n{3,}/', "\n\n", strip_tags(preg_replace('/<(br|\/p|\/div|\/li)\s*\/?\s*>/i', "\n", $html))));
  if (!empty($raw[2])) $plain .= "\n\nAttached: " . $raw[2];
  if (!empty($opts['cta'][0])) $plain .= "\n\nYour project page: " . $opts['cta'][0];
  return lib_mail($p['email'], $subject, $html, $plain, $attach, $opts) ? ($p['name'] !== '' ? $p['name'] : $p['email']) : '';
}

/* ------------------------------------------------------------------ the office screens */
// The job's side-menu client card (job_shell.js) and the Jobs list (jobs_shell.js): Client 2's name, phone, email.
function tc1_shell_cfg($job){
  if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_shell_cfg($job);   // MC1: every client on the side menu card
  if (!tc1_has2($job)) return [];
  $p = tc1_person($job, 2);
  return ['client2' => $p['name'], 'client2Tel' => $p['phone'], 'client2Email' => $p['ok'] ? $p['email'] : ''];
}
function tc1_jobs_row($j){
  if (function_exists('mc1_on_job') && mc1_on_job($j)) return mc1_jobs_row($j);   // MC1
  if (!tc1_has2($j)) return [];
  $p = tc1_person($j, 2);
  return ['client2' => $p['name'], 'phone2' => $p['phone'], 'email2' => $p['ok'] ? $p['email'] : ''];
}

/* ------------------------------------------------------------------ bids: what a trade partner must never see */
function tc1_bid2_src($job){ if (function_exists('mc1_on_job') && mc1_on_job($job)) return mc1_bid_src($job);   // MC1: every client's name
  return tc1_has2($job) ? [(string)($job['client2'] ?? '')] : []; }
function tc1_bid2_phone2($job){ return tc1_has2($job) ? preg_replace('/\D/', '', (string)($job['client2_phone'] ?? '')) : ''; }

} // function_exists guard
