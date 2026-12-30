<?php

declare(strict_types=1);

/**
 * iHymns - which songs may go into an export or a printout (#2439)
 * ============================================================================
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * A file or printout may only hold songs the person is allowed to have. This is the ONE place that decides it:
 * exportViewer() works out WHY a person may export (or that they have no reason at all), and exportPartition()
 * splits a list of songs into "goes in" and "left out, and why".
 *
 * Decisions: D-146 to D-153 (docs/decisions/).
 *
 * This file holds NO licence, membership level or public-domain logic of its own. It asks the functions that
 * already answer those questions (pd_scope.php, ccli_validator.php, licences.php, content_access.php,
 * access_resolver.php). It names no membership level except 'public', which means "signed out".
 *
 * RULES
 *   - Admins and global admins are exempt, recognised by ROLE, never by a permission (D-149).
 *   - A level that may view copyrighted songs may export them, licence or not (D-147).
 *   - A licence that covers lyrics, the person's own or their organisation's, is enough.
 *   - Being at a live church service does NOT count.
 *   - Anyone else gets public-domain songs only; words confirmed but not music = words without music.
 *   - An export never holds more than the person may view: the public-domain viewing rule and the special
 *     rules still apply. Where content locking is on and the screen would blank a song's words, the song is left
 *     out (admins and partner keys excepted).
 *   - A song that is not allowed is REMOVED, never sent with blank words.
 *   - Any error leaves the song out. This fails CLOSED.
 *   - With the site's export switch off (includes/export_settings.php), an export holds what it held before this
 *     rule existed: what the viewing rules give.
 *
 * Give this file the FULL song as read from the database, not a copy already trimmed for viewing: admins and partner
 * keys would otherwise get blank words.
 *
 * @see tests/php/test-export-scope-core.php
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'maintenance.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'pd_scope.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'export_settings.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'ccli_validator.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'licences.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'content_lock_sites.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'content_gating.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'content_access.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_context.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_resolver.php';

/** The reason words a left-out song carries. Clients act on these words, never on a sentence (rule #35). */
const EXPORT_LEFT_OUT_REASONS = ['not_licensed', 'special_rule', 'not_available', 'check_failed'];

/** The reply fields the viewing rules control that an export also follows (attached files and saving offline). */
const EXPORT_VIEWING_MEDIA_KEYS = ['media', 'hasAudio', 'hasSheetMusic', 'offlineAllowed'];

/**
 * Why may this person export? The first reason that applies, or 'none'.
 *
 * @param array|null $user the signed-in person (Id/Role or id/role), or null when signed out
 * @return array{basis:string,userId:?int,platform:string,presenceToken:?string,pdBasis:string}
 *         basis: 'off' (the export switch is off) | 'admin' | 'key' | 'level' | 'licence' | 'none'
 */
function exportViewer(?array $user, string $platform = 'PWA', ?string $presenceToken = null): array
{
    $id  = (int)($user['Id'] ?? $user['id'] ?? 0);
    $uid = $id > 0 ? $id : null;
    $who = [
        'basis'         => 'none',
        'userId'        => $uid,
        'platform'      => $platform,
        'presenceToken' => $presenceToken,
        'pdBasis'       => 'confirmed',
    ];
    try {
        $db = getDbMysqli();
        if (!exportRuleOnHere($db)) {
            $who['basis'] = 'off';
            return $who;
        }
        $who['pdBasis'] = exportPdBasisFor($db, $uid);
        $who['basis'] = _exportViewerBasis($uid, (string)($user['Role'] ?? $user['role'] ?? ''));
    } catch (\Throwable $e) {
        error_log('[export_scope] could not work out the reason to export, treating as none: ' . $e->getMessage());
    }
    return $who;
}

/** The order of the reasons. Throws are the caller's 'none'. */
function _exportViewerBasis(?int $uid, string $role): string
{
    if ($uid !== null) {
        if (!function_exists('hasRole')) {
            require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'manage' . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';
        }
        if (hasRole($role, 'admin')) { return 'admin'; }
    }
    if (pdScopeRequestHasGatedKey()) { return 'key'; }

    $tier = $uid === null ? 'public' : resolveEffectiveTier($uid);
    if ($tier === '') { $tier = 'public'; }
    /* Both checks are needed: the first reads the live level and fails closed but knows nothing about "needs a CCLI
       number"; the second honours that but falls back to a built-in table on an error. */
    if (pdScopeTierAllowsCopyrighted($tier)
        && !empty(checkTierAccess($tier, 'view_copyrighted', userHasValidCcli($uid))['allowed'])) {
        return 'level';
    }
    return pdScopeUserLicenceCoversLyrics($uid) ? 'licence' : 'none';
}

