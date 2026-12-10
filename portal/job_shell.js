/* Wallaby portal v2.5 - owner job console in the same look as the client / team pages.
   Restyles the existing side menu and adds the Overview. Every link and form is the original. Fails safe. */
(function(){
  'use strict';
  var C = window.WP_JOBSHELL || {};
  var IC = {
    overview:'<path d="M4 11 12 4l8 7v9h-5v-6H9v6H4z"/>', documents:'<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
    schedule:'<rect x="4" y="5" width="16" height="15" rx="2"/><path d="M4 10h16M9 3v4M15 3v4"/>', team:'<circle cx="9" cy="9" r="3"/><path d="M3 19a6 6 0 0 1 12 0M16 6a3 3 0 0 1 0 6M17 14a6 6 0 0 1 4 5"/>',
    quote:'<path d="M6 3h9l4 4v14H6zM14 3v5h5M9 13h7M9 17h5"/>', contracts:'<path d="M4 20h4L19 9l-4-4L4 16zM14 6l4 4"/>', subs:'<path d="M3 12l4-4 4 3 4-5 6 6M3 20h18"/>',
    payments:'<rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18M7 15h4"/>', updates:'<path d="M4 5h16v11H9l-5 4z"/>', client:'<path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
    share:'<circle cx="6" cy="12" r="2.5"/><circle cx="18" cy="6" r="2.5"/><circle cx="18" cy="18" r="2.5"/><path d="m8.2 11 7.6-4M8.2 13l7.6 4"/>', activity:'<circle cx="12" cy="12" r="8"/><path d="M12 8v4l3 2"/>',
    job:'<circle cx="12" cy="12" r="3"/><path d="M12 3v3M12 18v3M3 12h3M18 12h3M5.6 5.6l2.1 2.1M16.3 16.3l2.1 2.1M18.4 5.6l-2.1 2.1M7.7 16.3l-2.1 2.1"/>', roof:'<path d="M3 12 12 4l9 8M6 10v10h12V10"/>'
  };
  function svg(k){ return '<svg class="wj-i" viewBox="0 0 24 24" aria-hidden="true">' + (IC[k] || IC.quote) + '</svg>'; }
  function esc(s){ return String(s == null ? '' : s).replace(/[&<>"]/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  function run(){
    var side = document.querySelector('aside.side'), main = document.querySelector('.shell > main');
    if (!side || !main) return;
    // line icons in place of the emoji, matched by the word on the link
    side.querySelectorAll('a').forEach(function(a){
      var sl = a.querySelector('.sl'), si = a.querySelector('.si'); if (!sl || !si) return;
      var w = (sl.textContent || '').trim().toLowerCase().split(/[ &]/)[0];
      var k = w === 'job' ? 'job' : (IC[w] ? w : 'quote');
      si.setAttribute('data-emoji', si.textContent); si.innerHTML = svg(k); si.classList.add('wj-si');
    });
    // Overview goes first under "This job"
    var firstGroup = side.querySelector('.sg'), ov = document.createElement('a');
    ov.href = C.ovUrl || '#'; ov.className = 'wj-ov' + (C.overview ? ' on' : '');
    ov.innerHTML = '<span class="si wj-si">' + svg('overview') + '</span><span class="sl">Overview</span>';
    if (firstGroup) firstGroup.parentNode.insertBefore(ov, firstGroup.nextSibling); else side.insertBefore(ov, side.firstChild);
    if (C.overview) side.querySelectorAll('a.on').forEach(function(a){ if (a !== ov) a.classList.remove('on'); });
    // job card at the top, client card at the bottom
    var card = document.createElement('div'); card.className = 'wj-proj';
    var pct = C.steps ? Math.round(C.done / C.steps * 100) : 0;
    card.innerHTML = '<strong>' + esc(C.job) + '</strong>' + (C.steps ? '<div class="wj-bar"><i style="width:' + pct + '%"></i></div><em>' + C.done + ' of ' + C.steps + ' steps done</em>' : '');
    var pic = side.querySelector('.sidepic'); side.insertBefore(card, pic ? pic.nextSibling : side.firstChild);
    if (C.client || C.clientTel || C.clientEmail){
      var cc = document.createElement('div'); cc.className = 'wj-contact';
      cc.innerHTML = '<div class="wj-c"><strong>' + esc(C.client || 'Client') + '</strong><small>Client' + (C.lastView ? ' &middot; last opened ' + esc(C.lastView) : '') + '</small><div class="wj-cr">' + (C.clientTel ? '<a href="tel:' + esc(C.clientTel) + '">Call</a><a href="sms:' + esc(C.clientTel) + '">Text</a>' : '') + (C.clientEmail ? '<a href="mailto:' + esc(C.clientEmail) + '">Email</a>' : '') + '</div></div>';
      var more = '', names = [];
      if (C.client2 || C.client2Tel || C.client2Email){ more += '<div class="wj-c" style="margin-top:10px"><strong>' + esc(C.client2 || 'Client 2') + '</strong><small>Client 2</small><div class="wj-cr">' + (C.client2Tel ? '<a href="tel:' + esc(C.client2Tel) + '">Call</a><a href="sms:' + esc(C.client2Tel) + '">Text</a>' : '') + (C.client2Email ? '<a href="mailto:' + esc(C.client2Email) + '">Email</a>' : '') + '</div></div>'; names.push(C.client2 || 'Client 2'); }   // TC1
      (C.clientsMore || []).forEach(function (q, i) { more += '<div class="wj-c" style="margin-top:10px"><strong>' + esc(q.name || ('Client ' + (i + 3))) + '</strong><small>Client ' + (i + 3) + '</small><div class="wj-cr">' + (q.tel ? '<a href="tel:' + esc(q.tel) + '">Call</a><a href="sms:' + esc(q.tel) + '">Text</a>' : '') + (q.email ? '<a href="mailto:' + esc(q.email) + '">Email</a>' : '') + '</div></div>'; names.push(q.name || ('Client ' + (i + 3))); });   // MC1: Client 3 and on
      // CC1 (Winston, 10 Dec 2026): "too many of these phone numbers ... becomes a little bit overwhelming". Only the
      // main client's card shows; the others wait behind one quiet button that opens them, and closes them again.
      if (more){
        var n = names.length, label = n + ' more ' + (n === 1 ? 'contact' : 'contacts');
        cc.innerHTML += '<button type="button" class="wj-morebtn" aria-expanded="false" aria-controls="wj-more"><span class="wj-mt">' + esc(label) + '</span><small>' + esc(names.join(', ')) + '</small></button><div class="wj-more" id="wj-more" hidden>' + more + '</div>';
        var mb = cc.querySelector('.wj-morebtn'), mbox = cc.querySelector('.wj-more');
        mb.addEventListener('click', function(){
          var open = mbox.hidden;
          mbox.hidden = !open;
          mb.setAttribute('aria-expanded', open ? 'true' : 'false');
          mb.querySelector('.wj-mt').textContent = open ? 'Hide ' + (n === 1 ? 'the other contact' : 'the other ' + n) : label;
        });
      }
      side.appendChild(cc);
    }
    // the Overview body was printed above the page by the server; put it in the main pane
    var box = document.getElementById('wj-overview');
    if (box && C.overview){
      var fl = main.querySelector('.flash'); if (fl && fl.nextSibling) main.insertBefore(box, fl.nextSibling); else main.insertBefore(box, main.firstChild);
      box.hidden = false; document.title = 'Overview - ' + (C.job || '');
    }
    document.body.classList.add('wj-on');
  }
  function start(){ try { run(); } catch (e){ document.body.classList.remove('wj-on'); var b = document.getElementById('wj-overview'); if (b && C.overview){ b.hidden = false; } if (window.console) console.warn('Job shell switched off:', e); } }
  if (document.readyState !== 'loading') start(); else document.addEventListener('DOMContentLoaded', start);
})();
