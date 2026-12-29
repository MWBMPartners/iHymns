<?php

declare(strict_types=1);

/**
 * Importing a ProPresenter file again does not double the year or turn translators and
 * arrangers into writers (#2296). The first half uses bytes written by hand here, so our
 * own exporter is not the only witness; the second runs export then import.
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 */

require_once dirname(__DIR__, 2) . '/appWeb/public_html/includes/propresenter7_decode.php';
require_once dirname(__DIR__, 2) . '/appWeb/public_html/includes/song_importers.php';

$failed = 0;
function ok(string $label, bool $cond): void
{
    global $failed;
    if (!$cond) { $failed++; }
    echo ($cond ? "  ✅ " : "  ❌ ") . $label . "\n";
}

/* Protobuf by hand: (field << 3 | wire type), then the value. */
function pbVarint(int $n): string
{
    $out = '';
    while ($n > 0x7f) { $out .= chr(($n & 0x7f) | 0x80); $n >>= 7; }
    return $out . chr($n);
}
function pbText(int $field, string $v): string { return pbVarint($field << 3 | 2) . pbVarint(strlen($v)) . $v; }
function pbNumber(int $field, int $v): string { return pbVarint($field << 3) . pbVarint($v); }

foreach ([
    ['a year the text lacks goes in front', 'Zed Press', 1978, '1978 Zed Press'],
    ['a year the text has is not added again', '(C) 1978, 1987 Zed', 1978, '(C) 1978, 1987 Zed'],
    ['a year alone', '', 1978, '1978'],
    ['a longer number is not the year', 'Box 21978 Zed', 1978, '1978 Box 21978 Zed'],
    ['no year box', 'Public Domain', 0, 'Public Domain'],
] as [$label, $publisher, $year, $expected]) {
    /* rv.data.Presentation.ccli = 14 {song_title = 3, publisher = 4, copyright_year = 5}. */
    $ccli = pbText(3, 'Invented Song') . ($publisher !== '' ? pbText(4, $publisher) : '') . ($year ? pbNumber(5, $year) : '');
    /* A committed third-party document for the slides; the last ccli field wins. */
    $real = (string)file_get_contents(dirname(__DIR__) . '/fixtures/propresenter/bussnet-test.pro');
    [$song, $reason] = _bulkImport_parsePro7($real . pbText(14, $ccli));
    ok("{$label}: '" . ($song['copyright'] ?? $reason) . "'", ($song['copyright'] ?? null) === $expected);
}

$base = [
    'id' => 'ZZ-0001', 'number' => 1, 'title' => 'Invented Song', 'songbook' => 'ZZ',
    'writers' => ['Ann One'], 'composers' => ['Cy Three'],
    'adaptors' => ['Ada Four'], 'translators' => ['Tam Five'], 'arrangers' => ['Arr Six'],
    'components' => [['type' => 'verse', 'number' => 1, 'lines' => ['blorp fen']]],
];
foreach ([
    [['copyrightYears' => '1978', 'copyrightHolder' => 'Zed Press'], '1978 Zed Press'],
    [['copyrightYears' => '1978, 1987', 'copyrightHolder' => 'Zed Press'], '1978, 1987 Zed Press'],
    [['copyright' => '(C) 1978, 1987 Zed'], '(C) 1978, 1987 Zed'],
] as [$rights, $expected]) {
    $in  = tempnam(sys_get_temp_dir(), 'pp7s');
    $out = $in . '.pro';
    file_put_contents($in, json_encode($base + $rights));
    $lines = [];
    exec('node ' . escapeshellarg(dirname(__DIR__, 2) . '/tools/pp7-gen-roundtrip-sample.js') . ' '
        . escapeshellarg($out) . ' 0 ' . escapeshellarg($in) . ' 2>&1', $lines, $exit);
    [$song, $reason] = $exit === 0 ? _bulkImport_parsePro7((string)file_get_contents($out)) : [null, implode(' ', $lines)];
    @unlink($in);
    @unlink($out);
    ok("round trip copyright '" . ($song['copyright'] ?? $reason) . "'", ($song['copyright'] ?? null) === $expected);
    ok('round trip writers are not the composers', ($song['writers'] ?? null) === ['Ann One']);
    ok('round trip composers', ($song['composers'] ?? null) === ['Cy Three']);
    ok('round trip adaptors, translators, arrangers', [$song['adaptors'] ?? null, $song['translators'] ?? null, $song['arrangers'] ?? null]
        === [['Ada Four'], ['Tam Five'], ['Arr Six']]);
}

