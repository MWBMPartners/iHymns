<?php

declare(strict_types=1);

/**
 * iHymns — copying details to linked songs, and undoing it (#2441, plan step 10)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the chosen details are copied to the chosen songs exactly as the preview
 * said, or not at all, and undo puts back only what nobody has touched since.
 *
 * DETAILED: all on a real database (plan section 6, section 10 test 3). Without
 * IHYMNS_TEST_DSN it prints SKIP: NOT RUN.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-linked-details-apply.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}
$is = static function (string $label, mixed $want, mixed $got): void { chk($label, $got === $want, 'got ' . json_encode($got)); };

ini_set('error_log', '/dev/null');
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require $web . '/includes/linked_details.php';

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2441_apply');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
$db->set_charset('utf8mb4');
$db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
$db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->select_db(DB_NAME);
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($res = $db->store_result()) { $res->free(); } } while ($db->more_results() && $db->next_result());
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/song_editor_core.php';
require_once $web . '/includes/duplicate_song_admin.php';
require_once __DIR__ . '/lib/duplicate_merge_answers.php';
$GLOBALS['_mysqliConnection'] = $db;

$one = static fn(string $sql): mixed => $db->query($sql)->fetch_row()[0] ?? null;
$db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('AA', 'A', 1, 0), ('BB', 'B', 1, 0), ('CC', 'C', 1, 0), ('ZZ', 'Z', 1, 0)");
$db->query("INSERT IGNORE INTO tblIlyricsIdSequence (EntityType, Prefix, NextValue) VALUES ('work', 'ILW', 1), ('musician', 'ILM', 1), ('tune', 'ILT', 1), ('publisher', 'ILP', 1)");
$db->query("INSERT INTO tblUsers (Id, Username, PasswordHash, Role, IsActive) VALUES (7001, 'ed', 'x', 'editor', 1)");
$text = array_map(static fn($c) => implode(' ', $c), array_chunk(array_map(static fn($i) => 'word' . $i, range(1, 40)), 8));
foreach (['AA-1', 'BB-1', 'CC-1'] as $id) {
    [$book, $number] = explode('-', $id);
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$number}, 'Title {$id}', '{$book}', 'en')");
    lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => $text]]);
}
$db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES (1, 'AA-1', ''), (1, 'BB-1', ''), (1, 'CC-1', '')");

/* The copy to copy from. */
$db->query("INSERT INTO tblTunes (Id, Name, Slug) VALUES (50, 'Zz Tune', 'zz-tune')");
$db->query("INSERT INTO tblPublishers (Id, Name, Slug) VALUES (1, 'Pub One', 'pub-one'), (2, 'Pub Two', 'pub-two')");
$db->query("INSERT INTO tblSongTags (Id, Name, Slug) VALUES (9001, 'ZzOne', 'zzone'), (9002, 'ZzTwo', 'zztwo')");
$db->query("UPDATE tblSongs SET TuneName = 'Zz Tune', TuneId = 50, FirstPublishedYear = 1701, Iswc = 'T-123.456.789-0', Ccli = '4242',
    Copyright = 'Zz Trust', CopyrightYears = '1990', CopyrightHolder = 'Pub One', CopyrightHolderId = 1, OriginCity = 'Zzville' WHERE SongId = 'AA-1'");
$db->query("INSERT INTO tblSongCopyrightHolders (SongId, PublisherId, Role, SortOrder) VALUES ('AA-1', 1, 'holder', 0)");
$db->query("INSERT INTO tblSongWriters (SongId, Name) VALUES ('AA-1', 'Zed Last'), ('AA-1', 'Amy First')");
$db->query("INSERT INTO tblSongComposers (SongId, Name) VALUES ('AA-1', 'Cora Note')");
$db->query("INSERT INTO tblSongArrangers (SongId, Name) VALUES ('AA-1', 'Ann Arr')");
$db->query("INSERT INTO tblSongTagMap (SongId, TagId) VALUES ('AA-1', 9001)");
$db->query("INSERT INTO tblSongAlternativeTitles (SongId, Title, Language, SortOrder) VALUES ('AA-1', 'the autre zz', 'fr', 0)");
/* #2544: a lower-case title and one ticked "keep my capitals" must be copied exactly. */
$db->query("INSERT INTO tblSongAlternativeTitles (SongId, Title, Language, SortOrder, TitleAsTyped) VALUES ('AA-1', 'my OWN other zz', NULL, 1, 1)");
/* BB-1 is mostly blank, with a tune only typed. CC-1 has its own people and holder. */
$db->query("UPDATE tblSongs SET TuneName = 'zz tune' WHERE SongId = 'BB-1'");
$db->query("INSERT INTO tblSongWriters (SongId, Name) VALUES ('CC-1', 'Old Hand')");
$db->query("INSERT INTO tblSongArrangers (SongId, Name) VALUES ('CC-1', 'Own Arr')");
$db->query("UPDATE tblSongs SET Copyright = 'Zz Trust', CopyrightYears = '1980', CopyrightHolder = 'Pub One', CopyrightHolderId = 1 WHERE SongId = 'CC-1'");
$db->query("INSERT INTO tblSongCopyrightHolders (SongId, PublisherId, Role, SortOrder, Note) VALUES ('CC-1', 1, 'holder', 0, 'keep me')");
$db->query("UPDATE tblSongs SET UpdatedAt = '2000-01-01 00:00:00'");

$ids = ['AA-1', 'BB-1', 'CC-1'];
$shown = static fn(): array => array_map(static fn(array $s): string => $s['fingerprint'], linkedDetailsCompare($db, $ids, 'AA-1')['songs']);
/* #2553: the wording each title was typed in. */
$db->query("UPDATE tblSongAlternativeTitles SET TitleTyped = 'THE AUTRE ZZ' WHERE SongId = 'AA-1' AND Title = 'the autre zz'");
$db->query("UPDATE tblSongs SET TitleTyped = 'TITLE aa-1' WHERE SongId = 'AA-1'");
$values = static function (string $id) use ($db): array { return linkedDetailsLoad($db, [$id])['songs'][$id]['values']; };
/* Everything a refused or failed apply must leave as it was. */
$state = static function () use ($db): string {
    $out = [];
    foreach (['tblSongs', 'tblSongWriters', 'tblSongAdaptors', 'tblSongTranslators', 'tblSongComposers', 'tblSongArrangers', 'tblSongCopyrightHolders',
        'tblSongTagMap', 'tblSongAlternativeTitles', 'tblSongRevisions', 'tblSongDetailBatches', 'tblSongDetailBatchItems', 'tblTunes', 'tblPublishers', 'tblMusicians'] as $t) {
        $out[$t] = $db->query("SELECT * FROM `{$t}`")->fetch_all(MYSQLI_NUM);
    }
    return md5((string)json_encode($out));
};
/* The key a preview of these choices would give now; a refusal has none. */
$key = static fn(string $source, array $choices): string
    => (string)(linkedDetailsPreview($db, ['sourceId' => $source, 'choices' => $choices])['previewKey'] ?? 'none');
$apply = static fn(array $choices, ?array $fp = null): array
    => linkedDetailsApply($db, ['sourceId' => 'AA-1', 'choices' => $choices, 'fingerprints' => $fp ?? $shown(), 'previewKey' => $key('AA-1', $choices)], 7001);

$all = [
    'BB-1' => ['writers' => 'fill', 'composers' => 'fill', 'tune' => 'replace', 'arrangers' => 'fill', 'firstPublishedYear' => 'fill',
        'copyright' => 'fill', 'iswc' => 'fill', 'ccli' => 'fill', 'originCity' => 'fill', 'themes' => 'add', 'altTitles' => 'add'],
    'CC-1' => ['writers' => 'add', 'arrangers' => 'replace', 'copyright' => 'replace', 'firstPublishedYear' => 'fill'],
];

echo "refusals write nothing\n";
$before = $state();
$old = $shown();
$db->query("UPDATE tblSongs SET Ccli = '1' WHERE SongId = 'CC-1'");
$v = $apply($all, $old);
$is('a copy changed since the preview', [409, 'changed_since_preview', ['CC-1']], [$v['status'] ?? 0, $v['reason'] ?? '', $v['songs'] ?? []]);
$db->query("UPDATE tblSongs SET Ccli = '' WHERE SongId = 'CC-1'");
$db->query("UPDATE tblSongs SET UpdatedAt = '2000-01-01 00:00:00'");
$before = $state();
$fp = $shown(); unset($fp['AA-1']);
$is('nothing shown for the source', 'changed_since_preview', $apply($all, $fp)['reason'] ?? '');
foreach ([
    [['BB-1' => ['writers' => 'fill'], 'CC-1' => ['writers' => 'fill']], 'not_offered', 'fill on a detail that is not blank'],
    [['BB-1' => ['writers' => 'fill', 'title' => 'replace']], 'not_offered', 'a detail that is not on the list'],
    [['BB-1' => ['writers' => 'fill'], 'AA-1' => ['writers' => 'fill']], 'not_offered', 'the source chosen as a copy'],
    [['BB-1' => ['writers' => '']], 'nothing_chosen', 'no tick at all'],
] as [$choices, $reason, $label]) {
    $v = $apply($choices);
    $is("refused: {$label}", [422, $reason], [$v['status'] ?? 0, $v['reason'] ?? '']);
}
$is('a song of no group', 'not_linked', (static function () use ($db, $apply) {
    $db->query("DELETE FROM tblSongLinks WHERE SongId = 'CC-1'");
    $v = $apply(['CC-1' => ['writers' => 'add']], ['AA-1' => 'x', 'CC-1' => 'x']);
    $db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES (1, 'CC-1', '')");
    return $v['reason'] ?? '';
})());
chk('...and nothing was written by any of them', $state() === $before && !dbTransactionIsOpen($db));

echo "\na failure half way writes nothing\n";
foreach (['tblSongWriters' => "NEW.SongId = 'CC-1'", 'tblSongRevisions' => "NEW.SongId = 'CC-1' AND NEW.Action = 'linked'", 'tblSongDetailBatchItems' => "NEW.SongId = 'CC-1'"] as $table => $when) {
    $db->query("CREATE TRIGGER zz_fail BEFORE INSERT ON `{$table}` FOR EACH ROW BEGIN IF {$when} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'zz planted'; END IF; END");
    try { $apply($all); $threw = false; } catch (\mysqli_sql_exception $e) { $threw = str_contains($e->getMessage(), 'zz planted'); }
    $db->query('DROP TRIGGER zz_fail');
    chk("a failure on {$table} is passed on and nothing is kept", $threw && $state() === $before && !dbTransactionIsOpen($db));
}
/* The column holds 35 characters; widened here to plant a longer tag, which the writer refuses. */
$db->query('ALTER TABLE tblSongAlternativeTitles MODIFY Language VARCHAR(60) NULL');
$db->query("INSERT INTO tblSongAlternativeTitles (SongId, Title, Language, SortOrder) VALUES ('AA-1', 'Bad Tag Zz', 'en-a-bbbbbbbb-cccccccc-dddddddd-eeeee', 1)");
$mid = $state();
$v = $apply($all);
$is('a title whose language tag the writer refuses', [422, 'bad_value'], [$v['status'] ?? 0, $v['reason'] ?? '']);
chk('...writes nothing', $state() === $mid && !dbTransactionIsOpen($db));
$said = (string)($v['error'] ?? '');
chk('...and names the song and detail', str_contains($said, 'BB-1') && str_contains($said, 'Alternative titles'), $said);
$db->query("DELETE FROM tblSongAlternativeTitles WHERE Title = 'Bad Tag Zz'");

echo "\napply\n";
$bbStart = $values('BB-1');
$ccStart = $values('CC-1');
$holderRow = static fn(string $id): array => $db->query("SELECT Id, PublisherId, Note FROM tblSongCopyrightHolders WHERE SongId = '{$id}'")->fetch_all(MYSQLI_NUM);
$ccHolder = $holderRow('CC-1');
$v = $apply($all);
chk('it is applied', ($v['ok'] ?? false) === true, json_encode($v));
$batch = (int)($v['batchId'] ?? 0);
$aa = $values('AA-1');
$bb = $values('BB-1');
$cc = $values('CC-1');
foreach (['writers', 'composers', 'arrangers', 'tune', 'firstPublishedYear', 'iswc', 'ccli', 'originCity', 'themes'] as $key) {
    $is("BB-1 holds the source's {$key}", $aa[$key], $bb[$key]);
}
$is('BB-1 holds the whole copyright', $aa['copyright'], $bb['copyright']);
$is('...and each added title with its own language', [['title' => 'Title AA-1', 'language' => 'en', 'typed' => 'TITLE aa-1'], ['title' => 'the autre zz', 'language' => 'fr', 'typed' => 'THE AUTRE ZZ'], ['title' => 'my OWN other zz', 'language' => null, 'asTyped' => true]], array_values(array_reverse(array_reverse($bb['altTitles']))));
$is('...stored exactly as the source has them, ticks included', [['Title AA-1', '0'], ['the autre zz', '0'], ['my OWN other zz', '1']],
    $db->query("SELECT Title, TitleAsTyped FROM tblSongAlternativeTitles WHERE SongId = 'BB-1' ORDER BY SortOrder, Id")->fetch_all(MYSQLI_NUM));
$is('add keeps the people there and appends in order', ['Old Hand', 'Zed Last', 'Amy First'], $cc['writers']);
$is('replace takes the old one off', ['Ann Arr'], $cc['arrangers']);
$is('a changed year is written', '1990', $cc['copyright']['years']);
$is('the holder rows are left alone when the holders do not change', $ccHolder, $holderRow('CC-1'));
$is('the source is not changed', '2000-01-01 00:00:00', $one("SELECT UpdatedAt FROM tblSongs WHERE SongId = 'AA-1'"));
$is('the copies have a new changed time', 0, (int)$one("SELECT COUNT(*) FROM tblSongs WHERE SongId <> 'AA-1' AND UpdatedAt < '2001-01-01'"));
foreach (['BB-1', 'CC-1'] as $id) {
    $is("{$id}: a history row before and after", ['before-linked', 'linked'], array_column($db->query("SELECT Action FROM tblSongRevisions WHERE SongId = '{$id}' ORDER BY Id")->fetch_all(MYSQLI_NUM), 0));
}
$is('the batch is recorded', ['details', 'AA-1', '1', 'applied', '7001'], array_map('strval', $db->query("SELECT Kind, SourceSongId, GroupId, Status, CreatedBy FROM tblSongDetailBatches WHERE Id = {$batch}")->fetch_row()));
$is('one item for each song and detail', 15, (int)$one("SELECT COUNT(*) FROM tblSongDetailBatchItems WHERE BatchId = {$batch}"));
$is('each song is logged', 2, (int)$one("SELECT COUNT(*) FROM tblActivityLog WHERE Action = 'admin.song.linked_details' AND UserId = 7001"));
$is('the Work link is made from the numbers', 1, (int)$one("SELECT COUNT(*) FROM tblWorkSongs WHERE SongId = 'BB-1'"));

echo "\nundo\n";
$applied = ['BB-1' => $values('BB-1'), 'CC-1' => $values('CC-1')];
$db->query("CREATE TRIGGER zz_fail BEFORE INSERT ON tblSongRevisions FOR EACH ROW BEGIN IF NEW.SongId = 'CC-1' AND NEW.Action = 'linked-undo' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'zz planted'; END IF; END");
$mid = $state();
try { linkedDetailsUndo($db, $batch, 7001); $threw = false; } catch (\mysqli_sql_exception $e) { $threw = true; }
$db->query('DROP TRIGGER zz_fail');
chk('a failure half way through an undo changes nothing', $threw && $state() === $mid && !dbTransactionIsOpen($db));

/* Someone edits two of the details afterwards. */
$db->query("INSERT INTO tblSongWriters (SongId, Name) VALUES ('BB-1', 'Later Person')");
$db->query("UPDATE tblSongs SET Ccli = '999' WHERE SongId = 'BB-1'");
$u = linkedDetailsUndo($db, $batch, 7001);
chk('undo runs', ($u['ok'] ?? false) === true, json_encode($u));
$is('the batch is partly undone', ['partly_undone', 'partly_undone'], [$u['batchStatus'] ?? '', $one("SELECT Status FROM tblSongDetailBatches WHERE Id = {$batch}")]);
$is('the two edited details are named', ['BB-1 writers', 'BB-1 ccli'], array_map(static fn($l) => $l['songId'] . ' ' . $l['field'], $u['left'] ?? []));
$is('...and left as they are', [['Zed Last', 'Amy First', 'Later Person'], '999'], [$values('BB-1')['writers'], $values('BB-1')['ccli']]);
$bbNow = $values('BB-1');
foreach (['composers', 'arrangers', 'firstPublishedYear', 'iswc', 'originCity', 'themes', 'altTitles', 'copyright'] as $key) {
    $is("BB-1 {$key} is as it was", $bbStart[$key], $bbNow[$key]);
}
$is('a tune that was only typed is only typed again', ['name' => 'zz tune', 'id' => 0], $bbNow['tune']);
$ccNow = $values('CC-1');
foreach (['writers', 'arrangers', 'copyright', 'firstPublishedYear'] as $key) {
    $is("CC-1 {$key} is as it was", $ccStart[$key], $ccNow[$key]);
}
$is('the items say what happened', ['changed' => 2, 'restored' => 13], array_map('intval', array_column($db->query("SELECT UndoStatus, COUNT(*) FROM tblSongDetailBatchItems WHERE BatchId = {$batch} GROUP BY UndoStatus ORDER BY UndoStatus")->fetch_all(MYSQLI_NUM), 1, 0)));
chk('it says a Work link stays', str_contains($u['notes'][0] ?? '', 'BB-1') && str_contains($u['notes'][0] ?? '', 'Work'), json_encode($u['notes'] ?? null));
$is('who undid it', '7001', (string)$one("SELECT UndoneBy FROM tblSongDetailBatches WHERE Id = {$batch}"));
$is('history rows of the undo', 4, (int)$one("SELECT COUNT(*) FROM tblSongRevisions WHERE Action IN ('before-linked-undo', 'linked-undo')"));
$mid = $state();
$u = linkedDetailsUndo($db, $batch, 7001);
$is('a second undo restores nothing more and still names the two', [true, [], ['writers', 'ccli']], [$u['ok'] ?? false, $u['restored'] ?? null, array_column($u['left'] ?? [], 'field')]);
$is('an unknown batch', [404, 'not_found'], array_values(array_intersect_key(linkedDetailsUndo($db, 999999, 7001), ['status' => 1, 'reason' => 1])));

echo "\nodd values, and songs that move or go\n";
/* A year outside the range is replaced, and undo puts the odd year back. A name the database treats as the same one is not silently renamed. */
$db->query("UPDATE tblSongs SET FirstPublishedYear = 3000 WHERE SongId = 'CC-1'");
/* The year is the only change, and the suggestion (from death years) is still worked out again. */
$db->query("UPDATE tblMusicians SET DeathDate = '1800-01-01' WHERE Name = 'Old Hand'");
$db->query("UPDATE tblSongs SET LyricsPdFromYear = NULL WHERE SongId = 'CC-1'");
$v = $apply(['CC-1' => ['firstPublishedYear' => 'replace']]);
chk('the public-domain suggestion is worked out after a change of year alone', (int)$one("SELECT LyricsPdFromYear FROM tblSongs WHERE SongId = 'CC-1'") > 0);
$u = linkedDetailsUndo($db, (int)($v['batchId'] ?? 0), 7001);
$is('an odd year is put back', [3000, 'undone'], [$values('CC-1')['firstPublishedYear'], $u['batchStatus'] ?? '']);
$db->query("INSERT INTO tblSongAdaptors (SongId, Name) VALUES ('AA-1', '\u{30ab}\u{30ca} Zz')");
$db->query("INSERT INTO tblSongAdaptors (SongId, Name) VALUES ('CC-1', '\u{304b}\u{306a} Zz')");
$mid = $state();
$v = $apply(['CC-1' => ['adaptors' => 'add']]);
$is('an add the database would turn into a rename is refused', [422, 'would_not_match'], [$v['status'] ?? 0, $v['reason'] ?? '']);
chk('...and writes nothing', $state() === $mid);
$said = (string)($v['error'] ?? '');
chk('...and says which song and detail, and what to do', str_contains($said, 'CC-1') && str_contains($said, 'Adaptors') && str_contains($said, 'Untick') && str_contains($said, 'source'), $said);

$db->query("UPDATE tblSongs SET UpdatedAt = '2000-01-01 00:00:00'");
$v = $apply(['BB-1' => ['adaptors' => 'fill'], 'CC-1' => ['composers' => 'fill']]);
$is('a change of credits alone still gives each song a new changed time', 0, (int)$one("SELECT COUNT(*) FROM tblSongs WHERE SongId <> 'AA-1' AND UpdatedAt < '2001-01-01'"));
$batch = (int)($v['batchId'] ?? 0);
$db->begin_transaction();
$moved = songRelocate($db, 'BB-1', 'ZZ', null);
$db->commit();
$newId = (string)($moved['newId'] ?? $moved['songId'] ?? '');
$db->query("UPDATE tblSongs SET IsDeleted = 1 WHERE SongId = 'CC-1'");
$u = linkedDetailsUndo($db, $batch, 7001);
$is('undo follows a moved song and leaves a removed one', [[$newId], 'CC-1', 'partly_undone'],
    [array_keys($u['restored'] ?? []), $u['left'][0]['songId'] ?? '', $u['batchStatus'] ?? '']);
$is('the moved song is put back', [], $values($newId)['adaptors']);
$db->query("UPDATE tblSongs SET IsDeleted = 0 WHERE SongId = 'CC-1'");

echo "\nthe review of 5d6a14d3: undo that cannot restore everything\n";
/* One small group per case, so each batch stands alone. */
$pair = static function (int $n, int $group) use ($db): array {
    $a = "AA-{$n}"; $b = "BB-{$n}";
    foreach ([[$a, 'AA'], [$b, 'BB']] as [$id, $book]) {
        $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$n}, 'Qq {$id}', '{$book}', 'en')");
    }
    $db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES ({$group}, '{$a}', ''), ({$group}, '{$b}', '')");
    return [$a, $b];
};
$copy = static function (string $a, string $b, array $choices) use ($db): array {
    $fp = array_map(static fn(array $s): string => $s['fingerprint'], linkedDetailsCompare($db, [$a, $b], $a)['songs'] ?? []);
    $key = linkedDetailsPreview($db, ['sourceId' => $a, 'choices' => [$b => $choices]])['previewKey'] ?? 'none';
    return linkedDetailsApply($db, ['sourceId' => $a, 'choices' => [$b => $choices], 'fingerprints' => $fp, 'previewKey' => $key], 7001);
};
$undo = static function (array $v) use ($db): array {
    try { return linkedDetailsUndo($db, (int)($v['batchId'] ?? 0), 7001); }
    catch (\Throwable $e) { return ['ok' => false, 'reason' => 'threw ' . $e->getMessage()]; }
};
$outcome = static fn(array $u): array => [$u['batchStatus'] ?? ($u['reason'] ?? ''), array_column($u['left'] ?? [], 'field')];
$itemStatus = static fn(array $v, string $key): mixed => $one("SELECT UndoStatus FROM tblSongDetailBatchItems WHERE BatchId = " . (int)($v['batchId'] ?? 0) . " AND FieldKey = '{$key}'");

