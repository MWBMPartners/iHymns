<?php

declare(strict_types=1);

/* @pd-scope-exempt-file: staff duplicate merge; curators see every song (#2280). */

/**
 * iHymns — links to lines and sections after a merge has moved words (#2508, D-238)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a merge moves words from one copy of a song to the other. Notes, Bible
 * references, theme choices and the like point at particular lines or sections, so
 * afterwards each must point at something in its own song. Where we know which line
 * is the same one, the link moves onto it; where we do not, the link is emptied or the
 * row stays with the hidden copy, and the old value is written down. No row is removed.
 *
 * Call inside the merge's transaction, after the words and sections have moved. The
 * pairs must be worked out BEFORE anything moves (duplicateMergeCounterparts()).
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'duplicate_merge_pairs.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'duplicate_merge_records.php';   /* duplicateMergeRows() / Run() */

/**
 * For each line and section of either song, the one in the other song that is certainly
 * the same, if any. Both directions.
 *
 * @return array{line:array<int,int>, section:array<int,int>}
 */
function duplicateMergeCounterparts(\mysqli $db, string $survivor, string $duplicate): array
{
    $kept = duplicateMergeVersions($db, $survivor);
    $gone = duplicateMergeVersions($db, $duplicate);
    $sections = array_map('intval', array_column(
        duplicateMergeRows($db, 'SELECT `Id` FROM `tblSongComponents` WHERE `SongId` = ?', 's', $survivor), 'Id'));

    $out = ['line' => [], 'section' => []];
    $unsure = ['line' => [], 'section' => []];
    foreach ($gone as $source => $version) {
        if (!isset($kept[$source])) { continue; }
        $pairs = duplicateMergePairs($kept[$source], $version, $sections);
        foreach (['line' => $pairs['lines'], 'section' => $pairs['sections']] as $kind => $map) {
            foreach ($map as $from => $to) {
                foreach ([[$from, $to], [$to, $from]] as [$a, $b]) {
                    /* Two versions that disagree about a section leave it unpaired. */
                    if (isset($out[$kind][$a]) && $out[$kind][$a] !== $b) { $unsure[$kind][$a] = true; }
                    $out[$kind][$a] = $b;
                }
            }
        }
    }
    foreach ($unsure as $kind => $ids) { $out[$kind] = array_diff_key($out[$kind], $ids); }
    return $out;
}

/** The song that holds this line, section, words version or running order now; '' when gone. */
function duplicateMergeOwner(\mysqli $db, string $kind, int $id): string
{
    $sql = [
        'line' => 'SELECT y.`SongId` FROM `tblLyricLines` l JOIN `tblLyrics` y ON y.`Id` = l.`LyricsId` WHERE l.`Id` = ?',
        'lyrics' => 'SELECT `SongId` FROM `tblLyrics` WHERE `Id` = ?',
        'section' => 'SELECT `SongId` FROM `tblSongComponents` WHERE `Id` = ?',
        'arrangement' => 'SELECT `SongId` FROM `tblSongArrangements` WHERE `Id` = ?',
    ][$kind];
    return (string)(duplicateMergeRows($db, $sql, 'i', $id)[0]['SongId'] ?? '');
}

/**
 * Put every link to a line or section right.
 *
 * @param array{line:array<int,int>, section:array<int,int>} $pairs from duplicateMergeCounterparts()
 * @return list<array<string,mixed>> what stayed with the hidden copy or was emptied, for the log.
 *         Never the text of anybody's private note.
 */
