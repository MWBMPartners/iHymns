<?php

declare(strict_types=1);

/**
 * test-empty-songbook-hidden.php — a songbook with no songs the viewer can see is "not found" (#2410, D-123)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the Apple apps already hide songbooks that have no songs. This proves the website agrees: asking for an
 * empty songbook (or one whose songs are all hidden by the public-domain rule) gives the same answer as a book that
 * does not exist, while a book with a visible song, and the staff screens, are unchanged. It also checks the
 * sitemap never lists such a book and that every public page asks for the filtered answer.
 *
 * Real database: IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-empty-songbook-hidden.php
 * Without it the real-rows part prints SKIP (NOT RUN); the wiring checks always run.
 *
 * MUTATIONS RUN (each turned this test red, then restored):
 *   M1 getSongbook(): delete the `$listableOnly` block            -> empty-book and PD checks fail
 *   M2 getSongbook(): drop the `< 1` count test                   -> empty-book check fails
 *   M3 songbook.php: call getSongbook($bookId) without `true`     -> wiring check fails
 *   M4 sitemap.xml.php: HAVING made conditional again             -> sitemap wiring check fails
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$fail = 0;
function chk(string $label, bool $cond): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . "\n";
    if (!$cond) { $fail++; }
}
function src(string $p): string
{
    $s = (string)file_get_contents($p);
    return (string)preg_replace('~/\*.*?\*/|(?<![:\'"])//[^\n]*~s', '', $s);   /* comments out */
}

echo "1. wiring (derived from the tree)\n";
foreach (['includes/pages/songbook.php' => '$bookId', 'index.php' => '$matches[1]', 'og-image.php' => '$songbookId'] as $f => $arg) {
    chk("$f asks for the filtered book", str_contains(src("$web/$f"), 'getSongbook(' . $arg . ', true)'));
}
chk('sitemap lists only books with a visible song, in every scope', str_contains(src("$web/sitemap.xml.php"), "\$pdHaving  = 'HAVING COUNT(s.SongId) > 0';"));
chk('AASA still routes /songbook/* (the app decides)', str_contains((string)file_get_contents("$web/.well-known/apple-app-site-association.php"), "/songbook/*"));

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - the real-rows checks did NOT run (NOT RUN).\n";
    exit($fail > 0 ? 1 : 0);
}
$hh = '127.0.0.1'; $pt = 3306; $us = 'root'; $pw = '';
foreach (explode(';', $dsn) as $kv) {
    [$k, $val] = array_pad(explode('=', $kv, 2), 2, '');
    if ($k === 'host') { $hh = $val; } if ($k === 'port') { $pt = (int)$val; } if ($k === 'user') { $us = $val; } if ($k === 'pass') { $pw = $val; }
}
mysqli_report(MYSQLI_REPORT_OFF);
$db = @new mysqli($hh, $us, $pw, '', $pt);
if ($db->connect_errno) { echo "  SKIP  cannot connect (NOT RUN).\n"; exit($fail > 0 ? 1 : 0); }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2410_empty_songbook';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/SongData.php';
require_once $web . '/includes/pd_scope.php';
$GLOBALS['_mysqliConnection'] = $db;   /* set AFTER the requires: db_mysql.php resets it */

/* EMPTY: no songs. FULL: one song, words+music confirmed public domain. COPY: one song, not confirmed. */
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name, SongCount, IsOfficial) VALUES ('EMPTY','Empty Book',0,1),('FULL','Full Book',1,1),('COPY','Copyright Book',1,1)");
$db->query("INSERT INTO tblSongs (SongId, Title, NormalizedTitle, SongbookAbbr, Number, LyricsPublicDomain, MusicPublicDomain, LyricsPdConfirmedAt, MusicPdConfirmedAt)
            VALUES ('FULL-0001','A','a','FULL',1,1,1,UTC_TIMESTAMP(),UTC_TIMESTAMP()),('COPY-0001','B','b','COPY',1,0,0,NULL,NULL)");

$_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE'] = '';   /* rule off (no channel ticked) */
pdScopeReset();
$sd = new SongData();
echo "\n2. unrestricted viewer\n";
chk('empty book, filtered => not found', $sd->getSongbook('EMPTY', true) === null);
chk('empty book, unfiltered (song page use) => still found', $sd->getSongbook('EMPTY') !== null);
chk('book with a song, filtered => found', ($sd->getSongbook('FULL', true)['id'] ?? '') === 'FULL');
chk('copyright book, filtered => found (rule off)', $sd->getSongbook('COPY', true) !== null);
chk('unknown book => not found', $sd->getSongbook('NOPE', true) === null);
chk('staff instance still sees the empty book', SongData::forAdmin()->getSongbook('EMPTY', true) !== null);
$listed = array_column($sd->getSongbooks(), 'id');
chk('list agrees with the page: empty book has count 0 there', in_array('EMPTY', $listed, true) && ($sd->getSongbook('EMPTY')['songCount'] ?? -1) === 0);

echo "\n3. public-domain scope (restricted viewer)\n";
$_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE'] = PD_SCOPE_HEADER_VALUE;
pdScopeReset();
$sd = new SongData();
chk('rule is on and viewer restricted', pdScopeRequestRestricted() === true);
chk('book whose songs are all hidden => not found', $sd->getSongbook('COPY', true) === null);
chk('book with a confirmed public-domain song => found', ($sd->getSongbook('FULL', true)['songCount'] ?? 0) === 1);
chk('empty book => not found', $sd->getSongbook('EMPTY', true) === null);
chk('staff instance unaffected by the rule', SongData::forAdmin()->getSongbook('COPY', true) !== null);

$db->query("DROP DATABASE `{$name}`");
echo "\n" . ($fail === 0 ? 'ALL PASS' : "$fail FAILED") . "\n";
exit($fail === 0 ? 0 : 1);
