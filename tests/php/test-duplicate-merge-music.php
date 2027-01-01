<?php

declare(strict_types=1);

/**
 * iHymns — a merge asks before files or chords come under a music confirmation (#2508, D-236)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a made-up hymn's music is marked free for everyone. Another copy brings a
 * recording and chords. Unless somebody says those are free too, a visitor who may
 * only see free things must not get them.
 *
 * DETAILED: a database built from schema.sql, duplicateSongMergeExecute(), the
 * preview and POSTs to the real page. The viewer is restricted with the store
 * apps' request header, and asked through the gate song-media.php uses.
 *
 * Without IHYMNS_TEST_DSN it prints SKIP loudly: NOT RUN.
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-duplicate-merge-music.php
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
/* The last log line is written after the database is dropped, so it is kept in a file (#2497):
   not in the repository's own folder. Child runs reach this too. */
define('IHYMNS_DATA_SHARE_DIR', sys_get_temp_dir() . '/ihymns-dup-merge-music-' . getmypid());
mkdir(IHYMNS_DATA_SHARE_DIR, 0700);
register_shutdown_function(static function (): void {
    @rmdir(IHYMNS_DATA_SHARE_DIR);
});
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2508_mmusic'); define('DB_CHARSET', 'utf8mb4'); define('DB_PREFIX', '');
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
/* "There" means visible: a merged song stays, on the deleted list. */
$there = static fn(string $id): bool => (int)$db->query("SELECT COUNT(*) FROM tblSongs WHERE SongId = '{$id}' AND IsDeleted = 0")->fetch_row()[0] === 1;
$refused = static fn(array $r): bool => !$r['ok'] && $r['status'] === 409 && ($r['reason'] ?? '') === 'words_differ';

require_once $web . '/includes/pd_scope.php';
require_once $web . '/includes/duplicate_merge_music.php';
require_once $web . '/manage/includes/auth.php';
$_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE'] = 'public-domain';   /* the viewer who may only have confirmed things */

$one = static fn(string $sql): mixed => $db->query($sql)->fetch_row()[0] ?? null;
$confirm = static fn(string $id) => $db->query("UPDATE tblSongs SET LyricsPublicDomain = 1, LyricsPdConfirmedAt = UTC_TIMESTAMP(), LyricsPdConfirmedBy = 1,
    MusicPublicDomain = 1, MusicPdConfirmedAt = UTC_TIMESTAMP(), MusicPdConfirmedBy = 1 WHERE SongId = '{$id}'");
$music = static fn(string $id): bool => (int)$one("SELECT COUNT(*) FROM tblSongs WHERE SongId = '{$id}' AND MusicPdConfirmedAt IS NOT NULL") === 1;
$may = static function (string $id) use ($db): bool { pdScopeReset(); return pdScopeMediaAllowed($db, $id); };
$file = static function (string $song, string $name) use ($db): int {
    $db->query("INSERT INTO tblSongMedia (SongId, Kind, StorageBackend, FileName, MimeType, SizeBytes, Sha256, Content)
        VALUES ('{$song}', 'audio', 'database', '{$name}', 'audio/mpeg', 1, REPEAT('a', 64), 'x')");
    return (int)$db->insert_id;
};
$owner = static fn(int $id): string => (string)$one("SELECT SongId FROM tblSongMedia WHERE Id = {$id}");
$logged = static fn(string $action, string $id): int => (int)$one("SELECT COUNT(*) FROM tblActivityLog WHERE Action = '{$action}' AND EntityId = '{$id}'");
$pair = static function (string $n) use ($song, $h, $confirm, $file): array {
    $song("AAA-{$n}", $h("w{$n}"));
    $song("BBB-{$n}", $h("w{$n}"));
    $confirm("AAA-{$n}");
    return ["AAA-{$n}", "BBB-{$n}", $file("BBB-{$n}", "take{$n}.mp3")];
};
$merge = static fn(string $a, string $b, ?array $yes = null): array => duplicateSongMergeExecute($db, $a, $b, true, 1, false, false, $yes);
$keys = static fn(string $a, string $b): array => array_column(duplicateMergeArrivingPreview($db, $a, $b)['arriving'], 'key');

/* No answer is "no". */
[$a, $b, $f] = $pair('1');
$p = duplicateMergeArrivingPreview($db, $a, $b);
chk('the preview lists the arriving file and changes nothing', $p['musicConfirmed'] && array_column($p['arriving'], 'label') === ['Audio: take1.mp3'] && $owner($f) === $b && $music($a), json_encode($p));
chk('before: the kept song\'s music is open to a restricted viewer', $may($a) && !$may($b));
$r = $merge($a, $b);
chk('no answer: merged and the file moved', $r['ok'] && $owner($f) === $a, json_encode($r));
chk('no answer: the music confirmation is removed and the person told', !$music($a) && ($r['musicConfirmationRemoved'] ?? null) === true, json_encode($r));
chk('no answer: a public-domain-only viewer cannot get the arriving file', !$may($a));
pdScopeReset();
chk('the words stay confirmed', pdScopeSongFacts($db, $a)['lyrics'] === true);
chk('and it is logged (D-203)', $logged('song.merge_music_pd_removed', $a) === 1);
chk('the kept song is marked as having audio', (int)$one("SELECT HasAudio FROM tblSongs WHERE SongId = '{$a}'") === 1);

/* Yes, for exactly what was shown. */
[$a, $b, $f] = $pair('2');
$r = $merge($a, $b, $keys($a, $b));
chk('yes: the confirmation is kept and the file is open', $r['ok'] && $owner($f) === $a && $music($a) && $may($a) && !isset($r['musicConfirmationRemoved']), json_encode($r));
chk('and the yes is logged', $logged('song.merge_music_pd_kept', $a) === 1);

/* More arrived than was shown. */
[$a, $b, $f] = $pair('3');
$shown = $keys($a, $b);
$f2 = $file($b, 'later.mp3');
$r = $merge($a, $b, $shown);
chk('a yes does not cover a file it was not shown', !$r['ok'] && $r['status'] === 409 && ($r['reason'] ?? '') === 'arriving_changed'
    && count($r['arriving'] ?? []) === 2 && $owner($f) === $b && $owner($f2) === $b && $music($a), json_encode($r));

/* Chords moving with the words. */
$chorded = static function (string $id, array $chords) use ($db, $h): void {
    lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => $h('ch'), 'chords' => $chords]]);
};
$song('AAA-4', []);
$song('BBB-4', []);
$chorded('BBB-4', ['G', 'C', null, null, null, null]);
$confirm('AAA-4');
$confirm('BBB-4');
$p = duplicateMergeArrivingPreview($db, 'AAA-4', 'BBB-4');
chk('chords arriving with the words are listed', array_column($p['arriving'], 'label') === ['Chords on 2 lines'], json_encode($p));
$chorded('BBB-4', ['D', 'C', null, null, null, null]);
$r = $merge('AAA-4', 'BBB-4', array_column($p['arriving'], 'key'));
chk('changed chords are not covered by the old yes', !$r['ok'] && ($r['reason'] ?? '') === 'arriving_changed' && $there('BBB-4'), json_encode($r));
$r = $merge('AAA-4', 'BBB-4');
chk('chords with no answer remove the music confirmation', $r['ok'] && !$music('AAA-4') && !$may('AAA-4'), json_encode($r));

