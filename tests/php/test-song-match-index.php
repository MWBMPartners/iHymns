<?php

declare(strict_types=1);

/**
 * iHymns — match keys and the suggestion rebuild (#2441 step 6)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: songs that are the same hymn are found even when their titles start
 * differently; a rebuild that fails leaves the old list alone.
 *
 * DETAILED: pure checks on the keys and a search of the tree for other writers,
 * then, against a real database built from schema.sql, a rebuild, a forced
 * failure (a trigger that refuses one insert), and one-song refreshes.
 *
 * Without IHYMNS_TEST_DSN the database half prints SKIP loudly: NOT RUN.
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-song-match-index.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}
if (!is_file($web . '/includes/song_match_index.php')) { chk('includes/song_match_index.php exists', false); exit(1); }
$_SERVER['HTTP_HOST'] = 'example.test'; $_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/song_match_index.php';

echo "keys\n";
$has = static fn(array $a, array $b, string $type): bool => array_intersect(
    array_map(static fn($k) => $k[0] . $k[1], array_filter(songMatchKeysFor($a), static fn($k) => $k[0] === $type)),
    array_map(static fn($k) => $k[0] . $k[1], songMatchKeysFor($b))
) !== [];
chk('a title that is another song\'s first line shares an opening key', $has(['title' => 'When peace like a river'],
    ['title' => 'It is well', 'firstLine' => 'When peace like a river attendeth my way'], 'opening'));
chk('a short title gives no opening key', !in_array('opening', array_column(songMatchKeysFor(['title' => 'It is well']), 0), true));
chk('an alternative title is a title key', $has(['title' => 'A'], ['title' => 'B', 'altTitles' => ['The A']], 'title'));
chk('identifiers ignore case', $has(['title' => 'x', 'iswc' => 't-1'], ['title' => 'y', 'iswc' => 'T-1'], 'iswc'));
$lines = [];
for ($i = 0; $i < 30; $i++) { $lines[] = "line{$i} alpha{$i} beta{$i} gamma{$i}"; }
chk('at most 24 phrase keys', count(array_filter(songMatchKeysFor(['title' => 'x', 'lines' => $lines]), static fn($k) => $k[0] === 'phrase')) === 24);

echo "\none writer\n";
$writers = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->getExtension() !== 'php') { continue; }
    $src = (string)file_get_contents($f->getPathname());
    if (preg_match('/(INSERT\s+(IGNORE\s+)?INTO|UPDATE|TRUNCATE\s+TABLE|DELETE\s+\w*\s*FROM)\s+(tblSongMatchKeys|tblSongMatchState)\b|INSERT\s+(IGNORE\s+)?INTO\s+tblSongLinkSuggestions\b|TRUNCATE\s+TABLE\s+tblSongLinkSuggestions\b/i', $src)) {
        $writers[] = str_replace($web . '/', '', $f->getPathname());
    }
}
chk('only song_match_index.php writes match keys and suggestions', $writers === ['includes/song_match_index.php'], implode(', ', $writers));
foreach (['includes/duplicate_song_admin.php', 'manage/editor/api2.php'] as $reader) {
    $src = (string)file_get_contents($web . '/' . $reader);
    $reads = preg_match_all('/FROM tblSongLinkSuggestions s\b/', $src) - preg_match_all('/DELETE FROM tblSongLinkSuggestions s\b/', $src);
    chk("{$reader} does not show the weak pairs yet (step 8)", $reads > 0 && substr_count($src, 's.Score >= 0.800') === $reads);
}
foreach (['includes/song_editor_core.php', 'manage/editor/save_song_core.php', 'includes/song_importers.php', 'includes/lyrics_ingest.php'] as $hook) {
    chk("{$hook} queues a refresh", str_contains((string)file_get_contents($web . '/' . $hook), 'songMatchQueueRefresh($'));
}

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    echo "\n{$pass} passed, {$fail} failed\n";
    exit($fail ? 1 : 0);
}
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2441_match');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
$db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
$db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->select_db(DB_NAME);
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/lyric_lines_sync.php';

foreach (['AAA', 'BBB'] as $book) {
    $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('{$book}', '{$book}', 1, 0)");
}
$verse = static fn(string $first): array => [$first, 'when sorrows like sea billows roll over the darkest night',
    'whatever my lot thou hast taught me to say this', 'it is well it is well with my soul today', 'and lord haste the day when the faith shall be sight'];
$song = static function (string $id, string $title, array $lines, string $writer = '') use ($db): void {
    $book = substr($id, 0, 3);
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', " . (int)substr($id, 4) . ", '{$title}', '{$book}', 'en')");
    if ($writer !== '') { $db->query("INSERT INTO tblSongWriters (SongId, Name) VALUES ('{$id}', '{$writer}')"); }
    if ($lines !== []) { lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => $lines]]); }
};
$song('AAA-1', 'It is well', $verse('when peace like a river attendeth my way'), 'Horatio Spafford');
$song('BBB-1', 'When peace like a river', $verse('when peace like a river attendeth my way'), 'Spafford, Horatio');
$song('AAA-2', 'Morning light', ['the sun comes up over the eastern hill today'], 'Ann One');
$song('BBB-2', 'Morning light', [], 'Ann One');
$song('AAA-3', 'Same book twin', ['a line that only this pair of songs will share']);
$song('AAA-4', 'Same book twin', ['a line that only this pair of songs will share']);
$song('AAA-5', 'Dismissed pair here', ['one more line for the pair a curator refused']);
$song('BBB-5', 'Dismissed pair here', ['one more line for the pair a curator refused']);
$db->query("INSERT INTO tblSongLinkSuggestionsDismissed (SongIdA, SongIdB) VALUES ('AAA-5', 'BBB-5')");
$db->query("INSERT INTO tblSongLinkSuggestions (SongIdA, SongIdB, Score) VALUES ('AAA-3', 'BBB-2', 0.9)");

$all = static fn(): array => $db->query('SELECT CONCAT(SongIdA, \'|\', SongIdB) AS p, Score, Confidence, WordsMatch, ReasonsJson, RunId FROM tblSongLinkSuggestions ORDER BY SongIdA, SongIdB')->fetch_all(MYSQLI_ASSOC);
$pairs = static fn(): array => array_column($all(), 'p');

echo "\nfull rebuild\n";
chk('the site is ready', songMatchReady($db));
$report = songMatchRebuild($db);
chk('the run finishes and reports', $report['ran'] && $report['songs'] === 8 && $report['refreshed'] === 8 && $report['removed'] === 1, json_encode($report));
chk('different first letters are matched; dismissed and stale pairs are not listed', $pairs() === ['AAA-1|BBB-1', 'AAA-2|BBB-2', 'AAA-3|AAA-4'], implode(',', $pairs()));
chk('two songs with one title in one songbook are compared, words and all', ($all()[2]['p'] ?? '') === 'AAA-3|AAA-4' && $all()[2]['WordsMatch'] !== '', json_encode($all()[2] ?? null));
$shared = songMatchLoad($db, ['AAA-1'])['AAA-1'];
chk('arrangers, adaptors and translators are loaded', array_key_exists('arrangers', $shared) && array_key_exists('adaptors', $shared) && array_key_exists('translators', $shared));
foreach (['tblSongArrangers' => 'arrangers', 'tblSongAdaptors' => 'adaptors', 'tblSongTranslators' => 'translators'] as $table => $key) {
    $db->query("INSERT INTO {$table} (SongId, Name) VALUES ('AAA-1', 'Ann {$key}')");
    chk("{$key} are read from {$table}", songMatchLoad($db, ['AAA-1'])['AAA-1'][$key] === ["Ann {$key}"]);
    $db->query("DELETE FROM {$table}");
}
$row = $all()[0];
chk('the pair carries words, reasons and a run id', $row['WordsMatch'] === 'same' && str_contains((string)$row['ReasonsJson'], 'Same words') && strlen((string)$row['RunId']) === 32);
chk('a second run rebuilds no keys', songMatchRebuild($db)['refreshed'] === 0);

echo "\na failed rebuild\n";
$before = $all();
$db->query("CREATE TRIGGER t_fail BEFORE UPDATE ON tblSongLinkSuggestions FOR EACH ROW
    BEGIN IF NEW.SongIdA = 'AAA-2' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced'; END IF; END");
$threw = false;
try { songMatchRebuild($db); } catch (\Throwable $e) { $threw = true; }
chk('a forced failure is reported', $threw);
chk('and leaves the earlier suggestions in place', array_column($all(), 'p') === array_column($before, 'p'));
$db->query('DROP TRIGGER t_fail');
$other = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
$lock = "CONCAT('songmatch:', MD5(DATABASE()))";
chk('the lock is free after a failed run', (int)$other->query("SELECT IS_FREE_LOCK({$lock})")->fetch_row()[0] === 1);
$other->query("SELECT GET_LOCK({$lock}, 0)");
chk('while another run holds it, a rebuild does nothing', songMatchRebuild($db)['ran'] === false);
$other->close();
usleep(200000);
chk('and runs again afterwards', songMatchRebuild($db)['ran']);

echo "\ncommon keys\n";
/* 61 songs sharing a title are compared; past 200 they are not, and are counted. */
for ($i = 100; $i <= 160; $i++) { $song(($i % 2 ? 'AAA-' : 'BBB-') . $i, 'Alleluia', []); }
$report = songMatchRebuild($db);
$sixtyOne = 3 + 61 * 60 / 2;
chk('a title shared by 61 songs is compared', $report['titlesTooCommon'] === 0 && count($pairs()) === $sixtyOne, json_encode($report) . ' ' . count($pairs()));
for ($i = 161; $i <= 300; $i++) { $song(($i % 2 ? 'AAA-' : 'BBB-') . $i, 'Alleluia', []); }
$report = songMatchRebuild($db);
chk('a title shared by 201 songs is not compared, and is counted', $report['titlesTooCommon'] === 1 && $report['skippedKeys'] === 1 && count($pairs()) === 3, json_encode($report) . ' ' . count($pairs()));
$db->query("DELETE FROM tblSongs WHERE Title = 'Alleluia'");
songMatchRebuild($db);

