<?php

declare(strict_types=1);

/**
 * iHymns — Admin: screenshot exceptions for one person (#2418, D-136)
 *
 * ELI5: normally nobody may take screenshots of copyrighted songs in the apps, except people in a group that has
 * that ability (see Groups) and global admins. This page lists the people a global admin has allowed DIRECTLY,
 * each with an END DATE that is required, and lets a global admin add or end one. Nothing is blocked by this
 * server: the apps read the answer and do the hiding.
 *
 * Gated by `manage_capture_exceptions` (global admins). Every write goes through includes/capture_protection.php
 * (the same core as the API twins admin_capture_exception_set / _remove). Plan: docs/plans/screenshot-protection-2418.md.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'capture_protection.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'time_display.php'; // #2290 viewer-local <time>

adminRequireSignedIn();
$currentUser = getCurrentUser();
if (!$currentUser || !userHasEntitlement('manage_capture_exceptions', $currentUser['role'] ?? null)) {
    adminDenyEntitlement('manage_capture_exceptions');
}
$activePage = 'groups';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'access-area.php';
accessAreaLegacyRedirect('capture-exceptions'); /* the old address opens its view in /manage/access */

$error   = '';
$success = '';
$db      = getDbMysqli();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfRequest((string)($_POST['csrf_token'] ?? ''))) {
        adminDenyCsrf();
    }
    $action = (string)($_POST['action'] ?? '');
    try {
        switch ($action) {
            case 'set': {
                $userId = (int)($_POST['user_id'] ?? 0);
                if ($userId <= 0) { $error = 'Pick a person from the search results first.'; break; }
                $set = captureExceptionSet(
                    $db, $userId, (string)($_POST['site'] ?? ''), (string)($_POST['ends_at'] ?? ''),
                    (string)($_POST['reason'] ?? ''), (int)($currentUser['id'] ?? 0) ?: null
                );
                if (!$set['ok']) { $error = $set['error']; http_response_code((int)$set['status']); break; }
                logActivity('admin.capture_exception.set', 'user', (string)$userId, [
                    'site' => (string)($_POST['site'] ?? ''), 'ends_at' => (string)($_POST['ends_at'] ?? ''),
                ]);
                $success = 'Exception saved.';
                break;
            }
            case 'remove': {
                $userId = (int)($_POST['user_id'] ?? 0);
                if ($userId <= 0) { $error = 'Invalid request.'; break; }
                $site = (string)($_POST['site'] ?? '');
                $rem = captureExceptionRemove($db, $userId, $site !== '' ? $site : null);
                if (!$rem['ok']) { $error = $rem['error']; http_response_code((int)$rem['status']); break; }
                logActivity('admin.capture_exception.remove', 'user', (string)$userId, ['site' => $site, 'removed' => $rem['removed']]);
                $success = 'Exception ended. The app stops allowing it at its next contact with the server (within three days at most if the device stays offline).';
                break;
            }
            default:
                $error = 'Unknown action.';
        }
    } catch (\Throwable $e) {
        error_log('[manage/capture-exceptions.php] ' . $e->getMessage());
        $error = $error ?: 'Database error — check server logs for details.';
    }
}

