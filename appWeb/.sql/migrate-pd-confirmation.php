<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns — public-domain confirmation columns (#2280, D-017/D-018)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * The existing LyricsPublicDomain / MusicPublicDomain flags do not record WHO set
 * them (importers, the seed's text match and curators all write them), so "a person
 * confirmed this is public domain" cannot be told from "something set a flag".
 * This adds four DORMANT columns to tblSongs — who and when, for the lyrics and for
 * the music — plus a serve index and two attribution FKs (ON DELETE SET NULL).
 * Designed once (rules #19/#20): datetime stamps, no ENUM, no status word.
 *
 * NO BACKFILL (plan section 4.4): nothing is auto-confirmed. Curators confirm.
 * This migration NEVER touches tblAccessTiers (D-020: the free tier is a database
 * setting edited on /manage/tiers, not a migration).
 *
 * Idempotent: every object is probed before it is created.
 *
 * @migration-adds tblSongs.LyricsPdConfirmedAt
 * @migration-adds tblSongs.LyricsPdConfirmedBy
 * @migration-adds tblSongs.MusicPdConfirmedAt
 * @migration-adds tblSongs.MusicPdConfirmedBy
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/migrate-pd-confirmation.php
 *   Web:  /manage/setup-database -> "Public-domain confirmation (#2280)"
 *
 * @requires PHP 8.1+ with mysqli
 */

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}
function _migPDC_output(string $m): void { global $isCli; echo $m . ($isCli ? "\n" : "<br>\n"); if (!$isCli) flush(); }
function _migPDC_columnExists(\mysqli $db, string $t, string $c): bool
{
    $st = $db->prepare("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
    $st->bind_param('ss', $t, $c); $st->execute();
    $ok = $st->get_result()->fetch_row() !== null; $st->close(); return $ok;
}
function _migPDC_indexExists(\mysqli $db, string $t, string $idx): bool
{
    $st = $db->prepare("SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1");
    $st->bind_param('ss', $t, $idx); $st->execute();
    $ok = $st->get_result()->fetch_row() !== null; $st->close(); return $ok;
}
function _migPDC_constraintExists(\mysqli $db, string $t, string $c): bool
{
    $st = $db->prepare("SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? LIMIT 1");
    $st->bind_param('ss', $t, $c); $st->execute();
    $ok = $st->get_result()->fetch_row() !== null; $st->close(); return $ok;
}

$credFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
if (!file_exists($credFile)) { _migPDC_output("ERROR: MySQL credentials not found. Run install.php first."); return; }
require_once $credFile;

_migPDC_output("");
_migPDC_output("=== iHymns — Public-domain confirmation (#2280) ===");

try {
    $mysql = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    $mysql->set_charset('utf8mb4');
} catch (\mysqli_sql_exception $e) { _migPDC_output("ERROR: MySQL connection failed: " . $e->getMessage()); return; }
_migPDC_output("Connected to MySQL: " . DB_NAME);

try {
    /* The four columns, byte-identical to their schema.sql mirrors (rule #19).
       Hardcoded PHP constants only (rule #5a). */
    $columns = [
        'LyricsPdConfirmedAt' => "ALTER TABLE tblSongs
                ADD COLUMN LyricsPdConfirmedAt DATETIME NULL DEFAULT NULL
                COMMENT 'UTC instant a person confirmed the LYRICS are public domain (#2280, D-018). DATETIME not TIMESTAMP (rule #20). NULL = not confirmed. A song counts as lyrics-confirmed only when LyricsPublicDomain = 1 AND this is NOT NULL; a date-based suggestion (LyricsPdFromYear) never sets it'
                AFTER DeleteNote",
        'LyricsPdConfirmedBy' => "ALTER TABLE tblSongs
                ADD COLUMN LyricsPdConfirmedBy INT UNSIGNED NULL DEFAULT NULL
                COMMENT 'FK to tblUsers.Id: who confirmed the lyrics are public domain (#2280). ON DELETE SET NULL so erasing the curator account keeps the confirmation but drops the attribution'
                AFTER LyricsPdConfirmedAt",
        'MusicPdConfirmedAt' => "ALTER TABLE tblSongs
                ADD COLUMN MusicPdConfirmedAt DATETIME NULL DEFAULT NULL
                COMMENT 'UTC instant a person confirmed the MUSIC is public domain (#2280, D-018). NULL = not confirmed. Music-confirmed only when MusicPublicDomain = 1 AND this is NOT NULL'
                AFTER LyricsPdConfirmedBy",
        'MusicPdConfirmedBy' => "ALTER TABLE tblSongs
                ADD COLUMN MusicPdConfirmedBy INT UNSIGNED NULL DEFAULT NULL
                COMMENT 'FK to tblUsers.Id: who confirmed the music is public domain (#2280). ON DELETE SET NULL (see LyricsPdConfirmedBy)'
                AFTER MusicPdConfirmedAt",
    ];
    foreach ($columns as $col => $ddl) {
        if (_migPDC_columnExists($mysql, 'tblSongs', $col)) {
            _migPDC_output("  [SKIP] tblSongs.$col already present.");
        } else {
            $mysql->query($ddl);
            _migPDC_output("  [OK] Added tblSongs.$col.");
        }
    }

    /* Serve index: the visibility check filters on the flag, then the stamp. */
    if (_migPDC_indexExists($mysql, 'tblSongs', 'idx_Songs_PdServe')) {
        _migPDC_output("  [SKIP] idx_Songs_PdServe already present.");
    } else {
        $mysql->query("ALTER TABLE tblSongs ADD INDEX idx_Songs_PdServe (LyricsPublicDomain, LyricsPdConfirmedAt)");
        _migPDC_output("  [OK] Added index idx_Songs_PdServe.");
    }

    foreach (['fk_Songs_LyricsPdConfirmedBy' => 'LyricsPdConfirmedBy', 'fk_Songs_MusicPdConfirmedBy' => 'MusicPdConfirmedBy'] as $fk => $col) {
        if (_migPDC_constraintExists($mysql, 'tblSongs', $fk)) {
            _migPDC_output("  [SKIP] $fk already present.");
        } else {
            $mysql->query("ALTER TABLE tblSongs ADD CONSTRAINT $fk FOREIGN KEY ($col) REFERENCES tblUsers(Id) ON DELETE SET NULL ON UPDATE CASCADE");
            _migPDC_output("  [OK] Added constraint $fk.");
        }
    }
    _migPDC_output("Migration complete.");
} catch (\mysqli_sql_exception $e) {
    _migPDC_output("ERROR: " . $e->getMessage());
}
