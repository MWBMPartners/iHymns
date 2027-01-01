/**
 * iHymns — Shared Constants
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * Centralised localStorage key names and other shared constants.
 * All modules import keys from here to prevent key-name drift (#139).
 */

/* ── localStorage Keys ─────────────────────────────────────────────────── */

/* Core data */
/**
 * The device details every BROWSER sign-in must send (login, register, emailed link or code, Apple on the web).
 * ELI5: a browser says "I am the web" so the server never mistakes its sign-in for an Apple app's, and the
 * "give this device its own sign-in" actions refuse it. Native apps send their own platform instead.
 * A guard (tests/test-web-signin-platform.js) finds every browser sign-in call from the tree and fails if one
 * leaves this out. Rule #55.
 */
export const WEB_DEVICE_DETAILS = Object.freeze({ platform: 'web' });

export const STORAGE_FAVORITES      = 'ihymns_favorites';
export const STORAGE_SETLISTS       = 'ihymns_setlists';
export const STORAGE_HISTORY        = 'ihymns_history';
export const STORAGE_SEARCH_HISTORY = 'ihymns_search_history';
/* "Keep my recent searches in my account" (PR 2b, #2177; registry entry privacy.syncSearchHistory). 'true' when the
   person switched it on, absent when off (the default). It decides whether the recent-searches list above travels to
   the account at all. */
export const STORAGE_SYNC_SEARCH_HISTORY = 'ihymns_sync_search_history';
export const STORAGE_CUSTOM_TAGS    = 'ihymns_custom_tags';
/* What ProPresenter's Album box says (#2486). manage/editor/pp7-looks.js is a
   classic script and spells the same key itself (tests/test-pp7-looks.js). */
export const STORAGE_PP7_ALBUM = 'ihymns_pp7_album';
/* Set when the Album choice was saved on a page with no account sync (the
   editors), so the next page that has it sends the choice on. */
export const STORAGE_PP7_ALBUM_UNSENT = 'ihymns_pp7_album_unsent';
/* The person's usual lines per slide (#2569), its "not sent yet" mark, and the
   number the song editor kept before (moved over once). manage/editor/
   slide-lines.js is a classic script and spells the same keys itself
   (tests/test-slide-lines-sync.js). */
export const STORAGE_LINES_PER_SLIDE = 'ihymns_lines_per_slide';
export const STORAGE_LINES_PER_SLIDE_UNSENT = 'ihymns_lines_per_slide_unsent';
export const STORAGE_LINES_PER_SLIDE_OLD = 'ihymns_export_lines_per_slide';
export const STORAGE_LINES_PER_SLIDE_MOVED = 'ihymns_lines_per_slide_moved';
export const STORAGE_OWNER_ID       = 'ihymns_owner_id';

/* Per-device flag: set once the local recently-viewed history has been
   pushed to the server (tblSongHistory) for the signed-in account, so the
   one-time backfill doesn't re-stack rows on every login (WS-G #1019). */
export const STORAGE_HISTORY_BACKFILLED = 'ihymns_history_backfilled';

/* #2300 W14 — "Pause history" (registry entry privacy.pauseHistory). 'true' while the person has paused their viewing history:
   this browser stops adding to its own Recently Viewed list, and the server leaves the person's name off new views. */
export const STORAGE_PAUSE_HISTORY = 'ihymns_pause_history';
/* #2300 W14 — removals from the viewing history that have not reached the account yet (a clear or a per-song remove made
   offline). A JSON list of {op:'clear'} / {op:'remove', songId}. Personal, so it is set aside at sign-out with the rest
   (and counted as unsent by the sign-out guard): without that, person A's waiting "clear" could run on person B's account. */
export const STORAGE_HISTORY_OPS_UNSENT = 'ihymns_history_ops_unsent';

/* #2300 W3 — the churches this person has already been asked, once, whether the church's administrators may help them back in
   (registry entry privacy.resetHelpAsked). A JSON list of church ids. Only remembers that the question was SHOWN. Personal, so it
   is set aside at sign-out with the rest. */
export const STORAGE_RESET_HELP_ASKED = 'ihymns_reset_help_asked';

