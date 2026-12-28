<?php

declare(strict_types=1);

/**
 * iHymns — invite-only access for the alpha and beta sites, by user group (#2419, D-133)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the alpha site (early testers) and the beta site (public testers) can be made
 * "invite only". When that is switched on for a site, only people who are IN A USER GROUP
 * that has that site ticked (for example "MWBM Insiders") can see it, and global admins
 * can always get in. Everyone else sees a sign-in page. It is OFF for both sites until an
 * admin switches it on, and the live site is never affected.
 *
 * Detail:
 *  - One row, `channel_gate_channels`, holds the comma list of sites it is switched ON
 *    for (`alpha`, `beta`, or `none`). Only alpha and beta can be listed: anything else
 *    (the live site included) is dropped when read and when written, so the live site
 *    can never be gated by a wrong value.
 *  - Who passes (decided by the pure channelGateDecide(), the ONLY place that rule lives):
 *      switch off for this site  -> everyone (verdict 'open')
 *      a global admin            -> always passes, before anything else is looked at ('admin')
 *      in a group with the site ticked, and the membership has not ended -> passes ('group')
 *      anyone else               -> sees the sign-in page ('deny')
 *    The group question is answered by userGroupAllowsSite() in includes/user_groups.php.
 *  - The old single value `channel_gate_enabled` is NOT read any more: it was left on
 *    "not connected" while accounts were being set up, so it may be '1' without anybody
 *    meaning it. D-133 says the switch starts OFF.
 *  - The old role-based rows `access_alpha` / `access_beta` on the Staff permissions page
 *    are retired for the same reason: by default every signed-in role held them, so they
 *    could never have kept anybody out. They stay in the list so saved role maps still load.
 *  - FAIL OPEN on the switch: if the setting cannot be read, the gate stays open (as it
 *    always has), so a broken setting cannot lock every tester and admin out. FAIL CLOSED
 *    on the person: if the group question cannot be answered, a non-admin does not pass.
 *
 * @see includes/channel_gate.php         the gate that calls this on every public page
 * @see includes/user_groups.php          userGroupAllowsSite()
 * @see includes/channel_switch.php       the shared per-site switch reader
 * @see tests/php/test-channel-gate-sites.php
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'channel_switch.php';  /* channelSwitchEnabledHere() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'maintenance.php';     /* setAppSetting() */

/** The only sites that can be invite-only. The live site is never in this list. */
const CHANNEL_GATE_SITES = ['alpha', 'beta'];

/** Plain names for the two sites. */
const CHANNEL_GATE_SITE_LABELS = ['alpha' => 'Alpha (early testers)', 'beta' => 'Beta (public testers)'];

/** The settings row. */
const CHANNEL_GATE_SITES_KEY = 'channel_gate_channels';

/** PURE: keep only alpha and beta, canonical order, no repeats. */
function channelGateNormaliseSites(array $sites): array
{
    $want = array_map(static fn($s): string => strtolower(trim((string)$s)), $sites);
    return array_values(array_filter(CHANNEL_GATE_SITES, static fn(string $s): bool => in_array($s, $want, true)));
}

/** PURE: the stored text ('none' when empty, never an empty string). */
function channelGateCsv(array $sites): string
{
    $clean = channelGateNormaliseSites($sites);
    return $clean === [] ? 'none' : implode(',', $clean);
}

/**
 * Is invite-only switched ON for this site? Off by default; unreadable setting = off (fail open).
 *
 * @param ?callable $reader  test hook: function (string $key, string $default): string, may throw
 */
function channelGateOnFor(string $site, ?callable $reader = null): bool
{
    $site = strtolower(trim($site));
    if (!in_array($site, CHANNEL_GATE_SITES, true)) {
        return false;
    }
    return channelSwitchEnabledHere(CHANNEL_GATE_SITES_KEY, 'none', false, $reader, $site);
}

/**
 * The sites invite-only is ON for, read from the shared database. Unreadable = none.
 *
 * @return list<string>
 */
function channelGateSitesNow(): array
{
    $on = [];
    foreach (CHANNEL_GATE_SITES as $s) {
        if (channelGateOnFor($s, static fn(string $k, string $d): string => (string)(getAppSettingStrict($k, $d) ?? $d))) {
            $on[] = $s;
        }
    }
    return $on;
}

/**
 * Switch invite-only on for these sites (and off for the rest). The ONE writer.
 *
 * @param list<string> $sites
 * @return list<string> the sites now on
 */
function channelGateSetSites(\mysqli $db, array $sites): array
{
    $clean = channelGateNormaliseSites($sites);
    setAppSetting($db, CHANNEL_GATE_SITES_KEY, channelGateCsv($clean));
    if (function_exists('logActivity')) {
        logActivity('settings.channel_gate_change', 'app_setting', CHANNEL_GATE_SITES_KEY, ['sites' => $clean]);
    }
    return $clean;
}

/**
 * PURE: what happens to this visitor?
 *
 * @return string 'open' (switch off) | 'admin' (global admin, always) | 'group' (in an allowed group) | 'deny'
 */
function channelGateDecide(bool $switchOn, ?string $role, bool $inAllowedGroup): string
{
    if (!$switchOn) {
        return 'open';
    }
    if ($role === 'global_admin') {
        return 'admin';
    }
    return $inAllowedGroup ? 'group' : 'deny';
}

/**
 * Save the Staff permissions map and the invite-only ticks TOGETHER, in one transaction, so a failure
 * leaves neither half saved and the page can say so truthfully. A null $gateSites means "this form did
 * not carry the invite-only section" (a stale page), and the invite-only setting is then left exactly as
 * it is: an old form can never switch the gate off by accident.
 *
 * @param array<string,list<string>> $newMap
 * @param ?list<string> $gateSites
 * @return bool true only when everything asked for was saved
 */
function channelGateSaveWithEntitlements(\mysqli $db, array $newMap, ?array $gateSites): bool
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'entitlements.php';
    try {
        $db->begin_transaction();
        if ($gateSites !== null) {
            channelGateSetSites($db, $gateSites);
        }
        if (!saveEntitlementOverrides($newMap)) {
            throw new \RuntimeException('entitlement map not saved');
        }
        $db->commit();
        return true;
    } catch (\Throwable $_e) {
        try { $db->rollback(); } catch (\Throwable $_r) { /* nothing more to undo */ }
        return false;
    }
}
