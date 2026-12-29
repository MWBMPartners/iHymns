<?php

declare(strict_types=1);

/**
 * iHymns — the Access area: tab registry and helpers (#2419, D-132)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the admin used to have separate pages for content locking, membership
 * levels, licences, special rules, feature access, groups and "check a person".
 * They are now five tabs on ONE page (/manage/access). This file is the single
 * list of those tabs: which old page each one shows, and which permission it
 * needs. The page (manage/access.php), the menu entry (admin-links.php) and the
 * old addresses (each old page calls accessAreaLegacyRedirect()) all read it,
 * so they cannot disagree (rule #35).
 *
 * Detail: each tab SHOWS the existing page's own code — nothing is copied. The
 * host includes the old page with a flag set (`$GLOBALS['_ihymnsAccessEmbed']`)
 * that makes the shared page-frame partials (head-libs, head-favicon,
 * admin-nav, admin-footer) draw nothing, captures the page's output and places
 * the page body inside the Access frame. Every old page still checks its OWN
 * permission when it runs, so a tab can never be wider than its old page was.
 *
 * Staff permissions (/manage/entitlements) answers a different question (which
 * admin jobs a ROLE may do), so it stays its own page (plan section 3.1). It is
 * listed in ACCESS_AREA_STANDALONE so the guard knows it is deliberate.
 *
 * @see manage/access.php                  the host page
 * @see tests/php/test-access-area.php     the guard (tree-derived, mutation-proven)
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/**
 * The tabs. Each tab has one or more VIEWS; a view is one old page.
 *   'page'        the old page's file stem under /manage/
 *   'entitlement' the permission that page checks for itself (kept exactly)
 */
const ACCESS_AREA_TABS = [
    'overview' => [
        'label' => 'Overview',
        'icon'  => 'bi-shield-shaded',
        'views' => [
            'main' => ['label' => 'Overview', 'page' => 'gating', 'entitlement' => 'manage_configuration'],
        ],
    ],
    'who' => [
        'label' => 'Who sees what',
        'icon'  => 'bi-stars',
        'views' => [
            'levels'   => ['label' => 'Membership levels', 'page' => 'tiers',          'entitlement' => 'manage_access_tiers'],
            'licences' => ['label' => 'Licences',          'page' => 'licence-types',  'entitlement' => 'manage_licence_types'],
            'features' => ['label' => 'Feature access',    'page' => 'feature-gating', 'entitlement' => 'manage_feature_gating'],
            'exports'  => ['label' => 'Exports',           'page' => 'export-settings', 'entitlement' => 'manage_configuration'],
        ],
    ],
    'groups' => [
        'label' => 'Groups and testers',
        'icon'  => 'bi-people-fill',
        'views' => [
            'main'       => ['label' => 'Groups and testers', 'page' => 'groups', 'entitlement' => 'manage_user_groups'],
            'exceptions' => ['label' => 'Screenshot exceptions', 'page' => 'capture-exceptions', 'entitlement' => 'manage_capture_exceptions'],
        ],
    ],
    'rules' => [
        'label' => 'Special rules',
        'icon'  => 'bi-shield-lock',
        'views' => [
            'main' => ['label' => 'Special rules', 'page' => 'restrictions', 'entitlement' => 'manage_content_restrictions'],
        ],
    ],
    'check' => [
        'label' => 'Check a person',
        'icon'  => 'bi-person-check',
        'views' => [
            'main' => ['label' => 'Check a person', 'page' => 'access-check', 'entitlement' => 'view_users'],
        ],
    ],
];

/** Old page stem => [tab, view]. Every old address opens its matching tab. */
const ACCESS_AREA_LEGACY = [
    'gating'         => ['overview', 'main'],
    'tiers'          => ['who', 'levels'],
    'licence-types'  => ['who', 'licences'],
    'feature-gating' => ['who', 'features'],
    'export-settings' => ['who', 'exports'],
    'groups'         => ['groups', 'main'],
    'capture-exceptions' => ['groups', 'exceptions'],
    'restrictions'   => ['rules', 'main'],
    'access-check'   => ['check', 'main'],
];

