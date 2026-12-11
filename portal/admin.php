<?php
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/contract_ui.php';   // the Contracts tab, self-contained
if (is_file(__DIR__ . '/money_contract.php')) require_once __DIR__ . '/money_contract.php';   // v3.9: Payments set up from the contract
if (is_file(__DIR__ . '/bid_job_ui.php')) require_once __DIR__ . '/bid_job_ui.php';   // the Subs & bids tab (v1.3)
if (is_file(__DIR__ . '/trades_ui.php')) require_once __DIR__ . '/trades_ui.php';   // TRADES: the Trades tab replaces the Subs & bids body
// ---------- v1.7.5: which picture represents a job ----------
if (!function_exists('job_cover_url')){
  function job_cover_url($j){
    $want = is_array($j['cover'] ?? null) ? $j['cover'] : null; $first = null;
    foreach (($j['sections'] ?? []) as $sc){
      if (function_exists('sec_is_internal') && sec_is_internal($sc)) continue;   // never surface an internal-only file
      foreach (($sc['items'] ?? []) as $it){
        if (($it['type'] ?? '') !== 'img') continue;
        $u = sec_file_url($j['slug'], $sc, !empty($it['thumb']) ? $it['thumb'] : $it['file']);
        if ($want && ($sc['id'] ?? '') === $want['sec'] && ($it['file'] ?? '') === $want['file']) return $u;
        if ($first === null) $first = $u;
      }
    }
    return $first ?? '';
  }
}

// ---------- v13.1: per-section file order (newest first by default) ----------
if (!function_exists('sec_sort_mode')){
  function sec_sort_mode($sec){
    $m = $sec['sort'] ?? 'new';
    return in_array($m, ['new','old','az'], true) ? $m : 'new';
  }
  // Returns the same rows with their ORIGINAL keys, so every edit/delete/approval form
  // that posts the array index keeps working. 'old' is the pre-v13.1 upload order.
  function sec_sorted_items($items, $mode){
    $items = is_array($items) ? $items : [];
    if ($mode === 'old') return $items;
    if ($mode === 'az'){
      uasort($items, fn($a, $b) => strnatcasecmp((($a['label'] ?? '') ?: ($a['file'] ?? '')), (($b['label'] ?? '') ?: ($b['file'] ?? ''))));
      return $items;
    }
    return array_reverse($items, true);
  }
}
if (is_file(__DIR__ . '/layout_lib.php')) require_once __DIR__ . '/layout_lib.php';   // the Client page tab (2026-09-07)
portal_session();

// ---------- actions ----------
$act = $_POST['act'] ?? '';

if ($act === 'login'){
  // Named login: email + password. session_regenerate_id() happens inside
  // portal_login_user(), so a session id captured before login cannot be reused after.
  [$lu, $lerr] = user_attempt_login($_POST['email'] ?? '', $_POST['password'] ?? '');
  if ($lu && ($lu['role'] ?? '') === 'crew' && function_exists('crew_enabled')){ $lerr = 'This is a crew login. It works in the Wallaby Crew app on your phone, not in the office portal.'; $lu = null; }   // v3.8
  if ($lu){
    portal_login_user($lu);
    header('Location: ' . (!empty($lu['must_change']) ? 'account.php?first=1' : 'admin.php')); exit;
  }
  $login_err = $lerr;
}

if ($act === 'login_passcode'){
  // BREAK GLASS. The shared passcode is always a full owner login, so one forgotten
  // password can never lock Winston out of his own business. Do not remove this.
  $pcLocked = function_exists('user_lockout_check') ? user_lockout_check('passcode') : '';
  if ($pcLocked === '' && hash_equals(PORTAL_PASSCODE, (string)($_POST['pass'] ?? ''))){
    if (function_exists('user_lockout_note')) user_lockout_note('passcode', true);
    portal_login_passcode();
    header('Location: admin.php'); exit;
  }
  if (function_exists('user_lockout_note')) user_lockout_note('passcode', false);   // v1.4: the passcode locks out too
  $login_err = $pcLocked !== '' ? $pcLocked : 'Wrong passcode. Try again.';
  $login_showpass = true;
}

if ($act === 'logout'){ csrf_check(); session_destroy(); if (!headers_sent()) setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => '/']); header('Location: admin.php'); exit; }   // EM1: the 12-hour sign-in cookie goes too

