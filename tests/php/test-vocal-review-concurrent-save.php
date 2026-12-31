<?php

declare(strict_types=1);

/**
 * iHymns — accept and undo of a voice-marker suggestion must not overwrite an editor's save (#2552)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: somebody saves a song in the editor at the very moment a reviewer presses
 * Accept or Undo. The reviewer's action has to wait and then work from the saved
 * words, not from the words as they were before.
 *
 * HOW: the editor is one database connection holding an unfinished save; accept or
 * undo runs in a second PHP process. Once that process is waiting on the editor's
 * locks, the editor commits.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-vocal-review-concurrent-save.php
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
$child = ($argv[1] ?? '') === 'child';
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']); define('DB_PASS', $o['pass']);
define('DB_NAME', $child ? $argv[2] : 'ihymns_t2552_voice_' . getmypid()); define('DB_CHARSET', 'utf8mb4'); define('DB_PREFIX', '');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/vocal_part_review.php';

/* MariaDB refuses a stale write by default; MySQL, which the sites run, does not. */
$likeMysql = static function (mysqli $c): void {
    if ($c->query("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'")->num_rows > 0) {
        $c->query('SET SESSION innodb_snapshot_isolation = OFF');
    }
};

/* The second process: the reviewer presses Accept or Undo, as the two pages do it. */
if ($child) {
    [, , , $action, $songId, $suggestionId] = $argv;
    $db = getDbMysqli();
    $likeMysql($db);
    $db->begin_transaction();
    try {
        $action === 'accept'
            ? vocalPartReviewAccept($db, $songId, (int)$suggestionId)
            : vocalPartReviewUndo($db, $songId, (int)$suggestionId);
        $db->commit();
        echo 'ok';
    } catch (\Throwable $e) {
        $db->rollback();
        echo get_class($e) . ': ' . $e->getMessage();
    }
    exit(0);
}

require_once $web . '/includes/lyric_lines_sync.php';

$admin = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
$admin->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
$admin->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
register_shutdown_function(static function () use ($admin): void {
    $admin->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
});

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

$editor = new mysqli($o['host'], $o['user'], $o['pass'], DB_NAME, (int)$o['port']);
$editor->set_charset('utf8mb4');
$likeMysql($editor);

/* The song's words, section by section, exactly as they are stored now. */
$words = static function (string $songId) use ($admin): array {
    $out = [];
    $rows = $admin->query("SELECT c.`Id`, l.`LineText` FROM `" . DB_NAME . "`.`tblSongComponents` c
        LEFT JOIN `" . DB_NAME . "`.`tblLyricLines` l ON l.`ComponentId` = c.`Id`
        WHERE c.`SongId` = '{$songId}' ORDER BY c.`SortOrder`, c.`Id`, l.`SortOrder`")->fetch_all();
    foreach ($rows as [$id, $text]) { $out[$id][] = $text; }
    return array_values($out);
};

/* The editor's save, left unfinished: reword the last line, or add a chorus. */
$editorSaves = static function (string $songId, string $edit) use ($editor): void {
    $editor->begin_transaction();
    lyricLinesLockSongSections($editor, $songId);
    $sections = array_map('vocalPartReviewComponentForWrite', lyricLinesEditableComponents($editor, $songId));
    if ($edit === 'reword') {
        $last = count($sections[0]['lines']) - 1;
        $sections[0]['lines'][$last] = 'Made up second line, reworded';
    } else {
        $sections[] = ['type' => 'chorus', 'number' => 1, 'lines' => ['A chorus added in the editor']];
    }
    lyricLinesWriteComponents($editor, $songId, $sections);
};

/* Is anybody waiting on a lock in this database? */
$someoneWaits = static fn(): bool => (int)$admin->query("SELECT COUNT(*) FROM information_schema.INNODB_TRX t
    JOIN information_schema.PROCESSLIST p ON p.ID = t.trx_mysql_thread_id
    WHERE p.DB = '" . DB_NAME . "' AND t.trx_state = 'LOCK WAIT'")->fetch_row()[0] > 0;

$n = 0;
foreach (['accept', 'undo'] as $action) {
    foreach (['reword', 'add'] as $edit) {
        $n++;
        $songId = "ZZ-{$n}";
        $db->query("INSERT INTO `tblSongs` (`SongId`, `Number`, `Title`, `SongbookAbbr`) VALUES ('{$songId}', {$n}, 'Made up {$n}', 'ZZ')");
        $db->query("INSERT INTO `tblLyrics` (`SongId`, `Source`, `IsPrimary`) VALUES ('{$songId}', 'ihymns', 1)");
        $db->begin_transaction();
        lyricLinesWriteComponents($db, $songId, [['type' => 'verse', 'number' => 1,
            'lines' => ['WOMEN', 'Made up first line', 'Made up second line']]]);
        $db->commit();
        vocalPartReviewRefreshSong($db, $songId);
        $suggestionId = (int)($db->query("SELECT `Id` FROM `tblVocalPartSuggestions` WHERE `SongId` = '{$songId}'")->fetch_row()[0] ?? 0);
        if ($action === 'undo') {
            $db->begin_transaction();
            vocalPartReviewAccept($db, $songId, $suggestionId);
            $db->commit();
        }

        $editorSaves($songId, $edit);
        $proc = proc_open([PHP_BINARY, __FILE__, 'child', DB_NAME, $action, $songId, (string)$suggestionId],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $waited = false;
        for ($i = 0; $i < 200 && !$waited && proc_get_status($proc)['running']; $i++) {
            usleep(150000);   /* MariaDB refreshes this list only after 0.1 s unread */
            $waited = $someoneWaits();
        }
        $editor->commit();
        $answer = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($proc);

        $label = "{$action}, while the editor " . ($edit === 'reword' ? 'rewords a line' : 'adds a section');
        $now = $words($songId);
        $flat = array_merge(...$now);
        chk("{$label}: it waits for the save", $waited);
        chk("{$label}: it succeeds", $answer === 'ok', $answer);
        chk("{$label}: the editor's words are still there", $edit === 'reword'
            ? in_array('Made up second line, reworded', $flat, true) && !in_array('Made up second line', $flat, true)
            : count($now) === 2 && $now[1] === ['A chorus added in the editor'], json_encode($now));
        chk("{$label}: its own change is made", in_array('WOMEN', $flat, true) === ($action === 'undo'), json_encode($now));
    }
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
