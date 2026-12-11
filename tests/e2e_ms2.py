#!/usr/bin/env python3
"""Change MS2, end to end on a test portal: Winston sends the client a document from a folder that is not on the
client's page (switched off, or for the inspector). The client can open that one document and nothing else from
those folders; Internal-only is never sent.

  python3 tests/e2e_ms2.py <port> <rig dir>      prints PASSED or FAILED
"""
import json, os, re, sys
import requests

port, rig = sys.argv[1], sys.argv[2]
P = os.path.join(rig, 'var/www/portal')
BASE = 'http://127.0.0.1:%s/' % port
JOB = os.path.join(P, 'data/rig-homes/job.json')
ok_n = 0; bad_n = 0
def ok(c, what):
    global ok_n, bad_n
    if c: ok_n += 1; print('  ok  ' + what)
    else: bad_n += 1; print('FAIL  ' + what)

def session(who):
    s = requests.Session()
    r = s.get(BASE + 'rigas', params={'e': who}); assert r.text.startswith('as '), r.text[:80]
    return s

# made-up documents in three folders the client cannot see, written straight into the test job
files = os.path.join(P, 'data/rig-homes/files'); os.makedirs(files, exist_ok=True)
for f in ('ms2-off-1a2b.pdf', 'ms2-insp-3c4d.pdf', 'ms2-insp2-5e6f.pdf'):
    open(os.path.join(files, f), 'wb').write(b'%PDF-1.4\n% made-up test document ' + f.encode() + b'\n%%EOF\n')
j = json.load(open(JOB))
j['sections'] += [
    {'id': 'ms2off', 'name': 'Architectural changes', 'vis': 'team', 'shown': 'hide', 'items': [{'file': 'ms2-off-1a2b.pdf', 'label': 'Window change', 'type': 'pdf', 'date': 'Dec 9, 2026', 'ts': 1797000000}]},
    {'id': 'ms2insp', 'name': 'Inspector set', 'vis': 'permit', 'items': [{'file': 'ms2-insp-3c4d.pdf', 'label': 'Stamped set', 'type': 'pdf', 'date': 'Dec 8, 2026', 'ts': 1796900000},
                                                                         {'file': 'ms2-insp2-5e6f.pdf', 'label': 'Inspection notes', 'type': 'pdf', 'date': 'Dec 7, 2026', 'ts': 1796800000}]},
    {'id': 'ms2int', 'name': 'Costs', 'vis': 'owner', 'items': [{'file': 'ms2-cost-7a8b.pdf', 'label': 'Margins', 'type': 'pdf', 'date': 'Dec 9, 2026'}]},
]
json.dump(j, open(JOB, 'w'))

owner = session('winston@rig.test')
client = session('alex@rig.test')
ok(client.get(BASE + 'rig-homes?k=ckrighomes01').status_code == 200, "the client's page opens")
cf = lambda s, f: s.get(BASE + 'cfile.php', params={'j': 'rig-homes', 'f': f}).status_code

ok(cf(client, 'ms2-insp-3c4d.pdf') == 404, 'before: the client cannot open an inspector document')
ok(cf(client, 'ms2-cost-7a8b.pdf') == 404, 'before: nor an Internal-only one')

# the picker offers the switched-off and inspector documents, marked, and not the Internal-only one
page = owner.get(BASE + 'admin.php', params={'job': 'rig-homes'}).text
sel = re.search(r'<select[^>]*name="doc".*?</select>', page, re.S)
sel = sel.group(0) if sel else ''
ok('Architectural changes (not on their page)' in sel and 'value="ms2off|ms2-off-1a2b.pdf"' in sel, 'the picker offers the switched-off folder, marked "not on their page"')
ok('value="ms2insp|ms2-insp-3c4d.pdf"' in sel, 'and the inspector folder')
ok('ms2-cost-7a8b.pdf' not in sel and 'Margins' not in sel, 'never the Internal-only folder')
csrf = re.search(r'name="csrf" value="([^"]+)"', page).group(1)

def send(text, doc):
    return owner.post(BASE + 'admin.php', data={'act': 'msg_reply', 'csrf': csrf, 'job': 'rig-homes', 'reply': text, 'doc': doc}, allow_redirects=False)

