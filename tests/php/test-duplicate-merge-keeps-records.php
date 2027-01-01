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
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2520_records');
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
    array_map(static fn($x) => array_map(static fn($v) => $v === null ? null : (string)$v, $x), $all("SELECT SongId, PublisherId, Note, ValidFrom, SortOrder FROM tblSongCopyrightHolders WHERE SongId = 'BB-1' ORDER BY PublisherId")));
$is('the clashing holder rows stay on the hidden copy', [['1'], ['2']], array_map(static fn($x) => array_map('strval', $x), $all("SELECT PublisherId FROM tblSongCopyrightHolders WHERE SongId = 'AA-1' ORDER BY PublisherId")));
$is('royalty numbers: the kept one wins, the others move', [['BB-1', 'HFA', 'H-1', null], ['BB-1', 'MCPS', 'M-same', 'removed note'], ['BB-1', 'PRS', 'P-kept', null]],
    $all("SELECT SongId, Authority, AuthorityId, Note FROM tblSongRoyaltyIds WHERE SongId = 'BB-1' ORDER BY Authority"));
$is('the clashing numbers stay on the hidden copy', [['MCPS'], ['PRS']], $all("SELECT Authority FROM tblSongRoyaltyIds WHERE SongId = 'AA-1' ORDER BY Authority"));
$is('requests still name a song', [['add it', null, 'BB-1'], ['fix it', 'BB-1', null]], $all('SELECT Title, SongId, ResolvedSongId FROM tblSongRequests ORDER BY Title'));
$log = (string)($all("SELECT Details FROM tblActivityLog WHERE Action = 'song.merge_not_kept'")[0][0] ?? '');
chk('what could not be kept is in the activity log', str_contains($log, 'P-removed') && str_contains($log, 'removed differs'), $log);

echo "\nthe kept song had no holders\n";
$song('CC-1'); $song('DD-1');
$db->query("INSERT INTO tblSongCopyrightHolders (SongId, PublisherId, Role) VALUES ('CC-1', 3, 'holder')");
$r = duplicateSongMergeExecute($db, 'DD-1', 'CC-1', false, 7001);
chk('merged', $r['ok'], json_encode($r));
$is('it takes the holder, and its name', [['Three', '3']], array_map(static fn($x) => array_map('strval', $x), $all("SELECT CopyrightHolder, CopyrightHolderId FROM tblSongs WHERE SongId = 'DD-1'")));

