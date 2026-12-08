<?php
// library.php (v3.3) - the document library, the packs, and the one screen that sends either of
// them to anybody, job or no job.
//
//   ?tab=docs    the documents (default)
//   ?tab=packs   the packs built out of them
//   ?tab=send    send a pack, or a few documents, to a job client or a typed address
//
// Owner and staff can send. Deleting a document or a pack is owner only, the same rule the rest
// of the portal uses for deletes.

require_once __DIR__ . '/library_lib.php';

portal_session();
require_admin();

$csrf = csrf_token();
$flash = $_SESSION['wp_flash'] ?? ''; unset($_SESSION['wp_flash']);
if (($_GET['lib_msg'] ?? '') !== '') $flash = (string)$_GET['lib_msg'];
$ok = function($m){ $_SESSION['wp_flash'] = $m; };
$self = 'library.php';
$canDelete = !function_exists('user_can') || user_can('portal_settings');

// ---------------------------------------------------------------- actions

$act = $_POST['act'] ?? '';

if ($act === 'doc_add'){
  csrf_check();
  $f = $_FILES['pdf'] ?? null;
  if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK){
    $ok('Nothing came through. Pick a PDF and try again.');
  } else {
    [$doc, $err] = lib_add_doc($f['tmp_name'], $f['name'] ?? 'document.pdf', $_POST['title'] ?? '', $_POST['note'] ?? '', $_POST['brand'] ?? 'both');
    $ok($doc ? ('"' . $doc['title'] . '" is in the library.') : $err);
  }
  header("Location: $self"); exit;
}

if ($act === 'doc_save'){
  csrf_check();
  lib_update_doc((string)($_POST['id'] ?? ''), [
    'title' => $_POST['title'] ?? '',
    'note'  => $_POST['note'] ?? '',
    'brand' => $_POST['brand'] ?? 'both',
  ]);
  $ok('Saved.');
  header("Location: $self"); exit;
}

if ($act === 'doc_del'){
  csrf_check();
  if (!$canDelete){ $ok('Only the owner can remove a document from the library.'); }
  else {
    $d = lib_doc((string)($_POST['id'] ?? ''));
    $ok(lib_delete_doc((string)($_POST['id'] ?? ''))
      ? ('"' . ($d['title'] ?? 'That document') . '" is out of the library. The file itself went to the trash folder, it is not gone for good.')
      : 'That document was already gone.');
  }
  header("Location: $self"); exit;
}

if ($act === 'pack_save'){
  csrf_check();
  [$p, $err] = lib_save_pack([
    'id'      => $_POST['id'] ?? '',
    'name'    => $_POST['name'] ?? '',
    'docs'    => (array)($_POST['docs'] ?? []),
    'subject' => $_POST['subject'] ?? '',
    'body'    => $_POST['body'] ?? '',
    'brand'   => $_POST['brand'] ?? 'both',
  ]);
  $ok($p ? ('Pack "' . $p['name'] . '" saved.') : $err);
  header("Location: $self?tab=packs"); exit;
}

if ($act === 'pack_del'){
  csrf_check();
  if (!$canDelete){ $ok('Only the owner can delete a pack.'); }
  else { $ok(lib_delete_pack((string)($_POST['id'] ?? '')) ? 'Pack deleted. The documents themselves are untouched.' : 'That pack was already gone.'); }
  header("Location: $self?tab=packs"); exit;
}

// ---------------------------------------------------------------- the page

$tab = (string)($_GET['tab'] ?? 'docs');
if (!in_array($tab, ['docs', 'packs', 'send'], true)) $tab = 'docs';
$docs = lib_docs();
$packs = lib_packs();
$editPack = ($_GET['pack'] ?? '') !== '' ? lib_pack((string)$_GET['pack']) : null;
$sendPack = ($tab === 'send' && $editPack) ? $editPack : null;
$sendDocIds = $sendPack ? (array)$sendPack['docs'] : array_values(array_filter((array)($_GET['docs'] ?? []), 'is_string'));
$recips = $tab === 'send' ? lib_recipients() : [];
$preJob = (string)($_GET['job'] ?? '');

