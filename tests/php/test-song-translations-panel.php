<?php

declare(strict_types=1);

/**
 * Translation links panel (v2 editor, #1601 / D-144): the REAL list, search and save-with-base steps, on a real database.
 *
 * The save sends the whole wanted list and the list as it was loaded (base). It must (1) refuse and change nothing
 * when the stored links are no longer the base (409 changed), (2) refuse a missing list or a missing base (400) —
 * a missing list must never mean "delete everything" — (3) keep translator/verified details, (4) never offer a hidden
 * song in the search, (5) treat `pt-br` and `pt-BR` as the same link.
 *
 * Needs IHYMNS_TEST_DSN (e.g. "host=127.0.0.1;port=43811;user=root;pass="); without it nothing runs (a gap, not a pass).
 *
 *   php tests/php/test-song-translations-panel.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$pass = 0; $fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') { echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n"; exit(0); }
$host = '127.0.0.1'; $port = 3306; $user = 'root'; $pass_ = '';
foreach (explode(';', $dsn) as $kv) {
    [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
    if ($k === 'host') { $host = $v; }
    if ($k === 'port') { $port = (int)$v; }
    if ($k === 'user') { $user = $v; }
    if ($k === 'pass') { $pass_ = $v; }
}
mysqli_report(MYSQLI_REPORT_OFF);
$db = @new mysqli($host, $user, $pass_, '', $port);
if ($db->connect_errno) { echo "  SKIP  cannot connect - NOT RUN.\n"; exit(0); }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t1601_translations';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

ini_set('error_log', '/dev/null');
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SCRIPT_FILENAME'] = 'test';
foreach (['db_mysql', 'media_language'] as $inc) { require_once $web . '/includes/' . $inc . '.php'; }
require_once $web . '/includes/song_translations_panel.php';
$GLOBALS['_mysqliConnection'] = $db;

$db->query("INSERT INTO tblSongbooks (Abbreviation, Name) VALUES ('TST', 'Test book')");
$song = static function (string $id, string $title, string $lang, int $deleted = 0) use ($db): void {
    $st = $db->prepare("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language, IsDeleted) VALUES (?, ?, ?, 'TST', ?, ?)");
    $n = (int)preg_replace('/\D/', '', $id);
    $st->bind_param('sissi', $id, $n, $title, $lang, $deleted);
    $st->execute();
};
$song('TST-1', 'Amazing Grace', 'en');
$song('TST-2', 'Sublime gracia', 'es');
$song('TST-3', 'Gnade so gross', 'de');
$song('TST-4', 'Hidden Grace', 'fr', 1);
$rows = static fn(): array => $db->query('SELECT TranslatedSongId AS s, TargetLanguage AS l, Translator AS t, Verified AS v FROM tblSongTranslations WHERE SourceSongId = "TST-1" ORDER BY Id')->fetch_all(MYSQLI_ASSOC);

echo "tests/php/test-song-translations-panel.php\n";

/* ---- list ---- */
chk('an empty song lists nothing', songTranslationsPanelList($db, 'TST-1') === []);
$db->query("INSERT INTO tblSongTranslations (SourceSongId, TranslatedSongId, TargetLanguage, Translator, Verified) VALUES ('TST-1','TST-2','es','Ana',1)");
$l = songTranslationsPanelList($db, 'TST-1');
chk('the list carries the other song\'s title, book and number', count($l) === 1 && $l[0]['title'] === 'Sublime gracia' && $l[0]['songbook'] === 'TST' && $l[0]['number'] === 2, json_encode($l));
chk('…and the translator and verified flag', $l[0]['translator'] === 'Ana' && $l[0]['verified'] === true);

/* ---- search ---- */
$s = songTranslationsPanelSearch($db, 'grac', 20, 'TST-1');
$ids = array_column($s, 'id');
chk('search finds songs by title', in_array('TST-2', $ids, true), json_encode($ids));
chk('search never offers the song itself', !in_array('TST-1', $ids, true));
chk('search never offers a hidden (deleted) song', !in_array('TST-4', $ids, true), json_encode($ids));
chk('a one-letter search finds nothing', songTranslationsPanelSearch($db, 'g', 20) === []);
chk('a % in the term is a plain character, not a wildcard', songTranslationsPanelSearch($db, '%%', 20) === []);

/* ---- save: refusals that change nothing ---- */
$before = $rows();
$r = songTranslationsPanelSave($db, 'TST-1', null, []);
chk('a missing wanted list is 400 and deletes nothing', $r['status'] === 400 && ($r['body']['reason'] ?? '') === 'translations_required' && $rows() === $before);
$r = songTranslationsPanelSave($db, 'TST-1', [], null);
chk('a missing base is 400 and deletes nothing', $r['status'] === 400 && ($r['body']['reason'] ?? '') === 'base_required' && $rows() === $before);
$r = songTranslationsPanelSave($db, 'TST-1', [['songId' => 'TST-3', 'language' => 'de']], []);
chk('a stale base (the screen thought there were no links) is 409 changed, with the current list, and writes nothing',
    $r['status'] === 409 && ($r['body']['reason'] ?? '') === 'changed' && count($r['body']['translations'] ?? []) === 1 && $rows() === $before, json_encode($r));

/* ---- save: the happy paths ---- */
$base = [['songId' => 'TST-2', 'language' => 'es']];
$r = songTranslationsPanelSave($db, 'TST-1', [['songId' => 'TST-2', 'language' => 'es'], ['songId' => 'TST-3', 'language' => 'de']], $base);
chk('adding a link saves it', $r['status'] === 200 && count($rows()) === 2, json_encode($r));
$kept = $db->query('SELECT Translator, Verified FROM tblSongTranslations WHERE TranslatedSongId = "TST-2"')->fetch_assoc();
chk('the existing link keeps its translator and verified flag', $kept['Translator'] === 'Ana' && (int)$kept['Verified'] === 1);
$r = songTranslationsPanelSave($db, 'TST-1', [['songId' => 'TST-2', 'language' => 'ES']], [['songId' => 'tst-2', 'language' => 'es'], ['songId' => 'TST-3', 'language' => 'DE']]);
chk('the base is compared ignoring capitals (the same links, spelled differently), and removing a link works', $r['status'] === 200 && count($rows()) === 1, json_encode($r));
$r = songTranslationsPanelSave($db, 'TST-1', [], [['songId' => 'TST-2', 'language' => 'es']]);
chk('an explicit empty list clears every link', $r['status'] === 200 && $rows() === [], json_encode($r));

$db->query("DROP DATABASE `{$name}`");
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
