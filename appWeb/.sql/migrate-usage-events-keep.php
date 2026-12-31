<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns - Usage records are kept when a song is deleted (#2523, decision D-216)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * tblSongUsageEvents rows used to be deleted with their song. SongId becomes
 * optional, its link empties it (ON DELETE SET NULL) instead of deleting the
 * row, and six columns keep what a CCLI report needs. Existing rows are filled
 * from their songs. No record is removed.
 *
 * @migration-adds tblSongUsageEvents.KeptSongId
 * @migration-adds tblSongUsageEvents.KeptTitle
 * @migration-adds tblSongUsageEvents.KeptCcli
 * @migration-adds tblSongUsageEvents.KeptSongbookAbbr
 * @migration-adds tblSongUsageEvents.KeptNumber
 * @migration-adds tblSongUsageEvents.KeptCopyright
 *
 * SCHEMA MIRROR: the column text below is mirrored in appWeb/.sql/schema.sql.
 *
 * Every part is skipped when already done, so a half-finished run can be run again.
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-usage-events-keep.php
 *   Web:  /manage/setup-database -> "Usage records kept" button
 *
 * @requires PHP 8.4+ with mysqli
 * @see docs/plans/usage-records-survive-2523.md
 */
$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

function _migUsageKeep_out(string $m): void { global $isCli; echo $m . ($isCli ? "\n" : "<br>\n"); if (!$isCli) flush(); }

$credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
if (!file_exists($credFile)) { _migUsageKeep_out('ERROR: MySQL credentials not found. Run install.php first.'); return; }
require_once $credFile;

/* The docroot is renamed per channel (rule #41). */
$_incDir = defined('IHYMNS_INCLUDES_DIR') ? IHYMNS_INCLUDES_DIR : dirname(__DIR__) . '/public_html/includes';
require_once $_incDir . '/usage_records.php';

_migUsageKeep_out('');
_migUsageKeep_out('=== iHymns - Usage records are kept when a song is deleted (#2523) ===');
_migUsageKeep_out('');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
    $mysql->set_charset(defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4');
} catch (\mysqli_sql_exception $e) {
    _migUsageKeep_out('ERROR: MySQL connection failed: ' . $e->getMessage());
    return;
}
_migUsageKeep_out('Connected to MySQL: ' . DB_NAME);

$one = static fn(string $sql): ?array => $mysql->query($sql)->fetch_row();
$column = static fn(string $name): ?array => $one(
    "SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'tblSongUsageEvents' AND COLUMN_NAME = '{$name}'");
$deleteRule = static fn(): ?string => $one(
    "SELECT DELETE_RULE FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()
        AND TABLE_NAME = 'tblSongUsageEvents' AND CONSTRAINT_NAME = 'fk_Usage_Song'")[0] ?? null;

$columns = [
    'KeptSongId'       => "ADD COLUMN `KeptSongId` VARCHAR(20) NULL DEFAULT NULL COMMENT 'Copy of the song id, never a link: a deleted id can be given to a new song (#2523)' AFTER `MetaJson`",
    'KeptTitle'        => "ADD COLUMN `KeptTitle` VARCHAR(500) NULL DEFAULT NULL COMMENT 'Song title, for reports after the song is deleted (#2523)' AFTER `KeptSongId`",
    'KeptCcli'         => "ADD COLUMN `KeptCcli` VARCHAR(50) NULL DEFAULT NULL COMMENT 'CCLI song number, for reports after the song is deleted' AFTER `KeptTitle`",
    'KeptSongbookAbbr' => "ADD COLUMN `KeptSongbookAbbr` VARCHAR(10) NULL DEFAULT NULL COMMENT 'Songbook, for reports after the song is deleted' AFTER `KeptCcli`",
    'KeptNumber'       => "ADD COLUMN `KeptNumber` INT UNSIGNED NULL DEFAULT NULL COMMENT 'Number in the songbook, for reports after the song is deleted' AFTER `KeptSongbookAbbr`",
    'KeptCopyright'    => "ADD COLUMN `KeptCopyright` VARCHAR(500) NULL DEFAULT NULL COMMENT 'Copyright line the CCLI report prints, for after the song is deleted' AFTER `KeptNumber`",
];

try {
    if ($column('SongId') === null) {
        _migUsageKeep_out('ERROR: tblSongUsageEvents is missing. Run the "Song usage-event log" card first.');
        return;
    }
    /* 1. The old link goes first; SongId cannot become optional under ON DELETE SET NULL otherwise. */
    $rule = $deleteRule();
    if ($rule !== null && $rule !== 'SET NULL') {
        $mysql->query('ALTER TABLE `tblSongUsageEvents` DROP FOREIGN KEY `fk_Usage_Song`');
        _migUsageKeep_out('  [OK]   Removed the old link that deleted records with their song.');
    }
    if ($column('SongId')[0] !== 'YES') {
        $mysql->query("ALTER TABLE `tblSongUsageEvents` MODIFY `SongId` VARCHAR(20) NULL DEFAULT NULL COMMENT 'FK to tblSongs.SongId; empty once the song is deleted for good (#2523)'");
        _migUsageKeep_out('  [OK]   SongId may now be empty.');
    }
    foreach ($columns as $name => $sql) {
        if ($column($name) !== null) {
            _migUsageKeep_out("  [SKIP] {$name} already present.");
            continue;
        }
        $mysql->query("ALTER TABLE `tblSongUsageEvents` {$sql}");
        _migUsageKeep_out("  [OK]   Added {$name}.");
    }
    /* 2. The new link. */
    if ($deleteRule() === null) {
        /* A song deleted while there was no link leaves a record naming nothing; keep the record. */
        $mysql->query('UPDATE `tblSongUsageEvents` u LEFT JOIN `tblSongs` s ON s.`SongId` = u.`SongId`
                          SET u.`KeptSongId` = COALESCE(u.`KeptSongId`, u.`SongId`), u.`SongId` = NULL
                        WHERE u.`SongId` IS NOT NULL AND s.`SongId` IS NULL');
        $mysql->query('ALTER TABLE `tblSongUsageEvents` ADD CONSTRAINT `fk_Usage_Song`
                       FOREIGN KEY (`SongId`) REFERENCES `tblSongs` (`SongId`) ON DELETE SET NULL ON UPDATE CASCADE');
        _migUsageKeep_out('  [OK]   Added the new link: deleting a song now keeps its records.');
    } else {
        _migUsageKeep_out('  [SKIP] The link already keeps records.');
    }
    /* 3. Fill the rows already there, a batch of songs at a time. */
    $filled = 0;
    do {
        $ids = array_column($mysql->query('SELECT DISTINCT `SongId` FROM `tblSongUsageEvents`
                                            WHERE `SongId` IS NOT NULL AND `KeptSongId` IS NULL LIMIT 200')->fetch_all(MYSQLI_NUM), 0);
        usageRecordsKeepDetails($mysql, $ids);
        $filled += count($ids);
    } while (count($ids) === 200);
    _migUsageKeep_out("  [OK]   Copied details onto the records of {$filled} song(s).");
    _migUsageKeep_out('');
    _migUsageKeep_out('=== Done. Usage records are now kept when a song is deleted. ===');
} catch (\Throwable $e) {
    _migUsageKeep_out('ERROR: migration failed: ' . $e->getMessage());
    _migUsageKeep_out('Run the card again to carry on: only missing parts are done.');
    return;
}
