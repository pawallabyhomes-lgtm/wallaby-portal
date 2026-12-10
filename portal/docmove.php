<?php
// docmove.php (pack v2.6) - the owner's document sorting endpoint. JSON in, JSON out.
//
// Why this is its own file: admin.php is 160 KB with 49 actions in it, and the safest way to add
// document moving was not to touch that file at all. Everything here is owner-gated the same way
// admin.php is (is_admin + the same session CSRF token), and every write goes through save_job().
//
//   GET  ?a=list&j=<slug>            the job's folders, its documents and its team, as JSON
//   POST  a=move     j, csrf, from, to, i[], at    move documents between folders
//   POST  a=folders  j, csrf, member, sec[]        set which folders one team member may upload into
//   POST  a=vis      j, csrf, sec, vis             set who can see one folder            (v2.9)
//   POST  a=order    j, csrf, sec[]                the folders in a new order              (FO1)
//
// Nothing in here can be reached by a client, a team member or an inspector: they never hold an
// owner session, and the job link alone is not enough.

require_once __DIR__ . '/lib.php';
portal_session();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$fail = function ($code, $msg) {
  http_response_code($code);
  echo json_encode(['ok' => false, 'error' => $msg]);
  exit;
};

if (!function_exists('is_admin') || !is_admin()) $fail(403, 'Sign in as the owner first.');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$slug = (string)($method === 'POST' ? ($_POST['j'] ?? '') : ($_GET['j'] ?? ''));
$job = $slug !== '' ? load_job($slug) : null;
if (!$job) $fail(404, 'That job was not found.');
// FO1 review S1: the same rule as admin.php (Sales see their own jobs only)
if (function_exists('user_can_open_job') && !user_can_open_job($job)) $fail(403, 'This job is not yours to open.');

// ---------------------------------------------------------------- read

if ($method !== 'POST') {
  $secs = [];
  $canInt = !function_exists('user_can') || user_can('see_internal');
  foreach (($job['sections'] ?? []) as $s) {
    $internal = docf_is_internal($s);
    if ($internal && !$canInt) continue;
    $items = []; $newest = 0;
    foreach (($s['items'] ?? []) as $i => $it) {
      if (function_exists('sec_item_time')) $newest = max($newest, (int)sec_item_time($it));   // FO1: "Newest" sorts the folders by this
      $items[] = [
        'i'     => $i,
        'label' => (string)(($it['label'] ?? '') !== '' ? $it['label'] : ($it['file'] ?? 'Document')),
        'date'  => (string)($it['date'] ?? ''),
        'by'    => (string)($it['by'] ?? ''),
        'type'  => (string)($it['type'] ?? ''),
        'signed' => !empty($it['approval']),
      ];
    }
    $secs[] = [
      'id'       => (string)($s['id'] ?? ''),
      'name'     => (string)($s['name'] ?? ''),
      'vis'      => (string)($s['vis'] ?? 'all'),
      'internal' => $internal,
      'hidden'   => (($s['shown'] ?? 'show') === 'hide'),   // v2.9: a folder switched off shows nobody anything
      'n'        => count($items),
      'newest'   => $newest,
      'items'    => $items,
    ];
  }
  $team = [];
  foreach (($job['team'] ?? []) as $tm) {
    if (function_exists('rl1_is_inspector') && rl1_is_inspector($tm)) continue;   // RL1: people on the inspector page see the Inspector folders, not the team's
    $team[] = [
      'id'      => (string)($tm['id'] ?? ''),
      'name'    => (string)($tm['name'] ?? ''),
      'role'    => (string)($tm['role'] ?? ''),
      'company' => (string)($tm['company'] ?? ''),
      'folders' => docf_member_folders($job, (string)($tm['id'] ?? '')),
    ];
  }
  echo json_encode(['ok' => true, 'slug' => (string)$job['slug'], 'job' => (string)($job['name'] ?? ''),
    'client' => (string)($job['client'] ?? ''),                     // v2.9: named on the By person tab
    'sections' => $secs, 'team' => $team]);
  exit;
}

// ---------------------------------------------------------------- write

csrf_check();
$a = (string)($_POST['a'] ?? '');

