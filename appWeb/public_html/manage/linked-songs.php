<?php

declare(strict_types=1);

/**
 * iHymns — Admin: Linked songs (#2441, plan steps 12b to 13)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the same hymn can be in several songbooks. This page shows one set of those linked
 * copies side by side: what differs, whether the words and music are the same, and which
 * differences are meant to be there. `?song=ID` opens a set; `&source=ID` picks the copy to
 * compare against. A set can be joined with another. With no `song`, the page lists the linked
 * songs that are out of step.
 *
 * DETAILED: a thin page — gate, navigation, headings and empty containers. All data comes from
 * /api and the screen is js/modules/linked-songs.js. Gate: edit_songs, the SAME entitlement the
 * nav entry and the compare actions use (#1587). Copying details and undoing it need
 * bulk_edit_songs; without that permission the page says it is compare only. Confirming a copy as
 * out of copyright needs confirm_public_domain; without it that part is not shown.
 * Plan: docs/plans/linked-details-screens-2441.md.
 *
 * @see https://github.com/MWBMPartners/iHymns/issues/2441
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';

adminRequireSignedIn();
$currentUser = getCurrentUser();
$role        = $currentUser['role'] ?? null;
if (!$currentUser || !userHasEntitlement('edit_songs', $role)) {
    adminDenyEntitlement('edit_songs');
}
$canCopy  = userHasEntitlement('bulk_edit_songs', $role);
$canSetup = userHasEntitlement('run_db_install', $role);
$canConfirm = userHasEntitlement('confirm_public_domain', $role);
$activePage = 'linked-songs';

$h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$song   = is_string($_GET['song'] ?? null) ? trim($_GET['song']) : '';
$source = is_string($_GET['source'] ?? null) ? trim($_GET['source']) : '';
$modules = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR;
$script = $modules . 'linked-songs.js';
$search = $modules . 'place-search.js';

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Linked songs — iHymns Admin</title>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-libs.php'; ?>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-favicon.php'; ?>
</head>
<body>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-nav.php'; ?>

    <div class="container-admin py-4 linked-songs" id="linked-songs"
         data-song="<?= $h($song) ?>" data-source="<?= $h($source) ?>"
         data-can-copy="<?= $canCopy ? '1' : '0' ?>" data-can-setup="<?= $canSetup ? '1' : '0' ?>"
         data-can-confirm="<?= $canConfirm ? '1' : '0' ?>">
        <h1 class="h4 mb-1"><i class="bi bi-link me-2" aria-hidden="true"></i>Linked songs</h1>
        <p class="text-secondary small mb-3">
            The same hymn in more than one songbook. Each copy keeps its own details; this page shows where they differ.
        </p>
        <?php if (!$canCopy): ?>
            <p class="small">You can compare these songs. Copying details needs the bulk edit permission.</p>
        <?php endif; ?>
        <noscript><p class="alert alert-warning">This page needs JavaScript.</p></noscript>
        <div id="ls-status" class="ls-status alert alert-info" tabindex="-1" hidden></div>
        <div id="ls-body"></div>
    </div>

    <!-- The shared search box, used to find a song in another set. -->
    <script src="/js/modules/place-search.js?v=<?= (int)filemtime($search) ?>"></script>
    <script type="module" src="/js/modules/linked-songs.js?v=<?= (int)filemtime($script) ?>"></script>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-footer.php'; ?>
</body>
</html>
