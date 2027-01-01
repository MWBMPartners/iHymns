<?php

declare(strict_types=1);

/**
 * iHymns — what a merge copies and reports (#2572, points 1 to 10, 15 and 16)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: two copies of a made-up hymn are merged. One case for each small fault
 * found in review: a recording code that was blanked, chords under a key nobody
 * named, timings listed as left behind when they were the same, and so on.
 *
 * DETAILED: a database built from schema.sql and the real merge, restore and
 * redirect functions. The last part needs no database: it reads the merge files
 * and fails on a table or column name in SQL without backticks. The list of names
 * comes from schema.sql.
 *
 * Without IHYMNS_TEST_DSN it prints SKIP loudly: NOT RUN.
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-duplicate-merge-review-points-db.php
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
define('IHYMNS_DATA_SHARE_DIR', sys_get_temp_dir() . '/ihymns-dup-merge-points-' . getmypid());
mkdir(IHYMNS_DATA_SHARE_DIR, 0700);
register_shutdown_function(static function (): void {
    @rmdir(IHYMNS_DATA_SHARE_DIR);
});
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2572_points'); define('DB_CHARSET', 'utf8mb4'); define('DB_PREFIX', '');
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

$merge = static fn(string $a, string $b, ?array $shown = null, array $copy = []): array
    => duplicateSongMergeExecute($db, $a, $b, true, 1, true, true, null, true, $shown, $copy);
$kinds = static fn(array $r): array => array_column($r['details']['ask'] ?? [], 'kind');
$keysFor = static fn(array $r, string ...$want): array => array_column(array_filter($r['details']['ask'] ?? [],
    static fn(array $q): bool => $want === [] || in_array($q['kind'], $want, true)), 'key');
$value = static fn(string $song, string $column) => $one("SELECT `{$column}` FROM tblSongs WHERE SongId = '{$song}'");
$hidden = static fn(string $id): bool => (string)$value($id, 'DeletedReason') === 'merged';
$listed = static fn(array $r, string $what): bool => array_filter($r['leftOnRemoved'] ?? [], static fn(string $c): bool => str_starts_with($c, $what)) !== [];
$need = static fn(string $song, ?string $words, ?string $music) => $db->query("UPDATE tblSongs SET LyricsRightsLicenceKey = "
    . ($words === null ? 'NULL' : "'{$words}'") . ", MusicRightsLicenceKey = " . ($music === null ? 'NULL' : "'{$music}'") . " WHERE SongId = '{$song}'");
$asks = ['licence_lyrics', 'licence_music', 'subtitle'];
/* A pair with three questions. */
$three = static function () use ($pair, $two, $need): array {
    [$a, $b] = $pair($two(), $two(), [], ['Subtitle' => 'Evening setting']);
    $need($b, 'ccli', 'mrl');
    return [$a, $b];
};
$held = static fn(string $id): array => [$value($id, 'LyricsRightsLicenceKey'), $value($id, 'MusicRightsLicenceKey'), (string)$value($id, 'Subtitle')];

require_once $web . '/includes/song_redirects.php';
require_once $web . '/includes/song_soft_delete.php';

$chorded = static fn(): array => $two(['chords' => ['G', 'D', null, null, null, null]]);
$songKey = static fn(string $song, string $key) => $add('tblSongKeys', ['SongId' => $song, 'OriginalKey' => $key]);
$answerAll = static function (string $a, string $b, bool $yes) use ($merge, $keysFor): array {
    $r = $merge($a, $b);
    if (($r['reason'] ?? '') !== 'details_ask') { return [$r, $r]; }
    $keys = $keysFor($r);
    return [$merge($a, $b, $keys, $yes ? $keys : []), $r];
};
$staying = static fn(array $r): array => array_column($r['details']['stay'] ?? [], 'label');
$copiedNames = static fn(array $r): string => implode(' / ', $r['detailsCopied'] ?? []);
$why = static fn(array $r): string => implode(' / ', array_column($r['details']['ask'] ?? [], 'why'));

