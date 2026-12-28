<?php

declare(strict_types=1);

/**
 * iHymns — Admin: ask for proof of an email address again — global_admin only
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * A one-off clean-up, run by hand: lists accounts whose address is marked
 * verified with nothing on record showing the account holder proved it, and
 * marks the ticked ones unverified when confirmed. Opening the page changes
 * nothing. No mail is sent. Each run can be undone.
 * Rules: includes/email_reverify.php.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'email_reverify.php';

/* The same entitlement the nav entry advertises (admin-links.php), and the
   global_admin role on top: this is not something to delegate. */
requireAuth();
$currentUser = getCurrentUser();
if (!$currentUser || !userHasEntitlement('manage_configuration', $currentUser['role'] ?? null)
    || ($currentUser['role'] ?? '') !== 'global_admin') {
    adminDenyRole('global_admin');
}
$activePage = 'email-reverify';

/* At most this many per page: PHP drops form fields past 1000. The page is
   chosen with ?after=<last account id seen>, not a page number, so accounts
   leaving the list after a run do not make the next page skip any. */
const EMAIL_REVERIFY_PAGE_SIZE = 500;

$notice    = null;
$pageError = null;
$preview   = null;
$runs      = [];

try {
    $after = max(0, (int)($_GET['after'] ?? 0));
    $db    = getDbMysqli();
    $actor = (int)$currentUser['id'];

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!validateCsrf((string)($_POST['csrf_token'] ?? ''))) {
            http_response_code(403);
            $pageError = 'The form had expired. Please try again.';
        } elseif (($_POST['action'] ?? '') === 'apply') {
            if (($_POST['confirm'] ?? '') !== 'yes') {
                $pageError = 'Nothing was changed. Tick the confirmation box first.';
            } else {
                $done = emailReverifyApply($db, (array)($_POST['ids'] ?? []), $actor);
                logActivity('admin.email_reverify', '', '', $done, 'success', $actor);
                $notice = $done['changed'] . ' account(s) marked unverified; ' . $done['skipped'] . ' left alone.';
            }
        } elseif (($_POST['action'] ?? '') === 'undo') {
            $run      = (string)($_POST['run'] ?? '');
            $restored = emailReverifyUndo($db, $run);
            logActivity('admin.email_reverify_undo', '', '', ['run' => $run, 'restored' => $restored], 'success', $actor);
            $notice = $restored . ' account(s) marked verified again.';
        }
    }

    $preview = emailReverifyPreview($db, $actor);
    $runs    = emailReverifyRuns($db);
} catch (\Throwable $e) {
    error_log('[manage/email-reverify] ' . $e->getMessage());
    $pageError = 'The database could not be read or changed. Nothing further was done.';
}

