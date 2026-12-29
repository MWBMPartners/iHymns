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
    ok('round trip writers are the writers and composers only', ($song['writers'] ?? null) === ['Ann One', 'Cy Three']);
}

exit($failed === 0 ? 0 : 1);
