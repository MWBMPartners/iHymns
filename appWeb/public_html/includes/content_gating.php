<?php

declare(strict_types=1);

/**
 * iHymns — Server-side content-gating enforcement for the public / native
 * API (#1353).
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * iHymns has "tiers" — public, free, ccli, premium, pro — that decide what
 * a visitor is allowed to see: can they read the lyrics? play the audio?
 * download the sheet music? For a long time the ANSWER to those questions
 * lived only in the native apps, which is like a shop that trusts every
 * customer to only take what they've paid for — nothing physically stops
 * a curious visitor from asking the server directly. This file is the
 * server actually checking: right before a song's data (or one of its
 * audio/MIDI/PDF files) is handed over, it asks "does THIS tier get to
 * have THIS?", and if the answer is no, the disallowed part is removed —
 * never sent in the first place, rather than sent-and-hidden. It is
 * SWITCHED OFF by default (rule A below) — installing this file changed
 * nothing until an admin deliberately turns it on.
 *
 * WHAT THIS IS:
 * The gating TIERS (public/free/ccli/premium/pro) have been ADVISORY until
 * now — the API emitted full song data regardless of tier and the native
 * apps were expected to self-enforce. This module makes the server the
 * enforcement point: it strips the fields a tier may not see/use from a
 * built song_detail payload BEFORE it is emitted.
 *
 * THREE LOCKED RULES (do not relax):
 *
 *   (A) MASTER SWITCH. Every public function here is a NO-OP — it returns
 *       byte-identical data to today — unless
 *       getAppSetting('content_gating_enabled','0') === '1'. The flag is
 *       '0' by default (the deliberately-dormant design), so shipping this
 *       changes NOTHING on any live env until an operator flips the flag.
 *
 *   (B) CAPS COME FROM THE REGISTRY. We never hardcode a tier→cap matrix
 *       here. Per-cap decisions go through checkTierAccess() in
 *       ccli_validator.php, which (since #1353) resolves caps from the LIVE
 *       tblAccessTiers row — so a new one-line json cap (#1352) is enforced
 *       automatically.
 *
 *   (C) STRICT-SAFE. Migrations are NOT auto-applied and the 3 docroots
 *       share one MySQL, so a request can hit an un-migrated / edge env.
 *       mysqli runs under STRICT (db_mysql.php) → a bad read THROWS. Every
 *       optional read is wrapped. With the switch off nothing changes. With it on,
 *       a failed check withholds the words and files (D-176); a table never created
 *       still means "no rules".
 *
 * COPYRIGHTED-SONG DETECTION:
 * A song is treated as copyrighted when its lyrics are NOT public domain —
 * i.e. the song_detail payload's `lyricsPublicDomain` boolean is false
 * (mirrors SongData::_fetchSongRow, which casts tblSongs.LyricsPublicDomain
 * to bool). PD gating is per-axis (see MEMORY: lyrics vs music flags are
 * independent), so the lyric-body copyright gate keys on the LYRICS axis
 * only — never AND-ed with musicPublicDomain.
 *
 * Direct access blocked so this can't be loaded as an endpoint.
 *
 * @see includes/ccli_validator.php  resolveEffectiveTier / checkTierAccess
 * @see includes/access_tier_validation.php  TIER_CAPS registry (#1352)
 * @link https://www.php.net/manual/en/language.types.array.php
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'maintenance.php';      /* getAppSetting() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'content_lock_sites.php'; /* contentLockEnabledHere() — locking is per site, #2419 D-132 */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'ccli_validator.php';   /* resolveEffectiveTier / checkTierAccess */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'gating_rules.php';     /* gatingRulesApply() — #1481 P2 */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'licences.php';         /* userHasValidCcli() — the ONE CCLI resolver, #1668 */

