<?php

declare(strict_types=1);

/**
 * iHymns — the iHymns JSON export imports again (#1601, D-144, plan section D)
 *
 * ELI5
 * ----
 * Song Editor v2 can download a song or a whole songbook as an "iHymns JSON" file. This test
 * makes sure the importer accepts that file and nothing in it is lost on the way round.
 *
 * WHAT IT PROVES
 *   A (no database): the writer's output has exactly the keys tests/fixtures/songs.schema.json
 *     allows and requires; the real parser accepts it; songs the importer would refuse are left
 *     out and reported; the section types match the importer's list.
 *   B (no database): api2.php offers songbook_export and ihymns_export as GET actions, the v2
 *     export menu has the iHymns JSON row, and the unproven formats are labelled Experimental.
 *   C (real database): a document goes through the real importer into one database, is exported
 *     by the real SongData + writer, imported into a second empty database and exported again.
 *
 * Without IHYMNS_TEST_DSN part C prints SKIP loudly: NOT RUN, a gap, never a quiet pass.
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-ihymns-interchange.php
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

$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');
/* IHYMNS_TEST_INTERCHANGE lets a mutation proof point this at a broken COPY of the writer. */
require_once getenv('IHYMNS_TEST_INTERCHANGE') ?: ($web . '/includes/ihymns_interchange.php');
require_once $web . '/includes/config.php';
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/media_language.php';
require_once $web . '/includes/song_importers.php';

$schema = json_decode((string)file_get_contents($repo . '/tests/fixtures/songs.schema.json'), true);

/** Keys of $value that the schema definition does not allow, and required ones it lacks. */
function schemaKeyProblems(array $value, array $def): array
{
    $extra = array_diff(array_keys($value), array_keys($def['properties']));
    $missing = array_diff($def['required'] ?? [], array_keys($value));
    return array_merge(array_map(fn($k) => "extra $k", $extra), array_map(fn($k) => "missing $k", $missing));
}

/* ---- A: the writer, on rows shaped like SongData's ---- */
$row = [
    'id' => 'AB1-0001', 'number' => 1, 'title' => 'One Song', 'songbook' => 'AB1', 'songbookName' => 'A Book',
    'language' => 'en', 'writers' => ['A Writer'], 'composers' => ['A Composer'], 'copyright' => 'c 2000',
    'ccli' => '123', 'verified' => true, 'lyricsPublicDomain' => false, 'musicPublicDomain' => true,
    'hasAudio' => false, 'hasSheetMusic' => false, 'arrangers' => ['Not In This Format'],
    'components' => [
        ['type' => 'verse', 'number' => 1, 'lines' => ['one', 'two'], 'label' => 'Not In This Format', 'lineLanguages' => [null, 'fr']],
        ['type' => 'intro', 'number' => 0, 'lines' => []],
        ['type' => 'chorus', 'number' => 0, 'lines' => ['three']],
    ],
    'arrangement' => [2, 0, 1, 2],
    'alternativeTitles' => [['title' => 'Another Name', 'language' => 'en', 'note' => 'first line']],
];
$bad = ['id' => 'AB1-0002', 'title' => 'Empty', 'songbook' => 'AB1', 'components' => []] + $row;
$noNumber = ['id' => 'AB1-0007', 'number' => null, 'title' => 'No Number'] + $row;
$odd = ['id' => 'AB1-0009', 'components' => [['type' => 'mystery', 'number' => 1, 'lines' => ['x']]]] + $row;

/* #2601 - the Misc book: its song IDs are written MISC-000005, the book's code Misc. */
$misc = ['id' => 'MISC-000005', 'number' => null, 'title' => 'A Misc Song', 'songbook' => 'Misc', 'songbookName' => 'Miscellaneous'] + $row;
$m = ihymnsInterchangeDocument([$misc], '1.2.3', '2026-12-29T00:00:00+00:00');
chk('a Misc song is exported, not left out', $m['leftOut'] === [] && count($m['document']['songs']) === 1, json_encode($m['leftOut']));
chk('with an ID that matches its songbook', ($m['document']['songs'][0]['id'] ?? '') === 'Misc-000005');
[, $miscSongs, $miscErr] = _bulkImport_parseIHymnsJson((string)json_encode($m['document']));
chk('and the importer accepts the file', $miscErr === null && count($miscSongs ?? []) === 1, (string)$miscErr);

