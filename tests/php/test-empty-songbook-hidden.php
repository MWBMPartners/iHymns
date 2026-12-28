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
 *   M5 SongData: _pdRestrictBooks() skips _healStaleZeroCounts()  -> 4c fails (stale 0 hides a book)
 *   M6 song_importers.php: one funnel recounts created books only   -> 4a and the wiring check fail
 *   M7 lyrics_ingest.php: remove the recompute                      -> 4b fails
 *   M8 duplicate_song_admin.php: remove the recompute               -> 4e fails
 *   M9 SongData: counts keyed WITHOUT strtoupper                    -> 4f fails
 */

ob_start();   /* keep output buffered so the page-fragment checks below can set a response code */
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
chk('sitemap lists only books with a visible song, in every scope', str_contains(src("$web/sitemap.xml.php"), "\$nonEmptyOnly = 'HAVING COUNT(s.SongId) > 0';"));
/* S1: every importer recounts every book it touched (created OR existing) through the one shared helper. */
$imp = src("$web/includes/song_importers.php");
chk('importers: no "recount only created books" block is left', !preg_match('/if \(!empty\(\$songbooksCreated\)\)|foreach \(\$songbooksCreated as \$abbr\)|array_unique\(\$booksCreated\)/', $imp));
chk('importers: every funnel recounts created AND existing books', substr_count($imp, '_bulkImport_recountBooks($db, $songbooksCreated, $songbooksExisting);') >= 9
    && str_contains($imp, '_bulkImport_recountBooks($db, $booksCreated, $booksExisting);'));
chk('Misc ingest recounts after creating a song', str_contains(src("$web/includes/lyrics_ingest.php"), 'songbookRecomputeSongCount($db, $abbr);'));
chk('duplicate merge recounts both songs\' books', str_contains(src("$web/includes/duplicate_song_admin.php"), 'songbookRecomputeSongCount($db, ...$bookAbbrs);'));
chk('the repair card is registered with a live probe', (bool)preg_match("/'repair-songbook-songcount'\s*=>.*?songbookCountsDrifted/s", src("$web/manage/includes/migration-registry.php")));
chk('og-image varies its caching when the public-domain rule is on', str_contains(src("$web/og-image.php"), "private, no-store"));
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

/* ---------------------------------------------------------------------------------------------------------
   4. S1 (review of #2410): a stale saved total of 0 must never hide a book that HAS songs. The test database
      has NO count triggers (schema.sql creates none), exactly like a host that disallows them, so every
      refresh below is the application's own work.
   --------------------------------------------------------------------------------------------------------- */
echo "\n4. no triggers: books that gain songs are found (S1)\n";
$_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE'] = '';
pdScopeReset();
require_once $web . '/includes/song_importers.php';
require_once $web . '/includes/lyrics_ingest.php';
require_once $web . '/includes/duplicate_song_admin.php';
require_once $web . '/includes/songbook_count.php';
$stored = static function (string $abbr) use ($db): int {
    $r = $db->query("SELECT `SongCount` FROM `tblSongbooks` WHERE `Abbreviation` = '" . $db->real_escape_string($abbr) . "'")->fetch_row();
    return (int)($r[0] ?? -1);
};

/* 4a. an EXISTING empty book + an import into it -> page found, stored total refreshed. */
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name, SongCount, IsOfficial) VALUES ('IMPX','Import Target',0,1)");
$sum = _bulkImport_processChordPro("{title: Hello Again}\n[C]Hello again\n", '1 (IMPX) - Hello Again.cho');
chk('4a import into an existing book saved a song', (int)($sum['songs_created'] ?? 0) === 1);
chk('4a the book was existing, not created', in_array('IMPX', $sum['songbooks_existing'] ?? [], true));
chk('4a stored total is refreshed to 1', $stored('IMPX') === 1);
chk('4a the page is found', (new SongData())->getSongbook('IMPX', true) !== null);

/* 4b. the Misc ingest creates a song in 'Misc' -> found. */
$db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, SongCount, IsOfficial) VALUES ('Misc','Miscellaneous',0,0)");
$db->query("UPDATE tblSongbooks SET SongCount = 0 WHERE Abbreviation = 'Misc'");
lyricsIngest_createSong($db, ['title' => 'Ingested Song'], '');
chk('4b Misc total is refreshed to 1', $stored('Misc') === 1);
chk('4b Misc page is found', (new SongData())->getSongbook('Misc', true) !== null);

