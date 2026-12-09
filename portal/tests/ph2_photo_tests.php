<?php
// tests/ph2_photo_tests.php - change PH2 (9 Dec 2026): previews the right way up, the Rotate button, and the
// tool that rebuilds old previews. Run from the portal folder:
//   php tests/ph2_photo_tests.php      Must print PASSED. Makes its own pictures in a temp folder.
// The rebuild-tool part only runs inside a test portal (DATA_DIR under /wallaby-rigs/): it makes a throwaway job.
if (PHP_SAPI !== 'cli'){ http_response_code(404); exit; }   // command line only, never from the web
error_reporting(E_ALL);
ini_set('display_errors', '1');
require_once dirname(__DIR__) . '/lib.php';

$pass = 0; $fail = 0;
function ok($cond, $what){ global $pass, $fail; if ($cond){ $pass++; echo "  ok  $what\n"; } else { $fail++; echo "FAIL  $what\n"; } }
if (!function_exists('imagecreatetruecolor')){ echo "GD is not installed here, skipping\nPASSED\n"; exit(0); }
$tmp = sys_get_temp_dir() . '/wallaby-ph2-' . bin2hex(random_bytes(3));
@mkdir($tmp, 0700, true);

// ---------------------------------------------------------------- helpers
// A stored picture W x H with four corner blocks: red at the top-left (row 0, column 0), green at the top-right
// (row 0, last column), blue at the bottom-left, white elsewhere.
function stored_img($w, $h){
  $im = imagecreatetruecolor($w, $h);
  imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
  $bw = (int)($w / 4); $bh = (int)($h / 4);
  imagefilledrectangle($im, 0, 0, $bw, $bh, imagecolorallocate($im, 230, 20, 20));
  imagefilledrectangle($im, $w - 1 - $bw, 0, $w - 1, $bh, imagecolorallocate($im, 20, 200, 20));
  imagefilledrectangle($im, 0, $h - 1 - $bh, $bw, $h - 1, imagecolorallocate($im, 20, 20, 230));
  return $im;
}
function jpeg_bytes($im, $q = 92){ ob_start(); imagejpeg($im, null, $q); return (string)ob_get_clean(); }
function with_orientation($jpg, $o){ $x = photo_jpeg_exif($jpg); return substr($jpg, 0, $x['ins']) . photo_orient_app1($o) . substr($jpg, $x['ins']); }
// a little-endian Exif block with Make and (optionally) Orientation, the way many phones write it
function app1_le($o, $make = 'TestCam'){
  $mk = $make . "\0"; $n = $o ? 2 : 1;
  $ifd = 8; $dataOff = $ifd + 2 + $n * 12 + 4;
  $t = 'II' . pack('v', 42) . pack('V', $ifd) . pack('v', $n);
  $t .= pack('vvVV', 0x010F, 2, strlen($mk), $dataOff);   // Make, ASCII, at the data offset
  if ($o) $t .= pack('vvV', 0x0112, 3, 1) . pack('vv', $o, 0);
  $t .= pack('V', 0) . $mk;
  $d = "Exif\0\0" . $t;
  return "\xFF\xE1" . pack('n', strlen($d) + 2) . $d;
}
function color_at($im, $x, $y){
  $c = imagecolorat($im, $x, $y); $r = ($c >> 16) & 255; $g = ($c >> 8) & 255; $b = $c & 255;
  if ($r > 160 && $g < 100 && $b < 100) return 'red';
  if ($g > 140 && $r < 100 && $b < 100) return 'green';
  if ($b > 160 && $r < 100 && $g < 100) return 'blue';
  if ($r > 200 && $g > 200 && $b > 200) return 'white';
  return 'other';
}
function corners($im){
  $w = imagesx($im); $h = imagesy($im); $dx = max(1, (int)($w * 0.06)); $dy = max(1, (int)($h * 0.06));
  return ['tl' => color_at($im, $dx, $dy), 'tr' => color_at($im, $w - 1 - $dx, $dy), 'bl' => color_at($im, $dx, $h - 1 - $dy), 'br' => color_at($im, $w - 1 - $dx, $h - 1 - $dy)];
}
function scan_data($jpg){ $p = strpos($jpg, "\xFF\xDA"); return $p === false ? '' : substr($jpg, $p); }   // the picture data, from Start of Scan
// The Exif spec, written out: where row 0 and column 0 of the stored picture show up on screen.
$SPEC = [1 => ['t', 'l'], 2 => ['t', 'r'], 3 => ['b', 'r'], 4 => ['b', 'l'], 5 => ['l', 't'], 6 => ['r', 't'], 7 => ['r', 'b'], 8 => ['l', 'b']];
$OPP = ['t' => 'b', 'b' => 't', 'l' => 'r', 'r' => 'l'];
function corner_of($a, $b){ $v = in_array($a, ['t', 'b'], true) ? $a : $b; $h = in_array($a, ['l', 'r'], true) ? $a : $b; return $v . $h; }

