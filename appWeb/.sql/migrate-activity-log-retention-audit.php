<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns - Activity-log clean-up record table (#2401, decisions D-116 and D-117)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * ONE additive, idempotent, dormant table (rules #19 and #20) that records WHY and WHEN old
 * activity-log rows were shortened or blanked: one line per kind of change and country for each
 * run that applied. The retention job refuses to change anything unless this table exists, so a
 * change is never made without its reason being kept.
 *
 *   tblActivityLogRetentionRuns   one row per kind-and-country per applied run
 *
 * DORMANT: nothing writes it until the retention job (includes/activity_log_retention.php)
 * is run with apply. ChangeKind is a VARCHAR checked in PHP, never an ENUM (rule #20). Times are
 * DATETIME in UTC.
 *
 * @migration-adds tblActivityLogRetentionRuns.Id
 *
 * SCHEMA MIRROR: the CREATE TABLE below is mirrored byte for byte (whitespace aside) in
 * appWeb/.sql/schema.sql. tests/php/test-activity-log-retention.php compares the two.
 *
 * NO SHARED INCLUDE. Pure DDL, so rule #41 (the renamed docroot) does not apply.
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-activity-log-retention-audit.php
 *   Web:  /manage/setup-database -> "Activity-log clean-up record" button
 *
 * @requires PHP 8.1+ with mysqli
 * @see docs/plans/analytics-expansion-2398.md  step 1
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

function _migAlRetention_out(string $m): void { global $isCli; echo $m . ($isCli ? "\n" : "<br>\n"); if (!$isCli) flush(); }

function _migAlRetention_tableExists(\mysqli $db, string $t): bool
{
    $stmt = $db->prepare('SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
    $stmt->bind_param('s', $t);
    $stmt->execute();
    $exists = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    return $exists;
}

$credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
if (!file_exists($credFile)) { _migAlRetention_out('ERROR: MySQL credentials not found. Run install.php first.'); return; }
require_once $credFile;

_migAlRetention_out('');
_migAlRetention_out('=== iHymns - Activity-log clean-up record (#2401) ===');
_migAlRetention_out('');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
    $mysql->set_charset(defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4');
} catch (\mysqli_sql_exception $e) {
    _migAlRetention_out('ERROR: MySQL connection failed: ' . $e->getMessage());
    return;
}
_migAlRetention_out('Connected to MySQL: ' . DB_NAME);

/* Every object, in order. [kind, table, name, SQL]. Written ONCE here; schema.sql carries the same text. */
$steps = [
    ['table', 'tblActivityLogRetentionRuns', null, <<<'SQL'
CREATE TABLE tblActivityLogRetentionRuns (
    Id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    RunAt         DATETIME      NOT NULL COMMENT 'UTC time the clean-up run changed these rows',
    ChangeKind    VARCHAR(40)   NOT NULL COMMENT 'What was done: ip_shortened | account_data_blanked | query_words_removed | set_list_secret_removed | email_text_replaced | details_removed_unreadable | error_report_secret_removed. App-validated, VARCHAR not ENUM (rule #20)',
    RuleKey       VARCHAR(60)   NOT NULL COMMENT 'The rule that applied, e.g. region_personal_data | country_unknown | account_data_days',
    Reason        VARCHAR(500)  NOT NULL COMMENT 'Plain-words reason recorded with the change, including the region list in force',
    CountryCode   CHAR(2)       NULL DEFAULT NULL COMMENT 'Country of the rows changed (NULL = not by country, or country unknown)',
    OlderThanDays SMALLINT UNSIGNED NOT NULL COMMENT 'The age limit in force, in days',
    RowsChanged   INT UNSIGNED  NOT NULL COMMENT 'How many tblActivityLog rows this line changed',

    INDEX idx_RunAt (RunAt),
    INDEX idx_Kind (ChangeKind, RunAt)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Why and when old activity-log rows were shortened or blanked (#2401, D-116, D-117). One line per kind and country per run. Dormant until the retention job applies a run.'
SQL],
];

try {
    foreach ($steps as [$kind, $table, $name, $sql]) {
        if (_migAlRetention_tableExists($mysql, $table)) {
            _migAlRetention_out("  [SKIP] {$table} already present.");
            continue;
        }
        $mysql->query($sql);
        _migAlRetention_out("  [OK]   Added {$table}.");
    }
    _migAlRetention_out('');
    _migAlRetention_out('=== Done. The activity-log clean-up record table is in place (dormant). ===');
} catch (\mysqli_sql_exception $e) {
    _migAlRetention_out('ERROR: migration failed: ' . $e->getMessage());
    _migAlRetention_out('Run the card again to carry on: the table is created only if it is missing.');
    return;
}
