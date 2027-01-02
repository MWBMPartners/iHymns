/**
 * iHymns — Settings Module
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * Manages user preferences: theme (light/dark/high-contrast/system),
 * reduce motion (off by default, animations enabled), reduce
 * transparency, and lyrics font size. All settings are persisted
 * in localStorage.
 */

import { confirmDialog } from '../utils/confirm-dialog.js';
import {
    STORAGE_FAVORITES,
    STORAGE_SETLISTS,
    STORAGE_HISTORY,
    STORAGE_TRANSITION,
    STORAGE_DEFAULT_SONGBOOK,
    STORAGE_AUTO_UPDATE_SONGS,
    STORAGE_NUMPAD_LIVE_SEARCH,
    STORAGE_ANALYTICS_CONSENT,
    STORAGE_CVD_MODE,
    STORAGE_LINK_EMPHASIS,
    STORAGE_OFFLINE_INCLUDE_AUDIO,
    STORAGE_OFFLINE_MOBILE_DATA,
    STORAGE_OFFLINE_FINISH_ALERT,
    STORAGE_OFFLINE_PROGRESS_PUSH,
    STORAGE_LIVE_IDLE_TIMEOUT_MINS,
    CACHE_SONGS_SAVED,
    CACHE_SONGS_RECENT,
    EVT_AUTH_CHANGED,
    EVT_OFFLINE_SETTINGS_CHANGED,
    EVT_XSITE_SETTINGS_APPLIED,
    EVT_PROFILE_APPLIED,
} from '../constants.js';
import { escapeHtml } from '../utils/html.js';
import { formatInstant } from '../utils/datetime.js';
import { bindSearchHistorySyncRow } from './search-history-sync-row.js';
import { bindHistoryControlsRow } from './history-controls-row.js';   /* #2300 W14 — Pause / Clear history */
import { bindResetHelpSettings } from './reset-help.js';   /* #2300 W3 — who can help me back in */
import { CROSS_SITE_KEYS } from './settings-sync-registry.js';
import { refreshSettingsBadges } from './settings-badges.js';   /* #2300 W9 — where-it-applies badges */
import { sectionForHash, jumpToSection, bindSettingsJumpNav } from './settings-sections.js';   /* #2300 W9 — one page, jump links */
/* #1031 — shared client: attaches X-Preferred-Languages + X-Requested-With
   on every same-origin request, replacing the old global fetch monkey-patch. */
import { apiFetch } from '../utils/api-client.js';
import { effectiveService } from './avatar-services.js';   /* #2300 W11 — the one list of avatar choices */
import { avatarFileProblem, cropRect, drawCrop, cropToBlob, loadImage } from './avatar-crop.js';
/* a11y audit m6 — the consent banner is revealed silently (a class toggle at
   the end of the DOM); this is how initConsentBanner() tells a screen-reader
   user it just appeared. */
import { announce } from '../utils/announce.js';
import { createPullGate } from '../utils/pull-gate.js';
/* Offline-download behaviour is owned by offline-ui.js (CLAUDE.md rule #7) —
   Settings drives it, it does not re-implement it (#1597). */
import {
    requestPersistentStorage,
    getStorageEstimate,
    formatBytes,
    queueAudioCacheForSongbooks,
} from './offline-ui.js';
import { mayKeepSongs, ROOM_SAVING_MESSAGE } from './room-saving.js';
import { MOBILE_DATA_CHOICES, MOBILE_DATA_DEFAULT, readMobileDataSetting, downloadAllowedOnConnection, sendDownloadSettings } from './downloads.js';
import { mountPp7AlbumSetting } from './pp7-options.js';   /* #2486 — Settings, Exporting */
import { mountSlideLines } from './slide-lines-control.js';   /* #2569 — Settings, Exporting */
import { wireOfflineSwitches } from './offline-alerts.js';   /* #2416 W4 - finish alert and progress card switches */

/**
 * Strict whitelist of localStorage keys that sync to the user's
 * profile when signed in (and the sync toggle is on). Anything not
 * listed here stays device-local — that includes analytics consent,
 * the install banner state, the disclaimer flag, the per-device
 * owner ID, the offline-downloads toggles which are tied to
 * device storage choices rather than UI preferences, and (#1267)
 * `midiPedal` — a MIDI foot pedal is physically plugged into ONE
 * specific computer, so "on" syncing to a signed-in user's phone
 * would just mean that phone silently prompts for MIDI permission
 * the next time it loads a song page, for hardware it can't see.
 */
const SYNC_PREF_KEYS = CROSS_SITE_KEYS;
/* ^ #2143 — the ONE list of display settings that may travel (rule #35). It used
   to be typed out here. The rebuilt cross-site sync (settings-sync.js) reads the
   same list, and tests/test-settings-sync-registry.js checks it against the
   tree. (The old cookie module, subdomain-sync.js, keeps its own shorter list
   until the rebuilt sync replaces it.) Adding a setting means one line, and its
   check, in settings-sync-registry.js. */

/** localStorage key for the user's opt-in toggle. Default = on. */
const SYNC_TOGGLE_KEY = 'ihymns_sync_app_settings';

/**
 * #1806 — the namespace this client's synced settings live under, in the
 * shared `tblUsers.Settings` blob (#1671 F5's write contract, api.php
 * `case 'user_settings'` / includes/user_settings.php).
 *
 * ELI5: the server keeps one small settings "box" per signed-in user, and
 * more than one product can now share it (this web client, list-sort.js's
 * `list_sorts` shelf, push-notifications.js's `ihymns.push` shelf, and any
 * future feature). Writing under a namespace makes each write a pure
 * SUBTREE replace server-side (`userSettingsMergeNamespace()`) — sibling
 * shelves are untouched no matter what. Before this, this module POSTed
 * the WHOLE box with no namespace, which is a whole-blob replace and would
 * silently wipe every other feature's shelf on the next save.
 *
 * WHY THIS EXACT STRING: `includes/user_settings.php`'s own file header
 * names `namespace='ihymns.web'` as "the remaining step" for this client —
 * so this is not a new invention, it is finishing a contract the server
 * side already documents and has been ready for since #1671 F5.
 */
const USER_SETTINGS_NAMESPACE = 'ihymns.web';

/**
 * #1806 — one-time legacy read-through sentinel (localStorage, device-local;
 * deliberately NOT in SYNC_PREF_KEYS, so it never itself gets synced).
 *
 * ELI5: before this migration, a signed-in user's prefs were written
 * straight onto the ROOT of the settings box (no shelf at all). Once this
 * client starts writing/reading only its own `ihymns.web` shelf, those old
 * root-level values would simply become invisible — nothing would ever look
 * at the root again. So on the FIRST pull after upgrading, this client reads
 * the legacy root once, folds any of ITS OWN keys (SYNC_PREF_KEYS) into the
 * new namespace, and never repeats the read again. Left unset after a
 * failed attempt (network error) so a later sign-in retries rather than
 * losing the one-time read permanently.
 */
const NS_MIGRATION_DONE_KEY = 'ihymns_settings_ns_migrated';

export class Settings {
    /**
     * @param {object} app Reference to the main iHymnsApp instance
     */
    constructor(app) {
        this.app = app;

        /** @type {string} localStorage key prefix */
        this.storagePrefix = 'ihymns_';

        /** Default settings — reduce motion is OFF by default (animations
         *  enabled), UNLESS the OS/browser already asks for reduced motion. */
        this.defaults = {
            theme: 'system',
            /* a11y audit L7 (2026-08-30): was hardcoded `false` regardless of
               the OS-level prefers-reduced-motion setting — a user who had
               that OS preference on but had never opened this app's Settings
               page still got every animated transition. Seeded from
               matchMedia() so the FIRST-EVER default respects it; get()
               (below) still returns an explicitly stored 'true'/'false' over
               this default, so nothing changes for anyone who has already
               used the in-app toggle either way.
               @link https://developer.mozilla.org/en-US/docs/Web/CSS/@media/prefers-reduced-motion */
            reduceMotion: (typeof window !== 'undefined' && typeof window.matchMedia === 'function')
                ? window.matchMedia('(prefers-reduced-motion: reduce)').matches
                : false,
            reduceTransparency: false,
            fontSize: 18,
            keyboardShortcuts: true,  /* '?' opens help, '/' focuses search, etc. (#406) */
            midiPedal: false,  /* Web MIDI foot-pedal section turns — OFF by default so
                                   nobody sees an un-asked browser permission prompt (#1267) */
            pedalTurn: 'screen', /* In a running service a pedal / key press scrolls a screenful ('screen') or jumps verse by verse ('section', #1267) — D-038 item 4, #2305 */
            includeAudioOffline: false, /* Include audio files in offline download (#401) */
        };

        /**
         * Active download state (#358). Tracked on the instance so it
         * survives SPA page navigation (settings page DOM is destroyed
         * but this object persists).
         * @type {{ active: boolean, completed: number, failed: number, total: number }}
         */
        this._downloadState = { active: false, completed: 0, failed: 0, total: 0 };
    }

