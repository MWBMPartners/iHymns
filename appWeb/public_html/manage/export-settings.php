<?php

declare(strict_types=1);

/**
 * iHymns — Admin: the export rule's three settings (#2439 step 9, D-148, D-151)
 *
 * ELI5: only admins may export every song. This page is where a Global Admin says on which of the three sites that
 * rule is switched on, which songs count as public domain for exports, and whether churches may choose that for
 * their own members. It is the "Exports" view inside /manage/access.
 *
 * Global Admin only, web only (no API twin: it is a gating switch), every change logged. Switching the rule OFF for a
 * site needs a typed confirmation. All reads and writes go through includes/export_settings.php.
 *
 * @see tests/php/test-export-settings-page.php
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'export_settings.php';

adminRequireSignedIn();
$currentUser = getCurrentUser();
if (!$currentUser || !userHasEntitlement('manage_configuration', $currentUser['role'] ?? null)) {
    adminDenyEntitlement('manage_configuration');
}
$activePage = 'access';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'access-area.php';
accessAreaLegacyRedirect('export-settings'); /* a direct visit opens its view in /manage/access */

/** The word to type to switch the rule off on a site. */
const EXPORT_SETTINGS_OFF_WORD = 'SWITCH OFF';

$error   = '';
$success = '';
$db      = getDbMysqli();
$role    = (string)($currentUser['role'] ?? '');

/** The sites the rule is on for now; an unreadable setting counts as all of them, as the rule itself does. */
$readSites = static function () use ($db): array {
    try {
        return exportRuleSitesFromStored(getAppSettingStrict(EXPORT_RULE_SITES_KEY, null, $db));
    } catch (\Throwable $e) {
        error_log('[manage/export-settings.php] ' . $e->getMessage());
        return EXPORT_RULE_SITES;
    }
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCsrfRequest((string)($_POST['csrf_token'] ?? ''))) {
        adminDenyCsrf();
    }
    try {
        $sites  = array_values(array_intersect(EXPORT_RULE_SITES, array_map('strval', (array)($_POST['sites'] ?? []))));
        $basis  = (string)($_POST['pd_basis'] ?? '');
        $choice = (string)($_POST['org_choice'] ?? '');
        $before = $readSites();
        $off    = array_values(array_diff($before, $sites));

        if ((string)($_POST['action'] ?? '') !== 'save_export_settings') {
            $error = 'Unknown action.';
        } elseif ($role !== 'global_admin') {
            http_response_code(403);
            $error = 'Only a Global Admin can change these settings.';
        } elseif (!in_array($basis, EXPORT_PD_BASES, true) || !in_array($choice, EXPORT_PD_ORG_CHOICES, true)) {
            http_response_code(400);
            $error = 'Nothing was changed: choose an answer for both public-domain questions.';
        } elseif ($off !== [] && trim((string)($_POST['confirm'] ?? '')) !== EXPORT_SETTINGS_OFF_WORD) {
            http_response_code(400);
            $error = 'Nothing was changed. To switch the rule off for a site, type ' . EXPORT_SETTINGS_OFF_WORD . ' exactly.';
        } else {
            $was = ['sites' => $before, 'pd_basis' => exportPdBasisGlobal($db), 'org_choice' => exportPdOrgChoiceMode($db)];
            $now = ['sites' => $sites, 'pd_basis' => $basis, 'org_choice' => $choice];
            exportRuleSetSites($db, $sites, $role);
            exportPdBasisSet($db, $basis, $role);
            exportPdOrgChoiceSet($db, $choice, $role);
            logActivity('app_setting.update', 'app_setting', EXPORT_RULE_SITES_KEY, ['from' => $was, 'to' => $now]);
            $success = 'Export settings saved.';
        }
    } catch (\Throwable $e) {
        error_log('[manage/export-settings.php] ' . $e->getMessage());
        http_response_code(500);
        $error = 'Database error — check the server logs. Some settings may not have been saved; check them below.';
    }
}

