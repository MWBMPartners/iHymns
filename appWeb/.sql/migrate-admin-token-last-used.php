<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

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
 * When the column is first added BY THIS MIGRATION, the existing live sign-ins are given a starting value (their
 * last-seen time, else now) so people who use the admin area every day are not asked for the password once.
 * When the column was already there before this migration ran (and no earlier run of it started the backfill),
 * only the "done" marker is written: an empty value then means "never used for admin", and giving it a
 * starting value would count public-app use as admin use (#2408 item 5).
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
if (!function_exists('_migALU_output')) {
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
}

/* The setup page (and a test) may already have defined the connection; only read the file when not. */
if (!defined('DB_HOST')) {
    $credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
    if (!file_exists($credFile)) { _migALU_output("ERROR: MySQL credentials not found. Run install.php first."); return; }
    require_once $credFile;
}

_migALU_output("");
_migALU_output("=== iHymns — Admin sign-in last-used time (#2395) ===");

try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, defined('DB_PORT') ? (int)DB_PORT : 3306);
    $mysql->set_charset('utf8mb4');
} catch (\mysqli_sql_exception $e) { _migALU_output("ERROR: MySQL connection failed: " . $e->getMessage()); return; }
_migALU_output("Connected to MySQL: " . DB_NAME);

try {
    $_aluColumnExisted = _migALU_columnExists($mysql, 'tblApiTokens', 'AdminLastUsedAt');
    if ($_aluColumnExisted) {
        _migALU_output("  [SKIP] tblApiTokens.AdminLastUsedAt already present.");
    } else {
        /* #2408 item 5: note that THIS migration is about to add the column, BEFORE adding it. If the backfill
           below fails, a re-run finds the column but also this note, so it knows the backfill is still owed
           (and only then); a column that was already there with no note never gets a backfill. */
        $mysql->query(
            "INSERT INTO `tblAppSettings` (`SettingKey`, `SettingValue`, `Description`)
             VALUES ('admin_token_backfill_started', '1', 'The admin last-used migration added its column and owes the starting-value backfill (#2408).')
             ON DUPLICATE KEY UPDATE `SettingValue` = '1'"
        );
        $mysql->query(
            "ALTER TABLE `tblApiTokens`
                ADD COLUMN `AdminLastUsedAt` DATETIME NULL DEFAULT NULL
                COMMENT 'Last time this sign-in opened an admin (/manage) page, UTC. Drives the admin sign-in length setting (#2395, D-105). NULL = never; CreatedAt is used instead.'"
        );
        _migALU_output("  [OK] Added tblApiTokens.AdminLastUsedAt.");
    }

    /* Re-check finding 4 / review round 3, item 12: a sign-in that already exists has no admin last-used time, so
       the code would use its CREATION time and ask a daily admin for the password once. Start every existing live
       one at the last time it was seen (else now). This only ever fills EMPTY values, so real data is never
       rewritten, and it is recorded as done (tblAppSettings 'admin_token_backfill_done') ONLY after it worked:
       a failed backfill leaves the card pending and a re-run does it again. (#2408 item 5: all of this applies only to a
       column THIS migration added; a column that was already there just gets the marker, below.) */
    $done = $mysql->prepare("SELECT 1 FROM `tblAppSettings` WHERE `SettingKey` = 'admin_token_backfill_done' LIMIT 1");
    $done->execute();
    $already = $done->get_result()->fetch_row() !== null;
    $done->close();
    $startedQ = $mysql->prepare("SELECT 1 FROM `tblAppSettings` WHERE `SettingKey` = 'admin_token_backfill_started' LIMIT 1");
    $startedQ->execute();
    $backfillOwed = $startedQ->get_result()->fetch_row() !== null;
    $startedQ->close();
    if ($already) {
        _migALU_output("  [SKIP] Existing sign-ins were already given a starting last-used time.");
    } elseif ($_aluColumnExisted && !$backfillOwed) {
        /* The column predates this migration: empty = never used for admin. Record it as done, change no values. */
        $mysql->query(
            "INSERT INTO `tblAppSettings` (`SettingKey`, `SettingValue`, `Description`)
             VALUES ('admin_token_backfill_done', '1', 'The admin last-used column was already present; no starting values were needed (#2408).')
             ON DUPLICATE KEY UPDATE `SettingValue` = '1'"
        );
        _migALU_output("  [OK] The column was already in use; recorded as done without changing any values.");
    } else {
        $_aluSeen = _migALU_columnExists($mysql, 'tblApiTokens', 'LastSeenAt') ? 'COALESCE(`LastSeenAt`, UTC_TIMESTAMP())' : 'UTC_TIMESTAMP()';
        $mysql->query(
            "UPDATE `tblApiTokens`
                SET `AdminLastUsedAt` = $_aluSeen
              WHERE `AdminLastUsedAt` IS NULL AND `ExpiresAt` > UTC_TIMESTAMP()"
        );
        $mysql->query(
            "INSERT INTO `tblAppSettings` (`SettingKey`, `SettingValue`, `Description`)
             VALUES ('admin_token_backfill_done', '1', 'Existing sign-ins were given a starting admin last-used time (#2395).')
             ON DUPLICATE KEY UPDATE `SettingValue` = '1'"
        );
        _migALU_output("  [OK] Gave the existing live sign-ins a starting last-used time.");
    }
    _migALU_output("Migration complete.");
} catch (\mysqli_sql_exception $e) {
    _migALU_output("ERROR: " . $e->getMessage() . " - the backfill is NOT done; run this card again after fixing it.");
}
