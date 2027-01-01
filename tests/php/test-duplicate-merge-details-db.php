<?php

declare(strict_types=1);

/**
 * iHymns — a merge copies the details it is certain of (#2508, D-238)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: two copies of a made-up hymn are merged. Each kind of detail only the
 * removed copy has must reach the kept one when the words match line for line,
 * and stay with the hidden copy (and be listed) when they do not, or when the
 * kept song already has its own.
 *
 * DETAILED: a database built from schema.sql and duplicateSongMergeExecute().
 * "Not the same words" is tried four ways: a repeated chorus line, verses in
 * another order, one changed comma, and swapped sections sharing a type and number.
 *
 * Without IHYMNS_TEST_DSN it prints SKIP loudly: NOT RUN.
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-duplicate-merge-details-db.php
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
define('IHYMNS_DATA_SHARE_DIR', sys_get_temp_dir() . '/ihymns-dup-merge-details-' . getmypid());
mkdir(IHYMNS_DATA_SHARE_DIR, 0700);
register_shutdown_function(static function (): void {
    @rmdir(IHYMNS_DATA_SHARE_DIR);
});
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2508_details'); define('DB_CHARSET', 'utf8mb4'); define('DB_PREFIX', '');
$_SERVER = ['HTTP_HOST' => 'example.test', 'SCRIPT_FILENAME' => 'test'] + $_SERVER;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
/* Child run: one merge on the database as the parent left it, answered as JSON. */
if (str_starts_with((string)($argv[1] ?? ''), '--merge=')) {
    $db->select_db(DB_NAME);
    require_once $web . '/includes/db_mysql.php';
    require_once $web . '/includes/duplicate_song_admin.php';
    require_once $web . '/manage/includes/auth.php';
    [$a, $b] = explode(',', substr($argv[1], 8));
    require_once __DIR__ . '/lib/duplicate_merge_answers.php';
    echo json_encode(mergeAnswering($db, false, $a, $b, true, 1, true, true, null, true));
    exit;
}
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
$v1 = ['one lantern by the door', 'two kettles on the floor', 'three ribbons in the rain', 'four buttons on a chain',
    'nine thimbles in a drawer', 'ten candles on a shelf'];
$v2 = ['five pebbles in a row', 'six candles burning low', 'seven sparrows on the wall', 'eight apples in the hall',
    'eleven saucers by the sink', 'twelve marbles made of ink'];
