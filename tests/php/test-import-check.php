<?php

declare(strict_types=1);

/**
 * iHymns — the book check of the import inbox (#1766 step 3b)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: any book may be imported once a person ticks "I have checked" (D-186);
 * nothing else opens it, and taking the tick back closes it.
 *
 * The first part needs no database. Without IHYMNS_TEST_DSN the rest prints
 * SKIP loudly: NOT RUN.
 */

require __DIR__ . '/fixtures/import_db.php';
$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');
require_once $web . '/includes/import_inbox.php';

echo "what is known is written down, and nothing is refused\n";
$cases = [
    'an old year'          => [['date' => '1890'],                 'publication_year', 1890],
    'a year after 1930'    => [['date' => '2019'],                 'publication_year', 2019],
    'a year given apart'   => [['year' => 1931, 'date' => 'June'], 'publication_year', 1931],
    'a range'              => [['date' => '1890-1920'],            null, null],
    'circa'                => [['date' => 'circa 1890'],           null, null],
    'half a year'          => [['date' => '19--'],                 null, null],
    'nothing at all'       => [[],                                 null, null],
    'copyright wording'    => [['copyright' => 'All rights reserved', 'date' => '1999'], 'ia_copyright_field', 1999],
    'a licence address'    => [['licenseUrl' => 'https://example.org/mark'],             'ia_copyright_field', null],
];
foreach ($cases as $name => [$facts, $type, $year]) {
    $got = importEvidenceDescribe($facts);
    chk("{$name}: type and year", $got['type'] === $type && $got['year'] === $year, json_encode($got));
}
chk('the words themselves are kept', str_contains((string)importEvidenceDescribe(['date' => 'circa 1890'])['text'], 'circa 1890'));

$db = importTestDb('check');
$db->query("INSERT INTO tblUsers (Username, DisplayName, PasswordHash, Role) VALUES ('curator', 'Curator', 'x', 'admin')");
$uid = (int)$db->insert_id;
$rows = static fn(): array => $db->query('SELECT * FROM tblImportChecks ORDER BY Id')->fetch_all(MYSQLI_ASSOC);
$open = static function (int $id) use ($db): bool {
    $db->begin_transaction();
    $o = importSourceIsOpen($db, $id);
    $db->commit();
    return $o;
};

echo "\nsources\n";
$open_ = ['metadata' => ['collection' => ['americana']]];
chk('a borrow-only book is refused', importSourceCreate($db, ['kind' => 'ia', 'sourceKey' => 'lent', 'metadata' => ['metadata' => ['collection' => ['inlibrary']]]], $uid)['body']['reason'] === 'borrow_only');
chk('an Archive book with no details is refused', importSourceCreate($db, ['kind' => 'ia', 'sourceKey' => 'unknown'], $uid)['body']['reason'] === 'borrow_only'
    && (int)$db->query('SELECT COUNT(*) FROM tblImportSources')->fetch_row()[0] === 0);
$a = importSourceCreate($db, ['kind' => 'ia', 'sourceKey' => 'invented-book', 'title' => 'An invented book', 'publishedText' => '2019', 'metadata' => $open_], $uid);
$b = importSourceCreate($db, ['kind' => 'ia', 'sourceKey' => 'invented-book', 'title' => 'Another name', 'metadata' => $open_], $uid);
$src = (int)($a['body']['sourceId'] ?? 0);
chk('the same book gives the same source, not a second', $a['body']['created'] && !$b['body']['created'] && $b['body']['sourceId'] === $src);
chk('…and asking again changes nothing', $db->query('SELECT Title FROM tblImportSources')->fetch_row()[0] === 'An invented book');
chk('an unknown kind is refused', importSourceCreate($db, ['kind' => 'fax', 'sourceKey' => 'x'], $uid)['body']['reason'] === 'bad_source');

