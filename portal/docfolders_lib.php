<?php
// docfolders_lib.php (pack v2.6) - two jobs, both about documents landing in the right folder.
//
// 1. MOVING. Every document on a job is stored in one flat folder on disk, and the section it
//    appears under is only a pointer in job.json. So moving a document between sections is a
//    pointer change: nothing is copied, nothing is re-uploaded, nothing can be lost. The one
//    exception is an "Internal only (just me)" section, whose files live outside the web root
//    entirely. Crossing that line really does move the file on disk, and lib.php's own
//    sec_move_one() does it, so a file is never left at a public address after being made
//    internal, and never left unreachable after being made shared.
//
// 2. FOLDER ASSIGNMENT. A team member can be tied to the folders that are theirs. They then see
//    an upload box only on those folders, and the server refuses anything aimed anywhere else.
//    Assign nobody and every job behaves exactly as it did before this pack.
//
// Loaded from lib.php, so admin.php, job.php and docmove.php all have these.

if (!function_exists('docf_sec_index')) {

  // ---------- folders ----------

  /** Array position of a section by its id, or null. */
  function docf_sec_index(array $job, $secId)
  {
    $secId = (string)$secId;
    if ($secId === '') return null;
    foreach (($job['sections'] ?? []) as $k => $s) {
      if ((string)($s['id'] ?? '') === $secId) return $k;
    }
    return null;
  }

  /** Where a section's files sit. Falls back to the public folder on an old lib.php. */
  function docf_files_dir(array $job, array $sec)
  {
    $slug = (string)($job['slug'] ?? '');
    if (function_exists('sec_files_dir')) return sec_files_dir($slug, $sec);
    return DATA_DIR . '/' . $slug . '/files';
  }

  /** True when a section is the owner-only kind whose files live outside the web root. */
  function docf_is_internal(array $sec)
  {
    if (function_exists('sec_is_internal')) return (bool)sec_is_internal($sec);
    return (($sec['vis'] ?? 'all') === 'owner');
  }

  // ---------- team folder assignment ----------

  /**
   * The folders this member may upload into.
   * An empty list means "not assigned yet", which behaves exactly as the portal always has.
   */
  function docf_member_folders(array $job, $memberId)
  {
    $memberId = (string)$memberId;
    if ($memberId === '') return [];
    foreach (($job['team'] ?? []) as $tm) {
      if ((string)($tm['id'] ?? '') === $memberId) {
        $f = $tm['folders'] ?? [];
        if (!is_array($f)) return [];
        $out = [];
        foreach ($f as $x) {
          $x = (string)$x;
          if ($x !== '' && docf_sec_index($job, $x) !== null) $out[] = $x;
        }
        return array_values(array_unique($out));
      }
    }
    return [];
  }

  /** Can this team member put a document in this folder? Unassigned means yes, as before. */
  function docf_team_can_upload(array $job, $memberId, $secId)
  {
    $allow = docf_member_folders($job, $memberId);
    if (!$allow) return true;
    return in_array((string)$secId, $allow, true);
  }

  /** Their folders in plain words, for a message on the team page. '' when they are not tied down. */
  function docf_my_folder_names(array $job, $memberId)
  {
    $allow = docf_member_folders($job, $memberId);
    if (!$allow) return '';
    $names = [];
    foreach (($job['sections'] ?? []) as $s) {
      if (in_array((string)($s['id'] ?? ''), $allow, true)) $names[] = (string)($s['name'] ?? '');
    }
    if (!$names) return '';
    if (count($names) === 1) return $names[0];
    $last = array_pop($names);
    return implode(', ', $names) . ' or ' . $last;
  }

  /** Save one member's folder list. Returns the member's name, or '' if there is no such member. */
  function docf_set_member_folders(array &$job, $memberId, array $secIds)
  {
    $memberId = (string)$memberId;
    $clean = [];
    foreach ($secIds as $x) {
      $x = (string)$x;
      if ($x !== '' && docf_sec_index($job, $x) !== null && !in_array($x, $clean, true)) $clean[] = $x;
    }
    foreach (($job['team'] ?? []) as $k => $tm) {
      if ((string)($tm['id'] ?? '') === $memberId) {
        if ($clean) $job['team'][$k]['folders'] = $clean;
        else unset($job['team'][$k]['folders']);
        return (string)($tm['name'] ?? 'that person');
      }
    }
    return '';
  }

  // ---------- moving documents ----------

  /**
   * Move one file on disk between a section's folder and another's, picking a free name if one
   * is already taken. Returns the name it ended up with, or false if the move failed.
   * A pointer with no file behind it is left alone and reported as unchanged.
   */
  function docf_relocate($fromDir, $toDir, $name)
  {
    $name = basename((string)$name);
    if ($name === '') return '';
    $src = $fromDir . '/' . $name;
    if (!is_file($src)) return $name;            // nothing on disk to move
    if (!is_dir($toDir) && !@mkdir($toDir, 0755, true)) return false;
    $base = pathinfo($name, PATHINFO_FILENAME);
    $ext  = pathinfo($name, PATHINFO_EXTENSION);
    $try = $name;
    $n = 1;
    while (is_file($toDir . '/' . $try) && $n < 200) {
      $n++;
      $try = $base . '-' . $n . ($ext !== '' ? '.' . $ext : '');
    }
    if (is_file($toDir . '/' . $try)) return false;
    if (function_exists('sec_move_one')) {
      if (!sec_move_one($src, $toDir . '/' . $try)) return false;
    } else {
      if (!@rename($src, $toDir . '/' . $try)) {
        if (!@copy($src, $toDir . '/' . $try)) return false;
        @unlink($src);
      }
    }
    return $try;
  }

  /**
   * Move documents from one section into another.
   *   $idxs  array positions inside the FROM section, as the owner screen posts them
   *   $at    where to drop them in the destination, or null for the end
   * Returns [howManyMoved, errorMessage, movedLabels].
   * Nothing is written to job.json here; the caller saves.
   */
  function docf_move_items(array &$job, $fromSec, array $idxs, $toSec, $at = null)
  {
    $fi = docf_sec_index($job, $fromSec);
    $ti = docf_sec_index($job, $toSec);
    if ($fi === null) return [0, 'That folder is not there any more. Refresh the page and try again.', []];
    if ($ti === null) return [0, 'The folder you picked is not there any more. Refresh the page and try again.', []];
    if ($fi === $ti && $at === null) return [0, 'Those documents are already in that folder.', []];

    $fromDir = docf_files_dir($job, $job['sections'][$fi]);
    $toDir   = docf_files_dir($job, $job['sections'][$ti]);
    $crossing = ($fromDir !== $toDir);

    $want = [];
    foreach ($idxs as $x) {
      $x = (int)$x;
      if ($x >= 0 && !in_array($x, $want, true)) $want[] = $x;
    }
    if (!$want) return [0, 'Nothing was picked to move.', []];
    rsort($want, SORT_NUMERIC);                   // take from the end so earlier positions stay put

    $taken = [];
    $stuck = [];
    foreach ($want as $i) {
      if (!isset($job['sections'][$fi]['items'][$i])) continue;
      $it = $job['sections'][$fi]['items'][$i];
      $label = (string)(($it['label'] ?? '') !== '' ? $it['label'] : ($it['file'] ?? 'document'));
      if ($crossing) {
        $newName = docf_relocate($fromDir, $toDir, (string)($it['file'] ?? ''));
        if ($newName === false) { $stuck[] = $label; continue; }
        if ((string)$newName !== '') $it['file'] = $newName;
        if (!empty($it['thumb'])) {
          $t = docf_relocate($fromDir, $toDir, (string)$it['thumb']);
          if ($t === false) unset($it['thumb']); else $it['thumb'] = $t;
        }
        if (!empty($it['approval']['sig'])) {
          $s = docf_relocate($fromDir, $toDir, (string)$it['approval']['sig']);
          if ($s === false) unset($it['approval']['sig']); else $it['approval']['sig'] = $s;
        }
        if (!empty($it['unsigned_file'])) {
          $u = docf_relocate($fromDir, $toDir, (string)$it['unsigned_file']);
          if ($u === false) unset($it['unsigned_file']); else $it['unsigned_file'] = $u;
        }
      }
      $taken[] = $it;
      array_splice($job['sections'][$fi]['items'], $i, 1);
    }

    if (!$taken) {
      $msg = $stuck
        ? 'Could not move ' . implode(', ', $stuck) . '. The file would not move on the server, so nothing was changed.'
        : 'Those documents were not found. Refresh the page and try again.';
      return [0, $msg, []];
    }

    $taken = array_reverse($taken);                // back into the order they were shown in
    $dest = $job['sections'][$ti]['items'] ?? [];
    if (!is_array($dest)) $dest = [];
    $pos = ($at === null) ? count($dest) : max(0, min((int)$at, count($dest)));
    array_splice($dest, $pos, 0, $taken);
    $job['sections'][$ti]['items'] = array_values($dest);
    $job['sections'][$fi]['items'] = array_values($job['sections'][$fi]['items']);

    $labels = [];
    foreach ($taken as $it) $labels[] = (string)(($it['label'] ?? '') !== '' ? $it['label'] : ($it['file'] ?? 'document'));
    $err = $stuck ? ('Left behind: ' . implode(', ', $stuck) . '. Those files would not move on the server.') : '';
    return [count($taken), $err, $labels];
  }
}
