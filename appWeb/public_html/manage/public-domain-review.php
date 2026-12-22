<?php

declare(strict_types=1);

/**
 * iHymns — Public-domain review (#2280, D-018, D-019)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a curator ticked "public domain" on these songs, but a song only counts as public domain
 * for signed-out visitors and the store apps once a PERSON has confirmed it. This page lists the
 * ticked-but-unconfirmed songs with the evidence (copyright text, the date-based suggestion) and
 * lets an authorised person confirm them, one song at a time or a whole songbook at once (after
 * typing the songbook's abbreviation). Every confirmation is logged per song and can be undone.
 *
 * One core (includes/pd_confirm.php, pdConfirmRunOp) serves this page and its API twin
 * `admin_pd_confirm` (rule #22 / #48). Plain forms, no inline script (works without JavaScript).
 *
 * Gate: confirm_public_domain — the SAME entitlement the nav entry advertises (#1587).
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'pd_confirm.php';

if (!isAuthenticated()) {
    header('Location: /manage/login');
    exit;
}
$currentUser = getCurrentUser();
$role        = $currentUser['role'] ?? null;
if (!$currentUser || !userHasEntitlement('confirm_public_domain', $role)) {
    adminDenyEntitlement('confirm_public_domain');
}

$activePage = 'public-domain-review';
$db         = getDbMysqli();
$csrf       = csrfToken();
$userId     = (int)($currentUser['id'] ?? 0);
$notice     = '';
$error      = '';
$songbook   = trim((string)($_GET['songbook'] ?? $_POST['songbook'] ?? ''));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!validateCsrfRequest((string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        $error = 'The page expired. Please reload and try again.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        /* Page action names are distinct from the core's op names so the API-coverage guard maps each. */
        $op = null;
        if ($action === 'pd_confirm') {
            $op = 'confirm';
        } elseif ($action === 'pd_unconfirm') {
            $op = 'unconfirm';
        } elseif ($action === 'pd_confirm_songbook') {
            $op = 'confirm_songbook';
        }
        if ($op === null) {
            http_response_code(400);
            $error = 'Unknown action.';
        } else {
            $res = pdConfirmRunOp($db, $op, [
                'song_ids' => (array)($_POST['song_ids'] ?? []),
                'songbook' => $songbook,
                'confirm'  => (string)($_POST['confirm'] ?? ''),
                'which'    => (string)($_POST['which'] ?? 'both'),
            ], $userId);
            if ($res['ok']) {
                $notice = count($res['changed'] ?? []) . ' song(s) updated.';
            } else {
                http_response_code($res['http']);
                $error = (string)($res['error'] ?? 'Failed.');
            }
        }
    }
}

