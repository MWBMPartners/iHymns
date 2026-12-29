<?php

declare(strict_types=1);

/**
 * iHymns — content locking, switched on ONE SITE AT A TIME (#2419, D-132)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: iHymns runs as three copies of the website (alpha for early testers,
 * beta for public testers, and the live "production" site) that share ONE
 * database. "Content locking" (the old `content_gating_enabled` switch) makes
 * membership levels and special rules count. It used to be ONE switch for all
 * three copies, so the first real test happened on the live site. Now each
 * copy has its own on/off. This file is the ONLY place that answers "is it on
 * here?" and the ONLY place that changes it, so the readers cannot disagree.
 *
 * Detail:
 *  - The new value is one row, `content_gating_channels`, holding the comma
 *    list of sites it is ON for (`alpha,beta`), or the word `none`. Same shape
 *    as `search_visibility_channels` and `pd_scope_channels`.
 *  - MIGRATION SAFETY (D-132: "if it is off everywhere now, it stays off
 *    everywhere"). While the new row does not exist yet, the reader falls back
 *    to the old single `content_gating_enabled` value for every site. The
 *    migration (`migrate-add-content-gating-channels.php`) then copies the old
 *    value across: '1' becomes all three sites, anything else becomes `none`.
 *  - TWO-STEP RULE for shared storage: the three sites share one database and
 *    do not all deploy at the same moment, so the OLD key keeps being written
 *    too, as a conservative mirror: it is '1' only when ALL THREE sites are on.
 *    A site still running older code therefore never turns locking on for
 *    itself by accident (it can only err on the side of "off"). The mirror can
 *    be dropped once every site runs this code.
 *  - A FAILED READ IS "ON" (D-179): if the switch cannot be read, this site
 *    behaves as locked until it can, so locked words are not shown by accident.
 *    The failed read is also noted (access_check_failure.php), so no device is
 *    told to delete a saved copy because of it. A settings table that was never
 *    created is not a fault: locking is then off.
 *  - The answer is a verified no-op when off: every caller still tests
 *    `contentGatingEnabled()` / `contentLockEnabledHere()` first.
 *
 * @see includes/content_gating.php   contentGatingEnabled() delegates here
 * @see includes/access_presets.php   the ready-made choices call contentLockSetSites()
 * @see tests/php/test-content-lock-sites.php
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php';  /* ihymns_environment(), ihymns_parse_channels_csv() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'maintenance.php';  /* getAppSetting(), setAppSetting() */

/** The three sites, in the order they are shown and stored. Typed once. */
const CONTENT_LOCK_ALL_SITES = ['alpha', 'beta', 'production'];

/** Plain names for the three sites (the admin never sees the word "channel"). */
const CONTENT_LOCK_SITE_LABELS = [
    'alpha'      => 'Alpha (early testers)',
    'beta'       => 'Beta (public testers)',
    'production' => 'Live site',
];

/** The new per-site row. */
const CONTENT_LOCK_SITES_KEY = 'content_gating_channels';

/** What getAppSetting() returns when the new row does not exist yet (cannot be a real stored value). */
const CONTENT_LOCK_UNSET = '__unset__';

/** PURE: keep only the real site words, in canonical order, no repeats. */
function contentLockNormaliseSites(array $sites): array
{
    $want = array_map(static fn($s): string => strtolower(trim((string)$s)), $sites);
    return array_values(array_filter(CONTENT_LOCK_ALL_SITES, static fn(string $s): bool => in_array($s, $want, true)));
}

/** PURE: the stored text for a list of sites ('none' when empty, never an empty string). */
function contentLockCsv(array $sites): string
{
    $clean = contentLockNormaliseSites($sites);
    return $clean === [] ? 'none' : implode(',', $clean);
}

/**
 * PURE: which sites is locking ON for, given the two stored values?
 *
 * @param ?string $perSite the new row's value, or null / CONTENT_LOCK_UNSET when the row does not exist
 * @param ?string $legacy  the old single `content_gating_enabled` value
 * @return list<string>
 */
function contentLockSitesFromStored(?string $perSite, ?string $legacy): array
{
    if ($perSite !== null && $perSite !== CONTENT_LOCK_UNSET) {
        return contentLockNormaliseSites(ihymns_parse_channels_csv($perSite));
    }
    return trim((string)$legacy) === '1' ? CONTENT_LOCK_ALL_SITES : [];
}

/** PURE: is locking on for this one site? */
function contentLockResolve(?string $perSite, ?string $legacy, string $site): bool
{
    return in_array(strtolower(trim($site)), contentLockSitesFromStored($perSite, $legacy), true);
}

/**
 * The sites locking is ON for right now (read from the shared database).
 *
 * @return list<string>
 */
function contentLockSitesNow(): array
{
    if (!function_exists('getAppSetting')) {
        return [];
    }
    return contentLockSitesFromStored(
        getAppSetting(CONTENT_LOCK_SITES_KEY, CONTENT_LOCK_UNSET),
        getAppSetting('content_gating_enabled', '0')
    );
}

/**
 * The same answer as contentLockSitesNow(), read STRAIGHT from the database on the given connection
 * with no memory of this request. A failed read THROWS instead of reading as "off", for the places
 * that are about to change the setting and must never plan from a guess.
 *
 * @return list<string>
 */
function contentLockSitesStrict(\mysqli $db): array
{
    return contentLockSitesFromStored(
        getAppSettingStrict(CONTENT_LOCK_SITES_KEY, CONTENT_LOCK_UNSET, $db),
        getAppSettingStrict('content_gating_enabled', '0', $db)
    );
}

/**
 * Is content locking ON for the copy of the site that is running this code?
 * The one reader. A failed read of the switch answers ON (D-179, see the file notes).
 */
function contentLockEnabledHere(): bool
{
    if (function_exists('getAppSetting') && function_exists('appSettingFailures')) {
        $perSite  = getAppSetting(CONTENT_LOCK_SITES_KEY, CONTENT_LOCK_UNSET);
        getAppSetting('content_gating_enabled', '0');
        $failures = appSettingFailures();
        /* The old single switch only counts while the per-site row is missing. */
        if (isset($failures[CONTENT_LOCK_SITES_KEY])
            || ($perSite === CONTENT_LOCK_UNSET && isset($failures['content_gating_enabled']))) {
            return true;
        }
    }
    return in_array(ihymns_environment(), contentLockSitesNow(), true);
}

/**
 * Set the sites content locking is ON for. The ONE writer (the old single key
 * is written here too, as the conservative mirror described above).
 *
 * Callers decide WHETHER it is safe (the wizard checks preconditions first; the
 * switch-off path never checks anything, because turning locking off must always work).
 *
 * @param list<string> $sites
 * @return list<string> the sites now on (read back from what was written)
 */
function contentLockSetSites(\mysqli $db, array $sites): array
{
    $clean = contentLockNormaliseSites($sites);
    setAppSetting($db, 'content_gating_channels', contentLockCsv($clean));
    setAppSetting($db, 'content_gating_enabled', count($clean) === count(CONTENT_LOCK_ALL_SITES) ? '1' : '0');
    return $clean;
}
