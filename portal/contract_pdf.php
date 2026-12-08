<?php
/* ==========================================================================
   contract_pdf.php
   --------------------------------------------------------------------------
   Turns a finished contract into the PDF the client signs.

   The contract wording is never touched here. This file takes the page that
   contract_lib.php already produced and lays it out on Letter paper, adding
   the running header and the "Page 3 of 17" footer that a paper contract
   needs and a web page does not.

   WHERE THE LIBRARY LIVES
   Everything third-party sits OUTSIDE the web folder, at
   /home/wallabyh/wallaby-contracts/. Nothing under it can be reached from a
   browser at any URL, which is the same protection the job data already has,
   and it means no new .htaccess rule to get wrong.

   FONT
   The document is set in Carlito, which has the same letter widths as the
   Calibri in the Word template. That is not decoration: with the wrong font
   the same contract ran to 20 pages instead of 17, and a payment schedule
   that breaks across a page differently is a payment schedule a client reads
   differently.
   ========================================================================== */

if (!defined('CONTRACT_HOME')) define('CONTRACT_HOME', '/home/wallabyh/wallaby-contracts');
if (!defined('CONTRACT_DIR'))  define('CONTRACT_DIR',  CONTRACT_HOME . '/contracts');

require_once __DIR__ . '/contract_lib.php';

function contract_pdf_ready(){
  return is_file(CONTRACT_HOME . '/vendor/autoload.php');
}

/* Build the PDF. Returns ['ok'=>true,'pdf'=>bytes,'pages'=>n] or ['ok'=>false,'error'=>...].
   Refuses for exactly the same reasons contract_render refuses, because this
   is the same document. */
function contract_pdf($id, $vals, $opts = []){
  if (!contract_pdf_ready()) {
    return ['ok'=>false, 'error'=>'The PDF library is not installed on the server yet.'];
  }
  $r = contract_render($id, $vals, 'pdf');
  if (empty($r['ok'])) return $r;

  require_once CONTRACT_HOME . '/vendor/autoload.php';

  $doc  = contract_load($id);
  $vals = contract_normalise($id, $vals);
  $head = contract_apply($doc['running_head'] ?? '', $vals);
  $foot = contract_apply($doc['footer'] ?? '', $vals);

  $o = new Dompdf\Options();
  $o->set('fontDir',   CONTRACT_HOME . '/fonts');
  $o->set('fontCache', CONTRACT_HOME . '/fonts');
  $o->set('tempDir',   sys_get_temp_dir());
  $o->set('chroot',    [CONTRACT_HOME]);
  $o->set('isRemoteEnabled', false);      // the page is self-contained; never fetch anything
  $o->set('isPhpEnabled', false);         // and never execute anything out of it
  $o->set('isHtml5ParserEnabled', true);
  $o->set('defaultFont', 'carlito');
  $o->set('defaultPaperSize', 'letter');

  $dompdf = new Dompdf\Dompdf($o);
  $dompdf->loadHtml($r['html'], 'UTF-8');
  $dompdf->setPaper('letter', 'portrait');
  $dompdf->render();

  contract_pdf_furniture($dompdf, $head, $foot);

  $bytes = $dompdf->output();
  if (strlen($bytes) < 1000 || substr($bytes, 0, 4) !== '%PDF') {
    return ['ok'=>false, 'error'=>'The PDF came out empty or malformed. Nothing was saved.'];
  }
  return ['ok'=>true, 'pdf'=>$bytes, 'pages'=>$dompdf->getCanvas()->get_page_count(),
          'title'=>$r['title']];
}

/* The running head, the footer and the page numbers, drawn on every page.
   Dompdf has no page counter in CSS, so these go on after layout. */
function contract_pdf_furniture($dompdf, $head, $foot){
  $canvas = $dompdf->getCanvas();
  $w = $canvas->get_width();
  $h = $canvas->get_height();
  $grey = [0.42, 0.44, 0.39];
  $rule = [0.85, 0.82, 0.77];
  $font = $dompdf->getFontMetrics()->getFont('carlito', 'normal');

  // running head, top left, with a hairline under it
  $canvas->page_text(72, 40, $head, $font, 8, $grey);
  $canvas->page_line(72, 52, $w - 72, 52, $rule, 0.5);

  // footer, centred, with the page number filled in per page
  $canvas->page_text(72, $h - 46, $foot . '  •  Page {PAGE_NUM} of {PAGE_COUNT}',
                     $font, 7.5, $grey, 0.0, 0.0);
  $canvas->page_line(72, $h - 54, $w - 72, $h - 54, $rule, 0.5);
}

/* Convenience: build and write straight to a path. Writes to a temporary file
   first and moves it into place, so a failure halfway through can never leave
   a half-written contract where a client could open it. */
function contract_pdf_write($id, $vals, $path){
  $r = contract_pdf($id, $vals);
  if (empty($r['ok'])) return $r;
  $tmp = $path . '.part';
  if (@file_put_contents($tmp, $r['pdf']) === false) {
    return ['ok'=>false, 'error'=>'Could not write the PDF. Check folder permissions.'];
  }
  if (!@rename($tmp, $path)) { @unlink($tmp); return ['ok'=>false, 'error'=>'Could not save the PDF into place.']; }
  @chmod($path, 0644);
  return ['ok'=>true, 'pages'=>$r['pages'], 'bytes'=>strlen($r['pdf']), 'title'=>$r['title']];
}
