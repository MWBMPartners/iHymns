<?php

declare(strict_types=1);

/**
 * test-import-inbox-guard.php: the book import inbox keeps its promises
 * (#1766 step 3i, plan docs/plans/book-import-inbox-1766.md section 5).
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: words read from a scanned book must only reach the site through the few
 * functions built for that. This reads the code, not the database, and fails when:
 *
 *   1. an inbox file writes a song some other way;
 *   2. an inbox file names a public-domain column (only a person confirms that,
 *      D-017 to D-020);
 *   3. a file that is not on the list writes one of the eight tables;
 *   4. a function that stores or accepts words (the lyrics and review-list
 *      tables included) does not ask importSourceIsOpen(), or a call of it
 *      does not stop or count on a "no";
 *   5. code that is not staff code reads an inbox table or calls the inbox;
 *   6. anything new calls songCreateFromDraft();
 *   7. anything new stores a page file, which would have no copy (#2457).
 *
 * The files, tables, columns and song-writing functions are worked out from the
 * tree. What is allowed is listed below, exactly: a new use fails until somebody
 * reads it and adds it, and an entry nothing uses fails too.
 *
 * WHAT IT CANNOT SEE: a table name built at run time (refused in inbox files, not
 * elsewhere), a call made through a variable or an object, and whether the check
 * in rule 4 really sits inside the transaction or on every path through the
 * function. The database tests cover that.
 *
 *   php tests/php/test-import-inbox-guard.php
 *
 * @see https://www.php.net/manual/en/function.token-get-all.php
 */

$failures = 0;
function check(string $label, bool $cond, string $detail = ''): void
{
    global $failures;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . "\n";
    if (!$cond) {
        $failures++;
        if ($detail !== '') { echo '        ' . str_replace("\n", "\n        ", $detail) . "\n"; }
    }
}

$appWeb = dirname(__DIR__, 2) . '/appWeb';

/** Source with the comments blanked, using the tokenizer: a regex misreads "/*" inside a string. */
function guardStripped(string $src): string
{
    $out = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t) && ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT)) { $out .= ' '; continue; }
        $out .= is_array($t) ? $t[1] : $t;
    }
    return $out;
}

/**
 * The named functions of a file, each with its whole body, closures included
 * (tests/php/lib/php_source_units.php splits closures off, which would hide a
 * write from the function that makes it). Everything else is '(file scope)'.
 *
 * @return array<string,string>
 */
function guardFunctions(string $src): array
{
    $toks = token_get_all($src);
    $out = ['(file scope)' => ''];
    $name = null;
    $depth = 0;
    $open = 0;
    $n = count($toks);
    for ($i = 0; $i < $n; $i++) {
        $t = $toks[$i];
        $text = is_array($t) ? $t[1] : $t;
        if (is_array($t) && ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT)) { $text = ' '; }
        if ($name === null && is_array($t) && $t[0] === T_FUNCTION) {
            for ($k = $i + 1; $k < $n && is_array($toks[$k]) && $toks[$k][0] === T_WHITESPACE; $k++) { }
            if (is_array($toks[$k] ?? null) && $toks[$k][0] === T_STRING) {
                $name = $toks[$k][1];
                $open = $depth;
                $out[$name] ??= '';
            }
        }
        $out[$name ?? '(file scope)'] .= $text;
        if ($t === '{' || (is_array($t) && ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES))) {
            $depth++;
        } elseif ($t === '}') {
            $depth--;
            if ($name !== null && $depth === $open) { $name = null; }
        }
    }
    return $out;
}

/** @return list<string> the tables this code writes, one entry for each statement */
function guardWrites(string $code): array
{
    preg_match_all('/\b(?:INSERT(?:\s+IGNORE)?\s+INTO|REPLACE\s+INTO|DELETE\s+FROM|TRUNCATE(?:\s+TABLE)?|UPDATE(?:\s+IGNORE)?)\s+`?(tbl\w+)/i', $code, $m);
    return $m[1];
}

/** @return list<string> the plain function calls in this code (not methods, not declarations) */
function guardCalls(string $code): array
{
    preg_match_all('/(?<!->|::|\$|\w)(?<!function )([A-Za-z_]\w*)\s*\(/', $code, $m);
    return $m[1];
}

/* ---- the tree --------------------------------------------------------- */
$files = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($appWeb, FilesystemIterator::SKIP_DOTS)) as $f) {
    $rel = substr($f->getPathname(), strlen($appWeb) + 1);
    if ($f->getExtension() !== 'php' || preg_match('~(^|/)vendor/|^private_html/lib/~', $rel)) { continue; }
    $files[$rel] = (string)file_get_contents($f->getPathname());
}

