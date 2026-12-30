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

importTestDone();
