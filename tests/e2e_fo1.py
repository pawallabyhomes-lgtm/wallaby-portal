#!/usr/bin/env python3
"""Change FO1, end to end on a test portal: Winston puts the folders in his own order (Arrange), the side menu can
show them newest first or most files first, and empty folders stay last and hidden until asked for.

  python3 tests/e2e_fo1.py <port> <rig dir>      prints PASSED or FAILED
The browser part runs when Playwright is installed; without it those checks are skipped, not failed.
"""
import json, os, re, sys, time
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
def job(): return json.load(open(JOB))
def ids(): return [s['id'] for s in job()['sections']]

# made-up folders: some full (with different upload times), some empty, one hidden, one Internal-only
files = os.path.join(P, 'data/rig-homes/files'); os.makedirs(files, exist_ok=True)
j = job(); now = int(time.time())
def item(f, label, days):
    open(os.path.join(files, f), 'wb').write(b'%PDF-1.4\n% made-up\n%%EOF\n')
    return {'file': f, 'label': label, 'type': 'pdf', 'ts': now - days * 86400, 'date': time.strftime('%b %d, %Y', time.localtime(now - days * 86400))}
by = {s['id']: s for s in j['sections']}
by['rhsd01']['items'] += [item('fo-a1.pdf', 'Option 1', 9), item('fo-a2.pdf', 'Option 2', 8), item('fo-a3.pdf', 'Option 3', 7)]
by['rhcd01']['items'] += [item('fo-c1.pdf', 'Agreement copy', 1)]
j['sections'] += [{'id': 'fohid1', 'name': 'Architectural changes', 'vis': 'team', 'shown': 'hide', 'items': [item('fo-h1.pdf', 'Window change', 0)]},
                  {'id': 'foint1', 'name': 'Costs', 'vis': 'owner', 'items': []}]
json.dump(j, open(JOB, 'w'))
start = ids()

owner = session('winston@rig.test')
page = owner.get(BASE + 'admin.php', params={'job': 'rig-homes'}).text
csrf = re.search(r'name="csrf" value="([^"]+)"', page).group(1)
lst = owner.get(BASE + 'docmove.php', params={'a': 'list', 'j': 'rig-homes'}).json()
nw = {s['id']: s.get('newest', 0) for s in lst['sections']}
ok(nw.get('fohid1', 0) > nw.get('rhcd01', 0) > nw.get('rhsd01', 0) > 0 and nw.get('rhsv01') == 0, 'the folder list gives each folder the time of its newest upload (0 when empty)')

def order(sess, seq, token=None):
    return sess.post(BASE + 'docmove.php', data={'a': 'order', 'j': 'rig-homes', 'csrf': csrf if token is None else token, 'sec[]': seq})

new = list(reversed(start))
r = order(owner, new)
ok(r.status_code == 200 and r.json().get('ok') and ids() == new, 'Arrange: the owner saves a new folder order, and the job keeps it')
ok('new order' in job()['activity'][-1]['text'], 'the job Activity says the folders were put in a new order')
cp = session('alex@rig.test').get(BASE + 'rig-homes?k=ckrighomes01').text
names = [n for n in ('Contract document', 'Schematic drawings') if n in cp]
ok(names and cp.find('Contract document') < cp.find('Schematic drawings'), "the client's page follows the new order")
r = order(owner, new)
ok(r.status_code == 200 and 'already' in r.json().get('say', ''), 'saving the same order again changes nothing')
r = order(owner, new[:-1])
ok(r.status_code == 409 and ids() == new, 'an order that leaves a folder out is refused, and nothing changes')
r = order(owner, new[:-1] + ['nope-not-a-folder'])
ok(r.status_code == 409 and ids() == new, 'an order with a folder that is not on the job is refused')
r = order(owner, start, token='wrong')
ok(r.status_code in (400, 403, 419) and ids() == new, 'a wrong form token is refused')

