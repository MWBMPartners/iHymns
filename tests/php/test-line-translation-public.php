<?php
/**
 * iHymns — a curator's line translation reaches the public song page (#2133)
 *
 * ELI5: a curator types a translation under one line of a song. The editors never
 * say "this is the one to show", so the public page used to leave it out without
 * a word. This test saves translations exactly as the editor does (no
 * `isPrimary`), then asks a real web server for the public song page.
 *
 * Also: an edit that does not mention `isPrimary` must not un-mark the chosen one,
 * and where a curator has chosen, only the chosen one shows.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-line-translation-public.php
 *
 * Without the database the rule itself is still checked and the page half prints
 * SKIP = NOT RUN. Exit 0 = all passed.
 */

declare(strict_types=1);

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
require_once $web . '/includes/line_enrichment.php';
require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function chk(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  {$label}\n"; return; }
    $fail++; echo "  FAIL  {$label}" . ($detail !== '' ? "  -- {$detail}" : '') . "\n";
}

echo "tests/php/test-line-translation-public.php\n";

/* ---- the rule itself (no database) ---- */
if (!function_exists('lineEnrichmentShownTranslations')) {
    chk('line_enrichment.php says which translations the public page shows', false);
} else {
    $row = static fn(int $line, string $lang, string $text, bool $primary, string $kind = 'translation'): array
        => ['lineId' => $line, 'kind' => $kind, 'targetLanguage' => $lang, 'text' => $text, 'isPrimary' => $primary];
    $texts = static fn(array $rows): string => implode(',', array_column(lineEnrichmentShownTranslations($rows), 'text'));
    chk('nothing chosen: the first one for each line, language and kind shows',
        $texts([$row(1, 'es', 'a', false), $row(1, 'es', 'b', false), $row(1, 'fr', 'c', false), $row(1, 'es', 'd', false, 'transliteration'), $row(2, 'es', 'e', false)]) === 'a,c,d,e');
    chk('a chosen one wins, even when it is not first', $texts([$row(1, 'es', 'a', false), $row(1, 'es', 'b', true)]) === 'b');
    chk('the same language written in other capitals is one language', $texts([$row(1, 'pt-br', 'a', false), $row(1, 'pt-BR', 'b', true)]) === 'b');
}

/* ---- the real page ---- */
$ctx = lh_boot('ihymns_t2133_translations');
if ($ctx === null) {
    echo "  SKIP  no IHYMNS_TEST_DSN: the public page was NOT RUN.\n";
    echo "\n{$pass} passed, {$fail} failed\n";
    exit($fail ? 1 : 0);
}
register_shutdown_function(static fn() => lh_stop($ctx));
$db = $ctx['db'];
$GLOBALS['_mysqliConnection'] = $db;
require_once $web . '/includes/lyric_lines_sync.php';
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name) VALUES ('CP', 'Test Book')");
$db->query("INSERT INTO tblSongs (SongId, SongbookAbbr, Number, Title, Language) VALUES ('CP-1', 'CP', 1, 'Song one', 'en')");
lyricLinesWriteComponents($db, 'CP-1', [['type' => 'verse', 'number' => 1, 'lines' => ['First line', 'Second line']]]);
$ids = array_map('intval', array_column($db->query('SELECT `Id` FROM `tblLyricLines` ORDER BY `Id`')->fetch_all(MYSQLI_ASSOC), 'Id'));

$save = static fn(array $in): array => lineEnrichmentUpsertTranslation($db, 'CP-1', $in, null);
$page = static function () use ($ctx): string {
    return lh_page($ctx, 'production', '/api.php', ['query' => '?page=song&id=CP-1'])['raw'];
};

/* Exactly what the editor sends: no isPrimary. */
$first = $save(['lineId' => $ids[0], 'kind' => 'translation', 'targetLanguage' => 'es', 'text' => 'Primera linea del curador']);
$html = $page();
chk('the page was served', str_contains($html, 'First line'), substr($html, 0, 200));
chk('a translation saved as the editor saves it appears on the public page', str_contains($html, 'Primera linea del curador'));
chk('...and it is stored as the chosen one, being the only one', $first['isPrimary'] === true);

/* A row stored before this fix: not chosen, and nothing else is. */
$db->query("INSERT INTO `tblLyricLineTranslations` (`LineId`,`LyricsId`,`Kind`,`TargetLanguage`,`Text`,`Source`,`IsPrimary`,`Status`)
            SELECT `Id`, `LyricsId`, 'translation', 'fr', 'Vieille ligne', 'ihymns', 0, 'approved' FROM `tblLyricLines` WHERE `Id` = {$ids[1]}");
chk('an older row with nothing chosen appears too', str_contains($page(), 'Vieille ligne'));

/* A version of the same line in the same language from another source (the table allows one per source): it is
   not chosen, so the chosen one stays the one shown. */
$db->query("INSERT INTO `tblLyricLineTranslations` (`LineId`,`LyricsId`,`Kind`,`TargetLanguage`,`Text`,`Source`,`IsPrimary`,`Status`)
            SELECT `Id`, `LyricsId`, 'translation', 'es', 'Segunda version', 'ttml', 0, 'approved' FROM `tblLyricLines` WHERE `Id` = {$ids[0]}");
$second = ['id' => (int)$db->insert_id];
$html = $page();
chk('a second version does not replace the chosen one', str_contains($html, 'Primera linea del curador') && !str_contains($html, 'Segunda version'));

/* An edit that says nothing about the choice keeps it. */
$edited = $save(['id' => $first['id'], 'kind' => 'translation', 'targetLanguage' => 'es', 'text' => 'Primera linea corregida']);
chk('editing the chosen one without mentioning isPrimary keeps it chosen', $edited['isPrimary'] === true && str_contains($page(), 'Primera linea corregida'));

/* Choosing the other one still works. */
$save(['id' => $second['id'], 'kind' => 'translation', 'targetLanguage' => 'es', 'text' => 'Segunda version', 'isPrimary' => true]);
$html = $page();
chk('choosing the second one shows it instead', str_contains($html, 'Segunda version') && !str_contains($html, 'Primera linea corregida'));

/* A translation still waiting for review is never shown, chosen or not. */
$save(['lineId' => $ids[1], 'kind' => 'translation', 'targetLanguage' => 'de', 'text' => 'Noch nicht geprueft', 'status' => 'pending_review']);
chk('a translation waiting for review stays off the page', !str_contains($page(), 'Noch nicht geprueft'));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
