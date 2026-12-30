<?php

declare(strict_types=1);

/**
 * iHymns — a stored media file is shared, so clean-up must not take it away
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: media files are named after their content, so two songs with the same
 * picture use ONE file. A preview must write nothing, and a failed save or a
 * delete must leave a file that another song still uses.
 *
 * Detail: needs IHYMNS_TEST_DSN (throw-away database from schema.sql); without
 * it prints SKIP: NOT RUN. Files go into the real media folder, so only what
 * this run added is removed. Run: php tests/php/test-import-media-cleanup.php
 */

$repo = dirname(__DIR__, 2);
$inc = $repo . '/appWeb/public_html/includes/';
require __DIR__ . '/fixtures/import_db.php';
require __DIR__ . '/lib/live_http_harness.php';
$_SERVER['SCRIPT_FILENAME'] = 'test';
define('SONG_MEDIA_LOCK_WAIT', 1);
ini_set('error_log', '/dev/null');

$db = importTestDb('mediacleanup');
$GLOBALS['_mysqliConnection'] = $db;
require_once $inc . 'db_mysql.php';
require_once $inc . 'propresenter7_zip.php';
require_once $inc . 'propresenter7_decode.php';
require_once $inc . 'song_importers.php';
require_once $inc . 'SongMediaStorage.php';

$store = SongMediaStorage::fsRoot();
$files = static function () use ($store): array {
    if (!is_dir($store)) { return []; }
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($store, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) { $out[$f->getPathname()] = hash_file('sha256', $f->getPathname()); }
    ksort($out);
    return $out;
};
$atStart = $files();
register_shutdown_function(static function () use ($files, $atStart): void {
    foreach (array_keys(array_diff_key($files(), $atStart)) as $f) { @unlink($f); @rmdir(dirname($f)); }
});