# staff cannot see Internal-only folders: their order leaves it out, and it keeps its place
staff = session('celine@rig.test')
sp = staff.get(BASE + 'admin.php', params={'job': 'rig-homes'}).text
scsrf = re.search(r'name="csrf" value="([^"]+)"', sp).group(1)
slist = [s['id'] for s in staff.get(BASE + 'docmove.php', params={'a': 'list', 'j': 'rig-homes'}).json()['sections']]
ok('foint1' not in slist, 'staff do not get the Internal-only folder in the list')
pos = ids().index('foint1')
r = staff.post(BASE + 'docmove.php', data={'a': 'order', 'j': 'rig-homes', 'csrf': scsrf, 'sec[]': list(reversed(slist))})
ok(r.status_code == 200 and ids().index('foint1') == pos and [x for x in ids() if x != 'foint1'] == list(reversed(slist)), 'staff can arrange the folders they see; the Internal-only folder keeps its place')

# review B1: two folders with no id (an old "Subcontracts" folder has none) never fold into one
j = job(); n0 = len(j['sections'])
j['sections'] += [{'name': 'Subcontracts', 'vis': 'owner', 'items': [item('fo-s1.pdf', 'Subcontract one, signed', 2)]},
                  {'name': 'Subcontracts 2', 'vis': 'owner', 'items': [item('fo-s2.pdf', 'Subcontract two, signed', 1)]},
                  {'id': 'rhsd01', 'name': 'Twin id', 'vis': 'owner', 'items': []}]
json.dump(j, open(JOB, 'w'))
now_ids = [s.get('id', '') for s in job()['sections']]
r = order(owner, list(reversed(now_ids)))
after = job()['sections']
ok(r.status_code == 409 and 'needed an ID' in r.json().get('error', '') and len(after) == n0 + 3, 'folders with no id or a shared id: nothing is lost; the portal gives each its own id and asks for a fresh look')
ok(len({s['id'] for s in after}) == len(after) and all(s['id'] for s in after), 'every folder now has its own id')
ok(sum(len(s['items']) for s in after) == sum(len(s['items']) for s in j['sections']), 'every document is still on the job')
r = order(owner, list(reversed(ids())))
ok(r.status_code == 200 and len(job()['sections']) == n0 + 3 and ids() == list(reversed([s['id'] for s in after])), 'then the order saves, with every folder kept')
r = owner.post(BASE + 'docmove.php', data={'a': 'order', 'j': 'rig-homes', 'csrf': csrf, 'sec[0][]': 'x'})
ok(r.status_code == 409 and r.text.lstrip().startswith('{'), 'odd input (ids as arrays) is refused with no PHP warning')

# review S1: Sales see their own jobs only, here as on admin.php
sales = session('sales@rig.test')
ok(sales.get(BASE + 'docmove.php', params={'a': 'list', 'j': 'rig-homes'}).status_code == 403, 'Sales cannot read the folders of a job that is not theirs')
before = ids()
r = sales.post(BASE + 'docmove.php', data={'a': 'order', 'j': 'rig-homes', 'csrf': csrf, 'sec[]': list(reversed(before))})
ok(r.status_code == 403 and ids() == before, 'nor change their order')

# nobody outside the office can change the order
for who in ('alex@rig.test', 'designer@rig.test'):
    s = session(who)
    r = s.post(BASE + 'docmove.php', data={'a': 'order', 'j': 'rig-homes', 'csrf': csrf, 'sec[]': start})
    ok(r.status_code == 403 and ids() != start, '%s cannot change the folder order' % who.split('@')[0])

# the side menu in a browser
try:
    from playwright.sync_api import sync_playwright
except Exception:
    sync_playwright = None
    print('  --  Playwright is not installed: the browser checks are skipped')
