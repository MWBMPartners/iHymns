/**
 * iHymns — Main Application Entry Point (ES Module)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * Bootstraps the iHymns single-page application. Initialises all
 * modules, sets up the router, loads initial content, and coordinates
 * between the various subsystems (search, favourites, settings, PWA, etc.).
 *
 * ARCHITECTURE:
 * - Uses History API (pushState) for clean URL routing
 * - Pages are loaded via AJAX from the PHP API
 * - Page transitions provide smooth, app-like navigation
 * - All user preferences stored in localStorage
 * - Service worker handles offline caching
 */

import { Router } from './modules/router.js';
import { Transitions } from './modules/transitions.js';
import { Settings } from './modules/settings.js';
import { Search } from './modules/search.js';
import { Favorites } from './modules/favorites.js';
import { PWA } from './modules/pwa.js';
import { Shuffle } from './modules/shuffle.js';
import { Numpad } from './modules/numpad.js';
import { Share } from './modules/share.js';
import { Audio } from './modules/audio.js';
import { SheetMusic } from './modules/sheet-music.js';
import { History } from './modules/history.js';
import { SetList } from './modules/setlist.js';
import { UserAuth } from './modules/user-auth.js';
import { Display } from './modules/display.js';
import { serviceKeyDirection } from './modules/service-run.js';
import { MidiInput } from './modules/midi-input.js';   /* #1267 — Web MIDI foot pedal, default OFF */
import { LiveFollow } from './modules/live-follow.js';
import { ServiceFollow } from './modules/service-follow.js';
import { Compare } from './modules/compare.js';
import { Shortcuts } from './modules/shortcuts.js';
import { SongRequest } from './modules/request.js';  /* #1620 — not `Request`: that name shadows the Fetch-API global */
import { Transpose } from './modules/transpose.js';
import { ReadingProgress } from './modules/reading-progress.js';
import { SongbookIndex } from './modules/songbook-index.js';
import { SearchHistory } from './modules/search-history.js';
import { bootOfflineUi } from './modules/offline-ui.js';
import { bootExternalLinkInterstitial } from './modules/external-link-interstitial.js';
import { bootHeaderBranding } from './modules/header-branding.js';   /* #1840 — org emblem co-brand */
import { installTimeUpgrader } from './utils/datetime.js';   /* #2290 — viewer-local times (D-026) */
import { installConfirmDelegation } from './utils/confirm-dialog.js';   /* #2288 — shared confirm dialog (D-025) */
import { openSongPrintDialog } from './modules/print.js';
import { SongOfTheDay } from './modules/song-of-the-day.js';
import { OfflineIndicator } from './modules/offline-indicator.js';
import { SubdomainSync } from './modules/subdomain-sync.js';
import { CrossSiteSync } from './modules/settings-sync.js';
import { ProfileSync } from './modules/profile-sync.js';
import { SyncStatus } from './modules/sync-status.js';
import { Gestures } from './modules/gestures.js';
import { PullToRefresh } from './modules/pull-to-refresh.js';
import { Analytics } from './modules/analytics.js';
import { Notifications } from './modules/notifications.js';
import { bootErrorMonitor } from './modules/error-monitor.js';
import { escapeHtml } from './utils/html.js';
import { setAuthHeaderProvider, apiFetch } from './utils/api-client.js';
import { mayKeepSongs, ROOM_SAVING_MESSAGE } from './modules/room-saving.js';
/* a11y audit M4 (2026-08-30): the quick-jump songbook picker had
   role="dialog" but no aria-modal, no focus move-in, no Tab trap and no
   focus restore — adopts the shared recipe. @see js/utils/dialog-a11y.js */
import { openModalDialog } from './utils/dialog-a11y.js';
import {
    STORAGE_DEFAULT_SONGBOOK,
    STORAGE_DISCLAIMER_ACCEPTED,
    STORAGE_AUTO_UPDATE_SONGS,
    loadSongbookRegistry,
    EVT_REFRESH_REQUESTED,
    EVT_REFRESH_COMPLETE,
    EVT_ACCOUNT_WRITES_OFF,
} from './constants.js';

/* #1582 — install the global error/unhandledrejection listeners BEFORE
   the App class below does any work at all. This sits at module top
   level (runs the instant this file is evaluated, ahead of the
   DOMContentLoaded listener at the bottom of this file that constructs
   `iHymnsApp`), so a failure during the app's own construction/init() —
   not just a failure after it's already running — is still captured. See
   js/modules/error-monitor.js for the full design. */
bootErrorMonitor();

/**
 * iHymnsApp — Main application class
 *
 * Coordinates all modules and manages the application lifecycle.
 */
class iHymnsApp {
    constructor() {
        /** @type {object} Application configuration from PHP */
        this.config = window.iHymnsConfig || {};

        /** @type {Router} SPA router instance */
        this.router = null;

        /** @type {Transitions} Page transition manager */
        this.transitions = null;

        /** @type {Settings} User settings manager */
        this.settings = null;

        /** @type {Search} Search module */
        this.search = null;

        /** @type {Favorites} Favourites manager */
        this.favorites = null;

        /** @type {PWA} PWA installation manager */
        this.pwa = null;

        /** @type {Shuffle} Random song picker */
        this.shuffle = null;

        /** @type {Numpad} Numeric keypad controller */
        this.numpad = null;

        /** @type {Share} Song sharing module */
        this.share = null;

        /** @type {Audio} MIDI audio playback module (#90) */
        this.audio = null;

        /** @type {SheetMusic} PDF sheet music viewer module (#91) */
        this.sheetMusic = null;

        /** @type {History} Recently viewed songs history (#92) */
        this.history = null;

        /** @type {SetList} Worship set list / playlist (#94) */
        this.setList = null;

        /** @type {UserAuth} Public user authentication for cross-device sync */
        this.userAuth = null;

        /** @type {Display} Display preferences & presentation mode (#95) */
        this.display = null;

        /** @type {MidiInput} Web MIDI foot-pedal input, default OFF (#1267) */
        this.midiInput = null;

        /** @type {Compare} Side-by-side song comparison (#102) */
        this.compare = null;

        /** @type {Shortcuts} Keyboard shortcuts help overlay (#104) */
        this.shortcuts = null;

        /** @type {SongRequest} Missing song request form (#107) */
        this.request = null;

        /** @type {Transpose} Transpose / capo indicator (#101) */
        this.transpose = null;

        /** @type {ReadingProgress} Scroll-linked reading progress (#109) */
        this.readingProgress = null;

        /** @type {SongbookIndex} Songbook alphabetical index (#111) */
        this.songbookIndex = null;

        /** @type {SearchHistory} Recent search terms (#110) */
        this.searchHistory = null;

        /** @type {SongOfTheDay} Song of the Day (#108) */
        this.songOfTheDay = null;

        /** @type {OfflineIndicator} Offline status indicator (#112) */
        this.offlineIndicator = null;

        /** @type {SubdomainSync} Subdomain cookie sync (#133) — used while the rebuilt sync is switched off */
        this.subdomainSync = null;

        /** @type {CrossSiteSync|null} Rebuilt cross-site settings sync (#2143) — only when switched on for this channel */
        this.crossSiteSync = null;

        /** @type {ProfileSync|null} Per-item sync of small personal settings (PR 2b) — only when switched on for this site */
        this.profileSync = null;
        /** @type {SyncStatus|null} #2300 W5: the sync status line + the "saving is paused" banner */
        this.syncStatus = null;

        /** @type {Gestures} Touch gesture navigation (#143) */
        this.gestures = null;

        /** @type {Analytics} Unified analytics tracking */
        this.analytics = null;
    }

