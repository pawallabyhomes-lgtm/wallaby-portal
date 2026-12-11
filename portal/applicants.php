<?php
// applicants.php - Job applicants board + list + one-applicant review (pack v1.8, 2026-09-11).
// Applications from wallabyhomes.com/careers land here through intake.php (kind=applicant).
// The point of this screen: watch six short video answers in one place and decide in six minutes.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/applicant_lib.php';
require_admin();
require_cap('applicants');

$csrf = csrf_token();
$flash = $_SESSION['wp_flash'] ?? ''; unset($_SESSION['wp_flash']);
$ok = function($m){ $_SESSION['wp_flash'] = $m; };
$self = 'applicants.php';
$view = (($_GET['view'] ?? '') === 'list') ? 'list' : 'board';
$id = (string)($_GET['id'] ?? '');
$q = trim((string)($_GET['q'] ?? ''));

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'){
  csrf_check();
  $act = (string)($_POST['act'] ?? '');

  if ($act === 'applicant_create'){
    $rsIn = $_POST['role_slug'] ?? '';
    $newJob = (is_string($rsIn) && isset(APPLICANT_ROLE_TEXT[$rsIn])) ? $rsIn : APPLICANT_QSET_DEFAULT;   // IV1
    $A = applicant_create([
      'name' => $_POST['name'] ?? '',
      'email' => $_POST['email'] ?? '',
      'phone' => $_POST['phone'] ?? '',
      'years' => $_POST['years'] ?? '',
      'trades' => $_POST['trades'] ?? '',
      'truck' => $_POST['truck'] ?? '',
      'lang' => $_POST['lang'] ?? 'en',
      'message' => $_POST['message'] ?? '',
      // IV1: the job decides the interview questions
      'role_slug' => $newJob,
      'role' => APPLICANT_ROLE_TEXT[$newJob]['name'],
      'source' => 'Office',
      'source_detail' => 'Manual entry',
    ], ['source_side'=>'office', 'notify'=>false]);
    if ($A){ $ok('Applicant ' . $A['id'] . ' added. Send them the video link.'); header('Location: ' . $self . '?id=' . rawurlencode($A['id'])); exit; }
    $ok('Could not add the applicant.'); header('Location: ' . $self); exit;
  }

  $a = load_applicant((string)($_POST['id'] ?? ''));
  if (!$a || !applicant_can_see($a)){ $ok('Applicant not found.'); header('Location: ' . $self); exit; }

  if ($act === 'applicant_save'){
    $a['contact']['name'] = trim(mb_substr((string)($_POST['name'] ?? ''), 0, 120));
    $a['contact']['email'] = trim(mb_substr((string)($_POST['email'] ?? ''), 0, 160));
    $a['contact']['phone'] = trim(mb_substr((string)($_POST['phone'] ?? ''), 0, 40));
    $a['years'] = trim(mb_substr((string)($_POST['years'] ?? ''), 0, 60));
    $a['trades'] = trim(mb_substr((string)($_POST['trades'] ?? ''), 0, 300));
    $a['truck'] = trim(mb_substr((string)($_POST['truck'] ?? ''), 0, 40));
    $a['physical'] = trim(mb_substr((string)($_POST['physical'] ?? ''), 0, 40));
    $a['work_link'] = trim(mb_substr((string)($_POST['work_link'] ?? ''), 0, 300));
    $a['crew'] = trim(mb_substr((string)($_POST['crew'] ?? ''), 0, 400));
    $a['rating'] = max(0, min(5, (int)($_POST['rating'] ?? 0)));
    $a['assigned_to'] = trim(mb_substr((string)($_POST['assigned_to'] ?? ''), 0, 120));
    $a['notes'] = trim(mb_substr((string)($_POST['notes'] ?? ''), 0, 4000));
    // References: name / phone / job / called / note, two of them.
    $refs = [];
    for ($i = 0; $i < 4; $i++){
      $rn = trim(mb_substr((string)($_POST['ref_name'][$i] ?? ''), 0, 120));
      $rp = trim(mb_substr((string)($_POST['ref_phone'][$i] ?? ''), 0, 40));
      $rj = trim(mb_substr((string)($_POST['ref_job'][$i] ?? ''), 0, 160));
      $rnote = trim(mb_substr((string)($_POST['ref_note'][$i] ?? ''), 0, 400));
      if ($rn === '' && $rp === '' && $rnote === '') continue;
      $refs[] = ['name'=>$rn, 'phone'=>$rp, 'job'=>$rj, 'called'=>!empty($_POST['ref_called'][$i]), 'note'=>$rnote];
    }
    $a['refs'] = $refs;
    if (!empty($_POST['note_line'])) applicant_log($a, 'note', trim(mb_substr((string)$_POST['note_line'], 0, 500)), 'office');
    save_applicant($a); $ok('Applicant saved.');
    header('Location: ' . $self . '?id=' . rawurlencode($a['id'])); exit;
  }

  if ($act === 'applicant_stage'){
    $stage = (string)($_POST['stage'] ?? '');
    $reason = (string)($_POST['pass_reason'] ?? '');
    if (applicant_set_stage($a, $stage, $reason)){ save_applicant($a); $ok('Stage updated.'); }
    else $ok('That stage is not valid.');
    header('Location: ' . $self . '?id=' . rawurlencode($a['id'])); exit;
  }

  if ($act === 'applicant_resend'){
    applicant_invite($a);
    $last = '';
    foreach (array_reverse($a['activity'] ?? []) as $ln){
      if (in_array($ln['type'] ?? '', ['sms','email'], true)){ $last = $ln['text']; break; }
    }
    $ok('Link sent again. ' . $last);
    header('Location: ' . $self . '?id=' . rawurlencode($a['id'])); exit;
  }

  if ($act === 'applicant_newlink'){
    $a['token'] = bin2hex(random_bytes(6));
    $a['code'] = applicant_new_code();   // IV1: the short link is the one they have, so it changes too
    $a['token_exp'] = time() + APPLICANT_TOKEN_DAYS * 86400;
    applicant_remember_token($a);
    applicant_log($a, 'link', 'You issued a fresh video link (the old one stopped working).', 'office');
    save_applicant($a);
    $ok('New video link made. The old one no longer works.');
    header('Location: ' . $self . '?id=' . rawurlencode($a['id'])); exit;
  }

  if ($act === 'applicant_upload'){
    $n = 0;
    $tag = in_array($_POST['tag'] ?? '', ['work','licence','resume','other'], true) ? $_POST['tag'] : 'other';
    if (!empty($_FILES['docs']) && is_array($_FILES['docs']['name'] ?? null)){
      foreach ($_FILES['docs']['name'] as $i => $nm){
        if (($_FILES['docs']['error'][$i] ?? 1) !== UPLOAD_ERR_OK) continue;
        $tmp = $_FILES['docs']['tmp_name'][$i];
        if (!is_uploaded_file($tmp) || (int)$_FILES['docs']['size'][$i] > 25 * 1024 * 1024) continue;
        $mime = function_exists('mime_content_type') ? (string)@mime_content_type($tmp) : 'application/octet-stream';
        if (applicant_store_file($a, ['name'=>(string)$nm, 'mime'=>$mime, 'path'=>$tmp, 'tag'=>$tag])) $n++;
      }
    }
    if ($n){ applicant_log($a, 'file', 'You added ' . $n . ' file' . ($n === 1 ? '' : 's') . ' (' . $tag . ').', 'office'); save_applicant($a); $ok($n . ' file' . ($n === 1 ? '' : 's') . ' added.'); }
    else $ok('No file was added. Images and PDF up to 25 MB.');
    header('Location: ' . $self . '?id=' . rawurlencode($a['id'])); exit;
  }

  if ($act === 'applicant_delete'){
    if (!user_can('delete_job')){ $ok('Only the owner can delete an applicant.'); }
    else { applicant_soft_delete($a['id']); $ok('Applicant moved to trash.'); header('Location: ' . $self); exit; }
    header('Location: ' . $self . '?id=' . rawurlencode($a['id'])); exit;
  }

  header('Location: ' . $self); exit;
}

