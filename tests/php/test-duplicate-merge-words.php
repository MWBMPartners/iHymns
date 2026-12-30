<?php

declare(strict_types=1);

/**
 * iHymns — merging duplicate songs never deletes words unasked (#2441)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: made-up hymns are merged. Words move to a song that has none, and
 * nothing is deleted until a person has said yes.
 *
 * DETAILED: a database built from schema.sql, POSTs to the real page (in a child process,
 * because the page ends the request itself).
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
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2441_mw_main'); define('DB_CHARSET', 'utf8mb4'); define('DB_PREFIX', '');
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
/* This branch's schema.sql has no tblUserSongMarkup, but the three sites share one database, so the
   live merge can meet it (#2507). The same definition as the newer branches. */
$db->query('CREATE TABLE tblUserSongMarkup (
    Id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, UserId INT UNSIGNED NOT NULL, SongId VARCHAR(20) NOT NULL,
    Kind VARCHAR(20) NOT NULL DEFAULT \'note\', StartLineId BIGINT UNSIGNED NULL, EndLineId BIGINT UNSIGNED NULL,
    Body MEDIUMTEXT NULL,
    FOREIGN KEY (UserId) REFERENCES tblUsers(Id) ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (SongId) REFERENCES tblSongs(SongId) ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (StartLineId) REFERENCES tblLyricLines(Id) ON DELETE SET NULL ON UPDATE CASCADE,
    FOREIGN KEY (EndLineId) REFERENCES tblLyricLines(Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/lyric_lines_sync.php';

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

/* The merge as the page does it, one POST each. */
$merge = static function (string $keep, string $go, bool $yes = false): array {
    $fields = ['action' => 'merge', 'survivor_id' => $keep, 'duplicate_id' => $go, 'force' => '1'] + ($yes ? ['confirmWordsLost' => '1'] : []);
    $args = escapeshellarg('--req=' . json_encode(['post' => $fields]));
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $args . ' 2>/dev/null');
    [$status, $body] = array_pad(explode('|', $out, 2), 2, '');
    $j = json_decode($body, true) ?: [];
    return ['ok' => ($j['success'] ?? false) === true, 'status' => (int)$status, 'body' => substr($out, 0, 600)] + $j;
};
require_once $web . '/includes/lyric_lines_read.php';
require_once $web . '/manage/includes/auth.php';

$song('AAA-4', $h('e'));
$song('BBB-4', $h('e'));
$r = $merge('AAA-4', 'BBB-4');
chk('the same words merge unasked', $r['ok'] && !$there('BBB-4'), json_encode($r));
chk('and the merged song\'s now empty section is not carried over', (int)$db->query("SELECT COUNT(*) FROM tblSongComponents WHERE SongId = 'AAA-4'")->fetch_row()[0] === 1);
$song('AAA-5', $h('f'));
$song('BBB-5', []);
$r = $merge('AAA-5', 'BBB-5');
chk('a song without words merges unasked', $r['ok'] && !$there('BBB-5'), json_encode($r));

/* Words move, or are listed before anything is deleted. */
$one = static fn(string $sql): int => (int)$db->query($sql)->fetch_row()[0];
$words = static fn(string $id): array => array_merge([], ...array_column(lyricLinesAssembleComponents($db, $id), 'lines'));
$ids = static fn(string $id): array => array_map('intval', array_column($db->query("SELECT l.Id FROM tblLyricLines l JOIN tblLyrics y ON y.Id = l.LyricsId WHERE y.SongId = '{$id}' ORDER BY l.SortOrder, l.Id")->fetch_all(MYSQLI_NUM), 0));

/* The kept song has an empty lyrics row and an empty section; the other has six lines and everything on them. */
$song('AAA-7', []);
lyricLinesWriteComponents($db, 'AAA-7', [['type' => 'verse', 'number' => 1, 'lines' => ['', '']], ['type' => 'bridge', 'number' => 1, 'lines' => []]]);
$db->query("UPDATE tblSongs SET ArrangementJson = '[1,0,1]' WHERE SongId = 'AAA-7'");
$db->query("INSERT INTO tblSongArrangements (SongId, Name, IsDefault, ComponentOrderJson) VALUES ('AAA-7', 'Sunday', 1, '[1]'), ('AAA-7', 'Old', 0, '[0]')");
$song('BBB-7', []);
lyricLinesWriteComponents($db, 'BBB-7', [
    ['type' => 'verse', 'number' => 1, 'lines' => array_slice($h('j'), 0, 3)],
    ['type' => 'bridge', 'number' => 1, 'lines' => []],
    ['type' => 'chorus', 'number' => 1, 'lines' => array_slice($h('j'), 3)],
]);
/* Positions count the sections that hold lines: 0 = verse, 1 = chorus. */
$db->query("UPDATE tblSongs SET ArrangementJson = '[1,0,1]', LyricsText = 'jone1' WHERE SongId = 'BBB-7'");
$db->query("INSERT INTO tblSongArrangements (SongId, Name, IsDefault, ComponentOrderJson) VALUES ('BBB-7', 'Sunday', 1, '[1,1]')");
$lineIds = $ids('BBB-7');
$lyr = $one("SELECT Id FROM tblLyrics WHERE SongId = 'BBB-7'");
$db->query("INSERT INTO tblLyricLineTranslations (LineId, LyricsId, TargetLanguage, Text) VALUES ({$lineIds[0]}, {$lyr}, 'cy', 'llinell')");
$db->query("INSERT INTO tblLyricLineAnnotations (StartLineId, LyricsId, Body) VALUES ({$lineIds[1]}, {$lyr}, 'a note')");
$db->query("INSERT INTO tblVocalParts (LyricsId, PartKind) VALUES ({$lyr}, 'lead')");
$vp = (int)$db->insert_id;
$db->query("INSERT INTO tblLyricLineVocalParts (LineId, VocalPartId, LyricsId) VALUES ({$lineIds[2]}, {$vp}, {$lyr})");
$r = $merge('AAA-7', 'BBB-7');
chk('a kept song with no words takes the words, unasked', $r['ok'] && !$there('BBB-7') && $words('AAA-7') === $h('j'), json_encode($r));
chk('with the same line ids', $ids('AAA-7') === $lineIds, json_encode([$lineIds, $ids('AAA-7')]));
chk('and translations, notes and voice marks', $one("SELECT COUNT(*) FROM tblLyricLineTranslations WHERE LineId = {$lineIds[0]}") === 1
    && $one("SELECT COUNT(*) FROM tblLyricLineAnnotations WHERE StartLineId = {$lineIds[1]}") === 1
    && $one("SELECT COUNT(*) FROM tblLyricLineVocalParts WHERE LineId = {$lineIds[2]}") === 1);
$sections = array_column(lyricLinesEditableComponents($db, 'AAA-7'), 'type');
chk('only the sections that hold words are there', $sections === ['verse', 'chorus'], json_encode($sections));
chk('the running order came with the words', json_decode((string)$db->query("SELECT ArrangementJson FROM tblSongs WHERE SongId = 'AAA-7'")->fetch_row()[0]) === [1, 0, 1]);
$named = [];
foreach ($db->query("SELECT Name, ComponentOrderJson, IsDefault FROM tblSongArrangements WHERE SongId = 'AAA-7' ORDER BY Name")->fetch_all(MYSQLI_NUM) as [$n, $j, $d]) { $named[$n] = [json_decode($j), (int)$d]; }
chk('named running orders: the arriving one wins, an orphaned one is emptied', $named === ['Old' => [[], 0], 'Sunday' => [[1, 1], 1]], json_encode($named));
chk('the search copy of the words moved', (string)$db->query("SELECT LyricsText FROM tblSongs WHERE SongId = 'AAA-7'")->fetch_row()[0] === 'jone1');

/* The other direction: the kept song has one line, the merged one six. */
$song('AAA-8', [$h('k')[0]]);
$song('BBB-8', $h('k'));
$r = $merge('AAA-8', 'BBB-8');
chk('far fewer words kept: refused with words_lost and the lines', !$r['ok'] && $r['status'] === 409 && ($r['reason'] ?? '') === 'words_lost'
    && ($r['lost'] ?? []) === array_slice($h('k'), 1) && $there('BBB-8') && $words('BBB-8') === $h('k'), json_encode($r));
$r = $merge('AAA-8', 'BBB-8', true);
chk('and merged once confirmed, leaving the kept words', $r['ok'] && !$there('BBB-8') && $words('AAA-8') === [$h('k')[0]], json_encode($r));

/* Too short to compare still asks. */
$song('AAA-9', ['Alleluia']);
$song('BBB-9', ['Alleluia', 'Praise the Lord']);
$r = $merge('AAA-9', 'BBB-9');
chk('a short song asks too', !$r['ok'] && ($r['reason'] ?? '') === 'words_lost' && ($r['lost'] ?? []) === ['Praise the Lord'] && $there('BBB-9'), json_encode($r));

/* Line breaks, capitals and punctuation lose nothing; a translation only one side has is words. */
$song('AAA-10', ['Morning has broken, like the first morning', 'Blackbird has spoken']);
$song('BBB-10', ['morning has broken', 'Like the first morning!', 'BLACKBIRD has spoken.']);
$r = $merge('AAA-10', 'BBB-10');
chk('the same words laid out differently merge unasked', $r['ok'], json_encode($r));
$song('AAA-11', ['Amazing grace']);
$song('BBB-11', ['Amazing grace']);
$lyr = $one("SELECT Id FROM tblLyrics WHERE SongId = 'BBB-11'");
$db->query("INSERT INTO tblLyricLineTranslations (LineId, LyricsId, TargetLanguage, Text) VALUES ({$ids('BBB-11')[0]}, {$lyr}, 'cy', 'Gras')");
$r = $merge('AAA-11', 'BBB-11');
chk('a translation that would be deleted asks', !$r['ok'] && ($r['lost'] ?? []) === ['Translation: Gras'] && $there('BBB-11'), json_encode($r));

/* Another source of words both songs have. */
$song('AAA-12', ['One shared line']);
$song('BBB-12', ['One shared line']);
foreach (['AAA-12', 'BBB-12'] as $sid) { $db->query("INSERT INTO tblLyrics (SongId, Source) VALUES ('{$sid}', 'other')"); }
$lyr = $one("SELECT Id FROM tblLyrics WHERE SongId = 'BBB-12' AND Source = 'other'");
$db->query("INSERT INTO tblLyricLines (LyricsId, SortOrder, LineText) VALUES ({$lyr}, 0, 'Only in the other copy')");
$r = $merge('AAA-12', 'BBB-12');
chk('an empty row of another source makes way', $r['ok'] && $one("SELECT COUNT(*) FROM tblLyricLines l JOIN tblLyrics y ON y.Id = l.LyricsId WHERE y.SongId = 'AAA-12' AND l.LineText = 'Only in the other copy'") === 1, json_encode($r));

/* Moved pairs are stored lower id first, and a reversed one is still read. */
$song('AAA-13', ['Quiet river']);
$song('MMM-13', ['Quiet river']);
$song('ZZZ-13', ['Quiet river']);
$song('CCC-13', ['Quiet river']);
$db->query("INSERT INTO tblSongLinkSuggestionsDismissed (SongIdA, SongIdB, Reason) VALUES ('AAA-13', 'MMM-13', 'x')");
$r = $merge('ZZZ-13', 'AAA-13');
$pairs = $db->query("SELECT CONCAT(SongIdA, '|', SongIdB) FROM tblSongLinkSuggestionsDismissed WHERE 'ZZZ-13' IN (SongIdA, SongIdB)")->fetch_all(MYSQLI_NUM);
chk('a dismissal moved by a merge is re-ordered', $r['ok'] && $pairs === [['MMM-13|ZZZ-13']], json_encode([$r, $pairs]));
require_once $web . '/includes/tools/auto-link-hard-id-counterparts.php';
$db->query("UPDATE tblSongs SET Iswc = 'T-111.222.333-4' WHERE SongId IN ('MMM-13', 'ZZZ-13')");
$db->query("UPDATE tblSongLinkSuggestionsDismissed SET SongIdA = 'ZZZ-13', SongIdB = 'MMM-13' WHERE SongIdA = 'MMM-13'");
$res = autoLinkHardIdCounterparts($db, null);
chk('auto-link honours a dismissal stored the wrong way round', $one("SELECT COUNT(*) FROM tblSongLinks WHERE SongId IN ('MMM-13', 'ZZZ-13')") === 0 && ($res['skippedDismissed'] ?? 0) === 1, json_encode($res));
/* The words cannot be read: nothing changes, even with the confirmation. */
$song('AAA-6', $h('g'));
$song('BBB-6', $h('i'));
$r = $merge('AAA-6', 'BBB-6');
chk('different words are listed and refused', !$r['ok'] && $r['status'] === 409 && ($r['reason'] ?? '') === 'words_lost' && ($r['lost'] ?? []) === $h('i') && $there('BBB-6'), json_encode($r));
$db->query('RENAME TABLE tblLyricLines TO tblLyricLinesAway');
$r = $merge('AAA-6', 'BBB-6', true);
$db->query('RENAME TABLE tblLyricLinesAway TO tblLyricLines');
chk('if the words cannot be read the merge is refused', !$r['ok'] && $r['status'] === 500 && $there('BBB-6'), json_encode($r));

/* #2507 — private notes and highlights follow the kept song, whether or not words move. */
$mark = static function (string $song, ?int $start, ?int $end, ?string $body) use ($db): int {
    $st = $db->prepare('INSERT INTO tblUserSongMarkup (UserId, SongId, StartLineId, EndLineId, Body) VALUES (1, ?, ?, ?, ?)');
    $st->bind_param('siis', $song, $start, $end, $body);
    $st->execute();
    $st->close();
    return (int)$db->insert_id;
};
$marks = static function (array $want) use ($db): array {
    $in = implode(',', array_keys($want));
    $got = [];
    foreach ($db->query("SELECT Id, SongId, StartLineId, EndLineId, Body FROM tblUserSongMarkup WHERE Id IN ({$in}) ORDER BY Id")->fetch_all(MYSQLI_NUM) as [$id, $s, $a, $b, $t]) {
        $got[(int)$id] = [$s, $a === null ? null : (int)$a, $b === null ? null : (int)$b, $t];
    }
    return $got;
};

/* The kept song already has words: the other song's lines go, so links to them are emptied. */
$song('AAA-14', $h('m'));
$song('BBB-14', $h('n'));
$goLines = $ids('BBB-14');
$keptLine = $ids('AAA-14')[0];
$want = [
    $mark('AAA-14', $keptLine, null, 'kept line') => ['AAA-14', $keptLine, null, 'kept line'],
    $mark('BBB-14', $goLines[0], $goLines[1], 'line') => ['AAA-14', null, null, 'line'],
    $mark('BBB-14', null, null, 'whole') => ['AAA-14', null, null, 'whole'],
];
$r = $merge('AAA-14', 'BBB-14', true);
chk('words kept: line note and whole-song note survive on the kept song', $r['ok'] && !$there('BBB-14') && $marks($want) === $want, json_encode([$r, $marks($want)]));

/* The kept song has no words: the lines move, so links to them stay. */
$song('AAA-15', []);
$song('BBB-15', $h('o'));
$goLines = $ids('BBB-15');
$want = [
    $mark('BBB-15', $goLines[0], $goLines[1], 'line') => ['AAA-15', $goLines[0], $goLines[1], 'line'],
    $mark('BBB-15', null, null, 'whole') => ['AAA-15', null, null, 'whole'],
];
$r = $merge('AAA-15', 'BBB-15');
chk('words moved: whole-song note survives and the line note keeps its lines', $r['ok'] && !$there('BBB-15') && $marks($want) === $want, json_encode([$r, $marks($want)]));

$db->query('DROP DATABASE `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
