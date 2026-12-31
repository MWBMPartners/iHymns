<?php
declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */
/**
 * iHymns — planned end of a church service (#2423, D-135)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * Adds the optional column tblLiveFollowSessions.PlannedEndAt: the planned end of a church service, fixed when
 * it starts. A service that runs past it keeps going while the leader is active (ExpiresAt moves forward), but
 * never past three hours after this planned end. NULL on every older row, which behaves exactly as before.
 *
 * Additive + IDEMPOTENT (column-existence guarded). The code that reads it checks the column exists, so the site
 * works whether or not this has run. Pure DDL, no includes (rule #41).
 *
 * @migration-adds tblLiveFollowSessions.PlannedEndAt
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-live-service-planned-end.php
 *   Web:  /manage/setup-database → "Church service planned end" button
 *
 * @requires PHP 8.1+ with mysqli
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}
if (!function_exists('_migLSPE_output')) {
function _migLSPE_output(string $m): void { global $isCli; echo $m . ($isCli ? "\n" : "<br>\n"); if (!$isCli) flush(); }
}

if (!defined('DB_HOST')) {
    $credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
    if (!file_exists($credFile)) { _migLSPE_output("ERROR: MySQL credentials not found. Run install.php first."); return; }
    require_once $credFile;
}

_migLSPE_output("");
_migLSPE_output("=== iHymns — Church service planned end (#2423) ===");
try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, defined('DB_PORT') ? (int)DB_PORT : 3306);
    $mysql->set_charset('utf8mb4');
} catch (\mysqli_sql_exception $e) { _migLSPE_output("ERROR: MySQL connection failed: " . $e->getMessage()); return; }
_migLSPE_output("Connected to MySQL: " . DB_NAME);

try {
    $stmt = $mysql->prepare(
        "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblLiveFollowSessions' AND COLUMN_NAME = 'PlannedEndAt' LIMIT 1"
    );
    $stmt->execute();
    $exists = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    if ($exists) {
        _migLSPE_output("  [SKIP] tblLiveFollowSessions.PlannedEndAt already present.");
    } else {
        $mysql->query(
            "ALTER TABLE `tblLiveFollowSessions`
                ADD COLUMN `PlannedEndAt` DATETIME NULL DEFAULT NULL
                COMMENT 'UTC planned end of a church service, fixed when it starts. The hard stop is this plus 3 hours; ExpiresAt moves forward from it while the leader is active (#2423, D-135)'"
        );
        _migLSPE_output("  [OK] Added tblLiveFollowSessions.PlannedEndAt.");
    }
} catch (\Throwable $e) {
    _migLSPE_output("ERROR: " . $e->getMessage());
    return;
}
_migLSPE_output("Done.");
