<?php

declare(strict_types=1);

/**
 * iHymns — whole-revision restore, on a real database (#1601, D-144, plan section A)
 *
 * ELI5
 * ----
 * "Restore this version" in the song editor must put a whole old copy back: the details, the
 * sections, the running order, the credits, the tags and the links. It used to skip fields,
 * wipe the running order and wipe credit lists the old copy never had, then say "Restored".
 * This test builds a real copy of the database from schema.sql and runs the REAL restore steps
 * (the functions are cut out of api2.php, so no second copy exists to drift) on real rows.
 *
 * WHAT IT PROVES
 *   1. a copy made by the old editor (small-letter keys) restores its details, sections,
 *      credits and links;
 *   2. a copy that never mentioned a running order leaves the current one alone when it still
 *      fits, and clears it (and says so) when it would point past the last section;
 *      an explicit "no running order" (null) clears it;
 *   3. a partial credit list replaces only the roles it names;
 *   4. tags that were deleted are looked up by slug, reported when gone, and a list where
 *      NOTHING survives leaves the current tags alone;
 *   5. a section name the copy never mentioned is cleared, with a note;
 *   6. the safety copy is saved even when another revision was written seconds ago;
 *      and with a strict copy a failure is thrown, never swallowed.
 *
 * Without IHYMNS_TEST_DSN this prints SKIP loudly and exits 0 (a gap, never a quiet pass): NOT RUN.
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-revision-restore-db.php
 *
 * Mutation log (made, seen red, restored): see the commit that added this file.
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

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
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
$name = 'ihymns_t1601_restore';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

ini_set('error_log', '/dev/null');   // the new-install notes about unseeded counters are not what this test is about
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SCRIPT_FILENAME'] = 'test';
foreach (['db_mysql', 'media_language', 'arrangement', 'lyric_lines_read', 'lyric_lines_sync', 'line_enrichment', 'external_link_helpers',
          'musician_helpers', 'identifier_normalize', 'song_copyright_holders', 'media_identifiers', 'song_external_ids', 'tune_helpers', 'publisher_helpers',
          'song_relocate', 'song_importers', 'pd_confirm', 'pd_suggest', 'work_admin', 'song_media_flags', 'song_snapshot',
          'song_alt_titles', 'song_translations_schema', 'song_translations_panel', 'places', 'vocal_parts', 'lyric_rounds', 'song_soft_delete', 'songbook_count', 'activity_log'] as $inc) {
    $f = $web . '/includes/' . $inc . '.php';
    if (is_file($f)) { require_once $f; }
}
/* Set AFTER the requires: loading db_mysql.php resets the shared handle to null. */
$GLOBALS['_mysqliConnection'] = $db;

/* ---- cut the real functions and constants out of api2.php ---- */
/* IHYMNS_TEST_API2 lets the mutation proof point this at a deliberately broken COPY of api2.php. */
/* #2441: the single writers moved to includes/song_editor_core.php, so read both as one source. */
/* IHYMNS_TEST_CORE does for the core what IHYMNS_TEST_API2 does for the endpoint (mutation proofs). */
$api2 = (string)file_get_contents(getenv('IHYMNS_TEST_API2') ?: ($web . '/manage/editor/api2.php'))
    . preg_replace('/^<\?php/', '', (string)file_get_contents(getenv('IHYMNS_TEST_CORE') ?: ($web . '/includes/song_editor_core.php')));
