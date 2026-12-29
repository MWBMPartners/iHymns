<?php

declare(strict_types=1);

/**
 * test-lock-check-catches.php — no swallowed error on the lock path goes unconsidered (decision D-178)
 * ============================================================================
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: the site decides whether to show a song's words, and whether a phone should delete its saved copy, by
 * asking the database many small questions. Some code quietly carries on when a question fails. This walks all
 * that code and insists that every such place either leaves a note ("a check failed") or says why it need not.
 *
 * HOW the list is made (from the tree, never typed): start at the API actions and the song page named below,
 * follow every function and method call by name through includes/, manage/includes/ and api.php, and collect
 * every `catch`. In the files whose job is the decision itself (the DECISION pattern) every catch counts, even
 * one nothing reached. Calls made through a variable or a string cannot be followed.
 *
 * Each catch must either call accessCheckFailed($e) / pdScopeNoteFailedRead($e), or carry
 * `@lock-check-ignore: <why ignoring it cannot show words or delete a saved copy>` inside its braces.
 *
 *   php tests/php/test-lock-check-catches.php
 *
 * Mutation-proven (rule #34), each made once, seen red, put back: the note removed from licence_registry.php;
 * a marker removed from SongData.php; a new unmarked catch added to a function reached only by a call.
 */

ini_set('memory_limit', '768M');   /* every PHP file is held as tokens at once */

const ROOT_ACTIONS = ['app_status', 'auth_me', 'offline_songs', 'offline_manifest', 'bulk_songs', 'bulk_audio', 'song_detail', 'song_data', 'random'];
const DECISION = '~/(licence_registry|licences|ccli_validator|access_[a-z_]+|content_[a-z_]+|gating_[a-z_]+|pd_scope[a-z_]*|service_mode|pd_confirm|offline_download)\.php$~';

$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$fail = 0;
function ok(bool $c, string $m): void { global $fail; if ($c) { echo "  PASS  $m\n"; } else { $fail++; echo "  FAIL  $m\n"; } }

/** All tokens of a file (comments kept), and the positions of those that are code. */
function lexed(string $file): array
{
    static $cache = [];
    if (!isset($cache[$file])) {
        $all = PhpToken::tokenize((string)file_get_contents($file));
        $code = array_values(array_filter($all, static fn(PhpToken $t): bool => !$t->isIgnorable()));
        $cache[$file] = [$all, $code];
    }
    return $cache[$file];
}

/** Index of the brace that closes the one at or after $i. */
function closing(array $t, int $i): int
{
    for ($depth = 0, $n = count($t); $i < $n; $i++) {
        if ($t[$i]->text === '{' || $t[$i]->id === T_CURLY_OPEN || $t[$i]->id === T_DOLLAR_OPEN_CURLY_BRACES) {
            $depth++;
        } elseif ($t[$i]->text === '}' && --$depth === 0) {
            return $i;
        }
    }
    return $n - 1;
}

/** Names called between two code positions. */
function calledNames(array $code, int $from, int $to): array
{
    $names = [];
    for ($i = $from; $i < $to; $i++) {
        if (($code[$i]->id === T_STRING || $code[$i]->id === T_NAME_FULLY_QUALIFIED)
            && ($code[$i + 1]->text ?? '') === '(' && ($code[$i - 1]->id ?? 0) !== T_FUNCTION && ($code[$i - 1]->id ?? 0) !== T_NEW) {
            $names[ltrim($code[$i]->text, '\\')] = true;
        }
    }
    return $names;
}

$api = $web . '/api.php';
$page = $web . '/includes/pages/song.php';
$files = array_merge(glob($web . '/includes/*.php'), glob($web . '/manage/includes/*.php'), [$api, $page]);

$functions = [];
foreach ($files as $file) {
    [, $code] = lexed($file);
    for ($i = 0, $n = count($code); $i < $n; $i++) {
        if ($code[$i]->id !== T_FUNCTION || ($code[$i + 1]->id ?? 0) !== T_STRING) {
            continue;
        }
        for ($j = $i; $code[$j]->text !== '{' && $code[$j]->text !== ';'; $j++) {
        }
        if ($code[$j]->text === '{') {
            $functions[$code[$i + 1]->text][] = [$file, $i, closing($code, $j)];
        }
    }
}

