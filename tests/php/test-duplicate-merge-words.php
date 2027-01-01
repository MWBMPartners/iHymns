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
/* The last log line is written after the database is dropped, so it is kept in a file (#2497):
   not in the repository's own folder. Child runs reach this too. */
define('IHYMNS_DATA_SHARE_DIR', sys_get_temp_dir() . '/ihymns-dup-merge-words-' . getmypid());
mkdir(IHYMNS_DATA_SHARE_DIR, 0700);
register_shutdown_function(static function (): void {
    @rmdir(IHYMNS_DATA_SHARE_DIR);
});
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
/* "There" means visible: a merged song stays, on the deleted list. */
$there = static fn(string $id): bool => (int)$db->query("SELECT COUNT(*) FROM tblSongs WHERE SongId = '{$id}' AND IsDeleted = 0")->fetch_row()[0] === 1;
$refused = static fn(array $r): bool => !$r['ok'] && $r['status'] === 409 && ($r['reason'] ?? '') === 'words_differ';

$song('AAA-1', $h('a'));
$song('BBB-1', $h('b'));
require_once __DIR__ . '/lib/duplicate_merge_answers.php';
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
chk('confirmDifferent merges, and lists what stays on the hidden copy', ($body['success'] ?? false) === true && count($body['leftOnRemoved'] ?? []) === 6
    && !$there('BBB-1') && $there('AAA-1'), $status . ' ' . json_encode($body));
chk('the hidden copy still has its words', (int)$db->query("SELECT COUNT(*) FROM tblLyricLines l JOIN tblLyrics y ON y.Id = l.LyricsId WHERE y.SongId = 'BBB-1'")->fetch_row()[0] === 6);

$song('BBB-2', $h('b'));
$r = duplicateSongMergeExecute($db, 'AAA-1', 'BBB-2', false, null, true, true);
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
chk('and the merged song\'s now empty section is not carried over', (int)$db->query("SELECT COUNT(*) FROM tblSongComponents WHERE SongId = 'AAA-4'")->fetch_row()[0] === 1);
$song('AAA-5', $h('f'));
$song('BBB-5', []);
$r = duplicateSongMergeExecute($db, 'AAA-5', 'BBB-5', false, null);
chk('a song without words merges as before', $r['ok'] && !$there('BBB-5'), json_encode($r));

$api = (string)file_get_contents($web . '/api.php');
$case = substr($api, (int)strpos($api, "case 'admin_song_merge':"), 5000);
chk('admin_song_merge passes the confirmation on', str_contains($case, "\$body['confirmDifferent']")
    && preg_match('/duplicateSongMergeExecute\(\$db, \$survivor, \$duplicate, \$force, \$userId, \$confirmDifferent, \$confirmWordsLost, \$arrivingYes, \$confirmChordsLost,\s*\$keysOf\(\'detailsShown\'\), \$keysOf\(\'detailsCopy\'\)\)/', $case) === 1
    && str_contains($case, "\$body['confirmWordsLost']")
    && str_contains($case, "'reason' => 1, 'lost' => 1")
    && str_contains($case, "'leftOnRemoved' => 1"));

/* Words move, or stay on the hidden copy and are listed. */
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
$r = duplicateSongMergeExecute($db, 'AAA-7', 'BBB-7', false, null);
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
$r = duplicateSongMergeExecute($db, 'AAA-8', 'BBB-8', false, null, true);
chk('far fewer words kept: merged, the other lines listed and still on the hidden copy', $r['ok'] && ($r['leftOnRemoved'] ?? []) === array_slice($h('k'), 1)
    && !$there('BBB-8') && $words('BBB-8') === $h('k') && $words('AAA-8') === [$h('k')[0]], json_encode($r));

/* Too short to compare: still listed. */
$song('AAA-9', ['Alleluia']);
$song('BBB-9', ['Alleluia', 'Praise the Lord']);
$r = duplicateSongMergeExecute($db, 'AAA-9', 'BBB-9', false, null, true);
chk('a short song lists it too', $r['ok'] && ($r['leftOnRemoved'] ?? []) === ['Praise the Lord'] && $words('BBB-9') === ['Alleluia', 'Praise the Lord'], json_encode($r));

/* Line breaks, capitals and punctuation lose nothing; a translation only one side has is words. */
$song('AAA-10', ['Morning has broken, like the first morning', 'Blackbird has spoken']);
$song('BBB-10', ['morning has broken', 'Like the first morning!', 'BLACKBIRD has spoken.']);
$r = duplicateSongMergeExecute($db, 'AAA-10', 'BBB-10', false, null, true);
chk('the same words laid out differently merge unasked', $r['ok'], json_encode($r));
$song('AAA-11', ['Amazing grace']);
$song('BBB-11', ['Amazing grace', 'How sweet the sound']);
$lyr = $one("SELECT Id FROM tblLyrics WHERE SongId = 'BBB-11'");
$db->query("INSERT INTO tblLyricLineTranslations (LineId, LyricsId, TargetLanguage, Text) VALUES ({$ids('BBB-11')[0]}, {$lyr}, 'cy', 'Gras')");
$r = mergeAnswering($db, false, 'AAA-11', 'BBB-11', false, null, true);
chk('a translation that does not move is listed and kept', $r['ok'] && in_array('Translation: Gras', $r['leftOnRemoved'] ?? [], true)
    && $one("SELECT COUNT(*) FROM tblLyricLineTranslations WHERE LyricsId = {$lyr}") === 1, json_encode($r));