// Housekeeping runs on a board load: videos of passed applicants older than the keep window go.
applicant_prune_videos();

$list = applicants_visible();
if ($q !== ''){
  $ql = mb_strtolower($q);
  $list = array_values(array_filter($list, function($A) use ($ql){
    $hay = mb_strtolower(implode(' ', [
      $A['contact']['name'] ?? '', $A['contact']['email'] ?? '', $A['contact']['phone'] ?? '',
      $A['trades'] ?? '', $A['years'] ?? '', $A['role'] ?? '', $A['crew'] ?? '',
    ]));
    return strpos($hay, $ql) !== false;
  }));
}
$counts = applicant_counts_by_stage($list);
$open = null;
if ($id !== ''){
  $open = load_applicant($id);
  if (!$open || !applicant_can_see($open)) $open = null;
}
$TOTALQ = applicant_question_count();

portal_simple_head('Applicants');
portal_nav('applicants');
?>
<style>
main{max-width:1180px}
button:not(.logout),.btn{background:var(--forest)!important;color:var(--ivory)!important}   /* v2.0: leave the nav's Log out alone */
button.ghost:not(.logout),.btn.ghost{background:transparent!important;color:var(--forest)!important;border:1px solid var(--line)}
button.danger{background:#fff!important;color:var(--red)!important;border:1px solid #dcb4ac}
.hero{display:flex;justify-content:space-between;align-items:flex-end;gap:14px;flex-wrap:wrap;margin:18px 0 12px}
.hero h1{font-family:'Cormorant Garamond',serif;font-size:30px;color:var(--forest);margin:0}
.hero .intro{color:var(--muted);font-size:14px;max-width:60ch;margin-top:4px}
.tabs a{display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:999px;border:1px solid var(--line);background:#fff;text-decoration:none;color:var(--ink);font-size:14px;min-height:40px}
.tabs a.on{background:var(--forest);color:var(--ivory);border-color:var(--forest)}
.counts{display:flex;gap:8px;flex-wrap:wrap;margin:0 0 14px;align-items:center}
.counts span{display:inline-flex;gap:6px;align-items:center;background:#fff;border:1px solid var(--line);border-radius:999px;padding:6px 12px;font-size:13px}
.counts b{font-family:'Cormorant Garamond',serif;font-size:18px;color:var(--forest)}
.counts form{margin:0 0 0 auto}
.counts input[type=search]{border:1px solid var(--line);border-radius:999px;padding:7px 12px;font:inherit;font-size:13px;background:#fff;min-width:200px}
.board{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;align-items:start}
.col{background:#fff;border:1px solid var(--line);border-radius:12px;padding:10px;min-height:120px}
.col h3{font-size:14px;margin:0 0 8px;display:flex;justify-content:space-between;gap:8px}
.col h3 .n{font-family:Jost,sans-serif;font-size:12px;background:var(--sand);border-radius:999px;padding:2px 8px;color:var(--muted)}
.tile{display:block;text-decoration:none;color:var(--ink);border:1px solid #f0ece2;border-radius:10px;padding:10px;margin:0 0 8px;background:var(--paper)}
.tile:hover{border-color:var(--forest)}
.tile .nm{font-weight:600;color:var(--forest);font-size:14.5px}
.tile .m{color:var(--muted);font-size:12.5px;margin-top:3px}
.tile.ready{border-left:4px solid var(--forest)}
.tile.dupe{opacity:.85}
.tags{margin-top:6px}
.tags span{display:inline-block;border-radius:4px;font-size:10px;letter-spacing:.05em;text-transform:uppercase;padding:2px 6px;margin:2px 4px 0 0;background:var(--sand);color:var(--muted)}
.tags span.vid{background:#e6efe6;color:#2c6437}
.tags span.truck{background:#f3e3c3;color:#7a5a25}
.tags span.no{background:#f8ecea;color:#7c2d21}
.tags span.es{background:#fff;border:1px solid #b08850;color:#7a5a25}
table.list{width:100%;border-collapse:collapse;font-size:14px;background:#fff;border:1px solid var(--line);border-radius:12px;overflow:hidden}
table.list th,table.list td{padding:10px 12px;border-top:1px solid #f0ece2;text-align:left;vertical-align:top}
table.list th{background:var(--sand);font-size:11px;letter-spacing:.04em;text-transform:uppercase;color:var(--muted);border-top:0}
table.list a{color:var(--forest);font-weight:600;text-decoration:none}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.grid3{display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px}
@media(max-width:720px){.grid2,.grid3{grid-template-columns:1fr}}
.pill{display:inline-block;border-radius:999px;font-size:11px;padding:2px 8px;background:var(--sand);color:var(--muted);margin-left:6px}
.pill.red{background:#f8ecea;color:#7c2d21}
.pill.gold{background:#f3e3c3;color:#7a5a25}
.pill.green{background:#e6efe6;color:#2c6437}
.vids{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:12px;margin:6px 0 4px}
.vid{border:1px solid var(--line);border-radius:11px;overflow:hidden;background:#fff}
.vid video{display:block;width:100%;max-width:100%;aspect-ratio:16/10;background:#14170f;object-fit:cover}
.vid .cap{padding:9px 11px}
.vid .qn{font-size:10.5px;letter-spacing:.12em;text-transform:uppercase;color:#b08850;font-weight:600}
.vid .qt{font-size:13px;color:var(--muted);line-height:1.4;margin-top:3px}
.vid .mt{font-size:11.5px;color:var(--muted);margin-top:5px}
.vid.missing{border-style:dashed;background:var(--paper)}
.vid.missing .box{aspect-ratio:16/10;display:grid;place-items:center;color:var(--muted);font-size:13px;text-align:center;padding:12px}
.linkbox{display:flex;gap:8px;flex-wrap:wrap;align-items:center;background:var(--paper);border:1px solid var(--line);border-radius:10px;padding:10px 12px;font-size:13px}
.linkbox code{font-family:ui-monospace,Menlo,Consolas,monospace;font-size:12.5px;word-break:break-all;color:var(--forest)}
.refrow{background:var(--paper);border:1px solid var(--line);border-radius:10px;padding:11px;margin-bottom:9px}
.refrow .rn{font-size:10.5px;letter-spacing:.11em;text-transform:uppercase;color:#b08850;font-weight:600;margin-bottom:6px}
.actrow{padding:8px 0;border-top:1px solid #f0ece2;font-size:14px}
.side{display:inline-block;font-size:10.5px;letter-spacing:.06em;text-transform:uppercase;border-radius:4px;padding:1px 6px;margin-right:6px}
.side.applicant{background:#f3e3c3;color:#7a5a25}.side.office{background:#e6efe6;color:#2c6437}.side.system{background:#f2efe8;color:#6b6f64}
.photo{display:inline-block;margin:4px 8px 4px 0}
.photo img{max-width:140px;max-height:100px;border-radius:8px;border:1px solid var(--line)}
.stars{color:#b08850;letter-spacing:2px}
.note{background:var(--paper);border-left:2px solid #b08850;border-radius:0 8px 8px 0;padding:10px 12px;font-size:13.5px}
.storage{font-size:12.5px;color:var(--muted);margin-top:16px}
</style>
<main>
  <div class="hero">
    <div>
      <h1>Applicants</h1>
      <div class="intro">Job applications from the careers page, with their video answers. Watch, rate, and move them along. The <b>Video in</b> column is the one worth your morning.</div>
    </div>
    <div class="tabs">
      <a href="<?=$self?>?view=board" class="<?=$view==='board'?'on':''?>">Board</a>
      <a href="<?=$self?>?view=list" class="<?=$view==='list'?'on':''?>">List</a>
      <a href="<?=$self?>#new">Add by hand</a>
    </div>
  </div>

  <?php if ($flash) echo '<div class="flash">'.esc($flash).'</div>'; ?>

  <div class="counts">
    <?php foreach (APPLICANT_STAGES as $st){ if (!$counts[$st] && in_array($st, ['passed'], true)) continue; ?>
      <span><b><?=$counts[$st]?></b> <?=esc(applicant_stage_label($st))?></span>
    <?php } ?>
    <form method="get"><input type="hidden" name="view" value="<?=esc($view)?>"><input type="search" name="q" value="<?=esc($q)?>" placeholder="Search name, trade, crew"></form>
  </div>

<?php if ($open){
  $nVid = applicant_video_count($open);
  applicant_ensure_code($open);
  $vlink = applicant_short_url($open);
  $qs = applicant_questions($open['lang'] ?? 'en', $open);
  $TOTALQ = applicant_question_count($open);   // IV1: this applicant's own questions
?>
  <div class="card">
    <h3><?=esc($open['contact']['name'] !== '' ? $open['contact']['name'] : 'Applicant')?>
      <span class="pill"><?=esc(applicant_stage_label($open['stage'] ?? 'new'))?></span>
      <span class="pill <?=$nVid >= $TOTALQ ? 'green' : ($nVid ? 'gold' : '')?>">video <?=$nVid?>/<?=$TOTALQ?></span>
      <?php if ($open['truck'] !== '' && !applicant_yes($open['truck'])) echo '<span class="pill red">no truck</span>'; ?>
      <?php if (($open['lang'] ?? 'en') === 'es') echo '<span class="pill gold">Spanish</span>'; ?>
      <?php if (!empty($open['dupe_of'])) echo '<span class="pill red">dupe of '.esc($open['dupe_of']).'</span>'; ?>
      <?php if ((int)($open['rating'] ?? 0) > 0) echo '<span class="stars">'.str_repeat('&#9733;', (int)$open['rating']).'</span>'; ?>
    </h3>
    <div class="m" style="color:var(--muted);font-size:13px;margin:-4px 0 14px">
      <?=esc($open['id'])?>
      &middot; <?=esc($open['role'] ?? '')?>
      &middot; applied <?=esc(date('M j, Y g:i A', (int)$open['created']))?>
      &middot; source <?=esc($open['source'] ?: '-')?><?php if (preg_match('/found via (.+)$/', (string)($open['source_detail'] ?? ''), $fv)) echo ' &middot; found via <b>' . esc($fv[1]) . '</b>'; ?>
    </div>

    <!-- THE VIDEOS. This is what the screen is for. -->
    <h4 style="margin:0 0 8px">The interview</h4>
    <div class="vids">
      <?php foreach ($qs as $qrow){
        $v = applicant_video_for($open, $qrow['n']); ?>
        <div class="vid<?= $v ? '' : ' missing' ?>">
          <?php if ($v){ ?>
            <video controls preload="metadata" playsinline
              src="applicant_file.php?id=<?=rawurlencode($open['id'])?>&amp;f=<?=rawurlencode((string)$v['file'])?>"></video>
          <?php } else { ?>
            <div class="box">Not recorded yet</div>
          <?php } ?>
          <div class="cap">
            <div class="qn">Question <?=$qrow['n']?></div>
            <div class="qt"><?=esc($qrow['short'])?></div>
            <?php if ($v){ ?>
              <div class="mt"><?= (int)$v['secs'] ? esc(floor($v['secs']/60) . ':' . str_pad((string)($v['secs']%60), 2, '0', STR_PAD_LEFT)) : '' ?>
                <?= (int)$v['bytes'] ? ' &middot; ' . esc(round($v['bytes']/1048576, 1)) . ' MB' : '' ?>
                &middot; <?=esc(date('M j, g:i A', (int)$v['ts']))?></div>
            <?php } ?>
          </div>
        </div>
      <?php } ?>
    </div>

    <?php if ($nVid < $TOTALQ){ ?>
      <div class="linkbox" style="margin:10px 0 4px">
        <span>Their link (already emailed and texted):</span>
        <code id="vlink"><?=esc($vlink)?></code>
        <form method="post" style="display:inline;margin:0">
          <input type="hidden" name="csrf" value="<?=esc($csrf)?>">
          <input type="hidden" name="act" value="applicant_resend">
          <input type="hidden" name="id" value="<?=esc($open['id'])?>">
          <button type="submit">Send again</button>
        </form>
        <button type="button" class="ghost" onclick="navigator.clipboard&amp;&amp;navigator.clipboard.writeText(document.getElementById('vlink').textContent).then(()=>{this.textContent='Copied'})">Copy</button>
        <?php if ($open['contact']['phone'] !== ''){ ?>
          <a class="btn ghost" href="sms:<?=esc(preg_replace('/[^0-9+]/', '', $open['contact']['phone']))?>?body=<?=rawurlencode('Wallaby Homes: here is your video interview link, ' . applicant_minutes_text($open, 'en') . ' from your phone. ' . $vlink)?>">Text it</a>
        <?php } ?>
        <form method="post" style="display:inline;margin:0">
          <input type="hidden" name="csrf" value="<?=esc($csrf)?>">
          <input type="hidden" name="act" value="applicant_newlink">
          <input type="hidden" name="id" value="<?=esc($open['id'])?>">
          <button type="submit" class="ghost" onclick="return confirm('Make a new link? The one they already have will stop working.')">New link</button>
        </form>
        <span style="color:var(--muted)">expires <?=esc(date('M j', (int)($open['token_exp'] ?? 0)))?></span>
      </div>
    <?php } ?>

    <!-- What they typed -->
    <form method="post" style="margin-top:18px">
      <input type="hidden" name="csrf" value="<?=esc($csrf)?>">
      <input type="hidden" name="act" value="applicant_save">
      <input type="hidden" name="id" value="<?=esc($open['id'])?>">
      <h4 style="margin:0 0 8px">From the form</h4>
      <div class="grid3">
        <div><label>Name</label><input type="text" name="name" value="<?=esc($open['contact']['name'] ?? '')?>"></div>
        <div><label>Phone</label><input type="text" name="phone" value="<?=esc($open['contact']['phone'] ?? '')?>"></div>
        <div><label>Email</label><input type="email" name="email" value="<?=esc($open['contact']['email'] ?? '')?>"></div>
        <div><label><?=esc(applicant_role_text($open, 'years'))?></label><input type="text" name="years" value="<?=esc($open['years'] ?? '')?>"></div>
        <div><label><?=esc(applicant_role_text($open, 'truck'))?></label><input type="text" name="truck" value="<?=esc($open['truck'] ?? '')?>"></div>
        <div><label><?=esc(applicant_role_text($open, 'physical'))?></label><input type="text" name="physical" value="<?=esc($open['physical'] ?? '')?>"></div>
        <div style="grid-column:1/-1"><label><?=esc(applicant_role_text($open, 'trades'))?></label><input type="text" name="trades" value="<?=esc($open['trades'] ?? '')?>"></div>
        <div style="grid-column:1/-1"><label>Link to their work</label><input type="text" name="work_link" value="<?=esc($open['work_link'] ?? '')?>"></div>
        <div style="grid-column:1/-1"><label><?=esc(applicant_role_text($open, 'crew'))?></label><input type="text" name="crew" value="<?=esc($open['crew'] ?? '')?>" placeholder="Names, and how to reach one of them"></div>
      </div>

      <h4 style="margin:16px 0 8px">References <span style="font-weight:400;color:var(--muted);font-size:13px">&middot; tick one off once you have called it</span></h4>
      <?php
      $refs = $open['refs'] ?? [];
      for ($i = 0; $i < max(2, count($refs)); $i++){
        $r = $refs[$i] ?? ['name'=>'','phone'=>'','job'=>'','called'=>false,'note'=>''];
      ?>
        <div class="refrow">
          <div class="rn">Reference <?=$i+1?></div>
          <div class="grid3">
            <div><label>Name and company</label><input type="text" name="ref_name[<?=$i?>]" value="<?=esc($r['name'])?>"></div>
            <div><label>Phone</label><input type="text" name="ref_phone[<?=$i?>]" value="<?=esc($r['phone'])?>"></div>
            <div><label>Which job</label><input type="text" name="ref_job[<?=$i?>]" value="<?=esc($r['job'])?>"></div>
          </div>
          <div style="margin-top:8px;display:flex;gap:12px;align-items:center;flex-wrap:wrap">
            <label style="display:inline-flex;gap:6px;align-items:center;margin:0;white-space:nowrap">
              <input type="checkbox" name="ref_called[<?=$i?>]" value="1"<?= !empty($r['called']) ? ' checked' : '' ?>> Called
            </label>
            <input type="text" name="ref_note[<?=$i?>]" value="<?=esc($r['note'])?>" placeholder="What they said" style="flex:1;min-width:200px">
          </div>
        </div>
      <?php } ?>

      <div class="grid3" style="margin-top:12px">
        <div><label>Rating</label>
          <select name="rating"><?php for($r=0;$r<=5;$r++) echo '<option value="'.$r.'"'.((int)($open['rating']??0)===$r?' selected':'').'>'.($r?str_repeat('*',$r):'-').'</option>'; ?></select>
        </div>
        <div><label>Assigned to</label><input type="text" name="assigned_to" value="<?=esc($open['assigned_to'] ?? '')?>" placeholder="user id or email"></div>
        <div><label>Add an activity note</label><input type="text" name="note_line" value="" placeholder="Called him, left a message"></div>
        <div style="grid-column:1/-1"><label>Notes</label><textarea name="notes" rows="3" style="width:100%;border:1px solid var(--line);border-radius:9px;padding:11px 10px;font:inherit;background:var(--paper)"><?=esc($open['notes'] ?? '')?></textarea></div>
      </div>

      <?php if (!empty($open['fields'])){ ?>
        <div style="margin-top:12px;font-size:13px">
          <b style="color:var(--muted);font-size:11px;letter-spacing:.1em;text-transform:uppercase">Everything the form sent</b><br>
          <?php foreach ($open['fields'] as $fk => $fv){ ?>
            <span style="display:inline-block;margin:3px 8px 3px 0"><span style="color:var(--muted)"><?=esc($fk)?>:</span> <?=esc($fv)?></span>
          <?php } ?>
        </div>
      <?php } ?>
      <?php if (!empty($open['message'])){ ?>
        <div class="note" style="margin-top:10px"><b>Their message</b><br><?=nl2br(esc($open['message']))?></div>
      <?php } ?>

      <div style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap">
        <button type="submit">Save</button>
        <a class="btn ghost" href="<?=$self?>?view=<?=esc($view)?>">Back</a>
      </div>
    </form>

    <!-- Files they attached -->
    <?php if (!empty($open['files'])){ ?>
      <h4 style="margin:18px 0 6px">Photos and paperwork</h4>
      <div>
        <?php foreach ($open['files'] as $f){
          $url = 'applicant_file.php?id=' . rawurlencode($open['id']) . '&amp;f=' . rawurlencode((string)$f['file']);
          $isImg = in_array(strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION)), ['jpg','jpeg','png','webp','gif','heic'], true);
          if ($isImg){ ?>
            <span class="photo"><a href="<?=$url?>" target="_blank" rel="noopener"><img src="<?=$url?>" alt="<?=esc($f['name'])?>"></a></span>
          <?php } else { ?>
            <div style="padding:4px 0"><a href="<?=$url?>" target="_blank" rel="noopener"><?=esc($f['name'])?></a>
              <span style="color:var(--muted);font-size:12px"><?=esc($f['tag'])?> &middot; <?=esc(round(((int)$f['bytes'])/1024))?> KB</span></div>
          <?php }
        } ?>
      </div>
    <?php } ?>

    <form method="post" enctype="multipart/form-data" style="margin-top:12px">
      <input type="hidden" name="csrf" value="<?=esc($csrf)?>">
      <input type="hidden" name="act" value="applicant_upload">
      <input type="hidden" name="id" value="<?=esc($open['id'])?>">
      <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
        <select name="tag"><option value="work">Work photo</option><option value="licence">Licence or card</option><option value="resume">Resume</option><option value="other">Other</option></select>
        <input type="file" name="docs[]" multiple accept="image/*,application/pdf">
        <button type="submit" class="ghost">Add file</button>
      </div>
    </form>

    <!-- Stage -->
    <form method="post" style="margin-top:16px;border-top:1px solid #f0ece2;padding-top:14px">
      <input type="hidden" name="csrf" value="<?=esc($csrf)?>">
      <input type="hidden" name="act" value="applicant_stage">
      <input type="hidden" name="id" value="<?=esc($open['id'])?>">
      <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
        <label style="margin:0">Stage</label>
        <select name="stage"><?php foreach (APPLICANT_STAGES as $st) echo '<option value="'.esc($st).'"'.(($open['stage']??'')===$st?' selected':'').'>'.esc(applicant_stage_label($st)).'</option>'; ?></select>
        <select name="pass_reason">
          <option value="">If passing, why</option>
          <?php foreach (APPLICANT_PASS_REASONS as $k=>$lb) echo '<option value="'.esc($k).'"'.(($open['pass_reason']??'')===$k?' selected':'').'>'.esc($lb).'</option>'; ?>
        </select>
        <button type="submit">Update</button>
        <span style="color:var(--muted);font-size:12.5px">Videos of anyone marked Passed are deleted after <?=(int)APPLICANT_VIDEO_KEEP_DAYS?> days. The application is kept.</span>
      </div>
    </form>

    <!-- Activity -->
    <?php if (!empty($open['activity'])){ ?>
      <h4 style="margin:18px 0 4px">Activity</h4>
      <div>
        <?php foreach (array_reverse($open['activity']) as $ln){ ?>
          <div class="actrow">
            <span class="side <?=esc($ln['side'] ?? 'office')?>"><?=esc($ln['side'] ?? 'office')?></span>
            <?=esc($ln['text'] ?? '')?>
            <span style="color:var(--muted);font-size:12px">&middot; <?=esc($ln['date'] ?? '')?><?= !empty($ln['who']) ? ' &middot; ' . esc($ln['who']) : '' ?></span>
          </div>
        <?php } ?>
      </div>
    <?php } ?>

    <?php if (user_can('delete_job')){ ?>
      <form method="post" style="margin-top:14px">
        <input type="hidden" name="csrf" value="<?=esc($csrf)?>">
        <input type="hidden" name="act" value="applicant_delete">
        <input type="hidden" name="id" value="<?=esc($open['id'])?>">
        <button type="submit" class="danger" onclick="return confirm('Move this applicant and their videos to the trash?')">Delete applicant</button>
      </form>
    <?php } ?>
  </div>

<?php } elseif ($view === 'board'){ ?>
  <div class="board">
    <?php foreach (APPLICANT_STAGES as $st){ ?>
      <div class="col">
        <h3><?=esc(applicant_stage_label($st))?> <span class="n"><?=$counts[$st]?></span></h3>
        <?php foreach ($list as $A){
          if (($A['stage'] ?? 'new') !== $st) continue;
          $n = applicant_video_count($A);
          $tq = applicant_question_count($A);   // IV1
          $ready = $n >= $tq && in_array($st, ['new','video'], true);
        ?>
          <a class="tile<?=$ready?' ready':''?><?=!empty($A['dupe_of'])?' dupe':''?>" href="<?=$self?>?id=<?=rawurlencode($A['id'])?>">
            <div class="nm"><?=esc($A['contact']['name'] ?: 'No name given')?></div>
            <div class="m"><?=esc($A['years'] ?: '?')?> yrs<?= $A['trades'] !== '' ? ' &middot; ' . esc(mb_substr($A['trades'], 0, 28)) : '' ?><br><?=esc(date('M j', (int)$A['created']))?></div>
            <div class="tags">
              <?php echo '<span>'.esc(applicant_role_text($A, 'tag')).'</span>';   // IV1: which job
                    if ($n >= $tq) echo '<span class="vid">Video</span>';
                    elseif ($n > 0) echo '<span>'.$n.'/'.$tq.'</span>';
                    else echo '<span>No video</span>'; ?>
              <?php if (applicant_yes($A['truck'] ?? '')) echo '<span class="truck">Truck</span>';
                    elseif (($A['truck'] ?? '') !== '') echo '<span class="no">No truck</span>'; ?>
              <?php if (($A['lang'] ?? 'en') === 'es') echo '<span class="es">ES</span>'; ?>
              <?php if ((int)($A['rating'] ?? 0) > 0) echo '<span>'.str_repeat('&#9733;', (int)$A['rating']).'</span>'; ?>
            </div>
          </a>
        <?php } ?>
      </div>
    <?php } ?>
  </div>

<?php } else { ?>
  <table class="list">
    <tr><th>Name</th><th>Job</th><th>Applied</th><th>Years</th><th>Truck</th><th>Video</th><th>Refs</th><th>Stage</th></tr>
    <?php foreach ($list as $A){ $n = applicant_video_count($A); ?>
      <tr>
        <td><a href="<?=$self?>?id=<?=rawurlencode($A['id'])?>"><?=esc($A['contact']['name'] ?: $A['id'])?></a>
          <?= ($A['lang'] ?? 'en') === 'es' ? '<span class="pill gold">ES</span>' : '' ?></td>
        <td><?=esc(applicant_role_text($A, 'tag'))?></td>
        <td><?=esc(date('M j, Y', (int)$A['created']))?></td>
        <td><?=esc($A['years'] ?: '-')?></td>
        <td><?= applicant_yes($A['truck'] ?? '') ? 'Yes' : (($A['truck'] ?? '') !== '' ? 'No' : '-') ?></td>
        <td><?=$n?>/<?=applicant_question_count($A)?></td>
        <td><?=count($A['refs'] ?? [])?></td>
        <td><?=esc(applicant_stage_label($A['stage'] ?? 'new'))?></td>
      </tr>
    <?php } ?>
    <?php if (!$list) echo '<tr><td colspan="8" style="color:var(--muted)">No applications yet. They arrive here from the careers page.</td></tr>'; ?>
  </table>
<?php } ?>

  <p class="storage">Applicant photos and videos are using
    <b><?=esc(number_format(applicant_storage_bytes() / 1048576, 1))?> MB</b>,
    stored outside the website folder and only playable while you are signed in here.</p>

<?php if (!$open){ ?>
  <div class="card" id="new" style="margin-top:18px">
    <h3>Add an applicant by hand</h3>
    <p style="color:var(--muted);font-size:13.5px;margin:0 0 10px">For somebody who called you or handed you a number on site. Save them, then send the video link from their card.</p>
    <form method="post">
      <input type="hidden" name="csrf" value="<?=esc($csrf)?>">
      <input type="hidden" name="act" value="applicant_create">
      <div class="grid3">
        <div><label>Name</label><input type="text" name="name" value="" required></div>
        <div><label>Phone</label><input type="text" name="phone" value=""></div>
        <div><label>Email</label><input type="email" name="email" value=""></div>
        <div><label>Years of experience</label><input type="text" name="years" value=""></div>
        <div><label>Own truck</label><input type="text" name="truck" value="" placeholder="Yes / No"></div>
        <div><label>Language</label><select name="lang"><option value="en">English</option><option value="es">Spanish</option></select></div>
        <div><label>Job</label><select name="role_slug"><?php foreach (APPLICANT_ROLE_TEXT as $rs => $rt){ ?><option value="<?=esc($rs)?>"><?=esc($rt['name'])?></option><?php } ?></select></div>
        <div style="grid-column:1/-1"><label>Trades</label><input type="text" name="trades" value="" placeholder="Finish carpentry, tile, landscaping"></div>
        <div style="grid-column:1/-1"><label>Notes</label><input type="text" name="message" value=""></div>
      </div>
      <div style="margin-top:10px"><button type="submit">Add applicant</button></div>
    </form>
  </div>
<?php } ?>
</main>
</body></html>
