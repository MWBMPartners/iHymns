<?php

declare(strict_types=1);

/**
 * profile_registry.php - the ONE list of every personal setting and its rules
 * ============================================================================
 * Account/profile rewrite step C4 (epic #2180). Pure data and pure functions:
 * no database, no superglobals, no I/O, so a test can call it and a native app
 * can download it (`GET /api?action=profile_schema`, step C5).
 *
 * ELI5
 * ----
 * iHymns remembers things about a person: their theme, their text size, their
 * favourites, their set lists. Until now each web module, the server and each
 * phone app kept its own idea of which of those follow the person, what values
 * are allowed, and what to do at sign-out. They disagreed. This file is the
 * single written-down answer. Each entry says: what it is called, what values
 * are allowed, whether it stays on the device or follows the account, which
 * kinds of app use it, how it is stored and synced, and what happens when the
 * person signs out, exports their data or deletes their account.
 *
 * Detailed
 * --------
 * Each entry has a platform-neutral id, `section.key` (`appearance.theme`), never
 * a web storage key or an Apple preference name. The web storage key it used to
 * live under is `legacyWebKey` (used for the one-time import and for the lockstep
 * guard against js/modules/settings-sync-registry.js).
 *
 * Fields (every entry has all of them):
 *   id, section, key     identity. `id` is always `section.key`.
 *   type                 bool | int | float | enum | string | json | list | map
 *   (constraints)        enum: allowed[]. int/float: min, max (int also step, from).
 *                        string: pattern (no delimiters, so any language can use it), maxLength. json: shape{key=>spec}.
 *                        list: item{spec}, maxItems.
 *                        any type: maxBytes (optional) - the most bytes the value may take once stored as JSON text
 *                        (profileRegistryEncodedBytes()). Needed when maxItems x maxLength could in the worst case
 *                        be larger than the server's per-item limit (4 KiB): the registry then calls a too-big
 *                        value INVALID, so "valid" and "the server stores it" mean the same thing.
 *                        map (schema version 2): a whole SECTION of the same kind of item,
 *                        one stored row per item (for example one row per song). Its key is
 *                        always '*', and it carries itemKeyPattern (what an item's own key
 *                        may look like), item{spec} (the value of one item) and maxItems.
 *                        A section that has a '*' entry has NO other entries, so a lookup
 *                        of `section.<anything>` can only mean "an item of the map".
 *   default              the value when nothing was chosen (must itself be valid)
 *   scope                device = never leaves the device;
 *                        account = follows the signed-in person;
 *                        shared = visible to others (e.g. through shares)
 *   platforms            ['web','apple','android','tv'] subset, or ['all']
 *   storage              where the SERVER keeps it: profile_items (the
 *                        tblUserProfileItems table), table:<name> (a content
 *                        table of its own), or none (device scope)
 *   sync                 profile_sync (small items) | content_sync (favourites
 *                        and set lists, which keep their own protocol) | none
 *   cap                  largest number of items/entries, or null
 *   export               included in "download my data" (server only)
 *   erase                what account deletion does: delete | unlink | none (server only)
 *   claim                an anonymous visitor's local value is claimed by the
 *                        account at first sign-in
 *   clearAtSignOut       the browser clears it when the person signs out
 *   cookie               travels in the shared cross-site settings cookie (rule
 *                        #52); must equal membership of settings-sync-registry.js
 *   legacyWebKey         the old web storage key, or null
 *   since                schema version the entry first appeared in
 *
 * ADDITIVE ONLY: entries are added, never removed or renamed. A rename becomes a
 * new entry plus an alias in `profileRegistryAliases()`. Native apps bundle a
 * snapshot (appApple/.../profile-schema.json) and refresh it later; a test keeps
 * the snapshot equal to this file (step C6).
 *
 * The three server-only fields (storage, export, erase) are removed from the public
 * projection by profileRegistryPublic().
 *
 * @see tests/php/test-profile-registry.php
 * @see tests/test-profile-registry-lockstep.js
 * @see .claude/account-profile-rewrite-plan.md  Phase C, steps C4 to C6
 */

/* ===== The vocabularies. The test checks every entry uses only these. ===== */