if ($act && $act !== 'login' && $act !== 'login_passcode'){
  if (!is_admin()){ header('Location: admin.php'); exit; }
  csrf_check();
  $slug = $_POST['job'] ?? '';
  $job = $slug !== '' ? load_job($slug) : null;
  // Sales logins only touch their own jobs (2026-09-07).
  if ($job && function_exists('user_can_open_job') && !user_can_open_job($job)){ http_response_code(403); exit(!empty($job['archived']) ? 'This job is archived. Only an owner login can open it or bring it back.' : 'This job is not yours to open.'); }   // ARC1

  if ($act === 'roster_save'){
    $m = roster_upsert([
      'id'=>$_POST['id'] ?? '', 'name'=>$_POST['name'] ?? '', 'role'=>$_POST['role'] ?? '',
      'company'=>$_POST['company'] ?? '', 'phone'=>$_POST['phone'] ?? '', 'email'=>$_POST['email'] ?? '',
      'trade'=>$_POST['trade'] ?? '', 'notes'=>$_POST['notes'] ?? '',
    ]);
    $extra = '';
    if (($_POST['id'] ?? '') !== ''){ $n = sync_roster_member_to_jobs($m); if ($n) $extra = ' Updated on ' . $n . ' active job' . ($n>1?'s':'') . '.'; }
    $_SESSION['wp_flash'] = 'Saved ' . ($m['name'] !== '' ? $m['name'] : 'roster member') . '.' . $extra;
    header('Location: admin.php?view=roster'); exit;
  }
  if ($act === 'roster_del'){
    roster_delete($_POST['id'] ?? '');
    $_SESSION['wp_flash'] = 'Removed from the roster. Jobs they were already on keep their details.';
    header('Location: admin.php?view=roster'); exit;
  }

  if ($act === 'job_create'){
    $name = trim($_POST['name'] ?? '');
    $brand = isset(PORTAL_BRANDS[$_POST['brand'] ?? '']) ? $_POST['brand'] : 'homes';
    if ($name !== ''){
      $s = slugify($_POST['slug'] !== '' ? $_POST['slug'] : $name);
      $idx = jobs_index();
      while (in_array($s, $idx)) $s .= '-' . substr(bin2hex(random_bytes(2)),0,3);
      $new = ['name'=>$name,'slug'=>$s,'brand'=>$brand,'created'=>date('M j, Y'),
              'clientkey'=>bin2hex(random_bytes(6)), 'teamkey'=>bin2hex(random_bytes(6)),
              'schedule'=>[], 'sections'=>[]];
      if (($_POST['stage'] ?? '') === 'quote') $new['stage'] = 'quote';
      if (function_exists('user_claim_job')){
        // A salesperson's new job is theirs, in their brand, and starts as a quote.
        if (user_claim_job($new)){ $ub = user_brand(); if ($ub !== '') $new['brand'] = $ub; $new['stage'] = 'quote'; }
      }
      $tpl = PORTAL_TEMPLATES[$_POST['template'] ?? 'blank'] ?? PORTAL_TEMPLATES['blank'];
      foreach ($tpl['secs'] as $ts){
        $sec = ['id'=>bin2hex(random_bytes(4)), 'name'=>$ts[0], 'items'=>[]];
        if ($ts[1] !== 'all') $sec['vis'] = $ts[1];
        $new['sections'][] = $sec;
      }
      if (function_exists('cx_std_new_job')) $new = cx_std_new_job($new);   // CX1: the standard folders first (Survey, Schematic drawings, Contract document, Photos)
      if (function_exists('cph_new_job')) $new = cph_new_job($new);   // CP2a: a Pools or Homes job copies its brand's client-home defaults (Setup > Client portal) now
      save_job($new);
      $idx[] = $s; save_jobs_index($idx);
      header("Location: admin.php?job=" . urlencode($s)); exit;
    }
    header('Location: admin.php'); exit;
  }

  if ($job){
    $redir = "admin.php?job=" . urlencode($job['slug']);
    // land back on the tab where the action happened + confirm it visibly
    if (str_starts_with($act, 'c_')) $redir .= "&tab=contracts&c=" . urlencode((string)($_POST['cid'] ?? ''));   // v2.2: contract actions land back on Contracts
    elseif (str_starts_with($act, 'sched_')) $redir .= "&tab=sched";
    elseif (str_starts_with($act, 'team_') || $act === 'tmsg_del') $redir .= "&tab=team";
    elseif (str_starts_with($act, 'msg_')) $redir .= "&tab=msgs";
    elseif ($act === 'money_set' || str_starts_with($act, 'co_') || str_starts_with($act, 'pay_')) $redir .= "&tab=money";
    elseif ($act === 'job_update') $redir .= "&tab=setup";
    elseif ($act === 'group_send' || $act === 'send_del') $redir .= "&tab=send";
    elseif (isset($_POST['sec'])) $redir .= "&tab=files#sec-" . preg_replace('/[^a-z0-9]/', '', $_POST['sec']);
    $ok = function($msg){ $_SESSION['wp_flash'] = $msg; };

    if ($act === 'job_update'){
      if (function_exists('mc1_autosave_stale')) mc1_autosave_stale($job);   // MC1.1: a page drawn before someone else's change never puts old values back
      $n = trim($_POST['name'] ?? ''); if ($n !== '') $job['name'] = $n;
      if (isset(PORTAL_BRANDS[$_POST['brand'] ?? ''])) $job['brand'] = $_POST['brand'];
      if (isset($_POST['client'])) $job['client'] = trim($_POST['client']);
      if (isset($_POST['stage']) && (($_POST['stage'] === 'quote') !== (($job['stage'] ?? '') === 'quote'))) unset($job['sm1_pin']);   // SM1: the stage changed here
      if (isset($_POST['stage'])){
        if ($_POST['stage'] === 'quote') $job['stage'] = 'quote'; else unset($job['stage']);
      }
      $emailNote = '';
      if (isset($_POST['client_email'])){
        $em = trim($_POST['client_email']);
        if ($em === '' || filter_var($em, FILTER_VALIDATE_EMAIL)){ $job['client_email'] = $em; }
        else { $emailNote = ' (The client email did not look right, so it was not saved.)'; }
      }
      if (isset($_POST['client_phone'])) $job['client_phone'] = trim(mb_substr($_POST['client_phone'], 0, 40));
      if (isset($_POST['client_address'])) $job['client_address'] = trim(mb_substr($_POST['client_address'], 0, 200));
      if (function_exists('tc1_save_post')) $emailNote .= tc1_save_post($job, $_POST);   // TC1: Client 2
      if (function_exists('cb1_save_post')) cb1_save_post($job, $_POST);   // CB1: the brief and what the team sees
      if (function_exists('mc1_autosave_mark')) mc1_autosave_mark($job);   // MC1.1
      $mc1Saved = save_job($job); $ok('Job details saved.' . $emailNote);
      if (function_exists('mc1_autosave_reply')) mc1_autosave_reply($job, $emailNote, $mc1Saved);   // MC1.1: a save made by the page itself gets a short answer
    }

    if ($act === 'job_archive'){
      $arcTo = (string)($_POST['to'] ?? '');   // ARC1: the button says which way, so a second press from an old page never undoes the first
      $job['archived'] = $arcTo === '' ? empty($job['archived']) : ($arcTo === '1');
      unset($job['sm1_pin']);   // SM1
      if (!$job['archived']) unset($job['lost']);   // ARC1: brought back, it is a live job again, not a Lost one
      $arcBy = function_exists('user_display_name') && user_display_name() !== '' ? user_display_name() : 'You';
      if (function_exists('log_activity')) log_activity($job, 'note', $job['archived'] ? 'Archived and locked by ' . $arcBy : 'Brought back from the archive by ' . $arcBy, 'You');   // ARC1: who did it
      save_job($job);
      $ok($job['archived'] ? 'Job archived and locked. The client, team, inspector and subs can no longer open it. Only an owner login can open it or bring it back.' : 'Job brought back. Everyone on it can open it again.');
      $redir = 'admin.php';
    }

    // ---------- v1.7.5: job photo - pick a photo already on the job, or clear it ----------
    if ($act === 'job_cover'){
      if (!empty($_POST['clear'])){ unset($job['cover']); save_job($job); $ok('Job photo cleared. The first photo on the job shows instead.'); }
      else {
        $cs = (string)($_POST['sec'] ?? ''); $cf = (string)($_POST['file'] ?? ''); $hit = null;
        foreach (($job['sections'] ?? []) as $s9) if (($s9['id'] ?? '') === $cs) foreach (($s9['items'] ?? []) as $it9) if (($it9['file'] ?? '') === $cf && ($it9['type'] ?? '') === 'img') $hit = $it9;
        if ($hit){ $job['cover'] = ['sec' => $cs, 'file' => $cf, 'set' => date('M j, Y')]; save_job($job); $ok('That photo is now the job photo. It shows on the Jobs page and at the top of this job.'); }
        else $ok('That file is not a photo on this job.');
      }
    }

    // ---------- v1.7: follow-up date + note, set from the Jobs page card ----------
    if ($act === 'job_followup'){
      $fd = trim((string)($_POST['fu_date'] ?? ''));
      $fn = trim(mb_substr((string)($_POST['fu_note'] ?? ''), 0, 140));
      $clear = !empty($_POST['fu_clear']);
      if ($clear || ($fd === '' && $fn === '')){
        unset($job['followup']); save_job($job); $ok('Follow-up cleared.');
      } elseif ($fd !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fd)){
        $ok('That date did not look right, so nothing was saved.');
      } else {
        $job['followup'] = ['date' => $fd, 'note' => $fn, 'set' => date('M j, Y'), 'by' => (function_exists('user_display_name') && user_display_name() !== '' ? user_display_name() : 'You')];
        save_job($job);
        $ok($fd !== '' ? 'Follow-up set for ' . date('D M j', strtotime($fd)) . ($fn !== '' ? ': ' . $fn : '') . '.' : 'Follow-up note saved.');
      }
      $redir = 'admin.php';
    }

    // ---------- SM1: move a job to any stage from the Jobs page ----------
    if ($act === 'sm1_move' && function_exists('sm1_move')){ $ok(sm1_move($job, $_POST)); $redir = 'admin.php'; }

    // ---------- v1.7: Won / Lost from the Quote sent list ----------
    if ($act === 'quote_outcome'){
      $oc = $_POST['outcome'] ?? '';
      if (in_array($oc, ['won', 'lost', 'notnow', 'back'], true)) unset($job['sm1_pin']);   // SM1
      $cn = trim((string)($job['client'] ?? ''));
      if ($oc === 'won'){
        unset($job['stage']);   // In progress
        $job['won'] = ['date' => date('M j, Y'), 'ts' => date('Y-m-d')];
        unset($job['lost'], $job['followup']);
        log_activity($job, 'note', 'Marked WON - moved to In progress', 'You');
        save_job($job); $ok(($cn !== '' ? $cn : 'This job') . ' marked as won. It is now under In progress.');
      } elseif ($oc === 'lost'){
        $reasons = ['price' => 'Price', 'competitor' => 'Went with someone else', 'timing' => 'Not now / postponed', 'site' => 'Site or permit problem', 'noresponse' => 'Went quiet', 'other' => 'Other'];
        $rk = $_POST['reason'] ?? 'other'; if (!isset($reasons[$rk])) $rk = 'other';
        $rn = trim(mb_substr((string)($_POST['reason_note'] ?? ''), 0, 140));
        $job['lost'] = ['date' => date('M j, Y'), 'ts' => date('Y-m-d'), 'reason' => $rk, 'label' => $reasons[$rk], 'note' => $rn];
        $job['archived'] = true; unset($job['followup']);
        log_activity($job, 'note', 'Marked LOST (' . $reasons[$rk] . ($rn !== '' ? ': ' . $rn : '') . ') - archived', 'You');
        save_job($job); $ok(($cn !== '' ? $cn : 'This job') . ' marked as lost (' . $reasons[$rk] . ') and archived. It is locked now: they can no longer open their page. Only an owner login can bring it back.');
      } elseif ($oc === 'notnow'){
        // ---------- v3.1: Not now - wrong timing, not lost. Parked with the day it comes back. ----------
        $nd = trim((string)($_POST['nn_date'] ?? ''));
        $nnote = trim(mb_substr((string)($_POST['nn_note'] ?? ''), 0, 140));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $nd) || !strtotime($nd)) $ok('Pick the day this one comes back to you. Nothing was saved.');
        elseif (strtotime($nd) <= strtotime('today')) $ok('The return date has to be after today. Nothing was saved.');
        else {
          $job['notnow'] = ['date' => $nd, 'note' => $nnote, 'set' => date('M j, Y'), 'ts' => date('Y-m-d'), 'by' => (function_exists('user_display_name') && user_display_name() !== '' ? user_display_name() : 'You')];
          unset($job['followup']);
          log_activity($job, 'note', 'Parked as Not now until ' . date('D M j, Y', strtotime($nd)) . ($nnote !== '' ? ' (' . $nnote . ')' : ''), 'You');
          save_job($job); $ok(($cn !== '' ? $cn : 'This job') . ' is parked under Not now. It comes back to your chase list on ' . date('D M j', strtotime($nd)) . '.');
        }
      } elseif ($oc === 'back'){
        // ---------- v3.1: bring a Not now job back before its day ----------
        $why = trim((string)($job['notnow']['note'] ?? ''));
        unset($job['notnow']);
        $job['followup'] = ['date' => date('Y-m-d'), 'note' => 'Back from Not now' . ($why !== '' ? ': ' . $why : ''), 'set' => date('M j, Y'), 'by' => 'You'];
        log_activity($job, 'note', 'Brought back from Not now', 'You');
        save_job($job); $ok(($cn !== '' ? $cn : 'This job') . ' is back on the chase list with a follow-up due today.');
      } else { $ok('Pick Won, Not now or Lost.'); }
      $redir = 'admin.php';
    }

    // ---------- v1.7: Nudge - resend the client their quote link with a short reminder ----------
    if ($act === 'quote_nudge'){
      $qn = $job['quote'] ?? [];
      $to = trim((string)($job['client_email'] ?? ''));
      $cn = trim((string)($job['client'] ?? ''));
      if (($qn['status'] ?? '') !== 'published'){ $ok('Nothing to nudge: this quote is not out with the client.'); }
      elseif ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)){ $ok('No client email saved on this job. Add it under Job details, then nudge.'); }
      else {
        [$job, $ch] = ensure_job_links($job); if ($ch) save_job($job);
        $url = short_url($job['links']['client'] ?? '');
        $bdn = job_brand($job);
        $held = '';
        if (!empty($qn['expires']) && strtotime($qn['expires'])) $held = ' The pricing on it is held until ' . date('F j', strtotime($qn['expires'])) . '.';
        $first = $cn !== '' ? preg_replace('/\s.*$/', '', $cn) : '';
        $intro = ($first !== '' ? "Hi $first,\n\n" : '') . "Just checking in on the quote we sent for {$job['name']}." . $held . "\n\nTick the options you would like and the total updates as you go. If anything is unclear or you would like to talk it through, reply to this email or call the office.\n\nThanks,\nWinston";
        $plain = ($first !== '' ? "Hi $first,\n\n" : '') . "Just checking in on the quote we sent for {$job['name']}." . $held . "\n\nYour quote is on your project page: $url\n\nTick the options you would like and the total updates as you go. If anything is unclear or you would like to talk it through, reply to this email or call the office.\n\nThanks,\nWinston";
        $sentOk = portal_notify_client($job, 'Checking in on your quote - ' . $job['name'], $plain,
          ['heading' => $bdn['name'], 'sub' => 'Checking in on your quote', 'intro' => $intro, 'rows' => ['Project' => $job['name']] + (!empty($qn['model_label']) ? ['Pool' => $qn['model_label']] : []), 'cta' => [$url, 'Open your quote'], 'note' => trim($held) !== '' ? trim($held) : 'Reply to this email or call the office with any questions.', 'sig' => true]);
        if ($sentOk){
          $job['quote']['nudges'] ??= [];
          $job['quote']['nudges'][] = ['ts' => date('Y-m-d'), 'date' => date('M j, Y g:i A')];
          $job['sends'] ??= [];
          $job['sends'][] = ['subject' => 'Checking in on your quote - ' . $job['name'], 'date' => date('M j, Y g:i A'), 'count' => 1, 'to' => [($cn !== '' ? $cn : 'Client') . ' (quote nudge)'], 'body' => $plain];
          log_activity($job, 'send', 'Nudged ' . ($cn !== '' ? $cn : 'the client') . ' about the quote (reminder email with their link)', 'You');
          save_job($job);
          $ok('Nudge sent to ' . ($cn !== '' ? $cn : 'the client') . ' with their quote link. Logged on the job.');
        } else { $ok('The nudge could not be sent just now. Try once more, and if it keeps failing tell Claude.'); }
      }
      $redir = 'admin.php';
    }

    if ($act === 'sec_order'){ // drag-and-drop reorder: full order as comma-separated section ids
      $ids = array_filter(explode(',', $_POST['order'] ?? ''));
      // A section this person cannot see is not on their screen, so it is not in the
      // posted order. Pin it where it is rather than letting it fall to the bottom.
      $canSeeInternal = user_can('see_internal');
      $pinned = [];
      foreach ($job['sections'] as $i2=>$s2) if (!$canSeeInternal && sec_is_internal($s2)) $pinned[$i2] = $s2;
      $map = []; foreach ($job['sections'] as $i2=>$s) if (!isset($pinned[$i2])) $map[$s['id']] = $s;
      $new = [];
      foreach ($ids as $id) if (isset($map[$id])){ $new[] = $map[$id]; unset($map[$id]); }
      foreach ($map as $s) $new[] = $s;
      foreach ($pinned as $i2=>$s2) array_splice($new, $i2, 0, [$s2]);
      if (count($new) === count($job['sections'])){
        $job['sections'] = $new; save_job($job);
        header('Content-Type: application/json'); echo '{"ok":true}'; exit;
      }
      header('Content-Type: application/json'); echo '{"ok":false}'; exit;
    }

    if ($act === 'pay_from_contract' && function_exists('mc_apply')){ $ok(mc_apply($job)); }   // v3.9: Payments set up from the contract
    // ----- money: contract, change orders, payment schedule -----
    if ($act === 'money_set'){
      $job['money']['contract'] = money_num($_POST['contract'] ?? '');
      save_job($job); $ok('Contract amount saved.');
    }
    if ($act === 'co_add'){
      $d = trim(mb_substr($_POST['desc'] ?? '', 0, 200));
      if ($d !== ''){
        $job['money']['changes'][] = ['desc'=>$d, 'amount'=>money_num($_POST['amount'] ?? ''), 'date'=>date('M j, Y')];
        save_job($job); $ok('Change order added.');
      } else { $ok('Describe the change first (e.g. "Larger steps").'); }
    }
    if ($act === 'co_upd'){
      $i = (int)($_POST['i'] ?? -1);
      if (isset($job['money']['changes'][$i])){
        $d = trim(mb_substr($_POST['desc'] ?? '', 0, 200));
        if ($d !== '') $job['money']['changes'][$i]['desc'] = $d;
        $job['money']['changes'][$i]['amount'] = money_num($_POST['amount'] ?? '');
        save_job($job); $ok('Change order updated.');
      }
    }
    if ($act === 'co_del'){
      $i = (int)($_POST['i'] ?? -1);
      if (isset($job['money']['changes'][$i])){ array_splice($job['money']['changes'], $i, 1); save_job($job); $ok('Change order removed.'); }
    }
    if ($act === 'co_mark'){
      $i = (int)($_POST['i'] ?? -1);
      if (isset($job['money']['changes'][$i])){
        $c = &$job['money']['changes'][$i];
        if (($c['status'] ?? 'due') === 'paid'){
          $c['status'] = 'due'; unset($c['paid_date']);
          unset($c); save_job($job); $ok('Change order set back to unpaid.');
        } else {
          $c['status'] = 'paid'; $c['paid_date'] = date('M j, Y');
          $cd = $c['desc']; $caAmt = (float)$c['amount'];
          unset($c); save_job($job);
          $tt = money_totals($job);
          $bb = job_brand($job);
          $cUrl = PORTAL_BASE_URL . '/' . $job['slug'] . '?k=' . $job['clientkey'];
          $mailed = portal_notify_client($job,
            'Payment received, thank you - ' . $job['name'],
            "We recorded your payment.\n\nProject: {$job['name']}\nFor: Change order - $cd\nAmount: " . money_fmt($caAmt) . "\nPaid so far: " . money_fmt($tt['paid']) . "\nBalance remaining: " . money_fmt($tt['balance']) . "\n\nSee the full schedule: $cUrl",
            [
              'heading' => $bb['name'],
              'sub' => 'Payment received, thank you',
              'rows' => ['Project'=>$job['name'], 'For'=>'Change order - ' . $cd, 'Amount'=>money_fmt($caAmt), 'Paid so far'=>money_fmt($tt['paid']), 'Balance remaining'=>money_fmt($tt['balance'])],
              'cta' => [$cUrl, 'See your payment schedule'],
            ]);
          $ok('Change order marked paid - it now shows under the payment schedule.' . ($mailed ? ' The client got a thank-you email.' : ''));
        }
      }
    }
    if ($act === 'pay_add'){
      $l = trim(mb_substr($_POST['label'] ?? '', 0, 120));
      $a = money_num($_POST['amount'] ?? '');
      if ($l !== '' || $a > 0){
        $job['money']['payments'][] = ['label'=>$l !== '' ? $l : 'Payment', 'amount'=>$a, 'due'=>trim(mb_substr($_POST['due'] ?? '', 0, 120)), 'status'=>'due'];
        save_job($job); $ok('Payment added to the schedule.');
      } else { $ok('Give the payment a name or an amount first.'); }
    }
    if ($act === 'pay_upd'){
      $i = (int)($_POST['i'] ?? -1);
      if (isset($job['money']['payments'][$i])){
        $l = trim(mb_substr($_POST['label'] ?? '', 0, 120));
        if ($l !== '') $job['money']['payments'][$i]['label'] = $l;
        $job['money']['payments'][$i]['amount'] = money_num($_POST['amount'] ?? '');
        $job['money']['payments'][$i]['due'] = trim(mb_substr($_POST['due'] ?? '', 0, 120));
        save_job($job); $ok('Payment updated.');
      }
    }
    if ($act === 'pay_del'){
      $i = (int)($_POST['i'] ?? -1);
      if (isset($job['money']['payments'][$i])){ array_splice($job['money']['payments'], $i, 1); save_job($job); $ok('Payment removed.'); }
    }
    if ($act === 'pay_mark'){
      $i = (int)($_POST['i'] ?? -1);
      // QB2 review: the button says what the page showed. A payment already in that state is left alone (QuickBooks may
      // have just marked it), and a button drawn for a different payment (one removed meanwhile) changes nothing.
      $pmWant = (string)($_POST['want'] ?? ''); $pmFp = (string)($_POST['pfp'] ?? ''); $pmSkip = false;
      if (isset($job['money']['payments'][$i])){
        $pmCur = $job['money']['payments'][$i];
        if ($pmFp !== '' && function_exists('qb2_fp') && !hash_equals(qb2_fp($pmCur), $pmFp)){ $pmSkip = true; $ok('That payment changed since the page was drawn, so nothing was changed. Look again and try again.'); }
        elseif (in_array($pmWant, ['paid', 'due'], true) && (($pmCur['status'] ?? 'due') === 'paid' ? 'paid' : 'due') === $pmWant){ $pmSkip = true; $ok($pmWant === 'paid' ? 'That payment is already marked paid (QuickBooks may have just done it). Nothing was changed.' : 'That payment is already due. Nothing was changed.'); }
      }
      if (!$pmSkip && isset($job['money']['payments'][$i])){
        $p = &$job['money']['payments'][$i];
        if (($p['status'] ?? 'due') === 'paid'){
          $p['status'] = 'due'; unset($p['paid_date'], $p['paid_by']);
          unset($p); $qbHold = function_exists('qb2_hold_on_unpaid') ? qb2_hold_on_unpaid($job, $i) : '';   // QB2
          save_job($job); $ok('Payment set back to due.' . $qbHold);
        } else {
          $p['status'] = 'paid'; $p['paid_date'] = date('M j, Y');
          $pl = $p['label']; $pa = (float)$p['amount'];
          unset($p); save_job($job);
          $tt = money_totals($job);
          $bb = job_brand($job);
          $cUrl = PORTAL_BASE_URL . '/' . $job['slug'] . '?k=' . $job['clientkey'];
          $mailed = portal_notify_client($job,
            'Payment received, thank you - ' . $job['name'],
            "We recorded your payment.\n\nProject: {$job['name']}\nPayment: $pl\nAmount: " . money_fmt($pa) . "\nPaid so far: " . money_fmt($tt['paid']) . "\nBalance remaining: " . money_fmt($tt['balance']) . "\n\nSee the full schedule: $cUrl",
            [
              'heading' => $bb['name'],
              'sub' => 'Payment received, thank you',
              'rows' => ['Project'=>$job['name'], 'Payment'=>$pl, 'Amount'=>money_fmt($pa), 'Paid so far'=>money_fmt($tt['paid']), 'Balance remaining'=>money_fmt($tt['balance'])],
              'cta' => [$cUrl, 'See your payment schedule'],
            ]);
          $ok('Marked paid.' . ($mailed ? ' The client got a thank-you email with their updated balance.' : ''));
        }
      }
    }

    // QB2: link a QuickBooks invoice to a payment (the portal suggests by amount; Winston confirms), or unlink it
    if ($act === 'pay_qb_link' && function_exists('qb2_link')){
      $i = (int)($_POST['i'] ?? -1); $before = json_encode($job['money']['payments'][$i] ?? null);
      $msg = (isset($job['money']['payments'][$i]) && !hash_equals(qb2_fp($job['money']['payments'][$i]), (string)($_POST['pfp'] ?? ''))) ? 'That payment changed since the page was drawn, so nothing was linked. Look again and try again.'
           : qb2_link($job, $i, (string)($_POST['inv'] ?? ''));
      if (json_encode($job['money']['payments'][$i] ?? null) !== $before) save_job($job);
      $ok($msg);
    }
    if ($act === 'pay_qb_unlink' && function_exists('qb2_unlink')){
      $i = (int)($_POST['i'] ?? -1); $before = json_encode($job['money']['payments'][$i] ?? null);
      $msg = (isset($job['money']['payments'][$i]) && !hash_equals(qb2_fp($job['money']['payments'][$i]), (string)($_POST['pfp'] ?? ''))) ? 'That payment changed since the page was drawn, so nothing was unlinked. Look again and try again.'
           : qb2_unlink($job, $i);
      if (json_encode($job['money']['payments'][$i] ?? null) !== $before) save_job($job);
      $ok($msg);
    }

    // ----- project team: members + team notes -----
    if ($act === 'team_add'){
      $n = trim(mb_substr($_POST['name'] ?? '', 0, 80));
      if ($n !== ''){
        $job['team'] ??= [];
        $person = [
          'name'  => $n,
          'role'  => trim(mb_substr($_POST['role'] ?? '', 0, 80)),
          'company'=>trim(mb_substr($_POST['co'] ?? '', 0, 120)),
          'phone' => trim(mb_substr($_POST['phone'] ?? '', 0, 40)),
          'email' => filter_var(trim($_POST['email'] ?? ''), FILTER_VALIDATE_EMAIL) ? trim($_POST['email']) : '',
        ];
        // RL1: the role picked (or, from an older tab, the one the title suggests). An empty title takes the role's name.
        $rr = function_exists('rl1_get') ? rl1_get(is_string($_POST['role_id'] ?? null) ? $_POST['role_id'] : '') : null;
        if ((!$rr || !empty($rr['off'])) && function_exists('rl1_guess')) $rr = rl1_get(rl1_guess($person['role']));
        if ($rr && $person['role'] === '') $person['role'] = $rr['name'];
        $rlSay = $rr ? ' as ' . $rr['name'] . ' (' . RL1_PAGES[$rr['page']] . ')' : '';
        $unP = function_exists('partner_team_block') ? partner_team_block('', $person['email']) : null;   // v1.7
        if ($unP){
          $ok($n . ' is ' . partner_team_block_text($unP) . '.');
        } elseif (team_has_person($job, $person)){
          $ok($n . ' is already on this team.');
        } else {
          $extra = '';
          // ticked by default: save them so they can be picked on the next job
          if (($_POST['keep'] ?? '') === '1'){
            $m = roster_upsert($person);
            $entry = team_entry_from_roster($m);
            $extra = ' Added to the directory, so you can pick them on the next job.';
          } else {
            $entry = ['id'=>bin2hex(random_bytes(4)), 'roster_id'=>''] + $person;
          }
          if ($rr){ $entry['role_id'] = $rr['id']; if ($person['role'] !== '') $entry['role'] = $person['role']; }   // RL1
          $job['team'][] = $entry;
          save_job($job); $ok('Added to the team: ' . $n . $rlSay . '.' . $extra);
        }
      } else { $ok('Type their name first.'); }
    }    if ($act === 'template_new'){
      $nm  = trim(mb_substr($_POST['t_name'] ?? '', 0, 80));
      $tid = '';
      if ($nm === ''){ $ok('Give the new template a name first.'); }
      else {
        $from = template_get(trim($_POST['from'] ?? ''));
        $list = templates_all();
        $tid  = template_new_id($nm);
        $list[] = ['id' => $tid, 'name' => $nm,
                   'subject' => $from['subject'] ?? '', 'html' => $from['html'] ?? ''];
        save_templates($list);
        $ok('Added "' . $nm . '", starting from ' . ($from['name'] ?? 'a blank one')
            . '. Change the wording below and save.');
      }
      header('Location: admin.php?job=' . urlencode($job['slug']) . '&tab=send'
             . ($tid !== '' ? '&tid=' . urlencode($tid) : '')); exit;
    }
    if ($act === 'template_del'){
      $tid = trim($_POST['tid'] ?? '');
      if ($tid === 'invite'){
        $ok('The client invite is the one the portal falls back to, so it cannot be deleted. Change its wording instead.');
      } else {
        $list = []; $gone = '';
        foreach (templates_all() as $t){
          if (($t['id'] ?? '') === $tid){ $gone = $t['name'] ?? $tid; continue; }
          $list[] = $t;
        }
        if ($gone === '') $ok('That template was not found.');
        else { save_templates($list); $ok('Deleted the template "' . $gone . '".'); }
      }
      header('Location: admin.php?job=' . urlencode($job['slug']) . '&tab=send'); exit;
    }
    if ($act === 'template_save'){
      $tid = trim($_POST['tid'] ?? 'invite');
      $list = templates_all(); $found = false;
      foreach ($list as &$tp){ if (($tp['id'] ?? '') === $tid){
        $ns = trim(mb_substr($_POST['t_subject'] ?? '', 0, 200));
        $nh = invite_clean_html(mb_substr($_POST['t_html'] ?? '', 0, 12000));
        if ($ns !== '') $tp['subject'] = $ns;
        if ($nh !== '') $tp['html'] = $nh;
        $nn = trim(mb_substr($_POST['t_name'] ?? '', 0, 80));
        if ($nn !== '') $tp['name'] = $nn;
        $found = true;
      } }
      unset($tp);
      if ($found){ save_templates($list); $ok('Template saved. Every future invite starts from this wording.'); }
      else $ok('That template was not found.');
      header('Location: admin.php?job=' . urlencode($job['slug']) . '&tab=send&tid=' . urlencode($tid)); exit;
    }
    if ($act === 'invite_send'){
      [$job, $ch] = ensure_job_links($job); if ($ch) save_job($job);
      $subject = trim(mb_substr($_POST['subject'] ?? '', 0, 200));
      $msg = invite_clean_html(mb_substr($_POST['message_html'] ?? '', 0, 12000));
      $isTest = !empty($_POST['test_to_me']);
      $to = $isTest ? 'info@wallabyhomes.com' : trim($job['client_email'] ?? '');
      if ($subject === '' || $msg === ''){ $ok('Add a subject and a message before sending.'); }
      elseif ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)){ $ok('No client email saved yet. Add it under Job details first, then send the invite.'); }
      else {
        $bd = job_brand($job);
        $url = short_url($job['links']['client'] ?? '');
        $attach = ''; $an = '';
        $master = DATA_DIR . '/brochure/' . ($job['brand'] ?? 'homes') . '.pdf';
        if (!empty($_POST['with_brochure']) && is_file($master)){
          $attach = $master;
          $an = str_replace(' ', '-', $bd['name']) . '-Brochure.pdf';
          if (!$isTest){
            $si = -1; foreach (($job['sections'] ?? []) as $i2=>$sc2) if (strcasecmp($sc2['name'] ?? '', 'Brochure') === 0) $si = $i2;
            if ($si < 0){ $job['sections'][] = ['id'=>bin2hex(random_bytes(4)), 'name'=>'Brochure', 'items'=>[], 'vis'=>'client']; $si = count($job['sections'])-1; }
            $have = false; foreach (($job['sections'][$si]['items'] ?? []) as $it2) if (($it2['label'] ?? '') === 'Our brochure') $have = true;
            if (!$have){
              $fdir = DATA_DIR . '/' . $job['slug'] . '/files';
              if (!is_dir($fdir)) mkdir($fdir, 0755, true);
              $fn = stored_filename($fdir, $an);
              if (@copy($master, "$fdir/$fn")){
                @chmod("$fdir/$fn", 0644);
                $job['sections'][$si]['items'][] = ['file'=>$fn, 'label'=>'Our brochure', 'rev'=>'', 'date'=>date('M j, Y'), 'size'=>filesize("$fdir/$fn"), 'type'=>item_kind('pdf')];
              }
            }
          }
        }
        $plain = trim(preg_replace('/\n{3,}/', "\n\n", strip_tags(preg_replace('/<(br|\/p|\/div|\/li)\s*\/?\s*>/i', "\n", $msg))));
        $setUrl = $url;
        if (!$isTest){
          $ju = user_ensure_job_person($to, $job['client'] ?? 'Client', 'client');
          if ($ju){ $tok = user_issue_reset_token($ju); $setUrl = rtrim(PORTAL_BASE_URL,'/') . '/account.php?reset=' . urlencode($tok); }
        }
        $plain .= "\n\nSet your password (one-time link, a few hours): " . $setUrl . "\nThen open your project page: " . $url;
        $sent = portal_send_attach($to, $subject, $msg, $plain, [
          'brand'=>$bd['name'], 'sub'=>'Your project page - ' . $job['name'],
          'cta'=>[$setUrl, 'Set your password'],
          'note'=>'This link sets your password once and expires in a few hours. Call the office if you need it resent.',
          'replyto'=>'info@wallabyhomes.com',
          'attach'=>$attach, 'attach_name'=>$an,
          'sig'=>true,   // v1.7: signature
        ]);
        $tc1Inv = ($sent && !$isTest && function_exists('tc1_invite_also')) ? tc1_invite_also($job, $subject, $msg, $url, $bd, $attach, $an) : '';   // TC1: Client 2 too
        if ($sent && $isTest){
          $job['sends'] ??= [];
          $job['sends'][] = ['subject'=>'[TEST] ' . $subject, 'date'=>date('M j, Y g:i A'), 'count'=>1, 'to'=>['You (test to info@wallabyhomes.com)'], 'body'=>$plain, 'test'=>1];
          save_job($job);
          $ok('Test invite sent to info@wallabyhomes.com. Check that inbox (and spam). The client got nothing.');
        } elseif ($sent){
          $job['sends'] ??= [];
          $job['sends'][] = ['subject'=>$subject, 'date'=>date('M j, Y g:i A'), 'count'=>1, 'to'=>[(($job['client'] ?? '') !== '' ? $job['client'] : 'Client') . ' (portal invite)'], 'body'=>$plain];
          log_activity($job, 'send', 'Sent the portal invite to ' . (($job['client'] ?? '') !== '' ? $job['client'] : 'the client'), 'You');
          if (!empty($tc1Inv)){ $tc1L = count($job['sends']) - 1; $job['sends'][$tc1L]['to'][] = $tc1Inv . ' (portal invite)'; $job['sends'][$tc1L]['count'] = 2; log_activity($job, 'send', 'Sent the portal invite to ' . $tc1Inv . ' (Client 2)', 'You'); }   // TC1
          save_job($job);
          $ok('Invite sent to ' . (($job['client'] ?? '') !== '' ? $job['client'] : 'the client') . (!empty($tc1Inv) ? ' and ' . $tc1Inv : '') . ($attach !== '' ? ' with the brochure attached. A copy of the brochure is on their page too.' : '.'));
        } else { $ok('The email could not be sent just now. Try once more, and if it keeps failing tell Claude.'); }
      }
      header('Location: admin.php?job=' . urlencode($job['slug']) . '&tab=send'); exit;
    }
    // one-click "welcome, here is your way in" email, sent from the Share screen
    if ($act === 'share_send'){
      [$job, $ch] = ensure_job_links($job); if ($ch) save_job($job);
      $who  = trim($_POST['who'] ?? '');
      $bd   = job_brand($job);
      $lnks = $job['links'] ?? [];
      if (($who === 'client2' || preg_match('/^c[1-9][0-9]{0,3}$/', (string)$who)) && function_exists('tc1_share_who') && ($tc1w = tc1_share_who($job, $lnks, (string)$who))){ /* MC1: who = a client's id */ [$to, $name, $code, $label, $note] = $tc1w; }   // TC1
      elseif ($who === 'client'){
        $to    = trim($job['client_email'] ?? '');
        $name  = trim($job['client'] ?? '');
        $code  = $lnks['client'] ?? '';
        $label = 'Open your project page';
        $note  = 'Your quote, your drawings and every document for the job live on that page. Set a password the first time you open the link.';
      } else {
        $tm = null;
        foreach ($job['team'] ?? [] as $t) if (($t['id'] ?? '') === $who) $tm = $t;
        $to    = trim($tm['email'] ?? '');
        $name  = trim($tm['name'] ?? '');
        $code  = $lnks['members'][$who] ?? '';
        $label = 'Open the job page';
        $note  = 'The link opens the job page already signed in as you. Key dates, drawings and everyone else on the job are on it, and you can upload photos straight from your phone.';
        if ($tm && function_exists('rl1_is_inspector') && rl1_is_inspector($tm)){   // RL1: their link opens the permitting page
          $label = 'Open the permitting page';
          $note  = 'The link opens the permitting page for this job. The documents set aside for you are on it.';
        }
      }
      $url = $code !== '' ? short_url($code) : '';
      if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)){
        $ok('No email address saved for ' . ($name !== '' ? $name : 'them') . ' yet, so there is nowhere to send it.');
      } elseif ($url === ''){
        $ok('No link has been created for them yet.');
      } else {
        $first = trim(explode(' ', $name)[0] ?? '');
        $hi    = $first !== '' ? $first : 'there';
        $bn    = $bd['name']; $bp = $bd['phone'] ?? '';
        $html  = '<p>Hi ' . esc($hi) . ',</p>'
               . '<p>Welcome to the ' . esc($bn) . ' portal. Everything to do with <b>' . esc($job['name'])
               . '</b> lives in one place, and the button below is your way in.</p>'
               . '<p>' . esc($note) . '</p>'
               . '<p>Worth keeping this email. The link is yours and it does not expire.</p>'
               . '<p>Thanks,<br>Winston Farzan<br>' . esc($bn) . '<br>' . esc($bp) . '</p>';
        $plain = "Hi $hi,\n\nWelcome to the $bn portal. Everything to do with " . $job['name']
               . " lives in one place.\n\n$note\n\nYour link: $url\n\n"
               . "Worth keeping this email. The link is yours and it does not expire.\n\n"
               . "Thanks,\nWinston Farzan\n$bn\n$bp";
        $sent = portal_send_attach($to, 'Welcome to the ' . $bn . ' portal - ' . $job['name'], $html, $plain, [
          'brand'   => $bn,
          'sub'     => $job['name'],
          'cta'     => [$url, $label],
          'note'    => 'This is your own private link. Best not to forward it on.',
          'replyto' => 'info@wallabyhomes.com',
        ]);
        if ($sent){
          log_activity($job, 'send', 'Sent the portal link to ' . ($name !== '' ? $name : $to), 'You');
          save_job($job);
          $ok('Sent to ' . ($name !== '' ? $name : $to) . ' at ' . $to . '.');
        } else {
          $ok('That one could not be sent just now. Try once more, and if it keeps failing tell Claude.');
        }
      }
      header('Location: admin.php?job=' . urlencode($job['slug']) . '&tab=share'); exit;
    }
    if ($act === 'group_send'){
      // EM1 (Winston, 9 Dec 2026): a typed subject, or "Project update - <job>"; each person's own full link (never a
      // placeholder; anyone without a working link stops the send); a document can go with it; and nothing is sent
      // until he has confirmed the list of names.
      $subject = trim(mb_substr((string)($_POST['subject'] ?? ''), 0, 160));
      $message = trim(mb_substr((string)($_POST['message'] ?? ''), 0, 6000));
      if ($message === ''){ $ok('Write the message before sending. Nothing was sent.'); }
      elseif (!function_exists('em1_group_people')){ $ok('The send is switched off. Nothing was sent.'); }
      elseif (($_POST['em1_ok'] ?? '') !== '1'){ $ok('Nothing was sent. Press Send update again and confirm who it goes to.'); }
      else {
        if ($subject === '') $subject = 'Project update - ' . $job['name'];
        [$people, $nolink, $noemail] = em1_group_people($job, $_POST);
        [$doc, $docWhy] = em1_doc($job, (string)($_POST['doc'] ?? ''));
        if ($nolink){ $ok('Nothing was sent. No working portal link for: ' . implode(', ', $nolink) . '. Ask Claude or Web Developer to check this job\'s links.'); }
        elseif ($docWhy !== ''){ $ok('Nothing was sent. ' . $docWhy); }
        elseif (!$people){ $ok('Nobody with a saved email was ticked, so nothing was sent.'); }
        else {
          $bd = job_brand($job);
          $f1 = function_exists('tc1_first') ? tc1_first((string)($job['client'] ?? '')) : '';
          $sent = 0; $names = []; $failed = [];
          foreach ($people as $p){
            // each client after Client 1 gets the same words, with "Hi <their own first name>,"
            $sw = ($p['client'] && $p['first'] !== '' && $f1 !== '' && function_exists('tc1_swap_hi')) ? fn($x) => tc1_swap_hi($x, $f1, $p['first']) : fn($x) => $x;
            $lead = $p['client'] ? 'Everything for your project lives in the portal - documents, updates and messages.' : (!empty($p['insp']) ? 'The documents for this project that are set aside for you are on the permitting page.' : 'Everything for this project lives in the portal - documents, key dates and messages.');   // RL1: the inspector page has no key dates or messages
            $plain = $sw($message) . ($doc ? "\n\nAttached: " . $doc['label'] : '') . "\n\n" . $lead . "\nOpen your page: " . $p['url'] . "\n\nJob: " . $job['name'];
            $o = ['to' => $p['email'], 'heading' => $bd['name'], 'sub' => 'Project update - ' . $job['name'],
                  'intro' => $sw($message) . ($doc ? "\n\nAttached: " . $doc['label'] : ''), 'cta' => [$p['url'], $p['client'] ? 'Open your project portal' : (!empty($p['insp']) ? 'Open the permitting page' : 'Open the project portal')],
                  'note' => $lead . ' This is your personal link; it opens straight to your page.',
                  'replyto' => 'info@wallabyhomes.com'];
            if ($doc){ $o['attach'] = $doc['path']; $o['attach_name'] = $doc['name']; $o['attach_type'] = $doc['type']; }
            $r = portal_notify($sw($subject), $plain, $o);
            if ($r === false){ $failed[] = $p['name']; continue; }
            $sent++; $names[] = $p['label'];
          }
          if ($sent){
            // EM1 review B1: written under the job's lock on the newest copy (sending can take a while with a file
            // attached; a stale save here would wipe anything a client wrote meanwhile)
            $row = ['subject' => $subject, 'body' => $message, 'date' => date('M j, Y g:i A'), 'count' => $sent, 'to' => $names, 'kind' => 'update'];
            if ($doc) $row['doc'] = $doc['label'];
            if ($failed) $row['failed'] = $failed;
            em1_log_send($job['slug'], $row, 'Sent update "' . $subject . '" to ' . $sent . ' recipient' . ($sent > 1 ? 's' : '') . ($doc ? ', with ' . $doc['label'] : ''));
            $job = load_job($job['slug']) ?: $job;
          }
          $msg = $sent ? 'Update sent to ' . implode(', ', $names) . '.' : 'Nothing was sent.';
          if ($failed) $msg .= ' The mail server refused: ' . implode(', ', $failed) . '.';
          if ($noemail) $msg .= ' No saved email (not sent): ' . implode(', ', $noemail) . '.';
          $ok($msg);
        }
      }
    }
    // add people already used on other jobs (or saved in the roster)
    if ($act === 'team_add_people' || $act === 'team_add_roster'){
      // team_add_roster is the old name - kept so an old open tab still works
      $keys = (array)($_POST['keys'] ?? $_POST['ids'] ?? []);
      $job['team'] ??= [];
      $dir = []; foreach (people_directory() as $p) $dir[$p['key']] = $p;
      $added = []; $skipped = []; $blockedN = [];
      foreach ($keys as $k){
        $p = $dir[$k] ?? null;
        // an old tab posts bare roster ids
        if (!$p && $k !== '') $p = $dir['r:' . $k] ?? null;
        if (!$p) continue;
        if (function_exists('partner_team_block') && partner_team_block($p['roster_id'] ?? '', $p['email'] ?? '')){ $blockedN[] = $p['name']; continue; }   // v1.7: never an Unapproved partner
        if (team_has_person($job, $p)){ $skipped[] = $p['name']; continue; }
        // picking a one-off promotes them into the saved list, so from now on
        // they carry a roster id and edits sync across jobs
        $m = ($p['roster_id'] !== '') ? roster_get($p['roster_id']) : null;
        if (!$m) $m = roster_upsert(['name'=>$p['name'], 'role'=>$p['role'],
                       'company'=>$p['company'], 'phone'=>$p['phone'], 'email'=>$p['email']]);
        $entry = team_entry_from_roster($m);
        $g = function_exists('rl1_guess') ? rl1_get(rl1_guess($m['role'] ?? '')) : null;   // RL1: the role their trade suggests; change it on their card
        if ($g){ $entry['role_id'] = $g['id']; if (trim((string)($entry['role'] ?? '')) === '') $entry['role'] = $g['name']; }
        $job['team'][] = $entry;
        $added[] = $m['name'] . ($g ? ' (' . $g['name'] . ')' : '');
      }
      $unMsg = $blockedN ? ' Not added, Unapproved: ' . implode(', ', $blockedN) . '.' : '';   // v1.7
      if ($added){
        save_job($job);
        $msg = 'Added to the team: ' . implode(', ', $added) . '.';
        if ($skipped) $msg .= ' Already on this job: ' . implode(', ', $skipped) . '.';
        $ok($msg . $unMsg);
      } elseif ($blockedN){
        $ok(trim($unMsg));
      } elseif ($skipped){
        $ok('Already on this job: ' . implode(', ', $skipped) . '. Nothing to add.');
      } else { $ok('Nobody was selected. Tick the people you want, then add.'); }
    }    if ($act === 'team_upd'){
      $i = (int)($_POST['i'] ?? -1);
      if (isset($job['team'][$i])){
        $n = trim(mb_substr($_POST['name'] ?? '', 0, 80));
        if ($n !== '') $job['team'][$i]['name'] = $n;
        $job['team'][$i]['role'] = trim(mb_substr($_POST['role'] ?? '', 0, 80));
        $rlSay = '';
        if (is_string($_POST['role_id'] ?? null) && function_exists('rl1_get')){   // RL1: the role decides their page, uploads and team emails
          $rid = $_POST['role_id']; $had = (string)($job['team'][$i]['role_id'] ?? ''); $rr = rl1_get($rid);
          $pgBefore = rl1_page($job['team'][$i]);   // team, inspector or none
          if ($rid === '' && $had === '') { /* still no role */ }
          elseif ($rr && (empty($rr['off']) || $rid === $had)) $job['team'][$i]['role_id'] = $rid;
          $cur = rl1_member_role($job['team'][$i]);
          if ($cur && !empty($cur['missing'])) $cur = null;   // a missing role never names the card or the message
          if ($cur && $job['team'][$i]['role'] === '') $job['team'][$i]['role'] = $cur['name'];
          if ($cur && $rid !== $had) $rlSay = ' ' . $job['team'][$i]['name'] . ' is now ' . $cur['name'] . ' (' . RL1_PAGES[$cur['page']] . ').'
            . ($pgBefore !== $cur['page'] ? ($cur['page'] === 'inspector' ? ' They open the inspector page now, with their own link.' . ($pgBefore === 'team' ? ' The team page is closed to them.' : '') : ' They open the team page now.' . ($pgBefore === 'inspector' ? ' The inspector page is closed to them.' : '')) : '');
        }
        $job['team'][$i]['company'] = trim(mb_substr($_POST['co'] ?? '', 0, 120));
        $job['team'][$i]['phone'] = trim(mb_substr($_POST['phone'] ?? '', 0, 40));
        $em = trim($_POST['email'] ?? '');
        $job['team'][$i]['email'] = ($em !== '' && filter_var($em, FILTER_VALIDATE_EMAIL)) ? $em : '';
        save_job($job); $ok('Team member updated.' . $rlSay . ($em !== '' && $job['team'][$i]['email'] === '' ? ' (The email did not look right, so it was not saved.)' : ''));
      }
    }
    if ($act === 'team_del'){
      $i = (int)($_POST['i'] ?? -1);
      if (isset($job['team'][$i])){
        $nm = $job['team'][$i]['name'];
        array_splice($job['team'], $i, 1); save_job($job);
        $ok($nm . ' removed from the team. Their uploads stay on the job.');
      }
    }
    if ($act === 'team_reply'){
      $t = trim($_POST['reply'] ?? '');
      if ($t !== ''){
        $job['teammsgs'] ??= [];
        $job['teammsgs'][] = ['text'=>mb_substr($t, 0, 3000), 'name'=>'', 'date'=>date('M j, Y g:i A'), 'from'=>'owner'];
        $job['team_seen_n'] = count($job['teammsgs']);
        save_job($job);
        $bb = job_brand($job);
        $tUrl = PORTAL_BASE_URL . '/' . $job['slug'] . '?t=' . ($job['teamkey'] ?? '');
        $sent = portal_notify_team($job,
          'Team note from ' . $bb['name'] . ' - ' . $job['name'],
          "New note on the team portal.\n\nJob: {$job['name']}\nFrom: " . $bb['name'] . "\n\n" . $t . "\n\nOpen the team page: $tUrl",
          [
            'heading' => $bb['name'],
            'sub' => 'New note for the project team',
            'rows' => ['Job' => $job['name'], 'Sent' => date('M j, Y g:i A')],
            'message' => $t,
            'cta' => [$tUrl, 'Open the team page'],
          ]);
        $ok('Note posted to the team page.' . ($sent ? " Emailed to $sent team member" . ($sent > 1 ? 's' : '') . '.' : ' (No team emails saved yet, so nobody was emailed.)'));
      } else { $ok('Type the note first.'); }
    }
    if ($act === 'tmsg_del'){
      $i = (int)($_POST['i'] ?? -1);
      if (isset($job['teammsgs'][$i])){ array_splice($job['teammsgs'], $i, 1); save_job($job); $ok('Team note removed.'); }
    }

    if ($act === 'msg_del'){
      $i = (int)($_POST['i'] ?? -1);
      if (isset($job['messages'][$i])){ array_splice($job['messages'], $i, 1); save_job($job); $ok('Message removed.'); }
    }

    if ($act === 'send_del'){
      $i = (int)($_POST['i'] ?? -1);
      if (isset($job['sends'][$i])){ array_splice($job['sends'], $i, 1); save_job($job); $ok('Removed that entry from the sent history.'); }
    }

    if ($act === 'msg_reply'){
      $t = trim($_POST['reply'] ?? '');
      if ($t !== ''){
        $job['messages'] ??= [];
        $__msg = ['text'=>mb_substr($t, 0, 3000), 'name'=>'', 'date'=>date('M j, Y g:i A'), 'from'=>'owner', 're'=>trim(mb_substr($_POST['re'] ?? '', 0, 120))];
        if (function_exists('wmsg_attach')) $__msg = wmsg_attach($job, $__msg, (string)($_POST['doc'] ?? ''));  // v2.7
        if (function_exists('mc1_msg_stamp')) $__msg = mc1_msg_stamp($job, $__msg, $_POST);   // MC1: the clients ticked get it, and it says who
        $job['messages'][] = $__msg;
        $job['msgs_seen_n'] = count($job['messages']);
        save_job($job);
        $bb = job_brand($job);
        $cUrl = PORTAL_BASE_URL . '/' . $job['slug'] . '?k=' . $job['clientkey'];
        $mailed = portal_notify_client($job,
          'New message about your project - ' . $job['name'],   // EM1: Winston's words
          "You have a new message on your project page.\n\nProject: {$job['name']}\n\n" . $t . "\n\nRead and reply here: $cUrl",
          [
            'heading' => $bb['name'],
            'sub' => 'New message about your project',
            'rows' => ['Project' => $job['name'], 'Sent' => date('M j, Y g:i A')],
            'message' => $t,
            'cta' => [$cUrl, 'Open your project page'],
            'note' => 'You can reply right on your project page.',
          ]);
        if (function_exists('ct1_office_wrote')) ct1_office_wrote($job, $t, !empty($_POST['ct1_now']));   // CT1: a text to the clients (Urgent: at once)
        // v2.7: write down what actually happened, so it can be checked later instead of guessed at.
        if (function_exists('mc1_record_locked') && mc1_record_locked($job, $mailed, function_exists('tc1_emails_text') && tc1_has2($job) ? tc1_emails_text($job) : (string)($job['client_email'] ?? ''))){ /* MC1.2: written under the job's lock on a fresh copy, so a client's "opened" made meanwhile is kept */ }
        else
        if (function_exists('wmsg_record')){ wmsg_record($job, count($job['messages']) - 1, $mailed, function_exists('tc1_emails_text') && tc1_has2($job) ? tc1_emails_text($job) : (string)($job['client_email'] ?? '')); save_job($job); }   // TC1: both addresses
        // EM1: the client message goes in Sent history too, with who it was emailed to (after the record step above,
        // under the job's lock; review S1)
        if ($mailed && function_exists('em1_log_send')){ $__to = em1_msg_names($job, $__msg); em1_log_send($job['slug'], ['subject' => 'New message about your project - ' . $job['name'], 'body' => $t, 'count' => count($__to), 'to' => $__to, 'kind' => 'message'] + (!empty($__msg['doc']['label']) ? ['doc' => (string)$__msg['doc']['label']] : [])); }
        if (function_exists('mc1_reply_flash') && ($mc1F = mc1_reply_flash($job, $mailed)) !== '') $ok($mc1F); else   // MC1
        $ok($mailed
          ? 'Sent. It is on their page and emailed to ' . (function_exists('tc1_emails_text') && tc1_has2($job) ? tc1_emails_text($job) : trim((string)($job['client_email'] ?? ''))) . '. You will get an email when they open it.'
          : 'Posted to their page but NOT emailed - this job has no client email on it, so they have no way of knowing it is there. Add it on Job details.');
      } else { $ok('Type a reply first.'); }
      $redir .= '#msgs';
      if (function_exists('ms1_back') && ($ms1b = ms1_back($job, $_POST)) !== '') $redir = $ms1b;   // MS1: sent from the Overview or the Messages page
    }

    if ($act === 'job_delete' && ($_POST['sure'] ?? '') === 'yes'){
      require_cap('delete_job');   // refuses server-side, not just a greyed button
      portal_trash(DATA_DIR . '/' . $job['slug']);
      save_jobs_index(array_diff(jobs_index(), [$job['slug']]));
      $_SESSION['wp_flash'] = 'Job deleted. A hidden copy is kept on the server for a while - ask Claude to restore it if this was a mistake.';
      header('Location: admin.php'); exit;
    }

    // ----- schedule -----
    if ($act === 'sched_add'){
      $t = trim($_POST['title'] ?? '');
      if ($t !== ''){
        $ms = !empty($_POST['milestone']);
        $job['schedule'][] = ['title'=>$t, 'who'=>trim($_POST['who'] ?? ''), 'when'=>trim($_POST['when'] ?? ''),
          'note'=>trim($_POST['note'] ?? ''), 'status'=>in_array($_POST['status'] ?? '', ['done','now','next','todo']) ? $_POST['status'] : 'next',
          'milestone'=>$ms, 'start'=>trim($_POST['start'] ?? ''), 'end'=>$ms ? '' : trim($_POST['end'] ?? '')];
        save_job($job); $ok('Added to the schedule: ' . $t);
      } else { $ok('Type what\'s happening first, then tap Add.'); }
    }
    if ($act === 'sched_update'){
      $i = (int)($_POST['i'] ?? -1);
      if (isset($job['schedule'][$i])){
        $ms = !empty($_POST['milestone']);
        $job['schedule'][$i]['title'] = trim($_POST['title'] ?? $job['schedule'][$i]['title']);
        $job['schedule'][$i]['who'] = trim($_POST['who'] ?? '');
        $job['schedule'][$i]['when'] = trim($_POST['when'] ?? '');
        $job['schedule'][$i]['note'] = trim($_POST['note'] ?? '');
        $job['schedule'][$i]['milestone'] = $ms;
        $job['schedule'][$i]['start'] = trim($_POST['start'] ?? '');
        $job['schedule'][$i]['end'] = $ms ? '' : trim($_POST['end'] ?? '');
        if (in_array($_POST['status'] ?? '', ['done','now','next','todo'])) $job['schedule'][$i]['status'] = $_POST['status'];
        unset($job['schedule'][$i]['quiet']);   // API1: saved by a person, so it now texts like any other row
        save_job($job); $ok('Schedule updated.');
      }
    }
    if ($act === 'sched_del'){
      $i = (int)($_POST['i'] ?? -1);
      if (isset($job['schedule'][$i])){ array_splice($job['schedule'], $i, 1); save_job($job); $ok('Schedule item removed.'); }
    }
    if ($act === 'sched_move'){
      $i = (int)($_POST['i'] ?? -1); $d = ($_POST['dir'] ?? '') === 'up' ? -1 : 1; $j2 = $i + $d;
      if (isset($job['schedule'][$i], $job['schedule'][$j2])){
        [$job['schedule'][$i], $job['schedule'][$j2]] = [$job['schedule'][$j2], $job['schedule'][$i]];
        save_job($job);
      }
    }

    // ----- client page layout (2026-09-07) -----
    if ($act === 'cl_move' && function_exists('client_layout_move')){
      $job['client_layout'] = client_layout_move($job, (string)($_POST['key'] ?? ''), (string)($_POST['dir'] ?? 'down'));
      save_job($job);
    }
    if ($act === 'cl_order' && function_exists('client_layout_from_post')){
      $job['client_layout'] = client_layout_from_post($_POST['order'] ?? '');
      save_job($job); $ok('Client page order saved.');
    }
    if ($act === 'cl_note'){
      $t = trim(mb_substr((string)($_POST['text'] ?? ''), 0, 1200));
      if ($t === ''){ unset($job['client_note']); save_job($job); $ok('Pinned note removed.'); }
      else {
        $job['client_note'] = ['text'=>$t, 'by'=>function_exists('user_first_name') && user_first_name() !== '' ? user_first_name() : 'Winston', 'date'=>date('M j, Y')];
        log_activity($job, 'note', 'Pinned note on the client page updated', function_exists('portal_actor_name') ? portal_actor_name() : '');
        save_job($job); $ok('Pinned note saved. It sits at the top of the client page' . (!empty($_POST['notify']) ? ' and the client has been emailed.' : '.'));
        if (!empty($_POST['notify']) && function_exists('mc1_pick_post')) mc1_pick_post($job, $_POST);   // MC1: the clients ticked
        if (!empty($_POST['notify']) && function_exists('portal_notify_client')) portal_notify_client($job, 'A note from ' . ($b['name'] ?? 'Wallaby'), $t);
      }
    }

    // ----- contracts -----
    if (strpos($act, 'c_') === 0){
      $cmsg = contract_ui_handle($job, $act);
      if ($cmsg !== '') $ok($cmsg);
    }

    // ----- sections -----
    if ($act === 'sec_add'){
      $n = trim(mb_substr((string)($_POST['name'] ?? ''), 0, 80));
      if ($n !== ''){
        $job['sections'][] = ['id'=>bin2hex(random_bytes(4)), 'name'=>$n, 'items'=>[], 'shown'=>'show'];
        // v1.7.2: a suggested section brings its usual audience with it (client / team / permit)
        $sv = (string)($_POST['vis'] ?? '');
        if (in_array($sv, ['client', 'team', 'permit'], true)) $job['sections'][count($job['sections']) - 1]['vis'] = $sv;
        save_job($job); $ok('Section added: ' . $n);
      }
    }
    $sec_i = null;
    if (isset($_POST['sec'])){
      foreach ($job['sections'] as $k=>$s) if ($s['id'] === $_POST['sec']) { $sec_i = $k; break; }
    }
    if ($sec_i !== null){
      if ($act === 'sec_rename'){
        $n = trim($_POST['name'] ?? '');
        if ($n !== ''){ $job['sections'][$sec_i]['name'] = $n; save_job($job); $ok('Section renamed.'); }
      }
      if ($act === 'sec_vis'){
        $newVis = in_array($_POST['vis'] ?? '', ['client','permit','team','owner']) ? $_POST['vis'] : 'all';
        $oldVis = $job['sections'][$sec_i]['vis'] ?? 'all';
        // Only the owner may mark a section internal, or unmark one.
        if (($newVis === 'owner' || $oldVis === 'owner') && !user_can('see_internal')){
          require_cap('see_internal');
        }
        $bad = [];
        if ($newVis !== $oldVis && ($newVis === 'owner' || $oldVis === 'owner')){
          $bad = sec_relocate_files($job['slug'], $job['sections'][$sec_i], $newVis === 'owner');
        }
        if ($bad){
          // Refuse rather than mark it internal while the files are still public.
          $ok('Nothing changed. These files could not be moved, so the section was left as it was: ' . implode(', ', $bad));
        } else {
          $job['sections'][$sec_i]['vis'] = $newVis;
          save_job($job);
          $ok($newVis === 'owner'
            ? 'Saved. This section is now internal - only you can see it, and its files have been moved off the website.'
            : ($oldVis === 'owner'
               ? 'Saved. This section is no longer internal, and its files are back with the rest of the job.'
               : 'Visibility saved.'));
        }
      }
      if ($act === 'sec_sort'){
        $m = $_POST['sort'] ?? 'new';
        $job['sections'][$sec_i]['sort'] = in_array($m, ['new','old','az'], true) ? $m : 'new';
        save_job($job);
        $ok(['new'=>'Files in this section now show newest first.', 'old'=>'Files in this section now show oldest first.', 'az'=>'Files in this section are now in A to Z order.'][$job['sections'][$sec_i]['sort']]);
      }
      if ($act === 'sec_shown'){
        $newShown = ($_POST['shown'] ?? '') === 'hide' ? 'hide' : 'show';
        $job['sections'][$sec_i]['shown'] = $newShown;
        save_job($job);
        $ok($newShown === 'hide'
          ? 'Saved. This section is hidden on the client and team pages, even if it has files.'
          : 'Saved. This section is shown on the client and team pages, even with no files yet.');
      }
      if ($act === 'item_sigreq'){
        $i = (int)($_POST['i'] ?? -1);
        if (isset($job['sections'][$sec_i]['items'][$i]) && empty($job['sections'][$sec_i]['items'][$i]['approval'])){
          if (empty($job['sections'][$sec_i]['items'][$i]['sig_req'])){
            $job['sections'][$sec_i]['items'][$i]['sig_req'] = true;
            if (function_exists('mc1_sigreq_signers') && empty($job['sections'][$sec_i]['items'][$i]['contract']) && ($mc1S = mc1_sigreq_signers($job, $_POST))){ $job['sections'][$sec_i]['items'][$i]['signers'] = $mc1S; $job['sections'][$sec_i]['items'][$i]['approvals'] = []; }   // MC1: each person ticked signs their own line
            $note = trim(mb_substr($_POST['note'] ?? '', 0, 600));
            if ($note !== '') $job['sections'][$sec_i]['items'][$i]['sig_note'] = $note;
            else unset($job['sections'][$sec_i]['items'][$i]['sig_note']);
            $iit = $job['sections'][$sec_i]['items'][$i];
            $ilbl = $iit['label'] ?: $iit['file'];
            $bb = job_brand($job);
            $cUrl = PORTAL_BASE_URL . '/' . $job['slug'] . '?k=' . $job['clientkey'];
            $mailed = portal_notify_client($job,
              'Your approval is requested - ' . $job['name'],
              "Please review and approve a document on your project page.\n\nProject: {$job['name']}\nDocument: $ilbl\n" . ($note !== '' ? "\n$note\n" : '') . "\nReview and sign here: $cUrl",
              [
                'heading' => $bb['name'],
                'sub' => 'Your approval is requested',
                'rows' => ['Project'=>$job['name'], 'Document'=>$ilbl],
                'message' => $note !== '' ? $note : null,
                'cta' => [$cUrl, 'Review and approve'],
                'note' => 'You can sign right on the page with your finger or mouse.',
              ]);
            log_activity($job, 'approval', 'You requested client approval on ' . $ilbl, 'You');
            if (function_exists('mc1_sigreq_flash') && ($mc1F = mc1_sigreq_flash($job)) !== '') $ok($mc1F); else   // MC1: says who was emailed
            $ok('Approval requested. The client now sees a sign-off box under this document on their page' . ($mailed ? ', and they were emailed a link to it.' : '. No client email is saved for this job, so nothing was emailed. Add the client email under Client details and they will get the request by email too.'));
          } else {
            unset($job['sections'][$sec_i]['items'][$i]['sig_req']);
            unset($job['sections'][$sec_i]['items'][$i]['sig_note']);
            if (function_exists('mc1_on_job') && mc1_on_job($job) && empty($job['sections'][$sec_i]['items'][$i]['contract'])) unset($job['sections'][$sec_i]['items'][$i]['signers'], $job['sections'][$sec_i]['items'][$i]['approvals']);   // MC1
            $ok('Approval request removed.');
          }
          save_job($job);
        }
      }
      if ($act === 'item_sigclear' && ($_POST['sure'] ?? '') === 'yes'){
        $i = (int)($_POST['i'] ?? -1);
        if (isset($job['sections'][$sec_i]['items'][$i]['approval'])){
          $sf = $job['sections'][$sec_i]['items'][$i]['approval']['sig'] ?? '';
          if ($sf !== '') @unlink(sec_files_dir($job['slug'], $job['sections'][$sec_i]) . '/' . basename($sf));
          unset($job['sections'][$sec_i]['items'][$i]['approval']);
          unset($job['sections'][$sec_i]['items'][$i]['sig_req']);
          unset($job['sections'][$sec_i]['items'][$i]['sig_note']);
          if (function_exists('mc1_on_job') && mc1_on_job($job) && empty($job['sections'][$sec_i]['items'][$i]['contract'])) unset($job['sections'][$sec_i]['items'][$i]['signers'], $job['sections'][$sec_i]['items'][$i]['approvals']);   // MC1
          save_job($job); $ok('Approval cleared.');
        }
      }
      if ($act === 'sec_move'){
        $dm = $_POST['dir'] ?? '';
        if ($dm === 'top' || $dm === 'bottom'){
          $s = $job['sections'][$sec_i];
          array_splice($job['sections'], $sec_i, 1);
          if ($dm === 'top') array_unshift($job['sections'], $s); else $job['sections'][] = $s;
          save_job($job); $ok('Section moved to the ' . $dm . '. The crew and client pages follow this order.');
        } else {
          $d = $dm === 'up' ? -1 : 1; $j2 = $sec_i + $d;
          if (isset($job['sections'][$j2])){
            [$job['sections'][$sec_i], $job['sections'][$j2]] = [$job['sections'][$j2], $job['sections'][$sec_i]];
            save_job($job);
          }
        }
      }
      if ($act === 'sec_del' && ($_POST['sure'] ?? '') === 'yes'){
        require_cap('delete_file');   // a section takes its uploaded files with it
        if (!empty($job['sections'][$sec_i]['std'])){ $ok('That is one of the standard folders every job has, so it cannot be deleted. Rename it or hide it instead.'); header('Location: ' . $redir); exit; }   // CX1
        $dir = sec_files_dir($job['slug'], $job['sections'][$sec_i]);
        foreach ($job['sections'][$sec_i]['items'] as $it){
          portal_trash("$dir/" . $it['file']);
          if (!empty($it['thumb'])) portal_trash("$dir/" . $it['thumb']);
        }
        array_splice($job['sections'], $sec_i, 1); save_job($job);
        $ok('Section deleted. Its files are kept in a hidden holding area for a while - ask Claude to restore them if this was a mistake.');
        $redir = "admin.php?job=" . urlencode($job['slug']);
      }
      if ($act === 'upload'){
        $secHere = $job['sections'][$sec_i];
        if (sec_is_internal($secHere)) require_cap('see_internal');
        $dir = sec_files_dir($job['slug'], $secHere);
        if (!is_dir($dir)) mkdir($dir, sec_is_internal($secHere) ? 0700 : 0755, true);
        $errs = []; $saved = 0;
        if (!empty($_FILES['files'])){
          $F = $_FILES['files'];
          $n = is_array($F['name']) ? count($F['name']) : 0;
          for ($k=0; $k<$n; $k++){
            if ($F['error'][$k] === UPLOAD_ERR_NO_FILE) continue;
            $orig = $F['name'][$k];
            if ($F['error'][$k] !== UPLOAD_ERR_OK){ $errs[] = "$orig: upload failed (file may be over the server size limit)"; continue; }
            $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
            if (!in_array($ext, PORTAL_ALLOWED_EXT)){ $errs[] = "$orig: file type .$ext not allowed"; continue; }
            if ($F['size'][$k] > PORTAL_MAX_UPLOAD_MB * 1048576){ $errs[] = "$orig: bigger than " . PORTAL_MAX_UPLOAD_MB . " MB"; continue; }
            $base = preg_replace('/\.[^.]+$/', '', clean_filename($orig));
            $try = stored_filename($dir, $orig);
            if (!move_uploaded_file($F['tmp_name'][$k], "$dir/$try")){ $errs[] = "$orig: could not save"; continue; }
            @chmod("$dir/$try", 0644);
            $item = ['file'=>$try, 'label'=>trim($_POST['label'] ?? '') ?: preg_replace('/[-_]+/',' ', $base),
                     'rev'=>trim($_POST['rev'] ?? ''), 'date'=>date('M j, Y'), 'ts'=>time(),
                     'size'=>filesize("$dir/$try"), 'type'=>item_kind($ext)];
            $th = make_thumb($dir, $try);
            if ($th) $item['thumb'] = $th;
            $job['sections'][$sec_i]['items'][] = $item;
            $saved++;
          }
          if ($saved) log_activity($job, 'upload', 'You uploaded ' . $saved . ' file' . ($saved>1?'s':'') . ' to '
            . (sec_is_internal($job['sections'][$sec_i]) ? 'a section' : ($job['sections'][$sec_i]['name'] ?? 'a section')), 'You');
          save_job($job);
        }
        if ($errs) $_SESSION['wp_flash'] = implode(' / ', $errs);
        elseif ($saved) $_SESSION['wp_flash'] = $saved . ' file' . ($saved > 1 ? 's' : '') . ' uploaded to "' . $job['sections'][$sec_i]['name'] . '".';
        else $_SESSION['wp_flash'] = 'No file was chosen. Tap the upload box, pick your files, then hit Upload.';
      }
      if ($act === 'item_cx' && function_exists('cx_item_save')){   // CX1: contract details on a file
        $okMsg = cx_item_save($job, $sec_i, (int)($_POST['i'] ?? -1));   // CX1
        save_job($job); $ok($okMsg);   // CX1
      }   // CX1
      if ($act === 'item_update'){
        $i = (int)($_POST['i'] ?? -1);
        if (isset($job['sections'][$sec_i]['items'][$i])){
          $job['sections'][$sec_i]['items'][$i]['label'] = trim($_POST['label'] ?? '');
          $job['sections'][$sec_i]['items'][$i]['rev'] = trim($_POST['rev'] ?? '');
          save_job($job); $ok('File details saved.');
        }
      }
      // PH2: the Rotate button - a quarter turn to the right, and a fresh preview. All of it under the job lock, on the
      // newest copy of the job, so a crew photo or a client approval that lands meanwhile is never lost.
      if ($act === 'item_rotate' && function_exists('photo_turn_item')){
        if (sec_is_internal($job['sections'][$sec_i])) require_cap('see_internal');
        $rI = (int)($_POST['i'] ?? -1); $rFile = (string)($_POST['file'] ?? ''); $rSec = (string)$job['sections'][$sec_i]['id'];
        $rMsg = ''; $rOld = ''; $rDir = '';
        $rDone = job_update($job['slug'], function(&$j) use ($rI, $rFile, $rSec, &$rMsg, &$rOld, &$rDir){
          $si = null; foreach ((array)($j['sections'] ?? []) as $k => $s9) if ((string)($s9['id'] ?? '') === $rSec){ $si = $k; break; }
          $it = $si !== null ? ($j['sections'][$si]['items'][$rI] ?? null) : null;
          if (!is_array($it) || ($it['file'] ?? '') !== $rFile){ $rMsg = 'That photo moved or changed since the page was drawn, so nothing was turned. Try again.'; return false; }
          $rDir = sec_files_dir($j['slug'], $j['sections'][$si]);
          $r = photo_turn_item($rDir, $it);
          if (!$r[0]){ $rMsg = $r[1]; return false; }
          $j['sections'][$si]['items'][$rI] = $r[1];
          $rOld = ($r[2] !== '' && $r[2] !== ($r[1]['thumb'] ?? '')) ? $r[2] : '';
          // an Internal-only folder's file names never go in the activity (staff read it), as the upload line does
          log_activity($j, 'upload', sec_is_internal($j['sections'][$si]) ? 'You turned a photo in an internal folder' : 'You turned a photo a quarter turn: ' . (($it['label'] ?? '') !== '' ? $it['label'] : $it['file']));
          $rMsg = 'Photo turned a quarter turn to the right. Press Rotate again to keep turning it.';
          return true;
        });
        if ($rDone === null && str_starts_with($rMsg, 'Photo turned')) $rMsg = 'The photo was turned, but the job could not be saved. Press Rotate again, or tell Claude.';
        if ($rDone !== null && $rOld !== '' && $rDir !== '') @unlink($rDir . '/' . basename($rOld));   // the old preview: deleted, never moved into the web data folder
        $ok($rMsg !== '' ? $rMsg : 'The photo could not be turned. Try again.');
      }
      if ($act === 'item_del'){
        require_cap('delete_file');   // refuses server-side, not just a greyed button
        $i = (int)($_POST['i'] ?? -1);
        if (isset($job['sections'][$sec_i]['items'][$i])){
          $it = $job['sections'][$sec_i]['items'][$i];
          $dir = sec_files_dir($job['slug'], $job['sections'][$sec_i]);
          portal_trash("$dir/" . $it['file']);
          if (!empty($it['thumb'])) portal_trash("$dir/" . $it['thumb']);
          array_splice($job['sections'][$sec_i]['items'], $i, 1); save_job($job); $ok('File deleted. A hidden copy is kept for a while in case you need it back.');
        }
      }
    }
    // owner edited from the team page directory - send them back there, not into the admin
    if (!empty($_POST['return']) && preg_match('#^job\.php\?j=[a-z0-9\-]+#i', $_POST['return'])) $redir = $_POST['return'];
    header("Location: $redir"); exit;
  }
  header('Location: admin.php'); exit;
}

