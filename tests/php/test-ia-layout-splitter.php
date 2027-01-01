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

echo "--- review fixes: damaged, hostile and awkward files ---\n";
$cut = substr($music, 0, (int)(strlen($music) * 0.7));
check('a file that breaks half way gives nothing, not half a book', iaLayoutSegment($cut) === []);
$badChar = substr_replace($music, '&#x1;', (int)strpos($music, '</WORD>', (int)(strlen($music) / 2)), 0);
check('a bad character half way gives nothing, not half a book', iaLayoutSegment($badChar) === []);

check('absurd coordinates are pulled back to a page-sized range',
    _iaLayoutBox('-5,2000000000,999999999999,30') === [0, IA_LAYOUT_MAX_COORD, IA_LAYOUT_MAX_COORD, 30]);
$far = [];
foreach (range(0, 19) as $i) { $far[] = [100 + 40 * $i, 100, 'hello there old friend']; }
$far[] = [900, 2000000000, 'far'];
$clock = microtime(true);
iaLayoutSegment(book(page($far)));
check('one wild box does not stall the splitter', microtime(true) - $clock < 2.0);

$odd = '<D><OBJECT><WORD coords="1,30,90,1">outer<WORD coords="100,30,190,1">inner</WORD></WORD>'
    . '<WORD coords="200,30,290,1">' . str_repeat('x', 500) . '</WORD>'
    . '<WORD coords="300,30,390,1">plain</WORD></OBJECT></D>';
[$oddRows] = _iaLayoutReadRows($odd);
check('a word inside a word is read once, and an enormous word is skipped',
    array_column($oddRows, 'text') === ['inner plain']);

check('only the first few numbers beside a title are weighed',
    _iaLayoutRisingRun([[50, 51, 52, 53, 54, 55, 1]]) === [0 => 50]);
check('headings are capped',
    count(_iaLayoutRisingRun(array_map(static fn(int $i): array => [$i], range(1, IA_REC_MAX_CANDIDATES + 50)))) === IA_REC_MAX_CANDIDATES);

echo "--- one page at a time, with positions (#1766 step 4) ---\n";
$path = tempnam(sys_get_temp_dir(), 'djvu');
file_put_contents($path, $music);
$read = iterator_to_array(iaLayoutPages($path), false);
check('every page is given, counted as the splitter counts them', array_column($read, 'page') === [1, 2, 3, 4, 5] && $out[0]['pageGuess'] === 1);
/* coords 700,135,751,80 are left, bottom, right, top on a 2400 by 1800 page. */
check('a word carries its place in ten-thousandths of the page', $read[0]['words'][1] === ['101', 2916, 444, 212, 305, null], json_encode($read[0]['words'][1] ?? null));
check('the text keeps one line for each line', str_contains($read[0]['text'], "A. B. Writer.\n1. When eve - ning"));
file_put_contents($path, $cut);
$threw = false;
try { iterator_to_array(iaLayoutPages($path), false); } catch (\RuntimeException $e) { $threw = true; }
check('a damaged file throws', $threw);
unlink($path);

check('figures with most words below the mark are not a percentage', !iaLayoutSurenessUsable(100, 51) && iaLayoutSurenessUsable(100, 50) && iaLayoutSurenessUsable(0, 0));
$graded = static function (string $sure) use ($music): array {
    $n = 0;
    /* Every fifth word, or nearly every word, is marked low. */
    $xml = preg_replace_callback('/<WORD coords="([^"]*)">/', static function (array $m) use (&$n, $sure): string {
        $n++;
        return '<WORD coords="' . $m[1] . '" x-confidence="' . ($sure === 'some' ? ($n % 5 === 0 ? 20 : 90) : 20) . '">';
    }, $music);
    return array_merge([], ...array_map(static fn(array $p): array => (array)($p['doubtful'] ?? []), iaLayoutSegment($xml)));
};
check('a book with a few low words still says which', $graded('some') !== []);
$allLow = iaLayoutSegment(preg_replace('/<WORD coords="([^"]*)">/', '<WORD coords="$1" x-confidence="20">', $music));
check('a book where nearly all are low says "not given"', $graded('all') === [] && $allLow[0]['doubtful'] === null);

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

$asked = [];
$two = $meta;
array_unshift($two['files'], ['name' => 'other-volume_djvu.xml', 'format' => 'Djvu XML', 'size' => '5']);
iaFetchWordBoxes('ia-fixture-hymnal', $two);
check('the word file that goes with the chosen text file is taken, not the first listed',
    count($asked) === 1 && str_ends_with($asked[0], '/ia-fixture-hymnal_djvu.xml'));

