<?php

declare(strict_types=1);

/**
 * iHymns — public-domain SCOPE: who sees only confirmed public-domain songs (#2280)
 * ============================================================================
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * Store apps (and, once an admin ticks a channel, the web site) may only show songs a
 * person has CONFIRMED are public domain. Somebody who is signed in with the right to see
 * copyrighted songs is "licensed" and sees exactly what they saw before. Everybody else is
 * "restricted": songs that are not confirmed simply do not exist for them, and a song whose
 * WORDS are confirmed but whose MUSIC is not shows its words only.
 *
 * Decisions this carries out: D-017, D-018, D-019, D-020 (docs/decisions/).
 * Plan: docs/plans/public-domain-store-gating-2280.md.
 *
 * TWO INPUTS TURN THE RULE ON; NEITHER CAN TURN IT OFF (plan section 2)
 *   1. the per-channel setting `pd_scope_channels` (rule #50 shape): when this docroot's
 *      channel is ticked, EVERY request follows the rule;
 *   2. the request header `X-iHymns-Content-Scope: public-domain`, sent by store builds.
 *      Only that exact value counts. Leaving the header out gives nothing extra: it narrows
 *      what is shown, it never grants more.
 *
 * WHO IS LICENSED (D-019 / D-020) — decided only by data, never by who the person is
 *   - a vetted `content:gated` API key; or
 *   - the person's effective tier has its "copyrighted songs" ability ON in tblAccessTiers.
 *     That is a DATABASE setting (edited on /manage/tiers), read live: nothing here names
 *     which tier is restricted, and the legacy fallback matrix (which allows the free tier)
 *     is NOT consulted; or
 *   - the person holds a licence that covers showing lyrics (CCLI etc.); or
 *   - the request carries a live Service-Mode presence token of a licensed church (O3).
 *   The Apple review account is an ordinary account: nothing here knows it exists.
 *
 * FAIL CLOSED (unlike the rest of content gating, rule #28 C, which fails open): a licensing
 * gate must not guess. Any error or missing fact while deciding => RESTRICTED; missing
 * confirmation columns => the visible song list is empty. When the rule is OFF for a request
 * every function here is a verified no-op (returns its input unchanged).
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php';   /* ihymns_environment(), ihymns_parse_channels_csv() */

/** tblAppSettings key: CSV of channels the rule applies to ('none' = nothing ticked). Typed ONCE (rule #35). */
const PD_SCOPE_SETTING_KEY = 'pd_scope_channels';
/** Default when no row is stored: the web follows no rule until an admin ticks a channel (O2). */
const PD_SCOPE_DEFAULT_CSV = 'none';
/** The only request-header value that counts. */
const PD_SCOPE_HEADER_VALUE = 'public-domain';

/**
 * The sites the public-domain rule is ticked for, read from the shared database (#2419, D-132).
 * The ONE reader the Access presets and the Configuration form share. Unreadable = none ticked
 * (the header from store builds still applies on its own).
 *
 * @return list<string> canonical order: alpha, beta, production
 */
function pdScopeSitesNow(): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'content_lock_sites.php'; /* contentLockNormaliseSites() */
    if (!function_exists('getAppSetting')) {
        return [];
    }
    return contentLockNormaliseSites(ihymns_parse_channels_csv(
        (string)(getAppSetting(PD_SCOPE_SETTING_KEY, PD_SCOPE_DEFAULT_CSV) ?? PD_SCOPE_DEFAULT_CSV)
    ));
}

/**
 * Tick the sites the public-domain rule applies on. The ONE writer (stored as 'none' when empty,
 * never an empty string, because setAppSetting() reads '' as unset).
 *
 * @param list<string> $sites
 * @return list<string> the sites now ticked
 */
function pdScopeSetSites(\mysqli $db, array $sites): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'content_lock_sites.php'; /* contentLockNormaliseSites(), contentLockCsv(), setAppSetting() */
    $clean = contentLockNormaliseSites($sites);
    setAppSetting($db, PD_SCOPE_SETTING_KEY, contentLockCsv($clean));
    pdScopeReset();
    return $clean;
}

/** PURE: is $channel listed in $csv? (same parse as search visibility). */
function pdScopeChannelListed(string $csv, string $channel): bool
{
    return in_array(strtolower(trim($channel)), ihymns_parse_channels_csv($csv), true);
}

