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
 * When Title Case changes a title, the wording it was made from is kept beside it
 * (the `TitleTyped` column, D-232), so that setting the song's language later can
 * start again from what was typed. A site whose card has no `TitleTyped` yet has
 * nowhere to keep it, so there a title with no language set is saved as typed.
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
require_once __DIR__ . DIRECTORY_SEPARATOR . 'title_normalize.php';

/** The tables with a title and a tick, and each one's key column. */
const SONG_TITLE_TABLES = [
    'tblSongs'                 => 'SongId',
    'tblSongAlternativeTitles' => 'Id',
    'tblWorks'                 => 'Id',
];

/** The longest wording each table's `TitleTyped` column holds. */
const SONG_TITLE_TYPED_LENGTH = ['tblSongs' => 500, 'tblSongAlternativeTitles' => 255, 'tblWorks' => 255];

/** Does this site's table have the tick yet? */
function songTitleAsTypedReady(\mysqli $db, string $table = 'tblSongs'): bool
{
    return songTitleColumnExists($db, $table, 'TitleAsTyped');
}

/** Does this site's table have a place for the typed wording yet? */
function songTitleTypedReady(\mysqli $db, string $table = 'tblSongs'): bool
{
    return songTitleColumnExists($db, $table, 'TitleTyped');
}

/** Asked once per connection. */
function songTitleColumnExists(\mysqli $db, string $table, string $column): bool
{
    static $ready = [];
    $key = spl_object_id($db) . ':' . $table . ':' . $column;
    if (!isset($ready[$key])) {
        $st = $db->prepare(
            'SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
        );
        $st->bind_param('ss', $table, $column);
        $st->execute();
        $ready[$key] = $st->get_result()->fetch_row() !== null;
        $st->close();
    }
    return $ready[$key];
}

/**
 * The stored typed wording, or null when it cannot be trusted: it must be the same
 * title apart from capitals and punctuation, or something else changed the title
 * without it.
 */
function songTitleTrustedTyped(?string $typed, string $title): ?string
{
    return $typed !== null && $typed !== '' && ihymns_normalize_title($typed) === ihymns_normalize_title($title) ? $typed : null;
}

/**
 * The title to save and the wording to keep beside it. Every writer of a title
 * calls this; songTitleForSave() is the bare rule.
 *
 * A small correction keeps the typed capitals: a person fixing one word edits the
 * converted title, so each word they left as it was keeps its typed form in the
 * wording (only when the word counts match, and the typed wording had both
 * capitals and small letters). The title itself is always made from `$given`.
 *
 * @param array{title:string,typed:?string}|null $stored the title and wording held now
 * @return array{title:string,typed:?string}
 */
