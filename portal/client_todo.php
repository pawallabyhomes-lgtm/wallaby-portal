<?php
// client_todo.php (pack v4.1, 2026-10-05) - the client ticks off one of their own to-dos on their project page.
// POST j (job), k (the client's private key), id (the to-do), act done|undone. The form sits in "Your to-do list".
// Only a to-do on that job, shown to the client and waiting on the client can be ticked, and only with the job's own
// client key from the same site. The office gets one short email so the owner sees it straight away; the job's
// activity log records it under the client's name. Nothing else can be changed from here.
require_once __DIR__ . '/lib.php';
$back = function($slug = '', $k = ''){
  $url = ($slug !== '' && $k !== '') ? (defined('PORTAL_BASE_URL') ? PORTAL_BASE_URL : '') . '/' . rawurlencode($slug) . '?k=' . rawurlencode($k) . '#todos' : '/';
  header('Location: ' . $url, true, 303); exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST'){ http_response_code(405); header('Allow: POST'); exit('Not allowed.'); }
$slug = (string)($_POST['j'] ?? ''); $k = (string)($_POST['k'] ?? ''); $id = (string)($_POST['id'] ?? '');
$act = (string)($_POST['act'] ?? 'done') === 'undone' ? 'undone' : 'done';
// the form must come from a page on this same site
$host = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
$from = (string)($_SERVER['HTTP_ORIGIN'] ?? '') !== '' ? (string)$_SERVER['HTTP_ORIGIN'] : (string)($_SERVER['HTTP_REFERER'] ?? '');
$fromHost = strtolower((string)parse_url($from, PHP_URL_HOST));
if ($host === '' || $fromHost === '' || $fromHost !== $host){ http_response_code(403); exit('Not allowed.'); }
if (!valid_slug($slug) || $k === '' || !preg_match('/^t_[a-f0-9]{10}$/', $id)){ http_response_code(400); exit('Not allowed.'); }
$job = load_job($slug);
if (!$job || (string)($job['clientkey'] ?? '') === '' || !hash_equals((string)$job['clientkey'], $k)){ http_response_code(403); exit('Not allowed.'); }
if (!portal_job_flag($job, 'c')){ http_response_code(403); exit('Open your project page and sign in first.'); }   // FD1: the key alone is never a sign-in
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // FD1: the to-do and the office email never hold the session open
if (!function_exists('todo_get') || !function_exists('todo_set_done') || (function_exists('todos_enabled') && !todos_enabled())) $back($slug, $k);
$t = todo_get($id);
if (!$t || $t['job'] !== $slug || empty($t['client_vis']) || $t['wait'] !== 'client') $back($slug, $k);
if ((bool)$t['done'] === ($act === 'done')) $back($slug, $k);   // already that way: a double tap or a back button
$name = trim((string)($job['client'] ?? '')); if ($name === '') $name = 'The client';
$GLOBALS['WT_ACTOR'] = ['id' => 'client', 'name' => $name, 'first' => trim(explode(' ', $name)[0]), 'role' => 'client'];
[$done] = todo_set_done($id, $act === 'done') + [null];
if ($done && $act === 'done' && function_exists('portal_notify')){
  @portal_notify('Ticked off by the client: ' . $t['title'],
    $name . " ticked this off on their project page:\n\n  " . $t['title'] . "\n\nJob: " . (string)($job['name'] ?? $slug) . "\nWhen: " . date('M j, Y g:i A')
    . "\n\nIt has come off the job's Do next list. If it is not really done, open the job and put it back on the To-dos page.");
}
$back($slug, $k);
