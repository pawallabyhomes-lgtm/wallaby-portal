<?php
if (PHP_SAPI !== 'cli' && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === basename(__FILE__)){ http_response_code(404); exit('Not found.'); }   // a library, never a page
// rl1_lib.php - RL1 (10 Dec 2026): team roles.
//
// Setup > Team roles holds one list of roles (Surveyor, Civil engineer, Architect, Building inspector...).
// Every person on a job's Team tab can have one role. The role decides three things:
//   page    which page they open: the team page, or the inspector page (only the "Inspector" folders)
//   upload  whether they can upload documents (team page only)
//   mail    whether they get the team emails: every team upload and every team note (team page only)
// The title on their card ($tm['role'], free text) is still theirs: it starts as the role's name and can be changed.
// Someone with no role (everyone added before RL1) keeps exactly what they had: team page, uploads, team emails.
// Stored in data/roles.json. Seeded the first time the list is read. A role is never deleted, only turned off,
// so a person who has it keeps its rules and their card still names it.

if (!defined('PORTAL_RL1_LIB')){
  define('PORTAL_RL1_LIB', true);

  define('RL1_PAGES', ['team' => 'Team page', 'inspector' => 'Inspector page']);

  function rl1_file(){ return (defined('DATA_DIR') ? DATA_DIR : (__DIR__ . '/data')) . '/roles.json'; }

  /** The starting list. Winston renames, adds and turns them off under Setup > Team roles. */
  function rl1_seed(){
    $T = fn($id, $name) => ['id' => $id, 'name' => $name, 'page' => 'team', 'upload' => true, 'mail' => true];
    $I = fn($id, $name) => ['id' => $id, 'name' => $name, 'page' => 'inspector', 'upload' => false, 'mail' => false];
    return [
      $T('team', 'Team member'), $T('surveyor', 'Surveyor'), $T('civil', 'Civil engineer'), $T('structural', 'Structural engineer'),
      $T('geotech', 'Geotechnical engineer'), $T('architect', 'Architect'), $T('landscape', 'Landscape architect'), $T('designer', 'Designer'),
      $I('inspector', 'Building inspector'), $I('city', 'City / permitting'),
    ];
  }

  /** One role, cleaned. null when it cannot be a role at all. */
  function rl1_norm($r){
    if (!is_array($r)) return null;
    $id = strtolower(preg_replace('/[^a-z0-9-]/i', '', (string)($r['id'] ?? '')));
    $name = trim(preg_replace('/\s+/', ' ', (string)($r['name'] ?? '')));
    $name = mb_substr($name, 0, 60);
    if ($id === '' || strlen($id) > 40 || $name === '') return null;
    $page = is_string($r['page'] ?? null) && isset(RL1_PAGES[$r['page']]) ? $r['page'] : 'team';
    $out = ['id' => $id, 'name' => $name, 'page' => $page,
            'upload' => $page === 'team' && !empty($r['upload']),   // the inspector page has no upload box and no team notes
            'mail' => $page === 'team' && !empty($r['mail'])];
    if (!empty($r['off'])) $out['off'] = true;
    return $out;
  }

  /**
   * The list in the file: the starting list when there is no file yet, null when the file is there but damaged
   * (cut short, edited by hand into something that is not a list). A damaged file is never written over.
   */
  function rl1_read_file(){
    $f = rl1_file();
    if (!is_file($f)) return rl1_seed();
    $raw = json_decode((string)@file_get_contents($f), true);
    if (!is_array($raw) || !isset($raw['roles']) || !is_array($raw['roles'])) return null;
    return $raw['roles'];
  }
  /** True when data/roles.json is there but cannot be read. Every role then counts as missing (see rl1_member_role). */
  function rl1_damaged(){ rl1_roles(true); return !empty($GLOBALS['__rl1_damaged']); }

  /** Every role, in the saved order. $withOff: include the turned-off ones (for Setup and for people who still have one). */
  function rl1_roles($withOff = false){
    static $cache = null, $gen = -1;
    if ($gen !== ($GLOBALS['__rl1_reset'] ?? 0)){ $cache = null; $gen = $GLOBALS['__rl1_reset'] ?? 0; }   // a save in this request reads the file again
    if ($cache === null){
      $list = rl1_read_file();
      $GLOBALS['__rl1_damaged'] = ($list === null);
      if ($list === null){
        $list = [];
        $mark = dirname(rl1_file()) . '/.roles-damaged-logged';   // once an hour in the error log, not on every page
        if (!is_file($mark) || time() - (int)@filemtime($mark) > 3600){ @touch($mark); error_log('RL1: data/roles.json cannot be read; every role counts as missing until it is fixed'); }
      }
      $cache = []; $seen = [];
      foreach ($list as $r){ $n = rl1_norm($r); if ($n && !isset($seen[$n['id']])){ $seen[$n['id']] = true; $cache[] = $n; } }
    }
    return $withOff ? $cache : array_values(array_filter($cache, fn($r) => empty($r['off'])));
  }

  function rl1_save(array $list){
    $clean = []; $seen = [];
    foreach ($list as $r){ $n = rl1_norm($r); if ($n && !isset($seen[$n['id']])){ $seen[$n['id']] = true; $clean[] = $n; } }
    $f = rl1_file(); $dir = dirname($f); if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $tmp = $f . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, json_encode(['roles' => $clean], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) === false){ @unlink($tmp); return false; }
    if (!@rename($tmp, $f)){ @unlink($tmp); return false; }
    return true;
  }

  /** A role by id, turned off or not (a person keeps the rules of a role that was turned off). */
  function rl1_get($id){
    $id = is_string($id) ? $id : ''; if ($id === '') return null;
    foreach (rl1_roles(true) as $r) if ($r['id'] === $id) return $r;
    return null;
  }

  /** The list as it is in the file right now (no cache), for a change to start from. null when the file is damaged. */
  function rl1_fresh(){
    $list = rl1_read_file();
    return $list === null ? null : array_values(array_filter(array_map('rl1_norm', $list)));
  }
  /**
   * Run one change to the list with the file locked, so two saves at the same moment cannot lose one.
   * $fn gets the list and returns [new list or null for "no change", message]. Returns the message.
   */
  function rl1_change(callable $fn){
    $dir = dirname(rl1_file()); if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $lk = @fopen($dir . '/.roles.lock', 'c');
    if ($lk) flock($lk, LOCK_EX);
    try {
      $list = rl1_fresh();
      if ($list === null) return [null, 'The roles list file is damaged, so nothing was saved. Ask Web Developer to look at data/roles.json.'];
      [$new, $msg, $ret] = array_pad($fn($list), 3, null);
      if ($new !== null && !rl1_save($new)) return [null, 'The roles list could not be saved. Nothing changed.'];
      rl1_reload();
      return [$ret, $msg];
    } finally {
      if ($lk){ flock($lk, LOCK_UN); fclose($lk); }
    }
  }

  /**
   * Add a role or change one. $in: id ('' for new), name, page, upload, mail. Returns [role or null, message].
   * Every change reads the file fresh with it locked, so two screens open at once cannot undo each other.
   */
  function rl1_upsert(array $in){
    $name = mb_substr(trim(preg_replace('/\s+/', ' ', is_string($in['name'] ?? null) ? $in['name'] : '')), 0, 60);
    if ($name === '') return [null, 'Give the role a name first.'];
    $id = is_string($in['id'] ?? null) ? $in['id'] : '';
    $page = is_string($in['page'] ?? null) && isset(RL1_PAGES[$in['page']]) ? $in['page'] : 'team';
    $row = ['name' => $name, 'page' => $page, 'upload' => !empty($in['upload']), 'mail' => !empty($in['mail'])];
    return rl1_change(function($list) use ($id, $name, $row){
      foreach ($list as $r) if ($r['id'] !== $id && mb_strtolower($r['name']) === mb_strtolower($name)) return [null, 'There is already a role called ' . $r['name'] . '.'];
      if ($id !== ''){
        foreach ($list as $k => $r){
          if ($r['id'] !== $id) continue;
          $n = rl1_norm(['id' => $id] + $row + (!empty($r['off']) ? ['off' => true] : []));
          $list[$k] = $n;
          return [$list, 'Saved ' . $n['name'] . '. Everyone with this role on every job has the new rules now.', $n];
        }
        return [null, 'That role is not on the list any more.'];
      }
      $base = substr(trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-'), 0, 30);
      if ($base === '') $base = 'role';
      $nid = $base; $i = 2; $ids = array_column($list, 'id');
      while (in_array($nid, $ids, true)) $nid = $base . '-' . $i++;
      $n = rl1_norm(['id' => $nid] + $row);
      $list[] = $n;
      return [$list, 'Added ' . $n['name'] . '. Pick it on any job\'s Team tab.', $n];
    });
  }

  /** Turn a role off (it leaves the pickers) or back on. Returns a message. */
  function rl1_set_off($id, $off){
    $id = is_string($id) ? $id : '';
    [, $msg] = rl1_change(function($list) use ($id, $off){
      foreach ($list as $k => $r){
        if ($r['id'] !== $id) continue;
        if ($off){
          if (!array_filter($list, fn($x) => empty($x['off']) && $x['id'] !== $r['id'])) return [null, 'Keep at least one role turned on.'];
          $list[$k]['off'] = true;
        } else unset($list[$k]['off']);
        return [$list, $off ? ($r['name'] . ' is turned off. It is gone from the pickers. People who already have it keep it.') : ($r['name'] . ' is turned back on.')];
      }
      return [null, 'That role is not on the list any more.'];
    });
    return $msg;
  }

  /** Move a role up or down the list (the order of the pickers). true when it moved. */
  function rl1_move($id, $up){
    $id = is_string($id) ? $id : '';
    [$moved] = rl1_change(function($list) use ($id, $up){
      $i = array_search($id, array_column($list, 'id'), true);
      if ($i === false) return [null, '', false];
      $j = $up ? $i - 1 : $i + 1;
      if ($j < 0 || $j >= count($list)) return [null, '', false];
      [$list[$i], $list[$j]] = [$list[$j], $list[$i]];
      return [$list, '', true];
    });
    return (bool)$moved;
  }

  // rl1_roles() keeps one copy per request; after a save the next read must see the file.
  function rl1_reload(){ $GLOBALS['__rl1_reset'] = ($GLOBALS['__rl1_reset'] ?? 0) + 1; }

  // ---------------------------------------------------------------- people on a job

  /**
   * The role on this team card, or null for no role (as before RL1). A role that is not on the list any more (or a
   * damaged roles.json) is never read as "no role": its page is 'none', so it opens neither the team page nor the
   * inspector page and a lost role can never hand someone any files. Their card says "Role missing" until a role is
   * picked again.
   */
  function rl1_member_role($tm){
    if (!is_array($tm)) return null;
    $id = is_string($tm['role_id'] ?? null) ? $tm['role_id'] : '';
    if ($id === '') return null;
    return rl1_get($id) ?? ['id' => $id, 'name' => 'Role missing', 'page' => 'none', 'upload' => false, 'mail' => false, 'missing' => true];
  }
  /** 'team', 'inspector', or 'none' (a role that is missing). No role means the team page, as it always was. */
  function rl1_page($tm){ $r = rl1_member_role($tm); return $r ? $r['page'] : 'team'; }
  function rl1_is_inspector($tm){ return rl1_page($tm) === 'inspector'; }
  /** Does this card open the team page? (No role: yes, as before. A missing role: no.) */
  function rl1_on_team($tm){ return rl1_page($tm) === 'team'; }
  /** May they upload? No role means yes, as before. */
  function rl1_can_upload($tm){ $r = rl1_member_role($tm); return $r ? !empty($r['upload']) : true; }
  /** Do they get the team emails (team uploads, team notes)? No role means yes, as before. */
  function rl1_gets_mail($tm){ $r = rl1_member_role($tm); return $r ? !empty($r['mail']) : true; }

  /** The card with this id on this job, or null. */
  function rl1_member($job, $id){
    $id = (string)$id; if ($id === '') return null;
    foreach ((array)($job['team'] ?? []) as $tm) if (is_array($tm) && (string)($tm['id'] ?? '') === $id) return $tm;
    return null;
  }
  /** Can the person with this card id upload? An id that is not on the job (or '') answers as before: yes. */
  function rl1_id_can_upload($job, $id){ $tm = rl1_member($job, $id); return $tm ? rl1_can_upload($tm) : true; }

  /**
   * The file doors (cfile.php, cthumb.php, ifile.php) keep a job's audience flags in the session. A role can change,
   * or a card can come off the job, while someone is still signed in, so the team, inspector and client flags are checked
   * against the job as it is now. Office logins and sessions with no login (the sign-in switched off) are left alone.
   */
  function rl1_file_flags($job, $flags){
    if (!is_array($flags) || !is_array($job) || !function_exists('current_user') || !function_exists('job_user_allowed')) return $flags;
    $u = current_user();
    if (!$u || in_array($u['role'] ?? '', PORTAL_ADMIN_ROLES, true) || !empty($u['passcode'])) return $flags;
    if (!empty($flags['t']) && !job_user_allowed($job, 'team', $u)) $flags['t'] = false;
    if (!empty($flags['p']) && !job_user_allowed($job, 'inspector', $u)) $flags['p'] = false;
    if (!empty($flags['c']) && !job_user_allowed($job, 'client', $u)) $flags['c'] = false;   // FD1: a client taken off the job, or someone else signed in on this browser
    return $flags;
  }

  /** The people on the inspector page, keyed as on $job['team']. */
  function rl1_inspectors($job){
    $out = [];
    foreach ((array)($job['team'] ?? []) as $k => $tm) if (is_array($tm) && rl1_is_inspector($tm)) $out[$k] = $tm;
    return $out;
  }

  /** Best role for a title typed or brought over from the directory. Only roles that are turned on. */
  function rl1_guess($title){
    $on = [];
    foreach (rl1_roles() as $r) $on[$r['id']] = $r;
    $t = mb_strtolower(trim((string)$title));
    if ($t !== ''){
      foreach ($on as $r) if (mb_strtolower($r['name']) === $t) return $r['id'];   // a role named exactly this
      $words = [['inspector', '/inspect/'], ['city', '/\b(city|county|metro|codes|zoning|bza)\b/'], ['surveyor', '/survey/'],
                ['landscape', '/landscap/'], ['civil', '/civil|grading|stormwater|drainage/'], ['structural', '/structur/'],
                ['geotech', '/geotech|geo-tech|soils?\b/'], ['architect', '/architect/'], ['designer', '/design|draft/']];
      foreach ($words as [$id, $re]) if (isset($on[$id]) && preg_match($re, $t)) return $id;
    }
    if (isset($on['team'])) return 'team';
    foreach ($on as $r) if ($r['page'] === 'team') return $r['id'];
    return '';
  }

  /** How many people have each role, across every job (for Setup). [role id => n] */
  function rl1_counts(){
    $n = [];
    if (!function_exists('jobs_index') || !function_exists('load_job')) return $n;
    foreach ((array)jobs_index() as $row){
      $slug = is_array($row) ? (string)($row['slug'] ?? '') : (string)$row;
      if ($slug === '') continue;
      $j = load_job($slug); if (!$j) continue;
      foreach ((array)($j['team'] ?? []) as $tm){ $id = is_array($tm) ? (string)($tm['role_id'] ?? '') : ''; if ($id !== '') $n[$id] = ($n[$id] ?? 0) + 1; }
    }
    return $n;
  }

  /** <option>s for a role picker, grouped by page. $sel: the chosen id. $none: label for "no role" ('' = no such option). */
  function rl1_options_html($sel = '', $none = ''){
    $sel = is_string($sel) ? $sel : ''; $h = '';
    if ($none !== '') $h .= '<option value=""' . ($sel === '' ? ' selected' : '') . '>' . esc($none) . '</option>';
    $cur = rl1_get($sel);
    if ($sel !== '' && !$cur) $h .= '<option value="' . esc($sel) . '" selected>Role missing: pick one</option>';   // saving the card as it is keeps them shut out
    foreach (RL1_PAGES as $pg => $pl){
      $rows = array_values(array_filter(rl1_roles(), fn($r) => $r['page'] === $pg));
      if ($cur && !empty($cur['off']) && $cur['page'] === $pg) $rows[] = $cur;   // a turned-off role still shows for the person who has it
      if (!$rows) continue;
      $h .= '<optgroup label="' . esc($pl) . '">';
      foreach ($rows as $r) $h .= '<option value="' . esc($r['id']) . '" data-page="' . esc($r['page']) . '" data-name="' . esc($r['name']) . '"' . ($r['id'] === $sel ? ' selected' : '') . '>' . esc($r['name']) . (!empty($r['off']) ? ' (turned off)' : '') . '</option>';
      $h .= '</optgroup>';
    }
    return $h;
  }

  /** The small tags on a team card: role, page, uploads, team emails. */
  function rl1_tags_html($tm){
    $r = rl1_member_role($tm);
    $tag = fn($t, $cls) => '<span class="rl1-tag ' . $cls . '">' . $t . '</span>';
    if ($r && !empty($r['missing'])) return $tag('Role missing', 'rl1-no') . $tag('No page until a role is picked', 'rl1-no');
    if (!$r) return $tag('No role yet', 'rl1-none') . $tag('Team page', 'rl1-team') . $tag('Uploads', 'rl1-ok') . $tag('Team emails', 'rl1-ok');
    $h = $tag(esc($r['name']) . (!empty($r['off']) ? ' (turned off)' : ''), 'rl1-role');
    if ($r['page'] === 'inspector') return $h . $tag('Inspector page', 'rl1-insp');
    return $h . $tag('Team page', 'rl1-team') . $tag(!empty($r['upload']) ? 'Uploads' : 'No uploads', !empty($r['upload']) ? 'rl1-ok' : 'rl1-no')
         . $tag(!empty($r['mail']) ? 'Team emails' : 'No team emails', !empty($r['mail']) ? 'rl1-ok' : 'rl1-no');
  }

  function rl1_css(){
    return '<style id="rl1-css">.rl1-tag{display:inline-block;font-size:12.5px;font-weight:600;line-height:1;padding:5px 9px;border-radius:999px;margin:4px 4px 0 0;border:1px solid transparent;white-space:nowrap}'
      . '.rl1-role{background:#efeaf8;color:#4a3b73;border-color:#ddd3f0}.rl1-team{background:#eef3ec;color:#2c6437;border-color:#d5e3d1}'
      . '.rl1-insp{background:#e8f0f8;color:#1d4e89;border-color:#cddcec}.rl1-ok{background:#fff;color:#4a4f44;border-color:#e0d8c8}'
      . '.rl1-no{background:#fff;color:#8a3a2e;border-color:#ecd2cc}.rl1-none{background:#fbf5e8;color:#7a5a1e;border-color:#efe0bd}'
      . '.rl1-grp{font-size:12px;letter-spacing:.06em;text-transform:uppercase;color:var(--muted,#6b6f64);font-weight:700;margin:14px 0 2px}</style>';
  }
}
