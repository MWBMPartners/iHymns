<?php

declare(strict_types=1);

/**
 * iHymns — Data Clean-up (#2295, D-032): tidying data that is already stored
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a page that lists stored things that look untidy, old beside new, and
 * changes only what you pick. Its first section is song titles in Title Case
 * (#2544): pick titles in one songbook, type its abbreviation, change them; or
 * keep them as they are; and undo any batch.
 *
 * All the work is in includes/title_case_cleanup.php (shared with the API
 * actions admin_title_cleanup*). Gate: `bulk_edit_songs`, the same as its menu
 * entry. Writes need the same-origin check (rule #29).
 *
 * @see docs/plans/title-case-song-titles.md section 4
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'title_case_cleanup.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'time_display.php';

adminRequireSignedIn();
$currentUser = getCurrentUser();
if (!$currentUser || !userHasEntitlement('bulk_edit_songs', $currentUser['role'] ?? null)) {
    adminDenyEntitlement('bulk_edit_songs');
}

$activePage = 'data-cleanup';
$db         = getDbMysqli();
$csrf       = csrfToken();
$userId     = (int)($currentUser['id'] ?? 0) ?: null;
$message    = '';
$failed     = false;
$book       = trim((string)($_GET['songbook'] ?? ''));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!validateCsrfRequest((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $message = 'The security check failed. Reload the page and try again.';
        $failed  = true;
    } else {
        $action = (string)($_POST['action'] ?? '');
        try {
            if ($action === 'title_apply') {
                $r = titleCleanupApply($db, $_POST['items'] ?? [], $book, (string)($_POST['confirm'] ?? ''), $userId);
                $message = $r['ok'] ? "Changed {$r['changed']} title(s)." . ($r['skipped'] > 0 ? " {$r['skipped']} had changed since the list was shown and were left alone." : '') : $r['error'];
                foreach ($r['clashes'] ?? [] as $clash) {
                    $message .= " \"{$clash['title']}\"" . ($clash['songId'] !== '' ? " ({$clash['songId']})" : '')
                        . " was left as it is: another title of that song is already \"{$clash['new']}\".";
                }
            } elseif ($action === 'title_keep') {
                $r = titleCleanupKeep($db, $_POST['items'] ?? []);
                $message = $r['ok'] ? "Kept {$r['kept']} title(s) as they are." : $r['error'];
            } elseif ($action === 'title_undo') {
                $r = titleCleanupUndo($db, (string)($_POST['batch'] ?? ''));
                $message = $r['ok'] ? "Put back {$r['restored']} title(s)."
                    . ($r['leftAlone'] > 0 ? " {$r['leftAlone']} had been edited since and were left alone." : '')
                    . ($r['notFound'] > 0 ? " {$r['notFound']} could not be found (the song was moved, or the record removed)." : '')
                    . ($r['clashed'] > 0 ? " {$r['clashed']} were left alone because another title is now the same." : '') : $r['error'];
            } else {
                $r = ['ok' => false, 'status' => 400];
                $message = 'Unknown action.';
            }
            $failed = !$r['ok'];
            if ($failed) { http_response_code($r['status']); }
        } catch (\Throwable $e) {
            error_log('[data-cleanup] ' . $e->getMessage());
            http_response_code(500);
            $message = 'That could not be done, and nothing was changed.';
            $failed  = true;
        }
    }
}

$ready   = false;
$list    = [];
$batches = [];
try {
    $ready = titleCleanupReady($db);
    if ($ready) {
        $list    = titleCleanupList($db);
        $batches = titleCleanupBatches($db);
    }
} catch (\Throwable $e) {
    error_log('[data-cleanup] ' . $e->getMessage());
    $message = 'Could not read the titles. See the server logs.';
    $failed  = true;
}
$rows = $book === '' ? [] : array_values(array_filter($list, static fn(array $r): bool => strcasecmp($r['songbook'], $book) === 0));
$more = max(0, count($rows) - TITLE_CLEANUP_MAX_ITEMS);
$rows = array_slice($rows, 0, TITLE_CLEANUP_MAX_ITEMS);
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$bookName = static fn(string $b): string => $b === TITLE_CLEANUP_WORKS ? 'Works' : $b;
$kinds = ['song' => 'Song', 'alt' => 'Other title', 'work' => 'Work'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Data Clean-up — iHymns Admin</title>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-libs.php'; ?>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-favicon.php'; ?>
</head>
<body>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-nav.php'; ?>

    <div class="container-admin py-4">
        <h1 class="h4 mb-1"><i class="bi bi-type me-2" aria-hidden="true"></i>Data Clean-up</h1>
        <h2 class="h5 mt-3">Song titles in Title Case</h2>
        <p class="text-secondary small">
            New and edited titles are already saved in Title Case. These older titles would change. Nothing
            here changes until you pick it. The three sites share one database, so a change shows on all of
            them: take a fresh backup first.
        </p>
        <p class="text-secondary small">
            A title with no language set has a capital on every word ("Grace And Mercy"), and "Select all
            clear changes" includes it. Set the language first where you know it: the title then follows that
            language.
        </p>

        <?php if ($message !== ''): ?>
            <div class="alert alert-<?= $failed ? 'danger' : 'success' ?>" role="<?= $failed ? 'alert' : 'status' ?>"><?= $h($message) ?></div>
        <?php endif; ?>

        <?php if (!$ready): ?>
            <div class="alert alert-warning" role="status">Run the "Title Case song titles" card on <a href="/manage/setup-database">Database setup</a> first.</div>
        <?php elseif ($list === []): ?>
            <div class="alert alert-info" role="status">No stored title needs changing.</div>
        <?php else: ?>
            <table class="table table-sm cp-sortable admin-table-responsive">
                <caption class="visually-hidden">Titles that would change, by songbook and language</caption>
                <thead><tr>
                    <th scope="col" data-col-priority="primary" data-sort-key="songbook" data-sort-type="text">Songbook</th>
                    <th scope="col" data-col-priority="secondary" data-sort-key="language" data-sort-type="text">Language</th>
                    <th scope="col" data-col-priority="primary" class="text-end" data-sort-key="clear" data-sort-type="number">Clear</th>
                    <th scope="col" data-col-priority="primary" class="text-end" data-sort-key="doubtful" data-sort-type="number">Doubtful</th>
                </tr></thead>
                <tbody>
                <?php foreach (titleCleanupCounts($list) as $c): ?>
                    <tr>
                        <td data-col-priority="primary"><a href="?songbook=<?= $h(rawurlencode($c['songbook'])) ?>"><?= $h($bookName($c['songbook'])) ?></a></td>
                        <td data-col-priority="secondary"><?= $h($c['language'] === '' ? 'not known' : $c['language']) ?></td>
                        <td data-col-priority="primary" class="text-end"><?= number_format($c['clear']) ?></td>
                        <td data-col-priority="primary" class="text-end"><?= number_format($c['doubtful']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <?php if ($rows !== []): ?>
            <h3 class="h6 mt-4"><?= $h($bookName($book)) ?>: titles that would change</h3>
            <?php if ($more > 0): ?>
                <p class="small">The first <?= number_format(TITLE_CLEANUP_MAX_ITEMS) ?> are shown; <?= number_format($more) ?> more follow once these are dealt with.</p>
            <?php endif; ?>
            <form data-unsaved="off" data-unsaved-reason="Ticks and a typed confirmation only: nothing written is lost by leaving" method="post" action="?songbook=<?= $h(rawurlencode($book)) ?>">
                <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
                <button type="button" class="btn btn-sm btn-outline-secondary mb-2" id="title-select-clear">Select all clear changes</button>
                <table class="table table-sm cp-sortable admin-table-responsive">
                    <caption class="visually-hidden">Old and new titles</caption>
                    <thead><tr>
                        <th scope="col" data-col-priority="primary">Pick</th>
                        <th scope="col" data-col-priority="primary" data-sort-key="now" data-sort-type="text">Now</th>
                        <th scope="col" data-col-priority="primary" data-sort-key="next" data-sort-type="text">Would be</th>
                        <th scope="col" data-col-priority="secondary" data-sort-key="what" data-sort-type="text">What</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($rows as $i => $r): ?>
                        <tr>
                            <td data-col-priority="primary">
                                <input type="checkbox" class="form-check-input" name="items[]" id="title-<?= $i ?>"
                                       value="<?= $h($r['kind'] . '|' . $r['id'] . '|' . $r['check']) ?>"
                                       <?= $r['doubt'] === null ? 'data-clear' : '' ?>
                                       aria-label="Pick <?= $h($r['old']) ?>">
                            </td>
                            <td data-col-priority="primary"><label for="title-<?= $i ?>"><?= $h($r['old']) ?></label></td>
                            <td data-col-priority="primary">
                                <?= $h($r['new']) ?>
                                <?php if ($r['doubt'] !== null): ?><span class="badge text-bg-warning ms-1"><?= $h($r['doubt']) ?></span><?php endif; ?>
                            </td>
                            <td data-col-priority="secondary"><?= $kinds[$r['kind']] ?> <?= $r['kind'] === 'song' ? $h($r['id']) : '' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <div class="d-flex flex-wrap gap-2 align-items-end">
                    <div>
                        <label class="form-label small mb-1" for="title-confirm">To change them, type <strong><?= $h($book) ?></strong></label>
                        <input type="text" class="form-control form-control-sm" name="confirm" id="title-confirm" autocomplete="off">
                    </div>
                    <button type="submit" class="btn btn-sm btn-primary" name="action" value="title_apply">Change the picked titles</button>
                    <button type="submit" class="btn btn-sm btn-outline-secondary" name="action" value="title_keep">Keep the picked titles as they are</button>
                </div>
            </form>
            <script>
                document.getElementById('title-select-clear').addEventListener('click', function () {
                    document.querySelectorAll('input[data-clear]').forEach(function (box) { box.checked = true; });
                });
            </script>
        <?php endif; ?>

        <?php if ($batches !== []): ?>
            <h3 class="h6 mt-4">Changes made</h3>
            <ul class="list-unstyled">
            <?php foreach ($batches as $b): ?>
                <li class="d-flex flex-wrap gap-2 align-items-center mb-1">
                    <span><?= ihymnsTimeHtml($b['changedAt']) ?> — <?= number_format($b['titles']) ?> title(s)<?= $b['by'] !== '' ? ' by ' . $h($b['by']) : '' ?></span>
                    <?php if ($b['restorable'] > 0): ?>
                        <form data-unsaved="off" data-unsaved-reason="Button-only action: nothing is typed into this form" method="post" action="?songbook=<?= $h(rawurlencode($book)) ?>">
                            <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
                            <input type="hidden" name="batch" value="<?= $h($b['batch']) ?>">
                            <button type="submit" class="btn btn-sm btn-outline-secondary" name="action" value="title_undo">Undo this batch</button>
                        </form>
                    <?php endif; ?>
                    <?php if ($b['undone'] > 0): ?><span class="small text-secondary"><?= number_format($b['undone']) ?> put back</span><?php endif; ?>
                    <?php $stuck = $b['titles'] - $b['undone'] - $b['restorable']; ?>
                    <?php if ($stuck > 0): ?><span class="small text-secondary"><?= number_format($stuck) ?> cannot be put back (changed or moved since)</span><?php endif; ?>
                </li>
            <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>

    <script type="module">
        import { bootSortableTables } from '/js/modules/admin-table-sort.js?v=<?= filemtime(dirname(__DIR__) . '/js/modules/admin-table-sort.js') ?>';
        bootSortableTables();
    </script>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-footer.php'; ?>
</body>
</html>
