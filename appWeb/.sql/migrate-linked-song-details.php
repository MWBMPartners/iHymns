<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns - change a song's details once and apply them to its other copies (#2441)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE (plain words):
 * Adds the tables that remember which songs are worth comparing, what each
 * "apply to the other copies" action changed (so it can be undone), which
 * differences a person has accepted and what a person answered about two
 * copies ("same words? same music?"); and the columns for the same questions
 * on the suggestion table. Nothing uses them until the screens are built, and
 * nothing already stored is changed.
 *
 * Additive + IDEMPOTENT (each table and column checked on its own). Pure DDL,
 * no includes (rule #41). Mirrored in schema.sql (rule #19).
 *
 * @migration-adds tblSongMatchKeys
 * @migration-adds tblSongMatchState
 * @migration-adds tblSongDetailBatches
 * @migration-adds tblSongDetailBatchItems
 * @migration-adds tblSongDetailDifferences
 * @migration-adds tblSongLinkAnswers
 * @migration-adds tblSongLinkSuggestions.ReasonsJson
 * @migration-adds tblSongLinkSuggestions.WordsMatch
 * @migration-adds tblSongLinkSuggestions.MusicMatch
 * @migration-adds tblSongLinkSuggestions.RunId
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-linked-song-details.php
 *   Web:  /manage/setup-database -> "Linked song details" button
 *
 * @link https://dev.mysql.com/doc/refman/8.0/en/create-table-foreign-keys.html
 * @requires PHP 8.1+ with mysqli
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}
if (!function_exists('_migLSD_out')) {
    function _migLSD_out(string $m): void { global $isCli; echo $m . ($isCli ? "\n" : "<br>\n"); if (!$isCli) { flush(); } }
    /* A table when $column is '', otherwise a column of it. */
    function _migLSD_exists(\mysqli $db, string $table, string $column = ''): bool
    {
        $s = $db->prepare("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND (? = '' OR COLUMN_NAME = ?) LIMIT 1");
        $s->bind_param('sss', $table, $column, $column);
        $s->execute();
        $e = $s->get_result()->fetch_row() !== null;
        $s->close();
        return $e;
    }
}

if (!defined('DB_HOST')) {
    $credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
    if (!file_exists($credFile)) { _migLSD_out('ERROR: MySQL credentials not found. Run install.php first.'); return; }
    require_once $credFile;
}

_migLSD_out('');
_migLSD_out('=== iHymns - linked song details (#2441) ===');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, defined('DB_PORT') ? (int)DB_PORT : 3306);
    $mysql->set_charset('utf8mb4');
} catch (\mysqli_sql_exception $e) { _migLSD_out('ERROR: MySQL connection failed: ' . $e->getMessage()); return; }
_migLSD_out('Connected to MySQL: ' . DB_NAME);

