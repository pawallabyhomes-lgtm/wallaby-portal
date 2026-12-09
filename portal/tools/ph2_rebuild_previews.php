<?php
// tools/ph2_rebuild_previews.php - change PH2 (9 Dec 2026): rebuild the previews of photos that were uploaded
// before PH2 and say they are turned (Exif Orientation 2 to 8), so the previews show the right way up.
// Web requests get nothing.
//
//   php tools/ph2_rebuild_previews.php                       check only: counts, changes nothing
//   php tools/ph2_rebuild_previews.php --go --backup=DIR     copies each old preview into DIR, then rebuilds it
//   php tools/ph2_rebuild_previews.php --undo=DIR            puts the old previews in DIR back
//
// DIR must be a NEW folder outside the portal folder (use wallaby-secure). Only previews are touched: the photos
// themselves and every job.json stay exactly as they are. No job name or file name is ever printed.
// Exit codes: 0 done (or a clean check), 1 some previews failed (each one was put back), 2 refused, nothing changed.
if (PHP_SAPI !== 'cli'){ http_response_code(404); exit('Not found.'); }

require_once dirname(__DIR__) . '/lib.php';

function ph2_say($s){ echo $s, "\n"; }
function ph2_stop($s){ ph2_say('>>> PH2 previews: REFUSED. ' . $s . ' Nothing was changed.'); exit(2); }

$args = array_slice($argv ?? [], 1);
$go = in_array('--go', $args, true);
$backup = ''; $undo = '';
foreach ($args as $a){
  if (str_starts_with($a, '--backup=')) $backup = substr($a, 9);
  elseif (str_starts_with($a, '--undo=')) $undo = substr($a, 7);
  elseif ($a !== '--go') ph2_stop('Unknown option: ' . preg_replace('/[^A-Za-z0-9=\-_.\/]/', '?', $a) . '.');
}
if (!function_exists('photo_thumb') || !function_exists('photo_orientation')) ph2_stop('photo_lib.php is not installed.');
if (!function_exists('imagecreatefromjpeg')) ph2_stop('This server cannot draw photos (GD is missing).');

$portal = realpath(dirname(__DIR__));
$inside = function($p) use ($portal){ $r = realpath($p) ?: $p; return $r === $portal || str_starts_with($r, $portal . '/'); };
$asRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;

// ---- undo
if ($undo !== ''){
  if ($go || $backup !== '') ph2_stop('Use --undo on its own.');
  $man = rtrim($undo, '/') . '/MANIFEST.tsv';
  if (!is_file($man)) ph2_stop('No MANIFEST.tsv in that folder.');
  $n = 0; $bad = 0; $done = [];
  foreach (file($man, FILE_IGNORE_NEW_LINES) as $line){
    $c = explode("\t", $line); if (count($c) < 5) continue;
    [$name, $path, $sha, $uid, $gid] = $c;
    if (isset($done[$path])) continue; $done[$path] = true;   // one put-back per preview file: the first copy is the original
    $src = rtrim($undo, '/') . '/files/' . basename($name);
    if (!is_file($src) || hash_file('sha256', $src) !== $sha || $inside($path) === false && !str_starts_with($path, PORTAL_PRIVATE_DIR)){ $bad++; continue; }
    if (!is_dir(dirname($path))){ $bad++; continue; }
    if (photo_replace($path, (string)file_get_contents($src)) && hash_file('sha256', $path) === $sha){
      if ($asRoot){ @chown($path, (int)$uid); @chgrp($path, (int)$gid); }
      $n++;
    } else $bad++;
  }
  ph2_say(">>> PH2 previews: UNDONE. $n put back" . ($bad ? ", $bad could not be put back" : '') . '.');
  exit($bad ? 1 : 0);
}

