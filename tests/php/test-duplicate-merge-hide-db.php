<?php

/**
 * iHymns — a merged song is hidden, and everything that named it still works (#2508)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 * This software is proprietary.
 *
 * In simple words: after a merge the other copy is on the Deleted songs list, not
 * gone. This checks its old addresses, restoring it, purging it, words sent for it
 * again, and that a merge that cannot be finished changes nothing.
 *
 * Needs a database: IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=".
 *
 * Run from repo root: php tests/php/test-duplicate-merge-hide-db.php
 */

declare(strict_types=1);

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$dsn  = (string)getenv('IHYMNS_TEST_DSN');
if ($dsn === '') {
    echo "SKIP: IHYMNS_TEST_DSN is not set.\n";
    exit(0);
}
parse_str(str_replace(';', '&', $dsn), $c);
define('DB_HOST', $c['host'] ?? '127.0.0.1');
define('DB_PORT', (int)($c['port'] ?? 3306));
define('DB_NAME', 'ihymns_t2508_hide');
define('DB_USER', $c['user'] ?? 'root');
define('DB_PASS', $c['pass'] ?? '');
define('DB_CHARSET', 'utf8mb4');
$child = ($argv[1] ?? '') === '--not-migrated';
$_SERVER = ['HTTP_HOST' => 'example.test', 'SCRIPT_FILENAME' => 'test'] + $_SERVER;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
if (!$child) {
    $db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
    $db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}
$db->select_db(DB_NAME);
if (!$child) {
    $db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
    do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
}
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/lyric_lines_sync.php';
require_once $web . '/includes/duplicate_song_admin.php';
require_once $web . '/includes/song_redirects.php';
require_once $web . '/includes/lyrics_ingest.php';

if ($child) {
    $r = duplicateSongMergeExecute($db, 'AAA-1', 'BBB-1', false, null);
    echo json_encode($r);
    exit;
}

$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}
$one = static fn(string $sql): mixed => $db->query($sql)->fetch_row()[0] ?? null;
$db->query("INSERT INTO tblUsers (Id, Username, Role, DisplayName) VALUES (1, 'chk', 'global_admin', 'chk')");
$db->query("INSERT IGNORE INTO tblIlyricsIdSequence (EntityType, Prefix, NextValue) VALUES ('work', 'ILW', 1), ('musician', 'ILM', 1), ('tune', 'ILT', 1), ('publisher', 'ILP', 1)");

$words = ['one lantern by the door', 'two kettles on the floor', 'three ribbons in the rain'];
$song = static function (string $id, string $title = 'Wicker lantern', ?array $lines = null) use ($db, $words): void {
    [$book, $number] = explode('-', $id);
    $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('{$book}', '{$book}', 1, 0)");
    $db->query("INSERT INTO tblSongs (SongId, PublicId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', 'P{$book}{$number}xxxx', {$number}, '{$title}', '{$book}', 'en')");
    lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => $lines ?? $words]]);
};
$hidden = static fn(string $id): bool => (int)$one("SELECT IsDeleted FROM tblSongs WHERE SongId = '{$id}'") === 1;
$leadsTo = static fn(string $id): ?string => songRedirectResolve($db, $id)['target'];
$merge = static fn(string $a, string $b): array => duplicateSongMergeExecute($db, $a, $b, false, 1);

/* A site that cannot keep old addresses refuses, and hides nothing. Asked in a
   second process: the readiness answers are remembered per process. */