/* A tune record that has been deleted since. */
[$a, $b] = $pair(2, 2);
$db->query("INSERT INTO tblTunes (Id, Name, Slug) VALUES (60, 'Old Tune Qq', 'old-tune-qq'), (61, 'New Tune Qq', 'new-tune-qq')");
$db->query("UPDATE tblSongs SET TuneName = 'New Tune Qq', TuneId = 61 WHERE SongId = '{$a}'");
$db->query("UPDATE tblSongs SET TuneName = 'Old Tune Qq', TuneId = 60 WHERE SongId = '{$b}'");
$db->query("INSERT INTO tblSongWriters (SongId, Name) VALUES ('{$a}', ' Tess Qq ')");
$v = $copy($a, $b, ['tune' => 'replace', 'writers' => 'fill']);
$is('a source name with spaces round it is copied trimmed', [true, ['Tess Qq']], [$v['ok'] ?? false, $values($b)['writers']]);
$db->query('DELETE FROM tblTunes WHERE Id = 60');
$u = $undo($v);
$is('deleted tune: the rest is undone', ['partly_undone', ['tune']], $outcome($u));
$is('...the writers are blank again, the tune is left', [[], 61], [$values($b)['writers'], $values($b)['tune']['id']]);
$is('...and the item says so', 'could_not_restore', $itemStatus($v, 'tune'));
chk('...with the song and detail in words', str_contains($u['left'][0]['why'] ?? '', 'Tune') && str_contains($u['left'][0]['why'] ?? '', $b), json_encode($u['left'] ?? null));
$db->query("INSERT INTO tblTunes (Id, Name, Slug) VALUES (60, 'Old Tune Qq', 'old-tune-qq')");
$u = $undo($v);
$is('a second undo puts back what was left', ['undone', [], 60, [$b => ['tune']]], array_merge($outcome($u), [$values($b)['tune']['id'], $u['restored'] ?? []]));
$is('...and only then is it already undone', 'already_undone', $undo($v)['reason'] ?? '');