/* The inbox's own files: by name, so the next one is picked up by itself. */
$inbox = array_values(array_filter(array_keys($files),
    static fn(string $f): bool => (bool)preg_match('~^public_html/includes/(import_(inbox|draft)\w*|lyrics_review_queue\w*)\.php$~', $f)));
sort($inbox);
check('the inbox files are found (' . count($inbox) . ')', count($inbox) >= 7);

preg_match_all('/CREATE TABLE IF NOT EXISTS\s+(tblImport\w+)/', (string)file_get_contents($appWeb . '/.sql/schema.sql'), $m);
$tables = $m[1];
preg_match('/const IMPORT_TABLES\s*=\s*\[(.*?)\];/s', $files['public_html/includes/import_inbox.php'] ?? '', $c);
preg_match_all('/tblImport\w+/', $c[1] ?? '', $cm);
check('the eight tables in schema.sql are the ones IMPORT_TABLES names', count($tables) === 8 && array_diff($tables, $cm[0]) === [] && array_diff($cm[0], $tables) === []);

$fns = [];      /* file => [function => code] */
$stripped = [];
foreach ($files as $rel => $src) {
    $stripped[$rel] = guardStripped($src);
    $fns[$rel] = guardFunctions($src);
}
$inboxFunctions = [];
foreach ($inbox as $rel) {
    foreach (array_keys($fns[$rel]) as $name) {
        if ($name !== '(file scope)') { $inboxFunctions[$name] = $rel; }
    }
}

/* ---- 1. only the shared functions write songs ------------------------- */
echo "\n1. Songs are written only by the shared functions\n";

/* Typed SQL in an inbox file: the inbox tables, and exactly these others (the review list). */
$otherTables = [
    'public_html/includes/import_inbox_decide.php' => ['tblLyrics', 'tblLyricsReviewQueue', 'tblLyricsSourceDocuments'],
    'public_html/includes/lyrics_review_queue.php' => ['tblLyrics', 'tblLyricsReviewQueue'],
    /* Removing a withdrawn book's words: its corrections' proposed words (deleted only). */
    'public_html/includes/import_inbox_remove.php' => ['tblLyricsSourceDocuments'],
];
foreach ($inbox as $rel) {
    $others = array_values(array_unique(array_diff(guardWrites($stripped[$rel]), $tables)));
    sort($others);
    check("$rel writes no other table than allowed", $others === ($otherTables[$rel] ?? []), 'writes: ' . implode(', ', $others));
    check("$rel builds no table name at run time",
        preg_match('/\b(INSERT(\s+IGNORE)?\s+INTO|REPLACE\s+INTO|DELETE\s+FROM|UPDATE)\s+`?(\{?\$|[\'"]\s*\.)/i', $stripped[$rel]) === 0);
}

/* A song-writing function is one that writes a song table, or calls one that does. */
$songTable = '/^tbl(Songs|Song(?!book)\w+|LyricLine\w*|Work\w*)$/';
$writers = [];
do {
    $grew = false;
    foreach ($fns as $rel => $list) {
        if (!str_starts_with($rel, 'public_html/')) { continue; }
        foreach ($list as $name => $code) {
            if ($name === '(file scope)' || isset($writers[$name]) || isset($inboxFunctions[$name])) { continue; }
            if (preg_grep($songTable, guardWrites($code)) !== [] || array_intersect_key(array_flip(guardCalls($code)), $writers) !== []) {
                $writers[$name] = true;
                $grew = true;
            }
        }
    }
} while ($grew);
check('the song-writing functions are found (' . count($writers) . ')', isset($writers['songCreateFromDraft'], $writers['ed2_persistComponents']));

$allowedWriters = [
    /* The new-song save, and what it does once that is committed. */
    'public_html/includes/import_inbox_decide.php' => ['songCreateAfterCommit', 'songCreateFromDraft'],
    /* An approved correction: history copy, words, running orders that follow their sections. */
    'public_html/includes/lyrics_review_queue.php' => ['ed2_ensureBaselineRevision', 'ed2_persistComponents', 'ed2_touchRevision',
        'runningOrdersWrite'],
];
foreach ($inbox as $rel) {
    $used = array_values(array_unique(array_filter(guardCalls($stripped[$rel]), static fn(string $f): bool => isset($writers[$f]))));
    sort($used);
    $want = $allowedWriters[$rel] ?? [];
    check("$rel calls only the allowed song-writing functions", $used === $want, 'calls: ' . implode(', ', $used));
}

