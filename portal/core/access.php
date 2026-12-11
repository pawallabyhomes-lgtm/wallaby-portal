<?php
if (PHP_SAPI !== 'cli' && str_ends_with((string)($_SERVER['SCRIPT_NAME'] ?? ''), '/core/access.php')){ http_response_code(404); exit('Not found.'); }   // a library, never a page
// core/access.php - THE CORE, part 1 (10 Dec 2026): one rulebook for who sees what on a job.
//
// Winston picked the modular core (8 Dec). Today "who sees what" is decided in many places (the job page, four file
// doors, sign-in, the team lists), and they had drifted apart. This file is the one place the rule lives. Part 1 only
// adds it, with tests that compare every door with it; nothing calls it yet. Parts 2 to 4 move the file doors, the job
// pages and sign-in onto it, one at a time, so a change to "who sees what" is then made here and nowhere else.
//
// Words used here:
//   audience  who is looking: 'client', 'team', 'inspector', 'office' (owner, staff, sales on their own job).
//             The crew page shows no documents at all, so the crew is never an audience for a file.
//   folder    one of a job's sections. vis: all (Everyone), client, team (Client + team), permit (Inspector),
//             owner (Internal, only the office). shown: 'hide' when the folder is switched off.
// Pure functions only: no session, no files written, no output. The caller says who is looking.
//
// Part 3 (CORE2, 10 Dec 2026): the job pages use it too. The folders each page shows (job.php), where a client or a
// team member may upload, the client's previews (shell_inc.php), the client's home and next steps (cph, nx), the
// new-document texts (ct1), the Messages document links (msgs_lib) and a sub's plans (trades_sub.php) all ask here.
// Winston's pick (10 Dec): a document he sends the client with a message always opens for them, previews too, from
// any folder but Internal, even if it is moved or its folder is switched off later. The door and the Messages list
// now both say so.
//
// Part 4 (CORE3, 11 Dec 2026): sign-in uses it too. acc_job_people() is the one list of everyone on a job and the page
// each opens. The sign-in links (signin_lib.php si_people), the door (users_lib.php job_user_allowed) and the crew app
// (crew_lib.php wk_on_job) all read it, so whoever is sent a link can open that page, and nobody else can.
//
// ARC1 (10 Dec 2026, Winston's picks): an archived job is locked. Archived means Past clients and Lost too (they have
// always been archived). Nobody outside the office opens anything on it: not the client, the team, the inspector, the
// crew page, a sub's bid or trade link, or a calendar feed. In the office only an owner login (and the break-glass
// passcode) opens it or brings it back; staff and Sales do not see it at all. Bringing it back opens it again for
// everyone it was open to before: nothing else about the job changes while it is archived.

