<?php

declare(strict_types=1);

/**
 * iHymns — what the Song Editor's counterparts panel lists (#2441 step 7)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: with a song open, the editor shows songs in other books that may be the
 * same hymn (with a Link button), and songs that only share its title (look, or
 * say "not the same"; no Link button).
 *
 * DETAILED: a read of the answers the last rebuild stored
 * (tblSongLinkSuggestions) plus songs sharing the exact title. Nothing is
 * scored or compared here, and nothing is written. The answer of a pair is
 * ihymns_sim_kind() of what was stored; a same-title song with no stored answer
 * is `check`, never `agree` (plan docs/plans/title-and-words-matching-2441.md).
 *
 * @pd-scope-exempt-file: the editor's staff-only review list; never served to the public.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_similarity.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'title_normalize.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_soft_delete.php';

/** Lowest stored score offered with a Link button; how many rows each list holds. */
const SONG_LINK_PANEL_MIN_SCORE = 0.800;
const SONG_LINK_PANEL_LIMIT = 5;
/** A very common title is cut here before the five are chosen. */
const SONG_LINK_PANEL_TITLE_CANDIDATES = 500;

/**
 * @return array{suggestions:list<array>, sameTitle:list<array>, tableMissing?:bool}
 *   Each row: id?, kind, words, music, reasons, score, titleScore, lyricsScore,
 *   other{songId,title,number,songbook}. `sameTitle` rows have score null when
 *   no answer is stored.
 */
