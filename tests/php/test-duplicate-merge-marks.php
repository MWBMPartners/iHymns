<?php

declare(strict_types=1);

/**
 * iHymns — notes, singing parts, rounds and word timings in a song merge (#2508)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: two copies of a made-up hymn are merged. Anything only the removed lines
 * carry (a note, who sings, a round, word timings) must be listed and asked about.
 *
 * DETAILED: a database built from schema.sql and duplicateSongMergeExecute().
 *
 * Without IHYMNS_TEST_DSN it prints SKIP loudly: NOT RUN.
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-duplicate-merge-marks.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
/* The last log line is written after the database is dropped, so it is kept in a file (#2497):
   not in the repository's own folder. Child runs reach this too. */
define('IHYMNS_DATA_SHARE_DIR', sys_get_temp_dir() . '/ihymns-dup-merge-marks-' . getmypid());
mkdir(IHYMNS_DATA_SHARE_DIR, 0700);
register_shutdown_function(static function (): void {
    @rmdir(IHYMNS_DATA_SHARE_DIR);
});
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2508_mmarks'); define('DB_CHARSET', 'utf8mb4'); define('DB_PREFIX', '');
$_SERVER = ['HTTP_HOST' => 'example.test', 'SCRIPT_FILENAME' => 'test'] + $_SERVER;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
$db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
$db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->select_db(DB_NAME);
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/lyric_lines_sync.php';
require_once $web . '/includes/duplicate_song_admin.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

$db->query("INSERT INTO tblUsers (Id, Username, Role, DisplayName) VALUES (1, 'chk', 'global_admin', 'chk')");
require_once $web . '/includes/duplicate_merge_music.php';
require_once $web . '/manage/includes/auth.php';

$one = static fn(string $sql): mixed => $db->query($sql)->fetch_row()[0] ?? null;
/* "There" means visible: a merged song stays, on the deleted list. */
$there = static fn(string $id): bool => (int)$one("SELECT COUNT(*) FROM tblSongs WHERE SongId = '{$id}' AND IsDeleted = 0") === 1;
$v1 = ['one lantern by the door', 'two kettles on the floor', 'three ribbons in the rain', 'four buttons on a chain'];
$v2 = ['five pebbles in a row', 'six candles burning low', 'seven sparrows on the wall', 'eight apples in the hall'];
$sec = static fn(array $lines, ?array $chords = null, string $type = 'verse', int $n = 1): array
    => ['type' => $type, 'number' => $n, 'lines' => $lines] + ($chords === null ? [] : ['chords' => $chords]);
