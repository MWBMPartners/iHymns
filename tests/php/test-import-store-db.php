<?php

declare(strict_types=1);

/**
 * iHymns — storing runs, pages and songs in the import inbox (#1766 step 3d)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: nothing before the check; twice does no harm; a second reading never
 * throws away a person's work. All words here are invented. Without
 * IHYMNS_TEST_DSN this prints SKIP: NOT RUN.
 */

require __DIR__ . '/fixtures/import_db.php';
$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');
require_once $web . '/includes/import_inbox_store.php';

$db = importTestDb('store');
$db->query("INSERT INTO tblUsers (Username, DisplayName, PasswordHash, Role) VALUES ('curator', 'Curator', 'x', 'admin')");
$uid = (int)$db->insert_id;
$count = static fn(string $t, string $where = '1'): int => (int)$db->query("SELECT COUNT(*) FROM {$t} WHERE {$where}")->fetch_row()[0];
$src = (int)importSourceCreate($db, ['kind' => 'ia', 'sourceKey' => 'invented-book', 'metadata' => ['metadata' => ['collection' => ['americana']]]], $uid)['body']['sourceId'];
$ref = static fn(int $n): string => sprintf('00000000-0000-0000-0000-%012d', $n);
$start = static fn(int $n, array $more = []): array => importRunStart($db, $src, $more + ['route' => 'archive', 'clientRef' => $ref($n)], $uid);
$piece = static fn(string $title, int $number, int $page, string $word = 'kite'): array => [
    'headingNumber' => (string)$number, 'rawTitle' => $title, 'pageGuess' => $page, 'pageEnd' => $page,
    'bodyLines' => ["{$number}. {$title}", "1. the invented {$word} is rising", 'above the sleepy lane', 'and over every window', 'it dances home again'],
];

echo "before the check\n";
chk('no run can start', $start(1)['body']['reason'] === 'not_checked' && $count('tblImportRuns') === 0);
$db->query("INSERT INTO tblImportRuns (SourceId, Route, ClientRef) VALUES ({$src}, 'archive', 'planted')");
$planted = (int)$db->insert_id;
chk('no page is stored', importPageStore($db, $planted, [['page' => 1, 'text' => 'x']])['body']['reason'] === 'not_checked' && $count('tblImportPages') === 0);
chk('no song is stored', importItemsStore($db, $planted, [$piece('A', 1, 1)])['body']['reason'] === 'not_checked' && $count('tblImportItems') === 0);
chk('no claim either', importRunClaim($db, $planted)['body']['reason'] === 'not_checked');
importCheckRecord($db, $src, 'checked', ['ticked' => true], $uid);

echo "\nruns and claims\n";
$a = $start(1);
$run = (int)($a['body']['runId'] ?? 0);
chk('the same request gives the same run', $a['body']['created'] && $start(1)['body'] === ['runId' => $run, 'created' => false]);
chk('bad details are refused', importRunStart($db, $src, ['route' => 'fax', 'clientRef' => $ref(9)], $uid)['body']['reason'] === 'bad_run');
$key = importRunClaim($db, $run)['body']['claimKey'] ?? '';
$row = $db->query("SELECT ClaimKeyHash, ClaimedUntil > UTC_TIMESTAMP() + INTERVAL 14 MINUTE AS Later FROM tblImportRuns WHERE Id = {$run}")->fetch_assoc();
chk('only the fingerprint of the key is kept, for 15 minutes', strlen($key) === 64 && $row['ClaimKeyHash'] === hash('sha256', $key) && (int)$row['Later'] === 1);
chk('a second claim is refused while it lasts', importRunClaim($db, $run)['body']['reason'] === 'claimed');
$page = ['page' => 1, 'text' => 'invented words', 'words' => [['w' => 'invented']], 'confidence' => 0.9];
chk('without the key nothing is taken', importPageStore($db, $run, [$page])['body']['reason'] === 'claim_lost' && $count('tblImportPages') === 0);
$db->query("UPDATE tblImportRuns SET ClaimedUntil = UTC_TIMESTAMP() + INTERVAL 1 MINUTE WHERE Id = {$run}");
chk('a page is stored', importPageStore($db, $run, [$page], $key)['body'] === ['stored' => 1, 'alreadyHad' => 0]);
chk('…and the time is extended', $count('tblImportRuns', "Id = {$run} AND ClaimedUntil > UTC_TIMESTAMP() + INTERVAL 14 MINUTE AND PagesDone = 1") === 1);
chk('the same page again is "already have it"', importPageStore($db, $run, [$page], $key)['body'] === ['stored' => 0, 'alreadyHad' => 1]);
$differs = importPageStore($db, $run, [['page' => 2, 'text' => 'new page'], ['page' => 1, 'text' => 'other words'] ], $key);
chk('different words are refused and nothing changes', $differs['body']['reason'] === 'page_differs' && $count('tblImportPageTexts') === 1 && $count('tblImportPages') === 1);
chk('different word positions count as different', importPageStore($db, $run, [['words' => [['w' => 'x']]] + $page], $key)['body']['reason'] === 'page_differs');
chk('more than 20 pages is refused', importPageStore($db, $run, array_fill(0, 21, $page), $key)['body']['reason'] === 'bad_pages');
$db->query("UPDATE tblImportRuns SET ClaimedUntil = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE Id = {$run}");
$second = importRunClaim($db, $run)['body']['claimKey'] ?? '';
chk('an expired claim can be taken over', strlen($second) === 64 && $second !== $key);
chk('…and the old key is then refused', importPageStore($db, $run, [['page' => 2, 'text' => 'y']], $key)['body']['reason'] === 'claim_lost'
    && importItemsStore($db, $run, [$piece('A', 1, 1)], ['claimKey' => $key])['body']['reason'] === 'claim_lost' && $count('tblImportItems') === 0);

