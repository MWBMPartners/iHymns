<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns — Content locking, one site at a time (#2419, D-132)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE (ELI5):
 * Content locking used to be ONE on/off for all three copies of the site
 * (alpha, beta, live). It is now one on/off PER site, stored in the new
 * settings row `content_gating_channels` (a comma list such as `alpha,beta`,
 * or `none`). This copies the old single value across so nothing changes:
 *   - old value '1'            -> `alpha,beta,production` (on everywhere, as before)
 *   - old value '0' or missing -> `none`                  (off everywhere, as before)
 * D-132: "if it is off everywhere now, it stays off everywhere".
 *
 * SAFE TO RE-RUN: INSERT IGNORE, so a value an admin has already set per site
 * is never overwritten. Until this runs, the code falls back to the old single
 * value for every site, so it is safe to deploy the code first (the three sites
 * share one database and do not deploy at the same moment).
 *
 * The old single row `content_gating_enabled` is NOT removed: it is kept as a
 * conservative mirror (see includes/content_lock_sites.php).
 *
 * @migration-modifies tblAppSettings (seeds content_gating_channels from content_gating_enabled)
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-add-content-gating-channels.php
 *   Web:  /manage/setup-database -> "Content locking per site (#2419)" button
 *
 * @requires PHP 8.1+ with mysqli extension
 */

if (PHP_SAPI === 'cli') {
    if (!function_exists('getDbMysqli')) {
        require_once dirname(__DIR__) . '/public_html/includes/db_mysql.php';
    }
    $isCli = true;
} else {
    if (!defined('IHYMNS_SETUP_DASHBOARD')) {
        if (!function_exists('isAuthenticated')) {
            require_once dirname(__DIR__) . '/public_html/manage/includes/auth.php';
        }
        if (!isAuthenticated()) {
            http_response_code(401);
            exit('Authentication required.');
        }
        $u = getCurrentUser();
        if (!$u || $u['role'] !== 'global_admin') {
            http_response_code(403);
            exit('Global admin required.');
        }
    }
    if (!function_exists('getDbMysqli')) {
        require_once dirname(__DIR__) . '/public_html/includes/db_mysql.php';
    }
    $isCli = false;
}

function _migContentLock_out(string $line): void
{
    global $isCli;
    echo $line . ($isCli ? "\n" : "<br>\n");
    if ($isCli) { flush(); }
}

_migContentLock_out('Content locking per site migration starting (#2419)…');

$mysqli = getDbMysqli();
if (!$mysqli) {
    throw new \RuntimeException('Could not connect to database.');
}

/* Read the old single value (missing row = off). */
$legacy = '0';
$stmt = $mysqli->prepare("SELECT `SettingValue` FROM `tblAppSettings` WHERE `SettingKey` = 'content_gating_enabled' LIMIT 1");
$stmt->execute();
$row = $stmt->get_result()->fetch_row();
$stmt->close();
if ($row !== null) {
    $legacy = trim((string)$row[0]);
}

$key  = 'content_gating_channels';
$val  = $legacy === '1' ? 'alpha,beta,production' : 'none';
$desc = 'Which sites content locking is ON for (comma list of alpha, beta, production, or none). '
      . 'Replaces the single content_gating_enabled switch, which is kept as a mirror (#2419, D-132).';

$stmt = $mysqli->prepare(
    'INSERT IGNORE INTO `tblAppSettings` (`SettingKey`, `SettingValue`, `Description`) VALUES (?, ?, ?)'
);
$stmt->bind_param('sss', $key, $val, $desc);
if (!$stmt->execute()) {
    $stmt->close();
    throw new \RuntimeException('INSERT IGNORE content_gating_channels failed: ' . $mysqli->error);
}
$affected = $stmt->affected_rows;
$stmt->close();

if ($affected > 0) {
    _migContentLock_out("[seed] tblAppSettings.content_gating_channels = '{$val}' (copied from the old single value '{$legacy}').");
} else {
    _migContentLock_out('[skip] tblAppSettings.content_gating_channels already present — left untouched.');
}

_migContentLock_out('Content locking per site migration finished (#2419).');