/** Old addresses that deliberately stay their own page (and why). */
const ACCESS_AREA_STANDALONE = [
    'entitlements' => 'Staff permissions answer a different question (which admin jobs a role may do), so they stay a separate page linked from Access.',
];

/** True while an old page is being drawn inside the Access frame. */
function accessAreaEmbedding(): bool
{
    return !empty($GLOBALS['_ihymnsAccessEmbed']);
}

/**
 * The tabs and views a role may open, in tab order. A view is kept only if the
 * role holds that old page's own permission; a tab is kept only if it keeps a view.
 *
 * @return array<string, array{label:string, icon:string, views:array<string, array{label:string, page:string, entitlement:string}>}>
 */
function accessAreaVisibleTabs(?string $role): array
{
    $out = [];
    foreach (ACCESS_AREA_TABS as $tabKey => $tab) {
        $views = [];
        foreach ($tab['views'] as $viewKey => $view) {
            if (userHasEntitlement($view['entitlement'], $role)) {
                $views[$viewKey] = $view;
            }
        }
        if ($views !== []) {
            $tab['views'] = $views;
            $out[$tabKey] = $tab;
        }
    }
    return $out;
}

/** True when the role can open at least one tab (used by the menu entry). */
function accessAreaAnyVisible(?string $role): bool
{
    return accessAreaVisibleTabs($role) !== [];
}

/**
 * An old address, visited by a browser (a plain page GET), is sent to its tab.
 * Posts (form saves) and the page's own data requests are NOT redirected, so
 * every old form and script keeps working untouched. Call it right AFTER the
 * page's own permission check.
 */
function accessAreaLegacyRedirect(string $legacyPage): void
{
    if (accessAreaEmbedding()) {
        return;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        return;
    }
    if (isset($_GET['action']) || isset($_GET['respond'])) {
        return;
    }
    if (strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
        || str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
        return;
    }
    $target = ACCESS_AREA_LEGACY[$legacyPage] ?? null;
    if ($target === null) {
        return;
    }
    $query = ['tab' => $target[0]];
    if ($target[1] !== 'main') {
        $query['view'] = $target[1];
    }
    foreach ($_GET as $k => $v) {
        if ($k !== 'tab' && $k !== 'view') {
            $query[$k] = $v;
        }
    }
    header('Location: /manage/access?' . http_build_query($query), true, 302);
    exit;
}

/** Hidden inputs that keep a GET form inside the current tab (used by embedded filter forms). */
function accessAreaHiddenInputs(): string
{
    if (!accessAreaEmbedding()) {
        return '';
    }
    $html = '';
    foreach (['tab', 'view'] as $k) {
        if (isset($_GET[$k]) && is_string($_GET[$k])) {
            $html .= '<input type="hidden" name="' . $k . '" value="'
                . htmlspecialchars($_GET[$k], ENT_QUOTES, 'UTF-8') . '">';
        }
    }
    return $html;
}

/**
 * Split a captured full page into what belongs in the Access frame's <head>
 * (extra styles and scripts, never the title or meta) and its body content.
 * The page's own top heading is lowered to level 2 so Access keeps the only h1.
 *
 * @return array{head:string, body:string}
 */
function accessAreaSplitPage(string $html): array
{
    $head = '';
    if (preg_match('~<head[^>]*>(.*?)</head>~is', $html, $m)) {
        $head = preg_replace(['~<title\b.*?</title>~is', '~<meta\b[^>]*>~i'], '', $m[1]) ?? '';
    }
    $body = $html;
    if (preg_match('~<body[^>]*>(.*)</body>~is', $html, $m)) {
        $body = $m[1];
    }
    $body = preg_replace(['~<h1(\s|>)~i', '~</h1>~i'], ['<h2$1', '</h2>'], $body) ?? $body;
    return ['head' => trim($head), 'body' => $body];
}
