<?php

declare(strict_types=1);

/**
 * iHymns — one writer for each shared song detail and for a song's themes (#2441, plan step 9a)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the editor and (soon) "copy these details to the other songbooks" must save a detail the
 * same way. This checks the shared code and that nothing else writes a song's themes.
 *
 * DETAILED:
 *   1. ed2_songSharedFieldClean(): a truth table, no database.
 *   2. The writers on a real database: every field, refusals, themes added and removed twice.
 *      Without IHYMNS_TEST_DSN this part prints SKIP: NOT RUN.
 *   3. A search of every PHP file under appWeb for writes to tblSongTagMap (comments removed,
 *      strings split over lines or joined with "." included).
 * The editor's replies are pinned by test-song-shared-writers-endpoint.php.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-song-shared-writers.php
 *
 * Mutation proofs (made, seen red, restored): the year's upper limit changed to 2101; the writer's
 * default arm changed to write `Title`; INSERT IGNORE's "added" answer forced to true;
 * an inline tblSongTagMap INSERT put back in api2.php.
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

ini_set('error_log', '/dev/null');
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require $web . '/includes/song_editor_core.php';

echo "1. tidying a value\n";
/* [field, raw, expected value] */
$good = [
    ['firstPublishedYear', '1779', 1779], ['firstPublishedYear', 500, 500], ['firstPublishedYear', '2100', 2100],
    ['firstPublishedYear', '', null], ['firstPublishedYear', null, null], ['firstPublishedYear', 0, null], ['firstPublishedYear', -5, null],
    ['originCityId', '31', 31], ['originCityId', 0, null], ['originCityId', '', null],
    ['iswc', ' T-1 ', 'T-1'], ['iswc', '  ', null], ['iswc', null, null],
    ['originCity', ' Olney ', 'Olney'], ['originCity', '', null],
    ['ccli', ' 22025 ', '22025'], ['ccli', '', ''], ['ccli', null, ''],
    ['copyright', ' (c) ', '(c)'], ['copyright', '', ''],
    ['copyrightYears', ' 1900 ', '1900'], ['copyrightYears', null, ''],
];
foreach ($good as [$f, $raw, $want]) {
    $r = ed2_songSharedFieldClean($f, $raw);
    chk("{$f} " . json_encode($raw) . ' -> ' . json_encode($want), $r === ['ok' => true, 'value' => $want], json_encode($r));
}
foreach ([499, 2101] as $bad) {
    $r = ed2_songSharedFieldClean('firstPublishedYear', $bad);
    chk("year {$bad} is refused with 422", $r === ['ok' => false, 'value' => $bad, 'status' => 422, 'error' => 'First published year must be a year between 500 and 2100.'], json_encode($r));
}
$throws = static function (callable $f): bool {
    try { $f(); } catch (\InvalidArgumentException) { return true; }
    return false;
};
foreach (['title', 'number', 'songbook', 'lyricsPublicDomain', 'musicPublicDomain', 'copyrightHolder', 'nothing'] as $f) {
    chk("{$f} is not a shared detail", $throws(static fn() => ed2_songSharedFieldClean($f, 'x')));
}
$allListed = true;
foreach (ED2_SHARED_FIELDS as $f => $column) { $allListed = $allListed && (ED2_META_FIELDS[$f][0] ?? null) === $column; }
chk('each shared detail is an editor field with the same column', $allListed && count(ED2_SHARED_FIELDS) === 7);