/* Old names that differ only by capitals or accents cannot both be written back. */
[$a, $b] = $pair(3, 3);
$db->query("INSERT INTO tblSongWriters (SongId, Name) VALUES ('{$a}', 'Wim Qq'), ('{$b}', 'Jose Qq'), ('{$b}', 'Jos\u{e9} Qq')");
$db->query("INSERT INTO tblSongAdaptors (SongId, Name) VALUES ('{$a}', 'Wim Qq'), ('{$b}', 'Nim Qq'), ('{$b}', 'NIM QQ')");
$db->query("UPDATE tblSongs SET Ccli = '31' WHERE SongId = '{$a}'");
$v = $copy($a, $b, ['writers' => 'replace', 'adaptors' => 'replace', 'ccli' => 'fill']);
$u = $undo($v);
$is('names differing only by accents or capitals: the rest is undone', ['partly_undone', ['writers', 'adaptors']], $outcome($u));
$is('...the lists are left as copied, the number is put back', [['Wim Qq'], ['Wim Qq'], ''], [$values($b)['writers'], $values($b)['adaptors'], $values($b)['ccli']]);

/* A holder typed without an accent, where the registry spells the publisher with one. */
[$a, $b] = $pair(4, 4);
$db->query("INSERT INTO tblPublishers (Id, Name, Slug) VALUES (70, 'Qq \u{c9}dition', 'qq-edition')");
$db->query("INSERT INTO tblSongCopyrightHolders (SongId, PublisherId, Role, SortOrder) VALUES ('{$a}', 2, 'holder', 0)");
$db->query("UPDATE tblSongs SET CopyrightHolder = 'Pub Two', CopyrightHolderId = 2, FirstPublishedYear = 1702 WHERE SongId = '{$a}'");
$db->query("UPDATE tblSongs SET CopyrightHolder = 'Qq Edition' WHERE SongId = '{$b}'");
$v = $copy($a, $b, ['copyright' => 'replace', 'firstPublishedYear' => 'fill']);
$u = $undo($v);
$is('typed holder against an accented publisher: the rest is undone', ['partly_undone', ['copyright'], null],
    array_merge($outcome($u), [$values($b)['firstPublishedYear']]));
