<?php

declare(strict_types=1);

/**
 * iHymns — two new songs can be saved at the same time (#2506)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: one person is half way through saving a new song. A second person
 * saves a different new song. The second save must not wait for the first.
 *
 * Why: a locking read of a song with no sections locks the empty space where
 * sections would go, which other new songs need too. Two saves at once then
 * deadlock. Waiting is the step before that, and can be checked without luck.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-new-song-section-locks.php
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
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2506_locks_' . getmypid()); define('DB_CHARSET', 'utf8mb4'); define('DB_PREFIX', '');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$admin = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
$admin->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
$admin->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
register_shutdown_function(static function () use ($admin): void {
    $admin->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
});

require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/activity_log.php';
require_once $web . '/includes/song_importers.php';
require_once $web . '/includes/song_create.php';
require_once $web . '/includes/song_editor_core.php';
require_once $web . '/includes/lyric_lines_sync.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

$db = getDbMysqli();
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
$db->query("INSERT INTO `tblSongbooks` (`Abbreviation`, `Name`) VALUES ('ZZ', 'Made up')");
$db->query('SET SESSION innodb_lock_wait_timeout = 1');

$lines = static fn(string $id): int => (int)$db->query("SELECT COUNT(*) FROM `tblLyricLines` l
    JOIN `tblSongComponents` c ON c.`Id` = l.`ComponentId` WHERE c.`SongId` = '{$id}'")->fetch_row()[0];
$sections = [['type' => 'verse', 'number' => 1, 'lines' => ['Made up line']]];

/* The first person: a new song and its sections, not yet committed. */
$first = new mysqli($o['host'], $o['user'], $o['pass'], DB_NAME, (int)$o['port']);
$first->begin_transaction();
$first->query("INSERT INTO `tblSongs` (`SongId`, `Title`, `SongbookAbbr`) VALUES ('ZZ-0001', 'First', 'ZZ')");
lyricLinesWriteComponents($first, 'ZZ-0001', $sections, true);

/* Meanwhile, an import of another new song. */
[$action, $why] = _bulkImport_saveSong($db, ['id' => 'ZZ-0002', 'number' => 2, 'title' => 'Second',
    'songbook' => 'ZZ', 'songbookName' => 'Made up', 'language' => 'en', 'components' => $sections]);
chk('an import of a new song does not wait for another new song', $action === 'create', $action . ' ' . $why);
chk('its words are saved', $lines('ZZ-0002') === 1);

/* Meanwhile, the step the editor's first Save and "duplicate" use to write a new song's sections.
   (Not the whole Save: two Saves into one songbook already take turns while a song number is chosen.) */
$error = '';
$db->begin_transaction();
try {
    songInsertNewRow($db, 'ZZ-0003', 'Third', 'third', 'ZZ');
    ed2_applySongSnapshot($db, 'ZZ-0003', ['components' => $sections], true);
    $db->commit();
} catch (\mysqli_sql_exception $e) {
    $db->rollback();
    $error = $e->getCode() . ' ' . $e->getMessage();
}
chk('a new song from the editor does not wait either', $error === '', $error);
chk('its words are saved', $lines('ZZ-0003') === 1);
$first->commit();
chk('the first song is saved too', $lines('ZZ-0001') === 1);

/* A song that is NOT new is still read with a lock: a second writer of it waits. */
$first->begin_transaction();
lyricLinesWriteComponents($first, 'ZZ-0001', $sections);
$code = 0;
try { $db->query("DELETE FROM `tblSongComponents` WHERE `SongId` = 'ZZ-0001'"); } catch (\mysqli_sql_exception $e) { $code = $e->getCode(); }
$first->rollback();
chk('the sections of an existing song are still held', $code === 1205, (string)$code);

/* The other places that make songs are not run here, so their source is read. */
$src = static fn(string $path): string => (string)file_get_contents($web . $path);
chk('the old editor save says when it inserted the song', str_contains($src('/manage/editor/save_song_core.php'), '$songInserted = $prevRow === null && $rowInserted;')
    && str_contains($src('/manage/editor/save_song_core.php'), 'lyricLinesWriteComponents($db, $songId, $writeComps, $songInserted);'));
chk('lyrics ingest says its song is new', str_contains($src('/includes/lyrics_ingest.php'), '], true);   /* true: inserted above */'));
chk('the editor\'s first Save says its song is new', str_contains($src('/includes/song_create.php'), "ed2_applySongSnapshot(\$db, \$songId, \$draft['snapshot'], true);"));
chk('duplicating a song says the copy is new', str_contains($src('/manage/editor/api2.php'), 'ed2_applySongSnapshot($db, $newId, $snap, true);'));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
