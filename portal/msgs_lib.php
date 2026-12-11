<?php
// msgs_lib.php (pack v2.7) - making a message to the client impossible to miss, and possible to check up on.
//
// Three problems this solves, all of them real:
//   1. The client had NO unread indicator of any kind. A message just sat in the list. The only
//      counter in the job (msgs_seen_n) is WINSTON'S, and msg_reply sets it to the full count when
//      he replies, so it could never mean anything on the client's side. This adds client_seen_n.
//   2. Nothing was recorded about whether a message was emailed. portal_notify_client() returns
//      false when the job has no client email, and the only warning was a green bar that vanished
//      on the next page load. Now the answer is written onto the message itself and stays there.
//   3. A message could not carry a document, so "here is the proposal" meant the client had to go
//      and find it. A message can now name a document and offer it for download in the same bubble.
//
// Loaded from lib.php.

if (!function_exists('wmsg_unread')) {

  /** Sections a client is actually allowed to see. Never internal, never inspector-only. CORE2: the rulebook says. */
  function wmsg_client_visible(array $sec)
  {
    if (function_exists('acc_can_see_folder')) return acc_can_see_folder($sec, 'client');
    $vis = (string)($sec['vis'] ?? 'all');
    if (($sec['shown'] ?? 'show') === 'hide') return false;
    return $vis === 'all' || $vis === 'client' || $vis === 'team';
  }

  /** Every document on this job that would be safe to attach to a message to the client. */
  /** MS2 (Winston, 9 Dec 2026: "all of them should be able to be seen"): a folder he may send a document from.
   *  Every folder but Internal-only, which holds costs and margins and never leaves the office. */
  function wmsg_sendable(array $sec)
  {
    return (string)($sec['vis'] ?? 'all') !== 'owner';
  }

  /** MS2: an unsigned agreement is read and signed on the client's page (job.php withholds its download), so it is
   *  never sent as a download either. */
  function wmsg_item_sendable(array $it)
  {
    if ((string)($it['file'] ?? '') === '') return false;
    return !(!empty($it['contract']) && !empty($it['sig_req']) && empty($it['approval']));
  }

  /** Did Winston send this file to the client in a message? Then the client may open it (CORE2, Winston's pick
   *  10 Dec 2026: always, from any folder but Internal). One copy of the rule: core/access.php's acc_sent_to_client.
   *  (MS2 counted only a message that SHARED it, sent from a folder that was not on their page.) */
  function wmsg_sent_to_client(array $job, $file)
  {
    if (function_exists('acc_sent_to_client')) return acc_sent_to_client($job, $file);
    $file = basename((string)$file);
    if ($file === '') return false;
    foreach ((array)($job['messages'] ?? []) as $m) {
      if (!is_array($m) || ($m['from'] ?? 'client') !== 'owner' || !is_array($m['doc'] ?? null)) continue;
      if (!empty($m['doc']['shared']) && basename((string)($m['doc']['file'] ?? '')) === $file) return true;
    }
    return false;
  }

  /** Every document on this job that Winston may send to the client with a message. */
  function wmsg_client_docs(array $job)
  {
    $out = [];
    foreach (($job['sections'] ?? []) as $sec) {
      if (!is_array($sec) || !wmsg_sendable($sec)) continue;
      // MS2: a folder that is switched off or for the inspector is offered too, marked, and sending a document from
      // it shares only that document (the folder stays as it is)
      $onPage = wmsg_client_visible($sec);
      $folder = trim((string)($sec['name'] ?? ''));
      // MS2: each folder's files in the order the folder shows them (its "Sort files" setting)
      $items = (array)($sec['items'] ?? []);
      if (function_exists('sec_sorted_items') && function_exists('sec_sort_mode')) $items = sec_sorted_items($items, sec_sort_mode($sec));
      foreach ($items as $it) {
        if (!is_array($it) || !wmsg_item_sendable($it)) continue;
        $file = (string)$it['file'];
        $out[] = [
          'ref'     => (string)($sec['id'] ?? '') . '|' . $file,
          'section' => ($folder !== '' ? $folder : 'Folder') . ($onPage ? '' : ' (not on their page)'),
          'folder'  => $folder,
          'on_page' => $onPage,
          'label'   => (string)(($it['label'] ?? '') !== '' ? $it['label'] : $file),
          'file'    => $file,
          'date'    => (string)($it['date'] ?? ''),
          'ts'      => function_exists('sec_item_time') ? (int)sec_item_time($it) : (int)($it['ts'] ?? 0),
        ];
      }
    }
    // MS2 (Winston, 9 Dec 2026): the newest documents come first, then the rest folder by folder. With more than 5
    // documents, the 5 newest (any folder) head the list, each with its folder's name; they stay in their folders
    // below too. Same values, so attaching works exactly as before.
    if (count($out) > 5) {
      $names = array_column($out, 'section');
      $g = 'Newest';
      foreach (['Newest uploads', 'Newest 5 uploads', 'Newest five'] as $alt) { if (!in_array($g, $names, true)) break; $g = $alt; }
      $new = array_values(array_filter($out, fn($d) => $d['ts'] > 0));
      usort($new, fn($a, $b) => $b['ts'] <=> $a['ts']);
      $top = [];
      foreach (array_slice($new, 0, 5) as $d) {
        $where = [];
        if ($d['folder'] !== '' && $d['folder'] !== $d['label']) $where[] = $d['folder'];
        if (!$d['on_page']) $where[] = 'not on their page';
        if ($where) $d['label'] .= ' (' . implode(', ', $where) . ')';
        $d['section'] = $g;
        $top[] = $d;
      }
      $out = array_merge($top, $out);
    }
    return $out;
  }

  /**
   * Put a document on a message. $ref is "sectionId|filename" as the picker posts it.
   * MS2: any folder but Internal-only; a document from a folder that is not on the client's page is marked 'shared'
   * and the client may open that one document. If the document moved to another folder after the page was drawn,
   * it is found by its file name. An Internal-only document or an unsigned agreement is never attached.
   * Returns the message either way.
   */
  function wmsg_attach(array $job, array $m, $ref)
  {
    $ref = (string)$ref;
    if ($ref === '' || strpos($ref, '|') === false) return $m;
    [$secId, $file] = explode('|', $ref, 2);
    $file = basename($file);
    if ($file === '' || $file[0] === '.') return $m;
    $hit = null;
    foreach ([true, false] as $sameFolder) {
      foreach (($job['sections'] ?? []) as $sec) {
        if (!is_array($sec) || !wmsg_sendable($sec)) continue;
        if ($sameFolder && (string)($sec['id'] ?? '') !== $secId) continue;
        foreach (($sec['items'] ?? []) as $it) {
          if (!is_array($it) || (string)($it['file'] ?? '') !== $file) continue;
          if (!wmsg_item_sendable($it)) return $m;              // an unsigned agreement: attach nothing
          $hit = [$sec, $it];
          break 3;
        }
      }
    }
    if (!$hit) return $m;
    [$sec, $it] = $hit;
    $m['doc'] = [
      'sec'   => (string)($sec['id'] ?? ''),
      'file'  => $file,
      'label' => (string)(($it['label'] ?? '') !== '' ? $it['label'] : $file),
    ];
    if (!wmsg_client_visible($sec)) $m['doc']['shared'] = 1;   // MS2: not on their page; shared by this message
    return $m;
  }

  /**
   * The web address for a document attached to a message, worked out at render time rather than
   * stored, so it still resolves after the document has been moved to another folder (pack v2.6).
   * Returns '' when the document is gone, or now sits in an Internal-only folder. CORE2 (Winston's pick): a document
   * he sent keeps its address wherever it moves, as the file doors agree (core/access.php). Before, an ordinary send
   * lost it when the document moved out of the client's sight.
   */
  function wmsg_doc_url(array $job, array $doc)
  {
    $file = basename((string)($doc['file'] ?? ''));
    if ($file === '') return '';
    $slug = (string)($job['slug'] ?? '');
    $home = null;
    foreach (($job['sections'] ?? []) as $sec) {
      if (!is_array($sec) || !wmsg_sendable($sec)) continue;   // MS2: a sent document works from any folder but Internal-only
      foreach (($sec['items'] ?? []) as $it) {
        if ((string)($it['file'] ?? '') === $file) { $home = $sec; break 2; }
      }
    }
    if (!$home) return '';
    if (!function_exists('acc_sent_to_client') && !wmsg_client_visible($home) && empty($doc['shared'])) return '';   // (only without the rulebook) an ordinary send: moving it away takes it back
    if (function_exists('sec_file_url')) return sec_file_url($slug, $home, $file);
    return 'data/' . $slug . '/files/' . rawurlencode($file);
  }

  /** Write down what actually happened when a message was sent. */
  function wmsg_record(array &$job, $i, $mailed, $to)
  {
    $i = (int)$i;
    if (!isset($job['messages'][$i])) return;
    $job['messages'][$i]['emailed'] = $mailed ? 1 : 0;
    $job['messages'][$i]['emailed_to'] = $mailed ? trim((string)$to) : '';
    $job['messages'][$i]['emailed_at'] = date('M j, Y g:i A');
  }

  /** How many messages from Wallaby the client has not opened yet. */
  function wmsg_unread(array $job)
  {
    $seen = (int)($job['client_seen_n'] ?? 0);
    $n = 0;
    foreach (($job['messages'] ?? []) as $i => $m) {
      if ($i < $seen) continue;
      if (($m['from'] ?? 'client') === 'owner') $n++;
    }
    return $n;
  }

  /**
   * The client opened their Messages. Marks everything up to now as read and stamps the messages
   * that were waiting, so Winston can see "Jordan opened this at 2:14 PM" rather than guessing.
   * Returns how many were newly read.
   */
  function wmsg_mark_seen(array &$job)
  {
    $all = count($job['messages'] ?? []);
    $seen = (int)($job['client_seen_n'] ?? 0);
    if ($seen >= $all) return 0;
    $stamp = date('M j, Y g:i A');
    $n = 0;
    for ($i = $seen; $i < $all; $i++) {
      if (($job['messages'][$i]['from'] ?? 'client') !== 'owner') continue;
      if (empty($job['messages'][$i]['read_at'])) $job['messages'][$i]['read_at'] = $stamp;
      $n++;
    }
    $job['client_seen_n'] = $all;
    $job['client_seen_at'] = $stamp;
    return $n;
  }

  /** One short line for the owner's screen: did this message actually go out, and was it read? */
  function wmsg_status_line(array $m)
  {
    if (($m['from'] ?? 'client') !== 'owner') return '';
    $bits = [];
    if (!isset($m['emailed'])) $bits[] = 'Sent before this was recorded, so there is no delivery record';
    elseif (!empty($m['emailed'])) $bits[] = 'Emailed to ' . ($m['emailed_to'] ?: 'the client');
    else $bits[] = 'NOT emailed - no client email was on the job';
    if (!empty($m['read_at'])) $bits[] = 'opened by the client ' . $m['read_at'];
    else $bits[] = 'not opened yet';
    return implode(' - ', $bits);
  }
}