$is('...the holder is left as copied', ['Pub Two'], array_column($values($b)['copyright']['holders'], 'name'));

/* An origin place that has been deleted since. */
[$a, $b] = $pair(5, 5);
$db->query("INSERT INTO tblPlaces (Id, DisplayName) VALUES (5, 'Qqton')");
$db->query("UPDATE tblSongs SET OriginCity = 'Rrville', Ccli = '55' WHERE SongId = '{$a}'");
$db->query("UPDATE tblSongs SET OriginCity = 'Qqton', OriginCityId = 5 WHERE SongId = '{$b}'");
$v = $copy($a, $b, ['originCity' => 'replace', 'ccli' => 'fill']);
$db->query('DELETE FROM tblPlaces WHERE Id = 5');
$u = $undo($v);
$is('missing place: the rest is undone', ['partly_undone', ['originCity'], ''], array_merge($outcome($u), [$values($b)['ccli']]));
$is('...the place is left as copied', ['name' => 'Rrville', 'cityId' => null], $values($b)['originCity']);

/* A holder's note and rights dates come back with the holder. */
[$a, $b] = $pair(6, 6);
$db->query("INSERT INTO tblSongCopyrightHolders (SongId, PublisherId, Role, SortOrder, Note) VALUES ('{$a}', 2, 'holder', 0, 'source note')");
$db->query("INSERT INTO tblSongCopyrightHolders (SongId, PublisherId, Role, SortOrder, Note, ValidFrom, ValidTo) VALUES ('{$b}', 1, 'holder', 0, 'my note', '2001-02-03', '2030-04-05')");
$db->query("UPDATE tblSongs SET CopyrightHolder = 'Pub Two', CopyrightHolderId = 2 WHERE SongId = '{$a}'");
$db->query("UPDATE tblSongs SET CopyrightHolder = 'Pub One', CopyrightHolderId = 1 WHERE SongId = '{$b}'");
$v = $copy($a, $b, ['copyright' => 'replace']);
$u = $undo($v);
$is('undo restores the holder\'s note and dates', ['undone', [['1', 'my note', '2001-02-03', '2030-04-05']]],
    [$outcome($u)[0], $db->query("SELECT PublisherId, Note, ValidFrom, ValidTo FROM tblSongCopyrightHolders WHERE SongId = '{$b}'")->fetch_all(MYSQLI_NUM)]);
