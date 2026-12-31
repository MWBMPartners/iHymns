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
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_soft_delete.php';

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
 * The language whose rule a work's title follows, taken from its songs' languages.
 *
 * ELI5: a work has no language of its own, so we ask its songs. If any is
 * German, Turkish or Azerbaijani the title is left as typed. If all the songs
 * we know about share one language, that one. Otherwise we are not sure.
 *
 * @param list<string> $languages the songs' language codes
 * @return array{language:string,sure:bool} `language` is '' when we are not sure,
 *   so every word of the title is capitalised (D-231)
 */
function songWorkLanguageFrom(array $languages): array
{
    $known = [];
    foreach ($languages as $language) {
        $code = songTitleCaseLanguage((string)$language);
        if ($code === IHYMNS_LANGUAGE_UNKNOWN) { continue; }
        /* Something that is not a language code counts as its own language, so it is never guessed over. */
        $known[$code ?? (string)$language] = true;
    }
    $asTyped = array_values(array_intersect(array_keys($known), SONG_TITLE_CASE_AS_TYPED));
    if ($asTyped !== []) { return ['language' => $asTyped[0], 'sure' => true]; }
    if (count($known) === 1) { return ['language' => (string)array_key_first($known), 'sure' => true]; }
    return ['language' => '', 'sure' => false];
}

/**
 * The languages of a work's songs: of the given songs, or else of those it holds now.
 *
 * @param list<string>|null $songIds the songs about to be saved on the work, when the caller knows them
 * @return list<string>
 */
function songWorkSongLanguages(\mysqli $db, ?int $workId, ?array $songIds = null): array
{
    /* @pd-scope-exempt: reads only the language codes of songs a staff save is about to use; nothing is shown to the public. */
    $visible = songVisibleSql($db, 's');
    if ($songIds !== null) {
        $songIds = array_values(array_filter(array_map('strval', $songIds)));
        if ($songIds === []) { return []; }
        $marks = implode(',', array_fill(0, count($songIds), '?'));
        /* @disabled-visible: admin save path, any songbook (#1765). */
        $st = $db->prepare("SELECT s.`Language` FROM `tblSongs` s WHERE s.`SongId` IN ({$marks}) AND {$visible}");
        $st->bind_param(str_repeat('s', count($songIds)), ...$songIds);
    } elseif ($workId !== null) {
        /* @disabled-visible: same. */
        $st = $db->prepare("SELECT s.`Language` FROM `tblWorkSongs` ws JOIN `tblSongs` s ON s.`SongId` = ws.`SongId` WHERE ws.`WorkId` = ? AND {$visible}");
        $st->bind_param('i', $workId);
    } else {
        return [];
    }
    $st->execute();
    $out = array_map(static fn(array $r): string => (string)($r[0] ?? ''), $st->get_result()->fetch_all(MYSQLI_NUM));
    $st->close();
    return $out;
}

/**
 * What to save for a work's title (#2544). Its language comes from its songs
 * (songWorkLanguageFrom()); not known or mixed means every word gets a capital (D-231). Renaming
 * converts; saving a work whose title did not change never alters it.
 *
 * @param int|null         $workId  null when the work is new
 * @param bool|null        $asTyped the form's tick, or null when the form did not send it
 * @param list<string>|null $songIds the songs the same save puts on the work, when it sends them
 * @return array{title:string,asTyped:bool}
 */
function songWorkTitleForSave(\mysqli $db, ?int $workId, string $typed, ?bool $asTyped, ?array $songIds = null): array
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
    $language = songWorkLanguageFrom(songWorkSongLanguages($db, $workId, $songIds))['language'];
    return ['title' => songTitleForSave($typed, $language, $keep), 'asTyped' => $keep];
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
