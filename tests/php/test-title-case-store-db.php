<?php

declare(strict_types=1);

/**
 * iHymns — the title to save and the typed wording kept beside it (#2544, D-231, D-232)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: asks "what would you save for this?" many ways and checks both answers,
 * the title and the wording it was made from. Plan section 9.1 and 9.2.
 *
 * Needs IHYMNS_TEST_DSN. Without it, says NOT RUN.
 *   php tests/php/test-title-case-store-db.php
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $ok, mixed $detail = ''): void
{
    global $fail, $pass;
    if ($ok) { $pass++; echo "  PASS  {$label}\n"; return; }
    $fail++; echo "  FAIL  {$label}" . ($detail === '' ? '' : ' - ' . (is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE))) . "\n";
}

$ctx = lh_boot('ihymns_t2544_store_' . getmypid());
if ($ctx === null) {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
register_shutdown_function(static function () use ($ctx): void { lh_stop($ctx); });
$_SERVER['SCRIPT_FILENAME'] = 'test';
$db = $ctx['db'];
require_once $ctx['repo'] . '/appWeb/public_html/includes/song_title_store.php';
foreach (['songTitleToSave', 'songTitleSetTyped', 'songTitleTrustedTyped', 'songTitleTypedReady'] as $fn) {
    if (!function_exists($fn)) { chk("{$fn}() exists", false); echo "\n{$pass} passed, {$fail} failed\n"; exit(1); }
}

/* [label, given, language, ticked, stored or null, title, typed] */
$stored = static fn(string $title, ?string $typed): array => ['title' => $title, 'typed' => $typed];
$gott = $stored('Großer Gott, Wir Loben Dich', 'Großer Gott, wir loben dich');
$cases = [
    ['typed wording is kept when the title changes', 'Großer Gott, wir loben dich', '', false, null,
        'Großer Gott, Wir Loben Dich', 'Großer Gott, wir loben dich'],
    ['NULL when nothing changes', 'Amazing Grace', '', false, null, 'Amazing Grace', null],
    ['NULL when only the spaces differ', '  Amazing   Grace ', '', false, null, 'Amazing Grace', null],
    ['NULL when ticked', 'my OWN capitals', 'en', true, null, 'my OWN capitals', null],
    ['NULL for a language saved as typed', 'Großer Gott, wir loben dich', 'de', false, null, 'Großer Gott, wir loben dich', null],
    ['one word corrected keeps the typed capitals of the rest', 'Großer Gott, Wir Preisen Dich', '', false, $gott,
        'Großer Gott, Wir Preisen Dich', 'Großer Gott, wir Preisen dich'],
    ['the same text again keeps the typed wording', 'Großer Gott, Wir Loben Dich', '', false, $gott,
        'Großer Gott, Wir Loben Dich', 'Großer Gott, wir loben dich'],
    ['a word added: the new text is kept whole', 'Großer Gott, Wir Loben Dich Heute', '', false, $gott,
        'Großer Gott, Wir Loben Dich Heute', null],
    ['typed all capitals: the new text is kept whole', 'Amazing Love', 'en', false, $stored('Amazing Grace', 'AMAZING GRACE'),
        'Amazing Love', null],
    ['typed all small letters: the new text is kept whole', 'Amazing Love', 'en', false, $stored('Amazing Grace', 'amazing grace'),
        'Amazing Love', null],
    ['Turkish dotless i is still the same title', 'Işık Geldi', '', false, $stored('Işık Geldi', 'Işık geldi'),
        'Işık Geldi', 'Işık geldi'],
    ['wording that no longer matches the title is ignored', 'Another Song Here', '', false,
        $stored('Another Song Here', 'Großer Gott, wir loben'), 'Another Song Here', null],
];
foreach ($cases as [$label, $given, $language, $ticked, $was, $title, $typed]) {
    $got = songTitleToSave($db, 'tblSongs', $given, $language, $ticked, $was);
    chk($label, $got === ['title' => $title, 'typed' => $typed], $got);
}
chk('wording is trusted only when it is the same title', songTitleTrustedTyped('abide in me', 'Abide In Me') === 'abide in me'
    && songTitleTrustedTyped('abide in him', 'Abide In Me') === null && songTitleTrustedTyped(null, 'x') === null);

$db->query("INSERT INTO tblSongbooks (Abbreviation, Name) VALUES ('CP', 'Test Book')");
$db->query("INSERT INTO tblSongs (SongId, SongbookAbbr, Number, Title) VALUES ('CP-1', 'CP', 1, 'Abide In Me')");
songTitleSetTyped($db, 'tblSongs', 'CP-1', 'abide in me');
$row = songTitleStored($db, 'CP-1');
chk('the wording is written and read back', ($row['typed'] ?? null) === 'abide in me', $row);
songTitleSetTyped($db, 'tblSongs', 'CP-1', null);
$row = songTitleStored($db, 'CP-1');
chk('it can be cleared', array_key_exists('typed', $row) && $row['typed'] === null, $row);

echo "Without the card\n";
/* A second connection, so "is the column there?" is asked afresh. */
$d = $ctx['dsn'];
foreach (['tblSongs', 'tblSongAlternativeTitles', 'tblWorks'] as $t) { $db->query("ALTER TABLE `{$t}` DROP COLUMN `TitleTyped`"); }
$fresh = new mysqli($d['h'], $d['u'], $d['w'], $ctx['dbName'], $d['p']);
$fresh->set_charset('utf8mb4');
$got = songTitleToSave($fresh, 'tblSongs', 'grace and mercy', '', false);
chk('no language set: saved as typed, there is nowhere to keep the wording', $got === ['title' => 'grace and mercy', 'typed' => null], $got);
$got = songTitleToSave($fresh, 'tblSongs', 'grace and mercy', 'en', false);
chk('a known language is still converted', $got === ['title' => 'Grace and Mercy', 'typed' => null], $got);
songTitleSetTyped($fresh, 'tblSongs', 'CP-1', 'x');
chk('setting the wording does nothing, and the stored row still reads', (songTitleStored($fresh, 'CP-1')['title'] ?? null) === 'Abide In Me');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