/**
 * Media-kind → tier-capability-action map — the ONE definition (#1769 P0, OV-11).
 *
 * ELI5: "which permission does this kind of file need?" An audio file needs
 * `play_audio`, a MIDI needs `download_midi`, and sheet music + MusicXML both
 * need `download_pdf`. An unrecognised kind needs nothing (it stays visible).
 *
 * DETAILED / WHY THIS EXISTS: this mapping was copy-pasted in THREE places —
 * the payload strip in contentGatingApply(), the byte gate in
 * contentGatingMediaAllowed(), and the HTML song page
 * (includes/pages/song.php) — each "kept in sync" by a comment citing the
 * others' line numbers, which had already drifted (rule #35: a keep-in-sync
 * comment is the failure, not the fix). All three now call THIS. It returns the
 * cap-action string checkTierAccess() understands, or null for an unrecognised
 * kind meaning "no capability gates it — leave the row". Presence-token
 * OR-grants (a congregant may hear audio without the tier cap) stay at each
 * call site, since they differ per surface — this map is only the
 * kind→capability half they all share.
 *
 * @param string $kind A tblSongMedia.Kind value (audio|midi|sheet-music|musicxml|…).
 * @return 'play_audio'|'download_midi'|'download_pdf'|null
 */
function contentGatingMediaKindCap(string $kind): ?string
{
    switch ($kind) {
        case 'audio':       return 'play_audio';
        case 'video':       return 'play_video';   /* #1968 P4 — its own cap (CanPlayVideo) */
        case 'image':       return null;           /* #1968 P4 — a decorative background is not premium; visibility already gates imported ones */
        case 'midi':        return 'download_midi';
        case 'sheet-music': return 'download_pdf';
        case 'musicxml':    return 'download_pdf'; /* notation download = PDF family */
        default:            return null;           /* unknown kind — no capability gates it */
    }
}

/**
 * Is server-side content gating switched ON for this environment?
 *
 * The master gate for everything in this module. When this is false EVERY
 * public function returns its input unchanged. A switch that
 * cannot be read counts as ON (D-179, content_lock_sites.php); this never throws.
 *
 * @return bool true only when locking is ON for THIS site (see content_lock_sites.php).
 */
function contentGatingEnabled(): bool
{
    /* ELI5: the on/off switch for the whole feature.
       WHY: rule (A) — dormant by default; flag '0' = byte-identical to today. */
    /* #2419 (D-132): locking is switched PER SITE now. The one reader is
       contentLockEnabledHere() (includes/content_lock_sites.php); it answers
       ON when the switch cannot be read (D-179); the old single value counts until the migration. */
    return function_exists('getAppSetting')
        && contentLockEnabledHere();
}

/**
 * Resolve `$hasCcli` for a user — a thin, deny-on-error wrapper around the
 * ONE resolver, `userHasValidCcli()` in includes/licences.php (#1668).
 *
 * ELI5: this used to ask the database its own question and got a different
 * answer from the rest of the site. Now it asks the one place that knows.
 *
 * WHY the delegation (#1668): this function used to run its own
 * `SELECT CcliNumber, CcliVerified FROM tblUsers` — a personal-only check.
 * That made it structurally incapable of honouring the owner's requirement
 * that a member of an ORGANISATION holding a valid CCLI licence also passes,
 * and it disagreed with licences.php about the personal half too (it demanded
 * `CcliVerified`; licences.php accepted anything non-empty).
 * `userHasValidCcli()` answers both halves: a WELL-FORMED personal number
 * (format-checked by `validateCcliNumber()` — deliberately NOT gated on
 * `CcliVerified`, which nothing can set truthfully; see licenceCcliQualifies()
 * for the full reasoning), or a live `ccli` licence on any org in the user's
 * inheritance chain, read from both org stores.
 *
 * Anonymous (null id) is always false.
 *
 * DENY-ON-ERROR: on any throw we return false and note the failed check (D-176),
 * i.e. we do NOT hand out the CCLI unlock. A licensing gate must fail CLOSED,
 * and a false here can only ever REMOVE an unlock, never grant one.
 *
 * @param int|null $userId Authenticated user id, or null for anonymous.
 * @return bool
 * @see includes/licences.php  userHasValidCcli() — the resolver
 */
