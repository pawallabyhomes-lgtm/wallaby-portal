#!/usr/bin/env python3
"""Change TX1, the trade migration tool (tools/tx1_migrate_trades.php), end to end on a test portal with made-up
partners and a made-up sheet: the check changes nothing, --go applies exactly the checked plan, a second run finds
nothing to do, undo puts every record back, and a bad sheet or a stale plan is refused.

  python3 tests/e2e_tx1m.py <port> <rig dir>      prints PASSED or FAILED
"""
import csv, hashlib, json, os, re, shutil, subprocess, sys, tempfile
import requests

port, rig = sys.argv[1], sys.argv[2]
P = os.path.join(rig, 'var/www/portal')
BASE = 'http://127.0.0.1:%s/' % port
ok_n = 0; bad_n = 0
def ok(c, what):
    global ok_n, bad_n
    if c: ok_n += 1; print('  ok  ' + what)
    else: bad_n += 1; print('FAIL  ' + what)

# run as the web server's user, as on the server (the test portal runs as www-data when it can)
AS = ['runuser', '-u', 'www-data', '--'] if os.geteuid() == 0 and subprocess.run(['id', 'www-data'], capture_output=True).returncode == 0 else []
def php(code):
    return subprocess.run(AS + ['php', '-r', 'require "lib.php"; require_once "partner_lib.php"; ' + code], cwd=P, capture_output=True, text=True)
def tool(*a):
    r = subprocess.run(AS + ['php', 'tools/tx1_migrate_trades.php'] + list(a), cwd=P, capture_output=True, text=True)
    return r.returncode, r.stdout + r.stderr
def rec(pid):
    return json.load(open(os.path.join(P, 'data/partners', pid, 'partner.json')))
def sha(pid):
    return hashlib.sha256(open(os.path.join(P, 'data/partners', pid, 'partner.json'), 'rb').read()).hexdigest()

# made-up partners (never real ones)
board = {
    'sub-20261201-ta01': ('Example Flatwork Co', ['Concrete', 'Excavation']),
    'sub-20261201-ta02': ('Example Unknown LLC', []),
    'sub-20261201-ta03': ('Example Own Company', ['PA']),
    'sub-20261201-ta04': ('Example Hauling', ['Hauling', 'Tile', 'laser templates']),
    'sub-20261201-ta05': ('Example Late Framing', ['Framing', 'cement work']),
    'sub-20261201-ta06': ('Example Already Done', ['framing']),
    'sub-20261201-ta07': ('Example Tile and Stone', ['Tile', 'and Quartzite']),
    'sub-20261201-ta08': ('Example Saved Since', ['framing', 'finish-carpentry']),
    'sub-20261201-ta09': ('Example Odd Log', ['Tile']),
    'sub-20261201-ta10': ('=HYPERLINK("http://example.test")', ['Roofing']),
}
for pid, (co, tr) in board.items():
    r = php("$p = partner_blank(%s); $p['company'] = %s; $p['stage'] = 'applied'; $p['trades'] = json_decode(%s, true); save_partner($p);"
            % (json.dumps(pid), json.dumps(co), json.dumps(json.dumps(tr))))
    if r.returncode: print(r.stderr)
php("$p = load_partner('sub-20261201-ta09'); $p['activity'] = 'oops, not a list'; save_partner($p);")
ok(all(os.path.exists(os.path.join(P, 'data/partners', p, 'partner.json')) for p in board), 'made-up partners are on the test board')

work = tempfile.mkdtemp(prefix='tx1m-'); os.chmod(work, 0o777)
sheet = os.path.join(work, 'sheet.csv')
def write_sheet(rows, path=sheet):
    with open(path, 'w', newline='') as f:
        w = csv.writer(f); w.writerow(['id', 'company', 'stage', 'kind', 'phone', 'email', 'old_trades', 'NEW_trades', 'dropped_fragments', 'action', 'note'])
        for r in rows: w.writerow(r)