/* User preferences */
/* #2280 — which kind of viewer the server last said this browser is ('public-domain' | 'licensed'); not personal data. */
export const STORAGE_CONTENT_SCOPE      = 'ihymns_content_scope';
export const STORAGE_THEME              = 'ihymns_theme';
export const STORAGE_FONT_SIZE          = 'ihymns_fontSize';
export const STORAGE_REDUCE_MOTION      = 'ihymns_reduceMotion';
export const STORAGE_REDUCE_TRANSPARENCY = 'ihymns_reduceTransparency';
export const STORAGE_TRANSITION         = 'ihymns_transition';
export const STORAGE_DEFAULT_SONGBOOK   = 'ihymns_default_songbook';
export const STORAGE_AUTO_UPDATE_SONGS  = 'ihymns_auto_update_songs';
export const STORAGE_NUMPAD_LIVE_SEARCH = 'ihymns_numpad_live_search';
export const STORAGE_SEARCH_LYRICS      = 'ihymns_search_lyrics';
export const STORAGE_DISPLAY            = 'ihymns_display';
/* NOTE the odd value: this key predates the `ihymns_` convention and is
   already written into real users' browsers, so renaming it would silently
   reset everyone's language filter. The CONSTANT is what new code must use —
   it was a raw literal in three separate modules before #1031, which is the
   same drift class as the raw event names #1581 banned. */
export const STORAGE_LANGUAGE_FILTER    = 'songbook-language-filter';
/* Playlist context for setlist playback (#1533).
   sessionStorage, NOT localStorage — deliberately. "I am currently working
   through this setlist" is a property of THIS TAB's browsing session, not a
   durable preference. localStorage would silently resurrect a service from
   last Sunday the next time the user opened a song, and would leak the
   context between tabs where someone is comparing two lists. */
export const STORAGE_PLAYLIST_CONTEXT   = 'ihymns_playlist_context';

/* Service mode record (#2305, D-037, plan phase W2a): which set list the
   person is running as a service, the slot they are on, and until when they
   may resume it (the end of the local day). localStorage, unlike the playlist
   context above, so "Resume" survives closing the tab. It names a person's own
   set list, so it is personal data: PERSONAL_DATA_KEYS in account-data-owner.js
   sets it aside and clears it at sign-out (rule #54). */
export const STORAGE_SERVICE_MODE       = 'ihymns_service_mode';

/* Shared set-list id grammar (#1791) — the CLIENT mirror of PHP
   sharedSetlistSafeShareId()'s `^[A-Za-z0-9_-]{6,64}$`. Matches a server
   share-id (legacy 8-hex OR a base64url capability token) and, crucially,
   does NOT match a legacy base64 blob (those carry `+`/`/`/`=` and run far
   longer than 64 chars) — so the shared page still routes an old inline-payload
   link to parseLegacySharedSetlist().

   Three separate places decide what a valid share code looks like: this one,
   the server fold named above, and the `/setlist/shared/<code>` route in
   index.php. What holds them together is not this comment — it is
   tests/php/test-setlist-share-tokens.php, which reads all three out of the
   tree on every run and makes them answer the same yes/no about the same list
   of candidate codes. (Until #2110 that sentence named a guard that had never
   been written, which is worse than saying nothing: a reviewer reads it and
   reasonably stops checking.) */
export const SHARE_ID_RE = /^[A-Za-z0-9_-]{6,64}$/;

/* Status & consent */
export const STORAGE_ANALYTICS_CONSENT  = 'ihymns_analytics_consent';
export const STORAGE_ANALYTICS_DEBUG    = 'ihymns_analytics_debug';
export const STORAGE_DISCLAIMER_ACCEPTED = 'ihymns_disclaimer_accepted';
export const STORAGE_PWA_BANNER_DISMISSED = 'ihymns_pwa_banner_dismissed';

export const STORAGE_RECENT_SONGBOOKS = 'ihymns_recent_songbooks';

/* #1786 Option B — the public card/list "Sort ▾" control's saved spec, one
   JSON blob keyed by surface id: `{ "<surface>": [{key,dir},…] }`. Device
   copy for anonymous users / first-paint; signed-in users additionally sync
   this SAME shape through the `list_sorts` namespace of the existing
   `user_settings` endpoint (#1671 F5) — see js/modules/list-sort.js. */
export const STORAGE_LIST_SORT = 'ihymns_list_sorts';

/* Auth (cross-subdomain SPA session token + cached user object) */
export const STORAGE_AUTH_TOKEN         = 'ihymns_auth_token';
export const STORAGE_AUTH_USER          = 'ihymns_auth_user';

/* Sync watermarks (#1649) — the DB-clock reading returned by the last
   SUCCESSFULLY-ABSORBED sync response, echoed back to the server as `since`
   on the next sync. The server refuses to delete rows written after it, which
   is what stops a stale device wiping another device's newer additions.
   Written ONLY by _absorbSetlistSync() / _absorbFavoritesSync() in
   user-auth.js — advancing one of these without also absorbing the returned
   list would mark unseen rows as "seen" and delete them a cycle later. */
