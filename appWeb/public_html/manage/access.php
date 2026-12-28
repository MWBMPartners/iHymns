<?php

declare(strict_types=1);

/**
 * iHymns — Admin: Access (#2419, D-132) — one page, five tabs
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: everything about "who can see what" lives here, as tabs: Overview,
 * Who sees what, Groups and testers, Special rules and Check a person. Each
 * tab shows the page that used to be separate. Nothing was copied: this page
 * runs the old page and puts its content inside this frame, so there is only
 * ever one copy of each rule and form. The old addresses still work and open
 * the matching tab.
 *
 * Gate: a person sees only the tabs whose old page they were allowed to open,
 * and each old page still checks its own permission when it runs. Merging the
 * pages gives nobody a new power. A direct link to a tab the person may not
 * use answers 403 naming that tab's permission, exactly as the old page did.
 * The menu entry advertises manage_access_tiers (the widest ordinary
 * permission here) and is also shown to anyone who can open any tab.
 *
 * @see includes/access-area.php   the tab list, old-address map and helpers
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'access-area.php';

requireAuth();
$currentUser = getCurrentUser();
$_accRole = $currentUser['role'] ?? null;
if (!$currentUser
    || (!userHasEntitlement('manage_access_tiers', $_accRole) && !accessAreaAnyVisible($_accRole))) {
    adminDenyEntitlement('manage_access_tiers');
}

$_accTabs = accessAreaVisibleTabs($_accRole);

/* Work out which tab and view were asked for. */
$_accWantTab  = (string)($_GET['tab'] ?? '');
$_accWantView = (string)($_GET['view'] ?? '');
if ($_accWantTab !== '' && isset(ACCESS_AREA_TABS[$_accWantTab]) && !isset($_accTabs[$_accWantTab])) {
    /* A real tab, but this person may not open it: refuse like the old page did. */
    $_accDeniedViews = ACCESS_AREA_TABS[$_accWantTab]['views'];
    $_accFirst = $_accDeniedViews[$_accWantView] ?? reset($_accDeniedViews);
    adminDenyEntitlement($_accFirst['entitlement']);
}
$_accTab = isset($_accTabs[$_accWantTab]) ? $_accWantTab : (string)array_key_first($_accTabs);
$_accViews = $_accTabs[$_accTab]['views'];
if ($_accWantView !== '' && isset(ACCESS_AREA_TABS[$_accTab]['views'][$_accWantView]) && !isset($_accViews[$_accWantView])) {
    adminDenyEntitlement(ACCESS_AREA_TABS[$_accTab]['views'][$_accWantView]['entitlement']);
}
$_accView = isset($_accViews[$_accWantView]) ? $_accWantView : (string)array_key_first($_accViews);
$_accPage = $_accViews[$_accView]['page'];

/* Run the old page inside the frame. Its own gate, form handling and redirects
   all run as before; only its page frame (head, menu, footer) is switched off. */
$GLOBALS['_ihymnsAccessEmbed'] = true;
ob_start();
include __DIR__ . DIRECTORY_SEPARATOR . $_accPage . '.php';
$_accCaptured = (string)ob_get_clean();
$GLOBALS['_ihymnsAccessEmbed'] = false;

$_accSplit  = accessAreaSplitPage($_accCaptured);
$activePage = 'access';
$currentUser = getCurrentUser();

$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$_accUrl = static function (string $tab, string $view = 'main'): string {
    $q = ['tab' => $tab];
    if ($view !== 'main') {
        $q['view'] = $view;
    }
    return '/manage/access?' . http_build_query($q);
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Access — iHymns Admin</title>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-libs.php'; ?>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-favicon.php'; ?>
    <?= $_accSplit['head'] ?>

</head>
<body>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-nav.php'; ?>

    <div class="container-admin pt-4">
        <h1 class="h4 mb-2"><i aria-hidden="true" class="bi bi-shield-shaded me-2"></i>Access</h1>
        <p class="text-secondary small mb-3">
            Who can see which songs and files, who can take screenshots, and why.
            <?php if (userHasEntitlement('manage_entitlements', $_accRole)): ?>
                <a href="/manage/entitlements">Staff permissions</a> (which admin jobs each role may do) are a separate page.
            <?php endif; ?>
        </p>

        <nav aria-label="Access sections" class="mb-3" style="overflow-x:auto;">
            <ul class="nav nav-tabs flex-nowrap text-nowrap">
                <?php foreach ($_accTabs as $tk => $tab): ?>
                    <li class="nav-item">
                        <a class="nav-link<?= $tk === $_accTab ? ' active' : '' ?>"
                           href="<?= $h($_accUrl($tk, (string)array_key_first($tab['views']))) ?>"
                           <?= $tk === $_accTab ? 'aria-current="page"' : '' ?>>
                            <i aria-hidden="true" class="bi <?= $h($tab['icon']) ?> me-1"></i><?= $h($tab['label']) ?>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </nav>

        <?php if (count($_accViews) > 1): ?>
            <nav aria-label="<?= $h($_accTabs[$_accTab]['label']) ?> sections" class="mb-3" style="overflow-x:auto;">
                <ul class="nav nav-pills flex-nowrap text-nowrap">
                    <?php foreach ($_accViews as $vk => $view): ?>
                        <li class="nav-item">
                            <a class="nav-link py-1<?= $vk === $_accView ? ' active' : '' ?>"
                               href="<?= $h($_accUrl($_accTab, $vk)) ?>"
                               <?= $vk === $_accView ? 'aria-current="page"' : '' ?>><?= $h($view['label']) ?></a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </nav>
        <?php endif; ?>
    </div>

<?= $_accSplit['body'] ?>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-footer.php'; ?>
</body>
</html>