echo "\none song\n";
$db->query("UPDATE tblSongs SET Title = 'Something else entirely' WHERE SongId = 'BBB-2'");
$db->query("UPDATE tblSongWriters SET Name = 'Nobody' WHERE SongId = 'BBB-2'");
songMatchRefreshSong($db, 'BBB-2');
chk('a saved song loses a pair that no longer holds, and others stay', $pairs() === ['AAA-1|BBB-1', 'AAA-3|AAA-4'], implode(',', $pairs()));
$db->query("UPDATE tblSongs SET Title = 'Morning light' WHERE SongId = 'BBB-2'");
$db->query("UPDATE tblSongWriters SET Name = 'Ann One' WHERE SongId = 'BBB-2'");
songMatchQueueRefresh('BBB-2');
songMatchFlushQueue($db);
chk('a queued song gets its pair back', $pairs() === ['AAA-1|BBB-1', 'AAA-2|BBB-2', 'AAA-3|AAA-4'], implode(',', $pairs()));
$db->query("UPDATE tblSongs SET Title = 'Another title now' WHERE SongId = 'AAA-4'");
lyricLinesWriteComponents($db, 'AAA-4', [['type' => 'verse', 'number' => 1, 'lines' => ['nothing alike at all here']]]);
songMatchRefreshSong($db, 'AAA-4');
chk('a refresh after a save updates a pair in one songbook', $pairs() === ['AAA-1|BBB-1', 'AAA-2|BBB-2'], implode(',', $pairs()));