function contentGating_userHasCcli(?int $userId): bool
{
    if ($userId === null) {
        return false;
    }
    try {
        return userHasValidCcli($userId);
    } catch (\Throwable $_e) {
        /* Deny the ccli unlock, and note a failed read so the answer says "could not check" (D-176). */
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_check_failure.php';
        accessCheckFailed($_e);
        return false;
    }
}

/**
 * Apply tier-based content gating to ONE built song_detail/song_data payload
 * immediately before it is emitted.
 *
 * NO-OP (returns $song unchanged) when the master switch is off (rule A) or
 * a failed check withholds the words and files (D-176). Otherwise it resolves the requester's effective tier (anonymous
 * → 'public') and trims:
 *
 *   - !view_lyrics      → strip the lyric BODY (components) + per-line
 *                         translations/annotations + whole-song translations;
 *                         add contentRestricted=true + restrictionReason.
 *                         Metadata (id/number/title/songbook/credits) is kept.
 *   - copyrighted song  (lyricsPublicDomain === false) AND !view_copyrighted
 *                       → same lyric-body strip + restriction flag.
 *   - !play_audio       → drop audio-kind media (its streamUrl) + hasAudio=false.
 *   - !download_midi    → drop midi-kind media.
 *   - !download_pdf     → drop sheet-music + musicxml media + hasSheetMusic=false.
 *   - !offline_save     → offlineAllowed=false.
 *
 * Only fields that ACTUALLY exist in the payload are touched (the song_detail
 * shape from SongData::_fetchSongRow), so the trim degrades gracefully if a
 * future shape change renames a key.
 *
 * @param array       $song          The built song array (song_detail/song_data shape).
 * @param int|null    $userId        Authenticated user id, or null for anonymous.
 * @param string      $platform      Requesting platform tag (informational; default 'PWA').
 * @param string|null $presenceToken Service-Mode congregant presence token (#1335 / rule #26).
 *                                   When it resolves to a live session whose org holds a
 *                                   verified CCLI licence, it OR-grants view_copyrighted +
 *                                   play_audio for the duration of the service — the in-service
 *                                   exception. NULL/empty (the default) is a no-op, so the
 *                                   existing 3-arg callers are completely unaffected.
 * @return array The same array, with disallowed fields stripped (or unchanged).
 */
function contentGatingApply(array $song, ?int $userId, string $platform = 'PWA', ?string $presenceToken = null): array
{
    /* (0) #2280 public-domain pre-pass: runs even with gating off; a no-op unless the rule is in
       force and the viewer is restricted; fails CLOSED (see pdScopeApplyForGating()). */
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'pd_scope.php';
    $song = pdScopeApplyForGating($song);

    /* (A) Master switch — the deliberate dormant default (rule A). Bail BEFORE
       loading or touching the pipeline, so a 3-arg OR 4-arg call returns
       byte-identical data when the flag is off. */
    if (!contentGatingEnabled()) {
        return $song;
    }

    /* #1769 P2 Model 2 — the ONE resolver + ONE pipeline. accessViewerContext()
       resolves "who is asking?" (tier / caps / ccli / presence / bypass, with the
       EXACT throw semantics the old inline resolution had — bypass + tier throws
       propagate here and withhold the words, D-176); accessApplySong() makes every field-level
       decision from that struct. Both are lazy-required — the master switch is
       already on by here, and CG keeps NO file-scope dependency on them (which is
       what breaks the require cycle: this file loads fully first, then these). */
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_context.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_resolver.php';
    try {
        $viewer = accessViewerContext($userId, $platform, $presenceToken);
    } catch (\Throwable $_e) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_check_failure.php';
        accessCheckFailed($_e);   /* D-178 */
        /* bypass / tier resolution threw: logged, words withheld. */
        error_log('[content_gating] apply failed: ' . $_e->getMessage());
        return accessWithholdWords($song);   /* D-176: who is asking could not be worked out */
    }

    /* The special rules (tblContentRestrictions) the song page applies: a song one of them refuses keeps no
       words here either. It is put through the same pipeline as a viewer who may not view lyrics, so there is
       one list of what counts as words. A partner key that passes locking passes these too. */
    $refused = false;
    if (empty($viewer['bypass'])) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'content_access.php';
        try {
            $refused = empty(checkContentAccess(
                'song', (string)($song['id'] ?? ''), $userId, $platform, $presenceToken
            )['allowed']);
        } catch (\Throwable $_e) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_check_failure.php';
            accessCheckFailed($_e);   /* D-178 */
            error_log('[content_gating] special-rule check failed: ' . $_e->getMessage());
            return accessWithholdWords($song);   /* D-176 */
        }
    }
    if (!$refused) {
        return accessApplySong($song, $viewer);
    }
    $viewer['caps']['view_lyrics'] = false;
    $out = accessApplySong($song, $viewer);
    /* A refusal reached because something could not be read stays check_failed: that answer keeps saved copies. */
    $out['restrictionReason'] = accessCheckFailed() ? 'check_failed' : 'restricted_by_rule';
    return $out;
}

