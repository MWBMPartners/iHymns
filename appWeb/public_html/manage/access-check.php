<?php

declare(strict_types=1);

/**
 * iHymns — Admin: Check a Person (#2419 phase 1) — read only
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: pick a person (and, if you like, a song) and read, in plain sentences,
 * what they would see and which setting is responsible. Nothing here changes
 * anything, and no song words are ever shown.
 *
 * The answers come from includes/access_check_person.php, which asks the same
 * code that decides for real readers (no second copy of any rule). The page is
 * a plain GET form, so it works without JavaScript and on a phone.
 *
 * Gate: view_users — the SAME entitlement the menu entry advertises (rule #1587)
 * and the same as the Users page the person is found on (plan 3.7).
 *
 * @see includes/access_check_person.php   the report builder (also used by the API action admin_access_check)
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'access_check_person.php';

requireAuth();
$currentUser = getCurrentUser();
if (!$currentUser || !userHasEntitlement('view_users', $currentUser['role'] ?? null)) {
    adminDenyEntitlement('view_users');
}
$activePage = 'access-check';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'access-area.php';
accessAreaLegacyRedirect('access-check'); /* #2419: the old address opens its tab in /manage/access */

$q        = trim((string)($_GET['q'] ?? ''));
$userId   = (int)($_GET['user'] ?? 0);
$songId   = trim((string)($_GET['song'] ?? ''));
$platform = (string)($_GET['platform'] ?? 'PWA');

$matches   = [];
$report    = null;
$pageError = null;
$notFound  = false;

try {
    $db = getDbMysqli();
    if ($userId > 0) {
        $report   = accessCheckPersonReport($db, $userId, $songId, $platform);
        $notFound = $report === null;
    } elseif ($q !== '') {
        $matches = accessCheckPersonFind($db, $q);
        if (count($matches) === 1) {
            /* One match: go straight to the answer. */
            header('Location: /manage/access-check?user=' . $matches[0]['id'] . '&song=' . rawurlencode($songId) . '&platform=' . rawurlencode($platform));
            exit;
        }
    }
} catch (\Throwable $e) {
    error_log('[access-check] ' . $e->getMessage());
    $pageError = 'The check could not be completed. Please try again; if it keeps failing, ask a global admin to look at the server log.';
}