/* 1 — the kept song's recording code has no row in the store of outside codes. */
$isrc = 'GBAAA2600001';
[$a, $b] = $pair($two(), $two(), ['Isrc' => $isrc]);
$r = $merge($a, $b);
chk('1: a recording code with no row in the store is kept', $r['ok'] && $value($a, 'Isrc') === $isrc, json_encode([$r, $value($a, 'Isrc')]));
[$a, $b] = $pair($two(), $two(), ['Isrc' => $isrc]);
$add('tblSongExternalIds', ['SongId' => $a, 'IdScope' => 'recording', 'IdType' => 'isrc', 'IdValue' => 'GBAAA2600008', 'Source' => 'typed']);
$add('tblSongExternalIds', ['SongId' => $a, 'IdScope' => 'recording', 'IdType' => 'isrc', 'IdValue' => $isrc, 'Source' => 'typed']);
$r = $merge($a, $b);
chk('1: with another code stored first, the field still keeps its own, and both rows stay', $r['ok'] && $value($a, 'Isrc') === $isrc
    && (int)$one("SELECT COUNT(*) FROM tblSongExternalIds WHERE SongId = '{$a}' AND IdType = 'isrc'") === 2,
    json_encode([$r, $value($a, 'Isrc')]));

/* 2 — chords and keys. */
foreach ([
    'only the kept song names a key' => ['C', '', 'does not say its key'],
    'the keys differ' => ['C', 'G', 'sets the key to G (now C)'],
] as $how => [$mine, $theirs, $said]) {
    [$a, $b] = $pair($two(), $chorded());
    if ($mine !== '') { $songKey($a, $mine); }
    if ($theirs !== '') { $songKey($b, $theirs); }
    $r = $merge($a, $b);
    chk("2: {$how}: the chords are asked about", !$r['ok'] && $kinds($r) === ['chords'] && str_contains($why($r), $said), json_encode($r));
}
foreach (['both name the same key' => ['C', 'C'], 'neither names a key' => ['', ''], 'only the other copy names a key' => ['', 'G']] as $how => [$mine, $theirs]) {
    [$a, $b] = $pair($two(), $chorded());
    if ($mine !== '') { $songKey($a, $mine); }
    if ($theirs !== '') { $songKey($b, $theirs); }
    $r = $merge($a, $b);
    chk("2: {$how}: the chords move without a question", $r['ok'] && $one('SELECT ChordsJson FROM tblLyricLines WHERE Id = ' . $lineId($a)) !== null, json_encode($r));
    /* 3 — and the report says so. */
    chk("3: {$how}: the copied chords are reported", str_contains($copiedNames($r), 'Chords (2)'), $copiedNames($r));
}

/* 4 — line timings are listed as staying only when they differ. */
$time = static function (string $song, int $ms) use ($db, $lineId): void {
    $db->query('UPDATE tblLyricLines SET StartTimeMs = ' . $ms . ' WHERE Id = ' . $lineId($song));
};
$oneSection = static fn(): array => [$sec(array_merge($v1, $v2))];
foreach (['same sections' => $two(), 'other section breaks' => $oneSection()] as $how => $going) {
    foreach ([1000 => false, 2000 => true] as $theirs => $listedThen) {
        [$a, $b] = $pair($two(), $going);
        $time($a, 1000);
        $time($b, $theirs);
        [$r] = $answerAll($a, $b, false);
        chk("4: {$how}, " . ($listedThen ? 'different timings are listed' : 'the same timings are not listed'),
            $r['ok'] && $listed($r, 'Line timings') === $listedThen, json_encode($r));
    }
}

