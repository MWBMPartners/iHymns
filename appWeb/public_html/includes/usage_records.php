<?php

declare(strict_types=1);

/**
 * iHymns - licence-usage records outlive a deleted song (#2523, decision D-216)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: before a song is destroyed for good, its usage records take a copy of
 * its title and CCLI number, so last year's report still adds up.
 *
 * DETAILED: the "Usage records kept" database card makes tblSongUsageEvents.SongId
 * optional, changes its link to ON DELETE SET NULL, and adds the Kept* columns.
 * KeptSongId is a plain copy, never a link: a deleted id can be given to a new
 * song, and the old records must not attach to it. Every place that deletes
 * tblSongs rows for good calls usageRecordsKeepDetails() first, inside its own
 * transaction. Until the card has run, deleting a song that has usage records is
 * refused (never lose the only copy).
 *
 * @see docs/plans/usage-records-survive-2523.md
 * @link https://dev.mysql.com/doc/refman/8.0/en/create-table-foreign-keys.html
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/** What a person is told when a delete is refused. */
const USAGE_RECORDS_NOT_READY_MESSAGE = 'This has licence-usage records that would be lost. Run the usage-records update on Set-up first.';

/** A delete refused because the database cannot keep the usage records yet (HTTP 409). */
final class UsageRecordsNotReady extends \RuntimeException
{
}

/** Does the live database have every Kept* column? */
function usageRecordsColumnsExist(\mysqli $db): bool
{
    $res = $db->query(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongUsageEvents'
            AND COLUMN_NAME IN ('KeptSongId','KeptTitle','KeptCcli','KeptSongbookAbbr','KeptNumber','KeptCopyright')"
    );
    return (int)($res->fetch_row()[0] ?? 0) === 6;
}

/** Columns present, SongId may be empty, and the link empties it instead of deleting the record. */
function usageRecordsShapeReady(\mysqli $db): bool
{
    if (!usageRecordsColumnsExist($db)) {
        return false;
    }
    $res = $db->query(
        "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongUsageEvents'
            AND COLUMN_NAME = 'SongId' AND IS_NULLABLE = 'YES'"
    );
    if ($res->fetch_row() === null) {
        return false;
    }
    $res = $db->query(
        "SELECT 1 FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS
          WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongUsageEvents'
            AND CONSTRAINT_NAME = 'fk_Usage_Song' AND DELETE_RULE = 'SET NULL'"
    );
    return $res->fetch_row() !== null;
}

/** The UPDATE that copies a live song's details onto its usage records. */
function _usageRecordsFillSql(string $where): string
{
    return "UPDATE `tblSongUsageEvents` u JOIN `tblSongs` s ON s.`SongId` = u.`SongId`
               SET u.`KeptSongId` = s.`SongId`, u.`KeptTitle` = s.`Title`, u.`KeptCcli` = s.`Ccli`,
                   u.`KeptSongbookAbbr` = s.`SongbookAbbr`, u.`KeptNumber` = s.`Number`,
                   u.`KeptCopyright` = s.`Copyright`
             WHERE {$where}";
}

/**
 * Copy the details of up to 200 songs that have records but no copy yet. For the database card,
 * which fills the rows before the link is changed (so usageRecordsKeepDetails() would refuse).
 *
 * @return int how many songs were filled; 200 means there may be more
 */
function usageRecordsFillUnfilled(\mysqli $db): int
{
    /* The join leaves out ids that name no song, which could never be filled. */
    /* @deleted-visible: a hidden song's usage records need its details too, so it is included (#2523). */
    /* @disabled-visible: the same for a song in a switched-off songbook (#1765). */
    $ids = array_column($db->query(
        'SELECT DISTINCT u.`SongId` FROM `tblSongUsageEvents` u JOIN `tblSongs` s ON s.`SongId` = u.`SongId`
          WHERE u.`KeptSongId` IS NULL LIMIT 200'
    )->fetch_all(MYSQLI_NUM), 0);
    if ($ids !== []) {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt  = $db->prepare(_usageRecordsFillSql("u.`SongId` IN ({$marks})"));
        $stmt->bind_param(str_repeat('s', count($ids)), ...$ids);
        $stmt->execute();
        $stmt->close();
    }
    return count($ids);
}

/** After records move to another song (a merge), make their copy describe that song. */
function usageRecordsRefreshCopy(\mysqli $db, string $songId): void
{
    if (!usageRecordsColumnsExist($db)) {
        return;
    }
    $stmt = $db->prepare(_usageRecordsFillSql('u.`SongId` = ?'));
    $stmt->bind_param('s', $songId);
    $stmt->execute();
    $stmt->close();
}

/**
 * Call just before deleting these songs for good, inside the same transaction,
 * with the song rows already locked. A failure must stop the delete.
 *
 * @param string[] $songIds
 * @throws UsageRecordsNotReady  the database card has not been run and there are records to lose
 * @throws \mysqli_sql_exception
 */
function usageRecordsKeepDetails(\mysqli $db, array $songIds): void
{
    $songIds = array_values(array_map('strval', $songIds));
    if ($songIds === []) {
        return;
    }
    /* prepare(), like songPurge()'s other statements, so its recording test double can answer it. */
    $stmt = $db->prepare(
        "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongUsageEvents'"
    );
    $stmt->execute();
    $hasTable = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    if (!$hasTable) {
        return; /* no usage table: nothing to lose */
    }
    $ready = usageRecordsShapeReady($db);
    foreach (array_chunk($songIds, 500) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        $types = str_repeat('s', count($chunk));
        $stmt  = $db->prepare($ready
            ? _usageRecordsFillSql("u.`SongId` IN ({$marks})")
            : "SELECT 1 FROM `tblSongUsageEvents` WHERE `SongId` IN ({$marks}) LIMIT 1");
        $stmt->bind_param($types, ...$chunk);
        $stmt->execute();
        $has = !$ready && $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        if ($has) {
            throw new UsageRecordsNotReady(USAGE_RECORDS_NOT_READY_MESSAGE);
        }
    }
}

/**
 * Every song of one songbook, locked, for a whole-book delete.
 *
 * @return string[]
 */
function usageRecordsSongIdsInBook(\mysqli $db, string $abbr): array
{
    /* @deleted-visible: PHYSICAL delete (#2523) - hidden songs are destroyed too, so their records need the copy.
       @disabled-visible: same reason - a disabled book can be deleted. */
    $stmt = $db->prepare('SELECT SongId FROM tblSongs WHERE SongbookAbbr = ? FOR UPDATE');
    $stmt->bind_param('s', $abbr);
    $stmt->execute();
    $ids = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'SongId');
    $stmt->close();
    return $ids;
}

/**
 * Safety net for a record just written: copy the details now, so it has them
 * even if the song is later deleted by older code. Never loses the record.
 */
function usageRecordsKeepForRecord(\mysqli $db, int $recordId): void
{
    try {
        if ($recordId <= 0 || !usageRecordsColumnsExist($db)) {
            return;
        }
        $stmt = $db->prepare(_usageRecordsFillSql('u.`Id` = ?'));
        $stmt->bind_param('i', $recordId);
        $stmt->execute();
        $stmt->close();
    } catch (\Throwable $e) {
        error_log('[usage_records] details not copied: ' . $e->getMessage());
    }
}

/** True while some record of a song that still exists has no copy of its details. */
function usageRecordsHasUnfilled(\mysqli $db): bool
{
    $res = $db->query('SELECT 1 FROM `tblSongUsageEvents` WHERE `SongId` IS NOT NULL AND `KeptSongId` IS NULL LIMIT 1');
    return $res->fetch_row() !== null;
}
