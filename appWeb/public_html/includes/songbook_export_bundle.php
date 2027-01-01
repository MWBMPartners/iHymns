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
 * Reading is not exporting (#2439, D-149): only admins may export every song. Every export built
 * from these songs, for anybody else, passes them through editorExportAllowedPages() below.
 *
 * @pd-scope-exempt-file: staff reader; who may have each song is decided by editorExportAllowedPages() (#2439).
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'export_scope.php';   /* exportAttachSongKeys() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'SongData.php';

require_once __DIR__ . DIRECTORY_SEPARATOR . 'php_limits.php';

/** Songs read at a time. */
const EDITOR_EXPORT_PAGE_SIZE = 200;

/** The songbook's own record, or null. */
function editorSongbookRecord(string $abbr): ?array
{
    foreach (SongData::forAdmin()->getSongbooks() as $b) {
        $bid = strtoupper((string)($b['id'] ?? $b['abbreviation'] ?? ''));
        if ($bid === strtoupper($abbr)) { return $b; }
    }
    return null;
}

/**
 * The book's songs, a page at a time, so the whole book is never held as PHP arrays.
 * The book's song IDs are read once, in order, and the pages are taken from that list,
 * so a song added or deleted by someone else part way through cannot make another be
 * skipped or repeated. (Deliberately not one long transaction: the reads behind a song
 * swallow some errors, which is only safe outside a transaction.)
 *
 * @return Generator<int,array<int,array>>
 */
function editorSongbookSongPages(string $abbr): Generator
{
    $songData = SongData::forAdmin();
    foreach (array_chunk($songData->getSongIdsInBookOrder($abbr), EDITOR_EXPORT_PAGE_SIZE) as $ids) {
        $page = $songData->getSongsPage($abbr, $ids);
        if ($page !== []) { yield exportAttachSongKeys(getDbMysqli(), $page); }
        unset($page);
    }
}

/**
 * Whose export is this? null = nothing to check: an admin, or the export rule is not on for this site
 * (the file then holds what it always held). Anything else is checked, song by song.
 *
 * @param array|null $user the signed-in staff member (id/role or Id/Role)
 */
function editorExportViewer(?array $user): ?array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'export_scope.php';
    $who = exportViewer($user, 'PWA', pdScopeRequestPresenceToken());
    return in_array($who['basis'], ['off', 'admin'], true) ? null : $who;
}

/**
 * The pages of songs this person may export. What is left out is added to $leftOut
 * ({id, reason word}, the shape exportPartition() gives). A check that fails leaves songs out.
 *
 * @param iterable<array<int,array>> $pages full songs, a page at a time
 * @return Generator<int,array<int,array>>
 */
function editorExportAllowedPages(iterable $pages, ?array $viewer, array &$leftOut, array &$wordsOnly = []): Generator
{
    foreach ($pages as $page) {
        if ($viewer !== null) {
            $checked = exportPartition(getDbMysqli(), $page, $viewer, $wordsOnly);
            foreach ($checked['leftOut']['songs'] as $one) { $leftOut[] = $one; }
            $page = $checked['songs'];
        }
        if ($page !== []) { yield $page; }
    }
}

/** Parts an editor's own copy holds that a plain song record does not: read so the check can name them. */
const EDITOR_EXPORT_SCREEN_BLOCKS = ['translations', 'annotations', 'vocalParts'];

/**
 * The songs for these ids for a checked person, and which parts of each were taken off.
 *
 * The editors build some files from their own copy of a song (it may hold unsaved edits), so leaving a part
 * out of the song sent back is not enough: `restricted` names every part the check removed, emptied or trimmed
 * (`translations`, `components.chords`, ...), by the id that was asked for (#2439).
 *
 * @param list<string> $ids
 * @return array{songs:list<array>,restricted:array<string,list<string>>}
 */
function editorExportCheckedSongs(\SongData $songData, \mysqli $db, array $ids, array $viewer, array &$leftOut, array &$wordsOnly): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'export_scope.php';
    $key    = static fn(array $s): string => (string)($s['redirectedFrom'] ?? $s['id'] ?? '');
    $loaded = exportLoadSongs($songData, $db, $ids, implode(',', EDITOR_EXPORT_SCREEN_BLOCKS));
    $before = [];
    foreach ($loaded as $i => $song) {
        if (!empty($song['exportMissing']) || !empty($song['exportUnreadable'])) { continue; }
        /* A song with none still gets the empty list, so taking the part away can be seen. */
        foreach (EDITOR_EXPORT_SCREEN_BLOCKS as $k) { $loaded[$i][$k] = $song[$k] ?? []; }
        $before[$key($loaded[$i])] = $loaded[$i];
    }
    $songs      = [];
    $restricted = [];
    foreach (editorExportAllowedPages([$loaded], $viewer, $leftOut, $wordsOnly) as $page) {
        foreach ($page as $song) {
            $removed = editorExportRemovedParts($before[$key($song)] ?? [], $song);
            if ($removed !== []) { $restricted[$key($song)] = $removed; }
            foreach (EDITOR_EXPORT_SCREEN_BLOCKS as $k) { unset($song[$k]); }
            $songs[] = $song;
        }
    }
    return ['songs' => $songs, 'restricted' => $restricted];
}

