/**
 * sync-status.js - the sync status line and the "saving is paused" banner (#2300, plan phase W5, decision D-036)
 * ==============================================================================================================
 *
 * ELI5
 * ----
 * A signed-in person should always be able to see, in plain words, whether what they changed has reached their account.
 * One short line in the account menu and in Settings says so:
 *   - "Synced 2 min ago"
 *   - "3 changes waiting"
 *   - "Offline"
 *   - "Couldn't sync" with a Retry button
 * If an admin has paused saving on this site, a banner also says "Saving is paused. Your changes are kept on this device."
 * and goes away by itself when saving is switched back on.
 *
 * Detailed
 * --------
 *  - PURE half (no browser needed, tested in a table): deriveSyncState(), formatAgo(), writesPausedFromStatus(),
 *    announcementFor(). Given the waiting count, the last success, the last error, online or not and whether saving is
 *    paused, they say what to show. Nothing in them reads the clock, the page or the network.
 *  - The WAITING COUNT is countUnsentChanges() from sign-out-guard.js, the very same function sign-out uses, so a store
 *    that sign-out asks about is a store this line counts (rule #35: one mechanism, never a second list).
 *  - The sync functions in user-auth.js and the profile sync tell the controller what happened through noteSuccess() and
 *    noteFailure(); they keep returning what they always returned, so no older caller changes.
 *  - "Saving is paused" comes from two places: app_status.accountWrites === false (asked at start, on reconnect and now
 *    and then) and a refused write, the 409 the API client reports as EVT_ACCOUNT_WRITES_OFF (so a refused save shows the
 *    banner at once, without waiting for the next app_status). A value nobody has read (accountWrites missing, or the
 *    request failed) means NO banner: an unknown is never shown as a pause.
 *  - Screen readers: the shared announce() region says only a CHANGE of state ("3 changes waiting", "Offline", ...), never
 *    the passing minutes. The text itself is redrawn each minute but is not a live region. The banner is an in-flow
 *    role="status" box (not fixed, so rule #32 does not apply) that is filled with its sentence when it appears.
 *  - Wording is neutral. Nothing here describes a fault in anything beyond "could not reach your account".
 *
 * @module modules/sync-status
 */

import { EVT_SYNC_STATUS_CHANGED, EVT_ACCOUNT_WRITES_OFF, EVT_AUTH_CHANGED } from '../constants.js';
import { countUnsentChanges, flushEverything } from './sign-out-guard.js';
import { announce } from '../utils/announce.js';
import { apiFetchJson } from '../utils/api-client.js';

/** The states of the status line. 'hidden' = nobody is signed in, so nothing is shown. */
export const SYNC_STATE = Object.freeze({
    HIDDEN: 'hidden',
    OFFLINE: 'offline',
    ERROR: 'error',
    WAITING: 'waiting',
    SYNCED: 'synced',
    IDLE: 'idle',
});

/** The banner sentence. Fixed wording (D-036). */
export const PAUSED_BANNER_TEXT = 'Saving is paused. Your changes are kept on this device.';

/** How often the controller looks again at the waiting count and redraws the time. */
export const REFRESH_MS = 15000;
/** How often app_status is asked again while the page stays open. */
export const STATUS_POLL_MS = 5 * 60 * 1000;

/**
 * PURE: "just now", "2 min ago", "3 hours ago", "2 days ago".
 *
 * @param {number} ms how long ago, in milliseconds (a negative or missing value reads as "just now")
 * @returns {string}
 */
export function formatAgo(ms) {
    const n = Number(ms);
    const mins = Number.isFinite(n) && n > 0 ? Math.floor(n / 60000) : 0;
    if (mins < 1) return 'just now';
    if (mins < 60) return mins + ' min ago';
    const hours = Math.floor(mins / 60);
    if (hours < 24) return hours + (hours === 1 ? ' hour ago' : ' hours ago');
    const days = Math.floor(hours / 24);
    return days + (days === 1 ? ' day ago' : ' days ago');
}

/**
 * PURE: does the app_status answer say saving is paused? Only an explicit `false` counts. A missing key, a failed
 * request or anything else is "not known" and never shows a banner.
 *
 * @param {*} status the decoded app_status answer (or anything)
 * @returns {boolean}
 */
export function writesPausedFromStatus(status) {
    return !!status && typeof status === 'object' && status.accountWrites === false;
}

/**
 * PURE: what the status line and the banner should show.
 *
 * Order of the line: offline, then "couldn't sync", then "N changes waiting", then "Synced ...", then "Not synced yet".
 *
 * @param {{signedIn?: boolean, online?: boolean, writesPaused?: boolean, waiting?: number, lastSuccessAt?: ?number, lastError?: *, now?: number}} input
 * @returns {{state: string, text: string, showRetry: boolean, banner: boolean, bannerText: string, waiting: number}}
 */
