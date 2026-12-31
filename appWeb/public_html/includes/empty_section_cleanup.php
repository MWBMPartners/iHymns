<?php

declare(strict_types=1);

/**
 * iHymns — empty copies of sections left by an old merge (#2506, D-224)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: a fault in June 2026 gave some songs a second verse or chorus heading
 * with no words under it. This finds those, and removes only the ones that
 * hold nothing of their own.
 *
 * A section is removed only when ALL of these are true:
 *   - it has no lines at all;
 *   - another section of the same song has the same type, number and position,
 *     and has words;
 *   - anything it still stores (the old copy of its words, chords, notes,
 *     languages, its own name, language or source work) is empty or the same as
 *     that section's;
 *   - nothing else (slides, themes, timings) points at it.
 * A section with no lines is not counted by running orders
 * (runningOrderSections()), so no running order changes.
 *
 * @see appWeb/public_html/manage/includes/empty-sections-card.php  the card on Database setup
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'lyric_lines_read.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'activity_log.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'lyric_lines_sync.php';

/** Tables whose rows can point at one section. Removing the section would lose or orphan them. */
const EMPTY_SECTION_REFERENCING_TABLES = [
    'tblPresentationThemeAssignments', 'tblPresentationSlideOverrides',
    'tblPresentationFormatFidelity', 'tblSongPresentationCues',
];

/** Stands for exactly the list that was shown, so only that list is ever removed. */
function emptySectionFingerprint(array $componentIds): string
{
    return hash('sha256', implode(',', array_map('intval', $componentIds)));
}

/** A stored value with nothing in it: null, '', [] or a list of nulls. */
function emptySectionValueIsEmpty(mixed $value): bool
{
    if ($value === null || $value === '') {
        return true;
    }
    $list = json_decode((string)$value, true);
    return $list === null ? trim((string)$value) === 'null'
        : is_array($list) && array_filter($list, static fn($cell): bool => $cell !== null && $cell !== '') === [];
}

/** One section's whole row, or null. */
function emptySectionRow(\mysqli $db, int $componentId): ?array
{
    $stmt = $db->prepare('SELECT * FROM `tblSongComponents` WHERE `Id` = ?');
    $stmt->bind_param('i', $componentId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row;
}

/**
 * Does $empty hold nothing that $full does not also hold?
 *
 * EVERY column the table has is compared, so one added later cannot be lost.
 * The only one left out is `Id`, which differs by definition. The stored lists
 * (chords, notes, languages) may also be empty, and are compared by what they
 * hold; the old copy of the words is compared with the words themselves; all
 * other columns are plain text, so a name typed as "[]" or "null" is a name.
 */
function emptySectionAddsNothing(\mysqli $db, array $empty, array $full): bool
{
    foreach ($empty as $column => $own) {
        if ($column === 'Id' || $column === 'LinesJson' || $own === null || $own === '') {
            continue;
        }
        $theirs = (string)($full[$column] ?? '');
        if (in_array($column, ['ChordsJson', 'NotesJson', 'LanguagesJson'], true)) {
            if (!emptySectionValueIsEmpty($own) && json_decode((string)$own, true) !== json_decode($theirs, true)) {
                return false;
            }
        } elseif ((string)$own !== $theirs) {
            return false;
        }
    }
    /* The old copy of the words, on installs that still have the column (column-existence gated by the row itself). */
    $columnExists = array_key_exists('LinesJson', $empty);
    if (!$columnExists || emptySectionValueIsEmpty($empty['LinesJson'])) {
        return true;
    }
    $fullId = (int)$full['Id'];
    $stmt = $db->prepare(
        "SELECT l.`LineText` FROM `tblLyricLines` l JOIN `tblLyrics` y ON y.`Id` = l.`LyricsId` AND y.`Source` = 'ihymns'
          WHERE l.`ComponentId` = ? ORDER BY l.`SortOrder`, l.`Id`"
    );
    $stmt->bind_param('i', $fullId);
    $stmt->execute();
    $words = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'LineText');
    $stmt->close();
    return json_decode((string)$empty['LinesJson'], true) === $words;
}

/** Does anything besides lines point at this section? */
function emptySectionIsReferenced(\mysqli $db, int $componentId): bool
{
    static $present = [];
    foreach (EMPTY_SECTION_REFERENCING_TABLES as $table) {
        $present[$table] ??= $db->query("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = '{$table}' AND COLUMN_NAME = 'ComponentId'")->num_rows > 0;
        if (!$present[$table]) {
            continue;
        }
        $stmt = $db->prepare("SELECT 1 FROM `{$table}` WHERE `ComponentId` = ? LIMIT 1");
        $stmt->bind_param('i', $componentId);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        if ($found) {
            return true;
        }
    }
    return false;
}

/**
 * Find the empty copies. Changes nothing.
 *
 * @param string|null $onlySongId look at one song only
 * @return array{remove:list<array<string,mixed>>,kept:list<array<string,mixed>>,songs:int,fingerprint:string}
 *   `remove` may be removed; `kept` look like copies but hold something of their own.
 *   On an install that does not yet keep lines in tblLyricLines, everything is empty.
 */
