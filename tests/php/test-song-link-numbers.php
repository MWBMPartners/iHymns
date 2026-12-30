<?php

declare(strict_types=1);

/**
 * iHymns — two linkings at once (#2441)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: two people who link unrelated songs at the same moment must get two
 * groups, not one; and a song removed while a link waits is not linked.
 *
 * DETAILED: each linking runs in its own PHP process against one database. A
 * trigger makes every insert into tblSongLinks wait a second, so the two
 * overlap every time.
 *
 * Without IHYMNS_TEST_DSN this prints SKIP loudly and exits 0: NOT RUN.
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-song-link-numbers.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$dsn  = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2441_numbers');
$child = ($argv[1] ?? '') === 'child';
if ($child && ($argv[4] ?? '') !== '') { define('SONG_LINK_NUMBER_WAIT', (int)$argv[4]); }
ini_set('error_log', '/dev/null');
$_SERVER['HTTP_HOST'] = 'example.test'; $_SERVER['SCRIPT_FILENAME'] = 'test';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
if (!$child) {
    $db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
    $db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}
$db->select_db(DB_NAME);
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/lyric_lines_sync.php';
require_once $web . '/includes/song_link_admin.php';
require_once $web . '/includes/duplicate_song_admin.php';
$GLOBALS['_mysqliConnection'] = $db;

if ($child) {
    [$what, $arg] = [$argv[2], explode(',', $argv[3])];
    try {
        $r = match ($what) {
            'add'  => songLinkAdd($db, $arg[0], $arg[1], '', null),
            'set'  => songLinkSet($db, $arg, null),
            'auto' => duplicateSongAutoLink($db, null, $arg),
        };
    } catch (\Throwable $e) {
        $r = ['ok' => false, 'error' => 'threw ' . $e->getMessage()];
    }
    echo json_encode($r);
    exit(0);
}

$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

$text = array_map(static fn(int $i): string => "one{$i} two{$i} three{$i} four{$i} five{$i} six{$i}", range(1, 6));
$add = static function (string $id, string $ccli = '') use ($db, $text): void {
    [$book, $number] = explode('-', $id);
    $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('{$book}', '{$book}', 1, 0)");
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language, Ccli) VALUES ('{$id}', {$number}, 'Song', '{$book}', 'en', '{$ccli}')");
    if ($ccli !== '') { lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => $text]]); }
};
$group = static fn(string $id): int => (int)($db->query("SELECT GroupId FROM tblSongLinks WHERE SongId = '{$id}'")->fetch_row()[0] ?? 0);
$start = static function (string $what, string $ids, string $wait = ''): array {
    $p = proc_open([PHP_BINARY, __FILE__, 'child', $what, $ids, $wait], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    return [$p, $pipes];
};
$end = static function (array $run): array {
    [$p, $pipes] = $run;
    $out = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    return json_decode($out, true) ?? ['ok' => false, 'error' => $out];
};

foreach (['AA-1', 'BB-1', 'CC-1', 'DD-1', 'AA-2', 'BB-2', 'CC-2', 'DD-2', 'AA-3', 'BB-3', 'AA-5', 'BB-5', 'AA-6', 'BB-6'] as $id) { $add($id); }
$add('AA-4', '44444');
$add('BB-4', '44444');
$db->query('CREATE TRIGGER slow_link BEFORE INSERT ON tblSongLinks FOR EACH ROW BEGIN DO SLEEP(1); END');

$together = static function (string $label, array $first, array $second, array $pairs) use ($start, $end, $group): void {
    $one = $start(...$first);
    $two = $start(...$second);
    $r = [$end($one), $end($two)];
    [[$a, $b], [$c, $d]] = $pairs;
    chk($label, ($r[0]['ok'] ?? false) && ($r[1]['ok'] ?? false) && $group($a) > 0 && $group($a) === $group($b)
        && $group($c) > 0 && $group($c) === $group($d) && $group($a) !== $group($c),
        json_encode([$r, $group($a), $group($c)]));
};
$together('two pairs added at once get two groups', ['add', 'AA-1,BB-1'], ['add', 'CC-1,DD-1'], [['AA-1', 'BB-1'], ['CC-1', 'DD-1']]);
$together('a pair and a ticked set at once get two groups', ['add', 'AA-2,BB-2'], ['set', 'CC-2,DD-2'], [['AA-2', 'BB-2'], ['CC-2', 'DD-2']]);
$list = duplicateSongAutoLink($db, null, null)['groups'] ?? [];
chk('the automatic linker has one group to offer', count($list) === 1, json_encode($list));
$together('the automatic linker and a person at once get two groups', ['auto', (string)($list[0]['key'] ?? 'none')], ['set', 'AA-3,BB-3'], [['AA-4', 'BB-4'], ['AA-3', 'BB-3']]);

/* Removed while the link waits for its turn at the song. */
$other = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
foreach (['add' => 'AA-5,BB-5', 'set' => 'AA-6,BB-6'] as $what => $ids) {
    $removed = explode(',', $ids)[1];
    $other->begin_transaction();
    $other->query("UPDATE tblSongs SET IsDeleted = 1 WHERE SongId = '{$removed}'");
    $run = $start($what, $ids);
    sleep(2);
    $other->commit();
    $r = $end($run);
    chk("{$what}: a song removed meanwhile is not linked", ($r['status'] ?? 0) === 404 && $group($removed) === 0, json_encode($r));
}

/* Somebody else keeps the turn: refused, nothing written. */
$other->query("SELECT GET_LOCK(CONCAT('songlinkgroup:', MD5(DATABASE())), 0)");
$add('AA-7');
$add('BB-7');
foreach (['add', 'set'] as $what) {
    $r = $end($start($what, 'AA-7,BB-7', '1'));
    chk("{$what}: no turn, no link", ($r['status'] ?? 0) === 503 && ($r['reason'] ?? '') === 'busy' && $group('AA-7') === 0, json_encode($r));
}
$other->close();

$db->query('DROP DATABASE `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