/** Bump when an entry is ADDED (never for a change to an existing one). Version 2 (PR 2b, #2177) added the `map` type and four entries. Version 3 (#2300 W14) added `privacy.pauseHistory`. Version 4 (#2300 W3) added `privacy.resetHelpAsked`. Version 5 (#2416 W4) added `offline.finishAlert` and `offline.progressPush`. Version 6 (#2486) added `export.pp7Album`. Version 7 (#2569) added `export.linesPerSlide`. */
const PROFILE_REGISTRY_SCHEMA_VERSION = 7;

const PROFILE_TYPES     = ['bool', 'int', 'float', 'enum', 'string', 'json', 'list', 'map'];
const PROFILE_SCOPES    = ['device', 'account', 'shared'];
const PROFILE_PLATFORMS = ['web', 'apple', 'android', 'tv'];
const PROFILE_STORAGES  = ['profile_items', 'table:tblUserFavorites', 'table:tblUserSetlists', 'table:tblUserCustomTags', 'table:tblSongHistory', 'none'];
const PROFILE_SYNCS     = ['profile_sync', 'content_sync', 'none'];
const PROFILE_ERASES    = ['delete', 'unlink', 'none'];

/** Fields removed from the public projection (the server's own business). */
const PROFILE_SERVER_ONLY_FIELDS = ['storage', 'export', 'erase'];

/**
 * Build one entry with every field present, from a short spec. Anything not
 * given gets the plain default (a device-only, non-syncing entry), so an entry
 * only states what makes it special.
 *
 * @param array<string,mixed> $o
 * @return array<string,mixed>
 */
function _profileEntry(string $section, string $key, string $type, array $o): array
{
    $e = [
        'id'             => $section . '.' . $key,
        'section'        => $section,
        'key'            => $key,
        'type'           => $type,
        'default'        => null,
        'scope'          => 'device',
        'platforms'      => ['all'],
        'storage'        => 'none',
        'sync'           => 'none',
        'cap'            => null,
        'export'         => false,
        'erase'          => 'none',
        'claim'          => false,
        'clearAtSignOut' => false,
        'cookie'         => false,
        'legacyWebKey'   => null,
        'since'          => 1,
    ];
    return array_merge($e, $o);
}

/** An account-scope, small-item setting that syncs through profile_sync. */
function _profileAccount(string $section, string $key, string $type, array $o): array
{
    return _profileEntry($section, $key, $type, array_merge([
        'scope'   => 'account',
        'storage' => 'profile_items',
        'sync'    => 'profile_sync',
        'export'  => true,
        'erase'   => 'delete',
        'claim'   => false,
    ], $o));
}

/**
 * Every entry, in a stable order, keyed by id.
 *
 * @return array<string,array<string,mixed>>
 */