$notes = implode(' ', $u['notes'] ?? []);
chk('...and notes what may not come back exactly', str_contains($notes, 'holder') && str_contains($notes, 'musician') && str_contains($notes, 'not removed'), $notes);

/* A note added after the copy is a change, so undo leaves it. */
$v = $copy($a, $b, ['copyright' => 'replace']);
$db->query("UPDATE tblSongCopyrightHolders SET Note = 'added later' WHERE SongId = '{$b}'");
$is('a holder note added since is not thrown away', ['applied', ['copyright']], $outcome($undo($v)));

echo "\nwhat the screens are given\n";
$list = function_exists('linkedDetailsBatches') ? linkedDetailsBatches($db, 2) : [];
$is('the group\'s batches', [1, 'undone', $a2 = 'AA-2', 'ed', ['BB-2' => ['writers' => 'restored', 'tune' => 'restored']]],
    [count($list), $list[0]['status'] ?? null, $list[0]['sourceSongId'] ?? null, $list[0]['createdByName'] ?? null, $list[0]['songs'] ?? null]);
$db->query("UPDATE tblSongs SET LyricsPublicDomain = 1, LyricsPdConfirmedAt = '2020-01-01', MusicPublicDomain = 1 WHERE SongId = 'BB-2'");
$c = linkedDetailsCompare($db, ['AA-2', 'BB-2']);
$is('public-domain confirmation of each song', [['words' => ['flag' => true, 'confirmed' => true], 'music' => ['flag' => true, 'confirmed' => false]],
    ['words' => ['flag' => false, 'confirmed' => false], 'music' => ['flag' => false, 'confirmed' => false]]],
    [$c['songs']['BB-2']['publicDomain'] ?? null, $c['songs']['AA-2']['publicDomain'] ?? null]);