$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Re-verify Email Addresses — iHymns Admin</title>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-libs.php'; ?>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-favicon.php'; ?>
</head>
<body>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-nav.php'; ?>

    <div class="container-admin py-4">

        <h1 class="h4 mb-3"><i aria-hidden="true" class="bi bi-envelope-check me-2"></i>Re-verify Email Addresses</h1>
        <p class="text-secondary small">
            Lists accounts whose address is marked verified although nothing on record shows the
            account holder proved it. Marking one unverified stops email-code sign-in and automatic provider linking
            for it until the address is proven again. No mail is sent. Someone with a password can
            sign in and use "Send a verification link" in Settings.
        </p>
        <p class="text-secondary small">
            Run this only after every site that shares this database has the current version.
            A missing record is not evidence of misuse. Accounts listed unticked need a look first.
        </p>

        <?php if ($pageError !== null): ?>
            <div class="alert alert-danger py-2"><?= $h($pageError) ?></div>
        <?php endif; ?>
        <?php if ($notice !== null): ?>
            <div class="alert alert-success py-2"><?= $h($notice) ?></div>
        <?php endif; ?>

        <?php if ($preview !== null):
            $total  = count($preview['candidates']);
            $rest   = array_values(array_filter($preview['candidates'], static fn(array $c): bool => $c['id'] > $after));
            $shown  = array_slice($rest, 0, EMAIL_REVERIFY_PAGE_SIZE);
            $before = $total - count($rest);
            $here   = '/manage/email-reverify' . ($after > 0 ? '?after=' . $after : '');
            $ticked = count(array_filter($preview['candidates'], static fn(array $c): bool => $c['ticked']));
        ?>
            <ul class="small">
                <li>Verified addresses: <strong><?= (int)$preview['verified'] ?></strong></li>
                <li>With proof from the account holder on record: <strong><?= (int)$preview['proven'] ?></strong></li>
                <li>Listed here: <strong><?= $total ?></strong>
                    (ticked: <?= $ticked ?>, to look at first: <?= $total - $ticked ?>)</li>
                <?php if ($preview['pruning']): ?>
                    <li>This installation prunes its activity log, so some proof may be gone.</li>
                <?php endif; ?>
            </ul>

            <?php if ($total > count($shown)): ?>
                <p class="small">
                    <?php if ($shown !== []): ?>
                        Showing <?= $before + 1 ?> to <?= $before + count($shown) ?> of <?= $total ?>.
                        The button changes only the ticked accounts on this page.
                    <?php else: ?>
                        There are no more accounts after this point.
                    <?php endif; ?>
                    <?php if ($after > 0): ?>
                        <a href="/manage/email-reverify">First page</a>
                    <?php endif; ?>
                    <?php if (count($rest) > count($shown)): ?>
                        <a href="/manage/email-reverify?after=<?= (int)$shown[count($shown) - 1]['id'] ?>">Next page</a>
                    <?php endif; ?>
                </p>
            <?php endif; ?>

            <?php if ($shown !== []): ?>
                <form method="post" action="<?= $h($here) ?>" class="mb-4">
                    <input type="hidden" name="csrf_token" value="<?= $h(csrfToken()) ?>">
                    <input type="hidden" name="action" value="apply">
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" name="confirm" value="yes" id="reverify-confirm">
                        <label class="form-check-label small" for="reverify-confirm">
                            I have read this page. Mark its ticked accounts unverified.
                        </label>
                    </div>
                    <button type="submit" class="btn btn-sm btn-danger mb-3">Mark unverified</button>
                    <div class="table-responsive">
                    <table class="table table-sm cp-sortable admin-table-responsive">
                        <thead>
                            <tr>
                                <th scope="col">Change</th>
                                <th scope="col" data-sort-key="account" data-sort-type="text">Account</th>
                                <th scope="col" data-sort-key="email" data-sort-type="text">Email</th>
                                <th scope="col" data-sort-key="role" data-sort-type="text">Role</th>
                                <th scope="col" data-sort-key="look" data-sort-type="text">Look first</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($shown as $c): ?>
                            <tr>
                                <td data-label="Change">
                                    <input class="form-check-input" type="checkbox" name="ids[]"
                                           value="<?= (int)$c['id'] ?>" aria-label="Change <?= $h($c['username']) ?>"
                                           <?= $c['ticked'] ? 'checked' : '' ?>
                                           <?= in_array('you', $c['flags'], true) ? 'disabled' : '' ?>>
                                </td>
                                <td data-label="Account"><?= $h($c['username']) ?></td>
                                <td data-label="Email"><?= $h($c['email']) ?></td>
                                <td data-label="Role"><?= $h($c['role']) ?></td>
                                <td data-label="Look first" class="small">
                                    <?php foreach ($c['flags'] as $flag): ?>
                                        <div><?= $h(EMAIL_REVERIFY_FLAGS[$flag]) ?></div>
                                    <?php endforeach; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                </form>
            <?php endif; ?>

            <?php if ($runs !== []): ?>
                <h2 class="h6">Earlier runs</h2>
                <?php foreach ($runs as $run => $count): ?>
                    <form method="post" action="/manage/email-reverify" class="d-flex gap-2 align-items-center mb-2">
                        <input type="hidden" name="csrf_token" value="<?= $h(csrfToken()) ?>">
                        <input type="hidden" name="action" value="undo">
                        <input type="hidden" name="run" value="<?= $h((string)$run) ?>">
                        <span class="small"><?= $h((string)$run) ?> — <?= (int)$count ?> account(s)</span>
                        <button type="submit" class="btn btn-sm btn-outline-secondary">Undo</button>
                    </form>
                <?php endforeach; ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <!-- Sortable table headers (#644). -->
    <script type="module">
        import { bootSortableTables } from '/js/modules/admin-table-sort.js?v=<?= filemtime(dirname(__DIR__) . '/js/modules/admin-table-sort.js') ?>';
        bootSortableTables();
    </script>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-footer.php'; ?>
</body>
</html>
