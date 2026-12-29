<?php

declare(strict_types=1);

/**
 * iHymns — the ONE builder for a full song reply (#2416 step S2)
 *
 * `api.php?action=song_detail` and the new `offline_songs` batch both hand a
 * reader a full song. They must hand over the SAME song for the same reader, so
 * the steps that turn a stored song into a reply live here once:
 *   1. optional extra blocks (`include=`), 2. the content-gating pass (which also
 *   carries the public-domain rule and the "may save offline" ability).
 * Moved out of the song_detail case with an unchanged result.
 */

/**
 * The service-mode presence token, read only while content gating is on
 * (#1358). Off => null, so the off-path is byte-identical.
 */
function songDetailPresenceToken(): ?string
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'content_lock_sites.php'; /* contentLockEnabledHere() — #2419 */
    if (contentLockEnabledHere()
        && isset($_COOKIE['ihymns_sf_presence_token'])
        && preg_match('/^[A-Za-z0-9_\-]{43}$/', (string)$_COOKIE['ihymns_sf_presence_token'])) {
        return (string)$_COOKIE['ihymns_sf_presence_token'];
    }
    return null;
}

/**
 * Add the optional `include=` blocks a caller asked for (unknown names are ignored). Shared with `song_export`.
 */
function songDetailAddIncludes(\SongData $songData, array $song, string $songId, string $includeRaw): array
{
    if ($includeRaw !== '') {
        $requested = array_filter(array_map('trim', explode(',', $includeRaw)));
        $allowed   = array_values(array_intersect($requested, \SongData::songDetailIncludeBlocks()));
        if ($allowed !== []) {
            $extras = $songData->getSongDetailExtras((string)($song['id'] ?? $songId), $allowed);
            foreach ($extras as $blockKey => $blockVal) {
                $song[$blockKey] = $blockVal;
            }
        }
    }
    return $song;
}

/**
 * Turn a stored song into the reply a given reader may have.
 *
 * @param SongData    $songData   the song reader
 * @param array       $song       the song as read (already visibility- and scope-filtered by SongData)
 * @param string      $songId     the id the caller asked for (fallback for extras)
 * @param string      $includeRaw the raw `include=` value ('' for none)
 * @param int|null    $userId     the signed-in reader, if any
 * @param string      $platform   the `platform=` value
 * @param string|null $presence   service-mode presence token, if any
 */
function songDetailBuildForReader(
    \SongData $songData,
    array $song,
    string $songId,
    string $includeRaw,
    ?int $userId,
    string $platform,
    ?string $presence
): array {
    $song = songDetailAddIncludes($songData, $song, $songId, $includeRaw);
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'content_gating.php';
    $built = contentGatingApply($song, $userId, $platform, $presence);
    /* #2418 — which parts of this song are protected from screenshots, from the confirmed public-domain facts
       (words and music separately). A fact about the SONG, never about the reader, so it is safe in shared copies.
       Sent whether or not the public-domain rule is on; an error counts as protected. Older apps ignore the key.
       The batch (`offline_songs`) primes the facts in one query first (captureSongFlagsPrime). */
    $capId = (string)($built['id'] ?? $song['id'] ?? $songId);
    if ($capId !== '' && is_array($built)) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'capture_protection.php';
        try {
            $built['captureProtection'] = captureSongFlag(getDbMysqli(), $capId);
        } catch (\Throwable $e) {
            /* @lock-check-ignore: fails closed: the song is marked protected. */
            $built['captureProtection'] = ['words' => true, 'music' => true];
        }
    }
    return $built;
}
