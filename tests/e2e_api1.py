#!/usr/bin/env python3
"""Change API1, end to end on a test portal: Winston makes a connector key on Logins, Claude talks MCP to mcp.php
with it, the key can be turned off and replaced, and nobody else gets in.

  python3 tests/e2e_api1.py <port> <rig dir>      prints PASSED or FAILED
"""
import json, os, re, sys
import requests

port, rig = sys.argv[1], sys.argv[2]
P = os.path.join(rig, 'var/www/portal'); BASE = 'http://127.0.0.1:%s/' % port; MCP = BASE + 'mcp.php'
ok_n = bad_n = 0
def ok(c, what):
    global ok_n, bad_n
    if c: ok_n += 1; print('  ok  ' + what)
    else: bad_n += 1; print('FAIL  ' + what)
def rpc(key, method, params=None, id_=1, headers=None):
    h = {'Content-Type': 'application/json', 'Accept': 'application/json, text/event-stream'}
    if key: h['Authorization'] = 'Bearer ' + key
    h.update(headers or {})
    body = {'jsonrpc': '2.0', 'method': method}
    if id_ is not None: body['id'] = id_
    if params is not None: body['params'] = params
    return requests.post(MCP, data=json.dumps(body), headers=h, timeout=30)
def session(who):
    s = requests.Session(); assert s.get(BASE + 'rigas', params={'e': who}).text.startswith('as '); return s

# 1. before any key: nothing gets in
r = rpc('wpc_' + '0' * 48, 'initialize', {'protocolVersion': '2025-06-18'})
ok(r.status_code == 401 and 'Bearer' in r.headers.get('WWW-Authenticate', ''), 'no key made yet: 401 with a Bearer challenge')
r = rpc(None, 'tools/list'); ok(r.status_code == 401, 'no key sent: 401')

# 2. Winston makes a key on Logins
owner = session('winston@rig.test')
page = owner.get(BASE + 'users.php').text
ok('Claude connector' in page and 'Make a connector key' in page, 'Logins shows the Claude connector card, not set up yet')
csrf = re.search(r'name="csrf" value="([^"]+)"', page).group(1)
r = owner.post(BASE + 'users.php', data={'act': 'mcp_newkey', 'csrf': csrf}, allow_redirects=False)
ok(r.status_code in (302, 303) and 'claude-connector' in r.headers.get('Location', ''), 'Make a connector key lands back on the card')
page = owner.get(BASE + 'users.php').text
m = re.search(r'id="mcpKey"[^>]*>(wpc_[0-9a-f]{48})<', page)
ok(bool(m) and 'shown only this once' in page and '/mcp.php' in page, 'the new key is shown once, with the setup steps')
key = m.group(1) if m else ''
ok(key not in owner.get(BASE + 'users.php').text, 'the key is not shown again')
secure = os.path.join(rig, 'home/wallabyh/wallaby-secure')
stored = ''.join(open(os.path.join(dp, f)).read() for dp, _, fs in os.walk(secure) for f in fs if 'claude-connector' in f)
ok(key and key not in stored, 'the key itself is stored nowhere on the server (only its fingerprint)')

# 3. staff and sales cannot make or turn keys
for who in ('celine@rig.test', 'sales@rig.test'):
    s = session(who); c = re.search(r'name="csrf" value="([^"]+)"', s.get(BASE + 'today.php').text)
    r = s.post(BASE + 'users.php', data={'act': 'mcp_newkey', 'csrf': c.group(1) if c else ''}, allow_redirects=False)
    ok(r.status_code in (302, 403) and 'shown only this once' not in r.text, '%s cannot make a connector key' % who.split('@')[0])
ok(rpc(key, 'ping').status_code == 200, 'and the key Winston made still works')