echo "\n2. the writers on a real database\n";
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
} else {
    $o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
    foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
    $db->query('DROP DATABASE IF EXISTS `ihymns_t2441_writers`');
    $db->query('CREATE DATABASE `ihymns_t2441_writers` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db->select_db('ihymns_t2441_writers');
    $db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
    do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
    $GLOBALS['_mysqliConnection'] = $db;
    $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('TST', 'Test book', 1, 0)");
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('TST-1', 1, 'One', 'TST', 'en')");
    $db->query("INSERT INTO tblPlaces (Id, DisplayName) VALUES (31, 'Olney')");
    $db->query("INSERT INTO tblUsers (Id, Username, PasswordHash, Role, IsActive) VALUES (7001, 'ed', 'x', 'editor', 1)");
    $db->query("INSERT INTO tblSongTags (Id, Name, Slug) VALUES (5, 'Grace', 'grace')");

    $values = ['firstPublishedYear' => 1779, 'iswc' => 'T-345246800-1', 'ccli' => '22025', 'copyright' => '(c) A',
        'copyrightYears' => '1900', 'originCity' => 'Olney', 'originCityId' => 31];
    chk('a value is tried for every shared detail', array_keys($values) === array_keys(ED2_SHARED_FIELDS));
    $read = static fn(string $c): ?string => $db->query("SELECT `{$c}` FROM tblSongs WHERE SongId = 'TST-1'")->fetch_row()[0] === null
        ? null : (string)$db->query("SELECT `{$c}` FROM tblSongs WHERE SongId = 'TST-1'")->fetch_row()[0];
    foreach ($values as $f => $v) {
        ed2_songSharedFieldApply($db, 'TST-1', $f, $v);
        chk("{$f} is written", $read(ED2_SHARED_FIELDS[$f]) === (string)$v, var_export($read(ED2_SHARED_FIELDS[$f]), true));
    }
    foreach (['firstPublishedYear', 'iswc', 'originCity', 'originCityId'] as $f) {
        ed2_songSharedFieldApply($db, 'TST-1', $f, null);
        chk("{$f} can be emptied to nothing (not 0)", $read(ED2_SHARED_FIELDS[$f]) === null);
    }
    foreach (['title', 'lyricsPublicDomain', 'number', 'songbook'] as $f) {
        chk("the writer refuses {$f}", $throws(static fn() => ed2_songSharedFieldApply($db, 'TST-1', $f, '1')));
    }
    chk('...and the song is untouched', $read('Title') === 'One' && $read('LyricsPublicDomain') === '0' && $read('Number') === '1');

    chk('a theme is added', ed2_songTagAdd($db, 'TST-1', 5, 7001) === true);
    chk('adding it again changes nothing', ed2_songTagAdd($db, 'TST-1', 5, 7001) === false);
    chk('the person is recorded', (string)$db->query("SELECT TaggedBy FROM tblSongTagMap WHERE SongId = 'TST-1'")->fetch_row()[0] === '7001');
    chk('a theme is removed', ed2_songTagRemove($db, 'TST-1', 5) === true);
    chk('removing it again changes nothing', ed2_songTagRemove($db, 'TST-1', 5) === false);
    chk('with no person it is recorded as nobody', ed2_songTagAdd($db, 'TST-1', 5, null) === true
        && $db->query("SELECT TaggedBy FROM tblSongTagMap WHERE SongId = 'TST-1'")->fetch_row()[0] === null);
    chk('a missing song is passed over', ed2_songTagAdd($db, 'NOPE-1', 5, null) === false);
    chk('the work link needs a number', ed2_songWorkAutolink($db, 'NOPE-1') === null);
    $db->query('DROP DATABASE `ihymns_t2441_writers`');
}

echo "\n3. who writes a song's themes\n";
/* Each file allowed to write tblSongTagMap, how many statements, and why. */
$allowed = [
    'appWeb/public_html/includes/song_editor_core.php' => [3, 'the one per-song writer: add, remove, and the restore that replaces the list'],
    'appWeb/public_html/includes/tag_admin.php'        => [3, 'whole-theme work (delete or merge a theme across every song), not a change to one song'],
];
$found = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/appWeb', FilesystemIterator::SKIP_DOTS));
$scanned = 0;
foreach ($it as $file) {
    if ($file->getExtension() !== 'php') { continue; }
    $code = '';
    foreach (token_get_all((string)file_get_contents($file->getPathname())) as $t) {
        $code .= is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $t[1]) : $t;
    }
    $scanned++;
    $code = (string)preg_replace('/([\'"])\s*\.\s*([\'"])/', '', $code);
    $n = preg_match_all('/\b(?:(?:INSERT|REPLACE)(?:\s+IGNORE)?\s+INTO|DELETE(?:\s+[A-Za-z0-9_]+)?\s+FROM|UPDATE(?:\s+IGNORE)?)\s+`?tblSongTagMap\b/i', $code);
    if ($n > 0) { $found[str_replace($repo . '/', '', $file->getPathname())] = $n; }
}
chk('the search read the tree', $scanned > 300, (string)$scanned);
foreach ($found as $path => $n) {
    chk("{$path} may write song themes, {$n} statement(s)", isset($allowed[$path]) && $allowed[$path][0] === $n,
        'add or remove one theme through ed2_songTagAdd() / ed2_songTagRemove()');
}
foreach ($allowed as $path => [$count, $why]) {
    chk("allowed entry still matches: {$path} ({$why})", ($found[$path] ?? 0) === $count, (string)($found[$path] ?? 0));
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