export const STORAGE_SETLISTS_SYNCED_AT  = 'ihymns_setlists_synced_at';
export const STORAGE_FAVORITES_SYNCED_AT = 'ihymns_favorites_synced_at';

/* Favourites the person added / removed ON PURPOSE on this device that the server has not yet
   acknowledged (account/profile rewrite PR 2a, step 2a-4). The client half of the favourites delete
   markers: the server distinguishes a protocol-2 client by the PRESENCE of a `deleted` key, and uses
   `added` to tell "added back on purpose" from "an old copy that still holds it".
   PERSISTED, like STORAGE_SETLISTS_DELETED, so a removal made offline (or just before the tab closed)
   is still announced. Recorded even when signed out, capped at 500 each (newest kept). Both keys are
   PERSONAL DATA (account-data-owner.js stashes and clears them with the favourites), and a sync clears
   only the ids it actually sent. */
export const STORAGE_FAVORITES_ADDED   = 'ihymns_favorites_added';
export const STORAGE_FAVORITES_DELETED = 'ihymns_favorites_deleted';

/* The period picked on the home page's "Your most viewed" card (30d | 90d | 12m | all). A device
   choice for now (PR 2a, 2a-7); the registry entry home.mostViewedPeriod will carry it to the account. */
export const STORAGE_MOST_VIEWED_PERIOD = 'ihymns_most_viewed_period';

/* The profile sync's own bookkeeping (PR 2b, 2b-5; js/modules/profile-sync.js).
   OUTBOX: the small personal changes this device has made and the server has not yet confirmed. It
   survives a reload and being offline. CURSOR: how far this device has read the person's profile.
   Both name the person they belong to INSIDE the stored value and are dropped when a different person
   signs in on the same device (A7), so one person's pending changes are never sent to another's account.
   SCHEMA: the last good copy of the server's list of personal settings (`profile_schema`) with its tag,
   so the app still starts offline. None of the three travels in the shared settings cookie. */
export const STORAGE_PROFILE_OUTBOX = 'ihymns_profile_outbox';
export const STORAGE_PROFILE_CURSOR = 'ihymns_profile_cursor';
export const STORAGE_PROFILE_SCHEMA = 'ihymns_profile_schema';

/* Pending explicit set-list deletions (#1661) — the ids this device has
   deleted but not yet had acknowledged by a successful sync.
   PERSISTED, not in-memory, and that is the whole point: a deletion made
   offline, or one made a millisecond before the tab is closed, must still be
   announced. Under sync protocol 2 the server no longer infers deletion from
   a set list being absent from the payload, so if this queue were lost the
   deletion would simply never reach the server — and the next reconcile would
   hand the set list straight back. Cleared only by the ids the server has
   actually accepted (see UserAuth.syncSetlists). */
export const STORAGE_SETLISTS_DELETED    = 'ihymns_setlists_deleted';

/* "This store has edits the account has not been told about" marks (PR 2c review, epic #2180; js/modules/unsent-edits.js).
   One per store: set lists, favourites (adds, removals and tag edits) and the custom-tag pool. The value is a stamp that
   changes on every local edit; a push clears the mark only if the stamp is still the one it started with, so an edit made
   while the push was in the air keeps the mark. Sign-out counts these as "not sent yet" (sign-out-guard.js). PERSONAL DATA:
   stashed and cleared with the lists they describe (account-data-owner.js). */
export const STORAGE_SETLISTS_UNSENT    = 'ihymns_setlists_unsent';
export const STORAGE_FAVORITES_UNSENT   = 'ihymns_favorites_unsent';
export const STORAGE_CUSTOM_TAGS_UNSENT = 'ihymns_custom_tags_unsent';

/* Whose saved songs are currently on THIS device (account/profile rewrite A7,
   epic #2180). The id of the account whose favourites, set lists, custom tags
   and history the device's local copies belong to, recorded when that account's
   data was last absorbed. If a DIFFERENT person signs in on the same device, the
   previous person's data is moved aside (see js/modules/account-data-owner.js)
   instead of being merged into the new account. DEVICE-LOCAL BY DESIGN: it names
   an account, so it must never travel in the shared settings cookie (it is not
   in settings-sync-registry.js, and the name contains "owner_id" so the
   registry guard treats it as private). */
export const STORAGE_DATA_OWNER_UID     = 'ihymns_data_owner_id';

/* The one safe-keeping place for the previous person's data on a shared device
   (A7). Full key is this prefix plus the account id; at most ONE exists. */
export const STORAGE_STASH_PREFIX       = 'ihymns_stash_';