/* Each region is [file, first code position, last]. Roots: the named API cases, and the whole song page. */
$regions = [];
$found = [];
[, $code] = lexed($api);
for ($i = 0, $n = count($code); $i < $n; $i++) {
    if ($code[$i]->id !== T_CASE || !in_array(trim($code[$i + 1]->text, "'\""), ROOT_ACTIONS, true) || $code[$i + 2]->text !== ':') {
        continue;
    }
    $found[trim($code[$i + 1]->text, "'\"")] = true;
    for ($j = $i + 3, $depth = 0; $j < $n; $j++) {
        if ($code[$j]->text === '{' || $code[$j]->id === T_CURLY_OPEN) {
            $depth++;
        } elseif ($code[$j]->text === '}') {
            $depth--;
        } elseif ($depth === 0 && ($code[$j]->id === T_CASE || $code[$j]->id === T_DEFAULT)) {
            break;
        }
        if ($depth < 0) {
            break;
        }
    }
    $regions[] = [$api, $i, $j];
}
[, $code] = lexed($page);
$regions[] = [$page, 0, count($code) - 1];
ok(count($found) === count(ROOT_ACTIONS), 'every starting API action was found (' . count($found) . ' of ' . count(ROOT_ACTIONS) . ')');

$queue = [];
foreach ($regions as [$file, $from, $to]) {
    $queue += calledNames(lexed($file)[1], $from, $to);
}
$queue = array_keys($queue);
$seen = [];
while ($queue) {
    $name = array_pop($queue);
    if (isset($seen[$name]) || !isset($functions[$name])) {
        continue;
    }
    $seen[$name] = true;
    foreach ($functions[$name] as [$file, $from, $to]) {
        $regions[] = [$file, $from, $to];
        foreach (array_keys(calledNames(lexed($file)[1], $from, $to)) as $next) {
            $queue[] = $next;
        }
    }
}
$reached = [];
foreach ($regions as [$file]) {
    $reached[$file] = true;
}
foreach (array_keys($reached) as $file) {
    if (preg_match(DECISION, $file)) {
        $regions[] = [$file, 0, count(lexed($file)[1]) - 1];
    }
}

$catches = [];
foreach ($regions as [$file, $from, $to]) {
    [$all, $code] = lexed($file);
    for ($i = $from; $i <= $to; $i++) {
        if ($code[$i]->id === T_CATCH) {
            $catches[$file . ':' . $code[$i]->line . ':' . $code[$i]->pos] = [$file, $code[$i]->line, $code[$i]->pos];
        }
    }
}

$bare = [];
foreach ($catches as [$file, $line, $pos]) {
    [$all] = lexed($file);
    for ($i = 0; $all[$i]->pos !== $pos; $i++) {
    }
    while ($all[$i]->text !== '{') {
        $i++;
    }
    $end = closing($all, $i);
    $body = [];
    $marked = false;
    for ($k = $i; $k <= $end; $k++) {
        if ($all[$k]->id === T_CATCH) {   /* a catch inside this one answers only for itself */
            while ($all[$k]->text !== '{') {
                $k++;
            }
            $k = closing($all, $k);
            continue;
        }
        if ($all[$k]->is([T_COMMENT, T_DOC_COMMENT])) {
            $marked = $marked || preg_match('/@lock-check-ignore:\s*\S.{10,}/', $all[$k]->text) === 1;
        } elseif (!$all[$k]->isIgnorable()) {
            $body[] = $all[$k]->text;
        }
    }
    if (!$marked && preg_match('/\b(accessCheckFailed|pdScopeNoteFailedRead) \( (?!\))/', implode(' ', $body)) !== 1) {
        $bare[] = str_replace($web . '/', '', $file) . ':' . $line;
    }
}
sort($bare);
ok(count($catches) >= 150 && count($reached) >= 40, count($catches) . ' catches in ' . count($reached) . ' files were walked');
ok($bare === [], count($bare) . ' catches neither note the failure nor say why not' . ($bare ? ":\n        " . implode("\n        ", $bare) : ''));

echo $fail ? "lock check catches: $fail failed\n" : "lock check catches: all passed\n";
exit($fail ? 1 : 0);