// ---------------------------------------------------------------- 1. turning, as numbers
$cyc = [1]; $o = 1; for ($i = 0; $i < 4; $i++){ $o = photo_turned_cw($o); $cyc[] = $o; }
ok($cyc === [1, 6, 3, 8, 1], 'a quarter turn to the right goes 1, 6, 3, 8, back to 1');
$all = true; foreach (range(1, 8) as $s){ $o = $s; for ($i = 0; $i < 4; $i++) $o = photo_turned_cw($o); if ($o !== $s) $all = false; }
ok($all, 'four turns bring every one of the 8 orientations back to where it started');
$mir = []; foreach ([2, 4, 5, 7] as $s){ $o = $s; $set = [$s]; for ($i = 0; $i < 3; $i++){ $o = photo_turned_cw($o); $set[] = $o; } sort($set); $mir[] = $set; }
ok($mir[0] === [2, 4, 5, 7], 'a mirrored photo stays mirrored when turned (2, 4, 5, 7)');

// ---------------------------------------------------------------- 2. the preview follows the Exif value (checked against the spec)
foreach (range(1, 8) as $o){
  $jpg = with_orientation(jpeg_bytes(stored_img(600, 300)), $o);
  file_put_contents("$tmp/p$o.jpg", $jpg);
  ok(photo_orientation("$tmp/p$o.jpg") === $o, "orientation $o is read back from the file");
  if (function_exists('exif_read_data')){ $ex = @exif_read_data("$tmp/p$o.jpg"); ok((int)($ex['Orientation'] ?? 0) === $o, "PHP's own Exif reader agrees ($o)"); }
  $th = make_thumb($tmp, "p$o.jpg");
  $ti = $th ? @imagecreatefromjpeg("$tmp/$th") : null;
  ok($th === "thumb_p$o.jpg" && $ti, "orientation $o: a preview is made with the usual name");
  if (!$ti) continue;
  $portrait = $o >= 5;
  ok($portrait ? (imagesx($ti) === 240 && imagesy($ti) === 480) : (imagesx($ti) === 480 && imagesy($ti) === 240), "orientation $o: the preview is " . ($portrait ? 'tall (240 x 480)' : 'wide (480 x 240)'));
  [$r0, $c0] = $SPEC[$o];
  $c = corners($ti);
  $wantRed = corner_of($r0, $c0); $wantGreen = corner_of($r0, $OPP[$c0]);
  ok($c[$wantRed] === 'red' && $c[$wantGreen] === 'green', "orientation $o: the corners land where the Exif spec says (red $wantRed, green $wantGreen)");
}
$small = with_orientation(jpeg_bytes(stored_img(300, 150)), 6); file_put_contents("$tmp/small.jpg", $small);
ok(make_thumb($tmp, 'small.jpg') === null, 'a small photo still gets no preview (the browser shows it, already the right way up)');
ob_start(); imagepng(stored_img(600, 300)); file_put_contents("$tmp/plain.png", ob_get_clean());
$pt = make_thumb($tmp, 'plain.png'); $pi = $pt ? imagecreatefromjpeg("$tmp/$pt") : null;
ok($pi && imagesx($pi) === 480 && corners($pi)['tl'] === 'red', 'a PNG preview is made as before');
ok(make_thumb($tmp, 'notes.txt') === null && make_thumb($tmp, 'missing.jpg') === null, 'not a photo, or no file: no preview, no error');
ok(!glob("$tmp/*.tmp"), 'no half-written preview files are left behind');

