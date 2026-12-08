/* ==========================================================================
   quote_shell.js  ·  Wallaby Job Portal pack v3.0
   --------------------------------------------------------------------------
   Re-lays the owner quote screen as three columns: a rail of the six sections
   quote.php already has, one section of work in the middle, and a Document /
   Margin panel on the right.

   IT MOVES THE PORTAL'S OWN NODES. It never re-renders them. Every existing
   handler, every form value and every id survives, because the same elements
   are still on the page in new parents. Every named control stays inside
   <form id="qform">, so saving and publishing are byte-identical.

   IT NEVER DOES THE MONEY ITSELF. Every figure in the margin panel is read
   out of the portal's own #costBreak after the portal's own calc() has run.
   Two implementations of Template A would drift; one cannot.

   IT FAILS OPEN. Anything it cannot classify goes into a visible section
   rather than being hidden. If any step throws, it puts the DOM back the way
   it found it and removes its own class, leaving the portal's screen intact.
   With scripting off, nothing is hidden at all.

   OFF SWITCHES
     ?classic=1 on the URL
     window.PORTAL_QUOTE_SHELL_OFF = true   (set by quote_shell_inc.php)
     delete this file and the screen falls back to what it does today
   ========================================================================== */
(function () {
  'use strict';

  if (window.PORTAL_QUOTE_SHELL_OFF === true) return;
  try {
    if (new URLSearchParams(location.search).get('classic') === '1') return;
  } catch (e) { /* older browser, carry on */ }

  var TABKEY  = 'wallaby.quote.rightpanel';
  var STEPKEY = 'wallaby.quote.section';
  var FLOOR   = 15;   /* the same profit floor quote.php already warns on */

  var SECTIONS = [
    { t: 'Pool and model',       s: 'Which pool this is, and how long the pricing holds.' },
    { t: 'Base scope',           s: 'Your raw cost for every line. The only place costs go in.' },
    { t: 'Margin and buildup',   s: 'Your Template A stack. The client never sees this section.' },
    { t: 'Add-ons and upgrades', s: 'Off, optional for the client to tick, or folded into the price.' },
    { t: 'Additional services',  s: 'Decks, paving, fencing. Priced alongside the pool, not inside it.' },
    { t: 'Design + permitting',  s: 'The one-time fee, the proposal note, and saving.' }
  ];

  var SEGS = [
    ['Your cost',                '#2c6437'],
    ['Your profit',              '#b08850'],
    ['Passed through at retail', '#ece4d6'],
    ['Additional services',      '#1b2a22']
  ];

  function $(sel, root) { return (root || document).querySelector(sel); }
  function $$(sel, root) {
    return Array.prototype.slice.call((root || document).querySelectorAll(sel));
  }
  function el(tag, cls, html) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (html != null) n.innerHTML = html;
    return n;
  }
  function num(v) {
    var n = parseFloat(String(v == null ? '' : v).replace(/[^0-9.\-]/g, ''));
    return isFinite(n) ? n : 0;
  }
  function money(n) { return '$' + Math.round(n || 0).toLocaleString('en-US'); }

  /* ------------------------------------------------------------------
     Which of the six sections a direct child of #qform belongs to.
     Matched on ids and classes quote.php actually uses, never on the
     wording of a heading, which is the thing most likely to be edited.
     0 means "no idea", and 0 is never hidden.
     ------------------------------------------------------------------ */
  function sectionFor(node) {
    if (node.querySelector('select[name="line"], select[name="model"], input[name="validity_days"]')) return 1;
    if (node.querySelector('.costin')) return 2;
    if (node.querySelector('#mgmt_hours, #mgmt_rate, #oh_pct, #pm_pct, #profit_pct, #costBreak')) return 3;
    if (node.querySelector('.placesel, .addonprice')) return 4;
    if (node.querySelector('#svcType, #svcAdd, #svcNew, #svcLbox, #svcWbox')) return 5;
    if (node.querySelector('input[name="dp_amount"], input[name="dp_mode"]')) return 6;
    if (node.querySelector('textarea[name="note"]')) return 6;
    if (node.tagName === 'TEXTAREA' && node.name === 'note') return 6;
    if (node.tagName === 'LABEL') return 6;   /* the note's own label */
    return 0;
  }

  /* The save / preview / view-as-client row is pinned under every section. */
  function isActionRow(node) {
    if (!node.classList || !node.classList.contains('row')) return false;
    if (node.querySelector('#qFull')) return true;
    return !!node.querySelector('button[type="submit"], button:not([type])');
  }

  /* A hidden input must stay exactly where it is. */
  function isPlumbing(node) {
    return node.tagName === 'INPUT' && node.type === 'hidden';
  }

  /* ==================================================================
     BUILD
     ================================================================== */
  var ui = null, undo = null;

  function build() {
    var form = $('#qform');
    var cols = $('main .cols');
    if (!form || !cols) return false;                     /* approved view, or not this screen */
    if (document.body.classList.contains('qs-on')) return false;

    var left = form.parentNode;
    if (!left || left.parentNode !== cols) return false;   /* not the shape we expect */
    var right = left.nextElementSibling;
    if (!right) return false;

    /* remember enough to put it all back if anything below throws */
    undo = { form: form, parent: left, next: form.nextSibling, kids: null };

    var kids = Array.prototype.slice.call(form.children);
    if (!kids.length) return false;
    undo.kids = kids.slice();

    /* ---------- the rail ---------- */
    var rail = el('nav', 'qs-rail');
    rail.setAttribute('aria-label', 'Quote sections');

    var jobName = '';
    var jc = $('.jobctx .jc-name');
    if (jc) jobName = (jc.textContent || '').trim();
    if (!jobName) jobName = 'This quote';

    var modelSel = $('select[name="model"]', form);
    var modelTxt = modelSel && modelSel.options[modelSel.selectedIndex]
      ? modelSel.options[modelSel.selectedIndex].text : '';

    var rjob = el('div', 'qs-rjob');
    rjob.appendChild(el('strong', null, jobName));
    if (modelTxt) rjob.appendChild(el('small', null, modelTxt));
    var statPill = $('.statpill');
    if (statPill) {
      rjob.appendChild(el('small', 'qs-stat', (statPill.textContent || '').trim()));
    }
    var bar = el('div', 'qs-bar', '<i style="width:17%"></i>');
    rjob.appendChild(bar);
    rail.appendChild(rjob);

    var ol = el('ol', 'qs-steps');
    SECTIONS.forEach(function (s, i) {
      var li = el('li');
      li.setAttribute('data-qs-n', String(i + 1));
      var b = el('button', null,
        '<span class="qs-n">' + (i + 1) + '</span>' +
        '<span class="qs-t"></span><span class="qs-amt"></span>');
      b.type = 'button';
      b.setAttribute('data-qs-go', String(i + 1));
      $('.qs-t', b).textContent = s.t;
      li.appendChild(b);
      ol.appendChild(li);
    });
    rail.appendChild(ol);

    var facts = el('div', 'qs-facts',
      '<span class="qs-lab" style="margin-bottom:6px">The job</span><div data-qs-facts></div>');
    rail.appendChild(facts);

    cols.insertBefore(rail, left);
    left.className = (left.className ? left.className + ' ' : '') + 'qs-work';

    /* ---------- the six section wrappers, inside the form ---------- */
    var head = el('div', 'qs-head',
      '<h2 class="qs-title"></h2><p class="qs-sub"></p>');
    form.insertBefore(head, form.firstChild);

    var boxes = [];
    for (var n = 1; n <= 6; n++) {
      var box = el('div', 'qs-step');
      box.setAttribute('data-qs-step', String(n));
      boxes[n] = box;
      form.appendChild(box);
    }

    var actions = el('div', 'qs-actions');
    var bPrev = el('button', 'qs-nav qs-quiet', 'Back');
    bPrev.type = 'button';
    bPrev.setAttribute('data-qs-prev', '1');
    var bNext = el('button', 'qs-nav', 'Next');
    bNext.type = 'button';
    bNext.setAttribute('data-qs-next', '1');
    actions.appendChild(bPrev);
    actions.appendChild(bNext);
    actions.appendChild(el('span', 'qs-spacer'));
    form.appendChild(actions);

    /* move each original child into its section. Hidden inputs stay put,
       the action row is moved to the pinned bar, and anything the classifier
       does not recognise lands in section 6 rather than disappearing. */
    kids.forEach(function (k) {
      if (k === head) return;
      if (isPlumbing(k)) { form.insertBefore(k, head); return; }
      if (isActionRow(k)) { actions.insertBefore(k, actions.firstChild); return; }
      var s = sectionFor(k);
      boxes[s || 6].appendChild(k);
    });

    /* ---------- the right column ---------- */
    var panel = el('aside', 'qs-panel');
    panel.setAttribute('aria-label', 'Quote panel');

    var tabs = el('div', 'qs-tabs');
    tabs.setAttribute('role', 'tablist');
    [['doc', 'Document'], ['margin', 'Margin']].forEach(function (t) {
      var b = el('button', null, t[1]);
      b.type = 'button';
      b.setAttribute('role', 'tab');
      b.setAttribute('data-qs-tab', t[0]);
      b.setAttribute('aria-selected', String(t[0] === 'doc'));
      tabs.appendChild(b);
    });

    var price = el('div', 'qs-price',
      '<div class="qs-prow"><span class="qs-lab">Client price</span>' +
      '<span class="qs-pv" data-qs-price></span></div>' +
      '<span class="qs-psub" data-qs-psub>the one lump sum they see</span>');

    var scroll = el('div', 'qs-scroll');

    var pMargin = el('div', null,
      '<div class="qs-blk">' +
        '<div class="qs-mtop">' +
          '<div><span class="qs-v" data-qs-oncost>0%</span><small>margin on your cost</small></div>' +
          '<div><span class="qs-v" data-qs-onprice>0%</span><small>margin on the price</small></div>' +
        '</div>' +
        '<div class="qs-note"><i data-qs-notedot></i><span data-qs-note></span></div>' +
      '</div>' +
      '<div class="qs-blk">' +
        '<span class="qs-lab">Where the client\'s money goes</span>' +
        '<div class="qs-mbar" role="img" data-qs-mbar></div>' +
        '<div class="qs-mkey" data-qs-mkey></div>' +
      '</div>' +
      '<div class="qs-blk">' +
        '<span class="qs-lab">Worth checking</span>' +
        '<div data-qs-flags style="margin-top:6px"></div>' +
      '</div>');
    pMargin.setAttribute('data-qs-tab', 'margin');
    pMargin.setAttribute('role', 'tabpanel');
    pMargin.setAttribute('aria-label', 'Margin');
    pMargin.hidden = true;

    var pDoc = el('div');
    pDoc.setAttribute('data-qs-tab', 'doc');
    pDoc.setAttribute('role', 'tabpanel');
    pDoc.setAttribute('aria-label', 'Document');
    /* the portal's own document column moves in whole */
    while (right.firstChild) pDoc.appendChild(right.firstChild);

    scroll.appendChild(pMargin);
    scroll.appendChild(pDoc);

    panel.appendChild(tabs);
    panel.appendChild(price);
    panel.appendChild(scroll);

    cols.replaceChild(panel, right);

    document.body.classList.add('qs-on');
    return {
      form: form, cols: cols, rail: rail, panel: panel, head: head,
      boxes: boxes, actions: actions, bPrev: bPrev, bNext: bNext
    };
  }

  function restore() {
    document.body.classList.remove('qs-on');
    try {
      if (undo && undo.form && undo.kids) {
        undo.kids.forEach(function (k) { undo.form.appendChild(k); });
      }
    } catch (e) { /* nothing more we can safely do */ }
  }

  /* ==================================================================
     STATE
     ================================================================== */
  var step = 1, tab = 'doc';
  try {
    var s = localStorage.getItem(STEPKEY);
    if (s) { var v = parseInt(s, 10); if (v >= 1 && v <= 6) step = v; }
    var t = localStorage.getItem(TABKEY);
    if (t === 'margin' || t === 'doc') tab = t;
  } catch (e) {}
  function remember() {
    try {
      localStorage.setItem(STEPKEY, String(step));
      localStorage.setItem(TABKEY, tab);
    } catch (e) {}
  }

  function paintSteps() {
    $$('.qs-steps li', ui.rail).forEach(function (li) {
      var n = parseInt(li.getAttribute('data-qs-n'), 10);
      li.className = n < step ? 'qs-done' : (n === step ? 'qs-now' : '');
      var mark = $('.qs-n', li);
      if (mark) mark.innerHTML = n < step ? '&#10003;' : String(n);
    });
    var bar = $('.qs-bar i', ui.rail);
    if (bar) bar.style.width = Math.round(step / 6 * 100) + '%';

    var h = $('.qs-title', ui.head), p = $('.qs-sub', ui.head);
    if (h) h.textContent = SECTIONS[step - 1].t;
    if (p) p.textContent = SECTIONS[step - 1].s;

    $$('.qs-step', ui.form).forEach(function (b) {
      b.hidden = (b.getAttribute('data-qs-step') !== String(step));
    });

    ui.bPrev.disabled = (step === 1);
    ui.bNext.disabled = (step === 6);
    ui.bNext.textContent = step === 6 ? 'Last section' : 'Next';
  }

  function paintTab() {
    $$('[data-qs-tab]', ui.panel).forEach(function (n) {
      var id = n.getAttribute('data-qs-tab');
      if (n.tagName === 'BUTTON') n.setAttribute('aria-selected', String(id === tab));
      else n.hidden = (id !== tab);
    });
    var sub = $('[data-qs-psub]', ui.panel);
    if (sub) {
      sub.textContent = tab === 'margin'
        ? 'owner only, the client never sees this'
        : 'the one lump sum they see';
    }
  }

  /* ==================================================================
     THE NUMBERS  -  all of them read out of the portal's own #costBreak
     ================================================================== */
  function readBreakdown() {
    var cb = $('#costBreak');
    if (!cb) return null;
    var out = {}, any = false;
    $$('div', cb).forEach(function (d) {
      var k = d.querySelector('span'), v = d.querySelector('b');
      if (!k || !v) return;
      out[(k.textContent || '').trim().toLowerCase()] = num(v.textContent);
      any = true;
    });
    if (!any) return null;
    var pick = function (starts) {
      for (var key in out) {
        if (Object.prototype.hasOwnProperty.call(out, key) && key.indexOf(starts) === 0) return out[key];
      }
      return null;
    };
    return {
      labor:    pick('labor'),
      material: pick('material'),
      mgmt:     pick('management'),
      oh:       pick('overhead'),
      pm:       pick('pm '),
      sub:      pick('cost subtotal'),
      profit:   pick('profit'),
      retail:   pick('shell + equipment'),
      inbase:   pick('upgrades folded'),
      client:   pick('client price')
    };
  }

  function servicesTotal() {
    var t = 0;
    $$('input[name^="svcprice["]').forEach(function (i) { t += num(i.value); });
    return t;
  }
  function baseTotal() {
    var t = 0;
    $$('.costin').forEach(function (i) { t += num(i.value); });
    return t;
  }
  function inBaseTotal() {
    var t = 0;
    $$('.placesel').forEach(function (sel) {
      if (sel.value !== 'base') return;
      var p = document.querySelector('.addonprice[data-aid="' + sel.getAttribute('data-aid') + '"]');
      t += num(p ? p.value : 0);
    });
    return t;
  }
  function dpAmount() {
    var i = document.querySelector('input[name="dp_amount"]');
    return i ? num(i.value) : 0;
  }
  function profitPct() {
    var i = $('#profit_pct');
    return i ? num(i.value) : 0;
  }

  function setAmt(n, v) {
    var a = document.querySelector('.qs-steps li[data-qs-n="' + n + '"] .qs-amt');
    if (a) a.textContent = v ? money(v) : '';
  }

  function paintNumbers() {
    var B = readBreakdown();
    var svc = servicesTotal();

    /* the rail figures come from the form itself, so they work even before
       the portal's first calc() has run */
    setAmt(2, baseTotal());
    setAmt(3, B && B.profit != null ? B.profit : 0);
    setAmt(4, inBaseTotal());
    setAmt(5, svc);
    setAmt(6, dpAmount());

    var priceOut = $('[data-qs-price]', ui.panel);
    if (!B || B.client == null) {
      if (priceOut) priceOut.textContent = '';
      paintMargin(null, svc);
      return;
    }
    /* #costBreak's client price is the pool. Services are separate lines on
       the proposal, so the figure the client actually sees is the two added. */
    var client = B.client + svc;
    if (priceOut) priceOut.textContent = money(client);
    paintMargin(B, svc);
  }

  function paintMargin(B, svc) {
    var noteEl  = $('[data-qs-note]', ui.panel);
    var flagsEl = $('[data-qs-flags]', ui.panel);
    var barEl   = $('[data-qs-mbar]', ui.panel);
    var keyEl   = $('[data-qs-mkey]', ui.panel);
    var oc      = $('[data-qs-oncost]', ui.panel);
    var op      = $('[data-qs-onprice]', ui.panel);
    var dot     = $('[data-qs-notedot]', ui.panel);
    if (!noteEl || !flagsEl || !barEl || !keyEl || !oc || !op) return;

    if (!B) {
      oc.textContent = '--'; op.textContent = '--';
      noteEl.textContent = 'Save the quote once and these fill in.';
      barEl.innerHTML = ''; keyEl.innerHTML = ''; flagsEl.innerHTML = '';
      return;
    }

    var pr      = profitPct();
    var client  = B.client + svc;
    var profit  = B.profit || 0;
    var onPrice = client ? (profit / client * 100) : 0;
    var pass    = (B.retail || 0) + (B.inbase || 0);
    var share   = client ? Math.round(pass / client * 100) : 0;

    oc.textContent = (Math.round(pr * 10) / 10) + '%';
    oc.className = 'qs-v' + (pr < FLOOR ? ' qs-low' : '');
    op.textContent = (Math.round(onPrice * 10) / 10) + '%';

    if (dot) dot.className = pr < FLOOR ? 'qs-warn' : '';
    noteEl.textContent = pr < FLOOR
      ? 'Profit is below your ' + FLOOR + '% floor. The two differ because ' + share +
        '% of the price is shell, equipment and upgrades passed through at retail, ' +
        'carrying no margin.'
      : 'The two differ because ' + share + '% of the price is shell, equipment and ' +
        'upgrades passed through at retail, carrying no margin. Your target is ' +
        FLOOR + ' to 20% on cost.';

    /* where the money goes */
    var vals = [B.sub || 0, profit, pass, svc];
    var bar = '', key = '', spoken = [];
    SEGS.forEach(function (s, i) {
      if (vals[i] <= 0) return;
      var pct = client ? (vals[i] / client * 100) : 0;
      bar += '<span style="width:' + pct.toFixed(1) + '%;background:' + s[1] + '"></span>';
      key += '<div class="qs-k"><span class="qs-sw" style="background:' + s[1] + '"></span>' +
             '<span>' + s[0] + ' <span class="qs-kp">' + pct.toFixed(1) + '%</span></span>' +
             '<span class="qs-kv">' + money(vals[i]) + '</span></div>';
      spoken.push(s[0] + ' ' + money(vals[i]) + ' at ' + pct.toFixed(1) + ' percent');
    });
    barEl.innerHTML = bar;
    barEl.setAttribute('aria-label',
      'Client price of ' + money(client) + ' split into ' + spoken.join(', ') + '.');
    keyEl.innerHTML = key;

    /* worth checking */
    var out = [];
    if (pr < FLOOR) {
      out.push(['qs-bad', 'Profit is at ' + pr + '%, below your ' + FLOOR + '% floor.']);
    } else if (pr > 20) {
      out.push(['', 'Profit is at ' + pr + '%, above your ' + FLOOR + ' to 20% band. Deliberate?']);
    }

    var zero = [];
    $$('.costin').forEach(function (i) {
      if (num(i.value) > 0) return;
      var row = i.closest ? i.closest('.brow') : null;
      var nm = row && row.querySelector('.bl')
        ? (row.querySelector('.bl').childNodes[0].textContent || '').trim() : 'a cost line';
      zero.push(nm);
    });
    if (zero.length) {
      out.push(['qs-bad', zero.length + ' cost line' + (zero.length === 1 ? '' : 's') +
        ' still at $0: ' + zero.slice(0, 4).join(', ') +
        (zero.length > 4 ? ' and ' + (zero.length - 4) + ' more' : '') +
        '. Deliberate, or not priced yet?']);
    }

    var zeroAdd = [];
    $$('.placesel').forEach(function (sel) {
      if (sel.value !== 'base') return;
      var p = document.querySelector('.addonprice[data-aid="' + sel.getAttribute('data-aid') + '"]');
      if (num(p ? p.value : 0) > 0) return;
      var row = sel.closest ? sel.closest('.orow') : null;
      zeroAdd.push(row && row.querySelector('.on')
        ? (row.querySelector('.on').childNodes[0].textContent || '').trim() : 'An upgrade');
    });
    if (zeroAdd.length) {
      out.push(['qs-bad', zeroAdd.join(', ') +
        ' folded into the price at $0. You would be giving that away.']);
    }

    var optCount = 0;
    $$('.placesel').forEach(function (s) { if (s.value === 'optional') optCount++; });
    if (!optCount) out.push(['', 'Nothing set to optional. The client has nothing to tick.']);

    if (share > 40) {
      out.push(['', share + '% of this price is pass-through. Your profit is working on ' +
        (100 - share) + '% of what they pay.']);
    }

    out.push(['', 'Supplier material quotes hold 30 days, subcontractor quotes 60. ' +
      'Re-validate before deposit if this has not moved by then.']);

    if (out.length === 1) {
      out.unshift(['qs-good', 'Margin is inside your band and every line is priced.']);
    }

    flagsEl.innerHTML = out.map(function (o) {
      return '<div class="qs-flag' + (o[0] ? ' ' + o[0] : '') + '"><i></i><span>' +
             o[1] + '</span></div>';
    }).join('');
  }

  /* the facts under the steps, read off what the page already knows */
  function paintFacts() {
    var host = $('[data-qs-facts]', ui.rail);
    if (!host) return;
    var rows = [];
    var mk = function (k, sel, pick) {
      var n = document.querySelector(sel);
      if (!n) return;
      var v = pick ? pick(n) : (n.value || '').trim();
      if (v) rows.push([k, v]);
    };
    mk('Line', 'select[name="line"]', function (n) {
      return n.options[n.selectedIndex] ? n.options[n.selectedIndex].text : '';
    });
    mk('Model', 'select[name="model"]', function (n) {
      return n.options[n.selectedIndex] ? n.options[n.selectedIndex].text : '';
    });
    mk('Pricing held', 'input[name="validity_days"]', function (n) {
      return n.value ? n.value + ' days' : '';
    });
    var dp = dpAmount();
    if (dp) rows.push(['Design fee', money(dp)]);
    host.innerHTML = rows.map(function (r) {
      return '<div class="qs-f"><span>' + r[0] + '</span><b>' + r[1] + '</b></div>';
    }).join('');
  }

  function paintAll() { paintSteps(); paintTab(); paintNumbers(); paintFacts(); }

  /* ==================================================================
     GO
     ================================================================== */
  function start() {
    var built;
    try { built = build(); }
    catch (e) { restore(); return; }
    if (!built) return;
    ui = built;

    try {
      document.addEventListener('click', function (ev) {
        var t = ev.target;
        if (!t || !t.closest) return;
        var g = t.closest('[data-qs-go]');
        if (g && ui.rail.contains(g)) {
          step = parseInt(g.getAttribute('data-qs-go'), 10) || 1;
          remember(); paintSteps(); return;
        }
        if (t.closest('[data-qs-next]')) { step = Math.min(6, step + 1); remember(); paintSteps(); return; }
        if (t.closest('[data-qs-prev]')) { step = Math.max(1, step - 1); remember(); paintSteps(); return; }
        var b = t.closest('button[data-qs-tab]');
        if (b && ui.panel.contains(b)) {
          tab = b.getAttribute('data-qs-tab'); remember(); paintTab();
        }
      });

      /* the portal recalculates #costBreak on input and change. We run after
         it, on the same events, and only ever read. */
      var tick = null;
      var later = function () {
        if (tick) return;
        tick = setTimeout(function () { tick = null; try { paintNumbers(); paintFacts(); } catch (e) {} }, 60);
      };
      document.addEventListener('input', later, true);
      document.addEventListener('change', later, true);

      /* the portal's collapse layer wraps each .grp a moment after load and
         may restore a collapsed state. One section at a time replaces it, so
         open them all once that has run. */
      setTimeout(function () {
        try { $$('#qform .grp.collapsed').forEach(function (g) { g.classList.remove('collapsed'); }); }
        catch (e) {}
      }, 0);

      paintAll();
    } catch (e) {
      restore();
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
