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

/* TST-1..7 are each in a book of their own (a counterpart is in ANOTHER songbook). */
$add = static function (string $id, int $num, string $book) use ($db): void {
    $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('{$book}', '{$book}', 0, 0)");
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$num}, 'Song {$id}', '{$book}', 'en')");
};
for ($i = 1; $i <= 7; $i++) { $add("TST-{$i}", $i, "BK{$i}"); }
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
foreach ([['TST-7', 'tst-7'], ['TST-7'], []] as $one) {
    $r = songLinkSet($db, $one, null);
    chk('fewer than two different songs is refused: ' . json_encode($one), !$r['ok'] && ($r['status'] ?? 0) === 400 && $group('TST-7') === 0, json_encode($r));
}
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

echo "\ntwo songs of one songbook are never linked\n";
$db->query('DELETE FROM tblSongLinks');
foreach (['TWO-1' => 'TWO', 'TWO-2' => 'TWO', 'TWO-3' => 'TWO', 'OTH-1' => 'OTH', 'OTH-2' => 'OTH', 'OLD-1' => 'OLD', 'OLD-2' => 'OLD', 'NEW-1' => 'NEW'] as $id => $book) {
    $add($id, (int)substr($id, 4), $book);
}
$refused = static fn(array $r): bool => !$r['ok'] && $r['status'] === 422 && ($r['reason'] ?? '') === 'same_songbook' && str_contains($r['error'], 'same songbook');
$r = songLinkSet($db, ['TWO-1', 'TWO-2'], null);
chk('the page core refuses two songs of one book', $refused($r) && $rows() === [], json_encode($r));
$r = songLinkSet($db, ['TST-1', 'TWO-1', 'TWO-2'], null);
chk('and a set that holds two such songs, writing nothing', $refused($r) && $rows() === [], json_encode($r));
$r = songLinkAdd($db, 'TWO-1', 'TWO-2', '', null);
chk('the pair core (editor and API) refuses them too', $refused($r) && $rows() === [], json_encode($r));
songLinkSet($db, ['TWO-1', 'TST-1'], null);
$before = $rows();
chk('a second song of a book cannot join its group (set)', $refused(songLinkSet($db, ['TST-1', 'TWO-2'], null)) && $rows() === $before);
chk('nor through the pair core, from either side', $refused(songLinkAdd($db, 'TWO-2', 'TST-1', '', null))
    && $refused(songLinkAdd($db, 'TST-1', 'TWO-2', '', null)) && $rows() === $before);
songLinkSet($db, ['TWO-3', 'TST-2'], null);
$before = $rows();
chk('two groups holding one book cannot be joined, nor previewed', $refused(songLinkJoinGroups($db, ['TST-1', 'TST-2'], null, true))
    && $refused(songLinkJoinGroups($db, ['TST-1', 'TST-2'], null, false)) && $rows() === $before);
chk('one check covers a whole list before anything is written', function_exists('songLinkSameBookRefusal')
    && $refused(songLinkSameBookRefusal($db, ['OTH-1', 'TST-3', 'OTH-2']) ?? ['ok' => true])
    && songLinkSameBookRefusal($db, ['OTH-1', 'TST-3']) === null);
/* A same-book link made before this rule stays, and can still gain a song from another book. */
$db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES (90, 'OLD-1', ''), (90, 'OLD-2', '')");
$r = songLinkSet($db, ['OLD-1', 'NEW-1'], null);
chk('an existing same-book link is left alone', $r['ok'] && $group('OLD-1') === 90 && $group('OLD-2') === 90 && $group('NEW-1') === 90, json_encode($r));
chk('and re-saving its pair changes nothing', songLinkAdd($db, 'OLD-1', 'OLD-2', '', null)['ok'] === true);
/* The check is made again once the songs are locked. Another connection holds a
   member of the group, adds a second song of one book to it, and only then lets
   go: the link waiting behind it must see that and refuse. */
