<?php
// tests/core_access_tests.php - THE CORE, part 1 (10 Dec 2026): the one rulebook for who sees what (core/access.php).
// Every folder kind, switched on and off, for every audience. Run from the portal folder:  php tests/core_access_tests.php  (PASSED)
if (PHP_SAPI !== 'cli'){ http_response_code(404); exit; }   // command line only, never from the web
error_reporting(E_ALL);
ini_set('display_errors', '1');
require_once dirname(__DIR__) . '/lib.php';

$pass = 0; $fail = 0;
function ok($cond, $what){ global $pass, $fail; if ($cond){ $pass++; echo "  ok  $what\n"; } else { $fail++; echo "FAIL  $what\n"; } }

// who sees each kind of folder (switched on); switched off: the office only
$want = ['all' => ['client', 'team', 'office'], 'client' => ['client', 'office'], 'team' => ['client', 'team', 'office'],
         'permit' => ['inspector', 'office'], 'owner' => ['office']];
foreach ($want as $vis => $who){
  ok(acc_folder_audiences(['vis' => $vis]) == $who, "a folder set to $vis is seen by " . implode(', ', $who));
  ok(acc_folder_audiences(['vis' => $vis, 'shown' => 'hide']) == ['office'], "switched off, a $vis folder is seen by the office only");
}
ok(acc_folder_audiences([]) == $want['all'], 'a folder with no setting counts as Everyone');
ok(acc_folder_audiences(['vis' => ['all']]) == $want['all'], 'a damaged setting (not a word) counts as Everyone, never an error');
ok(acc_folder_audiences(null) === [], 'no folder: nobody');
ok(!acc_can_see_folder(['vis' => 'all'], 'inspector'), 'the inspector page never shows Everyone folders (Inspector folders only)');
ok(!acc_can_see_folder(['vis' => 'all'], 'crew') && !acc_can_see_folder(['vis' => 'all'], ['client']), 'the crew, and a crafted audience, see nothing');

ok(acc_audiences_from_flags(['c' => true, 't' => false, 'p' => 1, 'o' => 0]) == ['client', 'inspector'], 'session flags stand for audiences');
ok(acc_audiences_from_flags('x') === [], 'no flags: no audience');

$it = fn($f) => ['type' => 'pdf', 'file' => $f, 'label' => $f, 'ts' => 1];
$job = ['slug' => 'core-test', 'sections' => [
  ['id' => 'a', 'vis' => 'all', 'items' => [$it('all.pdf'), ['type' => 'img', 'file' => 'photo.jpg', 'thumb' => 'photo-t.jpg']]],
  ['id' => 'c', 'vis' => 'client', 'items' => [$it('client.pdf'), ['type' => 'pdf', 'file' => 'q.pdf', 'approval' => ['sig' => 'sig1.png']]]],
  ['id' => 't', 'vis' => 'team', 'items' => [$it('team.pdf')]],
  ['id' => 'p', 'vis' => 'permit', 'items' => [$it('permit.pdf'), $it('permit-sent.pdf')]],
  ['id' => 'h', 'vis' => 'team', 'shown' => 'hide', 'items' => [$it('hidden.pdf'), $it('hidden-sent.pdf')]],
  ['id' => 'o', 'vis' => 'owner', 'items' => [$it('internal.pdf'), $it('internal-sent.pdf')]],
], 'messages' => [
  ['from' => 'owner', 'text' => 'x', 'doc' => ['shared' => true, 'file' => 'permit-sent.pdf']],
  ['from' => 'owner', 'text' => 'x', 'doc' => ['shared' => true, 'file' => 'hidden-sent.pdf']],
  ['from' => 'owner', 'text' => 'x', 'doc' => ['shared' => true, 'file' => 'internal-sent.pdf']],
  ['from' => 'client', 'text' => 'x', 'doc' => ['shared' => true, 'file' => 'team.pdf']],
]];
ok((acc_file_folder($job, 'photo-t.jpg')['id'] ?? '') === 'a' && (acc_file_folder($job, 'sig1.png')['id'] ?? '') === 'c', 'a preview and a signature picture belong to their folder');
ok(acc_file_folder($job, '../all.pdf')['id'] === 'a' && acc_file_folder($job, 'nope.pdf') === null && acc_file_folder($job, '') === null, 'a path is reduced to its name; an unlisted file has no folder');

