<?php

declare(strict_types=1);

/**
 * iHymns — what Find Duplicates lists, after a real rebuild (#2441)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: made-up hymns go in, the real matching runs, and each list of the real
 * page is read: which songs it puts together, what it says, what it ticks.
 *
 * DETAILED: a database built from schema.sql, songMatchRebuild() (no
 * hand-written scores), then manage/duplicate-songs.php run in a child process
 * for each list and each POST, with a signed-in admin. A child, because the
 * page's includes end the request themselves.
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
/* Child run: one request to the page, answered as "status|body". */
$child = str_starts_with((string)($argv[1] ?? ''), '--req=') ? json_decode(substr($argv[1], 6), true) : null;
if (is_array($child)) {
    $post = $child['post'] ?? null;
    $_SERVER = ['HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/manage/duplicate-songs', 'REQUEST_METHOD' => $post === null ? 'GET' : 'POST',
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ORIGIN' => 'https://example.test'] + $_SERVER;
    session_save_path(sys_get_temp_dir());
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    ob_start();
    require_once $web . '/manage/includes/auth.php';
    require_once $web . '/includes/db_mysql.php';
    initSession();
    $_SESSION = ['user_id' => 1, 'username' => 'chk', 'last_activity' => time(), 'admin_token_checked' => time(),
        'admin_password_only_until' => time() + 9999, 'admin_password_only_since' => time()];
    $_POST = $post ?? [];
    $_GET = $child['get'] ?? [];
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

/* One title in one published songbook. */
$song('AAA-70', 'Twice printed', $h('f', 6));
$song('AAA-71', 'Twice printed', $h('f', 6));
/* One copy without words. */
$song('AAA-80', 'Silent copy', $h('g', 6));
$song('BBB-80', 'Silent copy', []);
/* Different titles joined only by a web link, or (stored pair removed below) by a code. */
$song('AAA-90', 'Linked by web', $h('l', 6));
$song('BBB-90', 'Another name entirely', $h('wb', 6));
$db->query("INSERT INTO tblExternalLinkTypes (Id, Slug, Name) VALUES (9001, 'chk-site', 'Check site')");
foreach (['AAA-90', 'BBB-90'] as $id) {
    $db->query("INSERT INTO tblSongExternalLinks (SongId, LinkTypeId, Url) VALUES ('{$id}', 9001, 'https://example.test/x')");
}
$song('AAA-95', 'Code holder one', $h('cd', 6));
$song('BBB-95', 'Quite another', $h('ce', 6));
$db->query("UPDATE tblSongs SET Ccli = '12345' WHERE SongId IN ('AAA-95', 'BBB-95')");

$report = songMatchRebuild($db);
$db->query("DELETE FROM tblSongLinkSuggestions WHERE SongIdA = 'AAA-95'");

$fail = 0; $pass = 0;
$chk = static function (string $label, bool $cond, string $detail = '') use (&$fail, &$pass): void {
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
};
$send = static fn(array $req): string => (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
    . ' ' . escapeshellarg('--req=' . json_encode($req)) . ' 2>/dev/null');
/* A list as [html, cards keyed by their songs "ID ID"]. */
$view = static function (array $get) use ($send): array {
    $html = $send(['get' => $get]);
    $cards = [];
    foreach (array_slice(explode('class="card mb-2 dup-cluster"', $html), 1) as $card) {
        preg_match_all('/<tr data-song="([^"]+)"/', $card, $m);
        $ids = $m[1];
        sort($ids);
        $cards[implode(' ', $ids)] = explode('</form>', $card)[0];
    }
    return [$html, $cards];
};
[$agreeHtml, $agree] = $view([]);
[$checkHtml, $check] = $view(['list' => 'check']);
[$differHtml, $differ] = $view(['list' => 'differ']);
$keys = static fn(array $c): string => implode(' | ', array_keys($c));
$line = static function (string $card, string $id): string {
    return preg_match('/<tr data-song="' . preg_quote($id, '/') . '".*?<div class="small dup-why">(.*?)<\/div>/s', $card, $m) ? $m[1] : '';
};

$chk('the rebuild ran and the three lists rendered', $report['ran'] && !str_contains($agreeHtml . $checkHtml . $differHtml, "detection couldn") && $agree !== [] && $check !== [] && $differ !== [], json_encode($report));
foreach (['agree' => $agreeHtml, 'check' => $checkHtml, 'differ' => $differHtml] as $name => $html) {
    $chk("{$name}: its link is marked as the current list", (bool)preg_match('/aria-current="page" href="\?list=' . $name . '"/', $html) && substr_count($html, 'aria-current="page" href="?list=') === 1);
    $chk("{$name}: nothing is ticked", preg_match('/type="checkbox"[^>]*\bchecked\b/', $html) === 0);
}
$chk('an unknown list or page shows the first', str_contains($view(['list' => 'nope', 'page' => '-3'])[0], 'aria-current="page" href="?list=agree"'));

echo "\nwords agree\n";
$chk('hymns sharing a closing doxology stay apart', isset($agree['AAA-1 CCC-1'], $agree['BBB-1 DDD-1']), $keys($agree));
$chk('a doxology on its own joins no hymn that ends with it', preg_match('/AAA-20|BBB-21|CCC-22|DDD-23/', $keys($agree)) === 0, $keys($agree));
$chk('altered copies and a copy with a verse missing are found', isset($agree['AAA-30 BBB-30'], $agree['AAA-40 BBB-40'], $agree['AAA-50 BBB-50']), $keys($agree));
$chk('only the two that share words are together', isset($agree['AAA-60 BBB-60']), $keys($agree));
$said = $line($agree['AAA-1 CCC-1'] ?? '', 'CCC-1');
$chk('the line says the words and writer are the same', str_contains($said, 'Same words.') && str_contains($said, 'Same writer (Tate).') && !str_contains($said, 'songbook'), $said);
$chk('a stand-in name is not shown as a shared writer', !str_contains($agree['AAA-60 BBB-60'] ?? 'Same writer', 'Same writer'));
$twice = $agree['AAA-70 AAA-71'] ?? '';
$chk('a pair in one songbook is listed and says so', str_contains($line($twice, 'AAA-71'), 'Both are in this songbook.'), $keys($agree));
$chk('and an official songbook keeps the typed confirmation', str_contains($twice, 'dup-confirm-input') && str_contains($twice, 'data-force="1" disabled'));
$chk('a card across books is not guarded', !str_contains($agree['AAA-1 CCC-1'] ?? 'dup-confirm-input', 'dup-confirm-input'));
$chk('these cards offer Link, Merge and Dismiss', str_contains($twice, 'dup-link-btn') && str_contains($twice, 'dup-merge-btn') && str_contains($twice, 'dup-dismiss-btn'));

echo "\ncannot tell\n";
$chk('a copy without words is there, and says which copy has none', isset($check['AAA-80 BBB-80'])
    && str_contains($line($check['AAA-80 BBB-80'], 'BBB-80'), 'This copy has no words'), $keys($check));
$chk('it is not also under words agree', !isset($agree['AAA-80 BBB-80']));
$chk('a shared web link is cannot tell', isset($check['AAA-90 BBB-90']), $keys($check));
$chk('a shared code with no stored answer is cannot tell', isset($check['AAA-95 BBB-95']), $keys($check));

echo "\nsame title, different words\n";
$abide = $differ['AAA-51 BBB-51'] ?? '';
$chk('different words are listed and said in words', str_contains($line($abide, 'BBB-51'), '<strong>different words</strong>'), $keys($differ));
$chk('beside a real pair the odd one is a group of its own', str_contains($differ['AAA-60 BBB-60 CCC-60'] ?? '', 'data-blocks="AAA-60,BBB-60|CCC-60"'), $keys($differ));
$chk('no tick box, Keep, Link or Merge there; Dismiss stays', preg_match('/dup-pick|name="survivor"|dup-link-btn" |dup-merge-btn"/', implode('', $differ)) === 0 && str_contains($abide, 'dup-dismiss-btn'));

echo "\nwords changed since the rebuild\n";
lyricLinesWriteComponents($db, 'BBB-50', [['type' => 'verse', 'number' => 1, 'lines' => $h('zz', 12)]]);
$now = $view([])[1]['AAA-50 BBB-50'] ?? '';
$chk('the line is the fresh comparison and says so', str_contains($line($now, 'BBB-50'), '<strong>Different words</strong>') && str_contains($line($now, 'BBB-50'), 'Words changed since the last rebuild'), $line($now, 'BBB-50'));

echo "\nthe index notices\n";
$chk('a current index has no notice', !str_contains($agreeHtml, 'older matching rules') && !str_contains($agreeHtml, 'has not been built'));
$db->query('UPDATE tblSongMatchState SET RulesVersion = 1');
$chk('old rules are said, pointing to Rebuild', str_contains($view([])[0], 'from older matching rules. Press <strong>Rebuild'));
$db->query('DELETE FROM tblSongMatchState');
$chk('an empty index is said', str_contains($view([])[0], 'has not been built yet'));

echo "\nrefusals and dismissals\n";
$count = static function () use ($db): string {
    return implode('/', array_map(static fn(string $t): string => (string)$db->query("SELECT COUNT(*) FROM {$t}")->fetch_row()[0], ['tblSongs', 'tblSongLinks', 'tblSongLinkSuggestionsDismissed']));
};
$before = $count();
foreach ([
    'link with no song'    => ['action' => 'link', 'song_ids' => ''],
    'link with one song'   => ['action' => 'link', 'song_ids' => 'AAA-1'],
    'merge with no song'   => ['action' => 'merge', 'survivor_id' => 'AAA-1', 'duplicate_id' => ''],
    'merge of one song'    => ['action' => 'merge', 'survivor_id' => 'AAA-1', 'duplicate_id' => 'AAA-1'],
] as $name => $p) {
    $out = $send(['post' => $p]);
    $chk("server refuses a {$name}", str_starts_with($out, '400|') && str_contains($out, 'Pick at least two songs'), $out);
}
$chk('the refused requests changed nothing', $count() === $before, $before . ' -> ' . $count());
$dismissed = static fn(): array => array_column($db->query("SELECT CONCAT(SongIdA, '|', SongIdB) FROM tblSongLinkSuggestionsDismissed ORDER BY SongIdA, SongIdB")->fetch_all(MYSQLI_NUM), 0);
$out = $send(['post' => ['action' => 'dismiss', 'blocks' => 'AAA-60,BBB-60|CCC-60']]);
$chk('Dismiss on several groups writes only the pairs between them', str_contains($out, 'success') && $dismissed() === ['AAA-60|CCC-60', 'BBB-60|CCC-60'], $out . ' ' . implode(',', $dismissed()));
$db->query('DELETE FROM tblSongLinkSuggestionsDismissed');
$send(['post' => ['action' => 'dismiss', 'blocks' => 'CCC-60,AAA-60,BBB-60']]);
$chk('Dismiss on one group writes every pair', $dismissed() === ['AAA-60|BBB-60', 'AAA-60|CCC-60', 'BBB-60|CCC-60'], implode(',', $dismissed()));
$chk('a dismissed card is gone', !isset($view([])[1]['AAA-60 BBB-60']) && !isset($view(['list' => 'differ'])[1]['AAA-60 BBB-60 CCC-60']));

echo "\npaging and long cards\n";
for ($i = 201; $i <= 228; $i++) { $song("AAA-{$i}", "Paged hymn {$i}", $h("pg{$i}x", 6)); $song("BBB-{$i}", "Paged hymn {$i}", $h("pg{$i}x", 6)); }
for ($i = 300; $i <= 313; $i++) { $song("CCC-{$i}", 'Very common', []); }
songMatchRebuild($db);
[$one, $cardsOne] = $view([]);
[$two, $cardsTwo] = $view(['page' => '2']);
$chk('25 cards a page, the rest on the next', count($cardsOne) === 25 && count($cardsTwo) > 0 && array_intersect_key($cardsOne, $cardsTwo) === []
    && str_contains($one, 'Page 1 of 2') && str_contains($one, 'list=agree&amp;page=2'), count($cardsOne) . '/' . count($cardsTwo));
$chk('a page past the end shows the first', count($view(['page' => '99'])[1]) === 25);
$long = '';
foreach ($view(['list' => 'check'])[1] as $k => $card) { if (str_contains($k, 'CCC-300')) { $long = $card; } }
$chk('a card shows 12 groups and says how many are left', substr_count($long, '<tr data-song=') === 12 && str_contains($long, '2 more group(s)'), (string)substr_count($long, '<tr data-song='));

echo "\nno grouping of its own\n";
$src = (string)file_get_contents($web . '/manage/duplicate-songs.php');
$chk('the page asks duplicateSongListData() and joins nothing itself', str_contains($src, 'duplicateSongListData($db)')
    && preg_match('/NormalizedTitle|ihymns_normalize_title|\$union|\$byNorm|tblSongExternalLinks/', $src) === 0);

$db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
