<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns — Songbook code capitals (#2598, decision D-260)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: where a song was saved with its songbook code in the wrong capitals
 * ("MISC" for "Misc"), give it the book's own spelling. **Only capitals change:**
 * every song keeps its ID and number. Safe to run again. Back up first.
 *
 * Data only, no table changes. The places tidied, and those left alone, are
 * listed in includes/songbook_code_capitals.php.
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-songbook-code-capitals.php
 *   Web:  /manage/setup-database
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

function _migBookCaps_output(string $m): void { global $isCli; echo $m . ($isCli ? "\n" : "<br>\n"); if (!$isCli) { flush(); } }

$credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
if (!file_exists($credFile)) { _migBookCaps_output('ERROR: MySQL credentials not found. Run install.php first.'); return; }
require_once $credFile;

/* The docroot is renamed per channel (rule #41). */
$_incDir = defined('IHYMNS_INCLUDES_DIR') ? IHYMNS_INCLUDES_DIR : dirname(__DIR__) . '/public_html/includes';
require_once $_incDir . '/songbook_code_capitals.php';

_migBookCaps_output('=== iHymns — Songbook code capitals ===');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, defined('DB_PORT') ? (int)DB_PORT : 3306);
    $mysql->set_charset('utf8mb4');
    $total = 0;
    foreach (songbookCodeCapitalsTidy($mysql) as $place => $rows) {
        $total += $rows;
        _migBookCaps_output($rows > 0 ? "  [OK]   {$place}: {$rows} row(s) changed." : "  [SKIP] {$place}: nothing to change.");
    }
    _migBookCaps_output("Rows changed in all: {$total}");
    _migBookCaps_output('=== Done. ===');
} catch (\mysqli_sql_exception $e) {
    _migBookCaps_output('ERROR: ' . $e->getMessage() . ' — nothing was changed.');
}