function emptySectionScan(\mysqli $db, ?string $onlySongId = null): array
{
    $found = ['remove' => [], 'kept' => [], 'songs' => 0, 'fingerprint' => emptySectionFingerprint([])];
    if (!lyricLinesMirrorPresent($db)) {
        return $found;
    }
    /* @lyrics-version-exempt: one query over the whole catalogue, so it cannot ask
       for one song's version id at a time; it matches `Source = 'ihymns'`, the same
       rule the shared resolver uses. */
    /* @disabled-visible: a data repair for staff; hidden books are repaired too.
       @deleted-visible: deleted songs can be brought back, so they are repaired too.
       @pd-scope-exempt: staff only (Database setup), never shown to readers. */
    $sql = "SELECT e.`Id` AS `componentId`, k.`Id` AS `fullId`, s.`SongId` AS `songId`, s.`Title` AS `title`,
                   e.`Type` AS `type`, e.`Number` AS `number`, e.`SortOrder` AS `sortOrder`
              FROM `tblSongComponents` e
              JOIN `tblSongComponents` k ON k.`SongId` = e.`SongId` AND k.`SortOrder` = e.`SortOrder`
                   AND k.`Type` = e.`Type` AND k.`Number` = e.`Number` AND k.`Id` <> e.`Id`
              JOIN `tblSongs` s ON s.`SongId` = e.`SongId`
             WHERE NOT EXISTS (SELECT 1 FROM `tblLyricLines` l WHERE l.`ComponentId` = e.`Id`)
               AND EXISTS (SELECT 1 FROM `tblLyricLines` w JOIN `tblLyrics` y ON y.`Id` = w.`LyricsId` AND y.`Source` = 'ihymns'
                            WHERE w.`ComponentId` = k.`Id` AND TRIM(w.`LineText`) <> '')"
        . ($onlySongId === null ? '' : ' AND e.`SongId` = ?')
        . ' ORDER BY e.`SongId`, e.`SortOrder`, e.`Id`, k.`Id`';
    $stmt = $db->prepare($sql);
    if ($onlySongId !== null) {
        $stmt->bind_param('s', $onlySongId);
    }
    $stmt->execute();
    $pairs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $byId = [];
    foreach ($pairs as $pair) {
        $byId[(int)$pair['componentId']][] = $pair;
    }
    foreach ($byId as $componentId => $matches) {
        $empty = emptySectionRow($db, $componentId);
        $row = ['componentId' => $componentId, 'songId' => (string)$matches[0]['songId'], 'title' => (string)$matches[0]['title'],
            'type' => (string)$matches[0]['type'], 'number' => (int)$matches[0]['number'], 'sortOrder' => (int)$matches[0]['sortOrder']];
        $safe = false;
        if ($empty !== null && !emptySectionIsReferenced($db, $componentId)) {
            foreach ($matches as $match) {
                $full = emptySectionRow($db, (int)$match['fullId']);
                if ($full !== null && emptySectionAddsNothing($db, $empty, $full)) {
                    $safe = true;
                    break;
                }
            }
        }
        $found[$safe ? 'remove' : 'kept'][] = $row;
    }
    $found['songs'] = count(array_unique(array_column($found['remove'], 'songId')));
    $found['fingerprint'] = emptySectionFingerprint(array_column($found['remove'], 'componentId'));
    return $found;
}

/**
 * Remove the sections that were shown. The caller makes the backup first.
 *
 * One transaction per song: each section is checked again inside it, so a song
 * edited since the list was shown loses nothing new. Each song's log line is part
 * of that transaction, so no section goes without one.
 *
 * @return array{songs:int,sections:int}
 * @throws \RuntimeException when the list is no longer the one that was shown
 */
function emptySectionRemove(\mysqli $db, string $shownFingerprint): array
{
    $scan = emptySectionScan($db);
    if (!hash_equals($scan['fingerprint'], $shownFingerprint)) {
        throw new \RuntimeException('The list has changed since it was shown, so nothing was removed. Check the new list and try again.');
    }
    $bySong = [];
    foreach ($scan['remove'] as $row) {
        $bySong[$row['songId']][] = $row['componentId'];
    }
    $done = ['songs' => 0, 'sections' => 0];
    foreach ($bySong as $songId => $shownIds) {
        $songId = (string)$songId;
        $removed = [];
        $db->begin_transaction();
        try {
            lyricLinesLockSongSections($db, $songId);
            foreach (emptySectionScan($db, $songId)['remove'] as $row) {
                if (!in_array($row['componentId'], $shownIds, true)) {
                    continue;
                }
                $stmt = $db->prepare('DELETE FROM `tblSongComponents` WHERE `Id` = ?');
                $stmt->bind_param('i', $row['componentId']);
                $stmt->execute();
                $stmt->close();
                $removed[] = ['componentId' => $row['componentId'], 'type' => $row['type'],
                    'number' => $row['number'], 'sortOrder' => $row['sortOrder']];
            }
            if ($removed !== []) {
                /* So apps holding a copy of the song fetch it again. */
                $touch = $db->prepare('UPDATE `tblSongs` SET `UpdatedAt` = CURRENT_TIMESTAMP WHERE `SongId` = ?');
                $touch->bind_param('s', $songId);
                $touch->execute();
                $touch->close();
                /* Written past the per-request limit (project-rules.md 13.3): a run can cover
                   any number of songs, and each needs its line. */
                $before = activityLogWriteCount();
                logActivity('setup.empty_sections.remove', 'song', $songId, ['sections' => $removed], 'success', null, null, true);
                /* logActivity() keeps its own failures to itself; a missing line undoes the song. */
                if (activityLogWriteCount() === $before) {
                    throw new \RuntimeException("no activity log line could be written for {$songId}");
                }
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }
        if ($removed !== []) {
            $done['songs']++;
            $done['sections'] += count($removed);
        }
    }
    return $done;
}