$out = ihymnsInterchangeDocument([$row, $bad, $noNumber, $odd], '1.2.3', '2026-12-29T00:00:00+00:00');
$doc = $out['document'];
chk('top level keys match the schema', schemaKeyProblems($doc, $schema) === [], implode(', ', schemaKeyProblems($doc, $schema)));
chk('meta keys match the schema', schemaKeyProblems($doc['meta'], $schema['properties']['meta']) === []);
$problems = [];
foreach ($doc['songbooks'] as $b) { $problems = array_merge($problems, schemaKeyProblems($b, $schema['$defs']['songbook'])); }
foreach ($doc['songs'] as $s) {
    $problems = array_merge($problems, schemaKeyProblems($s, $schema['$defs']['song']));
    foreach ($s['components'] as $c) { $problems = array_merge($problems, schemaKeyProblems($c, $schema['$defs']['component'])); }
    foreach ($s['alternativeTitles'] ?? [] as $a) { $problems = array_merge($problems, schemaKeyProblems($a, $schema['$defs']['alternativeTitle'])); }
}
chk('songbook, song, section and other-title keys match the schema', $problems === [], implode(', ', array_unique($problems)));
chk('the two songs the importer would refuse are left out and reported',
    array_column($out['leftOut'], 'id') === ['AB1-0002', 'AB1-0009'], json_encode($out['leftOut']));
chk('counts follow what was actually written',
    $doc['meta']['totalSongs'] === 2 && $doc['songbooks'][0]['songCount'] === 2);
chk('a song with no number takes the one in its ID, and says so',
    $doc['songs'][1]['number'] === 7 && in_array('AB1-0007', array_column($out['notes'], 'id'), true));
chk('an empty section is dropped and the running order follows', $doc['songs'][0]['arrangement'] === [1, 0, 1],
    json_encode($doc['songs'][0]['arrangement'] ?? null));
[$pBooks, $pSongs, $pErr] = _bulkImport_parseIHymnsJson((string)json_encode($doc));
chk('the real parser accepts the written file', $pErr === null && count($pSongs ?? []) === 2, (string)$pErr);
$a = IHYMNS_INTERCHANGE_COMPONENT_TYPES; $b = array_keys(_BULK_IMPORT_IHYMNS_COMPONENT_TYPES); sort($a); sort($b);
chk('section types are the importer\'s list', $a === $b, json_encode([array_diff($a, $b), array_diff($b, $a)]));
$e = $schema['$defs']['component']['properties']['type']['enum']; sort($e);
chk('section types are the schema\'s list', $a === $e);

/* A section in another language than the song: the read path sends the section's own `language`
   and no lineLanguages (includes/lyric_lines_read.php), so the writer has to spell it out. */
$whole = ihymnsInterchangeSong(['components' => [
    ['type' => 'verse', 'number' => 1, 'lines' => ['un', 'deux'], 'language' => 'fr'],
    ['type' => 'verse', 'number' => 2, 'lines' => ['eins', 'two'], 'language' => 'de', 'lineLanguages' => [null, 'en']],
    ['type' => 'chorus', 'number' => 0, 'lines' => ['plain'], 'language' => null],
]] + $row)['song']['components'];
chk('a section in its own language is written line by line', ($whole[0]['lineLanguages'] ?? null) === ['fr', 'fr'], json_encode($whole[0]));
chk('a line that inherits its section\'s language keeps it', ($whole[1]['lineLanguages'] ?? null) === ['de', 'en'], json_encode($whole[1]));
chk('a section with no language of its own gets no lineLanguages', !array_key_exists('lineLanguages', $whole[2]));

/* ---- B: the editor offers it ---- */
$api2 = (string)file_get_contents($web . '/manage/editor/api2.php');
preg_match('/const ED2_GET_SAFE_ACTIONS\s*=\s*\[(.*?)\];/s', $api2, $m);
foreach (['songbook_export', 'ihymns_export'] as $action) {
    chk("api2 has case '$action'", str_contains($api2, "case '$action':"));
    chk("api2 allows GET for $action", str_contains($m[1] ?? '', "'$action'"));
}
$menu = (string)file_get_contents($web . '/manage/editor/v2/export.js');
chk('the export menu has the iHymns JSON row', preg_match("/\['iHymns JSON',/", $menu) === 1);
foreach (['proclaim', 'easyWorship'] as $k) {
    chk("$k is in the Experimental list", preg_match("/EXPERIMENTAL_FORMATS = Object\.freeze\(\[[^\]]*'$k'/", $menu) === 1);
}
preg_match('/export const IHYMNS_JSON_LEAVES_OUT = ([^;]*);/', $menu, $lo);
foreach (['chords', 'section names', 'singing parts', 'arrangers', 'tags', 'tune', 'links', 'audio'] as $missing) {
    chk("the download message says the iHymns JSON file leaves out $missing", str_contains($lo[1] ?? '', $missing));
}
chk('the download shows that message', preg_match('/toast\(IHYMNS_JSON_LEAVES_OUT, \'info\'\)/', $menu) === 1);
$shell = (string)file_get_contents($web . '/manage/editor/editor2.php');
chk('every format picker in editor2.php uses the Experimental label',
    substr_count($shell, 'prettyFormatKey(k)') === substr_count($shell, 'experimentalLabel(prettyFormatKey(k), k)'));
chk('the songbook export button and dialog are wired',
    str_contains($shell, 'id="v2-book-export"') && str_contains($shell, "byId('v2-book-export-go')") && str_contains($shell, 'exportWholeSongbook('));