echo "\nsongs\n";
$first = [$piece('The Paper Kite', 1, 1), $piece('The Paper Kite', 1, 1), $piece('The Kettle Song', 2, 2, 'kettle'), $piece('The Lantern Hymn', 3, 3, 'lantern')];
$r = importItemsStore($db, $run, $first, ['claimKey' => $second, 'dropped' => ['short' => 2, 'pages' => [4]]]);
chk('all are stored', ($r['body']['items'] ?? 0) === 4 && $count('tblImportItems') === 4, json_encode($r));
chk('two identical pieces are both kept and pointed out', $count('tblImportItems', "MachineTitle = 'The Paper Kite' AND CheckFlags LIKE '%looks_repeated%'") === 2);
chk('the machine words are kept whole', $db->query("SELECT MachineText FROM tblImportItems WHERE SongNumber = 2")->fetch_row()[0] === implode("\n", $first[2]['bodyLines']));
chk('the run is finished and counts what was left out', $count('tblImportRuns', "Id = {$run} AND Status = 'finished' AND ClaimKeyHash IS NULL AND JSON_VALUE(MetaJson, '$.dropped.short') = 2") === 1);
chk('with no songbook chosen nothing is guessed', $count('tblImportItems', "ProposedAction <> 'unsure' OR MatchSongId IS NOT NULL") === 0);
chk('sending the run again adds nothing', importItemsStore($db, $run, $first)['body']['alreadyStored'] === true && $count('tblImportItems') === 4);
chk('a finished run still says "already have it"', importPageStore($db, $run, [$page])['body'] === ['stored' => 0, 'alreadyHad' => 1]);
chk('…but takes no new page', importPageStore($db, $run, [['page' => 9, 'text' => 'late']])['body']['reason'] === 'run_closed');

echo "\na second reading\n";
$id = static fn(int $n): int => (int)$db->query("SELECT Id FROM tblImportItems WHERE RunId = {$run} AND PieceKey = '{$n}'")->fetch_row()[0];
$db->query('UPDATE tblImportItems SET DraftJson = \'{"title":"edited"}\' WHERE Id = ' . $id(1));
$db->query("UPDATE tblImportItems SET State = 'rejected', Version = 2 WHERE Id = " . $id(3));
$before = $db->query('SELECT Id, State, Version FROM tblImportItems ORDER BY Id')->fetch_all(MYSQLI_ASSOC);
$states = static fn(): array => $db->query('SELECT Id, State, Version FROM tblImportItems ORDER BY Id')->fetch_all(MYSQLI_ASSOC);

