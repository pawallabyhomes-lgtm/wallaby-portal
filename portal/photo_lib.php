<?php
if (PHP_SAPI !== 'cli' && basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === basename(__FILE__)){ http_response_code(404); exit('Not found.'); }   // a library, never a page
// photo_lib.php - change PH2 (9 Dec 2026): photos the right way up.
//
// Phones often save a photo sideways and write "turn me" in the file (the Exif Orientation value, 1 to 8).
// Browsers read that value, so the full photo shows the right way up. The preview did not: GD drops it, so a
// sideways photo got a sideways preview.
//
//   photo_orientation($path)        which way up a JPEG says it is (1 to 8; 1 = as stored, or not a JPEG)
//   photo_upright($im, $o)          turns a GD picture the way that value says
//   photo_thumb($dir, $file, ...)   the preview, upright (make_thumb() in lib.php calls it)
//   photo_turn($path)               the Rotate button: a quarter turn to the right
//     JPEG: only the Orientation value changes. The picture data is not touched, so nothing is lost, and four
//           turns give back the same picture.
//     PNG, WebP: drawn again, turned.
//   photo_item_can_turn($it)        why a file may not be turned ('' when it may)
//   photo_is_preview_name($t, $f)   is $t really a preview of $f (thumb_..., never the photo itself)
//
// Nothing here prints, sends or reads anything outside the folder it is given.

if (!defined('PHOTO_THUMB_MAX')) define('PHOTO_THUMB_MAX', 480);

/** The 8 Exif orientations as 2x2 matrices (x right, y down): display = M * stored. */
function photo_mats(){
  return [
    1 => [1, 0, 0, 1],    // as stored
    2 => [-1, 0, 0, 1],   // mirrored left to right
    3 => [-1, 0, 0, -1],  // upside down
    4 => [1, 0, 0, -1],   // mirrored top to bottom
    5 => [0, 1, 1, 0],    // mirrored, then turned
    6 => [0, -1, 1, 0],   // needs a quarter turn to the right
    7 => [0, -1, -1, 0],  // mirrored, then turned the other way
    8 => [0, 1, -1, 0],   // needs a quarter turn to the left
  ];
}

/** The orientation after one more quarter turn to the right. */
function photo_turned_cw($o){
  $m = photo_mats(); $o = isset($m[$o]) ? (int)$o : 1;
  [$a, $b, $c, $d] = $m[$o];
  $r = [0, -1, 1, 0];   // a quarter turn to the right
  $n = [$r[0] * $a + $r[1] * $c, $r[0] * $b + $r[1] * $d, $r[2] * $a + $r[3] * $c, $r[2] * $b + $r[3] * $d];
  foreach ($m as $k => $v) if ($v === $n) return $k;
  return 1;
}

/**
 * Where the Exif block and its Orientation value sit in a JPEG's bytes.
 * Returns null for anything that is not a JPEG laid out the usual way, else
 * ['o' => 1..8, 'tag' => byte offset of the 2-byte value or -1, 'le' => little-endian?, 'exif' => has an Exif block?,
 *  'ins' => where a new Exif block would go (after a first JFIF block, else right after the start)].
 */