/* "Keep only on this device" (#2300, plan phase W8). When a person signs in and the browser already holds favourites, set lists,
   custom tags or history that are not in their account, they are asked whether to add them. If they choose to keep them only on
   this device, the items are set aside under this key (one JSON object of storage key to stored text, the same shape as a stash)
   and are NOT sent anywhere; signing out puts them back where they were. Not a person's stash (it belongs to the device, not to an
   account) so the "at most one stash" rule does not delete it. Cleared and restored by clearPersonalDataAtSignOut()
   in account-data-owner.js (rule #54). */
export const STORAGE_SET_ASIDE_LOCAL    = 'ihymns_set_aside_local';
/* The question above has been raised for this account id and not yet answered. If the page is closed or reloaded before an answer,
   the next start-up reads this mark and takes the SAFE answer (keep only on this device) instead of silently adding everything.
   Holds only an account id; removed on an answer and at sign-out. */
export const STORAGE_MERGE_ASK_PENDING  = 'ihymns_merge_ask_pending';

/* Admin editors: private copies of unsaved work, kept only in this browser
   (#2288, D-025). Full key is this prefix + 'v1:' + user id + ':' + scope + ':' + record.
   Cleared at sign-out (account-data-owner.js) and purged by local-draft.js. */
export const STORAGE_ADMIN_DRAFT_PREFIX = 'ihymns_admin_draft:';

/* Accessibility — Colour Vision Deficiency mode (#319) */
export const STORAGE_CVD_MODE           = 'ihymns_cvd_mode';

/* Accessibility — opt-in "accessible links" display mode (#1984, S1). Value
   'on' | absent (default off — see rule #18: prose links have NO at-rest
   colour/underline cue by default, which the owner deliberately reversed
   #951/#952 for). When 'on', the global `<a>` (app.css Section 2.5) and
   `.song-meta-link` gain an at-rest accent COLOUR (WCAG 1.4.1 "Use of
   Colour") without reintroducing the banned underline/border. Mirrors
   STORAGE_CVD_MODE exactly: independent of theme, read directly by
   applyTheme() (not routed through Settings.get()/set()'s `ihymns_`-prefix
   derivation) so admin-theme-init.php's synchronous mirror can read the
   SAME literal key with no prefix mismatch. */
export const STORAGE_LINK_EMPHASIS      = 'ihymns_link_emphasis';

/* Keyboard shortcuts on/off (value 'true' | 'false'). One of the display
   settings that follows a signed-in user between devices and, when the
   cross-site sync is switched on, between iHymns's own sites (#2143). It was
   typed out as a bare string in settings.js until the shared settings registry
   (js/modules/settings-sync-registry.js) needed to import it. */
export const STORAGE_KEYBOARD_SHORTCUTS = 'ihymns_keyboardShortcuts';

/* #2143 — when each shared display setting was last changed on THIS site, as a
   small JSON object { "<key>": <whole-number time stamp> }. Used by the
   cross-site settings sync (js/modules/settings-sync-core.js) to tell which of
   two copies of a setting is newer. DEVICE-LOCAL BY DESIGN: it is never in the
   shared-settings registry, so it never travels between sites or into the
   shared cookie. */
export const STORAGE_XSITE_STAMPS       = 'ihymns_xsite_stamps';

/* #2143 — set to '1' once the old `ihymns_sync` cookie has been read by the
   rebuilt cookie sync, so that one-time import never repeats. Device-local. */
export const STORAGE_XSITE_LEGACY_IMPORTED = 'ihymns_xsite_legacy_imported';

/* Offline downloads — whether to also cache MIDI audio when bulk-saving songs.
   CANONICAL key, value '1' | '0'. */
export const STORAGE_OFFLINE_INCLUDE_AUDIO = 'ihymns_offline_include_audio';

/* The SAME preference under the key `Settings.set('includeAudioOffline', …)`
   derives from its `ihymns_` prefix, value 'true' | 'false' (#1597 RC7).
   ELI5: the setting accidentally ended up written down in two places with two
   different spellings, and the two halves of the app each read a different one.
   Detail: Settings has always been the writer via its prefix-derived key,
   while offline-ui.js read the canonical key above — so "include audio in
   offline downloads" was inert for tile downloads from the day it shipped.
   Settings now mirror-writes the canonical key; this legacy name is declared
   here (rather than hard-coded in the reader) so the pair is visible in the
   ONE place key names live (#139), and is still read so an existing choice
   survives the upgrade. Remove once Settings no longer writes it. */
export const STORAGE_OFFLINE_INCLUDE_AUDIO_LEGACY = 'ihymns_includeAudioOffline';

