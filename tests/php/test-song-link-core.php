<?php

declare(strict_types=1);

/**
 * iHymns — the one counterpart-link core (#2441 step 3)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: linking songs as "the same hymn" is done in one place, and two groups
 * can be joined after you have seen who is in each.
 *
 * DETAILED: the source half checks that api2.php and the duplicate-songs page
 * call includes/song_link_admin.php. The database half builds tables from
 * schema.sql and calls songLinkSet() and songLinkJoinGroups().
 *
 * Without IHYMNS_TEST_DSN the database half prints SKIP loudly: NOT RUN.
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-song-link-core.php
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

echo "who writes links\n";
$api2 = (string)file_get_contents($web . '/manage/editor/api2.php');
$page = (string)file_get_contents($web . '/manage/duplicate-songs.php');
foreach (['api2.php' => $api2, 'duplicate-songs.php' => $page] as $name => $src) {
    chk("{$name} does not write tblSongLinks itself", !preg_match('/(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?tblSongLinks\b/i', $src));
}
chk('api2.php adds and removes through the core', str_contains($api2, 'songLinkAdd($db') && str_contains($api2, 'songLinkRemove($db'));
chk('the page links through the core', str_contains($page, 'songLinkSet($db'));

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    echo "\n{$pass} passed, {$fail} failed\n";
    exit($fail ? 1 : 0);
}
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2441_links');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
$db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
$db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->select_db(DB_NAME);
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
$_SERVER['HTTP_HOST'] = 'example.test'; $_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/song_link_admin.php';

$db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('TST', 'Test', 1, 0)");
for ($i = 1; $i <= 7; $i++) {
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('TST-{$i}', {$i}, 'Song {$i}', 'TST', 'en')");
}
$rows = static function () use ($db): array {
    $out = [];
    $r = $db->query('SELECT SongId, GroupId, Note, Origin FROM tblSongLinks ORDER BY SongId');
    while ($x = $r->fetch_assoc()) { $out[$x['SongId']] = $x; }
    return $out;
};
$group = static fn(string $id): int => (int)($rows()[$id]['GroupId'] ?? 0);

echo "\nlinking a set\n";
if (!function_exists('songLinkSet') || !function_exists('songLinkJoinGroups')) { chk('the core has songLinkSet() and songLinkJoinGroups()', false); exit(1); }
$r = songLinkSet($db, ['TST-1', 'TST-2'], null);
chk('two free songs get one new group', $r['ok'] && $r['added'] === 2 && $group('TST-1') === $r['groupId'] && $group('TST-2') === $r['groupId']);
$r = songLinkSet($db, ['TST-1', 'TST-3'], null);
chk('a free song joins the group of the other', $r['ok'] && $r['added'] === 1 && $group('TST-3') === $group('TST-1'));
$r = songLinkSet($db, ['TST-1', 'TST-99'], null);
chk('an unknown song is refused with 404', !$r['ok'] && $r['status'] === 404 && $r['error'] === 'Song not found: TST-99');
songLinkSet($db, ['TST-4', 'TST-5'], null);
$before = $rows();
$r = songLinkSet($db, ['TST-1', 'TST-4'], null);
chk('two groups are refused with 409 and nothing changes', !$r['ok'] && $r['status'] === 409 && $rows() === $before);

echo "\njoining two groups\n";
$db->query("UPDATE tblSongLinks SET Note = 'kept', Origin = 'auto-ccli' WHERE SongId = 'TST-5'");
$before = $rows();
$r = songLinkJoinGroups($db, ['TST-4', 'TST-1', 'TST-6'], null, true);
$a = $group('TST-1'); $b = $group('TST-4');
chk('the preview lists every member of both groups', $r['ok'] && $r['preview'] === true
    && ($r['groups'][$a] ?? null) === ['TST-1', 'TST-2', 'TST-3'] && ($r['groups'][$b] ?? null) === ['TST-4', 'TST-5']
    && $r['added'] === ['TST-6'] && $r['groupId'] === min($a, $b), json_encode($r));
chk('the preview writes nothing', $rows() === $before);
$r = songLinkJoinGroups($db, ['TST-4', 'TST-1', 'TST-6'], null, false);
$after = $rows();
chk('all members of both groups and the free song are in the lower group', $r['ok']
    && array_values(array_unique(array_map(static fn($i) => $group("TST-{$i}"), [1, 2, 3, 4, 5, 6]))) === [min($a, $b)]);
chk('a moved row keeps its note and origin', ($after['TST-5']['Note'] ?? '') === 'kept' && ($after['TST-5']['Origin'] ?? '') === 'auto-ccli');
$r = songLinkJoinGroups($db, ['TST-1', 'TST-7'], null, false);
chk('songs that are not in two groups are refused with 409', !$r['ok'] && $r['status'] === 409 && $group('TST-7') === 0);

$db->query('DROP DATABASE `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
