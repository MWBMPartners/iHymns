<?php

declare(strict_types=1);

/**
 * iHymns — the single writers live in one place and load on their own (#2441 step 2)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the code that saves a song's details was moved out of the editor's
 * endpoint so another page can use it. This checks it really can.
 *
 * DETAILED:
 *   1. api2.php no longer declares any writer, and requires the core: one copy.
 *   2. In a fresh PHP process that loads ONLY the core, every writer exists and,
 *      with a database, builds a snapshot, saves a safety copy and writes a
 *      credit, so the core's own requires are complete.
 *
 * Without IHYMNS_TEST_DSN part 2's database checks print SKIP: NOT RUN.
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-song-editor-core.php
 *
 * Mutation proofs: declaring a writer in api2.php again, and removing a
 * require from the core, each turn this red (see the commit).
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$core = $web . '/includes/song_editor_core.php';
$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

$writers = ['ed2_buildSongSnapshot', 'ed2_applySongSnapshot', 'ed2_touchRevision', 'ed2_ensureBaselineRevision',
    'ed2_songTuneApply', 'ed2_songCopyrightHolderApply', 'ed2_creditApply', 'ed2_creditRemove',
    'ed2_songSharedFieldClean', 'ed2_songSharedFieldApply', 'ed2_songWorkAutolink', 'ed2_songTagAdd', 'ed2_songTagRemove'];
$api2 = (string)file_get_contents($web . '/manage/editor/api2.php');
chk('the core file exists', is_file($core));
chk('api2.php requires the core', str_contains($api2, "'song_editor_core.php'"));
foreach ($writers as $fn) {
    chk("api2.php does not declare {$fn}()", !preg_match('/^function ' . $fn . '\b/m', $api2));
}

/* ---- the child process: only the core is loaded ---- */
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
$child = <<<'PHP'
[$web, $repo, $dsn, $writers] = [getenv('T_WEB'), getenv('T_REPO'), (string)getenv('IHYMNS_TEST_DSN'), explode(',', getenv('T_FNS'))];
$_SERVER['SCRIPT_FILENAME'] = 'test'; $_SERVER['HTTP_HOST'] = 'example.test';
ini_set('error_log', '/dev/null');
require $web . '/includes/song_editor_core.php';
foreach ($writers as $f) { if (!function_exists($f)) { echo "missing:$f\n"; } }
echo "loaded\n";
if ($dsn === '') { exit(0); }
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
$db->query('DROP DATABASE IF EXISTS `ihymns_t2441_core`');
$db->query('CREATE DATABASE `ihymns_t2441_core` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->select_db('ihymns_t2441_core');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
$GLOBALS['_mysqliConnection'] = $db;
$db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('TST', 'Test book', 1, 0)");
$db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('TST-1', 1, 'One', 'TST', 'en')");
$db->begin_transaction();
$a = ed2_creditApply($db, 'TST-1', ED2_CREDIT_TABLES['writers'], 0, 'John Newton', creditEntryNormalise(['name' => 'John Newton']));
$b = ed2_creditApply($db, 'TST-1', ED2_CREDIT_TABLES['writers'], 0, 'john newton', creditEntryNormalise(['name' => 'john newton']));
ed2_songTuneApply($db, 'TST-1', 'NEW BRITAIN');
ed2_songCopyrightHolderApply($db, 'TST-1', 'A Publisher', null, null);
ed2_touchRevision($db, 'TST-1', null, 'credit', true, true);
$db->commit();
echo 'same-row:' . (int)($a['creditId'] === $b['creditId'] && $b['oldName'] === 'John Newton') . "\n";
$snap = ed2_buildSongSnapshot($db, 'TST-1');
echo 'snapshot:' . (int)(count($snap['credits']['writers']) === 1 && $snap['song']['TuneName'] === 'NEW BRITAIN') . "\n";
echo 'revision:' . $db->query('SELECT COUNT(*) FROM tblSongRevisions')->fetch_row()[0] . "\n";
$db->begin_transaction();
$d = ed2_creditRemove($db, 'TST-1', ED2_CREDIT_TABLES['writers'], $a['creditId']);
$db->commit();
echo 'removed:' . (int)($d === ['deleted' => 1, 'oldName' => 'john newton']) . "\n";
$db->query('DROP DATABASE `ihymns_t2441_core`');
PHP;
putenv('T_WEB=' . $web); putenv('T_REPO=' . $repo); putenv('T_FNS=' . implode(',', $writers));
$out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($child) . ' 2>&1');
chk('every writer exists with only the core loaded', str_contains($out, "loaded\n") && !str_contains($out, 'missing:'), $out);
if ($dsn === '') {
    echo "  SKIP  no database - the writing checks are NOT RUN.\n";
} else {
    chk('a second credit of the same name reuses the row', str_contains($out, 'same-row:1'), $out);
    chk('the snapshot holds the writer and tune', str_contains($out, 'snapshot:1'), $out);
    chk('a safety copy is saved', str_contains($out, 'revision:1'), $out);
    chk('removing a credit reports the name removed', str_contains($out, 'removed:1'), $out);
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