$empty = (int)$start(2)['body']['runId'];
chk('a reading that finds nothing changes nothing', importItemsStore($db, $empty, [])['status'] === 200 && $states() === $before);
$broken = (int)$start(3)['body']['runId'];
chk('a reading that cannot be read changes nothing', importItemsStore($db, $broken, [$piece('B', 1, 1), ['rawTitle' => 'no lines']])['body']['reason'] === 'bad_pieces' && $states() === $before);
$db->query("ALTER TABLE tblImportItemEvents ADD CONSTRAINT stop CHECK (Action <> 'replaced')");
$threw = false;
try { importItemsStore($db, $broken, [$piece('The Paper Kite', 1, 1)]); } catch (\Throwable $e) { $threw = true; }
chk('a failure half way undoes the whole reading', $threw && $states() === $before && $count('tblImportRuns', "Id = {$broken} AND Status = 'queued'") === 1);
$db->query('ALTER TABLE tblImportItemEvents DROP CONSTRAINT stop');

$again = (int)$start(4, ['pageFrom' => 1, 'pageTo' => 2])['body']['runId'];
$r = importItemsStore($db, $again, [$piece('The Paper Kite', 1, 1), $piece('The Kettle Song', 2, 2, 'kettle')]);
$state = static fn(int $i): string => (string)$db->query("SELECT State FROM tblImportItems WHERE Id = {$i}")->fetch_row()[0];
chk('the untouched item on a page read again is replaced', ($r['body']['replaced'] ?? -1) === 1 && $state($id(2)) === 'replaced', json_encode($r));
chk('the edited item is kept', $state($id(1)) === 'waiting');
chk('the decided item is kept', $state($id(3)) === 'rejected');
chk('an item outside the pages read is kept', $state($id(4)) === 'waiting');
chk('the replacement is recorded', $count('tblImportItemEvents', "Action = 'replaced' AND ItemId = " . $id(2)) === 1);
chk('a new copy of edited work is pointed out', $count('tblImportItems', "RunId = {$again} AND CheckFlags LIKE '%looks_repeated%'") === 2);

echo "\nsuggestions against the songbook\n";
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('TST', 'Test', 0, 0)");
$book = (int)$db->insert_id;
$db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('TST-1', 1, 'The Paper Kite', 'TST', 'und')");
importSourceSetTarget($db, $src, $book);
$third = (int)$start(5)['body']['runId'];
importItemsStore($db, $third, [$piece('The Paper Kite', 1, 7), $piece('Quite Another Thing Altogether', 9, 8, 'barrow')]);
$got = $db->query("SELECT ProposedAction, MatchSongId FROM tblImportItems WHERE RunId = {$third} ORDER BY SortOrder")->fetch_all(MYSQLI_ASSOC);
chk('a known title is suggested as a correction, a new one as new', $got === [['ProposedAction' => 'correction', 'MatchSongId' => 'TST-1'], ['ProposedAction' => 'new_song', 'MatchSongId' => null]], json_encode($got));
chk('the existing song is untouched', $count('tblSongs') === 1 && $count('tblLyricLines') === 0);

require_once $web . '/includes/lyric_lines_sync.php';
lyricLinesWriteComponents($db, 'TST-1', [['type' => 'verse', 'number' => 1, 'lines' =>
    ['the invented kite is rising', 'above the sleepy lane', 'and over every window', 'it dances home again']]]);
$fourth = (int)$start(7)['body']['runId'];
importItemsStore($db, $fourth, [$piece('The Paper Kite', 1, 9)]);
chk('the same words as we have are suggested as already there', $count('tblImportItems', "RunId = {$fourth} AND ProposedAction = 'already_there' AND MatchSongId = 'TST-1'") === 1);

importCheckRecord($db, $src, 'withdrawn', ['reason' => 'wrong book'], $uid);
chk('after the check is taken back nothing more is stored', $start(6)['body']['reason'] === 'not_checked');