$seen = array_map(static fn(array $s): string => $s['fingerprint'], $c['songs']);
$r = linkedDetailsSetAnswer($db, 'AA-2', 'BB-2', 'words', 'same', 7001, $seen);
$is('saving an answer returns the new fingerprints', array_map(static fn(array $s): string => $s['fingerprint'], linkedDetailsCompare($db, ['AA-2', 'BB-2'])['songs']), $r['fingerprints'] ?? null);

/* History belongs to the songs, not to the group number they had at the time. */
require_once $web . '/includes/song_link_admin.php';
[$a, $b] = $pair(40, 40);
[$c, $d] = $pair(41, 41);
foreach ([[$a, $b], [$c, $d]] as [$from, $to]) {
    $db->query("INSERT INTO tblSongWriters (SongId, Name) VALUES ('{$from}', 'Zz One')");
}
$low = (int)($copy($a, $b, ['writers' => 'fill'])['batchId'] ?? 0);
$high = (int)($copy($c, $d, ['writers' => 'fill'])['batchId'] ?? 0);
$listed = static fn(int $group): array => array_column(linkedDetailsBatches($db, $group), 'id');
$db->query("DELETE FROM tblSongLinks WHERE SongId IN ('{$b}', '{$c}')");
$db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('CC-40', 40, 'Qq CC-40', 'CC', 'en'), ('ZZ-41', 41, 'Qq ZZ-41', 'ZZ', 'en')");
$db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES (40, 'CC-40', ''), (41, 'ZZ-41', '')");
$joined = songLinkJoinGroups($db, [$a, $d], null, false);
$is('history survives a join, from both groups', [40, [$high, $low]], [$joined['groupId'] ?? 0, $listed(40)]);
/* The number 40 is given to two other songs: they see none of it. */
$db->query('DELETE FROM tblSongLinks WHERE GroupId = 40');
[$e, $f] = $pair(42, 40);
$is('a reused group number shows no other group\'s history', [$low > 0 && $high > 0, []], [true, $listed(40)]);
$db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES (43, '{$b}', ''), (43, 'CC-40', '') ON DUPLICATE KEY UPDATE GroupId = 43");
$is('a copy changed still lists it, under whatever group it is in', [$low], $listed(43));

echo "\nthis difference is correct\n";
[$a, $b] = $pair(60, 60);
$db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('CC-60', 60, 'Qq CC-60', 'CC', 'en')");
$db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES (60, 'CC-60', '')");
$c = 'CC-60';
foreach ([$a => 'One', $b => 'Two', $c => 'Three'] as $id => $ccli) { $db->query("UPDATE tblSongs SET Ccli = '{$ccli}' WHERE SongId = '{$id}'"); }
$seen = static fn(string $source): array => linkedDetailsCompare($db, [$a, $b, $c], $source);
$prints = static fn(): array => array_map(static fn(array $s): string => $s['fingerprint'], $seen($a)['songs']);
$mark = static fn(string $from, string $to, string $field = 'ccli', bool $on = true, ?array $fp = null): array
    => linkedDetailsSetAccepted($db, $from, $to, $field, $on, 7001, $fp ?? $prints());
$marks = static fn(): int => (int)$one('SELECT COUNT(*) FROM tblSongDetailDifferences');
$off = static fn(string $source, string $id): bool => in_array('ccli', $seen($source)['outOfStep'][$id] ?? [], true);
$why = static fn(array $r): array => [$r['status'] ?? 200, $r['reason'] ?? ''];
$whole = static fn(): string => md5((string)json_encode([$db->query('SELECT * FROM tblSongDetailDifferences')->fetch_all(), $state()]));

