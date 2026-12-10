#!/usr/bin/env python3
"""Change TX1, end to end on a test portal: the one trade list served to the website, the API refusing anything that
is not one of the 52 ids, and website applications storing ids with other words in a review note.

  python3 tests/e2e_tx1.py <port> <rig dir>      prints PASSED or FAILED
"""
import hashlib, hmac, json, os, re, sys, time, uuid
import requests

port, rig = sys.argv[1], sys.argv[2]
P = os.path.join(rig, 'var/www/portal')
BASE = 'http://127.0.0.1:%s/' % port
ok_n = 0; bad_n = 0
def ok(c, what):
    global ok_n, bad_n
    if c: ok_n += 1; print('  ok  ' + what)
    else: bad_n += 1; print('FAIL  ' + what)

def partner(pid):
    return json.load(open(os.path.join(P, 'data/partners', pid, 'partner.json')))

# 1. the list, as the website reads it
r = requests.get(BASE + 'tradelist.php', headers={'Origin': 'https://wallabyhomes.com'})
d = r.json() if r.status_code == 200 else {}
ok(r.status_code == 200 and d.get('ok') and len(d.get('trades', [])) == 52 and len(d.get('groups', [])) == 14 and len(d.get('stages', [])) == 10, 'tradelist.php: 52 trades, 14 groups, 10 stages')
ok(r.headers.get('Access-Control-Allow-Origin') == 'https://wallabyhomes.com', 'the website (wallabyhomes.com) may read it from its own page')
r2 = requests.get(BASE + 'tradelist.php', headers={'Origin': 'https://evil.example'})
ok('Access-Control-Allow-Origin' not in r2.headers and 'Origin' in r2.headers.get('Vary', ''), 'another website may not (and the cached answer varies by who asks)')
ok(requests.post(BASE + 'tradelist.php').status_code == 405, 'read only')
ok(requests.get(BASE + 'tradelist_lib.php').status_code == 404, 'the library is never a page')
ok(all(set(t) == {'id', 'label', 'applicant_group', 'pm_stages'} for t in d.get('trades', [])), 'each trade: id, label, applicant_group, pm_stages (nothing else)')

# 2. the API (the partner hunt's door)
sec = os.path.realpath(os.path.join(P, '../../wallaby-secure')); os.makedirs(sec, exist_ok=True)
main_key = 'wtk_' + uuid.uuid4().hex + uuid.uuid4().hex[:8]; pkey = 'wpk_' + uuid.uuid4().hex + uuid.uuid4().hex[:16]
for fn, k in (('portal-api-key.php', main_key), ('partners-api-key.php', pkey)):
    if not os.path.exists(os.path.join(sec, fn)):
        open(os.path.join(sec, fn), 'w').write("<?php return '%s';\n" % k)
pkey = re.search(r"'([^']+)'", open(os.path.join(sec, 'partners-api-key.php')).read()).group(1)
H = {'X-Portal-Key': pkey}
g = requests.get(BASE + 'api.php', params={'what': 'partners'}, headers=H)
ok(g.status_code == 200 and len(g.json().get('trade_list', {}).get('trades', [])) == 52, 'GET partners gives the trade list (the ids partner_add takes)')
def add(body):
    return requests.post(BASE + 'api.php', json=dict({'act': 'partner_add'}, **body), headers=H)
r = add({'company': 'TX1 E2E Bad', 'trades': ['framing', 'Framing', 'and Quartzite. We do laser templates']})
ok(r.status_code == 400 and '"Framing", "and Quartzite. We do laser templates"' in r.json().get('error', ''), 'partner_add: anything not an id is refused with a 400 naming it')
r = add({'company': 'TX1 E2E Empty'})
ok(r.status_code == 400 and 'trades is required' in r.json().get('error', ''), 'partner_add: no trade at all is refused')
r = add({'company': 'TX1 E2E Cabinets', 'phone': '615-555-0911', 'trades': ['cabinets'], 'trade_other': 'custom vanities'})
ok(r.status_code == 200 and r.json().get('ok'), 'partner_add: a trade id is taken')
if r.status_code == 200:
    p = partner(r.json()['id'])
    ok(p['trades'] == ['cabinets'] and p.get('trade_other') == 'custom vanities' and p.get('trade_review') == 'other', 'stored as the id; the extra words wait in a review note')
