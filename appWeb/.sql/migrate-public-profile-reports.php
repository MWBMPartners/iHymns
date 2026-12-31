<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns - Public profile reports table (#2300, accounts plan phase W12 follow-up)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * ONE additive, idempotent, dormant table (rules #19 and #20) that holds the private reports
 * visitors send about a public profile page. A report is seen only by administrators who can edit
 * users; it is never shown to the person it is about.
 *
 *   tblPublicProfileReports   one row per report (reason, optional note, optional reply email)
 *
 * DORMANT: nothing reads or writes it until includes/public_profile_report.php runs. The Reason is a
 * VARCHAR checked in PHP, never an ENUM (rule #20). Times are DATETIME in UTC.
 *
 * @migration-adds tblPublicProfileReports.Id
 *
 * SCHEMA MIRROR: the CREATE TABLE below is mirrored byte for byte (whitespace aside) in
 * appWeb/.sql/schema.sql. tests/php/test-public-profile-report.php compares the two and checks the
 * registry probe names the table.
 *
 * NO SHARED INCLUDE. Pure DDL, so rule #41 (the renamed docroot) does not apply.
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-public-profile-reports.php
 *   Web:  /manage/setup-database -> "Public profile reports" button
 *
 * @requires PHP 8.1+ with mysqli
 * @see docs/plans/accounts-ux-2300.md  W12
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

function _migPpReports_out(string $m): void { global $isCli; echo $m . ($isCli ? "\n" : "<br>\n"); if (!$isCli) flush(); }

function _migPpReports_tableExists(\mysqli $db, string $t): bool
{
    $stmt = $db->prepare('SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
    $stmt->bind_param('s', $t);
    $stmt->execute();
    $exists = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    return $exists;
}

$credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
if (!file_exists($credFile)) { _migPpReports_out('ERROR: MySQL credentials not found. Run install.php first.'); return; }
require_once $credFile;

_migPpReports_out('');
_migPpReports_out('=== iHymns - Public profile reports (#2300, W12) ===');
_migPpReports_out('');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
    $mysql->set_charset(defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4');
} catch (\mysqli_sql_exception $e) {
    _migPpReports_out('ERROR: MySQL connection failed: ' . $e->getMessage());
    return;
}
_migPpReports_out('Connected to MySQL: ' . DB_NAME);

/* Every object, in order. [kind, table, name, SQL]. Written ONCE here; schema.sql carries the same text. */
$steps = [
    ['table', 'tblPublicProfileReports', null, <<<'SQL'
CREATE TABLE tblPublicProfileReports (
    Id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ProfileUserId  INT UNSIGNED  NOT NULL COMMENT 'FK tblUsers.Id - whose public page was reported. The report goes when that account is erased',
    Reason         VARCHAR(30)   NOT NULL COMMENT 'The reason chosen from the list kept in includes/public_profile_report.php. App-validated, VARCHAR not ENUM (rule #20)',
    Note           VARCHAR(500)  NULL DEFAULT NULL COMMENT 'Optional short note from the person reporting',
    ReplyEmail     VARCHAR(255)  NULL DEFAULT NULL COMMENT 'Optional address for a reply. Never required. Blanked when the reporter account is erased',
    ReporterUserId INT UNSIGNED  NULL DEFAULT NULL COMMENT 'FK tblUsers.Id - the signed-in account that sent the report. NULL = signed out, or the account was erased',
    CreatedAt      DATETIME      NOT NULL COMMENT 'UTC time the report was sent',
    HandledAt      DATETIME      NULL DEFAULT NULL COMMENT 'UTC time an administrator marked the report handled. NULL = still open',
    HandledBy      INT UNSIGNED  NULL DEFAULT NULL COMMENT 'FK tblUsers.Id - the administrator who marked it handled',

    INDEX idx_Profile (ProfileUserId, CreatedAt),
    INDEX idx_Handled (HandledAt),
    INDEX idx_Reporter (ReporterUserId),
    INDEX idx_HandledBy (HandledBy),

    CONSTRAINT fk_ProfileReports_Profile
        FOREIGN KEY (ProfileUserId) REFERENCES tblUsers(Id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_ProfileReports_Reporter
        FOREIGN KEY (ReporterUserId) REFERENCES tblUsers(Id) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_ProfileReports_HandledBy
        FOREIGN KEY (HandledBy) REFERENCES tblUsers(Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Private reports about public profile pages, visible only to administrators who can edit users (accounts plan, #2300). Dormant until the report code uses it.'
SQL],
];

try {
    if (!_migPpReports_tableExists($mysql, 'tblUsers')) {
        _migPpReports_out('ERROR: table tblUsers not found. Run the earlier migrations / install.php first.');
        return;
    }
    foreach ($steps as [$kind, $table, $name, $sql]) {
        if (_migPpReports_tableExists($mysql, $table)) {
            _migPpReports_out("  [SKIP] {$table} already present.");
            continue;
        }
        $mysql->query($sql);
        _migPpReports_out("  [OK]   Added {$table}.");
    }
    _migPpReports_out('');
    _migPpReports_out('=== Done. The public profile reports table is in place (dormant). ===');
} catch (\mysqli_sql_exception $e) {
    _migPpReports_out('ERROR: migration failed: ' . $e->getMessage());
    _migPpReports_out('Run the card again to carry on: the table is created only if it is missing.');
    return;
}
