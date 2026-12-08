<?php
// docsort_lib.php (pack N1, 2026-10-07) - the order of the files inside a folder ("Sort files" on the Documents screen).
//
// Winston, 6 Oct: "When I come to sort it by time, it doesn't work." The setting was saved, but v13.1 sorted by the
// file's PLACE in the folder's list, not by its date: "Newest first" only turned the list upside down. A file moved in
// from another folder (drag or "Move to") goes to the end of the list, so an old file showed as the newest.
//
// Now "Newest first" and "Oldest first" go by the file's own date: the exact time it was uploaded ('ts', saved on
// every upload from N1 on), or else the day it carries ('date', "Oct 6, 2026"); files from the same day keep the order
// they were added in. "A to Z" is unchanged. Photos still show as a grid above the documents on the owner's screen;
// each group is in date order.
//
// Loaded by todos_lib.php, which lib.php loads on every page, so these are defined before admin.php and job.php reach
// their own v13.1 copies (which only define themselves when these are missing). Delete this file and v13.1 is back.
if (defined('DOCSORT_LIB')) return;
define('DOCSORT_LIB', true);

if (!function_exists('sec_sort_mode')){
  function sec_sort_mode($sec){
    $m = $sec['sort'] ?? 'new';
    return in_array($m, ['new', 'old', 'az'], true) ? $m : 'new';
  }
}

// when a file arrived: its upload time, else the start of the day on its date, else 0 (unknown: counts as oldest)
function sec_item_time($it){
  if (!is_array($it)) return 0;
  $ts = (int)($it['ts'] ?? 0);
  if ($ts > 0) return $ts;
  $d = trim((string)($it['date'] ?? ''));
  if ($d === '') return 0;
  $t = strtotime($d);
  return $t ? (int)$t : 0;
}

if (!function_exists('sec_sorted_items')){
  // Returns the same rows with their ORIGINAL keys, so every edit/delete/approval form that posts the array index
  // keeps working (exactly as v13.1 did).
  function sec_sorted_items($items, $mode){
    $items = is_array($items) ? $items : [];
    if ($mode === 'az'){
      uasort($items, fn($a, $b) => strnatcasecmp((($a['label'] ?? '') ?: ($a['file'] ?? '')), (($b['label'] ?? '') ?: ($b['file'] ?? ''))));
      return $items;
    }
    $pos = 0; $rank = [];
    foreach ($items as $k => $it) $rank[$k] = [sec_item_time($it), $pos++];
    uksort($items, function($a, $b) use ($rank, $mode){
      $x = $rank[$a]; $y = $rank[$b];
      $c = ($x[0] <=> $y[0]) ?: ($x[1] <=> $y[1]);   // oldest first; same time: the order they were added in
      return $mode === 'old' ? $c : -$c;
    });
    return $items;
  }
}

// the client and team pages group a document's versions together; this orders the groups by their current version
function sec_sort_doc_groups(array $groups, $mode){
  if ($mode === 'az') return $groups;
  $pos = 0; $rank = [];
  foreach ($groups as $k => $g) $rank[$k] = [sec_item_time($g['current'] ?? []), $pos++];
  uksort($groups, function($a, $b) use ($rank, $mode){
    $x = $rank[$a]; $y = $rank[$b];
    $c = ($x[0] <=> $y[0]) ?: ($x[1] <=> $y[1]);
    return $mode === 'old' ? $c : -$c;
  });
  return array_values($groups);
}
