<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns — Which Work numbers came from a song (#2604, D-263)
 *
 * Copyright (c) 2027 iHymns. All rights reserved.
 *
 * ELI5: two new notes on the link between a Work and a song: "this ISWC / this
 * CCLI number was put there by this song". Only such a number follows when the
 * song's number is corrected; a number a person typed is never replaced.
 * **No row is changed.** Safe to run again.
 *
 * DETAILED: existing links stay empty, which means "not known" and is treated as
 * typed by a person. Kept on `tblWorkSongs`, not `tblWorks`, so that saving a
 * Work on Manage works (which deletes and re-adds its links, on old code too)
 * wipes the record.
 * https://mariadb.com/kb/en/alter-table/
 *
 * @migration-adds tblWorkSongs.IswcFromSong
 * @migration-adds tblWorkSongs.CcliFromSong
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-work-song-number-source.php
 *   Web:  /manage/setup-database
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

function _migWorkNumberSource_output(string $m): void { global $isCli; echo $m . ($isCli ? "\n" : "<br>\n"); if (!$isCli) { flush(); } }

$credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
if (!file_exists($credFile)) { _migWorkNumberSource_output('ERROR: MySQL credentials not found. Run install.php first.'); return; }
require_once $credFile;

_migWorkNumberSource_output('=== iHymns — Which Work numbers came from a song (tblWorkSongs) ===');

try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, defined('DB_PORT') ? (int)DB_PORT : 3306);
    $mysql->set_charset('utf8mb4');
    if (!$mysql->query("SHOW TABLES LIKE 'tblWorkSongs'")->num_rows) {
        _migWorkNumberSource_output('  [SKIP] tblWorkSongs does not exist on this install. Run the Works card first.');
        return;
    }
    $add = [];
    if (!$mysql->query("SHOW COLUMNS FROM `tblWorkSongs` LIKE 'IswcFromSong'")->num_rows) {
        $add[] = "ADD COLUMN IswcFromSong CHAR(15)     NULL DEFAULT NULL COMMENT 'The ISWC that automatic linking put on this work from this song (#2604, D-263). Empty: not known, so treated as typed by a person.'";
    }
    if (!$mysql->query("SHOW COLUMNS FROM `tblWorkSongs` LIKE 'CcliFromSong'")->num_rows) {
        $add[] = "ADD COLUMN CcliFromSong VARCHAR(50)  NULL DEFAULT NULL COMMENT 'The same for the CCLI number. Cleared whenever a person saves the work.'";
    }
    if ($add === []) {
        _migWorkNumberSource_output('  [SKIP] both columns are already there.');
    } else {
        $mysql->query('ALTER TABLE `tblWorkSongs` ' . implode(', ', $add));
        _migWorkNumberSource_output('  [OK] added ' . count($add) . ' column(s) to tblWorkSongs.');
    }
    _migWorkNumberSource_output('=== Done. ===');
} catch (\mysqli_sql_exception $e) {
    _migWorkNumberSource_output('ERROR: ' . $e->getMessage());
}
