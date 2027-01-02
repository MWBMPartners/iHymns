<?php

declare(strict_types=1);

/**
 * iHymns — Admin: Import a book (#1766, step 4)
 *
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: find an openly downloadable hymn book on the Internet Archive, choose the songbook its
 * songs will go into, tick that you have checked its words may be published, and read it into
 * the import inbox. `?source=ID` opens one book; with no `source`, the page finds books and
 * lists the ones already in the inbox. `&show=` lists the songs read from that book and `&item=ID`
 * reviews one of them beside the picture of its page (step 5).
 *
 * DETAILED: a thin page — gate, navigation, headings and empty containers. All data comes from
 * /api (the `admin_import_*` actions, as a native app would use) and the screen is
 * js/modules/book-import.js (book-review.js for the songs). Gate: import_scanned_books (D-172), the same entitlement the nav
 * entry and the API use. Making a new songbook also needs manage_songbooks. A book the Archive
 * only lends is refused by the server (D-166).
 * Plan: docs/plans/book-import-screens-1766.md section 5.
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
if (!$currentUser || !userHasEntitlement('import_scanned_books', $role)) {
    adminDenyEntitlement('import_scanned_books');
}
$canMakeBook = userHasEntitlement('manage_songbooks', $role);
$canSetup = userHasEntitlement('run_db_install', $role);
$activePage = 'book-import';

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'import_inbox.php';
$ready = importInboxReady(getDbMysqli());

/* #2459: say it before the Read button is pressed. The server is what refuses. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'site_ready.php';
$siteWarning = '';
try {
    $notReady = siteReadyMissing(getDbMysqli(), 'import_guard');
    if ($notReady !== []) {
        $siteWarning = siteReadySentence($notReady);
    }
} catch (\Throwable $e) {
    error_log('[book import] site check: ' . $e->getMessage());
    $siteWarning = 'We could not check the other sites.';
}

$source = 0;
if (is_string($_GET['source'] ?? null) && ctype_digit($_GET['source'])) {
    $source = (int)$_GET['source'];
}

$item = 0;
if ($source > 0 && is_string($_GET['item'] ?? null) && ctype_digit($_GET['item'])) {
    $item = (int)$_GET['item'];
}
$show = '';
if ($source > 0 && $item === 0 && is_string($_GET['show'] ?? null) && preg_match('/^[a-z_]{1,20}$/', $_GET['show']) === 1) {
    $show = $_GET['show'];
}
$reviewing = $item > 0 || $show !== '';

$modules = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'js' . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR;
$script = $modules . 'book-import.js';
$search = $modules . 'place-search.js';
$review = $modules . 'book-review.js';

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Import a book — iHymns Admin</title>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-libs.php'; ?>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-favicon.php'; ?>
</head>
<body>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-nav.php'; ?>

    <div class="container-admin py-4" id="book-import" data-source="<?= (int)$source ?>"
         data-can-make-book="<?= $canMakeBook ? '1' : '0' ?>" data-item="<?= (int)$item ?>"
         data-show="<?= htmlspecialchars($show, ENT_QUOTES, 'UTF-8') ?>">
        <h1 class="h4 mb-1"><i class="bi bi-journal-arrow-down me-2" aria-hidden="true"></i>Import a book</h1>
        <p class="text-secondary small mb-3">
            Read an openly downloadable Internet Archive book into the import inbox. Nothing goes into a songbook until a person accepts it.
        </p>
        <noscript><p class="alert alert-warning">This page needs JavaScript.</p></noscript>
        <?php if (!$ready): ?>
            <p class="alert alert-warning" role="alert">
                The import inbox is not set up in the database yet.
                <?php if ($canSetup): ?><a href="/manage/setup-database">Run the database setup</a>.<?php else: ?>Ask an administrator to run the database setup.<?php endif; ?>
            </p>
        <?php else: ?>
        <div id="bi-status" class="alert alert-info" role="status" tabindex="-1" hidden></div>

        <?php if ($source === 0): ?>
        <div id="bi-find">
            <form id="bi-search" class="row g-2 align-items-end mb-3" data-unsaved="off" data-unsaved-reason="A search box: nothing is saved">
                <div class="col-md-9">
                    <label class="form-label" for="bi-words">Paste an Internet Archive link or ID, or type part of the title</label>
                    <input type="text" class="form-control" id="bi-words" autocomplete="off" maxlength="500">
                </div>
                <div class="col-md-3"><button type="submit" class="btn btn-primary w-100">Find</button></div>
            </form>
            <div id="bi-results"></div>

            <h2 class="h5 mt-4">Books in the inbox</h2>
            <p id="bi-none" class="small" hidden>There are no books in the inbox yet.</p>
            <div class="table-responsive">
                <table class="table table-sm align-middle cp-sortable admin-table-responsive" id="bi-inbox">
                    <thead><tr>
                        <th scope="col" data-col-priority="primary" data-sort-key="title" data-sort-type="text">Book</th>
                        <th scope="col" data-col-priority="secondary" data-sort-key="songbook" data-sort-type="text">Songbook</th>
                        <th scope="col" data-col-priority="primary" data-sort-key="songs" data-sort-type="text">Songs</th>
                        <th scope="col" data-col-priority="secondary" data-sort-key="state" data-sort-type="text">Now</th>
                    </tr></thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
        <?php elseif ($item > 0): ?>
        <div id="br-song" hidden>
            <div id="br-head"></div>
            <div id="br-restore"></div>
            <div class="row g-3">
                <div class="col-lg-6"><div id="br-pages" class="br-pages"></div></div>
                <div class="col-lg-6">
                    <form id="br-form" data-unsaved="off" data-unsaved-reason="Tracked by book-review.js, which saves through the API">
                        <div class="mb-2">
                            <label class="form-label" for="br-title">Title</label>
                            <input type="text" class="form-control" id="br-title" maxlength="500" autocomplete="off">
                            <div class="form-text" id="br-as-read"></div>
                        </div>
                        <div class="mb-2">
                            <label class="form-label" for="br-number">Number</label>
                            <input type="text" class="form-control" id="br-number" inputmode="numeric" maxlength="10">
                        </div>
                        <div id="br-language">
                        <?php
                            $idPrefix = 'breview';
                            $name = 'songLanguage';
                            $tag = '';
                            $label = 'Language of this song';
                            $help = '';
                            require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'ietf-language-picker.php';
                            unset($idPrefix, $name, $tag, $label, $help);
                        ?>
                        </div>
                        <div id="br-sections"></div>
                        <button type="button" class="btn btn-sm btn-outline-secondary mb-3" id="br-add-section">Add a section</button>
                        <div id="br-more-panels"></div>
                    </form>
                    <div id="br-match" class="mt-3"></div>
                </div>
            </div>
        </div>
        <?php elseif ($show !== ''): ?>
        <p><a href="/manage/book-import?source=<?= (int)$source ?>">The book</a></p>
        <div id="br-list"></div>
        <?php else: ?>
        <div id="bi-book" hidden>
            <p><a href="/manage/book-import">All books</a></p>

            <section class="card-admin mb-3 p-3" aria-labelledby="bi-h-about">
                <h2 class="h5" id="bi-h-about">1. About the book</h2>
                <div id="bi-about-facts"></div>
                <form id="bi-about" data-unsaved="off" data-unsaved-reason="Tracked by book-import.js once it is filled in">
                    <div class="mb-3">
                        <label class="form-label" for="bi-part">Volume or part (leave empty if it is one book)</label>
                        <input type="text" class="form-control" id="bi-part" name="partLabel" maxlength="100">
                    </div>
                    <?php
                        $idPrefix = 'bimport';
                        $name = 'language';
                        $tag = '';
                        $label = 'Language of new songs';
                        $help = 'Songs you accept are saved in this language unless you change it.';
                        require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'ietf-language-picker.php';
                        unset($idPrefix, $name, $tag, $label, $help);
                    ?>
                    <button type="submit" class="btn btn-sm btn-primary">Save</button>
                </form>
            </section>

            <section class="card-admin mb-3 p-3" aria-labelledby="bi-h-songbook">
                <h2 class="h5" id="bi-h-songbook">2. Songbook</h2>
                <p class="small">Choose the exact edition. Songs you accept go into this songbook.</p>
                <p id="bi-songbook-now"></p>
                <div class="row g-2 align-items-end mb-3">
                    <div class="col-md-8">
                        <label class="form-label" for="bi-songbook">Songbook</label>
                        <select class="form-select" id="bi-songbook"></select>
                    </div>
                    <div class="col-md-4"><button type="button" class="btn btn-outline-primary" id="bi-songbook-use">Use this songbook</button></div>
                </div>
                <?php if ($canMakeBook): ?>
                <details>
                    <summary>Make a new songbook, hidden until you are done</summary>
                    <div class="row g-2 align-items-end mt-1">
                        <div class="col-md-6">
                            <label class="form-label" for="bi-new-name">Name</label>
                            <input type="text" class="form-control" id="bi-new-name" maxlength="255">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="bi-new-abbr">Abbreviation</label>
                            <input type="text" class="form-control" id="bi-new-abbr" maxlength="10">
                        </div>
                        <div class="col-12 form-check ms-1">
                            <input type="checkbox" class="form-check-input" id="bi-new-official" checked>
                            <label class="form-check-label" for="bi-new-official">This is a published songbook</label>
                        </div>
                        <div class="col-12"><button type="button" class="btn btn-outline-primary" id="bi-new-make">Make the songbook</button></div>
                    </div>
                </details>
                <?php endif; ?>
            </section>

            <section class="card-admin mb-3 p-3" aria-labelledby="bi-h-check">
                <h2 class="h5" id="bi-h-check">3. Checked</h2>
                <div id="bi-check"></div>
            </section>

            <?php if ($siteWarning !== ''): ?>
                <p class="alert alert-warning"><?= htmlspecialchars($siteWarning, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
            <section class="card-admin mb-3 p-3" aria-labelledby="bi-h-read">
                <h2 class="h5" id="bi-h-read">4. Read the book</h2>
                <p class="small">You can close this page and carry on later.</p>
                <p><a href="/manage/book-import?source=<?= (int)$source ?>&amp;show=waiting">Review the songs</a></p>
                <p id="bi-read-wait" class="small"></p>
                <div class="d-flex gap-2 mb-2">
                    <button type="button" class="btn btn-primary" id="bi-read" hidden>Read this book</button>
                    <button type="button" class="btn btn-primary" id="bi-carry-on" hidden>Carry on</button>
                    <button type="button" class="btn btn-outline-secondary" id="bi-stop" hidden>Stop</button>
                </div>
                <div class="progress mb-2" id="bi-progress" role="progressbar" aria-label="Reading the book"
                     aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" hidden>
                    <div class="progress-bar" id="bi-progress-bar"></div>
                </div>
                <p id="bi-progress-text" class="small"></p>
                <div id="bi-read-result"></div>
            </section>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>

    <?php if ($ready): ?>
    <!-- The shared search box the language picker uses. -->
    <script src="/js/modules/place-search.js?v=<?= (int)filemtime($search) ?>"></script>
    <?php if ($reviewing): ?>
    <script type="module" src="/js/modules/book-review.js?v=<?= (int)filemtime($review) ?>"></script>
    <?php else: ?>
    <script type="module" src="/js/modules/book-import.js?v=<?= (int)filemtime($script) ?>"></script>
    <?php endif; ?>
    <!-- Sortable headings (#1786). The same address as the screen's own import, so it loads once. -->
    <script type="module">
        import { bootSortableTables } from '/js/modules/admin-table-sort.js';
        bootSortableTables();
    </script>
    <?php endif; ?>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-footer.php'; ?>
</body>
</html>
