<?php

declare(strict_types=1);

/**
 * iHymns — chords held only by the removed copy of a merge (#2508, D-237)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: two copies of a made-up hymn are merged and only the one being removed has
 * chords. If both copies are word for word the same, the chords move across. If
 * anything at all differs, they stay put until a person says they may be deleted.
 *
 * DETAILED: a database built from schema.sql, duplicateSongMergeExecute(), the
 * preview and POSTs to the real page.
 *
 * Without IHYMNS_TEST_DSN it prints SKIP loudly: NOT RUN.
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-duplicate-merge-chords.php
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
define('IHYMNS_DATA_SHARE_DIR', sys_get_temp_dir() . '/ihymns-dup-merge-chords-' . getmypid());
mkdir(IHYMNS_DATA_SHARE_DIR, 0700);
register_shutdown_function(static function (): void {
    @rmdir(IHYMNS_DATA_SHARE_DIR);
});
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2508_mchords'); define('DB_CHARSET', 'utf8mb4'); define('DB_PREFIX', '');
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
require_once $web . '/includes/duplicate_merge_music.php';
require_once $web . '/manage/includes/auth.php';

$one = static fn(string $sql): mixed => $db->query($sql)->fetch_row()[0] ?? null;
$there = static fn(string $id): bool => (int)$one("SELECT COUNT(*) FROM tblSongs WHERE SongId = '{$id}'") === 1;
$v1 = ['one lantern by the door', 'two kettles on the floor', 'three ribbons in the rain', 'four buttons on a chain'];
$v2 = ['five pebbles in a row', 'six candles burning low', 'seven sparrows on the wall', 'eight apples in the hall'];
$sec = static fn(array $lines, ?array $chords = null, string $type = 'verse', int $n = 1): array
    => ['type' => $type, 'number' => $n, 'lines' => $lines] + ($chords === null ? [] : ['chords' => $chords]);
$two = static fn(?array $a = null, ?array $b = null): array => [$sec($v1, $a), $sec($v2, $b, 'verse', 2)];
$chordsA = ['G', 'C D', null, null];
$chordsB = [null, null, 'Em', null];
$next = 0;
/* A kept song and a copy to remove, with the sections given. */
$pair = static function (array $kept, array $going) use ($db, &$next): array {
    $next++;
    $ids = ["AAA-{$next}", "BBB-{$next}"];
    foreach ($ids as $i => $id) {
        $book = substr($id, 0, 3);
        $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('{$book}', '{$book}', 1, 0)");
        $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$next}, 'Wicker lantern', '{$book}', 'en')");
        lyricLinesWriteComponents($db, $id, $i === 0 ? $kept : $going);
    }
    return $ids;
};
$lines = static fn(string $id): array => $db->query("SELECT l.Id, l.LineText, l.ChordsJson, l.Note, l.ComponentId FROM tblLyricLines l JOIN tblLyrics y ON y.Id = l.LyricsId
    WHERE y.SongId = '{$id}' AND y.Source = 'ihymns' ORDER BY l.SortOrder, l.Id")->fetch_all(MYSQLI_ASSOC);
$chordsOf = static fn(string $id): array => array_map(static fn($r) => $r['ChordsJson'] === null ? null : json_decode($r['ChordsJson']), $lines($id));
$merge = static fn(string $a, string $b, bool $chordsOk = false, bool $differ = false, bool $wordsOk = false, ?array $yes = null): array
    => duplicateSongMergeExecute($db, $a, $b, true, 1, $differ, $wordsOk, $yes, $chordsOk);
$asked = static fn(array $r): bool => !$r['ok'] && $r['status'] === 409 && ($r['reason'] ?? '') === 'chords_lost';

/* Certain: the same lines in the same sections, and the kept copy has no chords. */
[$a, $b] = $pair($two(), $two($chordsA, $chordsB));
$db->query("UPDATE tblLyricLines l JOIN tblLyrics y ON y.Id = l.LyricsId SET l.Note = 'softly' WHERE y.SongId = '{$a}' AND l.LineText = '{$v1[0]}'");
$before = $lines($a);
$r = $merge($a, $b);
$after = $lines($a);
chk('same lines: merged without a question', $r['ok'] && !$there($b), json_encode($r));
chk('same lines: the chords are on the matching kept lines', $chordsOf($a) === array_merge($chordsA, $chordsB), json_encode($chordsOf($a)));
chk('the kept line identities, sections, words and notes are unchanged',
    array_map(static fn($r) => [$r['Id'], $r['LineText'], $r['ComponentId'], $r['Note']], $after)
    === array_map(static fn($r) => [$r['Id'], $r['LineText'], $r['ComponentId'], $r['Note']], $before), json_encode($after));
chk('and the song as it is now is in its history', (int)$one("SELECT COUNT(*) FROM tblSongRevisions WHERE SongId = '{$a}' AND Action = 'merge'") === 1);

/* Anything that differs: ask, and change nothing until then. */
$nearly = $two($chordsA, $chordsB);
$nearly[0]['lines'][1] = 'Two kettles on the floor,';
$cases = [
    'a capital and a comma' => [$two(), $nearly, false],
    'a trailing blank line' => [$two(), [$sec($v1, $chordsA), $sec(array_merge($v2, ['']), $chordsB, 'verse', 2)], false],
    'sections split differently' => [[$sec(array_merge($v1, $v2))], $two($chordsA, $chordsB), false],
    'sections in another order' => [[$sec($v2), $sec($v1, null, 'verse', 2)], $two($chordsA, $chordsB), true],
    'the kept copy has other chords' => [$two(['A', null, null, null]), $two($chordsA, $chordsB), false],
];
foreach ($cases as $name => [$kept, $going, $differ]) {
    [$a, $b] = $pair($kept, $going);
    $was = [$lines($a), $lines($b)];
    $r = $merge($a, $b, false, $differ, true);
    chk("{$name}: asks first", $asked($r) && count($r['chordsLost'] ?? []) === 3, json_encode($r));
    chk("{$name}: nothing changed", $there($b) && [$lines($a), $lines($b)] === $was);
    $keptChords = $chordsOf($a);
    $r = $merge($a, $b, true, $differ, true);
    chk("{$name}: accepted, merged, no chords moved", $r['ok'] && !$there($b) && $chordsOf($a) === $keptChords, json_encode($r));
}
[$a, $b] = $pair($two(), $nearly);
$r = $merge($a, $b);
chk('the list names the chords and their lines', ($r['chordsLost'] ?? []) === ["G - {$v1[0]}", 'C D - Two kettles on the floor,', "Em - {$v2[2]}"], json_encode($r));

/* Words and chords would both be lost: the first answer lists both. */
[$a, $b] = $pair([$sec($v1)], [$sec($v2, $chordsB)]);
$r = $merge($a, $b);
chk('words that would be lost: the chords are listed with them', in_array($r['reason'] ?? '', ['words_differ', 'words_lost'], true) && ($r['chordsLost'] ?? []) === ["Em - {$v2[2]}"], json_encode($r));
$r = $merge($a, $b, false, true, true);
chk('accepting the words does not accept the chords', $asked($r) && $there($b), json_encode($r));

/* Nothing to lose. */
[$a, $b] = $pair($two($chordsA, $chordsB), $two($chordsA, $chordsB));
$r = $merge($a, $b);
chk('the same chords on the same lines: no question', $r['ok'] && $chordsOf($a) === array_merge($chordsA, $chordsB), json_encode($r));

/* Another version of the words (not the ones the one writer holds): never moved, always asked. */
[$a, $b] = $pair($two(), $two());
foreach ([[$a, null], [$b, '"F"']] as [$id, $chord]) {
    $db->query("INSERT INTO tblLyrics (SongId, Source, FormatVersion, IsPrimary, Status) VALUES ('{$id}', 'ttml', '1.0', 0, 'approved')");
    $st = $db->prepare('INSERT INTO tblLyricLines (LyricsId, SortOrder, LineText, ChordsJson) VALUES (?, 0, ?, ?)');
    $lid = (int)$db->insert_id;
    $st->bind_param('iss', $lid, $v1[0], $chord);
    $st->execute();
}
$r = $merge($a, $b);
chk('chords on another version of the words are asked about', $asked($r) && ($r['chordsLost'] ?? []) === ["F - {$v1[0]}"] && $there($b), json_encode($r));

/* D-236 covers chords that move. */
$confirm = static fn(string $id) => $db->query("UPDATE tblSongs SET LyricsPublicDomain = 1, LyricsPdConfirmedAt = UTC_TIMESTAMP(), LyricsPdConfirmedBy = 1,
    MusicPublicDomain = 1, MusicPdConfirmedAt = UTC_TIMESTAMP(), MusicPdConfirmedBy = 1 WHERE SongId = '{$id}'");
$music = static fn(string $id): bool => (int)$one("SELECT COUNT(*) FROM tblSongs WHERE SongId = '{$id}' AND MusicPdConfirmedAt IS NOT NULL") === 1;
[$a, $b] = $pair($two(), $two($chordsA, $chordsB));
$confirm($a);
$p = duplicateMergeArrivingPreview($db, $a, $b);
chk('the preview lists the chords that will move', array_column($p['arriving'], 'label') === ['Chords on 3 lines'] && ($p['removedMusicConfirmed'] ?? null) === false, json_encode($p));
$r = $merge($a, $b);
chk('no answer: they move and the music confirmation goes', $r['ok'] && $chordsOf($a)[0] === 'G' && !$music($a), json_encode($r));
[$a, $b] = $pair($two(), $two($chordsA, $chordsB));
$confirm($a);
$confirm($b);
$p = duplicateMergeArrivingPreview($db, $a, $b);
chk('the preview says the removed copy\'s music was confirmed too', ($p['removedMusicConfirmed'] ?? null) === true, json_encode($p));
$r = $merge($a, $b, false, false, false, array_column($p['arriving'], 'key'));
chk('yes: they move and the confirmation stays', $r['ok'] && $chordsOf($a)[0] === 'G' && $music($a), json_encode($r));

$post = static function (array $fields): array {
    $args = escapeshellarg('--req=' . json_encode(['post' => $fields]));
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $args . ' 2>/dev/null');
    [$status, $body] = array_pad(explode('|', $out, 2), 2, '');
    return [(int)$status, json_decode($body, true) ?: []];
};
[$a, $b] = $pair($two(), $nearly);
$base = ['action' => 'merge', 'survivor_id' => $a, 'duplicate_id' => $b, 'force' => '1'];
[$status, $body] = $post($base);
chk('the page answers 409 chords_lost with the list', $status === 409 && ($body['reason'] ?? '') === 'chords_lost' && count($body['chordsLost'] ?? []) === 3 && $there($b), $status . ' ' . json_encode($body));
[$status, $body] = $post($base + ['confirmChordsLost' => '1']);
chk('the page passes the acceptance on', ($body['success'] ?? false) === true && !$there($b), $status . ' ' . json_encode($body));

$api = (string)file_get_contents($web . '/api.php');
$case = substr($api, (int)strpos($api, "case 'admin_song_merge':"), 6000);
chk('admin_song_merge takes the acceptance and returns the list', str_contains($case, "\$body['confirmChordsLost']")
    && str_contains($case, '$arrivingYes, $confirmChordsLost)') && str_contains($case, "'chordsLost' => 1"));

$db->query('DROP DATABASE `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
