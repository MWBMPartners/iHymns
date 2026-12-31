<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns - repair service times that still point at the wrong church (#2423)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE (plain words):
 * A service time (tblOrgServiceSchedules) keeps its own copy of its church's number (OrgId), copied from its
 * venue. Until this fix, moving a venue to another church did not move its service times, so the old church
 * could still change them. The code now judges a service time by its VENUE's church and keeps both in step on a
 * move. This ONE idempotent migration repairs rows that already drifted: it sets each service time's OrgId to
 * its venue's OrgId. Rows already correct are not touched. Nothing is added or removed; the schema is unchanged.
 *
 * Pure SQL: no shared include (rule #41).
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-repair-schedule-org.php
 *   Web:  /manage/setup-database -> "Repair service-time churches" button
 *
 * @requires PHP 8.1+ with mysqli
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

if (!function_exists('_migRSO_out')) {
    function _migRSO_out(string $m): void { global $isCli; echo $m . ($isCli ? "\n" : "<br>\n"); if (!$isCli) { flush(); } }
}

if (!defined('DB_HOST')) {
    $credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
    if (!file_exists($credFile)) { _migRSO_out('ERROR: MySQL credentials not found. Run install.php first.'); return; }
    require_once $credFile;
}

_migRSO_out('');
_migRSO_out('=== iHymns - repair service-time churches (#2423) ===');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, defined('DB_PORT') ? (int)DB_PORT : 3306);
    $mysql->set_charset('utf8mb4');
} catch (\mysqli_sql_exception $e) { _migRSO_out('ERROR: MySQL connection failed: ' . $e->getMessage()); return; }

try {
    $mysql->query(
        'UPDATE `tblOrgServiceSchedules` s
           JOIN `tblOrgVenues` v ON v.`Id` = s.`VenueId`
            SET s.`OrgId` = v.`OrgId`
          WHERE s.`OrgId` <> v.`OrgId`'
    );
    _migRSO_out('  [OK]   Repaired ' . (int)$mysql->affected_rows . ' service time(s).');
    _migRSO_out('Done.');
} catch (\Throwable $e) {
    _migRSO_out('ERROR: ' . $e->getMessage());
}