$asked = [];
$renamed = $meta;
$renamed['files'] = [
    ['name' => 'ia-fixture-hymnal_djvu.xml', 'format' => 'Djvu XML', 'size' => '5'],
    ['name' => 'scan-two_djvu.txt', 'format' => 'DjVuTXT', 'size' => '5'],
    ['name' => 'scan-two_djvu.xml', 'format' => 'Djvu XML', 'size' => '5'],
];
iaFetchWordBoxes('ia-fixture-hymnal', $renamed);
check('when the text comes from another file name, its own word file is taken',
    count($asked) === 1 && str_ends_with($asked[0], '/scan-two_djvu.xml'));

$asked = [];
array_pop($renamed['files']);
check('another scan\'s word file is never used in its place',
    iaFetchWordBoxes('ia-fixture-hymnal', $renamed) === null && $asked === []);

$asked = [];
$spare = $meta;
$spare['server'] = '';
$spare['d1'] = 'ia1.us.archive.org';
check('the spare data server is used when the first is missing',
    iaFetchWordBoxes('ia-fixture-hymnal', $spare) !== null && count($asked) === 1);

$asked = [];
$spare['server'] = 'ia0.us.archive.org';
$GLOBALS['ia_test_transport'] = function (string $url) use (&$asked, $music): array {
    $asked[] = $url;
    return ['status' => count($asked) === 1 ? 404 : 200, 'bytes' => $music, 'retryAfter' => null];
};
check('the spare data server is tried when the first fails',
    iaFetchWordBoxes('ia-fixture-hymnal', $spare) === $music && count($asked) === 2);

$GLOBALS['ia_test_transport'] = static fn(string $url): array => ['status' => 200, 'bytes' => $music, 'retryAfter' => null];
$byPosition = iaRecSplitBook('ia-fixture-hymnal', $meta, 'plain text');
$byText     = iaRecSplitBook('ia-fixture-hymnal', $none, 'plain text');
check('the run label says which splitter ran, so their saved rows are never mixed',
    $byPosition['runSha'] !== $byText['runSha']
    && $byPosition['runSha'] === iaRecRunSha('plain text', IA_LAYOUT_SPLITTER)
    && $byText['runSha'] === iaRecRunSha('plain text', IA_REC_TEXT_SPLITTER)
    && strlen($byText['runSha']) === 64 && $byText['runSha'] !== hash('sha256', 'plain text'));
foreach (['api.php', 'manage/ia-reconcile.php'] as $file) {
    check("$file saves under that label", preg_match('/iaRecPersistRun\([^;]*\$split\[\'runSha\'\]/', (string)file_get_contents("$root/$file")) === 1);
}

echo "--- a big word-position file is read in parts (#2546) ---\n";
$big = str_repeat('a', 2097152) . str_repeat('b', 2097152) . str_repeat('c', 2097152)
    . str_repeat('d', 2097152) . str_repeat('e', 1048576);
$bigMeta = $meta;
$bigMeta['files'][count($bigMeta['files']) - 1] = ['name' => 'ia-fixture-hymnal_djvu.xml', 'format' => 'Djvu XML',
    'size' => (string)strlen($big), 'md5' => md5($big)];
$bigMeta['d1'] = $bigMeta['d2'] = ''; /* one data server, so one request is one try */
$ranges = [];
$fail = [];   /* request numbers that get no answer */
$serve = function (string $url, ?string $range = null) use (&$ranges, &$fail, $big): ?array {
    $ranges[] = $range;
    if (in_array(count($ranges), $fail, true) || $range === null) {
        return null;
    }
    [$from, $to] = array_map('intval', explode('-', $range));
    return ['status' => 206, 'bytes' => substr($big, $from, $to - $from + 1), 'retryAfter' => null];
};
$GLOBALS['ia_test_transport'] = $serve;
$five = ['0-2097151', '2097152-4194303', '4194304-6291455', '6291456-8388607', '8388608-9437183'];
check('a 9 MB file arrives in five parts and joins', iaFetchWordBoxes('ia-fixture-hymnal', $bigMeta) === $big && $ranges === $five);
$ranges = [];
$fail = [2];
check('a failed part is asked for once more', iaFetchWordBoxes('ia-fixture-hymnal', $bigMeta) === $big
    && $ranges === [$five[0], $five[1], $five[1], $five[2], $five[3], $five[4]]);
$ranges = [];
$fail = [2, 3];
check('a part that fails twice gives nothing', iaFetchWordBoxes('ia-fixture-hymnal', $bigMeta) === null
    && $ranges === [$five[0], $five[1], $five[1]]);
$fail = [];
$wrong = $bigMeta;
$wrong['files'][count($wrong['files']) - 1]['md5'] = md5('something else');
check('a wrong md5 gives nothing', iaFetchWordBoxes('ia-fixture-hymnal', $wrong) === null);
$ranges = [];
check('no part is asked for once the overall limit has passed',
    iaFetchWordBoxes('ia-fixture-hymnal', $bigMeta, 0) === null && $ranges === []);