$sec = static fn(array $lines, array $more = [], int $n = 1): array => ['type' => 'verse', 'number' => $n, 'lines' => $lines] + $more;
$two = static fn(array $a = [], array $b = []): array => [$sec($v1, $a), $sec($v2, $b, 2)];
$next = 0;
$pair = static function (array $kept, array $going, array $keptSong = [], array $goingSong = []) use ($db, &$next): array {
    $next++;
    $ids = ["AAA-{$next}", "BBB-{$next}"];
    foreach ($ids as $i => $id) {
        $book = substr($id, 0, 3);
        $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('{$book}', '{$book}', 1, 0)");
        $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$next}, 'Wicker lantern', '{$book}', 'en')");
        lyricLinesWriteComponents($db, $id, $i === 0 ? $kept : $going);
        foreach ($i === 0 ? $keptSong : $goingSong as $column => $value) {
            $db->query("UPDATE tblSongs SET `{$column}` = " . ($value === null ? 'NULL' : "'" . $db->real_escape_string((string)$value) . "'")
                . " WHERE SongId = '{$id}'");
        }
    }
    return $ids;
};
$add = static function (string $table, array $row) use ($db): int {
    $cols = implode('`, `', array_keys($row));
    $vals = implode(', ', array_map(static fn($v) => $v === null ? 'NULL' : "'" . $db->real_escape_string((string)$v) . "'", $row));
    $db->query("INSERT INTO `{$table}` (`{$cols}`) VALUES ({$vals})");
    return (int)$db->insert_id;
};
$lineId = static fn(string $song, int $at = 0): int => (int)$one("SELECT l.Id FROM tblLyricLines l JOIN tblLyrics y ON y.Id = l.LyricsId
    WHERE y.SongId = '{$song}' AND y.Source = 'ihymns' ORDER BY l.SortOrder, l.Id LIMIT {$at}, 1");
$lyrics = static fn(string $song): int => (int)$one("SELECT Id FROM tblLyrics WHERE SongId = '{$song}' AND Source = 'ihymns'");
$section = static fn(string $song, int $at = 0): int => (int)$one("SELECT Id FROM tblSongComponents WHERE SongId = '{$song}' ORDER BY SortOrder, Id LIMIT {$at}, 1");
require_once __DIR__ . '/lib/duplicate_merge_answers.php';
$merge = static fn(string $a, string $b): array => mergeAnswering($db, false, $a, $b, true, 1, true, true, null, true);
$copied = static fn(array $r, string $what): bool => array_filter($r['detailsCopied'] ?? [], static fn(string $c): bool => str_starts_with($c, $what)) !== [];
$listed = static fn(array $r, string $what): bool => array_filter($r['leftOnRemoved'] ?? [], static fn(string $c): bool => str_starts_with($c, $what)) !== [];

/* What each detail is: how to give it to a song, and what the kept song then holds. */
$work = [$add('tblWorks', ['Title' => 'Lantern work', 'Slug' => 'lantern-work']), $add('tblWorks', ['Title' => 'Kettle work', 'Slug' => 'kettle-work'])];
$line = static fn(string $song, string $column) => $one("SELECT `{$column}` FROM tblLyricLines WHERE Id = " . $lineId($song));
$comp = static fn(string $song, string $column) => $one("SELECT `{$column}` FROM tblSongComponents WHERE Id = " . $section($song));
$value = static fn(string $song, string $column) => $one("SELECT `{$column}` FROM tblSongs WHERE SongId = '{$song}'");
$setLine = static fn(string $column) => static fn(string $song, int $n) => $db->query("UPDATE tblLyricLines SET `{$column}` = "
    . ($column === 'StartTimeMs' ? 1000 + $n : "'mark{$n}'") . ' WHERE Id = ' . $lineId($song));
$setComp = static fn(string $column, array $values) => static fn(string $song, int $n) => $db->query("UPDATE tblSongComponents
    SET `{$column}` = '{$values[$n]}' WHERE Id = " . $section($song));

$details = [
    'Line timings' => [$setLine('StartTimeMs'), static fn(string $s) => $line($s, 'StartTimeMs'), ['1001', '1002']],
    'Presenter notes' => [$setLine('Note'), static fn(string $s) => $line($s, 'Note'), ['mark1', 'mark2']],
    'Section names' => [$setComp('Label', [1 => 'First', 2 => 'Second']), static fn(string $s) => $comp($s, 'Label'), ['First', 'Second']],
    'Section languages' => [$setComp('Language', [1 => 'cy', 2 => 'fr']), static fn(string $s) => $comp($s, 'Language'), ['cy', 'fr']],
    'The work a section comes from' => [$setComp('SourceWorkId', [1 => $work[0], 2 => $work[1]]),
        static fn(string $s) => $comp($s, 'SourceWorkId'), array_map('strval', $work)],
];
$others = [
    'a repeated chorus line' => [$sec($v1), $sec($v2, [], 2), $sec([$v1[0]], [], 3)],
    'verses in another order' => [$sec($v2, [], 2), $sec($v1)],
    'one changed comma' => [$sec(array_replace($v1, [1 => 'two kettles, on the floor'])), $sec($v2, [], 2)],
    'two sections sharing a type and number, swapped' => [$sec($v2), $sec($v1)],
];
foreach ($details as $name => [$give, $read, $values]) {
    /* EXACT */
    [$a, $b] = $pair($two(), $two());
    $give($b, 1);
    $r = $merge($a, $b);
    chk("{$name}, same words: copied", $r['ok'] && (string)$read($a) === $values[0] && $copied($r, $name), json_encode([$r, $read($a)]));
    chk("{$name}, same words: the hidden copy keeps its own, and nothing is listed", (string)$read($b) === $values[0] && !$listed($r, $name), json_encode($r));

    /* The kept song has its own. */
    [$a, $b] = $pair($two(), $two());
    $give($a, 2);
    $give($b, 1);
    $r = $merge($a, $b);
    chk("{$name}, the kept song has its own: unchanged", $r['ok'] && (string)$read($a) === $values[1] && !$copied($r, $name), json_encode([$r, $read($a)]));

    /* TWIN and repeats: nothing is carried across. */
    foreach ($others as $how => $sections) {
        [$a, $b] = $pair($two(), $sections);
        $give($b, 1);
        $first = $section($b);
        $r = $merge($a, $b);
        $kept = (int)$one("SELECT COUNT(*) FROM tblLyricLines l JOIN tblLyrics y ON y.Id = l.LyricsId JOIN tblSongComponents c ON c.Id = l.ComponentId
            WHERE y.SongId = '{$a}' AND (l.StartTimeMs IS NOT NULL OR l.Note IS NOT NULL OR c.Label IS NOT NULL OR c.Language IS NOT NULL OR c.SourceWorkId IS NOT NULL)");
        chk("{$name}, {$how}: nothing carried across", $r['ok'] && $kept === 0 && !$copied($r, $name), json_encode($r));
    }
}
/* NONE: other words entirely. */
[$a, $b] = $pair($two(), [$sec(['a quite different first line', 'and a quite different second'])]);
$details['Line timings'][0]($b, 1);
$details['Presenter notes'][0]($b, 1);
$details['Section names'][0]($b, 1);
$r = $merge($a, $b);
chk('other words: listed, nothing copied', $r['ok'] && !isset($r['detailsCopied']) && $listed($r, 'Line timings')
    && $listed($r, 'Presenter note') && $listed($r, 'Section names'), json_encode($r));

/* Timings are not copied onto a song with audio of its own, or another recording. */
[$a, $b] = $pair($two(), $two(), ['HasAudio' => 1]);
$details['Line timings'][0]($b, 1);
$r = $merge($a, $b);
chk('line timings, the kept song has its own audio: listed', $r['ok'] && $line($a, 'StartTimeMs') === null && $listed($r, 'Line timings'), json_encode($r));
[$a, $b] = $pair($two(), $two(), ['Isrc' => 'GBAAA2600001'], ['Isrc' => 'GBAAA2600002']);
$details['Line timings'][0]($b, 1);
$r = $merge($a, $b);
chk('line timings, another recording: listed', $r['ok'] && $line($a, 'StartTimeMs') === null && $listed($r, 'Line timings'), json_encode($r));

/* Line languages. */
$langs = static fn(string $song, string $tag) => $db->query("UPDATE tblLyricLines SET LanguageCode = '{$tag}' WHERE Id = " . $lineId($song));
[$a, $b] = $pair($two(), $two());
$langs($b, 'cy');
$r = $merge($a, $b);
chk('line languages: copied', $r['ok'] && $line($a, 'LanguageCode') === 'cy' && $copied($r, 'Line languages'), json_encode($r));

/* Words, parts, translations, annotations, documents, styles. */
[$a, $b] = $pair($two(), $two());
$ly = $lyrics($b);
$l = $lineId($b);
$w = $add('tblLyricWords', ['LineId' => $l, 'WordText' => 'one', 'StartTimeMs' => 10, 'EndTimeMs' => 20]);
$part = $add('tblVocalParts', ['LyricsId' => $ly, 'PartKind' => 'male', 'Label' => 'Deep voices']);
$add('tblLyricLineVocalParts', ['LineId' => $l, 'VocalPartId' => $part, 'LyricsId' => $ly]);
$add('tblLyricWordVocalParts', ['WordId' => $w, 'VocalPartId' => $part, 'LyricsId' => $ly]);
$round = $add('tblLyricRounds', ['LyricsId' => $ly, 'StartLineId' => $l, 'EndLineId' => $lineId($b, 2)]);
$voice = $add('tblLyricRoundVoices', ['RoundId' => $round, 'VoiceNumber' => 1, 'VocalPartId' => $part, 'StartLineId' => $lineId($b, 1)]);
$tr = $add('tblLyricLineTranslations', ['LineId' => $l, 'LyricsId' => $ly, 'TargetLanguage' => 'cy', 'Text' => 'Un']);
$an = $add('tblLyricLineAnnotations', ['StartLineId' => $l, 'EndLineId' => $lineId($b, 1), 'LyricsId' => $ly, 'Body' => 'About the door']);
$doc = $add('tblLyricsSourceDocuments', ['LyricsId' => $ly, 'Format' => 'lrc', 'RawPayload' => 'x', 'Sha256' => str_repeat('a', 64)]);
$style = $add('tblPresentationSlideOverrides', ['ComponentId' => $section($b), 'LyricsId' => $ly, 'LyricLineId' => $l, 'LyricWordId' => $w, 'StylePatchJson' => '{}']);
$r = $merge($a, $b);
$at = static fn(string $sql): string => (string)$one($sql);
$kl = $lineId($a);
$ky = $lyrics($a);
chk('word timings and the parts on words move', $r['ok'] && $at("SELECT LineId FROM tblLyricWords WHERE Id = {$w}") === (string)$kl
    && $at("SELECT LyricsId FROM tblLyricWordVocalParts WHERE WordId = {$w}") === (string)$ky, json_encode($r));
chk('singing parts and rounds move as one, onto the kept lines', $at("SELECT LyricsId FROM tblVocalParts WHERE Id = {$part}") === (string)$ky
    && $at("SELECT CONCAT(LineId, '/', LyricsId) FROM tblLyricLineVocalParts WHERE VocalPartId = {$part}") === "{$kl}/{$ky}"
    && $at("SELECT CONCAT(LyricsId, '/', StartLineId, '/', EndLineId) FROM tblLyricRounds WHERE Id = {$round}") === "{$ky}/{$kl}/" . $lineId($a, 2)
    && $at("SELECT StartLineId FROM tblLyricRoundVoices WHERE Id = {$voice}") === (string)$lineId($a, 1), json_encode($r));
chk('translations and notes on lines move', $at("SELECT CONCAT(LineId, '/', LyricsId) FROM tblLyricLineTranslations WHERE Id = {$tr}") === "{$kl}/{$ky}"
    && $at("SELECT CONCAT(StartLineId, '/', EndLineId, '/', LyricsId) FROM tblLyricLineAnnotations WHERE Id = {$an}") === "{$kl}/" . $lineId($a, 1) . "/{$ky}", json_encode($r));
chk('the source document moves', $at("SELECT LyricsId FROM tblLyricsSourceDocuments WHERE Id = {$doc}") === (string)$ky, json_encode($r));
chk('the slide style follows its section, line and word',
    $at("SELECT CONCAT(ComponentId, '/', LyricsId, '/', LyricLineId, '/', LyricWordId) FROM tblPresentationSlideOverrides WHERE Id = {$style}")
    === $section($a) . "/{$ky}/{$kl}/{$w}", json_encode($r));
chk('and nothing is listed as left behind', !isset($r['leftOnRemoved']), json_encode($r));

/* A style that cannot move keeps its word with it. */
[$a, $b] = $pair($two(), $two());
$add('tblPresentationSlideOverrides', ['ComponentId' => $section($a), 'StylePatchJson' => '{}']);
$w = $add('tblLyricWords', ['LineId' => $lineId($b), 'WordText' => 'one']);
$style = $add('tblPresentationSlideOverrides', ['ComponentId' => $section($b), 'LyricWordId' => $w, 'StylePatchJson' => '{}']);
$r = $merge($a, $b);
chk('a styled word whose style stays does not move, and keeps its style', $r['ok']
    && (int)$one("SELECT LineId FROM tblLyricWords WHERE Id = {$w}") === $lineId($b)
    && (int)$one("SELECT LyricWordId FROM tblPresentationSlideOverrides WHERE Id = {$style}") === $w
    && $listed($r, 'Slide styles') && $listed($r, 'Word timings'), json_encode($r));

/* Confirmed words are not added to without a yes. */
[$a, $b] = $pair($two(), $two(), ['LyricsPublicDomain' => 1, 'LyricsPdConfirmedAt' => '2026-01-01 00:00:00']);
$tr = $add('tblLyricLineTranslations', ['LineId' => $lineId($b), 'LyricsId' => $lyrics($b), 'TargetLanguage' => 'cy', 'Text' => 'Un']);
$r = $merge($a, $b);
chk('a translation is not added to confirmed words', $r['ok'] && (int)$one("SELECT LineId FROM tblLyricLineTranslations WHERE Id = {$tr}") === $lineId($b)
    && in_array('Translation: Un', $r['leftOnRemoved'] ?? [], true) && $value($a, 'LyricsPdConfirmedAt') !== null, json_encode($r));

/* Named running orders. */
$order = static fn(string $song, string $name, int $default = 0): int => $add('tblSongArrangements',
    ['SongId' => $song, 'Name' => $name, 'ComponentOrderJson' => '[1,0]', 'IsDefault' => $default]);
$owner = static fn(int $id): string => (string)$one("SELECT CONCAT(SongId, '/', IsDefault) FROM tblSongArrangements WHERE Id = {$id}");
[$a, $b] = $pair($two(), $two());
$id = $order($b, 'Evening', 1);
$r = $merge($a, $b);
chk('a running order moves, still the default', $r['ok'] && $owner($id) === "{$a}/1" && $copied($r, 'Running order'), json_encode($r));
[$a, $b] = $pair($two(), $two());
$order($a, 'Morning', 1);
$id = $order($b, 'Evening', 1);
$r = $merge($a, $b);
chk('the kept song has an order: the arriving one is not the default', $r['ok'] && $owner($id) === "{$a}/0", json_encode($r));
[$a, $b] = $pair($two(), $two());
$order($a, 'Evening');
$id = $order($b, 'Evening');
$r = $merge($a, $b);
chk('the same name: stays and is listed', $r['ok'] && $owner($id) === "{$b}/0" && $listed($r, 'Running order "Evening"'), json_encode($r));
[$a, $b] = $pair($two(), [$sec($v2, [], 2), $sec($v1)]);
$id = $order($b, 'Evening');
$r = $merge($a, $b);
chk('sections in another order: the running order stays', $r['ok'] && $owner($id) === "{$b}/0" && $listed($r, 'Running order'), json_encode($r));

/* Chords: not when the two songs name different keys. */
$chords = [['chords' => ['G', 'D', null, null, null, null]]];
$keys = static fn(string $song, string $key, ?int $tempo = null): int => $add('tblSongKeys', ['SongId' => $song, 'OriginalKey' => $key, 'Tempo' => $tempo]);
$keyOf = static fn(string $song): string => (string)$one("SELECT CONCAT(OriginalKey, '/', IFNULL(Tempo, '-')) FROM tblSongKeys WHERE SongId = '{$song}'");
[$a, $b] = $pair($two(), $two($chords[0]));
$keys($a, 'C');
$keys($b, 'G', 90);
$r = $merge($a, $b);
chk('the chords that will not move say why', array_filter($r['leftOnRemoved'] ?? [], static fn(string $c): bool => str_contains($c, 'the song you keep says key C')) !== [], json_encode($r));
chk('different keys: the chords stay and are listed', $r['ok'] && $line($a, 'ChordsJson') === null && $listed($r, 'G') && $listed($r, 'Key'), json_encode($r));
chk('and the tempo the kept song lacks is copied, its key unchanged', $keyOf($a) === 'C/90', $keyOf($a));
[$a, $b] = $pair($two(), $two($chords[0]));
$keys($b, 'G', 90);
$r = $merge($a, $b);
chk('no key on the kept song: chords and key row arrive together', $r['ok'] && $line($a, 'ChordsJson') !== null && $keyOf($a) === 'G/90', json_encode($r));
[$a, $b] = $pair($two($chords[0]), $two());
$keys($b, 'F', 90);
$r = $merge($a, $b);
chk('the kept song has chords and no key: the key is not guessed', $r['ok'] && $keyOf($a) === '/90' && $keyOf($b) === 'F/90' && $listed($r, 'Key'), json_encode($r));

[$a, $b] = $pair($two(), $two($chords[0]));
$keys($a, 'A');
$r = $merge($a, $b);
chk('the kept song names a key and the copy none: the chords stay and are listed', $r['ok'] && $line($a, 'ChordsJson') === null
    && $listed($r, 'G - ') && !$copied($r, 'Chords'), json_encode($r));
[$a, $b] = $pair($two(), $two($chords[0]));
$keys($a, 'A');
$keys($b, 'A');
$r = $merge($a, $b);
chk('the same key: the chords are copied and the result says so', $r['ok'] && $line($a, 'ChordsJson') !== null && $copied($r, 'Chords (2)'), json_encode($r));

/* The licence needed for the words and for the music: listed, never copied yet. */
$need = static fn(string $song, ?string $words, ?string $music) => $db->query("UPDATE tblSongs SET LyricsRightsLicenceKey = "
    . ($words === null ? 'NULL' : "'{$words}'") . ", MusicRightsLicenceKey = " . ($music === null ? 'NULL' : "'{$music}'") . " WHERE SongId = '{$song}'");
$licence = static fn(array $r): array => array_values(array_filter($r['leftOnRemoved'] ?? [], static fn(string $c): bool => str_starts_with($c, 'Licence needed')));
foreach (['only the copy names one' => [[null, null], ['ccli', 'mrl'], ['Licence needed for the words: ccli', 'Licence needed for the music: mrl']],
    'both the same' => [['ccli', 'mrl'], ['ccli', 'mrl'], []],
    'both different' => [['ccli', 'mrl'], ['onelicense', 'mrl'], ['Licence needed for the words: onelicense']]] as $name => [$kw, $gw, $want]) {
    [$a, $b] = $pair($two(), $two());
    $need($a, ...$kw);
    $need($b, ...$gw);
    $r = $merge($a, $b);
    chk("licence, {$name}", $r['ok'] && $licence($r) === $want
        && (string)$value($a, 'LyricsRightsLicenceKey') === (string)$kw[0] && (string)$value($a, 'MusicRightsLicenceKey') === (string)$kw[1], json_encode($r));
}
/* The song's own values. */
[$a, $b] = $pair($two(), $two(), [], ['Genre' => 'Carol', 'Upc' => '123456789012', 'Subtitle' => 'A song', 'Language' => 'en']);
$r = $merge($a, $b);
chk('genre and barcode number copied', $r['ok'] && $value($a, 'Genre') === 'Carol' && $value($a, 'Upc') === '123456789012', json_encode($r));
chk('a subtitle is never taken without being asked', (string)$value($a, 'Subtitle') === '' && $listed($r, 'Subtitle'), json_encode($r));
[$a, $b] = $pair($two(), $two(), ['Genre' => 'Hymn', 'Isrc' => 'GBAAA2600003'], ['Genre' => 'Carol', 'Upc' => '123456789012']);
$r = $merge($a, $b);
chk('the kept song keeps its genre; no barcode number beside a recording code', $r['ok'] && $value($a, 'Genre') === 'Hymn'
    && (string)$value($a, 'Upc') === '' && $listed($r, 'Genre') && $listed($r, 'UPC'), json_encode($r));
[$a, $b] = $pair($two(), $two(), ['Language' => 'und'], ['Language' => 'fr']);
$r = $merge($a, $b);
chk('the song language is copied when the words match', $r['ok'] && $value($a, 'Language') === 'fr' && $copied($r, 'Song language'), json_encode($r));

/* The details linked songs share: same words, so ticked and copied. */
[$a, $b] = $pair($two(), $two(), [], ['FirstPublishedYear' => 1890, 'Iswc' => 'T-034524680-1', 'Copyright' => 'Public words']);
$r = $merge($a, $b);
chk('the year is copied; ISWC and copyright wording wait for an answer', $r['ok'] && (string)$value($a, 'FirstPublishedYear') === '1890'
    && (string)$value($a, 'Iswc') === '' && $listed($r, 'ISWC') && $listed($r, 'Copyright'), json_encode($r));

/* Copyright holders move as rows; copying the wording must not rewrite them. */
$pub = $add('tblPublishers', ['Name' => 'Lantern Press', 'Slug' => 'lantern-press']);
[$a, $b] = $pair($two(), $two(), [], ['Copyright' => 'Public words']);
$holder = $add('tblSongCopyrightHolders', ['SongId' => $b, 'PublisherId' => $pub]);
$r = mergeAnswering($db, true, $a, $b, true, 1, true, true, null, true);
chk('yes: the copyright holder row itself arrives, not a remade one', $r['ok']
    && (string)$one("SELECT SongId FROM tblSongCopyrightHolders WHERE Id = {$holder}") === $a, json_encode($r));

/* Alternative titles of the other copy arrive once. */
[$a, $b] = $pair($two(), $two());
$alt = $add('tblSongAlternativeTitles', ['SongId' => $b, 'Title' => 'Lamp by the door']);
$r = $merge($a, $b);
chk('an alternative title arrives once', $r['ok'] && (int)$one("SELECT COUNT(*) FROM tblSongAlternativeTitles WHERE SongId = '{$a}' AND Title = 'Lamp by the door'") === 1, json_encode($r));
[$a, $b] = $pair($two(), $two(), ['FirstPublishedYear' => 1901], ['FirstPublishedYear' => 1890]);
$r = $merge($a, $b);
chk('a year of its own is kept and the other listed', $r['ok'] && (string)$value($a, 'FirstPublishedYear') === '1901'
    && $listed($r, 'First published year'), json_encode($r));

/* Columns missing: asked in a second process, because the answer is remembered. */
[$a, $b] = $pair($two(), $two());
$db->query('ALTER TABLE tblSongs DROP COLUMN LyricsRightsLicenceKey, DROP COLUMN MusicRightsLicenceKey');
$r = json_decode((string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg("--merge={$a},{$b}") . ' 2>/dev/null'), true) ?: [];
chk('licence columns missing: the merge still works and lists none', ($r['ok'] ?? false) === true && $licence($r) === [], json_encode($r));

$db->query('DROP DATABASE `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
