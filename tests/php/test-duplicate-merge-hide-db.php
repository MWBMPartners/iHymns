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
require_once $web . '/includes/song_soft_delete.php';
require_once $web . '/includes/song_relocate.php';
require_once $web . '/includes/songbook_maintenance.php';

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
$db->query('ALTER TABLE tblSongs RENAME COLUMN PublicId TO PublicIdAway');
$r = json_decode((string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --not-migrated 2>/dev/null'), true) ?: [];
$db->query('ALTER TABLE tblSongs RENAME COLUMN PublicIdAway TO PublicId');
chk('without public ids: refused, nothing hidden', ($r['status'] ?? 0) === 409 && ($r['reason'] ?? '') === 'not_migrated' && !$hidden('BBB-1'), json_encode($r));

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
$song('AAA-12', 'Iron kettle'); $song('BBB-12', 'Iron kettle');
$db->query("INSERT INTO tblLyrics (SongId, Source) VALUES ('AAA-12', 'applemusic-ttml')");
$lyrics = (int)$db->insert_id;
$db->query("INSERT INTO tblLyricLines (LyricsId, SortOrder, LineText) VALUES ({$lyrics}, 0, 'quite other words')");
$merge('AAA-12', 'BBB-12');
try { $r = $resolve(['songId' => 'BBB-12'], $text); } catch (\RuntimeException $e) { $r = ['error' => $e->getMessage()]; }
chk('the kept song had other words from this source: nothing is written over them', str_contains($r['error'] ?? '', 'merged into AAA-12'), json_encode($r));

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
/* A code set as the site sets it: the column and its row in the code store. */
$setCode = static function (string $id, string $isrc) use ($db): void {
    $db->query("UPDATE tblSongs SET Isrc = '{$isrc}' WHERE SongId = '{$id}'");
    songExternalIdMirrorIsrc($db, $id, $isrc);
};
foreach (['kept first' => ['AAA-7', 'BBB-7', 'GBAAA2600007'], 'hidden first' => ['BBB-8', 'AAA-8', 'GBAAA2600008']] as $order => [$k, $d, $code]) {
    $title = "Slate {$code}";
    $song($k, $title); $song($d, $title);
    $version($k, 'the kept words'); $version($d, 'the copy words');
    $setCode($k, $code);
    $setCode($d, $code);
    $merge($k, $d);
    chk("{$order}: the kept song still has the code after the merge", $one("SELECT Isrc FROM tblSongs WHERE SongId = '{$k}'") === $code);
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

/* Words sent again, written the way the API writes them, and then read back from the kept song. */
$ttml = static fn(array $lines): string => '<tt xmlns="http://www.w3.org/ns/ttml"><body><div>'
    . implode('', array_map(static fn(string $l): string => '<p>' . htmlspecialchars($l, ENT_XML1) . '</p>', $lines)) . '</div></body></tt>';
$deliver = static function (array $p, array $lines) use ($db, $ttml): array {
    $p += ['source' => 'applemusic-ttml'];
    try {
        $r = lyricsIngest_resolveSong($db, $p, implode("\n", $lines));
        lyricsIngest_writeToDb($db, $r['songId'], lyricsIngest_parseTtml($ttml($lines)), ['source' => $p['source']]);
        return $r;
    } catch (\RuntimeException $e) { return ['error' => $e->getMessage()]; }
};
$stored = static fn(string $id): array => array_column($db->query("SELECT l.LineText FROM tblLyrics y JOIN tblLyricLines l ON l.LyricsId = y.Id
    WHERE y.SongId = '{$id}' AND y.Source = 'applemusic-ttml' ORDER BY l.SortOrder, l.Id")->fetch_all(MYSQLI_ASSOC), 'LineText');
$refused = static fn(array $r, string $kept): bool => str_contains($r['error'] ?? '', 'merged into ' . $kept);
$accepted = static fn(array $r, string $kept, array $lines): bool => ($r['songId'] ?? '') === $kept && $stored($kept) === $lines;
$n = 0;
/* Two songs, the first kept; each order of ids. Each line list is that song's words from the source (null = none). */
$two = static function (bool $keptFirst, ?array $kw, ?array $dw) use ($song, $version, $deliver, &$n): array {
    $n++;
    $ids = $keptFirst ? ["EAA-{$n}", "EBB-{$n}"] : ["EBB-{$n}", "EAA-{$n}"];
    foreach ($ids as $i => $id) {
        $song($id, "Quartz number {$n}");
        $words = $i === 0 ? $kw : $dw;
        if ($words !== null) { $deliver(['songId' => $id], $words); }
    }
    return $ids;
};
/* Where a merge keeps what it saw about a copy's words (D-243). */
$mark = static fn(string $id): string => 'mw:' . $one("SELECT PublicId FROM tblSongs WHERE SongId = '{$id}'");
$mine = ['the kept words'];
$theirs = ['the copy words'];
$same = ['words on both'];
foreach (['kept first' => true, 'hidden first' => false] as $order => $first) {
    /* B1: the copy's second code is only in the code store, and moves to the kept song. */
    [$k, $d] = $two($first, $mine, $theirs);
    $extra = 'GBBBB26' . str_pad((string)$n, 5, '0', STR_PAD_LEFT);
    $db->query("INSERT INTO tblSongExternalIds (SongId, IdScope, IdType, IdValue) VALUES ('{$d}', 'recording', 'isrc', '{$extra}')");
    $merge($k, $d);
    chk("B1 {$order}: the code moved to the kept song", $one("SELECT SongId FROM tblSongExternalIds WHERE IdValue = '{$extra}'") === $k);
    $r = $deliver(['isrc' => $extra], $theirs);
    chk("B1 {$order}: the copy's words, sent by its code, are refused", $refused($r, $k) && $stored($k) === $mine, json_encode([$r, $stored($k)]));
    $r = $deliver(['isrc' => $extra], ['the copy words corrected']);
    chk("B1 {$order}: and so is a correction of them", $refused($r, $k) && $stored($k) === $mine, json_encode([$r, $stored($k)]));

    /* B2: the same words on both: corrections go on being accepted. */
    [$k, $d] = $two($first, $same, $same);
    $code = 'GBCCC26' . str_pad((string)$n, 5, '0', STR_PAD_LEFT);
    $setCode($k, $code);
    $setCode($d, $code);
    $merge($k, $d);
    foreach ([1, 2, 3] as $i) {
        $lines = ["correction {$i} of the words"];
        foreach (['code' => ['isrc' => $code], 'the copy\'s id' => ['songId' => $d]] as $how => $p) {
            $r = $deliver($p, $lines);
            chk("B2 {$order}: correction {$i} by {$how} is accepted", $accepted($r, $k, $lines), json_encode([$r, $stored($k)]));
        }
    }

    /* The kept song had no words from the source: the copy's moved to it. */
    [$k, $d] = $two($first, null, $theirs);
    $code = 'GBDDD26' . str_pad((string)$n, 5, '0', STR_PAD_LEFT);
    $setCode($d, $code);
    $merge($k, $d);
    foreach ([['isrc' => $code], ['isrc' => $code], ['songId' => $d], ['songId' => $d]] as $i => $p) {
        $lines = ["moved words, correction {$i}"];
        $r = $deliver($p, $lines);
        chk("{$order}, words moved: correction {$i} is accepted", $accepted($r, $k, $lines), json_encode([$r, $stored($k)]));
    }

    /* Different words. */
    [$k, $d] = $two($first, $mine, $theirs);
    $code = 'GBEEE26' . str_pad((string)$n, 5, '0', STR_PAD_LEFT);
    $setCode($k, $code);
    $setCode($d, $code);
    $merge($k, $d);
    $r = $deliver(['isrc' => $code], $mine);
    chk("{$order}, different words: the kept song's own are accepted", $accepted($r, $k, $mine), json_encode($r));
    $r = $deliver(['isrc' => $code], ['a correction by code']);
    chk("{$order}, different words: a correction by code is refused", $refused($r, $k) && $stored($k) === $mine, json_encode([$r, $stored($k)]));
    $r = $deliver(['songId' => $k], ['a correction by the kept id']);
    chk("{$order}, different words: a correction by the kept id is accepted", $accepted($r, $k, ['a correction by the kept id']), json_encode($r));

    /* Restored, made the same and merged again: a new answer is recorded. */
    songRestore($db, $d, 1);
    $deliver(['songId' => $d], $same);
    $deliver(['songId' => $k], $same);
    $merge($k, $d);
    $r = $deliver(['songId' => $d], ['corrected after the second merge']);
    chk("{$order}, merged again with the same words: accepted", $accepted($r, $k, ['corrected after the second merge']), json_encode($r));

    /* A mark that cannot be read: not known, so refused. */
    [$k, $d] = $two($first, $same, $same);
    $merge($k, $d);
    $db->query("UPDATE tblSongRedirects SET Note = '' WHERE OldSongId = '{$mark($d)}'");
    $r = $deliver(['songId' => $d], ['a correction with no note']);
    chk("{$order}, unreadable mark: refused", $refused($r, $k) && $stored($k) === $same, json_encode([$r, $stored($k)]));
}

/* Chains: A into B, then B into C. */
$chain = static function (array $a, array $b, array $c) use ($two, $song, $deliver, $merge, &$n): array {
    [$sb, $sa] = $two(true, $b, $a);
    $sc = "ECC-{$n}";
    $song($sc, "Quartz number {$n}");
    $deliver(['songId' => $sc], $c);
    $merge($sb, $sa);
    $merge($sc, $sb);
    return [$sa, $sb, $sc];
};
[$a, $b, $c] = $chain($same, $same, $same);
$r = $deliver(['songId' => $a], ['chain correction']);
chk('chain, same then same: accepted', $accepted($r, $c, ['chain correction']), json_encode($r));
foreach (['same then different' => [$same, $same, $mine], 'different then same' => [$theirs, $mine, $mine]] as $how => [$wa, $wb, $wc]) {
    [$a, $b, $c] = $chain($wa, $wb, $wc);
    $r = $deliver(['songId' => $a], ['chain correction']);
    chk("chain, {$how}: refused for the first", $refused($r, $c) && $stored($c) === $wc, json_encode([$r, $stored($c)]));
}
[$a, $b, $c] = $chain($same, $same, $same);
songPurge($db, $b, 1, null);
$r = $deliver(['songId' => $a], ['correction after a purge']);
chk('purging the middle of a chain of the same words: accepted for the first', $accepted($r, $c, ['correction after a purge']), json_encode([$r, $stored($c)]));

/* Too many sources to name in the note: every source counts. */
[$k, $d] = $two(true, null, null);
foreach (['x', 'y', 'z'] as $l) {
    $name = str_repeat($l, 90);
    $db->query("INSERT INTO tblLyrics (SongId, Source) VALUES ('{$k}', '{$name}')");
    $db->query("INSERT INTO tblLyricLines (LyricsId, SortOrder, LineText) VALUES ({$db->insert_id}, 0, 'long source words')");
}
$merge($k, $d);
$note = (string)$one("SELECT Note FROM tblSongRedirects WHERE OldSongId = '{$mark($d)}'");
chk('a note too long for the column is stored as every source', $note === '{"id":"' . $d . '","words":"*","none":"*"}' && strlen($note) <= 255, $note);

/* D-243 — the mark is kept with the kept song, so nothing done to the copy can lose it.
   Each case has books of its own, so a rename touches only its songs. */
$m = 0;
$pair = static function (?array $kw, ?array $dw) use ($song, $deliver, $setCode, &$m): array {
    $m++;
    $tag = chr(65 + intdiv($m, 26)) . chr(65 + $m % 26);
    [$k, $d] = ["K{$tag}-1", "D{$tag}-1"];
    $code = 'GBFFF26' . str_pad((string)$m, 5, '0', STR_PAD_LEFT);
    foreach ([[$k, $kw], [$d, $dw]] as [$id, $words]) {
        $song($id, "Marble {$tag}");
        if ($words !== null) { $deliver(['songId' => $id], $words); }
        $setCode($id, $code);
    }
    return [$k, $d, $code, $tag];
};
/* The statements the songbooks page runs when a book is renamed. */
$renameBook = static function (string $old, string $new) use ($db): void {
    $db->query("UPDATE tblSongbooks SET Abbreviation = '{$new}' WHERE Abbreviation = '{$old}'");
    $db->query("UPDATE tblSongs SET SongbookAbbr = '{$new}' WHERE SongbookAbbr = '{$old}'");
    $n = strlen($old) + 1;
    $db->query("UPDATE tblSongs SET SongId = CONCAT('{$new}-', SUBSTRING(SongId, {$n} + 1)) WHERE SongbookAbbr = '{$new}' AND SongId LIKE '{$old}-%'");
};
$newBook = static fn(string $abbr) => $db->query("INSERT INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('{$abbr}', '{$abbr}', 1, 0)");
/* Each does something to the merged pair and returns [kept song, the copy's number now, or null]. */
$done = [
    'the copy\'s book renamed' => static function (string $k, string $d, string $tag) use ($renameBook): array {
        $renameBook("D{$tag}", "R{$tag}");
        return [$k, "R{$tag}-1"];
    },
    'the copy re-numbered by the prefix fix' => static function (string $k, string $d, string $tag) use ($db, $newBook): array {
        $newBook("F{$tag}");
        $db->query("UPDATE tblSongs SET SongbookAbbr = 'F{$tag}' WHERE SongId = '{$d}'");
        $r = songIdPrefixProbeAndFixup($db);
        chk('the prefix fix ran', $r['rewritten'] === 1, json_encode($r));
        return [$k, "F{$tag}-1"];
    },
    'the kept song\'s book renamed' => static function (string $k, string $d, string $tag) use ($renameBook): array {
        $renameBook("K{$tag}", "N{$tag}");
        return ["N{$tag}-1", $d];
    },
    'the copy moved' => static function (string $k, string $d, string $tag) use ($db, $newBook): array {
        $newBook("M{$tag}");
        $db->begin_transaction();
        $to = songRelocate($db, $d, "M{$tag}", 1)['songId'];
        $db->commit();
        return [$k, $to];
    },
    'the copy purged' => static function (string $k, string $d) use ($db): array {
        songPurge($db, $d, 1, null);
        return [$k, null];
    },
    'the copy purged to the removed page' => static function (string $k, string $d) use ($db): array {
        songPurge($db, $d, 1, '');
        return [$k, null];
    },
];
foreach ($done as $what => $do) {
    foreach (['different words' => [$mine, $theirs], 'same words' => [$same, $same]] as $how => [$kw, $dw]) {
        [$k, $d, $code, $tag] = $pair($kw, $dw);
        $r = $merge($k, $d);
        [$k2, $d2] = $do($k, $d, $tag);
        $copyHad = $d2 === null ? null : $stored($d2);
        if ($how === 'different words') {
            $r = $deliver(['isrc' => $code], ['a later correction']);
            chk("{$what}, {$how}: refused by code", $refused($r, $k2) && $stored($k2) === $kw, json_encode([$r, $stored($k2)]));
        } else {
            foreach ([1, 2] as $i) {
                $r = $deliver(['isrc' => $code], ["later correction {$i}"]);
                chk("{$what}, {$how}: correction {$i} accepted by code", $accepted($r, $k2, ["later correction {$i}"]), json_encode([$r, $stored($k2)]));
            }
        }
        if ($d2 !== null && $d2 !== $d) {
            $r = $deliver(['songId' => $d2], ['sent to the new number']);
            $ok = $how === 'different words' ? $refused($r, $k2) && $stored($k2) === $kw : $accepted($r, $k2, ['sent to the new number']);
            chk("{$what}, {$how}: words sent to the new number", $ok && $stored($d2) === $copyHad, json_encode([$r, $stored($k2), $stored($d2)]));
        }
    }
}

/* After a rename: where it went, purge, and restore. */
$renamed = static function () use ($pair, $merge, $renameBook, $same): array {
    [$k, $d, , $tag] = $pair($same, $same);
    $merge($k, $d);
    $renameBook("D{$tag}", "R{$tag}");
    return [$k, $d, "R{$tag}-1"];
};
[$k, $d, $d2] = $renamed();
chk('renamed copy: the kept song is still known', songMergedInto($db, $d2) === $k, (string)songMergedInto($db, $d2));
$r = songPurge($db, $d2, 1, null);
chk('renamed copy, purged with no choice: the new number opens the kept song', $r['ok'] && $leadsTo($d2) === $k && $leadsTo($d) === $k, json_encode([$r, $leadsTo($d2)]));
[$k, $d, $d2] = $renamed();
$pub = (string)$one("SELECT PublicId FROM tblSongs WHERE SongId = '{$d2}'");
$r = songRestore($db, $d2, 1);
chk('renamed copy, restored: old number, new number and public id all open it', $r['ok'] && ($r['mergedInto'] ?? '') === $k && !$hidden($d2)
    && $leadsTo($d) === $d2 && $leadsTo($d2) === null && $leadsTo($pub) === null, json_encode([$r, $leadsTo($d), $leadsTo($d2), $leadsTo($pub)]));
chk('and its mark is gone', (int)$one("SELECT COUNT(*) FROM tblSongRedirects WHERE OldSongId = 'mw:{$pub}'") === 0);
[$k, $d, , $tag] = $pair($same, $same);
$merge($k, $d);
$newBook("M{$tag}");
$db->begin_transaction();
$d2 = songRelocate($db, $d, "M{$tag}", 1)['songId'];
$db->commit();
chk('moved copy: its old address opens the kept song', $leadsTo($d) === $k && $leadsTo($d2) === $k, json_encode([$leadsTo($d), $leadsTo($d2)]));

/* The kept song itself purged to another song: what was seen no longer holds. */
[$k, $d, $code, $tag] = $pair($same, $same);
$merge($k, $d);
$other = "D{$tag}-2";
$song($other, 'Granite');
$deliver(['songId' => $other], $mine);
songSoftDelete($db, $k, 1, 'duplicate', '');
$r = songPurge($db, $k, 1, $other);
$r = $deliver(['songId' => $d], ['after the kept song was purged']);
chk('kept song purged to another song: refused', $refused($r, $other) && $stored($other) === $mine, json_encode([$r, $stored($other)]));

/* The song purged to never had the copy merged into it: its own corrections go on. */
$own = static function (string $target, string $what) use ($setCode, $deliver, $stored, $accepted, &$n): void {
    $code = 'GBHHH26' . str_pad((string)++$n, 5, '0', STR_PAD_LEFT);
    $setCode($target, $code);
    $r = $deliver(['isrc' => $code], ['its own correction']);
    chk("{$what}: the target's own code is still accepted", $accepted($r, $target, ['its own correction']), json_encode([$r, $stored($target)]));
};
[$k, $d, , $tag] = $pair($same, $theirs);
$merge($k, $d);
$other = "D{$tag}-3";
$song($other, 'Basalt');
$deliver(['songId' => $other], $mine);
songSoftDelete($db, $k, 1, 'duplicate', '');
songPurge($db, $k, 1, $other);
$own($other, 'kept song purged to another song');
[$a, $b, $c] = $chain($theirs, $same, $same);
$song('ECC-901', 'Quartz apart');
$deliver(['songId' => 'ECC-901'], $mine);
songPurge($db, $b, 1, 'ECC-901');
$own('ECC-901', 'chain, middle purged to another song');

/* A into B into C: the middle one purged. */
$middle = static function (array $wa, array $wb, array $wc, ?string $to) use ($chain, $db, $deliver): array {
    [$a, $b, $c] = $chain($wa, $wb, $wc);
    songPurge($db, $b, 1, $to);
    return [$a, $c];
};
foreach (['same then different' => [$same, $same, $mine], 'different then same' => [$theirs, $mine, $mine]] as $how => [$wa, $wb, $wc]) {
    [$a, $c] = $middle($wa, $wb, $wc, null);
    $r = $deliver(['songId' => $a], ['after the purge']);
    chk("chain, {$how}, middle purged: refused for the first", $refused($r, $c) && $stored($c) === $wc, json_encode([$r, $stored($c)]));
}
$song('ECC-900', 'Quartz other');
$deliver(['songId' => 'ECC-900'], $mine);
[$a, $c] = $middle($same, $same, $same, 'ECC-900');
$r = $deliver(['songId' => $a], ['after the purge']);
chk('chain, middle purged to another song: refused for the first', $refused($r, 'ECC-900') && $stored('ECC-900') === $mine, json_encode([$r, $stored('ECC-900')]));

/* A differs from B, B is the same as C, and the send carries A's code. */
$codeChain = static function (array $wa, array $wb, array $wc) use ($pair, $merge, $song, $deliver, $setCode): array {
    [$b, $a, $code, $tag] = $pair($wb, $wa);
    $c = "C{$tag}-1";
    $song($c, "Marble {$tag}");
    $deliver(['songId' => $c], $wc);
    $merge($b, $a);
    $merge($c, $b);
    return [$c, $code];
};
[$c, $code] = $codeChain($theirs, $same, $same);
$r = $deliver(['isrc' => $code], ['by the first code']);
chk('chain, different then same: refused by code', $refused($r, $c) && $stored($c) === $same, json_encode([$r, $stored($c)]));
[$c, $code] = $codeChain($same, $same, $same);
$r = $deliver(['isrc' => $code], ['by the first code']);
chk('chain, same then same: accepted by code', $accepted($r, $c, ['by the first code']), json_encode($r));

/* The copy had no words from the sender: its own number cannot be followed, a code can (#2573). */
[$k, $d, $code] = $pair($mine, null);
$merge($k, $d);
$r = $deliver(['songId' => $d], ['sent to the copy']);
chk('the copy had no words from the sender: by its number, refused', $refused($r, $k) && $stored($k) === $mine, json_encode([$r, $stored($k)]));
$r = $deliver(['isrc' => $code], ['sent by code']);
chk('the copy had no words from the sender: by code, accepted', $accepted($r, $k, ['sent by code']), json_encode($r));

/* A merged copy with no mark (merged by an unreleased build) counts as "differs". */
[$k, $d, $code] = $pair($same, $same);
$merge($k, $d);
$db->query("DELETE FROM tblSongRedirects WHERE OldSongId = '{$mark($d)}'");
foreach (['its number' => ['songId' => $d], 'code' => ['isrc' => $code]] as $how => $p) {
    $r = $deliver($p, ['a correction with no mark']);
    chk("merged copy with no mark, by {$how}: refused", $refused($r, $k) && $stored($k) === $same, json_encode([$r, $stored($k)]));
}
/* An old merge, which deleted the copy, must go on accepting corrections. */
[$k, $d, $code] = $pair($same, null);
$db->query("DELETE FROM tblSongs WHERE SongId = '{$d}'");
songRedirectWrite($db, $d, $k, 'merge', 1);
songRedirectWrite($db, 'OLDPUBID01', $k, 'merge', 1);
$r = $deliver(['isrc' => $code], ['a correction after an old merge']);
chk('an old merge whose copy is gone: accepted', $accepted($r, $k, ['a correction after an old merge']), json_encode($r));

/* A copy with no public id is given one, and a 16-character one fits. */
[$k, $d] = $pair($mine, $theirs);
$db->query("UPDATE tblSongs SET PublicId = NULL WHERE SongId = '{$d}'");
$r = $merge($k, $d);
$pub = (string)$one("SELECT PublicId FROM tblSongs WHERE SongId = '{$d}'");
chk('a copy with no public id gets one, and its mark', $r['ok'] && $pub !== ''
    && $one("SELECT NewSongId FROM tblSongRedirects WHERE OldSongId = 'mw:{$pub}' AND Reason = 'merge-words'") === $k, json_encode([$r, $pub]));
[$k, $d] = $pair($mine, $theirs);
$db->query("UPDATE tblSongs SET PublicId = 'ABCDEFGHJKMNPQRS' WHERE SongId = '{$d}'");
$r = $merge($k, $d);
$r2 = $deliver(['songId' => $d], ['sixteen']);
chk('a 16-character public id works', $r['ok'] && $one("SELECT NewSongId FROM tblSongRedirects WHERE OldSongId = 'mw:ABCDEFGHJKMNPQRS'") === $k && $refused($r2, $k), json_encode([$r, $r2]));

$db->query('DROP DATABASE `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
