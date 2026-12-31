<?php

declare(strict_types=1);

/* @pd-scope-exempt-file: staff duplicate merge; curators see every song (#2280). */

/**
 * iHymns — the records of a song being merged away (#2520)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: merging deletes one song. Its licence-usage records, copyright
 * holders, royalty numbers and readers' requests are moved to the kept song
 * first, so they are not deleted or blanked with it.
 *
 * Where both songs hold the same thing and only one row is allowed (a unique
 * key), the kept song's row stays. Its blank details are filled from the other
 * row, and anything that differs is written to the activity log in full.
 *
 * Call inside the merge's transaction, before the duplicate song is deleted.
 * A table that is not there yet (its database card not run) is skipped.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'duplicate_merge_words.php';   /* duplicateMergeTableExists() */

/** Run one prepared statement and give back the number of rows it changed. */
function duplicateMergeRun(\mysqli $db, string $sql, string $types, mixed ...$values): int
{
    $st = $db->prepare($sql);
    $st->bind_param($types, ...$values);
    $st->execute();
    $changed = (int)$st->affected_rows;
    $st->close();
    return $changed;
}

/** @return list<array<string,mixed>> */
function duplicateMergeRows(\mysqli $db, string $sql, string $types, mixed ...$values): array
{
    $st = $db->prepare($sql);
    $st->bind_param($types, ...$values);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $rows;
}

/** A column a database card adds may not be there yet, though its table is. */
function duplicateMergeColumnExists(\mysqli $db, string $table, string $column): bool
{
    return duplicateMergeRows($db, 'SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', 'ss', $table, $column) !== [];
}

/**
 * The CCLI report lists only songs that have a CCLI number, so a kept song with
 * none takes the removed song's, or its moved usage records would not show. The
 * change is written to the activity log, inside the merge's transaction.
 *
 * @return list<array<string,mixed>> the removed song's number, when the kept song has another
 */
function duplicateMergeCcli(\mysqli $db, string $survivor, string $duplicate): array
{
    /* @deleted-visible: the two songs of a merge, by id; the merge has already checked both are visible. */
    /* @disabled-visible: admin surface; curators merge inside disabled songbooks too (#1765). */
    $numbers = array_column(duplicateMergeRows($db,
        'SELECT `SongId`, `Ccli` FROM `tblSongs` WHERE `SongId` IN (?, ?)', 'ss', $survivor, $duplicate), 'Ccli', 'SongId');
    $mine = trim((string)($numbers[$survivor] ?? ''));
    $theirs = trim((string)($numbers[$duplicate] ?? ''));
    if ($theirs === '' || $theirs === $mine) { return []; }
    if ($mine !== '') { return [['table' => 'tblSongs', 'Ccli' => $theirs]]; }
    duplicateMergeRun($db, 'UPDATE `tblSongs` SET `Ccli` = ? WHERE `SongId` = ?', 'ss', $theirs, $survivor);
    if (function_exists('logActivity')) {
        logActivity('song.merge_ccli_carried', 'song', $survivor,
            ['merged_from' => $duplicate, 'ccli' => $theirs, 'ccli_before' => (string)($numbers[$survivor] ?? '')]);
    }
    return [];
}

/**
 * Move the duplicate's records to the survivor.
 *
 * @return list<array<string,mixed>> rows of the duplicate that could not be kept as
 *         they were (the kept song already had its own); the caller records them.
 * @throws \mysqli_sql_exception so the whole merge rolls back.
 */