/**
 * The songs for the Song Editor's "Every detail" download (#1601, D-174).
 *
 * ELI5: the same songs as any other export, but each one carries everything we hold about it.
 *
 * Every optional block of a full song reply is read BEFORE the export check, so the check can take parts off
 * (line translations and notes, music for a words-only song) exactly as it does elsewhere. The per-line
 * translations share a name with the whole-song translation list, and the check only knows that name, so they
 * go through the check under it and are moved to `lineTranslations` / `lineAnnotations` afterwards (the names
 * the old editor's file used). If the check removed them, neither is put back.
 *
 * @param list<string> $ids
 * @param array|null   $viewer from editorExportViewer(); null = nothing to check
 * @return list<array>
 */
function editorExportDetailSongs(\SongData $songData, \mysqli $db, array $ids, ?array $viewer, array &$leftOut, array &$wordsOnly): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'export_scope.php';
    $key    = static fn(array $s): string => (string)($s['redirectedFrom'] ?? $s['id'] ?? '');
    $whole  = [];
    $loaded = [];
    foreach (exportLoadSongs($songData, $db, $ids) as $song) {
        if (!empty($song['exportMissing']))    { $leftOut[] = ['id' => $song['id'], 'reason' => 'not_available']; continue; }
        if (!empty($song['exportUnreadable'])) { $leftOut[] = ['id' => $song['id'], 'reason' => 'check_failed']; continue; }
        $whole[$key($song)] = $song['translations'] ?? [];
        $extras = $songData->getSongDetailExtras((string)$song['id'], \SongData::songDetailIncludeBlocks());
        $loaded[] = array_merge($song, ['translations' => [], 'annotations' => [], 'vocalParts' => []], $extras);
    }
    $songs = [];
    foreach (editorExportAllowedPages([$loaded], $viewer, $leftOut, $wordsOnly) as $page) {
        foreach ($page as $song) {
            foreach (['translations' => 'lineTranslations', 'annotations' => 'lineAnnotations'] as $from => $to) {
                if (!array_key_exists($from, $song)) { continue; }
                $song[$to] = $song[$from];
                unset($song[$from]);
                if ($from === 'translations') { $song['translations'] = $whole[$key($song)]; }
            }
            $songs[] = $song;
        }
    }
    return $songs;
}

/** PURE: the parts of $before that $after no longer holds as they were. Added keys do not count. */
function editorExportRemovedParts(array $before, array $after): array
{
    $removed = [];
    foreach ($before as $k => $v) {
        if ($k !== 'components') {
            if (!array_key_exists($k, $after) || $after[$k] !== $v) { $removed[] = (string)$k; }
            continue;
        }
        $now = $after['components'] ?? null;
        if (!is_array($now) || !is_array($v) || count($now) !== count($v)) { $removed[] = 'components'; continue; }
        foreach ($v as $i => $c) {
            foreach (is_array($c) ? $c : [] as $part => $value) {
                if ($value !== null && ($now[$i][$part] ?? null) !== $value) { $removed['components.' . $part] = 'components.' . $part; }
            }
        }
    }
    return array_values($removed);
}

/**
 * The songs of a Collection (#2570), 50 at a time, as they are read for any export. A song that has gone
 * or cannot be read is left out and added to $leftOut, so no place-holder ever reaches a file (an admin's
 * songs are not checked any further, so this is their only filter).
 *
 * @param list<string> $ids in the order the file should hold them
 * @return Generator<int,array<int,array>>
 */
