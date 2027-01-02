<?php

declare(strict_types=1);

/**
 * tests/php/test-import-redirect-ids.php — an import never takes a song ID that
 * an old link still forwards from (#2612), and may take a removed song's (D-268).
 *
 * ELI5: a song that moved leaves a note at its old number. A new import must not
 * sit down on that number. A song that was removed for good frees its number.
 *
 * Detail: runs against a throwaway database built from schema.sql
 * (IHYMNS_TEST_DSN="host=127.0.0.1;port=3306;user=root;pass="); without it
 * everything SKIPs (a gap, not a pass). Words are invented.
 */

$repoRoot = dirname(__DIR__, 2);
require_once $repoRoot . '/appWeb/public_html/includes/song_importers.php';
require_once $repoRoot . '/appWeb/public_html/includes/song_relocate.php';
require_once $repoRoot . '/appWeb/public_html/includes/SongData.php';
require_once $repoRoot . '/appWeb/public_html/includes/song_create.php';
require_once $repoRoot . '/appWeb/public_html/includes/song_soft_delete.php';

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
        && str_contains($report, "Harbour Engines (TB-0005 leads to {$new}, Morning Light)"), $action . ' ' . $report);
    _bulkImport_dryRun(false);
    [$action, $report] = $save($of(5, 'Harbour Engines', $other));
    $check('a supplied number that still forwards is left out and said', $action === 'skipped' && !$has('TB-0005')
        && str_contains($report, "Harbour Engines (TB-0005 leads to {$new}, Morning Light)")
        && str_contains($report, 'still leads to another song') && !str_contains($report, 'already used'), $action . ' ' . $report);
    $hit = _bulkImport_proplaylistResolveSkippedSong($db, 'TB', 'Harbour Engines', 'TB-0005');
    $check('and the caller is told it is the number', ($hit['songId'] ?? '') === $new && ($hit['why'] ?? '') === 'number', json_encode($hit));
    [$action, $report] = $save($of(5, 'Morning Light', $hymn));
    $check('the moved song imported again is left out quietly', $action === 'skipped' && $report === '' && !$has('TB-0005'), $action . ' ' . $report);
    $hit = _bulkImport_proplaylistResolveSkippedSong($db, 'TB', 'Morning Light', 'TB-0005');
    $check('and the caller is given the song where it is now', ($hit['songId'] ?? '') === $new && ($hit['why'] ?? '') === 'match', json_encode($hit));
    [$action, $report] = $save($of(5, 'Morning Light', $other));
    $check('same title, different words: both named', str_contains($report, "Morning Light (TB-0005 leads to {$new}, Morning Light)"), $report);

    /* D-268 — a removed song's number may be taken again. */
    $db->query("INSERT INTO `tblSongRedirects` (`OldSongId`, `NewSongId`, `Reason`) VALUES ('OLDPUBLICID', NULL, 'delete')");
    _bulkImport_dryRun(true);
    [$action, $report] = $save($of(7, 'Harbour Engines', $other));
    $check('preview: a removed song\'s number would be used', $action === 'create' && $report === ''
        && songRedirectResolve($db, 'TB-0007')['redirected'], $action . ' ' . $report);
    _bulkImport_dryRun(false);
    [$action, $report] = $save($of(7, 'Harbour Engines', $other));
    $check('an import takes a removed song\'s number', $action === 'create' && $has('TB-0007') && $report === '', $action . ' ' . $report);
    $opened = (new \SongData($db))->getSongById('TB-0007');
    $check('the new song opens and nothing forwards or calls it gone', ($opened['title'] ?? '') === 'Harbour Engines'
        && songRedirectResolve($db, 'TB-0007')['redirected'] === false, json_encode(songRedirectResolve($db, 'TB-0007')));
    songRedirectWrite($db, 'XX-0001', 'TB-0007', 'merge', null);
    $check('a link merged into it later reaches it', songRedirectResolve($db, 'XX-0001')['target'] === 'TB-0007');
    $kept = (string)($db->query("SELECT `Details` FROM `tblActivityLog` WHERE `Action` = 'song.number_reused' AND `EntityId` = 'TB-0007'")->fetch_row()[0] ?? '');
    $check('the removal is kept in the activity log', str_contains($kept, '"delete"') && str_contains($kept, 'removed_at'), $kept);
    $check('the removed song\'s own permanent link stays removed', songRedirectResolve($db, 'OLDPUBLICID')['redirected']);
    $check('the editor still treats a removed number as taken', (static function () use ($db): bool {
        songRedirectWrite($db, 'TB-0040', null, 'delete', null);
        return songRelocateIdTaken($db, 'TB-0040');
    })());

    /* A removed song whose link was pointed at another song still forwards. */
    songRedirectWrite($db, 'TB-0008', $new, 'delete', null);
    [$action] = $save($of(8, 'Copper Kite Flies', $other));
    $check('a removed number that was pointed elsewhere stays reserved', $action === 'skipped' && !$has('TB-0008'), $action);

    /* Book import's own save (numberedId) is an import too. */
    songRedirectWrite($db, 'TB-0030', null, 'delete', null);
    $draft = songDraftNormalise(['songbook' => 'TB', 'title' => 'Invented Lamp', 'number' => 30, 'altTitles' => [],
        'snapshot' => ['song' => ['Language' => 'und'], 'components' => [['type' => 'verse', 'number' => 1, 'lines' => ['the invented lamp']]]]]);
    $db->begin_transaction();
    $made = songCreateFromDraft($db, $draft, null, ['numberedId' => true]);
    $db->commit();
    $check('book import takes it too', ($made['songId'] ?? '') === 'TB-0030' && !songRedirectResolve($db, 'TB-0030')['redirected'], json_encode($made));

    /* A number the importer picks. TB now ends at 30; 31 forwards, 32 was removed. */
    songRedirectWrite($db, 'TB-0031', $new, 'move', null);
    songRedirectWrite($db, 'TB-0032', null, 'delete', null);
    $n = _bulkImport_nextSongNumberFor($db, 'TB');
    $check('the next number steps past a forwarding ID and takes a removed one', $n === 32, (string)$n);

    /* A long run of forwarding numbers, many files in one ZIP: the run is not walked per file. */
    _bulkImport_upsertSongbook($db, 'QB', 'Quick Book', null);
    for ($i = 3; $i <= 202; $i++) { songRedirectWrite($db, sprintf('QB-%04d', $i), $new, 'move', null); }
    $queries = static fn(): int => (int)getDbMysqli()->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch_row()[1];
    $zipOf = static function (array $files) use ($queries): array {
        $path = (string)tempnam(sys_get_temp_dir(), 'ihymns-t2612-zip-');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ($files as $file => $xml) { $zip->addFromString("Quick Book [QB]/{$file}.xml", "<?xml version=\"1.0\"?><song>{$xml}</song>"); }
        $zip->close();
        _bulkImport_dedupeMode('off');
        $before = $queries();
        $out = _bulkImport_processZip($path);
        @unlink($path);
        return [$out, $queries() - $before];
    };
    $files = [];
    for ($i = 1; $i <= 2; $i++) { $files["a{$i}"] = "<title>Own {$i}</title><hymn_number>{$i}</hymn_number><lyrics>[V1]\n own {$i}</lyrics>"; }
    /* Files with their own number must not set off a search (they are repeats, so left out). */
    for ($i = 10; $i <= 39; $i++) { $files["a2x{$i}"] = "<title>Again {$i}</title><hymn_number>2</hymn_number><lyrics>[V1]\n again</lyrics>"; }
    for ($i = 1; $i <= 40; $i++) { $files["b{$i}"] = "<title>Free {$i}</title><lyrics>[V1]\n free {$i}</lyrics>"; }
    [$out, $used] = $zipOf($files);
    $check('a ZIP walks a run of used numbers once', ($out['songs_created'] ?? 0) === 42 && $has('QB-0203') && $has('QB-0242') && $used < 4000,
        ($out['songs_created'] ?? 0) . ' created, ' . $used . ' queries');

    /* Several numberless songs in one upload: the later ones step past too. */
    songRedirectWrite($db, 'TB-0033', $new, 'move', null);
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
    $check('a ZIP gives both songs free numbers', ($out['songs_created'] ?? 0) === 2 && $has('TB-0032')
        && $has('TB-0034') && !$has('TB-0033'), json_encode($out));

    /* ProPresenter: a number in the file name that still forwards. */
    _bulkImport_dedupeMode('off');
    $choice = _bulkImport_pp7ChooseBook($db, '33 (TB) - Harbour Engines.pro', 'Harbour Engines', []);
    $check('ProPresenter files it in its own book, as for a number in use', $choice['abbr'] === 'PP7'
        && str_contains(implode(' ', $choice['warnings']), 'TB number 33 still leads to another song'), json_encode($choice));
    songRedirectWrite($db, 'TB-0050', null, 'delete', null);
    $choice = _bulkImport_pp7ChooseBook($db, '50 (TB) - Harbour Engines.pro', 'Harbour Engines', []);
    $check('ProPresenter keeps a removed song\'s number', $choice['abbr'] === 'TB' && $choice['number'] === 50, json_encode($choice));
    /* A real permanent removal, then an import onto the number. */
    $save($of(60, 'Granite Tide', $hymn));
    $hidden = songSoftDelete($db, 'TB-0060', null);
    $purged = songPurge($db, 'TB-0060', null);
    $check('set-up: a real purge left the number leading nowhere', ($purged['ok'] ?? false) && !$has('TB-0060')
        && songRedirectResolve($db, 'TB-0060')['redirected'], json_encode([$hidden, $purged]));

    /* The save fails after the old record was deleted: both are put back. */
    $logged = static fn(string $id): int => (int)getDbMysqli()->query("SELECT COUNT(*) FROM `tblActivityLog`
        WHERE `Action` = 'song.number_reused' AND `EntityId` = '{$id}'")->fetch_row()[0];
    $db->query("CREATE TRIGGER `t2612_fail` BEFORE INSERT ON `tblSongComponents` FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced failure'");
    [$action] = $save($of(60, 'Cedar Flame', $other));
    $db->query('DROP TRIGGER `t2612_fail`');
    $check('a failed save keeps the removal record and writes no line', $action !== 'create' && !$has('TB-0060')
        && songRedirectResolve($db, 'TB-0060')['redirected'] && $logged('TB-0060') === 0, $action . ' ' . $logged('TB-0060'));

    /* A large import: the request has already used up its log limit. */
    for ($i = 0; $i <= IHYMNS_LOG_PER_REQUEST_CAP; $i++) { logActivity('test.filler'); }
    [$action] = $save($of(60, 'Cedar Flame', $other));
    $check('the removal is still recorded past the log limit', $action === 'create' && $has('TB-0060')
        && $logged('TB-0060') === 1, $action . ' ' . $logged('TB-0060'));
} finally {
    try { $admin->query("DROP DATABASE IF EXISTS `{$name}`"); } catch (\Throwable $_) {}
    @unlink($logFile);
}

echo "\n  {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
