<?php

declare(strict_types=1);

/**
 * iHymns — page pictures in the import inbox (#1766 step 3d)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: only real pictures of a sensible size, with hidden details removed, and
 * no record when the disk will not take the file. Pictures are made here. Without
 * IHYMNS_TEST_DSN the storing part prints SKIP: NOT RUN.
 */

require __DIR__ . '/fixtures/import_db.php';
$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');
require_once $web . '/includes/import_inbox_files.php';

$tmp = sys_get_temp_dir() . '/ihymns-import-files-' . getmypid();
mkdir($tmp);
register_shutdown_function(static function () use ($tmp): void {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) { $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname()); }
    rmdir($tmp);
});
$make = static function (string $name, string $bytes) use ($tmp): string { file_put_contents("{$tmp}/{$name}", $bytes); return "{$tmp}/{$name}"; };
$draw = static function (callable $out): string { $i = imagecreatetruecolor(40, 20); ob_start(); $out($i); return (string)ob_get_clean(); };
$jpeg = $draw(static fn($i) => imagejpeg($i));
/* Hidden data: "turn me a quarter", then words standing in for a location. */
$tiff = "MM\x00\x2a\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00\x00\x00\x00\x00INVENTEDLOCATION";
$withData = substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($tiff) + 8) . "Exif\0\0" . $tiff . substr($jpeg, 2);
$huge = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 10000, 5000) . "\x08\x02\x00\x00\x00" . pack('N', 0);

$reason = static fn(string $path): string => importPictureRedraw($path)['body']['reason'] ?? 'accepted';
chk('a GIF is refused', $reason($make('a.jpg', $draw(static fn($i) => imagegif($i)))) === 'wrong_type');
chk('SVG is refused', $reason($make('b.png', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>')) === 'wrong_type');
chk('plain text named .jpg is refused', $reason($make('c.jpg', 'not a picture')) === 'wrong_type');
chk('over 12 MB is refused', $reason($make('d.jpg', $jpeg . str_repeat("\0", IMPORT_PICTURE_MAX_BYTES))) === 'too_large');
ini_set('memory_limit', '-1'); /* so only the limit on dots can be what refuses it */
chk('over 40 million dots is refused before decoding', $reason($make('e.png', $huge)) === 'too_many_pixels');
foreach (['jpg' => $jpeg, 'png' => $draw(static fn($i) => imagepng($i)), 'webp' => $draw(static fn($i) => imagewebp($i))] as $ext => $bytes) {
    $got = importPictureRedraw($make("ok.{$ext}", $bytes));
    chk("{$ext} is accepted", $got['status'] === 200 && $got['body']['ext'] === $ext, json_encode($got['body']['reason'] ?? ''));
}
$clean = importPictureRedraw($make('gps.jpg', $withData))['body'];
chk('hidden location data is gone', str_contains($withData, 'INVENTEDLOCATION') && !str_contains($clean['bytes'], 'INVENTEDLOCATION') && !str_contains($clean['bytes'], 'Exif'));
chk('…and the picture is turned the right way up first', $clean['width'] === 20 && $clean['height'] === 40);
/* A sideways photo needs a second copy in memory to turn it: room for one copy only must refuse, not crash. */
$big = static function (): string { $i = imagecreatetruecolor(3000, 2000); ob_start(); imagejpeg($i); return (string)ob_get_clean(); };
$sideways = $big();
$sideways = $make('side.jpg', substr($sideways, 0, 2) . "\xFF\xE1" . pack('n', strlen($tiff) + 8) . "Exif\0\0" . $tiff . substr($sideways, 2));
ini_set('memory_limit', (string)(memory_get_usage(true) + 3000 * 2000 * 7 + 16 * 1024 * 1024));
chk('a sideways picture too big to turn is refused', $reason($sideways) === 'too_many_pixels');
ini_set('memory_limit', '-1');
chk('the default folder is outside the public folder', importFilesRoot() === dirname($web) . '/uploads/imports');

$db = importTestDb('files');
$db->query("INSERT INTO tblUsers (Username, DisplayName, PasswordHash, Role) VALUES ('curator', 'Curator', 'x', 'admin')");
$uid = (int)$db->insert_id;
$src = (int)importSourceCreate($db, ['kind' => 'images', 'sourceKey' => 'invented-pictures'], $uid)['body']['sourceId'];
$count = static fn(string $t): int => (int)$db->query("SELECT COUNT(*) FROM {$t}")->fetch_row()[0];
$root = "{$tmp}/store";
$photo = $make('page.jpg', $withData);
$store = static fn(array $more = []): array => importFileStore($db, $src, $photo, $uid, $more + ['root' => $root, 'pageNumber' => 3]);

chk('nothing is stored before the check', $store()['body']['reason'] === 'not_checked' && $count('tblImportFiles') === 0 && !is_dir($root));
importCheckRecord($db, $src, 'checked', ['ticked' => true], $uid);
$full = $make('not-a-folder', 'x');
$r = $store(['root' => $full . '/inside']);
chk('a disk that will not take it leaves no row', $r['status'] === 507 && $r['body']['reason'] === 'storage_full' && $count('tblImportFiles') === 0 && $count('tblImportPages') === 0);

$r = $store();
$row = $db->query('SELECT * FROM tblImportFiles')->fetch_assoc();
$file = "{$root}/{$row['StoragePath']}";
chk('it is stored under its own fingerprint', $r['status'] === 200 && $row['StoragePath'] === substr($row['Sha256'], 0, 2) . "/{$row['Sha256']}.jpg"
    && hash_file('sha256', $file) === $row['Sha256'] && (int)$row['SizeBytes'] === filesize($file), json_encode($r));
chk('the upload\'s own fingerprint is kept, and the page points at the picture', $row['UploadSha256'] === hash('sha256', $withData)
    && (int)$db->query('SELECT FileId FROM tblImportPages WHERE PageNumber = 3')->fetch_row()[0] === (int)$row['Id']);
chk('no temporary file is left', glob("{$root}/*/*.tmp") === []);
chk('the same file again adds nothing', $store()['body'] === ['fileId' => (int)$row['Id'], 'alreadyHad' => true] && $count('tblImportFiles') === 1);
unlink($file);
chk('a missing file is put back under the same row', $store()['body']['fileId'] === (int)$row['Id'] && is_file($file) && $count('tblImportFiles') === 1);

importTestDone();