echo "\nthe check\n";
chk('a source with no record is closed', !$open($src));
chk('no tick is refused', importCheckRecord($db, $src, 'checked', [], $uid)['body']['reason'] === 'tick_required');
chk('a tick sent as words is not a tick', importCheckRecord($db, $src, 'checked', ['ticked' => '1'], $uid)['body']['reason'] === 'tick_required');
chk('there is no override to use', importCheckRecord($db, $src, 'override', ['ticked' => true, 'reason' => str_repeat('r', 40)], $uid)['body']['reason'] === 'bad_kind');
chk('nothing was recorded by the refusals', $rows() === [] && !$open($src));
chk('a missing source is refused', importCheckRecord($db, 999999, 'checked', ['ticked' => true], $uid)['status'] === 404);

$r = importCheckRecord($db, $src, 'checked', ['ticked' => true, 'facts' => ['copyright' => 'All rights reserved']], $uid);
chk('a new book in copyright is accepted with the tick', $r['status'] === 200 && $open($src), json_encode($r));
$first = $rows()[0];
chk('…with the year, the copyright words and the person recorded', (int)$first['PublishedYear'] === 2019 && (int)$first['PersonTicked'] === 1
    && (int)$first['MadeBy'] === $uid && str_contains($first['EvidenceText'], 'All rights reserved'), json_encode($first));

chk('taking it back needs a reason', importCheckRecord($db, $src, 'withdrawn', ['reason' => '  '], $uid)['body']['reason'] === 'reason_required' && $open($src));
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('TST', 'Test', 0, 0), ('OTH', 'Other', 0, 0)");
$db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('TST-1', 1, 'Invented', 'TST', 'und')");
$db->query("INSERT INTO tblImportRuns (SourceId, Route, ClientRef) VALUES ({$src}, 'archive', 'r1')");
$run = (int)$db->insert_id;
$db->query("INSERT INTO tblImportItems (SourceId, RunId, PieceKey, SortOrder, MachineText, State, SongId) VALUES ({$src}, {$run}, '1', 1000, 'x', 'accepted', 'TST-1')");
$w = importCheckRecord($db, $src, 'withdrawn', ['reason' => 'It turned out to be wrong'], $uid);
chk('withdrawn closes, and names the songs already taken', !$open($src) && $w['body']['songsAlreadyTaken'] === ['TST-1'], json_encode($w));
importCheckRecord($db, $src, 'checked', ['ticked' => true], $uid);
chk('the newest record decides', $open($src));
chk('earlier records are unchanged', count($rows()) === 3 && $rows()[0] === $first);

echo "\nthe target songbook\n";
$ids = array_column($db->query('SELECT Id, Abbreviation FROM tblSongbooks')->fetch_all(MYSQLI_ASSOC), 'Id', 'Abbreviation');
chk('the book in use cannot be swapped', importSourceSetTarget($db, $src, (int)$ids['OTH'])['body']['reason'] === 'book_in_use');
$second = (int)importSourceCreate($db, ['kind' => 'pdf', 'sourceKey' => str_repeat('a', 64)], $uid)['body']['sourceId'];
$db->query('UPDATE tblSongbooks SET IsDisabled = 1 WHERE Id = ' . (int)$ids['OTH']);
chk('a hidden book is held hidden', importSourceSetTarget($db, $second, (int)$ids['OTH'])['body']['holdsBookHidden'] === true);
chk('a shown book is not', importSourceSetTarget($db, $second, (int)$ids['TST'])['body']['holdsBookHidden'] === false);
chk('a missing songbook is refused', importSourceSetTarget($db, $second, 999999)['body']['reason'] === 'no_songbook');

echo "\nfailed reads and missing tables\n";
$db->query('RENAME TABLE tblImportChecks TO tblImportChecksAway');
chk('a failed read counts as closed', !$open($src));
chk('with a table missing, nothing is recorded', importCheckRecord($db, $src, 'checked', ['ticked' => true], $uid)['body']['reason'] === 'not_migrated');

importTestDone();