function editorCollectionSongPages(array $ids, array &$leftOut): Generator
{
    $songData = SongData::forAdmin();
    foreach (array_chunk($ids, EXPORT_MAX_SONGS_PER_REQUEST) as $chunk) {
        $page = [];
        foreach (exportLoadSongs($songData, getDbMysqli(), $chunk) as $song) {
            if (!empty($song['exportMissing']))        { $leftOut[] = ['id' => $song['id'], 'reason' => 'not_available']; }
            elseif (!empty($song['exportUnreadable'])) { $leftOut[] = ['id' => $song['id'], 'reason' => 'check_failed']; }
            else                                       { $page[] = $song; }
        }
        if ($page !== []) { yield $page; }
    }
}

/** `leftOut` in the shape every export reply uses. */
function editorExportLeftOut(array $leftOut): array
{
    return ['count' => count($leftOut), 'songs' => $leftOut];
}

/**
 * Can this request get the memory to export the book? Running out is a fatal error
 * that leaves an empty reply, so it is checked before any song is read.
 *
 * @return array{status:int,error:string}|null  null = carry on.
 */
function editorSongbookExportProblem(string $abbr): ?array
{
    $db = getDbMysqli();
    /* Only a size estimate for a staff export; no song text is read here.
       @deleted-visible: counting deleted songs too only asks for a little more memory.
       @disabled-visible: staff export, so a disabled songbook is exported like any other.
       @lyrics-version-exempt: the line count is per song's own 'ihymns' lines, for the whole
       book at once; a per-song resolver call would be one query per song for an estimate. */
    $stmt = $db->prepare('SELECT COUNT(*) FROM tblSongs WHERE SongbookAbbr = ?');
    $stmt->bind_param('s', $abbr);
    $stmt->execute();
    $songs = (int)$stmt->get_result()->fetch_row()[0];
    $stmt->close();
    try {
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM tblSongs s
               JOIN tblLyrics ly ON ly.SongId = s.SongId AND ly.Source = 'ihymns'
               JOIN tblLyricLines ll ON ll.LyricsId = ly.Id
              WHERE s.SongbookAbbr = ?"
        );
        $stmt->bind_param('s', $abbr);
        $stmt->execute();
        $lines = (int)$stmt->get_result()->fetch_row()[0];
        $stmt->close();
    } catch (\Throwable $e) {
        $lines = $songs * 40;   /* no line table on this install: assume long songs */
    }
    if (phpEnsureMemoryFor(editorSongbookExportMemoryNeeded($songs, $lines))) {
        if (function_exists('set_time_limit')) { @set_time_limit(300); }
        return null;
    }
    return ['status' => 413, 'error' => 'This server does not have enough memory to export the ' . $songs . ' songs of ' . $abbr
        . ' in one file, so nothing was exported. Ask whoever runs the server to raise the PHP memory limit.'];
}

/**
 * Extra memory an export of this many songs and lyric lines may need: a fixed part,
 * the JSON text being built (per song and per line), and one page of songs as arrays.
 * Measured with a generated book of 3,517 songs and 87,925 lines with chords.
 */
function editorSongbookExportMemoryNeeded(int $songs, int $lines): int
{
    $perSong = $songs > 0 ? $lines / $songs : 0;
    $page = min($songs, EDITOR_EXPORT_PAGE_SIZE) * (8000 + $perSong * 1600);
    return (int)ceil(8 * 1024 * 1024 + $songs * 2000 + $lines * 250 + $page);
}

/** One value as JSON; throws rather than writing an empty reply. */
function editorExportJson(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

/**
 * The reply of songbook_export, {"songs":[…],"songbook":…}, as pieces to echo in turn.
 * When the songs were checked ($viewer), the reply also says what was left out (`leftOut`).
 * Each song is encoded once; the pieces are never joined into a second copy.
 *
 * @return string[]
 */
function editorSongbookExportParts(string $abbr, bool $withOk = false, ?array $viewer = null): array
{
    $songs = '';
    $leftOut = [];
    foreach (editorExportAllowedPages(editorSongbookSongPages($abbr), $viewer, $leftOut) as $page) {
        foreach ($page as $song) {
            $songs .= ($songs === '' ? '' : ',') . editorExportJson($song);
        }
        unset($page, $song);
    }
    $tail = $viewer === null ? '' : ',"leftOut":' . editorExportJson(editorExportLeftOut($leftOut));
    return [($withOk ? '{"ok":true,' : '{') . '"songs":[', $songs, '],"songbook":' . editorExportJson(editorSongbookRecord($abbr)) . $tail . '}'];
}