// ---------------------------------------------------------------- 3. Rotate on a JPEG that has an Orientation value (little-endian, with other data)
$base = jpeg_bytes(stored_img(600, 300));
$x0 = photo_jpeg_exif($base);
$le = substr($base, 0, $x0['ins']) . app1_le(1) . substr($base, $x0['ins']);
file_put_contents("$tmp/le.jpg", $le);
ok(photo_orientation("$tmp/le.jpg") === 1, 'a little-endian Exif block is read (orientation 1)');
[$t1] = photo_turn("$tmp/le.jpg");
$after = file_get_contents("$tmp/le.jpg");
ok($t1 && photo_orientation("$tmp/le.jpg") === 6, 'one turn: orientation 1 becomes 6');
ok(scan_data($after) === scan_data($le) && strlen($after) === strlen($le), 'one turn: the picture data is not touched (same bytes, same size)');
ok(str_contains($after, "TestCam\0"), 'one turn: the other Exif data (the camera name) is kept');
if (function_exists('exif_read_data')){ $ex = @exif_read_data("$tmp/le.jpg"); ok((int)($ex['Orientation'] ?? 0) === 6 && ($ex['Make'] ?? '') === 'TestCam', "PHP's own Exif reader sees 6 and the camera name"); }
photo_turn("$tmp/le.jpg"); photo_turn("$tmp/le.jpg"); photo_turn("$tmp/le.jpg");
ok(file_get_contents("$tmp/le.jpg") === $le, 'four turns give back the very same file, byte for byte');
// the preview after a turn
$tq = photo_thumb($tmp, 'le.jpg', 'thumb_le-x.jpg', true); photo_turn("$tmp/le.jpg"); $tq2 = photo_thumb($tmp, 'le.jpg', 'thumb_le-y.jpg', true);
$a = imagecreatefromjpeg("$tmp/$tq"); $b2 = imagecreatefromjpeg("$tmp/$tq2");
ok(corners($a)['tl'] === 'red' && imagesx($b2) === 240 && corners($b2)['tr'] === 'red', 'after a turn the preview is turned a quarter to the right (red moves from top-left to top-right)');
photo_turn("$tmp/le.jpg"); photo_turn("$tmp/le.jpg"); photo_turn("$tmp/le.jpg");

// big-endian block already turned (6) goes to 3
file_put_contents("$tmp/be.jpg", with_orientation($base, 6));
photo_turn("$tmp/be.jpg");
ok(photo_orientation("$tmp/be.jpg") === 3, 'a big-endian block at 6 becomes 3 (upside down) after one more turn');

// ---------------------------------------------------------------- 4. Rotate on a JPEG with no Exif block at all
file_put_contents("$tmp/plain.jpg", $base);
ok(photo_jpeg_exif($base)['exif'] === false && substr($base, 6, 5) === 'JFIF' . "\0", 'the plain test JPEG has a JFIF block and no Exif block');
[$t2] = photo_turn("$tmp/plain.jpg"); $pj = file_get_contents("$tmp/plain.jpg");
ok($t2 && photo_orientation("$tmp/plain.jpg") === 6, 'no Exif block: a tiny one is added, orientation 6');
ok(scan_data($pj) === scan_data($base) && substr($pj, 6, 5) === "JFIF\0" && strlen($pj) === strlen($base) + strlen(photo_orient_app1(6)), 'no Exif block: the JFIF block stays first and the picture data is the same');
photo_turn("$tmp/plain.jpg"); photo_turn("$tmp/plain.jpg"); photo_turn("$tmp/plain.jpg");
ok(photo_orientation("$tmp/plain.jpg") === 1 && scan_data(file_get_contents("$tmp/plain.jpg")) === scan_data($base), 'four turns: back to 1, the picture data still the same');

