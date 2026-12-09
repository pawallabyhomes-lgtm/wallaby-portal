#!/usr/bin/env python3
"""Change QB2, end to end on a test portal: the Money tab suggests a QuickBooks invoice for a payment, Winston
confirms it, a QuickBooks pull marks the payment paid (no email), "Set back to due" puts the link on hold, Unlink.

  python3 tests/e2e_qb2.py <port> <rig dir>      prints PASSED or FAILED
"""
import json, os, re, sys, subprocess, time
import requests

port, rig = sys.argv[1], sys.argv[2]
P = os.path.join(rig, 'var/www/portal'); BASE = 'http://127.0.0.1:%s/' % port; SLUG = 'rig-pools'
ok_n = bad_n = 0
def ok(c, what):
    global ok_n, bad_n
    if c: ok_n += 1; print('  ok  ' + what)
    else: bad_n += 1; print('FAIL  ' + what)
def job(): return json.load(open(os.path.join(P, 'data', SLUG, 'job.json')))
def php(code):
    return subprocess.run(['php', '-d', 'opcache.enable=0', '-r', "chdir('%s'); require 'lib.php'; " % P + code], capture_output=True, text=True)
def mail_size():
    f = os.path.join(rig, 'mail.log'); return os.path.getsize(f) if os.path.exists(f) else 0

s = requests.Session(); assert s.get(BASE + 'rigas', params={'e': 'winston@rig.test'}).text.startswith('as ')
page = s.get(BASE + 'admin.php?job=%s&tab=money' % SLUG).text
csrf = re.search(r'name="csrf" value="([^"]+)"', page).group(1)

# a payment schedule, the job's QuickBooks customer, and the invoice list the read-only link would write
for label, amt in (('Deposit', '4,500'), ('Progress', '9000'), ('Final', '1500')):
    s.post(BASE + 'admin.php', data={'act': 'pay_add', 'csrf': csrf, 'job': SLUG, 'label': label, 'amount': amt, 'due': 'Test'}, allow_redirects=False)
pays = job()['money']['payments']
idx = {p['label']: i for i, p in enumerate(pays)}
ok(all(k in idx for k in ('Deposit', 'Progress', 'Final')), 'three payments on the schedule')
r = php("$d = wc_load_or_blank('%s'); $d['settings']['qb_customer'] = 'Rig Client:Pool'; wc_save('%s', $d); echo 'ok';" % (SLUG, SLUG))
ok(r.stdout.strip().endswith('ok'), "the job's QuickBooks customer is set (Costs)")
def write(invs):
    data = {'customer': 'Rig Client:Pool', 'source': 'QuickBooks Online, read only (portal link)', 'updated': time.strftime('%Y-%m-%d %H:%M CST'), 'invoices': invs}
    open(os.path.join(P, 'data', SLUG, 'payments.json'), 'w').write(json.dumps(data))
inv = lambda q, d, a, b: {'qid': q, 'doc': d, 'label': '', 'date': '2026-12-01', 'due': '2026-12-10', 'amount': a, 'balance': b, 'payments': [], 'cust': 'Rig Client:Pool', 'paid_in': b <= 0 and a > 0, 'paid_on': '2026-12-08' if b <= 0 else ''}
A, B, C = inv('701', '3101', 4500, 4500), inv('702', '3102', 9000, 9000), inv('703', '3103', 1500, 1500)
write([A, B, C])

# 1. the Money tab suggests, Winston confirms
page = s.get(BASE + 'admin.php?job=%s&tab=money' % SLUG).text
ok('Invoice 3101</b> ($4,500.00) looks like this payment' in page and 'Confirm match' in page, 'the Money tab suggests Invoice 3101 for the Deposit and asks to confirm')
ok(page.count('looks like this payment') == 3, 'each payment gets its own suggestion (3)')
before = mail_size()
fp = lambda label: re.search(r'name="i" value="%d"><input type="hidden" name="pfp" value="([0-9a-f]{12})"' % idx[label], page).group(1)
dfp = fp('Deposit')
r = s.post(BASE + 'admin.php', data={'act': 'pay_qb_link', 'csrf': csrf, 'job': SLUG, 'i': idx['Deposit'], 'inv': '701', 'pfp': dfp}, allow_redirects=False)
ok(r.status_code in (302, 303) and 'tab=money' in r.headers.get('Location', ''), 'Confirm match lands back on the Money tab')
flash = s.get(BASE + r.headers['Location']).text
ok('Linked Invoice 3101 to &quot;Deposit&quot;' in flash and 'marked paid by itself' in flash, 'the page says it is linked and what happens next')
p = job()['money']['payments'][idx['Deposit']]
ok(p.get('qb', {}).get('key') == '701' and p['status'] == 'due', 'job.json: linked, still due')
ok('Invoice 3101</b> &middot; $4,500.00, $4,500.00 still owed in QuickBooks' in flash and 'Unlink' in flash, 'the linked payment shows what QuickBooks says, with Unlink')