rows = [
    ['sub-20261201-ta01', 'Example Flatwork Co', 'applied', 'trade', '', '', 'Concrete ; Excavation', 'Concrete / flatwork ; Excavation / site work', '', '', ''],
    ['sub-20261201-ta02', 'Example Unknown LLC', 'applied', 'trade', '', '', '', '', '', 'TRADE UNKNOWN - ask on first call', 'no clue'],
    ['sub-20261201-ta03', 'Example Own Company', 'approved', 'trade', '', '', 'PA', '', 'PA', 'NOT A PARTNER - Winston to decide', 'own company'],
    ['sub-20261201-ta04', 'Example Hauling', 'applied', 'trade', '', '', 'Hauling', 'Dirt hauling / trucking', '', '', ''],
    ['sub-20261201-ta07', 'Example Tile and Stone', 'applied', 'trade', '', '', 'Tile ; and Quartzite', 'Tile', 'and Quartzite', '', ''],
    ['sub-20261201-ta08', 'Example Saved Since', 'applied', 'trade', '', '', 'Framing ; Finish carpentry', 'Framing', '', '', ''],
    ['sub-20261201-ta09', 'Example Odd Log', 'applied', 'trade', '', '', 'Tile', 'Tile', '', 'trade set by research', ''],
    ['sub-20261201-ta99', 'Example Gone', 'applied', 'trade', '', '', 'Roofing', 'Roofing', '', '', ''],
]
write_sheet(rows)
before = {p: sha(p) for p in board}

# 1. check only
out = os.path.join(work, 'check1')
rc, txt = tool('--sheet=' + sheet, '--out=' + out)
code = (re.search(r'--plan=([0-9a-f]{12})', txt) or [None, ''])[1]
ok(rc == 0 and code, 'the check runs and prints a plan code')
ok({p: sha(p) for p in board} == before, 'the check changes no record')
diff = list(csv.DictReader(open(os.path.join(out, 'trade-migration-diff.csv'))))
d = {r['id']: r for r in diff}
ok(set(d) == {'sub-20261201-ta0' + str(i) for i in (1, 2, 3, 4, 5, 7, 8, 9)} | {'sub-20261201-ta10'}, 'the diff lists the 9 records that change, not the one already on the new list')
ok(d['sub-20261201-ta10']['company'].startswith("'="), 'a company name that looks like a formula is made safe in the diff')
ok('changed since' not in d['sub-20261201-ta08']['why'] and d['sub-20261201-ta08']['trades after'] == 'Framing', 'an office save since the sheet (a name turned into its id) is not read as a change')
ok(d['sub-20261201-ta01']['trades after'] == 'Concrete / flatwork ; Excavation / site work' and d['sub-20261201-ta01']['trades now'] == 'Concrete ; Excavation', 'diff shows trades now and after, as names')
ok('phone' not in ''.join(diff[0].keys()).lower() and 'email' not in ''.join(diff[0].keys()).lower(), 'the diff carries no phone or email')
ok('In the sheet but not on the board (skipped): 1 (sub-20261201-ta99)' in txt, 'a sheet row with no board record is named and skipped')
ok('changed on the board since the sheet was made: 1' in txt and 'added after the sheet was made: 2' in txt, 'summary counts the changed-since and added-later records')

