<?php

declare(strict_types=1);

/**
 * iHymns — the linked-song-details migration (#2441 step 4)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a site that runs the migration card must end up with the same tables as
 * a new install, and moving a song must take its new rows with it.
 *
 * DETAILED, against a real database: load schema.sql, remember how each table
 * looks, drop what #2441 added, run the migration twice and compare; then move
 * a song to another songbook and check its keys and history followed it.
 *
 * Without IHYMNS_TEST_DSN this prints SKIP loudly and exits 0: NOT RUN.
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-linked-details-migration.php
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
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2441_migration'); define('IHYMNS_SETUP_DASHBOARD', true);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
$db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
$db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->select_db(DB_NAME);
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

$new = ['tblSongMatchKeys', 'tblSongMatchState', 'tblSongDetailBatches', 'tblSongDetailBatchItems', 'tblSongDetailDifferences', 'tblSongLinkAnswers'];
$all = array_merge($new, ['tblSongLinks', 'tblSongLinkSuggestions']);
/* Columns, keys and links, without the order the server happens to list keys in. */
$shape = static function () use ($db, $all): array {
    $out = [];
    foreach ($all as $t) {
        $sql = (string)$db->query("SHOW CREATE TABLE `{$t}`")->fetch_row()[1];
        $lines = array_map(static fn($l) => rtrim(trim($l), ','), explode("\n", preg_replace('/ AUTO_INCREMENT=\d+/', '', $sql)));
        sort($lines);
        $out[$t] = implode("\n", $lines);
    }
    return $out;
};
$fresh = $shape();

foreach (array_reverse($new) as $t) { $db->query("DROP TABLE `{$t}`"); }
$db->query('ALTER TABLE tblSongLinkSuggestions DROP COLUMN ReasonsJson, DROP COLUMN WordsMatch, DROP COLUMN MusicMatch, DROP COLUMN RunId');

/* The probes use two helpers that live in the setup page, which cannot be
   loaded on its own: take just those two functions from its source. */
$setup = (string)file_get_contents($web . '/manage/setup-database.php');
foreach (['_migProbe_tableExists', '_migProbe_columnExists', '_migProbe_indexExists'] as $helper) {
    if (!preg_match('/^function ' . $helper . '\(.*?^}$/ms', $setup, $m)) { chk("setup-database.php has {$helper}", false); exit(1); }
    eval($m[0]);
}
$hasCredentials = false;   /* read by another card's button markup */
$registry = require $web . '/manage/includes/migration-registry.php';
$entry = $registry['linked-song-details'] ?? null;
chk('the registry has the card', $entry !== null && $entry['script'] === 'migrate-linked-song-details.php');
chk('the card is pending before it runs', $entry !== null && $entry['probe']($db) === true);

$run = static function () use ($repo): string {
    ob_start();
    (static function () use ($repo) { $isCli = true; require $repo . '/appWeb/.sql/migrate-linked-song-details.php'; })();
    return (string)ob_get_clean();
};
$first = $run();
chk('the first run reports no error', !str_contains($first, 'ERROR'), $first);
$second = $run();
chk('a second run changes nothing', !str_contains($second, 'ERROR') && !str_contains($second, '[OK]'), $second);
chk('the card is applied after it runs', $entry !== null && $entry['probe']($db) === false);
$db->query('DROP TABLE tblSongLinkAnswers');
chk('the card is pending again when only the answers table is missing', $entry !== null && $entry['probe']($db) === true);
$run();
chk('...and running it again brings the table back', $entry !== null && $entry['probe']($db) === false);