    /**
     * Initialise the application.
     * Called once when the DOM is ready.
     */
    async init() {
        try {
            /* iOS shows a pressed (:active) look only where something listens for touches (#2312). */
            document.addEventListener('touchstart', () => {}, { passive: true });

            /* --- Initialise core modules --- */

            /* Subdomain cookie sync — pull settings from other *.ihymns.app
             * subdomains BEFORE applying settings, so shared preferences
             * are available immediately (#133, Layer 1). */
            /* #2143 — when an admin has switched the rebuilt settings sync on for this
             * channel, it replaces the old cookie sync. It must still run BEFORE
             * `new Settings(this)` below, so a setting changed on another site is
             * applied on the first paint. Off by default: then the old sync runs
             * exactly as it always has. */
            if (this.config.crossSiteSync?.enabled) {
                this.crossSiteSync = new CrossSiteSync({ channel: this.config.crossSiteSync.channel });
                this.crossSiteSync.init();
            } else {
                this.subdomainSync = new SubdomainSync();
                this.subdomainSync.init();
            }

            /* #1531 — populate the client songbook registry (abbr → full name)
               once, fire-and-forget, so every list view can show the full
               Songbook NAME instead of the abbreviation. Best-effort and
               non-blocking: songbookLabel() falls back to the abbreviation until
               this resolves (list views are navigated to after init, by which
               time it's ready). */
            loadSongbookRegistry(this.config.apiUrl);

            /* Settings must be first — it sets theme, motion prefs, etc. */
            this.settings = new Settings(this);
            this.settings.init();

            /* Page transitions */
            this.transitions = new Transitions(this);

            /* Router — handles URL navigation and AJAX page loading */
            this.router = new Router(this);
            this.router.init();

            /* Search module */
            this.search = new Search(this);
            this.search.init();

            /* Favourites module */
            this.favorites = new Favorites(this);
            this.favorites.init();

            /* PWA installation manager */
            this.pwa = new PWA(this);
            this.pwa.init();

            /* Shuffle / random song */
            this.shuffle = new Shuffle(this);
            this.shuffle.init();

            /* Numeric keypad */
            this.numpad = new Numpad(this);
            this.numpad.init();

            /* Share module */
            this.share = new Share(this);
            this.share.init();

            /* Audio playback module (#90) */
            this.audio = new Audio(this);
            this.audio.init();

            /* Sheet music viewer (#91) */
            this.sheetMusic = new SheetMusic(this);
            this.sheetMusic.init();

            /* Recently viewed history (#92) */
            this.history = new History(this);
            this.history.init();

            /* Worship set list / playlist (#94) */
            this.setList = new SetList(this);
            this.setList.init();

            /* User authentication for cross-device sync */
            this.userAuth = new UserAuth(this);
            /* #1031 — wire api-client.js's auth-header provider now that
               userAuth exists. Injected rather than imported directly by
               api-client.js, which would create user-auth → api-client →
               user-auth import cycle (bundlers resolve those in load order,
               i.e. sometimes `undefined` at call time, non-deterministically —
               see api-client.js's own doc-comment on authHeaderProvider). */
            setAuthHeaderProvider(() => this.userAuth.authHeaders());
            this.userAuth.initUserMenu();
            /* PR 2b (epic #2180): the per-item profile sync. Created only when this site has the new account
               behaviour switched on AND its database table exists (config.profileSync.enabled); otherwise it
               does not exist and settings.js keeps its older whole-box sync. After setAuthHeaderProvider()
               so its first request carries the sign-in. */
            if (this.config.profileSync?.enabled) {
                this.profileSync = new ProfileSync(this);
                this.profileSync.init();
            }
            /* Background Sync for setlists + favourites (#338). Safe to
               call even if not signed in; the drain handlers short-
               circuit and re-bind on next login. */
            this.userAuth.bindOfflineDrains();
            /* #2300 W5: the sync status line (account menu, Settings) and the "saving is paused" banner. Created after userAuth and
               profileSync so the first count can read every store; the sync functions tell it how each sync went. */
            this.syncStatus = new SyncStatus(this);
            this.syncStatus.start();

            /* Bridged-session catch-up (WS-F/G #1018/#1019): a token already
               in localStorage at page load (cross-subdomain sign-in) never
               fires a login handler, and the router's initial auth-changed
               dispatch (router.init above) ran BEFORE bindOfflineDrains bound
               its once-guard listener — so that first event was missed. Fire
               the one-time DB-first backfill directly for an already-signed-in
               visitor; the _userDataSynced guard dedupes it against the
               listener on later navigations. */
            /* #2300 W8: this silent start-up never asks "add this device's items?" (only a real sign-in does, in saveCredentials);
               an unanswered question left by a closed page is settled safely inside reconcileDataOwner(). */
            if (this.userAuth.isLoggedIn()) this.userAuth.triggerUserDataSync();

            /* Re-refresh the Settings → Account section now that userAuth
               exists and has read its localStorage credentials. Settings
               .init() ran earlier (with userAuth still undefined) and
               called refreshAccountSection(), which short-circuits via
               optional chaining when userAuth is missing — leaving the
               account section in its signed-out state even for already-
               authenticated users. (#530) */
            if (this.settings && typeof this.settings.refreshAccountSection === 'function') {
                this.settings.refreshAccountSection();
            }

            /* Org emblem co-brand on the app header (#1840, App Header
               Option A). AFTER setAuthHeaderProvider() above — its
               fetchMyOrgs() call needs the bearer header wired to resolve
               anything for an already-signed-in visitor. Progressive
               enhancement: renders nothing when signed out / no org / no
               resolvable logo, so placement relative to purely-visual
               modules below doesn't matter. */
            bootHeaderBranding();

            /* In-app notifications bell (#289). Shows unread count from
               tblNotifications for the signed-in user; hidden when
               signed out. */
            this.notifications = new Notifications(this);
            this.notifications.init();

            /* Display preferences & presentation mode (#95) */
            this.display = new Display(this);
            this.display.init();

            /* Web MIDI foot-pedal / controller input (#1267). Constructed
               unconditionally — the constructor itself is inert, it never
               touches navigator.requestMIDIAccess() — so the Settings →
               Accessibility toggle can start()/stop() it live without a
               page reload. Only actually started here when the user has
               already opted in; requestMIDIAccess() triggers a browser
               permission prompt, and nobody should see that without
               asking for it first (progressive enhancement — no-ops
               entirely in browsers without Web MIDI). Placed after
               Display, which it depends on: MidiInput.jumpToSection()
               calls (via this.app.display) reuse the SAME action funnel
               PageDown/PageUp use below. */
            this.midiInput = new MidiInput(this);
            if (this.settings.get('midiPedal') === true) {
                this.midiInput.start();
            }

            /* Live Follow — real-time leader→followers song sync (#1268).
               After userAuth + display so isLoggedIn() + the song toolbar exist. */
            this.liveFollow = new LiveFollow(this);
            this.liveFollow.init();

            /* Service Mode — congregant join-by-code + follow (#1335 Phase 2c).
               Anonymous; resumes a join across reloads + wires [data-action=join-service]. */
            this.serviceFollow = new ServiceFollow(this);
            this.serviceFollow.init();

            /* Side-by-side song comparison (#102) */
            this.compare = new Compare(this);
            this.compare.init();

            /* Keyboard shortcuts help overlay (#104) */
            this.shortcuts = new Shortcuts(this);
            this.shortcuts.init();

            /* Missing song request form (#107) */
            this.request = new SongRequest(this);
            this.request.init();

            /* Transpose / capo indicator (#101) */
            this.transpose = new Transpose(this);
            this.transpose.init();

            /* Scroll-linked reading progress (#109) */
            this.readingProgress = new ReadingProgress(this);
            this.readingProgress.init();

            /* Songbook alphabetical index (#111) */
            this.songbookIndex = new SongbookIndex(this);
            this.songbookIndex.init();

            /* Recent search terms (#110) */
            this.searchHistory = new SearchHistory(this);
            this.searchHistory.init();

            /* Song of the Day (#108) */
            this.songOfTheDay = new SongOfTheDay(this);
            this.songOfTheDay.init();

            /* Offline status indicator (#112) */
            this.offlineIndicator = new OfflineIndicator(this);
            this.offlineIndicator.init();

            /* Maintenance-mode banner (WS-K #1021). During maintenance the
               server 503s the public site, but a returning PWA user loads the
               cached shell (the service worker serves cache on the 503) and
               ?action=app_status stays 200 with the flag — so surface a
               non-blocking banner. New visitors instead get the full
               server-side maintenance page (index.php) and never run this. */
            this.userAuth?._ensureAppStatus?.().then((status) => {
                if (!status || !status.maintenance) return;
                if (document.getElementById('maintenance-banner')) return;
                /* #1330 — an admin bypassing maintenance already sees the
                   server-rendered amber admin-bypass banner (index.php
                   #ihymns-maint-bypass). Don't stack this second brown banner
                   on top of it (the redundant double-banner the owner spotted);
                   the bypass notice is authoritative + more informative. Only
                   non-admin returning PWA users (no bypass banner) see this. */
                if (document.getElementById('ihymns-maint-bypass')) return;
                const bar = document.createElement('div');
                bar.id = 'maintenance-banner';
                bar.setAttribute('role', 'status');
                /* #1279 — pad past the iOS safe area (Dynamic Island / status bar)
                   so the text isn't hidden in a standalone PWA. */
                bar.style.cssText = 'position:sticky;top:0;z-index:1080;background:#b45309;'
                    + 'color:#fff;padding:calc(.5rem + env(safe-area-inset-top, 0px)) '
                    + 'max(1rem, env(safe-area-inset-right, 0px)) .5rem '
                    + 'max(1rem, env(safe-area-inset-left, 0px));text-align:center;font-size:.9rem';
                const icon = document.createElement('i');
                icon.className = 'fa-solid fa-screwdriver-wrench me-2';
                icon.setAttribute('aria-hidden', 'true');
                const text = document.createElement('span');
                /* textContent — the message is admin-set but render it as text
                   so it can never inject markup. */
                text.textContent = (status.maintenanceMessage || '').trim()
                    || 'iHymns is in maintenance mode — some features may be unavailable until it ends.';
                bar.appendChild(icon);
                bar.appendChild(text);
                document.body.prepend(bar);
            }).catch(() => { /* status fetch failed — no banner */ });

            /* Touch gesture navigation (#143) */
            this.gestures = new Gestures(this);
            this.gestures.init();

            /* Pull-down-to-refresh gesture (#822) — restores the
               native PWA pull-to-refresh that's lost when the app
               runs in standalone mode (where the browser chrome
               that owns the gesture is hidden). The default
               handler refreshes the current route via the router;
               page-specific modules can attach their own listeners
               to refresh feature data (notifications, favourites,
               etc.) before / alongside the route refresh. */
            this.pullToRefresh = new PullToRefresh(this);
            this.pullToRefresh.init();
            /* Account/profile rewrite C2 (epic #2180): when this site has been told to
               stop saving to accounts (an admin's emergency brake), say so ONCE per page
               load, quietly. The person's change is not lost: it stays on this device and
               goes up when saving is switched back on. */
            let accountWritesNoticeShown = false;
            window.addEventListener(EVT_ACCOUNT_WRITES_OFF, () => {
                if (accountWritesNoticeShown) return;
                accountWritesNoticeShown = true;
                this.showToast('Saving to your account is paused on this site. Your changes are kept on this device for now.', 'info', 6000);
            });
            document.addEventListener(EVT_REFRESH_REQUESTED, async () => {
                try {
                    /* Re-poll auxiliary data first so the bell / footer
                       counts update even if the route refresh below
                       fails (e.g. offline). Best-effort — caller
                       handles its own errors. */
                    this.notifications?.refresh?.();
                    /* Reload the current page's HTML + after-load hooks. */
                    if (this.router) await this.router.refresh();
                } catch (err) {
                    console.warn('[iHymns] pull-to-refresh handler failed:', err);
                } finally {
                    /* Always signal completion so the indicator clears
                       even on error. The 5s safety timeout in the
                       module is a last-resort fallback. */
                    document.dispatchEvent(new Event(EVT_REFRESH_COMPLETE));
                }
            });

            /* Unified analytics tracking */
            this.analytics = new Analytics(this);
            this.analytics.init();

            /* --- Set up global event listeners --- */
            this.bindGlobalEvents();

            /* --- Show first-launch disclaimer if needed --- */
            this.checkDisclaimer();

            /* --- Register service worker --- */
            this.registerServiceWorker();

            /* --- Listen for service worker messages (#131, #132) --- */
            this.initServiceWorkerMessaging();

            /* --- Load initial page based on current URL --- */
            await this.router.handleCurrentRoute();

            /* Wire offline-download buttons in whatever page just
               rendered. Safe to call every route change because the
               helper only binds fresh nodes. */
            bootOfflineUi();

            /* One-per-session "you're leaving iHymns" disclaimer on outbound links
               (#1347). Delegated + idempotent, so booting once here covers every
               page; safe to call again on later routes (no-op after the first). */
            bootExternalLinkInterstitial();

            /* --- Hide the loading spinner --- */
            this.hideLoader();

            console.log(`[iHymns] v${this.config.version} initialised successfully`);

        } catch (error) {
            console.error('[iHymns] Initialisation error:', error);
            this.hideLoader();
            this.showError('Failed to initialise the application. Please refresh the page.');
        }
    }