# 2. refusals: stale plan, reused folder, folder inside the portal, bad sheet
rc, txt = tool('--sheet=' + sheet, '--go', '--plan=000000000000', '--backup=' + os.path.join(work, 'bk0'))
ok(rc == 2 and 'REFUSED' in txt and {p: sha(p) for p in board} == before, 'a wrong plan code is refused and nothing changes')
rc, txt = tool('--sheet=' + sheet, '--out=' + out)
ok(rc == 2 and 'NEW folder' in txt, 'the check will not write into a folder that already exists')
rc, txt = tool('--sheet=' + sheet, '--out=' + os.path.join(P, 'data', 'x'))
ok(rc == 2 and 'outside the portal folder' in txt, 'the check will not write inside the portal folder')
os.symlink(P, os.path.join(work, 'lnk'))
rc, txt = tool('--sheet=' + sheet, '--out=' + os.path.join(work, 'lnk', 'leak'))
rc2, txt2 = tool('--sheet=' + sheet, '--out=' + work + '/../' + os.path.relpath(P, os.path.dirname(work)) + '/leak2')
ok(rc == 2 and rc2 == 2 and not os.path.exists(os.path.join(P, 'leak')) and not os.path.exists(os.path.join(P, 'leak2')), 'nor through a link or a .. path (and leaves no folder behind)')
odd = os.path.join(work, 'odd.csv'); write_sheet(rows[:1] + [['sub-20261201-ta05', 'x', 'applied', 'trade', '', '', 'Framing', 'Framing', '', 'DELETE THIS ONE', '']], odd)
rc, txt = tool('--sheet=' + odd, '--out=' + os.path.join(work, 'c3'))
ok(rc == 2 and 'DELETE THIS ONE' in txt and 'not one this tool knows' in txt, 'an action the tool does not know stops the run, naming it')
dd = os.path.join(P, 'data', 'partners'); st = os.stat(dd); os.chown(dd, 0 if AS else 65534, st.st_gid)
rc, txt = tool('--sheet=' + sheet, '--out=' + os.path.join(work, 'c4'))
os.chown(dd, st.st_uid, st.st_gid)
ok(rc == 2 and 'runuser -u' in txt, 'run as anyone but the owner of the partner records (root on the server), it refuses')
bad = os.path.join(work, 'bad.csv'); write_sheet(rows[:1] + [['sub-20261201-ta05', 'x', 'applied', 'trade', '', '', 'Framing', 'Framing ; Cement magic', '', '', '']], bad)
rc, txt = tool('--sheet=' + bad, '--out=' + os.path.join(work, 'c2'))
ok(rc == 2 and '"Cement magic" is not on the trade list' in txt, 'a sheet label that is not on the list stops the whole run, naming it')

# 3. apply exactly the checked plan
bk = os.path.join(work, 'bk1')
rc, txt = tool('--sheet=' + sheet, '--go', '--plan=' + code, '--backup=' + bk)
ok(rc == 0 and 'Applied plan ' + code + ': 9 record(s) changed' in txt, 'the plan applies: 9 records')
ok(json.load(open(os.path.join(bk, 'manifest.json')))['written'].keys() >= {'sub-20261201-ta01', 'sub-20261201-ta10'}, 'the undo list (manifest) names every record written')
ok(rec('sub-20261201-ta09')['trades'] == ['tile'] and isinstance(rec('sub-20261201-ta09')['activity'], list), 'a record with a broken log is still moved (the log is started fresh)')
a = {p: rec(p) for p in board}
ok(a['sub-20261201-ta01']['trades'] == ['concrete', 'excavation'] and a['sub-20261201-ta01']['trades_before'] == ['Concrete', 'Excavation'], 'sheet trades set as ids; the old words kept in trades_before')
ok(a['sub-20261201-ta02']['trades'] == [] and a['sub-20261201-ta02'].get('trade_review') == 'none', 'trade unknown: no trade, on the review queue')
ok(a['sub-20261201-ta03']['trades'] == [] and a['sub-20261201-ta03'].get('trade_review') == 'not-partner' and any('Nothing was deleted' in x['text'] for x in a['sub-20261201-ta03']['activity']), 'not a partner: kept, flagged, nothing deleted')
ok(a['sub-20261201-ta04']['trades'] == ['tile', 'hauling'] or sorted(a['sub-20261201-ta04']['trades']) == ['hauling', 'tile'], 'changed since the sheet: sheet trade plus the new trade')
ok(a['sub-20261201-ta04'].get('trade_other') == 'laser templates' and a['sub-20261201-ta04'].get('trade_review') == 'other', 'changed since the sheet: words not on the list go to the review note')
ok(a['sub-20261201-ta05']['trades'] == ['framing'] and a['sub-20261201-ta05'].get('trade_other') == 'cement work', 'added after the sheet: names become ids, the rest a review note')
ok(a['sub-20261201-ta06']['trades'] == ['framing'] and 'trades_before' not in a['sub-20261201-ta06'], 'a record already on the new list is left alone')
ok(any('and Quartzite' in x['text'] for x in a['sub-20261201-ta07']['activity']) and a['sub-20261201-ta07']['trades'] == ['tile'], 'dropped words are kept in the record\'s log')
ok(all(any('Trades moved to the new trade list' in x['text'] for x in a[p]['activity']) for p in board if p != 'sub-20261201-ta06'), 'every changed record has a log line saying what changed')

