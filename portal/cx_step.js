/* cx_step.js (pack CX1, 2026-10-07) - step 5 of the contract builder, "Contract documents".
 *
 * Ported from the Option D prototype (contract-exhibits-prototype.html). Data comes from PHP as
 * window.CX_DATA (cx_lib.php cx_data()). The component keeps the hidden input cx_payload current;
 * contract_ui.php reads it on Save and Generate (cx_collect), and the server repeats every check
 * before it will generate (cx_validate), so nothing here is trusted on its own.
 *
 * The packet panel's buttons press the form's own Save and Generate buttons, so the order of the
 * submit buttons in the form is unchanged (Enter in a text box still saves, it never generates).
 */
(function () {
  'use strict';
  var D = window.CX_DATA;
  var root = document.getElementById('cx-root');
  if (!D || !root) return;
  var form = root.closest('form');
  var CSRF = root.getAttribute('data-csrf') || '';
  var NO_EX = D.noExhibitKinds || ['photo'];
  // the job's Contract document folder. Kind by kind: where it holds civil drawings, only its civil drawings are
  // offered; a kind it does not hold uses the newest set on the job. An empty folder changes nothing.
  var SET = D.set || null;
  function setOK(f) { return !f || !f.pinned || !!f.inSet; }
  function kindInSet(kind) { return D.files.some(function (f) { return f.kind === kind && f.inSet; }); }

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function byId(id) { for (var i = 0; i < D.files.length; i++) if (D.files[i].id === id) return D.files[i]; return null; }
  function rank(f) { return (f.issued || '') + '|' + (f.sealedBy ? '1' : '0'); }
  function ofKind(kind) { return D.files.filter(function (f) { return f.kind === kind; }).sort(function (a, b) { return rank(b).localeCompare(rank(a)); }); }
  function isOld(f) { return !!(f && f.older); }
  // a drawing slot takes PDFs only: a client cannot open a CAD file
  function slotFiles(kind) { return ofKind(kind).filter(function (f) { return f.type === 'PDF' && setOK(f); }); }
  function recommended(kind) {
    var l = slotFiles(kind).filter(function (f) { return !isOld(f) && !f.empty; });
    for (var i = 0; i < l.length; i++) if (l[i].sealedBy) return l[i];
    return l[0] || null;
  }
  function money(n) { return '$' + Math.round(Number(n)).toLocaleString('en-US'); }
  function slotByKey(k) { for (var i = 0; i < D.slots.length; i++) if (D.slots[i].key === k) return D.slots[i]; return null; }
  function fileSlots() { return D.slots.filter(function (s) { return !!s.kind; }); }
  function slotKinds() { return fileSlots().map(function (s) { return s.kind; }); }
  // Exhibit F can be built from the signed quote: every line of it, Winston ticks what is equipment
  var EQ = (D.equip && D.equip.lines) || [];
  function eqSlot(s) { return !!(s && s.quote_list && EQ.length); }
  function eqLine(k) { for (var i = 0; i < EQ.length; i++) if (EQ[i].key === k) return EQ[i]; return null; }
  function eqName(l) { return (S.eq.names[l.key] || l.label); }
  function eqWords(l) { return (S.eq.words[l.key] != null ? S.eq.words[l.key] : l.desc); }
  function eqOwn(l) { return S.eq.names[l.key] != null || S.eq.words[l.key] != null; }
  // the same test as cx_eq_model_words(): letters and digits in one word (HSL12, JXi400)
  function modelWords(s) {
    var m = String(s).match(/\b(?=[A-Za-z0-9-]*\d)(?=[A-Za-z0-9-]*[A-Za-z])[A-Za-z][A-Za-z0-9-]*\d[A-Za-z0-9-]*\b|\b\d+[A-Z][A-Za-z0-9-]*\b/g) || [];
    return m.filter(function (w, i) { return w.length >= 3 && m.indexOf(w) === i; });
  }
  // Exhibit B, the product schedule (CX3): the quote picks the column and the model, Winston types the lead time
  var SHELL = D.slots.filter(function (s) { return s.shell; })[0] || null;
  var SQ = D.shellQuote || { line: '', model: '' };
  var LINES = [['plungie', 'Plungie', 'Precast concrete'], ['tlpc', 'Little Pool Co', 'Fiberglass']];
  function lineName(k) { for (var i = 0; i < LINES.length; i++) if (LINES[i][0] === k) return LINES[i][1] + ' ' + LINES[i][2].toLowerCase(); return ''; }
  // the shell model tidied exactly as the server does it (cx_eq_tidy): long dashes and spaced hyphens become commas
  function tidy(v) {
    var s = String(v || '').replace(/\s+/g, ' ').trim().replace(/\s*[\u2014\u2013]\s*|\s+-\s+/g, ', ').replace(/,\s*,/g, ',');
    return s.replace(/^[ ,]+|[ ,]+$/g, '');
  }
  function ltidy(v) { return String(v || '').replace(/\s+/g, ' ').trim(); }   // the lead time keeps its dashes ("6 - 8 weeks")
  function plural(n, w) { return n + ' ' + w + (n === 1 ? '' : 's'); }
  function extraName(f) { return f.kind === 'proposal' ? 'Building proposal' : f.kindLabel; }   // CX5: as cx_extra_name()

  /* ---------- CX5: the driveway (D2) and the timing (T2) for this job, written into the agreement ---------- */
  var TM = D.terms || null;
  var T = TM ? { mode: TM.access.mode === 'ours' ? 'ours' : 'owner', text: TM.access.text || '', start: TM.timing.start || '', lead: TM.timing.lead == null ? TM.leadDefault : TM.timing.lead } : null;
  // the same tidying as cx5_clip(): one line, no merge-field braces, no full stop at the end
  function clip(v, n) { return String(v || '').replace(/[{}]/g, '').replace(/\s+/g, ' ').trim().replace(/[ .]+$/, '').slice(0, n); }
  function tStart() { return clip(T.start, 60); }
  function tLead() { return clip(T.lead, 40); }
  function tText() { return clip(T.text, 300); }
  var MON = 'January|February|March|April|May|June|July|August|September|October|November|December|Jan|Feb|Mar|Apr|Jun|Jul|Aug|Sept|Sep|Oct|Nov|Dec';
  function startPhrase(v) {   // mirrors cx5_start_phrase()
    var s = String(v || '').trim(); if (!s) return '';
    var fw = s.match(/^(early|mid|late|the|around|about|in|on|by|during)\b/i); if (fw) s = fw[1].toLowerCase() + s.slice(fw[1].length);
    if (/^(in|on|by|during|around|about)\b/.test(s)) return s;
    if (new RegExp('^(' + MON + ')\\.?\\s+\\d{1,2}(st|nd|rd|th)?\\b', 'i').test(s)) return 'on ' + s;
    return 'in ' + s;
  }
  function t2Text() {   // mirrors cx5_t2_text()
    var l = tLead();
    return 'Work on site is planned to start ' + startPhrase(tStart()) + ', once the permit has been issued (see Section 15). ' +
      (l ? 'Contractor will order the Shell and the pool equipment about ' + l + ' before the planned start, so that they arrive in time for it, ' : 'Contractor will order the Shell and the pool equipment in time for the planned start, ') +
      'and will confirm the start date with Owner in writing at least two weeks before work on site begins.';
  }
  function d2Text() {   // mirrors cx5_d2_text()
    return 'Driveways and the access route. The crane, the delivery truck and Contractor\u2019s equipment can crack or mark a driveway and rut a lawn on the way to the pool location, however carefully they are driven. ' +
      'On this Project, and despite anything in Section 2 or Section 20, repairing that damage is part of the Work and is included in the Contract Price. After the Work, Contractor will restore ' + (tText() || TM.restoreHint) +
      ' to a condition reasonably matching the photographs of the access route taken under this Section. This covers damage caused by the crane, the delivery truck or Contractor\u2019s equipment along the agreed access route and where the crane is set up. ' +
      'It does not cover damage that the photographs show was already there, or damage caused by Owner or by others.';
  }
  function drawWords() { return 'Holds the start date and the crane booking, and pays toward the Shell, which is ordered about ' + (tLead() || TM.leadDefault) + ' before the start'; }
  // step 4's draw rows as they are on the form now: the first draw due on signing whose words order something
  function drawOrders() {
    var m = document.getElementById('f_PAY_MODE'), f = document.getElementById('f_DRAW_ROWS'), rows = [];
    if (m && m.value === 'full') return 0;
    try { rows = JSON.parse((f && f.value) || '[]') || []; } catch (e) { rows = []; }
    for (var i = 0; i < rows.length; i++) {
      var r = rows[i] || {}, tr = String(r.trigger || ''), w = String(r.what || '');
      if (!/\bsign(ing|ed)?\b/i.test(tr)) continue;   // due on signing ("design" is not)
      var tw = (tr + ' ' + w).replace(/\bin order to\b/gi, '');
      if (/\b(order|orders|ordered|ordering|factory)\b/i.test(tw) && !/before the (planned )?start/i.test(tw)) return i + 1;   // mirrors cx5_draw_orders()
    }
    return 0;
  }
  function termChecks(add) {   // mirrors cx5_checks()
    if (!T) return;
    var ours = T.mode === 'ours', st = tStart(), ld = tLead();
    if (ours) { if (!tText()) add('block', 'Say what we repair', 'In Driveway and access route, type what you restore after the crane, for example: ' + TM.restoreHint + '.'); else add('ok', 'Driveway: we repair it', 'We restore ' + tText() + '.'); }
    if (st) {
      add('ok', 'Start on site: ' + st, ld ? 'Shell ordered about ' + ld + ' before the start' : 'Shell ordered in time for the start');
      if (!/\b(19|20)\d\d\b|\b(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\b|\b(spring|summer|fall|autumn|winter)\b/i.test(st)) add('warn', 'The planned start has no month or year', 'Type it the way it should read in the agreement, for example Early February 2027.');
      var bl = S.shell ? ltidy(S.shell.lead) : '';
      if (bl && ld && bl.toLowerCase() !== ld.toLowerCase()) add('warn', 'Check the shell lead time against the order date', 'Exhibit B says the lead time is ' + bl + '. Section 14 orders the shell about ' + ld + ' before the start. Make sure it arrives in time, or leave Exhibit B\'s lead time empty so it follows the start.');
    }
    var dn = st ? drawOrders() : 0;
    if (dn) add('block', 'Draw ' + dn + ' says it orders the shell at signing', 'With a planned start, the shell is ordered later. Press Use this wording in Timing, or change the words of draw ' + dn + ' in step 4.');
    (TM.quoteWarns || []).forEach(function (w) { add('warn', w[0], w[1]); });
    if (ours && !TM.tpl.d2) add('block', 'The template wording has changed (Section 10 or 20)', 'This setting cannot be written into the agreement until cx_terms.php is updated. Ask Claude, or switch the setting back to standard.');
    if (st && !TM.tpl.t2) add('block', 'The template wording has changed (Section 14 or the table at the top)', 'This setting cannot be written into the agreement until cx_terms.php is updated. Ask Claude, or switch the setting back to standard.');
  }

  /* ---------- state ---------- */
  var S = { picks: {}, extras: [], refs: [], open: null, showAdd: false, busy: null, msg: '', eq: null, eqAll: false, eqEdit: {} };
  (function init() {
    var sv = D.saved || {};
    var e = sv.eq || null, obj = function (o) { var r = {}; if (o && typeof o === 'object' && !Array.isArray(o)) for (var k in o) if (eqLine(k)) r[k] = String(o[k]); return r; };
    S.eq = e ? { lines: (e.lines || []).filter(eqLine), words: obj(e.words), names: obj(e.names), sub: e.sub ? 1 : 0, ok: e.ok ? 1 : 0 }
             : { lines: EQ.filter(function (l) { return l.guess; }).map(function (l) { return l.key; }), words: {}, names: {}, sub: 1, ok: 0 };
    fileSlots().forEach(function (s) {
      var v = sv.picks ? sv.picks[s.key] : undefined;
      var gone = typeof v === 'string' && v.indexOf('__missing:') === 0;
      if (gone) v = null;
      if (eqSlot(s) && (v === null || v === undefined || v === '')) v = gone ? '__pdf' : '__quote';   // as the server reads it (cx_clean): a PDF that has gone stays a PDF to pick
      S.picks[s.key] = (v === undefined) ? null : v;
    });
    S.eqKeep = (!EQ.length && sv.eq) ? sv.eq : null;   // the quote is unlocked for a change: send the list back as it was
    var sh = sv.shell || {};
    S.shell = SHELL ? { line: sh.line || '', model: sh.model || '', lead: sh.lead || '', edited: sh.edited ? 1 : 0 } : null;   // CX3: Exhibit B
    S.extras = (sv.extras || []).slice();
    S.refs = (sv.refs || []).slice();
  })();

  /* ---------- derived ---------- */
  function letters() {
    var out = [];
    D.slots.forEach(function (s) {
      if (s.fixed) { out.push({ letter: s.letter, slot: s.key, fixed: true }); return; }
      if (s.generated) { if (D.quote.signed) out.push({ letter: s.letter, slot: s.key, generated: s.generated }); return; }
      var v = S.picks[s.key];
      if (v === '__quote') { if (S.eq.lines.length) out.push({ letter: s.letter, slot: s.key, generated: 'equipment' }); return; }
      if (v === '__pdf') return;
      if (v && v !== 'none') out.push({ letter: s.letter, slot: s.key, file_id: v });
      else if (v === 'none') out.push({ letter: s.letter, slot: s.key, left_out: true });
    });
    S.extras.forEach(function (id, i) { out.push({ letter: extraLetter(i), slot: 'added', file_id: id }); });
    return out;
  }
  function extraLetter(i) { return D.letters ? (D.nextLetters[i] || '') : String(i + 1); }
  function checks() {
    var out = [];
    function add(level, title, sub) { out.push({ level: level, title: title, sub: sub || '' }); }
    function outside(s, f) { add('block', 'Exhibit ' + s.letter + ' is not in ' + SET.name, 'The ' + SET.name + ' folder holds this job\'s ' + s.label.toLowerCase() + '. Pick the set in it, or move ' + f.title + ' into it.'); }
    var fixed = D.slots.filter(function (s) { return s.fixed; });
    if (fixed.length) add('ok', fixed.map(function (s) { return s.letter; }).join(' and ') + ' are printed in the agreement', fixed.map(function (s) { return s.label; }).join(', '));
    if (SHELL) {   // mirrors cx_checks()
      var sh = S.shell, L = SHELL.letter, m = tidy(sh.model);
      if (!sh.line) add('block', 'Exhibit ' + L + ' needs the pool type', 'Pick Plungie or Little Pool Co in Exhibit ' + L + '.');
      else if (!m) add('block', 'Exhibit ' + L + ' needs the shell model', 'Type the pool model in Exhibit ' + L + '.');
      else if (sh.edited && SQ.model && (m !== SQ.model || (SQ.line && sh.line !== SQ.line))) add('warn', 'Exhibit ' + L + ' is not the pool on the quote', 'The signed quote says ' + (SQ.line ? lineName(SQ.line) + ', ' : '') + SQ.model + '. Exhibit ' + L + ' says ' + lineName(sh.line) + ', ' + m + '.');
      else add('ok', 'Exhibit ' + L + ': ' + m, lineName(sh.line) + ' · lead time ' + (ltidy(sh.lead) || (T && tStart() ? (tLead() ? 'ordered about ' + tLead() + ' before the planned start' : 'ordered in time for the planned start') : 'as Contractor confirms before ordering')));
    }
    D.slots.forEach(function (s) {
      if (s.fixed) return;
      if (s.generated) {
        if (D.quote.signed) add('ok', s.label + ' from the signed quote', money(D.quote.price) + ((D.quote.added > 0 || D.quote.fixed) ? ' (quote ' + money(D.quote.quote) + (D.quote.fixed ? ', corrections ' + (D.quote.fixed < 0 ? '-' : '+') + money(Math.abs(D.quote.fixed)) : '') + (D.quote.added > 0 ? ', ' + money(D.quote.added) + ' added' : '') + ')' : ''));   // CX6: and the corrections
        else if (D.quote.noQuote) add('block', 'No signed quote for Exhibit ' + s.letter, 'This agreement defines the Work by the quote. Untick "no portal quote" and get the quote signed.');
        else add('block', 'The quote is not signed', 'Exhibit ' + s.letter + ' is built from the signed quote.');
        return;
      }
      var v = S.picks[s.key], f = v && v !== 'none' ? byId(v) : null;
      if (v === '__quote') {
        var n = S.eq.lines.length;
        if (!n) add('block', 'Exhibit ' + s.letter + ' has nothing ticked', 'Tick the equipment from the signed quote, or leave Exhibit ' + s.letter + ' out.');
        else if (!S.eq.ok) add('warn', 'Check the equipment list', plural(n, 'line') + ' pre-ticked from the signed quote. Open Exhibit ' + s.letter + ' and press These are right.');
        else add('ok', s.label + ' from the signed quote', plural(n, 'item') + ', no prices');
        return;
      }
      if (s.optional) {
        if (v === null || v === undefined || v === '__pdf') add('warn', s.label + ' not decided', 'Upload it or leave it out.');
        else if (v === 'none') add('warn', 'No ' + s.label.toLowerCase(), 'The equipment will not be listed in the agreement.');
        else if (f && f.empty) add('block', 'Exhibit ' + s.letter + ' is an empty file', 'Upload it again.');
        else if (f && !setOK(f)) outside(s, f);
        else if (f) add('ok', s.label + ' attached', f.title);
        return;
      }
      if (!f) { add('block', 'Exhibit ' + s.letter + ' has no ' + s.label.toLowerCase(), SET && kindInSet(s.kind) ? 'Put the ' + s.label.toLowerCase() + ' in the ' + SET.name + ' folder, or upload them here.' : 'The agreement defines the work by these drawings.'); return; }
      if (f.empty) { add('block', 'Exhibit ' + s.letter + ' is an empty file', 'It is 0 bytes. Pick another or upload it again.'); return; }
      if (!setOK(f)) { outside(s, f); return; }
      if (isOld(f)) {
        var n = byId(f.newer);
        if (n && f.inSet && !n.inSet) { add('block', 'Exhibit ' + s.letter + ' is an older set', 'It is replaced by ' + n.title + ', in ' + n.folder + '. Move that into the ' + SET.name + ' folder and pick it.'); return; }
        add('block', 'Exhibit ' + s.letter + ' is an older set', n ? 'Use ' + n.title + ', issued ' + n.issuedLabel + '.' + (n.note ? ' ' + n.note.replace(/\.$/, '') + '.' : '') : 'A newer set exists.');
        return;
      }
      if (f.inSet) {
        add('ok', s.label + ' from ' + SET.name, f.title);
        var no = f.newerOut ? byId(f.newerOut) : null;
        if (no) add('warn', 'Newer ' + s.label.toLowerCase() + ' outside the folder', no.title + ', issued ' + no.issuedLabel + ', in ' + no.folder + '. The agreement uses the set in ' + SET.name + '.');
        return;
      }
      add('ok', s.label + ' are the latest' + (f.sealedBy ? ' sealed' : '') + ' set', f.title);
    });
    var cad = S.refs.concat(S.extras).some(function (id) { var f = byId(id); return f && f.type === 'DWG'; });
    if (cad) add('warn', 'A CAD file is shared', 'The client probably cannot open a DWG. Share the PDF.');
    S.extras.forEach(function (id) { var f = byId(id); if (f && !setOK(f)) add('block', f.title + ' is not in ' + SET.name, 'Move it into the ' + SET.name + ' folder, or remove it from the exhibits.'); });
    S.extras.forEach(function (id) { var f = byId(id); if (f && isOld(f)) add('warn', f.title + ' is an older file', 'A newer one of its kind is in Documents.'); });
    S.extras.forEach(function (id, i) { var f = byId(id); if (f && f.kind === 'proposal') add('ok', 'Exhibit ' + extraLetter(i) + ': the building proposal is part of the agreement', 'Where it differs from the agreement or the other exhibits, they win (Section 3).'); });   // CX5 (P1)
    if (S.refs.some(function (id) { var f = byId(id); return f && f.kind === 'proposal'; })) add('ok', 'Proposal shared for reference only', 'Not part of the agreement. To make it part, add it as an exhibit.');
    termChecks(add);   // CX5
    (TM && TM.cx6 || []).forEach(function (c) { add(c.level, c.title, c.sub); });   // CX6: corrections and draws in 18s, as saved
    return out;
  }
  function payload() {
    var ck = checks();
    var undecided = fileSlots().filter(function (s) { var v = S.picks[s.key]; return v === null || v === undefined || v === '__pdf'; }).map(function (s) { return s.key; });
    var out = { exhibits: letters(), undecided: undecided, refs: S.refs.slice(), blocked: ck.some(function (k) { return k.level === 'block'; }), open_items: ck.filter(function (k) { return k.level !== 'ok'; }).length };
    if (S.shell) out.shell = { line: S.shell.line, model: S.shell.model, lead: S.shell.lead, edited: S.shell.edited ? 1 : 0 };
    if (T) { out.access = { mode: T.mode, text: T.text }; out.timing = { start: T.start, lead: T.lead }; }   // CX5
    if (EQ.length) out.eq = { lines: S.eq.lines.slice(), words: S.eq.words, names: S.eq.names, sub: S.eq.sub ? 1 : 0, ok: S.eq.ok ? 1 : 0 };   // kept whichever way F is going
    else if (S.eqKeep) out.eq = S.eqKeep;
    fileSlots().forEach(function (s) {
      if (S.picks[s.key] === '__quote') out.eqmode = s.key;
      else if (S.picks[s.key] === '__pdf') out.eqpdf = s.key;
    });
    return out;
  }
  function orderShort(exh) {
    var by = {}; exh.forEach(function (e) { by[e.slot === 'added' ? 'added:' + e.letter : e.slot] = e; });
    var l = [];
    (D.order || []).forEach(function (k) {
      if (k === 'added') { exh.forEach(function (e) { if (e.slot === 'added') l.push(e.letter); }); return; }
      if (by[k] && !by[k].left_out) l.push(by[k].letter);
    });
    return l;
  }
  function andList(a) { return a.length > 1 ? a.slice(0, -1).join(', ') + ' and ' + a[a.length - 1] : a.join(''); }

  /* ---------- pieces ---------- */
  var ICON_CHECK = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5 10 17l9-10"/></svg>';
  var ICON_ALERT = '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" aria-hidden="true"><path d="M12 7v6"/><path d="M12 17.5v.01"/></svg>';
  var ICON_UP = '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V4"/><path d="m7 9 5-5 5 5"/><path d="M4 20h16"/></svg>';
  var ICON_NONE = '<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="8"/><path d="m6.5 17.5 11-11"/></svg>';
  var ICON_LOCK = '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>';
  var ICON_LIST = '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 6h11M9 12h11M9 18h11"/><path d="m3.5 6 1.2 1.2L7 4.8M3.5 12l1.2 1.2L7 10.8"/><path d="M4 18h2"/></svg>';
  var ICON_PEN = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16z"/><path d="m13.5 6.5 4 4"/></svg>';
  var ICON_DOC = '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M9 13h6M9 17h6"/></svg>';

  function art(f, big) {
    if (f.thumb) return '<img src="' + esc(f.thumb) + '" alt="" loading="lazy" data-pdf="' + (f.type === 'PDF' ? esc(f.url) : '') + '" data-fid="' + esc(f.id) + '">';
    return '<span class="cx-docart">' + (f.type === 'DWG' ? '<b>DWG</b>' : '<span></span><span></span><span></span><span style="width:80%"></span><span></span>') + '</span>';
  }
  function tagsFor(f) {
    var t = [];
    if (f.sealedBy) t.push('<span class="cx-tag seal">Sealed · ' + esc(f.sealedBy) + '</span>');
    if (f.note) t.push('<span class="cx-tag ' + (isOld(f) ? 'warn' : 'ok') + '">' + esc(f.note) + '</span>');
    if (isOld(f)) t.push('<span class="cx-tag warn">Older</span>');
    if (f.empty) t.push('<span class="cx-tag block">Empty file, 0 bytes</span>');
    return t.length ? '<span class="cx-tags">' + t.join('') + '</span>' : '';
  }
  function fileLine(f) {
    var src = f.issuedSrc === 'name' ? ' (from the file name)' : (f.issuedSrc === 'upload' ? ' (the upload date)' : '');
    return (f.issuedLabel && f.issuedSrc !== 'upload' ? 'Issued ' + f.issuedLabel + src + ' · ' : '') + f.meta;
  }

  function shellHTML(s) {
    var sh = S.shell, m = tidy(sh.model), bad = !sh.line || !m;
    var off = sh.edited && SQ.model && (m !== SQ.model || (SQ.line && sh.line !== SQ.line));
    var seg = LINES.map(function (l) {
      return '<button type="button" class="cx-shl" aria-pressed="' + (sh.line === l[0]) + '" data-act="shline" data-line="' + l[0] + '"><b>' + l[1] + '</b><span>' + l[2] + '</span></button>';
    }).join('');
    return '<section class="cx-slot is-shell' + (bad ? ' warn' : '') + '" id="cx-slot-' + s.key + '" aria-label="Exhibit ' + s.letter + ', ' + esc(s.label) + '"><div class="cx-row">' +
      '<span class="cx-letter" aria-hidden="true">' + s.letter + '</span>' +
      '<div class="cx-info"><span class="cx-caps">Exhibit ' + s.letter + ' · ' + esc(s.label) + '</span><span class="cx-ttl">' + (m ? esc(m) : 'Pick the pool type') + '</span>' +
      '<span class="cx-meta">Printed in the agreement. Only the column for this pool prints.</span>' +
      '<span class="cx-tags">' + (bad ? '<span class="cx-tag block">Not filled in</span>' : (sh.edited ? (off ? '<span class="cx-tag warn">Not the pool on the quote</span>' : '<span class="cx-tag plain">Typed by you</span>') : '<span class="cx-tag gen">From the signed quote</span>')) + '</span></div></div>' +
      '<div class="cx-shbox"><div class="cx-shseg" role="group" aria-label="Pool type">' + seg + '</div>' +
      '<label class="cx-shf"><span>Shell model</span><input type="text" maxlength="120" data-shell="model" value="' + esc(sh.model) + '" placeholder="e.g. Plungie Max, 20\' x 10\'"></label>' +
      '<label class="cx-shf"><span>Lead time</span><input type="text" maxlength="80" data-shell="lead" value="' + esc(sh.lead) + '" placeholder="e.g. 6 to 8 weeks"></label>' +
      '<span class="cx-small cx-shnote">' + (sh.lead ? '' : 'Lead time left empty prints: ' + esc(T && tStart() ? (tLead() ? 'Ordered about ' + tLead() + ' before the planned start. See Section 14.' : 'Ordered in time for the planned start. See Section 14.') : (D.shellLead || ''))) + '</span>' +
      (sh.edited && SQ.model ? '<button type="button" class="cx-btn ghost small" data-act="shreset">Use the quote\'s pool: ' + esc(SQ.model) + '</button>' : '') + '</div></section>';
  }
  /* CX5: the two cards for this job. What they change is shown underneath, word for word. */
  var ICON_TRUCK = '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 16V7h11v9"/><path d="M13 10h4l3 3v3h-7"/><circle cx="6" cy="17.5" r="1.8"/><circle cx="17" cy="17.5" r="1.8"/></svg>';
  var ICON_CAL = '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/><path d="m9 15 2 2 4-4"/></svg>';
  function termsHTML() {
    if (!T) return '';
    var ours = T.mode === 'ours', st = tStart(), dn = st ? drawOrders() : 0;
    var seg = function (act, cur, opts) {
      return '<div class="cx-shseg" role="group">' + opts.map(function (o) { return '<button type="button" class="cx-shl" aria-pressed="' + (cur === o[0]) + '" data-act="' + act + '" data-v="' + o[0] + '"><b>' + o[1] + '</b><span>' + o[2] + '</span></button>'; }).join('') + '</div>';
    };
    var drive = '<section class="cx-slot cx-term' + (ours && !tText() ? ' warn' : '') + '" id="cx-term-drive" aria-label="Access route and driveway"><div class="cx-row">' +
      '<span class="cx-letter cx-tmico" aria-hidden="true">' + ICON_TRUCK + '</span><div class="cx-info"><span class="cx-caps">Section 10 · Access route and driveway</span>' +
      '<span class="cx-ttl">' + (ours ? 'We repair it, as part of this job' : 'The owner (standard)') + '</span><span class="cx-meta">Who repairs crane and truck damage to the driveway and lawn on the way in.</span></div></div>' +
      '<div class="cx-shbox">' + seg('tmode', T.mode, [['owner', 'The owner', 'Standard wording'], ['ours', 'We repair it', 'Part of this job']]) +
      (ours ? '<label class="cx-shf cx-tmwide"><span>What we restore</span><textarea rows="2" maxlength="300" data-term="text" placeholder="e.g. ' + esc(TM.restoreHint) + '">' + esc(T.text) + '</textarea></label>' +
        (!tText() ? '<button type="button" class="cx-btn ghost small" data-act="thint">Use: ' + esc(TM.restoreHint) + '</button>' : '') : '') +
      '<div class="cx-tmprev"><span class="cx-caps">' + (ours ? 'Section 10 will say' : 'Section 10 stays as the template has it') + '</span>' +
      (ours ? '<p>' + esc(d2Text()) + '</p><p class="cx-small">Section 20 drops its line about access damage. Each owner ticks: <b>' + esc(TM.ack) + '</b></p>'
        : '<p class="cx-small">Damage along the access route is the owner\'s to repair, unless we were negligent. Each owner ticks that before signing.</p>') + '</div></div></section>';
    var time = '<section class="cx-slot cx-term' + (dn ? ' warn' : '') + '" id="cx-term-time" aria-label="Timing"><div class="cx-row">' +
      '<span class="cx-letter cx-tmico" aria-hidden="true">' + ICON_CAL + '</span><div class="cx-info"><span class="cx-caps">Section 14 · Timing</span>' +
      '<span class="cx-ttl">' + (st ? 'Start on site ' + esc(startPhrase(st)) : 'No planned start (standard wording)') + '</span><span class="cx-meta">Signed now, built later? Put the planned start here. Leave it empty and Section 14 stays as it is.</span></div></div>' +
      '<div class="cx-shbox"><label class="cx-shf"><span>Planned start on site</span><input type="text" maxlength="60" data-term="start" value="' + esc(T.start) + '" placeholder="e.g. Early February 2027"></label>' +
      '<label class="cx-shf"><span>Shell ordered, before the start</span><input type="text" maxlength="40" data-term="lead" value="' + esc(T.lead) + '" placeholder="e.g. 6 to 8 weeks"></label>' +
      (st ? '<div class="cx-tmprev"><span class="cx-caps">Section 14 will say</span><p>' + esc(t2Text()) + '</p><p class="cx-small">The table at the top gets a Start on site row, and the Shell is no longer ordered at signing. The first draw is still paid on signing.</p></div>' : '') +
      (dn ? '<div class="cx-notice" role="note"><span>Draw ' + dn + ' in step 4 says it orders the shell on signing. Change its words to: <b>' + esc(drawWords()) + '</b></span>' +
        (window.cxPay ? '<button type="button" class="cx-btn small" data-act="tdraw" data-n="' + dn + '">Use this wording</button>' : '') + '</div>' : '') +
      '</div></section>';
    return '<h3 class="cx-h" style="margin-top:12px">Written into the agreement for this job</h3>' + drive + time;
  }
  function fixedHTML(s) {
    if (s.shell && S.shell) return shellHTML(s);
    return '<section class="cx-slot fixed" aria-label="Exhibit ' + s.letter + ', ' + esc(s.label) + '"><div class="cx-row">' +
      '<span class="cx-letter sm" aria-hidden="true">' + s.letter + '</span>' +
      '<div class="cx-info"><span class="cx-caps">Exhibit ' + s.letter + ' · ' + esc(s.label) + '</span><span class="cx-meta">' + esc(s.sub || 'Printed in the agreement.') + '</span></div>' +
      '<span class="cx-tag plain">In the agreement</span></div></section>';
  }
  function generatedHTML(s) {
    var q = D.quote, title, meta;
    if (q.signed) { title = 'From the signed quote'; meta = 'Every line of the signed quote, in its own words, and the contract price of ' + money(q.price) + ((q.added > 0 || q.fixed) ? ': the quote, ' + money(q.quote) + (q.fixed ? ', corrected by ' + (q.fixed < 0 ? '-' : '+') + money(Math.abs(q.fixed)) : '') + (q.added > 0 ? ', plus ' + money(q.added) + ' added after signing' : '') : '') + '. Pulled from the quote automatically, nothing to attach or retype.'; }   // CX6
    else if (q.noQuote) { title = 'No signed quote'; meta = 'Exhibit ' + s.letter + ' is built from the signed quote, and this agreement defines the Work by it. Untick "no portal quote" and get the quote signed.'; }
    else { title = 'Waiting on the signed quote'; meta = 'Exhibit ' + s.letter + ' is built from the signed quote. It fills itself once the client signs.'; }
    return '<section class="cx-slot gen' + (q.signed ? '' : ' warn') + '" aria-label="Exhibit ' + s.letter + ', ' + esc(s.label) + '"><div class="cx-row">' +
      '<span class="cx-letter" aria-hidden="true">' + s.letter + '</span>' +
      '<div class="cx-mini lock" aria-hidden="true">' + ICON_LOCK + '</div>' +
      '<div class="cx-info"><span class="cx-caps">Exhibit ' + s.letter + ' · ' + esc(s.label) + '</span><span class="cx-ttl">' + esc(title) + '</span>' +
      '<span class="cx-meta">' + esc(meta) + '</span><span class="cx-tags"><span class="cx-tag gen">' + (q.signed ? 'Generated · signed ' + esc(q.date) : 'Generated') + '</span></span></div></div></section>';
  }

  /* Exhibit F from the signed quote: a tick list of every quote line, the equipment ticked to start */
  function eqLineHTML(l) {
    var on = S.eq.lines.indexOf(l.key) >= 0, edit = on && S.eqEdit[l.key];
    var models = eqOwn(l) ? modelWords(eqName(l) + ' ' + eqWords(l)) : (l.models || []);
    var src = { opt: 'Option the client picked', extra: 'Added after signing' }[l.src] || '';   // base lines and upgrades need no label
    var h = '<div class="cx-eqline' + (on ? ' on' : '') + '"><div class="cx-eqrow">' +
      '<button type="button" class="cx-eqpick" aria-pressed="' + on + '" data-act="eqtick" data-key="' + esc(l.key) + '"><span class="cx-box" aria-hidden="true">' + (on ? ICON_CHECK : '') + '</span>' +
      '<span class="cx-picktxt"><span class="cx-pickttl">' + esc(eqName(l)) + '</span>' + (eqWords(l) ? '<span class="cx-meta' + (on ? '' : ' cx-clamp') + '">' + esc(eqWords(l)) + '</span>' : '') +
      '<span class="cx-tags">' + (src ? '<span class="cx-tag plain">' + esc(src) + '</span>' : '') + (on && eqOwn(l) ? '<span class="cx-tag gen">' + ICON_PEN + ' Your wording</span>' : '') +
      (on && models.length ? '<span class="cx-tag warn">' + ICON_ALERT + ' May name a model: ' + esc(models.join(', ')) + '</span>' : '') + '</span></span></button>' +
      (on ? '<button type="button" class="cx-btn ghost small" aria-expanded="' + !!edit + '" data-act="eqedit" data-key="' + esc(l.key) + '">' + ICON_PEN + (edit ? 'Done' : 'Change the wording') + '</button>' : '') + '</div>';
    if (edit) {
      var id = 'cx-eq-' + l.key.replace(/[^a-z0-9]/gi, '');
      h += '<div class="cx-eqedit"><label for="' + id + '-n">Name in the agreement</label><input id="' + id + '-n" type="text" maxlength="120" data-eqname="' + esc(l.key) + '" value="' + esc(eqName(l)) + '">' +
        '<label for="' + id + '-w">Description in the agreement</label><textarea id="' + id + '-w" rows="3" maxlength="600" data-eqwords="' + esc(l.key) + '">' + esc(eqWords(l)) + '</textarea>' +
        '<span class="cx-small">Describe what it is and what it does. No model numbers, no prices.</span>' +
        '<span class="cx-eqbtns">' + (eqOwn(l) ? '<button type="button" class="cx-btn small" data-act="eqreset" data-key="' + esc(l.key) + '">Use the quote\'s words</button>' : '') +
        '<button type="button" class="cx-btn small" data-act="eqedit" data-key="' + esc(l.key) + '">Done</button></span></div>';
    }
    return h + '</div>';
  }
  function eqHTML(s) {
    var n = S.eq.lines.length, auto = !S.eq.ok || !n;
    var open = S.open === s.key || auto;
    var cls = 'cx-slot eq' + (open ? ' open' : '') + (!n ? ' warn' : (S.eq.ok ? ' done' : ' warn'));
    var tag = !n ? '<span class="cx-tag block">Nothing ticked</span>' : (S.eq.ok ? '<span class="cx-tag ok">' + ICON_CHECK.replace(/15/g, '13') + ' Checked</span>' : '<span class="cx-tag warn">Not checked yet</span>');
    var head = '<div class="cx-row"><span class="cx-letter" aria-hidden="true">' + s.letter + '</span><div class="cx-mini eqmini' + (S.eq.ok && n ? '' : ' warn') + '" aria-hidden="true">' + ICON_LIST + '<b>' + n + '</b></div>' +
      '<div class="cx-info"><span class="cx-caps">Exhibit ' + s.letter + ' · ' + esc(s.label) + '</span><span class="cx-ttl">From the signed quote</span>' +
      '<span class="cx-meta">' + n + ' of ' + EQ.length + ' quote lines ticked. Printed in the agreement by name and description, never with prices.</span><span class="cx-tags">' + tag + '</span></div>' +
      '<div class="cx-actions">' + (auto ? '' : '<button type="button" class="cx-btn" aria-expanded="' + open + '" data-act="toggle" data-slot="' + s.key + '">' + (open ? 'Done' : 'Change') + '</button>') + '</div></div>';
    if (!open) return '<section class="' + cls + '" id="cx-slot-' + s.key + '" aria-label="Exhibit ' + s.letter + ', ' + esc(s.label) + '">' + head + '</section>';
    var shown = EQ.filter(function (l) { return l.guess || S.eq.lines.indexOf(l.key) >= 0; });
    var rest = EQ.filter(function (l) { return shown.indexOf(l) < 0; });
    var list = (S.eqAll ? EQ : shown).map(eqLineHTML).join('');
    var sub = '<button type="button" class="cx-pick cx-eqsub" aria-pressed="' + !!S.eq.sub + '" data-act="eqsub"><span class="cx-box" aria-hidden="true">' + (S.eq.sub ? ICON_CHECK : '') + '</span>' +
      '<span class="cx-picktxt"><span class="cx-pickttl">Print the substitution line</span><span class="cx-meta">Where an item is discontinued or unavailable when it is ordered, Contractor may install an item of equal or better function and quality, and will tell Owner before it is installed.</span></span></button>';
    var body = '<div class="cx-expand"><span class="cx-lead">Ticked lines go into Exhibit ' + s.letter + '. The equipment is ticked to start: untick anything that is not equipment, tick anything that is. ' +
      'If a description names a model, change the wording.' + (D.equip.date ? ' Quote signed ' + esc(D.equip.date) + '.' : '') + '</span>' +
      '<div class="cx-eqlist" role="group" aria-label="Quote lines for Exhibit ' + s.letter + '">' + list + '</div>' +
      (rest.length ? '<button type="button" class="cx-btn ghost link cx-eqmore" aria-expanded="' + S.eqAll + '" data-act="eqall">' + (S.eqAll ? 'Show only the equipment' : 'Show the other ' + plural(rest.length, 'line') + ' (site work, hardscape, fencing and the rest)') + '</button>' : '') +
      sub +
      '<div class="cx-eqfoot"><button type="button" class="cx-btn ok" data-act="eqok" data-slot="' + s.key + '"' + (n ? '' : ' disabled') + '>' + ICON_CHECK + 'These are right</button>' +
      '<button type="button" class="cx-btn ghost" data-act="eqpdf" data-slot="' + s.key + '">Use a PDF instead</button>' +
      '<button type="button" class="cx-btn ghost" data-act="leaveout" data-slot="' + s.key + '">Leave it out</button></div></div>';
    return '<section class="' + cls + '" id="cx-slot-' + s.key + '" aria-label="Exhibit ' + s.letter + ', ' + esc(s.label) + '">' + head + body + '</section>';
  }

  function slotHTML(s) {
    if (s.fixed) return fixedHTML(s);
    if (s.generated) return generatedHTML(s);
    if (S.picks[s.key] === '__quote' && eqSlot(s)) return eqHTML(s);
    var v = S.picks[s.key]; if (v === '__pdf') v = null;
    var f = v && v !== 'none' ? byId(v) : null;
    var undecided = s.optional && (v === null || v === undefined);
    var none = !f && v !== 'none' && !s.optional;
    var open = S.open === s.key || undecided || (none && !slotFiles(s.kind).length);
    var rec = recommended(s.kind);
    var cls = 'cx-slot' + (open && !undecided ? ' open' : '') + (undecided ? ' empty' : '') + ((f && (isOld(f) || f.empty)) || v === 'none' || none ? ' warn' : '');
    var mini, title, meta, tags = '';
    if (f) { mini = '<div class="cx-mini" aria-hidden="true">' + art(f) + '</div>'; title = esc(f.title); meta = esc(fileLine(f)); tags = tagsFor(f); }
    else if (v === 'none') { mini = '<div class="cx-mini dash warn" aria-hidden="true">' + ICON_NONE + '</div>'; title = '<span class="cx-warntxt">Left out</span>'; meta = 'The equipment will not be listed in the agreement.'; }
    else { mini = '<div class="cx-mini dash" aria-hidden="true">' + ICON_UP + '</div>'; title = 'Nothing attached yet'; meta = s.optional ? 'The one thing left to decide on this page.' : (slotFiles(s.kind).length ? 'Pick the set the work is built to.' : (SET && kindInSet(s.kind) ? 'The ' + esc(SET.name) + ' folder has no usable ' + esc(s.label.toLowerCase()) + '. Move the set into it in Documents, or upload it here.' : 'No ' + esc(s.label.toLowerCase()) + ' in Documents yet. Upload them here, or mark a file in Documents as ' + esc(s.label.toLowerCase()) + '.')); }

    var actions = '';
    if (f) actions += '<a class="cx-btn ghost" href="' + esc(f.url) + '" target="_blank" rel="noopener">Preview</a>';
    if (!undecided && !(none && !slotFiles(s.kind).length)) actions += '<button type="button" class="cx-btn" aria-expanded="' + (open ? 'true' : 'false') + '" data-act="toggle" data-slot="' + s.key + '">' + (open ? 'Done' : (f ? 'Change' : 'Choose')) + '</button>';

    var notes = '';
    if (f && !setOK(f)) notes += '<div class="cx-notice" role="note"><span>This set is in ' + esc(f.folder) + ', not in the <b>' + esc(SET.name) + '</b> folder. Move it there in Documents' + (rec ? ', or use the one that is there: <b>' + esc(rec.title) + '</b>' : '') + '.</span>' + (rec ? '<button type="button" class="cx-btn small" data-act="pick" data-slot="' + s.key + '" data-id="' + esc(rec.id) + '">Use it</button>' : '') + '</div>';
    else if (f && f.inSet && f.newerOut && byId(f.newerOut)) { var no = byId(f.newerOut); notes += '<div class="cx-notice info" role="note"><span>A newer set is outside the folder: <b>' + esc(no.title) + '</b>, issued ' + esc(no.issuedLabel) + ', in ' + esc(no.folder) + '. The agreement uses the set in ' + esc(SET.name) + '. If the newer one should be in the contract, move it into the folder.</span></div>'; }
    if (f && setOK(f) && isOld(f) && rec && rec.id !== f.id) notes += '<div class="cx-notice" role="note"><span>A newer set is in Documents: <b>' + esc(rec.title) + '</b>, issued ' + esc(rec.issuedLabel) + (rec.note ? '. ' + esc(rec.note) : '') + '.</span><button type="button" class="cx-btn small" data-act="pick" data-slot="' + s.key + '" data-id="' + esc(rec.id) + '">Use it</button></div>';
    if (D.released) {
      var re = (D.released.exhibits || []).filter(function (e) { return e.slot === s.key; })[0];
      if (re && re.file && rec && rec.id !== re.file && rec.issued > (re.issued || '')) notes += '<div class="cx-notice info" role="note"><span>Newer revision available since v' + D.released.v + ' went to the client: <b>' + esc(rec.title) + '</b>. The signed agreement keeps the old set, so the change needs a change order.</span></div>';
    }

    var body = '';
    if (open) {
      var qcard = eqSlot(s) ? ['<button type="button" class="cx-card" data-act="buildq" data-slot="' + s.key + '"><span class="cx-drop eqdrop" aria-hidden="true">' + ICON_LIST + 'From the signed quote</span>' +
        '<span class="cx-cardtxt"><span class="cx-cardttl">Build it from the signed quote</span><span class="cx-meta">' + plural(S.eq.lines.length, 'line') + ' ticked. Names and descriptions, no prices</span></span><span class="cx-tags"><span class="cx-tag ok">Recommended</span></span></button>'] : [];
      var cards = qcard.concat(slotFiles(s.kind).map(function (o) {
        var sel = v === o.id, isRec = rec && o.id === rec.id && !eqSlot(s);
        return '<button type="button" class="cx-card' + (o.empty ? ' dis' : '') + '" aria-pressed="' + sel + '" data-act="pick" data-slot="' + s.key + '" data-id="' + esc(o.id) + '"' + (o.empty ? ' disabled' : '') + '>' +
          (isRec ? '<span class="cx-rec">Recommended</span>' : '') + (sel ? '<span class="cx-tick" aria-hidden="true">' + ICON_CHECK + '</span>' : '') +
          '<span class="cx-thumb' + (isOld(o) ? ' old' : '') + '" aria-hidden="true">' + art(o, true) + '</span>' +
          '<span class="cx-cardtxt"><span class="cx-cardttl">' + esc(o.title) + '</span><span class="cx-meta">' + esc(fileLine(o)) + '</span></span>' + tagsFor(o) + '</button>';
      }));
      if (s.upload) {
        cards.push('<button type="button" class="cx-card" data-act="upload" data-slot="' + s.key + '"' + (S.busy === s.key ? ' disabled' : '') + '><span class="cx-drop" aria-hidden="true">' + ICON_UP + (S.busy === s.key ? 'Uploading...' : 'Choose the PDF') + '</span>' +
          '<span class="cx-cardtxt"><span class="cx-cardttl">' + (f ? 'Upload a new version' : 'Upload the ' + esc(s.label.toLowerCase())) + '</span><span class="cx-meta">' + (SET ? 'PDF, saved to the ' + esc(SET.name) + ' folder and attached here' : 'PDF, saved to Documents as ' + esc(s.label.toLowerCase()) + ' and attached here') + '</span></span></button>');
      }
      if (s.optional) {
        cards.push('<button type="button" class="cx-card" aria-pressed="' + (v === 'none') + '" data-act="leaveout" data-slot="' + s.key + '">' + (v === 'none' ? '<span class="cx-tick" aria-hidden="true">' + ICON_CHECK + '</span>' : '') +
          '<span class="cx-none" aria-hidden="true">' + ICON_NONE + '</span><span class="cx-cardtxt"><span class="cx-cardttl">Leave it out</span><span class="cx-meta">The agreement goes without it</span></span>' +
          '<span class="cx-tags"><span class="cx-tag warn">Not listed</span></span></button>');
      }
      var pin = SET && kindInSet(s.kind);
      var lead = s.optional ? (eqSlot(s) ? 'Build it from the signed quote, upload a PDF, pick one from ' + (pin ? 'the ' + SET.name + ' folder' : 'Documents') + ', or leave it out.' : (pin ? 'Upload it, pick one from the ' + SET.name + ' folder, or leave it out.' : 'Upload it, pick one from Documents, or leave it out.')) : (slotFiles(s.kind).length ? (pin ? 'Only the ' + s.label.toLowerCase() + ' in the ' + SET.name + ' folder are offered.' : 'Pick the set the work is built to. Older sets stay here, but they are marked.') : 'Upload the ' + s.label.toLowerCase() + ' here as a PDF.');
      body = '<div class="cx-expand"><span class="cx-lead">' + lead + (S.msg && S.open === s.key ? ' <b class="cx-err">' + esc(S.msg) + '</b>' : '') + '</span>' +
        '<div class="cx-grid" role="group" aria-label="Choose the file for Exhibit ' + s.letter + '">' + cards.join('') + '</div></div>';
    }
    return '<section class="' + cls + '" id="cx-slot-' + s.key + '" aria-label="Exhibit ' + s.letter + ', ' + esc(s.label) + '"><div class="cx-row">' +
      '<span class="cx-letter" aria-hidden="true">' + s.letter + '</span>' + mini +
      '<div class="cx-info"><span class="cx-caps">Exhibit ' + s.letter + ' · ' + esc(s.label) + '</span><span class="cx-ttl">' + title + '</span><span class="cx-meta">' + meta + '</span>' + tags + '</div>' +
      '<div class="cx-actions">' + actions + '</div></div>' + notes + body + '</section>';
  }

  function render() {
    var ck = checks(), p = payload();
    var blocks = ck.filter(function (k) { return k.level === 'block'; }).length;
    var n = p.open_items;
    var tone = blocks ? 'block' : (n ? 'warn' : 'ok');
    var statusText = n === 0 ? 'Documents ready to send' : (n === 1 ? '1 thing to decide before you send' : n + ' things to decide before you send');

    var used = {}; p.exhibits.forEach(function (e) { if (e.file_id) used[e.file_id] = 1; });
    var kinds = slotKinds();
    var extrasHTML = S.extras.map(function (id, i) {
      var f = byId(id); if (!f) return '';
      var L = extraLetter(i);
      return '<section class="cx-slot" aria-label="' + (D.letters ? 'Exhibit ' + L : 'Document ' + L) + '"><div class="cx-row"><span class="cx-letter" aria-hidden="true">' + esc(L) + '</span>' +
        '<div class="cx-mini" aria-hidden="true">' + art(f) + '</div><div class="cx-info"><span class="cx-caps">' + (D.letters ? 'Exhibit ' + L : 'Attached document ' + L) + ' · ' + esc(extraName(f)) + ', added by you</span><span class="cx-ttl">' + esc(f.title) + '</span><span class="cx-meta">' + esc(fileLine(f)) + (f.kind === 'proposal' ? '. Part of the agreement, below everything else: where it differs, the agreement and the other exhibits win.' : '') + '</span>' + tagsFor(f) + '</div>' +
        '<div class="cx-actions"><a class="cx-btn ghost" href="' + esc(f.url) + '" target="_blank" rel="noopener">Preview</a><button type="button" class="cx-btn ghost" data-act="rmextra" data-id="' + esc(f.id) + '">Remove</button></div></div></section>';
    }).join('');

    var addable = D.files.filter(function (f) { return NO_EX.indexOf(f.kind) < 0 && (f.kind !== 'proposal' || f.suggest) && f.type !== 'IMG' && f.type !== 'VIDEO' && !used[f.id] && !isOld(f) && !f.empty && kinds.indexOf(f.kind) < 0 && setOK(f); });
    var nextL = extraLetter(S.extras.length);
    var addHTML = '<div class="cx-addwrap"><button type="button" class="cx-btn ghost link" aria-expanded="' + S.showAdd + '" data-act="toggleadd">' + (S.showAdd ? 'Close the job files' : '+ Add another ' + (D.letters ? 'exhibit' : 'document') + ' from the job files') + '</button>' +
      (S.showAdd ? '<div class="cx-addbox">' + (addable.length ? addable.map(function (f) {
        return '<div class="cx-addrow"><span class="cx-type">' + esc(f.type) + '</span><span class="cx-addtxt"><span class="cx-addttl">' + esc(f.title) + '</span><span class="cx-meta">' + esc(f.kindLabel) + (f.issuedLabel ? ' · ' + esc(f.issuedLabel) : '') + '</span></span>' +
          '<button type="button" class="cx-btn" data-act="addextra" data-id="' + esc(f.id) + '">Add as ' + (D.letters ? 'Exhibit ' : 'document ') + esc(nextL) + '</button></div>';
      }).join('') : '<div class="cx-addrow cx-meta">Nothing else on this job can be an exhibit.</div>') +
      '<p class="cx-small">Photos are not offered here. They can only be shared for reference. The client\'s own proposal can be added here, below everything else in the order of precedence.</p></div>' : '') + '</div>';

    var refCands = D.files.filter(function (f) { return f.kind !== 'photo' && !isOld(f) && !f.empty && !used[f.id] && kinds.indexOf(f.kind) < 0; });
    var photos = D.files.filter(function (f) { return f.kind === 'photo'; });
    var refRow = function (key, title, meta, on, suggested, type) {
      return '<button type="button" class="cx-pick" aria-pressed="' + on + '" data-act="ref" data-id="' + esc(key) + '"><span class="cx-box" aria-hidden="true">' + (on ? ICON_CHECK : '') + '</span>' +
        '<span class="cx-picktxt"><span class="cx-pickttl">' + esc(title) + '</span><span class="cx-meta">' + esc(meta) + '</span></span>' +
        (type === 'DWG' ? '<span class="cx-tag warn">CAD file</span>' : '') + (suggested ? '<span class="cx-tag seal">Suggested</span>' : '') + '</button>';
    };
    var photosOn = photos.length && photos.every(function (f) { return S.refs.indexOf(f.id) >= 0; });
    var refsHTML = refCands.map(function (f) { return refRow(f.id, f.title, f.kindLabel + ((f.kind === 'other' || (f.kind === 'proposal' && !f.suggest)) && f.folder ? ', in ' + f.folder : '') + (f.issuedLabel ? ' · ' + f.issuedLabel : ''), S.refs.indexOf(f.id) >= 0, !!f.suggest, f.type); }).join('') +
      (photos.length ? refRow('__photos', 'Photos and sketches', photos.length + ' files', photosOn, false) : '');
    if (!refCands.length && !photos.length) refsHTML = '<p class="cx-small">No other files on this job.</p>';

    var tabs = D.slots.map(function (s) {
      var v = S.picks[s.key], f = v && v !== 'none' ? byId(v) : null, value, warn = false, empty = false;
      if (s.fixed) { value = 'Printed in the agreement'; if (s.shell && S.shell) { value = tidy(S.shell.model) || 'Pick the pool type'; warn = !S.shell.line || !tidy(S.shell.model); empty = warn; } }
      else if (s.generated) { value = D.quote.signed ? 'Signed quote · ' + money(D.quote.price) : 'Waiting on the signed quote'; warn = !D.quote.signed; }
      else if (v === '__quote') { value = S.eq.lines.length ? 'From the signed quote · ' + plural(S.eq.lines.length, 'item') + (S.eq.ok ? '' : ', not checked') : 'Nothing ticked'; warn = !S.eq.ok || !S.eq.lines.length; }
      else if (v === '__pdf') { value = 'Not decided yet'; warn = true; empty = true; }
      else if (f) { value = f.title + (!setOK(f) ? ' (not in the folder)' : (isOld(f) ? ' (older)' : '')); warn = isOld(f) || f.empty || !setOK(f); }
      else if (v === 'none') { value = 'Left out'; warn = true; }
      else { value = 'Not decided yet'; warn = true; empty = true; }
      var clickable = !!s.kind;
      return '<' + (clickable ? 'button type="button" data-act="opentab" data-slot="' + s.key + '"' : 'div') + ' class="cx-tab">' +
        '<span class="cx-tabtile' + (empty ? ' empty' : '') + '" aria-hidden="true">' + s.letter + '</span>' +
        '<span class="cx-tabtxt"><span class="cx-tabttl">' + esc(s.label) + '</span><span class="cx-tabval' + (warn ? ' warn' : '') + '">' + esc(value) + '</span></span></' + (clickable ? 'button' : 'div') + '>';
    }).join('') + S.extras.map(function (id, i) {
      var f = byId(id);
      return '<div class="cx-tab"><span class="cx-tabtile" aria-hidden="true">' + esc(extraLetter(i)) + '</span><span class="cx-tabtxt"><span class="cx-tabttl">Added by you</span><span class="cx-tabval">' + esc(f ? f.title : '') + '</span></span></div>';
    }).join('');
    var refNames = S.refs.map(byId).filter(Boolean).filter(function (f) { return f.kind !== 'photo'; }).map(function (f) { return f.title; });
    if (photosOn) refNames.push('Photos and sketches');
    if (T) {   // CX5
      tabs += '<button type="button" class="cx-tab" data-act="goterm" data-id="cx-term-drive"><span class="cx-tabtile ref" aria-hidden="true">10</span><span class="cx-tabtxt"><span class="cx-tabttl">Driveway</span><span class="cx-tabval' + (T.mode === 'ours' && !tText() ? ' warn' : '') + '">' + (T.mode === 'ours' ? 'We repair it' : 'The owner (standard)') + '</span></span></button>' +
        '<button type="button" class="cx-tab" data-act="goterm" data-id="cx-term-time"><span class="cx-tabtile ref" aria-hidden="true">14</span><span class="cx-tabtxt"><span class="cx-tabttl">Start on site</span><span class="cx-tabval' + (tStart() && drawOrders() ? ' warn' : '') + '">' + esc(tStart() || 'Not set (standard wording)') + '</span></span></button>';
    }
    tabs += '<div class="cx-tab"><span class="cx-tabtile ref" aria-hidden="true">Ref</span><span class="cx-tabtxt"><span class="cx-tabttl">For reference</span><span class="cx-tabval">' + esc(refNames.length ? refNames.join(', ') : 'Nothing shared') + '</span></span></div>';

    var checksHTML = ck.map(function (k) {
      return '<li class="lv-' + k.level + '"><span class="cx-dot" aria-hidden="true">' + (k.level === 'ok' ? ICON_CHECK.replace(/15/g, '12') : ICON_ALERT) + '</span>' +
        '<span class="cx-checktxt"><span class="cx-checkttl">' + esc(k.title) + '</span><span class="cx-checksub">' + esc(k.sub) + '</span></span></li>';
    }).join('');
    var ord = orderShort(p.exhibits);
    var precLine = D.letters ? 'If documents disagree: change orders, then the agreement, then exhibits ' + andList(ord) + ', in that order.' : 'Each attached document is listed in the agreement.';

    root.innerHTML =
      '<div class="cx-shell">' +
      '<div class="cx-head"><p>' + (SET && SET.n > 0 ? 'Exhibits come from this job\'s <b>' + esc(SET.name) + '</b> folder: where it holds a kind of drawing, only those are offered. Anything it does not hold uses the newest set on the job.' :
        'The agreement asks for its exhibits and the newest drawings are already in place. Open any exhibit to swap the file. <span class="cx-tip">' + (SET ? 'Tip: put the sets you mean in this job\'s ' + esc(SET.name) + ' folder and only those will be offered here.' : 'Tip: make a folder called Contract document in Documents and only the files in it will be offered here.') + '</span>') + ' Reference files go on the client\'s page to read and are never part of the agreement.</p>' +
      '<div class="cx-status tone-' + tone + '" role="status"><i></i>' + statusText + '</div></div>' +
      '<div class="cx-cols"><div class="cx-main"><h3 class="cx-h">Part of the agreement</h3>' +
      D.slots.map(slotHTML).join('') + extrasHTML + addHTML + termsHTML() +
      '<h3 class="cx-h" style="margin-top:12px">Shared for reference</h3><p class="cx-small">On the client\'s page to read and download. Not part of the agreement, so nothing in them binds either party.</p>' +
      '<div role="group" aria-label="Files to share for reference" class="cx-refs">' + refsHTML + '</div></div>' +
      '<aside class="cx-side" aria-labelledby="cx-pk"><div class="cx-sidehead"><h3 id="cx-pk" class="cx-h">The packet</h3><p class="cx-small">Tap a tab to open that exhibit.</p></div>' +
      '<div class="cx-tabs">' + tabs + '</div><ul class="cx-checks">' + checksHTML + '</ul>' +
      '<p class="cx-small">' + esc(precLine) + ' Each file is fingerprinted when you generate.</p>' +
      '<button type="button" class="cx-btn primary" data-act="generate"' + (p.blocked ? ' disabled aria-describedby="cx-why"' : '') + '>Next: generate the PDF</button>' +
      (p.blocked ? '<p class="cx-small cx-why" id="cx-why">Fix the red items above first.</p>' : '<p class="cx-small">Only you see the PDF until you release it.</p>') +
      '<div class="cx-sidefoot"><button type="button" class="cx-btn ghost" data-act="back">Back to payment</button><button type="button" class="cx-btn ghost" data-act="save">Save draft</button></div></aside>' +
      '</div></div>' +
      '<input type="file" id="cx-file" accept="application/pdf,.pdf" class="cx-sr" tabindex="-1" aria-hidden="true">';
    var hid = document.getElementById('cx-payload'); if (hid) hid.value = JSON.stringify(p);
    // the form's own Generate button follows the same rule
    var gen = form && form.querySelector('button[name="act"][value="c_generate"]');
    if (gen) { gen.disabled = p.blocked; gen.title = p.blocked ? 'Step 5 has something to fix first.' : ''; }
    thumbs();
  }

  /* ---------- thumbnails: the server's, else drawn here once and kept ---------- */
  var pdfReady = null;
  function pdfLib() {
    if (pdfReady) return pdfReady;
    pdfReady = new Promise(function (res, rej) {
      if (window.pdfjsLib) { window.pdfjsLib.GlobalWorkerOptions.workerSrc = 'pdf.worker.min.js'; return res(window.pdfjsLib); }
      var s = document.createElement('script'); s.src = 'pdf.min.js';
      s.onload = function () { if (window.pdfjsLib) { window.pdfjsLib.GlobalWorkerOptions.workerSrc = 'pdf.worker.min.js'; res(window.pdfjsLib); } else rej(); };
      s.onerror = rej; document.head.appendChild(s);
    });
    return pdfReady;
  }
  var drawn = {}, queue = Promise.resolve();
  // one at a time, and by range requests only: a 26 MB drawing set is never downloaded whole for a picture
  function drawThumb(fid, url) {
    if (drawn[fid]) return drawn[fid];
    var draw = function () {
      var doc = null;
      return pdfLib().then(function (lib) { return lib.getDocument({ url: url, rangeChunkSize: 262144, disableAutoFetch: true, disableStream: true }).promise; })
        .then(function (pdf) { doc = pdf; return pdf.getPage(1); })
        .then(function (page) {
          var base = page.getViewport({ scale: 1 }), v = page.getViewport({ scale: 640 / base.width });
          var c = document.createElement('canvas'); c.width = Math.round(v.width); c.height = Math.round(v.height);
          var ctx = c.getContext('2d'); ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height);
          return page.render({ canvasContext: ctx, viewport: v }).promise.then(function () { var d = c.toDataURL('image/jpeg', 0.8); c.width = c.height = 0; return d; });
        })
        .then(function (data) {
          if (doc) doc.destroy();
          var fd = new FormData(); fd.append('a', 'thumb_save'); fd.append('j', D.job.slug); fd.append('csrf', CSRF); fd.append('f', fid); fd.append('img', data);
          fetch(D.api, { method: 'POST', body: fd, credentials: 'same-origin' }).catch(function () {});
          return data;
        }, function (e) { if (doc) doc.destroy(); throw e; });
    };
    // a PDF that never answers must not hold up the pictures after it
    var timed = function () { return Promise.race([draw(), new Promise(function (_, rej) { setTimeout(function () { rej(new Error('timeout')); }, 25000); })]); };
    var job = queue.then(timed, timed);
    queue = job.then(function () {}, function () {});
    drawn[fid] = job;
    return job;
  }
  function thumbs() {
    Array.prototype.forEach.call(root.querySelectorAll('img[data-fid]'), function (im) {
      if (im.dataset.bound) return; im.dataset.bound = '1';
      var f = byId(im.getAttribute('data-fid'));
      function fallback() {
        if (!f || f.type !== 'PDF' || !f.url || f.empty) { im.replaceWith(Object.assign(document.createElement('span'), { className: 'cx-docart', innerHTML: '<span></span><span></span><span></span>' })); return; }
        drawThumb(f.id, f.url).then(function (data) { f.thumb = data; im.src = data; }).catch(function () { im.style.visibility = 'hidden'; });
      }
      im.addEventListener('error', fallback, { once: true });
      if (im.complete && im.naturalWidth === 0 && im.getAttribute('src')) fallback();
    });
  }

  /* ---------- actions ---------- */
  function pressFormButton(value) {
    var b = form && form.querySelector('button[name="act"][value="' + value + '"]');
    if (!b) return;
    if (value === 'c_generate' && payload().blocked) return;
    b.disabled = false;
    if (form.requestSubmit) form.requestSubmit(b); else b.click();
  }
  var pendingUploadSlot = null;
  root.addEventListener('click', function (e) {
    var el = e.target.closest('[data-act]'); if (!el || !root.contains(el)) return;
    var act = el.getAttribute('data-act'), key = el.getAttribute('data-slot'), id = el.getAttribute('data-id'), lk = el.getAttribute('data-key');
    var slot = key ? slotByKey(key) : null;
    var eqKey = (fileSlots().filter(eqSlot)[0] || {}).key;
    S.msg = '';
    if (act === 'tmode' && T) { T.mode = el.getAttribute('data-v') === 'ours' ? 'ours' : 'owner'; render(); var tf = T.mode === 'ours' && root.querySelector('[data-term="text"]'); if (tf && !T.text) tf.focus(); return; }   // CX5
    if (act === 'thint' && T) { T.text = TM.restoreHint; render(); return; }
    if (act === 'tdraw' && T) { try { window.dispatchEvent(new CustomEvent('cxp:setwhat', { detail: { i: (+el.getAttribute('data-n')) - 1, what: drawWords() } })); } catch (x) {} render(); return; }
    if (act === 'goterm') { var tc = document.getElementById(el.getAttribute('data-id')); if (tc) tc.scrollIntoView({ block: 'start', behavior: 'smooth' }); return; }
    if (act === 'shline') { S.shell.line = el.getAttribute('data-line'); S.shell.edited = (S.shell.line !== SQ.line || tidy(S.shell.model) !== SQ.model) ? 1 : 0; render(); return; }
    if (act === 'shreset') { S.shell.line = SQ.line; S.shell.model = SQ.model; S.shell.edited = 0; render(); return; }
    if (act.indexOf('eq') === 0 && act !== 'eqok' && act !== 'eqpdf') S.open = eqKey;   // the list stays open while it is being worked on
    if (act === 'eqtick') {
      var at = S.eq.lines.indexOf(lk);
      if (at >= 0) { S.eq.lines.splice(at, 1); delete S.eqEdit[lk]; }
      else { S.eq.lines.push(lk); S.eq.lines.sort(function (a, b) { return EQ.indexOf(eqLine(a)) - EQ.indexOf(eqLine(b)); }); }
      S.eq.ok = S.eq.lines.length ? 1 : 0;   // touching the list is checking it
      render(); var nb = root.querySelector('[data-act="eqtick"][data-key="' + lk + '"]'); if (nb) nb.focus(); return;
    }
    if (act === 'eqedit') { S.eqEdit[lk] = !S.eqEdit[lk]; render(); var ta = S.eqEdit[lk] && root.querySelector('[data-eqwords="' + lk + '"]'); if (ta) ta.focus(); return; }
    if (act === 'eqreset') { delete S.eq.words[lk]; delete S.eq.names[lk]; S.eq.ok = 1; }
    else if (act === 'eqsub') { S.eq.sub = S.eq.sub ? 0 : 1; S.eq.ok = S.eq.lines.length ? 1 : 0; }
    else if (act === 'eqall') S.eqAll = !S.eqAll;
    else if (act === 'eqok') { if (!S.eq.lines.length) return; S.eq.ok = 1; S.open = null; S.eqEdit = {}; }
    else if (act === 'eqpdf') { var rf = recommended(slot.kind); S.picks[key] = rf ? rf.id : '__pdf'; S.open = key; }
    else if (act === 'buildq') { S.picks[key] = '__quote'; S.open = key; }
    else if (act.indexOf('eq') === 0) return;
    if (act.indexOf('eq') === 0 || act === 'buildq') { render(); return; }
    if (act === 'toggle') S.open = S.open === key ? null : key;
    else if (act === 'opentab') { S.open = key; render(); var sec = document.getElementById('cx-slot-' + key); if (sec) sec.scrollIntoView({ block: 'start', behavior: 'smooth' }); return; }
    else if (act === 'pick') { var f = byId(id); if (f && f.empty) return; S.picks[key] = id; S.open = null; }
    else if (act === 'leaveout') { S.picks[key] = 'none'; S.open = null; }
    else if (act === 'upload') { pendingUploadSlot = slot; document.getElementById('cx-file').click(); return; }
    else if (act === 'toggleadd') S.showAdd = !S.showAdd;
    else if (act === 'addextra') {
      if (S.extras.indexOf(id) < 0) S.extras.push(id);
      var isProp = function (x) { var f = byId(x); return !!(f && f.kind === 'proposal'); };   // CX5: the proposal stays the last exhibit, as cx_clean() keeps it
      S.extras = S.extras.filter(function (x) { return !isProp(x); }).concat(S.extras.filter(isProp));
      S.refs = S.refs.filter(function (x) { return x !== id; }); S.showAdd = false;
    }
    else if (act === 'rmextra') S.extras = S.extras.filter(function (x) { return x !== id; });
    else if (act === 'ref') {
      var ids = id === '__photos' ? D.files.filter(function (f) { return f.kind === 'photo'; }).map(function (f) { return f.id; }) : [id];
      var on = ids.every(function (x) { return S.refs.indexOf(x) >= 0; });
      S.refs = on ? S.refs.filter(function (x) { return ids.indexOf(x) < 0; }) : S.refs.concat(ids.filter(function (x) { return S.refs.indexOf(x) < 0; }));
    }
    else if (act === 'generate') { render(); pressFormButton('c_generate'); return; }
    else if (act === 'save') { render(); pressFormButton('c_save'); return; }
    else if (act === 'back') {
      var hs = form ? form.querySelectorAll('span') : [];
      for (var i = 0; i < hs.length; i++) if (/^4\s*·\s*Payment schedule/i.test(hs[i].textContent.trim())) { hs[i].scrollIntoView({ block: 'start', behavior: 'smooth' }); return; }
      window.scrollTo({ top: 0, behavior: 'smooth' }); return;
    }
    else return;
    render();
  });
  // the wording of a ticked line: kept as typed, saved with the page; no redraw while typing, so the cursor stays put
  root.addEventListener('input', function (e) {
    var tk = e.target.getAttribute('data-term');   // CX5: the driveway and timing fields, kept as typed
    if (tk && T) {
      T[tk] = e.target.value;
      var hp = document.getElementById('cx-payload'); if (hp) hp.value = JSON.stringify(payload());
      clearTimeout(shTimer); shTimer = setTimeout(function () { shRedraw(); }, 450);
      return;
    }
    var sk = e.target.getAttribute('data-shell');
    if (sk && S.shell) {
      S.shell[sk] = e.target.value;
      if (sk === 'model') S.shell.edited = (tidy(S.shell.model) !== SQ.model || S.shell.line !== SQ.line) ? 1 : 0;
      var hd = document.getElementById('cx-payload'); if (hd) hd.value = JSON.stringify(payload());
      clearTimeout(shTimer); shTimer = setTimeout(function () { shRedraw(); }, 450);   // the packet panel catches up once typing pauses
      return;
    }
    var t = e.target, k = t.getAttribute('data-eqwords') || t.getAttribute('data-eqname'); if (!k) return;
    var l = eqLine(k); if (!l) return;
    var isName = t.hasAttribute('data-eqname'), map = isName ? S.eq.names : S.eq.words, base = isName ? l.label : l.desc;
    var v = t.value.replace(/\s+/g, ' ').trim();
    if (!v || v === base) delete map[k]; else map[k] = t.value;
    S.eq.ok = 1;
    var hid = document.getElementById('cx-payload'); if (hid) hid.value = JSON.stringify(payload());
  });
  // Redraw after a B field changes, keeping the cursor where it was in whichever B field has it.
  var shTimer = null, shBusy = false;
  function shRedraw() {
    clearTimeout(shTimer);
    var a = document.activeElement, inR = a && a.getAttribute && root.contains(a);
    var keep = inR ? a.getAttribute('data-shell') : null, keepT = inR ? a.getAttribute('data-term') : null;   // CX5: the terms fields too
    var p0 = (keep || keepT) ? a.selectionStart : 0, p1 = (keep || keepT) ? a.selectionEnd : 0;
    shBusy = true;   // the redraw removes the box that has the cursor; that is not the person leaving it
    try {
      render();
      var f = keep ? root.querySelector('[data-shell="' + keep + '"]') : (keepT ? root.querySelector('[data-term="' + keepT + '"]') : null);
      if (f) { f.focus(); try { f.setSelectionRange(p0, p1); } catch (x) {} }
    } finally { shBusy = false; }
  }
  root.addEventListener('focusout', function (e) {   // leaving a B field brings the packet panel up to date
    if (shBusy || !e.target.isConnected) return;
    if (!e.target.getAttribute || !(e.target.getAttribute('data-shell') || e.target.getAttribute('data-term'))) return;
    var nx = e.relatedTarget;
    if (nx && root.contains(nx) && nx.closest('[data-act]')) { clearTimeout(shTimer); return; }   // a click on a button is about to redraw anyway
    setTimeout(shRedraw, 0);
  });
  root.addEventListener('change', function (e) {
    if (e.target.id !== 'cx-file' || !pendingUploadSlot) return;
    var file = e.target.files && e.target.files[0], sl = pendingUploadSlot; pendingUploadSlot = null;
    if (!file) return;
    if (!/\.pdf$/i.test(file.name)) { S.open = sl.key; S.msg = 'Only a PDF can be attached here.'; render(); return; }
    if (file.size > D.maxMb * 1048576) { S.open = sl.key; S.msg = 'That PDF is bigger than ' + D.maxMb + ' MB.'; render(); return; }
    S.busy = sl.key; S.open = sl.key; render();
    var fd = new FormData(); fd.append('a', 'upload'); fd.append('j', D.job.slug); fd.append('csrf', CSRF); fd.append('kind', sl.kind); fd.append('file', file);
    fetch(D.api, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
      S.busy = null;
      if (!j || !j.ok) { S.msg = (j && j.error) || 'The upload did not work.'; render(); return; }
      if (j.set !== undefined) { D.set = j.set; SET = j.set; }
      if (j.files && j.files.length) D.files = j.files; else { D.files = D.files.filter(function (f) { return f.id !== j.file.id; }); D.files.push(j.file); }
      S.picks[sl.key] = j.file.id; S.open = null; render();
    }).catch(function () { S.busy = null; S.msg = 'The upload did not work. Check the connection and try again.'; render(); });
  });

  /* ---------- CX4: Winston's signature for contracts, drawn once (it goes on every agreement he releases) ---------- */
  function mySig() {
    if (!D.mysigOn || document.getElementById('cx-ms')) return;
    var box = document.createElement('div');
    box.className = 'cx cx-ms'; box.id = 'cx-ms';
    root.parentNode.insertBefore(box, root.nextSibling);
    var img = D.mysig || '', editing = !img, strokes = 0, cv = null, ctx = null, drawing = false, msg = '';
    function draw() {
      box.innerHTML = '<div class="cx-ms-card' + (img ? '' : ' warn') + '"><div class="cx-ms-head"><b>Your signature for contracts</b>' +
        (img ? '<span class="cx-tag gen">Saved</span>' : '<span class="cx-tag warn">Not saved yet</span>') + '</div>' +
        '<p class="cx-small">It goes on the contractor block of every agreement you send, dated the day you send it.' + (img ? '' : ' You need it before you release an agreement.') + '</p>' +
        (editing ? '<div class="cx-ms-pad"><canvas aria-label="Draw your signature"></canvas><span class="cx-ms-ghost">Sign here</span></div>' +
          '<div class="cx-ms-row"><button type="button" class="cx-btn primary" data-ms="save">Save my signature</button><button type="button" class="cx-btn" data-ms="clear">Clear</button>' + (img ? '<button type="button" class="cx-btn ghost" data-ms="cancel">Keep the saved one</button>' : '') + '</div>'
          : '<div class="cx-ms-saved"><img alt="Your saved signature" src="' + esc(img) + '"></div><div class="cx-ms-row"><button type="button" class="cx-btn" data-ms="new">Draw a new one</button></div>') +
        (msg ? '<p class="cx-small cx-ms-msg">' + esc(msg) + '</p>' : '') + '</div>';
      cv = box.querySelector('canvas'); strokes = 0;
      if (cv) {
        var r = cv.getBoundingClientRect(), d = window.devicePixelRatio || 1;
        cv.width = Math.round(r.width * d); cv.height = Math.round(r.height * d);
        ctx = cv.getContext('2d'); ctx.setTransform(d, 0, 0, d, 0, 0); ctx.lineWidth = 2.6; ctx.lineCap = 'round'; ctx.lineJoin = 'round'; ctx.strokeStyle = '#1b2a6a';
        var pos = function (e) { var b = cv.getBoundingClientRect(), t = e.touches ? e.touches[0] : e; return [t.clientX - b.left, t.clientY - b.top]; };
        var start = function (e) { e.preventDefault(); drawing = true; var g = box.querySelector('.cx-ms-ghost'); if (g) g.style.display = 'none'; var q = pos(e); ctx.beginPath(); ctx.moveTo(q[0], q[1]); };
        var move = function (e) { if (!drawing) return; e.preventDefault(); var q = pos(e); ctx.lineTo(q[0], q[1]); ctx.stroke(); strokes++; };
        cv.addEventListener('mousedown', start); cv.addEventListener('mousemove', move); window.addEventListener('mouseup', function () { drawing = false; });
        cv.addEventListener('touchstart', start, { passive: false }); cv.addEventListener('touchmove', move, { passive: false }); cv.addEventListener('touchend', function () { drawing = false; });
      }
    }
    box.addEventListener('click', function (e) {
      var b = e.target.closest('[data-ms]'); if (!b) return;
      var a = b.getAttribute('data-ms');
      if (a === 'new') { editing = true; msg = ''; draw(); return; }
      if (a === 'cancel') { editing = false; msg = ''; draw(); return; }
      if (a === 'clear') { msg = ''; draw(); return; }
      if (a === 'save') {
        if (strokes < 5) { msg = 'Draw your signature in the box first.'; draw(); return; }
        b.disabled = true; b.textContent = 'Saving...';
        var fd = new FormData(); fd.append('csrf', CSRF || ((form && form.querySelector('input[name="csrf"]')) || {}).value || ''); fd.append('sig', cv.toDataURL('image/png'));
        fetch(D.mysigUrl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
          if (!j || !j.ok) { msg = (j && j.error) || 'It did not save. Try again.'; draw(); return; }
          img = j.img || ''; D.mysig = img; editing = false; msg = 'Saved. It goes on the next agreement you release.'; draw();
        }).catch(function () { msg = 'It did not save. Check the connection and try again.'; draw(); });
      }
    });
    draw();
  }
  var cxpT = null;   // CX5: step 4's words changed; the draw warning follows once typing there pauses
  window.addEventListener('cxp:rows', function () { if (!T || !tStart()) return; clearTimeout(cxpT); cxpT = setTimeout(function () { if (!root.contains(document.activeElement)) render(); }, 500); });
  window.cxPayload = payload;   // for tests
  render();
  mySig();
})();