/** Export a song with the real exporter, then read the file with the real importer. */
function roundTrip(array $song): array
{
    $in  = tempnam(sys_get_temp_dir(), 'pp7s');
    $out = $in . '.pro';
    file_put_contents($in, json_encode($song));
    $lines = [];
    exec('node ' . escapeshellarg(dirname(__DIR__, 2) . '/tools/pp7-gen-roundtrip-sample.js') . ' '
        . escapeshellarg($out) . ' 0 ' . escapeshellarg($in) . ' 2>&1', $lines, $exit);
    $back = $exit === 0 ? _bulkImport_parsePro7((string)file_get_contents($out)) : [null, implode(' ', $lines)];
    @unlink($in);
    @unlink($out);
    return $back[0] ?? ['error' => $back[1]];
}

/* Names holding the characters the boxes are split on, and a person in two roles. */
$hard = [
    'writers' => ['John Smith, Jr.', 'Ann & Bo Trust'], 'composers' => ['AC/DC', 'Ann & Bo Trust'],
    'adaptors' => ['Ada Four, III'], 'translators' => ['Tam (Tammy) Five', 'Uu Six, Jr.'], 'arrangers' => ['Arr | Six'],
    'artists' => ['First, Second & Co', 'Third Choir'],
];
$back = roundTrip($hard + $base);
$same = true;
foreach ($hard as $k => $v) { $same = $same && ($back[$k] ?? null) === $v; }
ok('hard names come back whole in every role' . ($same ? '' : ': ' . json_encode($back)), $same);

$only = roundTrip(['writers' => [], 'composers' => ['Cy Three'], 'adaptors' => [], 'arrangers' => [], 'translators' => []] + $base);
ok('a composer alone is not made a writer', $only['writers'] === [] && ($only['composers'] ?? null) === ['Cy Three']);
$only = roundTrip(['writers' => [], 'composers' => [], 'translators' => ['Tam Five']] + $base);
ok('a translator alone stays a translator', $only['writers'] === [] && ($only['translators'] ?? null) === ['Tam Five']);
$plain = roundTrip(['composers' => [], 'adaptors' => [], 'arrangers' => [], 'translators' => ['Tam Five', 'Uu Six']] + $base);
ok('without a Notes block the Author suffix gives the translators',
    $plain['writers'] === ['Ann One'] && $plain['translators'] === ['Tam Five', 'Uu Six'] && !isset($plain['composers'], $plain['tuneName']));

$tuned = roundTrip(['tuneName' => 'ZED TUNE', 'tuneMeter' => '87.87', 'songKey' => 'G', 'firstPublishedYear' => 1901,
    'lyricsPublicDomain' => true, 'musicPublicDomain' => true] + $base);
ok('the tune comes back', ($tuned['tuneName'] ?? null) === 'ZED TUNE');
ok('public domain is text only, never a tick', ($tuned['copyright'] ?? null) === 'Public Domain'
    && !isset($tuned['lyricsPublicDomain']) && !isset($tuned['musicPublicDomain']));
