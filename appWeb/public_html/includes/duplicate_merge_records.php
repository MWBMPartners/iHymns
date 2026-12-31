<?php

declare(strict_types=1);

/* @pd-scope-exempt-file: staff duplicate merge; curators see every song (#2280). */

/**
 * iHymns — the records of a song being merged away (#2520)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: merging deletes one song. Its licence-usage records, copyright
 * holders, royalty numbers, readers' requests and other records are moved to
 * the kept song first, so they are not deleted or blanked with it. What is
 * left behind, and why, is DUPLICATE_SONG_MERGE_LEFT in duplicate_song_admin.php.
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
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_editor_core.php';        /* the song writer and its history */

/** A column a database card adds may not be there yet, though its table is. */
function duplicateMergeColumnExists(\mysqli $db, string $table, string $column): bool
{
    return duplicateMergeRows($db, 'SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', 'ss', $table, $column) !== [];
}

/**
 * The CCLI report lists only songs that have a CCLI number, so a kept song with
 * none takes the removed song's, or its moved usage records would not show.
 * Call before anything else moves, so the history copy is of the song as it was.
 *
 * @return array{carried:bool, notKept:list<array<string,mixed>>}
 */
function duplicateMergeCcli(\mysqli $db, string $survivor, string $duplicate, ?int $userId): array
{
    /* @deleted-visible: the two songs of a merge, by id; the merge has already checked both are visible. */
    /* @disabled-visible: admin surface; curators merge inside disabled songbooks too (#1765). */
    $numbers = array_column(duplicateMergeRows($db,
        'SELECT `SongId`, `Ccli` FROM `tblSongs` WHERE `SongId` IN (?, ?)', 'ss', $survivor, $duplicate), 'Ccli', 'SongId');
    $mine = trim((string)($numbers[$survivor] ?? ''));
    $theirs = trim((string)($numbers[$duplicate] ?? ''));
    if ($theirs === '' || $theirs === $mine) { return ['carried' => false, 'notKept' => []]; }
    if ($mine !== '') { return ['carried' => false, 'notKept' => [['table' => 'tblSongs', 'Ccli' => $theirs]]]; }

    /* A song with no history yet gets a copy of how it was. Not
       ed2_ensureBaselineRevision(): that opens its own transaction. */
    if (duplicateMergeRows($db, 'SELECT 1 FROM `tblSongRevisions` WHERE `SongId` = ? LIMIT 1', 's', $survivor) === []) {
        ed2_touchRevision($db, $survivor, null, 'baseline', true, true);
    }
    ed2_songSharedFieldApply($db, $survivor, 'ccli', $theirs);
    return ['carried' => true, 'notKept' => []];
}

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

/**
 * Move the duplicate's records to the survivor.
 *
 * @return list<array<string,mixed>> rows of the duplicate that could not be kept as
 *         they were (the kept song already had its own); the caller records them.
 * @throws \mysqli_sql_exception so the whole merge rolls back.
 */
