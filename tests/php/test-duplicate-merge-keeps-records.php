<?php

declare(strict_types=1);

/**
 * iHymns — merging a song keeps its records (#2520)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: two made-up songs are filled with records, then one is merged into the
 * other. Nothing recorded against the removed song may vanish.
 *
 * DETAILED: a real database built from schema.sql and the real merge. Without
 * IHYMNS_TEST_DSN it prints SKIP: NOT RUN.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-duplicate-merge-keeps-records.php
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
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2520_records_alpha');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
$db->set_charset('utf8mb4');
$db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
$db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->select_db(DB_NAME);
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($res = $db->store_result()) { $res->free(); } } while ($db->more_results() && $db->next_result());
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/lyric_lines_sync.php';
require_once $web . '/includes/activity_log.php';   /* the page and the API load it */
require_once $web . '/includes/duplicate_song_admin.php';
$GLOBALS['_mysqliConnection'] = $db;

$all = static fn(string $sql): array => $db->query($sql)->fetch_all(MYSQLI_NUM);
$db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('AA', 'A', 1, 0), ('BB', 'B', 1, 0), ('CC', 'C', 1, 0), ('DD', 'D', 1, 0)");
$db->query("INSERT IGNORE INTO tblIlyricsIdSequence (EntityType, Prefix, NextValue) VALUES ('work', 'ILW', 1), ('musician', 'ILM', 1), ('tune', 'ILT', 1), ('publisher', 'ILP', 1)");
$db->query("INSERT INTO tblUsers (Id, Username, PasswordHash, Role, IsActive) VALUES (7001, 'ed', 'x', 'editor', 1)");
$text = array_map(static fn($c) => implode(' ', $c), array_chunk(array_map(static fn($i) => 'word' . $i, range(1, 40)), 8));
$song = static function (string $id) use ($db, $text): void {
    [$book, $number] = explode('-', $id);
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$number}, 'Title', '{$book}', 'en')");
    lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => $text]]);
};
foreach (['AA-1', 'BB-1'] as $id) { $song($id); }

