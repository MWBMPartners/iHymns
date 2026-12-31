<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns — repair every songbook's saved song total (#2410, S1)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * A songbook's page answers "not found" when it has no songs the reader can see. The saved total
 * (`tblSongbooks.SongCount`) is kept up to date by the database triggers where the host allows them, and
 * by the importers, the editor and the duplicate merge in code. Before #2410 the importers refreshed it only
 * for books they CREATED and the Misc ingest never did, so on a host without the triggers an existing book that
 * gained songs could keep a saved total of 0. This one-off pass rewrites every saved total from the songs
 * that really exist. Idempotent: a book whose total is already right is not touched. No schema change.
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-repair-songbook-songcount.php
 *   Web:  /manage/setup-database → "Songbook song totals repair" button
 *
 * @requires PHP 8.1+ with mysqli
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}
if (!function_exists('_migRSC_output')) {
function _migRSC_output(string $m): void { global $isCli; echo $m . ($isCli ? "\n" : "<br>\n"); if (!$isCli) flush(); }
}

/* Rule #41: the deployed docroot is renamed per channel, so the includes folder comes from the runner's constant;
   the literal path is only the repo fallback for a CLI or test run. */
$_rscInc = defined('IHYMNS_INCLUDES_DIR') ? IHYMNS_INCLUDES_DIR : dirname(__DIR__) . '/public_html/includes';
if (!function_exists('songVisibleSql')) {
    require_once $_rscInc . '/song_soft_delete.php';
}
if (!function_exists('songbookRecomputeAllSongCounts')) {
    require_once $_rscInc . '/songbook_count.php';
}

if (!defined('DB_HOST')) {
    $credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
    if (!file_exists($credFile)) { _migRSC_output("ERROR: MySQL credentials not found. Run install.php first."); return; }
    require_once $credFile;
}

_migRSC_output("");
_migRSC_output("=== iHymns — Songbook song totals repair (#2410) ===");

try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, defined('DB_PORT') ? (int)DB_PORT : 3306);
    $mysql->set_charset('utf8mb4');
} catch (\mysqli_sql_exception $e) { _migRSC_output("ERROR: MySQL connection failed: " . $e->getMessage()); return; }
_migRSC_output("Connected to MySQL: " . DB_NAME);

try {
    $fixed = songbookRecomputeAllSongCounts($mysql);
    if ($fixed === 0) {
        _migRSC_output("  [SKIP] Every songbook's saved song total was already right.");
    } else {
        _migRSC_output("  [OK] Corrected the saved song total of {$fixed} songbook(s).");
    }
    _migRSC_output("Migration complete.");
} catch (\mysqli_sql_exception $e) {
    _migRSC_output("ERROR: " . $e->getMessage() . " - nothing is lost; run this card again after fixing it.");
}
