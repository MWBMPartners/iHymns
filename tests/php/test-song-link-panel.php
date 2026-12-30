<?php

declare(strict_types=1);

/**
 * iHymns — what the editor's counterparts panel is sent (#2441 step 7)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a possible match may be linked; a song that only shares the title may
 * only be opened or dismissed.
 *
 * DETAILED: songLinkPanelData() against a real database built from schema.sql,
 * after a real rebuild. Without IHYMNS_TEST_DSN: SKIP, which is NOT RUN.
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
$_SERVER['HTTP_HOST'] = 'example.test'; $_SERVER['SCRIPT_FILENAME'] = 'test';

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2441_panel');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
$db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
$db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->select_db(DB_NAME);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/lyric_lines_sync.php';
require_once $web . '/includes/song_match_index.php';
require_once $web . '/includes/song_link_suggestions.php';

foreach (['AAA', 'BBB', 'CCC', 'DDD', 'EEE', 'FFF', 'GGG'] as $book) {
    $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('{$book}', '{$book}', 1, 0)");
}
$words = [
    'the lantern keeper walks along the quiet harbour wall at night',
    'and every window answers with a small and patient golden light',
    'we sing beside the water while the tide goes slowly out to sea',
    'and morning finds us waiting where the gulls begin to wake and call',
];
$other = [
    'green orchard branches bending under apples in the autumn rain',
    'a wooden ladder leaning where the farmer left it yesterday',
    'the baskets fill with sweetness as the children run between the rows',
    'and evening smoke is rising from the chimney by the crooked lane',
];
$song = static function (string $id, string $title, array $lines) use ($db): void {
    $book = substr($id, 0, 3);
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, NormalizedTitle, SongbookAbbr, Language)
        VALUES ('{$id}', " . (int)substr($id, 4) . ", '{$title}', '" . ihymns_normalize_title($title) . "', '{$book}', 'en')");
    if ($lines !== []) { lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => $lines]]); }
};
$song('AAA-1', 'Harbour Lantern', $words);
$song('BBB-1', 'Harbour Lantern', $words);          // same words
$song('CCC-1', 'Harbour Lantern', $other);          // different words
$song('DDD-1', 'Harbour Lantern', []);              // no words
$song('EEE-1', 'Harbour Lantern', $words);          // dismissed
$song('FFF-1', 'Harbour Lantern', $words);          // already linked
$song('AAA-2', 'Harbour Lantern', $words);          // same book
$db->query("INSERT INTO tblSongLinkSuggestionsDismissed (SongIdA, SongIdB) VALUES ('AAA-1', 'EEE-1')");
$db->query("INSERT INTO tblSongLinks (GroupId, SongId) VALUES (1, 'AAA-1'), (1, 'FFF-1')");
songMatchRebuild($db);
/* Rows an earlier rebuild could have left behind: they must still not be shown. */
$db->query("INSERT INTO tblSongLinkSuggestions (SongIdA, SongIdB, Score, WordsMatch) VALUES ('AAA-1', 'EEE-1', 0.95, 'same'), ('AAA-1', 'FFF-1', 0.95, 'same')");

$ids = static fn(array $rows): array => array_map(static fn($r) => $r['other']['songId'], $rows);
$d = songLinkPanelData($db, 'AAA-1');
chk('only the copy with the same words is a possible match', $ids($d['suggestions']) === ['BBB-1'], json_encode($ids($d['suggestions'])));
$first = $d['suggestions'][0] ?? [];
chk('it carries kind, words, music and reasons', ($first['kind'] ?? '') === 'agree' && $first['words'] === 'same' && $first['music'] === 'unknown' && in_array('Same words', $first['reasons'], true), json_encode($first));
chk('same title: cannot-tell first, then different words; nothing dismissed, linked or from this book',
    $ids($d['sameTitle']) === ['DDD-1', 'CCC-1'] && array_column($d['sameTitle'], 'kind') === ['check', 'differ'], json_encode([$ids($d['sameTitle']), array_column($d['sameTitle'], 'kind')]));

$db->query('DELETE FROM tblSongLinkSuggestions');
$d = songLinkPanelData($db, 'AAA-1');
chk('with no stored answers, same-title songs are check, never agree', $d['suggestions'] === []
    && $ids($d['sameTitle']) === ['BBB-1', 'CCC-1', 'DDD-1'] && array_unique(array_column($d['sameTitle'], 'kind')) === ['check'], json_encode($d['sameTitle']));
chk('and say the words were not compared', str_contains($d['sameTitle'][0]['reasons'][0] ?? '', 'not been compared') && $d['sameTitle'][0]['score'] === null);

foreach (['BBB', 'CCC', 'DDD', 'EEE', 'FFF', 'GGG'] as $i => $b) { $song("{$b}-9", 'Orchard Ladder', []); }
$song('AAA-9', 'Orchard Ladder', []);
chk('at most five same-title songs', count(songLinkPanelData($db, 'AAA-9')['sameTitle']) === 5);
$db->query('DROP TABLE tblSongLinkSuggestions');
chk('an un-migrated install answers with empty lists', songLinkPanelData($db, 'AAA-1') === ['suggestions' => [], 'sameTitle' => [], 'tableMissing' => true]);

$db->query('DROP DATABASE `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