/* Table order matters: the batch items table links to the batches table. */
$tables = [
    'tblSongMatchKeys' =>
        "CREATE TABLE tblSongMatchKeys (
    Id        BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    SongId    VARCHAR(20)  NOT NULL,
    KeyType   VARCHAR(20)  NOT NULL COMMENT 'title | opening | words | phrase | tune | work | iswc | ccli | isrc (app-validated, never ENUM: rule #20)',
    KeyHash   CHAR(32)     NOT NULL,
    UNIQUE KEY uq_song_type_hash (SongId, KeyType, KeyHash),
    KEY idx_type_hash (KeyType, KeyHash),
    CONSTRAINT fk_MatchKeys_Song FOREIGN KEY (SongId) REFERENCES tblSongs (SongId) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Keys that decide which songs are worth comparing (#2441). Derived: safe to rebuild.'",
    'tblSongMatchState' =>
        "CREATE TABLE tblSongMatchState (
    SongId       VARCHAR(20)  NOT NULL PRIMARY KEY,
    SourceHash   CHAR(32)     NOT NULL COMMENT 'Fingerprint of what the keys were built from',
    RulesVersion INT UNSIGNED NOT NULL,
    BuiltAt      DATETIME     NOT NULL,
    CONSTRAINT fk_MatchState_Song FOREIGN KEY (SongId) REFERENCES tblSongs (SongId) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='When each song had its match keys built (#2441). Derived: safe to rebuild.'",
    'tblSongDetailBatches' =>
        "CREATE TABLE tblSongDetailBatches (
    Id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    Kind         VARCHAR(20)  NOT NULL COMMENT 'details | pd_words | pd_music',
    SourceSongId VARCHAR(20)  NULL DEFAULT NULL,
    GroupId      INT UNSIGNED NULL DEFAULT NULL COMMENT 'tblSongLinks.GroupId at the time (no parent table)',
    Status       VARCHAR(20)  NOT NULL DEFAULT 'applied',
    CreatedBy    INT UNSIGNED NULL DEFAULT NULL,
    CreatedAt    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UndoneBy     INT UNSIGNED NULL DEFAULT NULL,
    UndoneAt     TIMESTAMP    NULL DEFAULT NULL,
    KEY idx_group (GroupId),
    CONSTRAINT fk_DetailBatch_Song FOREIGN KEY (SourceSongId) REFERENCES tblSongs (SongId) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_DetailBatch_CreatedBy FOREIGN KEY (CreatedBy) REFERENCES tblUsers (Id) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_DetailBatch_UndoneBy FOREIGN KEY (UndoneBy) REFERENCES tblUsers (Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='One \"apply these details to the other copies\" action, so it can be undone (#2441).'",
    'tblSongDetailBatchItems' =>
        "CREATE TABLE tblSongDetailBatchItems (
    Id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    BatchId    INT UNSIGNED NOT NULL,
    SongId     VARCHAR(20)  NOT NULL,
    FieldKey   VARCHAR(40)  NOT NULL,
    BeforeJson JSON         NULL,
    AfterJson  JSON         NULL,
    UndoStatus VARCHAR(20)  NOT NULL DEFAULT '',
    KEY idx_batch (BatchId),
    KEY idx_song (SongId),
    CONSTRAINT fk_DetailItem_Batch FOREIGN KEY (BatchId) REFERENCES tblSongDetailBatches (Id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_DetailItem_Song FOREIGN KEY (SongId) REFERENCES tblSongs (SongId) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='What one batch changed on each song, before and after (#2441).'",
    'tblSongDetailDifferences' =>
        "CREATE TABLE tblSongDetailDifferences (
    Id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    SongId     VARCHAR(20)  NOT NULL,
    FieldKey   VARCHAR(40)  NOT NULL,
    ValueHash  CHAR(32)     NOT NULL COMMENT 'The two values accepted side by side; the notice returns when either changes',
    AcceptedBy INT UNSIGNED NULL DEFAULT NULL,
    AcceptedAt TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_song_field_value (SongId, FieldKey, ValueHash),
    CONSTRAINT fk_DetailDiff_Song FOREIGN KEY (SongId) REFERENCES tblSongs (SongId) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_DetailDiff_AcceptedBy FOREIGN KEY (AcceptedBy) REFERENCES tblUsers (Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='\"This difference is correct\" marks on a copy (#2441).'",
    'tblSongLinkAnswers' =>
        "CREATE TABLE tblSongLinkAnswers (
    Id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    SongIdA    VARCHAR(20)  NOT NULL,
    SongIdB    VARCHAR(20)  NOT NULL,
    Kind       VARCHAR(10)  NOT NULL COMMENT 'words | music',
    Answer     VARCHAR(20)  NOT NULL COMMENT 'words: same | altered | different; music: same | different',
    HashA      CHAR(32)     NOT NULL COMMENT 'What SongIdA held when the person answered',
    HashB      CHAR(32)     NOT NULL COMMENT 'What SongIdB held when the person answered',
    AnsweredBy INT UNSIGNED NULL DEFAULT NULL,
    AnsweredAt TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pair_kind (SongIdA, SongIdB, Kind),
    KEY idx_song_b (SongIdB),
    CONSTRAINT fk_LinkAnswer_SongA FOREIGN KEY (SongIdA) REFERENCES tblSongs (SongId) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_LinkAnswer_SongB FOREIGN KEY (SongIdB) REFERENCES tblSongs (SongId) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_LinkAnswer_By FOREIGN KEY (AnsweredBy) REFERENCES tblUsers (Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='A person''s answer about whether two linked songs share words or music (#2441).'",
];
$columns = [
    ['tblSongLinkSuggestions', 'ReasonsJson',
        "ALTER TABLE tblSongLinkSuggestions ADD COLUMN ReasonsJson JSON NULL DEFAULT NULL COMMENT 'Plain-sentence reasons for the match (#2441)' AFTER AuthorsScore"],
    ['tblSongLinkSuggestions', 'WordsMatch',
        "ALTER TABLE tblSongLinkSuggestions ADD COLUMN WordsMatch VARCHAR(20) NOT NULL DEFAULT 'unknown' COMMENT 'same | altered | different | translation | unknown (#2441)' AFTER ReasonsJson"],
    ['tblSongLinkSuggestions', 'MusicMatch',
        "ALTER TABLE tblSongLinkSuggestions ADD COLUMN MusicMatch VARCHAR(20) NOT NULL DEFAULT 'unknown' COMMENT 'same | different | unknown (#2441)' AFTER WordsMatch"],
    ['tblSongLinkSuggestions', 'RunId',
        "ALTER TABLE tblSongLinkSuggestions ADD COLUMN RunId VARCHAR(32) NULL DEFAULT NULL COMMENT 'Rebuild run that last saw this pair; older rows go only when a run finishes (#2441)' AFTER MusicMatch"],
];

try {
    foreach ($tables as $name => $sql) {
        if (_migLSD_exists($mysql, $name)) { _migLSD_out("  [SKIP] {$name} already present."); continue; }
        $mysql->query($sql);
        _migLSD_out("  [OK]   Created {$name}.");
    }
    /* The first form of this table held one row per song and detail. */
    $keys = array_column($mysql->query("SELECT DISTINCT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
                                          AND TABLE_NAME = 'tblSongDetailDifferences'")->fetch_all(MYSQLI_NUM), 0);
    $alter = [];
    if (!in_array('uq_song_field_value', $keys, true)) { $alter[] = 'ADD UNIQUE KEY uq_song_field_value (SongId, FieldKey, ValueHash)'; }
    if (in_array('uq_song_field', $keys, true)) { $alter[] = 'DROP KEY uq_song_field'; }
    if ($alter !== []) {
        $mysql->query('ALTER TABLE tblSongDetailDifferences ' . implode(', ', $alter));
        _migLSD_out('  [OK]   Updated the unique key of tblSongDetailDifferences.');
    }
    foreach ($columns as [$table, $column, $sql]) {
        if (!_migLSD_exists($mysql, $table)) { _migLSD_out("  [WAIT] {$table} does not exist yet: run its own card, then this one again."); continue; }
        if (_migLSD_exists($mysql, $table, $column)) { _migLSD_out("  [SKIP] {$table}.{$column} already present."); continue; }
        $mysql->query($sql);
        _migLSD_out("  [OK]   Added {$table}.{$column}.");
    }
    _migLSD_out('Done. Nothing changes for anyone.');
} catch (\Throwable $e) {
    _migLSD_out('ERROR: ' . $e->getMessage());
}