$case = function($file, $aud) use ($job){ return acc_can_open_file($job, $file, [$aud]); };
$grid = [   //            client  team   inspector office
  'all.pdf'           => [true,  true,  false,    true],
  'client.pdf'        => [true,  false, false,    true],
  'team.pdf'          => [true,  true,  false,    true],
  'permit.pdf'        => [false, false, true,     true],
  'hidden.pdf'        => [false, false, false,    true],
  'internal.pdf'      => [false, false, false,    true],
  'permit-sent.pdf'   => [true,  false, true,     true],   // sent to the client in a message: opens for the client
  'hidden-sent.pdf'   => [true,  false, false,    true],
  'internal-sent.pdf' => [false, false, false,    true],   // never Internal, sent or not
  'nope.pdf'          => [false, false, false,    false],
];
foreach ($grid as $f => $row) foreach (['client', 'team', 'inspector', 'office'] as $k => $aud)
  ok($case($f, $aud) === $row[$k], "$aud " . ($row[$k] ? 'may' : 'may not') . " open $f");
ok(acc_can_open_file($job, 'client.pdf', ['team', 'client']), 'two audiences: either one is enough');

// what Winston gives the client opens for them, wherever it sits (never Internal); a file in two folders opens if either allows
$job2 = ['slug' => 'core-test2', 'sections' => [
  ['id' => 'k', 'vis' => 'client', 'shown' => 'hide', 'items' => [['type' => 'pdf', 'file' => 'agree.pdf', 'contract' => 'pool', 'cver' => 1, 'sig_req' => true, 'approvals' => [['sig' => 'agree-sig.png']]],
                                                                  ['type' => 'pdf', 'file' => 'draft.pdf', 'contract' => 'pool', 'cver' => 0]]],
  ['id' => 'h', 'vis' => 'all', 'shown' => 'hide', 'items' => [$it('dup.pdf'), $it('later-off.pdf')]],
  ['id' => 's', 'vis' => 'all', 'items' => [$it('dup.pdf')]],
  ['id' => 'o', 'vis' => 'owner', 'items' => [$it('dup2.pdf'), ['type' => 'pdf', 'file' => 'agree-int.pdf', 'contract' => 'x', 'sig_req' => true]]],
  ['id' => 't', 'vis' => 'team', 'items' => [$it('dup2.pdf')]],
], 'messages' => [['from' => 'owner', 'text' => 'x', 'doc' => ['file' => 'later-off.pdf']], ['from' => 'owner', 'text' => 'x', 'doc' => ['file' => 'agree-int.pdf', 'shared' => 1]]]];
ok(acc_can_open_file($job2, 'agree.pdf', ['client']) && acc_can_open_file($job2, 'agree-sig.png', ['client']), 'an agreement released to the client (and its signature) opens for them, even in a switched-off folder');
ok(!acc_can_open_file($job2, 'agree.pdf', ['team']) && !acc_can_open_file($job2, 'draft.pdf', ['client']), 'not for the team; and a contract file not released to sign stays with the folder');
ok(!acc_can_open_file($job2, 'agree-int.pdf', ['client']), 'an agreement in an Internal folder never opens for the client, even shared in a message');
ok(acc_can_open_file($job2, 'later-off.pdf', ['client']) && !acc_can_open_file($job2, 'later-off.pdf', ['team']), 'CORE2: a document sent to the client still opens for them after its folder is switched off (only for the client)');
ok(acc_sent_to_client($job2, 'later-off.pdf') && !acc_sent_to_client($job2, 'dup.pdf') && !acc_sent_to_client($job2, '') && !acc_sent_to_client(null, 'later-off.pdf'), 'CORE2: any message of Winston\'s that carries the document counts, shared or not');
$job3 = $job2; $job3['messages'][] = ['from' => 'client', 'text' => 'x', 'doc' => ['file' => 'dup.pdf']];
$job3['sections'][1]['items'][] = $it('client-sent.pdf'); $job3['messages'][] = ['from' => 'client', 'text' => 'x', 'doc' => ['file' => 'client-sent.pdf']];
ok(!acc_can_open_file($job3, 'client-sent.pdf', ['client']), 'a message from the client does not count');

