<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns — Work address redirects (#2604, D-259)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a place to remember the old address of a work that was joined into
 * another, so the old link still opens and the join can be undone.
 * **No work is changed by this.** Safe to run again.
 *
 * @migration-adds tblWorkRedirects
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-work-redirects.php
 *   Web:  /manage/setup-database
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

function _migWorkRedirects_output(string $m): void { global $isCli; echo $m . ($isCli ? "\n" : "<br>\n"); if (!$isCli) { flush(); } }

$credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
if (!file_exists($credFile)) { _migWorkRedirects_output('ERROR: MySQL credentials not found. Run install.php first.'); return; }
require_once $credFile;

_migWorkRedirects_output('=== iHymns — Work address redirects (tblWorkRedirects) ===');

try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, defined('DB_PORT') ? (int)DB_PORT : 3306);
    $mysql->set_charset('utf8mb4');
    if (!$mysql->query("SHOW TABLES LIKE 'tblWorks'")->num_rows) {
        _migWorkRedirects_output('  [SKIP] tblWorks does not exist on this install. Run the Works card first.');
        return;
    }
    if ($mysql->query("SHOW TABLES LIKE 'tblWorkRedirects'")->num_rows) {
        _migWorkRedirects_output('  [SKIP] tblWorkRedirects is already there.');
    } else {
        $mysql->query(
            "CREATE TABLE IF NOT EXISTS tblWorkRedirects (
    Id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    OldWorkId     INT UNSIGNED NOT NULL COMMENT 'tblWorks.Id the retired work had (no foreign key: that row is gone)',
    OldSlug       VARCHAR(80)  NOT NULL COMMENT 'Old /work/ address of the retired work',
    OldIlId       VARCHAR(16)  NULL DEFAULT NULL COMMENT 'Old internal id (ILW...) of the retired work',
    KeptWorkId    INT UNSIGNED NOT NULL COMMENT 'The work that took its place',
    RetiredJson   MEDIUMTEXT   NOT NULL COMMENT 'Full copy of the retired tblWorks row, so the join can be undone',
    KeptStateJson MEDIUMTEXT   NOT NULL COMMENT 'The kept row before and after the join: undo is offered only while it still matches',
    JoinedBy      INT UNSIGNED NULL DEFAULT NULL,
    JoinedAt      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_OldSlug  (OldSlug),
    INDEX idx_OldIlId  (OldIlId),
    INDEX idx_OldWork  (OldWorkId),
    INDEX idx_KeptWork (KeptWorkId),
    INDEX idx_JoinedBy (JoinedBy),

    CONSTRAINT fk_WorkRedirects_Kept
        FOREIGN KEY (KeptWorkId) REFERENCES tblWorks(Id) ON DELETE CASCADE,
    CONSTRAINT fk_WorkRedirects_User
        FOREIGN KEY (JoinedBy) REFERENCES tblUsers(Id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Works joined into one by hand (#2604, D-259): old address, old id, kept work and a copy of the retired row. Written only by includes/work_pairs.php.'"
        );
        _migWorkRedirects_output('  [OK] created tblWorkRedirects.');
    }
    _migWorkRedirects_output('=== Done. ===');
} catch (\mysqli_sql_exception $e) {
    _migWorkRedirects_output('ERROR: ' . $e->getMessage());
}