// FO1 (Winston, 9 Dec 2026): he puts the folders in his own order. The job's folder order is the one order every
// page follows (the client's, the crew's, the team's). A folder this person cannot see (Internal-only, for staff
// without that right) is not on their screen, so it is not in the posted list: it keeps its place.
if ($a === 'order') {
  $ids = $_POST['sec'] ?? [];
  if (!is_array($ids)) $ids = array_filter(explode(',', (string)$ids), 'strlen');
  $ids = array_values(array_unique(array_map('strval', array_filter($ids, 'is_scalar'))));
  $canInt = !function_exists('user_can') || user_can('see_internal');
  $err = '';
  $saved = job_update($slug, function (&$j) use ($ids, $canInt, &$err) {
    $secs = array_values((array)($j['sections'] ?? []));
    // FO1 review B1: a folder with no id, or one that shares an id (an old "Subcontracts" folder can have none), would
    // fold into another and vanish. Give each such folder an id of its own first, save that alone, and ask for a
    // fresh look: the order on screen did not know those ids.
    $seen = []; $fixed = 0;
    foreach ($secs as $i => $s) {
      $id = (string)($s['id'] ?? '');
      if ($id === '' || isset($seen[$id])) {
        do { $id = 'f' . bin2hex(random_bytes(4)); } while (isset($seen[$id]));
        $secs[$i]['id'] = $id; $fixed++;
      }
      $seen[$id] = 1;
    }
    if ($fixed) { $j['sections'] = $secs; $err = 'ids'; return true; }
    $pinned = []; $map = [];
    foreach ($secs as $i => $s) {
      if (!$canInt && docf_is_internal($s)) $pinned[$i] = $s;
      else $map[(string)($s['id'] ?? '')] = $s;
    }
    if (count($ids) !== count($map) || array_diff(array_keys($map), $ids)) { $err = 'The folders changed while you were arranging them. Refresh the page and try again.'; return false; }
    $new = [];
    foreach ($ids as $id) $new[] = $map[$id];
    foreach ($pinned as $i => $s) array_splice($new, $i, 0, [$s]);
    if (count($new) !== count($secs)) { $err = 'The folders changed while you were arranging them. Refresh the page and try again.'; return false; }   // never lose a folder
    if (array_column($new, 'id') === array_column($secs, 'id')) { $err = 'same'; return false; }
    $j['sections'] = $new;
    log_activity($j, 'note', 'You put the folders in a new order');
    return true;
  });
  if ($err === 'same') { echo json_encode(['ok' => true, 'say' => 'The folders were already in that order.']); exit; }
  if ($err === 'ids') $fail(409, $saved ? 'Some folders needed an ID, and the portal gave them one. Nothing else changed. Refresh the page and arrange again.' : 'The new order could not be saved. Nothing was changed.');
  if ($err !== '') $fail(409, $err);
  if (!$saved) $fail(500, 'The new order could not be saved. Nothing was changed.');
  echo json_encode(['ok' => true, 'say' => 'Folder order saved. The client\'s page follows it too.']);
  exit;
}

if ($a === 'move') {
  $from = (string)($_POST['from'] ?? '');
  $to   = (string)($_POST['to'] ?? '');
  $raw  = $_POST['i'] ?? [];
  if (!is_array($raw)) $raw = array_filter(explode(',', (string)$raw), 'strlen');
  $at = (($_POST['at'] ?? '') === '') ? null : (int)$_POST['at'];

  $fi = docf_sec_index($job, $from);
  $ti = docf_sec_index($job, $to);
  if ($fi === null || $ti === null) $fail(400, 'That folder is not there any more. Refresh the page and try again.');

  // An internal folder is owner-only for a reason. Staff who cannot see internal sections
  // cannot move documents into or out of one either.
  if (function_exists('user_can') && !user_can('see_internal')) {
    if (docf_is_internal($job['sections'][$fi]) || docf_is_internal($job['sections'][$ti])) {
      $fail(403, 'That folder is internal only. Ask Winston to move this one.');
    }
  }

  [$n, $err, $labels] = docf_move_items($job, $from, $raw, $to, $at);
  if (!$n) $fail(400, $err ?: 'Nothing was moved.');

  $fromName = (string)($job['sections'][docf_sec_index($job, $from)]['name'] ?? 'a folder');
  $toName   = (string)($job['sections'][docf_sec_index($job, $to)]['name'] ?? 'a folder');
  if ($from !== $to) {
    log_activity($job, 'move',
      'You moved ' . $n . ' document' . ($n === 1 ? '' : 's') . ' from ' . $fromName . ' to ' . $toName);
  }
  save_job($job);

  echo json_encode(['ok' => true, 'moved' => $n, 'from' => $fromName, 'to' => $toName,
    'labels' => $labels, 'warn' => $err,
    'say' => $from === $to
      ? 'Order saved in ' . $toName . '.'
      : ($n === 1 ? '"' . ($labels[0] ?? 'Document') . '" is now in ' . $toName . '.'
                  : $n . ' documents are now in ' . $toName . '.')]);
  exit;
}

