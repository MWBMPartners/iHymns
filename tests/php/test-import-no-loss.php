<?php

declare(strict_types=1);

/**
 * iHymns — book import loses no recognised word (#1766)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: guessing which lines are not words keeps failing, so the promise is
 * about structure: every word and line the splitter was given is in exactly one
 * piece's raw lines, in reading order; the draft may tidy, but whatever it leaves
 * out is listed and flagged. Invented text.
 */

require __DIR__ . '/fixtures/import_db.php';
$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/import_draft.php';

$xml = static function (array $pages): string {
    $o = '';
    foreach ($pages as $rows) {
        $o .= '<OBJECT>';
        foreach ($rows as $r => $row) {
            $x = 300;
            foreach (preg_split('/ +/', $row, -1, PREG_SPLIT_NO_EMPTY) as $t) {
                $o .= sprintf('<WORD coords="%d,%d,%d,%d">%s</WORD>', $x, 130 + $r * 60, $x + mb_strlen($t) * 17, 100 + $r * 60, htmlspecialchars($t));
                $x += mb_strlen($t) * 17 + 14;
            }
        }
        $o .= '</OBJECT>';
    }
    return '<?xml version="1.0"?><DjVuXML><BODY>' . $o . '</BODY></DjVuXML>';
};
$tokens = static fn(string $s): array => preg_split('/\s+/u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
$raw = static fn(array $pieces): array => array_merge([], ...array_column($pieces, 'rawLines'));
$words = static fn(array $d): array => array_merge([], ...array_column($d['components'], 'lines'));
$flags = static fn(array $p): array => importItemCheck(importDraftFromMachine($p), [], null)['flags'];
$body = static fn(string $a): array => ["1. the {$a} goes up at noon", "above the {$a} lane", "until the {$a} sleeps", 'and wakes again'];

echo "every word is in some piece, in reading order\n";
/* Front matter, specks, single letters, a carry-on line, a short piece, an index page. */
$pages = [
    ['THE INVENTED HYMNAL', 'printed for nobody at all', 'a b c'],
    array_merge(['101 THE PAPER KITE'], $body('kite'), ['| t= -*- 3=t ^ ~', 'I & you', 'the e - ter - nal o - ver']),
    ['102 THE SHORT ONE', 'only one line here'],
    array_merge(['103 THE COPPER BELL'], $body('bell'), ['ring;and lift your voices—while', 'the story is concluded here', '* ^ ~']),
    ['INDEX OF FIRST LINES', 'paper kite and others', 'some other index line'],
];
$book = $xml($pages);
$pieces = iaLayoutSegment($book);
$want = array_merge(...array_map(static fn(array $p): array => $tokens(implode(' ', $p)), $pages));
chk('word positions: nothing missing, nothing moved', $tokens(implode("\n", $raw($pieces))) === $want,
    json_encode(array_values(array_diff($want, $tokens(implode("\n", $raw($pieces))))), JSON_UNESCAPED_UNICODE));
chk('…and the short piece made no item of its own', array_column($pieces, 'rawTitle') === ['THE PAPER KITE', 'THE COPPER BELL'], json_encode(array_column($pieces, 'rawTitle')));

$text = "THE INVENTED HYMNAL\nprinted for nobody\n\f";
foreach (['paper kite', 'silver boat', 'copper bell', 'wooden cart', 'velvet moon'] as $i => $a) {
    $n = $i + 1;
    $text .= "PAGE HEADER OF THE BOOK\n{$n}. " . ucwords("{$a} song") . "\n\n" . implode("\n", $body($a)) . "\nbeauti-\nful {$a}\n\f";
    if ($n === 2) { $text .= "PAGE HEADER OF THE BOOK\n9. Short One\nonly line\n\f"; }
}
$text .= "PAGE HEADER OF THE BOOK\nINDEX\npaper kite 1\nsilver boat 2\n";
$pieces = iaRecSegmentOcr($text);
chk('plain text: nothing missing, nothing moved', $tokens(implode("\n", $raw($pieces))) === $tokens($text),
    json_encode(array_values(array_diff($tokens($text), $tokens(implode("\n", $raw($pieces)))))));
chk('the draft keeps a broken word as printed', in_array('beauti-', $words(importDraftFromMachine($pieces[0])), true), json_encode($pieces[0]['bodyLines']));
$d = importDraftFromMachine($pieces[0]);
chk('what the draft leaves out is listed, and the check is not clean', in_array('printed for nobody', $d['leftOut'], true)
    && in_array('PAGE HEADER OF THE BOOK', $d['leftOut'], true) && in_array('left_out', $flags($pieces[0]), true), json_encode($d['leftOut']));

foreach (['one short piece' => "1. Short One\nonly line\n", 'no headings at all' => "just some words\nand more words\n"] as $name => $t) {
    $dropped = null;
    $out = iaRecSegmentOcr($t, [], $dropped);
    chk("{$name}: the words are handed back", $out === [] && $tokens(implode("\n", $dropped['leftover'] ?? [])) === $tokens($t), json_encode($dropped));
}

echo "\nthe check says clean only when nothing was left out\n";
$clean = static fn(array $extra = []): array => ['headingNumber' => '12', 'rawTitle' => 'THE PAPER KITE', 'bodyLines' => [],
    'rawLines' => array_merge(['12 THE PAPER KITE.', '', '1. The paper kite goes up', 'above the sleepy lane', 'and over', 'Chorus', 'pull the string', '', '2. It comes down', 'to rest'], $extra)];
$of = static function (array $p): array { $p['bodyLines'] = $p['rawLines']; return $p; };
chk('nothing left out is clean', $flags($of($clean())) === [], json_encode([$flags($of($clean())), importDraftFromMachine($of($clean()))]));
foreach (['a credit' => 'A. B. Writer.', 'a tune' => 'MEADOW VALE. C. M.', 'a number' => '47'] as $name => $line) {
    $p = $of($clean([$line]));
    $p['bodyLines'] = array_values(array_diff($p['bodyLines'], $name === 'a number' ? ['47'] : []));
    chk("{$name} left out is listed", in_array($line, importDraftFromMachine($p)['leftOut'], true) && in_array('left_out', $flags($p), true), json_encode(importDraftFromMachine($p)));
}
chk('joined syllables are not "left out"', $flags(['headingNumber' => '12', 'rawTitle' => 'THE PAPER KITE', 'bodyLines' => ['12 THE PAPER KITE', '1. the eternal river', 'runs over', 'and on', 'for ever'],
    'rawLines' => ['12 THE PAPER KITE', '1. the e - ter - nal river', 'runs o- ver', 'and on', 'for ever']]) === []);

echo "\nS1 a carry-on line must be plainly a heading\n";
foreach (['kites continue to rise', 'kites continued to rise', 'it was concluded then', 'the day is concluding', 'and so it is continued'] as $line) {
    $p = iaLayoutSegment($xml([['101 THE PAPER BOATS', ...$body('boat'), $line]]))[0];
    chk("sung: {$line}", in_array($line, $words(importDraftFromMachine($p)), true), json_encode($p['bodyLines']));
}
foreach (['THE PAPER BOATS.— CONCLUDED.', '(Continued)', "cont'd", 'the paper boats — concluded', 'Paper Boats, Concluded'] as $line) {
    $p = iaLayoutSegment($xml([['101 THE PAPER BOATS', ...$body('boat'), $line]]))[0];
    chk("heading: {$line}", !in_array($line, $p['bodyLines'], true) && in_array($line, $p['rawLines'], true), json_encode($p['bodyLines']));
}
$out = iaLayoutSegment($xml([['101 THE PAPER KITE', ...$body('kite')], ['102 CONTINUE THE SONG', ...$body('boat')], ['103 THE COPPER BELL', ...$body('bell')]]));
chk('a title with "continue" in it is a title', array_column($out, 'rawTitle') === ['THE PAPER KITE', 'CONTINUE THE SONG', 'THE COPPER BELL'], json_encode(array_column($out, 'rawTitle')));

echo "\nS2 single letters and joined words\n";
foreach (['the e - ter - nal kite' => 'the eternal kite', 'the e- ter- nal kite' => 'the eternal kite', 'go o - ver the lane' => 'go over the lane',
    'lift your voices—while' => 'lift your voices—while', 'ring;and sing' => 'ring;and sing', 'I & you' => 'I & you', 'kites & boats' => 'kites & boats'] as $line => $want) {
    $p = iaLayoutSegment($xml([['101 THE PAPER BOATS', ...$body('boat'), $line]]))[0];
    chk("kept: {$line}", in_array($want, $p['bodyLines'], true) && !in_array('left_out', $flags($p), true), json_encode([$p['bodyLines'], importDraftFromMachine($p)['leftOut']], JSON_UNESCAPED_UNICODE));
}

echo "\nS3 sung lines that look like credits\n";
foreach (['I. The paper kite goes up', 'O. Lord, we sing', 'Music by the river calls', 'Words by angels spoken'] as $line) {
    $d = importDraftFromMachine(['headingNumber' => '12', 'rawTitle' => 'KITE', 'bodyLines' => ['12 KITE', $line, 'above the lane']]);
    chk("top: {$line}", in_array($line, $words($d), true), json_encode($d));
    $d = importDraftFromMachine(['headingNumber' => '12', 'rawTitle' => 'KITE', 'bodyLines' => ['12 KITE', '1. up the lane', 'and home', $line]]);
    chk("foot: {$line}", in_array($line, $words($d), true), json_encode($d));
}
foreach (['A. B. Writer.', 'J. Newton, 1779.', 'Words by John Newton', 'Music by W. H. Doane, 1870.', 'Tune: Meadow Vale'] as $line) {
    $d = importDraftFromMachine(['headingNumber' => '12', 'rawTitle' => 'KITE', 'bodyLines' => ['12 KITE', '1. up the lane', 'and home', $line]]);
    chk("credit: {$line}", !in_array($line, $words($d), true), json_encode($d));
}

echo "\nS4 first lines equal to the title\n";
$d = importDraftFromMachine(['headingNumber' => '12', 'rawTitle' => 'O let us go up to the sea', 'bodyLines' => ['12', 'O let us go up to the sea', 'above the lane', '2. The evening brings it']]);
chk('a short-word first line is words', ($words($d)[0] ?? '') === 'O let us go up to the sea', json_encode($d));
foreach (['THE PAPER KITE GOES UP' => ['12', 'THE PAPER KITE GOES UP', 'above the lane', '2. The evening'],
    'Paper Kite Song' => ['12. Paper Kite Song', 'above the lane', '2. The evening']] as $title => $lines) {
    $d = importDraftFromMachine(['headingNumber' => '12', 'rawTitle' => $title, 'bodyLines' => $lines]);
    chk("heading gone and verse 1 unnumbered is flagged: {$title}", in_array('sections_unsure', $d['flags'], true), json_encode($d));
}

echo "\nnumbered caps titles, contents pages, page headers\n";
$t = '';
foreach (['THE PAPER KITE', 'THE SILVER BOAT', 'A SONG OF BELLS', 'THE WOODEN CART', 'THE VELVET MOON'] as $i => $title) {
    $t .= (20 + $i) . " {$title}\n\n" . implode("\n", $body("w{$i}")) . "\n\n";
}
$out = iaRecSegmentOcr($t);
chk('"20 THE PAPER KITE" is number 20 with the whole title', array_column($out, 'headingNumber') === ['20', '21', '22', '23', '24']
    && array_column($out, 'rawTitle')[0] === 'THE PAPER KITE' && array_column($out, 'rawTitle')[2] === 'A SONG OF BELLS', json_encode(array_map(static fn($p) => [$p['headingNumber'], $p['rawTitle']], $out)));
$out = iaRecSegmentOcr("23a Paper Kite\nfirst of it\nsecond of it\nthird of it\nfourth of it\n");
chk('"23a" keeps its letter', ($out[0]['headingNumber'] ?? '') === '23a', json_encode($out));
foreach (['Table of plenty by the boat', 'Contents of my heart', 'Index finger to the sky'] as $line) {
    $t = '';
    foreach (['kite', 'boat', 'bell', 'cart', 'moon'] as $i => $a) {
        $t .= ($i + 1) . ". " . ucwords("{$a} song") . "\nThe {$a} is high\n" . ($i === 2 ? "{$line}\n" : '') . "above the lane\nuntil it sleeps\nand wakes\n\n";
    }
    $out = iaRecSegmentOcr($t);
    chk("sung: {$line}", in_array($line, $words(importDraftFromMachine($out[2])), true) && in_array('and wakes', $words(importDraftFromMachine($out[2])), true), json_encode($out[2]['bodyLines']));
}
importTestDone();
