<?php

declare(strict_types=1);

/**
 * iHymns — a large songbook can be exported without running out of memory (#1601, D-144)
 *
 * ELI5: exporting a whole songbook used to load every song at once and then turn the lot into
 * text two or three times over. A 3,517-song book with chords died at 128 MB with an empty
 * reply. The export now reads a page of songs at a time, encodes each song once, and refuses
 * with a clear message when the server cannot give enough memory.
 *
 * Without IHYMNS_TEST_DSN the database part prints SKIP: NOT RUN, a gap, never a quiet pass.
 *
 * Mutations made, seen red, restored: (a) stop after the first page; (b) page without the SongId
 * tie-break; (c) hold the pages as arrays and encode at the end; (d) make the memory check always pass.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-editor-export-memory.php
 */

$repo = dirname(__DIR__, 2);
/* IHYMNS_TEST_WEB points a mutation proof at a broken COPY of the site. */
$web  = getenv('IHYMNS_TEST_WEB') ?: ($repo . '/appWeb/public_html');
$pass = 0; $fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SCRIPT_FILENAME'] = 'test';
if (function_exists('ini_set')) { ini_set('error_log', '/dev/null'); }

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    echo "\n$pass passed, $fail failed\n";
    exit($fail === 0 ? 0 : 1);
}
require_once $web . '/includes/config.php';
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/songbook_export_bundle.php';
require_once $web . '/includes/ihymns_interchange.php';
require_once $web . '/includes/lyric_lines_sync.php';
require_once $web . '/includes/song_relocate.php';

$c = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $c[$k] = $v; }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
const DBN = 'ihymns_t1601_export_memory';
$connect = static function () use ($c): mysqli {
    $db = new mysqli($c['host'], $c['user'], $c['pass'], '', (int)$c['port']);
    return $db;
};

/* A child run (to use its own ini settings): only ask whether the book can be exported. */
if (($argv[1] ?? '') === 'problem') {
    $db = $connect(); $db->select_db(DBN); $db->set_charset('utf8mb4');
    $GLOBALS['_mysqliConnection'] = $db;
    $p = editorSongbookExportProblem('PG');
    echo $p === null ? 'carry on' : $p['status'] . ' ' . $p['error'];
    exit;
}

echo "1. both editors check memory before reading any song\n";
$api2 = (string)file_get_contents($web . '/manage/editor/api2.php');
$v1   = (string)file_get_contents($web . '/manage/editor/api.php');
foreach (['v1 songbook_export' => [$v1, "case 'songbook_export':", 'editorSongbookExportParts('],
          'v2 songbook_export' => [$api2, "case 'songbook_export':", 'editorSongbookExportParts('],
          'v2 ihymns_export'   => [$api2, "case 'ihymns_export':", 'editorSongbookSongPages(']] as $name => [$src, $case, $read]) {
    $body = substr($src, (int)strpos($src, $case), 4000);
    $at = strpos($body, 'editorSongbookExportProblem(');
    chk("$name checks first", $at !== false && $at < (int)strpos($body, $read));
}

$db = $connect();
$db->query('DROP DATABASE IF EXISTS `' . DBN . '`');
$db->query('CREATE DATABASE `' . DBN . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->select_db(DBN);
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
$db->set_charset('utf8mb4');
$GLOBALS['_mysqliConnection'] = $db;

$db->query("INSERT INTO tblSongbooks (Abbreviation, Name) VALUES ('PG', 'Paged Book')");
$ins = $db->prepare("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES (?, ?, 'Same Title', 'PG', 'en')");
$db->begin_transaction();
$total = EDITOR_EXPORT_PAGE_SIZE * 3 + 7;
for ($n = 1; $n <= $total; $n++) {
    $id = sprintf('PG-%04d', $n);
    $number = null;   /* no numbers and one title: only the SongId decides the order between pages */
    $ins->bind_param('si', $id, $number);
    $ins->execute();
    $lines = array_fill(0, 6, "A line of song $n with a few more words in it");
    lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => $lines, 'chords' => array_fill(0, 6, 'G C D')]]);
}
$db->commit();

echo "2. a book of $total songs, read in pages, comes out whole\n";
$measure = static function (callable $f): array {
    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $out = $f();
    return [$out, memory_get_peak_usage() - $before];
};
[$paged, $pagedPeak] = $measure(static fn() => editorSongbookExportParts('PG', true));
$reply = json_decode(implode('', $paged), true);
unset($paged);
$ids = array_column($reply['songs'] ?? [], 'id');
chk('every song, once', count($ids) === $total && count(array_unique($ids)) === $total, count($ids) . ' / ' . count(array_unique($ids)));
chk('the reply keeps its shape', ($reply['ok'] ?? null) === true && ($reply['songbook']['id'] ?? null) === 'PG');
$all = SongData::forAdmin()->getSongs('PG');
chk('the songs are the ones getSongs() gives', json_decode((string)json_encode($all), true) == $reply['songs'] || count($all) === count($ids) && array_diff(array_column($all, 'id'), $ids) === []);
unset($reply);