/* 5 — the copy that lost its word timings no longer says it has them. */
[$a, $b] = $pair($two(), $two());
$time($b, 1000);
$w = $add('tblLyricWords', ['LineId' => $lineId($b), 'WordText' => 'one', 'StartTimeMs' => 10, 'EndTimeMs' => 20]);
$add('tblLyricSyllables', ['WordId' => $w, 'SyllableText' => 'one', 'StartTimeMs' => 10, 'EndTimeMs' => 20]);
$db->query('UPDATE tblLyrics SET HasTiming = 1, HasWordTiming = 1, HasSyllableTiming = 1 WHERE Id = ' . $lyrics($b));
$flags = static fn(string $song): string => (string)$one("SELECT CONCAT(HasTiming, HasWordTiming, HasSyllableTiming) FROM tblLyrics
    WHERE SongId = '{$song}' AND Source = 'ihymns'");
[$r] = $answerAll($a, $b, true);
chk('5: the words moved, and the kept song says so', $r['ok'] && $flags($a) === '111'
    && (int)$one("SELECT LineId FROM tblLyricWords WHERE Id = {$w}") === $lineId($a), json_encode([$r, $flags($a)]));
chk('5: the hidden copy keeps its line timings and no longer claims word or syllable timings', $flags($b) === '100', $flags($b));

/* 6 — section names on words confirmed as out of copyright. */
$confirmed = ['LyricsPublicDomain' => 1, 'LyricsPdConfirmedAt' => '2026-01-01 00:00:00'];
$named = static fn(): array => $two(['label' => 'Opening']);
$label = static fn(string $song) => $one('SELECT Label FROM tblSongComponents WHERE Id = ' . $section($song));
foreach ([true, false] as $yes) {
    [$a, $b] = $pair($two(), $named(), $confirmed);
    [$r, $asked] = $answerAll($a, $b, $yes);
    chk('6: confirmed words: a section name is asked about', $kinds($asked) === ['section_names']
        && str_contains($why($asked), 'confirmed'), json_encode($asked));
    chk($yes ? '6: yes: copied, and the confirmation goes' : '6: no: not copied, and the confirmation stays', $r['ok']
        && $label($a) === ($yes ? 'Opening' : null) && ($value($a, 'LyricsPdConfirmedAt') === null) === $yes, json_encode([$r, $label($a)]));
}

/* 7 — the merge mark is not an address. */
[$a, $b] = $pair($two(), $two());
$merge($a, $b);
$mark = (string)$one("SELECT OldSongId FROM tblSongRedirects WHERE NewSongId = '{$a}' AND Reason = 'merge-words'");
foreach ([$mark, strtoupper($mark)] as $address) {
    $found = songRedirectResolve($db, $address);
    chk("7: /song/{$address} does not open a song", str_starts_with($mark, 'mw:') && !$found['redirected'] && !songRedirectClaimsId($db, $address),
        json_encode($found));
}

/* 8 — a hidden copy is renumbered, the kept song is removed for good, the copy restored. */
[$a, $b] = $pair($two(), $two());
$merge($a, $b);
$renumbered = 'ZZZ-77';
$db->query("UPDATE tblSongs SET SongId = '{$renumbered}' WHERE SongId = '{$b}'");
songSoftDelete($db, $a, 1, 'other', 'check');
$purge = songPurge($db, $a, 1, '');
$r = songRestore($db, $renumbered, 1);
$to = songRedirectResolve($db, $b);
chk('8: the old number opens the restored song', $purge['ok'] && $r['ok'] && $to['target'] === $renumbered && !$to['tombstone'],
    json_encode([$purge, $r, $to]));

/* 15 — every line in the report has a fixed kind, whatever the words say. */
$fixed = ['words', 'chords', 'translations', 'annotations', 'notes', 'parts', 'rounds', 'line_timings', 'word_timings', 'section_names',
    'section_languages', 'line_languages', 'source_work', 'source_documents', 'slide_styles', 'slide_settings', 'running_order',
    'main_order', 'key', 'tempo', 'time_signature', 'genre', 'licence_lyrics', 'licence_music', 'subtitle', 'upc', 'language',
    'field_tune', 'field_firstPublishedYear', 'field_iswc', 'field_originCity', 'field_copyright', 'field_altTitles'];
$odd = 'Genre: of all the (3) lanterns';
[$a, $b] = $pair($two(), [$sec([$odd, 'Chords on nothing at all'], ['chords' => ['Am', null], 'notes' => ['hum softly', null], 'label' => 'Refrain - two'])],
    ['Genre' => 'Hymn'], ['Genre' => 'Carol', 'Subtitle' => 'Evening: a setting']);
[$r] = $answerAll($a, $b, false);
$byLabel = array_column($r['details']['stay'] ?? [], 'kind', 'label');
$unknown = array_diff(array_merge(array_values($byLabel), array_column($r['details']['copy'] ?? [], 'kind')), $fixed);
chk('15: every kind is one of the fixed words', $r['ok'] && $byLabel !== [] && $unknown === [], json_encode([$unknown, $byLabel]));
chk('15: a lyric line is "words", chords are "chords", details keep their own', ($byLabel[$odd] ?? '') === 'words'
    && ($byLabel['Chords on nothing at all'] ?? '') === 'words' && ($byLabel["Am - {$odd}"] ?? '') === 'chords'
    && ($byLabel['Genre: Carol'] ?? '') === 'genre' && ($byLabel['Presenter note: hum softly (on "' . $odd . '")'] ?? '') === 'notes'
    && ($byLabel['Subtitle: Evening: a setting'] ?? '') === 'subtitle' && ($byLabel['Section names: Refrain - two'] ?? '') === 'section_names',
    json_encode($byLabel));

/* 16 — a question that cannot be written as JSON stops the merge. A connection that answers
   in latin1 hands back bytes that are not UTF-8. */
[$a, $b] = $pair($two(), $oneSection());
$db->query("UPDATE tblLyricLines SET Note = 'café' WHERE Id = " . $lineId($b));
$before = (int)$one('SELECT COUNT(*) FROM tblSongRevisions');
$db->query('SET character_set_results = latin1');
$r = $merge($a, $b);
$db->query('SET character_set_results = utf8mb4');
chk('16: the merge is refused and nothing changes', !$r['ok'] && ($r['status'] ?? 0) === 500 && ($r['reason'] ?? '') === 'details_unreadable'
    && !$hidden($b) && (int)$one('SELECT COUNT(*) FROM tblSongRevisions') === $before, json_encode($r));

/* #2572 follow-up — the ISRC mark never makes a hand-added row one an edit may delete. */
$codes = static fn(string $song): array => array_column($db->query("SELECT IdValue, Source, SourceRef FROM tblSongExternalIds
    WHERE SongId = '{$song}' AND IdType = 'isrc' ORDER BY Id")->fetch_all(MYSQLI_ASSOC), null, 'IdValue');
$row = static fn(string $song, string $code, string $source = 'manual', ?string $ref = null) => $add('tblSongExternalIds',
    ['SongId' => $song, 'IdScope' => 'recording', 'IdType' => 'isrc', 'IdValue' => $code, 'Source' => $source, 'SourceRef' => $ref]);
$mark = SONG_EXTERNAL_ID_ISRC_MIRROR_SOURCE_REF;
$other = 'GBAAA2600008';

[$a, $b] = $pair($two(), $two(), ['Isrc' => $isrc]);
$row($a, $isrc);
$merge($a, $b);
chk('ISRC: a hand-added row the store already picks is not marked', $codes($a)[$isrc]['SourceRef'] === null, json_encode($codes($a)));

foreach (['a later edit' => 'GBAAA2600009', 'clearing the field' => null] as $how => $typed) {
    [$a, $b] = $pair($two(), $two(), ['Isrc' => $isrc]);
    $row($a, $other);
    $row($a, $isrc);
    $merge($a, $b);
    songExternalIdMirrorIsrc($db, $a, $isrc);   /* saving the same code again */
    chk("ISRC: {$how}: saving the same code again keeps the field", $value($a, 'Isrc') === $isrc, (string)$value($a, 'Isrc'));
    songExternalIdMirrorIsrc($db, $a, $typed);
    $after = $codes($a);
    chk("ISRC: {$how}: both hand-added rows are still there", isset($after[$isrc], $after[$other])
        && $after[$isrc]['Source'] === 'manual', json_encode($after));
    if ($typed !== null) { chk('ISRC: the typed code takes the field', $value($a, 'Isrc') === $typed, (string)$value($a, 'Isrc')); }
}

foreach (['the only row' => false, 'behind another code' => true] as $how => $behind) {
    [$a, $b] = $pair($two(), $two(), ['Isrc' => $isrc]);
    if ($behind) { $row($a, $other); }
    $row($a, $isrc, 'luminate', 'ext-7');
    $r = $merge($a, $b);
    chk("ISRC: {$how}: a row's own source reference is kept, and so is the field", $r['ok']
        && $codes($a)[$isrc]['SourceRef'] === 'ext-7' && $value($a, 'Isrc') === $isrc, json_encode([$codes($a), $value($a, 'Isrc')]));
}

[$a, $b] = $pair($two(), $two(), ['Isrc' => 'GB-AAA-26-00001']);
$row($a, $isrc, 'ihymns-mirror', $mark);
$r = $merge($a, $b);
chk('ISRC: a code typed with hyphens is the same code as its stored row', $r['ok'] && array_keys($codes($a)) === [$isrc]
    && $value($a, 'Isrc') === $isrc, json_encode([$codes($a), $value($a, 'Isrc')]));
[$a, $b] = $pair($two(), $two(), ['Isrc' => 'GB-AAA-26-00001']);
$r = $merge($a, $b);
chk('ISRC: with no row, the stored one has no hyphens', $r['ok'] && array_keys($codes($a)) === [$isrc]
    && $value($a, 'Isrc') === $isrc, json_encode([$codes($a), $value($a, 'Isrc')]));

/* P, then R, then P again: a code typed a second time takes the field. */
[$a, $b] = $pair($two(), $two(), ['Isrc' => $isrc]);
$row($b, $other);
$row($a, $isrc);
$merge($a, $b);
songExternalIdMirrorIsrc($db, $a, 'GBAAA2600009');
$back = songExternalIdMirrorIsrc($db, $a, $isrc);
chk('ISRC: P, then R, then P: the field says P', $back === $isrc && $value($a, 'Isrc') === $isrc, json_encode([$back, $codes($a)]));
songExternalIdMirrorIsrc($db, $a, 'GBAAA2600009');
chk('ISRC: and the hand-added rows are still there after another change', isset($codes($a)[$isrc], $codes($a)[$other]), json_encode($codes($a)));

/* The same for a row the program made that a merge had kept as a second code. */
[$a, $b] = $pair($two(), $two(), ['Isrc' => $isrc]);
$row($b, $other, 'ihymns-mirror', $mark);
$row($a, $isrc);
$merge($a, $b);
songExternalIdMirrorIsrc($db, $a, $other);
chk('ISRC: a kept second code takes the field when typed', $value($a, 'Isrc') === $other, json_encode($codes($a)));
songExternalIdMirrorIsrc($db, $a, 'GBAAA2600009');
chk('ISRC: and is still kept after another change', isset($codes($a)[$other]), json_encode($codes($a)));

/* A hyphenated row the backfill made is the same code: it is replaced, not kept beside it. */
foreach (['no plain row' => false, 'a plain row too' => true] as $how => $plain) {
    [$a, $b] = $pair($two(), $two(), ['Isrc' => 'GB-AAA-26-00001']);
    $row($a, 'GB-AAA-26-00001', 'ihymns-backfill', $mark);
    if ($plain) { $row($a, $isrc); }
    $r = $merge($a, $b);
    chk("ISRC: hyphenated backfill row, {$how}: one row, without hyphens", $r['ok'] && array_keys($codes($a)) === [$isrc]
        && $value($a, 'Isrc') === $isrc, json_encode([$codes($a), $value($a, 'Isrc')]));
    songExternalIdMirrorIsrc($db, $a, null);
    chk("ISRC: hyphenated backfill row, {$how}: clearing does not bring the hyphens back", $value($a, 'Isrc') === ($plain ? $isrc : null),
        json_encode([$codes($a), $value($a, 'Isrc')]));
}

/* A preview on details that cannot be read says so. */
[$a, $b] = $pair($two(), $oneSection());
$db->query("UPDATE tblLyricLines SET Note = 'café' WHERE Id = " . $lineId($b));
$db->query('SET character_set_results = latin1');
try {
    $p = duplicateMergePreview($db, $a, $b, 1);
} catch (\JsonException $e) {
    $p = ['threw' => $e->getMessage()];
}
$db->query('SET character_set_results = utf8mb4');
chk('preview: unreadable details are named, and nothing was changed', ($p['ok'] ?? true) === false && ($p['status'] ?? 0) === 500
    && ($p['reason'] ?? '') === 'details_unreadable' && str_contains((string)($p['error'] ?? ''), 'Nothing was changed'), json_encode($p));
foreach (['api.php', 'manage/duplicate-songs.php'] as $caller) {
    chk("preview: {$caller} passes the refusal on", str_contains((string)file_get_contents("{$web}/{$caller}"), "\$preview['reason']"));
}

/* The API description lists every kind word a merge can send. */
$yaml = (string)file_get_contents($web . '/api-docs.yaml');
preg_match('/stay: \{ type: array, items: \{ type: object, properties: \{ kind: \{ type: string, enum: \[([^\]]*)\]/', $yaml, $m);
$documented = array_map('trim', explode(',', $m[1] ?? ''));
chk('docs: details.stay[].kind lists the merge kind words', defined('DUPLICATE_MERGE_KINDS') && $documented === DUPLICATE_MERGE_KINDS,
    json_encode($documented));
$public = duplicateMergeDetailsPublic([], [], ['x'], ['x' => 'not_a_kind']);
chk('docs: an unlisted word is sent as "other"', $public['stay'][0]['kind'] === 'other', json_encode($public));

/* 9 — every table and column name in the merge files' SQL is in backticks. */
$schema = (string)file_get_contents($repo . '/appWeb/.sql/schema.sql');
preg_match_all('/CREATE TABLE IF NOT EXISTS\s+`?(\w+)`?\s*\((.*?)\n\)\s*ENGINE/s', $schema, $tables, PREG_SET_ORDER);
$names = ['TABLE_NAME' => true, 'COLUMN_NAME' => true, 'TABLE_SCHEMA' => true];
foreach ($tables as $t) {
    $names[$t[1]] = true;
    preg_match_all('/^\s*`?([A-Z][A-Za-z0-9]*[a-z][A-Za-z0-9]*)`?\s+[A-Z]/m', $t[2], $columns);
    foreach ($columns[1] as $c) { $names[$c] = true; }
}
$bare = [];
$sqlSeen = 0;
$files = array_merge(glob($web . '/includes/duplicate_merge_*.php'), [$web . '/includes/duplicate_song_admin.php', $web . '/includes/song_redirects.php']);
foreach ($files as $file) {
    foreach (token_get_all((string)file_get_contents($file)) as $t) {
        if (!is_array($t) || !in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) { continue; }
        $text = $t[0] === T_CONSTANT_ENCAPSED_STRING ? substr($t[1], 1, -1) : $t[1];
        if (preg_match('/\b(SELECT|FROM|WHERE|UPDATE|INSERT|DELETE|JOIN|ORDER BY|SET)\b/', $text) !== 1) { continue; }
        $sqlSeen++;
        /* Words of SQL text values are not names. A name with a backtick beside it is quoted; backticks
           are not paired up, because an interpolated table splits a string in the middle of a pair. */
        $rest = (string)preg_replace(["/\\\\'.*?\\\\'/s", "/'[^']*'/"], ' ', $text);
        preg_match_all('/(?<![A-Za-z0-9_$`])[A-Za-z_][A-Za-z0-9_]*(?![A-Za-z0-9_`])/', $rest, $words);
        foreach ($words[0] as $word) {
            if (isset($names[$word])) { $bare[] = basename($file) . ':' . $t[2] . ' ' . $word; }
        }
    }
}
chk('9: the scan found the SQL and the names', $sqlSeen > 60 && count($names) > 300, "{$sqlSeen} strings, " . count($names) . ' names');
chk('9: no table or column name without backticks', $bare === [], count($bare) . ': ' . implode(', ', array_slice($bare, 0, 400)));

$db->query('DROP DATABASE `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
