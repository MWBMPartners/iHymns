<?php

declare(strict_types=1);

/**
 * tests/php/test-pp7-import-filing.php — where a ProPresenter 7 import puts a
 * song, and what its report says about files from the other computer.
 *
 * ELI5: a file called "001 (SDAH) - Something.pro" belongs in the SDAH book if
 * we have one; "[Video]" in a file name is not a songbook; and the report must
 * not show folders from the computer the file was made on.
 *
 * Detail: runs the real importers against a throwaway MariaDB/MySQL database
 * built from appWeb/.sql/schema.sql. The song bytes are the committed, real
 * ProPresenter fixtures; only the file NAMES given to the importer are made up
 * here (their pattern is the one ProPresenter users' files really have).
 *
 * Database: IHYMNS_TEST_DSN="host=127.0.0.1;port=3306;user=root;pass=".
 * Without it the file SKIPs (a gap, not a pass).
 *
 * @see appWeb/public_html/includes/song_importers.php _bulkImport_pp7ChooseBook()
 */

$repoRoot = dirname(__DIR__, 2);
$fixtures = $repoRoot . '/tests/fixtures/propresenter';
$passed = 0;
$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$passed, &$failed): void {
    if ($ok) { $passed++; echo "  PASS  {$label}\n"; }
    else     { $failed++; echo "  FAIL  {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
};
echo "tests/php/test-pp7-import-filing.php — PP7 import filing and file paths\n";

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
$name = 'ihymns_t2296_filing_' . getmypid();
$admin->query("DROP DATABASE IF EXISTS `{$name}`");
$admin->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$admin->select_db($name);
$logFile = (string)tempnam(sys_get_temp_dir(), 'ihymns-t2296-');
ini_set('error_log', $logFile);
$tmpZip = null;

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

    $books = static function () use ($db): array {
        $out = [];
        $r = $db->query('SELECT `Abbreviation` FROM `tblSongbooks`');
        while ($row = $r->fetch_row()) { $out[] = (string)$row[0]; }
        return $out;
    };
    /* schema.sql seeds a book of its own, so compare with what is there now. */
    $start = $books();
    $pro = (string)file_get_contents($fixtures . '/owner-v21-002-sdah-sanitised.pro');
    $pro2 = (string)file_get_contents($fixtures . '/bussnet-doxology.pro');

    /* -- a name that carries an EXISTING book and a free number -- */
    $r = _bulkImport_processPro7($pro, '002 (SDAH) - A Title.pro');
    $check('"002 (SDAH) - …" files into the existing SDAH book', ($r['songbook_abbr'] ?? '') === 'SDAH', json_encode($r));
    $check('…with the number from the file name', ($r['number'] ?? 0) === 2 && ($r['song_id'] ?? '') === 'SDAH-0002');
    $check('…and no new songbook is made', ($r['songbooks_created'] ?? null) === [] && $books() === $start);

    /* -- the same number again: we do not decide what "the same song" means here;
          nothing in SDAH changes and the song is kept in the import book. -- */
    $before = (int)$db->query("SELECT COUNT(*) FROM `tblSongs` WHERE `SongbookAbbr` = 'SDAH'")->fetch_row()[0];
    $r = _bulkImport_processPro7($pro2, '002 (SDAH) - Another Title.pro');
    $after = (int)$db->query("SELECT COUNT(*) FROM `tblSongs` WHERE `SongbookAbbr` = 'SDAH'")->fetch_row()[0];
    $check('a number already used in SDAH: SDAH is left alone', $before === $after && ($r['songbook_abbr'] ?? '') === 'PP7', json_encode($r));
    $check('…the song is still imported, and the report says why',
        ($r['songs_created'] ?? 0) === 1
        && count(array_filter($r['warnings'], static fn(string $w): bool => str_contains($w, 'SDAH') && str_contains($w, 'number 2'))) === 1,
        json_encode($r['warnings']));

    /* -- a book that does not exist, and a bracketed word -- */
    $r = _bulkImport_processPro7($pro2, '005 (NOPE) - A Title.pro');
    $check('a book we do not have is never created from the name', ($r['songbook_abbr'] ?? '') === 'PP7' && !in_array('NOPE', $books(), true));
    $r = _bulkImport_processPro7($pro2, 'A Title [Video].pro');
    $check('"[Video]" never makes a songbook', ($r['songbook_abbr'] ?? '') === 'PP7' && !in_array('VIDEO', $books(), true), implode(',', $books()));
    $r = _bulkImport_processPro7($pro2, 'A Title [SDAH].pro');
    $check('a bracketed word that IS a book still files there', ($r['songbook_abbr'] ?? '') === 'SDAH');
    $r = _bulkImport_processPro7($pro2, 'Doxology');
    $check('a bare file name never becomes a book', ($r['songbook_abbr'] ?? '') === 'PP7' && !in_array('DOXOLOGY', $books(), true));

    $r = _bulkImport_processPro7($pro, 'Upload.pro', true);
    $text = (string)json_encode($r, JSON_UNESCAPED_SLASHES);
    $check('a bare .pro upload answers without the other computer\'s folder paths',
        !str_contains($text, '/Users/') && !str_contains($text, 'CloudStorage') && str_contains($text, 'not embedded'), $text);

    /* -- the real bundle: its media entry carries a full folder path -- */
    $bundle = (string)file_get_contents($fixtures . '/owner-v21-001-media-sanitised.probundle');
    $rawEntries = array_column(pp7ZipListEntries($bundle), 'name');
    $pathEntries = array_values(array_filter($rawEntries, static fn(string $n): bool => substr_count($n, '/') > 2));
    $check('the fixture really does carry a folder path', $pathEntries !== []);
    $r = _bulkImport_processProbundle($bundle, 'upload.probundle');
    $text = (string)json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $check('bundle import files the inner "001 (SDAH) - …" song into SDAH', in_array('SDAH', $r['songbooks_existing'] ?? [], true), $text);
    $check('bundle report shows no folder path', !str_contains($text, '/Users/') && !str_contains($text, 'CloudStorage'), $text);
    $check('bundle report still names the media file',
        ($r['media_files'] ?? []) === [basename($pathEntries[0])], json_encode($r['media_files'] ?? null));

    /* -- a playlist and a bundle holding a .pro and a media file under folders -- */
    $mini = static function (array $entries) use (&$tmpZip): string {
        $tmpZip = (string)tempnam(sys_get_temp_dir(), 'ihymns-t2296-zip-');
        $z = new ZipArchive();
        $z->open($tmpZip, ZipArchive::OVERWRITE);
        foreach ($entries as $n => $bytes) { $z->addFromString($n, $bytes); $z->setCompressionName($n, ZipArchive::CM_STORE); }
        $z->close();
        $out = (string)file_get_contents($tmpZip);
        unlink($tmpZip);
        return $out;
    };
    $deep = 'Users/somebody/Library/Secret Folder/';
    $r = _bulkImport_processProbundle($mini([
        $deep . 'Song One.pro' => $pro2,
        $deep . 'picture.png'  => 'x',
        $deep . 'Broken.pro'   => 'not a presentation',
    ]), 'upload.probundle');
    $text = (string)json_encode($r, JSON_UNESCAPED_SLASHES);
    $check('a .pro under folders: warnings and errors name the file only',
        !str_contains($text, 'Secret Folder') && str_contains($text, 'Broken.pro'), $text);

    $src = (string)file_get_contents($fixtures . '/bussnet-testplaylist.proplaylist');
    $entries = [];
    foreach (pp7ZipListEntries($src) as $e) { $entries[$e['name']] = pp7ZipReadEntry($src, $e); }
    $entries[$deep . 'picture.png'] = 'x';
    $r = _bulkImport_processProplaylist($userId, $mini($entries), 'upload.proplaylist');
    $text = (string)json_encode($r, JSON_UNESCAPED_SLASHES);
    $check('playlist report names media files only, not their folders',
        ($r['ok'] ?? false) === true && !str_contains($text, 'Secret Folder') && in_array('picture.png', $r['media_files'] ?? [], true), $text);

    /* -- "skip existing by title" on: the same file again and again stays ONE song -- */
    _bulkImport_dedupeMode('skip-title');
    $total = static fn(): int => (int)$db->query('SELECT COUNT(*) FROM `tblSongs`')->fetch_row()[0];
    $run = static function (string $bytes, string $file) use ($total): string {
        $r = _bulkImport_processPro7($bytes, $file);
        return ($r['songbook_abbr'] ?? '?') . ':' . ($r['songs_created'] ?? '?') . ':' . ($r['songs_skipped_existing'] ?? '?') . ':' . $total();
    };
    $three = static fn(string $bytes, string $file): string => $run($bytes, $file) . ' ' . $run($bytes, $file) . ' ' . $run($bytes, $file);

    $db->query('DELETE FROM `tblSongs`');
    $got = $three($pro, '002 (SDAH) - A Title.pro');
    $check('skip by title, number free at first: three runs make one song', $got === 'SDAH:1:0:1 SDAH:0:1:1 SDAH:0:1:1', $got);

    $db->query('DELETE FROM `tblSongs`');
    _bulkImport_processPro7($pro2, '002 (SDAH) - Another Title.pro');   /* somebody else holds number 2 */
    $got = $three($pro, '002 (SDAH) - A Title.pro');
    $check('skip by title, number held by another song: three runs add one song', $got === 'PP7:1:0:2 PP7:0:1:2 PP7:0:1:2', $got);

    $db->query("DELETE FROM `tblSongs` WHERE `SongbookAbbr` = 'SDAH'");   /* number 2 is free again */
    $got = $run($pro, '002 (SDAH) - A Title.pro');
    $check('…and once that number is free, the song already in the import book is still skipped', $got === 'PP7:0:1:1', $got);

    /* -- a title only nearly the same is a different song: keep both -- */
    $title = static fn(): string => (string)$db->query('SELECT `Title` FROM `tblSongs` LIMIT 1')->fetch_row()[0];
    $rename = static function (string $to) use ($db): void {
        $db->query("UPDATE `tblSongs` SET `Title` = '" . $db->real_escape_string($to) . "'");
    };
    $db->query('DELETE FROM `tblSongs`');
    _bulkImport_processPro7($pro2, 'Upload.pro');
    $nearly = mb_substr($title(), 0, -1) . 'q';   /* one letter different */
    $rename($nearly);
    $got = $run($pro2, '007 (SDAH) - A Title.pro');
    $check('a nearly-same title in the import book does not skip a song named for SDAH', $got === 'SDAH:1:0:2', $got);

    $db->query('DELETE FROM `tblSongs`');
    _bulkImport_processPro7($pro, '007 (SDAH) - Holder.pro');          /* holds number 7 */
    _bulkImport_processPro7($pro2, 'Upload.pro');
    $db->query("UPDATE `tblSongs` SET `Title` = '" . $db->real_escape_string($nearly) . "' WHERE `SongbookAbbr` = 'PP7'");
    $got = $run($pro2, '007 (SDAH) - A Title.pro');
    $check('…nor when the number is taken and the song goes to the import book', $got === 'PP7:1:0:3', $got);

    $db->query('DELETE FROM `tblSongs`');
    _bulkImport_processPro7($pro2, '007 (SDAH) - A Title.pro');
    $rename($nearly);
    $got = $run($pro2, '007 (SDAH) - A Title.pro');
    $check('…nor does a nearly-same title in SDAH when the number is taken', $got === 'PP7:1:0:2', $got);
    _bulkImport_dedupeMode('off');

} catch (\Throwable $e) {
    $check('no unexpected error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    try { $admin->query("DROP DATABASE IF EXISTS `{$name}`"); } catch (\Throwable $_) {}
    @unlink($logFile);
}

echo "\n  {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