/* Dynamic key prefix (appended with song ID) */
export const STORAGE_TRANSPOSE_PREFIX   = 'ihymns_transpose_';

/* #1270 — two-column chord-chart layout toggle. Deliberately a single GLOBAL
   flag (not per-song like STORAGE_TRANSPOSE_PREFIX above): a guitarist who
   prefers reading chord charts in two columns wants that on every song, not
   re-toggled per page. Value '1' | absent (mirrors STORAGE_OFFLINE_INCLUDE_AUDIO's
   canonical-key shape above — presence, not a stringly 'true'/'false'). */
export const STORAGE_CHORD_COLUMNS      = 'ihymns_chord_columns';

/* #1271 — per-song capo + octave DISPLAY overlay (per-song, like
   STORAGE_TRANSPOSE_PREFIX above — NOT global like STORAGE_CHORD_COLUMNS,
   since a capo/octave choice is specific to how one song is being played).
   See js/modules/transpose.js composeChordDisplay() for how capo composes
   with the transpose offset into what a chord shape shows; octave never
   reaches that composition at all — it is display-only. */
export const STORAGE_CAPO_PREFIX        = 'ihymns_capo_';
export const STORAGE_OCTAVE_PREFIX      = 'ihymns_octave_';

/* #1265 — chord-display notation. Deliberately GLOBAL (like
   STORAGE_CHORD_COLUMNS above, NOT per-song like STORAGE_TRANSPOSE_PREFIX):
   which notation a musician reads chords in ("I read Nashville numbers") is
   a trait of the musician, not of any one song — stated explicitly in the
   #1265 sub-decisions. Value 'letters' (default) | 'nashville' | 'solfege'
   (movable-do) | 'solfege-fixed'. See js/utils/chord-notation.js for the
   pure converters and transpose.js's renderChordToken() for the ONE
   dispatcher that composes this pref with the existing offset/capo seam. */
export const STORAGE_CHORD_NOTATION     = 'ihymns_chord_notation';

/* #1770 §4.7 — Live Follow leader-idle timeout, the USER layer of the
   three-layer precedence chain (app default → org override → user
   preference; includes/service_mode.php's serviceMode_resolveIdleTimeoutMins()).
   Deliberately UNPREFIXED — breaks the `ihymns_` convention on purpose, the
   SAME odd-value shape as STORAGE_LANGUAGE_FILTER above. Reason: the
   whole-blob `user_settings` sync (settings.js's _collectSyncableSettings())
   mirrors a syncable localStorage key's OWN NAME verbatim into the pushed
   `tblUsers.Settings` JSON blob's key — and the server-side resolver reads
   a FIXED root key literally spelled `liveIdleTimeoutMins`
   (LIVE_FOLLOW_IDLE_TIMEOUT_USER_SETTING_KEY, service_mode.php). Prefixing
   this key would sync it under `ihymns_liveIdleTimeoutMins`, which the
   resolver would never read — a rule-#35 silent-drift class, avoided here
   by making the two spellings the SAME constant string rather than two
   things a comment promises to keep in sync. */
export const STORAGE_LIVE_IDLE_TIMEOUT_MINS = 'liveIdleTimeoutMins';

/* ── Service-worker cache bucket names (#1597) ────────────────────────────
   ELI5: the names of the boxes the offline downloads live in, written down
   once so the app and the service worker can never disagree about them.

   Detail: `service-worker.js.php` is a CLASSIC worker generated by PHP — it
   cannot `import` this module, so it declares the same names itself. These
   exports are the CLIENT-side half of that contract; the two must be kept in
   step by hand, and they are listed together here so the pairing is obvious to
   the next person who adds a bucket. This is the same drift-prevention job
   this file already does for localStorage keys (#139).

   CACHE_SONGS_SAVED  — deliberately downloaded songs. NEVER trimmed. Shrinks
                        only when the user removes a songbook (#1597 RC1).
   CACHE_SONGS_RECENT — incidental song views. Capped and trimmed oldest-first.
   CACHE_MEDIA        — audio + sheet music. Historical camelCase name kept
                        deliberately: renaming it would discard every user's
                        already-downloaded audio (#1597 RC2). */
export const CACHE_SONGS_SAVED  = 'ihymns-saved-songs';
export const CACHE_SONGS_RECENT = 'ihymns-recent-songs';
export const CACHE_MEDIA        = 'iHymns-media-v1';