# 4. a second run finds nothing to do
rc, txt = tool('--sheet=' + sheet, '--out=' + os.path.join(work, 'check2'))
ok(rc == 0 and 'Records that change: 0' in txt, 'a second check finds nothing left to change')

# 5. the board shows names
s = requests.Session(); s.get(BASE + 'rigas', params={'e': 'winston@rig.test'})
b = s.get(BASE + 'partners.php', params={'id': 'sub-20261201-ta01'}).text
ok('Concrete / flatwork' in b and 'Excavation / site work' in b, 'the board shows the moved trades by name')
ok(requests.get(BASE + 'tools/tx1_migrate_trades.php').status_code in (403, 404), 'the tool is never a web page')
b4 = s.get(BASE + 'partners.php', params={'id': 'sub-20261201-ta04'}).text; b3 = s.get(BASE + 'partners.php', params={'id': 'sub-20261201-ta03'}).text
ok('To sort:' in b4 and 'laser templates' in b4 and 'may not be a trade partner' in b3, 'the record page says what is left to sort')

# office save: giving a trade clears "no trade given"
pg = s.get(BASE + 'partners.php', params={'id': 'sub-20261201-ta02'}).text
m = re.search(r'name="csrf" value="([^"]+)"', pg)
if m:
    s.post(BASE + 'partners.php?id=sub-20261201-ta02', data={'act': 'partner_save', 'id': 'sub-20261201-ta02', 'csrf': m.group(1), 'company': 'Example Unknown LLC', 'trades': 'Tile', 'kind': 'trade'})
ok(m is not None and rec('sub-20261201-ta02')['trades'] == ['tile'] and 'trade_review' not in rec('sub-20261201-ta02'), 'once the office types a trade in, "no trade given" goes away')

# 6. undo puts records back, but never over a later edit
r = php("$p = load_partner('sub-20261201-ta05'); $p['notes'] = 'edited after'; save_partner($p);")
rc, txt = tool('--undo=' + bk)
back = {p: sha(p) for p in board if p not in ('sub-20261201-ta02', 'sub-20261201-ta05', 'sub-20261201-ta06')}
ok(back == {p: before[p] for p in back}, 'undo puts every untouched record back exactly as it was')
ok(rec('sub-20261201-ta05').get('notes') == 'edited after' and 'changed since the migration' in txt and rc == 1, 'undo leaves a record edited after the migration alone, and says so')
rc, txt = tool('--undo=' + bk)
ok('7 were already back' in txt and 'put back' in txt, 'a second undo says the records are already back')

shutil.rmtree(work, ignore_errors=True)
err = os.path.join(rig, 'php-errors.log')
ok(not os.path.exists(err) or os.path.getsize(err) == 0, 'no PHP error logged')
print('\n%d passed, %d failed' % (ok_n, bad_n)); print('FAILED' if bad_n else 'PASSED'); sys.exit(1 if bad_n else 0)