$before = $whole();
$stale = $prints(); $stale[$b] = 'x';
foreach ([
    'one song twice' => [[422, 'bad_request'], fn() => $mark($a, strtolower($a))],
    'no such detail' => [[422, 'bad_field'], fn() => $mark($a, $b, 'title')],
    'a song outside the group' => [[409, 'not_linked'], fn() => $mark($a, 'AA-1')],
    'changed since shown' => [[409, 'changed_since_preview'], fn() => $mark($a, $b, 'ccli', true, $stale)],
    'nothing differs' => [[422, 'no_difference'], fn() => $mark($a, $b, 'writers')],
] as $label => [$want, $call]) {
    $is("refused: {$label}", $want, $why($call()));
}
/* The test hides and restores a song itself; keep its changed time, or the next second makes $whole() differ (#2550). */
$db->query("UPDATE tblSongs SET IsDeleted = 1, UpdatedAt = UpdatedAt WHERE SongId = '{$c}'");
$is('refused: a removed song', [404, 'not_found'], $why(linkedDetailsSetAccepted($db, $a, $c, 'ccli', true, 7001, ['x' => 'x'])));
$db->query("UPDATE tblSongs SET IsDeleted = 0, UpdatedAt = UpdatedAt WHERE SongId = '{$c}'");
$db->query('RENAME TABLE tblSongAlternativeTitles TO zz_titles');
$is('refused: a detail this site cannot read', [422, 'no_difference'], $why($mark($a, $b, 'altTitles')));
$db->query('RENAME TABLE zz_titles TO tblSongAlternativeTitles');
chk('...and none of them wrote anything', $whole() === $before && !dbTransactionIsOpen($db));

$is('accepted, in small letters too', [200, ''], $why($mark(strtolower($a), strtolower($b))));
$is('...kept on the copy', [$b], array_column($db->query('SELECT SongId FROM tblSongDetailDifferences')->fetch_all(), 0));
$is('the copy is no longer out of step, the third still is', [false, true], [$off($a, $b), $off($a, $c)]);
$is('comparing the other way round still finds the mark', false, $off($b, $a));
$mark($a, $b);
$is('accepting twice keeps one row', 1, $marks());
$mark($a, $c);
$mark($b, $c);
$is('three books with three values: three marks', [3, false, false, false], [$marks(), $off($a, $b), $off($a, $c), $off($b, $c)]);
$mark($b, $a, 'ccli', false);
$is('taking it back from the other side removes it', [2, true], [$marks(), $off($a, $b)]);

$db->query("UPDATE tblSongs SET Ccli = 'Else' WHERE SongId = '{$c}'");
$is('when a value changes the notice returns', true, $off($a, $c));
$db->query("UPDATE tblSongs SET Ccli = 'Three' WHERE SongId = '{$c}'");
$is('...and goes again when it is put back', false, $off($a, $c));

/* A blank copy whose difference was accepted is offered, but not ticked. */
$db->query("INSERT INTO tblSongWriters (SongId, Name) VALUES ('{$a}', 'Zz Kept')");
$seenWords = $seen($a);
linkedDetailsSetAnswer($db, $a, $b, 'words', 'same', 7001, array_map(static fn(array $s): string => $s['fingerprint'], $seenWords['songs']));
$plan = static fn(): array => (array)linkedDetailsPreview($db, ['sourceId' => $a, 'songIds' => [$b]])['plan'];
$is('before it is accepted the blank starts ticked', [true, 'fill'], [$plan()[$b]['writers']['tick'], $plan()[$b]['writers']['action']]);
$mark($a, $b, 'writers');
$row = $plan()[$b]['writers'];
$is('once accepted it does not, and is still offered', [false, 'none', true, 'ed'], [$row['tick'], $row['action'], isset($row['offers']['fill']), $row['accepted']['by'] ?? null]);

$v = $copy($a, $b, ['writers' => 'fill']);
$is('copying it anyway works', [true, false], [$v['ok'] ?? false, in_array('writers', $seen($a)['differences'][$b], true)]);
linkedDetailsUndo($db, (int)($v['batchId'] ?? 0), 7001);
$is('...and after undo the difference is accepted again', [true, false], [in_array('writers', $seen($a)['differences'][$b], true), in_array('writers', $seen($a)['outOfStep'][$b], true)]);

$held = static fn(string $id): int => (int)$one("SELECT COUNT(*) FROM tblSongDetailDifferences WHERE SongId = '{$id}'");
$had = $held($c);
$merged = mergeAnswering($db, false, $a, $c, true);
chk('a merged duplicate keeps its own marks (#2508)', ($merged['ok'] ?? false) && $had > 0 && $held($c) === $had, json_encode($merged));
$had = $held($b);
$db->query("DELETE FROM tblSongLinks WHERE SongId = '{$b}'");
$db->query("DELETE FROM tblSongs WHERE SongId = '{$b}'");
chk('deleting a song takes its marks with it', $had > 0 && $held($b) === 0);

$had = (int)$one("SELECT COUNT(*) FROM tblSongDetailBatchItems WHERE SongId = 'CC-1'");
$merged = mergeAnswering($db, false, 'AA-1', 'CC-1', true);
chk('merging a duplicate takes its batch items with it', ($merged['ok'] ?? false) && $had > 0
    && (int)$one("SELECT COUNT(*) FROM tblSongDetailBatchItems WHERE SongId = 'CC-1'") === 0, json_encode($merged));

echo "\nan accepted difference belongs to the two songs, each with its own value\n";
/* Three books: AA has no composer, BB and CC hold $value[1] and $value[2]. */
$three = static function (int $n, array $value) use ($db): array {
    $ids = ["AA-{$n}", "BB-{$n}", "CC-{$n}"];
    foreach ($ids as $i => $id) {
        $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$n}, 'Qq {$id}', '" . substr($id, 0, 2) . "', 'en')");
        $db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES ({$n}, '{$id}', '')");
        if ($value[$i] !== '') { $db->query("INSERT INTO tblSongComposers (SongId, Name) VALUES ('{$id}', '{$value[$i]}')"); }
    }
    return $ids;
};
$composer = static function (string $id, string $name) use ($db): void {
    $db->query("DELETE FROM tblSongComposers WHERE SongId = '{$id}'");
    if ($name !== '') { $db->query("INSERT INTO tblSongComposers (SongId, Name) VALUES ('{$id}', '{$name}')"); }
};
$view = static fn(array $all, string $source): array => linkedDetailsCompare($db, $all, $source);
$shownAs = static function (array $all, string $from, string $to) use ($view): array {
    $v = $view($all, $from);
    return [in_array('composers', $v['outOfStep'][$to] ?? [], true), isset($v['accepted'][$to]['composers'])];
};
$acceptPair = static fn(array $all): bool => (bool)(linkedDetailsSetAccepted($db, $all[0], $all[1], 'composers', true, 7001,
    array_map(static fn(array $s): string => $s['fingerprint'], $view($all, $all[0])['songs']))['ok'] ?? false);