/**
 * PURE: the single decision. All inputs are facts already gathered; any "unknown" is false.
 *
 * @param array{ruleOn:bool,bypass:bool,tierAllows:bool,licenceCovers:bool,presenceLicensed:bool} $f
 * @return string 'off' (rule not in force) | 'licensed' | 'restricted'
 */
function pdScopeDecide(array $f): string
{
    if (empty($f['ruleOn'])) {
        return 'off';
    }
    if (!empty($f['bypass']) || !empty($f['tierAllows']) || !empty($f['licenceCovers']) || !empty($f['presenceLicensed'])) {
        return 'licensed';
    }
    return 'restricted';
}

/** Test seam + memo: per-request overrides/caches. Pass null to clear everything. */
function pdScopeState(?string $key = null, mixed $set = null, bool $clear = false): mixed
{
    static $state = [];
    if ($clear) { $state = []; return null; }
    if ($key === null) { return $state; }
    if (func_num_args() >= 2) { $state[$key] = $set; }
    return $state[$key] ?? null;
}
function pdScopeReset(): void { pdScopeState(null, null, true); }

/** Is the store header present with the exact value? */
function pdScopeHeaderRequested(): bool
{
    return (string)($_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE'] ?? '') === PD_SCOPE_HEADER_VALUE;
}

/** Is the rule in force for THIS request (channel ticked OR store header)? Fails closed (=> on) if the setting cannot be read. */
function pdScopeRuleOn(): bool
{
    $memo = pdScopeState('ruleOn');
    if ($memo !== null) { return (bool)$memo; }
    $on = pdScopeHeaderRequested();
    if (!$on) {
        try {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'db_mysql.php';
            try {
                $db = getDbMysqli();
            } catch (\Throwable $connectFailure) {
                pdScopeNoteFailedRead($connectFailure);   /* D-178 */
                /* No database connection at all: there is nothing to serve, and every song read
                   fails on its own (the entry points answer 503). Only an UNREADABLE setting on a
                   live connection (below) fails closed. This also keeps no-database test runs honest. */
                pdScopeState('ruleOn', false);
                return false;
            }
            $st = $db->prepare('SELECT `SettingValue` FROM `tblAppSettings` WHERE `SettingKey` = ? LIMIT 1');
            $key = PD_SCOPE_SETTING_KEY;
            $st->bind_param('s', $key);
            $st->execute();
            $row = $st->get_result()->fetch_row();
            $st->close();
            $csv = $row ? (string)$row[0] : PD_SCOPE_DEFAULT_CSV;
            $on = pdScopeChannelListed($csv, ihymns_environment());
        } catch (\Throwable $e) {
            pdScopeNoteFailedRead($e);
            $on = true;   /* cannot tell => fail closed */
        }
    }
    pdScopeState('ruleOn', $on);
    return $on;
}

/**
 * The tier's "copyrighted songs" ability, read LIVE from tblAccessTiers (D-020). Missing row,
 * NULL, 0 or any error => false (restricted). Deliberately NOT checkTierAccess(): its fallback
 * matrix allows the free tier, and the free tier is a database setting now.
 */
function pdScopeTierAllowsCopyrighted(string $tierName): bool
{
    if ($tierName === '') { return false; }
    try {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'db_mysql.php';
        $st = getDbMysqli()->prepare('SELECT `CanViewCopyrighted` FROM `tblAccessTiers` WHERE `Name` = ? LIMIT 1');
        $st->bind_param('s', $tierName);
        $st->execute();
        $row = $st->get_result()->fetch_row();
        $st->close();
        return $row !== null && (int)$row[0] === 1;
    } catch (\Throwable $e) {
        pdScopeNoteFailedRead($e);
        return false;
    }
}

/** Does the person hold a licence (personal or via an organisation) that covers showing lyrics? Error => false. */
function pdScopeUserLicenceCoversLyrics(?int $userId): bool
{
    if ($userId === null) { return false; }
    try {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'licences.php';
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'licence_registry.php';
        $db = getDbMysqli();
        $keys = getUserEffectiveLicenceTypes($userId);
        if (!is_array($keys)) { return false; }
        foreach ($keys as $k) {
            if (licenceCovers($db, (string)$k, 'lyrics_display')) { return true; }
        }
        return false;
    } catch (\Throwable $e) {
        pdScopeNoteFailedRead($e);
        return false;
    }
}

/** Is this a vetted `content:gated` API key request? Error => false. */
function pdScopeRequestHasGatedKey(): bool
{
    try {
        if (function_exists('apiKeyFromRequest') && function_exists('apiKeyVerify')) {
            $raw = apiKeyFromRequest();
            return $raw !== null && strncmp($raw, 'ihk_', 4) === 0
                && apiKeyVerify(getDbMysqli(), $raw, 'content:gated') !== null;
        }
    } catch (\Throwable $e) {
        pdScopeNoteFailedRead($e);
    }
    return false;
}

/** Live Service-Mode presence of a licensed church (O3). Error => false. */
function pdScopePresenceLicensed(?string $presenceToken): bool
{
    if ($presenceToken === null || $presenceToken === '') { return false; }
    try {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'service_mode.php';
        return function_exists('serviceMode_presenceCcliNumber') && function_exists('serviceMode_channel')
            && serviceMode_presenceCcliNumber(getDbMysqli(), $presenceToken, serviceMode_channel()) !== null;
    } catch (\Throwable $e) {
        pdScopeNoteFailedRead($e);
        return false;
    }
}

/**
 * The viewer's state for an identified person: 'off' | 'licensed' | 'restricted'.
 * Memoised per (user, presence) for the request. Any throw => 'restricted'.
 */
function pdScopeViewerState(?int $userId, ?string $presenceToken = null): string
{
    if (!pdScopeRuleOn()) { return 'off'; }
    $memoKey = 'viewer:' . ($userId ?? 'anon') . ':' . ($presenceToken ?? '');
    $memo = pdScopeState($memoKey);
    if (is_string($memo)) { return $memo; }
    try {
        $tier = 'public';
        if ($userId !== null) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'ccli_validator.php';
            $tier = resolveEffectiveTier($userId);
            if ($tier === '') { $tier = 'public'; }
        }
        $state = pdScopeDecide([
            'ruleOn'           => true,
            'bypass'           => pdScopeRequestHasGatedKey(),
            'tierAllows'       => pdScopeTierAllowsCopyrighted($tier),
            'licenceCovers'    => pdScopeUserLicenceCoversLyrics($userId),
            'presenceLicensed' => pdScopePresenceLicensed($presenceToken),
        ]);
    } catch (\Throwable $e) {
        pdScopeNoteFailedRead($e);
        $state = 'restricted';
    }
    pdScopeState($memoKey, $state);
    return $state;
}