echo "\nwhat a second reading did not find, page details, and broken answers\n";
$s2 = (int)importSourceCreate($db, ['kind' => 'images', 'sourceKey' => 'invented-scan'], $uid)['body']['sourceId'];
importCheckRecord($db, $s2, 'checked', ['ticked' => true], $uid);
$go = static fn(int $n): int => (int)importRunStart($db, $s2, ['route' => 'archive', 'clientRef' => $ref($n)], $uid)['body']['runId'];
$one = $go(20);
importPageStore($db, $one, [['page' => 1, 'text' => 'x']]);
$pg = static fn(): array => $db->query("SELECT PrintedLabel, RemoteRef FROM tblImportPages WHERE SourceId = {$s2} AND PageNumber = 1")->fetch_assoc();
importPageStore($db, $one, [['page' => 1, 'text' => 'x', 'printedLabel' => 'xii', 'remoteRef' => 'leaf/1.jpg']]);
chk('an empty page label and picture reference are filled later', $pg() === ['PrintedLabel' => 'xii', 'RemoteRef' => 'leaf/1.jpg'], json_encode($pg()));
importPageStore($db, $one, [['page' => 1, 'text' => 'x', 'printedLabel' => 'other', 'remoteRef' => 'leaf/2.jpg']]);
chk('…and a filled one is never changed', $pg() === ['PrintedLabel' => 'xii', 'RemoteRef' => 'leaf/1.jpg']);
foreach (['https://example.invalid/a.jpg', '//example.invalid/a', '/etc/passwd', 'a/../../b', 'a\\b', "a\nb", "a\xff", str_repeat('a', 501), ['x']] as $i => $bad) {
    chk("picture reference {$i} is refused", importPageStore($db, $one, [['page' => 2, 'text' => 'y', 'remoteRef' => $bad]])['body']['reason'] === 'bad_pages');
}
chk('a broken page label is refused', importPageStore($db, $one, [['page' => 2, 'text' => 'y', 'printedLabel' => "\xff"]])['body']['reason'] === 'bad_pages');

importItemsStore($db, $one, [$piece('Alpha Kite', 1, 1), $piece('Beta Barrow', 2, 1, 'barrow'), $piece('Gamma Gate', 3, 1, 'gate'), $piece('Delta Door', 4, 1, 'door')]);
$of = static fn(string $t): array => $db->query("SELECT State, Version, CheckResult, CheckFlags FROM tblImportItems WHERE RunId = {$one} AND MachineTitle = '{$t}'")->fetch_assoc();
$renamed = static fn(array $p, string $title, int $number): array => ['rawTitle' => $title, 'headingNumber' => (string)$number] + $p;
/* Alpha by title, Gamma by number, Delta by its words; Beta is missed. */
$r = importItemsStore($db, $go(21), [$renamed($piece('Alpha Kite', 1, 1), 'Alpha Kite', 11), $renamed($piece('Gamma Gate', 3, 1, 'other'), 'Gxmma', 3),
    array_replace($renamed($piece('Delta Door', 4, 1, 'door'), 'Dxlta', 44), ['bodyLines' => ['44. Dxlta', ...array_slice($piece('Delta Door', 4, 1, 'door')['bodyLines'], 1)]])]);
chk('a match by title, number or words retires the old one', ($r['body']['replaced'] ?? -1) === 3
    && $of('Alpha Kite')['State'] === 'replaced' && $of('Gamma Gate')['State'] === 'replaced' && $of('Delta Door')['State'] === 'replaced', json_encode($r));
$beta = $of('Beta Barrow');
chk('one the new reading missed is kept and flagged', $beta['State'] === 'waiting' && (int)$beta['Version'] === 1 && $beta['CheckResult'] === 'look'
    && in_array('not_read_again', json_decode($beta['CheckFlags'], true), true), json_encode($beta));
importItemsStore($db, $go(22), [$piece('Beta Barrow', 2, 1, 'barrow')]);
chk('…and can still be retired when it is read again', $of('Beta Barrow')['State'] === 'replaced');

$three = $go(23);
foreach (['doubtful' => [["\xff"], 'word', [['x']]], 'headingNumber' => ["1\xff", ['1']], 'rawTitle' => [['x']], 'bodyLines' => [[['x']]]] as $key => $values) {
    foreach ($values as $i => $value) {
        $threw = '';
        try { $r = importItemsStore($db, $three, [[$key => $value] + $piece('G', 5, 9)]); } catch (\Throwable $e) { $threw = get_class($e); $r = []; }
        chk("broken {$key} {$i} is refused, not an error", ($r['body']['reason'] ?? '') === 'bad_pieces', $threw . json_encode($r));
    }
}

importTestDone();