/* The first form of the accepted-differences table held one row per song and detail. */
require_once $web . '/includes/linked_details.php';
chk('the differences table is ready', linkedDetailsDifferencesReady($db));
$db->query('ALTER TABLE tblSongDetailDifferences ADD UNIQUE KEY uq_song_field (SongId, FieldKey), DROP KEY uq_song_field_value');
chk('with the earlier key it is not ready', !linkedDetailsDifferencesReady($db));
chk('...and the card is pending', $entry !== null && $entry['probe']($db) === true);
$run();
chk('running the card gives it the new key', linkedDetailsDifferencesReady($db) && $entry !== null && $entry['probe']($db) === false);
/* Both keys at once: the screens call that not ready, so the card must not say done (#2488). */
$db->query('ALTER TABLE tblSongDetailDifferences ADD UNIQUE KEY uq_song_field (SongId, FieldKey)');
chk('with the old key left beside the new one it is not ready', !linkedDetailsDifferencesReady($db));
chk('...and the card says pending, not done', $entry !== null && $entry['probe']($db) === true);
$run();
chk('running the card clears it', linkedDetailsDifferencesReady($db) && $entry !== null && $entry['probe']($db) === false);

foreach ($shape() as $t => $sql) { chk("{$t} is the same as on a new install", $sql === $fresh[$t], "\n" . $sql . "\n-- expected --\n" . $fresh[$t]); }

echo "\nmoving a song\n";
$_SERVER['HTTP_HOST'] = 'example.test'; $_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/song_relocate.php';
$GLOBALS['_mysqliConnection'] = $db;
$db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('TST', 'Test', 1, 0), ('OTH', 'Other', 1, 0)");
$db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('TST-1', 1, 'One', 'TST', 'en')");
$db->query("INSERT INTO tblSongMatchKeys (SongId, KeyType, KeyHash) VALUES ('TST-1', 'title', MD5('one'))");
$db->query("INSERT INTO tblSongMatchState (SongId, SourceHash, RulesVersion, BuiltAt) VALUES ('TST-1', MD5('x'), 1, NOW())");
$db->query("INSERT INTO tblSongDetailBatches (Kind, SourceSongId) VALUES ('details', 'TST-1')");
$batch = (int)$db->insert_id;
$db->query("INSERT INTO tblSongDetailBatchItems (BatchId, SongId, FieldKey) VALUES ({$batch}, 'TST-1', 'writers')");
$db->query("INSERT INTO tblSongDetailDifferences (SongId, FieldKey, ValueHash) VALUES ('TST-1', 'writers', MD5('v'))");
/* A copy differs from several others, each in its own way: one row for each pair of values. */
$mark = static function (string $value) use ($db): bool {
    try { return $db->query("INSERT INTO tblSongDetailDifferences (SongId, FieldKey, ValueHash) VALUES ('TST-1', 'writers', MD5('{$value}'))"); }
    catch (\mysqli_sql_exception $e) { return false; }
};
chk('a second pair of values for one detail can be marked', $mark('w'));
chk('...and the same pair only once', !$mark('w'));
$db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('TST-2', 2, 'Two', 'TST', 'en')");
$db->query("INSERT INTO tblSongLinkAnswers (SongIdA, SongIdB, Kind, Answer, HashA, HashB) VALUES ('TST-1', 'TST-2', 'words', 'same', MD5('a'), MD5('b')), ('TST-2', 'TST-1', 'music', 'same', MD5('b'), MD5('a'))");
$db->begin_transaction();
$moved = songRelocate($db, 'TST-1', 'OTH', null);
$db->commit();
$newId = (string)($moved['newId'] ?? $moved['songId'] ?? '');
foreach (['tblSongMatchKeys' => 'SongId', 'tblSongMatchState' => 'SongId', 'tblSongDetailBatches' => 'SourceSongId',
          'tblSongDetailBatchItems' => 'SongId', 'tblSongDetailDifferences' => 'SongId'] as $t => $col) {
    $got = (string)($db->query("SELECT `{$col}` FROM `{$t}` LIMIT 1")->fetch_row()[0] ?? '');
    chk("{$t} follows the song to its new id", str_starts_with($got, 'OTH-'), "got '{$got}' new '{$newId}'");
}
foreach (['words' => 'SongIdA', 'music' => 'SongIdB'] as $kind => $col) {
    $got = (string)($db->query("SELECT `{$col}` FROM tblSongLinkAnswers WHERE Kind = '{$kind}'")->fetch_row()[0] ?? '');
    chk("tblSongLinkAnswers.{$col} follows the song to its new id", str_starts_with($got, 'OTH-'), "got '{$got}'");
}
$db->query('DROP DATABASE `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