/* ── Custom DOM event names (#1581) ──────────────────────────────────────
   ELI5: every custom event the app fires has its name written down once,
   here, so two files can never disagree about it.
   Detail: DOM event types are CASE-SENSITIVE, so `ihymns:x` and `iHymns:x`
   are different events entirely — a casing typo is a silent no-op with no
   error. That is exactly what broke the Settings language filter → Song of
   the Day refresh. Canonical prefix is lowercase `ihymns:` (8 of the 10
   pre-existing names already used it).
   https://developer.mozilla.org/docs/Web/API/EventTarget/addEventListener */
export const EVT_AUTH_CHANGED             = 'ihymns:auth-changed';
/* #2305 — the stored set lists changed (a local edit, or a sync brought another device's order in). */
export const EVT_SETLISTS_CHANGED         = 'ihymns:setlists-changed';
export const EVT_REFRESH_REQUESTED        = 'ihymns:refresh-requested';
export const EVT_REFRESH_COMPLETE         = 'ihymns:refresh-complete';
export const EVT_FETCH_FAILED             = 'ihymns:fetch-failed';
export const EVT_FETCH_SUCCEEDED          = 'ihymns:fetch-succeeded';
/* Account/profile rewrite C2 (epic #2180): fired on `window` by apiFetch() when
   the server answers a same-origin request with 409 + reason
   ACCOUNT_WRITES_OFF_REASON, meaning "saving to accounts is paused on this
   site". app.js listens and shows ONE quiet notice per page load; the change
   itself stays on the device. */
export const EVT_ACCOUNT_WRITES_OFF       = 'ihymns:account-writes-off';
/* The reason code the server puts on that 409. MUST equal ACCOUNT_WRITES_OFF_REASON in
   includes/account_write_gate.php (tests/php/test-account-write-gate.php compares
   them, rule #35). Clients branch on the 409 status and this code, never the sentence. */
export const ACCOUNT_WRITES_OFF_REASON    = 'account_writes_off_here';
/* The reason code account_delete answers (409) for 7 days after a person was helped back into their account
   (includes/password_reset_admin.php RESET_HELP_RECENT_REASON; compared in tests/php/test-reset-help-rules.php, rule #35). */
export const ACCOUNT_DELETE_RECENT_HELP_REASON = 'recent_account_help';
/* The 409 reason when "Delete in 30 days" is chosen on a site that does not offer it. MUST equal the reason in accountDeletionUnavailableBody() (guard: tests/php/test-account-deletion-rules.php). */
export const ACCOUNT_DELETE_GRACE_UNAVAILABLE_REASON = 'grace_unavailable';
export const EVT_LANGUAGE_FILTER_CHANGED  = 'ihymns:language-filter-changed';
export const EVT_OFFLINE_SETTINGS_CHANGED = 'ihymns:offline-settings-changed';
/* #1786 Option B — fired on `document` by list-sort.js every time a
   surface's applied sort spec changes (including a reset back to Default),
   `detail: { surface, spec }`. Dispatcher: list-sort.js's DOM-mode apply
   path. Listener: songbook-index.js, which rebuilds its alphabet-strip
   letter map after the song list is re-ordered — the pre-existing #111
   toggle this absorbs had no such event because it WAS the only sorter on
   the page; now that list-sort.js owns sorting, the strip has to learn
   about a re-order it didn't itself perform. */
export const EVT_LIST_SORT_CHANGED = 'ihymns:list-sort-changed';
/* #2143 — fired on `document` by the cross-site settings sync
   (settings-sync.js) after it has changed one or more local display settings
   because a newer value arrived from another iHymns site, `detail: { keys }`.
   Dispatcher: CrossSiteSync.init() / its visibility handler. Listener:
   settings.js, which re-applies theme, text size and the other visual
   settings so the change shows at once. */
export const EVT_XSITE_SETTINGS_APPLIED = 'ihymns:xsite-settings-applied';
/* The profile sync (js/modules/profile-sync.js) wrote values it received from the person's account into
   local storage. detail.keys = the storage keys it changed. Settings listens and re-applies what is visual. */
export const EVT_PROFILE_APPLIED = 'ihymns:profile-applied';
/* The profile sync switched between "doing the work" and "not doing it" (signed in or out, the person's own settings-sync
   switch, or the site answering that it is off or not ready). detail.active = the new answer. Dispatcher: ProfileSync.refreshActive().
   Listener: search-history-sync-row.js, so the "Keep my recent searches" row appears and disappears at once. */
export const EVT_PROFILE_ACTIVE_CHANGED = 'ihymns:profile-active-changed';
/* #2300 W5 - fired on `window` by sync-status.js whenever what the sync status line or the "saving is paused" banner
   shows has changed, `detail` = the result of deriveSyncState(). Dispatcher: sync-status.js (SyncStatus). Listener: the same
   file's start() draws the line and the banner. Announcements to screen readers are separate and only on a change of state. */
