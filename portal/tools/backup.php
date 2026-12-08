<?php
// tools/backup.php - the portal's own backup (pack v1.4).
//
// Two kinds of backup, because the records are tiny and the files are huge:
//   records  every run: every .json under data/ and the private folder (jobs, quotes, contracts,
//            leads, partners, bids, users, roster, links, templates). A few MB. Keeps 30.
//   files    with --files: everything else (drawings, photos, signed PDFs, signature images,
//            private uploads). Can be GBs. Keeps 4.
// Archives go to /home/wallabyh/wallaby-secure/data-backups/ (outside every docroot), as
// .tar.gz built by the system tar when it exists, PharData otherwise.
//
// Cron (cPanel > Cron Jobs), server time:
//   15 3 * * *   /usr/local/bin/php /home/wallabyh/public_html/portal/tools/backup.php >> /home/wallabyh/wallaby-secure/data-backups/backup.log 2>&1
//   45 3 * * 0   /usr/local/bin/php /home/wallabyh/public_html/portal/tools/backup.php --files >> /home/wallabyh/wallaby-secure/data-backups/backup.log 2>&1
// Or press "Back up now" on Today (owner only), which runs the records backup in the page.
//
// Restore: extract the archive over data/ (records) or over data/ + the private folder (files).
// Never leaves anything inside a docroot.

// Web requests straight at this file get nothing; it runs from cron or from inside today.php.
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)){ http_response_code(404); exit('Not found.'); }

if (!defined('PORTAL_BACKUP_LIB')){
  define('PORTAL_BACKUP_LIB', true);

  function portal_backup_dir(){
    $secure = dirname(dirname(dirname(__DIR__))) . '/wallaby-secure';
    if (!is_dir($secure)) $secure = '/home/wallabyh/wallaby-secure';
    return $secure . '/data-backups';
  }
  function portal_backup_targets(){
    $portal = dirname(__DIR__);
    $data = $portal . '/data';
    $private = realpath($portal . '/../../wallaby-portal-private') ?: ($portal . '/../../wallaby-portal-private');
    return [$data, $private];
  }
  /** Walk a folder and return the files that belong in this kind of backup. */
  function portal_backup_list($root, $kind){
    $out = [];
    if (!is_dir($root)) return $out;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f){
      if (!$f->isFile()) continue;
      $p = $f->getPathname();
      if (str_contains($p, '/_trash/') || str_contains($p, '/.rl-') || str_ends_with($p, '.tmp')) continue;
      $isJson = str_ends_with(strtolower($p), '.json') || basename($p) === '.htaccess';
      if ($kind === 'records' ? $isJson : !$isJson) $out[] = $p;
    }
    return $out;
  }
  /** Run one backup. Returns [ok, message, archivePath]. */
  function portal_backup_run($kind = 'records'){
    $dir = portal_backup_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return [false, 'Could not create ' . $dir, ''];
    if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    $stamp = date('Ymd-His');
    $archive = $dir . '/' . $kind . '-' . $stamp . '.tar.gz';
    $files = [];
    foreach (portal_backup_targets() as $t) $files = array_merge($files, portal_backup_list($t, $kind));
    if (!$files) return [false, 'Nothing to back up for ' . $kind . '.', ''];
    $ok = false; $how = '';
    // system tar is fastest and streams; list goes through a temp file so the command line stays short
    if (function_exists('exec')){
      $list = tempnam(sys_get_temp_dir(), 'wbk');
      file_put_contents($list, implode("\n", $files) . "\n");
      $cmd = 'tar -czf ' . escapeshellarg($archive) . ' -T ' . escapeshellarg($list) . ' 2>&1';
      @exec($cmd, $outLines, $code);
      @unlink($list);
      $ok = ($code === 0 && is_file($archive) && filesize($archive) > 0);
      $how = 'tar';
    }
    if (!$ok && class_exists('PharData')){
      try {
        @unlink($archive);
        $tar = substr($archive, 0, -3);
        @unlink($tar);
        $ph = new PharData($tar);
        foreach ($files as $f) $ph->addFile($f, ltrim($f, '/'));
        $ph->compress(Phar::GZ);
        unset($ph);
        @unlink($tar);
        $ok = is_file($archive) && filesize($archive) > 0;
        $how = 'PharData';
      } catch (Throwable $e){ return [false, 'Backup failed: ' . $e->getMessage(), '']; }
    }
    if (!$ok) return [false, 'Backup failed (no tar and no PharData).', ''];
    @chmod($archive, 0600);
    // rotation
    $keep = $kind === 'records' ? 30 : 4;
    $old = glob($dir . '/' . $kind . '-*.tar.gz'); sort($old);
    while (count($old) > $keep){ @unlink(array_shift($old)); }
    return [true, ucfirst($kind) . ' backup written: ' . basename($archive) . ' (' . round(filesize($archive) / 1048576, 1) . ' MB, ' . count($files) . ' files, ' . $how . ').', $archive];
  }
  /** For the Today card: when was the last backup of each kind. */
  function portal_backup_status(){
    $dir = portal_backup_dir(); $st = [];
    foreach (['records', 'files'] as $k){
      $l = glob($dir . '/' . $k . '-*.tar.gz'); sort($l);
      $st[$k] = $l ? filemtime(end($l)) : 0;
    }
    return $st;
  }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)){
  $kind = in_array('--files', $argv ?? [], true) ? 'files' : 'records';
  [$ok, $msg] = portal_backup_run($kind);
  echo date('Y-m-d H:i:s'), ' ', $ok ? 'OK ' : 'FAIL ', $msg, "\n";
  exit($ok ? 0 : 1);
}