    /**
     * Initialise settings — load from localStorage and apply.
     */
    init() {
        /* Apply all saved settings on load */
        this.applyTheme(this.get('theme'));
        this.applyReduceMotion(this.get('reduceMotion'));
        this.applyReduceTransparency(this.get('reduceTransparency'));
        this.applyFontSize(this.get('fontSize'));

        /* Listen for system theme changes */
        window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
            if (this.get('theme') === 'system') {
                this.applyTheme('system');
            }
        });

        /* Theme dropdown buttons in header */
        document.querySelectorAll('[data-theme]').forEach(btn => {
            btn.addEventListener('click', () => {
                const theme = btn.dataset.theme;
                this.set('theme', theme);
                this.applyTheme(theme);
                /* Track theme change analytics */
                if (this.app.analytics) {
                    this.app.analytics.trackThemeChange(theme);
                }
                this.app.showToast(`Theme changed to ${this.getThemeLabel(theme)}`, 'success', 2000);
            });
        });

        /* Analytics consent banner */
        this.initConsentBanner();

        /*
         * Listen for offline download progress from service worker (#358).
         * Registered here in init() (called once at app startup) rather
         * than in initSettingsPage() so downloads continue to be tracked
         * when the user navigates away from Settings.
         */
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.addEventListener('message', (event) => {
                if (event.data?.type === 'CACHE_ALL_SONGS_PROGRESS') {
                    this._handleDownloadProgress(event.data);
                }
                /* Audio pre-cache progress (#401). Surfaced as a status
                   line under the existing progress bar so users can see
                   the slower audio job catching up after the lyrics are
                   already done. */
                if (event.data?.type === 'CACHE_AUDIO_PROGRESS') {
                    this._handleAudioProgress(event.data);
                }
            });
        }

        /* #2143 — the cross-site settings sync adopted a newer value from another
           iHymns site (settings-sync.js): re-apply everything visual so it shows at once. */
        document.addEventListener(EVT_XSITE_SETTINGS_APPLIED, () => this.reapplyAll());
        /* PR 2b — the profile sync wrote values it read from the person's account: show them at once too. */
        document.addEventListener(EVT_PROFILE_APPLIED, () => this.reapplyAll());

        /* Re-apply the Account section whenever auth state changes, even if
           the user is on the Settings page (no navigation triggered).
           When signing in, also pull any synced prefs from the server so
           the UI reflects choices made on other devices. */
        /* A2 (epic #2180): the router fires this event after EVERY page change,
           not only on a real sign-in. Pulling the account copy each time could
           overwrite a setting changed a moment ago. So we pull only when the
           signed-in person is different from last time, or 30 minutes have
           passed (see utils/pull-gate.js). */
        this._pullGate = createPullGate();
        document.addEventListener(EVT_AUTH_CHANGED, (e) => {
            this.refreshAccountSection();
            const loggedIn = !!e?.detail?.loggedIn;
            if (!loggedIn) {
                /* Signed out: the next sign-in must always fetch. */
                this._pullGate.reset();
                return;
            }
            if (!this._isSyncEnabled()) return;
            const uid = e?.detail?.user?.id ?? this.app.userAuth?.getUser?.()?.id;
            if (!this._pullGate.begin(uid)) return;
            this._flushThenPull().catch(() => this._pullGate.fail());
        });
    }

    /**
     * Send any change that is still waiting for its 1.5 second timer, THEN
     * fetch the account copy. Pulling first would let the older account value
     * overwrite the newer local one before it was ever sent. If the send fails
     * (offline), skip the pull and keep the change waiting: losing it would be
     * worse than showing slightly older settings.
     */
    async _flushThenPull() {
        if (this._syncPushPending) {
            clearTimeout(this._syncPushTimer);
            const sent = await this._pushSyncedSettings();
            if (!sent) {
                this._pullGate.fail();
                return;
            }
        }
        const ok = await this._pullSyncedSettings();
        if (!ok) this._pullGate.fail();
    }

    /* =====================================================================
     * APP-SETTINGS SYNC — push/pull a whitelisted subset of prefs
     * ===================================================================== */

    /** Is per-user settings sync currently active? */
    _isSyncEnabled() {
        if (!this.app.userAuth?.isLoggedIn?.()) return false;
        /* PR 2b: while the per-item profile sync is doing this job, the older whole-box upload and download stand down
           (the server keeps the old box in step for older apps). */
        if (this.app.profileSync?.isActive?.()) return false;
        /* Default = on; only off when the user has explicitly opted out. */
        return localStorage.getItem(SYNC_TOGGLE_KEY) !== 'false';
    }

    /**
     * Has the #1806 one-time legacy root-settings read-through already run
     * on this device? `true` in private-browsing / storage-blocked contexts
     * too — there is nothing to persist the sentinel in, and repeating an
     * extra GET on every single pull is worse than skipping a migration that
     * can't be remembered anyway.
     */
    _legacySettingsMigrated() {
        try { return localStorage.getItem(NS_MIGRATION_DONE_KEY) === '1'; }
        catch { return true; }
    }

    /** Snapshot of the syncable prefs currently in localStorage. */
    _collectSyncableSettings() {
        const out = {};
        SYNC_PREF_KEYS.forEach((k) => {
            const v = localStorage.getItem(k);
            if (v !== null) out[k] = v;
        });
        return out;
    }

    /**
     * Schedule a push of synced prefs to the server. Debounced 1.5s
     * so a flurry of changes (e.g. dragging the font-size slider)
     * collapses into one POST.
     */
    _maybePushSync(fullKey) {
        if (fullKey && !SYNC_PREF_KEYS.includes(fullKey)) return;
        if (!this._isSyncEnabled()) return;
        clearTimeout(this._syncPushTimer);
        /* A2: remember that an upload is waiting, so a pull never runs ahead of it. */
        this._syncPushPending = true;
        this._syncPushTimer = setTimeout(() => this._pushSyncedSettings(), 1500);
    }

    /**
     * Is an upload of the older whole-box settings sync still waiting? (PR 2c-3: sign-out asks before dropping it.)
     * False while the per-item profile sync is doing this job instead (that one reports its own outbox).
     */
    hasUnsentChanges() {
        return this._syncPushPending === true && this._isSyncEnabled();
    }

    /**
     * Send a waiting settings upload now. Used by sign-out (PR 2c-3).
     *
     * @returns {Promise<boolean>} true when nothing is left unsent
     */
    async flushNow() {
        if (!this.hasUnsentChanges()) return true;
        clearTimeout(this._syncPushTimer);
        return this._pushSyncedSettings();
    }

    async _pushSyncedSettings() {
        if (!this._isSyncEnabled()) return false;
        /* The waiting upload is being sent now (A2). It stays "waiting" again
           below if the send fails in a way that could succeed on retry (a network
           error or a 5xx), so a later pull still sends it first. */
        this._syncPushPending = false;
        try {
            /* #1806 — namespaced write: the server replaces ONLY the
               'ihymns.web' subtree (userSettingsMergeNamespace()), so a
               push here can never again clobber list-sort.js's `list_sorts`
               shelf, push-notifications.js's `ihymns.push` shelf, or any
               future feature's namespace — structurally, not by convention. */
            const res = await apiFetch(`${this.app.config.apiUrl}?action=user_settings`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    ...this.app.userAuth.authHeaders(),
                },
                body: JSON.stringify({
                    namespace: USER_SETTINGS_NAMESPACE,
                    settings: this._collectSyncableSettings(),
                }),
            });
            if (res && res.ok === false) {
                /* Keep the change "waiting" ONLY when sending it again could work: a
                   server hiccup (5xx). A 4xx (too big, refused, paused site...) will
                   be refused the same way every time, and leaving it waiting would
                   keep the pull gate shut for ever, so settings would never download
                   again. Drop that upload (it is sent afresh the next time the person
                   changes a setting) and let pulls resume. */
                if (res.status === undefined || res.status >= 500) {
                    this._syncPushPending = true;
                    return false;
                }
                console.warn('[settings] the server refused the settings upload (HTTP ' + res.status + '); not retrying it.');
                return true;
            }
            return true;
        } catch {
            /* offline / network error — non-fatal, but the change is still unsent */
            this._syncPushPending = true;
            return false;
        }
    }

    /**
     * One-time legacy read-through (#1806). Before this client namespaced
     * its writes, its whole-blob POSTs landed these same SYNC_PREF_KEYS at
     * the ROOT of `tblUsers.Settings`. Folds any of them NOT already present
     * in the namespaced subtree into it, so a returning user's pre-migration
     * prefs are not silently orphaned the first time they sign in under the
     * new code. Runs at most once per device — see NS_MIGRATION_DONE_KEY.
     *
     * @param {object} nsSettings The 'ihymns.web' subtree just read (may be `{}`)
     * @returns {Promise<object>} `nsSettings`, or the migrated superset of it
     */
    async _migrateLegacyRootSettings(nsSettings) {
        try {
            const res = await apiFetch(`${this.app.config.apiUrl}?action=user_settings`, {
                headers: { ...this.app.userAuth.authHeaders() },
            });
            /* A failed/offline read is retried on the NEXT sign-in — the
               sentinel below is only written once this branch has actually
               had a chance to look. */
            if (!res.ok) return nsSettings;

            const payload = await res.json();
            const legacyRoot = payload?.settings;
            if (legacyRoot && typeof legacyRoot === 'object') {
                const legacyOnly = {};
                SYNC_PREF_KEYS.forEach((k) => {
                    if (Object.prototype.hasOwnProperty.call(legacyRoot, k)
                        && !Object.prototype.hasOwnProperty.call(nsSettings, k)) {
                        legacyOnly[k] = legacyRoot[k];
                    }
                });
                if (Object.keys(legacyOnly).length) {
                    /* Namespace values win on conflict (there shouldn't be
                       any the first time this runs, but this keeps the merge
                       safe to re-run). Write once, immediately, so the
                       backfill survives even if the user never changes a
                       setting again this session. */
                    const merged = { ...legacyOnly, ...nsSettings };
                    await apiFetch(`${this.app.config.apiUrl}?action=user_settings`, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            ...this.app.userAuth.authHeaders(),
                        },
                        body: JSON.stringify({ namespace: USER_SETTINGS_NAMESPACE, settings: merged }),
                    });
                    nsSettings = merged;
                }
            }

            try { localStorage.setItem(NS_MIGRATION_DONE_KEY, '1'); } catch { /* private mode — retried next sign-in */ }
        } catch {
            /* Network/parse failure — sentinel stays unset, retried next sign-in. */
        }
        return nsSettings;
    }

    /**
     * Fetch synced prefs from the server and apply them to localStorage,
     * then re-apply visual settings so the UI updates without a reload.
     */
    async _pullSyncedSettings() {
        if (!this.app.userAuth?.isLoggedIn?.()) return false;
        let remote;
        try {
            /* #1806 — read only this client's own 'ihymns.web' subtree
               (api.php's `?namespace=` GET branch), never the whole blob. */
            const res = await apiFetch(
                `${this.app.config.apiUrl}?action=user_settings&namespace=${USER_SETTINGS_NAMESPACE}`,
                { headers: { ...this.app.userAuth.authHeaders() } }
            );
            if (!res.ok) return false;
            const payload = await res.json();
            remote = (payload?.settings && typeof payload.settings === 'object') ? payload.settings : {};
        } catch { return false; }

        if (!this._legacySettingsMigrated()) {
            remote = await this._migrateLegacyRootSettings(remote);
        }

        if (!remote || typeof remote !== 'object') return false;

        let appliedTheme = false;
        SYNC_PREF_KEYS.forEach((k) => {
            if (Object.prototype.hasOwnProperty.call(remote, k)) {
                const v = String(remote[k] ?? '');
                if (v === '') {
                    localStorage.removeItem(k);
                } else {
                    localStorage.setItem(k, v);
                }
                /* #2143 — the account's value is now the newest change on this site, so tell the
                   cross-site sync (an account wins over the cookie, as it always has). */
                this.app.syncStorage(k);
                if (k === 'ihymns_theme') appliedTheme = true;
            }
        });

        /* Re-apply the visual settings so the change is immediate. */
        if (appliedTheme) this.applyTheme(this.get('theme'));
        this.applyReduceMotion(this.get('reduceMotion'));
        this.applyReduceTransparency(this.get('reduceTransparency'));
        this.applyFontSize(this.get('fontSize'));
        return true;
    }

    /**
     * Refresh the Account section visibility based on current auth state.
     * Safe to call at any time; no-ops if the Settings page markup is not
     * currently in the DOM. Idempotent — only the class toggles run; click
     * handlers are (re)bound inside _initAccountSection.
     */
    refreshAccountSection() {
        const loggedOutEl = document.getElementById('auth-logged-out');
        const loggedInEl  = document.getElementById('auth-logged-in');
        if (!loggedOutEl && !loggedInEl) return;

        const auth = this.app.userAuth;
        const loggedIn = !!auth?.isLoggedIn();

        loggedOutEl?.classList.toggle('d-none', loggedIn);
        loggedInEl?.classList.toggle('d-none', !loggedIn);

        /* #2300 W9: the sign-in details card (username, password, linked accounts) lives in the Security section now, so it
           follows the same signed-in state; a signed-out visitor sees one sentence saying why the section is quiet. */
        document.getElementById('auth-security-in')?.classList.toggle('d-none', !loggedIn);
        document.getElementById('auth-security-out')?.classList.toggle('d-none', loggedIn);
        /* ...and the "where does this apply" badges change wording once settings really do follow the account. */
        refreshSettingsBadges(document, {
            signedIn: loggedIn,
            syncOn: loggedIn && (!!this.app.profileSync?.isActive?.() || this._isSyncEnabled()),
        });

        if (loggedIn) {
            const user = auth.getUser();
            const nameEl = document.getElementById('auth-display-name-text');
            const userEl = document.getElementById('auth-username-text');
            if (nameEl) nameEl.textContent = user?.display_name || user?.username || '';
            if (userEl) userEl.textContent = '@' + (user?.username || '');

            /* Populate the profile edit form with current values. */
            const profUsername = document.getElementById('profile-username');
            const profDisplay  = document.getElementById('profile-display-name');
            const profEmail    = document.getElementById('profile-email');
            if (profUsername) profUsername.value = user?.username || '';
            if (profDisplay)  profDisplay.value  = user?.display_name || '';
            if (profEmail)    profEmail.value    = user?.email || '';
            /* #2300: say plainly whether the address on the account is confirmed. */
            const profStatus = document.getElementById('profile-email-status');
            if (profStatus) {
                const has = !!(user?.email);
                profStatus.textContent = has && user?.email_verified === false ? 'Not confirmed yet' : '';
                profStatus.classList.toggle('d-none', !(has && user?.email_verified === false));
            }

            /* #616, #2300 W11 — pre-tick the picture choice. No choice made means initials. */
            const svc = effectiveService(user?.avatar_service);
            const radio = document.querySelector(`#avatar-form input[name="avatar_service"][value="${CSS.escape(svc)}"]`);
            if (radio) radio.checked = true;
            this._syncAvatarPanel(user);

            /* Connected accounts (#1479 W3) — fire-and-forget; the card
               self-manages its own visibility/content once app_status +
               auth_providers_list land, so a slow network never blocks the
               rest of this (synchronous) refresh. */
            this._renderConnectedAccounts();
        } else {
            document.getElementById('auth-connected-accounts')?.classList.add('d-none');
        }
    }

    /**
     * Show the photo controls only when "Upload a photo" is the ticked choice, and the "Remove my photo"
     * button only when a photo is in place (#2300 W11).
     * @param {object|null} user the cached signed-in person
     */
    _syncAvatarPanel(user) {
        const panel = document.getElementById('avatar-photo-panel');
        if (!panel) return;
        const up = document.querySelector('#avatar-form input[name="avatar_service"][value="upload"]');
        panel.classList.toggle('d-none', !(up && up.checked));
        document.getElementById('avatar-photo-remove')?.classList.toggle('d-none', !user?.avatar_photo_url);
    }

    /* =====================================================================
     * CONNECTED ACCOUNTS (#1479 W3) — linked external identity providers
     * ===================================================================== */

    /**
     * Populate (or hide) the "Connected accounts" card. DORMANT by default:
     * hides the whole card unless app_status.appleWebLoginEnabled is true
     * AND a Services ID is configured — the SAME gate the auth modal's
     * Apple button uses (js/modules/user-auth.js showAuthModal()).
     */
    async _renderConnectedAccounts() {
        const section = document.getElementById('auth-connected-accounts');
        if (!section) return;

        const auth = this.app.userAuth;
        if (!auth?.isLoggedIn()) {
            section.classList.add('d-none');
            return;
        }

        const status = await auth._ensureAppStatus?.();
        const appleEnabled = status?.appleWebLoginEnabled === true && !!status?.appleSiwaServicesId;
        section.classList.toggle('d-none', !appleEnabled);
        if (!appleEnabled) return;

        const providers = await auth.listLinkedProviders();
        this._paintConnectedAccountsList(providers);
    }

    /**
     * Render the linked-provider list from `auth_providers_list`'s response.
     * Every server-supplied string (masked email, linked date) is passed
     * through escapeHtml() before reaching innerHTML — never trust the
     * network response shape, even though this endpoint is same-origin and
     * already masks the value server-side.
     *
     * @param {Array<{provider:string, email_masked:string, is_private_relay:boolean, linked_at:?string}>} providers
     */
    _paintConnectedAccountsList(providers) {
        const list = document.getElementById('auth-connected-accounts-list');
        const linkBtn = document.getElementById('btn-auth-apple-link');
        if (!list) return;

        const apple = (providers || []).find((p) => p?.provider === 'apple');

        if (!apple) {
            list.innerHTML = '<p class="text-muted small mb-0">No connected accounts yet.</p>';
            linkBtn?.classList.remove('d-none');
            return;
        }

        linkBtn?.classList.add('d-none');

        let linkedDateText = '';
        if (apple.linked_at) {
            const f = formatInstant(apple.linked_at, { style: 'readable' });
            if (f !== null) linkedDateText = f.text;
        }
        const relayBadge = apple.is_private_relay
            ? ' <span class="badge bg-secondary-subtle text-secondary-emphasis">Private Relay</span>'
            : '';
        const detailText = escapeHtml(apple.email_masked || '')
            + (linkedDateText ? ' &middot; linked ' + escapeHtml(linkedDateText) : '');

        list.innerHTML = `
            <div class="d-flex align-items-center justify-content-between border rounded p-2 mb-2">
                <div>
                    <i class="fa-brands fa-apple me-1" aria-hidden="true"></i>
                    <strong>Apple</strong>${relayBadge}
                    <small class="text-muted d-block">${detailText}</small>
                </div>
                <button type="button" class="btn btn-outline-danger btn-sm" id="btn-auth-apple-unlink">
                    Unlink
                </button>
            </div>`;

        list.querySelector('#btn-auth-apple-unlink')?.addEventListener('click', () => this._handleUnlinkProvider('apple'));
    }

    /**
     * Confirm-then-unlink a provider. The server holds the authoritative,
     * race-safe lockout decision (`SELECT ... FOR UPDATE`,
     * api.php `case 'auth_provider_unlink'`) — this method only surfaces
     * whatever it returns (incl. a 409 "would leave you with no way to sign
     * in" refusal).
     *
     * @param {string} provider
     */
    async _handleUnlinkProvider(provider) {
        const label = provider === 'apple' ? 'Apple' : provider;
        if (!(await confirmDialog({
            body: `Unlink ${label} from your account? If this is your only sign-in method, the server will refuse.`,
            confirmLabel: 'Unlink',
        }))) {
            return;
        }

        const msg = document.getElementById('auth-connected-accounts-msg');
        const show = (text, kind) => {
            if (!msg) return;
            msg.className = 'alert py-2 small alert-' + kind;
            msg.textContent = text;
            msg.classList.remove('d-none');
        };

        const result = await this.app.userAuth.unlinkProvider(provider);
        if (result.success) {
            show(`${label} unlinked.`, 'success');
            this._paintConnectedAccountsList(result.providers || []);
        } else {
            show(result.error || 'Could not unlink account.', 'danger');
        }
    }

    /* =====================================================================
     * ANALYTICS CONSENT — GDPR/privacy compliance
     *
     * localStorage key: ihymns_analytics_consent
     *   - 'granted'  : user accepted analytics
     *   - 'denied'   : user declined analytics
     *   - absent     : not yet decided (show banner)
     *
     * Rules:
     *   - DNT active           -> never show banner (server omits it)
     *   - any service set up   -> show banner if no stored consent
     *   - no answer yet        -> nothing loads
     *   - Decline              -> EVERY analytics service stays off, Plausible included
     *   - Accept               -> all analytics allowed
     * ===================================================================== */

    /** @type {string} localStorage key for analytics consent */
    static CONSENT_KEY = STORAGE_ANALYTICS_CONSENT;

    /**
     * Get the current analytics consent state.
     * @returns {'granted'|'denied'|null}
     */
    getAnalyticsConsent() {
        return localStorage.getItem(Settings.CONSENT_KEY);
    }

    /**
     * Set the analytics consent state and persist it.
     * @param {'granted'|'denied'} value
     */
    setAnalyticsConsent(value) {
        localStorage.setItem(Settings.CONSENT_KEY, value);
        this.app.syncStorage(Settings.CONSENT_KEY);
    }

    /**
     * Initialise the consent banner — show it if needed, bind buttons.
     */
    initConsentBanner() {
        const banner = document.getElementById('analytics-consent-banner');
        if (!banner) return; /* Banner not rendered (DNT active, or no analytics set up) */

        const consent = this.getAnalyticsConsent();
        if (consent) return; /* Already decided */

        /* Show the banner with a slight delay for smooth entry */
        requestAnimationFrame(() => {
            banner.classList.remove('d-none');
            /* Force reflow before adding .show for CSS transition */
            banner.offsetHeight; // eslint-disable-line no-unused-expressions
            banner.classList.add('show');
            /* a11y audit m6 — role="region" (index.php) has no aria-live of
               its own, and this banner sits at the end of the DOM with no
               focus move into it (it's a non-blocking strip, not a modal),
               so a screen-reader user would otherwise never learn it
               appeared at all. */
            announce('We use analytics — choose Accept or Decline in the banner');
        });

        /* Accept button */
        const acceptBtn = document.getElementById('consent-accept');
        if (acceptBtn) {
            acceptBtn.addEventListener('click', () => {
                this.setAnalyticsConsent('granted');
                this.hideConsentBanner();
                /* Reload to let PHP inline scripts load the analytics services with consent set */
                this.app.showToast('Analytics enabled. Thank you!', 'success', 2000);
                setTimeout(() => window.location.reload(), 600);
            });
        }

        /* Decline button */
        const declineBtn = document.getElementById('consent-decline');
        if (declineBtn) {
            declineBtn.addEventListener('click', () => {
                this.setAnalyticsConsent('denied');
                this.hideConsentBanner();
                this.app.showToast('Analytics disabled', 'info', 2000);
            });
        }
    }

    /**
     * Hide the consent banner with animation.
     */
    hideConsentBanner() {
        const banner = document.getElementById('analytics-consent-banner');
        if (!banner) return;
        banner.classList.remove('show');
        banner.addEventListener('transitionend', () => {
            banner.classList.add('d-none');
        }, { once: true });
        /* Fallback if transition doesn't fire (reduce-motion) */
        setTimeout(() => banner.classList.add('d-none'), 500);
    }

    /**
     * Update the consent status label on the settings page.
     * @param {HTMLElement} el The status element
     * @param {string|null} consent Current consent value
     */
    updateConsentStatusLabel(el, consent) {
        if (consent === 'granted') {
            el.textContent = 'Enabled';
            el.className = 'privacy-consent-status text-success';
        } else if (consent === 'denied') {
            el.textContent = 'Disabled';
            el.className = 'privacy-consent-status text-danger';
        } else {
            el.textContent = 'Not set';
            el.className = 'privacy-consent-status text-muted';
        }
    }

    /**
     * Get a setting value from localStorage (with default fallback).
     *
     * @param {string} key Setting key
     * @returns {*} Setting value
     */
    get(key) {
        const stored = localStorage.getItem(this.storagePrefix + key);
        if (stored === null) return this.defaults[key];

        /* Parse booleans and numbers */
        if (stored === 'true') return true;
        if (stored === 'false') return false;
        if (!isNaN(stored) && stored !== '') return Number(stored);
        return stored;
    }

    /**
     * Save a setting to localStorage.
     *
     * @param {string} key Setting key
     * @param {*} value Setting value
     */
    set(key, value) {
        const fullKey = this.storagePrefix + key;
        localStorage.setItem(fullKey, String(value));
        /* Sync to subdomain cookie + iframe bridge (#133) */
        this.app.syncStorage(fullKey);
        /* Per-user profile sync (whitelisted keys only — no-ops otherwise) */
        this._maybePushSync(fullKey);
    }

    /**
     * Re-apply every visual setting from what is stored now (#2143). Called when
     * the cross-site sync adopts a newer value from another site. applyTheme() also
     * re-applies the colour-blindness filter and the link-emphasis mode.
     */
    reapplyAll() {
        this.applyTheme(this.get('theme'));
        this.applyReduceMotion(this.get('reduceMotion'));
        this.applyReduceTransparency(this.get('reduceTransparency'));
        this.applyFontSize(this.get('fontSize'));
    }

    /**
     * Apply a theme to the document.
     *
     * @param {string} theme Theme name: 'light', 'dark', 'high-contrast', or 'system'
     */
    applyTheme(theme) {
        const html = document.documentElement;
        let bsTheme = 'light';
        let ihymnsTheme = theme;

        if (theme === 'system') {
            /* Detect system preference */
            bsTheme = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
            ihymnsTheme = bsTheme;
        } else if (theme === 'dark') {
            bsTheme = 'dark';
        } else if (theme === 'high-contrast') {
            /* High contrast uses light BS theme with custom overrides */
            bsTheme = 'light';
        }

        html.setAttribute('data-bs-theme', bsTheme);
        html.setAttribute('data-ihymns-theme', ihymnsTheme);

        /* Apply high contrast mode (#319) */
        if (ihymnsTheme === 'high-contrast') {
            html.setAttribute('data-ihymns-contrast', 'high');
        } else {
            html.removeAttribute('data-ihymns-contrast');
        }

        /* Apply CVD colour vision mode (#319) */
        const cvdMode = localStorage.getItem(STORAGE_CVD_MODE);
        if (cvdMode) {
            html.setAttribute('data-ihymns-cvd', cvdMode);
        } else {
            html.removeAttribute('data-ihymns-cvd');
        }

        /* Apply accessible-links opt-in colour cue (#1984, S1) — independent
           of theme, same shape as the CVD block above. */
        if (localStorage.getItem(STORAGE_LINK_EMPHASIS) === 'on') {
            html.setAttribute('data-ihymns-linkcue', 'on');
        } else {
            html.removeAttribute('data-ihymns-linkcue');
        }

        /* Update theme-color meta tags */
        const themeColor = bsTheme === 'dark' ? '#1e1b4b' : '#4f46e5';
        document.querySelectorAll('meta[name="theme-color"]').forEach(meta => {
            meta.setAttribute('content', themeColor);
        });

        /* Re-evaluate badge text contrast after theme change (#152) */
        requestAnimationFrame(() => this.app.router?.fixBadgeContrast());
    }

    /**
     * Apply reduce-motion preference.
     *
     * @param {boolean} enabled True to reduce motion
     */
    applyReduceMotion(enabled) {
        document.body.classList.toggle('reduce-motion', enabled);
    }

    /**
     * Apply reduce-transparency preference.
     *
     * @param {boolean} enabled True to reduce transparency
     */
    applyReduceTransparency(enabled) {
        document.body.classList.toggle('reduce-transparency', enabled);
    }

    /**
     * Apply lyrics font size.
     *
     * @param {number} size Font size in pixels
     */
    applyFontSize(size) {
        document.documentElement.style.setProperty('--lyrics-font-size', size + 'px');
    }

    /**
     * Get a human-readable label for a theme name.
     *
     * @param {string} theme Theme key
     * @returns {string} Human-readable label
     */
    getThemeLabel(theme) {
        const labels = {
            'light': 'Light',
            'dark': 'Dark',
            'high-contrast': 'High Contrast',
            'system': 'System',
        };
        return labels[theme] || theme;
    }

    /**
     * Initialise the settings page controls (called after page loads).
     */
    initSettingsPage() {
        /* Account section — user auth buttons */
        this._initAccountSection();

        /* One page, many sections (#2300 W9): wire the jump links, and if the address names a section (or one of the two old
           tab names, #tab-profile / #tab-app) scroll to it. With no hash the page simply opens at the top. */
        this._initSettingsSections();
        mountPp7AlbumSetting(document.getElementById('setting-pp7-album'));
        mountSlideLines(document.getElementById('setting-lines-per-slide'), { settings: true });

        /* Theme buttons */
        document.querySelectorAll('[data-setting-theme]').forEach(btn => {
            const theme = btn.dataset.settingTheme;
            const isActive = this.get('theme') === theme;
            btn.classList.toggle('active', isActive);
            btn.setAttribute('aria-pressed', String(isActive));

            btn.addEventListener('click', () => {
                this.set('theme', theme);
                this.applyTheme(theme);

                /* Update all theme buttons */
                document.querySelectorAll('[data-setting-theme]').forEach(b => {
                    b.classList.toggle('active', b.dataset.settingTheme === theme);
                    b.setAttribute('aria-pressed', String(b.dataset.settingTheme === theme));
                });
            });
        });

        /* Reduce motion toggle */
        const motionToggle = document.getElementById('setting-reduce-motion');
        if (motionToggle) {
            motionToggle.checked = this.get('reduceMotion');
            motionToggle.addEventListener('change', () => {
                this.set('reduceMotion', motionToggle.checked);
                this.applyReduceMotion(motionToggle.checked);
            });
        }

        /* Page transition style (#106) */
        const transitionSelect = document.getElementById('setting-transition');
        if (transitionSelect) {
            transitionSelect.value = localStorage.getItem(STORAGE_TRANSITION) || 'none';
            transitionSelect.addEventListener('change', () => {
                localStorage.setItem(STORAGE_TRANSITION, transitionSelect.value);
                this.app.syncStorage(STORAGE_TRANSITION);
                this._maybePushSync(STORAGE_TRANSITION);
            });
        }

        /* Reduce transparency toggle */
        const transparencyToggle = document.getElementById('setting-reduce-transparency');
        if (transparencyToggle) {
            transparencyToggle.checked = this.get('reduceTransparency');
            transparencyToggle.addEventListener('change', () => {
                this.set('reduceTransparency', transparencyToggle.checked);
                this.applyReduceTransparency(transparencyToggle.checked);
            });
        }

        /* Keyboard shortcuts toggle (#406). Takes effect on next keydown —
           app.js reads the setting at event time, no rebind needed. */
        const shortcutsToggle = document.getElementById('setting-keyboard-shortcuts');
        if (shortcutsToggle) {
            shortcutsToggle.checked = this.get('keyboardShortcuts') !== false;
            shortcutsToggle.addEventListener('change', () => {
                this.set('keyboardShortcuts', shortcutsToggle.checked);
            });
        }

        /* Web MIDI foot-pedal toggle (#1267). Feature-detected: hidden
           entirely (not just disabled) in a browser without
           navigator.requestMIDIAccess — the SAME hidden-when-unsupported
           posture audio.js's hideButtonsIfUnsupported() already uses
           (#602) — rather than left as a dead control nobody can use.
           Default OFF (this.defaults.midiPedal above); unlike the
           keyboard-shortcuts toggle this one does more than flip a flag
           app.js reads later: turning it ON must actually call
           navigator.requestMIDIAccess() (or turning it OFF must release
           those listeners) for the change to take effect without a page
           reload, so this also drives this.app.midiInput directly. */
        const midiToggle = document.getElementById('setting-midi-pedal');
        if (midiToggle) {
            if (typeof navigator === 'undefined' || !('requestMIDIAccess' in navigator)) {
                midiToggle.closest('.form-check')?.classList.add('d-none');
            } else {
                midiToggle.checked = this.get('midiPedal') === true;
                midiToggle.addEventListener('change', () => {
                    const enabled = midiToggle.checked;
                    this.set('midiPedal', enabled);
                    if (this.app.midiInput) {
                        if (enabled) this.app.midiInput.start();
                        else this.app.midiInput.stop();
                    }
                });
            }
        }

        /* What a pedal or key press does in a running service (#2305, D-038
           item 4): scroll a screenful (the default) or jump verse by verse as
           before (#1267). Read live by setlist.js serviceTurn(). */
        const pedalTurnSelect = document.getElementById('setting-pedal-turn');
        if (pedalTurnSelect) {
            pedalTurnSelect.value = this.get('pedalTurn') === 'section' ? 'section' : 'screen';
            pedalTurnSelect.addEventListener('change', () => {
                this.set('pedalTurn', pedalTurnSelect.value === 'section' ? 'section' : 'screen');
            });
        }

        /* Include-audio-offline toggle (#401). Read by the offline download
           flow; when true, each songbook download fetches /api?action=bulk_audio
           and asks the SW to cache every listed audio URL. */
        const audioOfflineToggle = document.getElementById('setting-include-audio-offline');
        if (audioOfflineToggle) {
            audioOfflineToggle.checked = !!this.get('includeAudioOffline');
            audioOfflineToggle.addEventListener('change', () => {
                const enabled = audioOfflineToggle.checked;
                this.set('includeAudioOffline', enabled);
                /* Mirror into the CANONICAL key from constants.js (#1597 RC7).
                   `set()` derives `ihymns_includeAudioOffline` from its prefix,
                   but offline-ui.js reads `ihymns_offline_include_audio` — the
                   two have never agreed, so this preference did nothing for
                   tile downloads. Writing both keeps every reader honest and
                   costs one localStorage write. */
                try {
                    localStorage.setItem(STORAGE_OFFLINE_INCLUDE_AUDIO, enabled ? '1' : '0');
                } catch { /* private mode — the derived key above still applies */ }
                /* THE MISSING DISPATCHER (#1597 RC7). offline-ui.js has had a
                   listener for this event since #453 and nothing ever fired
                   it, so a toggle made mid-session was invisible to the
                   already-wired download buttons. Same silent-no-op class as
                   #1565 and #1581: no error, no toast, just nothing happening.
                   https://developer.mozilla.org/en-US/docs/Web/API/CustomEvent */
                window.dispatchEvent(new CustomEvent(EVT_OFFLINE_SETTINGS_CHANGED, {
                    detail: { includeAudio: enabled },
                }));
            });
        }

        /* Downloads on mobile data (#2416, D-128 answer 1). A plain device-only choice. */
        const mobileDataSelect = document.getElementById('setting-offline-mobile-data');
        if (mobileDataSelect) {
            mobileDataSelect.value = readMobileDataSetting();
            mobileDataSelect.addEventListener('change', () => {
                const v = MOBILE_DATA_CHOICES.includes(mobileDataSelect.value) ? mobileDataSelect.value : MOBILE_DATA_DEFAULT;
                try { localStorage.setItem(STORAGE_OFFLINE_MOBILE_DATA, v); } catch { /* private mode: the choice lasts until the page closes */ }
                /* The worker cannot read this page's storage: tell it now, so a download on mobile data stops or carries on at once. */
                sendDownloadSettings(localStorage);
            });
        }

        /* "Tell me when a download finishes" and the Lock Screen card switch (#2416 W4). Both OFF unless turned on; they follow the account. */
        wireOfflineSwitches(document, {
            storage: localStorage,
            notification: typeof Notification !== 'undefined' ? Notification : null,
            syncStorage: (key) => { this.app.syncStorage(key); },
            tellWorker: () => sendDownloadSettings(localStorage),
        });

        /* Font size slider */
        const fontSlider = document.getElementById('setting-font-size');
        const fontValue = document.getElementById('font-size-value');
        if (fontSlider) {
            fontSlider.value = this.get('fontSize');
            if (fontValue) fontValue.textContent = this.get('fontSize') + 'px';

            fontSlider.addEventListener('input', () => {
                const size = Number(fontSlider.value);
                this.set('fontSize', size);
                this.applyFontSize(size);
                if (fontValue) fontValue.textContent = size + 'px';
            });
        }

        /* Default songbook dropdown (#96) */
        const defaultBookSelect = document.getElementById('setting-default-songbook');
        if (defaultBookSelect) {
            defaultBookSelect.value = localStorage.getItem(STORAGE_DEFAULT_SONGBOOK) || '';
            defaultBookSelect.addEventListener('change', () => {
                const val = defaultBookSelect.value;
                if (val) {
                    localStorage.setItem(STORAGE_DEFAULT_SONGBOOK, val);
                } else {
                    localStorage.removeItem(STORAGE_DEFAULT_SONGBOOK);
                }
                this.app.syncStorage(STORAGE_DEFAULT_SONGBOOK);
                this._maybePushSync(STORAGE_DEFAULT_SONGBOOK);
            });
        }

        /* Numpad live search toggle */
        const liveSearchToggle = document.getElementById('setting-numpad-live-search');
        if (liveSearchToggle) {
            liveSearchToggle.checked = localStorage.getItem(STORAGE_NUMPAD_LIVE_SEARCH) === 'true';
            liveSearchToggle.addEventListener('change', () => {
                const enabled = liveSearchToggle.checked;
                localStorage.setItem(STORAGE_NUMPAD_LIVE_SEARCH, String(enabled));
                this.app.syncStorage(STORAGE_NUMPAD_LIVE_SEARCH);
                this._maybePushSync(STORAGE_NUMPAD_LIVE_SEARCH);
            });
        }

        /* Live Follow leader-idle timeout (#1770 §4.7) — the USER layer of
           the three-layer precedence chain. Empty = no personal preference
           (the server resolver falls through to the org/app layers).
           Deliberately NOT routed through this.get()/set() — those derive
           `this.storagePrefix + key`, which would write
           `ihymns_liveIdleTimeoutMins` and desync from the UNPREFIXED
           STORAGE_LIVE_IDLE_TIMEOUT_MINS constant the sync push/pull (and
           the server-side resolver) both key on verbatim — see that
           constant's doc-comment in constants.js. */
        const liveIdleInput = document.getElementById('setting-live-idle-timeout-mins');
        if (liveIdleInput) {
            liveIdleInput.value = localStorage.getItem(STORAGE_LIVE_IDLE_TIMEOUT_MINS) || '';
            liveIdleInput.addEventListener('change', () => {
                const raw = liveIdleInput.value.trim();
                if (raw === '') {
                    localStorage.removeItem(STORAGE_LIVE_IDLE_TIMEOUT_MINS);
                } else {
                    const parsed = parseInt(raw, 10);
                    const clamped = Math.max(5, Math.min(240, Number.isFinite(parsed) ? parsed : 15));
                    liveIdleInput.value = String(clamped);
                    localStorage.setItem(STORAGE_LIVE_IDLE_TIMEOUT_MINS, String(clamped));
                }
                this.app.syncStorage(STORAGE_LIVE_IDLE_TIMEOUT_MINS);
                this._maybePushSync(STORAGE_LIVE_IDLE_TIMEOUT_MINS);
            });
        }

        /* Colour vision deficiency mode (#319) */
        const cvdSelect = document.getElementById('setting-cvd-mode');
        if (cvdSelect) {
            cvdSelect.value = localStorage.getItem(STORAGE_CVD_MODE) || '';
            cvdSelect.addEventListener('change', () => {
                const mode = cvdSelect.value;
                if (mode) {
                    localStorage.setItem(STORAGE_CVD_MODE, mode);
                    document.documentElement.setAttribute('data-ihymns-cvd', mode);
                } else {
                    localStorage.removeItem(STORAGE_CVD_MODE);
                    document.documentElement.removeAttribute('data-ihymns-cvd');
                }
                this.app.syncStorage(STORAGE_CVD_MODE);   /* #2143: it never reached the shared cookie before */
                this._maybePushSync(STORAGE_CVD_MODE);
            });
        }

        /* Accessible links — opt-in at-rest colour cue (#1984, S1). Mirrors
           the CVD toggle immediately above: a direct localStorage read/write
           + live <html> attribute application, not routed through
           get()/set()'s `ihymns_`-prefix derivation, so the raw exported key
           stays identical to the one admin-theme-init.php's synchronous
           mirror reads. */
        const linkEmphasisToggle = document.getElementById('setting-link-emphasis');
        if (linkEmphasisToggle) {
            linkEmphasisToggle.checked = localStorage.getItem(STORAGE_LINK_EMPHASIS) === 'on';
            linkEmphasisToggle.addEventListener('change', () => {
                if (linkEmphasisToggle.checked) {
                    localStorage.setItem(STORAGE_LINK_EMPHASIS, 'on');
                    document.documentElement.setAttribute('data-ihymns-linkcue', 'on');
                } else {
                    localStorage.removeItem(STORAGE_LINK_EMPHASIS);
                    document.documentElement.removeAttribute('data-ihymns-linkcue');
                }
                this.app.syncStorage(STORAGE_LINK_EMPHASIS);   /* #2143: it never reached the shared cookie before */
                this._maybePushSync(STORAGE_LINK_EMPHASIS);
            });
        }

        /* Analytics consent toggle (Privacy section) */
        const consentToggle = document.getElementById('setting-analytics-consent');
        const consentStatus = document.getElementById('analytics-consent-status');
        if (consentToggle) {
            const current = this.getAnalyticsConsent();
            /* On when services really run: after "Accept", or (undecided) under Do Not Track. */
            consentToggle.checked = !!window.iHymnsAnalyticsPrivacy?.consented(navigator.doNotTrack === '1');
            if (consentStatus) {
                this.updateConsentStatusLabel(consentStatus, current);
            }
            consentToggle.addEventListener('change', () => {
                const newValue = consentToggle.checked ? 'granted' : 'denied';
                this.setAnalyticsConsent(newValue);
                if (consentStatus) {
                    this.updateConsentStatusLabel(consentStatus, newValue);
                }
                if (newValue === 'granted') {
                    this.app.showToast('Analytics enabled. Reloading...', 'success', 1500);
                    setTimeout(() => window.location.reload(), 600);
                } else {
                    this.app.showToast('Analytics disabled. Reloading...', 'info', 1500);
                    setTimeout(() => window.location.reload(), 600);
                }
            });
        }

        /* Clear cache button */
        const clearCacheBtn = document.getElementById('clear-cache-btn');
        if (clearCacheBtn) {
            clearCacheBtn.addEventListener('click', async () => {
                if (!('caches' in window)) return;
                const controller = navigator.serviceWorker?.controller;
                if (controller) {
                    /* Through the worker (#2416): it stops any download, forgets what it had saved and empties every cache in one step. */
                    const answered = new Promise((resolve) => {
                        const onMsg = (ev) => {
                            if (ev.data?.type !== 'CACHES_CLEARED') return;
                            navigator.serviceWorker.removeEventListener('message', onMsg);
                            resolve(true);
                        };
                        navigator.serviceWorker.addEventListener('message', onMsg);
                        setTimeout(() => { navigator.serviceWorker.removeEventListener('message', onMsg); resolve(false); }, 8000);
                    });
                    controller.postMessage({ type: 'CLEAR_ALL_CACHES' });
                    if (await answered) { this.app.showToast('Cache cleared successfully', 'success'); return; }
                }
                /* No worker (or it did not answer): clear what this page can reach. */
                const keys = await caches.keys();
                await Promise.all(keys.map(key => caches.delete(key)));
                this.app.showToast('Cache cleared successfully', 'success');
            });
        }

        /* Export data button (#103) */
        const exportBtn = document.getElementById('export-data-btn');
        if (exportBtn) {
            exportBtn.addEventListener('click', () => this.exportUserData());
        }

        /* Import data input (#103) */
        const importInput = document.getElementById('import-data-input');
        if (importInput) {
            importInput.addEventListener('change', (e) => {
                const file = e.target.files[0];
                if (file) this.importUserData(file);
                importInput.value = '';
            });
        }

        /* Download all songs for offline */
        const downloadBtn = document.getElementById('download-all-songs-btn');
        if (downloadBtn) {
            downloadBtn.addEventListener('click', () => this.downloadAllSongs());
        }

        /* Per-songbook download buttons */
        document.querySelectorAll('.btn-download-songbook').forEach(btn => {
            btn.addEventListener('click', () => {
                const songbookId = btn.dataset.songbookId;
                if (songbookId) this.downloadSongbook(songbookId, btn);
            });
        });

        /* Per-songbook eviction buttons (#401) */
        document.querySelectorAll('.btn-evict-songbook').forEach(btn => {
            btn.addEventListener('click', () => {
                const songbookId = btn.dataset.songbookId;
                if (songbookId) this.evictSongbook(songbookId, btn);
            });
        });

        /* Auto-update offline songs toggle (#132) */
        const autoUpdateToggle = document.getElementById('setting-auto-update-songs');
        if (autoUpdateToggle) {
            autoUpdateToggle.checked = localStorage.getItem(STORAGE_AUTO_UPDATE_SONGS) === 'true';
            autoUpdateToggle.addEventListener('change', () => {
                const enabled = autoUpdateToggle.checked;
                localStorage.setItem(STORAGE_AUTO_UPDATE_SONGS, String(enabled));
                this.app.syncStorage(STORAGE_AUTO_UPDATE_SONGS);
                this._maybePushSync(STORAGE_AUTO_UPDATE_SONGS);
                /* Inform the service worker of the new preference */
                if (navigator.serviceWorker?.controller) {
                    navigator.serviceWorker.controller.postMessage({
                        type: 'SET_AUTO_UPDATE',
                        enabled,
                    });
                }
            });
        }

        /* Check which songbooks are already cached */
        this.updateSongbookCacheStatus();

        /* Re-hydrate download UI if a download is in progress (#358) */
        if (this._downloadState.active) {
            this.updateDownloadProgress(this._downloadState);
        }

        /* Reset settings button */
        const resetBtn = document.getElementById('reset-settings-btn');
        if (resetBtn) {
            resetBtn.addEventListener('click', async () => {
                const ok = await this.app.showConfirm(
                    'Reset all settings to defaults? Your favourites will not be affected.',
                    { title: 'Reset Settings', okText: 'Reset', okClass: 'btn-danger' }
                );
                if (ok) {
                    Object.keys(this.defaults).forEach(key => {
                        localStorage.removeItem(this.storagePrefix + key);
                    });
                    localStorage.removeItem(STORAGE_DEFAULT_SONGBOOK);
                    localStorage.removeItem(STORAGE_TRANSITION);
                    localStorage.removeItem(STORAGE_AUTO_UPDATE_SONGS);
                    localStorage.removeItem(Settings.CONSENT_KEY);
                    /* The download switches and the mobile-data choice (#2416): back to their defaults (both switches OFF, any connection). */
                    localStorage.removeItem(STORAGE_OFFLINE_FINISH_ALERT);
                    localStorage.removeItem(STORAGE_OFFLINE_PROGRESS_PUSH);
                    localStorage.removeItem(STORAGE_OFFLINE_MOBILE_DATA);
                    this.app.syncStorage(STORAGE_OFFLINE_FINISH_ALERT);
                    this.app.syncStorage(STORAGE_OFFLINE_PROGRESS_PUSH);
                    sendDownloadSettings(localStorage);
                    /* Clear shared subdomain cookie (#133) */
                    this.app.subdomainSync?.clear();
                    /* #2143 — record a deletion for exactly the shared settings removed above, so
                       other iHymns sites remove them too instead of handing the old values back. */
                    const removedKeys = [
                        ...Object.keys(this.defaults).map((key) => this.storagePrefix + key),
                        STORAGE_DEFAULT_SONGBOOK, STORAGE_TRANSITION, STORAGE_AUTO_UPDATE_SONGS,
                    ].filter((key) => CROSS_SITE_KEYS.includes(key));
                    this.app.crossSiteSync?.recordRemoval(removedKeys);
                    /* Re-apply defaults */
                    this.applyTheme(this.defaults.theme);
                    this.applyReduceMotion(this.defaults.reduceMotion);
                    this.applyReduceTransparency(this.defaults.reduceTransparency);
                    this.applyFontSize(this.defaults.fontSize);
                    this.app.showToast('Settings reset to defaults', 'success');
                    /* Reload settings page to update controls */
                    this.app.router.navigate('/settings');
                }
            });
        }

        /* Cache status */
        this.updateCacheStatus();
    }

    /* =====================================================================
     * IMPORT / EXPORT USER DATA (#103)
     * ===================================================================== */

    /**
     * Export favourites and set lists as a JSON file download.
     */
    exportUserData() {
        const safeParse = (key) => {
            try { return JSON.parse(localStorage.getItem(key) || '[]'); }
            catch { return []; }
        };

        const data = {
            version: 1,
            exportedAt: new Date().toISOString(),
            app: 'iHymns',
            favorites: safeParse(STORAGE_FAVORITES),
            setlists: safeParse(STORAGE_SETLISTS),
            history: safeParse(STORAGE_HISTORY),
        };

        const blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `ihymns-backup-${new Date().toISOString().slice(0, 10)}.json`;
        a.click();
        URL.revokeObjectURL(url);

        this.app.showToast('Data exported successfully', 'success', 2000);
    }

    /**
     * Import favourites and set lists from a JSON file.
     * @param {File} file The uploaded JSON file
     */
    async importUserData(file) {
        try {
            const text = await file.text();
            const data = JSON.parse(text);

            /* Validate structure */
            if (!data || data.app !== 'iHymns' || !data.version) {
                this.app.showToast('Invalid backup file', 'danger', 3000);
                return;
            }

            const favCount = (data.favorites || []).length;
            const setCount = (data.setlists || []).length;
            const histCount = (data.history || []).length;

            const choice = await this.app.showChoice(
                `Found: ${favCount} favourites, ${setCount} set lists, ${histCount} history entries.`,
                {
                    title: 'Import Data',
                    option1Text: 'Replace existing',
                    option2Text: 'Merge with existing',
                    option1Class: 'btn-warning',
                    option2Class: 'btn-primary',
                }
            );
            if (!choice) return; /* Dismissed */
            const mode = choice === 'option1' ? 'replace' : 'merge';

            /* Favourites and set lists go through THEIR stores (account/profile rewrite PR 2a, step 2a-5),
               never straight into storage. Writing localStorage directly skipped the account sync, so a
               "Replace" import quietly left the removed items on the server and they came back on the
               next sign-in. Through the stores: each item the import removes is queued as a deliberate
               removal (matched by id, never by position), each new item as a deliberate add, and the
               store's own saveAll() saves and schedules the sync. History has no account sync of this
               kind and keeps the direct write. */
            const readList = (key) => {
                try { const v = JSON.parse(localStorage.getItem(key) || '[]'); return Array.isArray(v) ? v : []; }
                catch { return []; }
            };
            const idOf = (x) => (x && typeof x.id === 'string' && x.id) ? x.id : null;
            const favStore = this.app.favorites;
            const listStore = this.app.setList;

            if (Array.isArray(data.favorites)) {
                const before = favStore ? favStore.getAll() : readList(STORAGE_FAVORITES);
                const beforeIds = new Set(before.map(idOf).filter(Boolean));
                let next;
                if (mode === 'replace') {
                    next = data.favorites;
                    const keep = new Set(next.map(idOf).filter(Boolean));
                    /* @undo-exempt: a "Replace" import is chosen in its own dialog and swaps in a whole saved file; the old items go to Recently deleted on the account (set lists) or come back from the file. */
                    favStore?._recordDelete(before.map(idOf).filter((id) => id && !keep.has(id)));
                } else {
                    next = [...before, ...data.favorites.filter((f) => !beforeIds.has(idOf(f)))];
                }
                favStore?._recordAdd(next.map(idOf).filter((id) => id && !beforeIds.has(id)));
                if (favStore) favStore.saveAll(next);
                else { localStorage.setItem(STORAGE_FAVORITES, JSON.stringify(next)); this.app.syncStorage(STORAGE_FAVORITES); }
            }
            if (Array.isArray(data.setlists)) {
                const before = listStore ? listStore.getAll() : readList(STORAGE_SETLISTS);
                const beforeIds = new Set(before.map(idOf).filter(Boolean));
                let next;
                if (mode === 'replace') {
                    next = data.setlists;
                    const keep = new Set(next.map(idOf).filter(Boolean));
                    for (const id of before.map(idOf)) {
                        /* @undo-exempt: same "Replace" import as above; the server keeps each replaced set list for 30 days under Recently deleted. */
                        if (id && !keep.has(id)) listStore?._queuePendingDelete(id);
                    }
                } else {
                    next = [...before, ...data.setlists.filter((l) => !beforeIds.has(idOf(l)))];
                }
                if (listStore) listStore.saveAll(next);
                else { localStorage.setItem(STORAGE_SETLISTS, JSON.stringify(next)); this.app.syncStorage(STORAGE_SETLISTS); }
            }
            if (data.history) {
                if (mode === 'replace') {
                    localStorage.setItem(STORAGE_HISTORY, JSON.stringify(data.history));
                } else {
                    const existing = JSON.parse(localStorage.getItem(STORAGE_HISTORY) || '[]');
                    const existingIds = new Set(existing.map(h => h.id));
                    const merged = [...existing, ...data.history.filter(h => !existingIds.has(h.id))];
                    localStorage.setItem(STORAGE_HISTORY, JSON.stringify(merged.slice(0, 20)));
                }
                /* Sync imported history to the cross-domain bridge (#133) */
                this.app.syncStorage(STORAGE_HISTORY);
            }

            this.app.showToast(`Data imported (${mode})`, 'success', 2000);
        } catch (error) {
            console.error('[Settings] Import error:', error);
            this.app.showToast('Failed to import data. Check the file format.', 'danger', 3000);
        }
    }

    /**
     * Fetch the slim song index (id/number/title/songbook, no lyrics) once
     * and cache it in memory. Used by the offline-download feature to
     * enumerate songbook IDs + song counts — the only fields it needs.
     * config.dataUrl points at ?action=songs_index (WS-I #1017), so this is
     * a few hundred KB rather than the old ~5.7 MB corpus.
     * @returns {Promise<Array>} Array of slim song rows
     */
    async getSongsData() {
        if (this._songsDataCache) return this._songsDataCache;
        const response = await apiFetch(this.app.config.dataUrl);
        if (!response.ok) throw new Error('Failed to fetch song index');
        const data = await response.json();
        this._songsDataCache = data.songs || [];
        return this._songsDataCache;
    }

    /**
     * Download ALL songs for offline use via bulk API.
     * Sends songbook IDs to the service worker which fetches entire
     * songbooks in single requests (~6 requests instead of 3,612).
     */
    async downloadAllSongs() {
        const btn = document.getElementById('download-all-songs-btn');
        const statusEl = document.getElementById('download-songs-status');
        const progressWrap = document.getElementById('download-songs-progress');

        if (!mayKeepSongs()) { this.app.showToast(ROOM_SAVING_MESSAGE, 'info', 5000); return; }   /* #2613 */
        if (!btn || !('serviceWorker' in navigator) || !navigator.serviceWorker.controller) {
            this.app.showToast('Offline downloads require an active service worker. Please reload and try again.', 'warning');
            return;
        }

        btn.disabled = true;
        btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1" aria-hidden="true"></i> Preparing...';
        if (statusEl) statusEl.textContent = '';
        if (progressWrap) progressWrap.classList.remove('d-none');

        try {
            /* #1597 RC6 — request persistence + report free space before we
               start writing tens of megabytes. */
            await this._prepareStorageForDownload(statusEl);

            const songs = await this.getSongsData();

            if (songs.length === 0) {
                this.app.showToast('No songs found to download', 'warning');
                btn.disabled = false;
                btn.innerHTML = '<i class="fa-solid fa-cloud-arrow-down me-1" aria-hidden="true"></i> Download All Songbooks';
                return;
            }

            /* Build list of unique songbook IDs for bulk download */
            const songbookSet = new Set(songs.map(s => s.songbook));
            const songbooks = [...songbookSet].filter(Boolean);

            if (statusEl) statusEl.textContent = `Downloading 0 / ${songs.length} songs...`;

            /* D-128 answer 1 — "Wi-Fi only" keeps even song words off mobile data. */
            if (!downloadAllowedOnConnection('words', readMobileDataSetting(), navigator.connection).allowed) {
                this.app.showToast('Your setting keeps downloads off mobile data. Connect to Wi-Fi to download.', 'info', 4000);
                this._resetDownloadUi('Waiting for Wi-Fi.');   /* #2433 — give the button back */
                return;
            }

            /* Track download state so progress survives page navigation (#358) */
            this._downloadState = { active: true, completed: 0, failed: 0, total: songs.length };

            /* Disable all songbook buttons during bulk download */
            document.querySelectorAll('.btn-download-songbook').forEach(b => b.disabled = true);

            navigator.serviceWorker.controller.postMessage({
                type: 'CACHE_ALL_SONGS',
                songbooks: songbooks,
                totalSongs: songs.length,
                /* #2433 — each book's size, so every watching tab knows the whole total from the start. */
                counts: songs.reduce((m, s) => { if (s.songbook) m[s.songbook] = (m[s.songbook] || 0) + 1; return m; }, {}),
            });

            /* If audio-offline is on, dispatch per-songbook audio pre-cache
               jobs in parallel with the lyric pre-cache. The SW handles them
               independently — completion is reported via CACHE_AUDIO_PROGRESS. */
            if (this.get('includeAudioOffline')) {
                queueAudioCacheForSongbooks(songbooks);
            }

        } catch (error) {
            console.error('[Settings] Download all songs error:', error);
            this.app.showToast('Failed to start download. Please try again.', 'danger');
            btn.disabled = false;
            btn.innerHTML = '<i class="fa-solid fa-cloud-arrow-down me-1" aria-hidden="true"></i> Download All Songbooks';
            if (progressWrap) progressWrap.classList.add('d-none');
        }
    }

    /**
     * Download a single songbook for offline use.
     * @param {string} songbookId Songbook abbreviation (e.g. 'CP', 'MP')
     * @param {HTMLElement} btn The clicked button element
     */
    async downloadSongbook(songbookId, btn) {
        if (!mayKeepSongs()) { this.app.showToast(ROOM_SAVING_MESSAGE, 'info', 5000); return; }   /* #2613 */
        if (!('serviceWorker' in navigator) || !navigator.serviceWorker.controller) {
            this.app.showToast('Offline downloads require an active service worker.', 'warning');
            return;
        }

        const statusEl = document.getElementById('download-songs-status');
        const progressWrap = document.getElementById('download-songs-progress');
        const originalHtml = btn.innerHTML;

        btn.disabled = true;
        btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i>';
        if (progressWrap) progressWrap.classList.remove('d-none');

        try {
            await this._prepareStorageForDownload(statusEl);   /* #1597 RC6 */

            const songs = await this.getSongsData();
            const songbookSongs = songs.filter(s => s.songbook === songbookId);

            if (songbookSongs.length === 0) {
                this.app.showToast(`No songs found in ${songbookId}`, 'warning');
                btn.disabled = false;
                btn.innerHTML = originalHtml;
                return;
            }

            if (statusEl) statusEl.textContent = `Downloading ${songbookId}...`;

            /* Track download state so progress survives page navigation (#358) */
            this._downloadState = { active: true, completed: 0, failed: 0, total: songbookSongs.length };

            navigator.serviceWorker.controller.postMessage({
                type: 'CACHE_ALL_SONGS',
                songbooks: [songbookId],
                totalSongs: songbookSongs.length,
                counts: { [songbookId]: songbookSongs.length },
            });

            if (this.get('includeAudioOffline')) {
                queueAudioCacheForSongbooks([songbookId]);
            }

        } catch (error) {
            console.error(`[Settings] Download songbook ${songbookId} error:`, error);
            this.app.showToast(`Failed to download ${songbookId}. Please try again.`, 'danger');
            btn.disabled = false;
            btn.innerHTML = originalHtml;
            if (progressWrap) progressWrap.classList.add('d-none');
        }
    }

    /**
     * Global handler for SW download progress messages (#358).
     * Updates persistent state and routes to the settings page UI
     * updater if available, otherwise shows a completion toast.
     * @param {object} data Progress data: { completed, failed, total }
     */
    _handleDownloadProgress(data) {
        /* A quiet "it stopped" report (Cancel, Pause, Remove, Clear cache, an empty book, a failed list): put the button, the
           status line and the bar back, with no toast. Ignored when nothing was running here. */
        if (data.quiet) {
            if (!this._downloadState.active) return;
            this._downloadState = { active: false, completed: 0, failed: 0, total: 0 };
            this._resetDownloadUi(data.status || '');
            return;
        }
        /* A "done" report with no download running on this page (a second tab, a page load, a Remove after the end) is old news:
           ignore it, so the "All N songs downloaded" toast cannot come back. The page that started the download is active. */
        if (data.done === true && !this._downloadState.active) return;
        /* One book of several finished but another is still running: show the totals so far, end nothing, no toast yet. */
        if (data.done === true && data.last === false) {
            data = this._neverBackwards({ ...data, done: false, status: undefined });
            this._downloadState = { active: true, completed: data.completed, failed: data.failed, total: data.total, books: data.books, cancelled: data.cancelled };
            this.updateDownloadProgress(data);
            return;
        }
        /* While a round is running, the figure only goes up: books not yet started add their total late, so keep the larger
           numbers already shown (the page knows the full count when it starts Download All). */
        if (data.done === false) data = this._neverBackwards(data);
        this._downloadState = {
            active: !Settings.downloadIsComplete(data),
            completed: data.completed,
            failed: data.failed,
            total: data.total,
            books: data.books,
            cancelled: data.cancelled,
        };
        /* Try to update the settings page UI (may not exist) */
        this.updateDownloadProgress(data);
    }

    /** Keep the progress figure from going down while a download round is running (see _handleDownloadProgress). */
    _neverBackwards(data) {
        const prev = this._downloadState;
        if (!prev || !prev.active) return data;
        /* #2433 — a book removed or cancelled really does lower the total: holding the old one stops the bar short. */
        const shrunk = (prev.books || []).some((b) => !(data.books || []).includes(b))
            || (data.cancelled || []).some((b) => !(prev.cancelled || []).includes(b));
        if (shrunk) return data;
        return {
            ...data,
            total: Math.max(Number(data.total) || 0, Number(prev.total) || 0),
            completed: Math.max(Number(data.completed) || 0, Number(prev.completed) || 0),
            failed: Math.max(Number(data.failed) || 0, Number(prev.failed) || 0),
        };
    }

    /** Put the Settings download controls back to rest (no toast): used when a download stops without finishing. */
    _resetDownloadUi(statusText) {
        const btn = document.getElementById('download-all-songs-btn');
        const statusEl = document.getElementById('download-songs-status');
        const progressWrap = document.getElementById('download-songs-progress');
        const progressBar = document.getElementById('download-songs-bar');
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="fa-solid fa-cloud-arrow-down me-1" aria-hidden="true"></i> Download All Songbooks';
        }
        if (statusEl) statusEl.textContent = statusText || '';
        if (progressBar) {
            progressBar.style.width = '0%';
            progressBar.setAttribute('aria-valuenow', '0');
            progressBar.classList.remove('progress-bar-animated', 'progress-bar-striped', 'bg-success', 'bg-warning');
        }
        if (progressWrap) progressWrap.classList.add('d-none');
        document.querySelectorAll('.btn-download-songbook').forEach(b => {
            b.disabled = false;
            b.innerHTML = '<i class="fa-solid fa-cloud-arrow-down" aria-hidden="true"></i>';
        });
        this.updateCacheStatus?.();
        this.updateSongbookCacheStatus?.();
    }

    /**
     * Is this the TERMINAL progress message for a download? (#1597 RC5)
     *
     * ELI5: decides when the progress bar is allowed to stop spinning.
     *
     * WHY THIS EXISTS
     * ---------------
     * The song path used to complete only on `completed + failed >= total`,
     * and those numbers are counted in DIFFERENT UNITS: the service worker
     * increments `failed` once per BOOK when a songbook fetch fails, while
     * `total` is a count of SONGS. One failed book therefore left the sum
     * permanently short of the total and the bar spun forever, with no error
     * shown — the user had no way to tell a stuck download from a slow one.
     *
     * The SW's own `done` flag is the authoritative signal: it is set on the
     * final report of every terminating path (success, partial failure, and
     * the caches.open() catch). The audio path has honoured it since #401;
     * this makes the song path agree. The arithmetic is kept as a fallback for
     * a SW that predates the flag (an old worker can still be driving the page
     * until the user accepts the update prompt).
     *
     * @param {{completed:number, failed:number, total:number, done?:boolean, error?:string}} data
     * @returns {boolean}
     */
    static downloadIsComplete(data) {
        if (!data) return false;
        if (data.done === true) return true;
        /* An `error` means the SW gave up; nothing further is coming. */
        if (data.error) return true;
        /* An explicit "not done" (the manager's progress while a job runs) is trusted, even while nothing is counted yet. */
        if (data.done === false) return false;
        const total = Number(data.total) || 0;
        if (total <= 0) return true;   /* nothing to do, never "in progress" */
        return (Number(data.completed) || 0) + (Number(data.failed) || 0) >= total;
    }

    /**
     * Handle audio pre-cache progress messages from the SW (#401).
     * @param {{songbook:string, completed:number, failed:number, total:number, done?:boolean}} data
     */
    _handleAudioProgress(data) {
        const statusEl = document.getElementById('download-audio-status');
        if (!statusEl) return;
        const { songbook, completed, failed, total, done } = data;
        if (done) {
            statusEl.textContent = failed > 0
                ? `${songbook} audio: ${completed} cached, ${failed} failed`
                : `${songbook} audio: ${completed} cached`;
            if (failed === 0) {
                setTimeout(() => { statusEl.textContent = ''; }, 4000);
            }
            this._refreshSongbookCacheSizes();
        } else {
            statusEl.textContent = `${songbook} audio: ${completed + failed} / ${total}…`;
        }
    }

    /**
     * Update the download progress UI from service worker messages.
     * Safe to call when the settings page is not visible — DOM lookups
     * will return null and updates are silently skipped.
     * @param {object} data Progress data: { completed, failed, total }
     */
    updateDownloadProgress(data) {
        const btn = document.getElementById('download-all-songs-btn');
        const statusEl = document.getElementById('download-songs-status');
        const progressWrap = document.getElementById('download-songs-progress');
        const progressBar = document.getElementById('download-songs-bar');

        const { completed, failed, total } = data;
        /* #2433 — books left paused or cancelled: never say "All songs downloaded" over them. */
        const unfinished = Number(data.unfinished) || 0;
        const leftText = `${unfinished} ${unfinished === 1 ? 'songbook is' : 'songbooks are'} paused or cancelled`;
        const done = Settings.downloadIsComplete(data);
        /* Guard the divide: `total` is 0 on the "nothing to download" path and
           the bar would otherwise be set to `NaN%`, which browsers drop —
           leaving a stuck-looking empty bar. Clamp so a `failed`-per-book
           overshoot can't render 130%. */
        const percent = total > 0
            ? Math.min(100, Math.round(((completed + failed) / total) * 100))
            : (done ? 100 : 0);

        const statusMsg = data.status || `Downloading ${completed + failed} / ${total} songs...`;
        if (statusEl) statusEl.textContent = statusMsg;
        if (progressWrap) progressWrap.classList.remove('d-none');
        if (progressBar) {
            progressBar.style.width = percent + '%';
            progressBar.setAttribute('aria-valuenow', String(percent));
        }

        /* Download complete — see Settings.downloadIsComplete() for why this is
           no longer plain arithmetic (#1597 RC5). */
        if (done) {
            this._downloadState.active = false;

            if (btn) {
                btn.disabled = false;
                btn.innerHTML = '<i class="fa-solid fa-cloud-arrow-down me-1" aria-hidden="true"></i> Download All Songbooks';
            }
            if (progressBar) {
                progressBar.classList.remove('progress-bar-animated', 'progress-bar-striped');
                progressBar.classList.add((data.error || failed > 0) ? 'bg-warning' : 'bg-success');
            }
            if (statusEl) {
                /* An `error` is the SW telling us it gave up entirely (storage
                   quota, private mode, Safari ITP) — say so rather than
                   claiming "All 0 songs saved", which is the kind of cheerful
                   lie this whole issue is about (#1597 RC5). */
                if (data.error) {
                    statusEl.textContent = `Download stopped — ${data.error}`;
                } else {
                    statusEl.textContent = failed > 0
                        ? `Done — ${completed} saved, ${failed} failed`
                        : (unfinished ? `${completed} songs saved. ${leftText}.` : `All ${completed} songs saved for offline use`);
                }
            }
            /* Re-enable all songbook buttons */
            document.querySelectorAll('.btn-download-songbook').forEach(b => {
                b.disabled = false;
                b.innerHTML = '<i class="fa-solid fa-cloud-arrow-down" aria-hidden="true"></i>';
            });
            this.app.showToast(
                data.error
                    ? `Download stopped — ${data.error}`
                    : (failed > 0
                        ? `Downloaded ${completed} songs (${failed} failed)`
                        : (unfinished ? `${completed} songs downloaded. ${leftText}.` : `All ${completed} songs downloaded for offline use`)),
                (data.error || failed > 0) ? 'warning' : (unfinished ? 'info' : 'success')
            );
            this.updateCacheStatus();
            this.updateSongbookCacheStatus();
        }
    }

    /**
     * Check how many songs from each songbook are cached and update the UI.
     */
    async updateSongbookCacheStatus() {
        if (!('caches' in window)) return;

        try {
            /* BOTH song buckets (#1597 RC1). Deliberate downloads live in the
               untrimmed `ihymns-saved-songs`; reading only the recency bucket
               here would report a completed songbook as "0 / 3517" the moment
               the split shipped. Opening a cache that does not exist yet is
               harmless — caches.open() creates it empty. */
            const cachedUrls = new Set();
            for (const name of [CACHE_SONGS_SAVED, CACHE_SONGS_RECENT]) {
                const cache = await caches.open(name);
                for (const k of await cache.keys()) {
                    const id = new URL(k.url).searchParams.get('id');
                    if (id) cachedUrls.add(id);   /* null = the migration sentinel */
                }
            }
            const songs = await this.getSongsData();

            /* Group songs by songbook */
            const songbooks = {};
            songs.forEach(s => {
                if (!songbooks[s.songbook]) songbooks[s.songbook] = { total: 0, cached: 0 };
                songbooks[s.songbook].total++;
                if (cachedUrls.has(s.id)) songbooks[s.songbook].cached++;
            });

            /* Update status labels */
            document.querySelectorAll('.offline-songbook-status').forEach(el => {
                const id = el.dataset.songbook;
                const info = songbooks[id];
                if (!info) return;

                if (info.cached === 0) {
                    el.textContent = '';
                } else if (info.cached >= info.total) {
                    el.textContent = 'All saved';
                    el.classList.add('text-success');
                    el.classList.remove('text-muted');
                } else {
                    el.textContent = `${info.cached} / ${info.total}`;
                }
            });

            /* Update download buttons — show checkmark if fully cached */
            document.querySelectorAll('.btn-download-songbook').forEach(btn => {
                const id = btn.dataset.songbookId;
                const info = songbooks[id];
                if (info && info.cached >= info.total) {
                    btn.classList.remove('btn-outline-success');
                    btn.classList.add('btn-success');
                    btn.innerHTML = '<i class="fa-solid fa-check" aria-hidden="true"></i>';
                    btn.title = `${id} — all songs saved offline`;
                }
                /* Show the matching "Remove from offline" button only when
                   the songbook actually has cached content. */
                const evictBtn = document.querySelector(
                    `.btn-evict-songbook[data-songbook-id="${id}"]`
                );
                if (evictBtn) {
                    evictBtn.classList.toggle('d-none', !info || info.cached === 0);
                }
            });

            /* Replace the server-side estimate with the real cached size. */
            this._refreshSongbookCacheSizes();
        } catch {
            /* Ignore — non-critical */
        }
    }

    /**
     * Ask the SW for per-songbook cached byte totals (#401).
     * Updates each `.offline-songbook-size` span with a real size when
     * the songbook has cached content.
     */
    _refreshSongbookCacheSizes() {
        if (!('serviceWorker' in navigator) || !navigator.serviceWorker.controller) return;

        const handler = (event) => {
            if (event.data?.type !== 'CACHE_SIZES') return;
            navigator.serviceWorker.removeEventListener('message', handler);
            const sizes = event.data.sizes || {};
            document.querySelectorAll('.offline-songbook-size').forEach(el => {
                const row = el.closest('.offline-songbook-row');
                const id = row?.querySelector('[data-songbook-id]')?.dataset.songbookId;
                if (!id) return;
                const bytes = sizes[id] || sizes[id?.toUpperCase()] || 0;
                if (bytes > 0) {
                    el.textContent = bytes >= 1048576
                        ? (bytes / 1048576).toFixed(1) + ' MB'
                        : Math.round(bytes / 1024) + ' KB';
                    el.classList.remove('text-muted');
                }
            });
        };
        navigator.serviceWorker.addEventListener('message', handler);
        navigator.serviceWorker.controller.postMessage({ type: 'GET_CACHE_SIZES' });
    }

    /**
     * Prepare storage for a DELIBERATE download (#1597 RC6).
     *
     * ELI5: before downloading a lot, ask the browser not to throw it away,
     * then tell the user how much room they have.
     *
     * Two things the app never did before this issue: it never called
     * `navigator.storage.persist()` at all (so Safari could evict a whole
     * songbook after 7 idle days), and it never called the `getStorageEstimate()`
     * helper that had sat unused in offline-ui.js since #354 — so a user with
     * 40 MB free got no warning, just a download that failed part-way.
     *
     * Purely advisory: it reports, it never blocks. A browser without
     * StorageManager returns `supported: false` and we say nothing rather than
     * inventing a scary message.
     *
     * @param {HTMLElement|null} statusEl Where to write the advisory line
     * @returns {Promise<void>}
     */
    async _prepareStorageForDownload(statusEl) {
        try {
            const [persistence, estimate] = await Promise.all([
                requestPersistentStorage(),
                getStorageEstimate(),
            ]);

            if (persistence.supported && !persistence.persisted) {
                /* Not fatal — most engines only grant this to installed /
                   high-engagement origins. Logged so a support conversation
                   can tell "evicted" apart from "never saved". */
                console.info('[Settings] Persistent storage not granted; downloads remain evictable');
            }

            if (!estimate.supported || estimate.quota <= 0) return;

            if (statusEl) {
                statusEl.textContent = `Preparing download — ${formatBytes(estimate.freeBytes)} free`;
            }
            /* 50 MB free / 5 % of quota is the baseline the getStorageEstimate()
               doc-block recommends for the offline-songbook flows. */
            if (estimate.freeBytes < 50 * 1024 * 1024 || estimate.freeRatio < 0.05) {
                this.app.showToast(
                    `Only ${formatBytes(estimate.freeBytes)} of storage left — the download may not finish.`,
                    'warning',
                    6000
                );
            }
        } catch (err) {
            /* Never let a storage-advisory failure stop a download. */
            console.warn('[Settings] Storage pre-flight skipped:', err && err.message);
        }
    }

    /**
     * Remove every cached entry for a songbook (#401). Asks the SW to
     * purge both the song-page cache and the audio/sheet-music cache.
     * @param {string} songbookId
     * @param {HTMLElement} btn
     */
    async evictSongbook(songbookId, btn) {
        if (!navigator.serviceWorker?.controller) {
            this.app.showToast('Service worker not available.', 'warning');
            return;
        }
        const ok = await this.app.showConfirm(
            `Remove all cached content for ${songbookId}? You can re-download at any time.`,
            { title: 'Remove from offline', okText: 'Remove', okClass: 'btn-warning' }
        );
        if (!ok) return;

        const handler = (event) => {
            if (event.data?.type !== 'SONGBOOK_EVICTED' || event.data.songbook !== songbookId) return;
            navigator.serviceWorker.removeEventListener('message', handler);
            this.app.showToast(
                event.data.removed > 0
                    ? `${songbookId} removed from offline (${event.data.removed} entries)`
                    : `${songbookId} had no cached entries`,
                'success'
            );
            /* Reset the corresponding download button to its starting state */
            const dlBtn = document.querySelector(
                `.btn-download-songbook[data-songbook-id="${songbookId}"]`
            );
            if (dlBtn) {
                dlBtn.classList.remove('btn-success');
                dlBtn.classList.add('btn-outline-success');
                dlBtn.innerHTML = '<i class="fa-solid fa-cloud-arrow-down" aria-hidden="true"></i>';
                dlBtn.title = '';
            }
            this.updateSongbookCacheStatus();
            this.updateCacheStatus();
        };
        navigator.serviceWorker.addEventListener('message', handler);
        navigator.serviceWorker.controller.postMessage({
            type: 'EVICT_SONGBOOK',
            songbook: songbookId,
        });
    }

    /**
     * Save a single song for offline use (called from song page button).
     * @param {string} songId The song ID (e.g. 'CP-0001')
     * @param {HTMLElement} btn The clicked button
     */
    async saveSongOffline(songId, btn) {
        if (!mayKeepSongs()) { this.app.showToast(ROOM_SAVING_MESSAGE, 'info', 5000); return; }   /* #2613 */
        if (!('serviceWorker' in navigator) || !navigator.serviceWorker.controller) {
            this.app.showToast('Service worker not ready. Please reload.', 'warning');
            return;
        }

        const originalHtml = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1" aria-hidden="true"></i> Saving...';

        /* Deliberate intent → ask for persistent storage first (#1597 RC6). */
        requestPersistentStorage().catch(() => { /* best effort */ });

        /* Use CACHE_SONG message — same protocol the router already uses, but
           with `saved: true` so the SW files it in the untrimmed bucket
           instead of the recency bucket the next song view would trim
           (#1597 RC1). */
        const apiUrl = `/api?page=song&id=${encodeURIComponent(songId)}`;
        const reply = new MessageChannel();
        let failed = false;
        reply.port1.onmessage = () => { failed = true; };
        navigator.serviceWorker.controller.postMessage({
            type: 'CACHE_SONG',
            url: apiUrl,
            saved: true,
        }, [reply.port2]);

        /* The service worker saves in its own time, so look every half second. Give up (and say so)
           when it says the save failed, or after 20 seconds, so a slow connection is not told it failed. */
        const deadline = Date.now() + 20000;
        const check = async () => {
            try {
                if (await caches.match(apiUrl)) {
                    btn.classList.remove('btn-outline-secondary');
                    btn.classList.add('btn-success');
                    btn.innerHTML = '<i class="fa-solid fa-check me-1" aria-hidden="true"></i> <span>Saved Offline</span>';
                    btn.disabled = true;
                } else if (!failed && Date.now() < deadline) {
                    setTimeout(check, 500);
                } else {
                    btn.disabled = false;
                    btn.innerHTML = originalHtml;
                    this.app.showToast('This song could not be saved.', 'warning', 4000);
                }
            } catch {
                btn.disabled = false;
                btn.innerHTML = originalHtml;
            }
        };
        setTimeout(check, 500);
    }

    /**
     * Check if a specific song is already cached and update the button state.
     * @param {string} songId Song ID
     * @param {HTMLElement} btn The save-offline button
     */
    async checkSongCacheStatus(songId, btn) {
        if (!('caches' in window)) return;
        try {
            const apiUrl = `/api?page=song&id=${encodeURIComponent(songId)}`;
            /* `caches.match()` with no cacheName searches EVERY bucket, so this
               finds the song whether it was deliberately downloaded
               (`ihymns-saved-songs`) or merely viewed (`ihymns-recent-songs`)
               — #1597 RC1.
               https://developer.mozilla.org/en-US/docs/Web/API/CacheStorage/match */
            const match = await caches.match(apiUrl);
            if (match) {
                btn.classList.remove('btn-outline-secondary');
                btn.classList.add('btn-success');
                btn.innerHTML = '<i class="fa-solid fa-check me-1" aria-hidden="true"></i> <span>Saved Offline</span>';
                btn.disabled = true;
            }
        } catch {
            /* Ignore */
        }
    }

    /**
     * Update the cache status display on the settings page.
     */
    async updateCacheStatus() {
        const statusEl = document.getElementById('cache-status');
        if (!statusEl) return;

        if ('caches' in window) {
            const keys = await caches.keys();
            statusEl.textContent = keys.length > 0 ? `Active (${keys.length} cache(s))` : 'No caches';
            statusEl.className = keys.length > 0 ? 'badge bg-success' : 'badge bg-secondary';
        } else {
            statusEl.textContent = 'Not supported';
            statusEl.className = 'badge bg-warning';
        }
    }

    /* =====================================================================
     * ACCOUNT SECTION — User auth integration
     * ===================================================================== */

    /**
     * Wire the section links at the top of the Settings page and honour a section named in the address (#2300 W9).
     * The old tab names still work (#tab-profile lands in Account, #tab-app in Appearance); see settings-sections.js.
     */
    _initSettingsSections() {
        bindSettingsJumpNav(document);
        const id = sectionForHash(window.location.hash);
        if (id) jumpToSection(document, id);
    }

    /**
     * Initialise the account section in settings.
     * Shows logged-in or logged-out state and binds button handlers.
     */
    _initAccountSection() {
        const auth = this.app.userAuth;
        if (!auth) return;

        /* Apply current auth state to the card */
        this.refreshAccountSection();

        /* Sign In button */
        document.getElementById('btn-auth-login')?.addEventListener('click', () => {
            auth.showAuthModal('login');
        });

        /* Create Account button */
        document.getElementById('btn-auth-register')?.addEventListener('click', () => {
            auth.showAuthModal('register');
        });

        /* Sync button */
        document.getElementById('btn-auth-sync')?.addEventListener('click', async () => {
            this.app.showToast('Syncing set lists...', 'info', 2000);
            await auth.triggerSetlistSync();
            /* Refresh account section display */
            this._initAccountSection();
        });

        /* Sign Out button */
        document.getElementById('btn-auth-logout')?.addEventListener('click', async () => {
            const r = await auth.logout();
            if (!r.signedOut) return;   /* PR 2c-3: the person chose to stay signed in */
            this.app.showToast('Signed out', 'info', 2000);
            /* Refresh account section display */
            this._initAccountSection();
        });

        /* App-settings sync toggle. Default = on; storing 'false' opts out. */
        const syncToggle = document.getElementById('setting-sync-app-settings');
        if (syncToggle) {
            syncToggle.checked = localStorage.getItem(SYNC_TOGGLE_KEY) !== 'false';
            syncToggle.addEventListener('change', () => {
                if (syncToggle.checked) {
                    localStorage.removeItem(SYNC_TOGGLE_KEY);
                    /* The older sync pushes this device's prefs at once. The new one never pushes everything (that would
                       overwrite newer account values and bring back removed items): it starts again with a full read. */
                    if (this.app.profileSync?.isActive?.()) this.app.profileSync.resumeAfterOptIn();
                    else this._pushSyncedSettings();
                } else {
                    localStorage.setItem(SYNC_TOGGLE_KEY, 'false');
                }
                /* The new sync steps aside while this person's own switch is off: tell anything that depends on it (the searches row). */
                this.app.profileSync?.refreshActive?.();
                this.refreshAccountSection();   /* #2300 W9: the badges say "Follows your account" only while sync is on */
            });
        }

        /* "Keep my recent searches in my account" (#2177). Off unless switched on; the row only appears where the new
           account sync is active for this site. The switch itself is a setting that follows the account. */
        bindSearchHistorySyncRow(document, this.app, localStorage);

        /* "Pause history" and "Clear history" (#2300 W14). */
        bindHistoryControlsRow(document, this.app, localStorage);

        /* "Who can help me back in" (#2300 W3): the person's own yes or no per church, and cancelling a waiting link. */
        bindResetHelpSettings(document, this.app, localStorage);

        /* Profile save — update display name + email */
        const profileForm = document.getElementById('profile-form');
        if (profileForm && !profileForm.dataset.bound) {
            profileForm.dataset.bound = '1';
            profileForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const displayName = document.getElementById('profile-display-name').value.trim();
                const email       = document.getElementById('profile-email').value.trim();
                const msg = document.getElementById('profile-msg');
                const show = (text, kind) => {
                    if (!msg) return;
                    msg.className = 'alert py-2 small alert-' + kind;
                    msg.textContent = text;
                    msg.classList.remove('d-none');
                };
                const pwRow = document.getElementById('profile-password-row');
                const pwInput = document.getElementById('profile-current-password');
                const result = await auth.updateProfile({ displayName, email, currentPassword: pwInput?.value || '' });
                if (result.success) {
                    if (pwInput) pwInput.value = '';
                    pwRow?.classList.add('d-none');
                    const st = document.getElementById('profile-email-status');
                    if (result.emailChanged) {
                        if (st) { st.textContent = 'Not confirmed yet'; st.classList.remove('d-none'); }
                        show('Profile saved. Your new email address must be confirmed: open the link we emailed to it. We also told the old address.', 'success');
                    } else {
                        show('Profile saved.', 'success');
                    }
                } else if (result.reason === 'reauth_required' || result.reason === 'wrong_password') {
                    /* The server asks for the current password before an email address changes. */
                    pwRow?.classList.remove('d-none');
                    pwInput?.focus();
                    show(result.reason === 'wrong_password' ? 'That password is not correct.' : 'Enter your current password to change your email address.', 'warning');
                } else if (result.reason === 'email_in_use') {
                    show('That email address is already used by another account.', 'danger');
                } else {
                    show(result.error || 'Could not save profile.', 'danger');
                }
            });
        }

        /* Picture choice (#616, #2300 W11) — POSTs the chosen radio value to auth_update_avatar_service.
           The choices come from the page (which draws them from the one PHP list); nothing is typed here. */
        const avatarForm = document.getElementById('avatar-form');
        if (avatarForm && !avatarForm.dataset.bound) {
            avatarForm.dataset.bound = '1';
            const msg = document.getElementById('avatar-msg');
            const show = (text, kind) => {
                if (!msg) return;
                msg.className = 'alert py-2 small alert-' + kind;
                msg.textContent = text;
                msg.classList.remove('d-none');
            };
            /* Keep the cached person in step with what the server says, so the header changes at once.
               saveCredentials broadcasts ihymns:auth-changed, which redraws the header picture. */
            const remember = (data) => {
                const cached = auth.getUser() || {};
                cached.avatar_service = data.avatar_service ?? null;
                if (data.avatar_photo_url) cached.avatar_photo_url = data.avatar_photo_url; else delete cached.avatar_photo_url;
                const token = auth.getToken();
                if (token) auth.saveCredentials(token, cached);
            };
            avatarForm.addEventListener('change', (e) => {
                if (e.target?.name === 'avatar_service') this._syncAvatarPanel(auth.getUser());
            });
            avatarForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const chosen = avatarForm.querySelector('input[name="avatar_service"]:checked');
                const value = chosen ? chosen.value : 'initials';
                try {
                    const res = await apiFetch(`${this.app.config.apiUrl}?action=auth_update_avatar_service`, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', ...auth.authHeaders() },
                        body: JSON.stringify({ avatar_service: value }),
                    });
                    const data = await res.json();
                    if (!res.ok) {
                        show(data.reason === 'no_photo' ? 'Choose and upload a picture first.' : (data.error || 'Could not save your picture choice.'), 'danger');
                        return;
                    }
                    remember(data);
                    show('Picture choice saved.', 'success');
                } catch {
                    show('Network error. Please try again.', 'danger');
                }
            });

            /* The photo: choose, crop with the sliders, then send the cut-out square. */
            const fileInput = document.getElementById('avatar-photo-file');
            const cropArea  = document.getElementById('avatar-crop-area');
            const canvas    = document.getElementById('avatar-crop-canvas');
            const zoom = document.getElementById('avatar-crop-zoom');
            const panX = document.getElementById('avatar-crop-x');
            const panY = document.getElementById('avatar-crop-y');
            let picked = null;
            const redraw = () => {
                if (!picked || !canvas) return;
                drawCrop(canvas, picked, cropRect(picked.naturalWidth, picked.naturalHeight, zoom.value, panX.value, panY.value));
            };
            [zoom, panX, panY].forEach(el => el?.addEventListener('input', redraw));
            fileInput?.addEventListener('change', async () => {
                picked = null;
                cropArea?.classList.add('d-none');
                const file = fileInput.files?.[0];
                if (!file) return;
                const problem = avatarFileProblem(file);
                if (problem) { show(problem, 'danger'); fileInput.value = ''; return; }
                try {
                    picked = await loadImage(file);
                    zoom.value = '1'; panX.value = '0.5'; panY.value = '0.5';
                    cropArea?.classList.remove('d-none');
                    redraw();
                    msg?.classList.add('d-none');
                } catch (err) {
                    show(err.message, 'danger');
                }
            });
            document.getElementById('avatar-photo-use')?.addEventListener('click', async () => {
                if (!picked) return;
                try {
                    const blob = await cropToBlob(picked, cropRect(picked.naturalWidth, picked.naturalHeight, zoom.value, panX.value, panY.value));
                    const form = new FormData();
                    form.append('photo', blob, 'photo.jpg');
                    /* No Content-Type here: the browser adds the multipart boundary itself. */
                    const res = await apiFetch(`${this.app.config.apiUrl}?action=avatar_upload`, {
                        method: 'POST',
                        headers: { 'X-Requested-With': 'XMLHttpRequest', ...auth.authHeaders() },
                        body: form,
                    });
                    const data = await res.json().catch(() => ({}));
                    if (!res.ok) { show(data.error || 'Could not upload your photo.', 'danger'); return; }
                    remember(data);
                    picked = null;
                    cropArea?.classList.add('d-none');
                    if (fileInput) fileInput.value = '';
                    const up = avatarForm.querySelector('input[name="avatar_service"][value="upload"]');
                    if (up) up.checked = true;
                    this._syncAvatarPanel(auth.getUser());
                    show('Photo saved.', 'success');
                } catch (err) {
                    show(err?.message || 'Network error. Please try again.', 'danger');
                }
            });
            document.getElementById('avatar-photo-remove')?.addEventListener('click', async () => {
                try {
                    const res = await apiFetch(`${this.app.config.apiUrl}?action=avatar_delete`, {
                        method: 'POST',
                        headers: { 'X-Requested-With': 'XMLHttpRequest', ...auth.authHeaders() },
                    });
                    const data = await res.json().catch(() => ({}));
                    if (!res.ok) { show(data.error || 'Could not remove your photo.', 'danger'); return; }
                    remember(data);
                    const cur = avatarForm.querySelector(`input[name="avatar_service"][value="${CSS.escape(effectiveService(data.avatar_service))}"]`);
                    if (cur) cur.checked = true;
                    this._syncAvatarPanel(auth.getUser());
                    show('Photo removed. You now show as your initials.', 'success');
                } catch {
                    show('Network error. Please try again.', 'danger');
                }
            });
        }

        /* Change username — separate form, requires current password */
        const usernameForm = document.getElementById('username-form');
        if (usernameForm && !usernameForm.dataset.bound) {
            usernameForm.dataset.bound = '1';
            usernameForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const newUsername     = document.getElementById('username-new').value.trim().toLowerCase();
                const currentPassword = document.getElementById('username-current-password').value;
                const msg = document.getElementById('username-msg');
                const show = (text, kind) => {
                    if (!msg) return;
                    msg.className = 'alert py-2 small alert-' + kind;
                    msg.textContent = text;
                    msg.classList.remove('d-none');
                };
                if (!/^[a-z0-9_.\-]{3,100}$/.test(newUsername)) {
                    show('Username must be 3–100 characters (letters, numbers, _, -, . only).', 'danger');
                    return;
                }
                const result = await auth.changeUsername({ newUsername, currentPassword });
                if (result.success) {
                    show('Username changed.', 'success');
                    document.getElementById('username-current-password').value = '';
                    /* Re-populate the username field visible in the profile form */
                    this.refreshAccountSection();
                } else {
                    show(result.error || 'Could not change username.', 'danger');
                }
            });
        }

        /* Change password */
        const passwordForm = document.getElementById('password-form');
        if (passwordForm && !passwordForm.dataset.bound) {
            passwordForm.dataset.bound = '1';
            passwordForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const cur  = document.getElementById('password-current').value;
                const next = document.getElementById('password-new').value;
                const conf = document.getElementById('password-confirm').value;
                const msg  = document.getElementById('password-msg');
                const show = (text, kind) => {
                    if (!msg) return;
                    msg.className = 'alert py-2 small alert-' + kind;
                    msg.textContent = text;
                    msg.classList.remove('d-none');
                };
                if (next.length < 8) {
                    show('New password must be at least 8 characters.', 'danger');
                    return;
                }
                if (next !== conf) {
                    show('New password and confirmation do not match.', 'danger');
                    return;
                }
                const result = await auth.changePassword({
                    currentPassword: cur,
                    newPassword: next,
                });
                if (result.success) {
                    show('Password changed.', 'success');
                    passwordForm.reset();
                } else {
                    show(result.error || 'Could not change password.', 'danger');
                }
            });
        }

        /* Link Apple ID (#1479 W3) — attaches Apple to the CURRENTLY
           signed-in account via the SAME popup flow the auth modal uses,
           with link:true so auth_apple's server-side link mode fires
           instead of a fresh sign-in. dataset.bound guard (like the forms
           above, unlike the plain buttons above) because a double-bound
           handler here would pop TWO Apple popups on one click. */
        const appleLinkBtn = document.getElementById('btn-auth-apple-link');
        if (appleLinkBtn && !appleLinkBtn.dataset.bound) {
            appleLinkBtn.dataset.bound = '1';
            appleLinkBtn.addEventListener('click', async () => {
                const msg = document.getElementById('auth-connected-accounts-msg');
                const show = (text, kind) => {
                    if (!msg) return;
                    msg.className = 'alert py-2 small alert-' + kind;
                    msg.textContent = text;
                    msg.classList.remove('d-none');
                };
                appleLinkBtn.disabled = true;
                const result = await auth.signInWithApple({ link: true });
                appleLinkBtn.disabled = false;
                if (result.success) {
                    /* `flow` distinguishes a genuine new link ('linked') from
                       the case where this Apple ID was ALREADY linked to a
                       DIFFERENT iHymns account ('matched') — Apple `sub` is
                       always the authoritative identity (api.php
                       _authAppleMapAccountTxn's (a) branch runs before the
                       link=1 path even when a bearer is present), so that
                       scenario silently switches the local session to the
                       OTHER account rather than attaching Apple to this one.
                       Tell the user what actually happened rather than
                       claiming a link that didn't occur. */
                    if (result.flow === 'matched') {
                        show(
                            'This Apple ID was already linked to a different iHymns account — you are now signed in as that account.',
                            'info'
                        );
                    } else {
                        show('Apple account linked.', 'success');
                    }
                    this._renderConnectedAccounts();
                } else {
                    show(result.error || 'Could not link Apple account.', 'danger');
                }
            });
        }
    }
}
