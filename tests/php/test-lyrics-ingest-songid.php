<?php

declare(strict_types=1);

/**
 * test-lyrics-ingest-songid.php — sent-in lyrics keep making songs (#2600)
 * =========================================================================
 *
 * ELI5: a song saved without a number has a six-digit id (MISC-000005). The
 * ingest used to treat the longest id as the latest, so one such id made it
 * try the same few numbers for ever. This makes many songs with one there.
 * A song moved to another book leaves its old id reserved, so making a new id
 * must also keep counting past any number of those.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3306;user=root;pass=" php tests/php/test-lyrics-ingest-songid.php
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$fail = 0;
function chk(string $label, bool $ok): void
{
    global $fail;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $label . "\n";
    if (!$ok) { $fail++; }
}

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - nothing was exercised. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$cfg = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) {
    [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
    if ($k !== '') { $cfg[$k] = $v; }
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$admin = new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], '', (int)$cfg['port']);
$name  = 'ihymns_t2600_ingest_' . getmypid();
$admin->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
register_shutdown_function(static function () use ($admin, $name): void { $admin->query("DROP DATABASE IF EXISTS `{$name}`"); });
$admin->select_db($name);
$admin->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $admin->store_result()) { $r->free(); } } while ($admin->more_results() && $admin->next_result());

define('DB_HOST', $cfg['host']); define('DB_USER', $cfg['user']); define('DB_PASS', $cfg['pass']);
define('DB_NAME', $name); define('DB_PORT', (int)$cfg['port']);
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/activity_log.php';
require_once $web . '/includes/lyrics_ingest.php';
$db = getDbMysqli();
$db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, SongCount) VALUES ('Misc','Miscellaneous',0)");
foreach (['Misc-0002', 'MISC-000005'] as $id) {
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr) VALUES ('{$id}', NULL, 'Seeded', 'Misc')");
}

$made = [];
try {
    for ($i = 1; $i <= 12; $i++) {
        $made[] = lyricsIngest_createSong($db, ['title' => "Ingested song {$i}"], "words {$i}");
    }
} catch (\Throwable $e) {
    echo '        ' . $e->getMessage() . "\n";
}
chk('twelve songs were created after a six-digit id (made ' . count($made) . ')', count($made) === 12);
$numbers = array_map(static fn(string $id): int => (int)substr($id, 5), $made);
chk('numbered on from the highest number part: ' . implode(',', $numbers), $numbers === range(6, 17));

echo "ids kept by moved songs\n";
require_once $web . '/includes/song_editor_core.php';
require_once $web . '/includes/song_relocate.php';
$db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, SongCount) VALUES ('CP','Chorus Praise',0), ('ED','Editor',0)");
$move = static function (array $ids) use ($db): void {
    foreach ($ids as $id) {
        $db->begin_transaction();
        songRelocate($db, $id, 'CP', null);
        $db->commit();
    }
};
$again = [];
try {
    for ($i = 1; $i <= 8; $i++) { $again[] = lyricsIngest_createSong($db, ['title' => "Second batch {$i}"], "more {$i}"); }
    $move(array_slice($again, -6));
    $new = lyricsIngest_createSong($db, ['title' => 'After the move'], 'after');
    chk('ingest creates a song after the last 6 of 8 moved away: ' . $new, !in_array($new, $again, true) && (int)substr($new, 5) === 26);
} catch (\Throwable $e) {
    chk('ingest creates a song after the last 6 of 8 moved away', false);
    echo '        ' . $e->getMessage() . "\n";
}
try {
    $ids = [];
    for ($i = 1; $i <= 12; $i++) {
        $ids[] = $id = sprintf('ED-%06d', $i);
        $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr) VALUES ('{$id}', NULL, 'Editor {$i}', 'ED')");
    }
    $move(array_slice($ids, 1));
    $db->begin_transaction();
    $new = ed2_allocateSongId($db, 'ED');
    $db->commit();
    chk('the editor counts past 11 reserved ids: ' . $new, $new === 'ED-000013');
} catch (\Throwable $e) {
    chk('the editor counts past 11 reserved ids', false);
    echo '        ' . $e->getMessage() . "\n";
}

echo $fail === 0 ? "\nAll passed\n" : "\n{$fail} failed\n";
exit($fail === 0 ? 0 : 1);