/** Escape for HTML. */
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Check a Person — iHymns Admin</title>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-libs.php'; ?>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-favicon.php'; ?>
</head>
<body>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-nav.php'; ?>

    <div class="container-admin py-4">

        <h1 class="h4 mb-2"><i aria-hidden="true" class="bi bi-person-check me-2"></i>Check a Person</h1>
        <p class="text-secondary small mb-4">
            See what a person would be able to see and do, and why. This page only reads: it changes nothing
            and never shows a song&rsquo;s words. It asks the same checks real readers go through.
        </p>

        <?php if ($pageError !== null): ?>
            <div class="alert alert-danger py-2" role="alert"><?= $h($pageError) ?></div>
        <?php endif; ?>

        <form method="get" action="/manage/access-check" class="card-admin p-3 mb-4" role="search">
            <div class="row g-3 align-items-end">
                <div class="col-12 col-md-5">
                    <label for="ac-q" class="form-label small mb-1">Person (name, username, email or number)</label>
                    <input type="search" class="form-control" id="ac-q" name="q" maxlength="100"
                           value="<?= $h($q !== '' ? $q : ($report['person']['username'] ?? '')) ?>" autocomplete="off">
                </div>
                <div class="col-12 col-md-3">
                    <label for="ac-song" class="form-label small mb-1">Song number (optional)</label>
                    <input type="text" class="form-control" id="ac-song" name="song" maxlength="30"
                           placeholder="e.g. CP-123" value="<?= $h($songId) ?>">
                </div>
                <div class="col-6 col-md-2">
                    <label for="ac-platform" class="form-label small mb-1">Using</label>
                    <select class="form-select" id="ac-platform" name="platform">
                        <?php foreach (['PWA' => 'The website', 'Apple' => 'Apple app', 'Android' => 'Android app'] as $val => $lbl): ?>
                            <option value="<?= $h($val) ?>"<?= $platform === $val ? ' selected' : '' ?>><?= $h($lbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-2 d-grid">
                    <button type="submit" class="btn btn-primary"><i aria-hidden="true" class="bi bi-search me-1"></i>Check</button>
                </div>
            </div>
            <?php if ($report !== null): ?>
                <input type="hidden" name="user" value="<?= (int)$report['person']['id'] ?>">
            <?php endif; ?>
        </form>

        <?php if ($q !== '' && $userId === 0 && $pageError === null): ?>
            <div class="card-admin p-3 mb-4" aria-live="polite">
                <?php if ($matches === []): ?>
                    <p class="mb-0">No one matches &ldquo;<?= $h($q) ?>&rdquo;. Try part of a name, a username or an email address.</p>
                <?php else: ?>
                    <h2 class="h6 mb-2">Which person?</h2>
                    <ul class="list-unstyled mb-0">
                        <?php foreach ($matches as $m): ?>
                            <li class="py-1">
                                <a href="/manage/access-check?user=<?= (int)$m['id'] ?>&amp;song=<?= rawurlencode($songId) ?>&amp;platform=<?= rawurlencode($platform) ?>">
                                    <?= $h($m['displayName'] !== '' ? $m['displayName'] : $m['username']) ?>
                                </a>
                                <span class="text-secondary small">(<?= $h($m['username']) ?>, <?= $h(str_replace('_', ' ', $m['role'])) ?><?= $m['isActive'] ? '' : ', not active' ?>)</span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($notFound): ?>
            <div class="alert alert-warning py-2" role="alert">There is no person with that number.</div>
        <?php endif; ?>

        <?php if ($report !== null): ?>
            <?php $p = $report['person']; ?>
            <div aria-live="polite">
            <h2 class="h5 mb-3">
                <?= $h(trim($p['displayName']) !== '' ? $p['displayName'] : $p['username']) ?>
                <span class="text-secondary small">(<?= $h($p['username']) ?>, <?= $h(str_replace('_', ' ', $p['role'])) ?><?= $p['isActive'] ? '' : ', not active' ?>)</span>
            </h2>

            <div class="card-admin p-3 mb-3">
                <h3 class="h6">Membership level</h3>
                <p class="mb-0"><?= $h($report['level']['sentence']) ?></p>
                <p class="small mb-0 mt-2"><a href="/manage/tiers">See or change the membership levels</a> &middot; <a href="/manage/users">Change this person&rsquo;s level (Users)</a></p>
            </div>

            <div class="card-admin p-3 mb-3">
                <h3 class="h6">What their level allows</h3>
                <p class="text-secondary small"><?= $h($report['contentLocking']['sentence']) ?></p>
                <ul class="mb-0">
                    <?php foreach ($report['abilities'] as $a): ?>
                        <li><?= $a['allowed'] ? 'Can' : 'Cannot' ?> <?= $h($a['label']) ?></li>
                    <?php endforeach; ?>
                </ul>
                <p class="small mb-0 mt-2"><a href="/manage/gating">Content Access (the content locking switch)</a></p>
            </div>

            <div class="card-admin p-3 mb-3">
                <h3 class="h6">Public-domain rule, site by site</h3>
                <ul class="mb-0">
                    <?php foreach ($report['publicDomain'] as $s): ?>
                        <li><?= $h($s['sentence']) ?></li>
                    <?php endforeach; ?>
                </ul>
                <p class="small mb-0 mt-2"><a href="/manage/configuration?topic=content#pd-scope">Public-domain rule (Settings)</a> &middot; <a href="/manage/public-domain-review">Public-domain review</a></p>
            </div>

            <div class="card-admin p-3 mb-3">
                <h3 class="h6">Licences, churches and groups</h3>
                <p class="mb-1"><?= $h($report['licences']['sentence']) ?></p>
                <p class="mb-1"><?= $report['churches'] ? 'Member of: ' . $h(implode(', ', $report['churches'])) . '.' : 'Not a member of any church or organisation.' ?></p>
                <p class="mb-0"><?= $h($report['groups']['sentence']) ?></p>
            </div>

            <div class="card-admin p-3 mb-3">
                <h3 class="h6">Screenshot permission</h3>
                <?php foreach (($report['screenshot']['sites'] ?? []) as $shotLine): ?>
                    <p class="mb-1"><?= $h($shotLine['sentence']) ?></p>
                <?php endforeach; ?>
            </div>

            <?php if ($report['song'] !== null): $sg = $report['song']; ?>
                <div class="card-admin p-3 mb-3">
                    <h3 class="h6">This song<?= !empty($sg['found']) ? ': ' . $h($sg['title']) . ' (' . $h($sg['songId']) . ')' : '' ?></h3>
                    <?php if (empty($sg['found'])): ?>
                        <p class="mb-0"><?= $h($sg['sentence']) ?></p>
                    <?php else: ?>
                        <p class="mb-1"><?= $h($sg['specialRules']['sentence']) ?></p>
                        <ul class="mb-0">
                            <?php foreach ($sg['publicDomain'] as $s): ?>
                                <li><?= $h($s['sentence']) ?></li>
                            <?php endforeach; ?>
                        </ul>
                        <p class="small mb-0 mt-2"><a href="/manage/restrictions">Special rules</a></p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            </div>
        <?php endif; ?>

    </div>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-footer.php'; ?>
</body>
</html>
