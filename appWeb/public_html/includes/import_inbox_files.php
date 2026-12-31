<?php

declare(strict_types=1);

/**
 * iHymns — the book import inbox: page pictures (#1766 step 3d)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: a picture of a page is checked, drawn afresh (which throws away hidden
 * details such as where a phone was), and kept outside the public folder under a
 * name made from its own contents.
 *
 * JPEG, PNG and WebP only; no SVG. Size and pixel count are checked BEFORE the
 * picture is decoded. A stored picture is handed out only through importFileServeRow(). Nothing here removes files.
 *
 * Plan: docs/plans/book-import-inbox-1766.md section 4.5.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_inbox.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'php_limits.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'ia_client.php'; /* iaMayShowSaved() */

const IMPORT_PICTURE_MAX_BYTES  = 12 * 1024 * 1024;
const IMPORT_PICTURE_MAX_PIXELS = 40000000;
/* Type => [mime, ending] */
const IMPORT_PICTURE_TYPES = [
    IMAGETYPE_JPEG => ['image/jpeg', 'jpg'],
    IMAGETYPE_PNG  => ['image/png', 'png'],
    IMAGETYPE_WEBP => ['image/webp', 'webp'],
];

/** appWeb/uploads/imports, worked out as SongMediaStorage::fsRoot() does: outside the public folder. */
function importFilesRoot(): string
{
    return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'imports';
}

/**
 * ELI5: check a picture and draw it again.
 *
 * @return array{status:int, body:array<string,mixed>} 200 carries bytes, mime, ext, width, height
 */
function importPictureRedraw(string $path): array
{
    $size = is_file($path) ? filesize($path) : false;
    if ($size === false || $size === 0) { return importRefusal(400, 'empty_file', 'That file is empty.'); }
    if ($size > IMPORT_PICTURE_MAX_BYTES) { return importRefusal(413, 'too_large', 'That picture is larger than 12 MB.'); }

    /* The type and size come from the bytes, never the file's name. This reads the header only. */
    $info = @getimagesize($path);
    $type = is_array($info) ? (int)($info[2] ?? 0) : 0;
    if (!isset(IMPORT_PICTURE_TYPES[$type])) { return importRefusal(415, 'wrong_type', 'Only JPEG, PNG and WebP pictures are accepted.'); }
    $w = (int)$info[0];
    $h = (int)$info[1];
    if ($w < 1 || $h < 1 || $w * $h > IMPORT_PICTURE_MAX_PIXELS) {
        return importRefusal(413, 'too_many_pixels', 'That picture has more than 40 million dots.');
    }
    /* A phone photo says "which way up" in the hidden data the redraw drops. Read
       it now: turning needs a second copy of the picture in memory. */
    $angle = 0;
    if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data($path);
        $angle = [3 => 180, 6 => -90, 8 => 90][is_array($exif) ? (int)($exif['Orientation'] ?? 1) : 1] ?? 0;
    }
    $limit = phpMemoryLimitBytes();
    if ($limit > 0 && memory_get_usage(true) + $w * $h * 5 * ($angle === 0 ? 1 : 2) + 16 * 1024 * 1024 > $limit) {
        return importRefusal(413, 'too_many_pixels', 'That picture is too large for this site to process.');
    }

    $invalid = importRefusal(422, 'invalid_picture', 'That file is not a readable picture.');
    $data = @file_get_contents($path);
    $img = is_string($data) ? @imagecreatefromstring($data) : false;
    unset($data);
    if ($img === false) { return $invalid; }

    if ($angle !== 0 && ($turned = @imagerotate($img, $angle, 0)) !== false) { $img = $turned; }
    if ($type !== IMAGETYPE_JPEG) { imagepalettetotruecolor($img); imagesavealpha($img, true); }

    ob_start();
    $ok = match ($type) {
        IMAGETYPE_JPEG => imagejpeg($img, null, 90),
        IMAGETYPE_PNG  => imagepng($img),
        default        => imagewebp($img, null, 90),
    };
    $bytes = (string)ob_get_clean();
    if (!$ok || $bytes === '') { return $invalid; }
    return importAnswer(200, ['bytes' => $bytes, 'mime' => IMPORT_PICTURE_TYPES[$type][0], 'ext' => IMPORT_PICTURE_TYPES[$type][1],
        'width' => imagesx($img), 'height' => imagesy($img)]);
}

/** Write under a temporary name, check the fingerprint, then rename. False when the disk would not take it. */
function _importWriteFile(string $target, string $bytes, string $sha): bool
{
    $dir = dirname($target);
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) { return false; }
    $tmp = $target . '.' . bin2hex(random_bytes(6)) . '.tmp';
    $ok = @file_put_contents($tmp, $bytes) === strlen($bytes) && @hash_file('sha256', $tmp) === $sha && @rename($tmp, $target);
    if (!$ok && is_file($tmp)) { @unlink($tmp); }
    return $ok;
}