export function deriveSyncState(input = {}) {
    const waiting = Math.max(0, Number(input.waiting) || 0);
    if (input.signedIn !== true) {
        return { state: SYNC_STATE.HIDDEN, text: '', showRetry: false, banner: false, bannerText: '', waiting: 0 };
    }
    const banner = input.writesPaused === true;      /* only an explicit true; undefined / null / 'yes' do not count */
    const bannerText = banner ? PAUSED_BANNER_TEXT : '';
    if (input.online === false) {
        return { state: SYNC_STATE.OFFLINE, text: 'Offline', showRetry: false, banner, bannerText, waiting };
    }
    if (input.lastError) {
        return { state: SYNC_STATE.ERROR, text: "Couldn't sync", showRetry: true, banner, bannerText, waiting };
    }
    if (waiting > 0) {
        return { state: SYNC_STATE.WAITING, text: waiting + (waiting === 1 ? ' change waiting' : ' changes waiting'), showRetry: false, banner, bannerText, waiting };
    }
    if (typeof input.lastSuccessAt === 'number' && Number.isFinite(input.lastSuccessAt)) {
        const now = typeof input.now === 'number' ? input.now : input.lastSuccessAt;
        return { state: SYNC_STATE.SYNCED, text: 'Synced ' + formatAgo(now - input.lastSuccessAt), showRetry: false, banner, bannerText, waiting };
    }
    return { state: SYNC_STATE.IDLE, text: 'Not synced yet', showRetry: false, banner, bannerText, waiting };
}

/**
 * PURE: the one sentence to say to a screen reader, or '' for nothing. Said only when the STATE changed (never for the
 * passing minutes, never for a change in the waiting number alone) and never the first time something is drawn.
 *
 * @param {?object} prev the previous deriveSyncState() result (null = nothing drawn yet)
 * @param {object} next the new one
 * @returns {string}
 */
export function announcementFor(prev, next) {
    if (!prev || !next) return '';
    if (prev.state === next.state) return '';
    if (next.state === SYNC_STATE.HIDDEN || next.state === SYNC_STATE.IDLE) return '';
    return next.text;
}

/**
 * Draw the line and the banner into a document. Every element is found by its data- attribute, so the account menu, the
 * Settings page and any later place share one drawing routine.
 *
 *   [data-sync-status]        the whole line (hidden when nobody is signed in)
 *   [data-sync-status-text]   where the words go
 *   [data-sync-retry]         the Retry button (hidden unless the state offers it)
 *   [data-sync-paused-banner] the banner box (role="status"; holds its sentence only while shown)
 *
 * @param {Document} doc
 * @param {object} derived deriveSyncState() result
 */
export function renderSyncStatus(doc, derived) {
    if (!doc || !derived) return;
    for (const root of doc.querySelectorAll('[data-sync-status]')) {
        root.classList.toggle('d-none', derived.state === SYNC_STATE.HIDDEN);
        root.setAttribute('data-sync-state', derived.state);
        const text = root.querySelector('[data-sync-status-text]');
        if (text && text.textContent !== derived.text) text.textContent = derived.text;
        const retry = root.querySelector('[data-sync-retry]');
        if (retry) retry.classList.toggle('d-none', !derived.showRetry);
    }
    for (const box of doc.querySelectorAll('[data-sync-paused-banner]')) {
        const want = derived.banner ? derived.bannerText : '';
        if (box.textContent !== want) box.textContent = want;
        box.classList.toggle('d-none', !derived.banner);
    }
}

/**
 * The controller: remembers what happened, asks the shared counter how much is waiting, and tells the page.
 * Every outside thing it touches can be handed in, so a test can run it with no browser.
 */
export class SyncStatus {
    /**
     * @param {object} app the iHymnsApp (needs userAuth.isLoggedIn(), and the stores countUnsentChanges reads)
     * @param {{now?: Function, online?: Function, count?: Function, say?: Function, fetchStatus?: Function, dispatch?: Function, flush?: Function}} [deps]
     */
    constructor(app, deps = {}) {
        this.app = app;
        this._now = deps.now || (() => Date.now());
        this._online = deps.online || (() => (typeof navigator === 'undefined' ? true : navigator.onLine !== false));
        this._count = deps.count || ((a) => countUnsentChanges(a));
        this._say = deps.say || announce;
        this._fetchStatus = deps.fetchStatus || (() => apiFetchJson('/api?action=app_status', { credentials: 'same-origin' }));
        this._dispatch = deps.dispatch || ((d) => { try { window.dispatchEvent(new CustomEvent(EVT_SYNC_STATUS_CHANGED, { detail: d })); } catch (_e) { /* no window */ } });
        this._flush = deps.flush || ((a) => flushEverything(a));
        this.lastSuccessAt = null;
        this.lastError = null;
        this._refused = false;        /* the server refused a write because saving is paused */
        this._refusalSeq = 0;         /* counts refusals, so an app_status asked BEFORE a refusal cannot undo it */
        this._statusPaused = false;   /* app_status said accountWrites === false */
        this._waiting = 0;
        this._shown = null;           /* the last result that was drawn */
        this._timer = null;
        this._lastStatusAt = 0;
    }

