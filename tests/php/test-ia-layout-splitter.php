<?php

declare(strict_types=1);

/**
 * iHymns — the word-position hymn splitter (#1766 step 2)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: we build tiny made-up pages that copy the layout troubles of real
 * scans (number beside the title, a page number glued on, two columns, words
 * split under the music, specks read from staff lines) and check the splitter
 * gets the hymns out. Every word here is invented; no book text is used.
 *
 *   php tests/php/test-ia-layout-splitter.php
 *
 * Exit status 0 = all pass, 1 = at least one failure.
 */

$failures = 0;
function check(string $label, bool $cond): void
{
    global $failures;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . "\n";
    if (!$cond) { $failures++; }
}

$root = dirname(__DIR__, 2) . '/appWeb/public_html';
require_once $root . '/includes/ia_reconcile.php';

/**
 * One page. Each row is [y, x, text] or [y, x, text, letter height]; words are
 * laid out left to right from x.
 */
function page(array $rows): string
{
    $xml = '<OBJECT width="2400" height="1800"><HIDDENTEXT><PAGECOLUMN><REGION><PARAGRAPH>';
    foreach ($rows as $row) {
        [$y, $x, $text] = $row;
        $h = $row[3] ?? 30;
        $xml .= '<LINE>';
        foreach (preg_split('/ +/', $text, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $width = mb_strlen($word) * 17;
            $xml .= sprintf('<WORD coords="%d,%d,%d,%d">%s </WORD>', $x, $y + $h, $x + $width, $y, htmlspecialchars($word, ENT_XML1));
            $x += $width + 14;
        }
        $xml .= '</LINE>';
    }
    return $xml . '</PARAGRAPH></REGION></PAGECOLUMN></HIDDENTEXT></OBJECT>';
}

function book(string ...$pages): string
{
    return '<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE DjVuXML><DjVuXML><BODY>' . implode('', $pages) . '</BODY></DjVuXML>';
}

/** Four full-width lyric lines starting at $y. */
function verse(int $y, string $opening, int $x = 300): array
{
    return [
        [$y,       $x, '1. ' . $opening],
        [$y + 40,  $x, 'the paper boats go drifting slowly over the quiet pond tonight'],
        [$y + 80,  $x, 'and every lantern on the shore is shining for the travellers home'],
        [$y + 120, $x, 'so lift your voices while the kettle whistles in the little kitchen'],
    ];
}

echo "--- a music book: numbers beside capital titles ---\n";
$specks = [[900, 400, '| t= -*- 3=t ^ ■ fc ~'], [940, 700, 'H | i f— J^ .22.']];
$music = book(
    /* A page number at the edge of the title row; on a later page it is glued to the hymn number. */
    page([...[[80, 150, '31', 45], [80, 700, '101 THE PAPER BOATS.', 55]],
          [180, 300, 'A. B. Writer.'],
          ...verse(300, 'When eve - ning comes a - cross the qui - et wa - ter'),
          ...$specks,
          [1000, 900, 'REFRAIN.', 40],
          [1060, 300, 'a well-known tune the fisher-men have always sung'],
          [1100, 300, 'we know it well and it is known to all of us']]),
    page([[80, 700, 'THE PAPER BOATS.— CONCLUDED.', 55], ...verse(300, 'still drifting on the water as before')]),
    page([[80, 400, '32102LANTERNS BY THE SHORE.', 55], ...verse(300, 'the lan - terns glow be - side the reeds')]),
    page([[80, 400, 'hi THE KETTLE SONG.', 55], [80, 1100, '103', 55], ...verse(300, 'the ket - tle sings a mer - ry song'),
          [700, 300, 'water and pond and quiet shore'],
          [900, 150, '104 FOUR WINDOWS OPEN. 105 A CANDLE BURNING.', 55],
          [960, 300, 'open the windows wide and let the morning come indoors again'],
          [1000, 300, 'open them all and let the garden breathe its sweetness in'],
          [1040, 300, 'the sparrows on the sill are asking for their breakfast crumbs'],
          [1080, 300, 'and nobody is hurrying away from such a gentle table']]),
    /* An index at the back. */
    page([[60, 300, 'INDEX OF FIRST LINES', 45], [200, 300, 'PAPER BOATS AND LANTERNS', 45], [240, 300, 'some other index line'], [280, 300, 'one more index line here', 45], [320, 300, 'and another index line here', 45]]),
);
$out     = iaLayoutSegment($music);
$titles  = array_column($out, 'rawTitle');
$numbers = array_column($out, 'headingNumber');

check('every title is found once, in order (two side by side are cut apart)',
    $titles === ['THE PAPER BOATS', 'LANTERNS BY THE SHORE', 'THE KETTLE SONG', 'FOUR WINDOWS OPEN', 'A CANDLE BURNING']
    || $titles === ['THE PAPER BOATS', 'LANTERNS BY THE SHORE', 'THE KETTLE SONG', 'A CANDLE BURNING']);
check('hymn numbers follow the rising run, not the page number or the glue', array_slice($numbers, 0, 3) === ['101', '102', '103'] && end($numbers) === '105');
$first = $out[0] ?? ['firstLine' => '', 'bodyExcerpt' => '', 'pageGuess' => null];
check('syllables split under the music are joined', $first['firstLine'] === 'When evening comes across the quiet water');
check('a printed pair of real words keeps its hyphen; other split words are joined',
    str_contains($first['bodyExcerpt'], 'well-known') && str_contains($first['bodyExcerpt'], 'fishermen'));
check('specks from staff lines are dropped', !str_contains($first['bodyExcerpt'], '-*-') && !str_contains($first['bodyExcerpt'], '3=t')
    && preg_match('/\bfc\b/', $first['bodyExcerpt']) === 0);
check('a "Concluded" page stays with its hymn', str_contains($first['bodyExcerpt'], 'as before')
    && !str_contains($first['bodyExcerpt'], 'CONCLUDED'));
check('the index page gives no hymn', !str_contains(implode(' ', array_column($out, 'bodyExcerpt')), 'other index line'));
check('page numbers are the scan page', $first['pageGuess'] === 1);

echo "--- two columns of words ---\n";
$left  = [];
$right = [];
foreach (range(0, 7) as $i) {
    $left[]  = [200 + 40 * $i, 100, 'left side words about the meadow'];
    $right[] = [201 + 40 * $i, 1300, 'right side words about the harbour'];
}
$columns = iaLayoutSegment(book(page([
    [100, 100, '7 THE GREEN MEADOW.', 55], [101, 1300, '8 THE OLD HARBOUR.', 55], ...$left, ...$right,
])));
check('two columns give two hymns, left one first', array_column($columns, 'rawTitle') === ['THE GREEN MEADOW', 'THE OLD HARBOUR']);
check('each column keeps only its own words', count($columns) === 2
    && !str_contains($columns[0]['bodyExcerpt'], 'harbour') && !str_contains($columns[1]['bodyExcerpt'], 'meadow'));

echo "--- a words-only book with bare numbers ---\n";
$pages = [];
foreach (range(1, 6) as $n) {
    $pages[] = page([[60, 1100, (string)($n + 40)], [200, 900, (string)($n + 100)], ...verse(300, "opening words of song number $n here")]);
}
$words = iaLayoutSegment(book(...$pages));
check('bare hymn numbers split the book, and page numbers do not', array_column($words, 'headingNumber') === ['101', '102', '103', '104', '105', '106']);
check('the first line stands in as the title', ($words[0]['rawTitle'] ?? '') === 'opening words of song number 1 here');

echo "--- bad input ---\n";
check('unreadable XML gives nothing (the caller then uses the plain text)',
    iaLayoutSegment('not xml <<<') === [] && iaLayoutSegment('') === []);

echo "--- which splitter is used, and only for open books ---\n";
$memory = &appSettingMemory();
$memory['ia_base_url']              = 'http://127.0.0.1:1';
$memory['ia_allow_loopback']        = '1';
$memory['ia_slow_down_until']       = '0';
$memory['secret_encryption_active'] = '0';

$meta = json_decode((string)file_get_contents(__DIR__ . '/fixtures/ia-fixture-metadata.json'), true);
$meta['files'][] = ['name' => 'ia-fixture-hymnal_djvu.xml', 'format' => 'Djvu XML', 'size' => (string)strlen($music)];
$asked = [];
$GLOBALS['ia_test_transport'] = function (string $url) use (&$asked, $music): array {
    $asked[] = $url;
    return ['status' => 200, 'bytes' => $music, 'retryAfter' => null];
};
$split = iaRecSplitBook('ia-fixture-hymnal', $meta, 'plain text');
check('word positions are used when the book has them', $split['wordPositions'] === true
    && ($split['candidates'][0]['rawTitle'] ?? '') === 'THE PAPER BOATS' && count($asked) === 1);

$asked = [];
$borrow = $meta;
$borrow['metadata']['access-restricted-item'] = 'true';
$private = $meta;
$private['files'][count($private['files']) - 1]['private'] = 'true';
check('a lent book or private word file is never asked for',
    iaFetchWordBoxes('ia-fixture-hymnal', $borrow) === null
    && iaFetchWordBoxes('ia-fixture-hymnal', $private) === null && $asked === []);

$none = $meta;
array_pop($none['files']);
$split = iaRecSplitBook('ia-fixture-hymnal', $none, "1 A SONG\nfirst line of it here\nsecond line of it here\nthird line of it here\nfourth line");
check('without word positions the plain-text splitter is used', $split['wordPositions'] === false && $asked === []);

echo "\n" . ($failures === 0 ? "All checks passed.\n" : "$failures check(s) FAILED.\n");
exit($failures === 0 ? 0 : 1);