/* 4c. a stale 0 (count never refreshed) is healed on read, in the page AND the list. */
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name, SongCount, IsOfficial) VALUES ('STALE','Stale Zero',0,1)");
$db->query("INSERT INTO tblSongs (SongId, Title, NormalizedTitle, SongbookAbbr, Number) VALUES ('STALE-0001','S','s','STALE',1)");
chk('4c stored total really is the stale 0', $stored('STALE') === 0);
$sdh = new SongData();
chk('4c page found despite the stale 0', ($sdh->getSongbook('STALE', true)['songCount'] ?? 0) === 1);
$listedStale = array_column(array_filter($sdh->getSongbooks(), static fn($b) => $b['id'] === 'STALE'), 'songCount');
chk('4c list shows the live count', array_values($listedStale) === [1]);
chk('4c a truly empty book is still not found', $sdh->getSongbook('EMPTY', true) === null);

/* 4d. the repair card: probe sees drift, the repair fixes it, the probe goes quiet. */
chk('4d drift is detected', songbookCountsDrifted($db) === true);
chk('4d repair corrects books', songbookRecomputeAllSongCounts($db) >= 1);
chk('4d stored total repaired', $stored('STALE') === 1);
chk('4d no drift left', songbookCountsDrifted($db) === false);
chk('4d repair is idempotent', songbookRecomputeAllSongCounts($db) === 0);

/* 4e. a merge that removes a book's last song makes the book not found. */
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name, SongCount, IsOfficial) VALUES ('LAST','Last Song Book',1,0)");
$db->query("INSERT INTO tblSongs (SongId, Title, NormalizedTitle, SongbookAbbr, Number) VALUES ('LAST-0001','Dup','dup','LAST',1)");
$db->query("INSERT INTO tblSongs (SongId, Title, NormalizedTitle, SongbookAbbr, Number) VALUES ('STALE-0002','Dup','dup','STALE',2)");
songbookRecomputeSongCount($db, 'LAST', 'STALE');
chk('4e before the merge the book is found', (new SongData())->getSongbook('LAST', true) !== null);
$m = duplicateSongMergeExecute($db, 'STALE-0002', 'LAST-0001', true, null);
chk('4e merge succeeded', ($m['ok'] ?? false) === true);
chk('4e stored total is 0 after the merge', $stored('LAST') === 0);
chk('4e the book is now not found', (new SongData())->getSongbook('LAST', true) === null);