// ---------------------------------------------------------------- 5. Rotate on a JPEG whose Exif block has no Orientation value
$noor = substr($base, 0, $x0['ins']) . app1_le(0) . substr($base, $x0['ins']);
file_put_contents("$tmp/noor.jpg", $noor);
ok(photo_orientation("$tmp/noor.jpg") === 1, 'an Exif block with no Orientation reads as 1');
[$t3] = photo_turn("$tmp/noor.jpg"); $nb = file_get_contents("$tmp/noor.jpg");
ok($t3 && photo_orientation("$tmp/noor.jpg") === 6 && scan_data($nb) === scan_data($noor) && str_contains($nb, "TestCam\0"), 'a tiny Orientation block goes in front: orientation 6, the picture data and the camera name are kept');
if (function_exists('exif_read_data')){ $ex = @exif_read_data("$tmp/noor.jpg"); ok((int)($ex['Orientation'] ?? 0) === 6, "PHP's own Exif reader sees 6"); }
photo_turn("$tmp/noor.jpg"); photo_turn("$tmp/noor.jpg"); photo_turn("$tmp/noor.jpg");
ok(photo_orientation("$tmp/noor.jpg") === 1 && scan_data(file_get_contents("$tmp/noor.jpg")) === scan_data($noor), 'four turns: back to 1, picture data the same');
// a JPEG laid out in an unusual way (a stray byte between blocks) is refused, never drawn again
$odd = substr($base, 0, 2) . "\x00" . substr($base, 2); file_put_contents("$tmp/odd.jpg", $odd);
[$t6, $w6] = photo_turn("$tmp/odd.jpg");
ok(!$t6 && str_contains($w6, 'unusual way') && file_get_contents("$tmp/odd.jpg") === $odd, 'a JPEG laid out in an unusual way is refused and left exactly as it was');

// ---------------------------------------------------------------- 6. PNG and WebP are drawn again; a PNG keeps see-through parts
$pn = imagecreatetruecolor(200, 100); imagealphablending($pn, false); imagesavealpha($pn, true);
imagefill($pn, 0, 0, imagecolorallocatealpha($pn, 0, 0, 0, 127));
imagefilledrectangle($pn, 0, 0, 40, 20, imagecolorallocate($pn, 230, 20, 20));
ob_start(); imagepng($pn); file_put_contents("$tmp/clear.png", ob_get_clean());
[$t4] = photo_turn("$tmp/clear.png"); $q = @imagecreatefrompng("$tmp/clear.png");
ok($t4 && $q && imagesx($q) === 100 && imagesy($q) === 200, 'a PNG turns (200 x 100 becomes 100 x 200)');
ok($q && ((imagecolorat($q, 10, 190) >> 24) & 127) === 127 && color_at($q, 90, 5) === 'red', 'the PNG keeps its see-through parts, and red moves to the top-right');
if (function_exists('imagewebp') && function_exists('imagecreatefromwebp')){
  ob_start(); imagewebp(stored_img(200, 100), null, 95); file_put_contents("$tmp/w.webp", ob_get_clean());
  [$t5] = photo_turn("$tmp/w.webp"); $wq = @imagecreatefromwebp("$tmp/w.webp");
  ok($t5 && $wq && imagesx($wq) === 100 && imagesy($wq) === 200, 'a WebP turns');
}
ok(photo_turn("$tmp/nothing.jpg")[0] === false, 'a missing file is refused with a reason');
file_put_contents("$tmp/junk.jpg", 'not a picture');
ok(photo_turn("$tmp/junk.jpg")[0] === false && file_get_contents("$tmp/junk.jpg") === 'not a picture', 'a broken file is refused and left as it was');
ok(!glob("$tmp/*.tmp"), 'no half-written files are left behind after the turns');

