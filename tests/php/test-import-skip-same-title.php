<?php

declare(strict_types=1);

/**
 * tests/php/test-import-skip-same-title.php — "skip songs already there" needs
 * the same title (#2296, D-163).
 *
 * ELI5: with skip on, "Psalm 24" is not thrown away just because the book
 * already has "Psalm 23". Capitals and punctuation do not matter.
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
echo "tests/php/test-import-skip-same-title.php — skipping needs the same title\n";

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

} catch (\Throwable $e) {
    $check('no unexpected error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    try { $admin->query("DROP DATABASE IF EXISTS `{$name}`"); } catch (\Throwable $_) {}
    @unlink($logFile);
}

echo "\n  {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
