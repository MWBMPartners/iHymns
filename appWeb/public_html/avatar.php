<?php

declare(strict_types=1);

/**
 * iHymns — Uploaded avatar photo endpoint (#2300 W11)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * The ONE place a person's uploaded photo is served from. Every page shows it as a plain
 * `<img src="/avatar?id=<random id>">`; nothing ever puts the stored bytes into a page.
 * Modelled on `org-logo.php` (a standalone image endpoint reached through an extensionless
 * address, because a literal `/avatar.php` request is refused by .htaccess).
 *
 * REQUEST:
 *   GET /avatar?id=<32 lowercase hex characters>
 *
 * OUTPUT:
 *   200/304  the picture (always a 512 pixel JPEG made by userAvatarPhotoProcess()), with
 *            `nosniff`, a sandboxing CSP and a day of caching (the id changes on every new upload).
 *   400/404  no body. A malformed id, an unknown id, a removed photo and an install that has
 *            not run the migration are DELIBERATELY indistinguishable (404), so nobody can probe.
 *   503      the database is unreachable.
 *
 * ACCESS: anonymous, like `org-logo.php`. The address is a random id that is shown only where
 * the person is shown, never the account number.
 *
 * @see appWeb/public_html/includes/avatar.php  userAvatarPhotoFetchServeRow(), the ONE read
 * @see appWeb/public_html/org-logo.php          the endpoint this mirrors
 */

/* First: record this request (#2497). */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'request_log_start.php';
requestLogStart('avatar');

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'read_rate_limit.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'avatar.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'search_visibility.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'activity_log.php';
installGlobalActivityLogHandlers('avatar');
searchVisibilityEmitNoindexHeader();

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

/** End the request with a status and no body; the <img> then shows its fallback. */
function _avatarFail(int $status): never
{
    http_response_code($status);
    exit;
}

try {
    enforceReadRateLimitKeyed('avatar', 600);
} catch (\Throwable $e) {
    // fail-open: the limiter must never break the picture
}

$id = isset($_GET['id']) ? (string)$_GET['id'] : '';
if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
    _avatarFail(400);
}

try {
    $db = getDbMysqli();
} catch (\Throwable $e) {
    _avatarFail(503);
}
if (!userAvatarPhotoTableReady($db)) {
    _avatarFail(404);
}
try {
    $row = userAvatarPhotoFetchServeRow($db, $id);
} catch (\Throwable $e) {
    _avatarFail(503);
}
if ($row === null) {
    _avatarFail(404);
}

$mime = (string)$row['ContentType'];
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
    _avatarFail(404); // never serve a type we did not write
}
$etag = '"' . (string)$row['Sha256'] . '"';
header('ETag: ' . $etag);
$ifNoneMatch = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
if ($ifNoneMatch !== '' && ($ifNoneMatch === '*' || $ifNoneMatch === $etag)) {
    http_response_code(304);
    exit;
}

header('Content-Type: ' . $mime);
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Content-Disposition: inline; filename="avatar.jpg"');
/* The id is new for every upload, so the bytes behind one address never change; a day (not a year) keeps an
   administrator's removal from lingering in other people's browsers for long. */
header('Cache-Control: public, max-age=86400, immutable');
header('Content-Length: ' . strlen((string)$row['ImageData']));
echo $row['ImageData'];
