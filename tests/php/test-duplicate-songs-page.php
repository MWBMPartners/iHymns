<?php

declare(strict_types=1);

/**
 * iHymns — what Find Duplicates groups, after a real rebuild (#2441)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: made-up hymns go in, the real matching runs, and the real page is read
 * to see which songs it puts together, and that it ticks none of them.
 *
 * DETAILED: a database built from schema.sql, songMatchRebuild() (no
 * hand-written scores), then manage/duplicate-songs.php rendered in this
 * process with a signed-in admin. The checks run in a shutdown function
 * because the page's includes end the request themselves.
 *
 * Without IHYMNS_TEST_DSN it prints SKIP loudly: NOT RUN.
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-duplicate-songs-page.php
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
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2441_page'); define('DB_CHARSET', 'utf8mb4'); define('DB_PREFIX', '');
/* Child run: one POST to the page, answered as "status|body". */
$post = str_starts_with((string)($argv[1] ?? ''), '--post=') ? json_decode(substr($argv[1], 7), true) : null;
if (is_array($post)) {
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
    $_POST = $post;
    register_shutdown_function(static function (): void {
        $body = '';
        while (ob_get_level()) { $body = ob_get_clean() . $body; }
        echo (int)http_response_code() . '|' . trim($body);
    });
    require $web . '/manage/duplicate-songs.php';
    exit;
}
$_SERVER = ['HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/manage/duplicate-songs', 'REQUEST_METHOD' => 'GET'] + $_SERVER;
session_save_path(sys_get_temp_dir());
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
$db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
$db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->select_db(DB_NAME);
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
ob_start();
require_once $web . '/manage/includes/auth.php';
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/lyric_lines_sync.php';
require_once $web . '/includes/song_match_index.php';

$db->query("INSERT INTO tblUsers (Id, Username, Role, DisplayName) VALUES (1, 'chk', 'global_admin', 'chk')");
foreach (['AAA', 'BBB', 'CCC', 'DDD'] as $book) {
    $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('{$book}', '{$book}', 1, 0)");
}
$song = static function (string $id, string $title, array $lines, array $writers = []) use ($db): void {
    $book = substr($id, 0, 3); $num = (int)substr($id, 4);
    $st = $db->prepare("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES (?, ?, ?, ?, 'en')");
    $st->bind_param('siss', $id, $num, $title, $book);
    $st->execute();
    foreach ($writers as $w) {
        $st = $db->prepare('INSERT INTO tblSongWriters (SongId, Name) VALUES (?, ?)');
        $st->bind_param('ss', $id, $w);
        $st->execute();
    }
    lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => $lines]]);
};
/* Made-up verses: $p keeps one hymn's words apart from another's. */
$h = static fn(string $p, int $k): array => array_map(static fn(int $i): string => "{$p}one{$i} {$p}two{$i} {$p}three{$i} {$p}four{$i} {$p}five{$i} {$p}six{$i}", range(1, $k));
$dox = ['To Father Son and Holy Ghost', 'the God whom we adore', 'be glory as it was is now', 'and shall be evermore'];
$gloria = ['Glory be to the Father and to the Son', 'and to the Holy Ghost', 'as it was in the beginning is now and ever shall be', 'world without end Amen Amen'];

/* Two different hymns, each in two books, all ending with one doxology. */
$song('AAA-1', 'Through all the changing scenes', [...$h('x', 4), ...$dox], ['Tate']);
$song('BBB-1', 'Awake my tongue thy tribute', [...$h('y', 4), ...$dox], ['Needham']);
$song('CCC-1', 'Changing scenes of life', [...$h('x', 4), ...$dox], ['Tate']);
$song('DDD-1', 'My tongue awake', [...$h('y', 4), ...$dox], ['Needham']);
/* A doxology stored as a song of its own. */
$song('AAA-20', 'Gloria Patri', $gloria);
$song('BBB-21', 'The Lord is my shepherd', [...$h('p', 12), ...$gloria], ['Rous']);
$song('CCC-22', 'O be joyful in the Lord', [...$h('q', 12), ...$gloria], ['Kethe']);
$song('DDD-23', 'Lord thou hast searched me out', [...$h('r', 12), ...$gloria], ['Watts']);
/* Altered copies: one title is the other's first line; one shares its first line. */
$song('AAA-30', 'When peace like a river', ['When peace like a river attendeth my way', ...$h('m', 5)]);
$song('BBB-30', 'It is well', ['When peace like a river upon me doth flow', ...$h('m', 4), ...$h('n', 4)]);
$song('AAA-40', 'To God be the glory', ['Great things he hath taught us great things he hath done', ...$h('s', 5)], ['Fanny Crosby']);
$song('BBB-40', 'Praise the Lord', ['Great things he hath taught us great things he hath done', ...$h('s', 3), ...$h('t', 4)], ['Frances Jane van Alstyne']);
/* A true copy with a verse missing. */
$song('AAA-50', 'Rock of ages', $h('u', 12));
$song('BBB-50', 'Cleft for me', array_slice($h('u', 12), 0, 8));
/* One title, different words: alone, and beside a real pair. */
$song('AAA-51', 'Abide with me', $h('v', 6));
$song('BBB-51', 'Abide with me', $h('w', 6));
$song('AAA-60', 'Lead kindly light', $h('j', 6), ['Traditional']);
$song('BBB-60', 'Lead kindly light', $h('j', 6), ['Traditional']);
$song('CCC-60', 'Lead kindly light', $h('k', 6), ['Traditional']);