function duplicateMergeRecordsApply(\mysqli $db, string $survivor, string $duplicate): array
{
    $notKept = duplicateMergeCcli($db, $survivor, $duplicate);

    /* No unique key: every row moves. Plain UPDATE, never "IGNORE then delete",
       so a row that cannot move stops the merge instead of being lost. */
    foreach ([
        'tblSongUsageEvents' => 'UPDATE `tblSongUsageEvents` SET `SongId` = ? WHERE `SongId` = ?',
    ] as $table => $sql) {
        if (duplicateMergeTableExists($db, $table)) {
            duplicateMergeRun($db, $sql, 'ss', $survivor, $duplicate);
        }
    }

    if (duplicateMergeColumnExists($db, 'tblSongRequests', 'SongId')) {
        duplicateMergeRun($db, 'UPDATE `tblSongRequests` SET `SongId` = ? WHERE `SongId` = ?', 'ss', $survivor, $duplicate);
    }

    /* One royalty number for each authority. */
    if (duplicateMergeTableExists($db, 'tblSongRoyaltyIds')) {
        $both = duplicateMergeRows($db,
            'SELECT d.`Id`, d.`Authority`, d.`AuthorityId`, d.`Note`, k.`Id` AS `KeptId`,
                    k.`AuthorityId` AS `KeptAuthorityId`, k.`Note` AS `KeptNote`
               FROM `tblSongRoyaltyIds` d
               JOIN `tblSongRoyaltyIds` k ON k.`SongId` = ? AND k.`Authority` = d.`Authority`
              WHERE d.`SongId` = ?', 'ss', $survivor, $duplicate);
        foreach ($both as $r) {
            $note = (string)($r['Note'] ?? '');
            $keptNote = (string)($r['KeptNote'] ?? '');
            if ($r['AuthorityId'] !== $r['KeptAuthorityId'] || ($note !== '' && $keptNote !== '' && $note !== $keptNote)) {
                $notKept[] = ['table' => 'tblSongRoyaltyIds', 'Authority' => $r['Authority'],
                    'AuthorityId' => $r['AuthorityId'], 'Note' => $r['Note']];
            } elseif ($keptNote === '' && $note !== '') {
                duplicateMergeRun($db, 'UPDATE `tblSongRoyaltyIds` SET `Note` = ? WHERE `Id` = ?', 'si', $note, (int)$r['KeptId']);
            }
            duplicateMergeRun($db, 'DELETE FROM `tblSongRoyaltyIds` WHERE `Id` = ?', 'i', (int)$r['Id']);
        }
        duplicateMergeRun($db, 'UPDATE `tblSongRoyaltyIds` SET `SongId` = ? WHERE `SongId` = ?', 'ss', $survivor, $duplicate);
    }

    if (duplicateMergeTableExists($db, 'tblSongCopyrightHolders')) {
        $notKept = array_merge($notKept, duplicateMergeHolders($db, $survivor, $duplicate));
    }
    return $notKept;
}

/**
 * Copyright holders: one row for each publisher and role. The duplicate's others
 * are listed after the kept song's own.
 *
 * @return list<array<string,mixed>>
 */
function duplicateMergeHolders(\mysqli $db, string $survivor, string $duplicate): array
{
    $notKept = [];
    $own = duplicateMergeRows($db, 'SELECT COUNT(*) AS `N`, COALESCE(MAX(`SortOrder`) + 1, 0) AS `Next`
        FROM `tblSongCopyrightHolders` WHERE `SongId` = ?', 's', $survivor)[0];

    $both = duplicateMergeRows($db,
        'SELECT d.`Id`, d.`PublisherId`, d.`Role`, d.`Note`, d.`ValidFrom`, d.`ValidTo`,
                k.`Id` AS `KeptId`, k.`Note` AS `KeptNote`, k.`ValidFrom` AS `KeptValidFrom`, k.`ValidTo` AS `KeptValidTo`
           FROM `tblSongCopyrightHolders` d
           JOIN `tblSongCopyrightHolders` k ON k.`SongId` = ? AND k.`PublisherId` = d.`PublisherId` AND k.`Role` = d.`Role`
          WHERE d.`SongId` = ?', 'ss', $survivor, $duplicate);
    foreach ($both as $r) {
        $differs = false;
        foreach (['Note', 'ValidFrom', 'ValidTo'] as $column) {
            $mine = (string)($r['Kept' . $column] ?? '');
            $theirs = (string)($r[$column] ?? '');
            if ($theirs === '' || $theirs === $mine) { continue; }
            if ($mine !== '') { $differs = true; continue; }
            /* $column is one of the three fixed names above. */
            duplicateMergeRun($db, "UPDATE `tblSongCopyrightHolders` SET `{$column}` = ? WHERE `Id` = ?",
                'si', $theirs, (int)$r['KeptId']);
        }
        if ($differs) {
            $notKept[] = ['table' => 'tblSongCopyrightHolders', 'PublisherId' => (int)$r['PublisherId'],
                'Role' => $r['Role'], 'Note' => $r['Note'], 'ValidFrom' => $r['ValidFrom'], 'ValidTo' => $r['ValidTo']];
        }
        duplicateMergeRun($db, 'DELETE FROM `tblSongCopyrightHolders` WHERE `Id` = ?', 'i', (int)$r['Id']);
    }

    $moved = duplicateMergeRun($db, 'UPDATE `tblSongCopyrightHolders` SET `SongId` = ?, `SortOrder` = `SortOrder` + ?
        WHERE `SongId` = ?', 'sis', $survivor, (int)$own['Next'], $duplicate);

    /* tblSongs.CopyrightHolder mirrors the first holder. A kept song that had no
       holders and no name of its own takes the first one that arrived. */
    if ($moved > 0 && (int)$own['N'] === 0) {
        $first = duplicateMergeRows($db, 'SELECT p.`Id`, p.`Name` FROM `tblSongCopyrightHolders` h
              JOIN `tblPublishers` p ON p.`Id` = h.`PublisherId`
             WHERE h.`SongId` = ? ORDER BY h.`SortOrder`, h.`Id` LIMIT 1', 's', $survivor)[0] ?? null;
        $columns = array_column(duplicateMergeRows($db, "SELECT COLUMN_NAME AS `C` FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME IN ('CopyrightHolder', 'CopyrightHolderId')",
            's', 'tblSongs'), 'C');
        if ($first !== null && in_array('CopyrightHolder', $columns, true)) {
            $name = (string)$first['Name'];
            $set = in_array('CopyrightHolderId', $columns, true)
                ? ', `CopyrightHolderId` = ' . (int)$first['Id'] : '';
            duplicateMergeRun($db, "UPDATE `tblSongs` SET `CopyrightHolder` = ?{$set}
                 WHERE `SongId` = ? AND `CopyrightHolder` = ''", 'ss', $name, $survivor);
        }
    }
    return $notKept;
}

/** Write what could not be kept to the activity log. Call after the merge commits. */
function duplicateMergeRecordsLog(string $survivor, string $duplicate, array $notKept, ?int $userId): void
{
    if ($notKept === [] || !function_exists('logActivity')) { return; }
    try {
        logActivity('song.merge_not_kept', 'song', $survivor,
            ['merged_from' => $duplicate, 'rows' => $notKept], 'success', $userId);
    } catch (\Throwable $_) { /* the log is best effort */ }
}