/* ---- 2. public domain ------------------------------------------------- */
echo "\n2. No inbox file names a public-domain column\n";
preg_match('/CREATE TABLE IF NOT EXISTS\s+tblSongs\s*\((.*?)\)\s*ENGINE/s', (string)file_get_contents($appWeb . '/.sql/schema.sql'), $songs);
preg_match_all('/^\s*`?(\w*(?:PublicDomain|PdConfirmed)\w*)`?\s+[A-Z]/m', $songs[1] ?? '', $pd);
check('the public-domain columns are found (' . implode(', ', $pd[1]) . ')', count($pd[1]) >= 4);
foreach ($inbox as $rel) {
    $named = array_values(array_filter($pd[1], static fn(string $col): bool => stripos($stripped[$rel], $col) !== false));
    check("$rel names none of them", $named === [], 'names: ' . implode(', ', $named));
    /* Reading whether a song is confirmed is allowed, to warn the person approving (D-198). */
    $calls = array_values(array_filter(guardCalls($stripped[$rel]),
        static fn(string $f): bool => preg_match('/^pdConfirm/i', $f) === 1 && $f !== 'pdConfirmStatus'));
    check("$rel never confirms or removes a confirmation", $calls === [], 'calls: ' . implode(', ', $calls));
}

/* ---- 3. who writes the eight tables ----------------------------------- */
echo "\n3. Only named files write the inbox tables\n";
$named = array_merge($inbox, [
    'public_html/includes/duplicate_merge_links.php', /* a merged song keeps its inbox items */
]);
$writing = [];
foreach ($stripped as $rel => $code) {
    if (array_intersect(guardWrites($code), $tables) !== []) { $writing[] = $rel; }
}
$strangers = array_values(array_diff($writing, $named));
check('no other file writes them', $strangers === [], implode("\n", $strangers));
check('the duplicate-song merge entry is still needed', in_array('public_html/includes/duplicate_merge_links.php', $writing, true));

/* ---- 4. the book check ------------------------------------------------ */
echo "\n4. Every function that stores or accepts words asks importSourceIsOpen()\n";
$wordTables = ['tblImportRuns', 'tblImportFiles', 'tblImportPages', 'tblImportPageTexts', 'tblImportItems', 'tblImportItemEvents',
    'tblLyrics', 'tblLyricsReviewQueue', 'tblLyricsSourceDocuments'];
$accepting = ['songCreateFromDraft', 'ed2_persistComponents'];
$notWords = ['_importMove' => 'changes only an item\'s state (turn down, set aside, already there, reopen)',
    'importRunEnd' => 'closes a run as failed or stopped; records why and stores no words from the book',
    '_importClearRows' => 'removes a withdrawn book\'s words and pictures; it must work once the check is taken back'];

$body = [];
foreach ($inbox as $rel) {
    foreach ($fns[$rel] as $name => $code) {
        if ($name !== '(file scope)') { $body[$name] = $code; }
    }
}
$asks = static fn(string $name): bool => array_intersect(guardCalls($body[$name]), ['importSourceIsOpen', '_importWithRun']) !== [];
check('_importWithRun asks, so calling it counts', isset($body['_importWithRun']) && in_array('importSourceIsOpen', guardCalls($body['_importWithRun']), true));

/* A private helper is covered when everything that calls it is covered. */
$covered = static function (string $name, array $seen = []) use (&$covered, $body, $asks, $notWords): bool {
    if ($asks($name) || isset($notWords[$name])) { return true; }
    if ($name[0] !== '_' || isset($seen[$name])) { return false; }
    $seen[$name] = true;
    $callers = array_filter(array_keys($body), static fn(string $f): bool => $f !== $name && in_array($name, guardCalls($body[$f]), true));
    foreach ($callers as $caller) {
        if (!$covered($caller, $seen)) { return false; }
    }
    return $callers !== [];
};
$storing = array_values(array_filter(array_keys($body), static fn(string $f): bool =>
    array_intersect(guardWrites($body[$f]), $wordTables) !== [] || array_intersect(guardCalls($body[$f]), $accepting) !== []));
check('the storing functions are found (' . count($storing) . ')', count($storing) >= 12);
foreach ($storing as $name) {
    check("$name()", $covered($name), 'stores or accepts words without the book check');
}
foreach (array_keys($notWords) as $name) {
    check("the exemption for $name() is still needed", in_array($name, $storing, true) && !$asks($name));
}

foreach ($inbox as $rel) {
    check("$rel writes none of them outside a function", array_intersect(guardWrites($fns[$rel]['(file scope)']), $wordTables) === []);
}

/* The answer must be used: every call is `if (!importSourceIsOpen(...)) {` with
   a body that leaves or counts. Any other shape fails until this reads it. */
