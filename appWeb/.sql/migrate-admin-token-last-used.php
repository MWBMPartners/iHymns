<?php

declare(strict_types=1);

/**
 * iHymns — when a sign-in was last used for the ADMIN area (#2395, D-105)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * Adds tblApiTokens.AdminLastUsedAt, the moment this sign-in last opened an admin
 * (/manage) page. The admin "sign-in length" setting needs a last-used time that
 * outlives the short PHP session: without it, the 30-day cookie silently signs
 * anyone back in whatever limit is set. The public app also refreshes the token, so
 * the existing LastSeenAt cannot be used (it would keep the admin area alive just by
 * using the public app). NULL = never used for admin; the sign-in's creation time is
 * used instead.
 *
 * Additive + IDEMPOTENT (column-existence guarded). The code that reads it checks the
 * column exists, so the site works whether or not this has run.
 *
 * @migration-adds tblApiTokens.AdminLastUsedAt
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-admin-token-last-used.php
 *   Web:  /manage/setup-database → "Admin sign-in last-used time" button
 *
 * @requires PHP 8.1+ with mysqli
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}
function _migALU_output(string $m): void { global $isCli; echo $m . ($isCli ? "\n" : "<br>\n"); if (!$isCli) flush(); }
function _migALU_columnExists(\mysqli $db, string $t, string $c): bool
{
    $stmt = $db->prepare(
        "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1"
    );
    $stmt->bind_param('ss', $t, $c);
    $stmt->execute();
    $exists = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    return $exists;
}

$credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
if (!file_exists($credFile)) { _migALU_output("ERROR: MySQL credentials not found. Run install.php first."); return; }
require_once $credFile;

_migALU_output("");
_migALU_output("=== iHymns — Admin sign-in last-used time (#2395) ===");

try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    $mysql->set_charset('utf8mb4');
} catch (\mysqli_sql_exception $e) { _migALU_output("ERROR: MySQL connection failed: " . $e->getMessage()); return; }
_migALU_output("Connected to MySQL: " . DB_NAME);

try {
    if (_migALU_columnExists($mysql, 'tblApiTokens', 'AdminLastUsedAt')) {
        _migALU_output("  [SKIP] tblApiTokens.AdminLastUsedAt already present.");
    } else {
        $mysql->query(
            "ALTER TABLE `tblApiTokens`
                ADD COLUMN `AdminLastUsedAt` DATETIME NULL DEFAULT NULL
                COMMENT 'Last time this sign-in opened an admin (/manage) page, UTC. Drives the admin sign-in length setting (#2395, D-105). NULL = never; CreatedAt is used instead.'"
        );
        _migALU_output("  [OK] Added tblApiTokens.AdminLastUsedAt.");
    }
    _migALU_output("Migration complete.");
} catch (\mysqli_sql_exception $e) {
    _migALU_output("ERROR: " . $e->getMessage());
}