// ---------- views ----------
$csrf = csrf_token();
$flash = $_SESSION['wp_flash'] ?? ''; unset($_SESSION['wp_flash']);

function head_html($title){ ?>
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?=esc($title)?></title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<?php if (is_file(__DIR__ . '/portal_theme.css')) echo '<link rel="stylesheet" href="portal_theme.css?v=' . filemtime(__DIR__ . '/portal_theme.css') . '">'; ?>
<style>
:root{--forest:#1b2a22;--ivory:#f6f2ea;--paper:#fbf9f4;--sand:#ece4d6;--ink:#23271f;--muted:#6b6f64;--line:#e0d8c8;--bronze:#b08850;--gold:#d8b878;--red:#a33b2e}
/* gantt overview (owner) */
.gantt{background:#fff;border:1px solid var(--line);border-radius:14px;overflow:hidden;margin-top:4px}
.gcount{display:flex;align-items:baseline;gap:12px;flex-wrap:wrap;padding:11px 16px;background:#fbf6ee;border-bottom:1px solid var(--line)}
.gcount .gtag{font-size:10px;letter-spacing:1.5px;text-transform:uppercase;color:var(--bronze);border:1px solid rgba(176,136,80,.4);border-radius:20px;padding:3px 9px}
.gcount .gmain{font-size:14px;color:var(--forest)}
.gcount .gmain b{font-family:'Cormorant Garamond',serif;font-size:20px;font-weight:600;color:var(--bronze)}
.gcount .gdate{color:var(--muted);font-size:12.5px}
.gcount .gthen{margin-left:auto;font-size:12px;color:var(--muted)}
.gscroll{overflow-x:auto}
.ggrid{min-width:640px;position:relative}
.gaxis{display:grid;grid-template-columns:180px 1fr;border-bottom:1px solid var(--line)}
.gaxis .gcorner{padding:9px 12px;font-size:10.5px;letter-spacing:1.3px;text-transform:uppercase;color:var(--muted);border-right:1px solid var(--line);align-self:center}
.gmonths{position:relative;height:34px}
.gmo{position:absolute;top:0;bottom:0;display:flex;align-items:center;justify-content:center;font-family:'Cormorant Garamond',serif;font-size:14px;color:var(--forest);border-left:1px solid var(--line)}
.gtrow{display:grid;grid-template-columns:180px 1fr;align-items:center;border-bottom:1px solid #f0ece2;min-height:48px}
.gtrow:last-child{border-bottom:0}
.gtl{padding:7px 12px;border-right:1px solid var(--line);display:flex;align-items:center;gap:9px}
.gic{flex:0 0 auto;width:28px;height:28px;border-radius:50%;border:1.5px solid rgba(176,136,80,.4);background:#fbf7f0;display:flex;align-items:center;justify-content:center;color:var(--bronze)}
.gic svg{width:15px;height:15px;stroke:currentColor;stroke-width:1.6;fill:none;stroke-linecap:round;stroke-linejoin:round}
.gtx .gn{font-size:13px;font-weight:600;color:var(--forest);line-height:1.2}
.gtx .gw{font-size:11px;color:var(--muted);margin-top:1px}
.gtt{position:relative;height:48px}
.gbar{position:absolute;top:50%;transform:translateY(-50%);height:21px;border-radius:11px;overflow:hidden;box-shadow:0 1px 3px rgba(27,42,34,.14)}
.gbar .gfill{position:absolute;inset:0;background:linear-gradient(180deg,#6ba7bd,#3f7d97)}
.gbar .gshim{position:absolute;inset:0;background:linear-gradient(115deg,transparent 40%,rgba(255,255,255,.4) 50%,transparent 60%);transform:translateX(-120%);animation:gshim 3.4s ease-in-out infinite}
@keyframes gshim{0%{transform:translateX(-140%)}60%,100%{transform:translateX(140%)}}
.gbar .glab{position:absolute;inset:0;display:flex;align-items:center;padding:0 9px;font-size:11px;font-weight:600;color:#fff;white-space:nowrap;text-shadow:0 1px 1px rgba(0,0,0,.18)}
.gbar.done .gfill{background:linear-gradient(180deg,#7fb08a,#2c6437)}
.gbar.next{box-shadow:none;border:1.5px dashed #9cc0cf}
.gbar.next .gfill{background:linear-gradient(180deg,#dcebf0,#bcd8e2)}
.gbar.next .glab{color:var(--forest);text-shadow:none}
.gbar.todo{box-shadow:none;border:1.5px dashed var(--bronze)}
.gbar.todo .gfill{background:linear-gradient(180deg,#f7ecd6,#eeddba)}
.gbar.todo .glab{color:#6f4f1c;text-shadow:none}
.gcele{position:absolute;top:50%;transform:translate(-50%,-50%);width:24px;height:24px}
.gcele .gring{position:absolute;inset:0;border-radius:50%;border:2px solid var(--gold);opacity:0;animation:gcring 3.6s ease-out infinite}
.gcele .gchk{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;color:#fff;background:#2c6437;border-radius:50%;box-shadow:0 2px 6px rgba(27,42,34,.3)}
.gcele .gchk svg{width:13px;height:13px;stroke:#fff;stroke-width:2.4;fill:none;stroke-linecap:round;stroke-linejoin:round}
@keyframes gcring{0%,4%{transform:scale(.5);opacity:0}12%{opacity:.9}55%{transform:scale(2.6);opacity:0}100%{opacity:0}}
.goverlay{position:absolute;left:180px;right:0;top:34px;bottom:0;pointer-events:none}
.gtoday{position:absolute;top:-2px;bottom:0;border-left:2px dashed var(--gold)}
.gtoday .gpill{position:absolute;top:-19px;left:-24px;background:var(--gold);color:#3a2c12;font-size:10px;font-weight:600;padding:2px 7px;border-radius:20px;white-space:nowrap}
.gmstone{position:absolute;bottom:5px;transform:translateX(-50%);text-align:center}
.gmstone .gdia{width:13px;height:13px;background:var(--bronze);transform:rotate(45deg);margin:0 auto;box-shadow:0 1px 3px rgba(27,42,34,.25);border:1.5px solid #fff}
.gmstone .gml{font-size:10px;color:var(--forest);font-weight:600;margin-top:5px;white-space:nowrap;background:#fff;padding:1px 5px;border-radius:4px;border:1px solid var(--line)}
.gmstone .gmd{font-size:9px;font-weight:600;color:#7a5a25;background:#f3e3c3;border-radius:20px;padding:1px 6px;margin-top:2px;display:inline-block}
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:'Jost',sans-serif;background:var(--paper);color:var(--ink)}
header.bar{background:var(--forest);color:var(--ivory);padding:12px 18px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
header.bar .t{font-family:'Cormorant Garamond',serif;font-size:20px;font-weight:600;color:var(--ivory);text-decoration:none}
header.bar .t:hover{color:#fff}
header.bar .barnav{display:flex;align-items:center;gap:6px}
header.bar .barnav a{padding:7px 12px;border-radius:9px;line-height:1;white-space:nowrap}
header.bar .barnav a:hover{background:rgba(255,255,255,.12);color:#fff}
header.bar .barnav a.on{background:var(--ivory);color:var(--forest);font-weight:600}
header.bar .barnav button.logout{color:var(--gold);border-color:rgba(216,184,120,.4);margin-left:4px}
.jobctx{background:var(--forest);color:var(--ivory);padding:0 18px 10px;display:flex;align-items:baseline;gap:10px}
.jobctx .back{color:var(--gold);text-decoration:none;font-size:17px;line-height:1}
.jobctx .jn{font-family:'Cormorant Garamond',serif;font-size:19px;font-weight:600}
.jobctx .arch{font-size:11px;color:var(--gold);letter-spacing:1px;font-family:inherit}
.qwarn{background:#fdf1dd;border-left:4px solid var(--gold);color:#5c4410;padding:11px 18px;font-size:14.5px;line-height:1.45}
.qwarn b{color:#7a3b12}
.qwarn a{color:#7a3b12;font-weight:600}
.shell{display:flex;align-items:stretch;min-height:70vh;background:var(--ivory)}
.side{flex:0 0 226px;background:var(--forest);padding:14px 12px 22px;display:flex;flex-direction:column;gap:2px}
.side .sg{color:rgba(255,255,255,.42);font-size:10.5px;font-weight:700;letter-spacing:.11em;text-transform:uppercase;padding:14px 10px 5px}
.side .sg:first-child{padding-top:2px}
.side a{display:flex;align-items:center;gap:10px;color:rgba(255,255,255,.76);text-decoration:none;font-size:14.5px;padding:9px 10px;border-radius:9px;line-height:1.25}
.side a:hover{background:rgba(255,255,255,.11);color:#fff}
.side a.on{background:var(--ivory);color:var(--forest);font-weight:700}
.side .si{flex:0 0 auto;width:18px;text-align:center;font-size:14px}
.side .sl{flex:1;min-width:0}
.side .sc{flex:0 0 auto;background:rgba(255,255,255,.17);color:#fff;border-radius:20px;padding:1px 8px;font-size:11.5px;font-weight:700}
.side a.on .sc{background:var(--sand);color:var(--forest)}
.side .sfoot{margin-top:auto;padding-top:16px;border-top:1px solid rgba(255,255,255,.13)}
.shell > main{flex:1;min-width:0;max-width:none;margin:0;padding:18px 22px 60px}
@media(max-width:820px){
  .shell{display:block}
  .side{flex:none;flex-direction:row;overflow-x:auto;gap:5px;padding:9px 12px;scrollbar-width:none;align-items:center}
  .side::-webkit-scrollbar{display:none}
  .side .sg{display:inline-flex;align-items:center;flex:0 0 auto;font-size:10px;letter-spacing:.08em;opacity:.55;padding:0 4px 0 8px;border-left:1px solid rgba(255,255,255,.15);margin-left:4px}   /* v1.4: keep the group names on a phone */
  .side a{flex:0 0 auto;white-space:nowrap;font-size:13.5px;padding:8px 11px}
  .side .sfoot{margin-top:0;padding-top:0;border-top:0;display:flex;gap:5px;flex:0 0 auto}
  .shell > main{padding:14px 14px 50px}
  header.bar{padding:11px 12px}
  header.bar .t{font-size:17px}
  .jobctx{padding:0 12px 9px}
}

header.bar .t{font-family:'Cormorant Garamond',serif;font-size:20px;font-weight:600}
header.bar a{color:var(--gold);text-decoration:none;font-size:14px}
main{max-width:960px;margin:0 auto;padding:18px 16px 60px}
.tabs{display:flex;gap:6px;flex-wrap:wrap;background:var(--forest);padding:2px 18px 12px}
.tabs a{color:rgba(255,255,255,.72);text-decoration:none;font-size:14.5px;font-weight:500;padding:9px 14px;border-radius:10px}
.tabs a.on{background:var(--ivory);color:var(--forest);font-weight:600}
.tabs a:not(.on):hover{background:rgba(255,255,255,.1);color:#fff}
.tc{display:inline-block;margin-left:7px;background:rgba(0,0,0,.22);border-radius:12px;padding:1px 8px;font-size:12px}
.tabs a.on .tc{background:var(--sand);color:var(--forest)}
.msum{display:flex;gap:10px;flex-wrap:wrap}
.msbox{flex:1;min-width:130px;background:var(--paper);border:1px solid var(--line);border-radius:10px;padding:10px 14px}
.msbox .k{font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.8px}
.msbox .v{font-size:22px;font-weight:600;color:var(--forest);font-family:'Cormorant Garamond',serif;margin-top:2px}
.msbox.paid{background:#eef5ee;border-color:#bcd6bc}.msbox.paid .v{color:#2c6437}
.msbox.bal{background:#fdf6ea;border-color:#e8d5ae}.msbox.bal .v{color:#8a6a3c}
.ct{font-family:'Cormorant Garamond',serif;font-size:20px;color:var(--forest);font-weight:600;margin-bottom:6px}
.mrow{display:flex;gap:12px;padding:10px 0;border-top:1px solid var(--line);align-items:center;flex-wrap:wrap}
.pillpaid{background:#d9ead9;color:#1d4020}
.pilldue{background:#f3e3c3;color:#7a5a25}
.flag{display:inline-block;font-size:11.5px;font-weight:600;border-radius:12px;padding:3px 10px;margin-left:6px}
.flag.msg{background:#f3e3c3;color:#7a5a25}
.flag.sig{background:#dbe7f5;color:#1d4e89}
.flag.due{background:#eef5ee;color:#2c6437}
h2{font-family:'Cormorant Garamond',serif;color:var(--forest);font-size:24px;margin:22px 0 10px}
.card{background:#fff;border:1px solid var(--line);border-radius:14px;padding:16px;margin-bottom:14px;box-shadow:0 1px 3px rgba(27,42,34,.05)}
label{font-size:13px;color:var(--muted);display:block;margin:8px 0 3px}
input[type=text],input[type=password],select,textarea{width:100%;padding:11px 12px;border:1px solid var(--line);border-radius:9px;font:inherit;font-size:16px;background:var(--paper)}
button,.btn{display:inline-block;background:var(--bronze);color:#fff;border:0;border-radius:9px;padding:11px 16px;font:inherit;font-size:15px;font-weight:600;cursor:pointer;text-decoration:none}
button.ghost,.btn.ghost{background:transparent;color:var(--forest);border:1px solid var(--line)}
button.danger{background:var(--red)}
button.small,.btn.small{padding:6px 10px;font-size:13px}
.flash{position:fixed;top:12px;left:50%;transform:translateX(-50%);z-index:999;max-width:92vw;background:#25502a;border:0;color:#fff;border-radius:10px;padding:12px 20px;font-size:15px;font-weight:500;box-shadow:0 4px 18px rgba(27,42,34,.35);animation:flashin .25s ease}
@keyframes flashin{from{opacity:0;transform:translate(-50%,-8px)}to{opacity:1;transform:translate(-50%,0)}}
.dropzone{position:relative;border:1.5px dashed var(--line);border-radius:10px;background:transparent;padding:11px 14px;text-align:left;margin-top:10px}
.dropzone.hover{background:#f3ead9;border-color:var(--bronze)}
.dropzone input[type=file]{position:absolute;inset:0;width:100%;height:100%;opacity:0;cursor:pointer}
.dropzone .dzt{font-weight:500;color:var(--muted);font-size:14px;pointer-events:none}
.dropzone .dzt b{color:var(--bronze);font-weight:600}
.dropzone .dzs{color:var(--muted);font-size:12px;pointer-events:none;display:inline}
.dropzone .dzn{color:var(--bronze);font-weight:600;font-size:13.5px;margin-top:4px;pointer-events:none}
.msg{border-top:1px solid var(--line);padding:10px 0}
.msg .mt{font-size:15px}
.msg .md{font-size:12px;color:var(--muted);margin-top:2px}
.muted{color:var(--muted);font-size:13px}
.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.joblink{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:14px 15px;background:#fff;border:1px solid var(--line);border-radius:12px;margin-bottom:10px;text-decoration:none;color:var(--ink)}
.joblink .n{font-weight:600;color:var(--forest);font-size:17px}
.pill{font-size:11px;letter-spacing:1px;text-transform:uppercase;background:var(--sand);color:var(--forest);border-radius:20px;padding:4px 10px}
/* v1.7: Jobs page - sections, order switch, richer job cards */
.dsort{display:flex;flex-wrap:wrap;justify-content:flex-end;align-items:center;gap:6px;margin:16px 0 -4px;font-size:12.5px;color:var(--muted)}
.dsort a{color:var(--forest);text-decoration:none;border:1px solid var(--line);border-radius:20px;padding:3px 11px;background:#fff}
.dsort a.on{background:var(--forest);color:#fff;border-color:var(--forest)}
details.dsec{margin-top:16px}
details.dsec>summary{list-style:none;cursor:pointer;display:flex;align-items:center;gap:10px;font-family:'Cormorant Garamond',serif;color:var(--forest);font-size:24px;margin:4px 0 10px;user-select:none}
details.dsec>summary::-webkit-details-marker{display:none}
details.dsec>summary .tri{display:inline-block;font-size:13px;color:var(--muted);transition:transform .15s;transform:rotate(-90deg);font-family:system-ui,sans-serif}
details.dsec[open]>summary .tri{transform:none}
details.dsec>summary .cnt{font-family:system-ui,Segoe UI,Roboto,sans-serif;font-size:12px;letter-spacing:1px;background:var(--sand);color:var(--forest);border-radius:20px;padding:3px 10px}
details.dsec>summary .hint{font-family:system-ui,Segoe UI,Roboto,sans-serif;font-size:12.5px;color:var(--muted);font-weight:400;margin-left:auto;text-align:right}
details.dsec>summary .mv{display:inline-flex;gap:2px;margin-left:8px}
details.dsec>summary .hint+.mv{margin-left:8px}
details.dsec>summary:not(:has(.hint)) .mv{margin-left:auto}
details.dsec>summary .mv button{font:inherit;font-size:11px;line-height:1;color:var(--muted);background:#fff;border:1px solid var(--line);border-radius:6px;padding:4px 7px;cursor:pointer;min-height:0;font-family:system-ui,sans-serif}
details.dsec>summary .mv button:hover{color:var(--forest);background:var(--sand)}
details.dsec>summary .mv button:disabled{opacity:.3;cursor:default;background:#fff}
.jc{display:grid;grid-template-columns:auto minmax(0,1fr) auto;grid-template-areas:"p t a" "p l a" "p f a" "u u u";gap:8px 16px;padding:14px 16px;background:#fff;border:1px solid var(--line);border-left:4px solid var(--line);border-radius:12px;margin-bottom:10px;color:var(--ink)}
.jc.st-ready{border-left-color:#c9a24b}.jc.st-sent{border-left-color:#1d4e89}.jc.st-active{border-left-color:#2c6437}.jc.st-late{border-left-color:#a33b2e}
.jc .jt{grid-area:t;display:flex;flex-wrap:wrap;align-items:center;gap:4px 6px}
/* v1.7.5: job photo */
.jc .jp{grid-area:p;display:block;width:96px;height:96px;border-radius:10px;overflow:hidden;background:var(--sand);border:1px solid var(--line);text-decoration:none;align-self:start}
.jc .jp img{width:100%;height:100%;object-fit:cover;display:block}
.jc .jp.none{display:grid;place-items:center;font-family:'Cormorant Garamond',serif;font-size:36px;color:var(--forest);opacity:.55}
.side .sidepic{display:block;margin:0 0 12px;border-radius:10px;overflow:hidden;border:1px solid rgba(255,255,255,.12)}
.side .sidepic img{display:block;width:100%;height:120px;object-fit:cover}
.covb{position:absolute;left:6px;top:6px;font:inherit;font-size:11px;line-height:1;padding:5px 8px;border-radius:14px;border:1px solid rgba(255,255,255,.7);background:rgba(27,42,34,.72);color:#fff;cursor:pointer;min-height:0;opacity:0;transition:opacity .15s}
.covb.on{opacity:1;background:var(--gold);border-color:var(--gold);color:#1b2a22;font-weight:600;cursor:default}
.pgrid .pitem:hover .covb,.item:hover .covb{opacity:1}
.pgrid .pitem{position:relative}.pgrid .pitem form.cov{margin:0}
.item:not(.pitem) form.cov{margin:0 0 0 -2px}.item:not(.pitem) .covb{position:static;opacity:1;background:#fff;color:var(--forest);border-color:var(--line)}
.jc .jt a.n{font-weight:600;color:var(--forest);font-size:17px;text-decoration:none}
.jc .jt a.n:hover{text-decoration:underline}
.jc .jl{grid-area:l;font-size:13px;color:var(--muted);display:flex;flex-wrap:wrap;gap:2px 14px;line-height:1.55}
.jc .jl a{color:var(--forest);text-decoration:none}.jc .jl a:hover{text-decoration:underline}
.jc .jl b{color:var(--ink);font-weight:600}
.jc .jf{grid-area:f;display:flex;flex-wrap:wrap;gap:6px;font-size:12.5px}
.jc .jf span{background:#faf8f3;border:1px solid var(--line);border-radius:8px;padding:3px 9px;color:var(--ink)}
.jc .jf span i{font-style:normal;color:var(--muted)}
.jc .jf span.bad{background:#f6dcd6;border-color:#eec7bf;color:#8a2f22}.jc .jf span.bad i{color:#8a2f22}
.jc .jf span.good{background:#eef5ee;border-color:#cfe3d0;color:#2c6437}.jc .jf span.good i{color:#2c6437}
.jc .jf span.warn{background:#fbf1dc;border-color:#ecd9a7;color:#7a5a25}.jc .jf span.warn i{color:#7a5a25}
.jc .ja{grid-area:a;display:flex;flex-direction:column;align-items:flex-end;gap:6px}
.jc .ja a.pill{text-decoration:none}
.jc .ja .qa{display:flex;gap:6px;flex-wrap:wrap;justify-content:flex-end}
.jc .ja .qa a,.jc .ja .qa button{font:inherit;font-size:12px;color:var(--forest);background:#fff;border:1px solid var(--line);border-radius:20px;padding:4px 10px;text-decoration:none;cursor:pointer;line-height:1.3;min-height:0}
.jc .ja .qa a:hover,.jc .ja .qa button:hover{background:var(--sand)}
.jc .ja .qa form{margin:0;display:inline}
.jc .fu{grid-area:u;display:none;gap:8px;flex-wrap:wrap;align-items:center;background:#faf8f3;border:1px dashed var(--line);border-radius:10px;padding:10px 12px;margin-top:2px}
.jc .fu.on{display:flex}
.jc .fu input[type=date]{font:inherit;font-size:13px;padding:5px 8px;border:1px solid var(--line);border-radius:8px;background:#fff}
.jc .fu input[type=text]{font:inherit;font-size:13px;padding:5px 9px;border:1px solid var(--line);border-radius:8px;background:#fff;flex:1;min-width:160px}
.jc .fu button{font:inherit;font-size:12.5px;padding:5px 12px;border-radius:20px;border:1px solid var(--forest);background:var(--forest);color:#fff;cursor:pointer;min-height:0}
.jc .fu button.ghost{background:#fff;color:var(--forest)}
.jc .fu select{font:inherit;font-size:13px;padding:5px 8px;border:1px solid var(--line);border-radius:8px;background:#fff}
.jc .fu.lost{border-color:#eec7bf;background:#fbf3f1}
.jc.st-notnow{border-left-color:#b08850}.jc .fu.notnow{border-color:#e6d3ae;background:#fbf6ea}.jc .ja .qa button.nnb{color:#7a5a25;border-color:#e6d3ae}   /* v3.1 */.jc .fu button.lostgo{background:#a33b2e;border-color:#a33b2e}
.jc .ja .qa button.won{color:#2c6437;border-color:#cfe3d0}.jc .ja .qa button.lostb{color:#8a2f22;border-color:#eec7bf}
.flag.fu-due{background:#fbf1dc;color:#7a5a25}.flag.fu-late{background:#f6dcd6;color:#8a2f22}.flag.fu-ok{background:#f4efe6;color:#6b6257;font-weight:500}
@media(max-width:640px){.jc{grid-template-columns:auto 1fr;grid-template-areas:"p t" "p l" "f f" "a a" "u u"}.jc .jp{width:64px;height:64px}.jc .ja{flex-direction:row;align-items:center;justify-content:space-between}.jc .ja .qa{justify-content:flex-start}}
.abar{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;background:#fff;color:var(--forest);border:1px solid var(--line);border-left:4px solid var(--forest);border-bottom:1px solid var(--line);font-family:'Cormorant Garamond',serif;font-size:20px;font-weight:600;padding:13px 16px 11px;border-radius:14px 14px 0 0;margin:24px 0 0;letter-spacing:.3px}
.abar .ico{font-size:15px}
.abar .sub{font-family:'Jost',sans-serif;font-size:13px;font-weight:400;color:var(--muted)}
.abar.gold{border-left-color:var(--bronze)}
.abar.blue{border-left-color:#1d4e89}
.abar.gray{border-left-color:#8a8f85}
.abar.purple{border-left-color:#5b4a8a}
.abar + .card{border-top-left-radius:0;border-top-right-radius:0;margin-top:0;border-top:0;border-left:4px solid var(--forest)}
.abar.gold + .card{border-left-color:var(--bronze)}
.abar.blue + .card{border-left-color:#1d4e89}
.abar.gray + .card{border-left-color:#8a8f85}
.abar.purple + .card{border-left-color:#5b4a8a}
.seccard{padding:0;border-left:4px solid var(--forest)}
.seccard:has(.v-client){border-left-color:var(--bronze)}
.seccard:has(.v-permit){border-left-color:#1d4e89}
.seccard:has(.v-team){border-left-color:#5b4a8a}
.seccard:has(.v-owner){border-left-color:#a33b2e;box-shadow:0 0 0 2px #f0d5d0}
.seccard .sbody{padding:14px 16px 16px}
.sechead{display:flex;align-items:center;justify-content:space-between;gap:8px;background:#fff;color:var(--ink);padding:12px 14px 11px;border-bottom:1px solid var(--line);border-radius:13px 13px 0 0;cursor:grab}
.seccard.mincol .sechead{border-radius:13px;border-bottom:0}
.sechead .sname{font-family:'Cormorant Garamond',serif;font-size:20px;font-weight:600;color:var(--forest)}
.sechead .pill{background:#e6efe6;color:#2c6437}
.sechead.v-client .pill{background:#f3e3c3;color:#7a5a25}
.sechead.v-permit .pill{background:#dbe7f5;color:#1d4e89}
.sechead.v-team .pill{background:#e7e2f2;color:#4a3b73}
.sechead.v-owner{background:#fbf1ef}
.sechead.v-owner .pill{background:#a33b2e;color:#fff;font-weight:700;letter-spacing:.02em}
.ownernote{margin:8px 0 0;padding:8px 10px;border-radius:8px;background:#fbf1ef;border:1px solid #e6c3bd;
  color:#7d2c22;font-size:13px;font-weight:600;line-height:1.35}
.sechead .seccount{color:var(--muted)}
.sechead .hl{display:flex;align-items:center;gap:9px;min-width:0;flex-wrap:wrap}
.sechead .hr{display:flex;align-items:center;gap:6px;flex:0 0 auto}
.arrbtn{background:#fff;border:1px solid var(--line);color:var(--forest);border-radius:8px;padding:3px 10px;font-size:14px;cursor:pointer;line-height:1.4}
.arrbtn:hover{background:var(--paper)}
.drag{cursor:grab;color:#c5bda9;font-size:16px;padding:0 2px;user-select:none}
.seccard.dragging{opacity:.45}
.mintog{border:0;background:none;font-size:14px;cursor:pointer;color:var(--muted);padding:2px 6px;transition:transform .15s}
/* v1.7.2: suggested sections under Add section */
.sugg{display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin-top:10px;font-size:12.5px}
.sugg .sg{font:inherit;font-size:12.5px;color:var(--forest);background:#fff;border:1px dashed var(--line);border-radius:20px;padding:4px 11px;cursor:pointer;min-height:0;line-height:1.3}
.sugg .sg:hover{background:var(--sand);border-style:solid}
.sugg .sg.best{border-style:solid;border-color:#c9a24b;background:#fbf6e9}
.sugg .sg i{font-style:normal;color:var(--muted);font-size:11px;margin-left:5px}
.card.mincol .sbody{display:none}
.card.mincol .mintog{transform:rotate(-90deg)}
.seccount{font-size:12.5px;white-space:nowrap}
.ssort{margin:0;display:inline-block}
.ssort select{background:#fff;border:1px solid var(--line);color:var(--forest);border-radius:8px;padding:3px 8px;font-size:12.5px;font-family:inherit;cursor:pointer;line-height:1.4}
.smenu{position:relative;display:inline-block}
.smenu summary{list-style:none;cursor:pointer;border:1px solid var(--line);border-radius:8px;padding:2px 10px;font-size:17px;line-height:1.3;background:#fff;color:var(--forest);user-select:none}
.smenu summary::-webkit-details-marker{display:none}
.smenu .smpop{position:absolute;right:0;top:115%;background:#fff;border:1px solid var(--line);border-radius:10px;box-shadow:0 6px 18px rgba(27,42,34,.18);padding:6px;z-index:60;min-width:160px}
.smpop form{margin:0}
.smpop button{display:block;width:100%;text-align:left;background:none;border:0;padding:9px 11px;font:inherit;font-size:14px;color:var(--ink);cursor:pointer;border-radius:7px;white-space:nowrap}
.smpop button:hover{background:var(--paper)}
details{margin-top:6px}
details summary{cursor:pointer;font-size:13px;color:var(--muted)}
details.up summary{list-style:none;display:inline-block;background:var(--bronze);color:#fff;border-radius:9px;padding:10px 16px;font-size:15px;font-weight:600}
details.up summary::-webkit-details-marker{display:none}
details.up[open] summary{background:var(--forest)}
.item{display:flex;align-items:center;gap:10px;padding:9px 0;border-top:1px solid var(--line)}
.item img{width:56px;height:56px;object-fit:cover;border-radius:8px}
.item .fi{flex:1;min-width:0;font-size:14px}
/* v1.7.3: PDF thumbnails and the preview overlay */
.item .pdfthumb{display:block;width:64px;min-height:64px;flex:0 0 64px;border:1px solid var(--line);border-radius:6px;background:#fff;overflow:hidden;text-align:center;text-decoration:none;box-shadow:0 1px 2px rgba(0,0,0,.06)}
.item .pdfthumb .ph{display:block;font-size:24px;line-height:64px}
.item .pdfthumb canvas{display:block;width:100%;height:auto}
.item .pdfthumb:hover{box-shadow:0 2px 8px rgba(0,0,0,.18)}
.pdfov{position:fixed;inset:0;z-index:9990;background:rgba(20,32,26,.82);display:none;flex-direction:column}
.pdfov.on{display:flex}
.pdfov .bar{display:flex;align-items:center;gap:12px;padding:10px 16px;color:#f4efe6;font-size:14px;background:rgba(0,0,0,.35)}
.pdfov .bar b{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:600}
.pdfov .bar a,.pdfov .bar button{font:inherit;font-size:13px;color:#f4efe6;background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.3);border-radius:20px;padding:6px 14px;text-decoration:none;cursor:pointer;min-height:0}
.pdfov .bar a:hover,.pdfov .bar button:hover{background:rgba(255,255,255,.22)}
.pdfov .pages{flex:1;overflow:auto;padding:16px;display:flex;flex-direction:column;align-items:center;gap:14px}
.pdfov .pages canvas{max-width:100%;height:auto;background:#fff;box-shadow:0 4px 24px rgba(0,0,0,.4)}
.pdfov .pages .note{color:#d9d3c7;font-size:13px}
.pdfov .pages button.more{font:inherit;font-size:13px;color:#1b2a22;background:#f4efe6;border:0;border-radius:20px;padding:8px 18px;cursor:pointer;min-height:0}
.pgrid{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:12px;padding:12px 0 2px}
.pgrid .pitem{display:block;padding:0;border-top:0;background:#fff;border:1px solid var(--line);border-radius:10px;overflow:hidden}
.pgrid .pitem>a{display:block;line-height:0}
.pgrid .pitem img{width:100%;height:128px;border-radius:0}
.pgrid .pitem .fi{display:block;flex:none;padding:8px 10px 10px;font-size:13px}
@media(max-width:640px){.pgrid{grid-template-columns:repeat(auto-fill,minmax(134px,1fr));gap:9px}.pgrid .pitem img{height:106px}}
.item .fi .l{font-weight:600;color:var(--forest)}
.dlink{font-size:12px;font-weight:600;color:var(--bronze);text-decoration:none;border-bottom:1px solid rgba(176,136,80,.45);margin-left:7px;white-space:nowrap}
.dlink:hover{color:var(--forest);border-bottom-color:var(--forest)}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.schedrow{border-top:1px solid var(--line);padding:10px 0}
.st-done{color:#2c6437;font-weight:600;font-size:12px;text-transform:uppercase;letter-spacing:1px}
.st-now{color:var(--bronze);font-weight:600;font-size:12px;text-transform:uppercase;letter-spacing:1px}
.st-next{color:var(--muted);font-weight:600;font-size:12px;text-transform:uppercase;letter-spacing:1px}
#qrbox{display:flex;justify-content:center;padding:10px}
.copy{background:var(--forest)}
@media(max-width:520px){.grid2{grid-template-columns:1fr}}
</style></head><body>
<?php }

// ---- ONE navigation bar, rendered identically on every admin screen ----
function admin_bar($here = ''){
  // The one shared menu now lives in lib.php so every admin screen gets the
  // same one. This wrapper stays so existing call sites keep working.
  portal_nav($here);
}


if (!is_admin()){
  head_html('WallabyPortal Login'); ?>
<header class="bar"><span class="t">WallabyPortal</span></header>
<main>
  <div class="card" style="max-width:420px;margin:40px auto">
    <h2 style="margin-top:0">Sign in</h2>
    <?php if (!empty($login_err)) echo '<div class="flash" style="background:#f8ecea;border-color:#dcb4ac;color:#7c2d21">'.esc($login_err).'</div>'; ?>
<?php if (users_live()){ /* real logins exist - email and password is the front door */ ?>
    <form method="post">
      <input type="hidden" name="act" value="login">
      <label>Email address</label>
      <input type="email" name="email" autofocus autocomplete="username" value="<?=esc($_POST['email'] ?? '')?>">
      <label style="margin-top:10px">Password</label>
      <input type="password" name="password" autocomplete="current-password">
      <div style="margin-top:12px"><button style="background:#1b2a22">Sign in</button></div>
    </form>
    <div style="margin-top:15px;padding-top:14px;border-top:1px solid var(--line,#e0d8c8);display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap">
      <a href="account.php?forgot=1" style="color:#1b2a22;font-size:14px;font-weight:600;text-decoration:none;border-bottom:1.5px solid var(--gold,#d8b878);padding-bottom:1px">Forgot your password?</a>
      <a href="#cantsignin" onclick="var d=document.getElementById('cantsignin');d.style.display=(d.style.display==='block'?'none':'block');return false" style="color:#1b2a22;font-size:14px;font-weight:600;text-decoration:none;border-bottom:1.5px solid var(--gold,#d8b878);padding-bottom:1px">Can&rsquo;t sign in?</a>
    </div>
    <div id="cantsignin" style="display:none;margin-top:12px;background:#eef5ee;border:1px solid #bcd6bc;color:#1d4020;padding:11px 13px;border-radius:9px;font-size:14px;line-height:1.5">
      If you do not remember which email address is on your account, call the office on
      <b>629-231-1117</b> and we will tell you. We cannot look it up from this screen, because a
      box that answered that would let anyone find out who has a login.
      <div style="margin-top:8px;color:#6b6f64;font-size:13px">Every login is listed under
      <b>Logins</b> once you are signed in.</div>
    </div>
    <details style="margin-top:16px" <?=!empty($login_showpass)?'open':''?>>
      <summary style="cursor:pointer;color:var(--muted,#6b6f64);font-size:14px">Locked out completely? Use the owner passcode</summary>
      <form method="post" style="margin-top:10px">
        <input type="hidden" name="act" value="login_passcode">
        <label>Owner passcode</label>
        <input type="password" name="pass" autocomplete="one-time-code">
        <div style="margin-top:12px"><button class="ghost">Log in as owner</button></div>
      </form>
    </details>
<?php } else { /* no logins created yet - nothing is locked down, the passcode still rules */ ?>
    <form method="post">
      <input type="hidden" name="act" value="login_passcode">
      <label>Passcode</label>
      <input type="password" name="pass" autofocus autocomplete="current-password">
      <div style="margin-top:12px"><button>Log in</button></div>
    </form>
<?php } ?>
  </div>
</main><script>/* PORTAL_UPLOAD_SPINNER */
(function(){if(window.PORTAL_UPLOAD_SPINNER)return;window.PORTAL_UPLOAD_SPINNER=1;var css="#pus-ov{position:fixed;inset:0;z-index:99999;display:none;align-items:center;justify-content:center;flex-direction:column;gap:16px;background:rgba(20,32,26,.72)}#pus-ov.on{display:flex}#pus-w{width:64px;height:64px;border-radius:50%;border:6px solid rgba(201,162,75,.25);border-top-color:#c9a24b;animation:pus-spin 900ms linear infinite}#pus-t{color:#f4efe6;font:600 15px/1.35 system-ui,Segoe UI,Roboto,sans-serif;letter-spacing:.3px}@keyframes pus-spin{to{transform:rotate(360deg)}}";var s=document.createElement("style");s.textContent=css;document.head.appendChild(s);function build(){if(document.getElementById("pus-ov"))return;var ov=document.createElement("div");ov.id="pus-ov";var w=document.createElement("div");w.id="pus-w";var t=document.createElement("div");t.id="pus-t";t.textContent="Uploading, one moment...";ov.appendChild(w);ov.appendChild(t);document.body.appendChild(ov);}if(document.body)build();else document.addEventListener("DOMContentLoaded",build);function hasFile(f){try{var i=f.querySelectorAll("input[type=file]");for(var k=0;k<i.length;k++){if(i[k].files&&i[k].files.length)return true;}}catch(e){}return false;}function isUp(f){return (f.getAttribute&&/multipart/i.test(f.getAttribute("enctype")||""))||(f.querySelector&&f.querySelector("input[type=file]"));}document.addEventListener("submit",function(e){var f=e.target;if(!f||f.tagName!=="FORM")return;if(isUp(f)&&hasFile(f)){build();var ov=document.getElementById("pus-ov");if(ov)ov.classList.add("on");}},true);window.addEventListener("pageshow",function(){var ov=document.getElementById("pus-ov");if(ov)ov.classList.remove("on");});})();</script>
</body></html>
<?php exit; }

// Signed in but still on a temporary password: account.php and nowhere else.
user_gate_password_change();

// ============ TEAM ROSTER ============
if (($_GET['view'] ?? '') === 'roster'){
  // v1.5: the People roster lives in the directory now
  header('Location: partners.php?from=roster'); exit;
  head_html('Team roster'); ?>
<?php admin_bar('people'); ?>
<style>
.rlist .ri{display:flex;align-items:center;gap:12px;padding:12px 4px;border-top:1px solid var(--line)}
.rlist .ri:first-child{border-top:0}
.ricon{flex:0 0 auto;width:36px;height:36px;border-radius:50%;border:1.5px solid rgba(176,136,80,.4);background:#fbf7f0;display:flex;align-items:center;justify-content:center;color:var(--bronze)}
.ricon svg{width:18px;height:18px;stroke:currentColor;stroke-width:1.6;fill:none;stroke-linecap:round;stroke-linejoin:round}
.ri .rd{flex:1;min-width:0}
.ri .rd .rn{font-weight:600;color:var(--forest);font-size:16px}
.ri .rd .rr{font-size:13px;color:#4a3b73;font-weight:600}
.ri .rd .rc{font-size:12.5px;color:var(--muted)}
.ri .ra{display:flex;gap:6px;flex-wrap:wrap;flex:0 0 auto}
.rgh{margin:14px 0 6px;font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:var(--muted);font-weight:700}
.rgh:first-child{margin-top:0}
.rgn{background:var(--paper);border:1px solid var(--line);border-radius:20px;padding:1px 7px;font-size:11px;letter-spacing:0;font-weight:600}
.rnote{margin-top:5px;font-size:12.5px;line-height:1.45;color:#5c4410;background:#fdf1dd;border-left:3px solid var(--gold);padding:5px 9px;border-radius:0 5px 5px 0}
.rnote b{color:#7a3b12;font-size:10.5px;letter-spacing:.07em;text-transform:uppercase;margin-right:5px}
</style>
<main>
<?php if ($flash) echo '<div class="flash' . (preg_match('/^Not (generated|released)/', $flash) ? ' stay" style="background:#7c2d21' : '') . '">'.esc($flash).'</div>'; ?>
<h2>Team roster</h2>
<p class="muted" style="margin-bottom:12px">Your regular pros, saved once. Add them to any job in a couple of taps from the job's Team tab. Editing someone here updates their details on every active job they are on.</p>
<?php
$roster = roster_all();
$editing = ($_GET['edit'] ?? '') !== '' ? roster_get($_GET['edit']) : null;
?>
<div class="card rlist">
<?php if (!$roster) echo '<p class="muted">No pros saved yet. Add your first one below.</p>'; ?>
<?php
// Grouped by trade tag, so this reads as a trade directory instead of one long column.
// Untagged people fall to the bottom under their own heading.
$rGroups = []; $rLabels = [];
foreach ($roster as $m){
  $t = trim($m['trade'] ?? '');
  $k = $t === '' ? "\xff" : mb_strtolower($t);
  // first spelling of a tag wins, so Plumbing and plumbing stay one group
  if ($t !== '' && !isset($rLabels[$k])) $rLabels[$k] = $t;
  $rGroups[$k][] = $m;
}
ksort($rGroups); $rTrades = array_values($rLabels); sort($rTrades);
foreach ($rGroups as $rKey => $rRows){
  if (count($rGroups) > 1)
    echo '<div class="rgh">' . esc($rLabels[$rKey] ?? 'No trade tag yet')
       . ' <span class="rgn">' . count($rRows) . '</span></div>';
  foreach ($rRows as $m){ ?>
  <div class="ri">
    <?=role_icon($m['role'] ?? '', 'ricon')?>
    <div class="rd">
      <div class="rn"><?=esc($m['name'])?></div>
      <div class="rr"><?=esc($m['role'])?><?php if(!empty($m['company'])) echo ' <span class="rc">&middot; '.esc($m['company']).'</span>'; ?></div>
      <div class="rc"><?=esc($m['phone'])?><?php if(!empty($m['email'])) echo ' &middot; '.esc($m['email']); ?></div>
      <?php if (trim($m['notes'] ?? '') !== '') echo '<div class="rnote"><b>Private</b> ' . nl2br(esc($m['notes'])) . '</div>'; ?>
    </div>
    <div class="ra">
      <a class="btn ghost small" href="admin.php?view=roster&edit=<?=urlencode($m['id'])?>#form">Edit</a>
      <form method="post" style="margin:0" onsubmit="return confirm('Remove <?=esc(addslashes($m['name']))?> from the roster? Jobs they are already on keep their details.')">
        <input type="hidden" name="act" value="roster_del"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="id" value="<?=esc($m['id'])?>">
        <button class="danger small">Remove</button>
      </form>
    </div>
  </div>
<?php } } ?>
</div>

<h2 id="form"><?=$editing ? 'Edit '.esc($editing['name']) : 'Add a pro to the roster'?></h2>
<div class="card">
  <form method="post">
    <input type="hidden" name="act" value="roster_save"><input type="hidden" name="csrf" value="<?=$csrf?>">
    <input type="hidden" name="id" value="<?=esc($editing['id'] ?? '')?>">
    <label>Name</label><input type="text" name="name" required value="<?=esc($editing['name'] ?? '')?>">
    <div class="grid2">
      <div><label>Role / trade</label><input type="text" name="role" placeholder="e.g. Surveyor, Civil engineer, Geotechnical, Landscape" value="<?=esc($editing['role'] ?? '')?>"></div>
      <div><label>Company</label><input type="text" name="company" value="<?=esc($editing['company'] ?? '')?>"></div>
    </div>
    <div class="grid2">
      <div><label>Phone</label><input type="text" name="phone" value="<?=esc($editing['phone'] ?? '')?>"></div>
      <div><label>Email</label><input type="text" name="email" value="<?=esc($editing['email'] ?? '')?>"></div>
    </div>
    <div class="grid2">
      <div><label>Trade tag</label>
        <input type="text" name="trade" list="rtradetags" maxlength="60" placeholder="e.g. Excavation, Plumbing, Electrical" value="<?=esc($editing['trade'] ?? '')?>">
        <div class="muted" style="margin-top:4px">groups the list above. Role is still the free-text job title.</div>
        <datalist id="rtradetags"><?php foreach ($rTrades as $rt) echo '<option value="' . esc($rt) . '">'; ?></datalist>
      </div>
      <div></div>
    </div>
    <label style="margin-top:10px">Private notes</label>
    <textarea name="notes" rows="4" maxlength="2000" placeholder="Rates, who to ask for, how they were to work with last time."><?=esc($editing['notes'] ?? '')?></textarea>
    <div class="muted" style="margin-top:4px">Only you ever see this. Notes stay on this screen: they are never copied onto a job, never shown to a client or to the crew, and never sent in an email.</div>
    <div style="margin-top:12px"><button><?=$editing ? 'Save changes' : 'Add to roster'?></button><?php if($editing) echo ' <a class="btn ghost" href="admin.php?view=roster">Cancel</a>'; ?></div>
  </form>
</div>
</main><script>/* PORTAL_UPLOAD_SPINNER */
(function(){if(window.PORTAL_UPLOAD_SPINNER)return;window.PORTAL_UPLOAD_SPINNER=1;var css="#pus-ov{position:fixed;inset:0;z-index:99999;display:none;align-items:center;justify-content:center;flex-direction:column;gap:16px;background:rgba(20,32,26,.72)}#pus-ov.on{display:flex}#pus-w{width:64px;height:64px;border-radius:50%;border:6px solid rgba(201,162,75,.25);border-top-color:#c9a24b;animation:pus-spin 900ms linear infinite}#pus-t{color:#f4efe6;font:600 15px/1.35 system-ui,Segoe UI,Roboto,sans-serif;letter-spacing:.3px}@keyframes pus-spin{to{transform:rotate(360deg)}}";var s=document.createElement("style");s.textContent=css;document.head.appendChild(s);function build(){if(document.getElementById("pus-ov"))return;var ov=document.createElement("div");ov.id="pus-ov";var w=document.createElement("div");w.id="pus-w";var t=document.createElement("div");t.id="pus-t";t.textContent="Uploading, one moment...";ov.appendChild(w);ov.appendChild(t);document.body.appendChild(ov);}if(document.body)build();else document.addEventListener("DOMContentLoaded",build);function hasFile(f){try{var i=f.querySelectorAll("input[type=file]");for(var k=0;k<i.length;k++){if(i[k].files&&i[k].files.length)return true;}}catch(e){}return false;}function isUp(f){return (f.getAttribute&&/multipart/i.test(f.getAttribute("enctype")||""))||(f.querySelector&&f.querySelector("input[type=file]"));}document.addEventListener("submit",function(e){var f=e.target;if(!f||f.tagName!=="FORM")return;if(isUp(f)&&hasFile(f)){build();var ov=document.getElementById("pus-ov");if(ov)ov.classList.add("on");}},true);window.addEventListener("pageshow",function(){var ov=document.getElementById("pus-ov");if(ov)ov.classList.remove("on");});})();</script>
</body></html>
<?php exit; }

$slug = $_GET['job'] ?? '';
$job = $slug !== '' ? load_job($slug) : null;
if ($job && function_exists('user_can_open_job') && !user_can_open_job($job)){ http_response_code(403); exit(!empty($job['archived']) ? 'This job is archived. Only an owner login can open it or bring it back.' : 'This job is not yours to open.'); }   // ARC1
if ($job && function_exists('cx_std_fix')){ $cxT = $job; if (cx_std_apply($cxT) && cx_std_fix($job['slug'])) $job = load_job($job['slug']); }   // CX1: every job has the standard folders, including jobs made outside this screen
if ($job && function_exists('cph_open')) $job = cph_open($job);   // CP2a: a job made some other way gets its copy of the brand defaults the first time it is opened, and never again
if ($job && function_exists('contract_ui_preview')) contract_ui_preview($job);   // v2.1: contract preview answers here, before the page shell

// ============ DASHBOARD ============
if (!$job){
  head_html('WallabyPortal - Jobs'); ?>
<?php admin_bar('jobs'); ?>
<main>
<?php if ($flash) echo '<div class="flash' . (preg_match('/^Not (generated|released)/', $flash) ? ' stay" style="background:#7c2d21' : '') . '">'.esc($flash).'</div>'; ?>
<?php
$idx = jobs_index();
if (!$idx) echo '<h2>Job sites</h2><p class="muted">No jobs yet. Create your first one below.</p>';
$archived = []; $active = []; $quoting = [];
// ---------- v1.7: richer job cards ----------
if (!function_exists('quote_client_base') && is_file(__DIR__ . '/quote_lib.php')) require_once __DIR__ . '/quote_lib.php';   // for the quote amount on the card
$dashDays = function($ymd){ $t = $ymd !== '' ? strtotime((string)$ymd) : false; return $t ? (int)round((strtotime(date('Y-m-d', $t)) - strtotime('today')) / 86400) : null; };
$dashAgo = function($n){ if ($n === null) return ''; $d = -$n; return $d <= 0 ? 'today' : ($d === 1 ? '1 day ago' : $d . ' days ago'); };
$dashIn = function($n){ if ($n === null) return ''; return $n === 0 ? 'today' : ($n === 1 ? 'tomorrow' : ($n > 1 ? 'in ' . $n . ' days' : ($n === -1 ? 'yesterday' : (-$n) . ' days ago'))); };
$jobRow = function($j, $list = '') use ($csrf, $dashDays, $dashAgo, $dashIn) {
  $b = job_brand($j);
  $s = $j['slug'];
  $q = is_array($j['quote'] ?? null) ? $j['quote'] : [];
  $qs2 = $q['status'] ?? '';
  $flags = '';
  $msgs = $j['messages'] ?? [];
  if ($msgs && count($msgs) > ($j['msgs_seen_n'] ?? 0) && (end($msgs)['from'] ?? 'client') !== 'owner') $flags .= '<span class="flag msg">&#128172; new message</span>';
  $tms = $j['teammsgs'] ?? [];
  if ($tms && count($tms) > ($j['team_seen_n'] ?? 0) && (end($tms)['from'] ?? 'team') !== 'owner') $flags .= '<span class="flag" style="background:#e7e2f2;color:#4a3b73">&#128119; team note</span>';
  $sig = 0;
  foreach (($j['sections'] ?? []) as $sc) foreach (($sc['items'] ?? []) as $it) if (!empty($it['sig_req']) && empty($it['approval'])) $sig++;
  if ($sig) $flags .= '<span class="flag sig">&#9997;&#65039; ' . $sig . ' awaiting signature</span>';
  if (!empty($j['lost'])) $flags .= '<span class="flag fu-late">&#10005; lost &middot; ' . esc($j['lost']['label'] ?? 'no reason') . '</span>';
  elseif (!empty($j['won'])) $flags .= '<span class="flag" style="background:#d9ead9;color:#1d4020">&#127942; won ' . esc($j['won']['date'] ?? '') . '</span>';
  if (!empty($j['notnow']['date']) && strtotime((string)$j['notnow']['date'])) $flags .= '<span class="flag fu-due">not now &middot; back ' . date('M j', strtotime((string)$j['notnow']['date'])) . '</span>';   // v3.1
  if ($qs2 === 'approved') $flags .= '<span class="flag" style="background:#d9ead9;color:#1d4020">&#10003; quote approved</span>';
  elseif ($qs2 === 'published' && empty($j['lost'])) $flags .= '<span class="flag" style="background:#dbe7f5;color:#1d4e89">quote sent</span>';
  $tt = money_totals($j);
  if ($tt['total'] > 0 && $tt['balance'] > 0) $flags .= '<span class="flag due">' . money_fmt($tt['balance']) . ' to collect</span>';
  // follow-up chip
  $fu = is_array($j['followup'] ?? null) ? $j['followup'] : [];
  $fuDays = $dashDays((string)($fu['date'] ?? ''));
  $fuLate = false;
  if ($fu){
    if ($fuDays === null) $flags .= '<span class="flag fu-ok">&#128204; ' . esc(mb_substr((string)($fu['note'] ?? 'note'), 0, 40)) . '</span>';
    elseif ($fuDays < 0){ $fuLate = true; $flags .= '<span class="flag fu-late">&#9873; follow-up overdue &middot; ' . esc($dashIn($fuDays)) . '</span>'; }
    elseif ($fuDays <= 1) $flags .= '<span class="flag fu-due">&#9873; follow up ' . esc($dashIn($fuDays)) . '</span>';
    else $flags .= '<span class="flag fu-ok">&#9873; follow up ' . date('D M j', strtotime($fu['date'])) . '</span>';
  }
  // line 2: who and where
  $who = [];
  $cn = trim((string)($j['client'] ?? '')); $cp = trim((string)($j['client_phone'] ?? '')); $ce = trim((string)($j['client_email'] ?? '')); $ca = trim((string)($j['client_address'] ?? ''));
  if ($cn !== '') $who[] = '<b>' . esc($cn) . '</b>';
  if ($ca !== '') $who[] = '<a href="https://www.google.com/maps/search/?api=1&query=' . rawurlencode($ca) . '" target="_blank" rel="noopener" title="Open in Maps">&#128205; ' . esc($ca) . '</a>';
  if ($cp !== '') $who[] = '<a href="tel:' . esc(preg_replace('/[^0-9+]/', '', $cp)) . '">&#9742; ' . esc($cp) . '</a>';
  if ($ce !== '') $who[] = '<a href="mailto:' . esc($ce) . '">&#9993; ' . esc($ce) . '</a>';
  $who[] = '<span>' . esc($b['name']) . ' &middot; portal/' . esc($s) . '</span>';
  // line 3: the facts that matter for this list
  $facts = [];
  $sentTs = strtotime((string)($q['published_ts'] ?? $q['published'] ?? ''));
  $sentDays = $sentTs ? $dashDays(date('Y-m-d', $sentTs)) : null;
  $expDays = $dashDays((string)($q['expires'] ?? ''));
  $amt = 0.0;
  if ($q && function_exists('quote_client_base')){ try { $amt = (float)quote_client_base($q); } catch (Throwable $e){ $amt = 0.0; } }
  if ($qs2 === 'published' || $qs2 === 'approved'){
    if ($amt > 0) $facts[] = '<span><i>Quote</i> <b>' . money_fmt($amt) . '</b></span>';
    if ($sentTs) $facts[] = '<span' . ($qs2 === 'published' && $sentDays !== null && -$sentDays >= 7 ? ' class="warn"' : '') . '><i>Sent</i> ' . date('M j', $sentTs) . ' <i>&middot; ' . esc($dashAgo($sentDays)) . '</i></span>';
    if ($qs2 === 'published' && $expDays !== null) $facts[] = '<span class="' . ($expDays < 0 ? 'bad' : ($expDays <= 7 ? 'warn' : '')) . '"><i>' . ($expDays < 0 ? 'Expired' : 'Expires') . '</i> ' . date('M j', strtotime($q['expires'])) . ' <i>&middot; ' . esc($dashIn($expDays)) . '</i></span>';
    $nn = is_array($q['nudges'] ?? null) ? count($q['nudges']) : 0;
    if ($nn) $facts[] = '<span><i>Nudged</i> ' . $nn . 'x <i>&middot; last ' . esc(date('M j', strtotime(end($q['nudges'])['ts']))) . '</i></span>';
    $facts[] = '<span class="' . (!empty($j['client_last_view']) ? 'good' : '') . '"><i>Client opened</i> ' . esc($j['client_last_view'] ?? 'not yet') . '</span>';
  } else {
    if ($amt > 0) $facts[] = '<span><i>Draft quote</i> <b>' . money_fmt($amt) . '</b></span>';
    elseif ($list === 'ready') $facts[] = '<span class="warn"><i>No quote built yet</i></span>';
    if (!empty($j['created'])) $facts[] = '<span><i>Created</i> ' . esc($j['created']) . ' <i>&middot; ' . esc($dashAgo($dashDays(date('Y-m-d', strtotime($j['created']))))) . '</i></span>';
    if (!empty($j['client_last_view'])) $facts[] = '<span class="good"><i>Client opened</i> ' . esc($j['client_last_view']) . '</span>';
  }
  $acts = is_array($j['activity'] ?? null) ? $j['activity'] : [];
  if ($acts){ $la = end($acts); $facts[] = '<span title="' . esc($la['date'] ?? '') . '"><i>Last</i> ' . esc(mb_substr((string)($la['text'] ?? ''), 0, 60)) . (!empty($la['ts']) ? ' <i>&middot; ' . esc($dashAgo($dashDays(date('Y-m-d', (int)$la['ts'])))) . '</i>' : '') . '</span>'; }
  if ($fu && trim((string)($fu['note'] ?? '')) !== '' && $fuDays !== null) $facts[] = '<span class="' . ($fuLate ? 'bad' : '') . '"><i>Follow-up note</i> ' . esc($fu['note']) . '</span>';
  if (!empty($j['notnow']['date']) && strtotime((string)$j['notnow']['date'])){ $nnD = $dashDays((string)$j['notnow']['date']); $facts[] = '<span class="warn"><i>Back</i> ' . date('M j', strtotime((string)$j['notnow']['date'])) . ' <i>&middot; ' . esc($dashIn($nnD)) . '</i></span>'; if (trim((string)($j['notnow']['note'] ?? '')) !== '') $facts[] = '<span><i>Why the wait</i> ' . esc($j['notnow']['note']) . '</span>'; }   // v3.1
  // right column: Open + quick actions
  $qa = '';
  if ($cp !== '') $qa .= '<a href="tel:' . esc(preg_replace('/[^0-9+]/', '', $cp)) . '" title="Call ' . esc($cn !== '' ? $cn : 'the client') . '">&#9742; Call</a>';
  if ($ce !== '') $qa .= '<a href="mailto:' . esc($ce) . '?subject=' . rawurlencode($j['name']) . '" title="Email ' . esc($cn !== '' ? $cn : 'the client') . '">&#9993; Email</a>';
  if ($qs2 === 'published' && $ce !== '') $qa .= '<form method="post" onsubmit="return confirm(\'Send ' . esc(addslashes($cn !== '' ? $cn : 'the client')) . ' a short reminder email with their quote link?\')"><input type="hidden" name="act" value="quote_nudge"><input type="hidden" name="csrf" value="' . esc($csrf) . '"><input type="hidden" name="job" value="' . esc($s) . '"><button type="submit" title="Resend the quote link with a short reminder">&#128227; Nudge</button></form>';
  elseif ($list === 'ready') $qa .= '<a href="quote.php?job=' . urlencode($s) . '" title="Build and publish the quote">&#129534; Quote</a>';
  if ($list !== 'archived') $qa .= '<button type="button" class="fub" data-fu="' . esc($s) . '" title="Set or change the next follow-up">&#9873; ' . ($fu ? 'Follow-up' : 'Set follow-up') . '</button>';
  if ($list === 'sent' || $list === 'ready') $qa .= '<button type="button" class="nnb" data-nn="' . esc($s) . '" title="Wrong timing, not lost: park it with the day it comes back">Not now</button>';   // v3.1
  if ($list === 'notnow') $qa .= '<form method="post"><input type="hidden" name="act" value="quote_outcome"><input type="hidden" name="outcome" value="back"><input type="hidden" name="csrf" value="' . esc($csrf) . '"><input type="hidden" name="job" value="' . esc($s) . '"><button type="submit" class="won" title="Put it back on the chase list with a follow-up due today">Bring back now</button></form>';   // v3.1
  if ($list === 'sent' || $list === 'notnow'){
    $qa .= '<form method="post" onsubmit="return confirm(\'Mark ' . esc(addslashes($j['name'])) . ' as WON and move it to In progress?\')"><input type="hidden" name="act" value="quote_outcome"><input type="hidden" name="outcome" value="won"><input type="hidden" name="csrf" value="' . esc($csrf) . '"><input type="hidden" name="job" value="' . esc($s) . '"><button type="submit" class="won" title="They said yes: move to In progress">&#10003; Won</button></form>';
    $qa .= '<button type="button" class="lostb" data-lost="' . esc($s) . '" title="They said no: archive with a reason">&#10005; Lost</button>';
  }
  $cls = 'jc st-' . ($fuLate ? 'late' : ($list === 'sent' ? 'sent' : ($list === 'ready' ? 'ready' : ($list === 'active' ? 'active' : ($list === 'notnow' ? 'notnow' : 'none')))));
  // v1.7.5: job photo - the chosen one, else the first photo on the job
  $cv = job_cover_url($j);
  echo '<div class="' . $cls . ($cv ? ' haspic' : '') . '" id="jc-' . esc($s) . '">'
     . ($cv ? '<a class="jp" href="admin.php?job=' . urlencode($s) . '"><img src="' . esc($cv) . '" alt="" loading="lazy"></a>' : '<a class="jp none" href="admin.php?job=' . urlencode($s) . '" title="No photo yet - upload one to the job and pick it as the job photo"><span>' . esc(mb_strtoupper(mb_substr(trim((string)$j['name']), 0, 1))) . '</span></a>')
     . '<div class="jt"><a class="n" href="admin.php?job=' . urlencode($s) . '">' . esc($j['name']) . '</a>' . $flags . '</div>'
     . '<div class="ja"><a class="pill" href="admin.php?job=' . urlencode($s) . '">Open</a><div class="qa">' . $qa . '</div></div>'
     . '<div class="jl">' . implode('', $who) . '</div>'
     . ($facts ? '<div class="jf">' . implode('', $facts) . '</div>' : '<div></div>')
     . '<form method="post" class="fu" id="fu-' . esc($s) . '"><input type="hidden" name="act" value="job_followup"><input type="hidden" name="csrf" value="' . esc($csrf) . '"><input type="hidden" name="job" value="' . esc($s) . '">'
     . '<label style="margin:0;font-size:12.5px;color:var(--muted)">Follow up on</label><input type="date" name="fu_date" value="' . esc($fu['date'] ?? '') . '">'
     . '<input type="text" name="fu_note" maxlength="140" placeholder="What to do or say (optional)" value="' . esc($fu['note'] ?? '') . '">'
     . '<button type="submit">Save</button>' . ($fu ? '<button type="submit" name="fu_clear" value="1" class="ghost">Clear</button>' : '') . '<button type="button" class="ghost fuc">Cancel</button>'
     . '</form>'
     . (($list === 'sent' || $list === 'ready') ? '<form method="post" class="fu notnow" id="nn-' . esc($s) . '"><input type="hidden" name="act" value="quote_outcome"><input type="hidden" name="outcome" value="notnow"><input type="hidden" name="csrf" value="' . esc($csrf) . '"><input type="hidden" name="job" value="' . esc($s) . '">'
       . '<label style="margin:0;font-size:12.5px;color:var(--muted)">Comes back on</label><input type="date" name="nn_date" required min="' . date('Y-m-d', strtotime('tomorrow')) . '">'
       . '<input type="text" name="nn_note" maxlength="140" placeholder="Why the wait (optional, e.g. selling the house first)">'
       . '<button type="submit">Park it until then</button><button type="button" class="ghost fuc">Cancel</button></form>' : '')   /* v3.1 */
     . (($list === 'sent' || $list === 'notnow') ? '<form method="post" class="fu lost" id="lost-' . esc($s) . '"><input type="hidden" name="act" value="quote_outcome"><input type="hidden" name="outcome" value="lost"><input type="hidden" name="csrf" value="' . esc($csrf) . '"><input type="hidden" name="job" value="' . esc($s) . '">'
       . '<label style="margin:0;font-size:12.5px;color:var(--muted)">Lost because</label><select name="reason"><option value="price">Price</option><option value="competitor">Went with someone else</option><option value="timing">Not now / postponed</option><option value="site">Site or permit problem</option><option value="noresponse">Went quiet</option><option value="other">Other</option></select>'
       . '<input type="text" name="reason_note" maxlength="140" placeholder="Anything worth remembering (optional)">'
       . '<button type="submit" class="lostgo">Mark lost and archive (locks it)</button><button type="button" class="ghost fuc">Cancel</button></form>' : '')
     . '</div>';
};
foreach ($idx as $s){
  $j = load_job($s); if (!$j) continue;
  if (function_exists('user_can_open_job') && !user_can_open_job($j)) continue;   // Sales: own jobs only
  if (!empty($j['archived'])){ $archived[] = $j; continue; }
  if (($j['stage'] ?? '') === 'quote'){ $quoting[] = $j; continue; }
  $active[] = $j;
}
// ---------- v1.7: Quoting split into Ready to quote / Quote sent, sections collapse, order switch ----------
// morning follow-up email, once a day, first Jobs-page open after 6 am (see digest_lib.php)
// v3.1: a job parked under Not now comes back by itself on its day, with a follow-up due that morning.
// This runs BEFORE the morning email so the email can list it.
foreach ($quoting as $qi => $j0){
  if (!empty($j0['notnow']['date']) && strtotime((string)$j0['notnow']['date']) && strtotime((string)$j0['notnow']['date']) <= strtotime('today')){
    $why = trim((string)($j0['notnow']['note'] ?? '')); unset($j0['notnow']);
    $j0['followup'] = ['date' => date('Y-m-d'), 'note' => 'Back from Not now' . ($why !== '' ? ': ' . $why : ''), 'set' => date('M j, Y'), 'by' => 'Portal'];
    log_activity($j0, 'note', 'Came back from Not now' . ($why !== '' ? ' (' . $why . ')' : '') . ' - follow up today', 'Portal');
    save_job($j0); $quoting[$qi] = $j0;
  }
}
if (is_file(__DIR__ . '/digest_lib.php')){ require_once __DIR__ . '/digest_lib.php'; try { portal_daily_digest_maybe(); } catch (Throwable $e){} }
if (is_file(__DIR__ . '/nx_lib.php')){ require_once __DIR__ . '/nx_lib.php'; register_shutdown_function('nx_remind_after_page'); }   // NX1: client reminder emails, once a day, only when switched on, after this page has gone to the browser
$ready = []; $sent = []; $notnow = [];   // v3.1: Not now is the fourth list
foreach ($quoting as $j){
  if (!empty($j['notnow'])) $notnow[] = $j;
  elseif (function_exists('sm1_pin') && ($sm1p = sm1_pin($j, true)) !== ''){ if ($sm1p === 'sent') $sent[] = $j; else $ready[] = $j; }   // SM1: a stage set by hand
  elseif (in_array($j['quote']['status'] ?? '', ['published', 'approved'], true)) $sent[] = $j; else $ready[] = $j;
}
// order: ?dsort=new|old|due sets it and it is remembered in a cookie for this browser
$dsort = $_GET['dsort'] ?? ($_COOKIE['wpdsort'] ?? 'new');
if (!in_array($dsort, ['new', 'old', 'due'], true)) $dsort = 'new';
if (isset($_GET['dsort'])) @setcookie('wpdsort', $dsort, time() + 86400 * 365, '/', '', isset($_SERVER['HTTPS']), true);
$dashDate = function($j, $which){
  // the date that matters for each list: when the quote went out, otherwise when the job was created; last save as a fallback
  $c = [];
  if ($which === 'sent') $c[] = $j['quote']['published_ts'] ?? $j['quote']['published'] ?? '';
  $c[] = $j['created'] ?? ''; $c[] = $j['updated'] ?? '';
  foreach ($c as $d){ $t = $d !== '' ? strtotime((string)$d) : false; if ($t) return $t; }
  return 0;
};
$dashSort = function(array $list, $which) use ($dsort, $dashDate){
  $keyed = [];
  foreach ($list as $i => $j){
    $fu = strtotime((string)($j['followup']['date'] ?? ''));
    $keyed[] = ['t' => $dashDate($j, $which), 'f' => $fu ?: PHP_INT_MAX, 'i' => $i, 'j' => $j];
  }
  usort($keyed, function($a, $b) use ($dsort){
    if ($dsort === 'due'){ if ($a['f'] !== $b['f']) return $a['f'] <=> $b['f']; return $b['t'] <=> $a['t']; }
    if ($a['t'] !== $b['t']) return $dsort === 'new' ? $b['t'] <=> $a['t'] : $a['t'] <=> $b['t'];
    return $dsort === 'new' ? $b['i'] <=> $a['i'] : $a['i'] <=> $b['i'];
  });
  return array_column($keyed, 'j');
};
$dashSec = function($id, $title, array $list, $empty, $hint = '') use ($jobRow){
  // <details> so the section folds; open by default, the choice is remembered on this device (script below)
  echo '<details class="dsec" data-dsec="' . esc($id) . '" open><summary><span class="tri">&#9660;</span>' . esc($title)
     . '<span class="cnt">' . count($list) . '</span>' . ($hint !== '' ? '<span class="hint">' . esc($hint) . '</span>' : '')
     . '<span class="mv"><button type="button" class="mvu" title="Move this section up">&#9650;</button><button type="button" class="mvd" title="Move this section down">&#9660;</button></span>'   // v1.7.1
     . '</summary><div>';
  if ($list){ foreach ($list as $j) $jobRow($j, $id); }
  else echo '<p class="muted">' . esc($empty) . '</p>';
  echo '</div></details>';
};
if ($idx){
  $nLate = 0; $nDue = 0; $nExp = 0;
  foreach (array_merge($ready, $sent, $active) as $j){
    $fd = $j['followup']['date'] ?? ''; $ft = $fd !== '' ? strtotime($fd) : false;
    if ($ft && $ft < strtotime('today')) $nLate++; elseif ($ft && $ft <= strtotime('tomorrow')) $nDue++;
    if (($j['quote']['status'] ?? '') === 'published' && !empty($j['quote']['expires']) && strtotime($j['quote']['expires']) && strtotime($j['quote']['expires']) < strtotime('today')) $nExp++;
  }
  $sentHint = $sent ? (($nLate ? $nLate . ' follow-up' . ($nLate > 1 ? 's' : '') . ' overdue' : '') . ($nDue ? ($nLate ? ', ' : '') . $nDue . ' due now' : '') . ($nExp ? (($nLate || $nDue) ? ', ' : '') . $nExp . ' quote' . ($nExp > 1 ? 's' : '') . ' expired' : '')) : '';
  if ($sentHint === '' && $sent) $sentHint = 'waiting on the client';
  if (is_file(__DIR__ . '/jobs_shell_inc.php')) include __DIR__ . '/jobs_shell_inc.php';   // v3.1: the Jobs screen as list and record; ?classic=1 shows the cards
  echo '<div class="dsort">Order: <a href="admin.php?dsort=new"' . ($dsort === 'new' ? ' class="on"' : '') . '>Newest first</a><a href="admin.php?dsort=old"' . ($dsort === 'old' ? ' class="on"' : '') . '>Oldest first</a><a href="admin.php?dsort=due"' . ($dsort === 'due' ? ' class="on"' : '') . ' title="Jobs with the soonest follow-up date first">Follow-up due</a></div>';
  // v1.7.1: default order In progress, Quote sent, Ready to quote; the arrows on each heading change it per device
  $dashSec('active', 'In progress', $dashSort($active, 'active'), 'Nothing under construction right now.');
  $dashSec('sent', 'Quote sent - follow up', $dashSort($sent, 'sent'), 'No quotes out with clients right now. Publish a quote and the job moves here.', $sentHint);
  $dashSec('ready', 'Ready to quote', $dashSort($ready, 'ready'), 'Nothing waiting on a quote. New jobs with Stage set to "Quoting" land here until their quote is published.', $ready ? 'no quote sent yet' : '');
  // v3.1: Not now - wrong timing, not lost. Soonest return first. Each one comes back to the chase list on its day.
  usort($notnow, fn($a, $b) => strcmp((string)($a['notnow']['date'] ?? ''), (string)($b['notnow']['date'] ?? '')));
  $nnHint = $notnow ? 'next one back ' . date('M j', strtotime((string)$notnow[0]['notnow']['date'])) : '';
  $dashSec('notnow', 'Not now', $notnow, 'Nothing parked. When a client says the timing is wrong, press Not now on their job and give it the day it comes back.', $nnHint);
}
if ($archived){
  $dashSec('archived', 'Archived jobs', $dashSort($archived, 'archived'), '');
}
?>
<script>
// v1.7: remember which Jobs-page sections are folded on this device; open/close the follow-up form on a card
(function(){
  var key = 'wpdsec', shut = [];
  try {
    shut = JSON.parse(localStorage.getItem(key) || '[]');
    // first visit after v1.7: Archived starts folded, as it always was
    if (!localStorage.getItem(key + '-init')){ if (shut.indexOf('archived') < 0) shut.push('archived'); localStorage.setItem(key, JSON.stringify(shut)); localStorage.setItem(key + '-init', '1'); }
  } catch(e){}
  // v1.7.1: section order, remembered on this device (key wpdsecorder); arrows on the headings move a section
  (function(){
    var okey = 'wpdsecorder', secs = Array.prototype.slice.call(document.querySelectorAll('details.dsec'));
    if (!secs.length) return;
    var parent = secs[0].parentNode, after = secs[secs.length - 1].nextSibling, saved = [];
    try { saved = JSON.parse(localStorage.getItem(okey) || '[]'); } catch(e){}
    function ids(){ return Array.prototype.slice.call(document.querySelectorAll('details.dsec')).map(function(d){ return d.getAttribute('data-dsec'); }); }
    function apply(order){
      var cur = Array.prototype.slice.call(document.querySelectorAll('details.dsec'));
      cur.sort(function(a, b){ var ia = order.indexOf(a.getAttribute('data-dsec')), ib = order.indexOf(b.getAttribute('data-dsec')); if (ia < 0) ia = 99; if (ib < 0) ib = 99; return ia - ib; });
      cur.forEach(function(d){ parent.insertBefore(d, after); });
      refresh();
    }
    function refresh(){
      var cur = Array.prototype.slice.call(document.querySelectorAll('details.dsec'));
      cur.forEach(function(d, i){ var u = d.querySelector('summary .mvu'), w = d.querySelector('summary .mvd'); if (u) u.disabled = (i === 0); if (w) w.disabled = (i === cur.length - 1); });
    }
    if (saved.length) apply(saved); else refresh();
    document.querySelectorAll('details.dsec summary .mv button').forEach(function(b){
      b.addEventListener('click', function(e){
        e.preventDefault(); e.stopPropagation();   // do not fold the section
        var d = b.closest('details.dsec'), order = ids(), i = order.indexOf(d.getAttribute('data-dsec'));
        var j = b.classList.contains('mvu') ? i - 1 : i + 1;
        if (j < 0 || j >= order.length) return;
        order.splice(i, 1); order.splice(j, 0, d.getAttribute('data-dsec'));
        apply(order);
        try { localStorage.setItem(okey, JSON.stringify(order)); } catch(e){}
      });
    });
  })();
  document.querySelectorAll('details.dsec').forEach(function(d){
    var id = d.getAttribute('data-dsec');
    if (shut.indexOf(id) > -1) d.removeAttribute('open');
    d.addEventListener('toggle', function(){
      var i = shut.indexOf(id);
      if (!d.open && i === -1) shut.push(id);
      if (d.open && i > -1) shut.splice(i, 1);
      try { localStorage.setItem(key, JSON.stringify(shut)); } catch(e){}
    });
  });
  document.querySelectorAll('.fub').forEach(function(b){
    b.addEventListener('click', function(){
      var f = document.getElementById('fu-' + b.getAttribute('data-fu')); if (!f) return;
      document.querySelectorAll('.jc .fu.on').forEach(function(o){ if (o !== f) o.classList.remove('on'); });
      f.classList.toggle('on');
      if (f.classList.contains('on')){ var d = f.querySelector('input[type=date]'); if (d) d.focus(); }
    });
  });
  document.querySelectorAll('.nnb').forEach(function(b){   // v3.1
    b.addEventListener('click', function(){
      var f = document.getElementById('nn-' + b.getAttribute('data-nn')); if (!f) return;
      document.querySelectorAll('.jc .fu.on, .wj-forms .fu.on').forEach(function(o){ if (o !== f) o.classList.remove('on'); });
      f.classList.toggle('on');
      if (f.classList.contains('on')){ var d = f.querySelector('input[type=date]'); if (d) d.focus(); }
    });
  });
  document.querySelectorAll('.lostb').forEach(function(b){
    b.addEventListener('click', function(){
      var f = document.getElementById('lost-' + b.getAttribute('data-lost')); if (!f) return;
      document.querySelectorAll('.jc .fu.on').forEach(function(o){ if (o !== f) o.classList.remove('on'); });
      f.classList.toggle('on');
    });
  });
  document.querySelectorAll('.fu .fuc').forEach(function(c){ c.addEventListener('click', function(){ c.closest('.fu').classList.remove('on'); }); });
})();
</script>
<h2>Add a new job site</h2>
<div class="card">
  <form method="post">
    <input type="hidden" name="act" value="job_create"><input type="hidden" name="csrf" value="<?=$csrf?>">
    <label>Job name (what the client sees, e.g. "100 Sample Rd, Old Hickory")</label>
    <input type="text" name="name" required>
    <div class="grid2">
      <div><label>Brand on the page</label>
      <select name="brand"><?php foreach (PORTAL_BRANDS as $k=>$b) echo '<option value="'.$k.'">'.esc($b['name']).'</option>'; ?></select></div>
      <div><label>Web address ending (optional, auto if blank)</label>
      <input type="text" name="slug" placeholder="e.g. 100-sample-rd"></div>
    </div>
    <div class="grid2">
      <div><label>Start with</label>
      <select name="template"><?php foreach (PORTAL_TEMPLATES as $k=>$t) echo '<option value="'.$k.'">'.esc($t['label']).'</option>'; ?></select></div>
      <div><label>Stage</label>
      <select name="stage"><option value="quote">Quoting - sending quotes, not building yet</option><option value="active">In progress - job is underway</option></select></div>
    </div>
    <p class="muted" style="margin-top:4px">A template creates the usual sections for that kind of job (quote, plans, permits, photos, handover) so the job is ready in one tap. You can rename or delete any of them after.</p>
    <?php if (function_exists('cx_std_folders')){ /* CX1 */ ?><p class="muted" style="margin-top:4px">Every job also gets the standard folders: <?=esc(implode(', ', array_map(fn($d) => $d['name'], cx_std_folders())))?>. Those can be renamed or hidden, not deleted.</p><?php } /* CX1 */ ?>
    <div style="margin-top:12px"><button>Create job site</button></div>
  </form>
</div>
<script>var fl=document.querySelector('.flash:not(.stay)');if(fl)setTimeout(function(){fl.style.transition='opacity .4s';fl.style.opacity='0';setTimeout(function(){fl.remove()},450)},4500);</script>
</main><script>/* PORTAL_UPLOAD_SPINNER */
(function(){if(window.PORTAL_UPLOAD_SPINNER)return;window.PORTAL_UPLOAD_SPINNER=1;var css="#pus-ov{position:fixed;inset:0;z-index:99999;display:none;align-items:center;justify-content:center;flex-direction:column;gap:16px;background:rgba(20,32,26,.72)}#pus-ov.on{display:flex}#pus-w{width:64px;height:64px;border-radius:50%;border:6px solid rgba(201,162,75,.25);border-top-color:#c9a24b;animation:pus-spin 900ms linear infinite}#pus-t{color:#f4efe6;font:600 15px/1.35 system-ui,Segoe UI,Roboto,sans-serif;letter-spacing:.3px}@keyframes pus-spin{to{transform:rotate(360deg)}}";var s=document.createElement("style");s.textContent=css;document.head.appendChild(s);function build(){if(document.getElementById("pus-ov"))return;var ov=document.createElement("div");ov.id="pus-ov";var w=document.createElement("div");w.id="pus-w";var t=document.createElement("div");t.id="pus-t";t.textContent="Uploading, one moment...";ov.appendChild(w);ov.appendChild(t);document.body.appendChild(ov);}if(document.body)build();else document.addEventListener("DOMContentLoaded",build);function hasFile(f){try{var i=f.querySelectorAll("input[type=file]");for(var k=0;k<i.length;k++){if(i[k].files&&i[k].files.length)return true;}}catch(e){}return false;}function isUp(f){return (f.getAttribute&&/multipart/i.test(f.getAttribute("enctype")||""))||(f.querySelector&&f.querySelector("input[type=file]"));}document.addEventListener("submit",function(e){var f=e.target;if(!f||f.tagName!=="FORM")return;if(isUp(f)&&hasFile(f)){build();var ov=document.getElementById("pus-ov");if(ov)ov.classList.add("on");}},true);window.addEventListener("pageshow",function(){var ov=document.getElementById("pus-ov");if(ov)ov.classList.remove("on");});})();</script>
</body></html>
<?php exit; }

// ============ JOB EDITOR ============
if (empty($job['clientkey'])){ $job['clientkey'] = bin2hex(random_bytes(6)); save_job($job); }
if (empty($job['permitkey'])){ $job['permitkey'] = bin2hex(random_bytes(6)); save_job($job); }
if (empty($job['teamkey'])){ $job['teamkey'] = bin2hex(random_bytes(6)); save_job($job); }
$b = job_brand($job);
$publicUrl = PORTAL_BASE_URL . '/' . $job['slug'];
$clientUrl = $publicUrl . '?k=' . $job['clientkey'];
$permitUrl = $publicUrl . '?p=' . $job['permitkey'];
$teamUrl = $publicUrl . '?t=' . $job['teamkey'];
$tab = in_array($_GET['tab'] ?? '', array_merge((function_exists('mc1_site_tab') && is_array($job ?? null) && mc1_site_tab($job) === 'site') ? ['site'] : [], ['files','money','sched','msgs','team','send','updates','activity','share','setup','contracts','client','subs','todos','costs'])) ? $_GET['tab'] : 'files';   /* MC1 */   // v3.5: costs
// Messages and Send update are one screen now. Old links and redirects still land right.
if ($tab === 'msgs' || $tab === 'send') $tab = 'updates';
if ($tab === 'updates'){
  $nSeen = count($job['messages'] ?? []);
  if (($job['msgs_seen_n'] ?? -1) !== $nSeen){ $job['msgs_seen_n'] = $nSeen; save_job($job); }
}
if ($tab === 'team'){
  $nSeenT = count($job['teammsgs'] ?? []);
  if (($job['team_seen_n'] ?? -1) !== $nSeenT){ $job['team_seen_n'] = $nSeenT; save_job($job); }
}
$nMsgs = count($job['messages'] ?? []);
$nTeam = count($job['team'] ?? []);
$nSched = count($job['schedule'] ?? []);
$nSecs = 0;
foreach (($job['sections'] ?? []) as $s3){ if (sec_is_internal($s3) && !user_can('see_internal')) continue; $nSecs += count($s3['items'] ?? []); }   // v3.9: the number beside Documents counts files, not folders
$nDue = count(array_filter($job['money']['payments'] ?? [], fn($p) => ($p['status'] ?? 'due') !== 'paid'))
      + count(array_filter($job['money']['changes'] ?? [], fn($c) => ($c['status'] ?? 'due') !== 'paid' && (float)($c['amount'] ?? 0) > 0));
$tabUrl = fn($t) => 'admin.php?job=' . urlencode($job['slug']) . '&tab=' . $t;
head_html('Edit - ' . $job['name']); ?>
<?php admin_bar('jobs'); ?>
<div class="jobctx">
  <a class="back" href="admin.php" title="All jobs">&larr;</a>
  <span class="jn"><?=esc($job['name'])?><?php if (!empty($job['archived'])) echo ' <span class="arch">ARCHIVED</span>'; ?></span>
</div>
<?php
// A quote only reaches the client once it is published. Say so, loudly, everywhere.
$qStatus = $job['quote']['status'] ?? '';
if ($qStatus !== '' && !in_array($qStatus, ['published', 'approved'], true)){ ?>
<div class="qwarn">
  <b>Your client cannot see this quote yet.</b>
  It is still a draft, so their page shows no proposal at all.
  <a href="quote.php?job=<?=urlencode($job['slug'])?>">Open the quote and press Publish</a> to put it in front of them.
</div>
<?php } ?>
<?php if (is_file(__DIR__ . '/job_shell_inc.php')) include __DIR__ . '/job_shell_inc.php';   // v2.5: matching look + job Overview ?>
<div class="shell wp25">
<aside class="side">
<?php
// v1.7.5: the job photo at the top of the menu, so the job is recognisable at a glance
if (function_exists('job_cover_url')){ $cvS = job_cover_url($job); if ($cvS) echo '<a class="sidepic" href="' . $tabUrl('files') . '" title="Change under Documents: hover a photo, Use as job photo"><img src="' . esc($cvS) . '" alt=""></a>'; }
// Grouped down the left. Every destination in the portal is reachable from every screen.
$jq = urlencode($job['slug']);
$qs = $job['quote']['status'] ?? '';
$qChip = $qs === '' ? 0 : ($qs === 'draft' ? 'Draft' : ($qs === 'approved' ? 'Signed' : 'Live'));
$navGroups = [
  'This job' => [
    ...((function_exists('todos_enabled') && todos_enabled()) ? [['todos', $tabUrl('todos'), '&#9745;', 'To-dos', function_exists('todos_open_count') ? todos_open_count((string)$job['slug']) : 0]] : []),   // v3.4: right under Overview
    ['setup',   $tabUrl('setup'),    '&#9881;&#65039;', 'Job details', 0],   // v1.7.4: first, not hidden at the foot
    ['files',   $tabUrl('files'),    '&#128193;', 'Documents',      $nSecs],
    ['sched',   $tabUrl('sched'),    '&#128197;', 'Schedule',       $nSched],
    ['team',    $tabUrl('team'),     '&#128119;', 'Team',           $nTeam],
    ['quote',   'quote.php?job='.$jq,'&#129534;', 'Quote',          $qChip],
    // roofing jobs get the measure-and-price screen as a tab; other brands never see it
    ...((($job['brand'] ?? '') === 'roof' && is_file(__DIR__ . '/roof.php')) ? [['roof', 'roof.php?job='.$jq, '&#127968;', 'Roof', (!empty($job['roof']['sheet']['squares_order']) ? $job['roof']['sheet']['squares_order'] . ' sq' : 0)]] : []),
    ['contracts', $tabUrl('contracts'), '&#128220;', 'Contracts',    count($job['contracts'] ?? [])],
    ...((function_exists('trades_tab_render') && user_can('bid_send')) ? [['subs', $tabUrl('subs'), '&#129309;', 'Trades', trades_tab_count($job)]] : ((function_exists('bid_job_tab_render') && user_can('bid_send')) ? [['subs', $tabUrl('subs'), '&#129309;', 'Subs &amp; bids', bid_job_tab_count($job)]] : [])),   // TRADES
    ['money',   $tabUrl('money'),    '&#128176;', 'Payments',       $nDue],
    ...((function_exists('costs_enabled') && costs_enabled() && function_exists('wc_can') && wc_can()) ? [['costs', $tabUrl('costs'), '&#128200;', 'Costs', (function_exists('wc_margin_brief') && ($__mb = wc_margin_brief($job)) && $__mb['pct'] !== null) ? $__mb['pct'] . '%' : 0]] : []),   // v3.5: owner only
    ['updates', $tabUrl('updates'),  '&#128172;', 'Updates',        $nMsgs],
    // arrange the client's page: block order and the pinned note (needs layout_lib.php)
    ...(function_exists('client_layout_order') ? [['client', $tabUrl('client'), '&#128203;', 'Client page', (trim((string)($job['client_note']['text'] ?? '')) !== '' ? 'note' : 0)]] : []),
  ],
  'Share &amp; record' => [
    ['share',    $tabUrl('share'),    '&#128279;', 'Share &amp; QR', 0],
    ['activity', $tabUrl('activity'), '&#128220;', 'Activity',       0],
  ],
];
$navFoot = [];   // v1.7.4: Job details moved up into This job
$navItem = function($it) use ($tab){
  [$k, $href, $ico, $label, $n] = $it;
  echo '<a href="' . $href . '"' . ($tab === $k ? ' class="on"' : '') . '>'
     . '<span class="si">' . $ico . '</span><span class="sl">' . $label . '</span>';
  if ($n) echo '<span class="sc">' . $n . '</span>';
  echo '</a>';
};
foreach ($navGroups as $gname => $items){
  echo '<div class="sg">' . $gname . '</div>';
  foreach ($items as $it) $navItem($it);
}
if ($navFoot){ echo '<div class="sfoot">'; foreach ($navFoot as $it) $navItem($it); echo '</div>'; }
?>
</aside>
<main>
<?php if ($flash) echo '<div class="flash' . (preg_match('/^Not (generated|released)/', $flash) ? ' stay" style="background:#7c2d21' : '') . '">'.esc($flash).'</div>'; ?>

<?php if ($tab === 'contracts'){ contract_ui_render($job, $csrf); } ?>
<?php if ($tab === 'subs' && user_can('bid_send')){ if (function_exists('trades_tab_render')) trades_tab_render($job, $csrf); elseif (function_exists('bid_job_tab_render')) bid_job_tab_render($job, $csrf); } ?>

<?php if ($tab === 'client' && function_exists('cph_admin_tab') && cph_admin_tab($job, $csrf)){ /* CP2a: the client home, previewed and edited on the page (cph_view.php, cph.js) */ } elseif ($tab === 'client' && function_exists('client_layout_order')){ $clo = client_layout_order($job); if (defined('CPH_OLD')) $clo = array_values(array_filter($clo, fn($k) => in_array($k, CPH_OLD, true)));   /* CP2a: a Roofing job keeps its old blocks here */ $cn = $job['client_note'] ?? []; ?>
<div class="abar gold" style="margin-top:4px"><span class="ico">&#128203;</span>Client page <span class="sub">what <?=esc($job['client'] ?? 'the client')?> sees, top to bottom</span></div>
<div class="card">
  <p class="muted" style="margin:0 0 10px">Use the arrows to move a block up or down. Blocks the job does not have yet (no quote, no payments) are skipped on the page but keep their place here. <a href="<?=esc($clientUrl)?>" target="_blank" rel="noopener">Open the client page</a> to check.</p>
  <div id="cllist">
  <?php foreach ($clo as $pos => $k){ [$lbl, $why] = CLIENT_BLOCKS[$k];
    $has = true;
    if ($k === 'note') $has = trim((string)($cn['text'] ?? '')) !== '';
    if ($k === 'quote') $has = in_array($job['quote']['status'] ?? '', ['published','approved'], true);
    if ($k === 'money') $has = function_exists('money_has') ? money_has($job) : !empty($job['money']);
    if ($k === 'schedule') $has = !empty($job['schedule']);
    if ($k === 'team') $has = !empty($job['team']);
    if ($k === 'files') $has = !empty($job['sections']); ?>
    <div class="mrow" style="gap:10px;align-items:center;<?= $has ? '' : 'opacity:.55' ?>">
      <span style="flex:0 0 26px;text-align:center;color:var(--muted);font-size:13px"><?= $pos + 1 ?></span>
      <span style="flex:1;min-width:180px"><b style="color:var(--forest)"><?=esc($lbl)?></b><?php if (!$has) echo ' <span class="muted" style="font-size:12px">(nothing to show yet)</span>'; ?><br><span class="muted" style="font-size:12.5px"><?=esc($why)?></span></span>
      <form method="post" style="margin:0"><input type="hidden" name="act" value="cl_move"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="key" value="<?=esc($k)?>"><input type="hidden" name="dir" value="up"><button class="ghost small" <?= $pos === 0 ? 'disabled' : '' ?> aria-label="Move up">&uarr;</button></form>
      <form method="post" style="margin:0"><input type="hidden" name="act" value="cl_move"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="key" value="<?=esc($k)?>"><input type="hidden" name="dir" value="down"><button class="ghost small" <?= $pos === count($clo) - 1 ? 'disabled' : '' ?> aria-label="Move down">&darr;</button></form>
    </div>
  <?php } ?>
  </div>
</div>

<h2>Pinned note</h2>
<div class="card">
  <form method="post">
    <input type="hidden" name="act" value="cl_note"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>">
    <label>A short message that sits at the top of the client's page (leave empty to remove it)</label>
    <textarea name="text" rows="3" maxlength="1200" placeholder="e.g. Shell arrives Tuesday morning - please keep the driveway clear from 7am. Next payment is due on delivery."><?=esc($cn['text'] ?? '')?></textarea>
    <?php if (!empty($cn['text'])) echo '<p class="muted" style="margin:6px 0 0">Currently signed "' . esc($cn['by'] ?? '') . '", ' . esc($cn['date'] ?? '') . '.</p>'; ?>
    <div class="row" style="align-items:center;gap:14px;margin-top:10px">
      <button class="small">Save note</button>
      <label style="display:inline-flex;align-items:center;gap:7px;margin:0;font-size:14px;color:var(--ink)"><input type="checkbox" name="notify" value="1" style="width:auto"> Email the client that there is a new note</label>
    </div>
    <?php if (function_exists('mc1_picker_html')) echo mc1_picker_html($job, 'note');   /* MC1 */ ?>
  </form>
</div>
<?php } ?>

<?php if ($tab === 'activity'){
  $ic = ['upload'=>'&#128228;','note'=>'&#128119;','message'=>'&#128172;','approval'=>'&#9989;','send'=>'&#9993;&#65039;','view'=>'&#128065;&#65039;'];
?>
<div class="abar gray" style="margin-top:4px"><span class="ico">&#128220;</span>Activity <span class="sub">everything that has happened on this job, newest first</span></div>
<div class="card">
<?php $acts = array_reverse($job['activity'] ?? []); if (!$acts) echo '<p class="muted">Nothing yet. Uploads, notes, messages, approvals and the updates you send will show up here.</p>'; ?>
<?php $aside = function($a){ $t = $a['type'] ?? ''; $w = strtolower((string)($a['who'] ?? ''));
  if ($t === 'message' || $t === 'approval' || strpos($w, 'client') !== false) return ['#f3e3c3;color:#7a5a25', 'Client'];
  if ($t === 'note' && strpos((string)($a['text'] ?? ''), 'Pinned') === false) return ['#e7e2f2;color:#4a3b73', 'Team'];
  if ($w === 'odoo' || $w === 'crm sync') return ['#f2efe8;color:#6b6f64', 'Sync'];
  return ['#e6efe6;color:#2c6437', 'Office']; }; ?>
<?php foreach ($acts as $a){ [$sideBg, $sideLbl] = $aside($a); ?>
  <div class="mrow" style="gap:11px">
    <span style="flex:0 0 auto;width:34px;height:34px;border-radius:50%;background:var(--paper);border:1px solid var(--line);display:flex;align-items:center;justify-content:center;font-size:16px"><?=$ic[$a['type'] ?? ''] ?? '&#8226;'?></span>
    <span style="flex:1;min-width:200px"><span style="display:inline-block;font-size:10.5px;letter-spacing:.06em;text-transform:uppercase;border-radius:4px;padding:1px 6px;margin-right:6px;vertical-align:middle;background:<?=$sideBg?>"><?=$sideLbl?></span><span style="color:var(--forest);font-weight:600"><?=esc($a['text'] ?? '')?></span><br><span class="muted"><?=esc($a['date'] ?? '')?><?php if (trim((string)($a['who'] ?? '')) !== '') echo ' &middot; ' . esc($a['who']); ?></span></span>
  </div>
<?php } ?>
</div>
<?php } ?>

<?php if ($tab === 'updates'){
  [$job, $lch] = ensure_job_links($job); if ($lch) save_job($job);
?>
<?php $slog = array_reverse($job['sends'] ?? []); $slogN = count($slog); ?>
<div class="abar blue" style="margin-top:4px"><span class="ico">&#128232;</span>Emails sent for this job<?php if ($slogN) echo ' <span class="sub" style="color:#1d6e3a;font-weight:600">&#9989; ' . $slogN . ' sent &middot; latest ' . esc($slog[0]['date'] ?? '') . '</span>'; else echo ' <span class="sub">every email you send from here is stored below so you can follow it up later</span>'; ?></div>
<div class="card">
<?php if (!$slogN){ ?>
  <p class="muted">Nothing sent yet. When you send an invite or a group update it lands here with the date, who got it, and the exact message that went out.</p>
<?php } else { foreach (array_slice($slog, 0, 8) as $sl){ ?>
  <details style="border:1px solid var(--line);border-radius:10px;padding:9px 13px;background:#fff;margin-bottom:6px">
    <summary style="cursor:pointer">
      <b style="color:var(--forest)"><?=esc($sl['subject'] ?? '')?></b>
      <?php if (!empty($sl['test'])) echo ' <span style="background:#fdf3d8;color:#7a5a25;border-radius:6px;padding:1px 7px;font-size:12px;font-weight:600">test</span>'; ?><br>
      <span class="muted" style="font-size:13px"><?=esc($sl['date'] ?? '')?> &middot; to <?=esc(implode(', ', (array)($sl['to'] ?? [])))?> <span style="color:#1d6e3a">&middot; tap to read what was sent</span></span>
    </summary>
    <?php if (!empty($sl['body'])){ ?><pre style="white-space:pre-wrap;font-family:inherit;font-size:14px;color:#3a4450;margin:8px 0 2px;border-top:1px dashed var(--line);padding-top:8px"><?=esc($sl['body'])?></pre><?php } else { ?><p class="muted" style="margin-top:8px">The full message text was not stored for this one (sent before tracking was added).</p><?php } ?>
  </details>
<?php }
  if ($slogN > 8) echo '<p class="muted">Showing the last 8. The rest are in Sent history further down this page.</p>';
} ?>
</div>

<?php if (($job['stage'] ?? '') === 'quote'){
  $tpls = templates_all(); $tpl = $tpls[0];
  foreach ($tpls as $t0) if (($t0['id'] ?? '') === 'invite') $tpl = $t0;
  // ?tid= picks one out of the library; without it you get the invite as before
  $wantTid = trim($_GET['tid'] ?? '');
  if ($wantTid !== '') foreach ($tpls as $t0) if (($t0['id'] ?? '') === $wantTid) $tpl = $t0;
  $bd0 = job_brand($job);
  $invFirst = trim(explode(' ', trim($job['client'] ?? ''))[0] ?? '');
  $invAddr = trim($job['client_address'] ?? '') !== '' ? trim($job['client_address']) : $job['name'];
  $invMap = ['{{brand}}'=>$bd0['name'], '{{address}}'=>$invAddr, '{{first_name}}'=>($invFirst !== '' ? $invFirst : 'there'), '{{client_name}}'=>trim($job['client'] ?? ''), '{{phone}}'=>($bd0['phone'] ?? '')];
  $invSubject = strtr($tpl['subject'] ?? '', $invMap);
  $escMap = []; foreach ($invMap as $k=>$v) $escMap[$k] = esc($v);
  $escMap['{{link}}'] = esc(short_url($job['links']['client'] ?? ''));
  $escMap['{{date}}'] = '<span data-appt>soon</span>';
  $invHtml = strtr($tpl['html'] ?? '', $escMap);
  $invBro = is_file(DATA_DIR . '/brochure/' . ($job['brand'] ?? 'homes') . '.pdf');
  $invEmail = trim($job['client_email'] ?? '');
  $invEmailOk = $invEmail !== '' && filter_var($invEmail, FILTER_VALIDATE_EMAIL);
?>
<div class="abar gold" style="margin-top:4px"><span class="ico">&#129309;</span>Invite <?=esc(($job['client'] ?? '') !== '' ? $job['client'] : 'your client')?> to the portal <span class="sub">their first hello - your template, the meeting date, the brochure</span></div>
<div class="card">
  <style>
  .invtb{display:flex;gap:6px;margin:6px 0 0}
  .invtb button{background:#fff;border:1px solid var(--line);border-radius:8px;min-width:38px;padding:6px 10px;font-size:14px;cursor:pointer;color:var(--forest)}
  .invtb button:hover{background:var(--paper)}
  .inved{border:1px solid var(--line);border-radius:0 10px 10px 10px;background:#fff;padding:14px 16px;min-height:170px;font-size:15.5px;line-height:1.55;color:#26303a}
  .inved:focus{outline:2px solid #1d4e89;outline-offset:1px}
  .inved [data-appt]{background:#fdf3d8;border-radius:4px;padding:0 3px}
  .invnote{font-size:12.5px;color:var(--muted);margin-top:4px}
  </style>
  <?php if (!$invEmailOk){ ?>
  <p style="background:#fdeaea;border:1px solid #e5b4b4;border-radius:10px;padding:10px 14px;color:#8a2f2f"><b>No client email saved yet.</b> Add it in the <a href="<?=$tabUrl('setup')?>">Job details</a> first - the invite needs somewhere to go.</p>
  <?php } ?>
  <?php if (count($tpls) > 1){ ?>
  <div class="row" style="margin-bottom:12px;align-items:center">
    <label style="margin:0">Template</label>
    <select style="min-width:250px" onchange="location.href='admin.php?job=<?=urlencode($job['slug'])?>&amp;tab=send&amp;tid=' + encodeURIComponent(this.value)">
      <?php foreach ($tpls as $t0){ ?>
      <option value="<?=esc($t0['id'] ?? '')?>"<?=($t0['id'] ?? '') === ($tpl['id'] ?? '') ? ' selected' : ''?>><?=esc($t0['name'] ?? ($t0['id'] ?? ''))?></option>
      <?php } ?>
    </select>
    <span class="muted">the subject and message below start from whichever one you pick</span>
  </div>
  <?php } ?>
  <form method="post" id="invform" onsubmit="document.getElementById('inv-mh').value = document.getElementById('inv-ed').innerHTML;">
    <input type="hidden" name="act" value="invite_send"><input type="hidden" name="csrf" value="<?=$csrf?>">
    <input type="hidden" name="job" value="<?=esc($job['slug'])?>">
    <input type="hidden" name="message_html" id="inv-mh">
    <label>Subject</label>
    <input type="text" name="subject" value="<?=esc($invSubject)?>" required>
    <div class="grid2" style="margin-top:10px">
      <div><label>Meeting day</label><input type="date" id="inv-date" onchange="invDate()"></div>
      <div><label>Time</label><input type="time" id="inv-time" value="12:00" onchange="invDate()"></div>
    </div>
    <p class="invnote">Pick the day and time you agreed on - the highlighted part of the message fills itself in.</p>
    <label style="margin-top:10px">Message <span class="muted" style="font-weight:400">(tap in and edit anything before it goes)</span></label>
    <div class="invtb">
      <button type="button" onclick="invCmd('bold')" title="Bold"><b>B</b></button>
      <button type="button" onclick="invCmd('italic')" title="Italic"><i>I</i></button>
      <button type="button" onclick="invCmd('underline')" title="Underline"><u>U</u></button>
      <button type="button" onclick="invLink()" title="Add a link">&#128279;</button>
    </div>
    <div class="inved" id="inv-ed" contenteditable="true"><?=$invHtml?></div>
    <div style="margin-top:12px">
      <label class="snk" style="padding:6px 0"><input type="checkbox" name="with_brochure" value="1" <?=$invBro ? 'checked' : 'disabled'?> style="width:auto;transform:scale(1.2)"> <span>Attach our brochure<?=$invBro ? ' <span class="muted">(a copy also lands on their page)</span>' : ' <span class="no" style="color:var(--red);font-size:12px">no brochure on file yet - ask Claude to load one</span>'?></span></label>
      <label class="snk" style="padding:6px 0"><input type="checkbox" name="test_to_me" value="1" style="width:auto;transform:scale(1.2)"> <span>Send a test to me first <span class="muted">(goes to info@wallabyhomes.com, the client gets nothing)</span></span></label>
    </div>
    <div style="margin-top:12px"><button <?=$invEmailOk ? '' : 'disabled'?>>Send invite</button> <span class="muted">Goes to <?=$invEmailOk ? esc($invEmail) : 'the client email once saved'?> with their private portal button. Replies come to info@wallabyhomes.com.</span></div>
  </form>
  <details style="margin-top:16px">
    <summary style="cursor:pointer;color:var(--forest);font-weight:600">Edit the template wording (changes every future invite)</summary>
    <div class="row" style="margin-top:10px;align-items:flex-end;flex-wrap:wrap;gap:10px">
      <form method="post" class="row" style="gap:8px;align-items:flex-end;margin:0">
        <input type="hidden" name="act" value="template_new"><input type="hidden" name="csrf" value="<?=$csrf?>">
        <input type="hidden" name="job" value="<?=esc($job['slug'])?>">
        <input type="hidden" name="from" value="<?=esc($tpl['id'] ?? '')?>">
        <div><label style="margin:0">Add a template</label>
          <input type="text" name="t_name" maxlength="80" style="min-width:260px" placeholder="Following up after information sent"></div>
        <button class="small" type="submit">Add, starting from this one</button>
      </form>
      <?php if (($tpl['id'] ?? '') !== 'invite'){ ?>
      <form method="post" style="margin:0" onsubmit="return confirm('Delete this template for good?');">
        <input type="hidden" name="act" value="template_del"><input type="hidden" name="csrf" value="<?=$csrf?>">
        <input type="hidden" name="job" value="<?=esc($job['slug'])?>">
        <input type="hidden" name="tid" value="<?=esc($tpl['id'])?>">
        <button class="small" type="submit">Delete this one</button>
      </form>
      <?php } ?>
    </div>
    <p class="muted" style="margin:8px 0 0">Templates are shared across every job. These tokens fill themselves in:
    <b>{{first_name}} {{client_name}} {{address}} {{brand}} {{phone}} {{date}} {{link}}</b>.</p>
    <form method="post" style="margin-top:10px" onsubmit="document.getElementById('tpl-mh').value = document.getElementById('tpl-ed').innerHTML;">
      <input type="hidden" name="act" value="template_save"><input type="hidden" name="csrf" value="<?=$csrf?>">
      <input type="hidden" name="job" value="<?=esc($job['slug'])?>">
      <input type="hidden" name="tid" value="<?=esc($tpl['id'] ?? 'invite')?>">
      <input type="hidden" name="t_html" id="tpl-mh">
      <label>Template name</label>
      <input type="text" name="t_name" maxlength="80" value="<?=esc($tpl['name'] ?? '')?>">
      <label style="margin-top:10px">Template subject</label>
      <input type="text" name="t_subject" value="<?=esc($tpl['subject'] ?? '')?>">
      <label style="margin-top:10px">Template message</label>
      <div class="invtb">
        <button type="button" onclick="invCmd('bold','tpl-ed')" title="Bold"><b>B</b></button>
        <button type="button" onclick="invCmd('italic','tpl-ed')" title="Italic"><i>I</i></button>
        <button type="button" onclick="invCmd('underline','tpl-ed')" title="Underline"><u>U</u></button>
        <button type="button" onclick="invLink('tpl-ed')" title="Add a link">&#128279;</button>
      </div>
      <div class="inved" id="tpl-ed" contenteditable="true"><?=$tpl['html'] ?? ''?></div>
      <p class="invnote">These fill themselves in on every invite: <code>{{first_name}}</code> <code>{{client_name}}</code> <code>{{address}}</code> <code>{{brand}}</code> <code>{{phone}}</code> <code>{{date}}</code></p>
      <div style="margin-top:10px"><button>Save template</button></div>
    </form>
  </details>
</div>
<script>
function invCmd(c, ed){ document.getElementById(ed || 'inv-ed').focus(); document.execCommand(c, false, null); }
function invLink(ed){ var u = prompt('Link address (https://...)'); if (u){ document.getElementById(ed || 'inv-ed').focus(); document.execCommand('createLink', false, u); } }
function invDate(){
  var d = document.getElementById('inv-date').value, t = document.getElementById('inv-time').value;
  if (!d) return;
  var dt = new Date(d + 'T' + (t || '12:00'));
  var s = dt.toLocaleDateString('en-US', {weekday:'long', month:'long', day:'numeric'});
  if (t) s += ' at ' + dt.toLocaleTimeString('en-US', {hour:'numeric', minute:'2-digit'});
  document.querySelectorAll('#inv-ed [data-appt]').forEach(function(el){ el.textContent = s; });
}
</script>
<?php } ?>

<div class="abar purple" style="margin-top:4px"><span class="ico">&#9993;&#65039;</span>Send an update to the group <span class="sub">one message to the team and the owner - each gets their own portal link</span></div>
<div class="card">
  <form method="post" id="em1-group">
    <input type="hidden" name="act" value="group_send"><input type="hidden" name="csrf" value="<?=$csrf?>">
    <input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="em1_ok" value="">
    <label>Subject</label>
    <input type="text" name="subject" maxlength="160" placeholder="<?=esc('Leave blank for: Project update - ' . $job['name'])?>">
    <label style="margin-top:10px">Message</label>
    <textarea name="message" rows="7" placeholder="Write your update here. It goes to everyone you tick below. Remind them the documents live in the portal - they can open their link and download or view anything." required></textarea>

    <div style="margin-top:14px" class="ct" style="font-size:16px">Who it goes to</div>
    <p class="muted" style="margin:2px 0 6px">The owners are ticked. Team members are not: tick the ones who should get it. Each person gets their own personal link that opens straight to their page.</p>
    <style>
    .sndlist{display:flex;flex-direction:column;gap:2px}
    .snk{display:flex;align-items:center;gap:10px;padding:8px 6px;border-radius:9px;cursor:pointer}
    .snk:hover{background:var(--paper)}
    .snk input[type=checkbox]{width:auto;flex:0 0 auto;transform:scale(1.2)}
    .snk.noemail{opacity:.55;cursor:not-allowed}
    .snki{flex:0 0 auto;width:30px;height:30px;border-radius:50%;border:1.5px solid rgba(176,136,80,.4);background:#fbf7f0;display:flex;align-items:center;justify-content:center;color:var(--bronze)}
    .snki svg{width:15px;height:15px;stroke:currentColor;stroke-width:1.6;fill:none;stroke-linecap:round;stroke-linejoin:round}
    .snk .no{margin-left:auto;font-size:12px;color:var(--red)}
    </style>
    <div class="sndlist">
      <?php
      $ownerEmail = trim($job['client_email'] ?? '');
      $ownerHas = $ownerEmail !== '' && filter_var($ownerEmail, FILTER_VALIDATE_EMAIL);
      ?>
      <label class="snk <?=$ownerHas?'':'noemail'?>">
        <input type="checkbox" name="to_client" value="1" <?=$ownerHas?((function_exists('mc1_c1_default_on') && !mc1_c1_default_on($job)) ? '' : 'checked'):'disabled'?>>
        <span class="snki"><svg viewBox="0 0 24 24"><path d="M3 11l9-7 9 7"/><path d="M5 10v10h14V10"/><path d="M10 20v-6h4v6"/></svg></span>
        <span><b style="color:var(--forest)"><?=esc($job['client'] ?: 'The owner')?></b> <span style="color:#7a5a25;font-weight:600;font-size:13px">&middot; Owner</span><?php if($ownerHas) echo ' <span class="muted">&middot; '.esc($ownerEmail).'</span>'; ?></span>
        <?php if(!$ownerHas) echo '<span class="no">no email - add under Job details</span>'; ?>
      </label>
      <?php if (function_exists('tc1_group_row')) echo tc1_group_row($job);   /* TC1: Client 2 */ foreach (($job['team'] ?? []) as $tm){ $has = trim($tm['email'] ?? '') !== '' && filter_var($tm['email'], FILTER_VALIDATE_EMAIL); ?>
      <label class="snk <?=$has?'':'noemail'?>">
        <input type="checkbox" name="ids[]" value="<?=esc($tm['id'])?>" <?=$has?'':'disabled'?>><?php /* EM1: team members are not ticked at first */ ?>
        <?=role_icon($tm['role'] ?? '', 'snki')?>
        <span><b style="color:var(--forest)"><?=esc($tm['name'])?></b><?php if(($tm['role']??'')!=='') echo ' <span style="color:#4a3b73;font-weight:600;font-size:13px">&middot; '.esc($tm['role']).'</span>'; ?><?php if($has) echo ' <span class="muted">&middot; '.esc($tm['email']).'</span>'; ?></span>
        <?php if(!$has) echo '<span class="no">no email yet</span>'; ?>
      </label>
      <?php } ?>
    </div>
<?php // EM1: a document with the update, attached to each email (any folder but Internal-only)
$__gdocs = function_exists('wmsg_client_docs') ? wmsg_client_docs($job) : [];
if ($__gdocs){ $__grp = ''; ?>
    <label style="margin-top:12px">Send a document with it (optional)</label>
    <select name="doc">
      <option value="">No document</option>
<?php foreach ($__gdocs as $__d){ if ($__d['section'] !== $__grp){ if ($__grp !== '') echo '</optgroup>'; $__grp = $__d['section']; echo '<optgroup label="' . esc($__grp) . '">'; } ?>
      <option value="<?=esc($__d['ref'])?>"><?=esc($__d['label'])?><?=$__d['date'] !== '' ? ' (' . esc($__d['date']) . ')' : ''?></option>
<?php } echo '</optgroup>'; ?>
    </select>
    <p class="muted" style="font-size:12.5px;margin:6px 0 0">The file is attached to the email, so everyone you tick can open it, team members too. Internal-only folders are not listed. Up to 15 MB.</p>
<?php } ?>
    <div style="margin-top:14px"><button>Send update</button> <span class="muted">Replies come back to you at info@wallabyhomes.com.</span></div>
  </form>
  <script>
  // EM1: "This will go to:" with every name, and nothing goes until it is confirmed
  (function(){
    var f = document.getElementById('em1-group'); if (!f) return;
    f.addEventListener('submit', function(ev){
      var names = [];
      f.querySelectorAll('input[type=checkbox]:checked').forEach(function(cb){
        if (cb.disabled) return;
        var l = cb.closest('label'), b = l ? l.querySelector('b') : null;
        if (b) names.push(b.textContent.trim());
      });
      if (!names.length){ ev.preventDefault(); alert('Tick at least one person first.'); return; }
      var subj = (f.subject.value || '').trim() || f.subject.getAttribute('placeholder').replace(/^Leave blank for: /, '');
      var d = f.querySelector('select[name=doc]'), dl = (d && d.value) ? d.options[d.selectedIndex].text : '';
      var txt = 'This will go to:\n- ' + names.join('\n- ') + '\n\nSubject: ' + subj + (dl ? '\nWith: ' + dl : '') + '\n\nSend it now?';
      if (!confirm(txt)){ ev.preventDefault(); return; }
      f.em1_ok.value = '1';
    });
  })();
  </script>
</div>

<?php if (!empty($job['sends'])){ ?>
<div class="abar gray"><span class="ico">&#128220;</span>Sent history</div>
<div class="card">
  <?php $si = count($job['sends']); foreach (array_reverse($job['sends']) as $s){ $si--; ?>
  <details style="border-bottom:1px solid var(--line);padding:10px 2px">
    <summary style="cursor:pointer"><b style="color:var(--forest)"><?=esc($s['subject'])?></b> <span class="muted"><?=esc($s['date'])?> &middot; <?=(int)$s['count']?> recipient<?=$s['count']>1?'s':''?></span></summary>
    <div style="margin-top:10px;padding:12px 14px;background:var(--paper);border:1px solid var(--line);border-radius:10px">
      <div style="font-size:13px;margin-bottom:8px;color:#555"><b>Sent to:</b> <?=esc(implode(', ', $s['to'] ?? []))?></div>
      <?php if (!empty($s['body'])){ ?><div style="white-space:pre-wrap;font-size:14px;line-height:1.55;color:#2a2a2a"><?=esc($s['body'])?></div><?php } else { ?><div style="font-size:13px;color:#999">(The message text wasn't saved for this earlier send - new sends from now on will show the full message here.)</div><?php } ?>
      <form method="post" action="admin.php" onsubmit="return confirm('Remove this line from your sent history? This only clears the log entry - it does not recall any email that already went out.')" style="margin-top:12px">
        <input type="hidden" name="act" value="send_del"><input type="hidden" name="csrf" value="<?=$csrf?>">
        <input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="i" value="<?=$si?>">
        <button style="background:var(--red);color:#fff;border:0;border-radius:8px;padding:8px 14px;font:inherit;font-size:13px;cursor:pointer">Delete this entry</button>
      </form>
    </div>
  </details>
  <?php } ?>
</div>
<?php } ?>
<?php } ?>

<?php if ($tab === 'share'){
  [$job, $lch] = ensure_job_links($job); if ($lch) save_job($job); $L = $job['links'];
  $clientS = short_url($L['client']); $permitS = short_url($L['permit']); $teamS = short_url($L['team']);
?>
<div class="abar" style="margin-top:4px"><span class="ico">&#128279;</span>Share this job <span class="sub">short links: crew, client, inspector, team - plus a personal link per pro</span></div>
<div class="card">
  <div class="muted">Crew / job site link (this is what the QR sign opens - shows shared sections only)</div>
  <div style="font-weight:600;color:var(--forest);word-break:break-all"><?=esc($publicUrl)?></div>
  <div class="row" style="margin-top:8px">
    <button class="copy small" type="button" onclick="navigator.clipboard.writeText('<?=esc($publicUrl)?>').then(()=>{this.textContent='Copied!'})">Copy crew link</button>
    <a class="btn ghost small" href="<?=esc($publicUrl)?>" target="_blank">View as crew</a>
    <a class="btn ghost small" href="sign.php?j=<?=urlencode($job['slug'])?>" target="_blank">Print QR sign</a>
  </div>
  <div style="border-top:1px solid var(--line);margin:14px 0 12px"></div>
  <div class="muted">Private client link (also shows the "Client only" sections - quotes, invoices, etc.)</div>
  <div style="font-weight:600;color:var(--bronze);word-break:break-all"><?=esc($clientS)?></div>
  <div class="row" style="margin-top:8px">
    <button class="copy small" type="button" onclick="navigator.clipboard.writeText('<?=esc($clientS)?>').then(()=>{this.textContent='Copied!'})">Copy client link</button>
    <a class="btn ghost small" href="<?=esc($clientUrl)?>" target="_blank">View as client</a>
    <?php $cEm = trim($job['client_email'] ?? ''); if ($cEm !== ''){ ?>
    <form method="post" style="display:inline;margin:0" onsubmit="return confirm('Email this link to <?=esc(addslashes($cEm))?> now?');">
      <input type="hidden" name="act" value="share_send"><input type="hidden" name="csrf" value="<?=$csrf?>">
      <input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="who" value="client">
      <button class="small" type="submit">Email this to <?=esc(($job['client'] ?? '') !== '' ? $job['client'] : 'the client')?></button>
    </form>
    <?php } else { ?><span class="muted">add a client email under Job details to send this automatically</span><?php } if (function_exists('tc1_share_button')) echo tc1_share_button($job, $csrf);   /* TC1: Client 2 */ ?>
  </div>
  <div style="border-top:1px solid var(--line);margin:14px 0 12px"></div>
  <div class="muted">Permitting / inspector link (shows ONLY the "Inspector / permitting" sections)</div>
  <div style="font-weight:600;color:#1d4e89;word-break:break-all"><?=esc($permitS)?></div>
  <div class="row" style="margin-top:8px">
    <button class="copy small" type="button" onclick="navigator.clipboard.writeText('<?=esc($permitS)?>').then(()=>{this.textContent='Copied!'})">Copy permitting link</button>
    <a class="btn ghost small" href="<?=esc($permitUrl)?>" target="_blank">View as inspector</a>
    <a class="btn ghost small" href="sign.php?j=<?=urlencode($job['slug'])?>&t=permit" target="_blank">Print permitting QR sign</a>
  </div>
  <div style="border-top:1px solid var(--line);margin:14px 0 12px"></div>
  <div class="muted">Team / professionals link (shows shared + "Project team" sections, key dates, the team directory and team notes - they can UPLOAD documents on it; no pricing)</div>
  <div style="font-weight:600;color:#5b4a8a;word-break:break-all"><?=esc($teamS)?></div>
  <div class="row" style="margin-top:8px">
    <button class="copy small" type="button" onclick="navigator.clipboard.writeText('<?=esc($teamS)?>').then(()=>{this.textContent='Copied!'})">Copy team link</button>
    <a class="btn ghost small" href="<?=esc($teamUrl)?>" target="_blank">View as team</a>
  </div>
  <?php if (!empty($job['team'])){ ?>
  <div style="border-top:1px dashed var(--line);margin:12px 0 8px"></div>
  <div class="muted" style="margin-bottom:6px">Personal links (each pro's own link - opens straight to their page, already signed in as them). The group-send uses these automatically.</div>
  <?php foreach ($job['team'] as $tm){ $code = $L['members'][$tm['id']] ?? ''; if ($code === '') continue; $purl = short_url($code); ?>
  <div class="row" style="align-items:center;gap:8px;padding:5px 0">
    <?=role_icon($tm['role'] ?? '', 'sricon')?>
    <span style="flex:1;min-width:140px"><b style="color:var(--forest)"><?=esc($tm['name'])?></b> <span class="muted" style="word-break:break-all">&middot; <?=esc($purl)?></span></span>
    <button class="copy small" type="button" onclick="navigator.clipboard.writeText('<?=esc($purl)?>').then(()=>{this.textContent='Copied!'})">Copy</button>
    <?php $pEm = trim($tm['email'] ?? ''); if ($pEm !== ''){ ?>
    <form method="post" style="display:inline;margin:0" onsubmit="return confirm('Email their link to <?=esc(addslashes($pEm))?> now?');">
      <input type="hidden" name="act" value="share_send"><input type="hidden" name="csrf" value="<?=$csrf?>">
      <input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="who" value="<?=esc($tm['id'])?>">
      <button class="small" type="submit">Email it to them</button>
    </form>
    <?php } else { ?><span class="muted">no email saved</span><?php } ?>
  </div>
  <?php } ?>
  <style>.sricon{width:26px;height:26px;border-radius:50%;border:1.5px solid rgba(176,136,80,.4);background:#fbf7f0;display:inline-flex;align-items:center;justify-content:center;color:var(--bronze);flex:0 0 auto}.sricon svg{width:14px;height:14px;stroke:currentColor;stroke-width:1.6;fill:none;stroke-linecap:round;stroke-linejoin:round}</style>
  <?php } ?>
  <div style="border-top:1px solid var(--line);margin:12px 0 8px"></div>
  <div class="muted">Client last opened their page: <b style="color:var(--forest)"><?=esc($job['client_last_view'] ?? 'not yet')?></b><?php if (!empty($job['team_last_view'])) echo ' &middot; Team last opened: <b style="color:var(--forest)">' . esc($job['team_last_view']) . '</b>'; ?></div>
  <div id="qrbox"></div>
</div>
<?php } ?>

<?php if ($tab === 'money'){ $m = $job['money'] ?? []; $tt = money_totals($job); ?>
<div class="abar gold" style="margin-top:4px"><span class="ico">&#129534;</span>Payments &amp; billing <span class="sub">contract, change orders and the payment schedule - the client sees all of this on their private page</span></div>
<?php qb_payments_card($job); ?>
<?php if (function_exists('mc_box')) mc_box($job, $csrf); ?>
<div class="card">
  <div class="msum">
    <div class="msbox"><div class="k">Contract</div><div class="v"><?=money_fmt($tt['contract'])?></div></div>
    <div class="msbox"><div class="k">Change orders</div><div class="v"><?=($tt['co'] >= 0 ? '+' : '') . money_fmt($tt['co'])?></div></div>
    <div class="msbox"><div class="k">Project total</div><div class="v"><?=money_fmt($tt['total'])?></div></div>
    <div class="msbox paid"><div class="k">Paid so far</div><div class="v"><?=money_fmt($tt['paid'])?></div></div>
    <div class="msbox bal"><div class="k">Balance remaining</div><div class="v"><?=money_fmt($tt['balance'])?></div></div>
  </div>
  <form method="post" class="row" style="margin-top:12px">
    <input type="hidden" name="act" value="money_set"><input type="hidden" name="csrf" value="<?=$csrf?>">
    <input type="hidden" name="job" value="<?=esc($job['slug'])?>">
    <label style="margin:0">Contract amount:</label>
    <span style="display:inline-flex;align-items:center;gap:0">
      <span style="background:var(--sand);border:1px solid var(--line);border-right:0;border-radius:9px 0 0 9px;padding:11px 10px;font-weight:600;color:var(--forest)">$</span>
      <input type="text" name="contract" value="<?=$tt['contract'] ? esc(rtrim(rtrim(number_format($tt['contract'], 2), '0'), '.')) : ''?>" placeholder="e.g. 85,000" style="width:150px;border-radius:0 9px 9px 0" inputmode="decimal">
    </span>
    <button class="ghost small">Save</button>
  </form>
</div>

<div class="card">
  <div class="ct">Change orders</div>
  <p class="muted" style="margin-bottom:4px">Anything added or changed along the way. Leave the amount blank for a no-charge change - it still goes on the record. When a change order gets paid, tap Mark paid and it moves down into the payment schedule.</p>
  <?php $openCo = 0; foreach (($m['changes'] ?? []) as $i=>$c){ if (($c['status'] ?? 'due') === 'paid') continue; $openCo++; $ca = (float)($c['amount'] ?? 0); ?>
  <div class="mrow">
    <span style="flex:1;min-width:200px"><b style="color:var(--forest)"><?=esc($c['desc'])?></b><br><span class="muted"><?=esc($c['date'] ?? '')?></span></span>
    <span style="font-weight:600;color:<?=$ca > 0 ? 'var(--forest)' : 'var(--muted)'?>"><?=$ca != 0.0 ? ($ca > 0 ? '+' : '') . money_fmt($ca) : 'No charge'?></span>
    <?php if ($ca > 0){ ?>
    <span class="pill pilldue">UNPAID</span>
    <form method="post" style="margin:0"><input type="hidden" name="act" value="co_mark"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="i" value="<?=$i?>"><button class="small">Mark paid</button></form>
    <?php } ?>
    <details style="margin:0"><summary>Edit / remove</summary>
      <form method="post" class="row" style="margin-top:6px">
        <input type="hidden" name="act" value="co_upd"><input type="hidden" name="csrf" value="<?=$csrf?>">
        <input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="i" value="<?=$i?>">
        <input type="text" name="desc" value="<?=esc($c['desc'])?>" style="flex:2;min-width:170px">
        <input type="text" name="amount" value="<?=$ca != 0.0 ? esc(number_format($ca, 2, '.', '')) : ''?>" placeholder="$ (blank = no charge)" style="flex:1;min-width:110px" inputmode="decimal">
        <button class="small">Save</button>
      </form>
      <form method="post" style="margin-top:6px"><input type="hidden" name="act" value="co_del"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="i" value="<?=$i?>"><button class="danger small">Remove this change order</button></form>
    </details>
  </div>
  <?php } ?>
  <?php if (!$openCo) echo '<p class="muted" style="padding:8px 0">No open change orders. Paid ones live in the payment schedule below.</p>'; ?>
  <form method="post" class="row" style="margin-top:10px;border-top:1px solid var(--line);padding-top:12px">
    <input type="hidden" name="act" value="co_add"><input type="hidden" name="csrf" value="<?=$csrf?>">
    <input type="hidden" name="job" value="<?=esc($job['slug'])?>">
    <input type="text" name="desc" placeholder='What changed (e.g. "Larger steps on the pool entry")' style="flex:2;min-width:200px">
    <input type="text" name="amount" placeholder="$ (blank = no charge)" style="flex:1;min-width:120px" inputmode="decimal">
    <button class="small">+ Add change order</button>
  </form>
</div>

<div class="card">
  <div class="ct">Payment schedule</div>
  <p class="muted" style="margin-bottom:4px">Deposit, progress payments, final - as many as the deal needs. Mark one paid and the client sees it instantly (and gets a thank-you email if their email is in Settings).</p>
<?php $qb2c = function_exists('qb2_ctx') ? qb2_ctx($job) : null;   // QB2 ?>
  <?php foreach (($m['payments'] ?? []) as $i=>$p){ $paid = ($p['status'] ?? 'due') === 'paid'; ?>
  <div class="mrow">
    <span style="flex:1;min-width:170px"><b style="color:var(--forest)"><?=esc($p['label'])?></b><br><span class="muted"><?=$paid ? 'Paid ' . esc($p['paid_date'] ?? '') . (($p['paid_by'] ?? '') === 'QuickBooks' ? ' (QuickBooks)' : '') : esc($p['due'] !== '' ? 'Due: ' . $p['due'] : 'Due')?></span></span>
    <span style="font-weight:600;color:var(--forest)"><?=money_fmt((float)$p['amount'])?></span>
    <span class="pill <?=$paid ? 'pillpaid' : 'pilldue'?>"><?=$paid ? 'PAID' : 'DUE'?></span>
    <form method="post" style="margin:0"><input type="hidden" name="act" value="pay_mark"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="i" value="<?=$i?>"><?php if (function_exists('qb2_fp')) echo '<input type="hidden" name="want" value="' . ($paid ? 'due' : 'paid') . '"><input type="hidden" name="pfp" value="' . esc(qb2_fp($p)) . '">';   /* QB2 review: what the page showed */ ?><button class="<?=$paid ? 'ghost ' : ''?>small"><?=$paid ? 'Set back to due' : 'Mark paid'?></button></form>
    <details style="margin:0"><summary>Edit / remove</summary>
      <form method="post" class="row" style="margin-top:6px">
        <input type="hidden" name="act" value="pay_upd"><input type="hidden" name="csrf" value="<?=$csrf?>">
        <input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="i" value="<?=$i?>">
        <input type="text" name="label" value="<?=esc($p['label'])?>" style="flex:2;min-width:140px">
        <input type="text" name="amount" value="<?=esc(number_format((float)$p['amount'], 2, '.', ''))?>" style="flex:1;min-width:100px" inputmode="decimal">
        <input type="text" name="due" value="<?=esc($p['due'] ?? '')?>" placeholder="When due (free text)" style="flex:1;min-width:130px">
        <button class="small">Save</button>
      </form>
      <form method="post" style="margin-top:6px"><input type="hidden" name="act" value="pay_del"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="i" value="<?=$i?>"><button class="danger small">Remove this payment</button></form>
    </details>
    <?php if ($qb2c) echo qb2_row_html($job, $i, $csrf, $qb2c);   // QB2 ?>
  </div>
  <?php } ?>
  <?php foreach (($m['changes'] ?? []) as $i=>$c){ if (($c['status'] ?? 'due') !== 'paid') continue; ?>
  <div class="mrow">
    <span style="flex:1;min-width:170px"><b style="color:var(--forest)">Change order &middot; <?=esc($c['desc'])?></b><br><span class="muted">Paid <?=esc($c['paid_date'] ?? '')?></span></span>
    <span style="font-weight:600;color:var(--forest)"><?=money_fmt((float)$c['amount'])?></span>
    <span class="pill pillpaid">PAID</span>
    <form method="post" style="margin:0"><input type="hidden" name="act" value="co_mark"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="i" value="<?=$i?>"><button class="ghost small">Set back to unpaid</button></form>
  </div>
  <?php } ?>
  <form method="post" class="row" style="margin-top:10px;border-top:1px solid var(--line);padding-top:12px">
    <input type="hidden" name="act" value="pay_add"><input type="hidden" name="csrf" value="<?=$csrf?>">
    <input type="hidden" name="job" value="<?=esc($job['slug'])?>">
    <input type="text" name="label" placeholder='Name (e.g. "Deposit", "Progress payment 2")' style="flex:2;min-width:180px">
    <input type="text" name="amount" placeholder="$" style="flex:1;min-width:90px" inputmode="decimal">
    <input type="text" name="due" placeholder='When (e.g. "On dig day")' style="flex:1;min-width:130px">
    <button class="small">+ Add payment</button>
  </form>
</div>
<?php } ?>

<?php if ($tab === 'updates'){ ?>
<div class="abar gold" id="msgs" style="margin-top:4px"><span class="ico">&#128172;</span>Conversation with the client</div>
<div class="card">
<?php $msgs = $job['messages'] ?? []; if (!$msgs) echo '<p class="muted">No messages yet. When the client writes from their page, it shows here and lands in your email.</p>'; ?>
<?php foreach ($msgs as $i=>$m){ $own = ($m['from'] ?? 'client') === 'owner'; ?>
  <div class="msg" style="<?=$own ? 'background:#f3f7ee;border-radius:10px;padding:10px 14px;border-top:0;margin-bottom:6px' : ''?>">
    <div class="md" style="margin:0 0 3px;font-weight:600;color:<?=$own ? '#2c6437' : 'var(--bronze)'?>"><?=$own ? 'You' : esc(($m['name'] ?? '') !== '' ? $m['name'] : 'Client')?><?php if (!empty($m['re'])) echo ' &middot; Re: ' . esc($m['re']); ?></div>
    <div class="mt"><?=nl2br(esc($m['text']))?></div>
    <div class="md"><?=esc($m['date'] ?? '')?></div>
    <details><summary>Remove</summary>
    <form method="post" style="margin-top:4px"><input type="hidden" name="act" value="msg_del"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="i" value="<?=$i?>"><button class="danger small">Yes, remove this message</button></form>
    </details>
  </div>
<?php } ?>
  <form method="post" style="margin-top:12px">
    <input type="hidden" name="act" value="msg_reply"><input type="hidden" name="csrf" value="<?=$csrf?>">
    <input type="hidden" name="job" value="<?=esc($job['slug'])?>">
    <label>Message the client (this is the box that reaches them - it posts to their page and emails them)</label>
    <textarea name="reply" rows="3" placeholder="e.g. Good catch on the coping color - yes, we can still change it. Call you tomorrow."></textarea>
<?php if (function_exists('mc1_picker_html') && ($__pk = mc1_picker_html($job, 'msg')) !== ''){ echo $__pk;   /* EM1: who gets the email */ ?>
    <p class="muted" style="font-size:12.5px;margin:4px 0 0">Only the people you tick get the email. The message also shows on the client page, which every client on this job shares.</p>
<?php } ?>
<?php // v2.7: send a document with the message, so they do not have to go and find it.
$__docs = function_exists('wmsg_client_docs') ? wmsg_client_docs($job) : [];
if ($__docs){ $__grp = ''; ?>
    <label style="margin-top:8px">Send a document with it (optional)</label>
    <select name="doc">
      <option value="">No document</option>
<?php foreach ($__docs as $__d){ if ($__d['section'] !== $__grp){ if ($__grp !== '') echo '</optgroup>'; $__grp = $__d['section']; echo '<optgroup label="' . esc($__grp) . '">'; } ?>
      <option value="<?=esc($__d['ref'])?>"><?=esc($__d['label'])?><?=$__d['date'] !== '' ? ' (' . esc($__d['date']) . ')' : ''?></option>
<?php } echo '</optgroup>'; ?>
    </select>
    <p class="muted" style="font-size:12.5px;margin:6px 0 0">The document appears in the message with a Download button. Every folder but Internal-only is listed; one that is not on their page is marked.</p>
<?php } ?>
    <div style="margin-top:8px"><button class="small">Post reply</button></div>
  </form>
</div>

<?php } ?>

<?php if ($tab === 'team'){ ?>
<div class="abar purple" style="margin-top:4px"><span class="ico">&#128119;</span>Project team <span class="sub">surveyor, engineer, landscape architect... they get one shared link, see the shared + team sections, and can upload documents themselves</span></div>
<div class="card">
  <div class="muted" style="margin-bottom:4px">Team / professionals link - email this one link to the whole group:</div>
  <div style="font-weight:600;color:#5b4a8a;word-break:break-all"><?=esc($teamUrl)?></div>
  <div class="row" style="margin-top:8px">
    <button class="copy small" type="button" onclick="navigator.clipboard.writeText('<?=esc($teamUrl)?>').then(()=>{this.textContent='Copied!'})">Copy team link</button>
    <a class="btn ghost small" href="<?=esc($teamUrl)?>" target="_blank">View as team</a>
  </div>
  <p class="muted" style="margin-top:8px">On that page each person picks their name, so every upload and note is credited. They see key dates, the team directory, all "Everyone" and "Project team" sections, and team notes. No pricing, no client-only sections. Every upload emails you and every team member who has an email saved below.</p>
</div>

<h2>Team members</h2>
<div class="card">
<?php if (function_exists('rl1_css')) echo rl1_css(); ?>
<?php if (empty($job['team'])) echo '<p class="muted">Nobody on the team yet. Add your first professional below.</p>'; ?>
<?php if (function_exists('rl1_damaged') && rl1_damaged()) echo '<p style="margin:0 0 8px;color:#7c2d21;font-weight:600">The roles list file is damaged. Everyone who has a role can open no page until Web Developer fixes data/roles.json.</p>'; ?>
<?php if (function_exists('rl1_roles')) echo '<p class="muted" style="margin:0 0 4px">Each person\'s role sets the page they open, whether they upload and whether they get the team emails. Their title is yours to change.' . (user_can('portal_settings') ? ' <a href="roles.php" style="color:var(--bronze)">Change the roles list</a>' : '') . '</p>'; ?>
<?php
// RL1: people on the team page first, then the people on the inspector page (a building inspector, the city's contact)
$__rlGroups = ['team' => [], 'inspector' => [], 'none' => []];
foreach (($job['team'] ?? []) as $__k => $__t){ $__pg = function_exists('rl1_page') ? rl1_page($__t) : 'team'; $__rlGroups[isset($__rlGroups[$__pg]) ? $__pg : 'none'][$__k] = $__t; }
foreach ($__rlGroups as $__rlPg => $__rlRows){ if (!$__rlRows) continue;
  if ($__rlGroups['inspector'] || $__rlGroups['none']) echo '<div class="rl1-grp">' . ['team' => 'On the team page', 'inspector' => 'On the inspector page', 'none' => 'Role missing: no page until a role is picked'][$__rlPg] . '</div>';
  if ($__rlPg === 'inspector') echo '<p class="muted" style="margin:0 0 4px">They see only the folders set to "Inspector", sign in with the email on their card, and get no team emails. To send one their link, tick only them under Updates, or use Logins.</p>';
foreach ($__rlRows as $i=>$tm){ ?>
  <div class="mrow">
    <span style="flex:1;min-width:220px">
      <b style="color:var(--forest)"><?=esc($tm['name'])?></b><?php if (($tm['role'] ?? '') !== '') echo ' <span style="color:#4a3b73;font-weight:600;font-size:13px">&middot; ' . esc($tm['role']) . '</span>'; ?><br>
      <?php if (function_exists('rl1_tags_html')) echo '<span style="display:block;margin:0 0 3px">' . rl1_tags_html($tm) . '</span>'; ?>
      <span class="muted"><?php
        $bits = [];
        if (($tm['company'] ?? '') !== '') $bits[] = esc($tm['company']);
        if (($tm['phone'] ?? '') !== '') $bits[] = esc($tm['phone']);
        if (($tm['email'] ?? '') !== '') $bits[] = esc($tm['email']);
        echo $bits ? implode(' &middot; ', $bits) : ((function_exists('rl1_is_inspector') && rl1_is_inspector($tm)) ? 'No email yet. Add it under Edit: it is how they sign in.' : 'No contact details yet - they can fill their own in on the team page');   // RL1
      ?></span>
    </span>
    <details style="margin:0"><summary>Edit / remove</summary>
      <form method="post" class="row" style="margin-top:6px">
        <input type="hidden" name="act" value="team_upd"><input type="hidden" name="csrf" value="<?=$csrf?>">
        <input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="i" value="<?=$i?>">
        <input type="text" name="name" value="<?=esc($tm['name'])?>" placeholder="Name" style="flex:1;min-width:140px">
        <?php if (function_exists('rl1_options_html')){ ?><select name="role_id" class="rl1-pick" aria-label="Role" style="flex:1;min-width:160px"><?=rl1_options_html($tm['role_id'] ?? '', empty($tm['role_id']) ? 'No role yet (team page, as before)' : '')?></select><?php } ?>
        <input type="text" name="role" class="rl1-title" value="<?=esc($tm['role'] ?? '')?>" placeholder="Title on their card (e.g. City manager)" style="flex:1;min-width:130px">
        <input type="text" name="co" value="<?=esc($tm['company'] ?? '')?>" placeholder="Company" style="flex:1;min-width:130px">
        <input type="text" name="phone" value="<?=esc($tm['phone'] ?? '')?>" placeholder="Phone" style="flex:1;min-width:110px">
        <input type="text" name="email" value="<?=esc($tm['email'] ?? '')?>" placeholder="Email (for notifications)" style="flex:1;min-width:170px" inputmode="email">
        <button class="small">Save</button>
      </form>
      <form method="post" style="margin-top:6px"><input type="hidden" name="act" value="team_del"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="i" value="<?=$i?>"><button class="danger small">Remove from the team</button></form>
    </details>
  </div>
<?php } } ?>
  <?php
  // everyone who has ever been on a team here, minus whoever is already on this job
  $available = array_values(array_filter(people_directory(), fn($p)=> !team_has_person($job, $p)));
  $hasKnown  = count($available) > 0;
  ?>
  <style>
  .addwho{margin-top:14px;border-top:1px solid var(--line);padding-top:12px}
  .whotabs{display:flex;gap:8px;margin:8px 0 12px;flex-wrap:wrap}
  .whotab{flex:1;min-width:190px;text-align:left;padding:11px 14px;border-radius:11px;cursor:pointer;
          border:1.5px solid var(--line);background:#fff;color:var(--ink);font:inherit;font-weight:600;line-height:1.25}
  .whotab small{display:block;font-weight:400;font-size:12.5px;color:#7b7268;margin-top:2px}
  .whotab:hover{border-color:rgba(176,136,80,.55)}
  .whotab.on{border-color:#5b4a8a;background:#f1eefa;color:#4a3b73;box-shadow:0 0 0 1px #5b4a8a inset}
  .whotab.on small{color:#6b5f93}
  .rcheck{display:flex;flex-direction:column;gap:2px;margin-top:6px;max-height:340px;overflow-y:auto}
  .rcheck .pgrp,.rcheck .ps-closebox{display:flex;flex-direction:column;gap:2px}   /* PS1: the same spacing inside a category */
  .rck{display:flex;align-items:center;gap:10px;padding:8px 6px;border-radius:9px;cursor:pointer;text-transform:none;letter-spacing:0;font-size:15px;color:var(--ink)}   /* PS1: names in plain case, easier to read */
  .rck:hover{background:var(--paper)}
  .rck input[type=checkbox]{width:auto;flex:0 0 auto;transform:scale(1.2)}
  .rcki{flex:0 0 auto;width:30px;height:30px;border-radius:50%;border:1.5px solid rgba(176,136,80,.4);background:#fbf7f0;display:flex;align-items:center;justify-content:center;color:var(--bronze)}
  .rcki svg{width:15px;height:15px;stroke:currentColor;stroke-width:1.6;fill:none;stroke-linecap:round;stroke-linejoin:round}
  .rckj{display:block;font-size:12.5px;color:#8a8177;margin-top:1px}
  #pplsearch{margin-top:4px}
  .keeprow{display:flex;align-items:center;gap:8px;margin-top:10px;font-size:14px;color:var(--ink)}
  .keeprow input{width:auto;transform:scale(1.2)}
  </style>

  <div class="addwho">
    <div class="ct" style="font-size:17px">Add someone to this team</div>
    <div class="whotabs">
      <button type="button" class="whotab<?= $hasKnown ? ' on' : '' ?>" data-pane="known"<?= $hasKnown ? '' : ' disabled style="opacity:.5;cursor:default"' ?>>
        Someone from the directory
        <small><?= $hasKnown ? count($available) . ' ' . (count($available)===1?'person':'people') . ' in your directory and past jobs' : 'Nobody in the directory yet' ?></small>
      </button>
      <button type="button" class="whotab<?= $hasKnown ? '' : ' on' ?>" data-pane="new">
        Someone new
        <small>Not on any other job yet</small>
      </button>
    </div>

    <div id="pane-known" <?= $hasKnown ? '' : 'hidden' ?>>
    <?php if ($hasKnown){ ?>
      <form method="post">
        <input type="hidden" name="act" value="team_add_people"><input type="hidden" name="csrf" value="<?=$csrf?>">
        <input type="hidden" name="job" value="<?=esc($job['slug'])?>">
        <p class="muted" style="margin:0 0 4px">Tick anyone you want on this job and add them all at once. Their details come across with them<?= function_exists('rl1_guess') ? ', and their role is picked from their trade (change it on their card above)' : '' ?>. <a href="partners.php" style="color:var(--bronze)">Open the directory</a></p>
        <?php if (count($available) > 6){ ?>
        <input type="text" id="pplsearch" placeholder="Search by name, trade or company" autocomplete="off" data-ps-url="psearch.php?set=people&amp;job=<?=esc(urlencode($job['slug']))?>" data-ps-list="#ppllist" data-ps-none="#pplnone">
        <?php } ?>
        <div class="rcheck" id="ppllist">
        <?php
        // v1.5: professionals first, then trades, then names that only ever sat on a job
        // v1.6: grouped by category (first category on the card), then by kind for cards with none, then names from past jobs
        $pgrp = []; $plab = [];
        $catOrder = function_exists('cat_all') ? cat_all() : [];
        foreach ($catOrder as $pc){ $pgrp['c:' . $pc['id']] = []; $plab['c:' . $pc['id']] = $pc['name']; }
        foreach (['professional' => 'Professionals, no category yet', 'trade' => 'Trades, no category yet', 'supplier' => 'Suppliers, no category yet', '' => 'From past jobs, not in the directory yet'] as $pk => $pl){ $pgrp[$pk] = []; $plab[$pk] = $pl; }
        foreach ($available as $p){
          $pc = (array)($p['cats'] ?? []);
          $key = ($pc && isset($pgrp['c:' . $pc[0]])) ? 'c:' . $pc[0] : (in_array($p['kind'] ?? '', ['professional', 'trade', 'supplier'], true) ? $p['kind'] : '');
          $pgrp[$key][] = $p;
        }
        foreach ($pgrp as $pgk => $pgl){ if (!$pgl) continue;
          echo '<div class="pgrp" data-ps-group>';   // PS1: a category and its people, hidden as one when none of them match
          if (count($available) > 3) echo '<div style="margin:10px 6px 2px;font-size:11.5px;letter-spacing:.08em;text-transform:uppercase;color:var(--muted);font-weight:700">' . esc($plab[$pgk]) . '</div>';
          foreach ($pgl as $p){
          $hay = strtolower($p['name'].' '.$p['role'].' '.$p['company'].' '.implode(' ', $p['jobs'])); ?>
          <?php $unP = function_exists('partner_team_block') ? partner_team_block($p['roster_id'] ?? '', $p['email'] ?? '') : null; // v1.7 ?>
          <label class="rck" data-find="<?=esc($hay)?>" data-ps-key="<?=esc($p['key'])?>" data-ps-text="<?=esc($hay)?>"<?=$unP ? ' style="opacity:.55;cursor:not-allowed" title="' . esc(partner_unapproved_summary($unP)) . '"' : ''?>>
            <input type="checkbox" <?=$unP ? 'disabled aria-label="Unapproved"' : 'name="keys[]" value="' . esc($p['key']) . '"'?>>
            <?=role_icon($p['role'] ?? '', 'rcki')?>
            <span>
              <b style="color:var(--forest)"><?=esc($p['name'])?></b><?php
                if (($p['role'] ?? '') !== '') echo ' &middot; <span style="color:#4a3b73;font-weight:600;font-size:13px">'.esc($p['role']).'</span>';
                if (($p['company'] ?? '') !== '') echo ' <span class="muted">&middot; '.esc($p['company']).'</span>'; ?>
              <span class="rckj"><?php
                if ($unP) echo '<span style="color:#7c2d21;font-weight:600">&#9940; ' . esc(partner_team_block_text($unP)) . '</span>';
                elseif (!empty($p['jobs'])) echo 'Worked with you on: ' . esc(implode(', ', $p['jobs']));
                elseif (!empty($p['saved'])) echo 'In your directory';
              ?></span>
            </span>
          </label>
        <?php } echo '</div>'; } ?>
        </div>
        <p class="muted" id="pplnone" hidden style="margin:8px 2px">Nobody matches that. Try a different word, or use "Someone new".</p>
        <div style="margin-top:10px"><button class="small">+ Add selected to this job</button></div>
      </form>
    <?php } ?>
    </div>

    <div id="pane-new" <?= $hasKnown ? 'hidden' : '' ?>>
      <form method="post">
        <input type="hidden" name="act" value="team_add"><input type="hidden" name="csrf" value="<?=$csrf?>">
        <input type="hidden" name="job" value="<?=esc($job['slug'])?>">
        <div class="row">
          <input type="text" name="name" placeholder="Name (e.g. Caitlin Paul, PE)" style="flex:1;min-width:160px" required>
          <?php if (function_exists('rl1_options_html')){ ?><select name="role_id" class="rl1-pick" aria-label="Role" style="flex:1;min-width:160px"><?=rl1_options_html(rl1_guess(''))?></select><?php } ?>
          <input type="text" name="role" class="rl1-title" placeholder="<?= function_exists('rl1_options_html') ? 'Title on their card (optional)' : 'Role (e.g. Civil engineer)' ?>" style="flex:1;min-width:140px">
          <input type="text" name="co" placeholder="Company (optional)" style="flex:1;min-width:140px">
        </div>
        <div class="row" style="margin-top:8px">
          <input type="text" name="phone" placeholder="Phone (optional)" style="flex:1;min-width:130px" inputmode="tel">
          <input type="text" name="email" placeholder="Email (optional - they can add it themselves)" style="flex:1;min-width:200px" inputmode="email">
          <button class="small">+ Add team member</button>
        </div>
        <label class="keeprow"><input type="checkbox" name="keep" value="1" checked> Add them to the directory so I can pick them on future jobs</label>
      </form>
      <p class="muted" style="margin-top:6px">Only name and role are needed to start - people on the team page can fill in their own company, phone and email there. An email here means they get notified when documents or notes land.<?= function_exists('rl1_roles') ? ' Someone on the inspector page needs their email here: it is how they sign in.' : '' ?></p>
    </div>
  </div>
  <script>
  (function(){
    var tabs = document.querySelectorAll('.whotab');
    tabs.forEach(function(t){
      t.addEventListener('click', function(){
        if (t.disabled) return;
        tabs.forEach(function(x){ x.classList.remove('on'); });
        t.classList.add('on');
        ['known','new'].forEach(function(p){
          var el = document.getElementById('pane-' + p);
          if (el) el.hidden = (p !== t.dataset.pane);
        });
      });
    });
    // PS1: the search box is run by psearch.js (close matches, empty categories hidden, "Did you mean...?")
    // RL1: picking a role fills the title with the role's name, unless a title of their own is already typed
    document.querySelectorAll('select.rl1-pick').forEach(function(sel){
      var form = sel.form, title = form ? form.querySelector('input.rl1-title') : null;
      if (!title) return;
      var nameOf = function(){ var o = sel.options[sel.selectedIndex]; return o ? (o.getAttribute('data-name') || '') : ''; };
      var last = nameOf();
      sel.addEventListener('change', function(){ var t = title.value.trim(); if (t === '' || t === last) title.value = nameOf(); last = nameOf(); });
    });
  })();
  </script>
  <script src="psearch.js?v=ps1" defer></script>
</div>

<h2>Team notes</h2>
<div class="card">
<?php $tms = $job['teammsgs'] ?? []; if (!$tms) echo '<p class="muted">No team notes yet. Notes posted here (or from the team page) show for the whole group.</p>'; ?>
<?php foreach ($tms as $i=>$m){ $own = ($m['from'] ?? 'team') === 'owner'; ?>
  <div class="msg" style="<?=$own ? 'background:#f1eefa;border-radius:10px;padding:10px 14px;border-top:0;margin-bottom:6px' : ''?>">
    <div class="md" style="margin:0 0 3px;font-weight:600;color:<?=$own ? '#4a3b73' : 'var(--bronze)'?>"><?=$own ? 'You' : esc(($m['name'] ?? '') !== '' ? $m['name'] : 'Team')?></div>
    <div class="mt"><?=nl2br(esc($m['text']))?></div>
    <div class="md"><?=esc($m['date'] ?? '')?></div>
    <details><summary>Remove</summary>
    <form method="post" style="margin-top:4px"><input type="hidden" name="act" value="tmsg_del"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="i" value="<?=$i?>"><button class="danger small">Yes, remove this note</button></form>
    </details>
  </div>
<?php } ?>
  <form method="post" style="margin-top:12px">
    <input type="hidden" name="act" value="team_reply"><input type="hidden" name="csrf" value="<?=$csrf?>">
    <input type="hidden" name="job" value="<?=esc($job['slug'])?>">
    <label>Post a note to the team (shows on the team page; emails everyone with an email saved)</label>
    <textarea name="reply" rows="3" placeholder="e.g. Survey is finalized and in the Survey section - Caitlin and Tom, you are clear to work from it. Target for the variance package is Aug 18."></textarea>
    <div style="margin-top:8px"><button class="small">Post to the team</button></div>
  </form>
</div>
<?php } ?>

<?php if ($tab === 'sched'){ ?>
<div class="abar" id="sched" style="margin-top:4px"><span class="ico">&#128197;</span>Schedule <span class="sub">what the client sees at the top of their page</span></div>
<?php $og = render_gantt($job); if ($og !== '') echo '<div class="card" style="padding:14px">'.$og.'</div>'; ?>
<?php if ($og !== '' && function_exists('dp1_gantt_html')) echo dp1_gantt_html($job);   /* DP1: drag the bars on the Schedule tab */ ?>
<div class="card">
<?php if (empty($job['schedule'])) echo '<p class="muted">No schedule items yet.</p>'; ?>
<?php foreach ($job['schedule'] as $i=>$row){ ?>
  <div class="schedrow">
    <form method="post">
      <input type="hidden" name="act" value="sched_update"><input type="hidden" name="csrf" value="<?=$csrf?>">
      <input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="i" value="<?=$i?>">
      <div class="grid2">
        <div><label>What's happening</label><input type="text" name="title" value="<?=esc($row['title'])?>"></div>
        <div><label>Who (trade - picks the icon)</label><input type="text" name="who" value="<?=esc($row['who'] ?? '')?>" placeholder="e.g. Surveyor, Civil engineer"></div>
      </div>
      <div class="grid2">
        <div><label>Start date</label><input type="date" name="start" value="<?=esc($row['start'] ?? '')?>"></div>
        <div><label>End date</label><input type="date" name="end" value="<?=esc($row['end'] ?? '')?>"></div>
      </div>
      <div class="row" style="align-items:center;gap:14px;margin-top:8px">
        <label style="display:inline-flex;align-items:center;gap:7px;margin:0;font-size:14px;color:var(--ink)"><input type="checkbox" name="milestone" value="1" <?=!empty($row['milestone'])?'checked':''?> style="width:auto;transform:scale(1.2)"> Milestone (one date, shows as a diamond)</label>
        <span><label style="display:inline;margin:0;margin-right:6px">Status</label><select name="status" style="width:auto"><?php foreach (['done','now','next','todo'] as $s) echo '<option value="'.$s.'"'.(($row['status'] ?? '')===$s?' selected':'').'>'.status_label($s).'</option>'; ?></select></span>
      </div>
      <div class="grid2">
        <div><label>Label on the bar (optional)</label><input type="text" name="when" value="<?=esc($row['when'] ?? '')?>" placeholder="e.g. Install by Aug 25"></div>
        <div><label>Note for client (optional)</label><input type="text" name="note" value="<?=esc($row['note'] ?? '')?>"></div>
      </div>
      <div style="margin-top:8px"><button class="small">Save</button></div>
    </form>
    <div class="row" style="margin-top:5px">
      <form method="post"><input type="hidden" name="act" value="sched_move"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="i" value="<?=$i?>"><input type="hidden" name="dir" value="up"><button class="ghost small">&uarr;</button></form>
      <form method="post"><input type="hidden" name="act" value="sched_move"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="i" value="<?=$i?>"><input type="hidden" name="dir" value="down"><button class="ghost small">&darr;</button></form>
      <form method="post"><input type="hidden" name="act" value="sched_del"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="i" value="<?=$i?>"><button class="ghost small" style="color:var(--red);border-color:#dcb4ac">Remove</button></form>
    </div>
  </div>
<?php } ?>
  <details <?=empty($job['schedule'])?'open':''?>>
    <summary>+ Add a schedule item</summary>
    <form method="post" style="margin-top:8px">
      <input type="hidden" name="act" value="sched_add"><input type="hidden" name="csrf" value="<?=$csrf?>">
      <input type="hidden" name="job" value="<?=esc($job['slug'])?>">
      <div class="grid2">
        <div><label>What's happening</label><input type="text" name="title" required placeholder="e.g. Framing"></div>
        <div><label>Who (trade - picks the icon)</label><input type="text" name="who" placeholder="e.g. Surveyor, Civil engineer"></div>
      </div>
      <div class="grid2">
        <div><label>Start date</label><input type="date" name="start"></div>
        <div><label>End date</label><input type="date" name="end"></div>
      </div>
      <div class="row" style="align-items:center;gap:14px;margin-top:8px">
        <label style="display:inline-flex;align-items:center;gap:7px;margin:0;font-size:14px;color:var(--ink)"><input type="checkbox" name="milestone" value="1" style="width:auto;transform:scale(1.2)"> Milestone (one date, shows as a diamond)</label>
        <span><label style="display:inline;margin:0;margin-right:6px">Status</label><select name="status"><option value="next">Up next</option><option value="now">Happening now</option><option value="done">Done</option><option value="todo">To do</option></select></span>
      </div>
      <div class="grid2">
        <div><label>Label on the bar (optional)</label><input type="text" name="when" placeholder="e.g. Install by Aug 25"></div>
        <div><label>Note for the client (optional)</label><input type="text" name="note"></div>
      </div>
      <p class="muted" style="margin-top:6px">Add start and end dates to show this on the timeline chart. Leave dates blank and it stays in the simple list. "Done" plays the little finish flourish on the chart.</p>
      <div style="margin-top:10px"><button class="small">Add to schedule</button></div>
    </form>
  </details>
</div>

<?php } ?>

<?php if ($tab === 'files'){ ?>
<h2 style="margin-top:8px">Sections</h2>
<p class="muted" style="font-size:13.5px;margin:-4px 0 12px">The crew and client pages show sections in this exact order. Show / Hide is separate from who the section is for: Show keeps an empty folder on the client and team pages so they can upload into it. Hide keeps it off those pages even if it has files. The colored edge and tag show who sees each section: green for everyone, gold for client only, blue for the inspector, purple for the project team (they can upload into those from the team link)<?php if (user_can('see_internal')) echo ', red for internal (only you - nobody else sees it and its files are kept off the website)'; ?>. Drag a section by its title bar (or use the arrows / &#8943; menu) to reorder - move an approval section to the top so the client sees it first. Tap the small &#9662; to minimize.</p>
<div id="seclist">
<?php $canSeeInternal = user_can('see_internal');
      foreach ($job['sections'] as $sec){ $nItems = count($sec['items']); $vis = $sec['vis'] ?? 'all';
      if (sec_is_internal($sec) && !$canSeeInternal) continue;   // not on a Staff screen at all
?>
<div class="card seccard" id="sec-<?=esc($sec['id'])?>" data-sec="<?=esc($sec['id'])?>">
  <div class="sechead <?=$vis==='client'?'v-client':($vis==='permit'?'v-permit':($vis==='team'?'v-team':($vis==='owner'?'v-owner':'')))?>" draggable="true">
    <span class="hl">
      <span class="drag" title="Drag to reorder">&#8801;</span>
      <button type="button" class="mintog" title="Minimize / expand">&#9662;</button>
      <span class="sname"><?=esc($sec['name'])?></span>
      <?php $visLbl = ['all'=>'Everyone','client'=>'Client only','permit'=>'Inspector','team'=>'Client + team','owner'=>'INTERNAL - only you']; ?>
      <span class="pill<?=$vis==='owner'?' pill-owner':''?>"><?=$visLbl[$vis] ?? 'Everyone'?></span>
      <?php if (($sec['shown'] ?? 'show') === 'hide'){ ?><span class="pill">Hidden</span><?php } ?>
      <span class="seccount"><?=$nItems?> file<?=$nItems === 1 ? '' : 's'?></span>
    </span>
    <span class="hr">
      <?php $secSort = sec_sort_mode($sec); ?>
      <form method="post" class="ssort" title="Order of the files in this section"><input type="hidden" name="act" value="sec_sort"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="sec" value="<?=esc($sec['id'])?>">
        <select name="sort" onchange="this.form.submit()" draggable="false"><option value="new"<?=$secSort==='new'?' selected':''?>>Newest first</option><option value="old"<?=$secSort==='old'?' selected':''?>>Oldest first</option><option value="az"<?=$secSort==='az'?' selected':''?>>A to Z</option></select>
      </form>
      <form method="post" style="margin:0"><input type="hidden" name="act" value="sec_move"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="sec" value="<?=esc($sec['id'])?>"><input type="hidden" name="dir" value="up"><button class="arrbtn" title="Move up">&uarr;</button></form>
      <form method="post" style="margin:0"><input type="hidden" name="act" value="sec_move"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="sec" value="<?=esc($sec['id'])?>"><input type="hidden" name="dir" value="down"><button class="arrbtn" title="Move down">&darr;</button></form>
      <details class="smenu">
        <summary title="More reorder options">&#8943;</summary>
        <div class="smpop">
          <?php foreach (['top'=>'Move to top','bottom'=>'Move to bottom'] as $dv=>$dl){ ?>
          <form method="post"><input type="hidden" name="act" value="sec_move"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="sec" value="<?=esc($sec['id'])?>"><input type="hidden" name="dir" value="<?=$dv?>"><button><?=$dl?></button></form>
          <?php } ?>
        </div>
      </details>
    </span>
  </div>
  <div class="sbody">

  <?php
  // Photos first, laid out as a wall of pictures. Drawings and PDFs follow as a list.
  // These are the SAME rows as before - only the order and the wrapper change - so
  // rename, approval, signature request and delete all keep working untouched. The
  // original array index travels with each row as the key, which is what those forms post.
  // v13.1: rows come pre-ordered by the section's sort setting (newest first unless changed);
  // keys are still the original array index, which is what the forms below post.
  $secSorted = sec_sorted_items($sec['items'], sec_sort_mode($sec));
  $secOrder = []; $secPhotoN = 0;
  foreach ($secSorted as $i=>$it) if (($it['type'] ?? '') === 'img'){ $secOrder[$i] = $it; $secPhotoN++; }
  foreach ($secSorted as $i=>$it) if (($it['type'] ?? '') !== 'img')   $secOrder[$i] = $it;
  $secN = 0;
  foreach ($secOrder as $i=>$it){
    $f = sec_file_url($job['slug'], $sec, $it['file']) . (function_exists('photo_v') ? photo_v($it) : '');   // PH2: a turned photo is fetched fresh
    if ($secPhotoN && $secN === 0)          echo '<div class="pgrid">';
    if ($secPhotoN && $secN === $secPhotoN) echo '</div>';
    $secN++;
  ?>
  <div class="item<?=$secN <= $secPhotoN ? ' pitem' : ''?>">
    <?php if (($it['type'] ?? '')==='img'){ $isCov = (($job['cover']['sec'] ?? '') === $sec['id'] && ($job['cover']['file'] ?? '') === $it['file']); ?><a href="<?=esc($f)?>" target="_blank"><img src="<?=esc(!empty($it['thumb'])?sec_file_url($job['slug'],$sec,$it['thumb']):$f)?>" alt=""></a>
    <form method="post" class="cov"><input type="hidden" name="act" value="job_cover"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="sec" value="<?=esc($sec['id'])?>"><input type="hidden" name="file" value="<?=esc($it['file'])?>"><?php if ($isCov){ ?><input type="hidden" name="clear" value="1"><button type="submit" class="covb on" title="This is the job photo. Press to clear it.">&#9733; Job photo</button><?php } else { ?><button type="submit" class="covb" title="Use this picture for the job on the Jobs page">&#9734; Use as job photo</button><?php } ?></form><?php /* v1.7.5 */ ?>
    <?php } elseif (preg_match('/\.pdf$/i', (string)$it['file'])){ ?><a class="pdfthumb" href="<?=esc($f)?>" data-pdf="<?=esc($f)?>" data-name="<?=esc($it['label'] ?: $it['file'])?>" title="Preview"><span class="ph">&#128196;</span></a><?php /* v1.7.3: PDF preview */ ?>
    <?php } else { ?><span style="font-size:24px"><?=($it['type']??'')==='video'?'&#9658;':'&#128196;'?></span><?php } ?>
    <span class="fi">
      <span class="l"><?=esc($it['label'] ?: $it['file'])?></span> <a class="dlink" href="<?=esc($f)?>" download="<?=esc(dl_name($it))?>">Download</a><?php if (($it['type'] ?? '') === 'img' && function_exists('photo_item_can_turn') && photo_item_can_turn($it) === ''){ /* PH2: Rotate */ ?><form method="post" class="rotf"><input type="hidden" name="act" value="item_rotate"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="sec" value="<?=esc($sec['id'])?>"><input type="hidden" name="i" value="<?=$i?>"><input type="hidden" name="file" value="<?=esc($it['file'])?>"><button type="submit" class="rotb" title="Turn this photo a quarter turn to the right" aria-label="Rotate <?=esc($it['label'] ?: $it['file'])?> a quarter turn to the right">&#8635; Rotate</button></form><?php } ?><br>
      <span class="muted"><?=esc(trim(($it['rev'] ?? '').' '.($it['date'] ?? '').(!empty($it['ts']) ? ', '.date('g:i a', (int)$it['ts']) : '')))?> &middot; <?=esc(human_size($it['size'] ?? 0))?><?php if (!empty($it['by'])) echo ' &middot; uploaded by <b style="color:#4a3b73">'.esc($it['by']).'</b>'; ?></span>
      <?php if (!empty($it['approval'])){ $a = $it['approval']; ?>
      <br><span style="color:#2c6437;font-weight:600;font-size:13px">&#10003; Approved by <?=esc($a['name'])?> &middot; <?=esc($a['date'])?><?php if (!empty($a['sig'])) echo ' &middot; <a href="'.esc(sec_file_url($job['slug'],$sec,$a['sig'])).'" target="_blank" style="color:#2c6437">signature</a>'; ?></span>
      <?php } elseif (!empty($it['sig_req'])){ ?>
      <br><span style="color:var(--bronze);font-weight:600;font-size:13px">&#9997;&#65039; Awaiting client approval</span>
      <?php if (!empty($it['sig_note'])){ ?><br><span class="muted" style="font-size:12.5px">Your note: &ldquo;<?=esc($it['sig_note'])?>&rdquo;</span><?php } ?>
      <?php } ?>
      <details><summary>Edit / remove<?=empty($it['approval']) ? ' / approval' : ''?></summary>
        <?php if (empty($it['approval'])){ ?>
        <form method="post" style="margin-top:6px"><input type="hidden" name="act" value="item_sigreq"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="sec" value="<?=esc($sec['id'])?>"><input type="hidden" name="i" value="<?=$i?>">
          <?php if (empty($it['sig_req'])){ ?>
          <?php if (function_exists('mc1_sigreq_picker_html')) echo mc1_sigreq_picker_html($job);   /* MC1: who signs */ ?><input type="text" name="note" maxlength="600" placeholder='Note shown to the client (e.g. "Hi Jon, here are the patio plans. Please approve.")' style="width:100%;margin-bottom:6px">
          <button class="ghost small">Request client approval / signature</button>
          <?php } else { ?>
          <button class="ghost small">Cancel approval request</button>
          <?php } ?>
        </form>
        <?php } ?>
        <?php if (!empty($it['approval'])){ ?>
        <form method="post" style="margin-top:6px"><input type="hidden" name="act" value="item_sigclear"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="sec" value="<?=esc($sec['id'])?>"><input type="hidden" name="i" value="<?=$i?>"><input type="hidden" name="sure" value="yes"><button class="danger small">Clear this approval</button></form>
        <?php } ?>
        <form method="post" class="row" style="margin-top:6px">
          <input type="hidden" name="act" value="item_update"><input type="hidden" name="csrf" value="<?=$csrf?>">
          <input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="sec" value="<?=esc($sec['id'])?>"><input type="hidden" name="i" value="<?=$i?>">
          <input type="text" name="label" value="<?=esc($it['label'] ?? '')?>" placeholder="Label" style="flex:2;min-width:130px">
          <input type="text" name="rev" value="<?=esc($it['rev'] ?? '')?>" placeholder="Rev (e.g. Rev B)" style="flex:1;min-width:90px">
          <button class="small">Save</button>
        </form>
        <?php if (function_exists('cx_item_form')) cx_item_form($job, $sec, $i, $it, $csrf);   /* CX1: what the file is, for contracts */ ?>
        <form method="post" style="margin-top:6px"><input type="hidden" name="act" value="item_del"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="sec" value="<?=esc($sec['id'])?>"><input type="hidden" name="i" value="<?=$i?>"><button class="danger small"<?=cap_attr('delete_file')?>>Delete this file</button></form><?=cap_note('delete_file')?>
      </details>
    </span>
  </div>
  <?php }
  // a section that is nothing but photos still needs the grid closed
  if ($secPhotoN && $secN === $secPhotoN) echo '</div>';
  ?>

  <form method="post" enctype="multipart/form-data" class="upform">
    <input type="hidden" name="act" value="upload"><input type="hidden" name="csrf" value="<?=$csrf?>">
    <input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="sec" value="<?=esc($sec['id'])?>">
    <div class="dropzone">
      <input type="file" name="files[]" multiple accept=".pdf,.dwg,.dxf,.zip,.heic,image/*,video/mp4,video/quicktime">
      <div class="dzt"><b>+ Add files</b> &middot; drop them here or tap to choose <span class="dzs">&middot; up to <?=PORTAL_MAX_UPLOAD_MB?> MB each</span></div>
      <div class="dzn"></div>
    </div>
    <div class="grid2" style="margin-top:8px">
      <div><label>Label (optional, applies to this upload)</label><input type="text" name="label" placeholder="e.g. Framing Plan"></div>
      <div><label>Revision (optional)</label><input type="text" name="rev" placeholder="e.g. Rev A"></div>
    </div>
    <div style="margin-top:8px"><button class="small">Upload to "<?=esc($sec['name'])?>"</button></div>
  </form>
  <?php if ($vis === 'owner'){ ?>
  <p class="ownernote">Internal only. Nobody but you can see this section, and its files are stored
  off the website so they cannot be opened from a link. Joanna cannot see it either.</p>
  <?php } ?>

  <form method="post" class="row" style="margin-top:10px">
    <input type="hidden" name="act" value="sec_vis"><input type="hidden" name="csrf" value="<?=$csrf?>">
    <input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="sec" value="<?=esc($sec['id'])?>">
    <label style="margin:0">Who sees this section:</label>
    <select name="vis" style="width:auto">
      <option value="all" <?=$vis==='all'?'selected':''?>>Everyone with the link</option>
      <option value="client" <?=$vis==='client'?'selected':''?>>Client only (private link)</option>
      <option value="permit" <?=$vis==='permit'?'selected':''?>>Inspector / permitting (own link + sign)</option>
      <option value="team" <?=$vis==='team'?'selected':''?>>Client + team (the client sees it too; the team can upload here)</option>
      <option value="owner" <?=$vis==='owner'?'selected':''?>>Internal only (just me)</option>
    </select>
    <button class="ghost small">Save</button>
  </form>
  <form method="post" class="row" style="margin-top:8px">
    <input type="hidden" name="act" value="sec_shown"><input type="hidden" name="csrf" value="<?=$csrf?>">
    <input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="sec" value="<?=esc($sec['id'])?>">
    <label style="margin:0">Show / Hide:</label>
    <select name="shown" style="width:auto">
      <option value="show" <?=(($sec['shown'] ?? 'show')!=='hide')?'selected':''?>>Show (visible even with no files)</option>
      <option value="hide" <?=(($sec['shown'] ?? 'show')==='hide')?'selected':''?>>Hide (hidden even if it has files)</option>
    </select>
    <button class="ghost small">Save</button>
  </form>
  <details><summary>Rename or delete this section</summary>
    <form method="post" class="row" style="margin-top:6px">
      <input type="hidden" name="act" value="sec_rename"><input type="hidden" name="csrf" value="<?=$csrf?>">
      <input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="sec" value="<?=esc($sec['id'])?>">
      <input type="text" name="name" value="<?=esc($sec['name'])?>" style="flex:1;min-width:150px"><button class="small">Rename</button>
    </form>
    <?php if (empty($sec['std'])){ /* CX1: a standard folder cannot be deleted */ ?>
    <form method="post" style="margin-top:6px"><input type="hidden" name="act" value="sec_del"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="sec" value="<?=esc($sec['id'])?>"><input type="hidden" name="sure" value="yes"><button class="danger small"<?=cap_attr('delete_file')?>>Delete section + its files</button></form><?=cap_note('delete_file')?>
    <?php } else { /* CX1 */ ?><p class="muted" style="margin:8px 0 0;font-size:14px">A standard folder on every job. It can be renamed or hidden, not deleted.</p><?php } /* CX1 */ ?>
  </details>
  </div><!-- /sbody -->
</div>
<?php } ?>
</div><!-- /seclist -->

<div class="card">
  <form method="post" class="row">
    <input type="hidden" name="act" value="sec_add"><input type="hidden" name="csrf" value="<?=$csrf?>">
    <input type="hidden" name="job" value="<?=esc($job['slug'])?>">
    <input type="text" name="name" list="secsugg" required placeholder='New section name (e.g. "Landscape Plan")' style="flex:1;min-width:180px" autocomplete="off">
    <button>+ Add section</button>
  </form>
<?php
  // v1.7.2: suggest what usually comes next. First the sections from this brand's job templates that
  // this job does not have yet (in template order), then names used on other jobs, most common first.
  $have = []; foreach (($job['sections'] ?? []) as $s0) $have[mb_strtolower(trim((string)($s0['name'] ?? '')))] = 1;
  $sugg = [];
  $tkeys = !empty($job['roof']) ? ['roof'] : [];
  $tkeys = array_merge($tkeys, ($job['brand'] ?? '') === 'pools' ? ['pool', 'quoting', 'design'] : ['home', 'deck', 'quoting', 'design']);
  foreach ($tkeys as $tk){ foreach ((PORTAL_TEMPLATES[$tk]['secs'] ?? []) as $ts){ $k = mb_strtolower($ts[0]); if (isset($have[$k]) || isset($sugg[$k])) continue; $sugg[$k] = ['name' => $ts[0], 'vis' => $ts[1], 'why' => 'template']; if (count($sugg) >= 8) break 2; } }
  $pop = [];
  foreach (jobs_index() as $os){ if ($os === $job['slug']) continue; $oj = load_job($os); if (!$oj) continue; foreach (($oj['sections'] ?? []) as $s1){ $nm = trim((string)($s1['name'] ?? '')); $k = mb_strtolower($nm); if ($nm === '' || isset($have[$k]) || isset($sugg[$k])) continue; $pop[$k] = ['name' => $nm, 'vis' => $s1['vis'] ?? 'all', 'n' => ($pop[$k]['n'] ?? 0) + 1]; } }
  uasort($pop, function($a, $b){ return $b['n'] <=> $a['n']; });
  foreach (array_slice($pop, 0, 4, true) as $k => $p){ if ($p['n'] >= 2) $sugg[$k] = ['name' => $p['name'], 'vis' => $p['vis'], 'why' => 'used on ' . $p['n'] . ' jobs']; }
  $visLabel = ['client' => 'client only', 'team' => 'project team', 'permit' => 'inspector', 'owner' => 'internal'];
  if ($sugg){
    echo '<datalist id="secsugg">'; foreach ($sugg as $p) echo '<option value="' . esc($p['name']) . '">'; echo '</datalist>';
    echo '<div class="sugg"><span class="muted">Suggested next:</span>';
    $first = true;
    foreach ($sugg as $p){
      $vl = $visLabel[$p['vis']] ?? '';
      echo '<form method="post" style="margin:0;display:inline"><input type="hidden" name="act" value="sec_add"><input type="hidden" name="csrf" value="' . esc($csrf) . '"><input type="hidden" name="job" value="' . esc($job['slug']) . '"><input type="hidden" name="name" value="' . esc($p['name']) . '"><input type="hidden" name="vis" value="' . esc($p['vis']) . '">'
         . '<button type="submit" class="sg' . ($first ? ' best' : '') . '" title="' . esc(($p['why'] === 'template' ? 'From the ' . ($job['brand'] === 'pools' ? 'pool' : 'home') . ' job template' : ucfirst($p['why'])) . ($vl !== '' ? ' - ' . $vl : '')) . '">+ ' . esc($p['name']) . ($vl !== '' ? '<i>' . esc($vl) . '</i>' : '') . '</button></form>';
      $first = false;
    }
    echo '</div>';
  }
?>
</div>
<?php } ?>

<?php if ($tab === 'site' && function_exists('mc1_site_page_html')) echo mc1_site_page_html($job);   /* MC1: the crew site page */ ?>
<?php if ($tab === 'setup'){ ?>
<div class="abar gray" style="margin-top:4px"><span class="ico">&#9881;&#65039;</span>Job details</div>
<div class="card">
  <form method="post">
    <input type="hidden" name="act" value="job_update"><input type="hidden" name="csrf" value="<?=$csrf?>">
    <input type="hidden" name="job" value="<?=esc($job['slug'])?>">
    <div class="grid2">
      <div><label>Job name</label><input type="text" name="name" value="<?=esc($job['name'])?>"></div>
      <div><label>Brand</label><select name="brand"><?php foreach (PORTAL_BRANDS as $k=>$bb) echo '<option value="'.$k.'"'.(($job['brand']??'homes')===$k?' selected':'').'>'.esc($bb['name']).'</option>'; ?></select></div>
    </div>
    <div style="background:#fdf9f2;border:1px solid #ecdcbf;border-left:4px solid var(--bronze);border-radius:12px;padding:14px 16px;margin:14px 0">
      <div class="ct" style="font-size:17px;display:flex;align-items:center;gap:9px"><span style="width:28px;height:28px;border-radius:50%;border:1.5px solid rgba(176,136,80,.4);background:#fff;display:inline-flex;align-items:center;justify-content:center;color:var(--bronze)"><svg viewBox="0 0 24 24" style="width:15px;height:15px;stroke:currentColor;stroke-width:1.6;fill:none;stroke-linecap:round;stroke-linejoin:round"><path d="M3 11l9-7 9 7"/><path d="M5 10v10h14V10"/><path d="M10 20v-6h4v6"/></svg></span>Client / owner</div>
      <p class="muted" style="margin:2px 0 8px">Their details for this job. Shows on the private client page, and lets you (and the team) reach them with one tap.</p>
      <?php $tc1Form = function_exists('tc1_details_html') ? tc1_details_html($job) : ''; if ($tc1Form !== '') echo $tc1Form; else { /* TC1: Client 1 and Client 2 side by side */ ?><div class="grid2">
        <div><label>Name (e.g. "Jordan Sample")</label>
        <input type="text" name="client" value="<?=esc($job['client'] ?? '')?>"></div>
        <div><label>Email (they get an email when you reply, request approval, or record a payment)</label>
        <input type="text" name="client_email" value="<?=esc($job['client_email'] ?? '')?>" placeholder="e.g. name@example.com" inputmode="email"></div>
      </div>
      <div class="grid2">
        <div><label>Phone</label>
        <input type="text" name="client_phone" value="<?=esc($job['client_phone'] ?? '')?>" placeholder="e.g. (615) 555-0100" inputmode="tel"></div>
        <div><label>Address</label>
        <input type="text" name="client_address" value="<?=esc($job['client_address'] ?? '')?>" placeholder="e.g. 100 Sample Rd, Nashville, TN 37000"></div>
      </div>
<?php } /* TC1 */ ?>    </div>
<?php if (function_exists('cb1_details_html')) echo cb1_details_html($job); /* CB1: For the project team */ ?>
<?php if (function_exists('mc1_site_link_html')) echo mc1_site_link_html($job); /* MC1: the crew site card has its own page */ ?>
    <label>Stage (which list this job shows under on your dashboard)</label>
    <select name="stage" style="max-width:340px">
      <option value="active" <?=($job['stage'] ?? '') !== 'quote' ? 'selected' : ''?>>In progress - job is underway</option>
      <option value="quote" <?=($job['stage'] ?? '') === 'quote' ? 'selected' : ''?>>Quoting - sending quotes, not building yet</option>
    </select>
    <div style="margin-top:10px"><button class="small">Save details</button></div>
  </form>
  <div style="border-top:1px solid var(--line);margin-top:14px;padding-top:10px">
<?php if (empty($job['archived'])){ /* ARC1: Archive locks the job */ ?>
    <details><summary style="font-weight:600;cursor:pointer;min-height:44px;display:flex;align-items:center">Archive this job</summary>
      <p style="margin:6px 0">Archiving locks the job. The client, team, inspector, crew page and subs can no longer open it, and its links and calendar stop working. It moves to Past clients. Only an owner login can open it or bring it back; office staff and Sales no longer see it. Nothing is deleted.</p>
      <form method="post" style="margin:0"><input type="hidden" name="act" value="job_archive"><input type="hidden" name="to" value="1"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>">
        <button class="small" style="min-height:44px">Yes, archive and lock "<?=esc($job['name'])?>"</button>
      </form>
    </details>
<?php } else { ?>
    <p style="margin:0 0 8px"><b>This job is archived and locked.</b> Only an owner login can open it. Bring it back to open it again for everyone on it.</p>
    <form method="post" style="margin:0"><input type="hidden" name="act" value="job_archive"><input type="hidden" name="to" value="0"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>">
      <button class="small" style="min-height:44px">Bring this job back</button>
    </form>
<?php } ?>
  </div>
  <details><summary>Delete this whole job site</summary>
    <p class="muted" style="margin:6px 0">This permanently removes the page and every uploaded file for this job.</p>
    <form method="post"><input type="hidden" name="act" value="job_delete"><input type="hidden" name="csrf" value="<?=$csrf?>"><input type="hidden" name="job" value="<?=esc($job['slug'])?>"><input type="hidden" name="sure" value="yes"><button class="danger small"<?=cap_attr('delete_job')?>>Yes, delete "<?=esc($job['name'])?>"</button></form><?=cap_note('delete_job')?>
  </details>
</div>
<?php } ?>

<script src="qrcode.min.js"></script>
<script>
if (document.getElementById('qrbox')) new QRCode(document.getElementById('qrbox'), {text: <?=json_encode($publicUrl)?>, width: 140, height: 140, colorDark: '#1b2a22', correctLevel: QRCode.CorrectLevel.H});
// dropzones: show picked files, highlight on drag, block empty submits
document.querySelectorAll('.upform').forEach(function(f){
  var dz = f.querySelector('.dropzone'), inp = dz.querySelector('input[type=file]'), n = dz.querySelector('.dzn');
  inp.addEventListener('change', function(){
    n.textContent = inp.files.length ? (inp.files.length + ' file' + (inp.files.length>1?'s':'') + ' ready: ' + Array.from(inp.files).map(function(x){return x.name}).join(', ')) : '';
  });
  ['dragenter','dragover'].forEach(function(ev){ dz.addEventListener(ev, function(){ dz.classList.add('hover'); }); });
  ['dragleave','drop'].forEach(function(ev){ dz.addEventListener(ev, function(){ dz.classList.remove('hover'); }); });
  f.addEventListener('submit', function(e){
    if (!inp.files.length){ e.preventDefault(); n.textContent = 'Pick your files first: tap the dashed box above.'; dz.classList.add('hover'); }
  });
});
// v1.7.3: PDF previews. First page as a thumbnail in the row (lazy, only when scrolled into view);
// click it for a page-by-page preview without leaving the portal. Uses the pdf.js already in this folder.
(function(){
  var thumbs = document.querySelectorAll('.pdfthumb[data-pdf]');
  if (!thumbs.length) return;
  var ready = null;
  function lib(){
    if (ready) return ready;
    ready = new Promise(function(res, rej){
      if (window.pdfjsLib) return res(window.pdfjsLib);
      var s = document.createElement('script'); s.src = 'pdf.min.js';
      s.onload = function(){ if (window.pdfjsLib){ pdfjsLib.GlobalWorkerOptions.workerSrc = 'pdf.worker.min.js'; res(window.pdfjsLib); } else rej(); };
      s.onerror = rej; document.head.appendChild(s);
    });
    return ready;
  }
  var docs = {};
  function doc(url){ if (!docs[url]) docs[url] = lib().then(function(p){ return p.getDocument({url: url, rangeChunkSize: 262144}).promise; }); return docs[url]; }
  function draw(page, width){
    var base = page.getViewport({scale: 1}), dpr = Math.min(window.devicePixelRatio || 1, 2);
    var v = page.getViewport({scale: width / base.width});
    var c = document.createElement('canvas'); c.width = Math.round(v.width * dpr); c.height = Math.round(v.height * dpr); c.style.width = Math.round(v.width) + 'px';
    var ctx = c.getContext('2d'); ctx.scale(dpr, dpr);
    return page.render({canvasContext: ctx, viewport: v}).promise.then(function(){ return c; });
  }
  function thumb(el){
    if (el.dataset.done) return; el.dataset.done = '1';
    doc(el.getAttribute('data-pdf')).then(function(pdf){ return pdf.getPage(1); }).then(function(page){ return draw(page, 64); })
      .then(function(c){ el.innerHTML = ''; el.appendChild(c); }).catch(function(){});
  }
  if ('IntersectionObserver' in window){
    var io = new IntersectionObserver(function(es){ es.forEach(function(e){ if (e.isIntersecting){ thumb(e.target); io.unobserve(e.target); } }); }, {rootMargin: '300px'});
    thumbs.forEach(function(t){ io.observe(t); });
  } else { thumbs.forEach(thumb); }
  // the overlay
  var ov = document.createElement('div'); ov.className = 'pdfov';
  ov.innerHTML = '<div class="bar"><b></b><span class="pg"></span><a class="dl" href="#" target="_blank">Open / download</a><button type="button" class="x">Close &#10005;</button></div><div class="pages"></div>';
  document.body.appendChild(ov);
  var pagesEl = ov.querySelector('.pages'), title = ov.querySelector('b'), pg = ov.querySelector('.pg'), dl = ov.querySelector('.dl');
  function close(){ ov.classList.remove('on'); pagesEl.innerHTML = ''; document.body.style.overflow = ''; }
  ov.querySelector('.x').addEventListener('click', close);
  ov.addEventListener('click', function(e){ if (e.target === ov || e.target === pagesEl) close(); });
  document.addEventListener('keydown', function(e){ if (e.key === 'Escape' && ov.classList.contains('on')) close(); });
  function open(url, name){
    title.textContent = name; dl.href = url; pg.textContent = 'loading...'; pagesEl.innerHTML = '';
    ov.classList.add('on'); document.body.style.overflow = 'hidden';
    var width = Math.min(960, pagesEl.clientWidth - 32);
    doc(url).then(function(pdf){
      var n = pdf.numPages, shown = 0;
      pg.textContent = n + (n === 1 ? ' page' : ' pages');
      function batch(){
        var end = Math.min(n, shown + 4), chain = Promise.resolve();
        for (var i = shown + 1; i <= end; i++) (function(i){ chain = chain.then(function(){ return pdf.getPage(i).then(function(p){ return draw(p, width); }).then(function(c){ c.title = 'Page ' + i; var more = pagesEl.querySelector('.more'); if (more) pagesEl.insertBefore(c, more); else pagesEl.appendChild(c); }); }); })(i);
        chain.then(function(){
          shown = end; var more = pagesEl.querySelector('.more'); if (more) more.remove();
          if (shown < n){ var b = document.createElement('button'); b.type = 'button'; b.className = 'more'; b.textContent = 'Show pages ' + (shown + 1) + ' to ' + Math.min(n, shown + 4) + ' of ' + n; b.addEventListener('click', function(){ b.disabled = true; b.textContent = 'Loading...'; batch(); }); pagesEl.appendChild(b); }
        });
      }
      batch();
    }).catch(function(){ pagesEl.innerHTML = '<div class="note">This PDF could not be previewed here. Use Open / download.</div>'; });
  }
  thumbs.forEach(function(t){ t.addEventListener('click', function(e){ e.preventDefault(); open(t.getAttribute('data-pdf'), t.getAttribute('data-name') || 'PDF'); }); });
})();
// auto-hide the confirmation banner
var fl = document.querySelector('.flash');
if (fl) setTimeout(function(){ fl.style.transition = 'opacity .4s'; fl.style.opacity = '0'; setTimeout(function(){ fl.remove(); }, 450); }, 4500);
// minimize/expand sections (remembered on this device per job)
(function(){
  var key = 'wpmin-<?=esc($job['slug'])?>', min = [];
  try { min = JSON.parse(localStorage.getItem(key) || '[]'); } catch(e){}
  document.querySelectorAll('.seccard').forEach(function(c){
    var id = c.getAttribute('data-sec');
    if (min.indexOf(id) > -1) c.classList.add('mincol');
    c.querySelector('.mintog').addEventListener('click', function(){
      c.classList.toggle('mincol');
      var i = min.indexOf(id);
      if (c.classList.contains('mincol') && i === -1) min.push(id);
      if (!c.classList.contains('mincol') && i > -1) min.splice(i, 1);
      try { localStorage.setItem(key, JSON.stringify(min)); } catch(e){}
    });
  });
  // only one reorder menu open at a time; close when tapping anywhere else
  document.addEventListener('click', function(e){
    document.querySelectorAll('.smenu[open]').forEach(function(m){ if (!m.contains(e.target)) m.removeAttribute('open'); });
  });
  // drag a section header to reorder (desktop); saves automatically
  var list = document.getElementById('seclist');
  if (list){
    var dragged = null;
    list.querySelectorAll('.sechead').forEach(function(h){
      h.addEventListener('dragstart', function(e){ dragged = h.closest('.seccard'); dragged.classList.add('dragging'); e.dataTransfer.effectAllowed = 'move'; });
      h.addEventListener('dragend', function(){ if (dragged) dragged.classList.remove('dragging'); dragged = null; });
    });
    list.addEventListener('dragover', function(e){
      if (!dragged) return; e.preventDefault();
      var cards = Array.from(list.querySelectorAll('.seccard:not(.dragging)'));
      var after = null;
      cards.forEach(function(c){ var r = c.getBoundingClientRect(); if (e.clientY < r.top + r.height/2 && after === null) after = c; });
      if (after) list.insertBefore(dragged, after); else list.appendChild(dragged);
    });
    list.addEventListener('drop', function(e){ e.preventDefault(); saveOrder(); });
    list.addEventListener('dragend', function(){ saveOrder(); }, true);
    var lastOrder = '';
    function saveOrder(){
      var order = Array.from(list.querySelectorAll('.seccard')).map(function(c){ return c.getAttribute('data-sec'); }).join(',');
      if (order === lastOrder) return; lastOrder = order;
      var fd = new FormData();
      fd.append('act', 'sec_order'); fd.append('csrf', '<?=$csrf?>');
      fd.append('job', '<?=esc($job['slug'])?>'); fd.append('order', order);
      fetch('admin.php', {method: 'POST', body: fd}).then(function(r){ return r.json(); }).then(function(j){
        var d = document.createElement('div'); d.className = 'flash';
        d.textContent = j.ok ? 'Section order saved. The crew and client pages follow this order.' : 'Could not save the order - refresh and try again.';
        if (!j.ok) d.style.background = '#7c2d21';
        document.body.appendChild(d);
        setTimeout(function(){ d.style.transition = 'opacity .4s'; d.style.opacity = '0'; setTimeout(function(){ d.remove(); }, 450); }, 3200);
      });
    }
  }
})();
</script>
</main></div><script>/* PORTAL_UPLOAD_SPINNER */
(function(){if(window.PORTAL_UPLOAD_SPINNER)return;window.PORTAL_UPLOAD_SPINNER=1;var css="#pus-ov{position:fixed;inset:0;z-index:99999;display:none;align-items:center;justify-content:center;flex-direction:column;gap:16px;background:rgba(20,32,26,.72)}#pus-ov.on{display:flex}#pus-w{width:64px;height:64px;border-radius:50%;border:6px solid rgba(201,162,75,.25);border-top-color:#c9a24b;animation:pus-spin 900ms linear infinite}#pus-t{color:#f4efe6;font:600 15px/1.35 system-ui,Segoe UI,Roboto,sans-serif;letter-spacing:.3px}@keyframes pus-spin{to{transform:rotate(360deg)}}";var s=document.createElement("style");s.textContent=css;document.head.appendChild(s);function build(){if(document.getElementById("pus-ov"))return;var ov=document.createElement("div");ov.id="pus-ov";var w=document.createElement("div");w.id="pus-w";var t=document.createElement("div");t.id="pus-t";t.textContent="Uploading, one moment...";ov.appendChild(w);ov.appendChild(t);document.body.appendChild(ov);}if(document.body)build();else document.addEventListener("DOMContentLoaded",build);function hasFile(f){try{var i=f.querySelectorAll("input[type=file]");for(var k=0;k<i.length;k++){if(i[k].files&&i[k].files.length)return true;}}catch(e){}return false;}function isUp(f){return (f.getAttribute&&/multipart/i.test(f.getAttribute("enctype")||""))||(f.querySelector&&f.querySelector("input[type=file]"));}document.addEventListener("submit",function(e){var f=e.target;if(!f||f.tagName!=="FORM")return;if(isUp(f)&&hasFile(f)){build();var ov=document.getElementById("pus-ov");if(ov)ov.classList.add("on");}},true);window.addEventListener("pageshow",function(){var ov=document.getElementById("pus-ov");if(ov)ov.classList.remove("on");});})();</script>
</body></html>