function songTitleToSave(\mysqli $db, string $table, string $given, string $language, bool $asTyped, ?array $stored = null): array
{
    if ($asTyped) { return ['title' => trim($given), 'typed' => null]; }
    if (!songTitleTypedReady($db, $table)) {
        /* Nowhere to keep the wording: converting a title with no language set
           would destroy the only copy of the typed capitals (plan 9.2). */
        $unset = songTitleCaseLanguage($language) === IHYMNS_LANGUAGE_UNKNOWN;
        return ['title' => $unset ? trim($given) : songTitleCase($given, $language), 'typed' => null];
    }
    $title   = songTitleCase($given, $language);
    $words   = static fn(string $t): array => preg_split('/[\s\x{00A0}]+/u', $t, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $new     = $words($given);
    $wording = implode(' ', $new);
    $typed   = $stored === null ? null : songTitleTrustedTyped($stored['typed'] ?? null, (string)$stored['title']);
    if ($typed !== null && preg_match('/\p{Ll}/u', $typed) === 1 && preg_match('/[\p{Lu}\p{Lt}]/u', $typed) === 1) {
        $old  = $words((string)$stored['title']);
        $kept = $words($typed);
        if (count($new) === count($old) && count($new) === count($kept)) {
            foreach ($new as $i => $word) {
                if ($word === $old[$i]) { $new[$i] = $kept[$i]; }
            }
            $wording = implode(' ', $new);
        }
    }
    /* Text that is not valid UTF-8 has no words: the rule leaves it alone, and there is nothing to keep. */
    if ($wording === '' || $wording === $title) { return ['title' => $title, 'typed' => null]; }
    return ['title' => $title, 'typed' => $wording];
}

/**
 * Keep (or clear, with null) the wording a title was made from. Does nothing on a
 * site without the column.
 *
 * @param int|string $key SongId, or the row's Id.
 */
function songTitleSetTyped(\mysqli $db, string $table, int|string $key, ?string $typed): void
{
    if (!isset(SONG_TITLE_TABLES[$table]) || !songTitleTypedReady($db, $table)) { return; }
    if ($typed !== null) { $typed = mb_substr($typed, 0, SONG_TITLE_TYPED_LENGTH[$table]); }
    $column = SONG_TITLE_TABLES[$table];
    $id     = (string)$key;
    $st = $db->prepare("UPDATE `{$table}` SET `TitleTyped` = ? WHERE `{$column}` = ?");
    $st->bind_param('ss', $typed, $id);
    $st->execute();
    $st->close();
}

/** What to save for a typed title: as typed when ticked, else in Title Case. */
function songTitleForSave(string $title, string $language, bool $asTyped = false): string
{
    return $asTyped ? trim($title) : songTitleCase($title, $language);
}

/** Write one title (and, for a song, its search copy) and give the song a new "last updated" time. */
function titleCleanupWrite(\mysqli $db, string $kind, string $id, string $title): void
{
    if ($kind === 'song') {
        $fold = ihymns_normalize_title($title);
        $st = $db->prepare('UPDATE `tblSongs` SET `Title` = ?, `NormalizedTitle` = ?, `UpdatedAt` = CURRENT_TIMESTAMP WHERE `SongId` = ?');
        $st->bind_param('sss', $title, $fold, $id);
    } elseif ($kind === 'alt') {
        $st = $db->prepare('UPDATE `tblSongAlternativeTitles` SET `Title` = ? WHERE `Id` = ?');
        $st->bind_param('ss', $title, $id);
    } else {
        $st = $db->prepare('UPDATE `tblWorks` SET `Title` = ? WHERE `Id` = ?');
        $st->bind_param('ss', $title, $id);
    }
    $st->execute();
    $st->close();
    if ($kind === 'alt') {
        $st = $db->prepare('UPDATE `tblSongs` s JOIN `tblSongAlternativeTitles` a ON a.SongId = s.SongId SET s.`UpdatedAt` = CURRENT_TIMESTAMP WHERE a.`Id` = ?');
        $st->bind_param('s', $id);
        $st->execute();
        $st->close();
    }
}

/**
 * The stored title, language, tick and typed wording of one song, or null when there is none.
 *
 * @return array{title:string,language:string,asTyped:bool,typed:?string}|null
 */
function songTitleStored(\mysqli $db, string $songId): ?array
{
    $tick  = songTitleAsTypedReady($db) ? 'TitleAsTyped' : '0';
    $typed = songTitleTypedReady($db) ? 'TitleTyped' : 'NULL';
    /* @deleted-visible: a save into a hidden song must compare with its own title (#1694). */
    /* @disabled-visible: admin save path, any songbook (#1765). */
    $st = $db->prepare("SELECT `Title`, `Language`, {$tick} AS `AsTyped`, {$typed} AS `Typed` FROM `tblSongs` WHERE `SongId` = ? LIMIT 1");
    $st->bind_param('s', $songId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return $row === null ? null : [
        'title'    => (string)$row['Title'],
        'language' => (string)($row['Language'] ?? ''),
        'asTyped'  => (bool)$row['AsTyped'],
        'typed'    => $row['Typed'] === null ? null : (string)$row['Typed'],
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
 * @return array{title:string,asTyped:bool,typed?:?string} `typed` is there only when the title
 *   changed; pass the answer to songWorkTitleKeepTyped() after writing the work
 */
function songWorkTitleForSave(\mysqli $db, ?int $workId, string $typed, ?bool $asTyped, ?array $songIds = null): array
{
    $stored = null;
    if ($workId !== null) {
        $tick = songTitleAsTypedReady($db, 'tblWorks') ? '`TitleAsTyped`' : '0';
        $typedColumn = songTitleTypedReady($db, 'tblWorks') ? '`TitleTyped`' : 'NULL';
        $st = $db->prepare("SELECT `Title`, {$tick} AS `AsTyped`, {$typedColumn} AS `typed`, `Title` AS `title` FROM `tblWorks` WHERE `Id` = ?");
        $st->bind_param('i', $workId);
        $st->execute();
        $stored = $st->get_result()->fetch_assoc();
        $st->close();
    }
    $keep = $asTyped ?? (bool)($stored['AsTyped'] ?? false);
    if ($stored !== null && $typed === (string)$stored['Title']) { return ['title' => $typed, 'asTyped' => $keep]; }
    $language = songWorkLanguageFrom(songWorkSongLanguages($db, $workId, $songIds))['language'];
    $save = songTitleToSave($db, 'tblWorks', $typed, $language, $keep,
        $stored === null ? null : ['title' => (string)$stored['title'], 'typed' => $stored['typed']]);
    return ['title' => $save['title'], 'asTyped' => $keep, 'typed' => $save['typed']];
}

/** Keep the typed wording of a work just saved; nothing to do when its title did not change. */
function songWorkTitleKeepTyped(\mysqli $db, int $workId, array $workTitle): void
{
    if (array_key_exists('typed', $workTitle)) { songTitleSetTyped($db, 'tblWorks', $workId, $workTitle['typed']); }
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
