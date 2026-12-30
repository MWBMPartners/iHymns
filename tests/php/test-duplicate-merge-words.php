<?php

declare(strict_types=1);

/**
 * iHymns — a merge of songs with different words needs a second, specific yes (#2441 step 5)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: made-up hymns are merged. When their words differ, nothing happens
 * until a person has said yes to that too.
 *
 * DETAILED: a database built from schema.sql, duplicateSongMergeExecute() and
 * one POST to the real page (in a child process, because the page ends the
 * request itself).
 *
 * Without IHYMNS_TEST_DSN it prints SKIP loudly: NOT RUN.
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-duplicate-merge-words.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2441_mwords'); define('DB_CHARSET', 'utf8mb4'); define('DB_PREFIX', '');
/* Child run: one POST to the page, answered as "status|body". */
$child = str_starts_with((string)($argv[1] ?? ''), '--req=') ? json_decode(substr($argv[1], 6), true) : null;
if (is_array($child)) {
    $_SERVER = ['HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/manage/duplicate-songs', 'REQUEST_METHOD' => 'POST',
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ORIGIN' => 'https://example.test'] + $_SERVER;
    session_save_path(sys_get_temp_dir());
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    ob_start();
    require_once $web . '/manage/includes/auth.php';
    require_once $web . '/includes/db_mysql.php';
    initSession();
    $_SESSION = ['user_id' => 1, 'username' => 'chk', 'last_activity' => time(), 'admin_token_checked' => time(),
        'admin_password_only_until' => time() + 9999, 'admin_password_only_since' => time()];
    $_POST = $child['post'];
    register_shutdown_function(static function (): void {
        $body = '';
        while (ob_get_level()) { $body = ob_get_clean() . $body; }
        echo (int)http_response_code() . '|' . trim($body);
    });
    require $web . '/manage/duplicate-songs.php';
    exit;
}
$_SERVER = ['HTTP_HOST' => 'example.test', 'SCRIPT_FILENAME' => 'test'] + $_SERVER;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
$db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
$db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->select_db(DB_NAME);
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/lyric_lines_sync.php';
require_once $web . '/includes/duplicate_song_admin.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

$db->query("INSERT INTO tblUsers (Id, Username, Role, DisplayName) VALUES (1, 'chk', 'global_admin', 'chk')");
$h = static fn(string $p): array => array_map(static fn(int $i): string => "{$p}one{$i} {$p}two{$i} {$p}three{$i} {$p}four{$i} {$p}five{$i} {$p}six{$i}", range(1, 6));
$song = static function (string $id, array $lines) use ($db): void {
    $book = substr($id, 0, 3); $num = (int)substr($id, 4);
    $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('{$book}', '{$book}', 1, 0)");
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$num}, 'Wicker lantern', '{$book}', 'en')");
    if ($lines !== []) { lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => $lines]]); }
};
$there = static fn(string $id): bool => (int)$db->query("SELECT COUNT(*) FROM tblSongs WHERE SongId = '{$id}'")->fetch_row()[0] === 1;
$refused = static fn(array $r): bool => !$r['ok'] && $r['status'] === 409 && ($r['reason'] ?? '') === 'words_differ';

$song('AAA-1', $h('a'));
$song('BBB-1', $h('b'));
$r = duplicateSongMergeExecute($db, 'AAA-1', 'BBB-1', false, null);
chk('songs with different words are not merged', $refused($r) && $there('BBB-1'), json_encode($r));
$r = duplicateSongMergeExecute($db, 'AAA-1', 'BBB-1', true, null);
chk('force alone is not enough', $refused($r) && $there('BBB-1'), json_encode($r));

/* The page: refused with the reason word, then accepted with the field. */
$post = static function (array $fields): array {
    $args = escapeshellarg('--req=' . json_encode(['post' => $fields]));
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $args . ' 2>/dev/null');
    [$status, $body] = array_pad(explode('|', $out, 2), 2, '');
    return [(int)$status, json_decode($body, true) ?: []];
};
require_once $web . '/manage/includes/auth.php';
$base = ['action' => 'merge', 'survivor_id' => 'AAA-1', 'duplicate_id' => 'BBB-1', 'force' => '1'];
[$status, $body] = $post($base);
chk('the page answers 409 words_differ', $status === 409 && ($body['reason'] ?? '') === 'words_differ' && $there('BBB-1'), $status . ' ' . json_encode($body));
[$status, $body] = $post($base + ['confirmDifferent' => '1']);
chk('and merges when confirmDifferent is sent', ($body['success'] ?? false) === true && !$there('BBB-1') && $there('AAA-1'), $status . ' ' . json_encode($body));

$song('BBB-2', $h('b'));
$r = duplicateSongMergeExecute($db, 'AAA-1', 'BBB-2', false, null, true);
chk('the core accepts the confirmation', $r['ok'] && !$there('BBB-2'), json_encode($r));

/* A recorded translation is still two lots of words. */
$song('AAA-3', $h('c'));
$song('BBB-3', $h('d'));
$db->query("INSERT INTO tblSongTranslations (SourceSongId, TranslatedSongId, TargetLanguage) VALUES ('AAA-3', 'BBB-3', 'cy')");
$r = duplicateSongMergeExecute($db, 'AAA-3', 'BBB-3', false, null);
chk('a recorded translation with other words asks too', $refused($r) && $there('BBB-3'), json_encode($r));

$song('AAA-4', $h('e'));
$song('BBB-4', $h('e'));
$r = duplicateSongMergeExecute($db, 'AAA-4', 'BBB-4', false, null);
chk('the same words merge as before', $r['ok'] && !$there('BBB-4'), json_encode($r));
$song('AAA-5', $h('f'));
$song('BBB-5', []);
$r = duplicateSongMergeExecute($db, 'AAA-5', 'BBB-5', false, null);
chk('a song without words merges as before', $r['ok'] && !$there('BBB-5'), json_encode($r));

$api = (string)file_get_contents($web . '/api.php');
$case = substr($api, (int)strpos($api, "case 'admin_song_merge':"), 2500);
chk('admin_song_merge passes the confirmation on', str_contains($case, "\$body['confirmDifferent']")
    && preg_match('/duplicateSongMergeExecute\(\$db, \$survivor, \$duplicate, \$force, \$userId, \$confirmDifferent\)/', $case) === 1
    && str_contains($case, "'reason' => 1"));

/* The words cannot be read: nothing changes, even with the confirmation. */
$song('AAA-6', $h('g'));
$song('BBB-6', $h('i'));
$db->query('RENAME TABLE tblLyrics TO tblLyricsAway');
$r = duplicateSongMergeExecute($db, 'AAA-6', 'BBB-6', false, null, true);
$db->query('RENAME TABLE tblLyricsAway TO tblLyrics');
chk('if the words cannot be compared the merge is refused', !$r['ok'] && $r['status'] === 500 && ($r['reason'] ?? '') === 'words_unchecked' && $there('BBB-6'), json_encode($r));

$db->query('DROP DATABASE `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
