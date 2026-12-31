<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns - the book import inbox tables (#1766, step 3a)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * PURPOSE (plain words):
 * Adds eight tables that hold a scanned book, the check that it may be used,
 * its pages, the words read from them, and one waiting item per song. It also
 * adds one column to the songbooks table, so a book made hidden is announced to
 * partners when it is first switched on. Nothing already stored is changed.
 * Plan: docs/plans/book-import-inbox-1766.md.
 *
 * Additive + IDEMPOTENT (each table and the column checked on their own, so a run
 * that stopped half way completes on the next). Pure DDL, no includes (rule #41). Mirrored
 * in schema.sql (rule #19).
 *
 * @migration-adds tblImportSources
 * @migration-adds tblImportChecks
 * @migration-adds tblImportRuns
 * @migration-adds tblImportFiles
 * @migration-adds tblImportPages
 * @migration-adds tblImportPageTexts
 * @migration-adds tblImportItems
 * @migration-adds tblImportItemEvents
 * @migration-adds tblSongbooks.AnnouncementOwed
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-import-inbox.php
 *   Web:  /manage/setup-database -> "Book import inbox" button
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
if (!function_exists('_migImp_out')) {
    function _migImp_out(string $m): void { global $isCli; echo $m . ($isCli ? "\n" : "<br>\n"); if (!$isCli) { flush(); } }
    function _migImp_exists(\mysqli $db, string $table): bool
    {
        $s = $db->prepare('SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
        $s->bind_param('s', $table);
        $s->execute();
        $e = $s->get_result()->fetch_row() !== null;
        $s->close();
        return $e;
    }
}

if (!defined('DB_HOST')) {
    $credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
    if (!file_exists($credFile)) { _migImp_out('ERROR: MySQL credentials not found. Run install.php first.'); return; }
    require_once $credFile;
}

_migImp_out('');
_migImp_out('=== iHymns - book import inbox (#1766) ===');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, defined('DB_PORT') ? (int)DB_PORT : 3306);
    $mysql->set_charset('utf8mb4');
} catch (\mysqli_sql_exception $e) { _migImp_out('ERROR: MySQL connection failed: ' . $e->getMessage()); return; }
_migImp_out('Connected to MySQL: ' . DB_NAME);

/* Order matters: each table links only to tables above it (or already there). */
$tables = [
    'tblImportSources' => <<<'SQL'
CREATE TABLE tblImportSources (
    Id                 INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    Kind               VARCHAR(20)   NOT NULL COMMENT 'ia | pdf | images (app-validated)',
    SourceKey          VARCHAR(190)  NOT NULL COMMENT 'What makes it the same source again: the archive.org identifier, the sha256 of the PDF, or a random key for a set of images',
    PartLabel          VARCHAR(100)  NOT NULL DEFAULT '' COMMENT 'Volume or part when one book is made of several sources',
    Title              VARCHAR(500)  NOT NULL DEFAULT '',
    Creator            VARCHAR(500)  NULL DEFAULT NULL,
    Publisher          VARCHAR(500)  NULL DEFAULT NULL,
    PublishedText      VARCHAR(100)  NULL DEFAULT NULL COMMENT 'The date as printed or as listed',
    SourceUrl          VARCHAR(1000) NULL DEFAULT NULL COMMENT 'Staff only, never shown to the public',
    OriginalFileName   VARCHAR(255)  NULL DEFAULT NULL,
    OriginalSha256     CHAR(64)      NULL DEFAULT NULL,
    PageCount          INT UNSIGNED  NULL DEFAULT NULL,
    Language           VARCHAR(35)   NULL DEFAULT NULL COMMENT 'Suggested language for new songs, NULL = not known',
    TargetSongbookId   INT UNSIGNED  NULL DEFAULT NULL COMMENT 'The songbook, meaning the exact edition, these songs belong to',
    HoldsBookHidden    TINYINT(1)    NOT NULL DEFAULT 0 COMMENT '1 = the book was hidden when linked and stays hidden until every item is decided',
    Status             VARCHAR(20)   NOT NULL DEFAULT 'open' COMMENT 'open | finished | archived (app-validated)',
    CreatedBy          INT UNSIGNED  NULL DEFAULT NULL,
    Version            INT UNSIGNED  NOT NULL DEFAULT 1 COMMENT 'Goes up on every change, so two people cannot overwrite each other',
    MetaJson           JSON          NULL DEFAULT NULL,
    CreatedAt          TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UpdatedAt          TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_Import_Source (Kind, SourceKey),
    INDEX idx_Target (TargetSongbookId, HoldsBookHidden),
    INDEX idx_Status (Status, UpdatedAt),
    CONSTRAINT fk_ImportSource_Songbook FOREIGN KEY (TargetSongbookId) REFERENCES tblSongbooks (Id) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_ImportSource_CreatedBy FOREIGN KEY (CreatedBy) REFERENCES tblUsers (Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='One scanned book, PDF or set of images in the import inbox (#1766).'
SQL,
    'tblImportChecks' => <<<'SQL'
CREATE TABLE tblImportChecks (
    Id             INT UNSIGNED      AUTO_INCREMENT PRIMARY KEY,
    SourceId       INT UNSIGNED      NOT NULL,
    Kind           VARCHAR(20)       NOT NULL COMMENT 'checked | withdrawn (app-validated). The newest row decides',
    EvidenceType   VARCHAR(30)       NULL DEFAULT NULL COMMENT 'ia_copyright_field | publication_year (app-validated)',
    EvidenceText   VARCHAR(1000)     NULL DEFAULT NULL COMMENT 'The year and copyright words known that day, copied as they were',
    PublishedYear  SMALLINT UNSIGNED NULL DEFAULT NULL,
    PersonTicked   TINYINT(1)        NOT NULL DEFAULT 0 COMMENT '1 = the person ticked: I have checked',
    Reason         TEXT              NULL DEFAULT NULL COMMENT 'Required for withdrawn',
    MadeBy         INT UNSIGNED      NULL DEFAULT NULL,
    MadeAt         DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_Source (SourceId, Id),
    CONSTRAINT fk_ImportCheck_Source FOREIGN KEY (SourceId) REFERENCES tblImportSources (Id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ImportCheck_MadeBy FOREIGN KEY (MadeBy) REFERENCES tblUsers (Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Who decided a source may be imported, and why. Rows are only ever added (#1766).'
SQL,
    'tblImportRuns' => <<<'SQL'
CREATE TABLE tblImportRuns (
    Id             INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    SourceId       INT UNSIGNED  NOT NULL,
    Route          VARCHAR(20)   NOT NULL COMMENT 'archive | pdf_text | helper_mac | helper_windows | browser | cloud (app-validated)',
    Engine         VARCHAR(100)  NOT NULL DEFAULT '' COMMENT 'Name and version of the text recognition used',
    Splitter       VARCHAR(40)   NOT NULL DEFAULT '' COMMENT 'Name and version of the song splitter used',
    ClientRef      CHAR(36)      NOT NULL COMMENT 'Random id chosen by the caller, so asking twice starts one run',
    Status         VARCHAR(20)   NOT NULL DEFAULT 'queued' COMMENT 'queued | running | finished | failed | cancelled (app-validated)',
    PageFrom       INT UNSIGNED  NULL DEFAULT NULL,
    PageTo         INT UNSIGNED  NULL DEFAULT NULL,
    PagesDone      INT UNSIGNED  NOT NULL DEFAULT 0,
    StartedBy      INT UNSIGNED  NULL DEFAULT NULL,
    ClaimKeyHash   CHAR(64)      NULL DEFAULT NULL COMMENT 'sha256 of the key held by the helper doing this run',
    ClaimedUntil   DATETIME      NULL DEFAULT NULL COMMENT 'UTC. After this another helper may take the run over',
    ErrorText      VARCHAR(500)  NULL DEFAULT NULL,
    CostMinor      INT UNSIGNED  NULL DEFAULT NULL COMMENT 'Paid recognition only: cost in the smallest unit of the currency',
    CostCurrency   CHAR(3)       NULL DEFAULT NULL,
    FinishedAt     DATETIME      NULL DEFAULT NULL,
    MetaJson       JSON          NULL DEFAULT NULL,
    CreatedAt      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UpdatedAt      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_Import_Run (SourceId, ClientRef),
    INDEX idx_Status (Status, ClaimedUntil),
    CONSTRAINT fk_ImportRun_Source FOREIGN KEY (SourceId) REFERENCES tblImportSources (Id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ImportRun_StartedBy FOREIGN KEY (StartedBy) REFERENCES tblUsers (Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='One reading of a source by one route. Also the job list for the helper apps (#1766).'
SQL,
    'tblImportFiles' => <<<'SQL'
CREATE TABLE tblImportFiles (
    Id             INT UNSIGNED    AUTO_INCREMENT PRIMARY KEY,
    SourceId       INT UNSIGNED    NOT NULL,
    Kind           VARCHAR(20)     NOT NULL COMMENT 'page_picture | musicxml (app-validated)',
    UploadSha256   CHAR(64)        NOT NULL COMMENT 'Fingerprint of the bytes as sent, so sending twice stores once',
    Sha256         CHAR(64)        NOT NULL COMMENT 'Fingerprint of the bytes as stored',
    StorageBackend VARCHAR(20)     NOT NULL DEFAULT 'filesystem' COMMENT 'filesystem (app-validated)',
    StoragePath    VARCHAR(255)    NOT NULL COMMENT 'Relative to appWeb/uploads/imports, never an address',
    MimeType       VARCHAR(127)    NOT NULL,
    SizeBytes      BIGINT UNSIGNED NOT NULL,
    Width          INT UNSIGNED    NULL DEFAULT NULL,
    Height         INT UNSIGNED    NULL DEFAULT NULL,
    ItemId         INT UNSIGNED    NULL DEFAULT NULL COMMENT 'Soft reference to tblImportItems.Id for a file that belongs to one song',
    SongMediaId    INT UNSIGNED    NULL DEFAULT NULL COMMENT 'Soft reference to tblSongMedia.Id once attached to a song',
    IsExperimental TINYINT(1)      NOT NULL DEFAULT 0 COMMENT '1 = computer-read music that a person must check',
    AddedBy        INT UNSIGNED    NULL DEFAULT NULL,
    MetaJson       JSON            NULL DEFAULT NULL,
    CreatedAt      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_Import_File (SourceId, Kind, UploadSha256),
    INDEX idx_Item (ItemId),
    CONSTRAINT fk_ImportFile_Source FOREIGN KEY (SourceId) REFERENCES tblImportSources (Id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ImportFile_AddedBy FOREIGN KEY (AddedBy) REFERENCES tblUsers (Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Page pictures and music files kept for the import inbox (#1766).'
SQL,
    'tblImportPages' => <<<'SQL'
CREATE TABLE tblImportPages (
    Id           INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    SourceId     INT UNSIGNED  NOT NULL,
    PageNumber   INT UNSIGNED  NOT NULL COMMENT 'Position in the scan, counting from 1',
    PrintedLabel VARCHAR(20)   NULL DEFAULT NULL COMMENT 'The page number printed on the page, if known',
    FileId       INT UNSIGNED  NULL DEFAULT NULL COMMENT 'The stored picture, NULL until there is one',
    RemoteRef    VARCHAR(500)  NULL DEFAULT NULL COMMENT 'How the server can fetch the picture from the Archive. Never a free address',
    MetaJson     JSON          NULL DEFAULT NULL,
    CreatedAt    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UpdatedAt    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_Import_Page (SourceId, PageNumber),
    INDEX idx_File (FileId),
    CONSTRAINT fk_ImportPage_Source FOREIGN KEY (SourceId) REFERENCES tblImportSources (Id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ImportPage_File FOREIGN KEY (FileId) REFERENCES tblImportFiles (Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='One page of a source (#1766).'
SQL,
    'tblImportPageTexts' => <<<'SQL'
CREATE TABLE tblImportPageTexts (
    Id          INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    PageId      INT UNSIGNED  NOT NULL,
    RunId       INT UNSIGNED  NOT NULL,
    PageText    MEDIUMTEXT    NOT NULL COMMENT 'Machine words, never edited',
    WordsJson   MEDIUMTEXT    NULL DEFAULT NULL COMMENT 'List of [word, left, top, width, height, sureness 0-100 or null], positions in ten-thousandths of the page',
    Confidence  DECIMAL(4,3)  NULL DEFAULT NULL COMMENT 'Average sureness from 0 to 1, NULL = not given',
    Sha256      CHAR(64)      NOT NULL COMMENT 'sha256 of PageText, a zero byte, then WordsJson',
    CreatedAt   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_Import_PageText (PageId, RunId),
    INDEX idx_Run (RunId),
    CONSTRAINT fk_ImportPageText_Page FOREIGN KEY (PageId) REFERENCES tblImportPages (Id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ImportPageText_Run FOREIGN KEY (RunId) REFERENCES tblImportRuns (Id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='What one run read on one page. Reading again adds a row and keeps the old one (#1766).'
SQL,
    'tblImportItems' => <<<'SQL'
CREATE TABLE tblImportItems (
    Id               INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
    SourceId         INT UNSIGNED  NOT NULL,
    RunId            INT UNSIGNED  NOT NULL,
    PieceKey         VARCHAR(40)   NOT NULL COMMENT 'Place within the run, for example 12, or 12/1 and 12/2 after a split',
    SortOrder        INT UNSIGNED  NOT NULL COMMENT 'Book order, in steps of 1000 so split pieces fit between',
    PrintedNumber    VARCHAR(20)   NULL DEFAULT NULL COMMENT 'As printed, for example 123a',
    SongNumber       INT UNSIGNED  NULL DEFAULT NULL COMMENT 'The whole number, NULL when the printed form is not one',
    PageStart        INT UNSIGNED  NULL DEFAULT NULL,
    PageEnd          INT UNSIGNED  NULL DEFAULT NULL,
    MachineTitle     VARCHAR(500)  NOT NULL DEFAULT '',
    MachineFirstLine VARCHAR(500)  NOT NULL DEFAULT '',
    MachineText      MEDIUMTEXT    NOT NULL COMMENT 'All the words of this piece as read, never edited',
    MachineJson      JSON          NULL DEFAULT NULL COMMENT 'Guessed sections, writer and tune hints, doubtful words',
    TitleKey         VARCHAR(500)  NOT NULL DEFAULT '' COMMENT 'ihymns_normalize_title() of the title in use',
    DraftJson        JSON          NULL DEFAULT NULL COMMENT 'The edited version, NULL until a person edits',
    CheckResult      VARCHAR(20)   NOT NULL DEFAULT 'not_checked' COMMENT 'not_checked | clean | look (app-validated)',
    CheckFlags       JSON          NULL DEFAULT NULL COMMENT 'List of flag words from the automatic check',
    Confidence       DECIMAL(4,3)  NULL DEFAULT NULL,
    ProposedAction   VARCHAR(20)   NOT NULL DEFAULT 'unsure' COMMENT 'new_song | correction | already_there | unsure (app-validated)',
    MatchSongId      VARCHAR(20)   NULL DEFAULT NULL COMMENT 'The existing song this looks like',
    MatchScore       DECIMAL(4,3)  NULL DEFAULT NULL,
    State            VARCHAR(20)   NOT NULL DEFAULT 'waiting' COMMENT 'waiting | set_aside | accepted | correction_sent | corrected | already_there | rejected | replaced (app-validated)',
    DecidedBy        INT UNSIGNED  NULL DEFAULT NULL,
    DecidedAt        DATETIME      NULL DEFAULT NULL,
    DecisionNote     TEXT          NULL DEFAULT NULL,
    SongId           VARCHAR(20)   NULL DEFAULT NULL COMMENT 'The song made from this item, or the song corrected by it',
    LyricsId         INT UNSIGNED  NULL DEFAULT NULL COMMENT 'The proposed version in the lyrics review queue',
    BaseFingerprint  CHAR(64)      NULL DEFAULT NULL COMMENT 'Fingerprint of the song when the correction was sent',
    FromItemId       INT UNSIGNED  NULL DEFAULT NULL COMMENT 'The piece this was split or joined from',
    Version          INT UNSIGNED  NOT NULL DEFAULT 1 COMMENT 'Goes up on every change by a person',
    MetaJson         JSON          NULL DEFAULT NULL,
    CreatedAt        TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UpdatedAt        TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_Import_Item (RunId, PieceKey),
    INDEX idx_Source_State (SourceId, State, SortOrder),
    INDEX idx_Source_Number (SourceId, SongNumber),
    INDEX idx_Match (MatchSongId),
    INDEX idx_Song (SongId),
    CONSTRAINT fk_ImportItem_Source FOREIGN KEY (SourceId) REFERENCES tblImportSources (Id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ImportItem_Run FOREIGN KEY (RunId) REFERENCES tblImportRuns (Id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ImportItem_Match FOREIGN KEY (MatchSongId) REFERENCES tblSongs (SongId) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_ImportItem_Song FOREIGN KEY (SongId) REFERENCES tblSongs (SongId) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_ImportItem_Lyrics FOREIGN KEY (LyricsId) REFERENCES tblLyrics (Id) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_ImportItem_From FOREIGN KEY (FromItemId) REFERENCES tblImportItems (Id) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT fk_ImportItem_DecidedBy FOREIGN KEY (DecidedBy) REFERENCES tblUsers (Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='One song found in a source, waiting for a person (#1766).'
SQL,
    'tblImportItemEvents' => <<<'SQL'
CREATE TABLE tblImportItemEvents (
    Id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ItemId      INT UNSIGNED  NOT NULL,
    Action      VARCHAR(30)   NOT NULL COMMENT 'edited | accepted | correction_sent | corrected | correction_refused | already_there | rejected | set_aside | reopened | split | joined | replaced (app-validated)',
    FromState   VARCHAR(20)   NOT NULL DEFAULT '',
    ToState     VARCHAR(20)   NOT NULL DEFAULT '',
    BeforeJson  JSON          NULL DEFAULT NULL COMMENT 'The draft before this change, so an edit can be taken back',
    SongIdText  VARCHAR(20)   NULL DEFAULT NULL COMMENT 'The song id on that day, kept even if the song is later removed',
    Note        TEXT          NULL DEFAULT NULL,
    MadeBy      INT UNSIGNED  NULL DEFAULT NULL,
    MadeAt      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_Item (ItemId, Id),
    CONSTRAINT fk_ImportEvent_Item FOREIGN KEY (ItemId) REFERENCES tblImportItems (Id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_ImportEvent_MadeBy FOREIGN KEY (MadeBy) REFERENCES tblUsers (Id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='What happened to each item, by whom, with the earlier draft (#1766). Rows are only ever added.'
SQL,
];

try {
    foreach ($tables as $name => $sql) {
        if (_migImp_exists($mysql, $name)) { _migImp_out("  [SKIP] {$name} already present."); continue; }
        $mysql->query($sql);
        _migImp_out("  [OK]   Created {$name}.");
    }
    $has = static function (string $column) use ($mysql): bool {
        return $mysql->query("SHOW COLUMNS FROM `tblSongbooks` LIKE '{$column}'")->num_rows === 1;
    };
    if ($has('AnnouncementOwed')) {
        _migImp_out('  [SKIP] tblSongbooks.AnnouncementOwed already present.');
    } else {
        $mysql->query("ALTER TABLE tblSongbooks ADD COLUMN AnnouncementOwed TINYINT(1)     NOT NULL DEFAULT 0 COMMENT '1 = made hidden and partners not yet told of it; cleared when first switched on (#1766)'"
            . ($has('IsDisabled') ? ' AFTER IsDisabled' : ''));
        _migImp_out('  [OK]   Added tblSongbooks.AnnouncementOwed.');
    }
    _migImp_out('Done. Nothing changes for anyone.');
} catch (\Throwable $e) {
    _migImp_out('ERROR: ' . $e->getMessage());
}