echo "\ntwo people linking at once\n";
$race = static function (string $call, string $locked, string $meanwhile) use ($db, $web): array {
    $other = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
    $other->begin_transaction();
    $other->query("SELECT SongId FROM tblSongs WHERE SongId = '{$locked}' FOR UPDATE");
    $code = '';
    foreach (['DB_HOST', 'DB_PORT', 'DB_USER', 'DB_PASS', 'DB_NAME'] as $c) { $code .= "define('{$c}', " . var_export(constant($c), true) . ');'; }
    $code .= "\$_SERVER['HTTP_HOST']='example.test'; \$_SERVER['SCRIPT_FILENAME']='test';"
        . 'require ' . var_export($web . '/includes/db_mysql.php', true) . ';'
        . 'require ' . var_export($web . '/includes/song_link_admin.php', true) . ';'
        . "\$db = getDbMysqli(); echo json_encode({$call});";
    $child = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    /* Until the child is waiting for the lock, or has finished without one. */
    for ($i = 0; $i < 100 && proc_get_status($child)['running']; $i++) {
        usleep(100000);
        if ((int)$db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.INNODB_TRX WHERE trx_state = 'LOCK WAIT'")->fetch_row()[0] > 0) { break; }
    }
    $other->query($meanwhile);
    $other->commit();
    $out = (string)stream_get_contents($pipes[1]) ?: (string)stream_get_contents($pipes[2]);
    proc_close($child);
    $other->close();
    return (array)json_decode($out, true) + ['raw' => $out];
};
$books = static fn(int $g): int => (int)$db->query("SELECT COUNT(*) FROM tblSongLinks l JOIN tblSongs s ON s.SongId = l.SongId WHERE l.GroupId = {$g} AND s.SongbookAbbr = 'TWO'")->fetch_row()[0];
$fresh = static function () use ($db): void {
    $db->query('DELETE FROM tblSongLinks');
    $db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES (5, 'OTH-1', ''), (5, 'TST-1', '')");
};
foreach (['the pair core' => "songLinkAdd(\$db, 'TWO-2', 'OTH-1', '', null)", 'the set core' => "songLinkSet(\$db, ['OTH-1', 'TWO-2'], null)"] as $name => $call) {
    $fresh();
    $r = $race($call, 'OTH-1', "INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES (5, 'TWO-1', '')");
    chk("{$name} checks again after the lock", $refused($r + ['ok' => true, 'error' => '']) && $books(5) === 1, $r['raw']);
}
$fresh();
$db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES (6, 'TWO-2', ''), (6, 'TST-2', '')");
$r = $race("songLinkJoinGroups(\$db, ['TST-1', 'TST-2'], null, false)", 'OTH-1', "INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES (5, 'TWO-1', '')");
chk('joining checks again after the lock', $refused($r + ['ok' => true, 'error' => '']) && $books(5) === 1 && $books(6) === 1, $r['raw']);

echo "\nsong ids in any case\n";
$db->query('DELETE FROM tblSongLinks');
$r = songLinkSet($db, ['tst-1', 'Tst-2'], null);
chk('a set named in small letters is linked, under the stored ids', ($r['ok'] ?? false) && array_keys($rows()) === ['TST-1', 'TST-2'], json_encode($r));
$r = songLinkAdd($db, 'tst-3', 'tst-1', '', null);
chk('a pair finds the group of the song named in small letters', ($r['ok'] ?? false) && $group('TST-1') > 0 && $group('TST-3') === $group('TST-1'), json_encode($r));
$r = songLinkAdd($db, 'TST-4', 'tst-4', '', null);
chk('a song is still not linked to itself', !$r['ok'] && $r['status'] === 400 && $group('TST-4') === 0, json_encode($r));
songLinkSet($db, ['TST-4', 'TST-5'], null);
$r = songLinkJoinGroups($db, ['tst-1', 'tst-4', 'tst-6'], null, false);
chk('two groups named in small letters are joined', ($r['ok'] ?? false) && $r['added'] === ['TST-6'] && $group('TST-4') === $group('TST-1'), json_encode($r));

$api = (string)file_get_contents($web . '/api.php');
$case = substr($api, (int)strpos($api, "case 'admin_song_link':"), 3000);
chk('admin_song_link checks the whole list before its first write', str_contains($case, 'songLinkSameBookRefusal(')
    && strpos($case, 'songLinkSameBookRefusal(') < strpos($case, 'songLinkAdd('));

echo "\na merge does not make such a link either\n";
require_once $web . '/includes/duplicate_song_admin.php';
require_once __DIR__ . '/lib/duplicate_merge_answers.php';
$db->query('DELETE FROM tblSongLinks');
songLinkSet($db, ['TWO-1', 'OTH-1'], null);
$before = $rows();
$r = duplicateSongMergeExecute($db, 'OTH-2', 'TWO-1', true, null);
chk('merging into a song whose book is already in the group is refused', !$r['ok'] && $r['status'] === 409 && ($r['reason'] ?? '') === 'same_songbook'
    && $rows() === $before && (int)$db->query("SELECT COUNT(*) FROM tblSongs WHERE SongId = 'TWO-1'")->fetch_row()[0] === 1, json_encode($r));
$r = mergeAnswering($db, false, 'NEW-1', 'TWO-1');
chk('any other merge still carries the link over', $r['ok'] && $group('NEW-1') > 0 && $group('NEW-1') === $group('OTH-1'), json_encode($r));

$db->query('DROP DATABASE `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
