<?php

declare(strict_types=1);

/**
 * iHymns — the v2 editor's "same hymn in other languages" panel: list, search, save (#1601, D-144, plan section B)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * A hymn can exist in several languages as separate songs ("Amazing Grace" in English, the Spanish
 * song "Sublime gracia"). A translation link says "this song's Spanish version is that song". The old
 * editor was the only screen that could add, change or remove those links. The new editor now has a
 * panel for it, and this file holds what the panel's three server actions do:
 *
 *   - songTranslationsPanelList()   the links of one song, with the other song's title and book;
 *   - songTranslationsPanelSearch() find a song to link to (pick-only: it never creates a song);
 *   - songTranslationsPanelSave()   save the whole wanted list, but ONLY if nobody else changed the
 *                                   links since this person loaded them.
 *
 * WHY A "BASE" LIST. The save core treats the list it is sent as COMPLETE: any stored link that is not
 * in it is deleted. A screen that was loaded an hour ago would therefore silently undo a link someone
 * else added since. So the panel sends back what it LOADED (the base) with what it WANTS; if the stored
 * links no longer equal the base, nothing is written and the answer is 409 reason "changed" with the
 * current list, so the person can look and save again (rule #35: the status and reason word are the
 * contract, not the sentence).
 *
 * The write itself is the ONE shared core the whole-song save uses
 * (songTranslationsSaveLinksAllOrNothing(): tidies languages through includes/media_language.php, keeps the
 * translator and the "verified" flag, protects rows it cannot write, all or nothing). It is called inside
 * this function's transaction and OUTSIDE any try of its own (a catch around it would swallow the two things
 * it lets through on purpose and commit half the links — tests/php/test-song-translations-sync.php, Part A7).
 *
 * Direction: the list holds links FROM this song OUTWARD (this song is the source). A link made here does
 * not appear on the other song's own panel.
 *
 * @see appWeb/public_html/manage/editor/api2.php       song_translations / song_search / song_translations_save
 * @see appWeb/public_html/includes/song_translations_sync.php   the shared save core
 * @see tests/php/test-song-translations-panel.php
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'media_language.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_translations_schema.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_translations_sync.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_soft_delete.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'songbook_visibility.php';

if (!function_exists('songTranslationsPanelList')) {
    /**
     * The translation links of one song, richest shape the panel needs.
     *
     * @param bool $lock  true = take row locks (FOR UPDATE); only inside a transaction.
     * @return list<array{songId:string,language:string,title:string,songbook:string,number:?int,translator:string,verified:bool}>
     */
    function songTranslationsPanelList(\mysqli $db, string $songId, bool $lock = false): array
    {
        /* @deleted-visible: editor admin surface (#1694) — the panel lists the links of ONE known song by id;
           a link to a hidden song must stay visible here so it can be removed. */
        /* @disabled-visible: same reasoning, one predicate over (#1765). */
        $stmt = $db->prepare(
            'SELECT t.TranslatedSongId AS songId, t.TargetLanguage AS language, t.Translator, t.Verified,
                    s.Title, s.SongbookAbbr, s.Number
               FROM tblSongTranslations t
               LEFT JOIN tblSongs s ON s.SongId = t.TranslatedSongId
              WHERE t.SourceSongId = ?
              ORDER BY t.Id' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->bind_param('s', $songId);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($r = $res->fetch_assoc()) {
            $rows[] = [
                'songId'     => (string)$r['songId'],
                'language'   => (string)$r['language'],
                'title'      => (string)($r['Title'] ?? ''),
                'songbook'   => (string)($r['SongbookAbbr'] ?? ''),
                'number'     => $r['Number'] !== null ? (int)$r['Number'] : null,
                'translator' => (string)($r['Translator'] ?? ''),
                'verified'   => (int)$r['Verified'] === 1,
            ];
        }
        $stmt->close();
        return mediaLanguageSortStored($rows, 'language');
    }
}