# 2. refusals
pfpP = fp('Progress')
r = s.post(BASE + 'admin.php', data={'act': 'pay_qb_link', 'csrf': csrf, 'job': SLUG, 'i': idx['Progress'], 'inv': '701', 'pfp': pfpP}, allow_redirects=False)
ok('already linked to another payment' in s.get(BASE + r.headers['Location']).text and 'qb' not in job()['money']['payments'][idx['Progress']], 'the same invoice cannot go on two payments')
s.post(BASE + 'admin.php', data={'act': 'pay_qb_link', 'csrf': 'wrong', 'job': SLUG, 'i': idx['Progress'], 'inv': '702', 'pfp': pfpP}, allow_redirects=False)
ok('qb' not in job()['money']['payments'][idx['Progress']], 'a wrong form token links nothing')
requests.post(BASE + 'admin.php', data={'act': 'pay_qb_link', 'job': SLUG, 'i': idx['Progress'], 'inv': '702', 'pfp': pfpP}, allow_redirects=False)
r = s.post(BASE + 'admin.php', data={'act': 'pay_qb_link', 'csrf': csrf, 'job': SLUG, 'i': idx['Progress'], 'inv': '702', 'pfp': '000000000000'}, allow_redirects=False)
ok('changed since the page was drawn' in s.get(BASE + r.headers['Location']).text and 'qb' not in job()['money']['payments'][idx['Progress']], 'a button drawn for a different payment (wrong fingerprint) links nothing')
ok('qb' not in job()['money']['payments'][idx['Progress']], 'nobody signed in: nothing linked')

# 3. a QuickBooks pull sees 3101 paid (the pull calls qb2_sync right after it writes the list)
page_before = s.get(BASE + 'admin.php?job=%s&tab=money' % SLUG).text   # Winston has the Money tab open: Deposit DUE
A2 = dict(A, balance=0, paid_in=True, paid_on='2026-12-08'); write([A2, B, C])
r = php("echo qb2_sync('%s', json_decode(file_get_contents(DATA_DIR . '/%s/payments.json'), true)['invoices']);" % (SLUG, SLUG))
ok(r.stdout.strip().endswith('1'), 'the pull marks one payment paid')
p = job()['money']['payments'][idx['Deposit']]
ok(p['status'] == 'paid' and p.get('paid_by') == 'QuickBooks', 'job.json: the Deposit is paid, by QuickBooks')
ok(mail_size() == before, 'no email was sent to the client')
page = s.get(BASE + 'admin.php?job=%s&tab=money' % SLUG).text
ok('(QuickBooks)' in page and 'paid in full in QuickBooks' in page, 'the Money tab shows it paid, by QuickBooks')
mf = re.search(r'name="act" value="pay_mark">.*?name="i" value="%d"><input type="hidden" name="want" value="(paid|due)"><input type="hidden" name="pfp" value="([0-9a-f]{12})"' % idx['Deposit'], page_before, re.S)
ok(mf and mf.group(1) == 'paid', 'the Mark paid button on the open page says what it showed (want=paid)')
r = s.post(BASE + 'admin.php', data={'act': 'pay_mark', 'csrf': csrf, 'job': SLUG, 'i': idx['Deposit'], 'want': mf.group(1), 'pfp': mf.group(2)}, allow_redirects=False)
ok('already marked paid' in s.get(BASE + r.headers['Location']).text and job()['money']['payments'][idx['Deposit']]['status'] == 'paid' and not job()['money']['payments'][idx['Deposit']]['qb'].get('hold'), 'tapping that old Mark paid button after QuickBooks marked it: it stays paid, nothing is undone')
act = s.get(BASE + 'admin.php?job=%s&tab=activity' % SLUG).text
ok('Invoice 3101 paid in full, so &quot;Deposit&quot; is marked paid. No email was sent.' in act, 'the job activity says so')
cp = requests.Session(); cp.get(BASE + 'rigas', params={'e': 'casey@rig.test'})
ok(cp.get(BASE + 'rig-pools?k=ckrigpools01').status_code == 200, "the client's page still opens")

# 4. Winston sets it back to due: the link goes on hold, a pull leaves it due
r = s.post(BASE + 'admin.php', data={'act': 'pay_mark', 'csrf': csrf, 'job': SLUG, 'i': idx['Deposit'], 'want': 'due'}, allow_redirects=False)
ok('will not mark it paid again' in s.get(BASE + r.headers['Location']).text, 'set back to due: the page says QuickBooks will not mark it again')
php("qb2_sync('%s', json_decode(file_get_contents(DATA_DIR . '/%s/payments.json'), true)['invoices']);" % (SLUG, SLUG))
p = job()['money']['payments'][idx['Deposit']]
ok(p['status'] == 'due' and p['qb'].get('hold') is True and 'paid_by' not in p, 'the next pull leaves it due (on hold)')
ok('Link again' in s.get(BASE + 'admin.php?job=%s&tab=money' % SLUG).text, 'the Money tab offers Link again')

# 5. Unlink
r = s.post(BASE + 'admin.php', data={'act': 'pay_qb_unlink', 'csrf': csrf, 'job': SLUG, 'i': idx['Deposit'], 'pfp': dfp}, allow_redirects=False)
ok('Unlinked' in s.get(BASE + r.headers['Location']).text and 'qb' not in job()['money']['payments'][idx['Deposit']], 'Unlink takes the link off')

# 6. a mark paid by hand still emails as before (QB2 did not change that)
r = s.post(BASE + 'admin.php', data={'act': 'pay_mark', 'csrf': csrf, 'job': SLUG, 'i': idx['Final']}, allow_redirects=False)
ok(job()['money']['payments'][idx['Final']]['status'] == 'paid' and 'paid_by' not in job()['money']['payments'][idx['Final']], 'Mark paid by hand works as before (no QuickBooks tag)')

print('\n%d passed, %d failed' % (ok_n, bad_n)); print('FAILED' if bad_n else 'PASSED')
sys.exit(1 if bad_n else 0)
