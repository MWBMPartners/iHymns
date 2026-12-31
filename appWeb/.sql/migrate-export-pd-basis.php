<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns - an organisation's choice of which songs count as public domain for exports (#2439, D-148)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE (plain words):
 * Adds two columns to tblOrganisations: the organisation's own choice (empty = follow the site-wide setting), and
 * whether a global admin lets it choose. Nobody is allowed and nothing is chosen by this migration, so nothing
 * changes for anyone. The ONE reader is appWeb/public_html/includes/export_settings.php, which works with or
 * without these columns.
 *
 * Additive + IDEMPOTENT (each column checked on its own). Pure DDL, no includes (rule #41).
 *
 * @migration-adds tblOrganisations.ExportPdBasis
 * @migration-adds tblOrganisations.ExportPdBasisAllowed
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-export-pd-basis.php
 *   Web:  /manage/setup-database -> "Public-domain choice for organisations" button
 *
 * @requires PHP 8.1+ with mysqli
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}
if (!function_exists('_migXPD_out')) {
    function _migXPD_out(string $m): void { global $isCli; echo $m . ($isCli ? "\n" : "<br>\n"); if (!$isCli) { flush(); } }
    function _migXPD_columnExists(\mysqli $db, string $column): bool
    {
        $s = $db->prepare("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblOrganisations' AND COLUMN_NAME = ? LIMIT 1");
        $s->bind_param('s', $column);
        $s->execute();
        $e = $s->get_result()->fetch_row() !== null;
        $s->close();
        return $e;
    }
}

if (!defined('DB_HOST')) {
    $credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
    if (!file_exists($credFile)) { _migXPD_out('ERROR: MySQL credentials not found. Run install.php first.'); return; }
    require_once $credFile;
}

_migXPD_out('');
_migXPD_out('=== iHymns - public-domain choice for organisations (#2439) ===');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, defined('DB_PORT') ? (int)DB_PORT : 3306);
    $mysql->set_charset('utf8mb4');
} catch (\mysqli_sql_exception $e) { _migXPD_out('ERROR: MySQL connection failed: ' . $e->getMessage()); return; }
_migXPD_out('Connected to MySQL: ' . DB_NAME);

try {
    if (_migXPD_columnExists($mysql, 'ExportPdBasis')) {
        _migXPD_out('  [SKIP] tblOrganisations.ExportPdBasis already present.');
    } else {
        $mysql->query(
            "ALTER TABLE `tblOrganisations`
                ADD COLUMN `ExportPdBasis` VARCHAR(20) NULL DEFAULT NULL
                COMMENT 'Which public-domain songs this organisation''s members may export: confirmed, flagged, or NULL = follow the site-wide setting. Read only when the organisation is allowed to choose (#2439, D-148)'"
        );
        _migXPD_out('  [OK]   Added tblOrganisations.ExportPdBasis.');
    }
    if (_migXPD_columnExists($mysql, 'ExportPdBasisAllowed')) {
        _migXPD_out('  [SKIP] tblOrganisations.ExportPdBasisAllowed already present.');
    } else {
        $mysql->query(
            "ALTER TABLE `tblOrganisations`
                ADD COLUMN `ExportPdBasisAllowed` TINYINT(1) NOT NULL DEFAULT 0
                COMMENT '1 = a global admin lets this organisation choose ExportPdBasis, when the site-wide choice setting is selected (#2439, D-148)' AFTER `ExportPdBasis`"
        );
        _migXPD_out('  [OK]   Added tblOrganisations.ExportPdBasisAllowed.');
    }
    _migXPD_out('Done. Nothing changes for anyone.');
} catch (\Throwable $e) {
    _migXPD_out('ERROR: ' . $e->getMessage());
}
