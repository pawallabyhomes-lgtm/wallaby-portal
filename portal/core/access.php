<?php
if (PHP_SAPI !== 'cli' && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === basename(__FILE__)){ http_response_code(404); exit('Not found.'); }   // a library, never a page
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

  /** The folder whose list names this file (its own file, its preview, or a signature picture). null when none does. */
  function acc_file_folder($job, $file){
    $file = basename((string)$file);
    if ($file === '' || !is_array($job)) return null;
    foreach ((array)($job['sections'] ?? []) as $sec){
      if (!is_array($sec)) continue;
      foreach ((array)($sec['items'] ?? []) as $it){
        if (!is_array($it)) continue;
        if (($it['file'] ?? '') === $file || ($it['thumb'] ?? '') === $file || (($it['approval']['sig'] ?? '') === $file)) return $sec;
        foreach ((array)($it['approvals'] ?? []) as $ap) if (is_array($ap) && ($ap['sig'] ?? '') === $file) return $sec;
      }
    }
    return null;
  }

  /** Was this document sent to the client in one of Winston's messages? (MS2: it then opens for the client.) */
  function acc_sent_to_client($job, $file){
    return function_exists('wmsg_sent_to_client') && wmsg_sent_to_client((array)$job, (string)$file);
  }

  /**
   * May someone looking as these audiences open this file? The one rule for every file door.
   * - The folder decides (acc_folder_audiences).
   * - A document Winston sent to the client in a message opens for the client, unless it is Internal.
   * - A file no folder lists opens for nobody here (the office's own doors handle office-only files).
   */
  function acc_can_open_file($job, $file, $auds){
    $auds = array_values(array_filter((array)$auds, 'is_string'));
    $sec = acc_file_folder($job, $file);
    if (!$sec) return false;
    foreach ($auds as $a) if (acc_can_see_folder($sec, $a)) return true;
    if (in_array('client', $auds, true) && (($sec['vis'] ?? 'all') !== 'owner') && acc_sent_to_client($job, $file)) return true;
    return false;
  }

  /** The folders an audience sees on its job page, in page order. */
  function acc_visible_folders($job, $aud){
    $out = [];
    foreach ((array)($job['sections'] ?? []) as $sec) if (is_array($sec) && acc_can_see_folder($sec, $aud)) $out[] = $sec;
    return $out;
  }
}