r = send('Here is the stamped set.', 'ms2insp|ms2-insp-3c4d.pdf')
ok(r.status_code in (200, 302, 303), 'sending a message with the inspector document is accepted')
last = json.load(open(JOB))['messages'][-1]
ok(last.get('doc', {}).get('file') == 'ms2-insp-3c4d.pdf' and last['doc'].get('shared') == 1, 'the message carries the document, marked as shared by the message')
ok(cf(client, 'ms2-insp-3c4d.pdf') == 200, 'after: the client can open that one inspector document')
ok(cf(client, 'ms2-insp2-5e6f.pdf') == 404, 'but not the other document in the same inspector folder')

send('The window change.', 'ms2off|ms2-off-1a2b.pdf')
cp = client.get(BASE + 'rig-homes?k=ckrighomes01').text
ok('Window change' in cp and 'ms2-off-1a2b.pdf' in cp, "the client's page shows the switched-off document in the message, with its link")
ok(cf(client, 'ms2-off-1a2b.pdf') == 200, 'and the link opens')
ok('Inspection notes' not in cp, 'the inspector folder itself is still not on their page')

send('Costs attached?', 'ms2int|ms2-cost-7a8b.pdf')
ok('doc' not in json.load(open(JOB))['messages'][-1], 'an Internal-only document is never attached, even by a made-up post')
ok(cf(client, 'ms2-cost-7a8b.pdf') == 404, 'and the client cannot open it')

# an ordinary send, then the file moved into the inspector folder: CORE2 (Winston's pick, 10 Dec 2026) the client keeps
# it, and the old message keeps its link; only an Internal folder takes it back. (Before CORE2 the client lost it.)
j = json.load(open(JOB))
j['sections'][0]['items'].append({'file': 'ms2-plain-9c0d.pdf', 'label': 'Plain plan', 'type': 'pdf', 'date': 'Dec 9, 2026'}); json.dump(j, open(JOB, 'w'))
open(os.path.join(files, 'ms2-plain-9c0d.pdf'), 'wb').write(b'%PDF-1.4\n% made-up\n%%EOF\n')
send('The plain plan.', '%s|ms2-plain-9c0d.pdf' % j['sections'][0]['id'])
ok(cf(client, 'ms2-plain-9c0d.pdf') == 200, 'an ordinary send from a folder on their page: the client can open it')
j = json.load(open(JOB)); it = j['sections'][0]['items'].pop(); [s for s in j['sections'] if s['id'] == 'ms2insp'][0]['items'].append(it); json.dump(j, open(JOB, 'w'))
ok(cf(client, 'ms2-plain-9c0d.pdf') == 200 and 'ms2-plain-9c0d.pdf' in client.get(BASE + 'rig-homes?k=ckrighomes01').text, 'moved into the inspector folder: the client still opens it, and the old message keeps its link (CORE2)')
j = json.load(open(JOB)); src = [s for s in j['sections'] if s['id'] == 'ms2insp'][0]; it = [x for x in src['items'] if x.get('file') == 'ms2-plain-9c0d.pdf'][0]
src['items'].remove(it); [s for s in j['sections'] if s['id'] == 'ms2int'][0]['items'].append(it); json.dump(j, open(JOB, 'w'))
ok(cf(client, 'ms2-plain-9c0d.pdf') in (403, 404) and 'ms2-plain-9c0d.pdf' not in client.get(BASE + 'rig-homes?k=ckrighomes01').text, 'moved into an Internal folder: the client cannot open it, and the old message has no link')
team = session('designer@rig.test')
team.get(BASE + 'rig-homes?t=tkrighomes01')
ok(cf(team, 'ms2-insp-3c4d.pdf') == 404, 'a team member still cannot open the inspector document the client was sent')

err = os.path.join(rig, 'php-errors.log')
ok(not os.path.exists(err) or os.path.getsize(err) == 0, 'no PHP error logged')
print('\n%d passed, %d failed' % (ok_n, bad_n)); print('FAILED' if bad_n else 'PASSED'); sys.exit(1 if bad_n else 0)