/**
 * Entry scripts that resolve the signed-in person themselves (they do not load api.php) tell
 * the scope who it is, BEFORE the first restricted check. Clears any earlier memo.
 */
function pdScopeSetRequestUser(?int $userId): void
{
    pdScopeState('uidSet', true);
    pdScopeState('uid', $userId);
    pdScopeState('requestRestricted', null);
}

/** The presence cookie, only when well-formed (same shape check api.php uses). */
function pdScopeRequestPresenceToken(): ?string
{
    /* #2613: answers about the person (ROOM_BLIND_ACTIONS, room_keep.php) are worked out without the pass. */
    if (pdScopeState('roomBlind') === true) { return null; }
    $c = $_COOKIE['ihymns_sf_presence_token'] ?? null;
    return (is_string($c) && preg_match('/^[A-Za-z0-9_\-]{43}$/', $c)) ? $c : null;
}

/**
 * Is THIS request restricted? Resolves the person from the request itself (sign-in + presence
 * cookie), so low-level readers (SongData) need no extra arguments. Rule off => false.
 */
function pdScopeRequestRestricted(): bool
{
    if (!pdScopeRuleOn()) { return false; }
    $memo = pdScopeState('requestRestricted');
    if ($memo !== null) { return (bool)$memo; }
    $uid = null;
    try {
        if (pdScopeState('uidSet') === true) {
            $uid = pdScopeState('uid');   /* an endpoint script that resolves the user itself (song-media.php, audio-media.php) said who */
        } elseif (function_exists('getAuthenticatedUser')) {
            $u = getAuthenticatedUser();
            $uid = $u ? (int)$u['Id'] : null;
        }
    } catch (\Throwable $e) {
        pdScopeNoteFailedRead($e);
        $uid = null;   /* cannot tell who => treated as signed out */
    }
    $r = pdScopeViewerState($uid, pdScopeRequestPresenceToken()) !== 'licensed';
    pdScopeState('requestRestricted', $r);
    return $r;
}