/**
 * Is this ONE media row's kind playable/downloadable on the caller's tier? (#1388)
 *
 * ELI5: `contentGatingApply()` decides which media links a song page is allowed
 * to SHOW. This answers the same question for someone who already has the link
 * and is asking for the bytes.
 *
 * WHY IT EXISTS. Stripping a media row from the `song_detail` payload hides the
 * affordance; it does not protect the file. `/song-media/<id>` is a plain URL —
 * bookmarkable, shareable, guessable by id, and still served long after the row
 * vanished from someone's payload. Before this, that endpoint applied only the
 * ENTITY gate (`checkContentAccess`) and no tier cap at all, so the instant
 * gating went live a `public`-tier visitor could still stream premium audio by
 * hitting the URL directly. The affordance gate and the bytes gate have to agree.
 *
 * DELIBERATELY THE SAME DECISION, NOT A COPY OF IT (modularity rule / rule #28B).
 * The kind→cap mapping and the presence OR-grant below mirror the media-filter
 * block inside contentGatingApply() because they must never diverge — a cap that
 * hides the button but not the file, or vice versa, is worse than neither. Caps
 * are resolved through the shared registry-backed `checkTierAccess()`; there is
 * no local tier matrix here (rule #28B).
 *
 * Gating off or an unknown kind ⇒ true. A failed check or any throw ⇒ false (D-176).
 *
 * @param string  $kind          tblSongMedia.Kind — audio | midi | sheet-music | musicxml
 * @param ?int    $userId        Resolved user, or null for anonymous
 * @param ?string $presenceToken Service-Mode presence token (#1335), or null
 * @return bool   true ⇒ serve the bytes
 */
function contentGatingMediaAllowed(string $kind, ?int $userId, ?string $presenceToken = null): bool
{
    /* (A) Master switch off ⇒ byte-identical to pre-#1388 behaviour. */
    if (!contentGatingEnabled()) {
        return true;
    }

    /* #1769 P2 — the same ONE pipeline as contentGatingApply(). The viewer is
       built with apiKeyScopes=[] so NO bypass is resolved and NO request headers
       are read — the pre-P2 byte gate had no bypass branch, and accessMediaAllowed
       does not consult bypass either. presenceCcli is resolved inside
       accessViewerContext exactly as before (audio-only OR-grant). */
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_context.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_resolver.php';
    try {
        $viewer = accessViewerContext($userId, 'PWA', $presenceToken, []);
    } catch (\Throwable $_e) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_check_failure.php';
        accessCheckFailed($_e);   /* D-178 */
        error_log('[content_gating] media gate failed: ' . $_e->getMessage());
        return false;   /* D-176 */
    }
    return accessMediaAllowed($kind, [], $viewer);
}
