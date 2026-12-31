<?php

declare(strict_types=1);

/**
 * iHymns — Admin: one stored page picture from the book import inbox (#1766, step 5)
 *
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: the review screen shows a picture of the page beside the words. The pictures are kept
 * outside the public folder, so this hands one to somebody who may import books, and to nobody
 * else.
 *
 * DETAILED: GET `/manage/import-file?id=N`. The same gate as the Import a book page
 * (import_scanned_books, D-172), but a refusal is 403 with no body because this answers a picture
 * request, not a page. importFileServeRow() checks the path, the type and that the Archive book is
 * still open (D-166); anything it will not give is 404 with no body.
 * Plan: docs/plans/book-import-screens-1766.md section 6.2.
 *
 * @see https://github.com/MWBMPartners/iHymns/issues/1766
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';

$currentUser = isAuthenticated() ? getCurrentUser() : null;
if (!$currentUser || !userHasEntitlement('import_scanned_books', $currentUser['role'])) {
    http_response_code(403);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit;
}
$id = 0;
if (is_string($_GET['id'] ?? null) && ctype_digit($_GET['id'])) {
    $id = (int)$_GET['id'];
}

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'import_inbox_files.php';

$picture = null;
try {
    $picture = importFileServeRow(getDbMysqli(), $id);
} catch (\Throwable $e) {
    error_log('[import inbox] picture: ' . $e->getMessage());
}
if ($picture === null) {
    http_response_code(404);
    exit;
}
header('Content-Type: ' . $picture['mime']);
header('Content-Length: ' . $picture['size']);
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Cache-Control: private, max-age=600');
header('Content-Disposition: inline');
readfile($picture['path']);