function photo_jpeg_exif($b){
  if (!is_string($b) || strncmp($b, "\xFF\xD8", 2) !== 0) return null;
  $len = strlen($b); $p = 2; $first = true;
  $res = ['o' => 1, 'tag' => -1, 'le' => false, 'exif' => false, 'ins' => 2];
  while ($p < $len){
    if ($b[$p] !== "\xFF") return null;
    while ($p < $len && $b[$p] === "\xFF") $p++;   // fill bytes
    if ($p >= $len) return null;
    $m = ord($b[$p]); $p++;
    if (($m >= 0xD0 && $m <= 0xD7) || $m === 0x01) continue;   // no length
    if ($m === 0xD9 || $m === 0xDA) return $res;                // end, or the picture data starts
    if ($p + 2 > $len) return null;
    $sl = unpack('n', substr($b, $p, 2))[1];
    if ($sl < 2 || $p + $sl > $len) return null;
    $seg = $p + 2; $segLen = $sl - 2;
    if ($first && $m === 0xE0 && $segLen >= 5 && substr($b, $seg, 5) === "JFIF\0") $res['ins'] = $p + $sl;
    if ($m === 0xE1 && !$res['exif'] && $segLen >= 14 && substr($b, $seg, 6) === "Exif\0\0"){
      $res['exif'] = true;
      $t = $seg + 6; $tEnd = $seg + $segLen;
      $bo = substr($b, $t, 2);
      if ($bo === 'II' || $bo === 'MM'){
        $le = $bo === 'II'; $res['le'] = $le;
        $u16 = function($o) use ($b, $le, $tEnd){ if ($o < 0 || $o + 2 > $tEnd) return null; return unpack($le ? 'v' : 'n', substr($b, $o, 2))[1]; };
        $u32 = function($o) use ($b, $le, $tEnd){ if ($o < 0 || $o + 4 > $tEnd) return null; return unpack($le ? 'V' : 'N', substr($b, $o, 4))[1]; };
        $ifd = $u32($t + 4);
        $n = $ifd === null ? null : $u16($t + $ifd);
        if ($n !== null && $n <= 500){
          for ($i = 0; $i < $n; $i++){
            $e = $t + $ifd + 2 + $i * 12;
            if ($u16($e) !== 0x0112) continue;
            if ($u16($e + 2) === 3 && $u32($e + 4) === 1){   // SHORT, one value: it sits in the first 2 bytes of the value field
              $v = $u16($e + 8);
              if ($v !== null && $v >= 1 && $v <= 8){ $res['o'] = $v; $res['tag'] = $e + 8; }
            }
            break;
          }
        }
      }
    }
    $first = false;
    $p += $sl;
  }
  return null;   // ran off the end with no picture data
}

/** Which way up a photo file says it is. 1 for anything that is not a JPEG or carries no value. */
function photo_orientation($path){
  $h = @fopen($path, 'rb'); if (!$h) return 1;
  $b = (string)fread($h, 262144); fclose($h);   // the Exif block always sits in the first 64 KB or so
  if (strncmp($b, "\xFF\xD8", 2) !== 0) return 1;
  $x = photo_jpeg_exif($b);
  if ($x === null && strlen($b) >= 262144){   // a very long header: read the whole file
    $x = photo_jpeg_exif((string)@file_get_contents($path));
  }
  return $x ? (int)$x['o'] : 1;
}

/** Turns a GD picture the way an orientation value says. Returns the picture to use (maybe a new one). */
function photo_upright($im, $o){
  $o = (int)$o;
  if ($o <= 1 || $o > 8) return $im;
  $rot = [3 => 180, 5 => -90, 6 => -90, 7 => 90, 8 => 90][$o] ?? 0;   // imagerotate turns to the left for a positive angle
  if ($rot){ $r = imagerotate($im, $rot, 0); if ($r){ imagedestroy($im); $im = $r; } }
  if ($o === 2 || $o === 5 || $o === 7) imageflip($im, IMG_FLIP_HORIZONTAL);
  if ($o === 4) imageflip($im, IMG_FLIP_VERTICAL);
  return $im;
}

/** Write bytes beside $path and put them in its place in one step. Keeps the old file's mode. */
function photo_replace($path, $bytes){
  $tmp = $path . '.' . bin2hex(random_bytes(3)) . '.tmp';
  if (@file_put_contents($tmp, $bytes, LOCK_EX) === false){ @unlink($tmp); return false; }
  $mode = @fileperms($path); @chmod($tmp, $mode ? ($mode & 0777) : 0644);
  if (!@rename($tmp, $path)){ @unlink($tmp); return false; }
  clearstatcache(true, $path);
  return true;
}