/** The label clients branch on (never a sentence): 'public-domain' (restricted) | 'licensed'. */
function pdScopeContentScopeLabel(): string
{
    return pdScopeRequestRestricted() ? 'public-domain' : 'licensed';
}

/** A read this file swallowed: noted, so no answer tells a client its reading rights shrank (D-177). */
function pdScopeNoteFailedRead(\Throwable $e): void
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_check_failure.php';
    accessCheckFailed($e);
}

/**
 * The `contentScope` field of app_status / auth_me. Clients empty their saved songs when it changes and treat a
 * missing field as "change nothing", so it is left out when the rule is off or a read behind it failed.
 */
function pdScopeContentScopeField(): array
{
    if (!pdScopeRuleOn()) { return []; }
    $label = pdScopeContentScopeLabel();
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_check_failure.php';
    return accessCheckFailed() ? [] : ['contentScope' => $label];
}

/** Do the confirmation columns exist? Fail closed callers treat false as "nothing is confirmed". */
function pdScopeColsReady(\mysqli $db): bool
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'pd_confirm.php';
    return pdConfirmColsReady($db);
}

/**
 * SQL predicate: this song's LYRICS are confirmed public domain. '1=1' when the request is not
 * restricted. FAILS CLOSED: columns missing or any error => '0=1' (the list is empty).
 * A hardcoded constant from PHP source (rule #5 clause a); $alias is a code literal.
 */
function songAudienceSql(\mysqli $db, string $alias = 's', ?bool $restricted = null): string
{
    $restricted ??= pdScopeRequestRestricted();
    if (!$restricted) { return '1=1'; }
    try {
        if (!pdScopeColsReady($db)) { return '0=1'; }
    } catch (\Throwable $e) {
        pdScopeNoteFailedRead($e);   /* D-178 */
        return '0=1';
    }
    $p = $alias === '' ? '' : $alias . '.';
    return "({$p}`LyricsPublicDomain` = 1 AND {$p}`LyricsPdConfirmedAt` IS NOT NULL)";
}

/** SQL predicate: the MUSIC is also confirmed (used where music bytes/tune pages are listed). */
function songMusicAudienceSql(\mysqli $db, string $alias = 's', ?bool $restricted = null): string
{
    $restricted ??= pdScopeRequestRestricted();
    if (!$restricted) { return '1=1'; }
    try {
        if (!pdScopeColsReady($db)) { return '0=1'; }
    } catch (\Throwable $e) {
        pdScopeNoteFailedRead($e);   /* D-178 */
        return '0=1';
    }
    $p = $alias === '' ? '' : $alias . '.';
    return "({$p}`LyricsPublicDomain` = 1 AND {$p}`LyricsPdConfirmedAt` IS NOT NULL AND {$p}`MusicPublicDomain` = 1 AND {$p}`MusicPdConfirmedAt` IS NOT NULL)";
}

/** Confirmed facts for one song: ['lyrics'=>bool,'music'=>bool]. Any error/missing => both false. */
function pdScopeSongFacts(\mysqli $db, string $songId): array
{
    return pdScopeSongFactsMany($db, [$songId])[$songId] ?? ['lyrics' => false, 'music' => false];
}

/**
 * Confirmed facts for SEVERAL songs in ONE query (the offline batch, #2418): songId => ['lyrics'=>bool,'music'=>bool].
 * Every asked-for id is in the answer; an unknown id, a missing column or any error gives both false. This is the
 * ONE place the "confirmed" test is written for facts; pdScopeSongFacts() is the one-song wrapper.
 *
 * $basis (#2439, D-148) is for the EXPORT rule only: 'flagged' also counts a song merely marked public domain, not yet
 * confirmed by a person. Only includes/export_scope.php may pass it (tests/php/test-export-scope-core.php checks that
 * from the tree), so it can never widen what the viewing rule shows. Any other value means 'confirmed'.
 * $ok is set false when the facts could not be read at all, so a caller can say "could not check" rather than "no".
 *
 * @param list<string> $songIds
 * @return array<string,array{lyrics:bool,music:bool}>
 */
