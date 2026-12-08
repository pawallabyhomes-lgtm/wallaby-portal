/* library.js (v3.3) - the "Send a brochure" card on a job's Updates tab, plus the message that
   comes back from library_send.php.

   Everything here is additive. It reads window.WP_LIB, and if that is not there, or the page is
   not a job's Updates tab, it does nothing at all and the portal is exactly as it was. It never
   touches the existing update form, the invite card, or any form that already posts to admin.php. */
(function () {
  'use strict';
  var C = window.WP_LIB;
  if (!C) return;

  /* ---------------------------------------------------------------- the message from a send */
  function toast(text) {
    if (!text) return;
    var d = document.createElement('div');
    d.className = 'lib-toast';
    d.setAttribute('role', 'status');
    d.textContent = text;
    document.body.appendChild(d);
    setTimeout(function () { d.classList.add('go'); }, 6000);
    setTimeout(function () { if (d.parentNode) d.parentNode.removeChild(d); }, 6600);
  }

  function readMsg() {
    try {
      var q = new URLSearchParams(window.location.search);
      var m = q.get('lib_msg');
      if (!m) return;
      toast(m);
      // take it back out of the address so a refresh does not say it again
      q.delete('lib_msg');
      var s = q.toString();
      history.replaceState({}, '', window.location.pathname + (s ? '?' + s : '') + window.location.hash);
    } catch (e) {}
  }

  /* ---------------------------------------------------------------- helpers */
  function el(tag, attrs, kids) {
    var n = document.createElement(tag);
    if (attrs) Object.keys(attrs).forEach(function (k) {
      if (k === 'class') n.className = attrs[k];
      else if (k === 'text') n.textContent = attrs[k];
      else if (k === 'html') n.innerHTML = attrs[k];
      else n.setAttribute(k, attrs[k]);
    });
    (kids || []).forEach(function (k) { if (k) n.appendChild(k); });
    return n;
  }
  function hidden(name, value) { return el('input', { type: 'hidden', name: name, value: value }); }
  function human(n) {
    if (n < 1024) return n + ' B';
    if (n < 1024 * 1024) return Math.round(n / 1024) + ' KB';
    return (Math.round(n / (1024 * 1024) * 10) / 10) + ' MB';
  }

  /* ---------------------------------------------------------------- the card */
  function buildCard(job) {
    var docs = C.docs || [], packs = C.packs || [];
    var form = el('form', { method: 'post', action: 'library_send.php', class: 'lib-card' });
    form.appendChild(hidden('csrf', C.csrf));
    form.appendChild(hidden('back', 'admin.php?job=' + encodeURIComponent(job.slug) + '&tab=send'));
    form.appendChild(hidden('to_mode', 'job'));
    form.appendChild(hidden('job', job.slug));
    var packField = hidden('pack', '');
    form.appendChild(packField);

    var head = el('div', { class: 'lib-head' }, [
      el('div', { class: 'lib-h' }, [
        el('h3', { text: 'Send a brochure' }),
        el('p', { class: 'lib-sub', text: job.email
          ? ('To ' + (job.who || 'the homeowner') + ', ' + job.email)
          : 'No client email is saved on this job yet. Add one under Job details and this card starts working.' })
      ]),
      el('a', { class: 'lib-b ghost', href: 'library.php' , text: 'The library' })
    ]);
    form.appendChild(head);

    /* the packs, as one-press fillers */
    if (packs.length) {
      var row = el('div', { class: 'lib-packs' });
      row.appendChild(el('span', { class: 'lib-lbl', text: 'Start from a pack' }));
      packs.forEach(function (p) {
        var b = el('button', { type: 'button', class: 'lib-pack', 'data-pack': p.id }, [
          el('span', { class: 'lib-pn', text: p.name }),
          el('span', { class: 'lib-pc', text: p.docs.length + (p.docs.length === 1 ? ' doc' : ' docs') })
        ]);
        b.addEventListener('click', function () { usePack(p, b); });
        row.appendChild(b);
      });
      form.appendChild(row);
    }

    /* the documents */
    var pick = el('div', { class: 'lib-pick' });
    var ph = el('div', { class: 'lib-ph' }, [
      el('span', { class: 'lib-pht', text: 'What goes with it' }),
      el('span', { class: 'lib-size', text: '' })
    ]);
    pick.appendChild(ph);
    var sizeOut = ph.querySelector('.lib-size');

    var suited = docs.filter(function (d) { return d.brand === 'both' || d.brand === job.brand; });
    var others = docs.filter(function (d) { return suited.indexOf(d) < 0; });

    function docRow(d, dim) {
      var id = 'libd-' + d.id;
      var cb = el('input', { type: 'checkbox', id: id, name: 'docs[]', value: d.id });
      cb.addEventListener('change', recount);
      var lab = el('label', { class: 'lib-doc' + (dim ? ' dim' : ''), for: id }, [
        cb,
        el('span', { class: 'lib-dt', text: d.title }),
        el('span', { class: 'lib-ds', text: dim ? 'other brand' : d.human })
      ]);
      return lab;
    }
    suited.forEach(function (d) { pick.appendChild(docRow(d, false)); });
    others.forEach(function (d) { pick.appendChild(docRow(d, true)); });
    if (!docs.length) pick.appendChild(el('div', { class: 'lib-empty', text: 'The library is empty. Add a PDF on the Library screen and it turns up here.' }));
    form.appendChild(pick);

    /* subject and words */
    var subj = el('input', { type: 'text', id: 'lib-subj', name: 'subject', placeholder: 'Here is the guide I mentioned' });
    var body = el('textarea', { id: 'lib-body', name: 'body', placeholder: 'Hi {{first_name}}, good to talk today.' });
    form.appendChild(el('div', { class: 'lib-f' }, [el('label', { class: 'lib-lbl', for: 'lib-subj', text: 'Subject' }), subj]));
    form.appendChild(el('div', { class: 'lib-f' }, [el('label', { class: 'lib-lbl', for: 'lib-body', text: 'Message' }), body]));

    /* copy onto their page */
    var copy = el('input', { type: 'checkbox', id: 'lib-copy', name: 'copy', value: '1' });
    copy.checked = true;
    form.appendChild(el('label', { class: 'lib-check', for: 'lib-copy' }, [
      copy, el('span', { text: 'Put a copy on their page too, in a folder called Brochures' })
    ]));

    /* buttons */
    var send = el('button', { type: 'submit', class: 'lib-b go', text: 'Send it' });
    var test = el('button', { type: 'submit', class: 'lib-b', name: 'test', value: '1', text: 'Send a test to me first' });
    var warn = el('span', { class: 'lib-warn', text: '' });
    form.appendChild(el('div', { class: 'lib-btns' }, [send, test, warn]));

    if (!job.email) { send.disabled = true; test.disabled = true; }

    function usePack(p, btn) {
      packField.value = p.id;
      Array.prototype.forEach.call(form.querySelectorAll('.lib-pack'), function (b) { b.classList.toggle('on', b === btn); });
      Array.prototype.forEach.call(form.querySelectorAll('input[name="docs[]"]'), function (cb) {
        cb.checked = p.docs.indexOf(cb.value) >= 0;
      });
      if (p.subject) subj.value = p.subject;
      if (p.body) body.value = p.body;
      recount();
    }

    function recount() {
      var total = 0, n = 0;
      Array.prototype.forEach.call(form.querySelectorAll('input[name="docs[]"]'), function (cb) {
        if (!cb.checked) return;
        n++;
        for (var i = 0; i < docs.length; i++) if (docs[i].id === cb.value) total += docs[i].size;
      });
      sizeOut.textContent = n ? (n + ' picked, ' + human(total) + ' of ' + human(C.max)) : '';
      var over = total > C.max;
      warn.textContent = over ? 'That is over the limit for one email. Take one off.' : '';
      if (job.email) { send.disabled = over || n === 0; test.disabled = over || n === 0; }
    }
    recount();

    return el('section', { class: 'lib-wrap' }, [form]);
  }

  /* ---------------------------------------------------------------- where it goes */
  function place() {
    readMsg();
    var job = C.job;
    if (!job || !job.slug) return;
    var tab = (C.tab || '').toLowerCase();
    if (tab !== 'send' && tab !== 'updates' && tab !== 'msgs') return;
    if (document.querySelector('.lib-wrap')) return;

    var host = document.querySelector('main') || document.body;
    var card = buildCard(job);
    // above the job's own update form, which is left exactly as it is
    host.insertBefore(card, host.firstChild);
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', place);
  else place();
})();