/* AA-1 is removed, BB-1 is kept. */
$db->query("INSERT INTO tblPublishers (Id, Name, Slug) VALUES (1, 'One', 'one'), (2, 'Two', 'two'), (3, 'Three', 'three')");
$db->query("INSERT INTO tblSongUsageEvents (SongId, UsedAt, UsageContext, Quantity) VALUES ('AA-1', '2026-01-01', 'printed', 40), ('AA-1', '2026-02-01', 'projected', 1), ('BB-1', '2026-03-01', 'printed', 2)");
$db->query("INSERT INTO tblSongCopyrightHolders (SongId, PublisherId, Role, SortOrder, Note, ValidFrom) VALUES
    ('AA-1', 1, 'holder', 0, 'from removed', '2001-01-01'), ('AA-1', 2, 'holder', 1, 'removed differs', NULL), ('AA-1', 3, 'holder', 2, NULL, NULL),
    ('BB-1', 1, 'holder', 0, NULL, NULL), ('BB-1', 2, 'holder', 1, 'kept note', NULL)");
$db->query("INSERT INTO tblSongRoyaltyIds (SongId, Authority, AuthorityId, Note) VALUES
    ('AA-1', 'PRS', 'P-removed', NULL), ('AA-1', 'MCPS', 'M-same', 'removed note'), ('AA-1', 'HFA', 'H-1', NULL), ('BB-1', 'PRS', 'P-kept', NULL), ('BB-1', 'MCPS', 'M-same', NULL)");
$db->query("INSERT INTO tblSongRequests (Title, SongId, ResolvedSongId, RequestType) VALUES ('fix it', 'AA-1', NULL, 'correction'), ('add it', NULL, 'AA-1', 'missing_song')");

echo "merge a song that has records\n";
$r = duplicateSongMergeExecute($db, 'BB-1', 'AA-1', false, 7001);
chk('merged', $r['ok'], json_encode($r));
$is('every licence-usage record is now the kept song\'s', [['BB-1', '3', '43']], array_map(static fn($x) => array_map('strval', $x), $all('SELECT SongId, COUNT(*), SUM(Quantity) FROM tblSongUsageEvents GROUP BY SongId')));
$is('copyright holders: the kept rows stay, blanks are filled, the rest move to the end',
    [['BB-1', '1', 'from removed', '2001-01-01', '0'], ['BB-1', '2', 'kept note', null, '1'], ['BB-1', '3', null, null, '4']],
    array_map(static fn($x) => array_map(static fn($v) => $v === null ? null : (string)$v, $x), $all('SELECT SongId, PublisherId, Note, ValidFrom, SortOrder FROM tblSongCopyrightHolders ORDER BY PublisherId')));
$is('royalty numbers: the kept one wins, the others move', [['BB-1', 'HFA', 'H-1', null], ['BB-1', 'MCPS', 'M-same', 'removed note'], ['BB-1', 'PRS', 'P-kept', null]],
    $all('SELECT SongId, Authority, AuthorityId, Note FROM tblSongRoyaltyIds ORDER BY Authority'));
$is('requests still name a song', [['add it', null, 'BB-1'], ['fix it', 'BB-1', null]], $all('SELECT Title, SongId, ResolvedSongId FROM tblSongRequests ORDER BY Title'));
$log = (string)($all("SELECT Details FROM tblActivityLog WHERE Action = 'song.merge_not_kept'")[0][0] ?? '');
chk('what could not be kept is in the activity log', str_contains($log, 'P-removed') && str_contains($log, 'removed differs'), $log);

echo "\nthe kept song had no holders\n";
$song('CC-1'); $song('DD-1');
$db->query("INSERT INTO tblSongCopyrightHolders (SongId, PublisherId, Role) VALUES ('CC-1', 3, 'holder')");
$r = duplicateSongMergeExecute($db, 'DD-1', 'CC-1', false, 7001);
chk('merged', $r['ok'], json_encode($r));
$is('it takes the holder, and its name', [['Three', '3']], array_map(static fn($x) => array_map('strval', $x), $all("SELECT CopyrightHolder, CopyrightHolderId FROM tblSongs WHERE SongId = 'DD-1'")));

echo "\nthe CCLI number the report needs\n";
$song('AA-4'); $song('BB-4'); $song('AA-5'); $song('BB-5');
$db->query("UPDATE tblSongs SET Ccli = '123456' WHERE SongId = 'AA-4'");
$db->query("UPDATE tblSongs SET Ccli = '999' WHERE SongId = 'AA-5'");
$db->query("UPDATE tblSongs SET Ccli = '555' WHERE SongId = 'BB-5'");
$db->query("INSERT INTO tblSongUsageEvents (SongId, UsedAt, UsageContext, Quantity) VALUES ('AA-4', '2026-05-01', 'printed', 7)");
$r = duplicateSongMergeExecute($db, 'BB-4', 'AA-4', false, 7001);
chk('merged', $r['ok'], json_encode($r));
$is('a kept song with no number takes it, so the report (numbered songs only) still counts the copies', [['BB-4', '123456', '7']],
    array_map(static fn($x) => array_map('strval', $x), $all("SELECT s.SongId, s.Ccli, SUM(u.Quantity) FROM tblSongUsageEvents u JOIN tblSongs s ON s.SongId = u.SongId
        WHERE u.UsedAt >= '2026-05-01' AND u.UsedAt < '2026-05-02' AND s.Ccli <> '' GROUP BY s.SongId, s.Ccli")));
$log = (string)($all("SELECT Details FROM tblActivityLog WHERE Action = 'song.merge_ccli_carried' AND EntityId = 'BB-4'")[0][0] ?? '');
chk('the change is in the activity log', str_contains($log, '123456') && str_contains($log, 'AA-4'), $log);
$r = duplicateSongMergeExecute($db, 'BB-5', 'AA-5', false, 7001);
chk('merged', $r['ok'], json_encode($r));
$is('two numbers: the kept one stays', [['555']], $all("SELECT Ccli FROM tblSongs WHERE SongId = 'BB-5'"));
$log = (string)($all("SELECT Details FROM tblActivityLog WHERE Action = 'song.merge_not_kept' AND EntityId = 'BB-5'")[0][0] ?? '');
chk('the other number is in the activity log', str_contains($log, '999'), $log);

echo "\nan install without the request-correction card\n";
$song('AA-6'); $song('BB-6');
$db->query('ALTER TABLE tblSongRequests DROP FOREIGN KEY fk_Requests_TargetSong');
$db->query('ALTER TABLE tblSongRequests DROP INDEX idx_SongId, DROP COLUMN SongId');
$r = duplicateSongMergeExecute($db, 'BB-6', 'AA-6', false, 7001);
chk('a merge still works', $r['ok'], json_encode($r));

echo "\nbefore the database cards are run\n";
$db->query('SET FOREIGN_KEY_CHECKS = 0');
foreach (['tblSongUsageEvents', 'tblSongCopyrightHolders', 'tblSongRoyaltyIds'] as $t) { $db->query("DROP TABLE {$t}"); }
$db->query('SET FOREIGN_KEY_CHECKS = 1');
$song('CC-2');
$r = duplicateSongMergeExecute($db, 'DD-1', 'CC-2', false, 7001);
chk('a merge still works', $r['ok'], json_encode($r));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