/* Nothing to ask about. */
$song('AAA-5', $h('x'));
$song('BBB-5', $h('x'));
$confirm('AAA-5');
$r = $merge('AAA-5', 'BBB-5');
chk('nothing arriving: the confirmation stays', $r['ok'] && $music('AAA-5') && !isset($r['musicConfirmationRemoved']), json_encode($r));
$song('AAA-6', $h('y'));
$song('BBB-6', $h('y'));
$f = $file('BBB-6', 'six.mp3');
chk('a kept song with unconfirmed music is not asked about', $keys('AAA-6', 'BBB-6') === []);
$r = $merge('AAA-6', 'BBB-6');
chk('and merges as before', $r['ok'] && $owner($f) === 'AAA-6' && !isset($r['musicConfirmationRemoved']), json_encode($r));

$post = static function (array $fields): array {
    $args = escapeshellarg('--req=' . json_encode(['post' => $fields]));
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $args . ' 2>/dev/null');
    [$status, $body] = array_pad(explode('|', $out, 2), 2, '');
    return [(int)$status, json_decode($body, true) ?: []];
};
[$a, $b, $f] = $pair('7');
$base = ['survivor_id' => $a, 'duplicate_id' => $b, 'force' => '1'];
[$status, $body] = $post(['action' => 'merge_preview'] + $base);
chk('the page previews', ($body['success'] ?? false) === true && array_column($body['arriving'] ?? [], 'key') === ["file:{$f}"] && $there($b), $status . ' ' . json_encode($body));
[$status, $body] = $post(['action' => 'merge', 'arrivingPublicDomain' => 'yes', 'arrivingShown' => 'file:0'] + $base);
chk('the page refuses a yes for something else', $status === 409 && ($body['reason'] ?? '') === 'arriving_changed' && $there($b), $status . ' ' . json_encode($body));
[$status, $body] = $post(['action' => 'merge'] + $base);
chk('the page with no answer removes the confirmation and says so', ($body['musicConfirmationRemoved'] ?? null) === true && !$music($a), $status . ' ' . json_encode($body));
[$a, $b, $f] = $pair('8');
[$status, $body] = $post(['action' => 'merge', 'survivor_id' => $a, 'duplicate_id' => $b, 'force' => '1', 'arrivingPublicDomain' => 'yes', 'arrivingShown' => "file:{$f}"]);
chk('the page passes a yes on', ($body['success'] ?? false) === true && $music($a), $status . ' ' . json_encode($body));

$case = substr((string)file_get_contents($web . '/api.php'), (int)strpos((string)file_get_contents($web . '/api.php'), "case 'admin_song_merge':"), 6000);
chk('admin_song_merge previews, passes the answer on and guards it', str_contains($case, 'duplicateMergeArrivingPreview(') && str_contains($case, '$confirmWordsLost, $arrivingYes, $confirmChordsLost)')
    && str_contains($case, "userHasEntitlement('confirm_public_domain'") && str_contains($case, "'arriving' => 1") && str_contains($case, "'musicConfirmationRemoved' => 1"));
$page = (string)file_get_contents($web . '/manage/duplicate-songs.php');
chk('the page asks with the shared dialog and shows the removal', str_contains($page, 'iHymnsConfirm.choose(') && str_contains($page, "action: 'merge_preview'")
    && str_contains($page, 'j.musicConfirmationRemoved'));

$db->query('DROP DATABASE `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
