<?php
// tests/bid2_img_tests.php - pack 3.1: photos sent to subs carry no location. Run from the portal folder:
//   php tests/bid2_img_tests.php      Must print PASSED. Makes its own pictures in a temp folder.
if (PHP_SAPI !== 'cli'){ http_response_code(404); exit; }   // command line only, never from the web
error_reporting(E_ALL);
ini_set('display_errors', '1');
require_once dirname(__DIR__) . '/bid2_img.php';

$pass = 0; $fail = 0;
function ok($cond, $what){ global $pass, $fail; if ($cond){ $pass++; echo "  ok  $what\n"; } else { $fail++; echo "FAIL  $what\n"; } }
$tmp = sys_get_temp_dir() . '/wallaby-imgtest-' . bin2hex(random_bytes(3));
@mkdir($tmp, 0700, true);

if (!function_exists('imagecreatetruecolor')){ echo "GD is not installed here, skipping\nPASSED\n"; exit(0); }
$im = imagecreatetruecolor(64, 40);
imagefilledrectangle($im, 0, 0, 31, 39, imagecolorallocate($im, 200, 120, 40));
imagefilledrectangle($im, 32, 0, 63, 39, imagecolorallocate($im, 30, 60, 200));
ob_start(); imagejpeg($im, null, 90); $jpg = ob_get_clean();
ob_start(); imagejpeg(imagescale($im, 16, 10), null, 80); $preview = ob_get_clean();
ob_start(); imagepng($im); $png = ob_get_clean();

// Exif with Make, Orientation 6 and a GPS block (big-endian)
$gpsIfd = pack('n', 4)
  . pack('nnN', 1, 2, 2) . "N\0\0\0"
  . pack('nnNN', 2, 5, 3, 0)          // offset patched below
  . pack('nnN', 3, 2, 2) . "W\0\0\0"
  . pack('nnNN', 4, 5, 3, 0)
  . pack('N', 0);
$ifd0Count = 3; $ifd0Len = 2 + $ifd0Count * 12 + 4;
$makeOff = 8 + $ifd0Len; $gpsOff = $makeOff + 4;
$latOff = $gpsOff + strlen($gpsIfd); $lonOff = $latOff + 24;
$gpsIfd = substr_replace($gpsIfd, pack('N', $latOff), 2 + 12 + 8, 4);
$gpsIfd = substr_replace($gpsIfd, pack('N', $lonOff), 2 + 36 + 8, 4);
$ifd0 = pack('n', $ifd0Count) . pack('nnNN', 0x010F, 2, 4, $makeOff) . pack('nnNnn', 0x0112, 3, 1, 6, 0) . pack('nnNN', 0x8825, 4, 1, $gpsOff) . pack('N', 0);
$rat = fn($a, $b, $c) => pack('NNNNNN', $a, 1, $b, 1, $c, 1);
$tiff = 'MM' . "\x00\x2A" . pack('N', 8) . $ifd0 . "DJI\0" . $gpsIfd . $rat(35, 51, 47) . $rat(86, 39, 47);
$exif = "Exif\0\0" . $tiff;
$seg = fn($m, $d) => "\xFF" . chr($m) . pack('n', strlen($d) + 2) . $d;
$xmp = "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta><rdf:Description drone-dji:GpsLatitude=\"35.863\" drone-dji:GpsLongitude=\"-86.663\"/></x:xmpmeta>";
$drone = "\xFF\xD8" . $seg(0xE1, $exif) . $seg(0xE1, $xmp) . $seg(0xE2, "MPF\0MM\0*" . str_repeat("\0", 12)) . $seg(0xED, "Photoshop 3.0\0 4821 Mason") . $seg(0xFE, 'GPS 35.863 Mason')
       . substr($jpg, 2) . $preview . 'trailing junk';
file_put_contents("$tmp/drone.jpg", $drone);

echo "-- jpeg from a drone\n";
ok(!function_exists('exif_read_data') || isset((@exif_read_data("$tmp/drone.jpg") ?: [])['GPSLatitude']), 'the test photo really has GPS');
$o = bid2_img_clean("$tmp/drone.jpg", 'jpg');
ok(is_string($o), 'cleaned');
ok(!preg_match('/GPS|Gps|xmpmeta|Mason|4821|DJI|MPF|Photoshop|trailing/', (string)$o), 'no GPS, XMP, maker, MPF, Photoshop, comments or trailing data left');
ok(substr_count((string)$o, "\xFF\xD8") === 1, 'the glued-on preview (with its own GPS) is gone');
$sz = @getimagesizefromstring((string)$o);
ok($sz && $sz[0] === 64 && $sz[1] === 40, 'still the same 64 x 40 picture');
ok(@imagecreatefromstring((string)$o) !== false, 'still opens');
file_put_contents("$tmp/clean.jpg", $o);
$ex = function_exists('exif_read_data') ? @exif_read_data("$tmp/clean.jpg") : null;
ok(!function_exists('exif_read_data') || (($ex['Orientation'] ?? 0) === 6 && !isset($ex['GPSLatitude']) && !isset($ex['Make'])), 'keeps which way up (6), nothing else');
ok(bid2_img_orientation($exif) === 6, 'reads the orientation');

echo "-- plain jpeg, png, other files\n";
file_put_contents("$tmp/plain.jpg", $jpg);
$p = bid2_img_clean("$tmp/plain.jpg", 'jpeg');
ok(is_string($p) && @getimagesizefromstring($p)[0] === 64 && !str_contains($p, 'Exif'), 'a photo with nothing to remove still works and gets no Exif');
$pngX = substr($png, 0, 33) . pack('N', 9) . 'tEXt' . "GPS\0Mason" . pack('N', crc32('tEXtGPS' . "\0" . 'Mason')) . substr($png, 33);
file_put_contents("$tmp/shot.png", $pngX);
$q = bid2_img_clean("$tmp/shot.png", 'png');
ok(is_string($q) && !str_contains($q, 'Mason') && @getimagesizefromstring($q)[0] === 64, 'png text chunks dropped, picture kept');
file_put_contents("$tmp/plan.pdf", "%PDF-1.4 plan");
ok(bid2_img_clean("$tmp/plan.pdf", 'pdf') === null, 'a PDF is sent as it is');
file_put_contents("$tmp/fake.jpg", "not a picture");
ok(bid2_img_clean("$tmp/fake.jpg", 'jpg') === false, 'a broken photo is refused, never sent raw');

echo "-- bfile.php\n";
$bf = (string)@file_get_contents(dirname(__DIR__) . '/bfile.php');
ok(str_contains($bf, 'bid2_img_clean('), 'bfile.php cleans photos before sending');

foreach (glob("$tmp/*") as $f) @unlink($f); @rmdir($tmp);
echo "\n$pass passed, $fail failed\n", $fail ? "FAILED\n" : "PASSED\n";
exit($fail ? 1 : 0);
