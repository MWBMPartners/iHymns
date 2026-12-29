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
 * Which songs' words may this viewer read, under content locking?
 *
 * ELI5: instead of asking song by song, work out once what this person may read, then use that answer for every
 * song (and inside the database query itself).
 *
 * DETAIL: returns null when nothing is held back (locking off on this copy of the site, a partner key that passes
 * locking, or a viewer and rules that hold back nothing), so callers keep exactly what they did before. Otherwise
 * an array: `level` = 'all' | 'pd' (public-domain words only) | 'none'; `only` = the only song ids allowed (when a
 * whole-catalogue rule refuses this viewer), else null; `except` = song ids refused by a special rule. No rule
 * lives here: the level is read off accessApplySong() (which also runs the strip-part rules of
 * gating_rules.php) and the special rules off checkContentAccess(). The number of queries depends on how many
 * different KINDS of special rule exist, never on how many songs match a search. Any error means nothing may be
 * read (fails CLOSED). The public-domain viewing rule is separate (pd_scope.php). Keys are upper-cased song ids.
 *
 * @param array|null        $user         the signed-in person (Id or id), or null for a signed-out visitor
 * @param list<string>|null $apiKeyScopes null = read the request's API key; [] = ignore keys (public previews)
 * @return array{level:string,only:?array<string,int>,except:array<string,int>}|null
 */
function songWordsScope(?array $user = null, ?string $presenceToken = null, string $platform = 'PWA', ?array $apiKeyScopes = null): ?array
{
    try {
        $db = getDbMysqli();
        /* Read strictly: an unreadable switch throws. */
        if (!in_array(ihymns_environment(), contentLockSitesStrict($db), true)) { return null; }
        $uid = (int)($user['Id'] ?? $user['id'] ?? 0);
        $uid = $uid > 0 ? $uid : null;
        $viewer = accessViewerContext($uid, $platform, $presenceToken, $apiKeyScopes);
        if (!empty($viewer['bypass'])) { return null; }

        /* The level: put a made-up song, once public domain and once not, through the song pipeline. */
        $reads = static function (bool $publicDomain) use ($viewer): bool {
            $out = accessApplySong([
                'id' => '', 'lyricsPublicDomain' => $publicDomain,
                'components' => [['type' => 'verse', 'number' => 1, 'lines' => ['x']]],
            ], $viewer);
            return empty($out['contentRestricted']) && !empty($out['components']);
        };
        $level = !$reads(true) ? 'none' : ($reads(false) ? 'all' : 'pd');

        /* The special rules: read them once, group songs that carry the same ones, ask once per group. */
        $perSong = [];
        $wholeCatalogue = false;
        try {
            $rules = $db->query("SELECT * FROM `tblContentRestrictions` WHERE `EntityType` = 'song'")->fetch_all(MYSQLI_ASSOC);
        } catch (\mysqli_sql_exception $e) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_check_failure.php';
            if (!accessCheckTableMissing($e)) { throw $e; }
            $rules = [];   /* never created: no rules (D-176) */
        }
        foreach ($rules as $rule) {
            $songId = strtoupper(trim((string)$rule['EntityId']));
            if ($songId === '*') { $wholeCatalogue = true; continue; }
            $perSong[$songId][] = implode("\x1f", array_map(static fn($k) => (string)($rule[$k] ?? ''),
                ['RestrictionType', 'TargetType', 'TargetId', 'Effect', 'Priority', 'AppliesToAction']));
        }
        $groups = [];
        foreach ($perSong as $songId => $songRules) {
            sort($songRules);
            $groups[implode("\x1e", $songRules)][] = (string)$songId;
        }
        $may = static fn(string $id): bool
            => !empty(checkContentAccess('song', $id, $uid, $platform, $presenceToken)['allowed']);
        /* '' carries no rule of its own, so it answers for every song a whole-catalogue rule alone covers. */
        $others = !$wholeCatalogue || $may('');
        $listed = [];
        foreach ($groups as $ids) {
            if ($may($ids[0]) !== $others) { $listed = array_merge($listed, $ids); }
        }
        $only   = $others ? null : array_flip($listed);
        $except = $others ? array_flip($listed) : [];

        if ($level === 'all' && $only === null && $except === []) { return null; }
        return ['level' => $level, 'only' => $only, 'except' => $except];
    } catch (\Throwable $e) {
        error_log('[public_preview] check failed, treating words as locked: ' . $e->getMessage());
        return ['level' => 'none', 'only' => null, 'except' => []];
    }
}

/** May this song's words be read under $scope? The song needs `id` and `lyricsPublicDomain` (missing = not PD). */
function songWordsScopeAllows(?array $scope, array $song): bool
{
    if ($scope === null) { return true; }
    $id = strtoupper((string)($song['id'] ?? ''));
    return $id !== ''
        && $scope['level'] !== 'none'
        && ($scope['level'] === 'all' || !empty($song['lyricsPublicDomain']))
        && ($scope['only'] === null || isset($scope['only'][$id]))
        && !isset($scope['except'][$id]);
}

/**
 * The same answer as an SQL condition on `tblSongs`, with its bound values. The SQL text is built only from
 * constants and `?` marks; song ids are always bound (rule #5).
 *
 * @param string $prefix '' or a table alias with its dot, e.g. 's.'
 * @return array{0:string,1:string,2:list<string>} condition, bind types, bind values
 */
function songWordsScopeSql(array $scope, string $prefix = ''): array
{
    if ($scope['level'] === 'none' || $scope['only'] === []) { return ['(0 = 1)', '', []]; }
    $parts  = ['1 = 1'];
    $params = [];
    if ($scope['level'] === 'pd') { $parts[] = "{$prefix}`LyricsPublicDomain` = 1"; }
    foreach (['IN' => $scope['only'] ?? [], 'NOT IN' => $scope['except']] as $operator => $ids) {
        if ($ids === []) { continue; }
        $parts[] = "{$prefix}`SongId` {$operator} (" . implode(',', array_fill(0, count($ids), '?')) . ')';
        $params  = array_merge($params, array_map('strval', array_keys($ids)));
    }
    return ['(' . implode(' AND ', $parts) . ')', str_repeat('s', count($params)), $params];
}

/**
 * May a signed-out visitor read this song's words? Both rules: public-domain viewing, then content locking.
 * The song needs `id` and `lyricsPublicDomain`. An API key on the request never counts. Any error means no.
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
        return songWordsScopeAllows(songWordsScope(null, null, 'PWA', []), $song);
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