function duplicateMergeRecordsApply(\mysqli $db, string $survivor, string $duplicate): array
{
    $notKept = [];

    /* No unique key: every row moves. Plain UPDATE, never "IGNORE then delete",
       so a row that cannot move stops the merge instead of being lost. */
    foreach ([
        'tblSongUsageEvents'    => 'UPDATE `tblSongUsageEvents` SET `SongId` = ? WHERE `SongId` = ?',
        'tblLyricsConflicts'    => 'UPDATE `tblLyricsConflicts` SET `SongId` = ? WHERE `SongId` = ?',
        'tblSongIdentityMap'    => 'UPDATE `tblSongIdentityMap` SET `SongId` = ? WHERE `SongId` = ?',
        'tblIaImportCandidates' => 'UPDATE `tblIaImportCandidates` SET `BestSongId` = ? WHERE `BestSongId` = ?',
    ] as $table => $sql) {
        if (duplicateMergeTableExists($db, $table)) {
            duplicateMergeRun($db, $sql, 'ss', $survivor, $duplicate);
        }
    }
    /* #2523: a moved usage record's kept copy must not still describe the removed song. */
    if (duplicateMergeTableExists($db, 'tblSongUsageEvents')) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'usage_records.php';
        usageRecordsRefreshCopy($db, $survivor);
    }

    if (duplicateMergeColumnExists($db, 'tblSongRequests', 'SongId')) {
        duplicateMergeRun($db, 'UPDATE `tblSongRequests` SET `SongId` = ? WHERE `SongId` = ?', 'ss', $survivor, $duplicate);
    }

    /* A service showing the removed song shows the kept one; the new revision
       number, where there is one, makes followers fetch it. */
    if (duplicateMergeColumnExists($db, 'tblLiveFollowSessions', 'CurrentSongId')) {
        $bump = duplicateMergeColumnExists($db, 'tblLiveFollowSessions', 'StateRevision')
            ? ', `StateRevision` = `StateRevision` + 1' : '';
        duplicateMergeRun($db, "UPDATE `tblLiveFollowSessions` SET `CurrentSongId` = ?{$bump} WHERE `CurrentSongId` = ?",
            'ss', $survivor, $duplicate);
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

    /* Bible references: one the kept song already has, for the whole song, is not repeated. */
    if (duplicateMergeTableExists($db, 'tblSongScriptureRefs')) {
        $repeats = duplicateMergeRows($db, 'SELECT DISTINCT d.* FROM `tblSongScriptureRefs` d
              JOIN `tblSongScriptureRefs` k ON k.`SongId` = ? AND k.`Book` = d.`Book` AND k.`Chapter` <=> d.`Chapter`
               AND k.`VerseStart` <=> d.`VerseStart` AND k.`VerseEnd` <=> d.`VerseEnd` AND k.`StartLineId` IS NULL
             WHERE d.`SongId` = ? AND d.`StartLineId` IS NULL', 'ss', $survivor, $duplicate);
        foreach ($repeats as $r) {
            $notKept[] = ['table' => 'tblSongScriptureRefs'] + $r;
            duplicateMergeRun($db, 'DELETE FROM `tblSongScriptureRefs` WHERE `Id` = ?', 'i', (int)$r['Id']);
        }
        duplicateMergeRun($db, 'UPDATE `tblSongScriptureRefs` SET `SongId` = ? WHERE `SongId` = ?', 'ss', $survivor, $duplicate);
    }

    /* Theme choices: where the kept song has its own for the same audience and place, it stays. */
    if (duplicateMergeTableExists($db, 'tblPresentationThemeAssignments')) {
        $both = duplicateMergeRows($db, 'SELECT DISTINCT d.*
               FROM `tblPresentationThemeAssignments` d
               JOIN `tblPresentationThemeAssignments` k ON k.`SongId` = ? AND k.`AssignmentScope` = d.`AssignmentScope`
                AND k.`OrgId` <=> d.`OrgId` AND k.`UserId` <=> d.`UserId` AND k.`DisplayRole` <=> d.`DisplayRole`
                AND k.`ArrangementId` <=> d.`ArrangementId` AND k.`ComponentId` <=> d.`ComponentId`
              WHERE d.`SongId` = ?', 'ss', $survivor, $duplicate);
        foreach ($both as $r) {
            $notKept[] = ['table' => 'tblPresentationThemeAssignments'] + $r;
            duplicateMergeRun($db, 'DELETE FROM `tblPresentationThemeAssignments` WHERE `Id` = ?', 'i', (int)$r['Id']);
        }
        duplicateMergeRun($db, 'UPDATE `tblPresentationThemeAssignments` SET `SongId` = ? WHERE `SongId` = ?', 'ss', $survivor, $duplicate);
    }

    /* Slide timings: a timeline moves whole, and only where the kept song has none of that name. */
    if (duplicateMergeTableExists($db, 'tblSongPresentationCues')) {
        $lost = duplicateMergeRows($db, 'SELECT d.* FROM `tblSongPresentationCues` d WHERE d.`SongId` = ?
              AND EXISTS (SELECT 1 FROM `tblSongPresentationCues` k WHERE k.`SongId` = ? AND k.`ArrangementName` = d.`ArrangementName`)
            ORDER BY d.`ArrangementName`, d.`SortOrder`', 'ss', $duplicate, $survivor);
        foreach ($lost as $r) {
            $notKept[] = ['table' => 'tblSongPresentationCues', 'ArrangementName' => $r['ArrangementName'],
                'SortOrder' => (int)$r['SortOrder'], 'TriggerSeconds' => $r['TriggerSeconds'], 'CueName' => $r['CueName']];
            duplicateMergeRun($db, 'DELETE FROM `tblSongPresentationCues` WHERE `Id` = ?', 'i', (int)$r['Id']);
        }
        /* A link to a section that goes with the removed song is emptied; the time stays. */
        duplicateMergeRun($db, 'UPDATE `tblSongPresentationCues` c SET c.`ComponentId` = NULL
             WHERE c.`SongId` = ? AND c.`ComponentId` IS NOT NULL
               AND NOT EXISTS (SELECT 1 FROM `tblSongComponents` s WHERE s.`Id` = c.`ComponentId` AND s.`SongId` = ?)',
            'ss', $duplicate, $survivor);
        duplicateMergeRun($db, 'UPDATE `tblSongPresentationCues` SET `SongId` = ? WHERE `SongId` = ?', 'ss', $survivor, $duplicate);
    }

    /* Access rules have no database link to the song. Rules that restrict follow
       it, so merging never opens up what was closed. A rule that only lets
       people in (a "block" rule set to allow) stays behind, so merging never
       widens access either. */
    if (duplicateMergeTableExists($db, 'tblContentRestrictions')) {
        duplicateMergeRun($db, "UPDATE `tblContentRestrictions` SET `EntityId` = ?
             WHERE `EntityType` = 'song' AND `EntityId` = ?
               AND NOT (BINARY `Effect` <> 'deny' AND LEFT(`RestrictionType`, 6) = 'block_')", 'ss', $survivor, $duplicate);
    }
    return $notKept;
}

/**
 * Why the removed song's access rules cannot be moved safely, or null.
 *
 * A "block" rule that does not say deny lets people back in. Moving the other
 * rules without it would shut those people out; moving it too could let people
 * past the kept song's own rules. So nothing is merged until a person has sorted
 * the rules out.
 */
function duplicateMergeRulesClash(\mysqli $db, string $survivor, string $duplicate): ?string
{
    if (!duplicateMergeTableExists($db, 'tblContentRestrictions')) { return null; }
    $rules = duplicateMergeRows($db, "SELECT `Id`, `RestrictionType`, `TargetId`, `Effect` FROM `tblContentRestrictions`
         WHERE `EntityType` = 'song' AND `EntityId` = ? ORDER BY `Id`", 's', $duplicate);
    $names = [];
    $kinds = [];
    foreach ($rules as $r) {
        /* The same reading as checkContentAccess(): only exactly 'deny' blocks. */
        $exception = str_starts_with((string)$r['RestrictionType'], 'block_') && $r['Effect'] !== 'deny';
        $kinds[$exception ? 'lets in' : 'restricts'] = true;
        $names[] = 'rule ' . (int)$r['Id'] . ' (' . trim($r['RestrictionType'] . ' ' . $r['TargetId']) . ', '
            . ($exception ? 'lets people in' : 'restricts') . ')';
    }
    if (count($kinds) < 2) { return null; }
    return "Not merged: {$duplicate} has access rules that restrict it and exceptions that let some people back in. "
        . "Moving only some of them would change who can see {$survivor}. Sort out these rules on {$duplicate} first, "
        . 'on the Content Restrictions page: ' . implode(', ', $names) . '. Nothing was changed.';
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
