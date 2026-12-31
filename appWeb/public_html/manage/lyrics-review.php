<?php

declare(strict_types=1);

/**
 * iHymns — Admin: Proposed corrections (#1766, step 5b)
 *
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: corrections to songs we already have wait here until an administrator approves or
 * refuses them. `?entry=ID` shows one, with the words now beside the proposed words.
 *
 * DETAILED: the page only holds the containers; js/modules/lyrics-review.js does the rest through
 * /api (`admin_lyrics_queue*`). Gate: `review_lyrics_queue` (D-172, D-185), the same as the menu
 * link and the API; the shared functions check the person again.
 *
 * @see https://github.com/MWBMPartners/iHymns/issues/1766
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';

adminRequireSignedIn();
$currentUser = getCurrentUser();
$role = null;
if ($currentUser) {
    $role = $currentUser['role'];
}
if (!$currentUser || !userHasEntitlement('review_lyrics_queue', $role)) {
    adminDenyEntitlement('review_lyrics_queue');
}
$activePage = 'lyrics-review';

$entry = 0;
if (is_string($_GET['entry'] ?? null) && ctype_digit($_GET['entry'])) {
    $entry = (int)$_GET['entry'];
}

$script = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'lyrics-review.js';

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Proposed corrections — iHymns Admin</title>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-libs.php'; ?>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-favicon.php'; ?>
</head>
<body>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-nav.php'; ?>

    <div class="container-admin py-4" id="lyrics-review" data-entry="<?= (int)$entry ?>">
        <h1 class="h4 mb-1"><i class="bi bi-chat-square-text me-2" aria-hidden="true"></i>Proposed corrections</h1>
        <p class="text-secondary small mb-3">A song changes only when a correction is approved.</p>
        <noscript><p class="alert alert-warning">This page needs JavaScript.</p></noscript>
        <div id="lr-status" class="alert alert-info" role="status" tabindex="-1" hidden></div>
        <div id="lr-body"></div>
    </div>

    <script type="module" src="/js/modules/lyrics-review.js?v=<?= (int)filemtime($script) ?>"></script>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-footer.php'; ?>
</body>
</html>