function profileRegistry(): array
{
    static $reg = null;
    if ($reg !== null) {
        return $reg;
    }
    $display = [
        'fontSize'         => ['type' => 'float', 'min' => 0.5, 'max' => 5.0],
        'lineSpacing'      => ['type' => 'enum', 'allowed' => ['compact', 'normal', 'spacious']],
        'showVerseNumbers' => ['type' => 'bool'],
        'highlightChorus'  => ['type' => 'bool'],
        'autoScrollSpeed'  => ['type' => 'float', 'min' => 0.0, 'max' => 1000.0],
    ];
    $entries = [
        /* ---- the fourteen web display settings (same set as settings-sync-registry.js) ---- */
        _profileAccount('appearance', 'theme', 'enum', [
            'allowed' => ['system', 'light', 'dark', 'high-contrast'], 'default' => 'system',
            'platforms' => ['web', 'apple'], 'legacyWebKey' => 'ihymns_theme', 'cookie' => true, 'claim' => true,
        ]),
        _profileAccount('appearance', 'fontSize', 'int', [
            'min' => 14, 'max' => 28, 'step' => 2, 'from' => 14, 'default' => 18,
            'platforms' => ['web'], 'legacyWebKey' => 'ihymns_fontSize', 'cookie' => true, 'claim' => true,
        ]),
        _profileAccount('appearance', 'reduceMotion', 'bool', [
            'default' => false, 'legacyWebKey' => 'ihymns_reduceMotion', 'cookie' => true, 'claim' => true,
        ]),
        _profileAccount('appearance', 'reduceTransparency', 'bool', [
            'default' => false, 'platforms' => ['web'], 'legacyWebKey' => 'ihymns_reduceTransparency', 'cookie' => true, 'claim' => true,
        ]),
        _profileAccount('appearance', 'transition', 'enum', [
            'allowed' => ['none', 'fade', 'crossfade', 'slide', 'scale', 'lift', 'depth', 'blur'], 'default' => 'none',
            'platforms' => ['web'], 'legacyWebKey' => 'ihymns_transition', 'cookie' => true, 'claim' => true,
        ]),
        _profileAccount('library', 'defaultSongbook', 'string', [
            'pattern' => '^[A-Za-z0-9]{1,10}$', 'maxLength' => 10, 'default' => null,
            'legacyWebKey' => 'ihymns_default_songbook', 'cookie' => true, 'claim' => true,
        ]),
        _profileAccount('library', 'autoUpdateSongs', 'bool', [
            'default' => true, 'platforms' => ['web'], 'legacyWebKey' => 'ihymns_auto_update_songs', 'cookie' => true, 'claim' => true,
        ]),
        _profileAccount('search', 'numpadLiveSearch', 'bool', [
            'default' => false, 'platforms' => ['web'], 'legacyWebKey' => 'ihymns_numpad_live_search', 'cookie' => true, 'claim' => true,
        ]),
        _profileAccount('search', 'includeLyrics', 'bool', [
            'default' => false, 'legacyWebKey' => 'ihymns_search_lyrics', 'cookie' => true, 'claim' => true,
        ]),
        _profileAccount('reading', 'display', 'json', [
            'shape' => $display, 'default' => null,
            'platforms' => ['web'], 'legacyWebKey' => 'ihymns_display', 'cookie' => true, 'claim' => true,
        ]),
        _profileAccount('appearance', 'cvd', 'enum', [
            'allowed' => ['protanopia', 'deuteranopia', 'tritanopia', 'achromatopsia'], 'default' => null,
            'platforms' => ['web', 'apple'], 'legacyWebKey' => 'ihymns_cvd_mode', 'cookie' => true, 'claim' => true,
        ]),
        _profileAccount('appearance', 'linkEmphasis', 'enum', [
            'allowed' => ['on'], 'default' => null,
            'platforms' => ['web'], 'legacyWebKey' => 'ihymns_link_emphasis', 'cookie' => true, 'claim' => true,
        ]),
        _profileAccount('input', 'keyboardShortcuts', 'bool', [
            'default' => true, 'platforms' => ['web'], 'legacyWebKey' => 'ihymns_keyboardShortcuts', 'cookie' => true, 'claim' => true,
        ]),
        _profileAccount('live', 'idleTimeoutMins', 'int', [
            'min' => 5, 'max' => 240, 'step' => 1, 'from' => 5, 'default' => null,
            'platforms' => ['web'], 'legacyWebKey' => 'liveIdleTimeoutMins', 'cookie' => true, 'claim' => true,
        ]),

        /* ---- chord display (#2176): follow the account, but never the shared cookie ---- */
        _profileAccount('chords', 'notation', 'enum', [
            'allowed' => ['letters', 'nashville', 'solfege', 'solfege-fixed'], 'default' => 'letters',
            'legacyWebKey' => 'ihymns_chord_notation', 'claim' => true,
        ]),
        _profileAccount('chords', 'columns', 'bool', [
            'default' => false, 'platforms' => ['web'], 'legacyWebKey' => 'ihymns_chord_columns', 'claim' => true,
        ]),

        /* ---- the Apple app's reading preferences (the range is confirmed when the Apple adapter, step I4, is built) ---- */
        _profileAccount('reading', 'textScale', 'float', [
            'min' => 0.5, 'max' => 5.0, 'default' => 1.0, 'platforms' => ['apple'],
        ]),
        _profileAccount('reading', 'showChords', 'bool', [
            'default' => true, 'platforms' => ['apple'],
        ]),
        _profileAccount('reading', 'dyslexia', 'bool', [
            'default' => false, 'platforms' => ['apple'],
        ]),

        /* ---- the person's choice of period for "Your most viewed" (#2175, decision O5) ---- */
        _profileAccount('home', 'mostViewedPeriod', 'enum', [
            'allowed' => ['30d', '90d', '12m', 'all'], 'default' => '12m',
            'legacyWebKey' => 'ihymns_most_viewed_period',
        ]),

        /* ---- #2177 (PR 2b, schema version 2): small personal things that now follow the account ---- */
        /* The songbooks a person opened lately (the web keeps 5; the cap leaves room for a bigger list on an app).
           The whole list is one item: losing a single entry to a race is harmless (plan question 7.6). */
        _profileAccount('library', 'recentSongbooks', 'list', [
            'item' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{1,10}$', 'maxLength' => 10], 'maxItems' => 20, 'cap' => 20,
            'default' => null, 'legacyWebKey' => 'ihymns_recent_songbooks', 'clearAtSignOut' => true, 'since' => 2,
        ]),
        /* The key, capo and octave a person chose for each song. A MAP: one stored row per song, so two devices
           changing two different songs never fight. All three at zero means "no choice": that is a delete, not a set. */
        _profileAccount('songPrefs', '*', 'map', [
            'itemKeyPattern' => '^[A-Z0-9]{1,10}-[0-9]{1,6}$',   /* ONE canonical case (upper): `mp-1` and `MP-1` must never be two items. The server turns a lower-case key into this before checking. */
            'item' => ['type' => 'json', 'shape' => [
                'transpose' => ['type' => 'int', 'min' => -11, 'max' => 11, 'step' => 1, 'from' => -11],
                'capo'      => ['type' => 'int', 'min' => 0, 'max' => 11, 'step' => 1, 'from' => 0],
                'octave'    => ['type' => 'int', 'min' => -2, 'max' => 2, 'step' => 1, 'from' => -2],
            ]],
            'maxItems' => 2000, 'cap' => 2000, 'default' => null, 'since' => 2,
        ]),
        /* Does the person want their recent searches kept in their account? Off unless they choose (decision for #2177). */
        _profileAccount('privacy', 'syncSearchHistory', 'bool', [
            'default' => false, 'since' => 2,
        ]),
        /* #2300 W14, schema version 3: "Pause history". While it is on, the SERVER leaves the person's name off every new
           song view (the view still counts, so song totals stay right). Works even where the wider settings sync is off:
           the song_history_pause action saves it straight to the account, and song_view / song_history_backfill read it
           there (includes/history_controls.php). Like privacy.syncSearchHistory, the browser's copy is set aside at sign-out
           by PERSONAL_DATA_KEYS (account-data-owner.js), not by the clearAtSignOut flag, which is only for saved content and lists. */
        _profileAccount('privacy', 'pauseHistory', 'bool', [
            'default' => false, 'legacyWebKey' => 'ihymns_pause_history', 'since' => 3,
        ]),
        /* #2300 W3, schema version 4: the churches this person has already been asked, once, whether the church's administrators
           may help them back in if they forget their password. It only remembers that the question was SHOWN (so a person who
           said no, or closed it, is not asked again); the answer itself is kept on the server per church. Web only. The list of
           church ids is one item, like recentSongbooks; set aside at sign-out by PERSONAL_DATA_KEYS (account-data-owner.js). */
        _profileAccount('privacy', 'resetHelpAsked', 'list', [
            'item' => ['type' => 'int', 'min' => 1, 'max' => 2147483647, 'step' => 1, 'from' => 1], 'maxItems' => 50, 'cap' => 50,
            'platforms' => ['web'], 'default' => null, 'legacyWebKey' => 'ihymns_reset_help_asked', 'since' => 4,
        ]),
        /* #2416 W4, schema version 5 (D-128 answers 4 and 5): the person's two offline-download switches. BOTH default to OFF
           and are only ever turned on by the person. They follow the account so a second device honours the same choice.
           offline.finishAlert: "Tell me when it finishes" - a notice on THIS device when a download ends and iHymns is not on
           screen. The browser's or phone's own permission is asked only when the person turns it on; nothing is sent to us.
           offline.progressPush: let our server update the download progress card on a Lock Screen while the app is asleep. It
           needs the phone to tell the server the songbook name, the counts and a card address (never a song title), which is why
           it is a separate switch and is stated on the privacy page. Used by the iPhone and iPad app; the website only stores the
           choice, and nothing is sent yet. Web only for now: the Apple app gains its binding with its own steps (A5, A6). */
        _profileAccount('offline', 'finishAlert', 'bool', [
            'default' => false, 'platforms' => ['web'], 'legacyWebKey' => 'ihymns_offline_finish_alert', 'since' => 5,
        ]),
        _profileAccount('offline', 'progressPush', 'bool', [
            'default' => false, 'platforms' => ['web'], 'legacyWebKey' => 'ihymns_offline_progress_push', 'since' => 5,
        ]),
        /* #2486 (D-197), schema version 6: what the person wants written in ProPresenter's Album box. `off`; `own` with a row of
           parts (a tag or fixed text, each with its punctuation); or `org` with the number of the church whose default to follow.
           A tag name is checked by SHAPE, not against a list, so an older page keeps a choice holding a newer tag. The browser's
           maker (manage/editor/pp7-album-text.js) and the server's church-default check use the same limits. It can hold the
           person's own words and their church, so it is set aside at sign-out (PERSONAL_DATA_KEYS). Web only. */
        _profileAccount('export', 'pp7Album', 'json', [
            'shape' => [
                'mode'  => ['type' => 'enum', 'allowed' => ['off', 'own', 'org']],
                'org'   => ['type' => 'int', 'min' => 1, 'max' => 2147483647, 'step' => 1, 'from' => 1],
                'parts' => ['type' => 'list', 'maxItems' => 12, 'item' => ['type' => 'json', 'shape' => [
                    'k'      => ['type' => 'string', 'pattern' => '^[A-Za-z][A-Za-z0-9]{0,30}(\\.[A-Za-z][A-Za-z0-9]{0,30}){0,2}$', 'maxLength' => 94],
                    'join'   => ['type' => 'string', 'pattern' => '^[^\\x00-\\x1F\\x7F]*$', 'maxLength' => 12],
                    'before' => ['type' => 'string', 'pattern' => '^[^\\x00-\\x1F\\x7F]*$', 'maxLength' => 12],
                    'after'  => ['type' => 'string', 'pattern' => '^[^\\x00-\\x1F\\x7F]*$', 'maxLength' => 12],
                    'v'      => ['type' => 'string', 'pattern' => '^[^\\x00-\\x1F\\x7F]*$', 'maxLength' => 60],
                ]]],
            ],
            'maxBytes' => 4096, 'default' => null, 'platforms' => ['web'], 'legacyWebKey' => 'ihymns_pp7_album',
            'claim' => true, 'since' => 6,
        ]),
        /* #2569 (D-240), schema version 7: the person's usual lines per slide for presentation exports. `own` with a number (0 is the
           whole section) and, if not the strict count,
           what happens to a leftover line (D-241); or `org` with the number of the church to follow. Removed means not set, which follows the church. It can
           name a church, so it is set aside at sign-out (PERSONAL_DATA_KEYS). Web only. */
        _profileAccount('export', 'linesPerSlide', 'json', [
            'shape' => [
                'mode'  => ['type' => 'enum', 'allowed' => ['own', 'org']],
                'lines' => ['type' => 'int', 'min' => 0, 'max' => 20, 'step' => 1, 'from' => 0],
                'leftover' => ['type' => 'enum', 'allowed' => ['strict', 'even', 'join']],
                'org'   => ['type' => 'int', 'min' => 1, 'max' => 2147483647, 'step' => 1, 'from' => 1],
            ],
            'maxBytes' => 128, 'default' => null, 'platforms' => ['web'], 'legacyWebKey' => 'ihymns_lines_per_slide',
            'claim' => true, 'since' => 7,
        ]),
        /* The recent searches themselves. Only ever sent while privacy.syncSearchHistory is on; cleared at sign-out. */
        _profileAccount('history', 'searches', 'list', [
            'item' => ['type' => 'string', 'maxLength' => 100], 'maxItems' => 20, 'cap' => 20,
            /* 20 searches of 100 characters can be far more than the 4 KiB the server stores for one item (a CJK character is
               3 bytes, an emoji 4), so the size is part of the rule: a longer list is invalid, and a client trims to fit. */
            'maxBytes' => 4096,
            'default' => null, 'clearAtSignOut' => true, 'since' => 2,
        ]),

        /* ---- content: favourites, set lists, custom tags and history keep their own tables and their
               own sync protocol. They are listed so sign-out clearing reads ONE list (decision O2). ---- */
        _profileEntry('content', 'favorites', 'list', [
            'scope' => 'account', 'storage' => 'table:tblUserFavorites', 'sync' => 'content_sync', 'cap' => 500,
            'export' => true, 'erase' => 'delete', 'claim' => true, 'clearAtSignOut' => true,
            'legacyWebKey' => 'ihymns_favorites', 'item' => ['type' => 'string'], 'maxItems' => 500,
        ]),
        _profileEntry('content', 'setlists', 'list', [
            'scope' => 'account', 'storage' => 'table:tblUserSetlists', 'sync' => 'content_sync', 'cap' => null,
            'export' => true, 'erase' => 'delete', 'claim' => true, 'clearAtSignOut' => true,
            'legacyWebKey' => 'ihymns_setlists', 'item' => ['type' => 'json'], 'maxItems' => null,
        ]),
        _profileEntry('content', 'customTags', 'list', [
            'scope' => 'account', 'storage' => 'table:tblUserCustomTags', 'sync' => 'content_sync', 'cap' => 200,
            'export' => true, 'erase' => 'delete', 'claim' => true, 'clearAtSignOut' => true,
            'legacyWebKey' => 'ihymns_custom_tags', 'item' => ['type' => 'string'], 'maxItems' => 200,
        ]),
        _profileEntry('content', 'history', 'list', [
            'scope' => 'account', 'storage' => 'table:tblSongHistory', 'sync' => 'content_sync', 'cap' => 50,
            'export' => true, 'erase' => 'unlink', 'claim' => true, 'clearAtSignOut' => true,
            'legacyWebKey' => 'ihymns_history', 'item' => ['type' => 'string'], 'maxItems' => 50,
        ]),

        /* ---- device scope: documentation only. These NEVER leave the device. ---- */
        _profileEntry('device', 'midiPedal', 'bool', ['default' => false, 'platforms' => ['web'], 'legacyWebKey' => 'ihymns_midiPedal']),
        _profileEntry('device', 'offlineIncludeAudio', 'bool', ['default' => false, 'platforms' => ['web'], 'legacyWebKey' => 'ihymns_offline_include_audio']),
        _profileEntry('device', 'analyticsConsent', 'string', ['platforms' => ['web', 'apple'], 'legacyWebKey' => 'ihymns_analytics_consent', 'pattern' => '^[a-z]{1,16}$', 'maxLength' => 16]),
        _profileEntry('device', 'disclaimerAccepted', 'bool', ['default' => false, 'platforms' => ['web'], 'legacyWebKey' => 'ihymns_disclaimer_accepted']),
        _profileEntry('device', 'pwaBannerDismissed', 'bool', ['default' => false, 'platforms' => ['web'], 'legacyWebKey' => 'ihymns_pwa_banner_dismissed']),
        _profileEntry('device', 'searchHistory', 'list', ['platforms' => ['web', 'apple'], 'legacyWebKey' => 'ihymns_search_history', 'item' => ['type' => 'string'], 'maxItems' => 20]),
        _profileEntry('device', 'syncBookkeeping', 'json', ['platforms' => ['web'], 'legacyWebKey' => 'ihymns_xsite_stamps', 'shape' => []]),
        _profileEntry('device', 'ownerId', 'string', ['platforms' => ['web'], 'legacyWebKey' => 'ihymns_owner_id', 'pattern' => '^[A-Za-z0-9-]{8,64}$', 'maxLength' => 64]),
    ];
    $reg = [];
    foreach ($entries as $e) {
        $reg[$e['id']] = $e;
    }
    return $reg;
}