/**
 * ELI5: keep one page picture for a source. Sending the same file again does nothing new.
 *
 * @param array{pageNumber?:?int,root?:string} $options `root` is for tests
 */
function importFileStore(\mysqli $db, int $sourceId, string $path, int $userId, array $options = []): array
{
    if (!importInboxReady($db)) { return importNotReady(); }
    $root = (string)($options['root'] ?? importFilesRoot());
    $pageNumber = isset($options['pageNumber']) && (int)$options['pageNumber'] > 0 ? (int)$options['pageNumber'] : null;

    return importTransaction($db, static function () use ($db, $sourceId, $path, $userId, $root, $pageNumber): array {
        if (!importSourceIsOpen($db, $sourceId)) {
            return importRefusal(409, 'not_checked', 'Nothing can be stored until the book has been checked.');
        }
        /* Refuse an oversized file before reading all of it for its fingerprint. */
        if (!is_file($path) || filesize($path) > IMPORT_PICTURE_MAX_BYTES) { return importPictureRedraw($path); }
        $upload = (string)hash_file('sha256', $path);

        $s = $db->prepare("SELECT `Id`, `StoragePath` FROM `tblImportFiles` WHERE `SourceId` = ? AND `Kind` = 'page_picture' AND `UploadSha256` = ? FOR UPDATE");
        $s->bind_param('is', $sourceId, $upload);
        $s->execute();
        $have = $s->get_result()->fetch_assoc();
        $s->close();

        $already = $have !== null && is_file($root . '/' . $have['StoragePath']);
        if ($already) {
            $fileId = (int)$have['Id'];
        } else {
            $drawn = importPictureRedraw($path);
            if ($drawn['status'] !== 200) { return $drawn; }
            ['bytes' => $bytes, 'mime' => $mime, 'ext' => $ext, 'width' => $w, 'height' => $h] = $drawn['body'];
            $sha = hash('sha256', $bytes);
            $relative = substr($sha, 0, 2) . '/' . $sha . '.' . $ext;
            if (!_importWriteFile($root . '/' . $relative, $bytes, $sha)) {
                return importRefusal(507, 'storage_full', 'The site could not save the picture. It may be out of disk space.');
            }
            $size = strlen($bytes);
            $s = $db->prepare("INSERT INTO `tblImportFiles` (`SourceId`, `Kind`, `UploadSha256`, `Sha256`, `StoragePath`, `MimeType`, `SizeBytes`, `Width`, `Height`, `AddedBy`)
                VALUES (?, 'page_picture', ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE `Id` = LAST_INSERT_ID(`Id`), `Sha256` = VALUES(`Sha256`), `StoragePath` = VALUES(`StoragePath`), `SizeBytes` = VALUES(`SizeBytes`)");
            $s->bind_param('issssiiii', $sourceId, $upload, $sha, $relative, $mime, $size, $w, $h, $userId);
            $s->execute();
            $fileId = (int)$db->insert_id;
            $s->close();
        }
        if ($pageNumber !== null) {
            $s = $db->prepare('INSERT INTO `tblImportPages` (`SourceId`, `PageNumber`, `FileId`) VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE `FileId` = VALUES(`FileId`)');
            $s->bind_param('iii', $sourceId, $pageNumber, $fileId);
            $s->execute();
            $s->close();
        }
        return importAnswer(200, ['fileId' => $fileId, 'alreadyHad' => $already]);
    });
}

/**
 * ELI5: where a stored picture is, if it may be shown now. Null for anything else.
 *
 * DETAILED: the path must really be inside the pictures folder, the type must be a picture type,
 * and an Archive book must still be open (an answer up to 10 minutes old is used, D-166 as read in
 * docs/plans/book-import-screens-1766.md section 3).
 *
 * @return array{path:string,mime:string,size:int}|null
 */
function importFileServeRow(\mysqli $db, int $fileId, ?string $root = null): ?array
{
    if ($fileId < 1 || !importInboxReady($db)) { return null; }
    $s = $db->prepare("SELECT f.`StoragePath`, f.`MimeType`, s.`Kind`, s.`SourceKey` FROM `tblImportFiles` f
        JOIN `tblImportSources` s ON s.`Id` = f.`SourceId` WHERE f.`Id` = ? AND f.`Kind` = 'page_picture'");
    $s->bind_param('i', $fileId);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    if (!$row || !in_array($row['MimeType'], array_column(IMPORT_PICTURE_TYPES, 0), true)) { return null; }
    $base = realpath($root === null ? importFilesRoot() : $root);
    $path = $base === false ? false : realpath($base . DIRECTORY_SEPARATOR . $row['StoragePath']);
    if ($path === false || !str_starts_with($path, $base . DIRECTORY_SEPARATOR) || !is_file($path)) { return null; }
    if ($row['Kind'] === 'ia' && iaMayShowSaved($db, (string)$row['SourceKey'], IMPORT_OPEN_CHECK_REUSE) !== null) { return null; }
    return ['path' => $path, 'mime' => (string)$row['MimeType'], 'size' => (int)filesize($path)];
}
