<?php

declare(strict_types=1);

/**
 * iHymns — accepting and deciding inbox songs (#1766 step 3f)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: a song is saved whole or not at all, pressing twice makes one song, and
 * nothing is marked public domain. All words here are invented. Without
 * IHYMNS_TEST_DSN this prints SKIP: NOT RUN.
 */

$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$child = ($argv[1] ?? '') === 'child';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');

/* One of the two people pressing "accept" at the same moment. */
if ($child) {
    $o = [];
    foreach (explode(';', (string)getenv('IHYMNS_TEST_DSN')) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
    define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']); define('DB_PASS', $o['pass']); define('DB_NAME', $argv[2]);
    require_once $web . '/includes/import_inbox_decide.php';
    $db = getDbMysqli();
    echo json_encode(importItemAccept($db, (int)$argv[3], (int)($argv[5] ?? 1), (int)$argv[4]));
    exit(0);
}

require __DIR__ . '/fixtures/import_db.php';
require_once $web . '/includes/import_inbox_store.php';
require_once $web . '/includes/import_inbox_decide.php';

$db = importTestDb('accept');
$db->query("INSERT INTO tblUsers (Username, DisplayName, PasswordHash, Role) VALUES ('curator', 'Curator', 'x', 'admin')");
$uid = (int)$db->insert_id;
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('TST', 'Test', 0, 0)");
$book = (int)$db->insert_id;
$count = static fn(string $t, string $where = '1'): int => (int)$db->query("SELECT COUNT(*) FROM {$t} WHERE {$where}")->fetch_row()[0];
$ref = static fn(int $n): string => sprintf('00000000-0000-0000-0000-%012d', $n);

$source = static function (string $key, string $kind = 'images', array $more = []) use ($db, $uid): int {
    $id = (int)importSourceCreate($db, ['kind' => $kind, 'sourceKey' => $key] + $more, $uid)['body']['sourceId'];
    importCheckRecord($db, $id, 'checked', ['ticked' => true], $uid);
    return $id;
};
$src = $source('invented-book');
importSourceSetTarget($db, $src, $book);
$n = 0;
/* Store one song and give back its item id. Words differ by $word. */
$item = static function (int $src, string $title, int $number, string $word) use ($db, $uid, $ref, &$n): int {
    $run = (int)importRunStart($db, $src, ['route' => 'archive', 'clientRef' => $ref(++$n)], $uid)['body']['runId'];
    importItemsStore($db, $run, [['headingNumber' => (string)$number, 'rawTitle' => $title, 'pageGuess' => $n, 'pageEnd' => $n,
        'bodyLines' => ["{$number}. {$title}", "1. the invented {$word} is rising", 'above the sleepy lane', 'and over every window', "it dances {$word} home"]]]);
    return (int)$db->query("SELECT Id FROM tblImportItems WHERE RunId = {$run}")->fetch_row()[0];
};
$row = static fn(int $id): array => $db->query("SELECT * FROM tblImportItems WHERE Id = {$id}")->fetch_assoc();
$whole = static fn(): array => [$count('tblSongs'), $count('tblSongComponents'), $count('tblLyricLines'), $count('tblSongRevisions'),
    $count('tblImportItems', "State = 'accepted'"), $count('tblImportItemEvents', "Action = 'accepted'")];

echo "all or nothing\n";
$a = $item($src, 'The Paper Kite', 1, 'kite');
$before = $whole();
foreach (['tblSongRevisions' => 'INSERT', 'tblImportItems' => 'UPDATE', 'tblImportItemEvents' => 'INSERT', 'tblLyricLines' => 'INSERT'] as $table => $when) {
    $db->query("CREATE TRIGGER stop_it BEFORE {$when} ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stop'");
    $threw = false;
    try { $r = importItemAccept($db, $a, 1, $uid); } catch (\Throwable $e) { $threw = true; }
    $db->query('DROP TRIGGER stop_it');
    chk("a failure saving {$table} leaves nothing", $threw && $whole() === $before && $row($a)['State'] === 'waiting', json_encode([$threw, $whole()]));
}

echo "\naccept\n";
chk('a stale version is refused', (importItemAccept($db, $a, 9, $uid)['body']['reason'] ?? '') === 'changed_elsewhere' && $whole() === $before);
$r = importItemAccept($db, $a, 1, $uid);
$songId = (string)($r['body']['songId'] ?? '');
$got = $row($a);
chk('song, history copy and item are saved', $songId === 'TST-0001' && $got['State'] === 'accepted' && $got['SongId'] === $songId
    && (int)$got['DecidedBy'] === $uid && $got['DecidedAt'] !== null && (int)$got['Version'] === 2
    && $count('tblSongRevisions', "SongId = 'TST-0001'") === 1 && $count('tblImportItemEvents', "Action = 'accepted' AND SongIdText = 'TST-0001'") === 1, json_encode($r));
chk('no language is und and nothing is public domain', $count('tblSongs', "SongId = 'TST-0001' AND Language = 'und' AND LyricsPublicDomain = 0
    AND MusicPublicDomain = 0 AND LyricsPdConfirmedAt IS NULL AND MusicPdConfirmedAt IS NULL AND Verified = 0") === 1);
chk('the song count is up to date', (int)$db->query("SELECT SongCount FROM tblSongbooks WHERE Id = {$book}")->fetch_row()[0] === 1);
$log = $db->query("SELECT Details FROM tblActivityLog WHERE Action = 'import.item.accept'")->fetch_all(MYSQLI_ASSOC);
chk('one log line, with no words in it', count($log) === 1 && !str_contains((string)$log[0]['Details'], 'kite'), json_encode($log));
$again = importItemAccept($db, $a, 1, $uid);
chk('pressing twice makes one song', $again['body']['songId'] === $songId && $again['body']['alreadyAccepted'] === true && $count('tblSongs') === 1);
chk('an accepted item cannot be turned down or reopened', (importItemReject($db, $a, 2, 'no', $uid)['body']['reason'] ?? '') === 'already_decided'
    && (importItemReopen($db, $a, 2, $uid)['body']['reason'] ?? '') === 'already_decided');

echo "\nrefusals\n";
$b = $item($src, 'The PAPER Kite!', 5, 'boat');
$r = importItemAccept($db, $b, 1, $uid);
chk('the same title stops and names the song', ($r['body']['reason'] ?? '') === 'same_title' && $r['body']['existingSongId'] === $songId && $count('tblSongs') === 1, json_encode($r));
$db->query("UPDATE tblSongs SET IsDeleted = 1 WHERE SongId = 'TST-0001'");
chk('…also when that song is hidden as deleted', (importItemAccept($db, $b, 1, $uid)['body']['reason'] ?? '') === 'same_title');
$r = importItemAccept($db, $b, 1, $uid, true);
chk('…and goes in when the person says it is a different song', ($r['body']['songId'] ?? '') === 'TST-0005', json_encode($r));
$c = $item($src, 'The Kettle Song', 1, 'kettle');
$r = importItemAccept($db, $c, 1, $uid);
chk('a number held by a deleted song is taken', ($r['body']['reason'] ?? '') === 'number_taken' && $r['body']['existingSongId'] === 'TST-0001'
    && $count('tblSongs') === 2 && $row($c)['State'] === 'waiting', json_encode($r));
chk('no title, no words', (importItemEdit($db, $c, 1, ['title' => '', 'components' => [['type' => 'verse', 'lines' => ['a']]]], $uid)['status']) === 200
    && (importItemAccept($db, $c, 2, $uid)['body']['reason'] ?? '') === 'no_title'
    && importItemEdit($db, $c, 2, ['title' => 'T', 'components' => [['type' => 'verse', 'lines' => ['  ']]]], $uid)['status'] === 200
    && (importItemAccept($db, $c, 3, $uid)['body']['reason'] ?? '') === 'no_words');
$other = $source('invented-unfiled');
$u = $item($other, 'Loose Leaf', 1, 'leaf');
chk('without a songbook nothing is accepted', (importItemAccept($db, $u, 1, $uid)['body']['reason'] ?? '') === 'no_songbook');

echo "\nediting\n";
$edit = ['title' => 'The Lantern Hymn', 'number' => '12', 'LyricsPublicDomain' => 1, 'MusicPublicDomain' => 1, 'Verified' => 1,
    'LyricsPdConfirmedAt' => '2026-01-01', 'language' => 'und',
    'components' => [['id' => 999, 'type' => 'verse', 'number' => 1, 'lines' => ['the invented lantern', 'glows upon the stair'], 'LyricsPublicDomain' => 1]],
    'credits' => ['writers' => [['name' => 'Invented Writer', 'confirmed' => true], ['name' => 'Misread Name']]]];
$machine = $row($c)['MachineText'];
$r = importItemEdit($db, $c, 3, $edit, $uid);
$got = $row($c);
chk('the draft is saved, the machine words untouched', $r['status'] === 200 && $got['MachineText'] === $machine && (int)$got['SongNumber'] === 12
    && $got['TitleKey'] === ihymns_normalize_title('The Lantern Hymn') && !str_contains($got['DraftJson'], 'PublicDomain') && !str_contains($got['DraftJson'], 'Verified'), json_encode([$r, $got['DraftJson']]));
chk('the earlier draft is kept in the event', str_contains((string)$db->query("SELECT BeforeJson FROM tblImportItemEvents WHERE ItemId = {$c} AND Action = 'edited' ORDER BY Id DESC LIMIT 1")->fetch_row()[0], '"title"'));
foreach ([['title' => ['x']], ['language' => 'not a language!'], ['components' => [['type' => 'verse', 'lines' => [['x']]]]], ['number' => -1], ['altTitles' => [str_repeat('a', 256)]]] as $i => $bad) {
    $r = importItemEdit($db, $c, 4, $bad + $edit, $uid);
    chk("a broken edit {$i} is refused", $r['status'] === 422 && (int)$row($c)['Version'] === 4, json_encode($r));
}
$db->query("INSERT INTO tblMusicians (Name, DeathDate) VALUES ('Invented Writer', '1850-01-01') ON DUPLICATE KEY UPDATE DeathDate = VALUES(DeathDate)");
/* Too long is refused, never cut. */
foreach (['title_too_long' => ['title' => str_repeat('é', 501)], 'name_too_long' => ['credits' => ['writers' => [['name' => str_repeat('é', 256), 'confirmed' => true]]]],
    'language_invalid' => ['components' => [['type' => 'verse', 'lines' => ['a b'], 'language' => 'not a language!']]]] as $why => $long) {
    $r = importItemEdit($db, $c, 4, $long + $edit, $uid);
    chk("an edit is refused: {$why}", $r['status'] === 422 && $r['body']['reason'] === $why && (int)$row($c)['Version'] === 4, json_encode($r));
}
foreach (['a long tune name' => ['tune' => ['name' => str_repeat('a', 121), 'confirmed' => true]]] as $label => $long) {
    chk("{$label} is refused", (importItemEdit($db, $c, 4, $long + $edit, $uid)['body']['reason'] ?? '') === 'name_too_long');
}
foreach (['languages' => [['x']], 'language' => ['x']] as $key => $bad) {
    $r = importItemEdit($db, $c, 4, ['components' => [['type' => 'verse', 'lines' => ['a b'], $key => $bad]]] + $edit, $uid);
    chk("a section {$key} that is not text is refused", ($r['body']['reason'] ?? '') === 'language_invalid', json_encode($r));
}
$r = importItemEdit($db, $c, 4, ['components' => [['type' => 'verse', 'lines' => ['a b'], 'languages' => ['not a language!']]]] + $edit, $uid);
chk('a line language that cannot be read is refused', ($r['body']['reason'] ?? '') === 'language_invalid', json_encode($r));
$db->query("UPDATE tblImportItems SET DraftJson = JSON_SET(DraftJson, '$.components[0].language', 'not a language!') WHERE Id = {$c}");
chk('a bad language already stored is refused on accept', (importItemAccept($db, $c, 4, $uid)['body']['reason'] ?? '') === 'language_invalid' && $row($c)['State'] === 'waiting');
$db->query("UPDATE tblImportItems SET DraftJson = JSON_REMOVE(DraftJson, '$.components[0].language') WHERE Id = {$c}");
/* Public-domain keys planted straight in the stored draft must still not reach the song. */
$db->query("UPDATE tblImportItems SET DraftJson = JSON_SET(DraftJson, '$.LyricsPublicDomain', 1, '$.MusicPublicDomain', 1, '$.LyricsPdConfirmedAt', '2026-01-01') WHERE Id = {$c}");
$db->query("UPDATE tblImportItems SET CheckResult = 'not_checked' WHERE Id = {$c}");
$r = importItemAccept($db, $c, 4, $uid);
chk('the year hint is worked out after accepting', $count('tblSongs', "SongId = 'TST-0012' AND LyricsPdFromYear IS NOT NULL") === 1);
chk('the edited song goes in, never public domain', ($r['body']['songId'] ?? '') === 'TST-0012' && $count('tblSongs', "SongId = 'TST-0012' AND LyricsPublicDomain = 0
    AND MusicPublicDomain = 0 AND LyricsPdConfirmedAt IS NULL") === 1, json_encode($r));
chk('only the confirmed name is saved', array_column($db->query("SELECT Name FROM tblSongWriters WHERE SongId = 'TST-0012'")->fetch_all(MYSQLI_ASSOC), 'Name') === ['Invented Writer']);
chk('an unchecked item is checked on the way', $row($c)['CheckResult'] !== 'not_checked');

echo "\nother decisions\n";
$d = $item($src, 'The Barrow', 20, 'barrow');
$songs = $count('tblSongs');
chk('set aside', importItemSetAside($db, $d, 1, $uid)['body']['state'] === 'set_aside');
chk('turning down needs a reason', (importItemReject($db, $d, 2, '  ', $uid)['body']['reason'] ?? '') === 'note_required');
chk('turned down, with the reason kept', importItemReject($db, $d, 2, 'unreadable', $uid)['status'] === 200 && $row($d)['DecisionNote'] === 'unreadable');
chk('a turned-down item cannot be accepted', (importItemAccept($db, $d, 3, $uid)['body']['reason'] ?? '') === 'already_decided');
$r = importItemReopen($db, $d, 3, $uid);
chk('reopened, with the decision cleared', $r['body']['state'] === 'waiting' && $row($d)['DecidedBy'] === null && $row($d)['DecidedAt'] === null && $row($d)['DecisionNote'] === null);
chk('"already there" needs a song in this book', (importItemAlreadyThere($db, $d, 4, 'NOPE-1', $uid)['body']['reason'] ?? '') === 'no_song'
    && (importItemAlreadyThere($db, $d, 4, 'TST-0001', $uid)['body']['reason'] ?? '') === 'no_song');
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('OTH', 'Other', 0, 1)");
$db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('OTH-0001', 1, 'Elsewhere', 'OTH', 'und')");
chk('…not a song in another book', (importItemAlreadyThere($db, $d, 4, 'OTH-0001', $uid)['body']['reason'] ?? '') === 'no_song');
$db->query("UPDATE tblImportItems SET MatchSongId = 'TST-0001' WHERE Id = {$d}");
$songs = $count('tblSongs');
$lines = $count('tblLyricLines');
$revisions = $count('tblSongRevisions');
chk('"already there" changes no song', importItemAlreadyThere($db, $d, 4, 'TST-0005', $uid)['status'] === 200 && $row($d)['SongId'] === 'TST-0005'
    && $row($d)['MatchSongId'] === 'TST-0001' && $count('tblSongs') === $songs && $count('tblLyricLines') === $lines && $count('tblSongRevisions') === $revisions);
chk('…and can be taken back, leaving the machine\'s own match', importItemReopen($db, $d, 5, $uid)['status'] === 200
    && $row($d)['SongId'] === null && $row($d)['MatchSongId'] === 'TST-0001');
/* A sent correction has an entry in the review list. Sending one is tested in test-lyrics-review-queue-db.php. */
$db->query("INSERT INTO tblLyrics (SongId, Source, Status) VALUES ('TST-0005', 'scan-import:{$d}', 'pending_review')");
$lyricsId = (int)$db->insert_id;
$db->query("INSERT INTO tblLyricsReviewQueue (LyricsId, SongId, Source) VALUES ({$lyricsId}, 'TST-0005', 'scan-import:{$d}')");
$db->query("UPDATE tblImportItems SET State = 'correction_sent', LyricsId = {$lyricsId} WHERE Id = {$d}");
chk('a sent correction is answered in the review list', (importItemReopen($db, $d, 6, $uid)['body']['reason'] ?? '') === 'answer_in_queue');
$db->query("UPDATE tblImportItems SET State = 'waiting', LyricsId = NULL WHERE Id = {$d}");
$db->query("DELETE FROM tblLyrics WHERE Id = {$lyricsId}");
chk('every change has one event row and one log line', $count('tblImportItemEvents', "ItemId = {$d}") === 5 && $count('tblActivityLog', "Action LIKE 'import.item.%' AND EntityId = '{$d}'") === 5);

echo "\ntwo people at once\n";
$e = $item($src, 'The Wooden Cart', 30, 'cart');
$songs = $count('tblSongs');
$db->begin_transaction();
$db->query("SELECT Id FROM tblImportSources WHERE Id = {$src} FOR UPDATE");
$procs = [];
for ($i = 0; $i < 2; $i++) {
    $p = proc_open([PHP_BINARY, __FILE__, 'child', DB_NAME, (string)$e, (string)$uid], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $procs[] = [$p, $pipes];
}
sleep(3); /* both are now waiting for the row */
$db->commit();
$answers = [];
foreach ($procs as [$p, $pipes]) {
    $answers[] = json_decode((string)stream_get_contents($pipes[1]), true) ?? ['error' => stream_get_contents($pipes[2])];
    proc_close($p);
}
$ids = array_column(array_column($answers, 'body'), 'songId');
chk('both get the same song, and there is one', count($ids) === 2 && $ids[0] === $ids[1] && $count('tblSongs') === $songs + 1, json_encode($answers));

echo "\na missing table\n";
$h = $item($src, 'The Tin Whistle', 45, 'whistle');
importItemEdit($db, $h, 1, ['title' => 'The Tin Whistle', 'number' => 45, 'altTitles' => ['Another Invented Name'],
    'components' => [['type' => 'verse', 'number' => 1, 'lines' => ['the tin whistle', 'plays along']]]], $uid);
$db->query('RENAME TABLE tblSongAlternativeTitles TO tblSongAlternativeTitles_away');
$songs = $count('tblSongs');
/* A fresh process: whether the table exists is remembered for the life of one. */
$p = proc_open([PHP_BINARY, __FILE__, 'child', DB_NAME, (string)$h, (string)$uid, '2'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$answer = json_decode((string)stream_get_contents($pipes[1]), true);
proc_close($p);
$db->query('RENAME TABLE tblSongAlternativeTitles_away TO tblSongAlternativeTitles');
chk('other titles without their table ask for a database update', ($answer['status'] ?? 0) === 409 && $answer['body']['reason'] === 'not_migrated'
    && $count('tblSongs') === $songs && $row($h)['State'] === 'waiting', json_encode($answer));

echo "\nthe book check\n";
$f = $item($src, 'The Silver Reed', 40, 'reed');
/* One "already there" item, whose song was not taken from this book. */
$db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('TST-ALREADY', 900, 'Was here', 'TST', 'und')");
importItemAlreadyThere($db, $item($src, 'Was Here', 901, 'owl'), 1, 'TST-ALREADY', $uid);
$withdrawn = importCheckRecord($db, $src, 'withdrawn', ['reason' => 'wrong book'], $uid);
chk('the songs reported as taken do not include "already there" ones', !in_array('TST-ALREADY', $withdrawn['body']['songsAlreadyTaken'], true)
    && $withdrawn['body']['songsAlreadyTaken'] === array_column($db->query("SELECT DISTINCT SongId FROM tblImportItems WHERE SourceId = {$src} AND State = 'accepted' ORDER BY SongId")->fetch_all(MYSQLI_ASSOC), 'SongId'));
chk('after the check is taken back nothing is accepted', (importItemAccept($db, $f, 1, $uid)['body']['reason'] ?? '') === 'not_checked' && $row($f)['State'] === 'waiting');
chk('…or edited', (importItemEdit($db, $f, 1, $edit, $uid)['body']['reason'] ?? '') === 'not_checked' && $row($f)['DraftJson'] === null);
chk('…but it can still be turned down', importItemReject($db, $f, 1, 'wrong book', $uid)['status'] === 200);

echo "\nan Internet Archive book is asked about again\n";
$open = json_decode((string)file_get_contents(__DIR__ . '/fixtures/ia-fixture-metadata.json'), true);
$memory = &appSettingMemory();
$memory['ia_base_url'] = 'http://127.0.0.1:1';
$memory['ia_allow_loopback'] = '1';
$memory['ia_slow_down_until'] = '0';
$says = $open;
$GLOBALS['ia_test_transport'] = static function (string $url) use (&$says): array {
    return ['status' => $says === null ? 500 : 200, 'bytes' => (string)json_encode($says), 'retryAfter' => null];
};
$ia = $source('ia-fixture-hymnal', 'ia', ['metadata' => $open]);
importSourceSetTarget($db, $ia, $book);
$g = $item($ia, 'The Copper Bell', 50, 'bell');
$says['metadata']['access-restricted-item'] = 'true';
chk('a book now borrow-only is refused', (importItemAccept($db, $g, 1, $uid)['body']['reason'] ?? '') === 'source_closed' && $row($g)['State'] === 'waiting');
$says = null;
chk('so is one that cannot be asked about', (importItemAccept($db, $g, 1, $uid)['body']['reason'] ?? '') === 'source_closed');
$says = $open;
chk('an open one goes in', importItemAccept($db, $g, 1, $uid)['status'] === 200 && $row($g)['State'] === 'accepted');

importTestDone();