$report = songMatchRebuild($db);
initSession();
$_SESSION = ['user_id' => 1, 'username' => 'chk', 'last_activity' => time(), 'admin_token_checked' => time(),
    'admin_password_only_until' => time() + 9999, 'admin_password_only_since' => time()];

register_shutdown_function(static function () use ($report): void {
    $html = '';
    while (ob_get_level()) { $html = ob_get_clean() . $html; }
    $fail = 0; $pass = 0;
    $chk = static function (string $label, bool $cond, string $detail = '') use (&$fail, &$pass): void {
        if ($cond) { $pass++; } else { $fail++; }
        echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    };
    /* Each group as "ID- ID-": + ticked, - not. No box may be +. */
    $groups = []; $cards = [];
    foreach (array_slice(explode('class="card mb-2 dup-cluster"', $html), 1) as $card) {
        preg_match_all('/class="dup-pick" value="([^"]+)"[^>]*?( checked)? aria/', $card, $picks, PREG_SET_ORDER);
        $members = array_map(static fn(array $m): string => $m[1] . (empty($m[2]) ? '-' : '+'), $picks);
        sort($members);
        $groups[] = implode(' ', $members);
        $cards[implode(' ', $members)] = $card;
    }
    sort($groups);
    $all = implode(' | ', $groups);
    $chk('the rebuild ran and the page rendered', $report['ran'] && !str_contains($html, "detection couldn") && $groups !== [], json_encode($report));
    $has = static fn(string $g): bool => in_array($g, $groups, true);
    $chk('hymns sharing a closing doxology stay apart', $has('AAA-1- CCC-1-') && $has('BBB-1- DDD-1-'), $all);
    $chk('a doxology on its own joins no hymn that ends with it', preg_match('/AAA-20|BBB-21|CCC-22|DDD-23/', $all) === 0, $all);
    $chk('a title that is the other copy\'s first line lists an altered pair', $has('AAA-30- BBB-30-'), $all);
    $chk('the same first line lists an altered pair', $has('AAA-40- BBB-40-'), $all);
    $chk('a copy with a verse missing is found', $has('AAA-50- BBB-50-'), $all);
    $chk('same title, different words: listed and labelled', $has('AAA-51- BBB-51-')
        && substr_count($cards['AAA-51- BBB-51-'] ?? '', '>different words<') === 2, $all);
    $chk('beside a real pair only the odd one is labelled', $has('AAA-60- BBB-60- CCC-60-')
        && substr_count($cards['AAA-60- BBB-60- CCC-60-'] ?? '', '>different words<') === 1, $all);
    $chk('no song arrives ticked', $groups !== [] && !str_contains($all, '+'), $all);
    $chk('a stand-in name is not shown as a shared writer', !str_contains($cards['AAA-60- BBB-60- CCC-60-'] ?? 'shared writer', 'shared writer'));
    $chk('a real name still is', str_contains($cards['AAA-1- CCC-1-'] ?? '', 'shared writer'));
    /* The server must refuse when fewer than two songs are named, and write nothing. */
    $send = static fn(array $p): string => (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
        . ' ' . escapeshellarg('--post=' . json_encode($p)) . ' 2>/dev/null');
    $count = static function (): string {
        $d = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
        return implode('/', array_map(static fn(string $t): string => (string)$d->query("SELECT COUNT(*) FROM {$t}")->fetch_row()[0], ['tblSongs', 'tblSongLinks']));
    };
    $before = $count();
    foreach ([
        'link with no song'    => ['action' => 'link', 'song_ids' => ''],
        'link with one song'   => ['action' => 'link', 'song_ids' => 'AAA-1'],
        'merge with no song'   => ['action' => 'merge', 'survivor_id' => 'AAA-1', 'duplicate_id' => ''],
        'merge of one song'    => ['action' => 'merge', 'survivor_id' => 'AAA-1', 'duplicate_id' => 'AAA-1'],
    ] as $name => $p) {
        $out = $send($p);
        $chk("server refuses a {$name}", str_starts_with($out, '400|') && str_contains($out, 'Pick at least two songs'), $out);
    }
    $chk('the refused requests changed nothing', $count() === $before, $before . ' -> ' . $count());
    $d = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
    $d->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
    echo "\n{$pass} passed, {$fail} failed\n";
    exit($fail ? 1 : 0);
});
require $web . '/manage/duplicate-songs.php';