// CORE2 (Part 3): which folders each job page shows, and where a client or team member may upload
$pg = ['id' => 'x', 'vis' => 'all'];
$f = function($vis, $shown = 'show') { return ['id' => 'f', 'vis' => $vis, 'shown' => $shown]; };
$want = [   // vis => [client, team, inspector, crew] on a page, folder shown
  'all' => [true, true, false, true], 'client' => [true, false, false, false], 'team' => [true, true, false, false],
  'permit' => [false, false, true, false], 'owner' => [false, false, false, false], 'odd' => [true, true, false, true],
];
foreach ($want as $vis => $row) foreach (['client', 'team', 'inspector', 'crew'] as $i => $page){
  ok(acc_page_shows_folder($f($vis), $page) === $row[$i], "page $page, folder $vis: " . ($row[$i] ? 'shown' : 'not shown'));
  ok(acc_page_shows_folder($f($vis, 'hide'), $page) === false, "page $page, folder $vis switched off: not shown");
  ok(acc_page_shows_folder($f($vis, 'hide'), $page, true) === $row[$i], "page $page, folder $vis switched off, the office looking: as if on");
}
ok(!acc_page_shows_folder(null, 'client') && !acc_page_shows_folder($f('all'), 'office') && !acc_page_shows_folder($f('all'), ''), 'no folder, or no such page: nothing');
ok(acc_can_upload_to($f('all'), 'client') && acc_can_upload_to($f('client'), 'client') && acc_can_upload_to($f('team'), 'client'), 'a client uploads into the folders on their page');
ok(acc_can_upload_to($f('all'), 'team') && acc_can_upload_to($f('team'), 'team') && !acc_can_upload_to($f('client'), 'team'), 'a team member uploads into Everyone and Client + team, never Client only');
ok(!acc_can_upload_to($f('permit'), 'client') && !acc_can_upload_to($f('owner'), 'client') && !acc_can_upload_to($f('all', 'hide'), 'client') && !acc_can_upload_to($f('permit'), 'inspector') && !acc_can_upload_to($f('all'), 'office'), 'never Inspector, Internal or a switched-off folder; the inspector and the office do not upload here');
ok(acc_can_open_file($job2, 'dup.pdf', ['client']) && acc_can_open_file($job2, 'dup.pdf', ['team']), 'a name in a switched-off folder and a shown one: the shown one decides');
ok(acc_can_open_file($job2, 'dup2.pdf', ['team']) && acc_can_open_file($job2, 'dup2.pdf', ['office']) && (acc_file_folder($job2, 'dup2.pdf')['id'] ?? '') === 't', 'a name in an Internal folder and a shared one: the shared one decides');
ok(!acc_can_open_file($job, 'client.pdf', []) && !acc_can_open_file($job, 'client.pdf', [['client']]), 'no audience, or a crafted one: no');
ok(array_column(acc_visible_folders($job, 'team'), 'id') === ['a', 't'] && array_column(acc_visible_folders($job, 'inspector'), 'id') === ['p'], 'the folders each page shows, in order');

// ARC1: an archived job (Past clients and Lost too) is locked; only an owner login opens it
$arc = $job; $arc['archived'] = true;
ok(acc_job_archived($arc) && !acc_job_archived($job) && !acc_job_archived(null) && !acc_job_archived(['archived' => false]), 'archived means the archived mark, nothing else');
foreach (['client', 'team', 'inspector'] as $a) ok(!acc_can_open_file($arc, 'all.pdf', [$a]), "archived: nothing opens for the $a");
ok(!acc_can_open_file($arc, 'all.pdf', ['client', 'team', 'inspector']), 'archived: not even with every outside pass at once');
ok(acc_can_open_file($arc, 'all.pdf', ['office']), 'archived: the office pass still opens it (the doors give it only to a login that may open the job)');
ok(acc_archive_ok(['role' => 'owner']) && acc_archive_ok(['role' => 'owner', 'passcode' => true]) && acc_archive_ok(['role' => 'x', 'passcode' => true]), 'an owner login, or the break-glass passcode, may open an archived job');
ok(!acc_archive_ok(['role' => 'staff']) && !acc_archive_ok(['role' => 'sales']) && !acc_archive_ok(['role' => 'client']) && !acc_archive_ok(null) && !acc_archive_ok(['role' => 'owner', 'active' => false]), 'staff, Sales, a client, nobody, or a switched-off owner may not');
ok(acc_job_closed_to($arc, ['role' => 'staff']) && !acc_job_closed_to($arc, ['role' => 'owner']) && !acc_job_closed_to($job, ['role' => 'client']) && acc_job_closed_to($arc, null), 'closed to everyone but the owner; an open job is closed to nobody here');

