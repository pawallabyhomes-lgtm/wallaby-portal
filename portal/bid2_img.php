<?php
// bid2_img.php - pack 3.1: photos go to subs with no location data.
// Drone and camera photos carry GPS (in Exif and in XMP). A sub who downloads one could find the house.
// bid2_img_clean() returns the bytes to send:
//   JPEG: drops Exif, XMP, Photoshop/IPTC, comments, and any extra images glued on after the main one
//         (drone previews carry their own GPS). Keeps the color profile. Keeps which way up the photo is.
//   PNG:  drops eXIf and text chunks (XMP lives in a text chunk).
//   WebP, or a JPEG or PNG laid out in an odd way: drawn again, which keeps the picture and nothing else.
//   null for anything else (PDFs and so on are sent as they are).
//   false when a photo cannot be cleaned; the caller then refuses to send it rather than send the location.
// Nothing on disk changes. The original stays as uploaded.

function bid2_img_clean($path, $ext){
  $ext = strtolower((string)$ext);
  if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) return null;
  $b = @file_get_contents($path);
  if (!is_string($b) || $b === '') return false;
  $o = false;
  if (strncmp($b, "\xFF\xD8", 2) === 0) $o = bid2_img_jpeg($b);
  elseif (strncmp($b, "\x89PNG\r\n\x1A\n", 8) === 0) $o = bid2_img_png($b);
  if ($o === false) $o = bid2_img_redraw($b, $ext);   // odd file: draw it again, which keeps no metadata at all
  return $o;
}

/** Last resort: decode and save again. Keeps the picture, drops everything else. False if it cannot. */
function bid2_img_redraw($b, $ext){
  if (!function_exists('imagecreatefromstring')) return false;
  $im = @imagecreatefromstring($b);
  if (!$im) return false;
  if ($ext === 'webp' && !function_exists('imagewebp')){ imagedestroy($im); return false; }
  ob_start();
  $ok = $ext === 'png' ? @imagepng($im, null, 6) : ($ext === 'webp' ? @imagewebp($im, null, 88) : @imagejpeg($im, null, 90));
  $o = ob_get_clean();
  imagedestroy($im);
  return ($ok && is_string($o) && $o !== '') ? $o : false;
}

/** Which way up: the Exif Orientation value (1 to 8), or 1. */
function bid2_img_orientation($app1){
  if (strncmp($app1, "Exif\0\0", 6) !== 0 || strlen($app1) < 14) return 1;
  $t = substr($app1, 6);
  $le = substr($t, 0, 2) === 'II';
  if (!$le && substr($t, 0, 2) !== 'MM') return 1;
  $u16 = function($o) use ($t, $le){ if ($o + 2 > strlen($t)) return null; $v = unpack($le ? 'v' : 'n', substr($t, $o, 2)); return $v[1]; };
  $u32 = function($o) use ($t, $le){ if ($o + 4 > strlen($t)) return null; $v = unpack($le ? 'V' : 'N', substr($t, $o, 4)); return $v[1]; };
  $ifd = $u32(4); if ($ifd === null) return 1;
  $n = $u16($ifd); if ($n === null || $n > 500) return 1;
  for ($i = 0; $i < $n; $i++){
    $e = $ifd + 2 + $i * 12;
    if ($u16($e) === 0x0112){ $v = $u16($e + 8); return ($v >= 1 && $v <= 8) ? $v : 1; }
  }
  return 1;
}

/** A tiny Exif block holding only the Orientation, so a turned photo still shows the right way up. */
function bid2_img_orient_app1($o){
  $tiff = 'MM' . "\x00\x2A" . pack('N', 8) . pack('n', 1) . pack('nnN', 0x0112, 3, 1) . pack('nn', $o, 0) . pack('N', 0);
  $data = "Exif\0\0" . $tiff;
  return "\xFF\xE1" . pack('n', strlen($data) + 2) . $data;
}

function bid2_img_jpeg($b){
  $len = strlen($b);
  $out = "\xFF\xD8";
  $p = 2; $orient = 1;
  while ($p < $len){
    if ($b[$p] !== "\xFF") return false;
    while ($p < $len && $b[$p] === "\xFF") $p++;   // fill bytes
    if ($p >= $len) return false;
    $m = ord($b[$p]); $p++;
    if ($m === 0xD9) return $out . "\xFF\xD9";      // end before any scan: odd, but complete
    if (($m >= 0xD0 && $m <= 0xD7) || $m === 0x01) { $out .= "\xFF" . chr($m); continue; }   // no length
    if ($p + 2 > $len) return false;
    $sl = unpack('n', substr($b, $p, 2))[1];
    if ($sl < 2 || $p + $sl > $len) return false;
    $seg = substr($b, $p + 2, $sl - 2);
    if ($m === 0xDA){
      // Start of scan: copy the picture data up to the end of THIS image and stop.
      // Inside the picture data a real FF is always followed by 00 or a restart code, so the first FF D9 is the end.
      // (A fill byte before the end marker, FF FF D9, is still found here and stays valid.)
      $q = strpos($b, "\xFF\xD9", $p + $sl);
      if ($q === false) return false;
      $out .= "\xFF\xDA" . substr($b, $p, $q - $p) . "\xFF\xD9";
      if ($orient !== 1){
        // put the tiny Orientation block right after SOI (after JFIF when there is one)
        $ins = 2;
        if (substr($out, 2, 2) === "\xFF\xE0"){ $jl = unpack('n', substr($out, 4, 2))[1]; $ins = 4 + $jl; }
        $out = substr($out, 0, $ins) . bid2_img_orient_app1($orient) . substr($out, $ins);
      }
      return $out;   // anything after this (glued-on previews, trailers) is left behind
    }
    $drop = false;
    if ($m === 0xE1){ $o = bid2_img_orientation($seg); if ($o !== 1) $orient = $o; $drop = true; }   // Exif, XMP, extended XMP
    elseif ($m === 0xE2 && strncmp($seg, "ICC_PROFILE\0", 12) !== 0) $drop = true;                   // MPF (points at the previews) and others
    elseif ($m >= 0xE3 && $m <= 0xED) $drop = true;                                                    // maker blocks, Photoshop/IPTC (APP13)
    elseif ($m === 0xEF || $m === 0xFE) $drop = true;                                                  // vendor block, comments
    if (!$drop) $out .= "\xFF" . chr($m) . substr($b, $p, $sl);
    $p += $sl;
  }
  return false;
}

function bid2_img_png($b){
  $len = strlen($b);
  $out = substr($b, 0, 8);
  $p = 8;
  $drop = ['eXIf', 'tEXt', 'zTXt', 'iTXt', 'tIME'];
  while ($p + 12 <= $len){
    $cl = unpack('N', substr($b, $p, 4))[1];
    $type = substr($b, $p + 4, 4);
    if ($cl > $len - $p - 12) return false;
    $chunk = substr($b, $p, 12 + $cl);
    if (!in_array($type, $drop, true)) $out .= $chunk;
    $p += 12 + $cl;
    if ($type === 'IEND') return $out;
  }
  return false;
}