ok('key, metre, first published year come back', [$tuned['songKey'] ?? null, $tuned['tuneMeter'] ?? null, $tuned['firstPublishedYear'] ?? null] === ['G', '87.87', 1901]);
$named = roundTrip(['subtitle' => 'A second name', 'iswc' => 'T-034.524.680-1'] + $base);
ok('subtitle and ISWC come back', [$named['subtitle'] ?? null, $named['iswc'] ?? null] === ['A second name', 'T-034.524.680-1']);
$odd = roundTrip(['writers' => ["Ann;\tOne"], 'composers' => ['Cy Three']] + $base);
ok('a ; or tab in a name does not make the composer a writer', [$odd['writers'] ?? null, $odd['composers'] ?? null] === [['Ann, One'], ['Cy Three']]);
$real = (string)file_get_contents(dirname(__DIR__) . '/fixtures/propresenter/bussnet-test.pro');
/* rv.data.Presentation.notes = 7. */
[$bad] = _bulkImport_parsePro7($real . pbText(7, "iHymns song details\nKey: H sharp\nMetre: 87.87\nISWC: nonsense\nFirst published: 19"));
ok('unreadable values are not stored and are reported', !isset($bad['songKey'], $bad['tuneMeter'], $bad['iswc'], $bad['firstPublishedYear'])
    && count(preg_grep('/was not imported/', $bad['warnings'])) === 4);

/* The Notes are anybody's text, and a changed box wins over them. */
$d = _bulkImport_pro7Details("my own note\niHymns song details\nWords: Old Name\nMusic: Old Tune\nTranslated by: Old, One\n"
    . "Arranged by: Arr\nPublic domain: yes\nAdapted by: after an unknown line");
ok('only the known labels, up to the first other line', $d === ['Words' => 'Old Name', 'Music' => 'Old Tune', 'Translated by' => 'Old, One', 'Arranged by' => 'Arr']);
$c = _bulkImport_pro7Credits('New Name, Old Tune (translators: New One)', '', $d);
ok('a changed Author box wins', $c['writers'] === ['New Name', 'Old Tune'] && $c['composers'] === [] && $c['translators'] === ['New One']);
ok('a removed translator suffix gives no translators', _bulkImport_pro7Credits('A', '', $d)['translators'] === []);
ok('no heading, nothing read', _bulkImport_pro7Details('Words: Someone') === []);
$c = _bulkImport_pro7Credits('Name, Jr., Other, sr, Mary / Jo | Bob', '', []);
ok('Jr and Sr stay with the name; | is split', $c['writers'] === ['Name, Jr.', 'Other, sr', 'Mary', 'Jo', 'Bob']);
$c = _bulkImport_pro7Credits(implode(',', array_map(static fn(int $i): string => str_repeat('x', 400) . $i, range(1, 80))), '', []);
ok('names and their number are limited', mb_strlen($c['writers'][0]) === 255 && count($c['writers']) <= 50);

