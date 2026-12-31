<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns - per-person screenshot exceptions with a required end date (#2418, D-136)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE (plain words):
 * D-136 lets a global admin give ONE person permission to take screenshots of copyrighted songs directly, without
 * a group, as long as there is an END DATE. This ONE additive, idempotent migration creates the small table that
 * holds those: tblCaptureExceptions, one row per person per site ('all' = every site). Nothing is added to
 * anybody, nothing changes for anyone until an admin adds a row. The ONE core that reads and writes it is
 * appWeb/public_html/includes/capture_protection.php.
 *
 * Additive, IDEMPOTENT, dormant. Pure DDL: no shared include (rule #41).
 *
 * @migration-adds tblCaptureExceptions.UserId
 *
 * SCHEMA MIRROR: the table is byte-identical (whitespace aside) in appWeb/.sql/schema.sql.
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-capture-exceptions.php
 *   Web:  /manage/setup-database -> "Screenshot exceptions for one person" button
 *
 * @requires PHP 8.1+ with mysqli
 * @see docs/plans/screenshot-protection-2418.md  section 4
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

if (!function_exists('_migCE_out')) {
    function _migCE_out(string $m): void { global $isCli; echo $m . ($isCli ? "\n" : "<br>\n"); if (!$isCli) { flush(); } }
    function _migCE_tableExists(\mysqli $db, string $t): bool
    {
        $s = $db->prepare('SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
        $s->bind_param('s', $t);
        $s->execute();
        $e = $s->get_result()->fetch_row() !== null;
        $s->close();
        return $e;
    }
}

if (!defined('DB_HOST')) {
    $credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
    if (!file_exists($credFile)) { _migCE_out('ERROR: MySQL credentials not found. Run install.php first.'); return; }
    require_once $credFile;
}

_migCE_out('');
_migCE_out('=== iHymns - screenshot exceptions for one person (#2418) ===');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, defined('DB_PORT') ? (int)DB_PORT : 3306);
    $mysql->set_charset('utf8mb4');
} catch (\mysqli_sql_exception $e) { _migCE_out('ERROR: MySQL connection failed: ' . $e->getMessage()); return; }
_migCE_out('Connected to MySQL: ' . DB_NAME);

try {
    if (_migCE_tableExists($mysql, 'tblCaptureExceptions')) {
        _migCE_out('  [SKIP] tblCaptureExceptions already present.');
    } else {
        $mysql->query(<<<'SQL'
CREATE TABLE tblCaptureExceptions (
    UserId     INT UNSIGNED NOT NULL COMMENT 'The person who may take screenshots of copyrighted songs (tblUsers.Id). Erased with the account',
    Site       VARCHAR(20)  NOT NULL COMMENT 'alpha, beta, production, or all. App-validated against CAPTURE_EXCEPTION_SITES, never an ENUM (rule #20)',
    EndsAt     DATETIME     NOT NULL COMMENT 'UTC time the exception ends by itself. REQUIRED (D-136): there is no open-ended direct exception',
    Reason     VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Why an admin gave it. Shown to admins only, never sent to an app',
    AddedBy    INT UNSIGNED NULL DEFAULT NULL COMMENT 'The global admin who gave it (soft link to tblUsers.Id)',
    AddedAt    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'UTC time it was given or last renewed',
    PRIMARY KEY (UserId, Site),
    INDEX idx_EndsAt (EndsAt),
    CONSTRAINT fk_CapEx_User FOREIGN KEY (UserId) REFERENCES tblUsers(Id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Screenshot exceptions given straight to one person, with a required end date (#2418, D-136). One core reads and writes it: includes/capture_protection.php.'
SQL);
        _migCE_out('  [OK]   Added tblCaptureExceptions.');
    }
    _migCE_out('Done. Nobody has an exception until a global admin adds one.');
} catch (\Throwable $e) {
    _migCE_out('ERROR: ' . $e->getMessage());
}