/**
 * The preview of a photo, the right way up. Returns the preview's file name, or null when none is made
 * (not a jpg/png/webp, GD missing, cannot read it, or small enough to show as it is and $force is false).
 * $name: the preview's file name (default thumb_<name>.jpg). $force: make one even for a small photo.
 */
function photo_thumb($dir, $file, $name = null, $force = false){
  $path = "$dir/$file";
  $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
  if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) return null;
  if (!function_exists('imagecreatetruecolor')) return null;
  $info = @getimagesize($path);
  if (!$info) return null;
  [$w, $h] = $info;
  if ($w < 1 || $h < 1) return null;
  if (max($w, $h) <= PHOTO_THUMB_MAX && !$force) return null;   // small enough already: the browser shows the photo itself
  $src = match ($ext){
    'jpg', 'jpeg' => @imagecreatefromjpeg($path),
    'png' => @imagecreatefrompng($path),
    'webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : null,
    default => null,
  };
  if (!$src) return null;
  // shrink first, then turn the small picture (turning the full photo would need a second full-size copy in memory)
  $w = imagesx($src); $h = imagesy($src);
  $scale = min(1, PHOTO_THUMB_MAX / max($w, $h));
  $nw = max(1, (int)round($w * $scale)); $nh = max(1, (int)round($h * $scale));
  $dst = imagecreatetruecolor($nw, $nh);
  imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
  imagedestroy($src); $src = null;
  if ($ext === 'jpg' || $ext === 'jpeg') $dst = photo_upright($dst, photo_orientation($path));
  $thumb = $name ?? ('thumb_' . preg_replace('/\.[^.]+$/', '', $file) . '.jpg');
  ob_start(); $ok = imagejpeg($dst, null, 78); $bytes = (string)ob_get_clean();
  imagedestroy($dst);
  if (!$ok || $bytes === '') return null;
  $tmp = "$dir/$thumb." . bin2hex(random_bytes(3)) . '.tmp';
  if (@file_put_contents($tmp, $bytes) === false){ @unlink($tmp); return null; }
  @chmod($tmp, 0644);
  if (!@rename($tmp, "$dir/$thumb")){ @unlink($tmp); return null; }
  return $thumb;
}

/** A tiny Exif block holding only the Orientation. */
function photo_orient_app1($o){
  $tiff = 'MM' . "\x00\x2A" . pack('N', 8) . pack('n', 1) . pack('nnN', 0x0112, 3, 1) . pack('nn', $o, 0) . pack('N', 0);
  $data = "Exif\0\0" . $tiff;
  return "\xFF\xE1" . pack('n', strlen($data) + 2) . $data;
}

/** Is $thumb really a preview of $file? Only a name that starts with thumb_ and is not the photo itself (old or hand-edited data). */
function photo_is_preview_name($thumb, $file){
  $t = (string)$thumb; $f = (string)$file;
  return $t !== '' && $t === basename($t) && str_starts_with($t, 'thumb_') && $t !== basename($f);
}

/** Why this file may not be turned, in plain words; '' when it may. */
function photo_item_can_turn($it){
  if (!is_array($it) || ($it['type'] ?? '') !== 'img') return 'That file is not a photo.';
  $ext = strtolower(pathinfo((string)($it['file'] ?? ''), PATHINFO_EXTENSION));
  if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) return 'This kind of photo cannot be turned here. Turn it on your phone or computer and upload it again.';
  foreach (['approval', 'approvals', 'sig_req', 'signers', 'contract', 'csig', 'sha256', 'signed_sha256'] as $k)
    if (!empty($it[$k])) return 'This photo has an approval or a signature tied to it, so it stays exactly as it is.';
  return '';
}

/**
 * Turn a photo a quarter turn to the right, in place. Returns [true, ''] or [false, why].
 * JPEG: the Orientation value changes, or a tiny Exif block holding only the Orientation is put in front (when there
 * is no Exif block, or one with no Orientation value: the old block and all its tags stay in the file). The picture
 * data is never touched. A JPEG laid out in an unusual way is refused, never drawn again (that would strip it).
 */