/* The saver keeps the roles and the tune (a throwaway database). */
require_once __DIR__ . '/lib/live_http_harness.php';
$ctx = lh_boot('ihymns_t2296_reimport');
if ($ctx === null) {
    echo "  SKIP (NOT RUN): database save — no IHYMNS_TEST_DSN or database unreachable.\n";
} else {
    try {
        lh_seed($ctx);
        $db = $ctx['db'];
        define('DB_HOST', $ctx['dsn']['h']);
        define('DB_PORT', $ctx['dsn']['p']);
        define('DB_USER', $ctx['dsn']['u']);
        define('DB_PASS', $ctx['dsn']['w']);
        define('DB_NAME', $ctx['dbName']);
        require_once dirname(__DIR__, 2) . '/appWeb/public_html/includes/db_mysql.php';
        $hard['artists'] = ['Third Choir'];
        $full = ['tuneName' => 'ZED TUNE', 'tuneMeter' => '87.87', 'songKey' => 'Bb', 'firstPublishedYear' => 1901,
            'subtitle' => 'A second name', 'iswc' => 'T-034.524.680-1'];
        $song = _bulkImport_assembleSong(roundTrip($full + $hard + $base), 'CP', 'Zed Book', 777);
        [$action, $error] = _bulkImport_saveSong($db, $song);
        ok('saved: ' . $action . ' ' . $error, $action === 'create');
        $col = static function (string $sql) use ($db, $song): array {
            $st = $db->prepare($sql);
            $st->bind_param('s', $song['id']);
            $st->execute();
            return array_column($st->get_result()->fetch_all(MYSQLI_NUM), 0);
        };
        ok('the tune is saved', $col('SELECT `TuneName` FROM `tblSongs` WHERE `SongId` = ?') === ['ZED TUNE']);
        ok('the tune is linked', $col('SELECT t.`Name` FROM `tblSongs` s JOIN `tblTunes` t ON t.`Id` = s.`TuneId` WHERE s.`SongId` = ?') === ['ZED TUNE']);
        foreach (['Writers' => 'writers', 'Composers' => 'composers', 'Adaptors' => 'adaptors', 'Translators' => 'translators', 'Arrangers' => 'arrangers'] as $t => $k) {
            ok("saved {$k}", $col("SELECT `Name` FROM `tblSong{$t}` WHERE `SongId` = ? ORDER BY `Id`") === $hard[$k]);
        }
        ok('the key is saved', $col('SELECT `OriginalKey` FROM `tblSongKeys` WHERE `SongId` = ?') === ['Bb']);
        ok('first published, subtitle and ISWC are saved', $col("SELECT CONCAT_WS('|', `FirstPublishedYear`, `Subtitle`, `Iswc`) FROM `tblSongs` WHERE `SongId` = ?")
            === ['1901|A second name|T-034.524.680-1']);
        $metre = 'SELECT t.`MeterCode` FROM `tblSongs` s JOIN `tblTunes` t ON t.`Id` = s.`TuneId` WHERE s.`SongId` = ?';
        ok('the metre is saved on the new tune', $col($metre) === ['87.87']);
        $other = _bulkImport_assembleSong(roundTrip(['title' => 'Another Song', 'tuneName' => 'ZED TUNE', 'tuneMeter' => 'CM'] + $base), 'CP', 'Zed Book', 778);
        [, , $said] = _bulkImport_saveSong($db, $other) + [2 => []];
        ok('a different metre never overwrites, and says so', $col($metre) === ['87.87']
            && count($said) === 1 && str_contains($said[0], 'ZED TUNE') && str_contains($said[0], 'CM'));
        _bulkImport_dryRun(true);
        [, , $preview] = _bulkImport_saveSong($db, ['id' => 'CP-0779', 'number' => 779] + $other) + [2 => []];
        _bulkImport_dryRun(false);
        ok('a preview says so too', $preview === $said);

        /* The .zip and single-file routes carry the warnings, repeated ones once. */
        $in = tempnam(sys_get_temp_dir(), 'pp7s');
        file_put_contents($in, json_encode(['title' => 'Zip Song', 'tuneName' => 'ZED TUNE', 'tuneMeter' => 'CM'] + $base));
        exec('node ' . escapeshellarg(dirname(__DIR__, 2) . '/tools/pp7-gen-roundtrip-sample.js') . ' ' . escapeshellarg($in . '.pro') . ' 0 ' . escapeshellarg($in));
        $body = (string)file_get_contents($in . '.pro');
        $zip = new ZipArchive();
        $zip->open($in . '.zip', ZipArchive::CREATE);
        $zip->addFromString('one.pro', $body);
        $zip->addFromString('two.pro', str_replace('Zip Song', 'Zip Sang', $body));
        $zip->close();
        $summary = _bulkImport_processZip($in . '.zip');
        $said = $summary['warnings'] ?? [];
        ok('the zip route reports, once for both files: ' . json_encode($said), $summary['songs_created'] === 2
            && count(preg_grep('/ZED TUNE/', $said)) === 1 && count(preg_grep('/2 files.*one\.pro.*two\.pro/', $said)) === 1);
        [$errs, $warns] = _bulkImport_splitJobMessages(_bulkImport_jobMessages($summary));
        ok('a finished zip job keeps them apart from errors', $errs === [] && $warns === $said);
        $one = _bulkImport_processPro7(str_replace('Zip Song', 'One Song', $body), 'single.pro');
        ok('the single-file route reports it', count(preg_grep('/ZED TUNE/', $one['warnings'])) === 1);
        @unlink($in);
        @unlink($in . '.pro');
        @unlink($in . '.zip');
        ok('not public domain', array_map('intval', $col('SELECT `LyricsPublicDomain` + `MusicPublicDomain` FROM `tblSongs` WHERE `SongId` = ?')) === [0]);
    } finally {
        lh_stop($ctx);
    }
}

exit($failed === 0 ? 0 : 1);