/** The schema version: how many ADDITIONS the list has had. A client compares it to what it bundled. */
function profileRegistryVersion(): int
{
    return PROFILE_REGISTRY_SCHEMA_VERSION;
}

/**
 * Renamed entries: old id => new id. Empty today (version 1). A rename is a NEW
 * entry plus a row here, never an edit of an existing id.
 *
 * @return array<string,string>
 */
function profileRegistryAliases(): array
{
    return [];
}

/**
 * One entry by section and key, or null when unknown (an old alias is followed).
 *
 * A section with a map entry (`section.*`) has no other entries, so when the exact id
 * is not found the map entry for that section answers instead: "songPrefs" + "MP-1008"
 * is the map entry itself, and the caller then checks the item key with
 * profileRegistryMapItemKeyValid(). Exact ids always win, so asking for the key '*'
 * returns the map entry too.
 *
 * @return ?array<string,mixed>
 */
function profileRegistryEntry(string $section, string $key): ?array
{
    $id = $section . '.' . $key;
    $reg = profileRegistry();
    $id = profileRegistryAliases()[$id] ?? $id;
    if (isset($reg[$id])) {
        return $reg[$id];
    }
    $map = $reg[$section . '.*'] ?? null;
    return ($map !== null && ($map['type'] ?? '') === 'map') ? $map : null;
}

