<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns — Database Backup Script (#322)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * Creates a timestamped SQL dump of the MySQL database.
 * Works in both CLI and web mode (via /manage/setup-database.php).
 *
 * OUTPUT:
 *   appWeb/data_share/backups/ihymns-backup-YYYYMMDD-HHMMSS.sql.gz
 *   and, with backup encryption switched on (#2521), ...sql.gz.enc instead.
 *   With it on and no way to encrypt, NO backup is made (never a plain one).
 *
 * The writing itself is in lib/db-dump.php (#2375): rows are streamed one at a
 * time (#1771), all read at one moment with times in UTC, written under a
 * ".part" name, read back in full and only then given the real name.
 *
 * FAILURE: throws, so the Setup page shows an error (run directly from the
 * command line it prints the reason and exits with 1).
 *
 * RETENTION:
 *   Keeps the 7 newest backups and the newest one from each of the last 7 days
 *   that have one. Nothing is removed when a restore takes its snapshot.
 *
 * @requires PHP 8.1+ with mysqli extension
 */

$isCli = (php_sapi_name() === 'cli');
if ($isCli) { @set_time_limit(0); }   /* the dashboard also lifts this; belt + braces for CLI/cron */

if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    /* Standalone web mode only — skip when included by the Setup dashboard. */
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
}

if (!function_exists('output')) {
    function output(string $msg): void {
        global $isCli;
        echo $msg . ($isCli ? "\n" : "<br>\n");
        if (!$isCli) flush();
    }
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'db-dump.php';

/* Run by itself from the command line, a failure prints and exits with 1. Included
   by the Setup page or by a restore, it throws and they report it. */
$_backupFail = static function (string $message) use ($isCli): never {
    if ($isCli && realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
        output('ERROR: ' . $message);
        exit(1);
    }
    throw new \RuntimeException($message);
};
$backupOk = false;

/* Load credentials */
$credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
if (!file_exists($credFile)) {
    $_backupFail('Database credentials not found.');
}
require_once $credFile;

/* Create backup directory */
$backupDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data_share' . DIRECTORY_SEPARATOR . 'backups';
if (!is_dir($backupDir)) {
    mkdir($backupDir, 0755, true);
}

/* Add .htaccess to block web access to backups */
$htaccessFile = $backupDir . '/.htaccess';
if (!file_exists($htaccessFile)) {
    file_put_contents($htaccessFile, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n");
}

output("=== iHymns Database Backup ===");
output("");

/* On the Setup page the output is HTML, so names read from the database are escaped there. */
$shown = static fn(string $text): string => $isCli ? $text : htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

/* #2521: decide about encryption before anything is written. */
try {
    $encryption = ihymnsBackupEncryptionNow($backupDir, dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'secrets_master_key.php');
} catch (\Throwable $e) {
    $_backupFail('Backup failed: ' . $e->getMessage());
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
    $mysql->set_charset('utf8mb4');
} catch (\mysqli_sql_exception $e) {
    $_backupFail('MySQL connection failed: ' . $e->getMessage());
}

output("Connected to: " . DB_NAME);
output("");

try {
    $made = ihymnsDumpMakeFile($mysql, DB_NAME, $backupDir, date('Ymd-His'), static function (string $name, ?int $rows) use ($shown): void {
        output('  ' . $shown($name) . ($rows === null ? ': (view)' : ": {$rows} rows"));
    }, $encryption);
} catch (\Throwable $e) {
    $mysql->close();
    $_backupFail('Backup failed: ' . $e->getMessage() . ' No backup file was made.');
}
$mysql->close();

$filepath  = $made['path'];
$finalFile = $filepath;
$backupOk  = true;

output("");
output("--- Backup Complete ---");
output("  File:   " . basename($filepath));
output("  Tables: " . count($made['tables']) . ($made['views'] ? " (+ " . count($made['views']) . " view" . (count($made['views']) === 1 ? '' : 's') . ")" : ''));
output("  Rows:   " . number_format(array_sum($made['tables'])));
output("  Size:   " . round(filesize($filepath) / 1024, 1) . " KB");
output("  Encrypted: " . ($encryption === null ? 'no' : 'yes (open it with this server\'s key or the recovery key)'));

/* Retention. A restore's snapshot removes none (#2375): trying a restore again
   must not push the good backups out. */
if (empty($_noPrune)) {
    $backups = [];
    foreach (glob($backupDir . '/ihymns-backup-*') ?: [] as $found) {
        if (ihymnsBackupNameValid(basename($found))) {
            $backups[$found] = (int)filemtime($found);
        } elseif (str_ends_with($found, '.part') && filemtime($found) < time() - 86400) {
            unlink($found);   /* left behind by a backup that was stopped part way; never a usable backup */
        }
    }
    $deleted = 0;
    foreach (ihymnsBackupsToPrune($backups) as $old) {
        // A restore in progress names the file it is restoring; that file is always kept.
        if (isset($_keepBackup) && realpath($old) === realpath($_keepBackup)) {
            continue;
        }
        unlink($old);
        $deleted++;
    }
    if ($deleted > 0) {
        output("  Cleaned: {$deleted} old backup(s) removed");
    }
}