$ignored = [];
$asked = 0;
foreach ($stripped as $rel => $code) {
    $calls = count(array_keys(guardCalls($code), 'importSourceIsOpen', true));
    $used = preg_match_all('/\bif\s*\(\s*!\s*importSourceIsOpen\s*(\((?:[^()]++|(?1))*+\))\s*\)\s*\{[^{}]*?(?:\breturn\b|\bthrow\b|\+\+)/', $code);
    $asked += $calls;
    if ($calls !== $used) { $ignored[] = "$rel: $calls call(s), $used used"; }
}
check('the calls of importSourceIsOpen() are found (' . $asked . ')', $asked >= 8);
check('no call of importSourceIsOpen() has its answer ignored', $ignored === [], implode("\n", $ignored));

/* ---- 5. staff code only ----------------------------------------------- */
echo "\n5. Nothing outside staff code reads the inbox\n";
$mention = array_merge($named, [
    'public_html/includes/song_relocate.php',          /* renaming a song: the list of links to it */
    'public_html/manage/includes/migration-registry.php',
    '.sql/migrate-import-inbox.php',
    '.sql/schema.sql',
]);
$readers = [];
foreach ($stripped as $rel => $code) {
    /* The account export and write-gate lists name tables without reading them. */
    if (preg_match('/\b(FROM|JOIN)\s+`?tblImport\w+/i', $code) && !in_array($rel, $mention, true)) { $readers[] = $rel; }
}
check('no other file reads an inbox table', $readers === [], implode("\n", $readers));

/* Outside the inbox, its functions are called from exactly these places. */
$mayCall = [
    /* #1766 step 4: the signed-in, permission-checked book import actions. */
    'public_html/api.php'                          => ['importApi', 'importQueueApi'],
    /* Switching a book on (staff only); the answer and transaction helpers are shared. */
    'public_html/includes/songbook_visibility.php' => ['importAnswer', 'importInboxBookMayOpen', 'importInboxBookReleaseHold',
        'importRefusal', 'importTransaction'],
    /* The title-and-words comparison: no database. */
    'public_html/includes/song_importers.php'      => ['importDraftTextKey'],
    /* The page only asks whether the tables are there. */
    'public_html/manage/book-import.php'           => ['importInboxReady'],
    'public_html/manage/configuration.php'         => ['importCorrectionApprovalRule'],
    /* #1766 step 5: hands out one stored page picture, to import_scanned_books only. */
    'public_html/manage/import-file.php'           => ['importFileServeRow'],
];
$found = [];
foreach ($stripped as $rel => $code) {
    if (in_array($rel, $inbox, true)) { continue; }
    $used = array_values(array_unique(array_filter(guardCalls($code),
        static fn(string $f): bool => isset($inboxFunctions[$f]) && !isset($fns[$rel][$f]))));
    sort($used);
    if ($used !== []) { $found[$rel] = $used; }
}
ksort($mayCall);
ksort($found);
check('the inbox is called only from the listed staff code', $found === $mayCall,
    'found: ' . json_encode($found, JSON_UNESCAPED_SLASHES));

/* ---- 6. who makes a new song from a draft ----------------------------- */
echo "\n6. songCreateFromDraft() has only its listed callers\n";
$callers = [];
foreach ($fns as $rel => $list) {
    foreach ($list as $name => $code) {
        foreach (array_keys(guardCalls($code), 'songCreateFromDraft', true) as $_) { $callers[] = "$rel $name"; }
    }
}
sort($callers);
check('exactly the listed callers', $callers === [
    'public_html/includes/import_inbox_decide.php importItemAccept',   /* accepting a song in the inbox */
    'public_html/manage/editor/api2.php (file scope)',                 /* the editor's first save of a new song */
], 'found: ' . implode(', ', $callers));

/* ---- 7. page files (#2457) -------------------------------------------- */
echo "\n7. Page files are stored only by the Archive's picture fetch\n";
$newStore = 'A new way to store page files needs the copy in docs/plans/book-import-safety-2457-2459.md part 2b first.';
$fileCallers = [];
$fileInserts = [];
foreach ($stripped as $rel => $code) {
    if (in_array('importFileStore', guardCalls($code), true)) { $fileCallers[] = $rel; }
    $n = preg_match_all('/\b(?:INSERT(?:\s+IGNORE)?|REPLACE)\s+INTO\s+`?tblImportFiles\b/i', $code);
    if ($n > 0) { $fileInserts[$rel] = $n; }
}
sort($fileCallers);
check('importFileStore() is called only by the Archive code', $fileCallers === ['public_html/includes/import_inbox_archive.php'],
    $newStore . "\ncalled from: " . implode(', ', $fileCallers));
check('only importFileStore() adds a page file', $fileInserts === ['public_html/includes/import_inbox_files.php' => 1],
    $newStore . "\nadded by: " . json_encode($fileInserts));

echo "\n" . ($failures === 0 ? 'All import inbox guard checks passed.' : "$failures check(s) FAILED.") . "\n";
exit($failures === 0 ? 0 : 1);
