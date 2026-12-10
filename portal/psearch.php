<?php
// psearch.php - change PS1 (Winston, 10 Dec 2026): the close-match search behind the partner pickers on a job's Team
// tab and on Bid requests. The same matcher as the Trade partners page (psearch_lib.php), so every partner search
// behaves the same way. Read only: it gives back keys and names, never changes anything.
//
//   GET psearch.php?set=people&job=<slug>&q=<words>   the job's Team tab ("Someone from the directory")
//   GET psearch.php?set=partners&q=<words>            the directory pickers on Bid requests
// Answer: {"ok":true, "asked":<q>, "exact":[keys], "close":[keys], "suggest":[{"key","label"}]}
// The page keeps only the keys it shows, in this order.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/psearch_lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$say = function($code, $a){ http_response_code($code); echo json_encode($a, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); exit; };

if (!is_admin()) $say(401, ['ok' => false, 'error' => 'Please sign in again.']);
if (!empty($_SESSION['wp_mustpw'])) $say(403, ['ok' => false, 'error' => 'Please set your password first.']);
session_write_close();   // read only: let the page's other requests go on while this one searches

$q = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 120));
$set = (string)($_GET['set'] ?? '');
$docs = [];

if ($set === 'people'){
  $job = load_job((string)($_GET['job'] ?? ''));
  if (!$job || (function_exists('user_can_open_job') && !user_can_open_job($job))) $say(404, ['ok' => false, 'error' => 'Job not found.']);
  // the same list the Team tab shows: everyone who has been on a team here, minus whoever is on this job already
  foreach (people_directory() as $p) if (!team_has_person($job, $p)) $docs[] = ps_person_doc($p);
} elseif ($set === 'partners'){
  if (!user_can('partners') && !user_can('bid_send')) $say(403, ['ok' => false, 'error' => 'Trade partners are for the office.']);
  foreach (partners_visible() as $P) $docs[] = ps_partner_doc($P);
} else {
  $say(400, ['ok' => false, 'error' => 'Unknown list.']);
}

$r = ps_search($docs, $q, 10);
$say(200, ['ok' => true, 'asked' => $q, 'exact' => $r['exact'], 'close' => $r['close'], 'suggest' => $r['suggest']]);
