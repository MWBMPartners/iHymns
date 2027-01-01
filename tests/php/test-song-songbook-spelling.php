<?php

declare(strict_types=1);

/**
 * iHymns — a new song is stored with its songbook's own spelling
 *
 * ELI5: the book is "Misc". The editor sent "MISC". The database ignores
 * capitals when it looks a book up, so the song was accepted and stored as
 * "MISC", and then showed up as a second, unknown book.
 *
 * Runs the real songInsertNewRow() against a throwaway database.
 *
 *   IHYMNS_TEST_DB_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-song-songbook-spelling.php
 */

$dsn = (string)getenv('IHYMNS_TEST_DB_DSN');
if ($dsn === '') { echo "SKIP: IHYMNS_TEST_DB_DSN is not set.\n"; exit(0); }
$cfg = [];
foreach (explode(';', $dsn) as $pair) { [$k, $v] = array_pad(explode('=', $pair, 2), 2, ''); $cfg[$k] = $v; }

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli($cfg['host'] ?? '127.0.0.1', $cfg['user'] ?? 'root', $cfg['pass'] ?? '', '', (int)($cfg['port'] ?? 3306));
$name = 'ihymns_spelling_' . getmypid();
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
register_shutdown_function(static function () use ($db, $name): void { $db->query("DROP DATABASE IF EXISTS `{$name}`"); });
$db->select_db($name);
$db->query('CREATE TABLE `tblSongbooks` (`Abbreviation` VARCHAR(10) NOT NULL PRIMARY KEY)');
$db->query('CREATE TABLE `tblSongs` (`SongId` VARCHAR(20) NOT NULL PRIMARY KEY, `Title` VARCHAR(500), `NormalizedTitle` VARCHAR(500), `SongbookAbbr` VARCHAR(10), `Language` VARCHAR(35))');
$db->query("INSERT INTO `tblSongbooks` VALUES ('Misc'), ('MP')");

require_once dirname(__DIR__, 2) . '/appWeb/public_html/includes/song_create.php';

$failed = 0;
foreach ([['MISC', 'Misc', 'MISC-000001'], ['misc', 'Misc', 'MISC-000002'], ['MP', 'MP', 'MP-0001']] as [$sent, $want, $id]) {
    songInsertNewRow($db, $id, 'Title', 'title', $sent);
    $got = $db->query("SELECT `SongbookAbbr` FROM `tblSongs` WHERE `SongId` = '{$id}'")->fetch_row()[0];
    if ($got === $want) { echo "  PASS  {$sent} is stored as {$want}\n"; } else { $failed++; echo "  FAIL  {$sent} stored as {$got}, wanted {$want}\n"; }
}
if (songbookAbbrAsStored($db, 'nope') !== 'nope') { $failed++; echo "  FAIL  an unknown code is left alone\n"; } else { echo "  PASS  an unknown code is left alone\n"; }
exit($failed > 0 ? 1 : 0);
