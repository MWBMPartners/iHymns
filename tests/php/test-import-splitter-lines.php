<?php

declare(strict_types=1);

/**
 * iHymns — the splitters return every line for the import inbox (#1766 step 3c)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: the inbox needs all the words of a piece, the page it ends on, the words
 * the scan was unsure of, and a count of pieces left out. The comparison page
 * must be exactly as before and must never send the full words. Invented text.
 */

require __DIR__ . '/fixtures/import_db.php';
$web = dirname(__DIR__, 2) . '/appWeb/public_html';
require_once $web . '/includes/ia_reconcile.php';

$long = [];
for ($i = 1; $i <= 40; $i++) { $long[] = "an invented line number {$i} with several words in it to pass one thousand letters"; }
$text = "1. A Long Invented Hymn\n" . implode("\n", array_slice($long, 0, 20)) . "\f" . implode("\n", array_slice($long, 20))
    . "\n\n2. A Short Invented One\nonly line\n\n3. Another Invented Hymn\nwords of one line here\nwords of two lines here\nwords of three here\nwords of four here\n";
foreach ([4, 5, 6] as $n) { $text .= "\n{$n}. Filler Song {$n}\nsome filler words go here\nsome filler words go there\nmore filler words go here\nlast filler words go there\n"; }
$dropped = null;
$out = iaRecSegmentOcr($text, [], $dropped);
$first = $out[0] ?? [];
chk('all lines are returned, past the 1,000 letter excerpt', in_array($long[39], $first['bodyLines'] ?? [], true)
    && !str_contains($first['bodyExcerpt'] ?? '', 'number 40'), json_encode(array_column($out, 'rawTitle')));
chk('the page it ends on', ($first['pageGuess'] ?? 0) === 1 && ($first['pageEnd'] ?? 0) === 2);
chk('plain text gives no doubtful figure', array_key_exists('doubtful', $first) && $first['doubtful'] === null);
chk('a dropped piece is counted with its page', ($dropped['short'] ?? 0) === 1 && $dropped['pages'] === [2], json_encode($dropped));

$word = static function (string $w, int $x, int $y, ?int $sure): string {
    return sprintf('<WORD coords="%d,%d,%d,%d"%s>%s</WORD>', $x, $y + 30, $x + strlen($w) * 17, $y, $sure === null ? '' : " x-confidence=\"{$sure}\"", $w);
};
$xmlFor = static function (bool $figures) use ($word): string {
    $rows = ['101 THE PAPER BOATS', '1. when evening comes across the water', 'the paper boats go drifting slowly over',
        'and every lantern on the shore is shining', 'so lift your voices while the kettle sings'];
    $xml = '';
    foreach ($rows as $r => $row) {
        $x = 300; $xml .= '<LINE>';
        foreach (explode(' ', $row) as $w) {
            $xml .= $word($w, $x, 100 + $r * 60, $figures ? ($w === 'lantern' ? 31 : 95) : null);
            $x += strlen($w) * 17 + 14;
        }
        $xml .= '</LINE>';
    }
    return '<?xml version="1.0"?><DjVuXML><BODY><OBJECT>' . $xml . '</OBJECT></BODY></DjVuXML>';
};
$d = null;
$marked = iaLayoutSegment($xmlFor(true), $d)[0] ?? [];
chk('a word marked below 60 is doubtful', ($marked['doubtful'] ?? null) === ['lantern'], json_encode($marked));
chk('the word-position splitter returns all lines and the end page', count($marked['bodyLines'] ?? []) === 5 && $marked['pageEnd'] === 1);
chk('…and a count of what it left out', is_array($d) && $d['short'] === 0);
chk('no figures means null', (iaLayoutSegment($xmlFor(false))[0] ?? [])['doubtful'] === null);

$stripped = iaRecWithoutFullWords($out);
chk('the answer holds no full words', !preg_match('/bodyLines|doubtful|pageEnd/', json_encode($stripped)) && !str_contains(json_encode($stripped), 'number 40 '));
chk('…and everything it held before', array_keys($stripped[0]) === ['index', 'headingNumber', 'pageGuess', 'rawTitle', 'firstLine', 'bodyExcerpt', 'lineStart', 'lineEnd']);
$api = (string)file_get_contents($web . '/api.php');
$case = substr($api, strpos($api, "case 'admin_ia_reconcile_run':"), 7000);
chk('the API answer strips them', str_contains($case, "'candidates'   => iaRecWithoutFullWords(\$reportResult['candidates'])"));