    /**
     * Bind global event listeners for keyboard shortcuts,
     * navigation links, and action buttons.
     */
    bindGlobalEvents() {
        /** @type {string} Number buffer for quick-jump (#96) */
        this.quickJumpBuffer = '';
        /** @type {number|null} Quick-jump timeout ID */
        this.quickJumpTimer = null;

        /* --- Keyboard shortcuts --- */
        document.addEventListener('keydown', (e) => {
            /* Don't trigger shortcuts when typing in inputs */
            const tag = (e.target.tagName || '').toLowerCase();
            if (tag === 'input' || tag === 'textarea' || tag === 'select') return;

            /* Two-level controls in a running service (#2305, D-037, plan W2b):
               pedal / clicker / Page Down / Space / arrows scroll a screenful,
               and at the end of the song the first press asks "press again".
               Before the arrow block and the "keyboard shortcuts" setting on
               purpose — it is a service control, not an optional shortcut. A
               press that is not the service's (no service running, Settings
               says verse-by-verse, a dialog is open) falls through untouched
               to the old handlers below. The MIDI pedal reaches the same
               method from midi-input.js, so there is one rule. */
            const turnDir = serviceKeyDirection(e);
            if (turnDir && !this._arrowKeyIsForSomeoneElse(e)
                && !(e.key === ' ' && e.target instanceof HTMLElement
                    && e.target.closest('button, a[href], summary, [role="button"], [role="switch"], [role="checkbox"]'))
                && this.setList?.serviceTurn?.(turnDir, { repeat: e.repeat })) {
                e.preventDefault();
                return;
            }

            /* ← / → while the set list bar is showing (#2305). Handled BEFORE the
               "keyboard shortcuts" setting below on purpose: following a set
               list is a service control, not an optional shortcut, so it works
               with the setting off. It is also the ONLY place the set's arrows
               are bound (the old second listener in setlist.js is gone), so a
               press navigates exactly once. */
            if ((e.key === 'ArrowLeft' || e.key === 'ArrowRight')
                && document.getElementById('setlist-song-nav')) {
                if (this._arrowKeyIsForSomeoneElse(e)) return;
                e.preventDefault();
                this.navigateSongDirection(e.key === 'ArrowLeft' ? 'prev' : 'next');
                return;
            }

            /* Honour the user's "Enable keyboard shortcuts" setting (#406).
               Off by default means all shortcuts — including the `?` help
               overlay — are disabled. Users can toggle in Settings → Input. */
            if (this.settings && this.settings.get('keyboardShortcuts') === false) return;

            /* Quick-jump: capture digit keys (#96) */
            if (e.key >= '0' && e.key <= '9') {
                e.preventDefault();
                this.quickJumpAppend(e.key);
                return;
            }

            /* Quick-jump: Enter confirms, Escape cancels (#96) */
            if (this.quickJumpBuffer) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    this.quickJumpGo();
                    return;
                }
                if (e.key === 'Escape') {
                    e.preventDefault();
                    this.quickJumpClear();
                    return;
                }
                if (e.key === 'Backspace') {
                    e.preventDefault();
                    this.quickJumpBuffer = this.quickJumpBuffer.slice(0, -1);
                    if (this.quickJumpBuffer) {
                        this.quickJumpShowIndicator();
                        this.quickJumpResetTimer();
                    } else {
                        this.quickJumpClear();
                    }
                    return;
                }
            }

            switch (e.key) {
                case '?':
                    /* Toggle keyboard shortcuts help (#104) */
                    e.preventDefault();
                    this.shortcuts.toggle();
                    return;
                case '/':
                    /* Open search. Was `toggleHeaderSearch(true)`, which drove
                       the header search bar deleted in #812 and so did nothing
                       — while the shortcuts overlay and /help both kept
                       advertising this key as "Open search". Worse, the
                       preventDefault() above already consumed the keystroke, so
                       the slash was not even typed. openSearch() routes to
                       /search, the affordance #812 deliberately kept. */
                    e.preventDefault();
                    this.search.openSearch();
                    break;
                case '#':
                    /* Open numpad modal */
                    e.preventDefault();
                    this.numpad.openModal();
                    break;
                case 'Escape':
                    /* Close the shortcuts overlay. The old `else` branch here
                       closed the header search bar, which #812 removed — so it
                       was a call into a method that returned immediately. There
                       is nothing left to close on this path; the /search page's
                       own input is closed by simply navigating away. */
                    if (this.shortcuts.visible) {
                        this.shortcuts.hide();
                    }
                    break;
                case 'f':
                case 'F':
                    /* Toggle favourite on song page */
                    this.favorites.toggleCurrentSong();
                    break;
                case 'ArrowLeft':
                case 'ArrowRight':
                    /* #2065 — not while the presentation overlay is open. present-mode.js binds
                       these same keys via its own document listener, and preventDefault() there
                       cannot stop THIS earlier-registered sibling, so one press would both advance
                       a slide AND walk the background page. Same double-fire class the
                       PageDown/PageUp case below guards against (#1714 item 5 made this a single
                       check again — there is now exactly one presentation overlay, not two). */
                    if (document.querySelector('.presentation-overlay')) break;
                    /* Previous/next song (if on song page) */
                    this.navigateSongDirection(e.key === 'ArrowLeft' ? 'prev' : 'next');
                    break;
                case 'p':
                case 'P':
                    /* Toggle presentation mode (#125) — opens/closes the ONE
                       presentation overlay (present-mode.js, #1714 item 5). */
                    this.display.togglePresentationMode();
                    break;
                case 'b':
                case 'B':
                    /* Blank/black the screen while presenting (#1273). No-ops
                       elsewhere, and no-ops on the song page too unless the
                       presentation overlay is actually open — toggleBlankScreen()
                       reaches into it directly rather than guessing at an id
                       (#1714 item 5: that guess used to miss the overlay people
                       actually use, so "B" silently did nothing). */
                    this.display.toggleBlankScreen();
                    break;
                case 'l':
                case 'L':
                    /* Navigate to set list page (#125) */
                    e.preventDefault();
                    this.router.navigate('/setlist');
                    break;
                case 's':
                case 'S':
                    /* Toggle auto-scroll on song pages (#125) */
                    if (document.querySelector('.song-lyrics')) {
                        this.display.toggleAutoScroll();
                    }
                    break;
                case '+':
                case '=':
                    /* Increase font size (#125) */
                    this.display.adjustFontSize(1);
                    break;
                case '-':
                    /* Decrease font size (#125) */
                    this.display.adjustFontSize(-1);
                    break;
                case ' ':
                    /* Pause/resume auto-scroll (#125) */
                    if (this.display.autoScrollActive) {
                        e.preventDefault();
                        this.display.toggleAutoScroll();
                    }
                    break;
                case 'PageDown':
                case 'PageUp':
                    /* Hands-free section turns for a Bluetooth foot pedal
                       that emits real PageUp/PageDown keystrokes (#1267).
                       Web MIDI hardware (raw MIDI messages, no keystrokes
                       at all) is handled separately by midi-input.js,
                       which calls display.jumpToSection() directly — same
                       funnel, different entry point (modularity rule).
                       Scoped to song pages only ('.song-lyrics' — the same
                       existence check the 's' auto-scroll case above
                       uses) so native PageUp/PageDown paging is preserved
                       everywhere else (search results, admin tables, long
                       articles). Also skipped while the presentation
                       overlay is open (#1714 item 5 simplified this back to
                       one check, same as ArrowLeft/Right above — there is
                       now exactly one overlay, and it always wires these
                       SAME two keys to its own next()/prev() via its own
                       document keydown listener, without removing
                       '.song-lyrics' from the DOM behind it — without this
                       check one keypress would fire both handlers at once). */
                    if (document.querySelector('.song-lyrics')
                        && !document.querySelector('.presentation-overlay')) {
                        e.preventDefault();
                        this.display.jumpToSection(e.key === 'PageDown' ? 1 : -1);
                    }
                    break;
            }
        });

        /* Ctrl/Cmd+K shortcut for search.
         *
         * This listener is separate from the plain-key switch above because it
         * needs the modifier state, but it must apply the SAME two guards — and
         * until now it applied neither. That was invisible while the handler was
         * a no-op (it called toggleHeaderSearch(), driving the header bar #812
         * deleted); now that it really navigates, both guards carry weight:
         *
         *  1. Honour the user's "Enable keyboard shortcuts" setting (#406), the
         *     same as every other shortcut. Off means off.
         *  2. Do nothing while the user is typing in a field. The platform norm
         *     (VS Code, Slack) is for Cmd+K to work everywhere, but here the
         *     handler NAVIGATES, so firing it inside the request-a-song form or
         *     a set-list name box would discard whatever had been typed. Losing
         *     a user's text is a worse outcome than making them click away
         *     first, and it matches the `/` handler's existing behaviour.
         */
        document.addEventListener('keydown', (e) => {
            if ((e.ctrlKey || e.metaKey) && e.key === 'k') {
                const tag = (e.target.tagName || '').toLowerCase();
                if (tag === 'input' || tag === 'textarea' || tag === 'select') return;
                if (this.settings && this.settings.get('keyboardShortcuts') === false) return;
                e.preventDefault();
                this.search.openSearch();
            }
        });

        /* --- Song correction form (event delegation, #1092) ---
           The song page is AJAX-injected, so its form is bound here at the
           document level rather than via an inline script. Posts a structured
           correction to song_correction_submit and only confirms on server ok. */
        document.addEventListener('submit', async (e) => {
            const form = e.target;
            if (!form || form.id !== 'correction-form') {
                return;
            }
            e.preventDefault();
            const fb = form.querySelector('#correction-feedback');
            const proposedEl = form.querySelector('#correction-proposed');
            const proposed = (proposedEl?.value || '').trim();
            if (!proposed) { proposedEl?.focus(); return; }
            const btn = form.querySelector('button[type="submit"]');
            if (btn) { btn.disabled = true; }
            if (fb) { fb.className = 'small text-muted'; fb.textContent = 'Sending…'; }
            try {
                const res = await apiFetch('/api?action=song_correction_submit', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify({
                        songId:   form.dataset.songId || '',
                        field:    form.querySelector('#correction-field')?.value || 'other',
                        proposed: proposed,
                        email:    (form.querySelector('#correction-email')?.value || '').trim(),
                        website:  form.querySelector('#correction-website')?.value || '',
                    }),
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok || !data || !data.ok) { throw new Error((data && data.error) || 'Failed.'); }
                form.reset();
                if (fb) {
                    fb.className = 'small text-success';
                    fb.textContent = 'Thank you! Your correction has been submitted for review'
                        + (data.trackingId ? ` (#${data.trackingId}).` : '.');
                }
            } catch (err) {
                if (fb) { fb.className = 'small text-danger'; fb.textContent = 'Could not submit — please try again.'; }
            } finally {
                if (btn) { btn.disabled = false; }
            }
        });

        /* --- Navigation click handler (event delegation) --- */
        document.addEventListener('click', (e) => {
            const link = e.target.closest('[data-navigate]');
            if (link) {
                e.preventDefault();
                const href = link.getAttribute('href');
                if (href) {
                    this.router.navigate(href);
                }
            }

            /* Action buttons (home page) */
            const action = e.target.closest('[data-action]');
            if (action) {
                e.preventDefault();
                this.handleAction(action.dataset.action, action);
            }

            /* Audio button — opens the MIDI player (#90) */
            const audioBtn = e.target.closest('.btn-audio');
            if (audioBtn) {
                e.preventDefault();
                const songId = audioBtn.dataset.songId;
                if (songId && this.audio) {
                    this.audio.handleAudioClick(songId);
                }
            }

            /* Sheet music button — opens the PDF viewer (#91) */
            const sheetBtn = e.target.closest('.btn-sheet-music');
            if (sheetBtn) {
                e.preventDefault();
                const songId = sheetBtn.dataset.songId;
                if (songId && this.sheetMusic) {
                    this.sheetMusic.handleSheetMusicClick(songId);
                }
            }

            /* Missing song request button (#107) */
            const requestBtn = e.target.closest('.btn-request-song');
            if (requestBtn) {
                e.preventDefault();
                this.request.showRequestModal(requestBtn.dataset.prefill || '');
            }
        });

        /* --- Footer navigation active state --- */
        document.querySelectorAll('.footer-nav-item').forEach(item => {
            item.addEventListener('click', (e) => {
                e.preventDefault();
                const href = item.getAttribute('href');
                if (href) {
                    this.router.navigate(href);
                }
            });
        });

        /* --- Scroll-to-top button (#97) --- */
        const scrollBtn = document.getElementById('scroll-to-top-btn');
        if (scrollBtn) {
            window.addEventListener('scroll', () => {
                const nearBottom = (window.innerHeight + window.scrollY) >= (document.body.offsetHeight - 200);
                const show = window.scrollY > 300 && !nearBottom;
                scrollBtn.classList.toggle('visible', show);
                scrollBtn.setAttribute('aria-hidden', String(!show));
                scrollBtn.tabIndex = show ? 0 : -1;
            }, { passive: true });

            scrollBtn.addEventListener('click', () => {
                window.scrollTo({
                    top: 0,
                    behavior: document.body.classList.contains('reduce-motion') ? 'auto' : 'smooth'
                });
            });
        }
    }

    /**
     * Handle action button clicks (data-action attribute).
     *
     * @param {string} action The action name
     * @param {HTMLElement} el The clicked element
     */
    handleAction(action, el) {
        switch (action) {
            case 'open-search':
                this.router.navigate('/search');
                break;
            case 'open-numpad':
                this.numpad.openModal(el.dataset.numpadBook || null);
                break;
            case 'open-shuffle':
                this.shuffle.openModal();
                break;
            case 'shuffle-book':
                this.shuffle.shuffleFromBook(el.dataset.shuffleBook || null);
                break;
            case 'print':
                /* #1350 — clean, template-based print (lyrics / chords / large)
                   instead of window.print() on the chromed page. Falls back to
                   window.print() off a song page. */
                openSongPrintDialog(this);
                break;
        }
    }

    /**
     * True when an arrow key belongs to something else (text entry, a widget
     * with its own arrow keys, the Present overlay, a browser shortcut), so
     * the set list must not take it.
     *
     * The Present overlay (present-mode.js) binds the same two keys itself;
     * a press must advance a slide OR change song, never both (#2065).
     *
     * @param {KeyboardEvent} e
     * @returns {boolean}
     * @private
     */
    _arrowKeyIsForSomeoneElse(e) {
        if (e.defaultPrevented) return true;
        if (e.altKey || e.ctrlKey || e.metaKey) return true;
        if (document.querySelector('.presentation-overlay')) return true;
        const t = e.target;
        return t instanceof HTMLElement && (
            t.isContentEditable
            || ['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName)
            || !!t.closest('[role="combobox"], [role="listbox"], [role="slider"], [role="tablist"]')
        );
    }

    /**
     * Navigate to the previous or next song (if on song page).
     *
     * ELI5: find the "previous song" or "next song" link on the page and follow it.
     *
     * Detail: this used to pick the link by POSITION —
     * `.song-navigation a:first-child` / `a:last-child`. song.php renders the
     * previous slot as an `<a>` or an empty `<span>` placeholder, but rendered
     * the next slot as an `<a>` or NOTHING, so on the last song of a songbook
     * the container held one child: the PREVIOUS link, which satisfies
     * `:first-child` and `:last-child` alike. → therefore walked the reader
     * BACKWARDS, with no error and nothing in the console; pressing → again
     * went forwards, so they oscillated between the last two songs of a book.
     * `:last-child` means "last child of its parent", not "last match".
     * https://developer.mozilla.org/docs/Web/CSS/:last-child
     *
     * A positional selector is an unwritten agreement between two files: this
     * one assumed a child count song.php was free to change (rule #35 — cross
     * file agreement needs a mechanism, not an assumption). `data-song-nav`
     * states the direction explicitly, so the count no longer matters.
     *
     * The positional selector stays as a FALLBACK, and only as a fallback: a
     * service-worker-cached fragment served from before this change has no
     * `data-song-nav` attributes, and arrow keys going nowhere at all would be
     * a worse regression than the edge case being fixed.
     *
     * Guard: tests/test-song-nav-direction.js
     *
     * @param {string} direction 'prev' or 'next'
     */
    navigateSongDirection(direction) {
        const songPage = document.querySelector('.page-song');
        if (!songPage) return;

        /* THE ONE ROUTE (#2305): ask the set list first. While a set list is
           being followed, Previous/Next mean the set's neighbours; the
           songbook neighbours below are used only when the song on screen is
           not in a set (or no set is active). 'end' = the set is showing but
           has nothing further that way, so nothing happens — falling through
           to the songbook there would walk out of the service. */
        const inSet = this.setList?.stepInSet?.(direction);
        if (inSet) return;

        const selectors = direction === 'prev'
            ? ['[data-song-nav="prev"]', '.song-navigation a:first-child']
            : ['[data-song-nav="next"]', '.song-navigation a:last-child'];

        for (const selector of selectors) {
            const link = songPage.querySelector(selector);
            if (!link) continue;
            const href = link.getAttribute('href');
            if (href) this.router.navigate(href);
            return;
        }
    }

    /* =====================================================================
     * QUICK-JUMP — Keyboard number navigation (#96)
     * ===================================================================== */

    /**
     * Append a digit to the quick-jump buffer and show/update the indicator.
     * @param {string} digit Single digit character
     */
    quickJumpAppend(digit) {
        this.quickJumpBuffer += digit;
        this.quickJumpShowIndicator();
        this.quickJumpResetTimer();
    }

    /** Show or update the floating quick-jump indicator */
    quickJumpShowIndicator() {
        let indicator = document.getElementById('quick-jump-indicator');
        if (!indicator) {
            indicator = document.createElement('div');
            indicator.id = 'quick-jump-indicator';
            indicator.className = 'quick-jump-indicator';
            indicator.setAttribute('role', 'status');
            indicator.setAttribute('aria-live', 'polite');
            document.body.appendChild(indicator);
        }
        indicator.innerHTML = `
            <div class="quick-jump-number">${escapeHtml(this.quickJumpBuffer)}</div>
            <small class="quick-jump-hint">Press Enter or wait...</small>`;
        indicator.classList.add('visible');
    }

    /** Clear the quick-jump buffer and hide the indicator */
    quickJumpClear() {
        this.quickJumpBuffer = '';
        clearTimeout(this.quickJumpTimer);
        this.quickJumpTimer = null;
        const indicator = document.getElementById('quick-jump-indicator');
        if (indicator) indicator.classList.remove('visible');
    }

    /** Reset the auto-navigate timer (1.5s after last digit) */
    quickJumpResetTimer() {
        clearTimeout(this.quickJumpTimer);
        this.quickJumpTimer = setTimeout(() => this.quickJumpGo(), 1500);
    }

    /**
     * Execute the quick-jump navigation.
     * Uses default songbook if set, otherwise shows a quick picker.
     */
    quickJumpGo() {
        const number = this.quickJumpBuffer;
        this.quickJumpClear();

        if (!number) return;

        const defaultBook = localStorage.getItem(STORAGE_DEFAULT_SONGBOOK);
        if (defaultBook) {
            const padded = number.padStart(4, '0');
            this.router.navigate(`/song/${defaultBook}-${padded}`);
        } else {
            /* Show quick songbook picker */
            this.quickJumpShowPicker(number);
        }
    }

    /**
     * Show a quick songbook picker for the typed number.
     * @param {string} number The typed song number
     */
    quickJumpShowPicker(number) {
        document.getElementById('quick-jump-picker')?.remove();

        /* #2410 S-6 — never offer a songbook that has no songs. */
        const songbooks = (this.config.songbooks || []).filter(b => b.songCount > 0);
        const picker = document.createElement('div');
        picker.id = 'quick-jump-picker';
        picker.className = 'quick-jump-picker';
        picker.setAttribute('role', 'dialog');
        picker.setAttribute('aria-label', 'Select songbook');

        /* Build songbook buttons from config or use fallback */
        const bookButtons = songbooks.length > 0
            ? songbooks.map(b => `
                <button type="button" class="btn btn-outline-primary btn-sm quick-jump-book"
                        data-book="${escapeHtml(b.id)}">
                    ${escapeHtml(b.id)}
                </button>`).join('')
            : ['CP', 'JP', 'MP', 'SDAH', 'CH'].map(id => `
                <button type="button" class="btn btn-outline-primary btn-sm quick-jump-book"
                        data-book="${id}">${id}</button>`).join('');

        picker.innerHTML = `
            <div class="quick-jump-picker-content">
                <p class="mb-2 fw-bold">Song #${escapeHtml(number)}</p>
                <p class="text-muted small mb-2">Select songbook:</p>
                <div class="d-flex flex-wrap gap-2 justify-content-center">
                    ${bookButtons}
                </div>
                <div class="form-check mt-2">
                    <input class="form-check-input" type="checkbox" id="quick-jump-remember">
                    <label class="form-check-label small" for="quick-jump-remember">Remember choice</label>
                </div>
            </div>`;

        document.body.appendChild(picker);

        /* Animate in */
        requestAnimationFrame(() => picker.classList.add('visible'));

        /* a11y audit M4 (WCAG 2.4.3, 2.1.1): the shared modal-dialog focus
           recipe — moves focus to the first songbook button (the picker's
           whole point is picking one), traps Tab, inerts the background,
           wires Escape, and restores focus to whatever the user was
           typing digits into before this appeared. `onClose` is the
           picker's own teardown (just removal — this overlay has no other
           state to unwind); every dismiss path below (choosing a
           songbook, clicking outside, Escape) now funnels through the ONE
           returned close() instead of each repeating `picker.remove()`
           and its own listener cleanup. */
        const firstBookBtn = picker.querySelector('.quick-jump-book');
        let outsideClickHandler;
        const closePicker = openModalDialog(picker, {
            initialFocus: firstBookBtn || picker,
            onClose: () => {
                picker.remove();
                if (outsideClickHandler) { document.removeEventListener('click', outsideClickHandler); }
            },
        });

        /* Bind songbook buttons */
        picker.querySelectorAll('.quick-jump-book').forEach(btn => {
            btn.addEventListener('click', () => {
                const bookId = btn.dataset.book;
                const remember = document.getElementById('quick-jump-remember')?.checked;
                if (remember) {
                    localStorage.setItem(STORAGE_DEFAULT_SONGBOOK, bookId);
                    this.syncStorage(STORAGE_DEFAULT_SONGBOOK);   /* #2143: a shared setting, so tell the sync */
                }
                closePicker();
                const padded = number.padStart(4, '0');
                this.router.navigate(`/song/${bookId}-${padded}`);
            });
        });

        /* Close on click outside (Escape is handled internally by
           openModalDialog() already). */
        outsideClickHandler = (e) => {
            if (!picker.contains(e.target)) { closePicker(); }
        };
        setTimeout(() => document.addEventListener('click', outsideClickHandler), 100);
    }

    /**
     * Check if the first-launch disclaimer has been accepted.
     * If not, show the disclaimer modal.
     */
    checkDisclaimer() {
        const accepted = localStorage.getItem(STORAGE_DISCLAIMER_ACCEPTED);
        if (accepted) return;

        const modal = document.getElementById('disclaimer-modal');
        if (!modal) return;

        /* Show the modal using Bootstrap */
        const bsModal = new bootstrap.Modal(modal);
        bsModal.show();

        /* Handle acceptance */
        const acceptBtn = document.getElementById('disclaimer-accept-btn');
        if (acceptBtn) {
            acceptBtn.addEventListener('click', () => {
                localStorage.setItem(STORAGE_DISCLAIMER_ACCEPTED, 'true');
                bsModal.hide();
            });
        }
    }

    /**
     * Register the service worker for offline support and handle updates (#83).
     *
     * When a new service worker is detected (updatefound), we track its
     * installation state. Once installed and waiting, a toast notification
     * is shown to the user offering to refresh for the new version.
     */
    registerServiceWorker() {
        if (!('serviceWorker' in navigator)) return;

        /*
         * Reload when a NEW service worker replaces an OLD one.
         *
         * ELI5: when an updated version of the app takes over, reload so the
         * page matches it. On someone's very first visit there is no older
         * version to replace, so don't reload — the page they are looking at
         * is already the newest one.
         *
         * DETAILED: on a first visit the worker calls skipWaiting() and
         * clients.claim() (service-worker.js.php, the #354 first-install
         * branch), which fires `controllerchange` here about a second after
         * the page has loaded — later on a slow phone, because the worker
         * finishes caching the app first. Reloading at that point threw away
         * whatever the visitor had started doing: text typed into search,
         * their scroll position, and the sign-in box that /login opens (so a
         * "Sign in" link did nothing on a new device). It gained nothing,
         * because a first-visit page was fetched from the network and is
         * already current. `navigator.serviceWorker.controller` is null
         * exactly when this page load was not controlled by any worker, so
         * it tells the two cases apart. Updates still reload here (the page
         * had a controller), and the "New version available — Refresh" toast
         * below adds its own reload for the case where an update is accepted
         * on a page that started uncontrolled.
         * https://developer.mozilla.org/en-US/docs/Web/API/ServiceWorkerContainer/controller
         * https://developer.mozilla.org/en-US/docs/Web/API/ServiceWorkerContainer/controllerchange_event
         */
        const pageWasControlled = !!navigator.serviceWorker.controller;
        let refreshing = false;
        navigator.serviceWorker.addEventListener('controllerchange', () => {
            if (!pageWasControlled) return;
            if (refreshing) return;
            refreshing = true;
            window.location.reload();
        });

        navigator.serviceWorker.register('/service-worker.js', {
            scope: '/'
        }).then(registration => {
            console.log('[iHymns] Service worker registered:', registration.scope);

            /* Check for updates periodically (every hour) */
            setInterval(() => registration.update(), 60 * 60 * 1000);

            /*
             * Listen for a new service worker being found (#83).
             * This fires when the browser detects an updated service-worker.js.
             */
            registration.addEventListener('updatefound', () => {
                const newWorker = registration.installing;
                if (!newWorker) return;

                newWorker.addEventListener('statechange', () => {
                    /*
                     * The new worker is installed and waiting to activate.
                     * Only show the notification if there's already an active
                     * controller (i.e., this isn't the very first install).
                     */
                    if (newWorker.state === 'installed' && navigator.serviceWorker.controller) {
                        this.showUpdateNotification(registration);
                    }
                });
            });

        }).catch(error => {
            console.warn('[iHymns] Service worker registration failed:', error);
        });
    }

    /**
     * Show an update-available toast notification (#83).
     * Offers the user a "Refresh" button that activates the new
     * service worker and reloads the page.
     *
     * @param {ServiceWorkerRegistration} registration
     */
    showUpdateNotification(registration) {
        const container = document.getElementById('toast-container');
        if (!container) return;

        const toastEl = document.createElement('div');
        toastEl.className = 'toast align-items-center text-bg-primary border-0';
        toastEl.setAttribute('role', 'alert');
        toastEl.setAttribute('aria-live', 'assertive');
        toastEl.setAttribute('aria-atomic', 'true');
        toastEl.innerHTML = `
            <div class="d-flex">
                <div class="toast-body">
                    <i class="fa-solid fa-arrow-rotate-right me-2" aria-hidden="true"></i>
                    A new version of ${escapeHtml(this.config.appName)} is available.
                    <button type="button" class="btn btn-sm btn-light ms-2" id="sw-update-btn">
                        Refresh
                    </button>
                </div>
                <button type="button" class="btn-close btn-close-white me-2 m-auto"
                        data-bs-dismiss="toast" aria-label="Close"></button>
            </div>`;

        container.appendChild(toastEl);

        const toast = new bootstrap.Toast(toastEl, { autohide: false });
        toast.show();

        /* Handle the refresh button click */
        const refreshBtn = toastEl.querySelector('#sw-update-btn');
        if (refreshBtn) {
            refreshBtn.addEventListener('click', () => {
                /* Tell the waiting service worker to skip waiting and activate */
                if (registration.waiting) {
                    registration.waiting.postMessage({ type: 'SKIP_WAITING' });
                }
            });
        }

        /*
         * Listen for the new service worker taking control, then reload.
         * This fires after the waiting worker calls skipWaiting().
         */
        navigator.serviceWorker.addEventListener('controllerchange', () => {
            window.location.reload();
        }, { once: true });

        /* Clean up toast element after dismissed */
        toastEl.addEventListener('hidden.bs.toast', () => toastEl.remove());
    }

    /**
     * Initialise service worker message listener (#131, #132).
     * Handles song update notifications and auto-update confirmations.
     */
    initServiceWorkerMessaging() {
        if (!('serviceWorker' in navigator)) return;

        /* Send auto-update preference to SW on init */
        navigator.serviceWorker.ready.then(() => {
            const autoUpdate = localStorage.getItem(STORAGE_AUTO_UPDATE_SONGS) === 'true';
            navigator.serviceWorker.controller?.postMessage({
                type: 'SET_AUTO_UPDATE',
                enabled: autoUpdate,
            });
        });

        navigator.serviceWorker.addEventListener('message', (event) => {
            if (!event.data) return;

            /* A cached song has a newer version available — ask user (#131) */
            if (event.data.type === 'SONG_UPDATE_AVAILABLE') {
                this.showSongUpdateNotification(event.data.songId, event.data.url);
            }

            /* A song was auto-updated or manually updated (#131) */
            if (event.data.type === 'SONG_UPDATED') {
                if (event.data.auto) {
                    console.log(`[iHymns] Song ${event.data.songId} auto-updated in cache`);
                } else {
                    this.showToast('Song updated to latest version', 'success', 2000);
                }
            }
        });
    }

    /**
     * Show a notification that a cached song has an update available (#131).
     * Offers an "Update" button to re-cache the new version.
     *
     * @param {string} songId Song ID (e.g. 'CP-0001')
     * @param {string} url The API URL for the updated song
     */
    showSongUpdateNotification(songId, url) {
        const container = document.getElementById('toast-container');
        if (!container) return;

        const toastEl = document.createElement('div');
        toastEl.className = 'toast align-items-center text-bg-info border-0';
        toastEl.setAttribute('role', 'alert');
        toastEl.setAttribute('aria-live', 'polite');
        toastEl.setAttribute('aria-atomic', 'true');
        toastEl.innerHTML = `
            <div class="d-flex">
                <div class="toast-body">
                    <i class="fa-solid fa-rotate me-1" aria-hidden="true"></i>
                    Song ${escapeHtml(songId)} has been updated.
                    <button type="button" class="btn btn-sm btn-light ms-2 btn-update-song"
                            data-song-id="${escapeHtml(songId)}"
                            data-url="${escapeHtml(url)}">
                        Update
                    </button>
                </div>
                <button type="button" class="btn-close btn-close-white me-2 m-auto"
                        data-bs-dismiss="toast" aria-label="Close"></button>
            </div>`;

        container.appendChild(toastEl);

        const toast = new bootstrap.Toast(toastEl, { autohide: false });
        toast.show();

        /* Handle the update button */
        const updateBtn = toastEl.querySelector('.btn-update-song');
        if (updateBtn) {
            updateBtn.addEventListener('click', () => {
                if (!mayKeepSongs()) { this.showToast(ROOM_SAVING_MESSAGE, 'info', 5000); return; }   /* #2613 */
                navigator.serviceWorker.controller?.postMessage({
                    type: 'UPDATE_SONG_CACHE',
                    songId: updateBtn.dataset.songId,
                    url: updateBtn.dataset.url,
                });
                updateBtn.disabled = true;
                updateBtn.textContent = 'Updating...';
                toast.hide();
            });
        }

        toastEl.addEventListener('hidden.bs.toast', () => toastEl.remove());
    }

    /**
     * Escape HTML for safe insertion into innerHTML.
     * @param {string} str
     * @returns {string}
     */

    /**
     * Sync a localStorage key to the shared settings cookie (#133, #2143).
     * Call this after any direct localStorage.setItem() for ihymns_ keys.
     * Non-blocking — failures are silent. Only the registered display settings
     * travel; everything else is ignored.
     *
     * @param {string} key Full localStorage key (e.g. 'ihymns_favorites')
     * @param {{origin?: 'local'|'account'}} [opts] origin 'account' = the value came from the person's account
     */
    syncStorage(key, opts = {}) {
        /* The shared settings cookie (*.ihymns.app): the rebuilt sync when it is switched on for
           this channel, otherwise the old one. Either way only registered display settings travel
           and everything else is ignored. The hidden-frame "bridge" that used to be a second layer
           here never connected and was removed (#2143). */
        if (this.crossSiteSync) this.crossSiteSync.recordLocalChange(key);
        else this.subdomainSync?.sync(key);
        /* PR 2b: also queue it for the person's account (small personal settings only; anything else is
           ignored). `opts.origin === 'account'` means the value came FROM the account, so it updates the
           cookie above but is never queued (values from the account are never sent back). */
        this.profileSync?.recordLocalChange(key, opts);
    }

    /**
     * Show a custom confirm dialog replacing native confirm() (#114).
     * Returns a Promise that resolves to true (OK) or false (Cancel).
     *
     * @param {string} message The confirm message
     * @param {object} opts Options: { title, okText, cancelText, okClass }
     * @returns {Promise<boolean>}
     */
    showConfirm(message, opts = {}) {
        return new Promise((resolve) => {
            const {
                title = 'Confirm',
                okText = 'OK',
                cancelText = 'Cancel',
                okClass = 'btn-primary',
            } = opts;

            const id = 'ihymns-confirm-' + Date.now();
            const modal = document.createElement('div');
            modal.className = 'modal fade';
            modal.id = id;
            modal.setAttribute('tabindex', '-1');
            modal.setAttribute('aria-labelledby', id + '-label');
            modal.innerHTML = `
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title" id="${id}-label">${escapeHtml(title)}</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">${escapeHtml(message)}</div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">${escapeHtml(cancelText)}</button>
                            <button type="button" class="btn ${okClass}" id="${id}-ok">${escapeHtml(okText)}</button>
                        </div>
                    </div>
                </div>`;

            document.body.appendChild(modal);
            const bsModal = new bootstrap.Modal(modal);

            let resolved = false;
            modal.querySelector(`#${id}-ok`).addEventListener('click', () => {
                resolved = true;
                bsModal.hide();
            });
            modal.addEventListener('hidden.bs.modal', () => {
                modal.remove();
                resolve(resolved);
            });

            bsModal.show();
        });
    }

    /**
     * Show a custom prompt dialog replacing native prompt() (#114).
     * Returns a Promise that resolves to the entered string or null (cancelled).
     *
     * @param {string} message The prompt message
     * @param {string} defaultValue Default input value
     * @param {object} opts Options: { title, okText, cancelText, placeholder }
     * @returns {Promise<string|null>}
     */
    showPrompt(message, defaultValue = '', opts = {}) {
        return new Promise((resolve) => {
            const {
                title = 'Input',
                okText = 'OK',
                cancelText = 'Cancel',
                placeholder = '',
                codeEntry = false,
            } = opts;

            /* codeEntry: a short alphanumeric token (e.g. a Live-Follow session code)
               typed on a phone. Turn OFF iOS autocorrect / smart-punctuation / spellcheck
               and autocapitalise to UPPERCASE, so the keyboard can't rewrite the token or
               inject curly quotes / stray spaces that would break an exact-match lookup. */
            const codeAttrs = codeEntry
                ? 'inputmode="text" autocapitalize="characters" autocorrect="off" autocomplete="off" spellcheck="false"'
                : '';

            const id = 'ihymns-prompt-' + Date.now();
            const modal = document.createElement('div');
            modal.className = 'modal fade';
            modal.id = id;
            modal.setAttribute('tabindex', '-1');
            modal.setAttribute('aria-labelledby', id + '-label');
            modal.innerHTML = `
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title" id="${id}-label">${escapeHtml(title)}</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <label for="${id}-input" class="form-label">${escapeHtml(message)}</label>
                            <input type="text" class="form-control" id="${id}-input"
                                   value="${escapeHtml(defaultValue)}"
                                   placeholder="${escapeHtml(placeholder)}" ${codeAttrs}>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">${escapeHtml(cancelText)}</button>
                            <button type="button" class="btn btn-primary" id="${id}-ok">${escapeHtml(okText)}</button>
                        </div>
                    </div>
                </div>`;

            document.body.appendChild(modal);
            const bsModal = new bootstrap.Modal(modal);
            const input = modal.querySelector(`#${id}-input`);

            let result = null;
            const submit = () => {
                result = input.value;
                bsModal.hide();
            };

            modal.querySelector(`#${id}-ok`).addEventListener('click', submit);
            input.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') submit();
            });
            modal.addEventListener('hidden.bs.modal', () => {
                modal.remove();
                resolve(result);
            });
            modal.addEventListener('shown.bs.modal', () => {
                input.focus();
                input.select();
            });

            bsModal.show();
        });
    }

    /**
     * Show a custom choice dialog with two action options (#114).
     * Used for import mode selection (Replace vs Merge).
     *
     * @param {string} message The message
     * @param {object} opts { title, option1Text, option2Text, option1Class, option2Class }
     * @returns {Promise<string|null>} 'option1', 'option2', or null if dismissed
     */
    showChoice(message, opts = {}) {
        return new Promise((resolve) => {
            const {
                title = 'Choose',
                option1Text = 'Option 1',
                option2Text = 'Option 2',
                option1Class = 'btn-primary',
                option2Class = 'btn-secondary',
            } = opts;

            const id = 'ihymns-choice-' + Date.now();
            const modal = document.createElement('div');
            modal.className = 'modal fade';
            modal.id = id;
            modal.setAttribute('tabindex', '-1');
            modal.setAttribute('aria-labelledby', id + '-label');
            modal.innerHTML = `
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title" id="${id}-label">${escapeHtml(title)}</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">${escapeHtml(message)}</div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="button" class="btn ${option2Class}" id="${id}-opt2">${escapeHtml(option2Text)}</button>
                            <button type="button" class="btn ${option1Class}" id="${id}-opt1">${escapeHtml(option1Text)}</button>
                        </div>
                    </div>
                </div>`;

            document.body.appendChild(modal);
            const bsModal = new bootstrap.Modal(modal);

            let result = null;
            modal.querySelector(`#${id}-opt1`).addEventListener('click', () => {
                result = 'option1';
                bsModal.hide();
            });
            modal.querySelector(`#${id}-opt2`).addEventListener('click', () => {
                result = 'option2';
                bsModal.hide();
            });
            modal.addEventListener('hidden.bs.modal', () => {
                modal.remove();
                resolve(result);
            });

            bsModal.show();
        });
    }

    /**
     * Hide the initial page loader spinner.
     */
    hideLoader() {
        const loader = document.getElementById('page-loader');
        if (loader) {
            loader.classList.add('hidden');
        }
    }

    /**
     * Display an error message to the user.
     *
     * @param {string} message Error message text
     */
    showError(message) {
        const content = document.getElementById('page-content');
        if (content) {
            content.innerHTML = `
                <div class="alert alert-danger mt-4" role="alert">
                    <i class="fa-solid fa-triangle-exclamation me-2" aria-hidden="true"></i>
                    ${escapeHtml(message)}
                </div>`;
        }
    }

    /**
     * Show a toast notification.
     *
     * #2300 W7: an optional fourth argument adds ONE button inside the toast (the "Undo" of a
     * delete). It is a real <button>, so Tab reaches it and Enter or Space presses it; pressing
     * it runs `action.onAction()` and closes the toast. The label is plain text (textContent).
     * The shared admin toast (js/modules/toast.js, window.iHymnsToast) takes the same
     * `{actionLabel, onAction}` shape, so callers need not care which one they talk to.
     *
     * @param {string} message Toast message
     * @param {string} type Bootstrap alert type (success, danger, warning, info)
     * @param {number} duration Auto-dismiss in ms (0 = don't auto-dismiss)
     * @param {{actionLabel:string,onAction:Function}} [action] optional button inside the toast
     * @returns {?{hide:Function}} a handle that closes the toast, or null when it could not be shown
     */
    showToast(message, type = 'info', duration = 3000, action = null) {
        const container = document.getElementById('toast-container');
        if (!container) return null;

        /* Whitelist valid Bootstrap toast types */
        const validTypes = ['primary', 'secondary', 'success', 'danger', 'warning', 'info'];
        const safeType = validTypes.includes(type) ? type : 'info';

        const toastEl = document.createElement('div');
        toastEl.className = `toast align-items-center text-bg-${safeType} border-0`;
        toastEl.setAttribute('role', 'alert');
        toastEl.setAttribute('aria-live', 'assertive');
        toastEl.setAttribute('aria-atomic', 'true');
        toastEl.innerHTML = `
            <div class="d-flex">
                <div class="toast-body">${escapeHtml(message)}</div>
                <button type="button" class="btn-close btn-close-white me-2 m-auto"
                        data-bs-dismiss="toast" aria-label="Close"></button>
            </div>`;

        container.appendChild(toastEl);

        const toast = new bootstrap.Toast(toastEl, {
            autohide: duration > 0,
            delay: duration
        });

        const hasAction = !!(action && action.actionLabel && typeof action.onAction === 'function');
        if (hasAction) {
            const actionBtn = document.createElement('button');
            actionBtn.type = 'button';
            actionBtn.className = 'btn btn-sm btn-outline-light my-auto me-2 toast-action';
            actionBtn.textContent = String(action.actionLabel);
            toastEl.querySelector('.btn-close').before(actionBtn);
            actionBtn.addEventListener('click', () => {
                try { action.onAction(); } finally { toast.hide(); }
            });
        }
        toast.show();

        /* Clean up after hidden */
        toastEl.addEventListener('hidden.bs.toast', () => {
            toastEl.remove();
        });
        return { hide: () => { try { toast.hide(); } catch (_e) { /* already gone */ } } };
    }

    /**
     * Send a page view event to analytics (respects DNT).
     *
     * @param {string} path Page path
     * @param {string} title Page title
     */
    trackPageView(path, title) {
        /* Delegate to unified analytics module */
        if (this.analytics) {
            this.analytics.trackPageView(path, title);
        }
    }
}

/* ==========================================================================
   APPLICATION BOOTSTRAP — Wait for DOM ready, then initialise
   ========================================================================== */

document.addEventListener('DOMContentLoaded', () => {
    installTimeUpgrader(document);
    installConfirmDelegation(document);
    window.iHymnsApp = new iHymnsApp();
    window.iHymnsApp.init();
});