/* Another source of words both songs have. */
$song('AAA-12', ['One shared line']);
$song('BBB-12', ['One shared line']);
foreach (['AAA-12', 'BBB-12'] as $sid) { $db->query("INSERT INTO tblLyrics (SongId, Source) VALUES ('{$sid}', 'other')"); }
$lyr = $one("SELECT Id FROM tblLyrics WHERE SongId = 'BBB-12' AND Source = 'other'");
$db->query("INSERT INTO tblLyricLines (LyricsId, SortOrder, LineText) VALUES ({$lyr}, 0, 'Only in the other copy')");
$r = duplicateSongMergeExecute($db, 'AAA-12', 'BBB-12', false, null);
chk('an empty row of another source makes way', $r['ok'] && $one("SELECT COUNT(*) FROM tblLyricLines l JOIN tblLyrics y ON y.Id = l.LyricsId WHERE y.SongId = 'AAA-12' AND l.LineText = 'Only in the other copy'") === 1, json_encode($r));

/* Moved pairs are stored lower id first, and a reversed one is still read. */
$song('AAA-13', ['Quiet river']);
$song('MMM-13', ['Quiet river']);
$song('ZZZ-13', ['Quiet river']);
$song('CCC-13', ['Quiet river']);
$db->query("INSERT INTO tblSongLinkSuggestionsDismissed (SongIdA, SongIdB, Reason) VALUES ('AAA-13', 'MMM-13', 'x')");
$r = duplicateSongMergeExecute($db, 'ZZZ-13', 'AAA-13', false, null);
$pairs = $db->query("SELECT CONCAT(SongIdA, '|', SongIdB) FROM tblSongLinkSuggestionsDismissed WHERE 'ZZZ-13' IN (SongIdA, SongIdB)")->fetch_all(MYSQLI_NUM);
chk('a dismissal moved by a merge is re-ordered', $r['ok'] && $pairs === [['MMM-13|ZZZ-13']], json_encode([$r, $pairs]));
require_once $web . '/includes/tools/auto-link-hard-id-counterparts.php';
$db->query("UPDATE tblSongs SET Iswc = 'T-111.222.333-4' WHERE SongId IN ('MMM-13', 'ZZZ-13')");
$db->query("UPDATE tblSongLinkSuggestionsDismissed SET SongIdA = 'ZZZ-13', SongIdB = 'MMM-13' WHERE SongIdA = 'MMM-13'");
$list = autoLinkListHardIdGroups($db);
chk('auto-link honours a dismissal stored the wrong way round', $list['groups'] === [] && $list['counts']['skippedDismissed'] === 1, json_encode($list));
require_once $web . '/includes/song_match_index.php';
$db->query("UPDATE tblSongs SET Iswc = '' WHERE SongId IN ('MMM-13', 'ZZZ-13')");
songMatchStorePairs($db, [['MMM-13', 'ZZZ-13'], ['CCC-13', 'MMM-13']], 'chk', 0.0);
chk('and so does the rebuild', $one("SELECT COUNT(*) FROM tblSongLinkSuggestions WHERE SongIdA = 'MMM-13' AND SongIdB = 'ZZZ-13'") === 0
    && $one("SELECT COUNT(*) FROM tblSongLinkSuggestions WHERE SongIdA = 'CCC-13'") === 1);

/* The words cannot be read: nothing changes, even with the confirmation. */
$song('AAA-6', $h('g'));
$song('BBB-6', $h('i'));
$db->query('RENAME TABLE tblLyrics TO tblLyricsAway');
$r = duplicateSongMergeExecute($db, 'AAA-6', 'BBB-6', false, null, true);
$db->query('RENAME TABLE tblLyricsAway TO tblLyrics');
chk('if the words cannot be compared the merge is refused', !$r['ok'] && $r['status'] === 500 && ($r['reason'] ?? '') === 'words_unchecked' && $there('BBB-6'), json_encode($r));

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
$r = duplicateSongMergeExecute($db, 'AAA-14', 'BBB-14', false, null, true, true);
chk('words kept: line note and whole-song note survive on the kept song', $r['ok'] && !$there('BBB-14') && $marks($want) === $want, json_encode([$r, $marks($want)]));

