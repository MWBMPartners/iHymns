<?php

declare(strict_types=1);

/**
 * tests/php/test-import-skip-media.php — a bundle's music is not attached to a
 * song whose words could not be compared (#2441, D-188).
 *
 * ELI5: the same title does not mean the same song, so a file left out only
 * because the title matched does not hand its picture or sound to that song.
 *
 * Detail: runs against a throwaway database built from schema.sql
 * (IHYMNS_TEST_DSN="host=127.0.0.1;port=3306;user=root;pass="); without it
 * everything SKIPs (a gap, not a pass). The import stores media under
 * appWeb/uploads/ (a fixed place), so what this run adds there is removed.
 *
 * @see appWeb/public_html/includes/song_importers.php _bulkImport_processProbundle()
 */

$repoRoot = dirname(__DIR__, 2);
$fixtures = $repoRoot . '/tests/fixtures/propresenter';
$passed = 0;
$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$passed, &$failed): void {
    if ($ok) { $passed++; echo "  PASS  {$label}\n"; }
    else     { $failed++; echo "  FAIL  {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
};
echo "tests/php/test-import-skip-media.php — no music for a song that could not be compared\n";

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
if ($dsn !== '' && class_exists('ZipArchive')) {
    try {
        mysqli_report(MYSQLI_REPORT_OFF);
        $admin = @new mysqli($host, $user, $pass, '', $port);
        if ($admin->connect_errno) { $admin = null; }
    } catch (\Throwable $e) {
        $admin = null;
    }
}
if ($admin === null) {
    echo "  SKIP  no database (or no ZipArchive) — nothing here ran. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    echo "\n  0 passed, 0 failed\n";
    exit(0);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2441_media_' . getmypid();
$admin->query("DROP DATABASE IF EXISTS `{$name}`");
$admin->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$admin->select_db($name);
$logFile = (string)tempnam(sys_get_temp_dir(), 'ihymns-t2296-');
ini_set('error_log', $logFile);
$tmpZip = null;

/* The media store, and what was in it before: only what this run adds is removed. */
$store = $repoRoot . '/appWeb/uploads';
$listStore = static function () use ($store): array {
    if (!is_dir($store)) { return []; }
    $out = [$store];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($store, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) { $out[] = $f->getPathname(); }
    return $out;
};
$before = $listStore();
$mine = [];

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
    require_once $inc . 'propresenter7_zip.php';
    require_once $inc . 'propresenter7_decode.php';
    require_once $inc . 'song_importers.php';

    $db = getDbMysqli();
    $db->query("INSERT INTO `tblSongbooks` (`Abbreviation`, `Name`) VALUES ('SDAH', 'Test Hymnal')");
    $db->query("INSERT INTO `tblUsers` (`Username`, `PasswordHash`, `Role`) VALUES ('t2296', 'x', 'global_admin')");
    $userId = (int)$db->insert_id;

    /* Turned on before anything reads it: the setting is remembered per process. */
    $db->query("INSERT INTO `tblAppSettings` (`SettingKey`, `SettingValue`) VALUES ('pp7_media_ingest_enabled', '1')
                ON DUPLICATE KEY UPDATE `SettingValue` = '1'");
    $bundle = (string)file_get_contents($fixtures . '/owner-v21-001-media-sanitised.probundle');
    $entries = [];
    foreach (pp7ZipListEntries($bundle) as $e) { $entries[$e['name']] = pp7ZipReadEntry($bundle, $e); }
    foreach ($entries as $bytes) { $mine[] = hash('sha256', $bytes); }
    $media = static fn(): int => (int)$db->query('SELECT COUNT(*) FROM `tblSongMedia`')->fetch_row()[0];

    /* First, the ordinary way, so we know this bundle's music does attach. */
    $r = _bulkImport_processProbundle($bundle, 'upload.probundle', $userId);
    $check('the fixture\'s media attaches to a newly imported song', $media() > 0, (string)json_encode($r));
    $title = (string)$db->query('SELECT `Title` FROM `tblSongs` LIMIT 1')->fetch_row()[0];

    /* A song with that title and no words: cannot be compared. It goes in the
       book the file name points at: SDAH for the bundle, else the import book. */
    $reset = static function (string $book = 'SDAH') use ($db, $title): void {
        $db->query('DELETE FROM `tblSongs`');
        _bulkImport_dedupeMode('off');
        _bulkImport_upsertSongbook($db, $book, $book, null);
        _bulkImport_saveSong($db, _bulkImport_assembleSong(['title' => $title, 'components' => []], $book, $book, 50));
        _bulkImport_dedupeMode('skip-title');
    };
    $reset();
    $r = _bulkImport_processProbundle($bundle, 'upload.probundle', $userId);
    $check('the bundle song is left out', ($r['songs_skipped_existing'] ?? 0) === 1 && ($r['songs_created'] ?? -1) === 0, (string)json_encode($r));
    $check('bundle: nothing is attached to a song that could not be compared', $media() === 0, (string)$media());
    $check('bundle: and the report says so', str_contains((string)json_encode($r['warnings'] ?? []), 'could not be compared'), (string)json_encode($r['warnings'] ?? []));

    /* The same through a playlist. */
    $src = (string)file_get_contents($fixtures . '/bussnet-testplaylist.proplaylist');
    $list = [];
    foreach (pp7ZipListEntries($src) as $e) { $list[$e['name']] = pp7ZipReadEntry($src, $e); }
    $proNames = array_values(array_filter(array_keys($list), static fn(string $n): bool => str_ends_with($n, '.pro')));
    $songName = array_values(array_filter(array_keys($entries), static fn(string $n): bool => str_ends_with($n, '.pro')))[0];
    $list[$proNames[0]] = $entries[$songName];
    foreach ($entries as $n => $bytes) {
        if ($n !== $songName) { $list[$n] = $bytes; }
    }
    $tmpZip = (string)tempnam(sys_get_temp_dir(), 'ihymns-t2441-zip-');
    $z = new ZipArchive();
    $z->open($tmpZip, ZipArchive::OVERWRITE);
    foreach ($list as $n => $bytes) { $z->addFromString($n, $bytes); $z->setCompressionName($n, ZipArchive::CM_STORE); }
    $z->close();
    $playlist = (string)file_get_contents($tmpZip);
    unlink($tmpZip);

    $db->query('DELETE FROM `tblSongs`');
    _bulkImport_dedupeMode('off');
    $r = _bulkImport_processProplaylist($userId, $playlist, 'upload.proplaylist');
    $check('playlist: the media attaches to a newly imported song', $media() > 0, (string)json_encode($r));
    $reset('PP7');
    $r = _bulkImport_processProplaylist($userId, $playlist, 'upload.proplaylist');
    $check('the playlist song is left out', ($r['songs_skipped_existing'] ?? 0) >= 1, (string)json_encode($r));
    $check('playlist: nothing is attached to a song that could not be compared', $media() === 0, (string)$media());
    $check('playlist: and the report says so', str_contains((string)json_encode($r['warnings'] ?? []), 'media not attached'), (string)json_encode($r['warnings'] ?? []));
    _bulkImport_dedupeMode('off');

} catch (\Throwable $e) {
    $check('no unexpected error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    try { $admin->query("DROP DATABASE IF EXISTS `{$name}`"); } catch (\Throwable $_) {}
    /* Deepest first; rmdir() leaves any folder that still holds something. */
    foreach (array_reverse(array_values(array_diff($listStore(), $before))) as $path) {
        if (is_dir($path)) { @rmdir($path); }
        elseif (in_array(pathinfo($path, PATHINFO_FILENAME), $mine, true)) { @unlink($path); }
    }
    @unlink($logFile);
}

echo "\n  {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