if (!function_exists('songTranslationsPanelSearch')) {
    /**
     * Find songs to link to. Same visibility rule as the counterpart link (song_link_add): a hidden
     * song is never offered. Every value is bound; the term's own % and _ are escaped.
     *
     * @return list<array{id:string,title:string,songbook:string,number:?int,language:string}>
     */
    function songTranslationsPanelSearch(\mysqli $db, string $term, int $limit, string $excludeSongId = ''): array
    {
        $term = trim($term);
        if (mb_strlen($term) < 2) { return []; }
        $limit = max(1, min(20, $limit));
        $like  = '%' . addcslashes($term, '\\%_') . '%';
        $num   = ctype_digit($term) ? (int)$term : 0;
        /* @pd-scope-exempt: staff editor search behind edit_songs; editors must find songs a public reader cannot see */
        $sql = 'SELECT s.SongId, s.Title, s.SongbookAbbr, s.Number, s.Language
                  FROM tblSongs s
                 WHERE ' . songVisibleSql($db, 's') . '
                   AND ' . songServableSql($db, 's') . '
                   AND (s.SongId LIKE ? OR s.Title LIKE ? OR (? > 0 AND s.Number = ?))';
        $types  = 'ssii';
        $params = [$like, $like, $num, $num];
        if ($excludeSongId !== '') {
            $sql .= ' AND s.SongId <> ?';
            $types .= 's';
            $params[] = $excludeSongId;
        }
        $sql .= ' ORDER BY (s.SongId = ?) DESC, (s.Title LIKE ?) DESC, s.Title ASC LIMIT ?';
        $types .= 'ssi';
        $params[] = $term;
        $params[] = addcslashes($term, '\\%_') . '%';
        $params[] = $limit;
        $stmt = $db->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();
        $out = [];
        while ($r = $res->fetch_assoc()) {
            $out[] = [
                'id'       => (string)$r['SongId'],
                'title'    => (string)$r['Title'],
                'songbook' => (string)$r['SongbookAbbr'],
                'number'   => $r['Number'] !== null ? (int)$r['Number'] : null,
                'language' => (string)$r['Language'],
            ];
        }
        $stmt->close();
        return $out;
    }
}

if (!function_exists('songTranslationsLinkKeys')) {
    /**
     * A list of links as a sorted list of "song|language" keys, compared the way the save compares them
     * (the song trimmed and lower-cased, the language tidied by the shared rule and lower-cased), so
     * `pt-br` and `pt-BR` are the same link and a stray space changes nothing.
     *
     * @param array<int,mixed> $links  entries shaped {songId, language}; anything else is ignored.
     * @return list<string>
     */
    function songTranslationsLinkKeys(array $links): array
    {
        $keys = [];
        foreach ($links as $l) {
            if (!is_array($l)) { continue; }
            $song = songTranslationsSongKey((string)($l['songId'] ?? ''));
            $lang = songTranslationsGroupKey((string)($l['language'] ?? ''), 'mediaLanguageTagForStorage');
            $keys[] = $song . '|' . $lang;
        }
        sort($keys, SORT_STRING);
        return array_values(array_unique($keys));
    }
}

if (!function_exists('songTranslationsSameLinks')) {
    /** Are two lists of links the same set of links? (Order and spelling of the language tag do not matter.) */
    function songTranslationsSameLinks(array $a, array $b): bool
    {
        return songTranslationsLinkKeys($a) === songTranslationsLinkKeys($b);
    }
}

if (!function_exists('songTranslationsPanelSave')) {
    /**
     * Save the wanted list of links for one song, only if nobody changed the links since they were loaded.
     *
     * @param mixed $sent  the whole wanted list [{songId, language}, …]; MUST be an array (a missing key is a 400, never "empty").
     * @param mixed $base  the list as the screen loaded it; MUST be an array.
     * @return array{status:int, body:array<string,mixed>}
     */
    function songTranslationsPanelSave(\mysqli $db, string $songId, mixed $sent, mixed $base): array
    {
        if (!is_array($sent)) {
            return ['status' => 400, 'body' => ['ok' => false, 'reason' => 'translations_required', 'error' => 'The wanted list of translation links is required (an empty list means "none").']];
        }
        if (!is_array($base)) {
            return ['status' => 400, 'body' => ['ok' => false, 'reason' => 'base_required', 'error' => 'The list of links as it was loaded is required.']];
        }
        if (!_songTranslationsTableExists($db)) {
            return ['status' => 409, 'body' => ['ok' => false, 'reason' => 'not_migrated', 'error' => 'Translation links are not available on this server yet.']];
        }

        $warnings = [];
        try {
            $db->begin_transaction();
            /* Lock the stored links, then compare them with what the screen loaded. */
            $stored = songTranslationsPanelList($db, $songId, true);
            if (!songTranslationsSameLinks($stored, $base)) {
                $db->rollback();
                return ['status' => 409, 'body' => ['ok' => false, 'reason' => 'changed', 'error' => 'The translation links were changed by someone else after you opened this song. Nothing was saved.', 'translations' => $stored]];
            }
            /* The shared core, called OUTSIDE any try of its own (see the file header). */
            foreach (songTranslationsSaveLinksAllOrNothing($db, $songId, $sent) as $w) {
                $warnings[] = $w;
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }

        return ['status' => 200, 'body' => ['ok' => true, 'songId' => $songId, 'translations' => songTranslationsPanelList($db, $songId), 'warnings' => $warnings]];
    }
}