$json = ihymnsInterchangeJson(editorSongbookSongPages('PG'), '1.0.0', '2026-12-29T00:00:00Z');
$whole = ihymnsInterchangeDocument($all, '1.0.0', '2026-12-29T00:00:00Z');
$decoded = json_decode(implode('', $json['parts']), true);
chk('the paged iHymns file holds every song', ($decoded['meta']['totalSongs'] ?? 0) === $total && count($decoded['songs'] ?? []) === $total);
chk('...and its size is the size of the file', $json['bytes'] === strlen(implode('', $json['parts'])));
$sorted = static function (array $songs): array { usort($songs, fn($a, $b) => strcmp($a['id'], $b['id'])); return $songs; };
chk('...and is the same document as building it in one go', $sorted($decoded['songs'] ?? []) === $sorted($whole['document']['songs']));
unset($decoded, $json, $whole, $all);

[, $oldPeak] = $measure(static function () {
    $rows = SongData::forAdmin()->getSongs('PG');
    return strlen((string)json_encode(['songs' => $rows]));
});
[, $pagedJsonPeak] = $measure(static fn() => ihymnsInterchangeJson(editorSongbookSongPages('PG'), '1.0.0', '2026-12-29T00:00:00Z')['bytes']);
chk('paged reading needs well under the memory of reading it all at once', $pagedPeak < $oldPeak * 0.7 && $pagedJsonPeak < $oldPeak * 0.7,
    sprintf('all at once %.1f MB, songbook_export %.1f MB, ihymns_export %.1f MB', $oldPeak / 1048576, $pagedPeak / 1048576, $pagedJsonPeak / 1048576));
$lines = $total * 6;
chk('the memory asked for covers what is used', editorSongbookExportMemoryNeeded($total, $lines) >= max($pagedPeak, $pagedJsonPeak));

echo "2b. a song deleted or added while the export runs does not shift the pages\n";
$other = $connect(); $other->select_db(DBN);
$before = array_column(SongData::forAdmin()->getSongs('PG'), 'id');
$seen = [];
foreach (editorSongbookSongPages('PG') as $i => $page) {
    foreach ($page as $song) { $seen[] = $song['id']; }
    /* first an already-read song goes (would pull the rest back), later one sorting first arrives (would push them on) */
    if ($i === 0) { $other->query("DELETE FROM tblSongs WHERE SongId = '" . $seen[0] . "'"); }
    if ($i === 1) { $other->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('PG-0000', NULL, 'Same Title', 'PG', 'en')"); }
}
sort($before); $got = $seen; sort($got);
chk('every song that was there when it started, once each', $got === $before, count($seen) . ' read, ' . count(array_unique($seen)) . ' different, missing: ' . implode(' ', array_diff($before, $seen)));
$after = array_column(SongData::forAdmin()->getSongs('PG'), 'id');
chk('the read is closed afterwards: the next one sees the changes', in_array('PG-0000', $after, true) && !in_array($seen[0], $after, true));
foreach (editorSongbookSongPages('PG') as $page) { break; }   /* given up part way */
unset($page);
$other->query("DELETE FROM tblSongs WHERE SongId = 'PG-0000'");
chk('...also when it is given up part way', !in_array('PG-0000', array_column(SongData::forAdmin()->getSongs('PG'), 'id'), true));
$other->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('" . $seen[0] . "', NULL, 'Same Title', 'PG', 'en')");
lyricLinesWriteComponents($db, $seen[0], [['type' => 'verse', 'number' => 1, 'lines' => ['A line put back'], 'chords' => ['G']]]);
$all = SongData::forAdmin()->getSongs('PG');

echo "3. a server that cannot give the memory gets a clear refusal\n";
$run = static function (array $ini): string {
    $cmd = escapeshellarg(PHP_BINARY);
    foreach ($ini as $k => $v) { $cmd .= ' -d ' . escapeshellarg("$k=$v"); }
    return trim((string)shell_exec($cmd . ' ' . escapeshellarg(__FILE__) . ' problem 2>&1'));
};
$no = $run(['memory_limit' => '16M', 'disable_functions' => 'ini_set']);
chk('413 and says why', str_starts_with($no, '413 This server does not have enough memory to export the ' . $total . ' songs of PG'), $no);
chk('a host that allows more memory carries on', $run(['memory_limit' => '16M']) === 'carry on');

$db->query('DROP DATABASE `' . DBN . '`');
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