echo "\nafter the reply\n";
$child = 'session_save_path(sys_get_temp_dir()); session_start(); require ' . var_export($web . '/includes/song_match_index.php', true) . ';'
    . ' songMatchQueueRefresh("X-1"); register_shutdown_function(static function () { echo session_status() === PHP_SESSION_NONE ? "closed" : "open"; });';
chk('the sign-in session is let go before the background work', trim((string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($child) . ' 2>/dev/null')) === 'closed');
chk('ten seconds when nobody is waiting, two when the reply cannot be sent early',
    songMatchFlushSeconds(true, 'fpm-fcgi') === 10.0 && songMatchFlushSeconds(false, 'cli') === 10.0 && songMatchFlushSeconds(false, 'cgi-fcgi') === 2.0);

echo "\nan unfinished save\n";
$db->query("UPDATE tblSongs SET Title = 'Changed again' WHERE SongId = 'BBB-2'");
$db->begin_transaction();
$db->query("UPDATE tblSongs SET Title = 'Half written' WHERE SongId = 'AAA-2'");
songMatchRefreshSong($db, 'BBB-2');
$db->rollback();
chk('a refresh never commits a transaction somebody else left open',
    $db->query("SELECT Title FROM tblSongs WHERE SongId = 'AAA-2'")->fetch_row()[0] === 'Morning light');