// ---------------------------------------------------------------- 7. which items may be turned
ok(photo_item_can_turn(['type' => 'img', 'file' => 'a.jpg']) === '', 'an ordinary photo may be turned');
ok(photo_item_can_turn(['type' => 'img', 'file' => 'a.heic']) !== '', 'a HEIC photo may not (the server cannot draw it)');
ok(photo_item_can_turn(['type' => 'doc', 'file' => 'a.pdf']) !== '', 'a PDF may not');
ok(photo_item_can_turn(['type' => 'img', 'file' => 'a.jpg', 'approval' => ['name' => 'x']]) !== '', 'a photo the client approved stays as it is');
ok(photo_item_can_turn(['type' => 'img', 'file' => 'a.jpg', 'sig_req' => 1]) !== '', 'a photo waiting for approval stays as it is');
ok(photo_item_can_turn(['type' => 'img', 'file' => 'a.jpg', 'sha256' => 'ab']) !== '', 'a photo with a fingerprint stays as it is');
ok(photo_is_preview_name('thumb_a.jpg', 'a.jpg') && !photo_is_preview_name('a.jpg', 'a.jpg') && !photo_is_preview_name('b.jpg', 'a.jpg') && !photo_is_preview_name('thumb_x/../a.jpg', 'a.jpg') && !photo_is_preview_name('', 'a.jpg'), 'a preview name is thumb_..., never the photo itself or a path');

// ---------------------------------------------------------------- 8. the whole Rotate job on one item
file_put_contents("$tmp/job.jpg", with_orientation($base, 1)); $orig = file_get_contents("$tmp/job.jpg");
$t0 = make_thumb($tmp, 'job.jpg');
$it = ['type' => 'img', 'file' => 'job.jpg', 'thumb' => $t0, 'size' => strlen($orig)];
$r = photo_turn_item($tmp, $it);
ok($r[0] === true && $r[2] === $t0 && $r[1]['thumb'] !== $t0 && preg_match('/^thumb_job-t[0-9a-f]{6}\.jpg$/', $r[1]['thumb']), 'Rotate makes a fresh preview under a new name and hands back the old one');
ok(is_file("$tmp/" . $r[1]['thumb']) && imagesx(imagecreatefromjpeg("$tmp/" . $r[1]['thumb'])) === 240, 'the fresh preview is tall now');
ok(!empty($r[1]['turned']) && photo_v($r[1]) === '&v=' . $r[1]['turned'] && photo_v($it) === '', 'the item remembers when it was turned, for a fresh link');
$s2 = photo_turn_item($tmp, ['type' => 'img', 'file' => 'small.jpg']);
ok($s2[0] && !empty($s2[1]['thumb']) && is_file("$tmp/" . $s2[1]['thumb']), 'a small photo gets a preview when turned, so the page shows the new way at once');
ok(photo_turn_item($tmp, ['type' => 'img', 'file' => 'job.jpg', 'approval' => ['x' => 1]])[0] === false, 'Rotate refuses an approved photo');
copy("$tmp/job.jpg", "$tmp/self.jpg"); $sr = photo_turn_item($tmp, ['type' => 'img', 'file' => 'self.jpg', 'thumb' => 'self.jpg']);
ok($sr[0] && $sr[2] === '' && is_file("$tmp/self.jpg"), 'an item whose "preview" is the photo itself: the photo is never handed back to be deleted');
for ($i = 0; $i < 3; $i++) photo_turn("$tmp/job.jpg");
ok(file_get_contents("$tmp/job.jpg") === $orig, 'four presses give back the original photo file');

// ---------------------------------------------------------------- 9. the owner's page has the button and the action
$adm = (string)file_get_contents(dirname(__DIR__) . '/admin.php');
ok(str_contains($adm, "\$act === 'item_rotate'") && str_contains($adm, 'photo_turn_item($rDir, $it)') && str_contains($adm, '$rDone = job_update($job[\'slug\']'), 'admin.php has the Rotate action, all of it under the job lock');
ok(str_contains($adm, "if (sec_is_internal(\$job['sections'][\$sec_i])) require_cap('see_internal');\n        \$rI = "), 'Rotate on an Internal-only folder needs the right to see it, before anything else');
ok(str_contains($adm, 'value="item_rotate"') && str_contains($adm, "photo_item_can_turn(\$it) === ''"), 'the Rotate button shows only on photos that may be turned');
ok(str_contains($adm, "(\$it['file'] ?? '') !== \$rFile"), 'Rotate checks the photo is still the one the page showed (on the newest copy of the job)');
$dm = (string)file_get_contents(dirname(__DIR__) . '/docmove.js');
ok(str_contains($dm, "form.rotf") && str_contains($dm, "svg('turn', 17)"), 'the Documents screen puts Rotate next to Download');

