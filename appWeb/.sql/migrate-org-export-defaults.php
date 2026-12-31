<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns — a church's export defaults (#2486, D-197)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a church can set what goes in ProPresenter's Album box for its members.
 * This adds the one place that is kept.
 *
 * Adds `tblOrganisations.ExportDefaultsJson`. It is JSON so a later export
 * default is a new key, never a new column. Only
 * includes/org_export_defaults.php reads or writes it. Empty until a church
 * saves one, so running this changes nothing anyone sees. Safe to run again.
 *
 * @migration-adds tblOrganisations.ExportDefaultsJson
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-org-export-defaults.php
 *   Web:  /manage/setup-database
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

function _migOrgExport_output(string $m): void
{
    global $isCli;
    echo $m . ($isCli ? "\n" : "<br>\n");
    if (!$isCli) { flush(); }
}

$credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
if (!file_exists($credFile)) {
    _migOrgExport_output('ERROR: MySQL credentials not found. Run install.php first.');
    return;
}
require_once $credFile;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
    $mysql->set_charset(defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4');

    if (!$mysql->query("SHOW TABLES LIKE 'tblOrganisations'")->num_rows) {
        _migOrgExport_output('  [SKIP] tblOrganisations does not exist on this install.');
    } elseif ($mysql->query("SHOW COLUMNS FROM `tblOrganisations` LIKE 'ExportDefaultsJson'")->num_rows) {
        _migOrgExport_output('  [SKIP] tblOrganisations.ExportDefaultsJson is already there.');
    } else {
        /* AFTER `UpdatedAt` (part of the table since it was made), never after an export-choice column: it gives the
           order schema.sql has whichever of the two migrations runs first. */
        $mysql->query("ALTER TABLE `tblOrganisations` ADD COLUMN `ExportDefaultsJson` JSON NULL DEFAULT NULL COMMENT 'Export defaults this church sets for its members, such as {\"pp7Album\":{\"on\":true,\"parts\":[...]}}. NULL = none. Read and written only by includes/org_export_defaults.php (#2486, D-197)' AFTER `UpdatedAt`");
        _migOrgExport_output('  [OK] added tblOrganisations.ExportDefaultsJson.');
    }
    _migOrgExport_output('=== Done. ===');
} catch (\mysqli_sql_exception $e) {
    _migOrgExport_output('ERROR: ' . $e->getMessage());
}