$db->query("INSERT INTO tblSongbooks (Abbreviation, Name) VALUES ('SDAH', 'Test Hymnal')");
$db->query("INSERT INTO tblUsers (Username, DisplayName, PasswordHash, Role) VALUES ('t', 'T', 'x', 'global_admin')");
$uid = (int)$db->insert_id;
$db->query("INSERT INTO tblIlyricsIdSequence (EntityType, Prefix, NextValue) VALUES ('song','ILS',1),('tune','ILT',1),('publisher','ILP',1)
            ON DUPLICATE KEY UPDATE NextValue = NextValue");
/* Both switches on before anything reads them: settings are remembered per process. */
$db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('pp7_media_ingest_enabled','1'), ('pp7_timeline_import_enabled','1')
            ON DUPLICATE KEY UPDATE SettingValue = '1'");

$fixtures = $repo . '/tests/fixtures/propresenter';
$bundle = (string)file_get_contents($fixtures . '/owner-v21-001-media-sanitised.probundle');
$media = static fn(): int => (int)$db->query('SELECT COUNT(*) FROM tblSongMedia')->fetch_row()[0];
$counts = static function () use ($db): array {
    $out = [];
    foreach ($db->query('SHOW TABLES')->fetch_all() as [$t]) {
        $out[$t] = (int)$db->query("SELECT COUNT(*) FROM `{$t}`")->fetch_row()[0];
    }
    return $out;
};
$changed = static function (array $a, array $b): string {
    return implode(', ', array_keys(array_diff_assoc($b, $a)));
};

echo "a preview writes nothing\n";
$rows = $counts(); $disk = $files();
_bulkImport_dryRun(true);
$r = _bulkImport_processProbundle($bundle, 'upload.probundle', $uid);
chk('bundle preview: no table changes', $counts() === $rows, $changed($rows, $counts()));
chk('bundle preview: no file changes', $files() === $disk);
chk('bundle preview: says what would happen', str_contains((string)json_encode($r['warnings']), 'preview only'), (string)json_encode($r['warnings']));
$r = _bulkImport_processProplaylist($uid, (string)file_get_contents($fixtures . '/bussnet-testplaylist.proplaylist'), 'upload.proplaylist');
chk('playlist preview: no table changes', $counts() === $rows, $changed($rows, $counts()));
require_once $inc . 'pp7_timeline.php';
chk('the timeline store does nothing in a preview', pp7TimelineStore($db, 'SDAH-0001', '', ['cues' => [['triggerSeconds' => 1.0]]]) === 0 && $counts() === $rows);
_bulkImport_dryRun(false);

echo "\na file another song uses\n";
_bulkImport_processProbundle($bundle, 'upload.probundle', $uid);
chk('the fixture media is stored for real', $media() > 0);
$shared = $files();
chk('…as a file on disk', array_diff_key($shared, $atStart) !== [] || $db->query("SELECT COUNT(*) FROM tblSongMedia WHERE StoragePath IS NOT NULL")->fetch_row()[0] > 0);
$paths = array_column($db->query('SELECT StoragePath FROM tblSongMedia WHERE StoragePath IS NOT NULL')->fetch_all(MYSQLI_ASSOC), 'StoragePath');
$allThere = static function () use ($paths, $store): bool {
    clearstatcache();
    foreach ($paths as $p) { if (!is_file($store . DIRECTORY_SEPARATOR . $p)) { return false; } }
    return $paths !== [];
};
chk('the shared file is there', $allThere());
$lockFree = static function (string $path) use ($db): bool {
    $st = $db->prepare("SELECT IS_FREE_LOCK(CONCAT('songmedia:', MD5(CONCAT(DATABASE(), ':', ?))))");
    $st->bind_param('s', $path);
    $st->execute();
    return (int)$st->get_result()->fetch_row()[0] === 1;
};
chk('the import gives back every file turn', array_filter($paths, static fn(string $p): bool => !$lockFree($p)) === []);

/* The same media in another book, so the preview sees a new song. */
$preview = static function () use ($bundle, $uid): void {
    _bulkImport_dryRun(true);
    _bulkImport_processProbundle($bundle, 'other name.probundle', $uid);
    _bulkImport_dryRun(false);
};
$preview();
chk('a preview leaves the shared file', $allThere());

/* A real import whose media row cannot be written. */
$db->query("CREATE TRIGGER t_nomedia BEFORE INSERT ON tblSongMedia FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'zzsecret tblSongMedia refused'");
$db->query('UPDATE tblSongMedia SET SongId = SongId');
$before = $media();
$r = _bulkImport_processProbundle($bundle, 'other name.probundle', $uid);
chk('a second song was added', ($r['songs_created'] ?? 0) === 1, (string)json_encode($r));
chk('its media row failed', $media() === $before && str_contains((string)json_encode($r['warnings']), 'could not be imported'), (string)json_encode($r['warnings']));
chk('a failed save leaves the shared file', $allThere());
chk('the warning has no database error text', !preg_match('/zzsecret|tblSongMedia/', (string)json_encode($r)), (string)json_encode($r['warnings']));

/* A new file whose row fails is removed again. */
$png = "\x89PNG\r\n\x1a\n" . hex2bin('0000000d4948445200000001000000010806000000') . random_bytes(24);
$staged = SongMediaStorage::stage($png, 'image', 'png', $db);
$abs = $store . DIRECTORY_SEPARATOR . $staged['path'];
chk('a new file is marked as made by this call', ($staged['created'] ?? null) === true);
$again = SongMediaStorage::stage($png, 'image', 'png', $db);
chk('staging the same bytes again is not', ($again['created'] ?? null) === false);
SongMediaStorage::releaseStaged($db, $again);
$other = ['created' => false] + $staged;
SongMediaStorage::discardStaged($db, $other);
chk('a file this call did not make is kept', is_file($abs));
SongMediaStorage::discardStaged($db, $staged);
clearstatcache();
chk('an unused file this call made is removed', !is_file($abs));
SongMediaStorage::releaseStaged($db, $staged);

echo "\na delete while another upload is between its file and its row\n";
$second = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
$late = SongMediaStorage::stage($png . 'late', 'image', 'png', $db);
$lateAbs = $store . DIRECTORY_SEPARATOR . $late['path'];
$lateRow = ['StorageBackend' => 'filesystem', 'StoragePath' => $late['path']];
$gone = SongMediaStorage::deleteIfUnused($second, $lateRow);
clearstatcache();
chk('the file is kept while the upload holds it', !$gone && is_file($lateAbs));
$refused = false;
try { SongMediaStorage::stage($png . 'late', 'image', 'png', $second); } catch (\RuntimeException $e) { $refused = true; }
chk('a second upload of the same file waits, then says so', $refused);
SongMediaStorage::releaseStaged($db, $late);
chk('once released, the unused file can be removed', SongMediaStorage::deleteIfUnused($second, $lateRow));
chk('…and the delete gives its turn back', $lockFree($late['path']));
$second->close();
$db->query('DROP TRIGGER t_nomedia');

echo "\nthe editor's delete and failed upload\n";
$lhName = DB_NAME . '_web';
$ctx = lh_boot($lhName);
$seed = lh_seed($ctx);
$web = $ctx['db'];
$GLOBALS['_mysqliConnection'] = $db;
$staged = SongMediaStorage::stage($png, 'image', 'png', $db);
SongMediaStorage::releaseStaged($db, $staged);
foreach (['CP-1', 'CP-2'] as $song) {
    $web->query("INSERT INTO tblSongMedia (SongId, Kind, StorageBackend, FileName, MimeType, SizeBytes, Sha256, StoragePath)
                 VALUES ('{$song}', 'image', 'filesystem', 'a.png', 'image/png', " . strlen($png) . ", '{$staged['sha256']}', '" . $web->real_escape_string($staged['path']) . "')");
}
$ids = array_column($web->query('SELECT Id FROM tblSongMedia ORDER BY Id')->fetch_all(MYSQLI_ASSOC), 'Id');
$call = static function (string $action, $body, bool $json) use ($ctx, $seed): array {
    $base = $ctx['servers']['alpha'];
    $ch = curl_init($base . '/manage/editor/api2.php?action=' . $action);
    $headers = ['X-Requested-With: XMLHttpRequest', 'Origin: ' . $base];
    if ($json) { $headers[] = 'Content-Type: application/json'; $body = json_encode($body); }
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_COOKIE => 'ihymns_auth=' . $seed['token'], CURLOPT_TIMEOUT => 30]);
    $raw = (string)curl_exec($ch);
    return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'raw' => $raw];
};
$r = $call('media_delete', ['mediaId' => (int)$ids[0]], true);
clearstatcache();
chk('deleting one of two users keeps the file', $r['status'] === 200 && is_file($abs), $r['status'] . ' ' . $r['raw']);

$web->query("CREATE TRIGGER t_nomedia BEFORE INSERT ON tblSongMedia FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'zzsecret refused'");
$tmp = (string)tempnam(sys_get_temp_dir(), 'ihymns-mc-');
file_put_contents($tmp, $png);
$r = $call('media_upload', ['songId' => 'CP-3', 'kind' => 'image', 'file' => new CURLFile($tmp, 'image/png', 'a.png')], false);
unlink($tmp);
clearstatcache();
chk('a failed upload keeps the file another song uses', $r['status'] >= 400 && is_file($abs), $r['status'] . ' ' . $r['raw']);
chk('…and the reply does not show the database error as its message', (json_decode($r['raw'], true)['error'] ?? '') === 'Upload failed.', $r['raw']);
$web->query('DROP TRIGGER t_nomedia');

$r = $call('media_delete', ['mediaId' => (int)$ids[1]], true);
clearstatcache();
chk('deleting the last user removes the file', $r['status'] === 200 && !is_file($abs), $r['status'] . ' ' . $r['raw']);
lh_stop($ctx);

importTestDone();