/** Is `$itemKey` an acceptable item key for this map entry? (An item key is never '*' itself.) */
function profileRegistryMapItemKeyValid(array $entry, string $itemKey): bool
{
    if (($entry['type'] ?? '') !== 'map' || $itemKey === '') { return false; }
    /* `D` makes `$` the true end (no trailing newline), as in the string rule. */
    return preg_match('/' . str_replace('/', '\/', (string)($entry['itemKeyPattern'] ?? '^$')) . '/D', $itemKey) === 1;
}

/**
 * PURE: is this value of a map item "no choice at all"? For the key, capo and octave of a song that means an empty object
 * or every given number equal to zero - the same as a song the person never set anything for. Such a value is never stored:
 * the sync turns it into a removal (so the table never fills with rows that say nothing).
 *
 * @param array<string,mixed> $entry the map entry
 */
function profileRegistryMapItemIsEmpty(array $entry, mixed $value): bool
{
    if (($entry['type'] ?? '') !== 'map' || (($entry['item']['type'] ?? '') !== 'json') || !is_array($value) || ($value !== [] && array_is_list($value))) {
        return false;
    }
    foreach ($value as $v) {
        if (!(is_int($v) || is_float($v)) || $v != 0) { return false; }
    }
    return true;
}

/**
 * PURE: how many bytes a value takes as stored JSON text. The ONE encoder flags (the same ones the server stores with),
 * so the size a rule checks is the size that is stored. (Kept here, not in profile_sync.php, because the registry must not need it.)
 */