function duplicateMergeLinksApply(\mysqli $db, string $survivor, string $duplicate, array $pairs): array
{
    /* @lyrics-version-exempt: links on every version of the words are put right. */
    $notes = [];
    $owner = static fn(string $kind, int $id): string => duplicateMergeOwner($db, $kind, $id);
    /* The line or section of $song that is the same as $id, or 0. */
    $twin = static function (string $kind, int $id, string $song) use ($pairs, $owner): int {
        $other = $pairs[$kind][$id] ?? 0;
        return $other > 0 && $owner($kind, $other) === $song ? $other : 0;
    };
    $songs = [$survivor, $duplicate];

    /* A line's section must be in the line's own song. */
    $crossed = duplicateMergeRows($db, 'SELECT l.`Id`, l.`ComponentId`, y.`SongId` FROM `tblLyricLines` l
        JOIN `tblLyrics` y ON y.`Id` = l.`LyricsId` JOIN `tblSongComponents` c ON c.`Id` = l.`ComponentId`
        WHERE y.`SongId` IN (?, ?) AND c.`SongId` <> y.`SongId`', 'ss', ...$songs);
    foreach ($crossed as $r) {
        duplicateMergeRun($db, 'UPDATE `tblLyricLines` SET `ComponentId` = NULL WHERE `Id` = ?', 'i', (int)$r['Id']);
        $notes[] = ['table' => 'tblLyricLines', 'Id' => (int)$r['Id'], 'oldComponentId' => (int)$r['ComponentId']];
    }

    /* Private notes and highlights all follow the kept song (#2507). */
    if (duplicateMergeTableExists($db, 'tblUserSongMarkup')) {
        $marks = duplicateMergeRows($db, 'SELECT `Id`, `SongId`, `StartLineId`, `EndLineId`, `MetaJson` FROM `tblUserSongMarkup`
            WHERE `SongId` IN (?, ?)', 'ss', ...$songs);
        foreach ($marks as $m) {
            $lines = [];
            $certain = true;
            foreach (['StartLineId', 'EndLineId'] as $c) {
                $lines[$c] = $m[$c] === null ? null : (int)$m[$c];
                if ($lines[$c] === null || $owner('line', $lines[$c]) === $survivor) { continue; }
                $other = $twin('line', $lines[$c], $survivor);
                if ($other === 0) { $certain = false; break; }
                $lines[$c] = $other;
            }
            $meta = $m['MetaJson'] === null ? null : json_decode((string)$m['MetaJson'], true);
            if (!$certain) {
                $meta = is_array($meta) ? $meta : [];
                $meta['mergedFrom'] = ['song' => (string)$m['SongId'] === $survivor ? $duplicate : (string)$m['SongId'],
                    'startLineId' => $m['StartLineId'] === null ? null : (int)$m['StartLineId'],
                    'endLineId' => $m['EndLineId'] === null ? null : (int)$m['EndLineId']];
                $lines = ['StartLineId' => null, 'EndLineId' => null];
            }
            $metaJson = $meta === null ? null : (string)json_encode($meta, JSON_UNESCAPED_UNICODE);
            duplicateMergeRun($db, 'UPDATE `tblUserSongMarkup` SET `SongId` = ?, `StartLineId` = ?, `EndLineId` = ?, `MetaJson` = ?
                WHERE `Id` = ?', 'siisi', $survivor, $lines['StartLineId'], $lines['EndLineId'], $metaJson, (int)$m['Id']);
        }
    }

    /* Bible references. */
    if (duplicateMergeTableExists($db, 'tblSongScriptureRefs')) {
        $refs = duplicateMergeRows($db, 'SELECT * FROM `tblSongScriptureRefs` WHERE `SongId` IN (?, ?) ORDER BY (`SongId` = ?) DESC, `Id`',
            'sss', $survivor, $duplicate, $survivor);
        foreach ($refs as $r) {
            $id = (int)$r['Id'];
            $line = $r['StartLineId'] === null ? null : (int)$r['StartLineId'];
            if ($r['SongId'] === $survivor) {
                if ($line === null || $owner('line', $line) === $survivor) { continue; }
                $other = $twin('line', $line, $survivor);
                duplicateMergeRun($db, 'UPDATE `tblSongScriptureRefs` SET `StartLineId` = ? WHERE `Id` = ?', 'ii', $other ?: null, $id);
                if ($other === 0) { $notes[] = ['table' => 'tblSongScriptureRefs', 'Id' => $id, 'oldStartLineId' => $line]; }
                continue;
            }
            if ($line === null) {
                /* One the kept song already has, for the whole song, is not repeated. */
                $stays = duplicateMergeRows($db, 'SELECT 1 FROM `tblSongScriptureRefs` WHERE `SongId` = ? AND `Book` = ?
                    AND `Chapter` <=> ? AND `VerseStart` <=> ? AND `VerseEnd` <=> ? AND `StartLineId` IS NULL LIMIT 1',
                    'sssss', $survivor, $r['Book'], $r['Chapter'], $r['VerseStart'], $r['VerseEnd']) !== [];
            } elseif ($owner('line', $line) !== $survivor) {
                $line = $twin('line', $line, $survivor) ?: $line;
                $stays = $owner('line', $line) !== $survivor;
            } else {
                $stays = false;
            }
            if ($stays) {
                $notes[] = ['table' => 'tblSongScriptureRefs'] + $r;
                continue;
            }
            duplicateMergeRun($db, 'UPDATE `tblSongScriptureRefs` SET `SongId` = ?, `StartLineId` = ? WHERE `Id` = ?', 'sii', $survivor, $line, $id);
        }
    }

    /* Theme choices go where their section or running order is. */
    if (duplicateMergeTableExists($db, 'tblPresentationThemeAssignments')) {
        $themes = duplicateMergeRows($db, 'SELECT * FROM `tblPresentationThemeAssignments` WHERE `SongId` IN (?, ?)
            ORDER BY (`SongId` = ?) DESC, `Id`', 'sss', $survivor, $duplicate, $survivor);
        foreach ($themes as $r) {
            $id = (int)$r['Id'];
            $mine = (string)$r['SongId'];
            $section = $r['ComponentId'] === null ? null : (int)$r['ComponentId'];
            $order = $r['ArrangementId'] === null ? null : (int)$r['ArrangementId'];
            /* The kept song's own choices stay with it unless what they are about has left. */
            if ($section !== null && $owner('section', $section) !== $survivor) {
                $section = $twin('section', $section, $survivor) ?: $section;
            }
            $homes = array_filter([
                $section === null ? null : $owner('section', $section),
                $order === null ? null : $owner('arrangement', $order),
            ], static fn(?string $s): bool => $s !== null && $s !== '');
            $target = in_array($duplicate, $homes, true) ? $duplicate : $survivor;
            if ($target === $survivor && $mine === $duplicate && duplicateMergeRows($db, 'SELECT 1 FROM `tblPresentationThemeAssignments`
                    WHERE `SongId` = ? AND `AssignmentScope` = ? AND `OrgId` <=> ? AND `UserId` <=> ? AND `DisplayRole` <=> ?
                      AND `ArrangementId` <=> ? AND `ComponentId` <=> ? LIMIT 1',
                    'sssssii', $survivor, $r['AssignmentScope'], $r['OrgId'], $r['UserId'], $r['DisplayRole'], $order, $section) !== []) {
                $target = $duplicate;
            }
            if ($target === $duplicate) {
                $section = $r['ComponentId'] === null ? null : (int)$r['ComponentId'];
            }
            /* A choice never points at a section or running order that is in the other song. */
            $gone = false;
            if ($section !== null && $owner('section', $section) !== $target) {
                $section = $twin('section', $section, $target) ?: null;
                $gone = $section === null;
            }
            if ($order !== null && $owner('arrangement', $order) !== $target) {
                $order = null;
                $gone = true;
            }
            if ($target === $duplicate || $gone) { $notes[] = ['table' => 'tblPresentationThemeAssignments'] + $r; }
            duplicateMergeRun($db, 'UPDATE `tblPresentationThemeAssignments` SET `SongId` = ?, `ArrangementId` = ?, `ComponentId` = ?
                WHERE `Id` = ?', 'siii', $target, $order, $section, $id);
        }
    }

    /* Slide timings: the time stays; only its link to a section can need putting right. */
    if (duplicateMergeTableExists($db, 'tblSongPresentationCues')) {
        $cues = duplicateMergeRows($db, 'SELECT `Id`, `SongId`, `ComponentId` FROM `tblSongPresentationCues`
            WHERE `SongId` IN (?, ?) AND `ComponentId` IS NOT NULL', 'ss', ...$songs);
        foreach ($cues as $r) {
            $section = (int)$r['ComponentId'];
            if ($owner('section', $section) === $r['SongId']) { continue; }
            $other = $twin('section', $section, (string)$r['SongId']);
            duplicateMergeRun($db, 'UPDATE `tblSongPresentationCues` SET `ComponentId` = ? WHERE `Id` = ?', 'ii', $other ?: null, (int)$r['Id']);
            if ($other === 0) { $notes[] = ['table' => 'tblSongPresentationCues', 'Id' => (int)$r['Id'], 'oldComponentId' => $section]; }
        }
    }

    /* Word conflicts and import inbox items go where their words version is; without one,
       to the kept song. Neither table is there before its database card. */
    if (duplicateMergeTableExists($db, 'tblLyricsConflicts')) {
        duplicateMergeRun($db, 'UPDATE `tblLyricsConflicts` c LEFT JOIN `tblLyrics` y ON y.`Id` = c.`IncomingLyricsId`
            SET c.`SongId` = IF(y.`SongId` IN (?, ?), y.`SongId`, ?) WHERE c.`SongId` IN (?, ?)',
            'sssss', $survivor, $duplicate, $survivor, ...$songs);
    }
    if (duplicateMergeTableExists($db, 'tblImportItems')) {
        duplicateMergeRun($db, 'UPDATE `tblImportItems` i LEFT JOIN `tblLyrics` y ON y.`Id` = i.`LyricsId`
            SET i.`SongId` = IF(y.`SongId` IN (?, ?), y.`SongId`, ?) WHERE i.`SongId` IN (?, ?)',
            'sssss', $survivor, $duplicate, $survivor, ...$songs);
        duplicateMergeRun($db, 'UPDATE `tblImportItems` SET `MatchSongId` = ? WHERE `MatchSongId` = ?', 'ss', $survivor, $duplicate);
    }
    return $notes;
}
