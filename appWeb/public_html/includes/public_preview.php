<?php

declare(strict_types=1);

/**
 * iHymns — the words a public preview may quote
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the page's share description and the share picture show the first few words of a song. Those tags
 * are read by anyone (and by social-media robots), so they may only quote words a signed-out visitor could
 * read on the song page.
 *
 * WHY HERE: this file holds no rule of its own. It asks the public-domain core (pd_scope.php) and the same
 * content-locking pipeline the song page and the API use (content_access.php, access_resolver.php), always
 * as a signed-out visitor with no service presence. Any error returns no words (fails CLOSED).
 *
 * @see tests/php/test-public-preview.php
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'maintenance.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'pd_scope.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'content_lock_sites.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'content_access.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_context.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_resolver.php';

/**
 * May this viewer read this song's words, under content locking? Returns null when locking is off on this copy
 * of the site (nothing to check), otherwise a test to run on each song. The viewer is worked out once. A song
 * may be a full record or a search row: it needs `id` and `lyricsPublicDomain` (missing counts as NOT public
 * domain). Any error means no (fails CLOSED). The public-domain viewing rule is separate (pd_scope.php).
 *
 * @param array|null $user the signed-in person (Id or id), or null for a signed-out visitor
 * @return (\Closure(array):bool)|null
 */
function songWordsJudge(?array $user = null, ?string $presenceToken = null): ?\Closure
{
    try {
        $db = getDbMysqli();
        /* Read strictly: an unreadable switch throws. */
        if (!in_array(ihymns_environment(), contentLockSitesStrict($db), true)) { return null; }
        $uid = (int)($user['Id'] ?? $user['id'] ?? 0);
        $uid = $uid > 0 ? $uid : null;
        $viewer = accessViewerContext($uid, 'PWA', $presenceToken);
        if (!empty($viewer['bypass'])) { return null; }
    } catch (\Throwable $e) {
        error_log('[public_preview] check failed, treating words as locked: ' . $e->getMessage());
        return static fn(array $song): bool => false;
    }
    $seen = [];
    return static function (array $song) use ($uid, $presenceToken, $viewer, &$seen): bool {
        try {
            $id = (string)($song['id'] ?? '');
            if ($id === '') { return false; }
            if (!isset($seen[$id])) {
                $song += ['lyricsPublicDomain' => false];
                $seen[$id] = !empty(checkContentAccess('song', $id, $uid, 'PWA', $presenceToken)['allowed'])
                    && empty(accessApplySong($song, $viewer)['contentRestricted']);
            }
            return $seen[$id];
        } catch (\Throwable $e) {
            error_log('[public_preview] check failed, treating words as locked: ' . $e->getMessage());
            return false;
        }
    };
}

/**
 * May a signed-out visitor read this song's words? Both rules: public-domain viewing, then content locking.
 * The song needs `id` and `lyricsPublicDomain`. Any error means no.
 */
function songPublicWordsAllowed(array $song): bool
{
    try {
        $id = (string)($song['id'] ?? '');
        if ($id === '') { return false; }
        /* Public-domain viewing rule, asked as a signed-out visitor. */
        if (pdScopeRuleOn() && pdScopeViewerState(null, null) === 'restricted'
            && !pdScopeSongFacts(getDbMysqli(), $id)['lyrics']) {
            return false;
        }
        $judge = songWordsJudge();
        return $judge === null || $judge($song);
    } catch (\Throwable $e) {
        error_log('[public_preview] check failed, quoting no words: ' . $e->getMessage());
        return false;
    }
}

/**
 * The first $max lines of the song's first section, or [] when a signed-out visitor may not read them.
 *
 * @param array $song a song as SongData::getSongById() returns it
 * @return list<string>
 */
function songPublicPreviewLines(array $song, int $max): array
{
    if (!songPublicWordsAllowed($song)) { return []; }
    $lines = $song['components'][0]['lines'] ?? [];
    return is_array($lines) ? array_slice(array_values(array_map('strval', $lines)), 0, max(0, $max)) : [];
}