function lib_brand_tag($b){
  if ($b === 'pools') return '<span class="tag on">Pools</span>';
  if ($b === 'homes') return '<span class="tag on">Homes</span>';
  return '<span class="tag">Either brand</span>';
}
function lib_when($d){
  if ($d === '') return '';
  $t = strtotime($d);
  return $t ? date('j M Y', $t) : $d;
}
?>
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
<title>Library - brochures and packs</title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
:root{--forest:#1b2a22;--ivory:#f6f2ea;--paper:#fbf9f4;--sand:#ece4d6;--ink:#23271f;--muted:#6b6f64;--line:#e0d8c8;--bronze:#b08850;--gold:#d8b878;--red:#a33b2e;--green:#2c6437}
*{margin:0;padding:0;box-sizing:border-box}
body{font-family:'Jost',sans-serif;background:var(--paper);color:var(--ink)}
header.bar{background:var(--forest);color:var(--ivory);padding:14px 18px;display:flex;align-items:center;justify-content:space-between;gap:10px}
header.bar .t{font-family:'Cormorant Garamond',serif;font-size:20px;font-weight:600}
header.bar a{color:var(--gold);text-decoration:none;font-size:14px}
main{max-width:1000px;margin:0 auto;padding:18px 16px 90px}
h1{font-family:'Cormorant Garamond',serif;color:var(--forest);font-size:32px;font-weight:600;margin:14px 0 2px}
h2{font-family:'Cormorant Garamond',serif;color:var(--forest);font-size:22px;font-weight:600;margin:22px 0 6px}
.intro{font-size:16px;color:var(--muted);line-height:1.6;max-width:760px}
.tabs{display:flex;gap:8px;margin:18px 0 6px;flex-wrap:wrap}
.tabs a{min-height:44px;display:inline-flex;align-items:center;padding:0 16px;border-radius:6px;background:var(--sand);color:var(--ink);text-decoration:none;font-size:15px}
.tabs a.on{background:var(--green);color:#fff;font-weight:500}
.card{background:#fff;border:1px solid var(--line);border-radius:12px;padding:18px 20px;margin:14px 0}
.row{display:flex;align-items:center;gap:16px}
.row .grow{flex:1 1 auto;min-width:0}
.doc{display:flex;align-items:flex-start;gap:16px;background:#fff;border:1px solid var(--line);border-radius:12px;padding:16px 18px;margin:12px 0}
.doc .ic{flex:0 0 46px;height:58px;border-radius:6px;background:var(--ivory);border:1px solid var(--line);display:flex;align-items:center;justify-content:center;color:var(--red);font-size:12px;font-weight:600;letter-spacing:.06em}
.doc h3{font-family:'Cormorant Garamond',serif;font-size:22px;font-weight:600;color:var(--ink);margin:0}
.meta{font-size:14px;color:var(--muted);margin-top:6px}
.tag{display:inline-block;font-size:12px;font-weight:500;letter-spacing:.08em;text-transform:uppercase;background:var(--sand);color:var(--ink);padding:4px 9px;border-radius:6px;vertical-align:middle}
.tag.on{background:var(--green);color:#fff}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:44px;padding:0 18px;border-radius:12px;border:1px solid var(--line);background:var(--paper);color:var(--ink);font:inherit;font-size:15px;text-decoration:none;cursor:pointer}
.btn.go{background:var(--green);color:#fff;border-color:var(--green);font-weight:500}
.btn.bad{color:var(--red)}
.btns{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
label.fl{display:block;font-size:12px;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--muted);margin:0 0 6px}
input[type=text],input[type=email],select,textarea{width:100%;border:1px solid var(--line);border-radius:6px;padding:11px 12px;font:inherit;font-size:15px;background:var(--paper);color:var(--ink);min-height:44px}
textarea{min-height:130px;line-height:1.55;resize:vertical}
.fld{margin:0 0 14px}
.two{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.pick{border:1px solid var(--line);border-radius:12px;overflow:hidden;margin:0 0 14px}
.pick .ph{padding:11px 14px;background:var(--ivory);border-bottom:1px solid var(--line);font-size:12px;font-weight:500;letter-spacing:.08em;text-transform:uppercase;display:flex;gap:10px;align-items:center}
.pick label{display:flex;align-items:center;gap:12px;padding:11px 14px;border-bottom:1px solid var(--line);cursor:pointer;font-size:15px;min-height:44px}
.pick label:last-child{border-bottom:0}
.pick input[type=checkbox]{width:18px;height:18px;accent-color:var(--green);flex:0 0 18px}
.pick .sz{color:var(--muted);font-size:14px;margin-left:auto}
.flash{position:fixed;top:12px;left:50%;transform:translateX(-50%);z-index:999;max-width:92vw;background:#25502a;color:#fff;border-radius:10px;padding:12px 20px;font-size:15px;font-weight:500;box-shadow:0 4px 18px rgba(27,42,34,.35)}
.note{background:#eef5ee;border:1px solid #bcd6bc;border-left:4px solid var(--green);border-radius:10px;padding:11px 14px;font-size:14px;color:#1d4020;line-height:1.55;margin:10px 0 14px}
.empty{border:1px dashed var(--bronze);border-radius:12px;padding:22px;text-align:center;color:var(--muted);font-size:15px}
details.editor{margin-top:10px}
details.editor summary{cursor:pointer;color:var(--bronze);font-size:14px;font-weight:500;min-height:44px;display:flex;align-items:center}
.packcard{background:#fff;border:1px solid var(--line);border-radius:12px;padding:18px 20px;margin:12px 0}
.packcard .nm{font-family:'Cormorant Garamond',serif;font-size:23px;font-weight:600}
.packcard ul{margin:8px 0 0 18px;font-size:15px;line-height:1.7}
.quote{background:var(--ivory);border-radius:12px;padding:12px 14px;font-size:14px;color:var(--muted);line-height:1.55;margin-top:10px}
:focus-visible{outline:2px solid var(--green);outline-offset:2px}
@media(max-width:700px){.two{grid-template-columns:1fr}.doc{flex-direction:column}}
</style></head><body>
<?php portal_nav('library'); ?>
<main>
<?php if ($flash) echo '<div class="flash">' . esc($flash) . '</div>'; ?>

<h1>Library</h1>
<p class="intro">The brochures and handouts you send clients, and the packs built out of them. A pack is some documents plus the words you would have typed anyway, so sending one is picking who and pressing send.</p>

<div class="tabs">
  <a href="<?=$self?>" class="<?=$tab === 'docs' ? 'on' : ''?>">Documents <?=count($docs)?></a>
  <a href="<?=$self?>?tab=packs" class="<?=$tab === 'packs' ? 'on' : ''?>">Packs <?=count($packs)?></a>
  <a href="<?=$self?>?tab=send" class="<?=$tab === 'send' ? 'on' : ''?>">Send</a>
</div>

<?php if ($tab === 'docs'): ?>

  <?php if (!$docs): ?>
    <div class="empty">Nothing in the library yet. Add your first PDF below and it becomes available on every job.</div>
  <?php endif; ?>

  <?php foreach ($docs as $d): $missing = lib_doc_path($d) === ''; ?>
    <div class="doc">
      <div class="ic">PDF</div>
      <div class="grow">
        <h3><?=esc($d['title'])?> <?=lib_brand_tag($d['brand'] ?? 'both')?></h3>
        <?php if (($d['note'] ?? '') !== ''): ?><div class="meta"><?=esc($d['note'])?></div><?php endif; ?>
        <div class="meta">
          <?=human_size((int)($d['size'] ?? 0))?>
          &nbsp;&middot;&nbsp; Added <?=esc(lib_when((string)($d['added'] ?? '')))?>
          &nbsp;&middot;&nbsp; <?php
            $n = (int)($d['sent'] ?? 0);
            echo $n === 0 ? 'Not sent yet' : ('Sent ' . $n . ' time' . ($n > 1 ? 's' : '') . (($d['last'] ?? '') !== '' ? ', last ' . esc(lib_when((string)$d['last'])) : ''));
          ?>
          <?php if ($missing): ?><br><b style="color:var(--red)">The file is missing from the library folder.</b><?php endif; ?>
        </div>
        <details class="editor">
          <summary>Rename, change the note or the brand</summary>
          <form method="post" style="margin-top:10px">
            <input type="hidden" name="act" value="doc_save"><input type="hidden" name="csrf" value="<?=$csrf?>">
            <input type="hidden" name="id" value="<?=esc($d['id'])?>">
            <div class="two">
              <div class="fld"><label class="fl" for="t<?=esc($d['id'])?>">Name</label>
                <input type="text" id="t<?=esc($d['id'])?>" name="title" value="<?=esc($d['title'])?>"></div>
              <div class="fld"><label class="fl" for="b<?=esc($d['id'])?>">Who it suits</label>
                <select id="b<?=esc($d['id'])?>" name="brand">
                  <option value="both" <?=($d['brand'] ?? 'both') === 'both' ? 'selected' : ''?>>Either brand</option>
                  <option value="homes" <?=($d['brand'] ?? '') === 'homes' ? 'selected' : ''?>>Wallaby Homes</option>
                  <option value="pools" <?=($d['brand'] ?? '') === 'pools' ? 'selected' : ''?>>Wallaby Pools</option>
                </select></div>
            </div>
            <div class="fld"><label class="fl" for="n<?=esc($d['id'])?>">One line about it</label>
              <input type="text" id="n<?=esc($d['id'])?>" name="note" value="<?=esc($d['note'] ?? '')?>"></div>
            <div class="btns"><button class="btn go" type="submit">Save</button></div>
          </form>
          <?php if ($canDelete): ?>
          <form method="post" style="margin-top:10px" onsubmit="return confirm('Take <?=esc(addslashes($d['title']))?> out of the library? The file goes to the trash folder, and it comes out of every pack that used it.')">
            <input type="hidden" name="act" value="doc_del"><input type="hidden" name="csrf" value="<?=$csrf?>">
            <input type="hidden" name="id" value="<?=esc($d['id'])?>">
            <button class="btn bad" type="submit">Remove from the library</button>
          </form>
          <?php endif; ?>
        </details>
      </div>
      <div class="btns">
        <a class="btn" href="library_file.php?id=<?=esc($d['id'])?>" target="_blank" rel="noopener">Open</a>
        <a class="btn go" href="<?=$self?>?tab=send&amp;docs[]=<?=esc($d['id'])?>">Send</a>
      </div>
    </div>
  <?php endforeach; ?>

  <h2>Add a document</h2>
  <div class="card">
    <form method="post" enctype="multipart/form-data">
      <input type="hidden" name="act" value="doc_add"><input type="hidden" name="csrf" value="<?=$csrf?>">
      <div class="fld"><label class="fl" for="pdf">The PDF</label>
        <input type="file" id="pdf" name="pdf" accept="application/pdf" required style="font-size:15px"></div>
      <div class="two">
        <div class="fld"><label class="fl" for="ntitle">Name it</label>
          <input type="text" id="ntitle" name="title" placeholder="Wallaby Homes Client Guide"></div>
        <div class="fld"><label class="fl" for="nbrand">Who it suits</label>
          <select id="nbrand" name="brand">
            <option value="both">Either brand</option>
            <option value="homes">Wallaby Homes</option>
            <option value="pools">Wallaby Pools</option>
          </select></div>
      </div>
      <div class="fld"><label class="fl" for="nnote">One line about it</label>
        <input type="text" id="nnote" name="note" placeholder="Ten pages. Who you are hiring and where the number comes from."></div>
      <div class="btns"><button class="btn go" type="submit">Add it</button>
        <span class="meta">PDFs only, up to <?=human_size(LIB_MAX_DOC)?>.</span></div>
    </form>
  </div>

<?php elseif ($tab === 'packs'): ?>

  <?php if (!$packs): ?>
    <div class="empty">No packs yet. A pack saves you writing the same email twice.</div>
  <?php endif; ?>

  <?php foreach ($packs as $p): $pd = lib_pack_docs($p); ?>
    <div class="packcard">
      <div class="row">
        <div class="grow">
          <div class="nm"><?=esc($p['name'])?> <?=lib_brand_tag($p['brand'] ?? 'both')?></div>
          <div class="meta"><?php
            $n = (int)($p['sent'] ?? 0);
            echo $n === 0 ? 'Not sent yet' : ('Sent ' . $n . ' time' . ($n > 1 ? 's' : '') . (($p['last'] ?? '') !== '' ? ', last ' . esc(lib_when((string)$p['last'])) : ''));
            echo ' &middot; ' . human_size(lib_total_size($pd)) . ' of attachments';
          ?></div>
          <ul><?php foreach ($pd as $d) echo '<li>' . esc($d['title']) . '</li>'; ?></ul>
          <?php if (trim(strip_tags((string)($p['body'] ?? ''))) !== ''): ?>
            <div class="quote"><?=esc(mb_substr(trim(strip_tags(str_replace(['<br>', '</p>'], ' ', (string)$p['body']))), 0, 200))?></div>
          <?php endif; ?>
        </div>
        <div class="btns">
          <a class="btn go" href="<?=$self?>?tab=send&amp;pack=<?=esc($p['id'])?>">Send</a>
        </div>
      </div>
      <details class="editor">
        <summary>Edit this pack</summary>
        <?php $ep = $p; include __DIR__ . '/library_packform.php'; ?>
      </details>
    </div>
  <?php endforeach; ?>

  <h2>New pack</h2>
  <div class="card"><?php $ep = null; include __DIR__ . '/library_packform.php'; ?></div>

<?php else: ?>

  <?php $sel = $sendPack ? (array)$sendPack['docs'] : $sendDocIds; ?>
  <h2><?=$sendPack ? esc($sendPack['name']) : 'Send documents'?></h2>
  <p class="intro">Goes to a job client, or to anyone at all. Nothing is saved about a typed address, and nothing is built for them.</p>

  <?php if (!$docs): ?>
    <div class="empty">Add a document first and there will be something to send.</div>
  <?php else: ?>
  <form method="post" action="library_send.php" class="card">
    <input type="hidden" name="csrf" value="<?=$csrf?>">
    <input type="hidden" name="back" value="library.php?tab=send">
    <input type="hidden" name="pack" value="<?=esc($sendPack['id'] ?? '')?>">

    <div class="fld">
      <label class="fl" for="tomode">Send to</label>
      <select id="tomode" name="to_mode" onchange="document.getElementById('jobwrap').style.display=this.value==='job'?'block':'none';document.getElementById('emwrap').style.display=this.value==='email'?'block':'none';">
        <option value="job">A client already on a job</option>
        <option value="email" <?=$preJob === '' && !$recips ? 'selected' : ''?>>Someone else, by email</option>
      </select>
    </div>

    <div id="jobwrap" class="fld">
      <label class="fl" for="job">Which job</label>
      <select id="job" name="job">
        <?php if (!$recips): ?><option value="">No job has a client email saved yet</option><?php endif; ?>
        <?php foreach ($recips as $r): ?>
          <option value="<?=esc($r['slug'])?>" <?=$preJob === $r['slug'] ? 'selected' : ''?>><?=esc($r['job'])?><?=($r['name'] ?? '') !== '' ? ' - ' . esc($r['name']) : ''?></option>
        <?php endforeach; ?>
      </select>
      <label style="display:flex;align-items:center;gap:12px;margin-top:12px;cursor:pointer;min-height:44px">
        <input type="checkbox" name="copy" value="1" checked style="width:18px;height:18px;accent-color:var(--green)">
        <span>Put a copy on their page too, in a folder called Brochures</span>
      </label>
    </div>

    <div id="emwrap" class="fld" style="display:<?=$recips ? 'none' : 'block'?>">
      <div class="two">
        <div><label class="fl" for="toemail">Email address</label><input type="email" id="toemail" name="to_email" placeholder="them@example.com"></div>
        <div><label class="fl" for="toname">Their name</label><input type="text" id="toname" name="to_name" placeholder="Sam"></div>
      </div>
    </div>

    <div class="pick">
      <div class="ph"><span style="flex:1 1 auto">What goes with it</span></div>
      <?php foreach ($docs as $d): ?>
        <label for="s<?=esc($d['id'])?>">
          <input type="checkbox" id="s<?=esc($d['id'])?>" name="docs[]" value="<?=esc($d['id'])?>" <?=in_array($d['id'], $sel, true) ? 'checked' : ''?>>
          <span><?=esc($d['title'])?></span>
          <span class="sz"><?=human_size((int)($d['size'] ?? 0))?></span>
        </label>
      <?php endforeach; ?>
    </div>

    <div class="fld"><label class="fl" for="subj">Subject</label>
      <input type="text" id="subj" name="subject" value="<?=esc($sendPack['subject'] ?? '')?>" placeholder="Here is our guide"></div>

    <div class="fld"><label class="fl" for="body">Message</label>
      <textarea id="body" name="body" placeholder="Good to meet you today."><?=esc(trim(preg_replace('/\s*<\/p>\s*<p>\s*/i', "\n\n", str_replace(['<p>', '</p>', '<br>'], ['', '', "\n"], (string)($sendPack['body'] ?? '')))))?></textarea>
      <div class="meta">You can use {{first_name}}, {{client_name}}, {{address}}, {{brand}} and {{phone}}. They fill themselves in when it goes to a job.</div></div>

    <div class="btns">
      <button class="btn go" type="submit">Send it</button>
      <button class="btn" type="submit" name="test" value="1">Send a test to me first</button>
    </div>
    <div class="note" style="margin-top:14px">Up to <?=human_size(LIB_MAX_ATTACH)?> of attachments in one email. Every send is written into the log, and onto the job if it went to one.</div>
  </form>
  <?php endif; ?>

  <?php $recent = array_slice(array_reverse(lib_sends()), 0, 10); if ($recent): ?>
    <h2>Sent lately</h2>
    <div class="card">
      <?php foreach ($recent as $r): ?>
        <div class="meta" style="padding:8px 0;border-bottom:1px solid var(--line)">
          <b style="color:var(--ink);font-weight:500"><?=esc(implode(', ', (array)($r['docs'] ?? [])))?></b>
          to <?=esc(($r['name'] ?? '') !== '' ? $r['name'] : ($r['to'] ?? ''))?>
          &middot; <?=esc((string)($r['when'] ?? ''))?>
          <?=($r['pack'] ?? '') !== '' ? '&middot; ' . esc($r['pack']) : ''?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

<?php endif; ?>

</main>
<script>
(function(){
  var f = document.querySelector('.flash');
  if (f) setTimeout(function(){ f.style.display = 'none'; }, 6000);
})();
</script>
</body></html>
