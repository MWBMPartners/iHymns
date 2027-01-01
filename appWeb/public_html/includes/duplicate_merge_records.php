<?php

declare(strict_types=1);

/* @pd-scope-exempt-file: staff duplicate merge; curators see every song (#2280). */

/**
 * iHymns — the records of a song being merged away (#2520)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: merging hides one song. Its licence-usage records, copyright holders,
 * royalty numbers, readers' requests and other records are moved to the kept
 * song. No row is removed (D-238). What stays with the hidden copy, and why, is
 * DUPLICATE_SONG_MERGE_LEFT in duplicate_song_admin.php; links to lines and
 * sections are handled by duplicate_merge_links.php.
 *
 * Where both songs hold the same thing and only one row is allowed (a unique
 * key), the kept song's row stays. Its blank details are filled from the other
 * row, and anything that differs is written to the activity log in full.
 *
 * Call inside the merge's transaction, before the duplicate song is hidden.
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
        WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ?', 'ss', $table, $column) !== [];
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
 * `$moveHolders` is false when the person said no to its copyright: its holders stay on it.
 *
 * @return list<array<string,mixed>> rows of the duplicate that could not be kept as
 *         they were (the kept song already had its own); the caller records them.
 * @throws \mysqli_sql_exception so the whole merge rolls back.
 */
function duplicateMergeRecordsApply(\mysqli $db, string $survivor, string $duplicate, bool $moveHolders = true): array
{
    $notKept = [];

    /* No unique key: every row moves. Plain UPDATE, never "IGNORE then delete",
       so a row that cannot move stops the merge. */
    foreach ([
        'tblSongUsageEvents'    => 'UPDATE `tblSongUsageEvents` SET `SongId` = ? WHERE `SongId` = ?',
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

    /* One royalty number for each authority: where both have one, the kept song's stays and
       the other stays with the hidden copy. */
    if (duplicateMergeTableExists($db, 'tblSongRoyaltyIds')) {
        $both = duplicateMergeRows($db,
            'SELECT d.`Authority`, d.`AuthorityId`, d.`Note`, k.`Id` AS `KeptId`,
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
        }
        duplicateMergeRun($db, 'UPDATE IGNORE `tblSongRoyaltyIds` SET `SongId` = ? WHERE `SongId` = ?', 'ss', $survivor, $duplicate);
    }

    if ($moveHolders && duplicateMergeTableExists($db, 'tblSongCopyrightHolders')) {
        $notKept = array_merge($notKept, duplicateMergeHolders($db, $survivor, $duplicate));
    }

    /* Slide timings: a timeline moves whole, and only where the kept song has none of that name. */
    if (duplicateMergeTableExists($db, 'tblSongPresentationCues')) {
        $stays = duplicateMergeRows($db, 'SELECT d.* FROM `tblSongPresentationCues` d WHERE d.`SongId` = ?
              AND EXISTS (SELECT 1 FROM `tblSongPresentationCues` k WHERE k.`SongId` = ? AND k.`ArrangementName` = d.`ArrangementName`)
            ORDER BY d.`ArrangementName`, d.`SortOrder`', 'ss', $duplicate, $survivor);
        foreach ($stays as $r) {
            $notKept[] = ['table' => 'tblSongPresentationCues', 'ArrangementName' => $r['ArrangementName'],
                'SortOrder' => (int)$r['SortOrder'], 'TriggerSeconds' => $r['TriggerSeconds'], 'CueName' => $r['CueName']];
        }
        duplicateMergeRun($db, 'UPDATE `tblSongPresentationCues` d LEFT JOIN
              (SELECT DISTINCT `ArrangementName` FROM `tblSongPresentationCues` WHERE `SongId` = ?) k
              ON k.`ArrangementName` = d.`ArrangementName`
            SET d.`SongId` = ? WHERE d.`SongId` = ? AND k.`ArrangementName` IS NULL', 'sss', $survivor, $survivor, $duplicate);
    }

    /* Access rules have no database link to the song. Rules that restrict are COPIED to
       the kept song, so merging never opens up what was closed, and the hidden copy keeps
       its own, so restoring it does not open it up either. A rule that only lets people in
       (a "block" rule set to allow) is not copied, so merging never widens access. */
    if (duplicateMergeTableExists($db, 'tblContentRestrictions')) {
        $columns = array_column(duplicateMergeRows($db, 'SELECT `COLUMN_NAME` AS `C` FROM INFORMATION_SCHEMA.COLUMNS
            WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? ORDER BY ORDINAL_POSITION', 's', 'tblContentRestrictions'), 'C');
        $columns = array_values(array_diff($columns, ['Id', 'EntityId']));
        $list = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $columns));
        /* One the kept song already has is not added again: the same in everything but its
           note and its date. */
        $from = implode(', ', array_map(static fn(string $c): string => "d.`{$c}`", $columns));
        $same = implode(' AND ', array_map(static fn(string $c): string => "BINARY k.`{$c}` <=> BINARY d.`{$c}`",
            array_values(array_diff($columns, ['Reason', 'CreatedAt']))));
        duplicateMergeRun($db, "INSERT INTO `tblContentRestrictions` (`EntityId`, {$list})
             SELECT ?, {$from} FROM `tblContentRestrictions` d
              WHERE d.`EntityType` = 'song' AND d.`EntityId` = ?
                AND NOT (BINARY d.`Effect` <> 'deny' AND LEFT(d.`RestrictionType`, 6) = 'block_')
                AND NOT EXISTS (SELECT 1 FROM `tblContentRestrictions` k WHERE k.`EntityId` = ? AND {$same})
              ORDER BY d.`Id`", 'sss', $survivor, $duplicate, $survivor);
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
 * are listed after the kept song's own; one the kept song already has stays with
 * the hidden copy.
 *
 * @return list<array<string,mixed>>
 */
function duplicateMergeHolders(\mysqli $db, string $survivor, string $duplicate): array
{
    $notKept = [];
    $own = duplicateMergeRows($db, 'SELECT COUNT(*) AS `N`, COALESCE(MAX(`SortOrder`) + 1, 0) AS `Next`
        FROM `tblSongCopyrightHolders` WHERE `SongId` = ?', 's', $survivor)[0];

    $both = duplicateMergeRows($db,
        'SELECT d.`PublisherId`, d.`Role`, d.`Note`, d.`ValidFrom`, d.`ValidTo`,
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
    }

    $moved = duplicateMergeRun($db, 'UPDATE IGNORE `tblSongCopyrightHolders` SET `SongId` = ?, `SortOrder` = `SortOrder` + ?
        WHERE `SongId` = ?', 'sis', $survivor, (int)$own['Next'], $duplicate);

    /* tblSongs.CopyrightHolder mirrors the first holder. A kept song that had no
       holders and no name of its own takes the first one that arrived. */
    if ($moved > 0 && (int)$own['N'] === 0) {
        $first = duplicateMergeRows($db, 'SELECT p.`Id`, p.`Name` FROM `tblSongCopyrightHolders` h
              JOIN `tblPublishers` p ON p.`Id` = h.`PublisherId`
             WHERE h.`SongId` = ? ORDER BY h.`SortOrder`, h.`Id` LIMIT 1', 's', $survivor)[0] ?? null;
        $columns = array_column(duplicateMergeRows($db, "SELECT `COLUMN_NAME` AS `C` FROM INFORMATION_SCHEMA.COLUMNS
             WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` IN ('CopyrightHolder', 'CopyrightHolderId')",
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