// ---- find the previews to rebuild
$jobs = 0; $photos = 0; $turned = 0; $todo = []; $already = 0; $missing = 0; $seen = [];
foreach (glob(DATA_DIR . '/*/job.json') ?: [] as $jf){
  $slug = basename(dirname($jf));
  if ($slug === '' || $slug[0] === '_' || !valid_slug($slug)) continue;
  $job = load_job($slug); if (!$job) continue;
  $jobs++;
  foreach (($job['sections'] ?? []) as $sec){
    $dir = sec_files_dir($slug, $sec);
    foreach (($sec['items'] ?? []) as $it){
      if (($it['type'] ?? '') !== 'img') continue;
      $photos++;
      $file = basename((string)($it['file'] ?? ''));
      $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
      if (!in_array($ext, ['jpg', 'jpeg'], true)) continue;
      $o = photo_orientation("$dir/$file");
      if ($o < 2) continue;
      $turned++;
      $th = basename((string)($it['thumb'] ?? ''));
      if ($th === '') continue;   // small photo with no preview: the browser already shows it the right way up
      if (!photo_is_preview_name($th, $file)) continue;   // a "preview" that is the photo itself (old or hand-edited data): never touched
      if (isset($seen["$dir/$th"])) continue; $seen["$dir/$th"] = true;   // the same preview on two items: once
      if (!is_file("$dir/$th") || !is_file("$dir/$file")){ $missing++; continue; }
      // a preview already the right shape for a quarter-turned photo was made after PH2: leave it
      if ($o >= 5){
        $pi = @getimagesize("$dir/$file"); $ti = @getimagesize("$dir/$th");
        if ($pi && $ti && $pi[0] !== $pi[1] && (($pi[0] > $pi[1]) !== ($ti[0] > $ti[1]))){ $already++; continue; }
      }
      $todo[] = [$dir, $file, $th];
    }
  }
}
ph2_say('PH2 previews: rebuild the previews of photos saved sideways');
ph2_say('Mode: ' . ($go ? 'REBUILD' : 'CHECK ONLY'));
ph2_say("Jobs read: $jobs. Photos: $photos. Photos that say they are turned: $turned.");
ph2_say('Previews to rebuild: ' . count($todo) . ". Already right: $already. Preview or photo file missing (left alone): $missing.");
if (!$go){ ph2_say('>>> PH2 previews: CHECK ONLY. ' . count($todo) . ' previews would be rebuilt. Nothing was written.'); exit(0); }

// ---- rebuild, with a backup first
if ($backup === '' || $backup[0] !== '/') ph2_stop('Give --backup=/full/path/to/a/new/folder.');
if (file_exists($backup)) ph2_stop('The backup folder already exists. Give a new one.');
if ($inside(dirname($backup)) || $inside($backup)) ph2_stop('The backup folder must be outside the portal folder.');
if (!@mkdir($backup . '/files', 0700, true)) ph2_stop('Could not make the backup folder.');
@chmod($backup, 0700);
$man = fopen($backup . '/MANIFEST.tsv', 'w'); if (!$man) ph2_stop('Could not write the backup list.');
$done = 0; $bad = 0; $k = 0;
foreach ($todo as [$dir, $file, $th]){
  $k++;
  $path = "$dir/$th";
  $name = sprintf('%05d.jpg', $k);
  $old = (string)@file_get_contents($path);
  $sha = hash('sha256', $old);
  $uid = (int)@fileowner($path); $gid = (int)@filegroup($path);
  if ($old === '' || @file_put_contents($backup . '/files/' . $name, $old) === false){ $bad++; continue; }
  fwrite($man, "$name\t$path\t$sha\t$uid\t$gid\n"); fflush($man);
  $made = photo_thumb($dir, $file, $th, true);
  $ok = $made === $th && @getimagesize($path) !== false;
  if (!$ok){ photo_replace($path, $old); $bad++; }
  else $done++;
  if ($asRoot){ @chown($path, $uid); @chgrp($path, $gid); }
}
fclose($man);
ph2_say(">>> PH2 previews: REBUILT $done" . ($bad ? ", $bad could not be rebuilt and were left as they were" : '') . ". Backup: $backup");
exit($bad ? 1 : 0);