$tokens = token_get_all($api2);
$funcs = []; $depth = 0; $n = count($tokens);
for ($i = 0; $i < $n; $i++) {
    $t = $tokens[$i];
    if ($t === '{') { $depth++; }
    elseif ($t === '}') { $depth--; }
    elseif (is_array($t) && $t[0] === T_CURLY_OPEN) { $depth++; }
    elseif (is_array($t) && $t[0] === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; }
    if ($depth === 0 && is_array($t) && $t[0] === T_FUNCTION) {
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) { $j++; }
        if ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
            $fname = $tokens[$j][1];
            $k = $j; $d = 0; $seen = false; $src = 'function';
            for ($m = $i + 1; $m < $n; $m++) {
                $x = $tokens[$m];
                $src .= is_array($x) ? $x[1] : $x;
                if ($x === '{' || (is_array($x) && in_array($x[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $d++; $seen = true; }
                elseif ($x === '}') { $d--; if ($seen && $d === 0) { break; } }
            }
            $funcs[$fname] = $src;
        }
    }
}
function closureOf(array $funcs, array $roots): array
{
    $need = []; $queue = $roots;
    while ($queue) {
        $f = array_shift($queue);
        if (isset($need[$f]) || !isset($funcs[$f])) { continue; }
        $need[$f] = true;
        if (preg_match_all('/\b([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $funcs[$f], $mm)) {
            foreach ($mm[1] as $callee) { if (isset($funcs[$callee])) { $queue[] = $callee; } }
        }
    }
    return array_keys($need);
}
foreach (['ED2_META_FIELDS', 'ED2_CREDIT_TABLES', 'ED2_SHARED_FIELDS'] as $c) {
    $p = strpos($api2, "const {$c} = [");
    $e = strpos($api2, "\n];", $p);
    eval(substr($api2, $p, $e - $p + 3));
}
$need = closureOf($funcs, ['ed2_applySongSnapshot', 'ed2_touchRevision', 'ed2_buildSongSnapshot', 'ed2_songExists', 'ed2_restoredDetailFields', 'ed2_restoreNoteOnce']);
foreach ($need as $fn) {
    /* the cut-out code finds its includes by dirname(__DIR__, 2); point that at the real docroot */
    if (!function_exists($fn)) { eval(str_replace(['dirname(__DIR__, 2)', 'dirname(dirname(__DIR__))', '__DIR__'], [var_export($web, true), var_export($web, true), var_export($web . '/includes', true)], $funcs[$fn])); }
}
echo '  (loaded ' . count($need) . " real functions from api2.php)\n";

/* ---- helpers ---- */
function exec1(\mysqli $db, string $sql): void { $db->query($sql); }
function val(\mysqli $db, string $sql) { $r = $db->query($sql)->fetch_row(); return $r ? $r[0] : null; }
function names(\mysqli $db, string $table, string $song): array
{
    $o = []; $r = $db->query("SELECT Name FROM `{$table}` WHERE SongId = '{$song}' ORDER BY Id");
    while ($x = $r->fetch_row()) { $o[] = $x[0]; }
    return $o;
}
function mkSong(\mysqli $db, string $id, string $title): void
{
    $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('TST', 'Test book', 1, 0)");
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language, Copyright) VALUES ('{$id}', 1, '{$title}', 'TST', 'en', 'Old (c)')");
}
function norm(array $snap): array { $x = songSnapshotNormalise($snap, ED2_META_FIELDS); return $x['snapshot']; }
$GLOBALS['ed2UserId'] = null;

echo "\n1. a copy made by the old editor (small-letter keys)\n";
mkSong($db, 'TST-1', 'Current title');
$db->query("UPDATE tblSongs SET ArrangementJson = '[0,1,0]' WHERE SongId = 'TST-1'");
ed2_persistComponents($db, 'TST-1', [['type' => 'verse', 'number' => 1, 'lines' => ['now a']], ['type' => 'chorus', 'number' => 0, 'lines' => ['now b']]]);
$db->query("INSERT INTO tblSongWriters (SongId, Name) VALUES ('TST-1', 'Current Writer')");
$db->query("INSERT INTO tblSongComposers (SongId, Name) VALUES ('TST-1', 'Current Composer')");
$payload = ['id' => 'TST-1', 'title' => 'Old title', 'copyright' => 'Old (c) 1900', 'language' => 'en-gb',
    'writers' => ['Old Writer', ['name' => 'Second Writer']],
    'components' => [['type' => 'verse', 'number' => 1, 'lines' => ['old one']], ['type' => 'chorus', 'number' => 0, 'lines' => ['old chorus']]],
    'arrangement' => [0, 1, 0, 1],
    'externalLinks' => []];
$db->begin_transaction();
$rep = ed2_applySongSnapshot($db, 'TST-1', norm($payload));
$db->commit();
chk('the title is restored', val($db, "SELECT Title FROM tblSongs WHERE SongId='TST-1'") === 'Old title');
chk('the copyright is restored (a small-letter key used to be skipped)', val($db, "SELECT Copyright FROM tblSongs WHERE SongId='TST-1'") === 'Old (c) 1900');
chk('the language is tidied (en-gb -> en-GB)', val($db, "SELECT Language FROM tblSongs WHERE SongId='TST-1'") === 'en-GB');
chk('the writers named in the copy are restored', names($db, 'tblSongWriters', 'TST-1') === ['Old Writer', 'Second Writer']);
chk('the composers the copy never mentioned are kept', names($db, 'tblSongComposers', 'TST-1') === ['Current Composer']);
$cur = ed2_currentComponents($db, 'TST-1');
chk('the section lines are restored', count($cur) === 2 && $cur[0]['lines'] === ['old one'] && $cur[1]['lines'] === ['old chorus']);
chk('the running order written in the copy is restored', json_decode((string)val($db, "SELECT ArrangementJson FROM tblSongs WHERE SongId='TST-1'"), true) === [0,1,0,1]);

echo "\n2. the running order\n";
$db->query("UPDATE tblSongs SET ArrangementJson = '[0,1,0]' WHERE SongId = 'TST-1'");
$db->begin_transaction();
$rep = ed2_applySongSnapshot($db, 'TST-1', norm(['id' => 'TST-1', 'title' => 'Old title', 'components' => [['type' => 'verse', 'number' => 1, 'lines' => ['a']], ['type' => 'chorus', 'number' => 0, 'lines' => ['b']]]]));
$db->commit();
chk('a copy with no running order keeps the current one when it still fits', json_decode((string)val($db, "SELECT ArrangementJson FROM tblSongs WHERE SongId='TST-1'"), true) === [0,1,0]);
chk('...and says to check it', count($rep['kept']) === 1 && str_contains($rep['kept'][0], 'running order'));
$db->begin_transaction();
$rep = ed2_applySongSnapshot($db, 'TST-1', norm(['id' => 'TST-1', 'title' => 'Old title', 'components' => [['type' => 'verse', 'number' => 1, 'lines' => ['a']]]]));
$db->commit();
chk('a copy with fewer sections than the running order needs clears it', val($db, "SELECT ArrangementJson FROM tblSongs WHERE SongId='TST-1'") === null);
chk('...and says so', count($rep['cleared']) >= 1 && (bool)array_filter($rep['cleared'], static fn($s) => str_contains($s, 'running order')));
$db->query("UPDATE tblSongs SET ArrangementJson = '[0,0]' WHERE SongId = 'TST-1'");
$db->begin_transaction();
ed2_applySongSnapshot($db, 'TST-1', norm(['id' => 'TST-1', 'title' => 'T', 'arrangement' => null, 'components' => [['type' => 'verse', 'number' => 1, 'lines' => ['a']]]]));
$db->commit();
chk('an explicit "no running order" (null) clears it', val($db, "SELECT ArrangementJson FROM tblSongs WHERE SongId='TST-1'") === null);

echo "\n3. tags\n";
$db->query("INSERT INTO tblSongTags (Id, Name, Slug) VALUES (901, 'Kept tag', 'kept-tag'), (902, 'Other tag', 'other-tag')");
$db->query("INSERT INTO tblSongTagMap (SongId, TagId) VALUES ('TST-1', 902)");
$db->begin_transaction();
$rep = ed2_applySongSnapshot($db, 'TST-1', ['song' => ['Title' => 'T'], 'tags' => [['id' => 5000, 'name' => 'Kept tag', 'slug' => 'kept-tag'], ['name' => 'Gone', 'slug' => 'gone-tag']]]);
$db->commit();
chk('a tag whose id is gone is found again by its slug', val($db, "SELECT GROUP_CONCAT(TagId) FROM tblSongTagMap WHERE SongId='TST-1'") === '901');
chk('a tag that no longer exists is reported', (bool)array_filter($rep['skipped'], static fn($s) => str_contains($s['reason'], 'Gone')));
$db->begin_transaction();
$rep = ed2_applySongSnapshot($db, 'TST-1', ['song' => ['Title' => 'T'], 'tags' => [['id' => 7000, 'slug' => 'nothing-here']]]);
$db->commit();
chk('a list where NOTHING exists any more leaves the current tags alone', val($db, "SELECT GROUP_CONCAT(TagId) FROM tblSongTagMap WHERE SongId='TST-1'") === '901' && count($rep['kept']) === 1);
$db->begin_transaction();
ed2_applySongSnapshot($db, 'TST-1', ['song' => ['Title' => 'T'], 'tags' => []]);
$db->commit();
chk('an explicitly empty list clears the tags', (int)val($db, "SELECT COUNT(*) FROM tblSongTagMap WHERE SongId='TST-1'") === 0);

echo "\n4. section names the copy never mentioned\n";
$db->query("UPDATE tblSongComponents SET Label = 'Kyrie' WHERE SongId = 'TST-1'");
$db->begin_transaction();
$rep = ed2_applySongSnapshot($db, 'TST-1', norm(['id' => 'TST-1', 'title' => 'T', 'components' => [['type' => 'verse', 'number' => 1, 'lines' => ['a']]]]));
$db->commit();
chk('the name is cleared, not left on whatever section is now in that place', (int)val($db, "SELECT COUNT(*) FROM tblSongComponents WHERE SongId='TST-1' AND Label IS NOT NULL") === 0);
chk('...and the report says so', (bool)array_filter($rep['cleared'], static fn($s) => str_contains($s, 'Section names')));

echo "\n5. the safety copy\n";
$before = (int)val($db, "SELECT COUNT(*) FROM tblSongRevisions WHERE SongId='TST-1'");
$db->begin_transaction();
$a = ed2_touchRevision($db, 'TST-1', null, 'edit', true, true);
$b = ed2_touchRevision($db, 'TST-1', null, 'before-restore', true, true);
$db->commit();
chk('a forced copy is written even seconds after another one', is_int($a) && is_int($b) && $b > $a);
chk('the copy keeps the action name', val($db, "SELECT Action FROM tblSongRevisions WHERE Id={$b}") === 'before-restore');
$db->begin_transaction();
$c = ed2_touchRevision($db, 'TST-1', null, 'edit', false);
$db->commit();
chk('an ordinary copy inside the 15-second window is still skipped (unchanged behaviour)', $c === null);
$threw = false;
try { ed2_touchRevision($db, 'NO-SUCH-SONG', null, str_repeat('x', 40), true, true); } catch (\Throwable $e) { $threw = true; }
chk('a strict copy that cannot be saved THROWS instead of being swallowed', $threw);

echo "\n6. data attached to a line that the restore removes (line translations, notes, timing)\n";
mkSong($db, 'TST-6', 'Attached');
ed2_persistComponents($db, 'TST-6', [['type' => 'verse', 'number' => 1, 'lines' => ['keeps this line', 'zzzz qqqq vvvv']]]);
$lineId = (int)val($db, "SELECT l.Id FROM tblLyricLines l JOIN tblLyrics y ON y.Id = l.LyricsId WHERE y.SongId = 'TST-6' AND l.LineText = 'zzzz qqqq vvvv'");
$db->query("INSERT INTO tblLyricLineTranslations (LineId, LyricsId, TargetLanguage, Kind, Text) SELECT Id, LyricsId, 'es', 'translation', 'linea traducida' FROM tblLyricLines WHERE Id = {$lineId}");
$db->query("INSERT INTO tblLyricLineAnnotations (StartLineId, LyricsId, AnnotationType, Body) SELECT Id, LyricsId, 'note', 'sing softly' FROM tblLyricLines WHERE Id = {$lineId}");
$db->query("UPDATE tblLyricLines SET StartTimeMs = 1200 WHERE Id = {$lineId}");
$db->begin_transaction();
$rep = ed2_applySongSnapshot($db, 'TST-6', norm(['id' => 'TST-6', 'title' => 'Attached', 'components' => [['type' => 'verse', 'number' => 1, 'lines' => ['keeps this line']]]]));
$db->commit();
$log = $db->query("SELECT Details, IpAddress FROM tblActivityLog WHERE Action = 'lyrics.enrichment_orphaned' AND EntityId = 'TST-6'")->fetch_assoc();
chk('a recovery record is written to the activity log', $log !== null);
chk('...holding the translation, the note and the timing', $log !== null && str_contains($log['Details'], 'linea traducida') && str_contains($log['Details'], 'sing softly') && str_contains($log['Details'], '1200'));
$said = implode(' ', $rep['cleared']);
chk('the restore answer says what was dropped', str_contains($said, '1 line translation') && str_contains($said, '1 note on a line') && str_contains($said, '1 timed line'), $said);
chk('...and that a record was kept', str_contains($said, 'activity log'), $said);
$db->begin_transaction();
$rep = ed2_applySongSnapshot($db, 'TST-6', norm(['id' => 'TST-6', 'title' => 'Attached', 'components' => [['type' => 'verse', 'number' => 1, 'lines' => ['keeps this line']]]]));
$db->commit();
chk('a restore that removes nothing attached says nothing about it', !str_contains(implode(' ', $rep['cleared']), 'activity log'));

/* The look at what is attached to the removed lines fails itself, so there are no counts at all.
   The restore must still say that something may have gone and was not recorded. */
ed2_persistComponents($db, 'TST-6', [['type' => 'verse', 'number' => 1, 'lines' => ['keeps this line', 'yyyy wwww uuuu']]]);
$db->query('ALTER TABLE tblLyricWords CHANGE WordText WordTextGone TEXT NULL');
$db->begin_transaction();
$rep = ed2_applySongSnapshot($db, 'TST-6', norm(['id' => 'TST-6', 'title' => 'Attached', 'components' => [['type' => 'verse', 'number' => 1, 'lines' => ['keeps this line']]]]));
$db->commit();
$db->query('ALTER TABLE tblLyricWords CHANGE WordTextGone WordText TEXT NULL');
$said = implode(' ', $rep['cleared']);
chk('a record that could not even be read is still said', str_contains($said, 'could NOT be'), $said);

echo "\n7. a copy from another songbook keeps the song's number\n";
mkSong($db, 'TST-7', 'Moved');
$db->query("UPDATE tblSongs SET Number = 41 WHERE SongId = 'TST-7'");
$db->begin_transaction();
$rep = ed2_applySongSnapshot($db, 'TST-7', ['song' => ['Title' => 'Moved', 'SongbookAbbr' => 'OLD', 'Number' => 7]]);
$db->commit();
chk('the number is left alone', (int)val($db, "SELECT Number FROM tblSongs WHERE SongId='TST-7'") === 41);
chk('...and is listed as not restored', (bool)array_filter($rep['skipped'], static fn($x) => $x['field'] === 'number' && str_contains($x['reason'], 'OLD')));
chk('...and is not listed as restored', function_exists('ed2_restoredDetailFields') && ed2_restoredDetailFields(['Title' => 'T', 'Number' => 7], $rep) === ['title']);
$db->begin_transaction();
$rep = ed2_applySongSnapshot($db, 'TST-7', ['song' => ['Title' => 'Moved', 'SongbookAbbr' => 'TST', 'Number' => 7]]);
$db->commit();
chk('a copy from the same songbook does restore the number', (int)val($db, "SELECT Number FROM tblSongs WHERE SongId='TST-7'") === 7 && $rep['skipped'] === []);

echo "\n8. links\n";
$db->query("INSERT INTO tblExternalLinkTypes (Id, Slug, Name) VALUES (950, 't1601-type', 'Test type')");
$urls = static function () use ($db): string { return (string)val($db, "SELECT GROUP_CONCAT(Url ORDER BY Id) FROM tblSongExternalLinks WHERE SongId='TST-7'"); };
$restoreLinks = static function (array $links) use ($db): array {
    $db->begin_transaction();
    try { $r = ed2_applySongSnapshot($db, 'TST-7', ['song' => ['Title' => 'Moved'], 'links' => $links]); $db->commit(); return $r; }
    catch (\Throwable $e) { $db->rollback(); return ['threw' => $e->getMessage(), 'kept' => [], 'cleared' => [], 'skipped' => []]; }
};
$rep = $restoreLinks([['typeId' => 950, 'url' => 'https://example.test/good'], ['typeId' => 99999, 'url' => 'https://example.test/gone'], ['url' => 'https://example.test/untyped']]);
chk('a link type that was deleted does not block the restore', !isset($rep['threw']) && $urls() === 'https://example.test/good', $rep['threw'] ?? $urls());
$why = implode(' ', array_column($rep['skipped'], 'reason'));
chk('the link with the deleted type is reported', str_contains($why, 'example.test/gone'), $why);
chk('the link with no type is reported', str_contains($why, 'example.test/untyped'), $why);
chk('...and links count as restored', ($rep['linksRestored'] ?? null) === true);
$rep = $restoreLinks([['url' => 'https://example.test/untyped']]);
chk('a list where nothing can be used keeps the current links', $urls() === 'https://example.test/good' && str_contains(implode(' ', $rep['kept']), 'links'));
chk('...and links are not reported restored', ($rep['linksRestored'] ?? null) === false);
$rep = $restoreLinks([]);
chk('an explicitly empty list still clears the links', $urls() === '' && ($rep['linksRestored'] ?? null) === true);

echo "\n9. a cleared running order is mentioned, translation links are listed once\n";
$db->query("UPDATE tblSongs SET ArrangementJson = '[0,0]' WHERE SongId = 'TST-7'");
$db->begin_transaction();
$rep = ed2_applySongSnapshot($db, 'TST-7', norm(['id' => 'TST-7', 'title' => 'T', 'arrangement' => null, 'components' => [['type' => 'verse', 'number' => 1, 'lines' => ['a']]]]));
$db->commit();
chk('clearing the running order is said', str_contains(implode(' ', $rep['cleared']), 'running order'));
$list = [['field' => 'translation links', 'reason' => 'first']];
if (function_exists('ed2_restoreNoteOnce')) { ed2_restoreNoteOnce($list, 'translation links', 'second'); ed2_restoreNoteOnce($list, 'songbook', 'x'); }
chk('a field already listed is not listed again', array_column($list, 'field') === ['translation links', 'songbook']);

echo "\n10. every restored column keeps its value (columns and types read from the database)\n";
/* The column list is the editor's own allow-list and the types come from the real schema, so a new
   column is checked the day it is added. A new whole-number column that the restore treated as a
   yes/no tick would come back as 1 and fail here (this happened to "First published year"). */
$types = [];
$r = $db->query("SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongs'");
while ($x = $r->fetch_assoc()) { $types[$x['COLUMN_NAME']] = $x; }
$db->query("INSERT INTO tblPlaces (Id, DisplayName) VALUES (777, 'Olney')");
/* Values that a stricter part of the save code would tidy or refuse. */
$special = ['Number' => 4242, 'FirstPublishedYear' => 1779, 'OriginCityId' => 777, 'Language' => 'fr', 'Iswc' => 'T-034.524.680-1', 'Isrc' => 'GBAYE0000001'];
$want = [];
foreach (ED2_META_FIELDS as [$column, $_t]) {
    if ($column === 'SongbookAbbr') { continue; }   // a restore never moves a song (#1679)
    $t = $types[$column] ?? null;
    if ($t === null) { chk("column {$column} exists", false); continue; }
    if (isset($special[$column])) { $want[$column] = $special[$column]; }
    elseif ($t['COLUMN_TYPE'] === 'tinyint(1)') { $want[$column] = 1; }
    elseif (str_contains($t['DATA_TYPE'], 'int')) { $want[$column] = 1234; }
    elseif ($t['CHARACTER_MAXIMUM_LENGTH'] !== null) { $want[$column] = mb_substr('Was ' . $column, 0, (int)$t['CHARACTER_MAXIMUM_LENGTH']); }
    else { chk("a test value is known for {$column} ({$t['COLUMN_TYPE']})", false); }
}
$row = static function (string $id) use ($db): array { return $db->query("SELECT * FROM tblSongs WHERE SongId = '{$id}'")->fetch_assoc(); };
$setRow = static function (string $id, array $values) use ($db): void {
    foreach ($values as $c => $v) {
        $q = $db->prepare("UPDATE tblSongs SET `{$c}` = ? WHERE SongId = ?");
        $v = $v === null ? null : (string)$v;
        $q->bind_param('ss', $v, $id);
        $q->execute();
    }
};
$differences = static function (array $want, array $got): string {
    $bad = [];
    foreach ($want as $c => $v) {
        $g = $got[$c] ?? null;
        if (($v === null) !== ($g === null) || ($v !== null && (string)$v !== (string)$g)) { $bad[] = $c . ': wanted ' . var_export($v, true) . ' got ' . var_export($g, true); }
    }
    return implode('; ', $bad);
};
$apply = static function (string $id, array $snap) use ($db): array {
    $db->begin_transaction();
    $r = ed2_applySongSnapshot($db, $id, $snap);
    $db->commit();
    return $r;
};

mkSong($db, 'TST-10', 'Columns');
$setRow('TST-10', $want);
/* stored the way the database holds it (json_encode round trip), as a real revision is */
$copy = json_decode((string)json_encode(ed2_buildSongSnapshot($db, 'TST-10')), true);
$blank = [];
foreach ($want as $c => $v) {
    if ($types[$c]['IS_NULLABLE'] === 'YES') { $blank[$c] = null; }
    elseif ($types[$c]['COLUMN_TYPE'] === 'tinyint(1)') { $blank[$c] = 0; }
    else { $blank[$c] = $c === 'Number' ? 1 : 'x'; }
}
$setRow('TST-10', $blank);
$apply('TST-10', norm($copy));
chk('restore puts every column back as it was', $differences($want, $row('TST-10')) === '', $differences($want, $row('TST-10')));

mkSong($db, 'TST-11', 'Copy target');
$apply('TST-11', ed2_buildSongSnapshot($db, 'TST-10'));   // what duplicate_song does
chk('duplicate copies every column', $differences($want, $row('TST-11')) === '', $differences($want, $row('TST-11')));

mkSong($db, 'TST-12', 'Draft target');
$apply('TST-12', ['song' => ['FirstPublishedYear' => 1779, 'Title' => 'Draft target']]);   // what create_song_from_draft does
chk('a new song from a draft keeps the year typed', (int)$row('TST-12')['FirstPublishedYear'] === 1779, (string)$row('TST-12')['FirstPublishedYear']);

$empties = [];
foreach ($blank as $c => $v) { if ($v === null) { $empties[$c] = null; } }
$setRow('TST-10', $empties);
$emptyCopy = ed2_buildSongSnapshot($db, 'TST-10');
$setRow('TST-10', $want);
$apply('TST-10', $emptyCopy);
chk('a blank stays blank (never 0)', $differences($empties, $row('TST-10')) === '', $differences($empties, $row('TST-10')));

/* A copy taken after the old fault holds year 1. It is not a real year, so it is not written back. */
$setRow('TST-10', ['FirstPublishedYear' => 1779]);
$rep = $apply('TST-10', ['song' => ['FirstPublishedYear' => 1, 'Title' => 'Columns']]);
chk('an impossible year in an old copy is not written', (int)$row('TST-10')['FirstPublishedYear'] === 1779);
chk('...and is listed as not restored', (bool)array_filter($rep['skipped'], static fn($x) => $x['field'] === 'firstPublishedYear'));

echo "\n11. copyright holders stay in step with the holder text\n";
$holders = static function (string $id) use ($db): array {
    return array_map(static fn($h) => $h['name'] . '/' . $h['role'], songCopyrightHoldersList($db, $id));
};
$agree = static function (string $id) use ($db, $row): bool {
    $list = songCopyrightHoldersList($db, $id);
    $r = $row($id);
    return $list === [] ? ($r['CopyrightHolder'] === '' && $r['CopyrightHolderId'] === null)
        : ($r['CopyrightHolder'] === $list[0]['name'] && (int)$r['CopyrightHolderId'] === (int)$list[0]['publisherId']);
};
$setHolders = static function (string $id, array $rows) use ($db): void { songCopyrightHoldersReplace($db, $id, $rows); };
mkSong($db, 'TST-13', 'Holders');
$setHolders('TST-13', [['name' => 'Old Press', 'role' => 'holder'], ['name' => 'Old Admin', 'role' => 'administrator']]);
$twoCopy = json_decode((string)json_encode(ed2_buildSongSnapshot($db, 'TST-13')), true);
$setHolders('TST-13', [['name' => 'New Press', 'role' => 'holder']]);
$apply('TST-13', norm($twoCopy));
chk('restore puts the whole holder list back', $holders('TST-13') === ['Old Press/holder', 'Old Admin/administrator'], implode(', ', $holders('TST-13')));
chk('...and the text and link match it', $agree('TST-13'), json_encode($row('TST-13')));

mkSong($db, 'TST-14', 'Holder copy');
$apply('TST-14', ed2_buildSongSnapshot($db, 'TST-13'));
chk('duplicate copies the holder list, text and link', $holders('TST-14') === ['Old Press/holder', 'Old Admin/administrator'] && $agree('TST-14'), implode(', ', $holders('TST-14')));

/* a copy saved before the holder list was kept in copies: only the text and id */
$oldCopy = $twoCopy; unset($oldCopy['copyrightHolders']);
$setHolders('TST-13', [['name' => 'New Press', 'role' => 'holder']]);
$rep = $apply('TST-13', norm($oldCopy));
chk('an older copy: the list is made to agree with its holder text', $holders('TST-13') === ['Old Press/holder'] && $agree('TST-13'), implode(', ', $holders('TST-13')));
$setHolders('TST-13', [['name' => 'Old Press', 'role' => 'holder'], ['name' => 'Old Admin', 'role' => 'administrator']]);
$rep = $apply('TST-13', norm($oldCopy));
chk('an older copy with the same first holder keeps the others', $holders('TST-13') === ['Old Press/holder', 'Old Admin/administrator'], implode(', ', $holders('TST-13')));
$setHolders('TST-13', [['name' => 'New Press', 'role' => 'holder'], ['name' => 'New Admin', 'role' => 'administrator']]);
$rep = $apply('TST-13', norm($oldCopy));
chk('...replacing a longer list is said', $holders('TST-13') === ['Old Press/holder'] && str_contains(implode(' ', $rep['cleared']), 'New Admin'), implode(' ', $rep['cleared']));

$setHolders('TST-13', []);
$noneCopy = ed2_buildSongSnapshot($db, 'TST-13');
$setHolders('TST-13', [['name' => 'New Press', 'role' => 'holder']]);
$apply('TST-13', norm($noneCopy));
chk('restoring "no holder" clears the list, text and link', $holders('TST-13') === [] && $agree('TST-13'), implode(', ', $holders('TST-13')));

$db->query("DROP DATABASE `{$name}`");
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