$two = static fn(?array $a = null, ?array $b = null): array => [$sec($v1, $a), $sec($v2, $b, 'verse', 2)];
$chordsA = ['G', 'C D', null, null];
$chordsB = [null, null, 'Em', null];
$next = 0;
/* A kept song and a copy to remove, with the sections given. */
$pair = static function (array $kept, array $going) use ($db, &$next): array {
    $next++;
    $ids = ["AAA-{$next}", "BBB-{$next}"];
    foreach ($ids as $i => $id) {
        $book = substr($id, 0, 3);
        $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('{$book}', '{$book}', 1, 0)");
        $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$next}, 'Wicker lantern', '{$book}', 'en')");
        lyricLinesWriteComponents($db, $id, $i === 0 ? $kept : $going);
    }
    return $ids;
};
$lines = static fn(string $id): array => $db->query("SELECT l.Id, l.LineText, l.ChordsJson, l.Note, l.ComponentId FROM tblLyricLines l JOIN tblLyrics y ON y.Id = l.LyricsId
    WHERE y.SongId = '{$id}' AND y.Source = 'ihymns' ORDER BY l.SortOrder, l.Id")->fetch_all(MYSQLI_ASSOC);
$chordsOf = static fn(string $id): array => array_map(static fn($r) => $r['ChordsJson'] === null ? null : json_decode($r['ChordsJson']), $lines($id));
require_once __DIR__ . '/lib/duplicate_merge_answers.php';
$merge = static fn(string $a, string $b, bool $chordsOk = false, bool $differ = false, bool $wordsOk = false, ?array $yes = null): array
    => mergeAnswering($db, false, $a, $b, true, 1, $differ, $wordsOk, $yes, $chordsOk);
$asked = static fn(array $r): bool => !$r['ok'] && $r['status'] === 409 && ($r['reason'] ?? '') === 'chords_lost';


/* The kept copy ($a) and the one to remove ($b), word for word the same. */
$same = static fn(): array => $pair($two(), $two());
$line = static fn(string $song, string $text): int => (int)$one("SELECT l.Id FROM tblLyricLines l JOIN tblLyrics y ON y.Id = l.LyricsId
    WHERE y.SongId = '{$song}' AND l.LineText = '{$text}' ORDER BY l.Id LIMIT 1");
$version = static fn(int $lineId): int => (int)$one("SELECT LyricsId FROM tblLyricLines WHERE Id = {$lineId}");
$add = static function (string $table, array $row) use ($db): int {
    $cols = implode('`, `', array_keys($row));
    $vals = implode(', ', array_map(static fn($v) => $v === null ? 'NULL' : "'" . $db->real_escape_string((string)$v) . "'", $row));
    $db->query("INSERT INTO `{$table}` (`{$cols}`) VALUES ({$vals})");
    return (int)$db->insert_id;
};
$part = static function (int $lineId) use ($add, $version, $one): int {
    $ly = $version($lineId);
    return (int)($one("SELECT Id FROM tblVocalParts WHERE LyricsId = {$ly} AND Label = 'Deep voices'")
        ?? $add('tblVocalParts', ['LyricsId' => $ly, 'PartKind' => 'male', 'Label' => 'Deep voices']));
};
$marks = [
    'a presenter note' => [
        static fn(int $l) => $db->query("UPDATE tblLyricLines SET Note = 'softly' WHERE Id = {$l}"),
        "Presenter note: softly (on \"{$v1[0]}\")"],
    'a singing part' => [
        static fn(int $l) => $add('tblLyricLineVocalParts', ['LineId' => $l, 'VocalPartId' => $part($l), 'LyricsId' => $version($l)]),
        "Singing part: Deep voices (on \"{$v1[0]}\")"],
    'a part on some words' => [
        static fn(int $l) => $add('tblLyricLineVocalSpans', ['LineId' => $l, 'VocalPartId' => $part($l), 'LyricsId' => $version($l), 'StartOffset' => 0, 'EndOffset' => 3]),
        "Singing part: Deep voices on \"one\" (on \"{$v1[0]}\")"],
    'a round' => [
        static fn(int $l) => $add('tblLyricRounds', ['LyricsId' => $version($l), 'StartLineId' => $l, 'TimesThrough' => 3]),
        "Round: 3 times through, from \"{$v1[0]}\""],
    'word timings' => [
        static fn(int $l) => $add('tblLyricWords', ['LineId' => $l, 'WordText' => 'one', 'StartTimeMs' => 100, 'EndTimeMs' => 200]),
        'Word timings on 1 line'],
    'a part on one word' => [
        static function (int $l) use ($add, $part, $version): void {
            $w = $add('tblLyricWords', ['LineId' => $l, 'WordText' => 'one']);
            $add('tblLyricWordVocalParts', ['WordId' => $w, 'VocalPartId' => $part($l), 'LyricsId' => $version($l)]);
        },
        'Singing parts on 1 word'],
];
/* Does this song's shown version now carry the mark? */
$holds = static fn(string $song, string $entry): bool => in_array($entry, duplicateMergeExtrasLost(duplicateMergeLineExtras($db,
    array_map('intval', array_column($db->query("SELECT Id FROM tblLyrics WHERE SongId = '{$song}'")->fetch_all(MYSQLI_NUM), 0))), []), true);
/* The same words but for one more verse on the copy to remove: no line is certain. */
$differs = static fn(): array => $pair($two(), array_merge($two(), [$sec(['nine new words arrive here'], null, 'verse', 3)]));

foreach ($marks as $name => [$mark, $entry]) {
    [$a, $b] = $same();
    $mark($line($b, $v1[0]));
    $r = $merge($a, $b);
    chk("{$name} only on the removed copy, same words: copied to the kept song, not listed", $r['ok'] && !$there($b)
        && !in_array($entry, $r['leftOnRemoved'] ?? [], true) && $holds($a, $entry) && ($r['detailsCopied'] ?? []) !== [], json_encode($r));

    [$a, $b] = $differs();
    $mark($line($b, $v1[0]));
    $id = $line($b, $v1[0]);
    $r = $merge($a, $b, false, true);
    chk("{$name} only on the removed copy, words differ: listed, and the line stays on the hidden copy", $r['ok']
        && in_array($entry, $r['leftOnRemoved'] ?? [], true) && !$holds($a, $entry) && !$there($b) && $line($b, $v1[0]) === $id, json_encode($r));

    [$a, $b] = $same();
    $mark($line($a, $v1[0]));
    $mark($line($b, $v1[0]));
    $r = $merge($a, $b);
    chk("{$name} on the same line of both: nothing listed", $r['ok'] && !isset($r['leftOnRemoved']), json_encode($r));

    /* A presenter note belongs to its own line. Parts, rounds and word timings come as
       a whole or not at all: never mixed with the kept song's own. */
    [$a, $b] = $same();
    $mark($line($a, $v1[1]));
    $mark($line($b, $v1[0]));
    $r = $merge($a, $b);
    $copied = $name === 'a presenter note';
    chk("{$name} on another line of the kept copy: " . ($copied ? 'copied' : 'listed'), $r['ok']
        && in_array($entry, $r['leftOnRemoved'] ?? [], true) === !$copied && (!$copied || $holds($a, $entry)), json_encode($r));
}

/* The kept copy's own words are empty lines that still carry something: it is replaced, so it is listed. */
$blank = static fn(?array $chords = null): array => [$sec(['', ''], $chords)];
$copies = static fn(string $id): array => $db->query("SELECT NewData FROM tblSongRevisions WHERE SongId = '{$id}' AND Action = 'before-merge'")->fetch_all(MYSQLI_NUM);
$chordEntry = 'G - (a line with no words)';
[$a, $b] = $pair($blank(['G', null]), [$sec($v1)]);
$r = $merge($a, $b, false, true);
chk('chords on the kept copy\'s empty lines: listed', $r['ok'] && ($r['leftOnRemoved'] ?? []) === [$chordEntry], json_encode($r));
chk('and the kept song as it was is in its history', count($copies($a)) === 1 && str_contains((string)$copies($a)[0][0], '"G"'), json_encode($r));

/* The same, with history already there: a fresh copy is still taken. */
[$a, $b] = $pair($blank(), [$sec($v1)]);
$id = (int)$one("SELECT MIN(l.Id) FROM tblLyricLines l JOIN tblLyrics y ON y.Id = l.LyricsId WHERE y.SongId = '{$a}'");
$db->query("UPDATE tblLyricLines SET Note = 'hum here' WHERE Id = {$id}");
$add('tblSongRevisions', ['SongId' => $a, 'Action' => 'save', 'NewData' => '{}', 'Status' => 'approved']);
$r = $merge($a, $b, false, true);
chk('a note on the kept copy\'s empty line: listed', $r['ok'] && ($r['leftOnRemoved'] ?? []) === ['Presenter note: hum here (on a line with no words)'], json_encode($r));
chk('and a copy with the note is kept', count($copies($a)) === 1 && str_contains((string)$copies($a)[0][0], 'hum here'), json_encode($r));

[$a, $b] = $pair($blank(), [$sec($v1)]);
$id = (int)$one("SELECT MIN(l.Id) FROM tblLyricLines l JOIN tblLyrics y ON y.Id = l.LyricsId WHERE y.SongId = '{$a}'");
$marks['a singing part'][0]($id);
$r = $merge($a, $b, false, true);
chk('a singing part on the kept copy\'s empty line: listed', $r['ok'] && ($r['leftOnRemoved'] ?? []) === ['Singing part: Deep voices (on a line with no words)'], json_encode($r));

/* An older install without these tables still works. */
[$a, $b] = $same();
$db->query('SET FOREIGN_KEY_CHECKS = 0');
$db->query('DROP TABLE tblLyricWordVocalParts, tblLyricLineVocalParts, tblLyricLineVocalSpans, tblLyricRoundVoices, tblLyricRounds, tblVocalParts, tblLyricWords, tblLyricLineTranslations, tblLyricLineAnnotations');
$db->query('SET FOREIGN_KEY_CHECKS = 1');
try { $p = duplicateMergeWordsPlan($db, $a, $b); $why = json_encode($p['lost']); } catch (\Throwable $e) { $p = null; $why = $e->getMessage(); }
chk('without the optional tables the plan still reads', $p !== null && $p['lost'] === [], $why);

$db->query('DROP DATABASE `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