$ready = false;
$rows  = [];
try {
    $ready = pdConfirmColsReady($db);
    $rows  = $ready ? pdConfirmReviewList($db, $songbook, 200, 0) : [];
} catch (\Throwable $e) {
    error_log('[public-domain-review] ' . $e->getMessage());
    $error = $error !== '' ? $error : 'Could not load the review queue. See the server log.';
}
$h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Public-domain review — iHymns Admin</title>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-libs.php'; ?>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-favicon.php'; ?>
</head>
<body>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-nav.php'; ?>

    <main class="container-admin py-4">
        <h1 class="h4 mb-1"><i class="bi bi-patch-check me-2" aria-hidden="true"></i>Public-domain review</h1>
        <p class="text-secondary small mb-4">
            Signed-out visitors and the store apps only see songs a person has <strong>confirmed</strong> are public domain.
            A suggestion from dates never counts. Confirm only when you have checked the words (and, separately, the music).
            Confirming a song whose words are confirmed but whose music is not shows its words only.
        </p>

        <?php if ($notice !== ''): ?><div class="alert alert-success" role="status"><?= $h($notice) ?></div><?php endif; ?>
        <?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= $h($error) ?></div><?php endif; ?>

        <?php if (!$ready): ?>
            <div class="alert alert-warning">
                The <strong>Public-domain confirmation (#2280)</strong> migration has not been applied on this install.
                Apply it at <a href="/manage/setup-database">Database Setup</a>.
            </div>
        <?php else: ?>
            <form method="get" class="row g-2 align-items-end mb-3">
                <div class="col-auto">
                    <label class="form-label small mb-1" for="pdr-songbook">Songbook (abbreviation)</label>
                    <input class="form-control form-control-sm" id="pdr-songbook" name="songbook" value="<?= $h($songbook) ?>" maxlength="10">
                </div>
                <div class="col-auto"><button class="btn btn-sm btn-secondary" type="submit">Filter</button></div>
            </form>

            <?php if ($songbook !== '' && $rows !== []): ?>
                <form data-unsaved="off" data-unsaved-reason="Typed-confirmation action: the typed songbook name is a safety check, not work to keep" method="post" class="card-admin p-3 mb-3">
                    <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
                    <input type="hidden" name="action" value="pd_confirm_songbook">
                    <input type="hidden" name="songbook" value="<?= $h($songbook) ?>">
                    <p class="small mb-2"><strong>Confirm the whole songbook <?= $h($songbook) ?></strong> (up to 500 flagged songs). Every song is logged and can be undone.</p>
                    <div class="row g-2 align-items-end">
                        <div class="col-auto">
                            <label class="form-label small mb-1" for="pdr-which-all">What</label>
                            <select class="form-select form-select-sm" id="pdr-which-all" name="which">
                                <option value="both">Words and music</option><option value="lyrics">Words only</option><option value="music">Music only</option>
                            </select>
                        </div>
                        <div class="col-auto">
                            <label class="form-label small mb-1" for="pdr-typed">Type <code><?= $h($songbook) ?></code> to confirm</label>
                            <input class="form-control form-control-sm" id="pdr-typed" name="confirm" autocomplete="off" required>
                        </div>
                        <div class="col-auto"><button class="btn btn-sm btn-warning" type="submit">Confirm whole songbook</button></div>
                    </div>
                </form>
            <?php endif; ?>

            <?php if ($rows === []): ?>
                <div class="alert alert-info small" role="status">Nothing is waiting for review<?= $songbook !== '' ? ' in ' . $h($songbook) : '' ?>.</div>
            <?php else: ?>
                <form data-unsaved="off" data-unsaved-reason="Button-only action: nothing is typed into this form, so nothing can be lost" method="post">
                    <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>">
                    <input type="hidden" name="songbook" value="<?= $h($songbook) ?>">
                    <div class="card-admin p-0 mb-3">
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0 cp-sortable admin-table-responsive" id="pd-review-table">
                                <thead>
                                    <tr>
                                        <th scope="col" data-col-priority="primary" data-sort-key="song" data-sort-type="text">Song</th>
                                        <th scope="col" data-col-priority="secondary" data-sort-key="words" data-sort-type="text">Words</th>
                                        <th scope="col" data-col-priority="secondary" data-sort-key="music" data-sort-type="text">Music</th>
                                        <th scope="col" data-col-priority="tertiary" data-sort-key="copyright" data-sort-type="text">Copyright text</th>
                                        <th scope="col" data-col-priority="tertiary" data-sort-key="suggestion" data-sort-type="text">Date suggestion (not a confirmation)</th>
                                        <th scope="col" data-col-priority="primary">Select</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($rows as $r): ?>
                                    <tr>
                                        <td data-col-priority="primary"><a href="/manage/editor/editor2?song=<?= $h(rawurlencode((string)$r['SongId'])) ?>"><?= $h($r['SongbookAbbr']) ?> <?= $h($r['Number']) ?> — <?= $h($r['Title']) ?></a></td>
                                        <td data-col-priority="secondary"><?= (int)$r['LyricsPublicDomain'] === 1 ? ($r['LyricsPdConfirmedAt'] ? 'Confirmed' : 'Ticked, not confirmed') : '—' ?></td>
                                        <td data-col-priority="secondary"><?= (int)$r['MusicPublicDomain'] === 1 ? ($r['MusicPdConfirmedAt'] ? 'Confirmed' : 'Ticked, not confirmed') : '—' ?></td>
                                        <td data-col-priority="tertiary" class="small"><?= $h($r['Copyright']) ?></td>
                                        <td data-col-priority="tertiary" class="small">
                                            <?= $r['LyricsPdFromYear'] !== null ? 'Words from ' . $h($r['LyricsPdFromYear']) : 'Words: unknown' ?> ·
                                            <?= $r['MusicPdFromYear'] !== null ? 'Music from ' . $h($r['MusicPdFromYear']) : 'Music: unknown' ?>
                                        </td>
                                        <td data-col-priority="primary"><input class="form-check-input" type="checkbox" name="song_ids[]" value="<?= $h($r['SongId']) ?>" aria-label="Select <?= $h($r['Title']) ?>"></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div class="row g-2 align-items-end">
                        <div class="col-auto">
                            <label class="form-label small mb-1" for="pdr-which">What</label>
                            <select class="form-select form-select-sm" id="pdr-which" name="which">
                                <option value="both">Words and music</option><option value="lyrics">Words only</option><option value="music">Music only</option>
                            </select>
                        </div>
                        <div class="col-auto"><button class="btn btn-sm btn-success" type="submit" name="action" value="pd_confirm">Confirm selected</button></div>
                        <div class="col-auto"><button class="btn btn-sm btn-outline-secondary" type="submit" name="action" value="pd_unconfirm">Remove confirmation from selected</button></div>
                    </div>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </main>
    <!-- Sortable table headers (#644 / #844). -->
    <script type="module">
        import { bootSortableTables } from '/js/modules/admin-table-sort.js?v=<?= filemtime(dirname(__DIR__) . '/js/modules/admin-table-sort.js') ?>';
        bootSortableTables();
    </script>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-footer.php'; ?>
</body>
</html>
