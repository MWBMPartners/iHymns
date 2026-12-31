<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns - Counted activity-log lines (#2497, decision D-204)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * Three columns and one unique index on tblActivityLog, so a check that repeats every few
 * seconds (a phone following a service) is ONE line with a count, not thousands of lines.
 *
 *   HitCount   how many calls the line stands for (1 for every ordinary line)
 *   LastAt     when the last of them happened (NULL while there is only one)
 *   RollupKey  a one-way mark that lets a repeat find its line (NULL on ordinary lines)
 *
 * Nothing already stored is changed. Until this has run, every call is written as its own
 * line, as before. Adding the index can take a while on a large log.
 *
 * @migration-adds tblActivityLog.HitCount
 * @migration-adds tblActivityLog.LastAt
 * @migration-adds tblActivityLog.RollupKey
 *
 * SCHEMA MIRROR: the column and index text below is mirrored in appWeb/.sql/schema.sql.
 *
 * NO SHARED INCLUDE. Pure DDL, so rule #41 (the renamed docroot) does not apply.
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-activity-log-counted-lines.php
 *   Web:  /manage/setup-database -> "Counted activity-log lines" button
 *
 * @requires PHP 8.4+ with mysqli
 * @see docs/plans/activity-log-everything-2497.md  step 5
 */
$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

function _migAlCounted_out(string $m): void { global $isCli; echo $m . ($isCli ? "\n" : "<br>\n"); if (!$isCli) flush(); }

function _migAlCounted_tableExists(\mysqli $db, string $t): bool
{
    $stmt = $db->prepare('SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
    $stmt->bind_param('s', $t);
    $stmt->execute();
    $exists = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    return $exists;
}

$credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
if (!file_exists($credFile)) { _migAlCounted_out('ERROR: MySQL credentials not found. Run install.php first.'); return; }
require_once $credFile;

_migAlCounted_out('');
_migAlCounted_out('=== iHymns - Counted activity-log lines (#2497) ===');
_migAlCounted_out('');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
    $mysql->set_charset(defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4');
} catch (\mysqli_sql_exception $e) {
    _migAlCounted_out('ERROR: MySQL connection failed: ' . $e->getMessage());
    return;
}
_migAlCounted_out('Connected to MySQL: ' . DB_NAME);

/* Each object is added only if it is missing, so a half-finished run can be run again. */
$has = static function (string $view, string $column, string $name) use ($mysql): bool {
    $stmt = $mysql->prepare("SELECT 1 FROM INFORMATION_SCHEMA.{$view} WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblActivityLog' AND {$column} = ? LIMIT 1");
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $found = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    return $found;
};

$columns = [
    'HitCount'  => "ALTER TABLE `tblActivityLog` ADD COLUMN `HitCount` INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'How many calls this line stands for (#2497, D-204)' AFTER `CreatedAt`",
    'LastAt'    => "ALTER TABLE `tblActivityLog` ADD COLUMN `LastAt` TIMESTAMP(6) NULL DEFAULT NULL COMMENT 'When the last counted call happened (NULL while there is only one)' AFTER `HitCount`",
    'RollupKey' => "ALTER TABLE `tblActivityLog` ADD COLUMN `RollupKey` CHAR(32) NULL DEFAULT NULL COMMENT 'One-way mark that lets a repeat check find its line (NULL on ordinary lines)' AFTER `LastAt`",
];

try {
    if (!_migAlCounted_tableExists($mysql, 'tblActivityLog')) {
        _migAlCounted_out('ERROR: tblActivityLog is missing. Run the activity-log migrations first.');
        return;
    }
    foreach ($columns as $name => $sql) {
        if ($has('COLUMNS', 'COLUMN_NAME', $name)) {
            _migAlCounted_out("  [SKIP] {$name} already present.");
            continue;
        }
        $mysql->query($sql);
        _migAlCounted_out("  [OK]   Added {$name}.");
    }
    if ($has('STATISTICS', 'INDEX_NAME', 'uq_RollupKey')) {
        _migAlCounted_out('  [SKIP] uq_RollupKey already present.');
    } else {
        $mysql->query('ALTER TABLE `tblActivityLog` ADD UNIQUE INDEX `uq_RollupKey` (`RollupKey`)');
        _migAlCounted_out('  [OK]   Added uq_RollupKey.');
    }
    _migAlCounted_out('');
    _migAlCounted_out('=== Done. Repeat checks are now counted. ===');
} catch (\mysqli_sql_exception $e) {
    _migAlCounted_out('ERROR: migration failed: ' . $e->getMessage());
    _migAlCounted_out('Run the card again to carry on: only missing parts are added.');
    return;
}