$song('AAA-1');
$song('BBB-1');
$db->query('RENAME TABLE tblSongRedirects TO tblSongRedirectsAway');
$r = json_decode((string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --not-migrated 2>/dev/null'), true) ?: [];
$db->query('RENAME TABLE tblSongRedirectsAway TO tblSongRedirects');
chk('without the redirects table: refused, nothing hidden', ($r['status'] ?? 0) === 409 && ($r['reason'] ?? '') === 'not_migrated' && !$hidden('BBB-1'), json_encode($r));

/* A failure after the copy is hidden undoes everything. */
$db->query("INSERT INTO tblUserFavorites (UserId, SongId) VALUES (1, 'BBB-1')");
$db->query("CREATE TRIGGER chk_fail BEFORE UPDATE ON tblSongbooks FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'chk'");
try { $r = $merge('AAA-1', 'BBB-1'); } catch (\Throwable $e) { $r = ['ok' => false, 'error' => $e->getMessage()]; }
$db->query('DROP TRIGGER chk_fail');
chk('a late failure: nothing hidden, nothing moved, no address forwarded', !$r['ok'] && !$hidden('BBB-1')
    && $one("SELECT SongId FROM tblUserFavorites WHERE UserId = 1") === 'BBB-1' && $leadsTo('BBB-1') === null, json_encode($r));

$threw = songSoftDelete($db, 'BBB-1', 1, 'merged', '');
chk('nobody can delete a song as "merged" by hand', !$threw['ok'] && $threw['status'] === 422 && !$hidden('BBB-1'), json_encode($threw));

/* Favourite themes are joined; the copy's own favourite row stays where the kept one has one. */
$db->query("UPDATE tblUserFavorites SET Tags = '[\"Easter\"]' WHERE UserId = 1");
$db->query("INSERT INTO tblUserFavorites (UserId, SongId, Tags) VALUES (1, 'AAA-1', '[\"Advent\"]')");
$db->query("UPDATE tblSongs SET LyricsPublicDomain = 1, LyricsPdConfirmedAt = UTC_TIMESTAMP(), LyricsPdConfirmedBy = 1 WHERE SongId = 'BBB-1'");
$r = $merge('AAA-1', 'BBB-1');
chk('merged and hidden', $r['ok'] && $hidden('BBB-1') && $one("SELECT DeletedReason FROM tblSongs WHERE SongId = 'BBB-1'") === 'merged', json_encode($r));
chk('the one favourite has both themes', json_decode((string)$one("SELECT Tags FROM tblUserFavorites WHERE SongId = 'AAA-1'"), true) === ['Advent', 'Easter']);
chk('the hidden copy is left out of favourites', $db->query('SELECT SongId FROM tblUserFavorites WHERE UserId = 1 AND ' . songNotMergedAwaySql($db))->fetch_all(MYSQLI_NUM) === [['AAA-1']]);
chk('old number and old public id lead to the kept song', $leadsTo('BBB-1') === 'AAA-1' && $leadsTo('PBBB1xxxx') === 'AAA-1', json_encode([$leadsTo('BBB-1'), $leadsTo('PBBB1xxxx')]));

/* Purge with no choice keeps the address; an empty choice gives the removed page. */
$r = songPurge($db, 'BBB-1', 1, null);
chk('purge with no choice: the address still opens the kept song', $r['ok'] && $leadsTo('BBB-1') === 'AAA-1', json_encode($r));
$song('AAA-2'); $song('BBB-2');
$merge('AAA-2', 'BBB-2');
$r = songPurge($db, 'BBB-2', 1, '');
chk('purge with an empty choice: the removed page', $r['ok'] && songRedirectResolve($db, 'BBB-2')['tombstone'] === true, json_encode([$r, songRedirectResolve($db, 'BBB-2')]));

/* A into B into C; restoring B makes A open B. */
$song('CHA-3'); $song('CHB-3'); $song('CHC-3');
$merge('CHB-3', 'CHA-3');
$db->query("INSERT INTO tblUserFavorites (UserId, SongId) VALUES (1, 'CHB-3')");
$merge('CHC-3', 'CHB-3');
chk('the oldest address follows two merges', $leadsTo('CHA-3') === 'CHC-3', (string)$leadsTo('CHA-3'));
$r = songRestore($db, 'CHB-3', 1);
chk('restore says where it went and what stayed there', $r['ok'] && ($r['mergedInto'] ?? '') === 'CHC-3' && ($r['stayedOnKept']['favourites'] ?? 0) === 1, json_encode($r));
chk('restored: its own addresses are its own again', !$hidden('CHB-3') && $leadsTo('CHB-3') === null && $leadsTo('PCHB3xxxx') === null);
chk('and the older address now opens it', $leadsTo('CHA-3') === 'CHB-3', (string)$leadsTo('CHA-3'));

/* Words sent again for a merged copy. */
$song('AAA-4', 'Copper kettle'); $song('BBB-4', 'Copper kettle');
$db->query("UPDATE tblSongs SET Isrc = 'GBAAA2600001' WHERE SongId = 'BBB-4'");
$merge('AAA-4', 'BBB-4');
$text = implode("\n", $words);
$resolve = static fn(array $p, string $t): array => lyricsIngest_resolveSong($db, $p, $t);
chk('sent by the old id: the kept song', $resolve(['songId' => 'BBB-4'], $text)['songId'] === 'AAA-4');
$db->query("UPDATE tblSongs SET Isrc = '' WHERE SongId = 'AAA-4'");
$db->query("UPDATE tblSongs SET Isrc = 'GBAAA2600001' WHERE SongId = 'BBB-4'");
chk('sent by a recording code still on the copy: the kept song', $resolve(['isrc' => 'GBAAA2600001'], $text)['songId'] === 'AAA-4');
$r = $resolve(['title' => 'Copper kettle'], $text);
chk('sent by title: the kept song, once', $r['songId'] === 'AAA-4' && $r['created'] === false, json_encode($r));
$db->query("INSERT INTO tblLyrics (SongId, Source) VALUES ('AAA-4', 'applemusic-ttml')");
$lyrics = (int)$db->insert_id;
$db->query("INSERT INTO tblLyricLines (LyricsId, SortOrder, LineText) VALUES ({$lyrics}, 0, 'quite other words')");
try { $r = $resolve(['songId' => 'BBB-4'], $text); } catch (\RuntimeException $e) { $r = ['error' => $e->getMessage()]; }
chk('the kept song has other words from this source: nothing is written over them', str_contains($r['error'] ?? '', 'merged'), json_encode($r));

/* A confirmation does not stay behind on a copy whose words left. */
$song('AAA-5', 'Tin whistle', []); $song('BBB-5', 'Tin whistle');
$db->query("UPDATE tblSongs SET LyricsPublicDomain = 1, LyricsPdConfirmedAt = UTC_TIMESTAMP(), LyricsPdConfirmedBy = 1 WHERE SongId = 'BBB-5'");
$merge('AAA-5', 'BBB-5');
chk('the hidden copy loses its confirmation when its words moved', $one("SELECT LyricsPdConfirmedAt FROM tblSongs WHERE SongId = 'BBB-5'") === null);

/* A note on a line that has no partner is kept, unlinked, and says where it was. */
$song('AAA-6'); $song('BBB-6', 'Wicker lantern', ['five pebbles in a row']);
$line = (int)$one("SELECT l.Id FROM tblLyricLines l JOIN tblLyrics y ON y.Id = l.LyricsId WHERE y.SongId = 'BBB-6'");
$db->query("INSERT INTO tblUserSongMarkup (UserId, SongId, Kind, StartLineId, Body) VALUES (1, 'BBB-6', 'note', {$line}, 'chk')");
duplicateSongMergeExecute($db, 'AAA-6', 'BBB-6', false, 1, true);
$mark = $db->query('SELECT SongId, StartLineId, MetaJson FROM tblUserSongMarkup')->fetch_assoc();
chk('the note is on the kept song, unlinked, with the old line recorded', $mark['SongId'] === 'AAA-6' && $mark['StartLineId'] === null
    && (json_decode((string)$mark['MetaJson'], true)['mergedFrom']['startLineId'] ?? 0) === $line, json_encode($mark));

/* A recording code shared by a merged copy and the song it went into, sent with each order of ids. */
$version = static function (string $id, string $line) use ($db): void {
    $db->query("INSERT INTO tblLyrics (SongId, Source) VALUES ('{$id}', 'applemusic-ttml')");
    $lyrics = (int)$db->insert_id;
    $db->query("INSERT INTO tblLyricLines (LyricsId, SortOrder, LineText) VALUES ({$lyrics}, 0, '{$line}')");
};
$count = static fn(): int => (int)$one('SELECT COUNT(*) FROM tblSongs');
$send = static function (array $p, string $t) use ($resolve): array {
    try { return $resolve($p + ['source' => 'applemusic-ttml'], $t); } catch (\RuntimeException $e) { return ['error' => $e->getMessage()]; }
};
foreach (['kept first' => ['AAA-7', 'BBB-7', 'GBAAA2600007'], 'hidden first' => ['BBB-8', 'AAA-8', 'GBAAA2600008']] as $order => [$k, $d, $code]) {
    $title = "Slate {$code}";
    $song($k, $title); $song($d, $title);
    $version($k, 'the kept words'); $version($d, 'the copy words');
    $db->query("UPDATE tblSongs SET Isrc = '{$code}' WHERE SongId IN ('{$k}', '{$d}')");
    $merge($k, $d);
    $n = $count();
    $r = $send(['isrc' => $code, 'title' => $title], 'the copy words corrected');
    chk("{$order}: corrected words of the copy are refused, no song made", str_contains($r['error'] ?? '', 'merged') && $count() === $n, json_encode($r));
    $r = $send(['isrc' => $code], 'the kept words');
    chk("{$order}: the kept song's own words still reach it", ($r['songId'] ?? '') === $k, json_encode($r));

    /* The code is on the hidden copy only. */
    $db->query("UPDATE tblSongs SET Isrc = '' WHERE SongId = '{$k}'");
    $db->query("DELETE FROM tblSongExternalIds WHERE SongId = '{$k}'");
    $r = $send(['isrc' => $code, 'title' => $title], 'the copy words corrected');
    chk("{$order}: code only on the copy, other words: refused, no song made", str_contains($r['error'] ?? '', 'merged') && $count() === $n, json_encode($r));
}
/* A visible song with the code is preferred to a merged copy that sorts first. */
$song('AAA-9', 'Brass bell'); $song('BBB-9', 'Brass bell'); $song('CCC-9', 'Brass bell two');
$db->query("UPDATE tblSongs SET Isrc = 'GBAAA2600009' WHERE SongId IN ('AAA-9', 'CCC-9')");
$merge('BBB-9', 'AAA-9');
$db->query("UPDATE tblSongs SET Isrc = '' WHERE SongId = 'BBB-9'");
$db->query("DELETE FROM tblSongExternalIds WHERE SongId = 'BBB-9'");
$r = $send(['isrc' => 'GBAAA2600009'], $text);
chk('a visible song with the code is used before a merged copy', ($r['songId'] ?? '') === 'CCC-9', json_encode($r));

/* A theme choice left on the hidden copy points at nothing that moved. */
$song('THM-1', 'Pewter cup', []); $song('THN-1', 'Pewter cup', []);
lyricLinesWriteComponents($db, 'THN-1', [['type' => 'verse', 'number' => 1, 'lines' => $words], ['type' => 'verse', 'number' => 2, 'lines' => []]]);
$empty = (int)$one("SELECT Id FROM tblSongComponents WHERE SongId = 'THN-1' ORDER BY SortOrder DESC, Id DESC LIMIT 1");
$db->query("INSERT INTO tblSongArrangements (SongId, Name, ComponentOrderJson) VALUES ('THN-1', 'Morning', '[0]')");
$order = (int)$db->insert_id;
$db->query("INSERT INTO tblPresentationThemes (Id, Name) VALUES (1, 'chk')");
$db->query("INSERT INTO tblPresentationThemeAssignments (ThemeId, AssignmentScope, SongId, ArrangementId, ComponentId) VALUES (1, 'component', 'THN-1', {$order}, {$empty})");
$r = $merge('THM-1', 'THN-1');
$row = $db->query('SELECT t.SongId, a.SongId AS ofOrder, c.SongId AS ofSection FROM tblPresentationThemeAssignments t
    LEFT JOIN tblSongArrangements a ON a.Id = t.ArrangementId LEFT JOIN tblSongComponents c ON c.Id = t.ComponentId')->fetch_assoc();
chk('theme merge went through', $r['ok'] === true, json_encode($r));
chk('the theme choice stays with its section and does not point at what moved', $row['SongId'] === 'THN-1'
    && $row['ofSection'] === 'THN-1' && $row['ofOrder'] !== 'THM-1', json_encode($row));

/* The kept song is not given a restriction it already has. */
$song('AAA-10', 'Willow gate'); $song('BBB-10', 'Willow gate');
foreach (['AAA-10', 'BBB-10'] as $id) {
    $db->query("INSERT INTO tblContentRestrictions (EntityType, EntityId, RestrictionType, Effect, Reason) VALUES ('song', '{$id}', 'require_licence', 'deny', '{$id}')");
}
$db->query("INSERT INTO tblContentRestrictions (EntityType, EntityId, RestrictionType, Effect, Priority) VALUES ('song', 'BBB-10', 'require_licence', 'deny', 5)");
$merge('AAA-10', 'BBB-10');
$have = $db->query("SELECT Priority FROM tblContentRestrictions WHERE EntityId = 'AAA-10' ORDER BY Priority")->fetch_all(MYSQLI_NUM);
chk('a rule the kept song already has is not added again; a different one is', array_column($have, 0) == [0, 5], json_encode($have));

$db->query('DROP DATABASE `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