echo "\nevery sung line reaches the draft, whichever splitter\n";
$_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/import_draft.php';
$sung = [];
$hymn = static function (int $n, string $a, string $style) use (&$sung): array {
    $v = ["The {$a} is rising high", "above the sleepy {$a} lane", "and near the {$a} every window", "the {$a} dances home again"];
    $w = ["The {$a} lamp is burning low", "beside the quiet {$a} door", "and all the {$a} people", "are singing {$a} as before"];
    array_push($sung, ...$v, ...$w);
    $caps = mb_strtoupper($v[0]);
    $head = ['titled-by-first-line' => ["{$n} {$caps}"], 'printed-no-title' => ["{$n}"], 'inline-title' => ["{$n}. " . ucwords("{$a} song")]][$style];
    return array_merge($head, ['', "1. {$v[0]},", $v[1], $v[2], $v[3], '', "2. {$w[0]}", $w[1], $w[2], $w[3], '']);
};
$xml = static function (array $rows): string {
    $out = ''; $r = 0;
    foreach (array_filter($rows) as $row) {
        $x = 300; $out .= '<LINE>';
        foreach (explode(' ', $row) as $t) { $out .= sprintf('<WORD coords="%d,%d,%d,%d">%s</WORD>', $x, 130 + $r * 60, $x + strlen($t) * 17, 100 + $r * 60, $t); $x += strlen($t) * 17 + 14; }
        $out .= '</LINE>'; $r++;
    }
    return "<OBJECT>{$out}</OBJECT>";
};
$bare = static fn(string $l): string => rtrim((string)preg_replace('/^\d\.\s+/', '', trim($l)), ',');
foreach (['titled-by-first-line', 'printed-no-title', 'inline-title'] as $style) {
    foreach ([1, 101] as $from) {
        $sung = []; $t = ''; $x = '';
        foreach (['paper kite', 'silver boat', 'copper bell', 'wooden cart', 'velvet moon'] as $i => $a) {
            $h = $hymn($from + $i * 2, $a, $style); $t .= implode("\n", $h) . "\n\f"; $x .= $xml([mb_strtoupper($h[0])] + $h); /* this splitter finds titles by their capitals */
        }
        foreach (['text' => iaRecSegmentOcr($t), 'word-box' => iaLayoutSegment('<?xml version="1.0"?><DjVuXML><BODY>' . $x . '</BODY></DjVuXML>')] as $name => $pieces) {
            $lost = $pieces === [] ? ['no pieces'] : [];
            foreach ($pieces as $p) {
                $d = importDraftFromMachine($p);
                $have = array_map($bare, array_merge([], ...array_column($d['components'], 'lines')));
                foreach (array_map($bare, $p['bodyLines']) as $line) {
                    if (in_array($line, $sung, true) && !in_array($line, $have, true)) { $lost[] = $line; }
                }
            }
            chk("{$style} from {$from}, {$name}", $lost === [], json_encode($lost));
        }
    }
}

echo "\nrepeated lines are not page headers\n";
$refrain = 'O ring the merry bells!';
$book = static function (string $join, string $header, bool $chorusLast) use ($refrain): string {
    $pages = [];
    foreach (['paper kite', 'silver boat', 'copper bell', 'wooden cart', 'velvet moon'] as $i => $a) {
        $n = $i + 1;
        $page = ["{$n}. " . ucwords("{$a} song"), '', "The {$a} is rising high", "above the sleepy {$a} lane", '', 'Chorus', $refrain, "until the {$a} goes to sleep", $refrain];
        if (!$chorusLast) { $page[] = "the {$a} dances home"; }
        $pages[] = implode("\n", array_merge($header === '' ? [] : [$header], $page, ['']));
    }
    return implode($join, $pages);
};
$count = static fn(array $p, string $line): int => count(array_filter($p['bodyLines'], static fn($l) => trim($l) === $line));
$whole = static fn(array $out): bool => count($out) === 5 && array_sum(array_map(static fn($p) => $count($p, $refrain), $out)) === 10
    && array_sum(array_map(static fn($p) => $count($p, 'Chorus'), $out)) === 5;
$out = iaRecSegmentOcr($book("\n", '', true));
chk('refrains and "Chorus" stay (no page breaks)', $whole($out), json_encode($out[1] ?? null));
chk('…in the excerpt too', substr_count($out[1]['bodyExcerpt'] ?? '', $refrain) === 2);
chk('…and a chorus is not called a page header', empty($out[1]['repeatedLines']));
chk('a refrain at the foot of every page stays', $whole(iaRecSegmentOcr($book("\f", '', true))));
$out = iaRecSegmentOcr($book("\f", 'THE INVENTED HYMNAL', false));
chk('a header at the head of every page is taken out of the tidy words', $whole($out) && !str_contains(json_encode(array_column($out, 'bodyLines')), 'INVENTED HYMNAL'), json_encode($out[1] ?? null));
chk('…but stays in the raw words, listed and flagged', str_contains(json_encode(array_column($out, 'rawLines')), 'INVENTED HYMNAL')
    && in_array('left_out', importDraftFromMachine($out[0])['flags'], true));
$out = iaRecSegmentOcr($book("\n", 'THE INVENTED HYMNAL', false));
$p = $out[1] ?? [];
chk('with no page breaks it is kept and pointed out', str_contains(implode("\n", $p['bodyLines'] ?? []), 'INVENTED HYMNAL')
    && ($p['repeatedLines'] ?? []) === ['THE INVENTED HYMNAL'] && in_array('repeated_line', importDraftFromMachine($p)['flags'], true), json_encode($p));
chk('…and the comparison answer does not carry the note', !str_contains(json_encode(iaRecWithoutFullWords($out)), 'repeatedLines'));

importTestDone();
