<?php

declare(strict_types=1);

/**
 * iHymns — the list of linked songs that disagree (#2441, plan step 12a)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: made-up sets of linked songs are listed, page by page, and none is
 * listed twice or missed.
 *
 * DETAILED: linkedDetailsGroups() on a real database built from schema.sql.
 * Without IHYMNS_TEST_DSN it prints SKIP: NOT RUN.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-linked-details-groups.php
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
$is = static function (string $label, mixed $want, mixed $got): void { chk($label, $got === $want, 'got ' . json_encode($got)); };

ini_set('error_log', '/dev/null');
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SCRIPT_FILENAME'] = 'test';

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2441_groups');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
$db->set_charset('utf8mb4');
$db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
$db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->select_db(DB_NAME);
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($res = $db->store_result()) { $res->free(); } } while ($db->more_results() && $db->next_result());
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/linked_details.php';
$GLOBALS['_mysqliConnection'] = $db;

/* Songs of group G are in books B1, B2, ...; `$writers` names the writer of each. */
$set = static function (int $group, int $size, array $writers = []) use ($db): void {
    for ($i = 1; $i <= $size; $i++) {
        $id = "B{$i}-{$group}";
        $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('B{$i}', 'B{$i}', 1, 0)");
        $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$group}, 'Set {$group}', 'B{$i}', 'en')");
        $db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES ({$group}, '{$id}', '')");
        if (isset($writers[$i - 1])) { $db->query("INSERT INTO tblSongWriters (SongId, Name) VALUES ('{$id}', '{$writers[$i - 1]}')"); }
    }
};
$set(1, 2, ['Ann']);                 /* differs */
$set(2, 2, ['Ann', 'Ann']);          /* matches */
$set(3, 2, ['Ann']);                 /* one song is removed below */
$set(4, 52, ['Ann']);                /* too many to compare */
$set(5, 3, ['Ann', 'Ann']);          /* differs in one copy */
$set(6, 2, ['Ann']);                 /* differs, accepted below */
$set(7, 2, ['Ann', 'Bob']);          /* differs */
$db->query("UPDATE tblSongs SET IsDeleted = 1 WHERE SongId = 'B2-3'");
$shown = linkedDetailsCompare($db, ['B1-6', 'B2-6'], 'B1-6');
$r = linkedDetailsSetAccepted($db, 'B1-6', 'B2-6', 'writers', true, null, array_map(static fn(array $s): string => $s['fingerprint'], $shown['songs']));
chk('set up: a difference is accepted', $r['ok'], json_encode($r));

$ids = static fn(array $r): array => array_column($r['groups'], 'groupId');

echo "one call\n";
$r = linkedDetailsGroups($db);
$is('only the sets that disagree, in order', [1, 4, 5, 7], $ids($r));
/* Set 3 has one song left, so it is not a set and is not counted. */
$is('everything was looked at', [6, null], [$r['checked'], $r['next']]);
$is('a row names its copies, what differs and the song to ask for', [['B1-5', 'B2-5', 'B3-5'], ['writers'], 'B1-5', 'Set 5'],
    [array_column($r['groups'][2]['songs'], 'songId'), $r['groups'][2]['differs'], $r['groups'][2]['songId'], $r['groups'][2]['title']]);
$is('a set over 51 is listed, not compared', [true, [], 52], [$r['groups'][1]['tooMany'], $r['groups'][1]['differs'], count($r['groups'][1]['songs'])]);
$is('all linked sets', [1, 2, 4, 5, 6, 7], $ids(linkedDetailsGroups($db, 0, true)));
$is('an accepted difference does not count', [], $r = (linkedDetailsGroups($db, 0, true)['groups'][4]['differs']));

echo "\npage by page\n";
foreach ([['rows' => 1], ['songs' => 1], ['songs' => 3], ['seconds' => 0.0]] as $limits) {
    $after = 0; $got = []; $checked = 0; $calls = 0;
    do {
        $r = linkedDetailsGroups($db, $after, false, $limits);
        $got = array_merge($got, $ids($r));
        $checked += $r['checked'];
        $after = $r['next'];
    } while ($after !== null && ++$calls < 20);
    $is('nothing listed twice or missed with ' . json_encode($limits), [[1, 4, 5, 7], 6], [$got, $checked]);
}
$r = linkedDetailsGroups($db, 0, false, ['songs' => 3]);
$is('the set in hand is finished when the song limit is passed', [[1], 2], [$ids($r), $r['checked']]);

$db->query('RENAME TABLE tblSongDetailBatches TO zz_batches');
$is('before the database card', [409, 'not_ready'], [linkedDetailsGroups($db)['status'] ?? 0, linkedDetailsGroups($db)['reason'] ?? '']);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
