<?php

declare(strict_types=1);

/**
 * tests/php/test-import-redirect-ids.php — an import never takes a song ID that
 * an old link still forwards from (#2612).
 *
 * ELI5: a song that moved leaves a note at its old number. A new import must not
 * sit down on that number.
 *
 * Detail: runs against a throwaway database built from schema.sql
 * (IHYMNS_TEST_DSN="host=127.0.0.1;port=3306;user=root;pass="); without it
 * everything SKIPs (a gap, not a pass). Words are invented.
 */

$repoRoot = dirname(__DIR__, 2);
require_once $repoRoot . '/appWeb/public_html/includes/song_importers.php';
require_once $repoRoot . '/appWeb/public_html/includes/song_relocate.php';

$passed = 0;
$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$passed, &$failed): void {
    if ($ok) { $passed++; echo "  PASS  {$label}\n"; }
    else     { $failed++; echo "  FAIL  {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
};
echo "tests/php/test-import-redirect-ids.php — imports leave forwarding song IDs alone\n";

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
$name = 'ihymns_t2612_redir_' . getmypid();
$admin->query("DROP DATABASE IF EXISTS `{$name}`");
$admin->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$admin->select_db($name);
$logFile = (string)tempnam(sys_get_temp_dir(), 'ihymns-t2612-');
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
    _bulkImport_upsertSongbook($db, 'OB', 'Other Book', null);
    $hymn = [
        'Quindle the morrow lamp beside the water', 'Brannel and thistle keep the silver door',
        'Vellory morning over meadow gather', 'Sorrel the lanterns on the wooden floor',
        'Tamber and willow call the drover homeward', 'Plover above the granite and the tide',
    ];
    $other = [
        'Gossamer engines hum within the harbour', 'Copper the signal on a paper kite',
        'Hollow and amber runs the winding timber', 'Fennel and saffron at the edge of night',
        'Orchard of iron under frozen heaven', 'Ribbon the valley with a cedar flame',
    ];
    $of = static fn(int $n, string $title, array $lines, string $abbr = 'TB'): array => _bulkImport_assembleSong(
        ['title' => $title, 'components' => [['type' => 'verse', 'number' => 1, 'lines' => $lines]]],
        $abbr, 'Test Book', $n
    );
    $has = static fn(string $id): bool => $db->query("SELECT 1 FROM `tblSongs` WHERE `SongId` = '{$id}'")->fetch_row() !== null;
    $save = static function (array $song): array {
        _bulkImport_dedupeMode('off');
        [$action] = _bulkImport_saveSong(getDbMysqli(), $song);
        return [$action, implode(' ', _bulkImport_skipReport())];
    };

    /* TB-0005 moves to another book; TB-0007 is removed for good. */
    $save($of(5, 'Morning Light', $hymn));
    $moved = songRelocate($db, 'TB-0005', 'OB', null);
    $new = (string)$db->query("SELECT `NewSongId` FROM `tblSongRedirects` WHERE `OldSongId` = 'TB-0005'")->fetch_row()[0];
    $check('set-up: the moved song left a forwarding note', $new !== '' && !$has('TB-0005'), json_encode($moved));
    songRedirectWrite($db, 'TB-0007', null, 'delete', null);

    /* A number the file supplies. */
    _bulkImport_dryRun(true);
    [$action, $report] = $save($of(5, 'Harbour Engines', $other));
    $check('preview: a supplied number that still forwards is left out', $action === 'skipped'
        && str_contains($report, 'Harbour Engines (TB-0005 is already Morning Light)'), $action . ' ' . $report);
    _bulkImport_dryRun(false);
    [$action, $report] = $save($of(5, 'Harbour Engines', $other));
    $check('a supplied number that still forwards is left out and said', $action === 'skipped' && !$has('TB-0005')
        && str_contains($report, 'Harbour Engines (TB-0005 is already Morning Light)'), $action . ' ' . $report);
    $hit = _bulkImport_proplaylistResolveSkippedSong($db, 'TB', 'Harbour Engines', 'TB-0005');
    $check('and the caller is told it is the number', ($hit['songId'] ?? '') === $new && ($hit['why'] ?? '') === 'number', json_encode($hit));
    [$action, $report] = $save($of(5, 'Morning Light', $hymn));
    $check('the moved song imported again is left out quietly', $action === 'skipped' && $report === '' && !$has('TB-0005'), $action . ' ' . $report);
    $hit = _bulkImport_proplaylistResolveSkippedSong($db, 'TB', 'Morning Light', 'TB-0005');
    $check('and the caller is given the song where it is now', ($hit['songId'] ?? '') === $new && ($hit['why'] ?? '') === 'match', json_encode($hit));
    [$action, $report] = $save($of(5, 'Morning Light', $other));
    $check('same title, different words: both named', str_contains($report, 'Morning Light (TB-0005 is already Morning Light)'), $report);

    [$action, $report] = $save($of(7, 'Harbour Engines', $other));
    $check('a removed song\'s number is left out and said', $action === 'skipped' && !$has('TB-0007')
        && str_contains($report, 'Harbour Engines (TB-0007 is already a removed song)'), $action . ' ' . $report);
    $check('and points a playlist at nothing', _bulkImport_proplaylistResolveSkippedSong($db, 'TB', 'Harbour Engines', 'TB-0007') === null);

    /* A number the importer picks. The book is now empty, so it would start at 1. */
    songRedirectWrite($db, 'TB-0001', $new, 'move', null);
    songRedirectWrite($db, 'TB-0002', $new, 'move', null);
    $n = _bulkImport_nextSongNumberFor($db, 'TB');
    $check('the next free number steps past forwarding IDs', $n === 3, (string)$n);

    /* Several numberless songs in one upload: the later ones step past too. */
    songRedirectWrite($db, 'TB-0004', $new, 'move', null);
    $zipPath = (string)tempnam(sys_get_temp_dir(), 'ihymns-t2612-zip-');
    $zip = new \ZipArchive();
    $zip->open($zipPath, \ZipArchive::OVERWRITE);
    foreach (['a' => 'Gossamer Harbour', 'b' => 'Copper Kite'] as $file => $title) {
        $zip->addFromString("Test Book [TB]/{$file}.xml",
            "<?xml version=\"1.0\"?><song><title>{$title}</title><lyrics>[V1]\n {$title} sails</lyrics></song>");
    }
    $zip->close();
    _bulkImport_dedupeMode('off');
    $out = _bulkImport_processZip($zipPath);
    @unlink($zipPath);
    $check('a ZIP gives both songs free numbers', ($out['songs_created'] ?? 0) === 2 && $has('TB-0003') && $has('TB-0005') === false
        && $has('TB-0006') && !$has('TB-0004'), json_encode($out));

    /* ProPresenter: a number in the file name that still forwards. */
    _bulkImport_dedupeMode('off');
    $choice = _bulkImport_pp7ChooseBook($db, '4 (TB) - Harbour Engines.pro', 'Harbour Engines', []);
    $check('ProPresenter files it in its own book, as for a number in use', $choice['abbr'] === 'PP7'
        && str_contains(implode(' ', $choice['warnings']), 'TB already has a song with number 4'), json_encode($choice));
} finally {
    try { $admin->query("DROP DATABASE IF EXISTS `{$name}`"); } catch (\Throwable $_) {}
    @unlink($logFile);
}

echo "\n  {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