export const EVT_SYNC_STATUS_CHANGED = 'ihymns:sync-status-changed';

/* ── Songbook Name Lookup ─────────────────────────────────────────────── */

/**
 * Canonical mapping of songbook abbreviation → full display name.
 * Used by songbookLabel() to render responsive names across the app.
 */
export const SONGBOOK_NAMES = {
    CP:   'Carol Praise',
    JP:   'Junior Praise',
    MP:   'Mission Praise',
    SDAH: 'Seventh-day Adventist Hymnal',
    CH:   'The Church Hymnal',
    Misc: 'Miscellaneous',
};

/* Local HTML escaper — kept inline to keep constants.js DOM-free and
   avoid pulling utils/html.js into the dependency graph. The output of
   songbookLabel is interpolated into innerHTML across many modules, so
   any caller-supplied abbr/fullName must be escaped here at the source
   to satisfy CodeQL's "DOM text reinterpreted as HTML" rule and stay
   safe even when callers forget to escape. */
const _ESC_MAP = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
function _escSongbook(s) {
    return String(s ?? '').replace(/[&<>"']/g, c => _ESC_MAP[c]);
}

/**
 * Return responsive songbook label HTML showing full name by default
 * and abbreviation on narrow screens. Both are always present in the
 * DOM; CSS toggles visibility based on viewport width.
 *
 * @param {string} abbr  Songbook abbreviation (e.g. 'MP')
 * @param {string} [fullName]  Optional override for full name
 * @returns {string} HTML with both spans
 */
export function songbookLabel(abbr, fullName) {
    /* #1531 — resolve order: an explicit override → the client songbook
       registry (covers EVERY songbook, loaded once from /api?action=songbooks)
       → the six hardcoded fallbacks → the abbreviation. This is what makes
       list views (setlists, favourites, search, home) show the full Songbook
       NAME rather than the abbreviation, for all songbooks not just the six. */
    const full = fullName || songbookFullName(abbr) || SONGBOOK_NAMES[abbr] || abbr;
    const safeAbbr = _escSongbook(abbr);
    if (full === abbr) return safeAbbr; /* no full name available */
    return `<span class="songbook-name-full">${_escSongbook(full)}</span><span class="songbook-name-abbr">${safeAbbr}</span>`;
}

/* ── #1531 — Client songbook registry ──────────────────────────────────────
   The ONE abbr → { name } source so every list view shows the full
   Songbook NAME (not the abbreviation) for ALL songbooks — not just the six in
   SONGBOOK_NAMES above. Populated once from /api?action=songbooks at app init
   (App.init() calls loadSongbookRegistry); songbookLabel()/songbookFullName()
   read it synchronously. Best-effort: if the fetch hasn't completed (or failed)
   the resolvers fall back to SONGBOOK_NAMES / the abbreviation, so nothing
   breaks — the name simply fills in once the registry loads. */
const _SONGBOOK_REGISTRY = new Map();

/** Load the songbook registry once. Fire-and-forget from App.init(). */
export async function loadSongbookRegistry(apiUrl) {
    if (!apiUrl) return;
    try {
        /* DELIBERATELY a bare fetch(), NOT apiFetch() — one of the few in the
           codebase (rule #31), and the reason is not obvious from here.

           ELI5: this list is how we look up a songbook's NAME, so we need all of
           them — not just the ones in the languages you've picked.

           `/api?action=songbooks` LANGUAGE-FILTERS its response
           (`makeLanguageFilterPredicate(resolvePreferredLanguagesForRequest(…))`,
           api.php). `apiFetch()` attaches `X-Preferred-Languages`, so routing
           this through it would hand back a registry filtered to the user's
           chosen languages — and this registry is a NAME LOOKUP, not a browsable
           list. Any songbook outside the filter would then resolve to null in
           songbookFullName(), and every list view mentioning it would quietly
           fall back to the bare abbreviation: cosmetic, gradual, attributable to
           nothing. The enforcing mechanism is the count-exact allowlist entry in
           tests/test-api-client-usage.js (#1700); this comment is for whoever
           reads the call. Prefer an unfiltered endpoint when the songbooks
           action is next touched — then this can become an ordinary apiFetch. */
        const res = await fetch(`${apiUrl}?action=songbooks`, {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (!res.ok) return;
        const data = await res.json();
        for (const book of (data.songbooks || [])) {
            if (book && book.id) {
                /* #1531 part 2 — `isOfficial` re-added (it lived here once,
                   was removed in #1696 as a no-caller orphan — see
                   songbookIsOfficial() below for that history). The API has
                   sent `isOfficial` all along (SongData::getSongbooks(),
                   `b.IsOfficial AS isOfficial`, CLAUDE.md rule #24); this is
                   the one line that reads it back into the client registry
                   now that something actually consumes it. */
                _SONGBOOK_REGISTRY.set(book.id, {
                    name: book.name || '',
                    /* Preserve "the API didn't send a boolean" as `undefined`
                       rather than coercing it to `false` — songbookIsOfficial()
                       below treats a non-boolean as unresolved and assumes
                       Official (the safe default), which a stray `false`
                       here would defeat. */
                    isOfficial: typeof book.isOfficial === 'boolean' ? book.isOfficial : undefined,
                });
            }
        }
    } catch {
        /* Best-effort — songbookLabel falls back to SONGBOOK_NAMES / abbr. */
    }
}

/** Full name for a songbook abbreviation from the registry, or null. */
export function songbookFullName(abbr) {
    const entry = _SONGBOOK_REGISTRY.get(abbr);
    return (entry && entry.name) || null;
}

/**
 * Is this songbook Official (`tblSongbooks.IsOfficial = 1`, rule #24)?
 *
 * #1531 part 2 — re-added. A same-named helper lived here once, was removed
 * in #1696 as a no-caller orphan ("a shipped-looking capability that does
 * nothing" — see that issue), and the registry stopped carrying the flag at
 * all. Re-adding it now that `js/modules/search.js` actually branches on it
 * (italic writing-team credits for Unofficial books — callers test
 * `!songbookIsOfficial(abbr)`) is the difference #1696 asked for: shape the
 * helper against a REAL consumer, not a guessed one.
 *
 * @param {string} abbr Songbook abbreviation
 * @returns {boolean} `true` for a genuinely Official book AND for an abbr the
 *   registry hasn't loaded/resolved yet (assume-official is the safe
 *   default: misreporting an OFFICIAL book as Unofficial would italicize
 *   real songbook provenance, while the reverse just withholds the italic
 *   affordance until the registry has loaded — matching songbookFullName()'s
 *   same best-effort posture above). `false` only once the registry has
 *   POSITIVELY resolved this abbr as Unofficial.
 */
export function songbookIsOfficial(abbr) {
    const entry = _SONGBOOK_REGISTRY.get(abbr);
    if (!entry || typeof entry.isOfficial !== 'boolean') return true;
    return entry.isOfficial;
}

/* ── Offline download manager messages (#2416 W2) ──────────────────────────
   The names pages and the service worker use to talk about downloads. The worker cannot import this
   file (it is a classic script), so js/sw/download-core.js repeats them; tests/test-download-messages.js
   checks the two lists are identical, so they cannot drift (rule #35). A page sends START / PAUSE /
   RESUME / CANCEL / STATUS and listens for STATE; every STATE names each job's songbook. */
export const DOWNLOAD_MSG = Object.freeze({
    START:  'DOWNLOAD_START',
    PAUSE:  'DOWNLOAD_PAUSE',
    RESUME: 'DOWNLOAD_RESUME',
    CANCEL: 'DOWNLOAD_CANCEL',
    STATUS: 'DOWNLOAD_STATUS',
    STATE:  'DOWNLOAD_STATE',
    SETTINGS: 'DOWNLOAD_SETTINGS',
});

/* Offline downloads — which kinds of file may use mobile data (#2416 W3, D-128 answer 1).
   'words-any' (the default): song words on any connection, audio and sheet music on Wi-Fi only.
   'all': everything on mobile data too.  'wifi-only': nothing on mobile data.
   Device-local. Browsers that cannot say which connection is in use (Safari, Firefox) cannot enforce it. */
export const STORAGE_OFFLINE_MOBILE_DATA = 'ihymns_offline_mobile_data';

/* Offline downloads - the person's two download switches (#2416 W4, D-128 answers 4 and 5). Both OFF unless the stored text is
   exactly 'true'. They follow the ACCOUNT (registry ids offline.finishAlert and offline.progressPush), not the cross-site cookie.
   finishAlert: "Tell me when it finishes" - a notice on this device when a download ends and no page of ours is open.
   progressPush: let the server update the download progress card on a phone's Lock Screen (used by the iPhone and iPad app;
   nothing is sent from the website). */
export const STORAGE_OFFLINE_FINISH_ALERT = 'ihymns_offline_finish_alert';
export const STORAGE_OFFLINE_PROGRESS_PUSH = 'ihymns_offline_progress_push';