/* The kept song has no words: the lines move, so links to them stay. */
$song('AAA-15', []);
$song('BBB-15', $h('o'));
$goLines = $ids('BBB-15');
$want = [
    $mark('BBB-15', $goLines[0], $goLines[1], 'line') => ['AAA-15', $goLines[0], $goLines[1], 'line'],
    $mark('BBB-15', null, null, 'whole') => ['AAA-15', null, null, 'whole'],
];
$r = duplicateSongMergeExecute($db, 'AAA-15', 'BBB-15', false, null);
chk('words moved: whole-song note survives and the line note keeps its lines', $r['ok'] && !$there('BBB-15') && $marks($want) === $want, json_encode([$r, $marks($want)]));

/* #2508 — a translation link between the two songs goes with the merge; it must not end up naming one song twice. */
$song('AAA-16', $h('p'));
$song('BBB-16', $h('p'));
$song('CCC-16', $h('q'));
$db->query("INSERT INTO tblSongTranslations (SourceSongId, TranslatedSongId, TargetLanguage) VALUES ('AAA-16', 'BBB-16', 'cy'), ('BBB-16', 'CCC-16', 'fr')");
$r = duplicateSongMergeExecute($db, 'AAA-16', 'BBB-16', false, null);
$links = $db->query("SELECT CONCAT(SourceSongId, '>', TranslatedSongId) FROM tblSongTranslations WHERE SourceSongId LIKE '%-16' ORDER BY 1")->fetch_all(MYSQLI_NUM);
chk('the link between the two stays on the hidden copy; no song is a translation of itself', $r['ok'] && $links === [['AAA-16>BBB-16'], ['AAA-16>CCC-16']], json_encode([$r, $links]));

/* #2508 — a confirmation was about the words that were there; words that arrive need their own. */
$confirm = static fn(string $id) => $db->query("UPDATE tblSongs SET LyricsPublicDomain = 1, LyricsPdConfirmedAt = UTC_TIMESTAMP(), LyricsPdConfirmedBy = 1 WHERE SongId = '{$id}'");
$confirmed = static fn(string $id): bool => $one("SELECT COUNT(*) FROM tblSongs WHERE SongId = '{$id}' AND LyricsPdConfirmedAt IS NOT NULL") === 1;
$song('AAA-17', []);
$song('BBB-17', $h('r'));
$confirm('AAA-17');
$r = duplicateSongMergeExecute($db, 'AAA-17', 'BBB-17', false, null);
chk('arriving unconfirmed words are not shown under the old confirmation', $r['ok'] && !$confirmed('AAA-17'), json_encode($r));
$logged = static fn(string $id): int => $one("SELECT COUNT(*) FROM tblActivityLog WHERE Action = 'song.merge_pd_removed' AND EntityId = '{$id}' AND Result = 'success'");
chk('the person is told the confirmation was removed (#2508)', ($r['wordsConfirmationRemoved'] ?? null) === true, json_encode($r));
chk('and it is written to the activity log (D-203)', $logged('AAA-17') === 1);
$song('AAA-18', []);
$song('BBB-18', $h('s'));
$confirm('AAA-18');
$confirm('BBB-18');
$r = duplicateSongMergeExecute($db, 'AAA-18', 'BBB-18', false, null);
chk('words confirmed on both songs stay confirmed', $r['ok'] && $confirmed('AAA-18'), json_encode($r));
chk('nothing removed: nothing said or logged', !isset($r['wordsConfirmationRemoved']) && $logged('AAA-18') === 0, json_encode($r));

/* #2508 — a rejected copy is not shown to anybody, so words held only there are not kept. */
$song('AAA-19', ['Silver morning']);
$song('BBB-19', ['Silver morning', 'Golden evening']);
$db->query("INSERT INTO tblLyrics (SongId, Source, Status) VALUES ('AAA-19', 'other', 'rejected')");
$lyr = (int)$db->insert_id;
$db->query("INSERT INTO tblLyricLines (LyricsId, SortOrder, LineText) VALUES ({$lyr}, 0, 'Golden evening')");
$r = duplicateSongMergeExecute($db, 'AAA-19', 'BBB-19', false, null, true);
chk('a rejected copy does not count as keeping the words', $r['ok'] && ($r['leftOnRemoved'] ?? []) === ['Golden evening'], json_encode($r));

$song('AAA-20', []);
$song('BBB-20', $h('t'));
$confirm('AAA-20');
[$status, $body] = $post(['action' => 'merge', 'survivor_id' => 'AAA-20', 'duplicate_id' => 'BBB-20', 'force' => '1']);
chk('the page passes the removed confirmation on', ($body['wordsConfirmationRemoved'] ?? null) === true && $logged('AAA-20') === 1, $status . ' ' . json_encode($body));
$page = (string)file_get_contents($web . '/manage/duplicate-songs.php');
chk('and shows it, and admin_song_merge passes it on too', str_contains($page, 'j.wordsConfirmationRemoved') && str_contains($page, 'sayUnconfirmed(')
    && str_contains(substr($api, (int)strpos($api, "case 'admin_song_merge':"), 6000), "['wordsConfirmationRemoved' => 1, "));

$db->query('DROP DATABASE `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
