<?php
// library_packform.php (v3.3) - the pack editor, included twice by library.php: once inside each
// existing pack, once at the bottom for a new one. Expects $ep (the pack, or null), $docs, $csrf,
// $canDelete and $self from its includer. Never called directly.
if (!defined('DATA_DIR')) { http_response_code(404); exit; }
$epId   = (string)($ep['id'] ?? '');
$epDocs = (array)($ep['docs'] ?? []);
$uid    = $epId !== '' ? $epId : 'new';
$bodyText = trim(preg_replace('/\s*<\/p>\s*<p>\s*/i', "\n\n",
  str_replace(['<p>', '</p>', '<br>'], ['', '', "\n"], (string)($ep['body'] ?? ''))));
?>
<form method="post" style="margin-top:10px">
  <input type="hidden" name="act" value="pack_save"><input type="hidden" name="csrf" value="<?=$csrf?>">
  <input type="hidden" name="id" value="<?=esc($epId)?>">
  <div class="two">
    <div class="fld"><label class="fl" for="pn<?=esc($uid)?>">Pack name</label>
      <input type="text" id="pn<?=esc($uid)?>" name="name" value="<?=esc($ep['name'] ?? '')?>" placeholder="Homes first meeting" required></div>
    <div class="fld"><label class="fl" for="pb<?=esc($uid)?>">Who it suits</label>
      <select id="pb<?=esc($uid)?>" name="brand">
        <option value="both" <?=($ep['brand'] ?? 'both') === 'both' ? 'selected' : ''?>>Either brand</option>
        <option value="homes" <?=($ep['brand'] ?? '') === 'homes' ? 'selected' : ''?>>Wallaby Homes</option>
        <option value="pools" <?=($ep['brand'] ?? '') === 'pools' ? 'selected' : ''?>>Wallaby Pools</option>
      </select></div>
  </div>

  <div class="pick">
    <div class="ph"><span style="flex:1 1 auto">What is in it</span></div>
    <?php if (!$docs): ?>
      <label><span>Nothing in the library yet.</span></label>
    <?php endif; ?>
    <?php foreach ($docs as $d): ?>
      <label for="pd<?=esc($uid)?>-<?=esc($d['id'])?>">
        <input type="checkbox" id="pd<?=esc($uid)?>-<?=esc($d['id'])?>" name="docs[]" value="<?=esc($d['id'])?>" <?=in_array($d['id'], $epDocs, true) ? 'checked' : ''?>>
        <span><?=esc($d['title'])?></span>
        <span class="sz"><?=human_size((int)($d['size'] ?? 0))?></span>
      </label>
    <?php endforeach; ?>
  </div>

  <div class="fld"><label class="fl" for="ps<?=esc($uid)?>">Subject</label>
    <input type="text" id="ps<?=esc($uid)?>" name="subject" value="<?=esc($ep['subject'] ?? '')?>" placeholder="Good to meet you, here is how we work"></div>

  <div class="fld"><label class="fl" for="pt<?=esc($uid)?>">The words</label>
    <textarea id="pt<?=esc($uid)?>" name="body" placeholder="Hi {{first_name}}, good to meet you today."><?=esc($bodyText)?></textarea>
    <div class="meta">{{first_name}}, {{client_name}}, {{address}}, {{brand}} and {{phone}} fill themselves in. You can still change any of it on the day.</div></div>

  <div class="btns"><button class="btn go" type="submit"><?=$epId !== '' ? 'Save the pack' : 'Create the pack'?></button></div>
</form>

<?php if ($epId !== '' && $canDelete): ?>
<form method="post" style="margin-top:10px" onsubmit="return confirm('Delete the pack <?=esc(addslashes((string)($ep['name'] ?? '')))?>? The documents in it are not touched.')">
  <input type="hidden" name="act" value="pack_del"><input type="hidden" name="csrf" value="<?=$csrf?>">
  <input type="hidden" name="id" value="<?=esc($epId)?>">
  <button class="btn bad" type="submit">Delete this pack</button>
</form>
<?php endif; ?>