# 4. Claude talks MCP with the key
r = rpc(key, 'initialize', {'protocolVersion': '2025-06-18', 'capabilities': {}, 'clientInfo': {'name': 'claude', 'version': '1'}})
j = r.json() if r.status_code == 200 else {}
ok(r.status_code == 200 and r.headers.get('Content-Type', '').startswith('application/json') and j.get('result', {}).get('protocolVersion') == '2025-06-18', 'initialize: 200 JSON, version agreed')
ok(rpc(key, 'notifications/initialized', id_=None).status_code == 202, 'notifications/initialized: 202, no body')
tools = [t['name'] for t in rpc(key, 'tools/list').json()['result']['tools']]
ok(len(tools) == 7 and 'add_todo' in tools and not any('delete' in t for t in tools), 'tools/list: the seven tools, none that delete')
res = rpc(key, 'tools/call', {'name': 'list_jobs', 'arguments': {}}).json()['result']
ids = [x['id'] for x in res['structuredContent']['jobs']]
ok(not res['isError'] and 'rig-homes' in ids and 'rig-pools' in ids, 'list_jobs: sees the jobs')
res = rpc(key, 'tools/call', {'name': 'get_job', 'arguments': {'job': 'rig-homes'}}).json()['result']
ok(not res['isError'] and res['structuredContent']['job']['id'] == 'rig-homes', 'get_job: reads a job')
res = rpc(key, 'tools/call', {'name': 'add_todo', 'arguments': {'title': 'Book the crane for the Rig pool', 'job': 'rig-pools', 'due': '2026-12-18'}}).json()['result']
ok(not res['isError'] and res['structuredContent']['added']['title'] == 'Book the crane for the Rig pool', 'add_todo: added')
todos = json.load(open(os.path.join(P, 'data/todos.json')))
ok(any(t.get('title') == 'Book the crane for the Rig pool' and t.get('created_by') == 'Claude' for t in todos), 'the to-do is in the portal, made by Claude')
res = rpc(key, 'tools/call', {'name': 'add_note', 'arguments': {'job': 'rig-pools', 'text': 'Crane booked by phone.'}}).json()['result']
jp = json.load(open(os.path.join(P, 'data/rig-pools/job.json')))
ok(not res['isError'] and jp['activity'][-1]['who'] == 'Claude' and 'Crane booked by phone.' in jp['activity'][-1]['text'], 'add_note: on the job, by Claude')
before_money = json.dumps(jp.get('money'))
res = rpc(key, 'tools/call', {'name': 'update_job_details', 'arguments': {'job': 'rig-pools', 'brief_onsite': 'Side gate, no dog.'}}).json()['result']
jp = json.load(open(os.path.join(P, 'data/rig-pools/job.json')))
ok(not res['isError'] and jp['brief']['onsite'] == 'Side gate, no dog.' and json.dumps(jp.get('money')) == before_money, 'update_job_details: fills in the brief, money untouched')
res = rpc(key, 'tools/call', {'name': 'get_job', 'arguments': {'job': 'nope-not-a-job'}}).json()['result']
ok(res['isError'] is True, 'a refused call comes back as a tool error, not a crash')
r = rpc(key, 'tools/call', {'name': 'delete_job', 'arguments': {'job': 'rig-pools'}})
ok(r.json().get('error', {}).get('code') == -32602 and os.path.exists(os.path.join(P, 'data/rig-pools/job.json')), 'a tool that does not exist (delete_job) is refused')
mail = os.path.join(rig, 'mail.log'); ok(not os.path.exists(mail) or 'Crane booked' not in open(mail).read(), 'nothing was emailed')

