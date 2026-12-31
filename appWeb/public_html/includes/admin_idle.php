<?php

declare(strict_types=1);

/**
 * iHymns — the admin "unused for too long" rule, pure part (#531, D-105, #2395)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: how long an administrator may be away before their sign-in no longer
 * counts, and the one test that says whether they have been.
 *
 * Detail: moved out of manage/includes/auth.php so includes/debug_mode.php,
 * which runs before any sign-in code is loaded, applies the same rule. No side
 * effects, no database.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/**
 * Idle window for /manage/ sessions (#531, changed by D-105 / #2395).
 *
 * ELI5: how long someone may leave the admin area unused before they must type
 * their password again. It used to be a fixed 30 minutes, but anyone with the
 * 30-day sign-in was let straight back in anyway, so the rule only broke forms
 * left open in other tabs. The default is now 30 days since last use, and an
 * admin can change it (setting `admin_idle_timeout_minutes`, 5 minutes to 30
 * days) without a code change.
 *
 * Detail: the longest useful value is 30 days, the life of the sign-in cookie; a
 * longer number could never be honoured, so it counts as 30 days (the settings
 * card refuses it and says so).
 */
const ADMIN_IDLE_DEFAULT_SECONDS = 30 * 86400;

/** The longest limit that means anything: the 30-day life of the sign-in itself. */
const ADMIN_IDLE_MAX_SECONDS = 30 * 86400;

/** The tblAppSettings key (minutes). Written only by /manage/configuration. */
const ADMIN_IDLE_SETTING_KEY = 'admin_idle_timeout_minutes';

/** Turn the raw setting text into seconds — PURE (tested). Bad values → default; too long → 30 days. */
function adminIdleLimitFromSetting(?string $raw): int
{
    $raw = trim((string)$raw);
    if ($raw === '' || !ctype_digit($raw) || strlen($raw) > 9) {
        return ADMIN_IDLE_DEFAULT_SECONDS;
    }
    $minutes = (int)$raw;
    if ($minutes < 5) {
        return ADMIN_IDLE_DEFAULT_SECONDS;
    }
    return min($minutes * 60, ADMIN_IDLE_MAX_SECONDS);
}

/** 'unknown' (never recorded), 'fresh' or 'stale' — PURE (tested). */
function adminIdleDecision(int $lastActive, int $now, int $limit): string
{
    if ($lastActive <= 0) {
        return 'unknown';
    }
    return (($now - $lastActive) > $limit) ? 'stale' : 'fresh';
}