$sitesOn = $readSites();
$basis   = exportPdBasisGlobal($db);
$choice  = exportPdOrgChoiceMode($db);
$canSave = $role === 'global_admin';
$csrf    = csrfToken();
$siteLabels = ['alpha' => 'Alpha (dev)', 'beta' => 'Beta', 'production' => 'Live'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Export settings — iHymns Admin</title>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-libs.php'; ?>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-favicon.php'; ?>
</head>
<body>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-nav.php'; ?>

    <div class="container-admin py-4">

        <h1 class="h4 mb-3"><i aria-hidden="true" class="bi bi-box-arrow-up me-2"></i>Export settings</h1>

        <p class="small text-secondary">
            While the export rule is on, admins may export every song. Everyone else gets only the songs they have
            access to, in files and printouts, and is told what was left out.
        </p>

        <?php if (!exportRuleReleased()): ?>
            <div class="alert alert-info" role="status">
                The export rule is not in force yet. What you save here takes effect when the rule is released.
            </div>
        <?php endif; ?>
        <?php if ($success): ?><div class="alert alert-success" role="status"><?= htmlspecialchars($success) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <form data-unsaved="off" data-unsaved-reason="A few ticks and choices with a typed confirmation: nothing is written out that could be lost" method="post" action="/manage/access?tab=who&amp;view=exports" class="card-admin p-3 mb-4">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="action" value="save_export_settings">
            <fieldset <?= $canSave ? '' : 'disabled' ?>>

                <fieldset class="mb-3">
                    <legend class="h6">Switch the export rule on for these sites</legend>
                    <?php foreach (EXPORT_RULE_SITES as $s): ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="sites[]" value="<?= $s ?>" id="export-site-<?= $s ?>" <?= in_array($s, $sitesOn, true) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="export-site-<?= $s ?>"><?= htmlspecialchars($siteLabels[$s]) ?></label>
                        </div>
                    <?php endforeach; ?>
                </fieldset>

                <fieldset class="mb-3">
                    <legend class="h6">Which songs count as public domain for exports</legend>
                    <?php foreach (['confirmed' => 'Only songs a person has checked and confirmed (recommended)',
                                    'flagged'   => 'Every song marked public domain, even if only an import marked it'] as $v => $label): ?>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="pd_basis" value="<?= $v ?>" id="export-basis-<?= $v ?>" <?= $basis === $v ? 'checked' : '' ?>>
                            <label class="form-check-label" for="export-basis-<?= $v ?>"><?= htmlspecialchars($label) ?></label>
                        </div>
                    <?php endforeach; ?>
                </fieldset>

                <fieldset class="mb-3">
                    <legend class="h6">Which organisations may make that choice for their own members</legend>
                    <?php foreach (['none'     => 'None: the answer above applies to everyone',
                                    'selected' => 'Only organisations you have picked',
                                    'all'      => 'Every organisation'] as $v => $label): ?>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="org_choice" value="<?= $v ?>" id="export-orgs-<?= $v ?>" <?= $choice === $v ? 'checked' : '' ?>>
                            <label class="form-check-label" for="export-orgs-<?= $v ?>"><?= htmlspecialchars($label) ?></label>
                        </div>
                    <?php endforeach; ?>
                    <p class="form-text">The organisation&rsquo;s own setting, and picking organisations, are not built yet.</p>
                </fieldset>

                <div class="mb-3">
                    <label class="form-label" for="export-confirm">To switch the rule off for a site, type <code><?= EXPORT_SETTINGS_OFF_WORD ?></code></label>
                    <input class="form-control" type="text" name="confirm" id="export-confirm" autocomplete="off">
                </div>

                <button type="submit" class="btn btn-primary">Save</button>
            </fieldset>
            <?php if (!$canSave): ?><p class="form-text mb-0">Only a Global Admin can change these settings.</p><?php endif; ?>
        </form>
    </div>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-footer.php'; ?>
</body>
</html>