echo "\nthe smaller records\n";
$song('AA-3'); $song('BB-3');
$db->query("INSERT INTO tblPresentationThemes (Id, Name) VALUES (1, 'one'), (2, 'two')");
$db->query("INSERT INTO tblPresentationThemeAssignments (ThemeId, AssignmentScope, SongId, DisplayRole) VALUES (1, 'song', 'AA-3', 'main'), (2, 'song', 'BB-3', 'main'), (1, 'song', 'AA-3', 'stage')");
$db->query("INSERT INTO tblSongScriptureRefs (SongId, Book, Chapter, VerseStart) VALUES ('AA-3', 'PSA', 23, 1), ('BB-3', 'PSA', 23, 1), ('AA-3', 'JHN', 3, 16)");
$comp = (int)$all("SELECT Id FROM tblSongComponents WHERE SongId = 'AA-3'")[0][0];
$db->query("INSERT INTO tblSongPresentationCues (SongId, ArrangementName, SortOrder, TriggerSeconds, ComponentId) VALUES ('AA-3', '', 0, 1, NULL), ('BB-3', '', 0, 9, NULL), ('AA-3', 'Sunday', 0, 2, {$comp})");
$db->query("INSERT INTO tblSongIdentityMap (SongId, SpotifyTrackId) VALUES ('AA-3', 'sp1')");
$db->query("INSERT INTO tblLyricsConflicts (GroupId, SongId, IncomingSource, ConflictType, DescriptionText, ExistingData, IncomingData) VALUES (1, 'AA-3', 'x', 'y', 'z', '{}', '{}')");
$db->query("INSERT INTO tblIaImportCandidates (Identifier, SongbookAbbr, RunSha, SegmentIndex, SegmentFingerprint, Verdict, BestSongId) VALUES ('i', 'AA', 'r', 0, 'f', 'match', 'AA-3')");
$db->query("INSERT INTO tblLiveFollowSessions (SessionCode, CurrentSongId, StateRevision, LastHeartbeatAt, HostUserId, StartedAt) VALUES ('ABCDEF', 'AA-3', 4, UTC_TIMESTAMP(), 7001, UTC_TIMESTAMP())");
$db->query("INSERT INTO tblContentRestrictions (EntityType, EntityId, RestrictionType, Effect) VALUES ('song', 'AA-3', 'require_licence', 'allow'), ('song', 'AA-3', 'block_platform', 'deny')");
/* A second set of words only the removed song has, waiting for review. */
$db->query("INSERT INTO tblLyrics (SongId, Source) VALUES ('AA-3', 'other')");
$other = (int)$db->insert_id;
$db->query("INSERT INTO tblLyricLines (LyricsId, LineText, SortOrder) VALUES ({$other}, 'word1', 0)");
$db->query("INSERT INTO tblLyricsReviewQueue (LyricsId, SongId, Source) VALUES ({$other}, 'AA-3', 'other')");
$r = duplicateSongMergeExecute($db, 'BB-3', 'AA-3', false, 7001, true, true);
chk('merged', $r['ok'], json_encode($r));
$is('theme choices: the kept one wins and the clash stays on the hidden copy, the other moves', [['BB-3', '1', 'stage'], ['BB-3', '2', 'main'], ['AA-3', '1', 'main']], array_map(static fn($x) => array_map('strval', $x), $all('SELECT SongId, ThemeId, DisplayRole FROM tblPresentationThemeAssignments ORDER BY SongId DESC, ThemeId')));
$is('Bible references move; a repeat stays on the hidden copy', [['AA-3', 'PSA'], ['BB-3', 'JHN'], ['BB-3', 'PSA']], $all('SELECT SongId, Book FROM tblSongScriptureRefs ORDER BY SongId, Book'));
$is('slide timings: the kept timeline stays, a differently named one moves, the clash stays on the hidden copy', [['AA-3', '', '1.0000'], ['BB-3', '', '9.0000'], ['BB-3', 'Sunday', '2.0000']], $all('SELECT SongId, ArrangementName, TriggerSeconds FROM tblSongPresentationCues ORDER BY SongId, ArrangementName'));
foreach (['tblSongIdentityMap' => 'SongId', 'tblLyricsConflicts' => 'SongId', 'tblIaImportCandidates' => 'BestSongId', 'tblLyricsReviewQueue' => 'SongId'] as $t => $c) {
    $is("{$t} moved", [['BB-3']], $all("SELECT {$c} FROM {$t}"));
}
$is('a live service shows the kept song, with a new revision', [['BB-3', '5']], array_map(static fn($x) => array_map('strval', $x), $all('SELECT CurrentSongId, StateRevision FROM tblLiveFollowSessions')));
$is('rules that restrict are copied, so restoring the hidden copy does not open it', [['AA-3', 'block_platform'], ['AA-3', 'require_licence'], ['BB-3', 'block_platform'], ['BB-3', 'require_licence']], $all('SELECT EntityId, RestrictionType FROM tblContentRestrictions ORDER BY EntityId, RestrictionType'));

echo "\nthe CCLI number the report needs (the kept song has none)\n";
$song('AA-4'); $song('BB-4'); $song('AA-5'); $song('BB-5');
$db->query("UPDATE tblSongs SET Ccli = '123456' WHERE SongId = 'AA-4'");
$db->query("UPDATE tblSongs SET Ccli = '999' WHERE SongId = 'AA-5'");
$db->query("UPDATE tblSongs SET Ccli = '555' WHERE SongId = 'BB-5'");
$db->query("INSERT INTO tblSongUsageEvents (SongId, UsedAt, UsageContext, Quantity) VALUES ('AA-4', '2026-05-01', 'printed', 7)");
require_once $web . '/includes/ccli_report.php';
$r = duplicateSongMergeExecute($db, 'BB-4', 'AA-4', false, 7001);
chk('merged', $r['ok'], json_encode($r));
$is('the kept song takes the number', [['123456']], $all("SELECT Ccli FROM tblSongs WHERE SongId = 'BB-4'"));
$report = array_column(ccliReportSystemRows($db, '2026-05-01', '2026-05-02', false), 'printed_copies', 'song_id');
$is('the CCLI report still counts the copies', 7, (int)($report['BB-4'] ?? -1));
$is('history: a copy from before the change and one from after', [['before-merge', ''], ['merge', '123456']],
    $all("SELECT Action, JSON_UNQUOTE(JSON_EXTRACT(NewData, '$.song.Ccli')) FROM tblSongRevisions WHERE SongId = 'BB-4' ORDER BY Id"));
$r = duplicateSongMergeExecute($db, 'BB-5', 'AA-5', false, 7001);
chk('merged', $r['ok'], json_encode($r));
$is('two numbers: the kept one stays', [['555']], $all("SELECT Ccli FROM tblSongs WHERE SongId = 'BB-5'"));
$log = (string)($all("SELECT Details FROM tblActivityLog WHERE Action = 'song.merge_not_kept' AND EntityId = 'BB-5'")[0][0] ?? '');
chk('the other number is in the activity log', str_contains($log, '999'), $log);