function photo_turn($path){
  if (!is_file($path)) return [false, 'The photo file is missing on the server.'];
  $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
  $b = @file_get_contents($path);
  if (!is_string($b) || $b === '') return [false, 'The photo could not be read.'];
  if ($ext === 'jpg' || $ext === 'jpeg'){
    $x = photo_jpeg_exif($b);
    if ($x !== null && $x['tag'] >= 0){
      $o = photo_turned_cw($x['o']);
      $b = substr_replace($b, pack($x['le'] ? 'v' : 'n', $o), $x['tag'], 2);
      return photo_replace($path, $b) ? [true, ''] : [false, 'The turned photo could not be saved.'];
    }
    if ($x !== null){   // no Exif block, or one with no Orientation value: a tiny one in front (read first), everything else kept
      $b = substr($b, 0, $x['ins']) . photo_orient_app1(photo_turned_cw(1)) . substr($b, $x['ins']);
      return photo_replace($path, $b) ? [true, ''] : [false, 'The turned photo could not be saved.'];
    }
    return [false, 'This photo file is laid out in an unusual way, so it cannot be turned here. Turn it on your phone or computer and upload it again.'];
  }
  // draw it again, turned
  if (!function_exists('imagecreatefromstring')) return [false, 'This server cannot draw photos.'];
  $im = @imagecreatefromstring($b);
  if (!$im) return [false, 'The photo could not be read.'];
  if ($ext === 'png'){ imagealphablending($im, false); imagesavealpha($im, true); }
  $bg = ($ext === 'png' || $ext === 'webp') ? imagecolorallocatealpha($im, 0, 0, 0, 127) : 0;
  $r = imagerotate($im, -90, $bg);
  imagedestroy($im);
  if (!$r) return [false, 'The photo could not be turned.'];
  if ($ext === 'png'){ imagealphablending($r, false); imagesavealpha($r, true); }
  ob_start();
  $ok = match ($ext){
    'png' => imagepng($r, null, 6),
    'webp' => function_exists('imagewebp') ? imagewebp($r, null, 90) : false,
    default => false,
  };
  $out = (string)ob_get_clean();
  imagedestroy($r);
  if (!$ok || $out === '') return [false, 'The photo could not be turned.'];
  return photo_replace($path, $out) ? [true, ''] : [false, 'The turned photo could not be saved.'];
}

/**
 * The Rotate button's whole job for one item on a job: turn the file, make a fresh preview under a new name (so no
 * browser shows the old one), and say what changed. Returns [true, newItem, oldPreview] or [false, why].
 * The caller saves the job (under the job lock) and then deletes the old preview (it can always be made again).
 */
function photo_turn_item($dir, array $it){
  $why = photo_item_can_turn($it);
  if ($why !== '') return [false, $why];
  $file = basename((string)$it['file']);
  [$ok, $why] = photo_turn("$dir/$file");
  if (!$ok) return [false, $why];
  $base = substr(preg_replace('/\.[^.]+$/', '', $file), 0, 80);
  $name = 'thumb_' . $base . '-t' . bin2hex(random_bytes(3)) . '.jpg';
  $th = photo_thumb($dir, $file, $name, true);
  $old = photo_is_preview_name($it['thumb'] ?? '', $file) ? (string)$it['thumb'] : '';   // never hand back the photo itself as an old preview
  if ($th) $it['thumb'] = $th; else unset($it['thumb']);
  $it['turned'] = time();
  clearstatcache(true, "$dir/$file");
  $sz = @filesize("$dir/$file"); if ($sz) $it['size'] = $sz;
  return [true, $it, $old];
}

/** '&v=<time>' for a photo that has been turned, so the browser fetches the new one. */
function photo_v($it){ return !empty($it['turned']) ? '&v=' . (int)$it['turned'] : ''; }