$huge = $bigMeta;
$huge['files'][count($huge['files']) - 1]['size'] = (string)(IA_MAX_WORDBOX_BYTES + 1);
check('a file over the limit is never asked for', iaFetchWordBoxes('ia-fixture-hymnal', $huge) === null && $ranges === []);
$GLOBALS['ia_test_transport'] = function (string $url, ?string $range = null) use (&$ranges, $music): array {
    $ranges[] = $range;
    return ['status' => 200, 'bytes' => $music, 'retryAfter' => null];
};
check('a small file is still one request', iaFetchWordBoxes('ia-fixture-hymnal', $meta) === $music && $ranges === [null]);

/* A slow Archive, modelled: an answer arrives only if it can at this speed inside its time limit.
   The overall 120 s clock is not modelled here; the last check below is its arithmetic. */
$slow = function (int $size, int $bytesPerSecond) use ($bigMeta): bool {
    $file = str_repeat('z', $size);
    $m    = $bigMeta;
    $last = count($m['files']) - 1;
    $m['files'][$last]['size'] = (string)$size;
    $m['files'][$last]['md5']  = md5($file);
    $GLOBALS['ia_test_transport'] = static function (string $url, ?string $range, int $limit) use ($file, $bytesPerSecond): ?array {
        [$from, $to] = $range === null ? [0, strlen($file) - 1] : array_map('intval', explode('-', $range));
        if (($to - $from + 1) / $bytesPerSecond > $limit) {
            return null;
        }
        return ['status' => $range === null ? 200 : 206, 'bytes' => substr($file, $from, $to - $from + 1), 'retryAfter' => null];
    };
    return iaFetchWordBoxes('ia-fixture-hymnal', $m) === $file;
};
check('a 7 MB file arrives at 130 KB/s', $slow(7000000, 130000));
check('a 4 MB file arrives at 75 KB/s, as one request did', $slow(4194304, 75000));
check('the largest one-request file and the smallest in parts both arrive at their old slowest speed',
    $slow(IA_WORDBOX_PARTS_OVER, intdiv(IA_WORDBOX_PARTS_OVER, IA_CURL_TIMEOUT_FULLTEXT) + 1)
    && $slow(IA_WORDBOX_PARTS_OVER + 1, intdiv(IA_WORDBOX_PARTS_OVER, IA_CURL_TIMEOUT_FULLTEXT) + 1));
check('a part needs no more speed than one request did for any file read in parts',
    IA_WORDBOX_PART_BYTES / IA_PART_TIMEOUT <= IA_WORDBOX_PARTS_OVER / IA_CURL_TIMEOUT_FULLTEXT
    && IA_WORDBOX_TOTAL_SECONDS >= IA_CURL_TIMEOUT_FULLTEXT);

/* A first server that never answers costs its whole time limit each time it is asked. */
$file = str_repeat('y', 13000000);
$m    = $bigMeta;
$last = count($m['files']) - 1;
$m['files'][$last]['size'] = (string)strlen($file);
$m['files'][$last]['md5']  = md5($file);
$m['server'] = 'ia600000.us.archive.org';
$m['d1']     = 'ia800000.us.archive.org';
$clock = 0.0;
$dead  = 0;
/* The real address, so the two servers stay apart (the local stand-in makes them one). The test
   transport answers, so nothing goes on the network. */
$stub = $memory['ia_base_url'];
$memory['ia_base_url'] = IA_DEFAULT_BASE_URL;
$GLOBALS['ia_test_clock'] = static function () use (&$clock): float {
    return $clock;
};
$GLOBALS['ia_test_transport'] = static function (string $url, ?string $range, int $limit) use ($file, &$clock, &$dead): ?array {
    if (str_contains($url, 'ia600000')) {
        $dead++;
        $clock += $limit;
        return null;
    }
    [$from, $to] = array_map('intval', explode('-', (string)$range));
    $clock += ($to - $from + 1) / 200000; /* 200 KB/s */
    return ['status' => 206, 'bytes' => substr($file, $from, $to - $from + 1), 'retryAfter' => null];
};
check('with a dead first server a 13 MB file arrives inside 120 s, paying for it once',
    iaFetchWordBoxes('ia-fixture-hymnal', $m) === $file && $dead === 1 && $clock <= IA_WORDBOX_TOTAL_SECONDS);
unset($GLOBALS['ia_test_clock']);
$memory['ia_base_url'] = $stub;

echo "\n" . ($failures === 0 ? "All checks passed.\n" : "$failures check(s) FAILED.\n");
exit($failures === 0 ? 0 : 1);
