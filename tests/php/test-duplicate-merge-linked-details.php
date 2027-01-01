<?php

declare(strict_types=1);

/**
 * iHymns — merging a song keeps the record of details copied to and from it (#2441)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: details are copied between made-up songs, then one is merged into
 * another. What was copied must still be listed, and undoing it must not strip
 * anything from the song that was kept.
 *
 * DETAILED: a real database built from schema.sql, the real preview, copy, merge
 * and undo. Without IHYMNS_TEST_DSN it prints SKIP: NOT RUN.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-duplicate-merge-linked-details.php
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

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2441_mdetails');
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
require_once $web . '/includes/linked_details.php';
require_once $web . '/includes/duplicate_song_admin.php';
$GLOBALS['_mysqliConnection'] = $db;

$one = static fn(string $sql): mixed => $db->query($sql)->fetch_row()[0] ?? null;
$db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('AA', 'A', 1, 0), ('BB', 'B', 1, 0), ('CC', 'C', 1, 0), ('DD', 'D', 1, 0)");
$db->query("INSERT IGNORE INTO tblIlyricsIdSequence (EntityType, Prefix, NextValue) VALUES ('work', 'ILW', 1), ('musician', 'ILM', 1), ('tune', 'ILT', 1), ('publisher', 'ILP', 1)");
$db->query("INSERT INTO tblUsers (Id, Username, PasswordHash, Role, IsActive) VALUES (7001, 'ed', 'x', 'editor', 1)");
$text = array_map(static fn($c) => implode(' ', $c), array_chunk(array_map(static fn($i) => 'word' . $i, range(1, 40)), 8));
foreach (['AA-1', 'BB-1', 'CC-1', 'DD-1'] as $id) {
    [$book, $number] = explode('-', $id);
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$number}, 'Title', '{$book}', 'en')");
    lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => $text]]);
}
$db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES (1, 'AA-1', ''), (1, 'BB-1', ''), (1, 'CC-1', '')");
/* BB-1 is blank; CC-1 already holds the same number of its own. */
$db->query("UPDATE tblSongs SET Ccli = '4242', FirstPublishedYear = 1701 WHERE SongId = 'AA-1'");
$db->query("UPDATE tblSongs SET Ccli = '4242' WHERE SongId = 'CC-1'");

$copy = static function (array $choices) use ($db): int {
    $p = linkedDetailsPreview($db, ['sourceId' => 'AA-1', 'choices' => $choices]);
    $r = linkedDetailsApply($db, ['sourceId' => 'AA-1'] + ['choices' => $choices, 'fingerprints' => $p['fingerprints'], 'previewKey' => $p['previewKey']], 7001);
    return (int)($r['batchId'] ?? 0);
};
$batch = $copy(['BB-1' => ['ccli' => 'fill', 'firstPublishedYear' => 'fill'], 'CC-1' => ['firstPublishedYear' => 'fill']]);
chk('set up: a copy was made', $batch > 0);
$db->query("INSERT INTO tblSongLinkAnswers (SongIdA, SongIdB, Kind, Answer, HashA, HashB) VALUES ('AA-1', 'BB-1', 'words', 'same', 'x', 'x')");
$db->query("INSERT INTO tblSongDetailDifferences (SongId, FieldKey, ValueHash) VALUES ('BB-1', 'writers', 'x')");

$items = static fn(): array => $db->query("SELECT SongId, FieldKey, UndoStatus FROM tblSongDetailBatchItems WHERE BatchId = {$batch} ORDER BY SongId, FieldKey, Id")->fetch_all(MYSQLI_NUM);

echo "merge a song that details were copied to\n";
$r = duplicateSongMergeExecute($db, 'CC-1', 'BB-1', false, 7001);
chk('merged', $r['ok'], json_encode($r));
$is('its history is now the kept song\'s, marked as from a merged song', [
    ['CC-1', 'ccli', 'merged'], ['CC-1', 'firstPublishedYear', 'merged'], ['CC-1', 'firstPublishedYear', '']], $items());
$is('answers and marks about the removed copy stay with it', [1, 1],
    [(int)$one('SELECT COUNT(*) FROM tblSongLinkAnswers'), (int)$one('SELECT COUNT(*) FROM tblSongDetailDifferences')]);
$listed = linkedDetailsBatches($db, 1);
$is('the list keeps the kept song\'s own status', ['', 'merged'], [$listed[0]['songs']['CC-1']['firstPublishedYear'] ?? null, $listed[0]['songs']['CC-1']['ccli'] ?? null]);

$u = linkedDetailsUndo($db, $batch, 7001);
chk('undo answers', $u['ok'], json_encode($u));
$is('the kept song keeps its own number', '4242', (string)$one("SELECT Ccli FROM tblSongs WHERE SongId = 'CC-1'"));
$is('its own copied year is undone', ['CC-1' => ['firstPublishedYear']], $u['restored']);
$is('what came from the merged song is named as left alone', ['ccli', 'firstPublishedYear'], (static function (array $f): array { sort($f); return $f; })(array_column($u['left'], 'field')));
$is('...and stays marked', ['merged', 'merged', 'restored'], array_column($items(), 2));

echo "\nmerge the song that was copied from\n";
$r = duplicateSongMergeExecute($db, 'DD-1', 'AA-1', false, 7001);
chk('merged', $r['ok'], json_encode($r));
$is('the copy still says where it came from', 'DD-1', $one("SELECT SourceSongId FROM tblSongDetailBatches WHERE Id = {$batch}"));

echo "\nbefore the database card is run\n";
$db->query('DROP TABLE tblSongDetailBatchItems');
$db->query('DROP TABLE tblSongDetailBatches');
$r = duplicateSongMergeExecute($db, 'DD-1', 'CC-1', false, 7001);
chk('a merge still works', $r['ok'], json_encode($r));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