echo "\nthe Find Duplicates page\n";
require_once $web . '/includes/duplicate_song_admin.php';
$db->query('DELETE FROM tblSongLinkSuggestions');
for ($i = 100; $i <= 104; $i++) { $song(($i % 2 ? 'AAA-' : 'BBB-') . $i, 'Alleluia', []); }
$put = static function (string $a, string $b, float $score, string $words, string $signal = 'fuzzy') use ($db): void {
    $db->query("INSERT INTO tblSongLinkSuggestions (SongIdA, SongIdB, Score, Confidence, `Signal`, WordsMatch) VALUES ('{$a}', '{$b}', {$score}, 'medium', '{$signal}', '{$words}')");
};
$put('AAA-1', 'BBB-1', 0.800, 'altered');               /* only the altered words: left off */
$put('AAA-101', 'BBB-102', 0.900, 'altered');           /* something else lifts it: listed */
$put('AAA-103', 'BBB-104', 1.000, 'altered', 'shared-ccli');
$put('AAA-2', 'BBB-2', 0.950, 'same');
$put('AAA-3', 'BBB-100', 0.800, 'unknown');
$put('AAA-4', 'BBB-102', 0.600, 'different');           /* weak: waits for step 8 */
$ids = static fn(array $r): array => array_map(static fn(array $e): string => $e[0] . '|' . $e[1], $r['pairs']);
$got = duplicateSongSuggestedPairs($db, true);
chk('best first, ties in song order; altered-only and weak pairs are left off', $ids($got) === ['AAA-103|BBB-104', 'AAA-2|BBB-2', 'AAA-101|BBB-102', 'AAA-3|BBB-100'] && $got['more'] === false, implode(',', $ids($got)));
$cut = duplicateSongSuggestedPairs($db, true, 2);
chk('when more exist than are read, it says so', $ids($cut) === ['AAA-103|BBB-104', 'AAA-2|BBB-2'] && $cut['more'] === true, json_encode($cut));
chk('exactly as many as the limit is not "more"', duplicateSongSuggestedPairs($db, true, 4)['more'] === false);
$stored = duplicateSongStoredScores($db, ['AAA-4', 'BBB-102', 'AAA-2', 'BBB-2']);
chk('the stored scores of a group are read, weak ones included', abs($stored['AAA-4|BBB-102']['score'] - 0.6) < 0.0005 && abs($stored['AAA-2|BBB-2']['score'] - 0.95) < 0.0005);
$feat = ['normTitle' => 'x', 'normFirstLine' => 'y', 'authors' => ''];
$shown = duplicateSongPairScore($feat, $feat, ['score' => 0.6, 'confidence' => 'low']);
chk('the badge shows the stored score, not the old formula', $shown['score'] === 0.6 && $shown['confidence'] === 'low' && $shown['title'] === 1.0);
chk('a pair with nothing stored keeps the formula score', duplicateSongPairScore($feat, $feat, null)['score'] === ihymns_sim_score($feat, $feat)['score']);
$page = (string)file_get_contents($web . '/manage/duplicate-songs.php');
chk('the page uses all three and prints the note', str_contains($page, 'duplicateSongSuggestedPairs($db,') && str_contains($page, 'duplicateSongStoredScores($db,')
    && str_contains($page, 'duplicateSongPairScore(') && str_contains($page, 'if ($moreSuggestions)'));

$db->query('DROP DATABASE `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