$g = $three(70, ['', 'Cora', 'Cora']);
chk('(a) accepted AA against BB', $acceptPair($g) && $shownAs($g, $g[0], $g[1]) === [false, true] && $shownAs($g, $g[1], $g[0]) === [false, true]);
$composer($g[2], '');
$is('(a) CC then loses its composer: out of step with BB, not accepted', [true, false], $shownAs($g, $g[1], $g[2]));

$g = $three(71, ['', 'Cora', 'Cora']);
$acceptPair($g);
$composer($g[1], '');
$is('(b) BB loses its composer and is compared with CC: not accepted', [true, false], $shownAs($g, $g[2], $g[1]));

$g = $three(72, ['', 'Cora', '']);
$acceptPair($g);
$composer($g[0], 'Cora');
$composer($g[1], '');
$is('(c) the two values change places: not accepted', [[true, false], [true, false]], [$shownAs($g, $g[0], $g[1]), $shownAs($g, $g[1], $g[0])]);
$composer($g[0], '');
$composer($g[1], 'Cora');
$is('...and put back, it is accepted again', [false, true], $shownAs($g, $g[0], $g[1]));

echo "\napply writes only what the preview showed\n";
foreach (['the source' => 0, 'the copy' => 1] as $whose => $i) {
    $g = $three(73 + $i, ['Cora', '', '']);
    [$a, $b] = $g;
    $choices = [$b => ['composers' => $i === 0 ? 'fill' : 'replace']];
    if ($i === 1) { $composer($b, 'Old'); }
    $p = linkedDetailsPreview($db, ['sourceId' => $a, 'choices' => $choices]);
    $composer($g[$i], 'Never Shown');
    /* A mark gives the page fresh fingerprints, but no new preview. */
    $m = linkedDetailsSetAnswer($db, $a, $b, 'words', 'same', 7001,
        array_map(static fn(array $s): string => $s['fingerprint'], linkedDetailsCompare($db, [$a, $b], $a)['songs']));
    $before = $state();
    $v = linkedDetailsApply($db, ['sourceId' => $a, 'choices' => $choices, 'fingerprints' => $m['fingerprints'], 'previewKey' => $p['previewKey']], 7001);
    $is("{$whose} changed after the preview, then a mark: a new preview is needed", [true, 409, 'not_as_previewed', true],
        [$m['ok'], $v['status'] ?? 0, $v['reason'] ?? '', $state() === $before]);
}

/* #2544: the same copy on a database that has no "keep my capitals" column. */
$db->query('SET FOREIGN_KEY_CHECKS = 1');
$db->query('ALTER TABLE tblSongAlternativeTitles DROP COLUMN TitleAsTyped');
foreach (['AA-8' => ['AA', 8], 'BB-8' => ['BB', 8]] as $id => [$book, $number]) {
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$number}, 'Same Title', '{$book}', 'en')");
    lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => $text]]);
}
$db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES (8, 'AA-8', ''), (8, 'BB-8', '')");
$db->query("INSERT INTO tblSongAlternativeTitles (SongId, Title, SortOrder) VALUES ('AA-8', 'a lower case name', 0)");
/* A fresh process, because the site remembers which columns it has. */
$child = sys_get_temp_dir() . '/ihymns-nocard-' . getmypid() . '.php';
file_put_contents($child, '<?php ini_set("error_log", "/dev/null"); $_SERVER["HTTP_HOST"] = "example.test"; $_SERVER["SCRIPT_FILENAME"] = "test";'
    . 'define("DB_HOST", ' . var_export(DB_HOST, true) . '); define("DB_PORT", ' . var_export(DB_PORT, true) . '); define("DB_USER", ' . var_export(DB_USER, true) . ');'
    . 'define("DB_PASS", ' . var_export(DB_PASS, true) . '); define("DB_NAME", ' . var_export(DB_NAME, true) . ');'
    . '$w = ' . var_export($web, true) . '; require $w . "/includes/linked_details.php"; require_once $w . "/includes/db_mysql.php"; require $w . "/includes/song_editor_core.php";'
    . '$db = getDbMysqli(); $c = ["BB-8" => ["altTitles" => "add"]];'
    . '$p = linkedDetailsPreview($db, ["sourceId" => "AA-8", "choices" => $c]);'
    . '$f = array_map(static fn($s) => $s["fingerprint"], linkedDetailsCompare($db, ["AA-8", "BB-8"], "AA-8")["songs"]);'
    . 'echo json_encode(linkedDetailsApply($db, ["sourceId" => "AA-8", "choices" => $c, "fingerprints" => $f, "previewKey" => $p["previewKey"] ?? "none"], 7001));');
$said = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child));
unlink($child);
chk('without the card a lower-case alternative title copies', (json_decode($said, true)['ok'] ?? false) === true, $said);
$is('...exactly as stored', 'a lower case name', $one("SELECT Title FROM tblSongAlternativeTitles WHERE SongId = 'BB-8'"));
$db->query('SET FOREIGN_KEY_CHECKS = 0');
$db->query('DROP TABLE tblSongDetailBatchItems');
$is('without the database card: apply', [409, 'not_ready'], array_values(array_intersect_key($apply(['BB-1' => ['writers' => 'add']], ['AA-1' => 'x']), ['status' => 1, 'reason' => 1])));
$is('...and undo', 'not_ready', linkedDetailsUndo($db, $batch, 7001)['reason'] ?? '');
$db->query('DROP DATABASE `' . DB_NAME . '`');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
