<?php

declare(strict_types=1);

/**
 * iHymns — the duplicate merge never deletes (#2508, D-238)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: merging two copies of a song used to throw rows away. It now keeps the
 * other copy hidden, so nothing on the merge's path may remove a row. This reads
 * the code of every merge file (comments left out) and fails on any statement
 * that removes or overwrites whole rows.
 *
 * The file list comes from the tree: a new duplicate_merge_*.php is covered the
 * day it is added.
 */

$web = dirname(__DIR__, 2) . '/appWeb/public_html/includes';
$fail = 0;

/** The code of a PHP source, without its comments. */
function codeOnly(string $src): string
{
    $out = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) { $out .= ' '; continue; }
        $out .= is_array($t) ? $t[1] : $t;
    }
    return $out;
}

/** The code of one top-level function. */
function functionCode(string $code, string $name): string
{
    $at = strpos($code, "function {$name}(");
    if ($at === false) { return ''; }
    $end = strpos($code, "\n}", $at);
    return $end === false ? '' : substr($code, $at, $end - $at);
}

$banned = '~\bDELETE\b(?!d)|\bREPLACE\s+INTO\b|\bTRUNCATE\b~i';
$sources = [];
foreach (glob($web . '/duplicate_merge_*.php') ?: [] as $file) {
    $sources[basename($file)] = codeOnly((string)file_get_contents($file));
}
$merge = functionCode(codeOnly((string)file_get_contents($web . '/duplicate_song_admin.php')), 'duplicateSongMergeExecute');
$sources['duplicateSongMergeExecute()'] = $merge;

/* A reader that finds little would pass everything. */
if (count($sources) < 4 || strlen($merge) < 2000) {
    echo "  FAIL  the merge files were not read\n";
    exit(1);
}

foreach ($sources as $name => $code) {
    /* "ON DELETE" only describes a database link; it is not a statement. */
    $code = preg_replace('~\bON\s+DELETE\b~i', '', $code);
    $found = preg_match_all($banned, $code, $m);
    if ($found > 0) { $fail++; }
    echo ($found > 0 ? '  FAIL  ' : '  PASS  ') . "{$name} removes no rows" . ($found > 0 ? " - {$found} found" : '') . "\n";
}

echo $fail ? "\n{$fail} failed\n" : "\nAll passed\n";
exit($fail ? 1 : 0);