chk('the songbook export uses the one shared bundle',
    str_contains($api2, 'editorSongbookExportParts(') && substr_count($api2, 'editorSongbookExportProblem(') === 2);

/* ---- C: round trip through two real databases ---- */
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  part C: no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
} else {
    $c = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
    foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $c[$k] = $v; }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    require_once $web . '/includes/SongData.php';

    $fresh = static function (string $name) use ($c, $repo): mysqli {
        $db = new mysqli($c['host'], $c['user'], $c['pass'], '', (int)$c['port']);
        $db->query("DROP DATABASE IF EXISTS `{$name}`");
        $db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $db->select_db($name);
        $db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
        do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
        $db->set_charset('utf8mb4');
        return $db;
    };

    $source = [
        'meta' => ['generatedAt' => '2026-12-29T00:00:00+00:00', 'generatorVersion' => '1.0.0', 'totalSongs' => 2, 'totalSongbooks' => 1],
        'songbooks' => [['id' => 'RT', 'name' => 'Round Trip Book', 'songCount' => 2]],
        'songs' => [[
            'id' => 'RT-0001', 'number' => 1, 'title' => 'First Round', 'songbook' => 'RT', 'songbookName' => 'Round Trip Book',
            'language' => 'en', 'writers' => ['Writer One', 'Writer Two'], 'composers' => ['Composer One'],
            'copyright' => 'c 2001 Somebody', 'ccli' => '7654321', 'verified' => true,
            'lyricsPublicDomain' => true, 'musicPublicDomain' => false, 'hasAudio' => false, 'hasSheetMusic' => false,
            'components' => [
                ['type' => 'verse', 'number' => 1, 'lines' => ['Line one é', 'Line two'], 'lineLanguages' => [null, 'fr']],
                ['type' => 'chorus', 'number' => null, 'lines' => ['Sing it']],
            ],
            'alternativeTitles' => [['title' => 'Also Known As', 'language' => 'en', 'note' => 'first line']],
        ], [
            'id' => 'RT-0002', 'number' => 2, 'title' => 'Second Round', 'songbook' => 'RT', 'songbookName' => 'Round Trip Book',
            'language' => 'cy', 'writers' => [], 'composers' => [], 'copyright' => '', 'ccli' => '', 'verified' => false,
            'lyricsPublicDomain' => false, 'musicPublicDomain' => false, 'hasAudio' => false, 'hasSheetMusic' => false,
            'components' => [['type' => 'bridge', 'number' => 2, 'lines' => ['Over']]],
        ]],
    ];

    $trip = static function (string $name, array $document, ?callable $after = null) use ($fresh): array {
        $db = $fresh($name);
        $GLOBALS['_mysqliConnection'] = $db;
        $result = _bulkImport_processIHymnsJson((string)json_encode($document), 'round.json');
        if ($after !== null) { $after($db); }
        $rows = SongData::forAdmin()->getSongs('RT');
        usort($rows, fn($x, $y) => strcmp($x['id'], $y['id']));
        $written = ihymnsInterchangeDocument($rows, '1.0.0', '2026-12-29T00:00:00+00:00');
        $db->query("DROP DATABASE `{$name}`");
        return [$result, $written];
    };

    [$r1, $first] = $trip('ihymns_t1601_interchange_a', $source);
    chk('first import creates both songs', (int)($r1['songs_created'] ?? $r1['created'] ?? 0) === 2, json_encode($r1));
    chk('nothing is left out of the first export', $first['leftOut'] === [] && $first['notes'] === [], json_encode([$first['leftOut'], $first['notes']]));
    foreach ($source['songs'] as $i => $want) {
        $got = $first['document']['songs'][$i] ?? [];
        foreach ($want as $key => $value) {
            chk("{$want['id']}: '$key' survives import then export", ($got[$key] ?? null) === $value,
                'wanted ' . json_encode($value) . ' got ' . json_encode($got[$key] ?? null));
        }
    }
    [$r2, $second] = $trip('ihymns_t1601_interchange_b', $first['document']);
    chk('the exported file imports into an empty database', (int)($r2['songs_created'] ?? $r2['created'] ?? 0) === 2, json_encode($r2));
    chk('a second export is identical to the first', $second['document'] === $first['document']);

    /* A whole section in another language, set the way the editor stores it (on the section, not the
       lines): the export must carry it, and it must survive a second trip. */
    [, $third] = $trip('ihymns_t1601_interchange_c', $source, static function (mysqli $db): void {
        $db->query("UPDATE tblSongComponents SET Language = 'fr' WHERE SongId = 'RT-0002'");
    });
    $got = $third['document']['songs'][1]['components'][0]['lineLanguages'] ?? null;
    chk('a whole section in another language is exported', $got === ['fr'], json_encode($got));
    [, $fourth] = $trip('ihymns_t1601_interchange_d', $third['document']);
    chk('...and survives the import', ($fourth['document']['songs'][1]['components'][0]['lineLanguages'] ?? null) === ['fr'], json_encode($fourth['document']['songs'][1]['components'][0] ?? null));
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