/** A place-holder for a song the reader did not return (unknown or hidden), so it is reported without saying which. */
function exportMissingSong(string $id): array
{
    return ['id' => $id, 'exportMissing' => true];
}

/** A place-holder for a song that could not be read. */
function exportUnreadableSong(string $id): array
{
    return ['id' => $id, 'exportUnreadable' => true];
}

/**
 * Add each song's written key (`songKey`), its tune's metre (`tuneMeter`), its songbook's
 * highest number (`songbookMaxNumber`) and the songbook details the ProPresenter Album tags
 * read (`songbookDisplayAbbr`, `songbookPublisher`, `songbookYear`) for an export file. Export reads only. Run BEFORE
 * exportPartition(), which takes the key and metre off a song whose words only may be had
 * (they are music).
 */
function exportAttachSongKeys(\mysqli $db, array $songs): array
{
    $ids = [];
    foreach ($songs as $s) {
        if (isset($s['id']) && empty($s['exportMissing']) && empty($s['exportUnreadable'])) { $ids[] = (string)$s['id']; }
    }
    if ($ids === []) { return $songs; }
    try {
        $max = \SongData::songbookMaxNumbers($db, array_map(static fn($s) => (string)($s['songbook'] ?? ''), $songs));
        foreach ($songs as $i => $s) {
            if (empty($s['exportMissing']) && empty($s['exportUnreadable']) && isset($max[(string)($s['songbook'] ?? '')])) {
                $songs[$i]['songbookMaxNumber'] = $max[(string)$s['songbook']];
            }
        }
    } catch (\Throwable $e) {
        error_log('[exportAttachSongKeys] ' . $e->getMessage());   /* names fall back to the caller's width */
    }
    try {
        $books = \SongData::songbookExportDetails($db, array_map(static fn($s) => (string)($s['songbook'] ?? ''), $songs));
        foreach ($songs as $i => $s) {
            if (empty($s['exportMissing']) && empty($s['exportUnreadable'])) {
                $songs[$i] += $books[(string)($s['songbook'] ?? '')] ?? [];
            }
        }
    } catch (\Throwable $e) {
        error_log('[exportAttachSongKeys] ' . $e->getMessage());   /* those Album tags write nothing */
    }
    try {
        /* @deleted-visible: adds a detail to songs already read and allowed; returns no song of its own.
           @disabled-visible: same reason. */
        $stmt = $db->prepare('SELECT s.`SongId`, t.`MeterCode` FROM `tblSongs` s JOIN `tblTunes` t ON t.`Id` = s.`TuneId`'
            . ' WHERE s.`SongId` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->bind_param(str_repeat('s', count($ids)), ...$ids);
        $stmt->execute();
        $res = $stmt->get_result();
        $metres = [];
        while ($row = $res->fetch_assoc()) { $metres[(string)$row['SongId']] = (string)$row['MeterCode']; }
        $stmt->close();
        foreach ($songs as $i => $s) {
            if (isset($s['id']) && empty($s['exportMissing']) && empty($s['exportUnreadable'])
                && ($metres[(string)$s['id']] ?? '') !== '') { $songs[$i]['tuneMeter'] = $metres[(string)$s['id']]; }
        }
    } catch (\Throwable $e) {
        error_log('[exportAttachSongKeys] ' . $e->getMessage());   /* no tune registry: songs go without a metre */
    }
    $keys = [];
    try {
        $stmt = $db->prepare('SELECT `SongId`, `OriginalKey` FROM `tblSongKeys` WHERE `SongId` IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->bind_param(str_repeat('s', count($ids)), ...$ids);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) { $keys[(string)$row['SongId']] = (string)$row['OriginalKey']; }
        $stmt->close();
    } catch (\Throwable $e) {
        error_log('[exportAttachSongKeys] ' . $e->getMessage());   /* no key table: songs go without one */
        return $songs;
    }
    foreach ($songs as $i => $s) {
        if (isset($s['id']) && empty($s['exportMissing']) && empty($s['exportUnreadable'])) {
            if (($keys[(string)$s['id']] ?? '') !== '') { $songs[$i]['songKey'] = $keys[(string)$s['id']]; }
        }
    }
    return $songs;
}

/** The most songs one `song_export` request may name. */
const EXPORT_MAX_SONGS_PER_REQUEST = 50;

/**
 * Read the FULL songs an export names, in order, with the optional `include=` blocks. A moved song is followed to its
 * new id (and remembers the old one); an unknown or hidden song, or one that cannot be read, becomes a place-holder.
 * Feed the result straight to exportPartition(). Changes nothing.
 *
 * @param list<string> $ids
 */
function exportLoadSongs(\SongData $songData, \mysqli $db, array $ids, string $includeRaw = ''): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_detail_build.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_redirects.php';
    $read = [];
    $out  = [];
    foreach ($ids as $id) {
        $id = (string)$id;
        if (!isset($read[$id])) {
            try {
                $song = $songData->getSongById($id);
                if ($song === null) {
                    $moved = songRedirectResolve($db, $id);
                    if ($moved['redirected'] && $moved['target'] !== null) {
                        $song = $songData->getSongById((string)$moved['target']);
                    }
                }
                if ($song === null) {
                    $song = exportMissingSong($id);
                } else {
                    $song = songDetailAddIncludes($songData, $song, $id, $includeRaw);
                    if (strcasecmp((string)($song['id'] ?? ''), $id) !== 0) { $song['redirectedFrom'] = $id; }
                }
            } catch (\Throwable $e) {
                error_log('[export_scope] a song could not be read: ' . $e->getMessage());
                $song = exportUnreadableSong($id);
            }
            $read[$id] = $song;
        }
        $out[] = $read[$id];
    }
    return exportAttachSongKeys($db, $out);
}

/**
 * Split songs into what may be exported and what is left out. Order and repeats are kept.
 *
 * @param array<int,array> $songs  full songs as read, or the place-holders above
 * @param array            $who from exportViewer()
 * @param list<string>     $wordsOnly filled with the ids of kept songs whose music was taken off (#2439), for a
 *                                    screen that builds the file from its own copy of the song
 * @return array{songs:list<array>,leftOut:array{count:int,songs:list<array{id:string,reason:string}>}}
 */
function exportPartition(\mysqli $db, array $songs, array $who, array &$wordsOnly = []): array
{
    $kept = [];
    $left = [];
    $drop = static function (string $id, string $reason) use (&$left): void {
        $left[] = ['id' => $id, 'reason' => $reason];
    };
    $done = static function () use (&$kept, &$left): array {
        return ['songs' => $kept, 'leftOut' => ['count' => count($left), 'songs' => $left]];
    };
    /* The id to report is the one the caller asked for, even if the song has since moved. */
    $asked = static fn(array $s): string => (string)($s['redirectedFrom'] ?? $s['id'] ?? '');

    $basis  = (string)($who['basis'] ?? 'none');
    $exempt = $basis === 'admin';
    $uid    = isset($who['userId']) ? (int)$who['userId'] : null;
    $ids    = [];
    foreach ($songs as $s) {
        if (is_array($s) && (string)($s['id'] ?? '') !== '' && empty($s['exportMissing']) && empty($s['exportUnreadable'])) {
            $ids[] = (string)$s['id'];
        }
    }
    $ids = array_values(array_unique($ids));

    /* Everything needed for the whole list is read once, up front. Any failure here leaves every song out. */
    try {
        $viewingRestricted = pdScopeViewerState($uid, pdScopeRequestPresenceToken()) === 'restricted';
        $lockOn = in_array(ihymns_environment(), contentLockSitesStrict($db), true);

        $viewing = [];
        $viewingOk = true;
        if ($viewingRestricted) {
            $viewing = pdScopeSongFactsMany($db, $ids, 'confirmed', $viewingOk);
        }
        $own = [];
        $ownOk = true;
        if ($basis === 'none') {
            $own = pdScopeSongFactsMany($db, $ids, (string)($who['pdBasis'] ?? 'confirmed'), $ownOk);
        }
        $rules = [];
        $shown = [];
        if ($lockOn && !$exempt && $ids !== []) {
            $rules = checkBulkAccess('song', $ids, $uid, (string)($who['platform'] ?? 'PWA'), 'export');
            /* A song whose words a special rule keeps off the screen is not handed over in a file either. */
            $shown = checkBulkAccess('song', $ids, $uid, (string)($who['platform'] ?? 'PWA'), 'display');
        }
        $screen = null;
        if ($lockOn) {
            $screen = accessViewerContext($uid, (string)($who['platform'] ?? 'PWA'), $who['presenceToken'] ?? null);
        }
        if (!$viewingOk || !$ownOk) {
            throw new \RuntimeException('public-domain facts could not be read');
        }
    } catch (\Throwable $e) {
        error_log('[export_scope] check failed, leaving every song out: ' . $e->getMessage());
        foreach ($songs as $s) { $drop(is_array($s) ? $asked($s) : '', 'check_failed'); }
        return $done();
    }

    foreach ($songs as $song) {
        if (!is_array($song)) { $drop('', 'check_failed'); continue; }
        $id = (string)($song['id'] ?? '');
        if (!empty($song['exportMissing'])) { $drop($id, 'not_available'); continue; }
        if ($id === '' || !empty($song['exportUnreadable'])) { $drop($id, 'check_failed'); continue; }
        $askedId = $asked($song);
        $noMusic = false;
        try {
            /* 1. The public-domain VIEWING rule, when it applies to this request (admins included). */
            if ($viewingRestricted) {
                $f = $viewing[$id] ?? ['lyrics' => false, 'music' => false];
                $song = pdScopeShapeSong($song, $f['lyrics'], $f['music']);
                if ($song === null) { $drop($askedId, 'not_available'); continue; }
                $noMusic = empty($f['music']);
            }
            /* 2. No reason to export copyrighted songs: public domain only. */
            if ($basis === 'none') {
                $f = $own[$id] ?? ['lyrics' => false, 'music' => false];
                $shaped = pdScopeShapeSong($song, $f['lyrics'], $f['music']);
                if ($shaped === null) { $drop($askedId, 'not_licensed'); continue; }
                $song = $shaped;
                $noMusic = $noMusic || empty($f['music']);
            }
            /* 3. Special rules and attached files, only where content locking is on. */
            if ($lockOn) {
                if (!$exempt && ($rules[$id] ?? null) !== true) {
                    $drop($askedId, array_key_exists($id, $rules) ? 'special_rule' : 'check_failed');
                    continue;
                }
                if (!$exempt && empty($screen['bypass']) && ($shown[$id] ?? null) !== true) {
                    $drop($askedId, 'special_rule');
                    continue;
                }
                $onScreen = accessApplySong($song, $screen);
                if ($basis === 'off') {
                    /* Switch off: exactly what the viewing rules give, as exports did before this rule. */
                    if ($noMusic) { $wordsOnly[] = $askedId; }
                    $kept[] = $onScreen;
                    continue;
                }
                /* A partner key sees everything on screen, so no screen restriction applies to it here either. */
                $unrestricted = $exempt || !empty($screen['bypass']);
                /* Words blanked on screen (level, copyright or the song's own lyrics-rights check): leave it out. */
                if (!$unrestricted && !empty($onScreen['contentRestricted'])) {
                    $drop($askedId, 'special_rule');
                    continue;
                }
                foreach (EXPORT_VIEWING_MEDIA_KEYS as $k) {
                    if (array_key_exists($k, $onScreen)) { $song[$k] = $onScreen[$k]; }
                }
                if (!$unrestricted) {
                    /* Admin-defined feature rules can remove parts of a song on screen; an export follows them. */
                    $ruled = gatingRulesApply($song, (string)($screen['tier'] ?? 'public'));
                    if (isset($song['components']) && !isset($ruled['components'])) {
                        $drop($askedId, 'special_rule');
                        continue;
                    }
                    $song = $ruled;
                }
            }
            if ($noMusic) { $wordsOnly[] = $askedId; }
            $kept[] = $song;
        } catch (\Throwable $e) {
            error_log('[export_scope] song check failed: ' . $e->getMessage());
            $drop($askedId, 'check_failed');
        }
    }
    return $done();
}