# 5. other doors stay shut
ok(requests.get(MCP, headers={'Authorization': 'Bearer ' + key}).status_code == 405, 'GET with the key: 405 (no event stream)')
ok(rpc(key, 'ping', headers={'Origin': 'https://evil.example'}).status_code == 403, 'a request from another web page (Origin) is refused')
ok(rpc(key, 'ping', headers={'Origin': 'https://claude.ai'}).status_code == 200, 'a request marked as from claude.ai is fine')
ok(rpc(key[:-1] + ('0' if key[-1] != '0' else '1'), 'ping').status_code == 401, 'one character wrong: 401')
r = requests.post(MCP, data='{not json', headers={'Authorization': 'Bearer ' + key, 'Content-Type': 'application/json'})
ok(r.status_code == 400 and r.json()['error']['code'] == -32700, 'broken JSON: 400 parse error')
r = requests.post(MCP, data='x' * 300000, headers={'Authorization': 'Bearer ' + key, 'Content-Type': 'application/json'})
ok(r.status_code == 413, 'a request over 256 KB: 413')
ok(requests.get(BASE + 'mcp_lib.php').status_code == 404, 'the connector library is not a page')
r = requests.post(MCP, data=json.dumps([{'jsonrpc': '2.0', 'id': 1, 'method': 'ping'}, {'jsonrpc': '2.0', 'id': 2, 'method': 'ping'}]), headers={'Authorization': 'Bearer ' + key, 'Content-Type': 'application/json'})
ok(r.status_code == 400 and 'Batches are not supported' in r.text, 'a batch (many calls in one request) is refused, so the limit counts every call')
res = rpc(key, 'tools/call', {'name': 'add_schedule_item', 'arguments': {'job': 'rig-pools', 'title': 'Call 615-555-9999 now', 'start': '2026-12-21'}}).json()['result']
jp = json.load(open(os.path.join(P, 'data/rig-pools/job.json')))
ok(not res['isError'] and jp['schedule'][-1].get('quiet') is True, 'add_schedule_item: the row is quiet')
import subprocess
out = subprocess.run(['php', '-d', 'opcache.enable=0', '-r', "chdir('%s'); require 'lib.php'; $j = load_job('rig-pools'); echo json_encode(array_column(ct1_seen_sched($j), 't'));" % P], capture_output=True, text=True).stdout
ok('Call 615' not in out, 'the client text service never sees Claude\'s row, so no text with Claude\'s words goes to the client')
ok(owner.get(BASE + 'admin.php').status_code == 200, 'the owner\'s own sign-in is not touched')
# round 2 S1: a phone Claude gives is never written (the portal texts the client on it); it goes to Winston
jp = json.load(open(os.path.join(P, 'data/rig-pools/job.json'))); jp['client_phone'] = ''; json.dump(jp, open(os.path.join(P, 'data/rig-pools/job.json'), 'w'))
res = rpc(key, 'tools/call', {'name': 'update_job_details', 'arguments': {'job': 'rig-pools', 'client_phone': '615-555-0177'}}).json()['result']
jp = json.load(open(os.path.join(P, 'data/rig-pools/job.json')))
ok(not res['isError'] and jp.get('client_phone', '') == '' and res['structuredContent']['sent_to_winston'], 'a client phone from Claude is not written, even into an empty field; it goes to Winston')
# round 2 S2: line breaks in a one-line field become spaces
res = rpc(key, 'tools/call', {'name': 'add_schedule_item', 'arguments': {'job': 'rig-pools', 'title': 'Pour\r\nReply-To: x@evil.test', 'start': '2026-12-22'}}).json()['result']
jp = json.load(open(os.path.join(P, 'data/rig-pools/job.json')))
ok(not res['isError'] and jp['schedule'][-1]['title'] == 'Pour Reply-To: x@evil.test', 'a schedule title from Claude is on one line')

# 6. turn off, turn on, new key
page = owner.get(BASE + 'users.php').text; csrf = re.search(r'name="csrf" value="([^"]+)"', page).group(1)
ok('Key ending ' + key[-4:] in page and 'Last calls' in page and 'add todo' in page, 'the card shows the key\'s last 4 characters and the last calls')
owner.post(BASE + 'users.php', data={'act': 'mcp_off', 'csrf': csrf}, allow_redirects=False)
ok(rpc(key, 'ping').status_code == 401, 'Turn off: the key stops working')
owner.post(BASE + 'users.php', data={'act': 'mcp_on', 'csrf': csrf}, allow_redirects=False)
ok(rpc(key, 'ping').status_code == 200, 'Turn on: it works again')
owner.post(BASE + 'users.php', data={'act': 'mcp_newkey', 'csrf': csrf}, allow_redirects=False)
key2 = re.search(r'id="mcpKey"[^>]*>(wpc_[0-9a-f]{48})<', owner.get(BASE + 'users.php').text).group(1)
ok(rpc(key, 'ping').status_code == 401 and rpc(key2, 'ping').status_code == 200, 'a new key: the old one stops, the new one works')
r = owner.post(BASE + 'users.php', data={'act': 'mcp_off', 'csrf': 'wrong'}, allow_redirects=False)
ok(rpc(key2, 'ping').status_code == 200, 'a wrong form token cannot turn it off')

print('\n%d passed, %d failed' % (ok_n, bad_n)); print('FAILED' if bad_n else 'PASSED')
sys.exit(1 if bad_n else 0)
