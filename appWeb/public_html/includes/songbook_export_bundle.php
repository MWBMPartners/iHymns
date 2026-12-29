<?php

declare(strict_types=1);

/**
 * iHymns — one songbook's songs for an EDITOR export (moved from manage/editor/api.php, #1601 D)
 *
 * ELI5: fetch every song of one songbook, plus the songbook's own details.
 *
 * Detail: both editor APIs use this, so their exports cannot drift. It is the
 * STAFF view (disabled songbooks included, #1765) and is not the public
 * /api?action=songbook_export, which applies viewer gating.
 *
 * @pd-scope-exempt-file: staff export; curators export every song (#2280).
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'SongData.php';

/** @return array{songs:array, songbook:?array} */
function editorSongbookExportBundle(string $abbr): array
{
    $songData = SongData::forAdmin();
    $songs = $songData->getSongs($abbr);
    $songbook = null;
    foreach ($songData->getSongbooks() as $b) {
        $bid = strtoupper((string)($b['id'] ?? $b['abbreviation'] ?? ''));
        if ($bid === strtoupper($abbr)) { $songbook = $b; break; }
    }
    return ['songs' => $songs, 'songbook' => $songbook];
}
