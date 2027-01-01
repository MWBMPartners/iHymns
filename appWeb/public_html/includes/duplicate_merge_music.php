<?php

declare(strict_types=1);

/**
 * iHymns — what a merge would put under the kept song's MUSIC public-domain confirmation (#2508, D-236)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: when a person has said a song's music is free for everyone, and a merge is
 * about to add recordings, sheet music or chords to it, somebody has to say whether
 * those are free too. This file lists what is arriving.
 *
 * DETAILED: arriving = every tblSongMedia row of the song being removed, and the
 * chords on lines that move with the words (duplicateMergeWordsPlan()'s `move`) or
 * onto the kept lines (`chordsFrom`, D-237).
 * Each item has a `key`, so a "yes" covers only what the person was shown: a new
 * file, or changed chords, has a key they never saw. Changes nothing. Call it
 * inside the merge's transaction for the decision; outside it only as a preview.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'duplicate_merge_words.php';   /* the plan, and pd_confirm.php */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_media_visibility.php';

/** Has a person confirmed this song's music as public domain? */
function duplicateMergeMusicConfirmed(\mysqli $db, string $songId): bool
{
    if (!pdConfirmColsReady($db)) { return false; }
    /* @deleted-visible: @disabled-visible: the merge's own kept song, already checked (#1694). */
    $st = $db->prepare('SELECT 1 FROM `tblSongs` WHERE `SongId` = ? AND `MusicPdConfirmedAt` IS NOT NULL FOR UPDATE');
    $st->bind_param('s', $songId);
    $st->execute();
    $yes = $st->get_result()->fetch_row() !== null;
    $st->close();
    return $yes;
}

/**
 * @param array{move:list<int>,chordsFrom:int} $plan from duplicateMergeWordsPlan()
 * @return list<array{key:string,label:string}> files and chords that would reach the kept song
 */
function duplicateMergeArriving(\mysqli $db, string $duplicate, array $plan): array
{
    $out = [];
    if (duplicateMergeTableExists($db, 'tblSongMedia')) {
        /* A curator's list, so admin-only files are listed too (and marked): they can be published later. */
        $st = $db->prepare('SELECT `Id`, `Kind`, `FileName`' . songMediaVisibilitySelectFragment($db)
            . ' FROM `tblSongMedia` WHERE `SongId` = ? ORDER BY `Id` FOR UPDATE');
        $st->bind_param('s', $duplicate);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $f) {
            $kind = ucfirst(str_replace('-', ' ', (string)$f['Kind']));
            $hidden = ($f['Visibility'] ?? 'public') === 'public' ? '' : ' (admins only at present)';
            $out[] = ['key' => 'file:' . (int)$f['Id'], 'label' => "{$kind}: {$f['FileName']}{$hidden}"];
        }
        $st->close();
    }
    $st = $db->prepare('SELECT `ChordsJson` FROM `tblLyricLines` WHERE `LyricsId` = ? ORDER BY `SortOrder`, `Id` FOR UPDATE');
    foreach (array_filter(array_merge($plan['move'], [$plan['chordsFrom']])) as $lyricsId) {
        $lyricsId = (int)$lyricsId;
        $st->bind_param('i', $lyricsId);
        $st->execute();
        $chords = [];
        foreach ($st->get_result()->fetch_all(MYSQLI_NUM) as [$json]) {
            if (($cell = duplicateMergeChordCell($json)) !== null) { $chords[] = $cell; }
        }
        if ($chords !== []) {
            $n = count($chords);
            $out[] = [
                'key'   => "chords:{$lyricsId}:" . substr(sha1(implode("\n", $chords)), 0, 12),
                'label' => "Chords on {$n} " . ($n === 1 ? 'line' : 'lines'),
            ];
        }
    }
    $st->close();
    return $out;
}

/**
 * What the merge screen asks about before it merges.
 *
 * `removedMusicConfirmed`: the song being removed had its music confirmed too.
 *
 * @return array{musicConfirmed:bool, arriving:list<array{key:string,label:string}>, removedMusicConfirmed?:bool}
 */
function duplicateMergeArrivingPreview(\mysqli $db, string $survivor, string $duplicate): array
{
    if ($survivor === $duplicate || !duplicateMergeMusicConfirmed($db, $survivor)) {
        return ['musicConfirmed' => false, 'arriving' => []];
    }
    return ['musicConfirmed' => true,
        'removedMusicConfirmed' => duplicateMergeMusicConfirmed($db, $duplicate),
        'arriving' => duplicateMergeArriving($db, $duplicate, duplicateMergeWordsPlan($db, $survivor, $duplicate))];
}
