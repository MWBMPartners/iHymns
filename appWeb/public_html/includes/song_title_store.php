<?php

declare(strict_types=1);

/**
 * iHymns — the title to save, and the "keep my capitals exactly as typed" tick (#2544, D-227)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * Every place that saves a song title asks here what to save. A person can tick
 * "keep my capitals exactly as typed" on a title; then nothing changes it.
 *
 * The tick is the `TitleAsTyped` column on tblSongs, tblSongAlternativeTitles
 * and tblWorks. A site that has not run the "Title Case song titles" card has
 * no tick: titles are still converted, and a request to set the tick is for the
 * caller to refuse (409).
 *
 * @see includes/song_title_case.php  the rule itself
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_title_case.php';

/** The tables with a title and a tick, and each one's key column. */
const SONG_TITLE_TABLES = [
    'tblSongs'                 => 'SongId',
    'tblSongAlternativeTitles' => 'Id',
    'tblWorks'                 => 'Id',
];

/** Does this site's table have the tick yet? Asked once per connection. */
function songTitleAsTypedReady(\mysqli $db, string $table = 'tblSongs'): bool
{
    static $ready = [];
    $key = spl_object_id($db) . ':' . $table;
    if (!isset($ready[$key])) {
        $st = $db->prepare(
            "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'TitleAsTyped' LIMIT 1"
        );
        $st->bind_param('s', $table);
        $st->execute();
        $ready[$key] = $st->get_result()->fetch_row() !== null;
        $st->close();
    }
    return $ready[$key];
}

/** What to save for a typed title: as typed when ticked, else in Title Case. */
function songTitleForSave(string $title, string $language, bool $asTyped = false): string
{
    return $asTyped ? trim($title) : songTitleCase($title, $language);
}

/**
 * The stored title, language and tick of one song, or null when there is none.
 *
 * @return array{title:string,language:string,asTyped:bool}|null
 */
function songTitleStored(\mysqli $db, string $songId): ?array
{
    $tick = songTitleAsTypedReady($db) ? 'TitleAsTyped' : '0';
    /* @deleted-visible: a save into a hidden song must compare with its own title (#1694). */
    /* @disabled-visible: admin save path, any songbook (#1765). */
    $st = $db->prepare("SELECT `Title`, `Language`, {$tick} AS `AsTyped` FROM `tblSongs` WHERE `SongId` = ? LIMIT 1");
    $st->bind_param('s', $songId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return $row === null ? null : [
        'title'    => (string)$row['Title'],
        'language' => (string)($row['Language'] ?? ''),
        'asTyped'  => (bool)$row['AsTyped'],
    ];
}

/**
 * Set or clear the tick. Does nothing on a site without the column, so a caller
 * that must refuse a request (409) checks songTitleAsTypedReady() first.
 *
 * @param int|string $key SongId, or the row's Id.
 */
function songTitleSetAsTyped(\mysqli $db, string $table, int|string $key, bool $on): void
{
    if (!isset(SONG_TITLE_TABLES[$table]) || !songTitleAsTypedReady($db, $table)) { return; }
    $column = SONG_TITLE_TABLES[$table];
    $flag   = $on ? 1 : 0;
    $id     = (string)$key;
    $st = $db->prepare("UPDATE `{$table}` SET `TitleAsTyped` = ? WHERE `{$column}` = ?");
    $st->bind_param('is', $flag, $id);
    $st->execute();
    $st->close();
}

/** Of these songs, the ids whose title is ticked. */
function songTitleAsTypedSongIds(\mysqli $db, array $songIds): array
{
    if ($songIds === [] || !songTitleAsTypedReady($db)) { return []; }
    $out = [];
    foreach (array_chunk(array_values(array_map('strval', $songIds)), 500) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        /* @deleted-visible: only reads a tick for songs the caller already chose. */
        /* @disabled-visible: same. */
        $st = $db->prepare("SELECT `SongId` FROM `tblSongs` WHERE `TitleAsTyped` = 1 AND `SongId` IN ({$marks})");
        $st->bind_param(str_repeat('s', count($chunk)), ...$chunk);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_NUM) as $row) { $out[] = (string)$row[0]; }
        $st->close();
    }
    return $out;
}

/**
 * What to save for a work's title (#2544). A work has no language of its own, so
 * it counts as "not known". Renaming converts; saving a work whose title did not
 * change never alters it.
 *
 * @param int|null  $workId  null when the work is new
 * @param bool|null $asTyped the form's tick, or null when the form did not send it
 * @return array{title:string,asTyped:bool}
 */
function songWorkTitleForSave(\mysqli $db, ?int $workId, string $typed, ?bool $asTyped): array
{
    $stored = null;
    if ($workId !== null) {
        $tick = songTitleAsTypedReady($db, 'tblWorks') ? '`TitleAsTyped`' : '0';
        $st = $db->prepare("SELECT `Title`, {$tick} AS `AsTyped` FROM `tblWorks` WHERE `Id` = ?");
        $st->bind_param('i', $workId);
        $st->execute();
        $stored = $st->get_result()->fetch_assoc();
        $st->close();
    }
    $keep = $asTyped ?? (bool)($stored['AsTyped'] ?? false);
    if ($stored !== null && $typed === (string)$stored['Title']) { return ['title' => $typed, 'asTyped' => $keep]; }
    return ['title' => songTitleForSave($typed, '', $keep), 'asTyped' => $keep];
}

/**
 * The alternative titles of these songs that are ticked "keep my capitals".
 *
 * @param list<string> $songIds
 * @return array<string,array<string,true>> song id => titles
 */
function songAltTitlesAsTyped(\mysqli $db, array $songIds): array
{
    $songIds = array_values(array_filter(array_map('strval', $songIds)));
    if ($songIds === [] || !songTitleAsTypedReady($db, 'tblSongAlternativeTitles')) { return []; }
    $in = implode(',', array_fill(0, count($songIds), '?'));
    $stmt = $db->prepare("SELECT `SongId`, `Title` FROM `tblSongAlternativeTitles` WHERE `TitleAsTyped` = 1 AND `SongId` IN ({$in})");
    $stmt->bind_param(str_repeat('s', count($songIds)), ...$songIds);
    $stmt->execute();
    $out = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $out[(string)$row['SongId']][(string)$row['Title']] = true;
    }
    $stmt->close();
    return $out;
}