if sync_playwright:
    vis = 'els => els.filter(e => getComputedStyle(e).display != "none").map(e => e.getAttribute("data-sec"))'
    with sync_playwright() as p:
        b = p.chromium.launch(); pg = b.new_page(viewport={'width': 1280, 'height': 900}); errs = []
        pg.on('pageerror', lambda e: errs.append(str(e)))
        pg.goto(BASE + 'rigas?e=winston@rig.test'); pg.goto(BASE + 'admin.php?job=rig-homes'); pg.wait_for_timeout(1500)
        pg.evaluate('localStorage.removeItem("dm-fsort")'); pg.reload(); pg.wait_for_timeout(1500)
        secs = job()['sections']
        full = [x['id'] for x in secs if x.get('items')]
        newest = [x['id'] for x in sorted([x for x in secs if x.get('items')], key=lambda x: (-max(i.get('ts', 0) for i in x['items']), secs.index(x)))]
        ok(pg.eval_on_selector_all('.dm-tree a.dm-t', vis) == full, 'side menu, My order: the folders with files, in the job\'s order; empty folders hidden')
        ok(pg.locator('.dm-tree .dm-more').count() == 1 and 'empty' in pg.inner_text('.dm-tree .dm-more'), 'and a "Show empty folders" button')
        ok(pg.locator('.dm-tree a.dm-t[data-sec="fohid1"] .fo-off').count() == 1, 'a hidden folder is marked "hidden"')
        pg.click('.dm-tree .fo-dots'); pg.wait_for_timeout(200)   # FO2 (10 Dec): the switch and Arrange sit behind three dots
        pg.click('.fo-opt:has-text("Newest")'); pg.wait_for_timeout(300)
        ok(pg.eval_on_selector_all('.dm-tree a.dm-t', vis) == newest and newest[0] == 'fohid1', 'Newest: the folder with the newest upload first')
        pg.click('.fo-opt:has-text("Most files")'); pg.wait_for_timeout(300)
        ok(pg.eval_on_selector_all('.dm-tree a.dm-t', vis)[0] == 'rhsd01', 'Most files: the folder with the most files first')
        pg.reload(); pg.wait_for_timeout(1500)
        ok(pg.locator('.fo-opt.on').inner_text() == 'Most files', 'the switch is remembered on this device')
        pg.click('.dm-tree .dm-more'); pg.wait_for_timeout(300)
        shown = pg.eval_on_selector_all('.dm-tree a.dm-t', vis)
        ok(shown[-3:] and set(shown[-3:]) >= {'rhsv01', 'rhph01'} and shown.index('rhsv01') > shown.index('rhsd01'), 'Show empty folders: they come last')
        pg.click('.dm-tree .fo-dots'); pg.wait_for_timeout(200)   # FO2: hidden again after the reload
        pg.click('.fo-arrange'); pg.wait_for_timeout(300)
        rows = pg.eval_on_selector_all('.fo-row', 'els => els.map(e => e.getAttribute("data-sec"))')
        ok(rows == ids(), 'Arrange lists every folder in the job\'s order, empty ones too')
        pg.keyboard.press('Escape'); pg.wait_for_timeout(200)
        ok(pg.locator('.fo-sheet').count() == 0 and pg.evaluate('document.activeElement && document.activeElement.className') == 'fo-arrange', 'Escape closes it and gives the focus back to Arrange')
        pg.click('.fo-arrange'); pg.wait_for_timeout(300)
        pg.locator('.fo-row').nth(1).locator('.fo-up').click()
        g = pg.locator('.fo-row').last.locator('.fo-grip').bounding_box(); t = pg.locator('.fo-row').first.bounding_box()
        pg.mouse.move(g['x'] + g['width'] / 2, g['y'] + g['height'] / 2); pg.mouse.down()
        pg.mouse.move(g['x'] + 10, t['y'] + 5, steps=20); pg.mouse.up()
        want = [rows[-1], rows[1], rows[0]] + rows[2:-1]
        ok(pg.eval_on_selector_all('.fo-row', 'els => els.map(e => e.getAttribute("data-sec"))') == want, 'an arrow and a drag by the handle both move a folder')
        pg.click('.fo-cancel'); pg.wait_for_timeout(300)
        ok(ids() == rows and pg.locator('.fo-sheet').count() == 0, 'Cancel closes it and changes nothing')
        pg.click('.fo-arrange'); pg.wait_for_timeout(300)
        pg.locator('.fo-row').nth(1).locator('.fo-up').click()
        pg.click('.fo-save'); pg.wait_for_timeout(2000)
        ok(ids() == [rows[1], rows[0]] + rows[2:], 'Save order saves it')
        ok(pg.locator('.fo-opt.on').inner_text() == 'My order', 'and the side menu goes back to My order')
        ok(not errs, 'no script errors in the browser')
        b.close()

err = os.path.join(rig, 'php-errors.log')
ok(not os.path.exists(err) or os.path.getsize(err) == 0, 'no PHP error logged')
print('\n%d passed, %d failed' % (ok_n, bad_n)); print('FAILED' if bad_n else 'PASSED'); sys.exit(1 if bad_n else 0)