if ($a === 'folders') {
  if (function_exists('user_can') && !user_can('see_internal')) {
    // Same bar as the rest of the owner-only settings. Staff can sort documents, not re-permission people.
    $fail(403, 'Only the owner can change who uploads where.');
  }
  $member = (string)($_POST['member'] ?? '');
  $secs = $_POST['sec'] ?? [];
  if (!is_array($secs)) $secs = array_filter(explode(',', (string)$secs), 'strlen');
  $name = docf_set_member_folders($job, $member, $secs);
  if ($name === '') $fail(404, 'That person is not on this job any more.');

  $allow = docf_member_folders($job, $member);
  $names = [];
  foreach (($job['sections'] ?? []) as $s) if (in_array((string)($s['id'] ?? ''), $allow, true)) $names[] = (string)$s['name'];
  log_activity($job, 'note', $allow
    ? 'You set ' . $name . ' to upload into ' . implode(' and ', $names)
    : 'You let ' . $name . ' upload into any open folder again');
  save_job($job);

  echo json_encode(['ok' => true, 'member' => $member, 'folders' => $allow,
    'say' => $allow
      ? $name . ' can now only upload into ' . implode(' and ', $names) . '.'
      : $name . ' can upload into any open folder again.']);
  exit;
}

// v2.9: who can see one folder. The four shared audiences only.
//
// "Internal only (just me)" is deliberately NOT settable here. An internal folder keeps its files
// outside the website's public folder entirely, so switching it on or off has to move every file on
// disk first and refuse the whole change if any one of them will not move. lib.php's own
// sec_relocate_files() does that, and the Folder settings form on the Documents screen calls it.
// Leaving that one case where it already works means nothing on this screen can leave a private
// file sitting at a public web address.
if ($a === 'vis') {
  if (function_exists('user_can') && !user_can('see_internal')) {
    $fail(403, 'Only the owner can change who sees a folder.');
  }
  $sec  = (string)($_POST['sec'] ?? '');
  $want = (string)($_POST['vis'] ?? '');
  $si   = docf_sec_index($job, $sec);
  if ($si === null) $fail(404, 'That folder is not there any more. Refresh the page and try again.');
  if (!in_array($want, ['all', 'client', 'team', 'permit'], true)) $fail(400, 'That is not one of the four audiences.');
  if (docf_is_internal($job['sections'][$si])) {
    $fail(400, 'That folder is internal, so its files are stored outside the website. Change that one under Folder settings on the Documents screen.');
  }

  $words = [
    'all'    => 'everyone with a link to this job',
    'team'   => 'the client and the project team',
    'client' => 'the client only',
    'permit' => 'the inspector only',
  ];
  $name = (string)($job['sections'][$si]['name'] ?? 'that folder');
  $was  = (string)($job['sections'][$si]['vis'] ?? 'all');
  if ($was === $want) {
    echo json_encode(['ok' => true, 'sec' => $sec, 'vis' => $want, 'say' => '']);
    exit;
  }

  $job['sections'][$si]['vis'] = $want;
  log_activity($job, 'note', 'You changed ' . $name . ' so ' . $words[$want] . ' can see it');
  save_job($job);

  // Who is now cut off from a folder they are meant to be filling? The screen shows this, but the
  // answer is worked out here so it cannot drift from what the portal itself does.
  $blind = [];
  $shared = ($want === 'all' || $want === 'team');
  foreach (($job['team'] ?? []) as $tm) {
    $id = (string)($tm['id'] ?? '');
    if ($id === '') continue;
    if (!$shared && in_array($sec, docf_member_folders($job, $id), true)) $blind[] = (string)($tm['name'] ?? 'Someone');
  }

  echo json_encode(['ok' => true, 'sec' => $sec, 'vis' => $want, 'blind' => $blind,
    'say' => $name . ': ' . $words[$want] . ' can see it now.'
      . ($blind ? ' ' . implode(' and ', $blind) . ' can no longer upload there.' : '')]);
  exit;
}

$fail(400, 'Unknown action.');
