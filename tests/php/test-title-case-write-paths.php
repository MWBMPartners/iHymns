<?php

declare(strict_types=1);

/**
 * iHymns — every write of a song title goes through Title Case, or says why not (#2544)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: reads all the code, finds every place that saves a title, and fails if one
 * of them is new or has lost its Title Case step.
 *
 * The list of writers is read from the tree (every INSERT / UPDATE on the three
 * title tables that names Title, or builds its column list at run time). Each file
 * that has one must appear below with the number of writers it has and how many
 * times it calls the rule. Plan: docs/plans/title-case-song-titles.md section 8.
 *
 *   php tests/php/test-title-case-write-paths.php
 */

$root = dirname(__DIR__, 2);
$fail = 0; $pass = 0;
function tcw(string $label, bool $ok, string $detail = ''): void
{
    global $fail, $pass;
    if ($ok) { $pass++; echo "  PASS  {$label}\n"; return; }
    $fail++; echo "  FAIL  {$label}" . ($detail === '' ? '' : " - {$detail}") . "\n";
}

/** The file's code with comments removed (strings kept: the SQL lives in them). */
function tcwCode(string $file): string
{
    $out = '';
    foreach (token_get_all((string)file_get_contents($file)) as $t) {
        if (!is_array($t)) { $out .= $t; continue; }
        if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) { $out .= ' '; continue; }
        $out .= $t[1];
    }
    return $out;
}

/** How many statements in $code save a title, or build their column list at run time. */
function tcwWriters(string $code): int
{
    $n = 0;
    preg_match_all('/(INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO|UPDATE)\s+`?(?:tblSongs|tblSongAlternativeTitles|tblWorks)`?(?![A-Za-z_])/', $code, $m, PREG_OFFSET_CAPTURE);
    foreach ($m[0] as $i => [$match, $at]) {
        $rest = substr($code, $at + strlen($match), 420);
        $rest = preg_split("/'\\s*\\)\\s*;|\"\\s*\\)\\s*;/", $rest)[0];
        if (stripos($m[1][$i][0], 'UPDATE') === 0) {
            $set = preg_split('/\bWHERE\b/', $rest)[0];
            $n += preg_match('/\bSET\b.*(\bTitle`?\s*=|\{\$column\}`?\s*=|implode\()/s', $set) ? 1 : 0;
        } else {
            $cols = preg_split('/\bVALUES\b|\bSELECT\b/', $rest)[0];
            $n += preg_match('/\bTitle\b|implode\(/', $cols) ? 1 : 0;
        }
    }
    return $n;
}

/** Calls of $name (not its definition). */
function tcwCalls(string $code, string $name): int
{
    return preg_match_all('/(?<!function )(?<![A-Za-z0-9_>])' . preg_quote($name, '/') . '\s*\(/', $code);
}

const P = 'appWeb/public_html/';
/* file => [writers, [function => calls that must be there], why the rest need none] */
$expected = [
    P . 'api.php'                        => [2, ['songWorkTitleForSave' => 2], 'works added and edited by the API'],
    P . 'manage/works.php'               => [2, ['songWorkTitleForSave' => 2], 'works added and edited on the admin page'],
    P . 'includes/work_admin.php'        => [6, ['songTitleToSave' => 1],
        'find-or-create converts; _workAdminCreateWork copies a stored song title; workPersistExtraFields and the number fill (#2604) never set Title'],
    P . 'includes/work_pairs.php'        => [1, [], 'undoing a join puts the retired work back exactly as it was stored (#2604)'],
    P . 'includes/song_importers.php'    => [1, ['songTitleToSave' => 1], 'every import format'],
    P . 'includes/lyrics_ingest.php'     => [2, ['songTitleToSave' => 1], 'lyrics ingest, on create only'],
    P . 'includes/song_alt_titles.php'   => [1, ['songTitleToSave' => 1], 'alternative titles'],
    P . 'includes/song_create.php'       => [2, ['songTitleToSave' => 1, 'songInsertNewRow' => 1], 'the new-song draft is converted before the row is inserted'],
    P . 'manage/editor/api2.php'         => [3, ['songTitleToSave' => 2, 'songInsertNewRow' => 2],
        'create_song and the Title field convert; duplicate_song copies stored titles (row and alternative titles)'],
    P . 'manage/editor/save_song_core.php' => [2, ['songTitleToSave' => 1], 'whole-song save, only when the title changed'],
    P . 'includes/song_editor_core.php'  => [1, [], 'revision restore puts back exactly what was stored'],
    P . 'includes/title_case_cleanup.php'  => [0, ['songTitleCase' => 2, 'titleCleanupWrite' => 2], 'the clean-up writes the rule\'s own answer and puts it back on undo'],
    P . 'includes/song_title_store.php'    => [3, [], 'titleCleanupWrite(): writes an answer of the rule already worked out (clean-up, or a language set later)'],
    P . 'includes/song_title_language.php' => [0, ['titleCleanupWrite' => 1, 'songTitleCase' => 1], 'a language set later (D-232)'],
    P . 'includes/duplicate_merge_words.php' => [1, [], 'merge copies the search text columns, never a title'],
    'appWeb/.sql/backfill-works-from-iswc.php' => [1, [], 'copies a stored song title into a work'],
];
$found = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/appWeb', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') { continue; }
    $rel = substr($f->getPathname(), strlen($root) + 1);
    if (str_contains($rel, '/vendor/') || str_starts_with($rel, 'appWeb/private_html/')) { continue; }
    $n = tcwWriters(tcwCode($f->getPathname()));
    if ($n > 0) { $found[$rel] = $n; }
}
ksort($found);
tcw('the scan finds title writers at all', count($found) >= 8, (string)count($found));

foreach ($found as $rel => $n) {
    tcw("{$rel}: a known writer of titles", isset($expected[$rel]), "{$n} statement(s): use the rule or add the reason it needs none");
}
foreach ($expected as $rel => [$writers, $calls, $why]) {
    tcw("{$rel}: {$writers} writer(s) ({$why})", ($found[$rel] ?? 0) === $writers, 'found ' . ($found[$rel] ?? 0));
    $code = tcwCode($root . '/' . $rel);
    foreach ($calls as $fn => $count) {
        $got = tcwCalls($code, $fn);
        tcw("{$rel}: calls {$fn}() {$count} time(s)", $got === $count, "found {$got}");
    }
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
