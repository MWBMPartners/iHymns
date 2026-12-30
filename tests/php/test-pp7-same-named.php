<?php

declare(strict_types=1);

/**
 * iHymns — same-named presentations in a playlist are never guessed (D-196)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: a playlist says "play Song One", but the upload holds two files with that
 * name. We cannot know which one was meant, so the set list gets a placeholder,
 * a warning names the files, and nothing is attached. Both files still import.
 *
 * Detail: needs IHYMNS_TEST_DSN (throw-away database); without it prints SKIP:
 * NOT RUN. Run: php tests/php/test-pp7-same-named.php
 */

$repo = dirname(__DIR__, 2);
$inc = $repo . '/appWeb/public_html/includes/';
require __DIR__ . '/fixtures/import_db.php';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');

$db = importTestDb('samenamed');
$GLOBALS['_mysqliConnection'] = $db;
require_once $inc . 'db_mysql.php';
require_once $inc . 'propresenter7_zip.php';
require_once $inc . 'propresenter7_decode.php';
require_once $inc . 'propresenter7_playlist.php';
require_once $inc . 'song_importers.php';
require_once $inc . 'SongMediaStorage.php';

$files = static function (): array {
    $store = SongMediaStorage::fsRoot();
    if (!is_dir($store)) { return []; }
    $out = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($store, FilesystemIterator::SKIP_DOTS)) as $f) { $out[] = $f->getPathname(); }
    return $out;
};
$atStart = $files();
register_shutdown_function(static function () use ($files, $atStart): void {
    foreach (array_diff($files(), $atStart) as $f) { @unlink($f); @rmdir(dirname($f)); }
});

$db->query("INSERT INTO tblUsers (Username, DisplayName, PasswordHash, Role) VALUES ('t', 'T', 'x', 'global_admin')");
$uid = (int)$db->insert_id;
$db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('pp7_media_ingest_enabled','1') ON DUPLICATE KEY UPDATE SettingValue = '1'");

$fx = $repo . '/tests/fixtures/propresenter';
$read = static function (string $file) use ($fx): array {
    $bytes = (string)file_get_contents($fx . '/' . $file);
    $out = [];
    foreach (pp7ZipListEntries($bytes) as $e) { $out[$e['name']] = pp7ZipReadEntry($bytes, $e); }
    return $out;
};
$list = $read('bussnet-testplaylist.proplaylist');
$bundle = $read('owner-v21-001-media-sanitised.probundle');
$withMedia = $bundle[array_values(array_filter(array_keys($bundle), static fn(string $n): bool => str_ends_with($n, '.pro')))[0]];
$media = array_filter($bundle, static fn(string $n): bool => !str_ends_with($n, '.pro'), ARRAY_FILTER_USE_KEY);
$plain = (string)file_get_contents($fx . '/bussnet-test.pro');
$other = array_diff_key($list, ['Embedded Song One.pro' => 1]);

/* $renames puts one name in place of another of the same length, to make two
   entries with identical full names (ZipArchive itself will not). */
$zip = static function (array $entries, array $renames = []): string {
    $tmp = (string)tempnam(sys_get_temp_dir(), 'ihymns-sn-');
    $z = new ZipArchive();
    $z->open($tmp, ZipArchive::OVERWRITE);
    foreach ($entries as $n => $b) { $z->addFromString($n, $b); $z->setCompressionName($n, ZipArchive::CM_STORE); }
    $z->close();
    $out = strtr((string)file_get_contents($tmp), $renames);
    unlink($tmp);
    return $out;
};

$cases = [
    'different folders' => $zip(['A/Embedded Song One.pro' => $withMedia, 'B/Embedded Song One.pro' => $plain] + $other + $media),
    'different capitals' => $zip(['Embedded Song One.pro' => $withMedia, 'old/EMBEDDED song one.pro' => $plain] + $other + $media),
    'identical full names' => $zip(['Embedded Song One.pro' => $withMedia, 'Embedded Song 0ne.pro' => $plain] + $other + $media,
        ['Embedded Song 0ne.pro' => 'Embedded Song One.pro']),
];

foreach ($cases as $case => $bytes) {
    echo "\n{$case}\n";
    $db->query('DELETE FROM tblUserSetlists');
    $db->query('DELETE FROM tblSongs');
    $db->query('DELETE FROM tblSongMedia');
    $r = _bulkImport_processProplaylist($uid, $bytes, 'upload.proplaylist');
    $said = (string)json_encode($r['warnings'] ?? []);
    $row = $db->query('SELECT SongsJson, SlotsJson FROM tblUserSetlists')->fetch_assoc();
    $ids = array_column(json_decode((string)($row['SongsJson'] ?? '[]'), true) ?: [], 'id');
    $labels = array_column(json_decode((string)($row['SlotsJson'] ?? '{}'), true)['slots'] ?? [], 'label');
    $titles = array_column($db->query('SELECT SongId, Title FROM tblSongs')->fetch_all(MYSQLI_ASSOC), 'Title', 'SongId');
    chk("{$case}: both same-named files import as songs, plus the other one", count($titles) === 3, (string)json_encode([$titles, $r]));
    chk("{$case}: only the other song is in the set list", count($ids) === 1, (string)json_encode([$ids, $titles]));
    chk("{$case}: the slot is a placeholder", in_array('Embedded Song One', $labels, true), (string)json_encode($labels));
    chk("{$case}: the warning names the files", str_contains($said, 'share the name') && stripos($said, 'Embedded Song One.pro') !== false, $said);
    chk("{$case}: no media is attached", (int)$db->query('SELECT COUNT(*) FROM tblSongMedia')->fetch_row()[0] === 0);
    chk("{$case}: the match helper does not pick one",
        _bulkImport_proplaylistMatchEntry(['absoluteString' => 'file:///x/Embedded%20Song%20One.pro', 'localRoot' => null, 'localPath' => null],
            pp7ReadPlaylistBundle($bytes)['proEntries']) === null);
}

importTestDone();