// CORE3 (Part 4): one list of people, the page each opens; the door and the sign-in links both read it
$pj = ['slug' => 'pp', 'client' => 'Pat', 'client_email' => ' Pat@X.test ', 'permit_email' => 'city@x.test',
  'team' => [['id' => 'tm1', 'name' => 'Sam', 'email' => 'sam@x.test'], ['id' => 'tm2', 'name' => '', 'email' => 'ivy@x.test', 'role_id' => 'inspector'],
             ['id' => 'tm3', 'name' => 'Gone', 'email' => 'gone@x.test', 'role_id' => 'no-such-role-arc'], ['id' => 'tm4', 'name' => 'Bad', 'email' => 'not-an-email'], 'junk'],
  'crew' => ['crew1@x.test', ['email' => 'crew2@x.test', 'name' => 'Lee'], 'junk']];
$pp = acc_job_people($pj);
ok(array_column($pp, 'email') === ['pat@x.test', 'sam@x.test', 'ivy@x.test', 'gone@x.test', 'city@x.test', 'crew1@x.test', 'crew2@x.test'], 'everyone, in order: client, cards, permitting address, crew list; lower case; junk left out');
ok(array_column($pp, 'kind') === ['client', 'team', 'inspector', 'none', 'inspector', 'crew', 'crew'], 'the page each opens: a card whose role was deleted opens nothing');
ok($pp[2]['name'] === 'Inspector' && $pp[2]['member'] === 'tm2' && $pp[4]['name'] === 'Inspector / permitting' && $pp[4]['member'] === '', 'names and card ids as the sign-in links had them');
ok(acc_person_on_job($pj, 'PAT@x.test', 'client') && !acc_person_on_job($pj, 'pat@x.test', 'team'), 'the client opens the client page, not the team page');
ok(acc_person_on_job($pj, 'sam@x.test', 'team') && acc_person_on_job($pj, 'sam@x.test', 'crew') && !acc_person_on_job($pj, 'sam@x.test', 'inspector'), 'a team card opens the team page and the page with no key');
ok(acc_person_on_job($pj, 'ivy@x.test', 'inspector') && !acc_person_on_job($pj, 'ivy@x.test', 'team') && !acc_person_on_job($pj, 'ivy@x.test', 'crew'), "an inspector's card opens the inspector page only");
ok(acc_person_on_job($pj, 'city@x.test', 'inspector'), 'the old permitting address opens the inspector page');
ok(!acc_person_on_job($pj, 'gone@x.test', 'team') && !acc_person_on_job($pj, 'gone@x.test', 'crew') && !acc_person_on_job($pj, 'gone@x.test', 'inspector'), 'a card whose role was deleted opens nothing');
ok(acc_person_on_job($pj, 'crew2@x.test', 'crew') && !acc_person_on_job($pj, 'crew2@x.test', 'team'), 'the crew list opens the page with no key, not the team page');
ok(!acc_person_on_job($pj, 'not-an-email', 'team') && !acc_person_on_job($pj, '', 'client') && !acc_person_on_job($pj, 'sam@x.test', 'office') && !acc_person_on_job(null, 'sam@x.test', 'team'), 'no email, a junk email, an unknown page or no job: nobody');
ok(acc_card_page(['email' => 'x']) === 'team' && acc_card_page(['role_id' => 'inspector']) === 'inspector' && acc_card_page(['role_id' => 'no-such-role-arc']) === 'none' && acc_card_page('junk') === 'none', 'a card with no role opens the team page, as before RL1');
ok(array_column(si_people($pj), 'kind') === ['client', 'team', 'inspector', 'inspector'] && array_keys(si_people($pj)[0]) === ['kind', 'role', 'name', 'email', 'member'], 'the sign-in links: the same list less the crew and the role-less card, the same fields');
ok(job_user_allowed($pj, 'team', ['role' => 'team', 'email' => 'sam@x.test']) && !job_user_allowed($pj, 'team', ['role' => 'team', 'email' => 'gone@x.test']) && job_user_allowed($pj, 'inspector', ['role' => 'inspector', 'email' => 'ivy@x.test']), 'the door says the same as the list');

echo "\n$pass passed, $fail failed\n", $fail ? "FAILED\n" : "PASSED\n";
exit($fail ? 1 : 0);