    /** A sync really reached the account and the account took it (not a read-only answer). */
    noteSuccess() {
        this.lastSuccessAt = this._now();
        this.lastError = null;
        this._refused = false;
        return this.refresh();
    }

    /** A sync did not reach the account. `kind` is a short machine word, never shown. */
    noteFailure(kind = 'failed') {
        this.lastError = { kind: String(kind), at: this._now() };
        return this.refresh();
    }

    /** The server said saving is paused on this site (a refused write, or a read-only answer). */
    noteRefused() {
        this._refused = true;
        this._refusalSeq += 1;
        return this.refresh();
    }

    /**
     * Take in an app_status answer. An answer without accountWrites does not change what is shown as paused. An answer that
     * was asked BEFORE the latest refusal (`seqAtStart` differs) cannot clear that refusal: it may be older than it.
     */
    noteStatus(status, seqAtStart = this._refusalSeq) {
        if (!status || typeof status !== 'object' || !('accountWrites' in status)) return this.refresh();
        this._statusPaused = writesPausedFromStatus(status);
        if (!this._statusPaused && seqAtStart === this._refusalSeq) this._refused = false;   /* saving is on again: the earlier refusal no longer holds */
        return this.refresh();
    }

    /** Ask app_status now. A failed request changes nothing (an unknown is not a pause). */
    async pollStatus() {
        this._lastStatusAt = this._now();
        const seq = this._refusalSeq;
        try { await this.noteStatus(await this._fetchStatus(), seq); } catch (_e) { /* keep what we knew */ }
    }

    /** The result for right now (uses the last counted waiting number). */
    getDerived() {
        return deriveSyncState({
            signedIn: this._signedIn(),
            online: this._online(),
            writesPaused: this._refused || this._statusPaused,
            waiting: this._waiting,
            lastSuccessAt: this.lastSuccessAt,
            lastError: this.lastError,
            now: this._now(),
        });
    }

    _signedIn() {
        try { return this.app?.userAuth?.isLoggedIn?.() === true; } catch (_e) { return false; }
    }

    /**
     * Count again, work out what to show and, if it differs from what was drawn, tell the page. Says something to a
     * screen reader only when the state changed.
     */
    async refresh() {
        try { this._waiting = this._signedIn() ? (await this._count(this.app)).total : 0; } catch (_e) { /* keep the old number */ }
        const next = this.getDerived();
        const prev = this._shown;
        const changed = !prev || prev.state !== next.state || prev.text !== next.text || prev.banner !== next.banner || prev.showRetry !== next.showRetry;
        if (changed) {
            this._shown = next;
            this._dispatch(next);
            const sentence = announcementFor(prev, next);
            if (sentence) { try { this._say(sentence); } catch (_e) { /* announcer missing */ } }
        }
        return next;
    }

    /** The Retry button: send what is waiting, ask the account again, then say how it went. */
    async retry() {
        this.lastError = null;
        try { await this._flush(this.app); } catch (_e) { /* the counts below say what is left */ }
        try { await this.app?.userAuth?.retrySync?.(); } catch (_e) { /* the sync functions report their own failure */ }
        await this.pollStatus();
        return this.refresh();
    }

    /** Wire the page: draw on every change, redraw each moment, react to going on and offline, and to a refused save. */
    start(doc = document) {
        const redraw = () => renderSyncStatus(doc, this.getDerived());
        window.addEventListener(EVT_SYNC_STATUS_CHANGED, (e) => renderSyncStatus(doc, e.detail));
        window.addEventListener(EVT_ACCOUNT_WRITES_OFF, () => { this.noteRefused(); });
        window.addEventListener('online', () => { this.refresh(); this.pollStatus(); });
        window.addEventListener('offline', () => { this.refresh(); });
        /* The router sends this on every page load too, which is when a Settings page that was only just put on screen needs drawing. */
        document.addEventListener(EVT_AUTH_CHANGED, () => { redraw(); this.refresh(); if (this._signedIn()) this.pollStatus(); });
        doc.addEventListener('click', (e) => {
            const btn = e.target?.closest?.('[data-sync-retry]');
            if (btn) { e.preventDefault(); this.retry(); }
        });
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState !== 'visible') return;
            this.refresh();
            if (this._signedIn() && this._now() - this._lastStatusAt > STATUS_POLL_MS) this.pollStatus();
        });
        this._timer = setInterval(() => { this.refresh(); }, REFRESH_MS);
        this.refresh();
        if (this._signedIn()) this.pollStatus();
        return this;
    }
}