function songLinkPanelData(\mysqli $db, string $songId): array
{
    $columns = static function (string $table) use ($db): array {
        $st = $db->prepare('SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $st->bind_param('s', $table);
        $st->execute();
        $all = array_column($st->get_result()->fetch_all(MYSQLI_NUM), 0);
        $st->close();
        return $all;
    };
    $rows = static function (string $sql, string $types, array $args) use ($db): array {
        $st = $db->prepare($sql);
        $st->bind_param($types, ...$args);
        $st->execute();
        $all = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        return $all;
    };

    /* An install without the suggestions table (#1219) shows nothing, rather
       than failing under mysqli strict mode. */
    $stored = $columns('tblSongLinkSuggestions');
    if ($stored === []) { return ['suggestions' => [], 'sameTitle' => [], 'tableMissing' => true]; }

    $hasNormalised = in_array('NormalizedTitle', $columns('tblSongs'), true);
    $fold = $hasNormalised ? '`NormalizedTitle`' : "''";
    /* @disabled-visible: admin editor API (#1765) — suggestion review spans all
       songs regardless of any book's public disabled state. */
    $self = $rows("SELECT `Title`, {$fold} AS `Fold`, `SongbookAbbr` FROM `tblSongs` s WHERE s.`SongId` = ? AND " . songVisibleSql($db, 's'), 's', [$songId])[0] ?? null;
    if ($self === null) { return ['suggestions' => [], 'sameTitle' => []]; }
    $book = (string)$self['SongbookAbbr'];

    /* Songs never listed: already linked to this one, or dismissed against it. */
    $linked = $columns('tblSongLinks') === [] ? [] : array_column($rows(
        'SELECT b.`SongId` AS `id` FROM `tblSongLinks` a JOIN `tblSongLinks` b ON b.`GroupId` = a.`GroupId` WHERE a.`SongId` = ?', 's', [$songId]), 'id');
    $dismissed = $columns('tblSongLinkSuggestionsDismissed') === [] ? [] : array_column($rows(
        'SELECT IF(`SongIdA` = ?, `SongIdB`, `SongIdA`) AS `id` FROM `tblSongLinkSuggestionsDismissed` WHERE `SongIdA` = ? OR `SongIdB` = ?',
        'sss', [$songId, $songId, $songId]), 'id');
    $hidden = array_flip(array_map('strval', array_merge($linked, $dismissed, [$songId])));

    $pick = static fn(string $column, string $otherwise): string => in_array($column, $stored, true) ? "x.`{$column}`" : $otherwise;
    $answers = [];   // other song id => its stored row
    foreach ($rows(
        'SELECT x.`Id`, x.`SongIdA`, x.`SongIdB`, x.`Score`, x.`TitleScore`, x.`LyricsScore`, '
            . $pick('WordsMatch', "'unknown'") . ' AS `Words`, ' . $pick('MusicMatch', "'unknown'") . ' AS `Music`, '
            . $pick('Signal', "'fuzzy'") . ' AS `Sig`, ' . $pick('ReasonsJson', "''") . ' AS `Reasons`
           FROM `tblSongLinkSuggestions` x
          WHERE x.`SongIdA` = ? OR x.`SongIdB` = ?
          ORDER BY x.`Score` DESC, x.`SongIdA`, x.`SongIdB`',
        'ss', [$songId, $songId]
    ) as $r) {
        $other = (string)($r['SongIdA'] === $songId ? $r['SongIdB'] : $r['SongIdA']);
        if (!isset($hidden[$other])) { $answers[$other] = $r; }
    }

    /* Songs sharing the exact title, whether or not the rebuild has seen them. */
    $title = (string)$self['Title'];
    $key = (string)$self['Fold'] ?: ihymns_normalize_title($title);
    $sameExact = [];
    $where = $hasNormalised
        ? "(s.`NormalizedTitle` = ? OR (COALESCE(s.`NormalizedTitle`, '') = '' AND s.`Title` = ?))"
        : 's.`Title` = ?';
    foreach ($rows(
        "SELECT s.`SongId` FROM `tblSongs` s WHERE {$where} AND s.`SongbookAbbr` <> ? AND " . songVisibleSql($db, 's')
            . ' ORDER BY s.`SongId` LIMIT ' . SONG_LINK_PANEL_TITLE_CANDIDATES,
        $hasNormalised ? 'sss' : 'ss',
        $hasNormalised ? [$key, $title, $book] : [$title, $book]
    ) as $r) {
        if (!isset($hidden[(string)$r['SongId']])) { $sameExact[(string)$r['SongId']] = true; }
    }

    /* The other side of every candidate. Two songs of one songbook are left to
       /manage/duplicate-songs: a Link is for two books (D-193). */
    $ids = array_values(array_unique(array_merge(array_map('strval', array_keys($answers)), array_map('strval', array_keys($sameExact)))));
    $others = [];
    $names = [];   // song id => normalised titles, for "same title"
    foreach (array_chunk(array_merge([$songId], $ids), 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $types = str_repeat('s', count($chunk));
        foreach ($rows("SELECT s.`SongId`, s.`Title`, s.`Number`, s.`SongbookAbbr` FROM `tblSongs` s
                         WHERE s.`SongId` IN ({$ph}) AND " . songVisibleSql($db, 's'), $types, $chunk) as $r) {
            $id = (string)$r['SongId'];
            $names[$id][ihymns_sim_normalise((string)$r['Title'])] = true;
            if ($id !== $songId && (string)$r['SongbookAbbr'] !== $book) { $others[$id] = $r; }
        }
        if ($columns('tblSongAlternativeTitles') !== []) {
            foreach ($rows("SELECT `SongId`, `Title` FROM `tblSongAlternativeTitles` WHERE `SongId` IN ({$ph})", $types, $chunk) as $r) {
                $names[(string)$r['SongId']][ihymns_sim_normalise((string)$r['Title'])] = true;
            }
        }
    }
    $sameTitle = static fn(string $id): bool => isset($sameExact[$id])
        || array_diff_key(array_intersect_key($names[$songId] ?? [], $names[$id] ?? []), ['' => true]) !== [];

    $shape = static function (string $id, ?array $r, string $kind) use ($others): array {
        $o = $others[$id];
        $reasons = $r === null ? ['Same title. The words have not been compared yet.']
            : array_values(array_filter((array)json_decode((string)$r['Reasons'], true), 'is_string'));
        return ($r === null ? [] : ['id' => (int)$r['Id']]) + [
            'kind'        => $kind,
            'words'       => $r === null ? 'unknown' : (string)$r['Words'],
            'music'       => $r === null ? 'unknown' : (string)$r['Music'],
            'reasons'     => $reasons,
            'score'       => $r === null ? null : (float)$r['Score'],
            'titleScore'  => $r === null ? null : (float)$r['TitleScore'],
            'lyricsScore' => $r === null ? null : (float)$r['LyricsScore'],
            'other'       => [
                'songId' => $id, 'title' => (string)$o['Title'],
                'number' => $o['Number'] === null ? null : (int)$o['Number'], 'songbook' => (string)$o['SongbookAbbr'],
            ],
        ];
    };
    $kindOf = static fn(string $id, array $r): string => ihymns_sim_kind(
        (string)$r['Words'], ((string)$r['Sig'] ?: 'fuzzy') !== 'fuzzy', $sameTitle($id), (float)$r['Score']);

    /* Possible matches: strong stored pairs, never ones whose words differ. */
    $suggestions = [];
    $offered = [];
    foreach ($answers as $id => $r) {
        $id = (string)$id;
        if (count($suggestions) >= SONG_LINK_PANEL_LIMIT) { break; }
        if (!isset($others[$id]) || (float)$r['Score'] < SONG_LINK_PANEL_MIN_SCORE) { continue; }
        $kind = $kindOf($id, $r);
        if ($kind === 'differ') { continue; }
        $suggestions[] = $shape($id, $r, $kind);
        $offered[$id] = true;
    }

    /* Same title, not offered above: only what a person still has to look at. */
    $list = [];
    foreach ($others as $id => $r) {
        $id = (string)$id;
        if (isset($offered[$id]) || !$sameTitle($id)) { continue; }
        $answer = $answers[$id] ?? null;
        $kind = $answer === null ? 'check' : $kindOf($id, $answer);
        if ($kind === 'check' || $kind === 'differ') { $list[] = $shape($id, $answer, $kind); }
    }
    usort($list, static fn(array $a, array $b): int => [$a['kind'], -($a['score'] ?? 0), $a['other']['songId']]
        <=> [$b['kind'], -($b['score'] ?? 0), $b['other']['songId']]);   /* 'check' sorts before 'differ' */

    return ['suggestions' => $suggestions, 'sameTitle' => array_slice($list, 0, SONG_LINK_PANEL_LIMIT)];
}