$ready      = captureExceptionsReady($db);
$exceptions = captureExceptionList($db);
$holders    = captureExceptionHolders($db);
/* null = the list could not be read: say so, never "nobody" (a wrong "nobody" would hide who has the exception). */
$listFailed = $exceptions === null;
$holdersFailed = $holders === null;
$exceptions = $exceptions ?? [];
$holders = $holders ?? [];
$csrf       = csrfToken();
$siteLabels = ['alpha' => 'Alpha (dev)', 'beta' => 'Beta', 'production' => 'Live', 'all' => 'All three sites'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Screenshot exceptions — iHymns Admin</title>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-libs.php'; ?>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-favicon.php'; ?>
</head>
<body>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-nav.php'; ?>

    <div class="container-admin py-4">

        <h1 class="h4 mb-3"><i aria-hidden="true" class="bi bi-camera me-2"></i>Screenshot exceptions for one person</h1>

        <p class="small text-secondary">
            Global admins, and people in a group that has the screenshot ability, may take screenshots of copyrighted
            songs in the apps. Here a global admin can also allow <strong>one person</strong> directly. An <strong>end
            date is required</strong>, so it can never be forgotten. Ending one takes effect at the app&rsquo;s next
            contact with the server, and within three days at most if the device stays offline.
        </p>

        <?php if ($success): ?><div class="alert alert-success" role="status"><?= htmlspecialchars($success) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <?php if (!$ready): ?>
            <div class="alert alert-warning" role="status">
                Direct exceptions are not set up yet. Run &ldquo;Screenshot exceptions for one person&rdquo; on
                <a href="/manage/setup-database">Database setup</a> first.
            </div>
        <?php else: ?>

        <div class="card-admin p-3 mb-4">
            <h2 class="h6 mb-3"><i aria-hidden="true" class="bi bi-people me-2"></i>People allowed now (<?= $listFailed ? '?' : count($exceptions) ?>)</h2>
            <?php if ($listFailed): ?>
                <div class="alert alert-danger mb-0" role="alert">The list of direct exceptions could not be read, so this page cannot say who has one. Nothing was changed. Try again, and check the server logs if it keeps happening.</div>
            <?php elseif (!$exceptions): ?>
                <p class="text-muted small mb-0">Nobody has a direct exception.</p>
            <?php else: ?>
                <div class="table-responsive">
                <table class="table table-sm mb-0 align-middle cp-sortable admin-table-responsive">
                    <thead>
                        <tr>
                            <th scope="col" data-col-priority="primary" data-sort-key="person" data-sort-type="text">Person</th>
                            <th scope="col" data-col-priority="primary" data-sort-key="site" data-sort-type="text">Site</th>
                            <th scope="col" data-col-priority="primary" data-sort-key="ends" data-sort-type="number">Ends</th>
                            <th scope="col" data-col-priority="secondary" data-sort-key="reason" data-sort-type="text">Reason</th>
                            <th scope="col" data-col-priority="secondary" data-sort-key="given" data-sort-type="number">Given</th>
                            <th scope="col" data-col-priority="primary"><span class="visually-hidden">End it</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($exceptions as $x): ?>
                            <tr>
                                <td data-col-priority="primary"><code><?= htmlspecialchars($x['username']) ?></code>
                                    <small class="text-muted"><?= htmlspecialchars($x['displayName']) ?></small></td>
                                <td data-col-priority="primary"><?= htmlspecialchars($siteLabels[$x['site']] ?? $x['site']) ?></td>
                                <td data-col-priority="primary" data-sort-value="<?= (int)(strtotime($x['endsAt'] . ' UTC') ?: 0) ?>"><?= ihymnsTimeHtml($x['endsAt']) ?></td>
                                <td data-col-priority="secondary"><?= htmlspecialchars($x['reason']) ?></td>
                                <td data-col-priority="secondary" data-sort-value="<?= (int)(strtotime($x['addedAt'] . ' UTC') ?: 0) ?>"><?= ihymnsTimeHtml($x['addedAt']) ?></td>
                                <td data-col-priority="primary">
                                    <form method="POST" class="d-inline" data-unsaved="off" data-unsaved-reason="A one-click action with its own confirmation; nothing is typed in it" data-confirm="End this exception for <?= htmlspecialchars($x['username'], ENT_QUOTES) ?>?" data-confirm-label="End it">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                                        <input type="hidden" name="action"     value="remove">
                                        <input type="hidden" name="user_id"    value="<?= (int)$x['userId'] ?>">
                                        <input type="hidden" name="site"       value="<?= htmlspecialchars($x['site'], ENT_QUOTES) ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger"
                                                aria-label="End the exception for <?= htmlspecialchars($x['username'], ENT_QUOTES) ?> on <?= htmlspecialchars($siteLabels[$x['site']] ?? $x['site'], ENT_QUOTES) ?>">
                                            <i class="bi bi-x" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            <?php endif; ?>
        </div>

        <!-- Everyone who can take screenshots, by every route (read-only; plan 4.3) -->
        <div class="card-admin p-3 mb-4" id="capture-holders">
            <h2 class="h6 mb-2"><i aria-hidden="true" class="bi bi-camera me-2"></i>Everyone who can take screenshots now (<?= $holdersFailed ? '?' : count($holders) ?>)</h2>
            <p class="small text-secondary mb-3">Read-only. It adds up all three ways: global admins, people in a group that has the ability, and the direct exceptions above. To change a group, use <a href="/manage/access?tab=groups">Groups and testers</a>.</p>
            <?php if ($holdersFailed): ?>
                <div class="alert alert-danger mb-0" role="alert">This list could not be read, so the page cannot say who can take screenshots. Nothing was changed. Try again, and check the server logs if it keeps happening.</div>
            <?php elseif (!$holders): ?>
                <p class="text-muted small mb-0">Nobody can take screenshots of protected songs at the moment.</p>
            <?php else: ?>
                <div class="table-responsive">
                <table class="table table-sm mb-0 align-middle cp-sortable admin-table-responsive">
                    <thead>
                        <tr>
                            <th scope="col" data-col-priority="primary" data-sort-key="person" data-sort-type="text">Person</th>
                            <th scope="col" data-col-priority="primary" data-sort-key="how" data-sort-type="text">How</th>
                            <th scope="col" data-col-priority="secondary" data-sort-key="sites" data-sort-type="text">Sites</th>
                            <th scope="col" data-col-priority="secondary" data-sort-key="since" data-sort-type="number">Since</th>
                            <th scope="col" data-col-priority="primary" data-sort-key="until" data-sort-type="number">Until</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($holders as $h): foreach ($h['ways'] as $w): ?>
                            <tr>
                                <td data-col-priority="primary"><code><?= htmlspecialchars($h['username']) ?></code>
                                    <small class="text-muted"><?= htmlspecialchars($h['displayName']) ?></small></td>
                                <td data-col-priority="primary"><?= htmlspecialchars($w['label']) ?></td>
                                <td data-col-priority="secondary"><?= htmlspecialchars(count($w['sites']) === count(USER_GROUP_SITES) ? 'All three sites' : implode(', ', array_map(static fn($x) => $siteLabels[$x] ?? $x, $w['sites']))) ?></td>
                                <td data-col-priority="secondary" data-sort-value="<?= $w['since'] !== null ? (int)(strtotime($w['since'] . ' UTC') ?: 0) : 0 ?>"><?= $w['since'] !== null ? ihymnsTimeHtml($w['since']) : '<span class="text-muted">&mdash;</span>' ?></td>
                                <td data-col-priority="primary" data-sort-value="<?= $w['until'] !== null ? (int)(strtotime($w['until'] . ' UTC') ?: 0) : PHP_INT_MAX ?>"><?= $w['until'] !== null ? ihymnsTimeHtml($w['until']) : '<span class="text-muted">No end date</span>' ?></td>
                            </tr>
                        <?php endforeach; endforeach; ?>
                    </tbody>
                </table>
                </div>
            <?php endif; ?>
        </div>

        <!-- Add or renew: live-search picker (rule #43) — search-select only, the server checks the person exists. -->
        <form data-unsaved method="POST" class="card-admin p-3" id="capture-exception-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="action"     value="set">
            <input type="hidden" name="user_id" id="cx-user-id" value="">
            <h2 class="h6 mb-3"><i aria-hidden="true" class="bi bi-person-plus me-2"></i>Allow one person</h2>
            <div class="row g-2">
                <div class="col-md-4">
                    <label class="form-label small" for="cx-user-name">Person</label>
                    <input type="text" id="cx-user-name" class="form-control form-control-sm" autocomplete="off" required
                           placeholder="Search by username or display name…">
                </div>
                <div class="col-sm-6 col-md-2">
                    <label class="form-label small" for="cx-site">Site</label>
                    <select name="site" id="cx-site" class="form-select form-select-sm">
                        <?php foreach ($siteLabels as $k => $lbl): ?><option value="<?= $k ?>"><?= htmlspecialchars($lbl) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-sm-6 col-md-2">
                    <label class="form-label small" for="cx-ends">Ends on (required)</label>
                    <input type="date" name="ends_at" id="cx-ends" class="form-control form-control-sm" required>
                </div>
                <div class="col-md-4">
                    <label class="form-label small" for="cx-reason">Reason (only admins see it)</label>
                    <input type="text" name="reason" id="cx-reason" class="form-control form-control-sm" maxlength="<?= CAPTURE_REASON_MAX ?>">
                </div>
            </div>
            <button type="submit" class="btn btn-amber-solid btn-sm mt-3"><i aria-hidden="true" class="bi bi-plus me-1"></i>Save exception</button>
            <p class="form-text small mt-2 mb-0">The end date can be at most one year away. Saving again for the same person and site replaces the end date.</p>
        </form>

        <?php endif; ?>
    </div>

    <?php if ($ready): ?>
    <script src="/js/modules/place-search.js?v=<?= filemtime(dirname(__DIR__) . '/js/modules/place-search.js') ?>"></script>
    <script>
        (function () {
            if (!window.iHymnsPlaceSearch) return;
            const nameInput = document.getElementById('cx-user-name');
            const hiddenId  = document.getElementById('cx-user-id');
            if (!nameInput || !hiddenId) return;
            /* Same live user search as the group member picker (the existing api2 user_search action, rule #22). */
            window.iHymnsPlaceSearch.attach(nameInput, {
                hiddenIdInput: hiddenId,
                minChars: 2,
                pickMode: 'value',
                noun: { singular: 'user', plural: 'users' },
                searchUrl: (q) => '/manage/editor/api2?action=user_search&q=' + encodeURIComponent(q) + '&limit=10',
                parseResults: (d) => (d.suggestions || []).map((s) => ({ id: s.id, display_name: s.label, hint: s.hint || '' })),
            });
            const form = document.getElementById('capture-exception-form');
            if (form) {
                form.addEventListener('submit', (ev) => {
                    if (!hiddenId.value) {
                        ev.preventDefault();
                        nameInput.setCustomValidity('Pick a person from the search results first.');
                        nameInput.reportValidity();
                    }
                });
                nameInput.addEventListener('input', () => nameInput.setCustomValidity(''));
            }
        })();
    </script>
    <?php endif; ?>

    <!-- Sortable table headers (#644). -->
    <script type="module">
        import { bootSortableTables } from '/js/modules/admin-table-sort.js?v=<?= filemtime(dirname(__DIR__) . '/js/modules/admin-table-sort.js') ?>';
        bootSortableTables();
    </script>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-footer.php'; ?>
</body>
</html>
