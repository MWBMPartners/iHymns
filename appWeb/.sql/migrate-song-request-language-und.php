<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns - a song request's language defaults to "not known" (und), not English (#2134)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE (plain words):
 * A request saved without a language was filed as English (`tblSongRequests.Language ... DEFAULT 'en'`): a guess
 * recorded as a fact. The shared language policy (MWBM-MEDIA-LANG, LANG-003) says an unknown language is `und`,
 * never a real one. This changes ONLY the column's default and description, restated exactly as
 * appWeb/.sql/schema.sql declares it (rule #19). No stored request is changed: an old `en` cannot be told apart
 * from a real one. Idempotent. Pure SQL, no shared include (rule #41).
 *
 * @migration-modifies tblSongRequests.Language
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-song-request-language-und.php
 *   Web:  /manage/setup-database -> "Song requests: default language to not known (und)"
 *
 * @requires PHP 8.1+ with mysqli
 * @see appWeb/public_html/manage/includes/migration-registry.php  'song-request-language-und' entry
 * @see docs/standards/media-language-bcp47-policy.md  LANG-003, COMPAT-040
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

if (!function_exists('_migSRL_out')) {
    function _migSRL_out(string $m): void { global $isCli; echo $m . ($isCli ? "\n" : "<br>\n"); if (!$isCli) { flush(); } }
}

if (!defined('DB_HOST')) {
    $credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
    if (!file_exists($credFile)) { _migSRL_out('ERROR: MySQL credentials not found. Run install.php first.'); return; }
    require_once $credFile;
}

_migSRL_out('');
_migSRL_out('=== iHymns - song request language defaults to und, not en (#2134) ===');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, defined('DB_PORT') ? (int)DB_PORT : 3306);
    $mysql->set_charset('utf8mb4');
} catch (\mysqli_sql_exception $e) { _migSRL_out('ERROR: MySQL connection failed: ' . $e->getMessage()); return; }

try {
    $row = $mysql->query(
        "SELECT `COLUMN_DEFAULT` FROM INFORMATION_SCHEMA.COLUMNS
          WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblSongRequests' AND `COLUMN_NAME` = 'Language'"
    )->fetch_row();
    if ($row === null) {
        _migSRL_out('  [SKIP] tblSongRequests.Language not found - run the earlier migrations first.');
        return;
    }
    /* MariaDB reports a string default with quotes ('en'), MySQL without. */
    if (trim((string)($row[0] ?? ''), "'") === 'und') {
        _migSRL_out("  [SKIP] tblSongRequests.Language already defaults to 'und'.");
        return;
    }
    $mysql->query(
        "ALTER TABLE `tblSongRequests`
    MODIFY COLUMN `Language` VARCHAR(35) NOT NULL DEFAULT 'und' COMMENT 'BCP 47 tag of the requested song, or the words as typed; und = not given (#2134). Never defaults to a real language (LANG-003). Widened from VARCHAR(10) (#681)'"
    );
    _migSRL_out("  [OK]   tblSongRequests.Language now defaults to 'und'. No request is changed.");
    _migSRL_out('Done.');
} catch (\Throwable $e) {
    _migSRL_out('  ERROR: ' . $e->getMessage());
}