function pdScopeSongFactsMany(\mysqli $db, array $songIds, string $basis = 'confirmed', ?bool &$ok = null): array
{
    $ok   = true;
    $none = ['lyrics' => false, 'music' => false];
    $out  = [];
    foreach ($songIds as $id) { $out[(string)$id] = $none; }
    if ($out === []) { return $out; }
    try {
        $flagged = $basis === 'flagged';
        if (!$flagged && !pdScopeColsReady($db)) { return $out; }
        $words = $flagged ? '`LyricsPublicDomain` = 1' : '`LyricsPublicDomain` = 1 AND `LyricsPdConfirmedAt` IS NOT NULL';
        $music = $flagged ? '`MusicPublicDomain` = 1' : '`MusicPublicDomain` = 1 AND `MusicPdConfirmedAt` IS NOT NULL';
        /* Song ids match without regard to capital letters (the database's own collation, as the one-song lookup always
           did), so the answer is filed under every spelling that was asked for. */
        $byLower = [];
        foreach (array_keys($out) as $asked) { $byLower[mb_strtolower((string)$asked)][] = (string)$asked; }
        foreach (array_chunk(array_keys($byLower), 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            /* @deleted-visible: @disabled-visible: reads the confirmation facts of already-identified songs to decide how much of each a restricted viewer may see (#2280) */
            $st = $db->prepare(
                "SELECT `SongId`, ({$words}), ({$music})
                   FROM `tblSongs` WHERE `SongId` IN ({$ph})"
            );
            $st->bind_param(str_repeat('s', count($chunk)), ...$chunk);
            $st->execute();
            foreach ($st->get_result()->fetch_all(MYSQLI_NUM) as $row) {
                foreach ($byLower[mb_strtolower((string)$row[0])] ?? [] as $asked) {
                    $out[$asked] = ['lyrics' => (int)$row[1] === 1, 'music' => (int)$row[2] === 1];
                }
            }
            $st->close();
        }
        return $out;
    } catch (\Throwable $e) {
        pdScopeNoteFailedRead($e);   /* D-178 */
        $ok  = false;
        $bad = [];
        foreach ($out as $k => $_v) { $bad[$k] = $none; }
        return $bad;
    }
}

/**
 * The payload keys that are MUSIC (plan step 1): the tune, media files, sheet-music/audio
 * flags, arrangements, and the chords inside each component. Words-only songs lose these.
 */
const PD_SCOPE_MUSIC_KEYS = ['tune', 'tuneName', 'tuneId', 'tuneMeter', 'songKey', 'media', 'arrangements', 'hasAudio', 'hasSheetMusic'];
/** Per-line enrichment with no confirmation of its own: dropped for restricted viewers (plan section 8). */
const PD_SCOPE_ENRICHMENT_KEYS = ['translations', 'annotations'];

/**
 * PURE: shape one song payload for a RESTRICTED viewer. $lyricsConfirmed false => the song
 * should never have got this far; return null so the caller answers "not available".
 * $musicConfirmed false => words only. Never called for a licensed viewer.
 */
function pdScopeShapeSong(array $song, bool $lyricsConfirmed, bool $musicConfirmed): ?array
{
    if (!$lyricsConfirmed) { return null; }
    foreach (PD_SCOPE_ENRICHMENT_KEYS as $k) { unset($song[$k]); }
    if ($musicConfirmed) { return $song; }
    foreach (PD_SCOPE_MUSIC_KEYS as $k) {
        if (array_key_exists($k, $song)) {
            $song[$k] = in_array($k, ['hasAudio', 'hasSheetMusic'], true) ? false : (in_array($k, ['tuneName'], true) ? '' : (in_array($k, ['media', 'arrangements'], true) ? [] : null));
        }
    }
    if (isset($song['components']) && is_array($song['components'])) {
        foreach ($song['components'] as $i => $c) {
            if (is_array($c) && array_key_exists('chords', $c)) { $song['components'][$i]['chords'] = null; }
        }
    }
    return $song;
}

/**
 * Apply the rule to one fully built song payload. Rule off or licensed => returned unchanged
 * (byte-identical). Restricted => shaped by the confirmed facts, or null when it must not be shown.
 */
function pdScopeApplySong(\mysqli $db, array $song): ?array
{
    if (!pdScopeRequestRestricted()) { return $song; }
    $id = (string)($song['id'] ?? $song['songId'] ?? '');
    if ($id === '') { return null; }
    $f = pdScopeSongFacts($db, $id);
    return pdScopeShapeSong($song, $f['lyrics'], $f['music']);
}

/** May the BYTES of media of this song be served to this request? Rule off or licensed => true. Error => false. */
function pdScopeMediaAllowed(\mysqli $db, string $songId): bool
{
    if (!pdScopeRequestRestricted()) { return true; }
    $f = pdScopeSongFacts($db, $songId);
    return $f['lyrics'] && $f['music'];
}

/**
 * The pre-pass content_gating.php calls on every full-song payload. Rule off or licensed =>
 * returns $song untouched. Restricted => shaped by the confirmed facts. On ANY error the lyrics
 * body is withheld (fail closed, unlike the rest of content gating).
 */
function pdScopeApplyForGating(array $song): array
{
    try {
        if (!pdScopeRequestRestricted()) { return $song; }
        $shaped = pdScopeApplySong(getDbMysqli(), $song);
        if ($shaped !== null) { return $shaped; }
    } catch (\Throwable $e) {
        pdScopeNoteFailedRead($e);   /* D-178 */
        error_log('[pd_scope] apply failed, withholding: ' . $e->getMessage());
    }
    return ['id' => (string)($song['id'] ?? ''), 'contentRestricted' => true, 'restrictionReason' => 'not_available'];
}

/**
 * The ids, out of $ids, that the CURRENT viewer may not see ("Song not available", owner decision O5).
 * Empty for a licensed viewer or when the rule is off (so the caller's answer is byte-identical).
 * FAILS CLOSED: any error means every id is unavailable.
 *
 * @param  string[] $ids  SongIds the caller is about to show a title/number for
 * @return string[]       the subset that must be shown as "Song not available"
 */
function pdScopeUnavailableSongIds(\mysqli $db, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('strval', $ids), static fn($v) => $v !== '')));
    if ($ids === []) { return []; }
    try {
        if (!pdScopeRequestRestricted()) { return []; }
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_soft_delete.php';
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'songbook_visibility.php';
        $seen = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $sql = 'SELECT s.`SongId` FROM `tblSongs` s WHERE s.`SongId` IN (' . $ph . ') AND '
                 . songVisibleSql($db, 's') . ' AND ' . songServableSql($db, 's') . ' AND ' . songAudienceSql($db, 's', true);
            $st = $db->prepare($sql);
            $st->bind_param(str_repeat('s', count($chunk)), ...$chunk);
            $st->execute();
            $res = $st->get_result();
            while ($r = $res->fetch_row()) { $seen[(string)$r[0]] = true; }
            $st->close();
        }
        return array_values(array_filter($ids, static fn($id) => !isset($seen[$id])));
    } catch (\Throwable $e) {
        pdScopeNoteFailedRead($e);   /* D-178 */
        error_log('[pd_scope] unavailable-song lookup failed, treating all as unavailable: ' . $e->getMessage());
        return $ids;
    }
}

/**
 * Live Follow / Service Mode (owner decision O5, risk R6): when the song the host is on is one this
 * follower may not see, the poll answer carries `songUnavailable: true` so the client shows
 * "Song not available here" instead of a broken song page. Empty (so the answer is byte-identical)
 * for a licensed viewer, with the rule off, or when no song is current. Fails closed: an error
 * while checking a restricted viewer's song reports it unavailable.
 *
 * R6 CHECKED (2026-12-22): the broadcast `StateJson` is a CLOSED allow-list of numbers, booleans and
 * one fixed word (serviceMode_cleanState: displayState, blank, lineIndex, scrollPct, transposeOffset,
 * round). It cannot carry a title, so nothing else in a poll answer names a song.
 *
 * @return array<string,bool>
 */
function pdScopeFollowerSongFlag(\mysqli $db, mixed $songId): array
{
    if ($songId === null || $songId === '' || !is_string($songId)) { return []; }
    return pdScopeUnavailableSongIds($db, [$songId]) === [] ? [] : ['songUnavailable' => true];
}