/* 4f. restricted viewer: abbreviation case must not matter. */
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name, SongCount, IsOfficial) VALUES ('CaseB','Case Book',1,1)");
$db->query("INSERT INTO tblSongs (SongId, Title, NormalizedTitle, SongbookAbbr, Number, LyricsPublicDomain, MusicPublicDomain, LyricsPdConfirmedAt, MusicPdConfirmedAt)
            VALUES ('CASEB-0001','C','c','CASEB',1,1,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())");
$_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE'] = PD_SCOPE_HEADER_VALUE;
pdScopeReset();
chk('4f restricted viewer finds a book whose songs store the abbreviation in another case', (new SongData())->getSongbook('CaseB', true) !== null);

/* 4g. pages that list books from their own query use the same rule. */
$rows = [['Abbreviation' => 'FULL', 'n' => 1], ['Abbreviation' => 'EMPTY', 'n' => 0], ['Abbreviation' => 'COPY', 'n' => 1]];
$kept = array_column((new SongData())->filterListableBooks($rows, 'Abbreviation', 'n'), 'Abbreviation');
chk('4g restricted: only the book with a visible song is listed', $kept === ['FULL']);
$_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE'] = '';
pdScopeReset();
$kept = array_column((new SongData())->filterListableBooks($rows, 'Abbreviation', 'n'), 'Abbreviation');
chk('4g unrestricted: the empty book is dropped, the others stay', $kept === ['FULL', 'COPY']);
chk('4g staff instance: rows unchanged', count(SongData::forAdmin()->filterListableBooks($rows, 'Abbreviation', 'n')) === 3);

/* ---------------------------------------------------------------------------------------------------------
   5. The real page fragment: status and no name leak, for every viewer (review item 10).
   --------------------------------------------------------------------------------------------------------- */
echo "\n5. rendered songbook page\n";
require_once $web . '/includes/config.php';
require_once $web . '/includes/error_page.php';
$frag = static function (string $id) use ($web): array {
    $songData = new SongData();
    $bookId   = $id;
    $app      = ['Application' => ['Name' => 'iHymns']];
    http_response_code(200);
    ob_start();
    try { require $web . '/includes/pages/songbook.php'; } catch (\Throwable $e) { echo 'EXC ' . $e->getMessage(); }
    $out = (string)ob_get_clean();
    return [http_response_code(), $out];
};
foreach (['' => 'rule off', PD_SCOPE_HEADER_VALUE => 'rule on'] as $hdr => $label) {
    $_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE'] = $hdr;
    pdScopeReset();
    [$codeE, $bodyE] = $frag('EMPTY');
    [$codeN, $bodyN] = $frag('NOPE');
    chk("5 [$label] empty book answers 404 like an unknown one", $codeE === 404 && $codeN === 404);
    chk("5 [$label] empty book page does not reveal its name", !str_contains($bodyE, 'Empty Book'));
    chk("5 [$label] empty and unknown pages differ only by the abbreviation", str_replace('EMPTY', '#', $bodyE) === str_replace('NOPE', '#', $bodyN));
}
$_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE'] = '';
pdScopeReset();
[$codeF, $bodyF] = $frag('FULL');
chk('5 a book with a song answers 200 and shows its name', $codeF === 200 && str_contains($bodyF, 'Full Book'));

/* ---------------------------------------------------------------------------------------------------------
   6. The sitemap section, run against this database (review item 10).
   --------------------------------------------------------------------------------------------------------- */
echo "\n6. sitemap songbooks section\n";
$_SERVER['SCRIPT_FILENAME'] = $web . '/sitemap.xml.php';
$sitemapSrc = (string)file_get_contents($web . '/sitemap.xml.php');
$fnStart = strpos($sitemapSrc, 'function sitemapSectionSongbooks');
$fnEnd   = strpos($sitemapSrc, "\n}\n", $fnStart);
if ($fnStart === false || $fnEnd === false) {
    chk('6 found sitemapSectionSongbooks()', false);
} else {
    require_once $web . '/includes/songbook_visibility.php';
    require_once $web . '/includes/song_soft_delete.php';
    require_once $web . '/includes/sitemap_helpers.php';
    if (!function_exists('sitemapPdScopeClause')) {
        $pre = substr($sitemapSrc, 0, $fnStart);
        foreach (['sitemapPdScopeClause', 'sitemapLastmod'] as $helper) {
            if (preg_match('/function ' . $helper . '\b.*?\n}\n/s', $sitemapSrc, $mm)) { eval(str_replace('__DIR__', var_export($web, true), $mm[0])); }
        }
    }
    eval(str_replace('__DIR__', var_export($web, true), substr($sitemapSrc, $fnStart, $fnEnd - $fnStart + 2)));
    foreach (['' => 'rule off', PD_SCOPE_HEADER_VALUE => 'rule on'] as $hdr => $label) {
        $_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE'] = $hdr;
        pdScopeReset();
        $locs = implode(' ', array_column(sitemapSectionSongbooks($db, 'https://x.test')['urls'], 'loc'));
        chk("6 [$label] the empty book is not listed", !str_contains($locs, '/songbook/EMPTY'));
        chk("6 [$label] a book with a visible song is listed", str_contains($locs, '/songbook/FULL'));
    }
}

/* ---------------------------------------------------------------------------------------------------------
   7. Review leftovers (S-1, S-2, S-4, S-5).
   --------------------------------------------------------------------------------------------------------- */
echo "\n7. leftovers\n";
$_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE'] = '';
pdScopeReset();
/* S-1: a preview import writes nothing, not even a refreshed total. */
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name, SongCount, IsOfficial) VALUES ('DRYB','Dry Book',5,1)");
$db->query("UPDATE tblSongbooks SET UpdatedAt = '2020-01-02 03:04:05' WHERE Abbreviation = 'DRYB'");
_bulkImport_dryRun(true);
$sumD = _bulkImport_processChordPro("{title: Preview Song}\n[C]Preview line\n", '1 (DRYB) - Preview Song.cho');
_bulkImport_dryRun(false);
$rowD = $db->query("SELECT SongCount, UpdatedAt FROM tblSongbooks WHERE Abbreviation = 'DRYB'")->fetch_assoc();
chk('7 S-1 dry run: stored total left as it was', (int)$rowD['SongCount'] === 5);
chk('7 S-1 dry run: UpdatedAt left as it was', (string)$rowD['UpdatedAt'] === '2020-01-02 03:04:05');
/* S-2: a recount that cannot run never throws out of the importer. */
$dead = new mysqli($hh, $us, $pw, $name, $pt);
$dead->close();
$threw = false;
$prevLog = ini_set('error_log', '/dev/null');
try { _bulkImport_recountBooks($dead, ['DRYB']); } catch (\Throwable $e) { $threw = true; }
ini_set('error_log', (string)$prevLog);
chk('7 S-2 a failing recount does not throw', $threw === false);
/* S-4: the not-found text shows the id as typed, never the real code. */
[, $bodyT] = $frag('empty');
chk('7 S-4 hidden book message uses the typed id', str_contains($bodyT, '&quot;empty&quot;') && !str_contains($bodyT, '&quot;EMPTY&quot;'));
$db->query("UPDATE tblSongbooks SET IlId = 'ILB0000000099' WHERE Abbreviation = 'EMPTY'");
[, $bodyI] = $frag('ILB0000000099');
chk('7 S-4 an internal id is echoed as typed, the real code is not revealed', str_contains($bodyI, 'ILB0000000099') && !str_contains($bodyI, 'EMPTY'));
/* S-5: a parent book that is not listable is shown as no parent. */
$ids = [];
foreach (['EMPTY', 'FULL'] as $a) { $ids[$a] = (int)$db->query("SELECT Id FROM tblSongbooks WHERE Abbreviation = '$a'")->fetch_row()[0]; }
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name, SongCount, IsOfficial, ParentSongbookId, ParentRelationship) VALUES ('KIDE','Kid Of Empty',1,1,{$ids['EMPTY']},'edition'),('KIDF','Kid Of Full',1,1,{$ids['FULL']},'edition')");
$db->query("INSERT INTO tblSongs (SongId, Title, NormalizedTitle, SongbookAbbr, Number) VALUES ('KIDE-0001','K','k','KIDE',1),('KIDF-0001','L','l','KIDF',1)");
$bk = [];
foreach ((new SongData())->getSongbooks() as $b) { $bk[$b['id']] = $b; }
chk('7 S-5 list: parent that is empty => no parent', array_key_exists('KIDE', $bk) && $bk['KIDE']['parent'] === null);
chk('7 S-5 list: listable parent is kept', ($bk['KIDF']['parent']['abbreviation'] ?? '') === 'FULL');
chk('7 S-5 single: parent that is empty => no parent', (new SongData())->getSongbook('KIDE', true)['parent'] === null);
chk('7 S-5 single: listable parent is kept', ((new SongData())->getSongbook('KIDF', true)['parent']['abbreviation'] ?? '') === 'FULL');
$_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE'] = PD_SCOPE_HEADER_VALUE;
pdScopeReset();
$bk = [];
foreach ((new SongData())->getSongbooks() as $b) { $bk[$b['id']] = $b; }
chk('7 S-5 rule on: books with no visible song are gone, none shows a hidden parent', !isset($bk['KIDE']) && !isset($bk['KIDF']));
chk('7 S-5 rule on single: hidden book not found', (new SongData())->getSongbook('KIDE', true) === null);
$_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE'] = '';
pdScopeReset();

$db->query("DROP DATABASE `{$name}`");
echo "\n" . ($fail === 0 ? 'ALL PASS' : "$fail FAILED") . "\n";
exit($fail === 0 ? 0 : 1);