// ---------------------------------------------------------------- 10. the rebuild tool (test portal only)
if (!(defined('PORTAL_PASSCODE') && PORTAL_PASSCODE === 'rig-passcode-2026')){
  echo "  --  the rebuild tool part runs only inside a test portal\n";
} else {
  $slug = 'ph2-tool-test-' . bin2hex(random_bytes(2));
  $jd = DATA_DIR . "/$slug/files"; @mkdir($jd, 0755, true);
  // a sideways photo with an OLD sideways preview (as made before PH2), an upright one, a small sideways one
  file_put_contents("$jd/side.jpg", with_orientation($base, 6));
  $old = imagecreatetruecolor(480, 240); imagecopyresampled($old, stored_img(600, 300), 0, 0, 0, 0, 480, 240, 600, 300);
  imagejpeg($old, "$jd/thumb_side.jpg", 78); $oldSha = hash_file('sha256', "$jd/thumb_side.jpg");
  file_put_contents("$jd/up.jpg", with_orientation($base, 1)); make_thumb($jd, 'up.jpg'); $upSha = hash_file('sha256', "$jd/thumb_up.jpg");
  file_put_contents("$jd/tiny.jpg", $small);
  // the same photo on two items, and an item whose "preview" is the photo itself
  file_put_contents("$jd/twice.jpg", with_orientation($base, 8)); imagejpeg($old, "$jd/thumb_twice.jpg", 78); $twiceSha = hash_file('sha256', "$jd/thumb_twice.jpg");
  file_put_contents("$jd/selfie.jpg", with_orientation($base, 6)); $selfSha = hash_file('sha256', "$jd/selfie.jpg");
  $photoSha = hash_file('sha256', "$jd/side.jpg");
  save_job(['slug' => $slug, 'name' => 'Test job', 'sections' => [['id' => 's1', 'name' => 'Photos', 'items' => [
    ['type' => 'img', 'file' => 'side.jpg', 'thumb' => 'thumb_side.jpg'],
    ['type' => 'img', 'file' => 'up.jpg', 'thumb' => 'thumb_up.jpg'],
    ['type' => 'img', 'file' => 'tiny.jpg'],
    ['type' => 'img', 'file' => 'twice.jpg', 'thumb' => 'thumb_twice.jpg'],
    ['type' => 'img', 'file' => 'twice.jpg', 'thumb' => 'thumb_twice.jpg'],
    ['type' => 'img', 'file' => 'selfie.jpg', 'thumb' => 'selfie.jpg'],
  ]]]]);
  $jsonSha = hash_file('sha256', DATA_DIR . "/$slug/job.json");
  $tool = escapeshellarg(dirname(__DIR__) . '/tools/ph2_rebuild_previews.php');
  $run = function($a) use ($tool){ exec('php -d opcache.enable=0 ' . $tool . ' ' . $a . ' 2>&1', $o, $c); return [$c, implode("\n", $o)]; };
  [$c, $out] = $run('');
  ok($c === 0 && str_contains($out, 'Mode: CHECK ONLY') && preg_match('/Previews to rebuild: 2\b/', $out), 'tool, check only: finds the two old sideways previews (the shared one once, never the photo-as-preview)');
  ok(hash_file('sha256', "$jd/thumb_side.jpg") === $oldSha, 'tool, check only: changes nothing');
  ok(!str_contains($out, $slug) && !str_contains($out, 'side.jpg'), 'tool: prints no job name and no file name');
  [$c, $out] = $run('--go');
  ok($c === 2 && str_contains($out, 'REFUSED') && hash_file('sha256', "$jd/thumb_side.jpg") === $oldSha, 'tool: --go without a backup folder is refused, nothing changed');
  [$c, $out] = $run('--go --backup=' . escapeshellarg(dirname(__DIR__) . '/data/bk-' . bin2hex(random_bytes(2))));
  ok($c === 2 && str_contains($out, 'outside the portal folder'), 'tool: a backup folder inside the portal is refused');
  $bk = "$tmp/backup-ph2";
  [$c, $out] = $run('--go --backup=' . escapeshellarg($bk));
  $ni = @imagecreatefromjpeg("$jd/thumb_side.jpg");
  ok($c === 0 && str_contains($out, 'REBUILT 2') && $ni && imagesx($ni) === 240 && corners($ni)['tr'] === 'red', 'tool: rebuilds them tall, with red where the spec says');
  ok(hash_file('sha256', "$jd/selfie.jpg") === $selfSha, 'tool: a photo listed as its own preview is never overwritten');
  ok(hash_file('sha256', "$jd/thumb_up.jpg") === $upSha && hash_file('sha256', "$jd/side.jpg") === $photoSha && hash_file('sha256', DATA_DIR . "/$slug/job.json") === $jsonSha && !is_file("$jd/thumb_tiny.jpg"), 'tool: the upright preview, the photo, the small photo and job.json are untouched');
  ok(is_file("$bk/MANIFEST.tsv") && count(file("$bk/MANIFEST.tsv")) === 2 && (fileperms($bk) & 0777) === 0700, 'tool: the old previews are in the backup, each once (folder only the owner can open)');
  [$c, $out] = $run('--go --backup=' . escapeshellarg($bk));
  ok($c === 2 && str_contains($out, 'already exists'), 'tool: the same backup folder twice is refused');
  [$c, $out] = $run('');
  ok(preg_match('/Previews to rebuild: 0\b/', $out) && preg_match('/Already right: (\d+)\b/', $out, $ar) && (int)$ar[1] >= 2, 'tool: a second check finds nothing left to do');
  [$c, $out] = $run('--undo=' . escapeshellarg($bk));
  ok($c === 0 && str_contains($out, 'UNDONE. 2 put back') && hash_file('sha256', "$jd/thumb_side.jpg") === $oldSha && hash_file('sha256', "$jd/thumb_twice.jpg") === $twiceSha, 'tool: --undo puts the old previews back, byte for byte');
  // the crew screens show the photo's current preview after a Rotate
  if (function_exists('wk_photo_url')){
    $j0 = load_job($slug); $rr = photo_turn_item($jd, $j0['sections'][0]['items'][1]); $j0['sections'][0]['items'][1] = $rr[1]; save_job($j0);
    $u = wk_photo_url($slug, ['file' => 'up.jpg', 'thumb' => 'thumb_up.jpg', 'sec' => 's1'], true);
    ok($rr[0] && str_contains($u, rawurlencode($rr[1]['thumb'])) && !str_contains($u, 'thumb_up.jpg'), 'the crew screens show the new preview after a Rotate (not the old name the crew record kept)');
    ok(str_contains(wk_photo_url($slug, ['file' => 'up.jpg', 'thumb' => 'thumb_up.jpg', 'sec' => 's1']), '&v='), 'and the full photo link there is fetched fresh');
  }
  // clean up the throwaway job
  foreach (glob("$jd/*") as $f) @unlink($f); @rmdir($jd);
  foreach (glob(DATA_DIR . "/$slug/*") as $f) @unlink($f); @rmdir(DATA_DIR . "/$slug");
  foreach (glob("$bk/files/*") as $f) @unlink($f); @rmdir("$bk/files"); @unlink("$bk/MANIFEST.tsv"); @rmdir($bk);
}

foreach (glob("$tmp/*") as $f) @unlink($f); @rmdir($tmp);
echo "\n$pass passed, $fail failed\n", $fail ? "FAILED\n" : "PASSED\n";
exit($fail ? 1 : 0);