r = add({'company': 'TX1 E2E Cabinets again', 'phone': '(615) 555-0911', 'trades': ['cabinets']})
ok(r.status_code == 409 and 'phone' in r.json().get('duplicate', {}).get('why', []), 'partner_add: the same phone is a duplicate (409)')

# 3. a website application, through intake.php (the old form's fields)
def intake(lead):
    body = json.dumps({'kind': 'contractor', 'lead': lead}).encode()
    ts = str(int(time.time())); nonce = uuid.uuid4().hex
    sig = hmac.new(b'rig-intake', ts.encode() + b'\n' + nonce.encode() + b'\n' + body, hashlib.sha256).hexdigest()
    return requests.post(BASE + 'intake.php', data=body, headers={'Content-Type': 'application/json', 'X-Wallaby-Timestamp': ts, 'X-Wallaby-Nonce': nonce, 'X-Wallaby-Signature': sig})
r = intake({'source': 'Website', 'fields': {'Company': 'TX1 E2E Website', 'Name': 'Pat Example', 'Phone': '615-555-0921', 'Email': 'tx1web@example.test',
            'Trades': 'Tile, Drywall / paint, Finish carpentry', 'TradesOther': 'fire caulk, carpet)'}})
ok(r.status_code == 200 and r.json().get('ok'), 'website application accepted')
if r.status_code == 200:
    p = partner(r.json()['id'])
    ok(p['trades'] == ['finish-carpentry', 'drywall-paint', 'tile'], "the old form's chips are stored as trade ids, in list order")
    ok(p.get('trade_other') == 'fire caulk, carpet)' and p.get('trade_review') == 'other', 'the "Other trade" words go to a review note, not to trades')
r = intake({'source': 'Website', 'fields': {'Company': 'TX1 E2E Nothing', 'Name': 'Sam Example', 'Phone': '615-555-0922', 'Email': 'tx1none@example.test'}})
ok(r.status_code == 200 and partner(r.json()['id']).get('trade_review') == 'none', 'an application with no trade is kept (never lost) and flagged for review')

# 4. the board: no filter option made from a fragment, and the trades read as words
s = requests.Session(); s.get(BASE + 'rigas', params={'e': 'winston@rig.test'})
b = s.get(BASE + 'partners.php', params={'view': 'list'}).text
sel = re.search(r'<select id="trsel".*?</select>', b, re.S)
ok(sel is not None and 'carpet)' not in sel.group(0) and 'fire caulk' not in sel.group(0) and 'Tile' in sel.group(0), 'the trade filter lists the new trades and no fragment from the "Other" box')
ok('Finish carpentry &amp; trim' in b or 'Finish carpentry & trim' in b, 'the board shows trade names, not ids')
ok('finish-carpentry,' not in b and '>finish-carpentry<' not in b, 'no raw id on the board')
for page, params in (('bids.php', {'view': 'new'}), ('today.php', {})):
    t = re.sub(r' data-n="[^"]*"', '', s.get(BASE + page, params=params).text)   # the hidden search words may hold ids too
    ok('finish-carpentry' not in t and 'drywall-paint' not in t, page + ': trades read as names, never ids')
q = s.get(BASE + 'partners.php', params={'view': 'list', 'q': 'finish carpentry'}).text
ok('TX1 E2E Website' in q, 'board search finds a partner by the trade name')
mail = open(os.path.join(rig, 'mail.log'), errors='replace').read() if os.path.exists(os.path.join(rig, 'mail.log')) else ''
ok('Finish carpentry &amp; trim' in mail or 'Finish carpentry & trim' in mail, 'the new-application email shows trade names')
ok('Other trade typed (to sort)' in mail and 'fire caulk' in mail, 'and the words to sort')

err = os.path.join(rig, 'php-errors.log')
ok(not os.path.exists(err) or os.path.getsize(err) == 0, 'no PHP error logged')
print('\n%d passed, %d failed' % (ok_n, bad_n)); print('FAILED' if bad_n else 'PASSED'); sys.exit(1 if bad_n else 0)