echo "\ndropped theme choices and Bible references are written down\n";
$song('AA-6'); $song('BB-6');
$db->query("INSERT INTO tblPresentationThemeAssignments (ThemeId, AssignmentScope, SongId, DisplayRole, Priority) VALUES (1, 'song', 'AA-6', 'main', 41), (1, 'song', 'BB-6', 'main', 0)");
$db->query("INSERT INTO tblSongScriptureRefs (SongId, Book, Chapter, VerseStart, Source) VALUES ('AA-6', 'ROM', 8, 1, 'hymnary'), ('BB-6', 'ROM', 8, 1, 'manual')");
$r = duplicateSongMergeExecute($db, 'BB-6', 'AA-6', false, 7001);
chk('merged', $r['ok'], json_encode($r));
$log = (string)($all("SELECT Details FROM tblActivityLog WHERE Action = 'song.merge_not_kept' AND EntityId = 'BB-6'")[0][0] ?? '');
chk('the dropped theme choice is logged', str_contains($log, 'tblPresentationThemeAssignments') && str_contains($log, '41'), $log);
chk('the dropped Bible reference is logged', str_contains($log, 'hymnary'), $log);

echo "\naccess rules with exceptions: nothing is merged\n";
$n = 10;
foreach ([
    'a block and an exception' => [['block_platform', 'PWA', 'deny', 0], ['block_user', '7001', 'allow', 10]],
    'a licence rule and an exception' => [['require_licence', 'ccli', 'deny', 0], ['block_user', '7001', 'allow', 10]],
    'an exception spelt another way' => [['block_platform', 'PWA', 'deny', 0], ['block_user', '7001', 'DENY', 10]],
] as $label => $set) {
    $n++; $from = "AA-{$n}"; $to = "BB-{$n}"; $song($from); $song($to);
    foreach ($set as [$type, $target, $effect, $priority]) {
        $db->query("INSERT INTO tblContentRestrictions (EntityType, EntityId, RestrictionType, TargetId, Effect, Priority) VALUES ('song', '{$from}', '{$type}', '{$target}', '{$effect}', {$priority})");
    }
    $before = $all("SELECT * FROM tblContentRestrictions ORDER BY Id");
    $r = duplicateSongMergeExecute($db, $to, $from, false, 7001);
    chk("{$label}: refused", !$r['ok'] && ($r['status'] ?? 0) === 409 && ($r['reason'] ?? '') === 'access_rules', json_encode($r));
    chk("{$label}: the message names the rules", str_contains((string)($r['error'] ?? ''), $set[0][0]) && str_contains((string)($r['error'] ?? ''), $set[1][0]), (string)($r['error'] ?? ''));
    $is("{$label}: nothing changed", [2, true], [(int)$all("SELECT COUNT(*) FROM tblSongs WHERE SongId IN ('{$from}', '{$to}')")[0][0], $all("SELECT * FROM tblContentRestrictions ORDER BY Id") === $before]);
}
$song('AA-20'); $song('BB-20');
$db->query("INSERT INTO tblContentRestrictions (EntityType, EntityId, RestrictionType, TargetId, Effect) VALUES ('song', 'AA-20', 'block_user', '7001', 'allow')");
$r = duplicateSongMergeExecute($db, 'BB-20', 'AA-20', false, 7001);
chk('exceptions alone do not stop a merge', $r['ok'], json_encode($r));
$is('and stay behind', [['AA-20']], $all("SELECT EntityId FROM tblContentRestrictions WHERE EntityId IN ('AA-20', 'BB-20')"));

echo "\nan install without the newer columns\n";
$song('AA-21'); $song('BB-21');
$db->query('ALTER TABLE tblSongRequests DROP FOREIGN KEY fk_Requests_TargetSong');
$db->query('ALTER TABLE tblSongRequests DROP INDEX idx_SongId, DROP COLUMN SongId');
$db->query('ALTER TABLE tblLiveFollowSessions DROP COLUMN StateRevision');
$db->query("UPDATE tblLiveFollowSessions SET CurrentSongId = 'AA-21'");
$r = duplicateSongMergeExecute($db, 'BB-21', 'AA-21', false, 7001);
chk('a merge still works', $r['ok'], json_encode($r));
$is('the live service still follows', [['BB-21']], $all('SELECT CurrentSongId FROM tblLiveFollowSessions'));

echo "\nbefore the database cards are run\n";
$db->query('SET FOREIGN_KEY_CHECKS = 0');
foreach (['tblSongUsageEvents', 'tblSongCopyrightHolders', 'tblSongRoyaltyIds', 'tblLyricsConflicts', 'tblSongIdentityMap', 'tblIaImportCandidates',
    'tblLiveFollowSessions', 'tblSongScriptureRefs', 'tblPresentationThemeAssignments', 'tblSongPresentationCues', 'tblContentRestrictions', 'tblLyricsReviewQueue'] as $t) { $db->query("DROP TABLE {$t}"); }
$db->query('SET FOREIGN_KEY_CHECKS = 1');
$song('CC-2');
$r = duplicateSongMergeExecute($db, 'DD-1', 'CC-2', false, 7001);
chk('a merge still works', $r['ok'], json_encode($r));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
