<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns — Title Case song titles: the database part (#2544, D-226, D-227)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: adds a "keep my capitals exactly as typed" tick to songs, their other
 * titles and works, a place for the wording a title was made from (so setting the
 * language later can start again from it, D-232), and a list of the title changes
 * so they can be undone.
 * **No title is changed by this.** Safe to run again.
 *
 * @migration-adds tblSongs.TitleAsTyped
 * @migration-adds tblSongAlternativeTitles.TitleAsTyped
 * @migration-adds tblWorks.TitleAsTyped
 * @migration-adds tblSongs.TitleTyped
 * @migration-adds tblSongAlternativeTitles.TitleTyped
 * @migration-adds tblWorks.TitleTyped
 * @migration-adds tblTitleCaseChanges
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-title-case.php
 *   Web:  /manage/setup-database
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

function _migTitleCase_output(string $m): void
{
    global $isCli;
    echo $m . ($isCli ? "\n" : "<br>\n");
    if (!$isCli) { flush(); }
}

$credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
if (!file_exists($credFile)) {
    _migTitleCase_output('ERROR: MySQL credentials not found. Run install.php first.');
    return;
}
require_once $credFile;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
    $mysql->set_charset(defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4');

    $comment = '1 = keep this title exactly as typed: it is never put into Title Case (#2544, D-227). Written only through includes/song_title_store.php.';
    $typedComment = 'The wording the title was made from, when Title Case changed it; NULL when the title is that wording (#2544, D-232). Written only through includes/song_title_store.php.';
    foreach (['tblSongs' => ['NormalizedTitle', 500], 'tblSongAlternativeTitles' => ['Title', 255], 'tblWorks' => ['Title', 255]] as $table => [$after, $length]) {
        if (!$mysql->query("SHOW TABLES LIKE '{$table}'")->num_rows) {
            _migTitleCase_output("  [SKIP] {$table} does not exist on this install.");
            continue;
        }
        /* Checked one column at a time: a site may have run this card before TitleTyped was part of it. */
        foreach ([
            'TitleAsTyped' => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT '{$comment}' AFTER `{$after}`",
            'TitleTyped'   => "VARCHAR({$length}) NULL DEFAULT NULL COMMENT '{$typedComment}' AFTER `TitleAsTyped`",
        ] as $column => $definition) {
            if ($mysql->query("SHOW COLUMNS FROM `{$table}` LIKE '{$column}'")->num_rows) {
                _migTitleCase_output("  [SKIP] {$table}.{$column} is already there.");
            } else {
                $mysql->query("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
                _migTitleCase_output("  [OK] added {$table}.{$column}.");
            }
        }
    }

    if ($mysql->query("SHOW TABLES LIKE 'tblTitleCaseChanges'")->num_rows) {
        _migTitleCase_output('  [SKIP] tblTitleCaseChanges is already there.');
    } else {
        $mysql->query(
            'CREATE TABLE IF NOT EXISTS tblTitleCaseChanges (
                Id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                Batch       VARCHAR(32)  NOT NULL,
                Kind        VARCHAR(10)  NOT NULL,
                RecordId    VARCHAR(20)  NOT NULL,
                OldTitle    VARCHAR(500) NOT NULL,
                NewTitle    VARCHAR(500) NOT NULL,
                ChangedBy   INT UNSIGNED NULL DEFAULT NULL,
                ChangedAt   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UndoneAt    DATETIME     NULL DEFAULT NULL,

                INDEX idx_batch  (Batch),
                INDEX idx_record (Kind, RecordId),
                INDEX idx_ChangedBy (ChangedBy),

                CONSTRAINT fk_TitleCaseChanges_User
                    FOREIGN KEY (ChangedBy) REFERENCES tblUsers(Id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        _migTitleCase_output('  [OK] created tblTitleCaseChanges.');
    }
    _migTitleCase_output('=== Done. ===');
} catch (\mysqli_sql_exception $e) {
    _migTitleCase_output('ERROR: ' . $e->getMessage());
}
