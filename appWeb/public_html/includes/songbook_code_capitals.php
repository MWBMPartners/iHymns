<?php

declare(strict_types=1);

/**
 * iHymns - stored songbook codes take the book's own capitals (#2598, decision D-260)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a song was saved as "MISC" when the book is called "Misc". This finds
 * every such copy of a songbook code and rewrites its capitals, nothing else.
 *
 * DETAILED: the database compares codes ignoring capitals, so the wrong spelling
 * passes every link and query; only PHP and the screen see the difference. One
 * list of places, read by both the database card and its "is there work?" check.
 * SongId is never touched, and neither is any number.
 *
 * Left alone on purpose:
 *   tblSongRequests.Songbook          words typed by the person asking
 *   tblContentLicences.SongbooksAllowed  JSON list that no code reads
 *   tblUserProfileItems / saved sign-in settings  each person's own choices
 *   activity log, revisions, import reports, webhooks  a record of what happened
 *
 * @link https://dev.mysql.com/doc/refman/8.0/en/charset-binary-collations.html
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/** [table, column, extra condition on that table (alias t)]. */
const SONGBOOK_CODE_COPIES = [
    ['tblSongs', 'SongbookAbbr', ''],
    ['tblSongbookEntries', 'SongbookAbbr', ''],
    ['tblIaImportCandidates', 'SongbookAbbr', ''],
    ['tblSongUsageEvents', 'KeptSongbookAbbr', ''],
    /* EntityId also holds song ids and feature names: songbook rules only. */
    ['tblContentRestrictions', 'EntityId', "t.`EntityType` = 'songbook'"],
];

/** The places above that exist on this database (a card not yet run is not an error). */
function songbookCodeCopiesPresent(\mysqli $db): array
{
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $present = [];
    foreach (SONGBOOK_CODE_COPIES as $copy) {
        [$table, $column] = $copy;
        $stmt->bind_param('ss', $table, $column);
        $stmt->execute();
        if ((int)$stmt->get_result()->fetch_row()[0] > 0) {
            $present[] = $copy;
        }
    }
    $stmt->close();
    return $present;
}

/**
 * The rows of one place whose code differs from the book's in capitals only:
 * equal as the database compares text, different byte for byte, same length
 * (the database also ignores trailing spaces, which are not capitals).
 */
function songbookCodeMismatchSql(string $column, string $extra): array
{
    return [
        "`tblSongbooks` b ON b.`Abbreviation` = t.`{$column}`",
        "CAST(t.`{$column}` AS BINARY) <> CAST(b.`Abbreviation` AS BINARY)
           AND CHAR_LENGTH(t.`{$column}`) = CHAR_LENGTH(b.`Abbreviation`)" . ($extra === '' ? '' : " AND {$extra}"),
    ];
}

/** Is there anything to tidy? */
function songbookCodeCapitalsPending(\mysqli $db): bool
{
    foreach (songbookCodeCopiesPresent($db) as [$table, $column, $extra]) {
        [$join, $where] = songbookCodeMismatchSql($column, $extra);
        /* @deleted-visible: @disabled-visible: a hidden or deleted song keeps its code too (#1694, #1765). */
        $res = $db->query("SELECT 1 FROM `{$table}` t JOIN {$join} WHERE {$where} LIMIT 1");
        if ($res->num_rows > 0) {
            return true;
        }
    }
    return false;
}

/**
 * Give every stored copy the book's spelling, all or nothing.
 *
 * @return array<string,int> "table.column" => rows changed
 * @throws \mysqli_sql_exception after rolling back.
 */
function songbookCodeCapitalsTidy(\mysqli $db): array
{
    $places = songbookCodeCopiesPresent($db);
    $changed = [];
    $db->begin_transaction();
    try {
        foreach ($places as [$table, $column, $extra]) {
            [$join, $where] = songbookCodeMismatchSql($column, $extra);
            $db->query("UPDATE `{$table}` t JOIN {$join} SET t.`{$column}` = b.`Abbreviation` WHERE {$where}");
            $changed["{$table}.{$column}"] = $db->affected_rows;
        }
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollback();
        throw $e;
    }
    return $changed;
}
