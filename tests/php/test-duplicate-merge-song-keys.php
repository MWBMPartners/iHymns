<?php

declare(strict_types=1);

/**
 * iHymns — merging songs: nothing that names a song is forgotten (#2520)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: every place in the database that names a song must be either moved by a
 * merge or written down with the reason it is left.
 *
 * DETAILED: the places are read from schema.sql (foreign keys to tblSongs, and
 * text columns whose name says they hold a song or a general "thing" id). No
 * database is needed. What the moves do is proved by
 * test-duplicate-merge-keeps-records.php and the other test-duplicate-merge-*.
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/duplicate_song_admin.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    if (!$cond) { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

$sql = (string)file_get_contents($repo . '/appWeb/.sql/schema.sql');
$sql = preg_replace(["~/\*.*?\*/~s", "~COMMENT\s+'(?:[^'\\\\]|''|\\\\.)*'~s", '~--[^\n]*~'], '', $sql);
preg_match_all('~CREATE TABLE(?: IF NOT EXISTS)?\s+`?(\w+)`?\s*\((.*?)\n\)\s*ENGINE~s', $sql, $tables, PREG_SET_ORDER);
$found = [];
foreach ($tables as [, $table, $body]) {
    preg_match_all('~^\s*`?(\w+)`?\s+(?:VARCHAR|CHAR|TEXT|MEDIUMTEXT|LONGTEXT|JSON)\b~m', $body, $columns);
    foreach ($columns[1] as $column) {
        if (preg_match('~Song(?:Id|s)|^(?:EntityId|ItemId|SubjectId|TargetId|RefId)$~', $column)) { $found["{$table}.{$column}"] = true; }
    }
    preg_match_all('~FOREIGN KEY\s*\(\s*`?(\w+)`?\s*\)\s*REFERENCES\s+`?tblSongs`?\s*\(~', $body, $keys);
    foreach ($keys[1] as $column) { $found["{$table}.{$column}"] = true; }
}
/* A reader that finds little would pass everything. */
chk('the schema was read', count($found) >= 60, (string)count($found));

$listed = [];
foreach (DUPLICATE_SONG_MERGE_FK_TABLES_SINGLE as $t) { $listed[] = "{$t}.SongId"; }
foreach ([DUPLICATE_SONG_MERGE_FK_TABLES_PAIR, DUPLICATE_SONG_MERGE_SOFT_REFS] as $map) {
    foreach ($map as $t => $columns) { foreach ($columns as $c) { $listed[] = "{$t}.{$c}"; } }
}
array_push($listed, ...array_keys(DUPLICATE_SONG_MERGE_MOVED_ELSEWHERE), ...array_keys(DUPLICATE_SONG_MERGE_LEFT));

$missing = array_values(array_diff(array_keys($found), $listed));
chk('every column naming a song is moved, or left with a reason', $missing === [], implode(', ', $missing));
$stale = array_values(array_diff($listed, array_keys($found)));
chk('no list names a column the schema does not have', $stale === [], implode(', ', $stale));
$twice = array_keys(array_filter(array_count_values($listed), static fn(int $n): bool => $n > 1));
chk('no column is listed twice', $twice === [], implode(', ', $twice));
chk('every reason is written', array_filter(DUPLICATE_SONG_MERGE_LEFT, static fn(string $r): bool => trim($r) === '') === []);

/* The file named as doing a move must name the table in code, not only in a comment. */
foreach (DUPLICATE_SONG_MERGE_MOVED_ELSEWHERE as $key => $file) {
    [$table] = explode('.', $key);
    $code = '';
    foreach (token_get_all((string)file_get_contents("{$web}/includes/{$file}")) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) { continue; }
        $code .= is_array($token) ? $token[1] : $token;
    }
    /* The lists themselves do not count. */
    $code = preg_replace('~const DUPLICATE_SONG_MERGE_(?:MOVED_ELSEWHERE|LEFT) = \[.*?\n\];~s', '', $code);
    $named = $file === 'song_redirects.php' ? str_contains($code, $table)
        : preg_match("~(?:UPDATE(?: IGNORE)?\s+`?{$table}\b|'{$table}')~", $code) === 1;
    if (!$named) { chk("{$file} moves {$table}", false); }
}

echo $fail ? "\n{$fail} failed\n" : "\nAll passed\n";
exit($fail ? 1 : 0);