if (!defined('PORTAL_CORE_ACCESS')){
  define('PORTAL_CORE_ACCESS', true);
  define('ACC_AUDIENCES', ['client', 'team', 'inspector', 'office']);

  /** Who may see this folder, and so open its files. The one rule. */
  function acc_folder_audiences($sec){
    if (!is_array($sec)) return [];
    $vis = is_string($sec['vis'] ?? null) ? $sec['vis'] : 'all';
    if ($vis === 'owner') return ['office'];                                  // Internal: the office only, never on a shared page
    if ((($sec['shown'] ?? 'show') === 'hide')) return ['office'];            // switched off: nobody outside the office
    switch ($vis){
      case 'permit': return ['inspector', 'office'];                           // Inspector: the inspector page only
      case 'client': return ['client', 'office'];                              // Client only
      case 'team':   return ['client', 'team', 'office'];                      // Client + team
      default:       return ['client', 'team', 'office'];                      // Everyone: every page that shows documents,
    }                                                                          // except the inspector page (Inspector folders only)
  }
  function acc_can_see_folder($sec, $aud){ return is_string($aud) && in_array($aud, acc_folder_audiences($sec), true); }

  /** The audiences a job's session flags stand for (the job page sets them after its sign-in wall). */
  function acc_audiences_from_flags($flags){
    $out = [];
    if (!is_array($flags)) return $out;
    foreach (['c' => 'client', 't' => 'team', 'p' => 'inspector', 'o' => 'office'] as $k => $a) if (!empty($flags[$k])) $out[] = $a;
    return $out;
  }

  /** Every [folder, item] whose list names this file (its own file, its preview, or a signature picture). */
  function acc_file_hits($job, $file){
    $file = basename((string)$file); $out = [];
    if ($file === '' || !is_array($job)) return $out;
    foreach ((array)($job['sections'] ?? []) as $sec){
      if (!is_array($sec)) continue;
      foreach ((array)($sec['items'] ?? []) as $it){
        if (!is_array($it)) continue;
        $hit = ($it['file'] ?? '') === $file || ($it['thumb'] ?? '') === $file || (($it['approval']['sig'] ?? '') === $file);
        foreach ((array)($it['approvals'] ?? []) as $ap) if (is_array($ap) && ($ap['sig'] ?? '') === $file) $hit = true;
        if ($hit) $out[] = [$sec, $it];
      }
    }
    return $out;
  }
  /** The first shared (not Internal) folder that lists this file, else the first folder at all. null when none does. */
  function acc_file_folder($job, $file){
    $hits = acc_file_hits($job, $file);
    foreach ($hits as [$sec]) if (($sec['vis'] ?? 'all') !== 'owner') return $sec;
    return $hits ? $hits[0][0] : null;
  }

  /**
   * Did Winston send this document to the client with one of his messages? Then it opens for them (Winston's pick,
   * 10 Dec 2026: "always opens"), wherever it sits later, except an Internal folder (acc_can_open_file sees to that).
   * Before Part 3 only a document sent from a folder that was NOT on their page counted (MS2 "shared").
   */
  function acc_sent_to_client($job, $file){
    $file = basename((string)$file);
    if ($file === '' || !is_array($job)) return false;
    foreach ((array)($job['messages'] ?? []) as $m){
      if (!is_array($m) || ($m['from'] ?? 'client') !== 'owner' || !is_array($m['doc'] ?? null)) continue;
      if (basename((string)($m['doc']['file'] ?? '')) === $file) return true;
    }
    return false;
  }
  /** Is this item an agreement released to the client to read and sign (contracts)? Its file opens for the client. */
  function acc_is_agreement($it){ return is_array($it) && !empty($it['contract']) && !empty($it['sig_req']); }

  /**
   * May someone looking as these audiences open this file? The one rule for every file door.
   * - The folder decides (acc_folder_audiences). A file listed in two folders opens if either allows it.
   * - What Winston gives the client opens for the client, wherever it sits (never from an Internal folder):
   *   a document attached to one of his messages, and an agreement released to them to sign (its PDF and signatures).
   *   (The documents a released agreement names as exhibits open through the contract door, cx_file.php, the same way.)
   * - A file no folder lists opens for nobody here (the office's own doors handle office-only files).
   * - ARC1: nothing on an archived job opens for anyone outside the office.
   */
  function acc_can_open_file($job, $file, $auds){
    $auds = array_values(array_filter((array)$auds, 'is_string'));
    if (acc_job_archived($job) && !in_array('office', $auds, true)) return false;   // ARC1: an archived job is locked (the doors give 'office' only to a login that may open it)
    $client = in_array('client', $auds, true);
    $shared = false;
    foreach (acc_file_hits($job, $file) as [$sec, $it]){
      foreach ($auds as $a) if (acc_can_see_folder($sec, $a)) return true;
      if (($sec['vis'] ?? 'all') === 'owner') continue;                         // Internal: nothing below opens it
      $shared = true;
      if ($client && acc_is_agreement($it)) return true;
    }
    return $client && $shared && acc_sent_to_client($job, $file);
  }

  /** ARC1: is this job archived, and so locked? (Past clients and Lost are archived too.) */
  function acc_job_archived($job){ return is_array($job) && !empty($job['archived']); }
  /** ARC1: may this login open an archived job, or bring it back? Only an owner login, or the break-glass passcode. */
  function acc_archive_ok($u){ return is_array($u) && (!empty($u['passcode']) || (($u['role'] ?? '') === 'owner' && ($u['active'] ?? true) !== false)); }
  /** ARC1: is this job closed to this login? Open jobs are closed to nobody here (the other rules decide). */
  function acc_job_closed_to($job, $u){ return acc_job_archived($job) && !acc_archive_ok($u); }

  /**
   * Part 3: does this job page show this folder? $page: 'client', 'team', 'inspector' or 'crew' (the page with no key:
   * folder notes only, never files). $office: an office login is looking, who also sees switched-off folders (marked),
   * so he can check a page before switching a folder on. Internal is never on a shared page, for anybody.
   */
  function acc_page_shows_folder($sec, $page, $office = false){
    if (!is_array($sec)) return false;
    $vis = is_string($sec['vis'] ?? null) ? $sec['vis'] : 'all';
    if ($vis === 'owner') return false;
    if ((($sec['shown'] ?? 'show') === 'hide') && !$office) return false;
    $on = $sec; $on['shown'] = 'show';
    if ($page === 'crew') return !in_array($vis, ['permit', 'client', 'team'], true);   // Everyone folders' notes
    return in_array($page, ['client', 'team', 'inspector'], true) && acc_can_see_folder($on, $page);
  }
  /** Part 3: may a client or team member upload into this folder from their page? Only one they can see. */
  function acc_can_upload_to($sec, $aud){ return in_array($aud, ['client', 'team'], true) && acc_can_see_folder($sec, $aud); }

  /** The folders an audience sees on its job page, in page order. */
  function acc_visible_folders($job, $aud){
    $out = [];
    foreach ((array)($job['sections'] ?? []) as $sec) if (is_array($sec) && acc_can_see_folder($sec, $aud)) $out[] = $sec;
    return $out;
  }

  /* ------------------------------------------------------------------ Part 4: people and the page they open */

  /** The page a Team tab card opens: 'team', 'inspector', or 'none' (its role is missing: the card says Role missing). No role: the team page, as before RL1. */
  function acc_card_page($tm){
    if (!is_array($tm)) return 'none';
    return function_exists('rl1_page') ? (string)rl1_page($tm) : 'team';
  }

  /**
   * Everyone on a job and the page each one opens, in this order: Client 1, the other clients (TC1 Client 2, or MC1's
   * clients), the Team tab cards in their order, the old permitting address, then the crew list.
   * Row: kind ('client', 'team', 'inspector', 'crew', or 'none' for a card whose role is missing: it opens nothing),
   * role (the same as kind), name, email (lower case; rows without a usable email are left out), member (a card id,
   * a client id such as c2, or '').
   */
  function acc_job_people($job){
    if (!is_array($job)) return [];
    $norm = function($e){ return strtolower(trim((string)$e)); };
    $usable = function($e){ return $e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) !== false; };
    $out = [];
    $ce = $norm($job['client_email'] ?? '');
    if ($usable($ce)) $out[] = ['kind' => 'client', 'role' => 'client', 'name' => trim((string)($job['client'] ?? '')) ?: 'Client', 'email' => $ce, 'member' => ''];
    if (function_exists('tc1_si_people')) $out = array_values(tc1_si_people($job, $out));   // TC1 Client 2, or MC1's clients, right after Client 1
    foreach ((array)($job['team'] ?? []) as $tm){
      if (!is_array($tm)) continue;
      $e = $norm($tm['email'] ?? '');
      if (!$usable($e)) continue;
      $pg = acc_card_page($tm);
      $k = $pg === 'inspector' ? 'inspector' : ($pg === 'team' ? 'team' : 'none');
      $out[] = ['kind' => $k, 'role' => $k, 'name' => trim((string)($tm['name'] ?? '')) ?: ($k === 'inspector' ? 'Inspector' : 'Team member'), 'email' => $e, 'member' => (string)($tm['id'] ?? '')];
    }
    $pe = $norm($job['permit_email'] ?? '');
    if ($usable($pe)) $out[] = ['kind' => 'inspector', 'role' => 'inspector', 'name' => 'Inspector / permitting', 'email' => $pe, 'member' => ''];
    foreach ((array)($job['crew'] ?? []) as $cm){
      $e = $norm(is_array($cm) ? ($cm['email'] ?? '') : $cm);
      if (!$usable($e)) continue;
      $out[] = ['kind' => 'crew', 'role' => 'crew', 'name' => trim((string)(is_array($cm) ? ($cm['name'] ?? '') : '')) ?: 'Crew', 'email' => $e, 'member' => ''];
    }
    return $out;
  }

  /**
   * Is the person with this email on this job for this page? kind: 'client', 'team', 'inspector', or 'crew' (the page
   * with no key, which the team and the crew list open). Office logins are decided by the caller, not here.
   */
  function acc_person_on_job($job, $email, $kind){
    $email = strtolower(trim((string)$email));
    if ($email === '') return false;
    $want = $kind === 'crew' ? ['team', 'crew'] : (in_array($kind, ['client', 'team', 'inspector'], true) ? [$kind] : []);
    foreach (acc_job_people($job) as $p) if ($p['email'] === $email && in_array($p['kind'], $want, true)) return true;
    return false;
  }
}
