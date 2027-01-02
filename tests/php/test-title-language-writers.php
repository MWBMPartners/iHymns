<?php

declare(strict_types=1);

/**
 * iHymns — every write of a title's language makes the titles follow (#2544, D-232)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: reads the code for every place that writes the Language of a song or of
 * an alternative title. Each file must call songTitlesFollowLanguage() as often
 * as listed here, or be listed with the reason it does not need to. The files and
 * their writes are found in the tree, so a new writer fails until it is dealt with.
 *
 * A write counts when the SQL names the table and the Language column, or builds
 * the column (`{$column}`, `{$col}`) or the column list into that SQL.
 * Plan: docs/plans/title-case-song-titles.md section 9.4.
 */

$repo = dirname(__DIR__, 2);
$roots = [$repo . '/appWeb/public_html', $repo . '/appWeb/.sql'];

/* file => [writes found, calls expected, why a write without a call is right] */
$expected = [
    'appWeb/public_html/includes/song_create.php'        => [2, 0, 'a new song or draft: its title was just made for its language'],
    'appWeb/public_html/includes/song_importers.php'     => [1, 0, 'import of new songs: the title is made for the language they arrive with'],
    'appWeb/public_html/includes/lyrics_ingest.php'      => [2, 0, 'ingest of new songs: the title is made for the language they arrive with'],
    'appWeb/public_html/includes/song_alt_titles.php'    => [1, 0, 'a new alternative title: made for the language it is added with'],
    'appWeb/public_html/includes/song_editor_core.php'   => [1, 0, 'restore: title and language go back together, exactly as they were'],
    'appWeb/public_html/includes/duplicate_merge_words.php' => [1, 0, 'writes the words only (the column name is built, never Language)'],
    'appWeb/public_html/includes/songbook_code_capitals.php' => [1, 0, 'writes songbook-code capitals only (the column name comes from SONGBOOK_CODE_COPIES, never Language)'],
    'appWeb/public_html/includes/song_title_store.php'   => [2, 0, 'writes titles and the tick only (the column names are built, never Language)'],
    'appWeb/.sql/migrate-derive-rights-facts.php'        => [1, 0, 'writes the two rights-facts columns only'],
    'appWeb/.sql/revert-derive-rights-facts.php'         => [1, 0, 'writes the two rights-facts columns only'],
    'appWeb/public_html/includes/duplicate_merge_details.php' => [1, 1, ''],
    'appWeb/public_html/includes/language_tag_audit.php' => [1, 2, ''],
    'appWeb/public_html/manage/editor/save_song_core.php'=> [2, 1, ''],
    /* api2: the alternative-title copy (a duplicate keeps its source's language), the
       rights-facts column (not Language) and the metadata field, which calls. */
    'appWeb/public_html/manage/editor/api2.php'          => [3, 1, ''],
    'appWeb/public_html/manage/songbooks.php'            => [1, 1, ''],
    'appWeb/.sql/migrate-backfill-song-language-from-songbook.php' => [1, 1, ''],
];

/** A file's code without its comments. */
function codeOnly(string $file): string
{
    $out = '';
    foreach (token_get_all((string)file_get_contents($file)) as $t) {
        if (is_array($t)) { $out .= ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) ? ' ' : $t[1]; } else { $out .= $t; }
    }
    return $out;
}

$write = '/(?:UPDATE|INSERT\s+(?:IGNORE\s+)?INTO)\s+[`]?(?:tblSongs|tblSongAlternativeTitles|\{\$table\})[`]?(?![\w])'
       . '(?=[^;]{0,900}?(?:\bLanguage\b|\{\$col(?:umn)?\}|\$insCols|implode\())/s';

$found = [];
foreach ($roots as $root) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getExtension() !== 'php') { continue; }
        $code = codeOnly($f->getPathname());
        $writes = preg_match_all($write, $code);
        if ($writes === 0) { continue; }
        $calls = preg_match_all('/(?<!function )\bsongTitlesFollowLanguage\s*\(/', $code);
        $found[substr($f->getPathname(), strlen($repo) + 1)] = [$writes, $calls];
    }
}

$fail = 0; $pass = 0;
function chk(string $label, bool $ok, string $detail = ''): void
{
    global $fail, $pass;
    if ($ok) { $pass++; echo "  PASS  {$label}\n"; return; }
    $fail++; echo "  FAIL  {$label}" . ($detail === '' ? '' : " - {$detail}") . "\n";
}

chk('the scan finds the writers', count($found) >= 8, (string)count($found));
foreach ($found as $file => [$writes, $calls]) {
    if (!isset($expected[$file])) { chk("{$file}: writes a language and is not dealt with", false, "{$writes} write(s), {$calls} call(s)"); continue; }
    [$w, $c, $why] = $expected[$file];
    chk("{$file}: {$w} write(s), {$c} call(s)" . ($why === '' ? '' : " ({$why})"), $writes === $w && $calls === $c, "found {$writes} write(s), {$calls} call(s)");
}
foreach (array_diff(array_keys($expected), array_keys($found)) as $gone) { chk("{$gone}: listed but no longer writes a language", false); }
foreach ($expected as $file => [, $calls, $why]) { if ($calls === 0 && $why === '') { chk("{$file}: has no call and no reason", false); } }

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