function profileRegistryEncodedBytes(mixed $value): int
{
    return strlen((string)json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/**
 * PURE: is `$value` acceptable for this spec? `$spec` is an entry, or a nested
 * spec inside a json shape or list item.
 *
 * Canonical values are real JSON types: a bool is `true`/`false`, a number is an
 * int or float, an enum or string is a string. A client that stores text (the web's
 * localStorage) converts before sending. `null` is never a valid VALUE: "no value"
 * is a delete, not a set.
 *
 * @param array<string,mixed> $spec
 */
function profileValidateSpec(array $spec, mixed $value): bool
{
    if (isset($spec['maxBytes']) && profileRegistryEncodedBytes($value) > (int)$spec['maxBytes']) { return false; }
    switch ($spec['type'] ?? '') {
        case 'bool':
            return is_bool($value);
        case 'int':
            if (!is_int($value)) { return false; }
            $step = (int)($spec['step'] ?? 1);
            $from = (int)($spec['from'] ?? ($spec['min'] ?? 0));
            return $value >= (int)$spec['min'] && $value <= (int)$spec['max'] && $step >= 1 && (($value - $from) % $step) === 0;
        case 'float':
            if (!is_int($value) && !is_float($value)) { return false; }
            return is_finite((float)$value) && (float)$value >= (float)$spec['min'] && (float)$value <= (float)$spec['max'];
        case 'enum':
            return is_string($value) && in_array($value, (array)$spec['allowed'], true);
        case 'string':
            if (!is_string($value) || $value === '') { return false; }
            if (isset($spec['maxLength']) && mb_strlen($value) > (int)$spec['maxLength']) { return false; }
            /* The pattern is stored WITHOUT delimiters so a JavaScript or Swift client can
               use the same text. `D` makes `$` mean the true end (no trailing newline). */
            return !isset($spec['pattern']) || preg_match('/' . str_replace('/', '\/', (string)$spec['pattern']) . '/D', $value) === 1;
        case 'json':
            if (!is_array($value) || ($value !== [] && array_is_list($value))) { return false; }
            $shape = (array)($spec['shape'] ?? []);
            if ($shape === []) { return true; }   /* an open object: any shape (device bookkeeping only) */
            foreach ($value as $k => $v) {
                if (!isset($shape[$k]) || !profileValidateSpec($shape[$k], $v)) { return false; }
            }
            return true;
        case 'map':
            /* A whole map in one value (used by an export or a snapshot, not by profile_sync, which writes one item at a time). */
            if (!is_array($value) || ($value !== [] && array_is_list($value))) { return false; }
            if (isset($spec['maxItems']) && count($value) > (int)$spec['maxItems']) { return false; }
            foreach ($value as $k => $v) {
                if (!profileRegistryMapItemKeyValid($spec, (string)$k) || !profileValidateSpec((array)$spec['item'], $v)) { return false; }
            }
            return true;
        case 'list':
            if (!is_array($value) || !array_is_list($value)) { return false; }
            if (isset($spec['maxItems']) && $spec['maxItems'] !== null && count($value) > (int)$spec['maxItems']) { return false; }
            foreach ($value as $v) {
                if (!profileValidateSpec((array)$spec['item'], $v)) { return false; }
            }
            return true;
    }
    return false;
}

/** Is `$value` valid for the entry `section.key`? An unknown entry is never valid. */
function profileRegistryValidate(string $section, string $key, mixed $value): bool
{
    $e = profileRegistryEntry($section, $key);
    if ($e === null) { return false; }
    /* An item of a map: the key must look right AND the value must be a valid ONE item. */
    if (($e['type'] ?? '') === 'map' && $key !== '*') {
        return profileRegistryMapItemKeyValid($e, $key) && profileValidateSpec((array)$e['item'], $value);
    }
    return profileValidateSpec($e, $value);
}

/**
 * The public projection: every entry with the server-only fields removed, plus
 * the schema version. This is what `profile_schema` serves and what the Apple
 * snapshot holds. Constraint fields and the order are exactly as in the registry.
 *
 * @return array{schemaVersion:int, entries:list<array<string,mixed>>, aliases:array<string,string>}
 */
function profileRegistryPublic(): array
{
    $entries = [];
    foreach (profileRegistry() as $e) {
        foreach (PROFILE_SERVER_ONLY_FIELDS as $f) { unset($e[$f]); }
        /* An open object (no listed keys) must travel as `{}` (a map), never `[]`
           (a list): a native client decodes `shape` as a dictionary. */
        if (array_key_exists('shape', $e) && $e['shape'] === []) { $e['shape'] = new \stdClass(); }
        $entries[] = $e;
    }
    return ['schemaVersion' => profileRegistryVersion(), 'entries' => $entries, 'aliases' => profileRegistryAliases()];
}

/**
 * The ETag for the public answer (step C5). It covers the whole answer AND the
 * response-shape version (a v2 client gets an envelope, so two shapes must never
 * share a tag). Defined here, once, so the endpoint and its test cannot disagree.
 *
 * @param array<string,mixed> $publicData as returned by profileRegistryPublic(), after the
 *                                        empty alias map has been turned into an object
 */
function profileRegistryEtag(array $publicData, int $apiVersion): string
{
    $json = json_encode($publicData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return '"' . substr(hash('sha256', $json . '|v' . $apiVersion), 0, 32) . '"';
}
