<?php

declare(strict_types=1);

/**
 * tests/php/test-import-skip-same-title.php — "skip songs already there" needs
 * the same title (#2296) and words that are not different (#2441, D-189).
 *
 * ELI5: with skip on, "Psalm 24" is not thrown away just because the book
 * already has "Psalm 23", and two hymns that share a name are both kept.
 *
 * Detail: runs against a throwaway database built from schema.sql
 * (IHYMNS_TEST_DSN="host=127.0.0.1;port=3306;user=root;pass="); without it
 * everything SKIPs (a gap, not a pass). Words are invented.
 *
 * @see appWeb/public_html/includes/song_importers.php _bulkImport_findDuplicateCandidates()
 */

$repoRoot = dirname(__DIR__, 2);
require_once $repoRoot . '/appWeb/public_html/includes/song_importers.php';

$passed = 0;
$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$passed, &$failed): void {
    if ($ok) { $passed++; echo "  PASS  {$label}\n"; }
    else     { $failed++; echo "  FAIL  {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
};
echo "tests/php/test-import-skip-same-title.php — skipping needs the same title and words\n";

$check('punctuation between two numbers keeps them apart (#2448)',
    _bulkImport_normalizeTitle('Psalm 2:3') !== _bulkImport_normalizeTitle('Psalm 23')
    && _bulkImport_normalizeTitle('Psalm 2:3') === _bulkImport_normalizeTitle('psalm 2 3'));

$check('a comma in a number is not a different title (#2448)',
    _bulkImport_normalizeTitle('10,000 Reasons') === _bulkImport_normalizeTitle('10000 Reasons')
    && _bulkImport_normalizeTitle('1,000,000 Voices') === _bulkImport_normalizeTitle('1000000 Voices'));

/* #2448 — any other punctuation between two digits keeps the numbers apart. */
foreach ([
    ['Psalm 119:1-8', 'Psalm 119:18'], ['Verses 1-2', 'Verses 12'], ['Hymn 2.3', 'Hymn 23'],
    ["Psalm 2\u{FF1A}3", 'Psalm 23'], ["Psalm \u{FF12}\u{FF1A}\u{FF13}", 'Psalm 23'], ["Psalm 1\u{2013}2", 'Psalm 12'],
    ['Psalm 1/2', 'Psalm 12'], ['Psalm 1,2', 'Psalm 12'], ['Psalm 1,2345', 'Psalm 12345'], ['Psalm 1..2', 'Psalm 12'],
    ["Psalm 2\u{00B7}3", 'Psalm 23'], ["Psalm 2'3", 'Psalm 23'],
] as [$a, $b]) {
    $check("\"{$a}\" is not \"{$b}\" (#2448)", _bulkImport_normalizeTitle($a) !== _bulkImport_normalizeTitle($b));
}
$check('the same numbers punctuated differently still match (#2448)',
    _bulkImport_normalizeTitle('Psalm 119:1-8') === _bulkImport_normalizeTitle('psalm 119 1 8')
    && _bulkImport_normalizeTitle("Psalm 2\u{FF1A}3") === _bulkImport_normalizeTitle('Psalm 2:3'));

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
$host = '127.0.0.1'; $port = 3306; $user = 'root'; $pass = '';
foreach (explode(';', $dsn) as $kv) {
    [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
    if ($k === 'host') { $host = $v; }
    if ($k === 'port') { $port = (int)$v; }
    if ($k === 'user') { $user = $v; }
    if ($k === 'pass') { $pass = $v; }
}
$admin = null;
if ($dsn !== '') {
    try {
        mysqli_report(MYSQLI_REPORT_OFF);
        $admin = @new mysqli($host, $user, $pass, '', $port);
        if ($admin->connect_errno) { $admin = null; }
    } catch (\Throwable $e) {
        $admin = null;
    }
}
if ($admin === null) {
    echo "  SKIP  no database — nothing here ran. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    echo "\n  {$passed} passed, {$failed} failed\n";
    exit($failed > 0 ? 1 : 0);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2296_skip_' . getmypid();
$admin->query("DROP DATABASE IF EXISTS `{$name}`");
$admin->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$admin->select_db($name);
$logFile = (string)tempnam(sys_get_temp_dir(), 'ihymns-t2296-');
ini_set('error_log', $logFile);

try {
    /* Build the schema the same way test-schema-installs.php does. */
    foreach (preg_split('/;\s*\n/', (string)file_get_contents($repoRoot . '/appWeb/.sql/schema.sql')) as $chunk) {
        $keep = [];
        foreach (explode("\n", $chunk) as $l) {
            if ($keep === [] && (trim($l) === '' || str_starts_with(trim($l), '--'))) { continue; }
            $keep[] = $l;
        }
        $stmt = trim(implode("\n", $keep));
        if ($stmt !== '') { $admin->query($stmt); }
    }
    $admin->query("INSERT INTO `tblIlyricsIdSequence` (`EntityType`, `Prefix`, `NextValue`) VALUES ('song', 'ILS', 1), ('tune', 'ILT', 1), ('publisher', 'ILP', 1)");

    define('DB_HOST', $host);
    define('DB_USER', $user);
    define('DB_PASS', $pass);
    define('DB_NAME', $name);
    define('DB_PORT', $port);
    $inc = $repoRoot . '/appWeb/public_html/includes/';
    require_once $inc . 'db_mysql.php';

    $db = getDbMysqli();
    _bulkImport_upsertSongbook($db, 'TB', 'Test Book', null);
    $song = static fn(int $n, string $title): array => _bulkImport_assembleSong(
        ['title' => $title, 'components' => [['type' => 'verse', 'number' => 1, 'lines' => ['Invented words']]]],
        'TB', 'Test Book', $n
    );
    _bulkImport_saveSong($db, $song(1, 'Psalm 23'));
    _bulkImport_saveSong($db, $song(2, 'Psalm 24'));

    _bulkImport_dedupeMode('skip-title');
    $hit = _bulkImport_proplaylistResolveSkippedSong($db, 'TB', 'Psalm 24', 'TB-0099');
    $check('a skipped playlist song points at the song with the same title', ($hit['songId'] ?? '') === 'TB-0002', json_encode($hit));
    $hit = _bulkImport_proplaylistResolveSkippedSong($db, 'TB', 'Psalm 25', 'TB-0099');
    $check('a merely close title points at nothing', $hit === null, json_encode($hit));

    /* The save step, which every import type goes through. */
    [$action] = _bulkImport_saveSong($db, $song(3, 'Psalm 25'));
    $check('a close but different title is imported', $action === 'create', $action);
    [$action] = _bulkImport_saveSong($db, $song(4, 'PSALM, 23!'));
    $check('the same title apart from capitals and punctuation is skipped', $action === 'skipped', $action);
    _bulkImport_dryRun(true);
    [$action] = _bulkImport_saveSong($db, $song(5, 'Psalm 26'));
    $check('a preview says the same as a real run', $action === 'create', $action);
    _bulkImport_dryRun(false);

    /* #2441 (D-189) — the words decide. All words invented. */
    $hymn = [
        'Quindle the morrow lamp beside the water', 'Brannel and thistle keep the silver door',
        'Vellory morning over meadow gather', 'Sorrel the lanterns on the wooden floor',
        'Tamber and willow call the drover homeward', 'Plover above the granite and the tide',
        'Cobble the pathway where the elders wandered', 'Marrow of summer on the mountain side',
    ];
    $other = [
        'Gossamer engines hum within the harbour', 'Copper the signal on a paper kite',
        'Hollow and amber runs the winding timber', 'Fennel and saffron at the edge of night',
        'Orchard of iron under frozen heaven', 'Ribbon the valley with a cedar flame',
        'Lattice of pebbles by the quiet station', 'Ember and juniper recall the name',
    ];
    $of = static fn(int $n, string $title, array $lines): array => _bulkImport_assembleSong(
        ['title' => $title, 'components' => $lines === [] ? [] : [['type' => 'verse', 'number' => 1, 'lines' => $lines]]],
        'TB', 'Test Book', $n
    );
    _bulkImport_dedupeMode('skip-title');
    _bulkImport_saveSong($db, $of(10, 'Morning Light', $hymn));
    $near = $hymn;
    foreach ([0 => 'Quindle the sparrow jar below the river', 3 => 'Sorrel the bonnets in the woollen floor',
              5 => 'Clover beneath the marble and the sand'] as $i => $line) {
        $near[$i] = $line;
    }

    _bulkImport_dryRun(true);
    [$action] = _bulkImport_saveSong($db, $of(11, 'Morning Light', $other));
    $check('preview: a different hymn with the same title would be imported', $action === 'create', $action);
    [$action] = _bulkImport_saveSong($db, $of(12, 'Morning Light', $hymn));
    $check('preview: the same words would be left out', $action === 'skipped', $action);
    $report = _bulkImport_withSkipReport(['warnings' => ['kept']])['warnings'];
    $check('preview report names the count, reason and song, after the warnings already there',
        $report === ['kept', '1 song left out: same title and matching words: Morning Light (already there as TB-0010)'], json_encode($report));
    _bulkImport_dryRun(false);

    _bulkImport_dedupeMode('skip-title');
    $check('a new request starts an empty report', _bulkImport_skipReport() === []);
    [$action] = _bulkImport_saveSong($db, $of(11, 'Morning Light', $other));
    $check('a different hymn with the same title is imported', $action === 'create', $action);
    $check('and is not in the report', _bulkImport_skipReport() === []);

    /* Now two songs share the title; the second holds the matching words. */
    [$action] = _bulkImport_saveSong($db, $of(12, 'Morning Light', $other));
    $check('matching words are found behind a different first song', $action === 'skipped', $action);
    $check('the report points at that song', str_contains(implode(' ', _bulkImport_skipReport()), 'TB-0011'), json_encode(_bulkImport_skipReport()));
    $hit = _bulkImport_proplaylistResolveSkippedSong($db, 'TB', 'Morning Light', 'TB-0012');
    $check('a playlist points at the song whose words matched', ($hit['songId'] ?? '') === 'TB-0011', json_encode($hit));

    _bulkImport_dedupeMode('skip-title');
    [$action] = _bulkImport_saveSong($db, $of(13, 'Morning Light', $near));
    $check('words that only partly match are left out, and said so plainly', $action === 'skipped'
        && str_contains(implode(' ', _bulkImport_skipReport()), 'same title, and only some of the words match, so please check'),
        $action . ' ' . json_encode(_bulkImport_skipReport()));

    _bulkImport_dedupeMode('skip-title');
    [$action] = _bulkImport_saveSong($db, $of(14, 'Morning Light', []));
    $check('a song with no words to compare is left out, and said', $action === 'skipped'
        && str_contains(implode(' ', _bulkImport_skipReport()), 'could not be compared'), $action . ' ' . json_encode(_bulkImport_skipReport()));

    _bulkImport_dedupeMode('off');
    [$action] = _bulkImport_saveSong($db, $of(15, 'Morning Light', $hymn));
    $check('with skip off the same words are imported', $action === 'create', $action);

    /* ProPresenter book choice: a different hymn keeps its own number. */
    _bulkImport_dedupeMode('skip-title');
    $choice = _bulkImport_pp7ChooseBook($db, '30 (TB) - Morning Light.pro', 'Morning Light',
        [['type' => 'verse', 'number' => 1, 'lines' => [
            'Zephyr pennies in the quarry', 'Nimble drums beneath the pier', 'Walnut kettles, scarlet lorry', 'Tinsel rivers disappear',
            'Puffin ledgers count the thunder', 'Velvet ladders climb the rain', 'Biscuit comets tumble under', 'Jasper engines ring again',
        ]]]);
    $check('ProPresenter: a different hymn keeps the number in its file name', $choice['number'] === 30, json_encode($choice));
    $choice = _bulkImport_pp7ChooseBook($db, '31 (TB) - Morning Light.pro', 'Morning Light',
        [['type' => 'verse', 'number' => 1, 'lines' => $hymn]]);
    $check('ProPresenter: matching words go to the book that has them', $choice['abbr'] === 'TB' && $choice['number'] === null, json_encode($choice));

    /* The song ID is already used: never overwritten, but a different hymn is named. */
    $stored = static fn(string $id): string => (string)($db->query("SELECT CONCAT(`Title`, '|', `LyricsText`) FROM `tblSongs` WHERE `SongId` = '{$id}'")->fetch_row()[0] ?? '');
    $was = $stored('TB-0010');
    $taken = static function (string $title, array $lines, int $n = 10) use ($db, $of): array {
        _bulkImport_dedupeMode('off');
        [$action] = _bulkImport_saveSong($db, $of($n, $title, $lines));
        return [$action, implode(' ', _bulkImport_skipReport())];
    };
    [$action, $report] = $taken('Morning Light', $hymn);
    $check('number taken, same words: left out quietly', $action === 'skipped' && $report === '', $action . ' ' . $report);
    $pointed = static fn(string $title, int $n = 10): ?array
        => _bulkImport_proplaylistResolveSkippedSong($db, 'TB', $title, sprintf('TB-%04d', $n));
    $taken('Morning Light', $hymn);
    $check('number taken, same words: the song is matched', ($pointed('Morning Light')['why'] ?? null) === 'match', json_encode($pointed('Morning Light')));
    [$action, $report] = $taken('Morning Light', []);
    $check('number taken, same title, words not comparable: said', str_contains($report, 'could not be compared, so please check: Morning Light (already there as TB-0010)'), $report);
    $check('and the caller is told', ($pointed('Morning Light')['why'] ?? '') === 'unknown', json_encode($pointed('Morning Light')));
    [$action, $report] = $taken('Morning Light', $near);
    $check('number taken, same title, only some words match: please check', str_contains($report, 'only some of the words match, so please check: Morning Light (already there as TB-0010)'), $report);
    $taken('Harbour Engines', $other);
    $hit = $pointed('Harbour Engines');
    $check('number taken by a different hymn: the caller is told it is the number', ($hit['songId'] ?? '') === 'TB-0010' && ($hit['why'] ?? '') === 'number', json_encode($hit));
    [$action, $report] = $taken('Morning Light Again', $hymn);
    $check('number taken, new title but same words: quiet', $action === 'skipped' && $report === '', $action . ' ' . $report);
    [$action, $report] = $taken('Morning Light', $other);
    $check('number taken, same title but different words: both named', $action === 'skipped'
        && str_contains($report, 'song number is already used') && str_contains($report, 'Morning Light (TB-0010 is already Morning Light)'), $report);
    [$action, $report] = $taken('Harbour Engines', $other);
    $check('number taken by a different hymn: both named', str_contains($report, 'Harbour Engines (TB-0010 is already Morning Light)'), $report);
    [$action, $report] = $taken('Harbour Engines', $near);
    $check('number taken, new title and only some words the same: both named', str_contains($report, 'Harbour Engines (TB-0010'), $report);
    $check('and the song already there is unchanged', $stored('TB-0010') === $was);
    _bulkImport_dryRun(true);
    [$action, $report] = $taken('Harbour Engines', $other);
    $check('a preview names them too', str_contains($report, 'Harbour Engines (TB-0010 is already Morning Light)'), $report);
    _bulkImport_dryRun(false);

    /* A removed song still holds its number and title: say it is removed. */
    _bulkImport_dedupeMode('off');
    _bulkImport_saveSong($db, $of(20, 'Evening Tide', $hymn));
    $db->query("UPDATE `tblSongs` SET `IsDeleted` = 1 WHERE `SongId` = 'TB-0020'");
    [$action, $report] = $taken('Harbour Engines', $other, 20);
    $check('number held by a removed song: said', str_contains($report, 'TB-0020 is already Evening Tide, a removed song'), $report);
    $taken('Evening Tide', $hymn, 20);
    $hit = $pointed('Evening Tide', 20);
    $check('a matching but removed song: the caller is told it is removed', ($hit['removed'] ?? false) === true, json_encode($hit));

    /* The next number skips one whose song ID is taken (a moved song has no number). */
    $db->query("INSERT INTO `tblSongbooks` (`Abbreviation`, `Name`) VALUES ('XB', 'Moved Book')");
    $db->query("INSERT INTO `tblSongs` (`SongId`, `Number`, `Title`, `SongbookAbbr`, `LyricsText`) VALUES ('XB-0001', NULL, 'Moved', 'XB', ''), ('XB-0002', NULL, 'Moved Too', 'XB', '')");
    $next = _bulkImport_nextSongNumberFor($db, 'XB');
    $check('the next number has a free song ID', $next === 3, (string)$next);

    _bulkImport_dedupeMode('skip-title');
    [$action] = _bulkImport_saveSong($db, $of(21, 'Evening Tide', $other));
    $report = implode(' ', _bulkImport_skipReport());
    $check('a removed song blocking by title: said', $action === 'skipped' && str_contains($report, 'already there as TB-0020, a removed song'), $report);

    /* ProPresenter book choice: an exact word match beats a partly matching one. */
    $db->query("INSERT INTO `tblSongbooks` (`Abbreviation`, `Name`) VALUES ('NB', 'Named Book')");
    _bulkImport_upsertSongbook($db, 'PP7', 'ProPresenter 7 Import', null);
    _bulkImport_dedupeMode('off');
    $in = static fn(string $abbr, int $n, array $lines): array => _bulkImport_assembleSong(
        ['title' => 'Drover Song', 'components' => [['type' => 'verse', 'number' => 1, 'lines' => $lines]]], $abbr, $abbr, $n);
    _bulkImport_saveSong($db, $in('NB', 1, $near));
    _bulkImport_saveSong($db, $in('PP7', 1, $hymn));
    _bulkImport_dedupeMode('skip-title');
    $choice = _bulkImport_pp7ChooseBook($db, '9 (NB) - Drover Song.pro', 'Drover Song', [['type' => 'verse', 'number' => 1, 'lines' => $hymn]]);
    $check('ProPresenter: the book with the exact words wins', $choice['abbr'] === 'PP7', json_encode($choice));
    $choice = _bulkImport_pp7ChooseBook($db, '9 (NB) - Drover Song.pro', 'Drover Song', [['type' => 'verse', 'number' => 1, 'lines' => $near]]);
    $check('ProPresenter: the named book wins when its words are exact', $choice['abbr'] === 'NB', json_encode($choice));

    /* Every file-import result the editor API returns carries the report. */
    $api = (string)file_get_contents($repoRoot . '/appWeb/public_html/manage/editor/api2.php');
    $bare = preg_match_all('/\$summary\s*=\s*_bulkImport_processZip\(/', $api);
    $wrapped = preg_match_all('/\$summary\s*=\s*_bulkImport_withSkipReport\(_bulkImport_processZip\(/', $api);
    $check('every zip import adds the report', $bare === 0 && $wrapped >= 3, "bare={$bare} wrapped={$wrapped}");
    $check('the single-file import adds the report', str_contains($api, '$summary = _bulkImport_withSkipReport($summary);'));

} catch (\Throwable $e) {
    $check('no unexpected error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    try { $admin->query("DROP DATABASE IF EXISTS `{$name}`"); } catch (\Throwable $_) {}
    @unlink($logFile);
}

echo "\n  {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
