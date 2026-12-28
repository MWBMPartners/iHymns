/**
 * iHymns — User Authentication Module
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * Public-facing user authentication for the iHymns PWA. Allows users
 * to register and log in with bearer tokens, enabling cross-device
 * setlist sync. Separate from the admin/editor auth in /manage/.
 *
 * STORAGE:
 *   localStorage['ihymns_auth_token']  — Bearer token (64 hex chars)
 *   localStorage['ihymns_auth_user']   — Cached user info (JSON)
 */

import { userHasEntitlement } from './entitlements.js';
import { offlineQueue } from './offline-queue.js';
import {
    STORAGE_AUTH_TOKEN, STORAGE_AUTH_USER, EVT_AUTH_CHANGED,
    STORAGE_SETLISTS_SYNCED_AT, STORAGE_FAVORITES_SYNCED_AT, STORAGE_STASH_PREFIX, WEB_DEVICE_DETAILS,
} from '../constants.js';
import { performAppleSignIn } from './apple-signin.js';
import { reconcileDataOwner, recordDataOwner, protectOnUnplannedSignOut, clearPersonalDataAtSignOut, removeStash, setAsideLocalData, clearAskPending } from './account-data-owner.js';
import { askMergeChoice, MERGE_ADD } from './merge-ask.js';   /* #2300 W8: ask before adding this device's items to the account */
import { signOutGuardActive, confirmSignOut } from './sign-out-guard.js';
import { undoAllPending } from './account-undo.js';
import { observeContentScope, onSignOutContentScope } from './content-scope.js';   /* #2280 */
import { apiFetch } from '../utils/api-client.js';
import { resolveAvatar } from './avatar-services.js';   /* #2300 W11: the one list of avatar choices + initials */
import { showAuthWindow, AUTH_RESET_PARAM } from './auth-window.js';
import { takeResetTokenFromHash, takeStashedResetToken, installResetHashListener } from './reset-link.js';   /* #2300 W3: the sign-in help link keeps its secret after "#" */
import { installResetHelpQuestion } from './reset-help.js';   /* #2300 W3: the one-time "may your church help you back in?" question */
/* #947/#340 — dormant CAPTCHA widget, wired into the four gated auth forms
   (registration / login / password_reset / email_login) below. No-op unless
   a provider is configured server-side AND the specific form is ticked —
   see captcha-widget.js's doc-block for the full contract. */
import {
    initCaptcha, captchaRequired, mountCaptcha, isCaptchaRefusal, CAPTCHA_BODY_KEY,
} from './captcha-widget.js';

/* #2300 W3: capture the secret of a sign-in help link (`/login#reset_token=...`) NOW, while this module loads, which is before the
   router starts and rewrites the address. It is taken off the address bar here and kept until the sign-in window has used it. */
let pendingHashResetToken = (typeof window !== 'undefined') ? (takeStashedResetToken(window) || takeResetTokenFromHash(window.location, window.history)) : '';

export class UserAuth {
    /**
     * @param {object} app Reference to the main iHymnsApp instance
     */
    constructor(app) {
        this.app = app;
        /* Public app capabilities (#766). Populated lazily by
           _ensureAppStatus(); the auth modal reads this to decide
           whether to promote the email-login path. Defaults to
           emailLoginEnabled=true so a transient /api?action=app_status
           failure doesn't lock email-only deployments out — the
           server-side endpoint still 503s if the request actually
           hits with no email service. */
        this._appStatus = null;
        this._appStatusPromise = null;
    }

    /**
     * Lazily fetch and cache /api?action=app_status. Used by
     * showAuthModal to decide whether to promote the email login
     * path (#766). Returns the cached object on subsequent calls.
     * Best-effort — failures resolve to a permissive default so
     * a transient outage doesn't change the modal's shape.
     *
     * @returns {Promise<object>}
     */
    async _ensureAppStatus() {
        if (this._appStatus) {
            /* Cached path — (re)wire the CAPTCHA module too (#947/#340). A
               caller may only reach _ensureAppStatus() well after the very
               first fetch already resolved and populated `_config` over
               there, but calling initCaptcha() again is harmless (it just
               reassigns a module-local variable), and keeping this call at
               EVERY return point is what "whenever a status object is
               available" means in practice — no code path can observe a
               status without also giving the CAPTCHA module a chance to
               learn it. Best-effort: never let a captcha hiccup block auth. */
            try { initCaptcha(this._appStatus); } catch { /* best-effort */ }
            return this._appStatus;
        }
        if (this._appStatusPromise) return this._appStatusPromise;
        this._appStatusPromise = (async () => {
            try {
                const r = await apiFetch('/api?action=app_status', {
                    credentials: 'same-origin',
                });
                if (!r.ok) throw new Error('HTTP ' + r.status);
                this._appStatus = await r.json();
                /* #2280 — the public-domain rule's viewer type (absent while the rule is off). */
                try { observeContentScope(this._appStatus && this._appStatus.contentScope); } catch { /* best effort */ }
            } catch (_e) {
                /* Permissive default for email — keep current behaviour (the
                   server-side 503 is still the safety net). Sign in with
                   Apple (#1479) is the OPPOSITE default: appleWebLoginEnabled
                   stays falsy on a failed fetch, so a transient app_status
                   outage never shows a button that would just 503 anyway —
                   dormancy-by-default matches the server's own fail-closed
                   posture for this brand-new, admin-opt-in feature. */
                this._appStatus = { emailLoginEnabled: true, appleWebLoginEnabled: false, appleSiwaServicesId: null };
            }
            /* #947/#340 — wire the CAPTCHA module now that a status object
               exists, whether it came from a real fetch or the permissive
               fallback above. A fallback object carries no `captcha` key, so
               initCaptcha() reads that as "unconfigured" and the module stays
               dormant — matching its own fail-safe default (rule #28C). */
            try { initCaptcha(this._appStatus); } catch { /* best-effort */ }
            return this._appStatus;
        })();
        return this._appStatusPromise;
    }

    /* =====================================================================
     * TOKEN & USER MANAGEMENT
     * ===================================================================== */

    /**
     * Get the stored auth token.
     * @returns {string|null}
     */
    getToken() {
        return localStorage.getItem(STORAGE_AUTH_TOKEN) || null;
    }

    /**
     * Get the cached user info.
     * @returns {{ id: number, username: string, display_name: string }|null}
     */
    getUser() {
        try {
            return JSON.parse(localStorage.getItem(STORAGE_AUTH_USER)) || null;
        } catch {
            return null;
        }
    }

    /**
     * Check if the user is logged in (has a token).
     * @returns {boolean}
     */
    isLoggedIn() {
        return !!this.getToken();
    }

    /**
     * Fire the global `EVT_AUTH_CHANGED` event so any UI that depends
     * on signed-in state can refresh itself (header menu, settings page
     * Account card, setlist sync bar, etc.). The detail payload is the
     * current user object, or null when signed out.
     */
    _broadcastAuthChanged() {
        try {
            document.dispatchEvent(new CustomEvent(EVT_AUTH_CHANGED, {
                detail: {
                    loggedIn: this.isLoggedIn(),
                    user: this.getUser(),
                },
            }));
        } catch { /* IE/legacy — ignore */ }
        /* Also refresh the header and settings account card immediately so
           callers don't have to wait for event handlers to bind. */
        this._updateHeaderState();
        this.app.settings?.refreshAccountSection?.();
    }

    /**
     * Save auth credentials to localStorage.
     * @param {string} token Bearer token
     * @param {object} user  User info { id, username, display_name }
     */
    /**
     * #2300: when signing in cancelled a waiting 30-day deletion, the server says so with `deletion_cancelled`.
     * Tell the person plainly. Any other sign-in answer is untouched.
     * @param {object} data the sign-in answer
     */
    _welcomeBackIfDeletionCancelled(data) {
        if (data && data.deletion_cancelled === true) {
            try { this.app?.showToast?.('Welcome back. Your account will not be deleted.', 'success', 8000); } catch { /* best effort */ }
        }
    }

    saveCredentials(token, user) {
        localStorage.setItem(STORAGE_AUTH_TOKEN, token);
        localStorage.setItem(STORAGE_AUTH_USER, JSON.stringify(user));
        /* A7 (epic #2180): BEFORE anything can merge this device's saved songs
           into the account that just signed in, make sure they are not
           somebody else's. Every sign-in route ends here.
           #2300 W8: this is also the ONE place a sign-in may ask "add this device's items to your account?" (a silent
           start-up with a stored sign-in never comes through here, so it never asks). Nothing is claimed or sent until
           the answer; _awaitMergeAnswer() holds every sync back. */
        this._mergeAsk = null;
        this._reconcileDataOwner({ ask: true });
        /* A fresh sign-in must re-run the one-time user-data backfill for the
           new session AND re-gate destructive 'replace' pushes until that new
           merge reconcile has hydrated the cache (a different account's data
           must not be authoritatively replaced by the prior session's). */
        this._resetUserDataSyncState();
        this._broadcastAuthChanged();
    }

    /**
     * Clear auth credentials from localStorage.
     */
    clearCredentials({ planned = false } = {}) {
        /* A7 (epic #2180): when the session ended WITHOUT the person choosing
           to sign out (the server rejected the token, or it expired), put
           their saved songs aside so the next person on this device never sees
           them; the same person signing back in gets them restored. A planned
           sign-out is handled separately (step G5 asks first, then clears). */
        if (!planned) {
            try { protectOnUnplannedSignOut(localStorage, this.getUser()?.id); }
            catch (e) { console.warn('[user-auth] could not set saved data aside:', e); }
        }
        localStorage.removeItem(STORAGE_AUTH_TOKEN);
        localStorage.removeItem(STORAGE_AUTH_USER);
        this._mergeAsk = null;   /* #2300 W8: a question still open belongs to a sign-in that no longer exists */
        this._resetUserDataSyncState();
        this._broadcastAuthChanged();
    }

    /**
     * A7 (epic #2180): make sure the saved songs on this device belong to the
     * account that is signed in now. If they belonged to somebody else they are
     * set aside (not merged), and this person's own set-aside copy, if any, is
     * put back. Idempotent and cheap, so it is called wherever a sync could
     * otherwise start: at sign-in, and at the start of each reconcile.
     */
    _reconcileDataOwner({ ask = false } = {}) {
        try {
            const uid = this.getUser()?.id;
            /* #2300 W8: while a question about this device's items is open, nothing may claim them. */
            if (!ask && this._mergeAsk && this._mergeAsk.uid === String(uid)) return { action: 'ask' };
            const r = reconcileDataOwner(localStorage, uid, { askBeforeClaim: ask });
            if (r.action === 'switched') {
                /* The cached lists in memory (if any) are re-read from storage on use. */
                this._dataOwnerSwitched = true;
            }
            if (r.action === 'ask') this._mergeAsk = { uid: String(uid), counts: r.counts, promise: null };
            return r;
        } catch (e) {
            console.warn('[user-auth] data-owner check failed:', e);
            return { action: 'none' };
        }
    }

    /** #2300 W8: is the question "add this device's items to your account?" waiting for an answer? */
    mergeAskOpen() {
        return !!this._mergeAsk;
    }

    /**
     * #2300 W8: wait for the answer to "add this device's items to your account?" if it is open. Every way a sync can start
     * goes through here first, so nothing is sent before an answer. Asks once (the same promise is shared by every caller).
     *
     * @returns {Promise<boolean>} true when there is nothing to ask or the answer has been applied; false when the
     *   sign-in the question belonged to has ended (the caller should stop).
     */
    async _awaitMergeAnswer() {
        const pending = this._mergeAsk;
        if (!pending) return true;
        if (!pending.promise) pending.promise = this._askAndApplyMerge(pending);
        return pending.promise;
    }

    /** Show the question, apply the answer to storage, then let the normal reconcile claim whatever is left. */
    async _askAndApplyMerge(pending) {
        const choice = await askMergeChoice(pending.counts);
        if (this._mergeAsk !== pending || !this.isLoggedIn() || String(this.getUser()?.id) !== pending.uid) return false;
        try {
            if (choice === MERGE_ADD) {
                clearAskPending(localStorage);
            } else {
                setAsideLocalData(localStorage);
                clearAskPending(localStorage);
                this.app.showToast?.('Kept on this device only. They come back when you sign out.', 'info', 5000);
            }
        } catch (e) { console.warn('[user-auth] could not apply the answer about this device\'s items:', e); }
        this._mergeAsk = null;
        this._reconcileDataOwner();   /* the normal claim: the device now holds only what the person agreed to add */
        return true;
    }

    /**
     * Reset the per-session user-data sync state on any auth transition:
     * clear the once-per-session guard + in-progress latch, and DISARM each
     * store's _syncReady so no per-edit 'replace' can fire until the next
     * merge reconcile re-hydrates the cache for the (possibly different)
     * account. (review #1 / #6)
     */
    _resetUserDataSyncState() {
        this._userDataSynced = false;
        this._userDataSyncing = false;
        this._userDataSyncedAt = 0;
        if (this.app.setList) this.app.setList._syncReady = false;
        if (this.app.favorites) this.app.favorites._syncReady = false;
        /* #1649 — drop both sync watermarks on ANY auth transition. A watermark
           means "account X has seen everything up to time T"; carrying it into
           a different account would tell the server that account Y's rows are
           already-seen and therefore deletable, so signing in as someone else
           on a shared device could delete THEIR data. Clearing is always safe:
           an absent watermark just means the next sync omits `since` and gets
           the conservative legacy path. */
        try {
            localStorage.removeItem(STORAGE_SETLISTS_SYNCED_AT);
            localStorage.removeItem(STORAGE_FAVORITES_SYNCED_AT);
        } catch (_e) {}
        /* Don't let a clear's one-cycle pull-suppression leak across an auth
           transition into a fresh login's legitimate cross-device pull. */
        if (this.app.history) this.app.history._clearedLocally = false;
    }

    /**
     * Build Authorization header for API requests.
     * @returns {Object} Headers object with Authorization if logged in
     */
    authHeaders() {
        const token = this.getToken();
        if (!token) return {};
        return { 'Authorization': `Bearer ${token}` };
    }

    /* =====================================================================
     * API METHODS
     * ===================================================================== */

    /**
     * Run a JSON POST against the auth API and resolve the response into
     * either { ok: true, data } or { ok: false, error } where `error` is
     * the most diagnostic string we can produce.
     *
     * Three failure shapes that previously all collapsed to the same
     * misleading "Network error. Please try again." (#803):
     *   1. fetch() rejects                  → real connectivity / CORS
     *   2. fetch() succeeds but res.json()  → server returned non-JSON
     *      throws (HTML error page, empty body) — surface status + a
     *      snippet of the body so support has something actionable
     *   3. res.ok === false                 → server returned JSON 4xx;
     *      use data.error (existing behaviour) and fall back to status
     *      text if data.error is missing
     *
     * `defaultMsg` is the friendly verb fallback for case 3 — caller
     * passes "Registration failed." / "Login failed." etc.
     *
     * @param {string} url
     * @param {object} body
     * @param {string} defaultMsg
     * @returns {Promise<{ ok: true, data: any, status: number } | { ok: false, error: string, status: number, data: any }>}
     */
    async _postJson(url, body, defaultMsg) {
        let res;
        try {
            res = await apiFetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(body),
            });
        } catch (err) {
            /* Case 1 — fetch itself rejected. This is the only true
               "couldn't reach the server" path.
               `status: 0` (#947/#340) — no HTTP response ever arrived, so
               there is no real status code to report. 0 is a safe sentinel
               for isCaptchaRefusal()/any future status-branching caller:
               it never collides with a genuine HTTP status. `data: null`
               for the same reason — nothing was parsed. */
            return { ok: false, error: 'Network error. Please check your connection and try again.', status: 0, data: null };
        }

        /* Try to parse the body as JSON. On parse failure (case 2) we
           reach for the raw text so we can show the curator something
           actionable — typically the start of a PHP error page or an
           empty 502. */
        let data = null;
        let parseFailed = false;
        try {
            data = await res.json();
        } catch {
            parseFailed = true;
        }

        if (parseFailed) {
            /* The visitor gets plain words; the status number stays in the
               console (and in `status` on the result) for whoever is
               debugging. */
            console.warn('[Auth] Server sent an unreadable response, HTTP', res.status);
            return {
                ok:     false,
                error:  'Something went wrong on our side. Please try again.',
                status: res.status,
                data:   null,
            };
        }

        if (!res.ok) {
            /* Case 3 — server replied with a JSON body but a non-2xx
               status. data.error is the friendly message; data.request_id
               (added by the global handler in api.php for 500s, #803)
               is included verbatim so support can correlate the log.
               `status` + `data` (#947/#340) let a caller branch on
               isCaptchaRefusal(status, data) — status + the machine
               `reason` field, NEVER this `friendly` prose (rule #35). */
            const friendly = (data && data.error) ? data.error : defaultMsg;
            const rid      = data && data.request_id ? ` [ref ${data.request_id}]` : '';
            return { ok: false, error: friendly + rid, status: res.status, data };
        }

        return { ok: true, data, status: res.status };
    }

    /**
     * Register a new account.
     * @param {string} username
     * @param {string} password
     * @param {string} displayName
     * @param {string} [email] Optional email — when present and an email
     *        provider is configured server-side, the new account
     *        receives a verification email (#898).
     * @returns {Promise<{ success: boolean, error?: string,
     *                     verificationEmailSent?: boolean,
     *                     verificationEmailProvider?: string }>}
     */
    async register(username, password, displayName, email = '') {
        const payload = { username, password, display_name: displayName, ...WEB_DEVICE_DETAILS };   /* a browser says it is the web (rule #55) */
        if (email) payload.email = email;
        /* #947/#340 — attach the solved CAPTCHA token when the registration
           form is gated. this._captchaWidgets.registration is only truthy
           when captchaRequired('registration') was true at mount time (see
           _mountAuthFormCaptcha()), so on an unconfigured install this whole
           branch is skipped and the payload is byte-identical to before. */
        if (this._captchaWidgets?.registration) {
            payload[CAPTCHA_BODY_KEY] = this._captchaWidgets.registration.getToken();
        }
        const r = await this._postJson(
            `${this.app.config.apiUrl}?action=auth_register`,
            payload,
            'Registration failed.'
        );
        if (!r.ok) {
            /* Branch on STATUS + the machine `reason` (rule #35), never the
               server's prose. A refusal means "wrong/missing/expired token"
               — reset the widget so the user can retry without reloading. */
            if (isCaptchaRefusal(r.status, r.data)) this._captchaWidgets.registration.reset();
            return { success: false, error: r.error, status: r.status, reason: r.data?.reason };
        }
        this.saveCredentials(r.data.token, r.data.user);
        return {
            success: true,
            verificationEmailSent:     !!r.data.verification_email_sent,
            verificationEmailProvider: r.data.verification_email_provider || 'none',
        };
    }

    /**
     * Log in with existing credentials.
     * @param {string} username
     * @param {string} password
     * @returns {Promise<{ success: boolean, error?: string }>}
     */
    async login(username, password) {
        const payload = { username, password, ...WEB_DEVICE_DETAILS };   /* a browser says it is the web (rule #55) */
        /* #947/#340 — see register() above. */
        if (this._captchaWidgets?.login) {
            payload[CAPTCHA_BODY_KEY] = this._captchaWidgets.login.getToken();
        }
        const r = await this._postJson(
            `${this.app.config.apiUrl}?action=auth_login`,
            payload,
            'Login failed.'
        );
        if (!r.ok) {
            if (isCaptchaRefusal(r.status, r.data)) this._captchaWidgets.login.reset();
            return { success: false, error: r.error };
        }
        this.saveCredentials(r.data.token, r.data.user);
        this._welcomeBackIfDeletionCancelled(r.data);
        return { success: true };
    }

    /**
     * Log out (invalidate token on server and clear local credentials).
     *
     * PR 2c-3 (owner decision O2): where the new account sync is switched on, signing out also CLEARS this browser's copy
     * of the person's personal data, but only after sending whatever is waiting and, if something still has not reached
     * the account, asking first (see sign-out-guard.js). Where it is off, this is exactly what it always was.
     *
     * PR 3 H6: `logout({ everywhere: true })` is "Sign out everywhere". It asks the same unsent-changes question first,
     * then asks the server to end every sign-in the person has (and cancel their automatic sign-in keys). It goes on to sign
     * this browser out only when the server answered 200 (done) or 401 (this sign-in was already dead, so it is signed out
     * anyway). If the server could not be reached, or answered 5xx, 403 (the same-origin check) or 429, the person STAYS
     * signed in and is told the other devices were NOT signed out; nothing is cleared. The decision is on the HTTP status
     * only (rule #35), never on the server's sentence.
     *
     * @param {{everywhere?: boolean}} [opts]
     * @returns {Promise<{signedOut: boolean, failed?: boolean, status?: number}>} signedOut false = the person chose to stay
     *   signed in (nothing was changed), or `failed` is true = a sign out everywhere could not be done (nothing was changed)
     */
    async logout(opts = {}) {
        /* A second click while the first is still asking must not open a second question (or clear twice). */
        if (this._signOutInProgress) return { signedOut: false };
        this._signOutInProgress = true;
        try {
            return await this._logoutOnce(opts);
        } finally {
            this._signOutInProgress = false;
        }
    }

    async _logoutOnce({ everywhere = false } = {}) {
        const guarded = signOutGuardActive(this.app);
        /* Who is signing out, read BEFORE anything is sent: if the sign-in is refused while the changes are going out, the
           person is signed out by that and getUser() is empty afterwards, but their data has been set aside under this id. */
        const uid = this.getUser()?.id;
        if (guarded && this.isLoggedIn()) {
            if ((await confirmSignOut(this.app, { uid })) !== 'go') return { signedOut: false };
            /* #2300 W7: "Sign out anyway" while a delete is still inside its ten seconds of Undo: the person is
               leaving without it being carried out, so give it back (nothing is deleted) rather than let a timer
               act on the next person's data after this device is cleared. */
            undoAllPending();
        }
        if (everywhere) {
            /* Sign out everywhere: the other devices are only really signed out if the server says so. */
            let status = 0;
            try {
                const res = await apiFetch(`${this.app.config.apiUrl}?action=auth_signout_everywhere`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        ...this.authHeaders(),
                    },
                    body: JSON.stringify({}),
                });
                status = res.status;
            } catch {
                status = 0;   /* the network is down */
            }
            if (status !== 200 && status !== 401) return { signedOut: false, failed: true, status };
        } else {
            try {
                await apiFetch(`${this.app.config.apiUrl}?action=auth_logout`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        ...this.authHeaders(),
                    },
                });
            } catch {
                /* Non-critical — clear local creds regardless */
            }
        }

        /* Cleared BEFORE the sign-in is forgotten, so the pages that redraw on the sign-out announcement already see an empty browser. */
        if (guarded) {
            try { clearPersonalDataAtSignOut(localStorage); removeStash(localStorage, uid); }
            catch (e) { console.warn('[user-auth] could not clear saved data at sign-out:', e); }
        }
        this.clearCredentials({ planned: true });

        /* #1388 — ask the service worker to drop the per-user caches.
           clearCredentials() only touches localStorage; the Cache Storage
           buckets belong to the SW and are keyed by URL alone, so without this
           the next user of a shared device can still be served fragments
           fetched under the previous session. Best-effort and non-blocking:
           no controller (first load, SW unsupported, hard-refresh) simply
           means there is no cache to clear. */
        try {
            navigator.serviceWorker?.controller?.postMessage({ type: 'CLEAR_USER_CACHES' });
            onSignOutContentScope();   /* #2280 — a licensed viewer's saved songs must not stay for whoever signs in next */
        } catch {
            /* Non-critical — never let cache cleanup break sign-out. */
        }
        return { signedOut: true };
    }

    /**
     * The account has just been deleted on the server (PR 2c-2). Its tokens are gone, so there is nothing to ask the
     * server and nothing to keep: clear this browser's copy of the person's saved data (no set-aside copy: there is no
     * account left for it to come back to) and forget the sign-in. Unlike a sign-out there is no "unsent changes" question,
     * because there is no account for them to reach.
     */
    afterAccountDeleted() {
        const uid = this.getUser()?.id;
        try {
            clearPersonalDataAtSignOut(localStorage);   /* the same clearing as a sign-out, outbox and cursor included */
            if (uid !== null && uid !== undefined) localStorage.removeItem(STORAGE_STASH_PREFIX + uid);   /* a copy set aside earlier for this account has nowhere to return to */
        } catch (e) { console.warn('[user-auth] could not clear saved data after deleting the account:', e); }
        this.clearCredentials({ planned: true });
        try { navigator.serviceWorker?.controller?.postMessage({ type: 'CLEAR_USER_CACHES' }); } catch { /* best effort */ }
        try { onSignOutContentScope(); } catch { /* best effort */ }   /* #2280 */
    }

    /**
     * Verify the current token is still valid.
     * @returns {Promise<boolean>}
     */
    async verify() {
        if (!this.isLoggedIn()) return false;

        try {
            const res = await apiFetch(`${this.app.config.apiUrl}?action=auth_me`, {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    ...this.authHeaders(),
                },
                /* Include cookies so the server can renew the auth cookie
                   lifetime (sliding expiry, #390). */
                credentials: 'same-origin',
            });

            /* Only clear credentials on an explicit "your token is bad" —
               401 Unauthorized or 403 Forbidden. Network failures, 5xx,
               CORS errors etc. are transient and must NOT log the user
               out, otherwise a momentary blip kicks everyone to sign-in. */
            if (res.status === 401 || res.status === 403) {
                this.clearCredentials();
                return false;
            }
            if (!res.ok) {
                /* Keep the token; just couldn't refresh right now. */
                return false;
            }

            const data = await res.json();
            /* #2280 — viewer type may have changed (licence gained or lost). */
            try { observeContentScope(data && data.contentScope); } catch { /* best effort */ }
            if (data.user) {
                /* Update cached user info + notify any listeners so UI
                   matches the latest server-reported role / display name. */
                localStorage.setItem(STORAGE_AUTH_USER, JSON.stringify(data.user));
                this._broadcastAuthChanged();
            }

            return true;
        } catch {
            /* Offline / DNS / TLS failure — keep the token. */
            return false;
        }
    }

    /* =====================================================================
     * SIGN IN WITH APPLE (Web) — #1470 W1 backend / #1479 W2-W3 front end
     * ===================================================================== */

    /**
     * Run the web Sign in with Apple popup flow (js/modules/apple-signin.js)
     * and, on success, persist the returned session via the SAME
     * saveCredentials() path password/email login use — so header state,
     * the setlist sync bar, and every downstream `EVT_AUTH_CHANGED`
     * listener behave identically regardless of which method signed the
     * user in.
     *
     * @param {object} [opts]
     * @param {boolean} [opts.link=false] true = attach Apple to the CURRENT
     *        bearer (Settings "Link" button) instead of signing in fresh.
     * @returns {Promise<{ success: boolean, error?: string, flow?: string }>}
     *          `flow` is 'matched' | 'linked' | 'created' — see
     *          apple-signin.js's docblock. Callers show a one-time
     *          "already had an account? sign in and link from Settings"
     *          hint only on 'created'.
     */
    async signInWithApple({ link = false } = {}) {
        const status = await this._ensureAppStatus();
        if (status?.appleWebLoginEnabled !== true || !status?.appleSiwaServicesId) {
            return { success: false, error: 'Sign in with Apple is not available.' };
        }

        const result = await performAppleSignIn({
            apiUrl: this.app.config.apiUrl,
            clientId: status.appleSiwaServicesId,
            link,
            /* link mode attaches Apple to the CALLER's account — auth_apple's
               server-side link=1 path requires an already-authenticated
               bearer (api.php ~3204) precisely so a stolen identityToken
               can never hijack an arbitrary victim account. */
            authHeaders: link ? this.authHeaders() : {},
        });

        if (!result.ok) {
            return { success: false, error: result.error };
        }

        this.saveCredentials(result.token, result.user);
        return { success: true, flow: result.flow };
    }

    /**
     * Fetch the caller's linked external-identity providers (Settings
     * "Connected accounts" card). Never includes the Apple `sub` or a
     * refresh token — see `?action=auth_providers_list`'s server-side
     * masking (api.php `_authProviderListForUser()`).
     *
     * @returns {Promise<Array<{provider:string, email_masked:string, is_private_relay:boolean, linked_at:?string}>>}
     */
    async listLinkedProviders() {
        if (!this.isLoggedIn()) return [];
        try {
            const res = await apiFetch(`${this.app.config.apiUrl}?action=auth_providers_list`, {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    ...this.authHeaders(),
                },
            });
            if (!res.ok) return [];
            const data = await res.json();
            return Array.isArray(data.providers) ? data.providers : [];
        } catch {
            return [];
        }
    }

    /**
     * Unlink a provider from the current account (Settings "Unlink"
     * button). The server enforces a lockout guard (409) that this method
     * simply surfaces — it never attempts to pre-validate that guard
     * client-side (the server holds the authoritative, race-safe view via
     * `SELECT ... FOR UPDATE`, see api.php `case 'auth_provider_unlink'`).
     *
     * @param {string} provider e.g. 'apple'
     * @returns {Promise<{ success: boolean, error?: string, providers?: Array }>}
     */
    async unlinkProvider(provider) {
        let res;
        try {
            res = await apiFetch(`${this.app.config.apiUrl}?action=auth_provider_unlink`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...this.authHeaders(),
                },
                body: JSON.stringify({ provider }),
            });
        } catch {
            return { success: false, error: 'Network error. Please check your connection and try again.' };
        }

        let data = null;
        try {
            data = await res.json();
        } catch {
            console.warn('[Auth] Server sent an unreadable response, HTTP', res.status);
            return { success: false, error: 'Something went wrong on our side. Please try again.' };
        }

        if (!res.ok) {
            return { success: false, error: data?.error || 'Could not unlink account.' };
        }

        return { success: true, providers: Array.isArray(data.providers) ? data.providers : [] };
    }

    /* =====================================================================
     * SYNC WATERMARKS + ABSORB HELPERS (#1649)
     *
     * Background: the server used to cap an incoming sync payload and then,
     * in 'replace' mode, delete every row absent from the CAPPED list — so a
     * user with more than 50 set lists silently lost the tail. The server-side
     * fix refuses to delete on a truncated payload, and additionally refuses
     * to delete rows written after a `since` watermark the client supplies.
     * These helpers are the client half of that watermark.
     * ===================================================================== */

    /**
     * Read a stored sync watermark, or null if we've never absorbed a sync.
     * @param {string} key STORAGE_SETLISTS_SYNCED_AT | STORAGE_FAVORITES_SYNCED_AT
     * @returns {string|null}
     */
    _syncedAt(key) {
        try { return localStorage.getItem(key) || null; } catch (_e) { return null; }
    }

    /**
     * Persist a sync watermark.
     *
     * ⚠️ LOAD-BEARING INVARIANT — call this ONLY from _absorbSetlistSync() /
     * _absorbFavoritesSync(), immediately AFTER the returned list has been
     * merged into local state, and nowhere else.
     *
     * ELI5: the watermark means "I have seen everything the server had up to
     * this moment". If we advanced it without actually keeping the list the
     * server sent, we would be lying — and the server takes the lie seriously:
     * on the NEXT sync it would treat those unseen rows as old enough to be
     * deletable, and our payload (which never absorbed them) would not mention
     * them. They'd be deleted one cycle later, which is the exact data-loss
     * class #1649 exists to close, just delayed by one round-trip.
     *
     * @param {string} key
     * @param {?string} value Server-minted DB clock reading; ignored if falsy.
     */
    _setSyncedAt(key, value) {
        if (!value) return;
        try { localStorage.setItem(key, value); } catch (_e) {}
    }

    /**
     * Is this reply still for the person who is signed in?
     *
     * ELI5: a sync takes a moment. If Ben asked and Carol signed in while the
     * answer was on its way, Ben's answer must not be stored as Carol's data, and
     * Carol must not be recorded as the owner of it.
     *
     * @param {?(string|number)} requesterUid who made the request (captured before it was sent)
     * @returns {boolean} true when it is safe to use the reply
     */
    _replyIsStillForRequester(requesterUid) {
        if (requesterUid === undefined || requesterUid === null) return true; /* a caller that did not say: old behaviour */
        const now = this.getUser()?.id;
        return this.isLoggedIn() && now !== undefined && now !== null && String(now) === String(requesterUid);
    }

    /**
     * W5 (#2300): tell the sync status line how a sync went. The sync functions keep returning what they always returned
     * (so no caller changes); this is how a failure is REPORTED instead of only returning nothing.
     *
     * @param {'ok'|'failed'|'refused'} outcome ok = the account took it; refused = saving is paused (read-only answer); failed = not reached
     * @param {string} [kind] short machine word for a failure (never shown)
     */
    _reportSync(outcome, kind = 'failed') {
        this.lastSyncOutcome = outcome === 'failed' ? { outcome, kind } : { outcome };
        const status = this.app?.syncStatus;
        if (!status) return;
        try {
            if (outcome === 'ok') status.noteSuccess();
            else if (outcome === 'refused') status.noteRefused();
            else status.noteFailure(kind);
        } catch (_e) { /* the status line must never break a sync */ }
    }

    /** W5 (#2300): the Retry button. Forget the "already reconciled" and "paused, wait a while" marks, then reconcile again. */
    async retrySync() {
        this._userDataSynced = false;
        this._userDataReadOnlyAt = 0;
        await this.triggerUserDataSync();
    }

    /**
     * Note that the server answered a sync as READ-ONLY.
     *
     * ELI5: when an admin has paused saving on this site, the server still lets
     * a new device PULL the person's saved data down, but changes nothing and
     * sends no "synced up to here" mark. This remembers that it happened, so the
     * reconcile does not arm its deleting syncs, and does not retry on every
     * page change.
     *
     * @param {object} data decoded server response
     * @returns {boolean} true when the response was a read-only one
     */
    _noteReadOnly(data) {
        if (data?.readOnly !== true) return false;
        this._readOnlyThisRun = true;
        return true;
    }

    /**
     * Tell the user once per session that their collection exceeds the server
     * cap, so the overflow lives on this device only.
     *
     * Fired inside syncSetlists()/syncFavorites() rather than at each call
     * site: there are four callers between them (reconcile, per-edit push,
     * offline drain, share) and a warning wired into only some of them is a
     * warning the user may never see. Throttled by an instance flag so a
     * flurry of edits doesn't produce a flurry of toasts.
     *
     * @param {object} data      Decoded server response ({truncated, cap}).
     * @param {string} flagName  Instance property used as the once-per-session latch.
     * @param {string} noun      Plural user-facing noun for the copy.
     */
    _warnTruncated(data, flagName, noun) {
        if (data?.truncated !== true || this[flagName]) return;
        this[flagName] = true;
        const cap = Number(data.cap) || 0;
        this.app.showToast?.(
            `You have more than ${cap} ${noun} — only ${cap} sync to your account; `
            + `the rest stay on this device.`,
            'warning',
            6000
        );
    }

    /**
     * Absorb a syncSetlists() result: merge the server's list into local state,
     * THEN advance the watermark. Order matters — see _setSyncedAt().
     *
     * The union puts the CURRENT local cache (re-read here, after the network
     * round-trip) on top, so an edit made during the request window survives
     * instead of being clobbered by the write-back.
     *
     * @param {?object} res Result from syncSetlists(), or null.
     * @returns {boolean} true if a result was absorbed.
     */
    _absorbSetlistSync(res) {
        if (!res || !Array.isArray(res.setlists) || !this.app.setList) return false;
        /* The reply belongs to whoever ASKED. If someone else is signed in now (a fast
           account switch while the request was in flight), drop it entirely. */
        if (!this._replyIsStillForRequester(res.uid)) return false;
        /* #1661 — PRUNE BEFORE UNION, and the order is load-bearing. The union
           lets the CURRENT local copy win for a shared id (it may carry an
           in-flight edit), so a set list another device deleted would survive
           its own tombstone if it were still in the local array at union time.
           Pruning first removes it from BOTH sides of the merge. */
        const pruned = this.app.setList.applyTombstones(
            this.app.setList.getAll(),
            res.tombstones
        );
        /* #1675 — SERVER WINS FOR CONFLICTED IDS. The union below puts the local
           copy on top (correct for an in-flight edit) — but a row the server
           REFUSED to overwrite (edited on another device since our watermark)
           would then be resurrected locally from our stale copy and re-pushed
           into a permanent conflict loop. So drop those ids from the local side
           first; the union then takes the authoritative server row. BELT (§A.7):
           only drop a local row when the server response actually carries a
           replacement for that id — a conflict entry with no matching row would
           otherwise delete the local copy leaving nothing. */
        const serverIds = new Set(res.setlists.map((s) => s && s.id).filter(Boolean));
        /* #2300 W6 — a clash entry may now say WHO won (`resolution`):
           'device' means OUR copy was accepted (the server's merged list
           already carries it), so the local copy must stay on top of the
           union exactly like any other in-flight edit — dropping it would
           throw away an edit made during the request window. Only entries
           where the ACCOUNT copy was kept (resolution 'account', or no
           resolution from an older server) are dropped from the local side. */
        const conflictEntries = (Array.isArray(res.conflicts) ? res.conflicts : [])
            .filter((c) => c && c.id);
        const conflictIds = new Set(
            conflictEntries
                .filter((c) => c.resolution !== 'device')
                .map((c) => c.id)
                .filter((id) => serverIds.has(id))
        );
        const localSide = conflictIds.size
            ? pruned.filter((l) => l && !conflictIds.has(l.id))
            : pruned;
        const final = this._unionSetlists(localSide, res.setlists);
        this.app.setList.saveAll(final, { sync: false });
        /* The account took this request, so the edits it covered are no longer "unsent". NOT for a read-only
           (paused-site) reply, which changed nothing there. */
        if (res.readOnly !== true) this.app.setList.clearUnsent?.(res.unsentStamp);
        this._setSyncedAt(STORAGE_SETLISTS_SYNCED_AT, res.syncedAt);
        /* A7: the device's set lists now mirror the REQUESTER's account (not whoever is
           signed in now: the check above makes those the same person, and recording
           the requester keeps it right even if that check is ever loosened). */
        recordDataOwner(localStorage, res.uid ?? this.getUser()?.id);

        /* One toast per absorb (not per row). #2300 W6 (D-036): on a server
           that keeps earlier versions, every clash entry carries `resolution`
           and the losing copy was SAVED — so the message points at "Earlier
           versions" instead of saying the change was lost. The older wording
           below survives only for an older server / un-migrated install,
           where nothing was saved and the old sentence is still the truth. */
        const resolvedClashes = conflictEntries.filter((c) => typeof c.resolution === 'string');
        if (resolvedClashes.length) {
            this.app.showToast?.(
                'This list was also changed on another device. '
                + 'The newest version was kept. See earlier versions.',
                'warning',
                8000
            );
        } else if (conflictIds.size) {
            const names = res.setlists
                .filter((s) => s && conflictIds.has(s.id) && s.name)
                .map((s) => s.name);
            const one = names.length === 1;
            const label = one ? `“${names[0]}”` : `${conflictIds.size} set lists`;
            this.app.showToast?.(
                `${label} ${one ? 'was' : 'were'} updated on another device — showing the newer version. `
                + `Your last change ${one ? 'to it' : 'to them'} was not applied.`,
                'warning',
                8000
            );
        }
        return true;
    }

    /**
     * Absorb a syncFavorites() result: merge into local state, THEN advance the
     * watermark. Same ordering invariant as _absorbSetlistSync().
     *
     * @param {?object} res Result from syncFavorites(), or null.
     * @returns {boolean} true if a result was absorbed.
     */
    _absorbFavoritesSync(res) {
        if (!res || !Array.isArray(res.favorites) || !this.app.favorites) return false;
        if (!this._replyIsStillForRequester(res.uid)) return false; /* fast account switch: drop it */
        /* PR 2a (2a-4): DROP what was removed on another device BEFORE merging. The merge lets the
           local copy win for a shared id, so a favourite another device removed would otherwise
           survive its own delete marker. An id still WAITING in "added" is never dropped: the person
           added it on purpose after that removal, and the next sync will say so. */
        const fav = this.app.favorites;
        const waitingAdds = new Set(fav.getPendingAdds?.() ?? []);
        const dead = new Set(
            (Array.isArray(res.tombstones) ? res.tombstones : [])
                .map((t) => (t && typeof t.id === 'string') ? t.id : null)
                .filter((id) => id && !waitingAdds.has(id))
        );
        const localList = dead.size ? fav.getAll().filter((f) => f && !dead.has(f.id)) : fav.getAll();
        /* A removal still WAITING to be sent (made while this request was in flight, or after it) is
           newer than anything this reply says: the server's copy of that favourite is stale, so it
           must not come back. */
        const waitingDeletes = new Set(fav.getPendingDeletes?.() ?? []);
        let serverList = dead.size ? res.favorites.filter((f) => f && !dead.has(f.id)) : res.favorites;
        if (waitingDeletes.size) serverList = serverList.filter((f) => f && !waitingDeletes.has(f.id));
        fav.saveAll(this._mergeFavorites(localList, serverList), { sync: false });
        /* Forget the ids this request carried, and only those. NOT on a read-only (paused-site)
           reply: the server changed nothing, so the person's removals still have to be sent. */
        if (!res.readOnly) { fav.clearPendingSent?.(res.sent); fav.clearUnsent?.(res.unsentStamp); }
        this._setSyncedAt(STORAGE_FAVORITES_SYNCED_AT, res.syncedAt);
        /* A7: the device's favourites now mirror the REQUESTER's account. */
        recordDataOwner(localStorage, res.uid ?? this.getUser()?.id);
        return true;
    }

    /* =====================================================================
     * SETLIST SYNC
     * ===================================================================== */

    /**
     * Sync local setlists with the server.
     * Sends all local setlists, receives the merged result.
     *
     * @param {Array}  localSetlists Array of local setlist objects
     * @param {string} [mode='replace'] 'replace' (authoritative — per-edit
     *   auto-sync; deletions propagate) or 'merge' (union — first-login
     *   backfill; never deletes). See the server contract in api.php.
     * @returns {Promise<{setlists: Array, syncedAt: ?string, truncated: boolean}|null>}
     *   The server's merged result plus the #1649 sync metadata, or null on
     *   failure/queued. NOTE: this used to resolve to a BARE ARRAY — callers
     *   must now read `.setlists` and hand the whole object to
     *   _absorbSetlistSync() so the watermark advances with the data.
     */
    async syncSetlists(localSetlists, mode = 'replace') {
        if (!this.isLoggedIn()) return null;
        if (this.mergeAskOpen()) return null;   /* #2300 W8: nothing is sent while "add this device's items?" is unanswered */
        /* Who is asking: captured BEFORE the request, handed back on the result so the
           absorb step can tell if somebody else signed in while it was in flight. */
        const uid = this.getUser()?.id;
        /* PR 2c review: which "unsent edits" mark this request covers. Read in the same synchronous run as the caller
           read the lists (no await in between), so an edit made while the request is in the air changes the mark and
           is NOT treated as sent (see unsent-edits.js). */
        const unsentStamp = this.app.setList?.getUnsentStamp?.() ?? null;

        /* Offline → mark a pending sync in the queue. bindOfflineDrains()
           replays with the LATEST local state when connectivity returns,
           so the merge reflects every edit made while offline (#338). */
        if (!navigator.onLine) {
            try { await offlineQueue.enqueue('setlists-sync', { ts: Date.now() }); } catch (_e) {}
            return null;
        }

        /* #1661 — the explicit deletions this device is announcing. Captured
           BEFORE the request so the exact list can be cleared afterwards: a
           deletion made while the request is in flight must stay queued. */
        const deleted = this.app.setList?.getPendingDeletes?.() ?? [];

        try {
            const res = await apiFetch(`${this.app.config.apiUrl}?action=user_setlists_sync`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...this.authHeaders(),
                },
                body: JSON.stringify({
                    /* #2300 W6 — the device-local `editedAt` stamp (a wall-clock
                       ms epoch) is STRIPPED and replaced with `ageSeconds`:
                       "I edited this N seconds ago". The server subtracts the
                       age from its OWN clock to decide which change is newest
                       on a clash, so a wrong device clock can never make an
                       edit look newer (a negative age is clamped to 0 on both
                       sides). Lists with no stamp are sent as before, and the
                       server keeps today's answer for them. */
                    setlists: (Array.isArray(localSetlists) ? localSetlists : []).map((l) => {
                        if (!l || typeof l !== 'object') return l;
                        const { editedAt, ...rest } = l;
                        return Number.isFinite(editedAt)
                            ? { ...rest, ageSeconds: Math.max(0, Math.round((Date.now() - editedAt) / 1000)) }
                            : rest;
                    }),
                    mode,
                    /* #1649 — the watermark from our last ABSORBED sync. The
                       server will not delete rows written after it, so a stale
                       cache here can no longer wipe another device's additions.
                       Omitted entirely when we've never synced, which the
                       server reads as "legacy client, absence-only deletion". */
                    ...(this._syncedAt(STORAGE_SETLISTS_SYNCED_AT)
                        ? { since: this._syncedAt(STORAGE_SETLISTS_SYNCED_AT) }
                        : {}),
                    /* #1661 — sent UNCONDITIONALLY, empty array included. Its
                       PRESENCE is what tells the server this client states its
                       deletions explicitly, so absence-based deletion is
                       retired for us. Sending it only when non-empty would
                       silently flip us back to the legacy inference on every
                       sync that happened not to delete anything — which is the
                       bug, not a saving. */
                    deleted,
                }),
            });

            if (!res.ok) {
                if (res.status === 401) this.clearCredentials();
                /* W5 (#2300): a 409 is "saving is paused" and the API client reports that itself (EVT_ACCOUNT_WRITES_OFF). */
                if (res.status !== 409) this._reportSync('failed', 'http_' + res.status);
                /* #1661/#1662 — 413: the payload was refused whole; nothing on
                   the server changed, so the local cache is intact and the user
                   must be told (unlike the silent truncation this replaced,
                   there is no partial success to mistake for one). Branch on the
                   machine-readable `reason`, NEVER the prose (rule #35): a
                   too_many_songs refusal names the offending list and its cap;
                   anything else (body_too_large / too_many_slots / a non-JSON
                   body) keeps the generic "too large" message. Latched once per
                   session either way, so a wedged auto-sync can't storm toasts. */
                if (res.status === 413 && !this._setlistTooLargeWarned) {
                    this._setlistTooLargeWarned = true;
                    let body = null;
                    try { body = await res.json(); } catch (_e) { /* non-JSON 413 → generic below */ }
                    if (body && body.reason === 'too_many_songs') {
                        const max = Number(body.maxSongs) || null;
                        /* Resolve the list's name from the local cache by the
                           id the server echoed — the response carries no name
                           (it changed nothing), and naming the list is what
                           makes the message actionable. */
                        const local = this.app.setList?.getAll?.() || [];
                        const match = Array.isArray(local)
                            ? local.find((l) => l && l.id === body.setlistId)
                            : null;
                        const named = match && match.name;
                        this.app.showToast?.(
                            (named
                                ? `The set list “${named}” has too many songs`
                                : 'One of your set lists has too many songs')
                            + (max ? ` (limit ${max}).` : '.')
                            + ' Nothing was changed — remove some songs and sync again.',
                            'danger',
                            8000
                        );
                    } else {
                        this.app.showToast?.(
                            'Your set lists are too large to sync in one request. Nothing was changed — '
                            + 'try removing a very large set list.',
                            'danger',
                            8000
                        );
                    }
                }
                return null;
            }

            const data = await res.json();
            if (!Array.isArray(data.setlists)) { this._reportSync('failed', 'bad_answer'); return null; }

            /* #1661 — the server accepted these deletions (they are now
               permanent tombstones), so stop announcing them. Only the ids
               actually sent are cleared. */
            /* NOT on a read-only (paused-site) reply: the server changed nothing, so the deletions still have to be sent
               (PR 2c review; favourites already worked this way). */
            if (deleted.length > 0 && data.readOnly !== true) this.app.setList?.clearPendingDeletes?.(deleted);

            /* Warn ONCE per session that the tail of the collection is
               device-only. Fired here rather than at each call site so every
               caller — reconcile, per-edit push, offline drain, share —
               is covered by one piece of code (#1649). Retained although the
               setlists cap is gone (#1661, `truncated` is now always false)
               because favourites and custom tags still cap. */
            this._warnTruncated(data, '_setlistCapWarned', 'set lists');
            this._reportSync(data.readOnly === true ? 'refused' : 'ok');

            return {
                setlists: data.setlists,
                syncedAt: typeof data.syncedAt === 'string' ? data.syncedAt : null,
                truncated: data.truncated === true,
                /* #1661 — deletions from other devices (and lazily-converted
                   expiries) for _absorbSetlistSync() to prune locally. */
                tombstones: Array.isArray(data.tombstones) ? data.tombstones : [],
                /* #1675 — per-row overwrite refusals for _absorbSetlistSync() to
                   take the server copy of (and toast). [] when none. */
                conflicts: Array.isArray(data.conflicts) ? data.conflicts : [],
                /* A paused site answered as a read-only pull (see _noteReadOnly). */
                readOnly: this._noteReadOnly(data),
                unsentStamp,
                uid,
            };
        } catch (err) {
            /* Network error mid-fetch — queue a sync marker so it runs
               again once we're online. TypeError is the usual fetch
               offline signal. */
            this._reportSync('failed', err instanceof TypeError ? 'network' : 'error');
            if (err instanceof TypeError) {
                try { await offlineQueue.enqueue('setlists-sync', { ts: Date.now() }); } catch (_e) {}
            }
            return null;
        }
    }

    /**
     * Sync favourites with the server. Same offline semantics as
     * syncSetlists — marks a pending sync via offlineQueue and
     * bindOfflineDrains replays with the latest localStorage state
     * when connectivity returns (#338).
     *
     * @param {Array<{id:string,tags:string[]}>|string[]} localFavorites
     *   Favourite objects (preferred, carries per-song tags) or legacy bare
     *   "CP-0001"-style ids — the server accepts both.
     * @param {string} [mode='replace'] 'replace' (authoritative — per-edit;
     *   removals + tag edits propagate) or 'merge' (first-login backfill).
     * @returns {Promise<{favorites: Array<{id:string,tags:string[]}>, syncedAt: ?string, truncated: boolean}|null>}
     *   The server's merged list plus the #1649 sync metadata, or null on
     *   failure/queued. NOTE: this used to resolve to a BARE ARRAY — callers
     *   must now read `.favorites` and hand the whole object to
     *   _absorbFavoritesSync() so the watermark advances with the data.
     */
    async syncFavorites(localFavorites, mode = 'replace') {
        if (!this.isLoggedIn()) return null;
        if (this.mergeAskOpen()) return null;   /* #2300 W8: nothing is sent while "add this device's items?" is unanswered */
        const uid = this.getUser()?.id; /* who is asking; see syncSetlists() */

        if (!navigator.onLine) {
            try { await offlineQueue.enqueue('favorites-sync', { ts: Date.now() }); } catch (_e) {}
            return null;
        }

        /* PR 2a (2a-4): ALWAYS send both lists, even empty. The server tells a protocol-2 client by
           the presence of the `deleted` key, so a quiet sync must still carry it. An id in both
           lists is sent as "added" only (adding wins, as it does on the server). */
        const sentAdded = this.app.favorites?.getPendingAdds?.() ?? [];
        const addedSet = new Set(sentAdded);
        const sentDeleted = (this.app.favorites?.getPendingDeletes?.() ?? []).filter((id) => !addedSet.has(id));
        const unsentStamp = this.app.favorites?.getUnsentStamp?.() ?? null;   /* PR 2c review: see syncSetlists() */

        try {
            const res = await apiFetch(`${this.app.config.apiUrl}?action=favorites_sync`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...this.authHeaders(),
                },
                body: JSON.stringify({
                    favorites: localFavorites,
                    mode,
                    /* #1649 — see syncSetlists() for why. */
                    ...(this._syncedAt(STORAGE_FAVORITES_SYNCED_AT)
                        ? { since: this._syncedAt(STORAGE_FAVORITES_SYNCED_AT) }
                        : {}),
                    deleted: sentDeleted,
                    added: sentAdded,
                }),
            });

            if (!res.ok) {
                if (res.status === 401) this.clearCredentials();
                if (res.status !== 409) this._reportSync('failed', 'http_' + res.status);   /* 409 = paused: reported by the API client */
                return null;
            }

            const data = await res.json();
            if (!Array.isArray(data.favorites)) { this._reportSync('failed', 'bad_answer'); return null; }

            this._warnTruncated(data, '_favCapWarned', 'favourites');
            this._reportSync(data.readOnly === true ? 'refused' : 'ok');

            return {
                favorites: data.favorites,
                syncedAt: typeof data.syncedAt === 'string' ? data.syncedAt : null,
                truncated: data.truncated === true,
                readOnly: this._noteReadOnly(data),
                /* PR 2a: removals made on other devices, and what THIS request carried (so the absorb
                   step clears exactly those ids). Absent from an older or switched-off server. */
                tombstones: Array.isArray(data.tombstones) ? data.tombstones : [],
                sent: { added: sentAdded, deleted: sentDeleted },
                unsentStamp,
                uid,
            };
        } catch (err) {
            this._reportSync('failed', err instanceof TypeError ? 'network' : 'error');
            if (err instanceof TypeError) {
                try { await offlineQueue.enqueue('favorites-sync', { ts: Date.now() }); } catch (_e) {}
            }
            return null;
        }
    }

    /**
     * Sync the per-user custom-tag pool (WS-G #1019). Same offline /
     * mode semantics as syncFavorites; queues under its own 'custom-tags-sync'
     * type so it drains independently on reconnect.
     *
     * @param {string[]} localTags
     * @param {string}   [mode='replace']
     * @returns {Promise<string[]|null>} Merged tag list, or null on failure/queued.
     */
    async syncCustomTags(localTags, mode = 'replace') {
        const r = await this.syncCustomTagsDetailed(localTags, mode);
        return r ? r.tags : null;
    }

    /**
     * The same request as syncCustomTags(), but the answer also says whether the site was paused (read-only) and which
     * "unsent edits" mark the request covers, so the caller can tell "the account took it" from "nothing was changed".
     *
     * @returns {Promise<{tags: string[], readOnly: boolean, unsentStamp: ?string, uid: *}|null>}
     */
    async syncCustomTagsDetailed(localTags, mode = 'replace') {
        if (!this.isLoggedIn()) return null;
        if (this.mergeAskOpen()) return null;   /* #2300 W8: nothing is sent while "add this device's items?" is unanswered */
        const uid = this.getUser()?.id;
        const unsentStamp = this.app.favorites?.getTagsUnsentStamp?.() ?? null;   /* PR 2c review: see syncSetlists() */

        if (!navigator.onLine) {
            try { await offlineQueue.enqueue('custom-tags-sync', { ts: Date.now() }); } catch (_e) {}
            return null;
        }

        try {
            const res = await apiFetch(`${this.app.config.apiUrl}?action=custom_tags_sync`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...this.authHeaders(),
                },
                body: JSON.stringify({ tags: localTags, mode }),
            });

            if (!res.ok) {
                if (res.status === 401) this.clearCredentials();
                if (res.status !== 409) this._reportSync('failed', 'http_' + res.status);   /* 409 = paused: reported by the API client */
                return null;
            }

            const data = await res.json();
            const readOnly = this._noteReadOnly(data);
            if (!Array.isArray(data.tags)) { this._reportSync('failed', 'bad_answer'); return null; }
            this._reportSync(readOnly ? 'refused' : 'ok');
            return { tags: data.tags, readOnly, unsentStamp, uid };
        } catch (err) {
            this._reportSync('failed', err instanceof TypeError ? 'network' : 'error');
            if (err instanceof TypeError) {
                try { await offlineQueue.enqueue('custom-tags-sync', { ts: Date.now() }); } catch (_e) {}
            }
            return null;
        }
    }

    /**
     * Take in a custom-tag reply: the tags are only ever ADDED (there is no removal), so the local pool becomes the
     * union of what the server says and what is here NOW (a tag typed while the request was in the air is not lost, and
     * a paused site's stored list never overwrites a tag the account has not seen). The "unsent" mark comes down only
     * for a reply that was not read-only.
     *
     * @param {?object} res from syncCustomTagsDetailed()
     * @returns {boolean} true when the reply was taken in
     */
    _absorbCustomTagsSync(res) {
        if (!res || !Array.isArray(res.tags) || !this.app.favorites) return false;
        if (!this._replyIsStillForRequester(res.uid)) return false;
        const fav = this.app.favorites;
        fav.saveCustomTags([...new Set([...res.tags, ...fav.getCustomTags()])]);
        if (res.readOnly !== true) fav.clearTagsUnsent?.(res.unsentStamp);
        return true;
    }

    /**
     * Wire the offline queue to auto-replay setlist + favourite syncs
     * when connectivity returns. The page registered a Background Sync
     * tag on enqueue; the service worker echoes a QUEUE_DRAIN message
     * here, and `drainLatest` pushes the CURRENT local state rather
     * than the stale payload that was queued at failure time (#338).
     *
     * Called once from the module init; safe to call again on login
     * since the queue triggers are idempotent.
     */
    bindOfflineDrains() {
        if (this._offlineDrainsBound) return;
        this._offlineDrainsBound = true;

        offlineQueue.bindAutoDrainLatest('setlists-sync', async () => {
            if (!this.isLoggedIn() || !this.app.setList) return false;
            /* Don't replay a (possibly cross-session-persisted) replace until
               this session's merge reconcile has hydrated the cache — else the
               drain could push a pre-reconcile list and wipe the server
               (review #1). Keep the marker queued; the post-reconcile flush
               already pushes the latest state. */
            if (!this.app.setList._syncReady) return false;
            /* Replay offline edits authoritatively (deletions included). */
            const res = await this.syncSetlists(this.app.setList.getAll(), 'replace');
            /* #1649 — was `saveAll(merged, {sync:false})`, which OVERWROTE the
               local cache with the server's list. When the server had silently
               truncated that list, the drain then destroyed the local copy too
               and the loss became total. _absorbSetlistSync() unions instead,
               so local-only entries survive, and it advances the watermark
               only because it really did keep the data. */
            if (this._absorbSetlistSync(res)) {
                const n = this.app.setList.getAll().length;
                this.app.showToast?.(`Synced ${n} setlist${n === 1 ? '' : 's'}`, 'success', 2000);
                return true;
            }
            return false;
        });

        offlineQueue.bindAutoDrainLatest('favorites-sync', async () => {
            if (!this.isLoggedIn() || !this.app.favorites) return false;
            if (!this.app.favorites._syncReady) return false; /* see setlists drain (review #1) */
            const local = this.app.favorites.getAll() || [];
            const payload = local.map(f => ({ id: f.id, tags: f.tags || [] }));
            const res = await this.syncFavorites(payload, 'replace');
            /* #1649 — see the setlists drain above; the absorb helper merges
               rather than overwrites and owns the watermark advance. */
            return this._absorbFavoritesSync(res);
        });

        offlineQueue.bindAutoDrainLatest('custom-tags-sync', async () => {
            if (!this.isLoggedIn() || !this.app.favorites) return false;
            /* MERGE, not replace: custom tags are add-only today (no removal
               UI), so union is correct and needs no _syncReady gate — it can
               never wipe another device's tags (review #4). */
            return this._absorbCustomTagsSync(await this.syncCustomTagsDetailed(this.app.favorites.getCustomTags(), 'merge'));
        });

        /* First sign-in of the session (email login, magic link, OR a
           cross-subdomain bridged token that never went through
           _onLoginSuccess) → one-time DB-first backfill of every user-data
           store. The router re-dispatches EVT_AUTH_CHANGED on each page
           load with the current state, so the first loggedIn one fires this;
           the per-session guard inside triggerUserDataSync makes repeats a
           no-op. */
        document.addEventListener(EVT_AUTH_CHANGED, (e) => {
            if (e?.detail?.loggedIn) this.triggerUserDataSync();
        });

        /* On reconnect, re-run the reconcile so a session that began OFFLINE
           (the merges returned null → _syncReady never armed) un-blocks
           promptly instead of waiting for the next SPA navigation. Idempotent
           + guarded by _userDataSynced/_userDataSyncing (review: offline
           first-login deferral). */
        window.addEventListener('online', () => this.triggerUserDataSync());

        /* #1649 — re-reconcile after a long background sleep.
         *
         * ELI5: if the app has been sitting in a background tab for hours,
         * what it thinks you own may be badly out of date — so when you come
         * back, check with the server before pushing anything.
         *
         * The once-per-session latch (_userDataSynced) assumes a "session" is
         * short. On a PWA it isn't: the tab is backgrounded, not closed, and
         * can be resumed days later. Meanwhile the user may have added set
         * lists on their phone. The stale tab's first edit fires an
         * authoritative 'replace' built from a days-old cache — and while the
         * server-side `since` watermark now stops that deleting the newer
         * rows, the RIGHT behaviour is to pull them in rather than merely
         * avoid destroying them.
         *
         * So: on becoming visible more than 30 minutes after the last
         * successful reconcile, clear the latch and reconcile again (MERGE —
         * additive, never deletes). _syncReady is deliberately NOT disarmed:
         * that flag exists to block 'replace' until a reconcile has EVER run,
         * and re-arming it here would silently drop a legitimate edit made in
         * the window before the new reconcile lands. */
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState !== 'visible') return;
            if (!this._userDataSynced) return;   /* not latched — nothing to refresh */
            const RESYNC_AFTER_MS = 30 * 60 * 1000;
            if (Date.now() - (this._userDataSyncedAt || 0) <= RESYNC_AFTER_MS) return;
            this._userDataSynced = false;
            this.triggerUserDataSync();
        });
    }

    /**
     * Union a local favourites array (rich objects with title/songbook/
     * number/addedAt) with the server's {id, tags} list for a first-login
     * MERGE reconcile. Both sides are kept: server-listed favourites take
     * local metadata where available, and any LOCAL-ONLY favourite (e.g.
     * added during the reconcile window, not yet on the server) is appended
     * so it isn't lost (review #3). Tags are the UNION of both sides so
     * neither device's tags are dropped (review #3 / #7).
     *
     * @param {Array} local   Current local favourite objects
     * @param {Array<{id:string,tags:string[]}>} server  Server list
     * @returns {Array} Rebuilt favourite objects
     */
    _mergeFavorites(local, server) {
        const byIdLocal = new Map((local || []).map(f => [f.id, f]));
        const seen = new Set();
        const result = (server || []).map(s => {
            seen.add(s.id);
            const l = byIdLocal.get(s.id);
            const tags = [...new Set([
                ...(Array.isArray(s.tags) ? s.tags : []),
                ...((l && Array.isArray(l.tags)) ? l.tags : []),
            ])];
            return {
                id:       s.id,
                title:    l?.title || '',
                songbook: l?.songbook || '',
                number:   l?.number || 0,
                tags,
                addedAt:  l?.addedAt || new Date().toISOString(),
            };
        });
        /* Local-only favourites the server doesn't know yet (in-flight adds). */
        for (const l of (local || [])) {
            if (!l || !l.id || seen.has(l.id)) continue;
            result.push({
                id:       l.id,
                title:    l.title || '',
                songbook: l.songbook || '',
                number:   l.number || 0,
                tags:     Array.isArray(l.tags) ? l.tags : [],
                addedAt:  l.addedAt || new Date().toISOString(),
            });
        }
        return result;
    }

    /**
     * Fetch all setlists from the server (read-only, no merge).
     * @returns {Promise<Array|null>}
     */
    async fetchSetlists() {
        if (!this.isLoggedIn()) return null;

        try {
            const res = await apiFetch(`${this.app.config.apiUrl}?action=user_setlists`, {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    ...this.authHeaders(),
                },
            });

            if (!res.ok) return null;
            const data = await res.json();
            return data.setlists || null;
        } catch {
            return null;
        }
    }

    /**
     * Update the signed-in user's display name and email.
     * Changing the email address also needs the current password (#2300): pass `currentPassword`.
     * The caller branches on `reason` (the server's machine word), never on the error sentence.
     * @param {{ displayName: string, email: string, currentPassword?: string }} fields
     * @returns {Promise<{ success: boolean, user?: object, error?: string, reason?: string, emailChanged?: boolean }>}
     */
    async updateProfile({ displayName, email, currentPassword }) {
        if (!this.isLoggedIn()) return { success: false, error: 'Not signed in.' };
        try {
            const res = await apiFetch(`${this.app.config.apiUrl}?action=auth_update_profile`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...this.authHeaders(),
                },
                body: JSON.stringify({
                    display_name: displayName, email,
                    ...(currentPassword ? { password: currentPassword } : {}),
                }),
            });
            const data = await res.json();
            if (!res.ok) return { success: false, error: data.error || 'Could not save profile.', reason: data.reason };

            /* Update the cached user so the header + account card re-render
               immediately with the new display name. */
            if (data.user) {
                localStorage.setItem(STORAGE_AUTH_USER, JSON.stringify(data.user));
                this._broadcastAuthChanged();
            }
            return { success: true, user: data.user, emailChanged: data.email_changed === true };
        } catch {
            return { success: false, error: 'Network error. Please try again.' };
        }
    }

    /**
     * Change the signed-in user's username. Requires the current
     * password as a confirmation step. Updates the cached user on
     * success so the header re-renders the new handle.
     *
     * @param {{ newUsername: string, currentPassword: string }} fields
     * @returns {Promise<{ success: boolean, user?: object, error?: string }>}
     */
    async changeUsername({ newUsername, currentPassword }) {
        if (!this.isLoggedIn()) return { success: false, error: 'Not signed in.' };
        try {
            const res = await apiFetch(`${this.app.config.apiUrl}?action=auth_change_username`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...this.authHeaders(),
                },
                body: JSON.stringify({
                    new_username: newUsername,
                    current_password: currentPassword,
                }),
            });
            const data = await res.json();
            if (!res.ok) return { success: false, error: data.error || 'Could not change username.' };

            if (data.user) {
                localStorage.setItem(STORAGE_AUTH_USER, JSON.stringify(data.user));
                this._broadcastAuthChanged();
            }
            return { success: true, user: data.user };
        } catch {
            return { success: false, error: 'Network error. Please try again.' };
        }
    }

    /**
     * Change the signed-in user's password.
     * @param {{ currentPassword: string, newPassword: string }} fields
     * @returns {Promise<{ success: boolean, error?: string }>}
     */
    async changePassword({ currentPassword, newPassword }) {
        if (!this.isLoggedIn()) return { success: false, error: 'Not signed in.' };
        try {
            const res = await apiFetch(`${this.app.config.apiUrl}?action=auth_change_password`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...this.authHeaders(),
                },
                body: JSON.stringify({
                    current_password: currentPassword,
                    new_password: newPassword,
                }),
            });
            const data = await res.json();
            if (!res.ok) return { success: false, error: data.error || 'Could not change password.' };
            return { success: true };
        } catch {
            return { success: false, error: 'Network error. Please try again.' };
        }
    }

    /* =====================================================================
     * EMAIL-LINK URL PARAMS (#898 follow-up)
     * The transactional emails carry click-throughs of the form
     *   /login?token=<48hex>          (magic-link sign-in)
     *   /login?reset_token=<48hex>    (forgot-password reset)
     *   /login?verify_token=<48hex>   (post-signup verification)
     * Without a client-side handler these links just land on the home
     * page and the user has to copy/paste manually. This consumer
     * detects each variant on boot, dispatches the matching API call,
     * surfaces a result toast, and strips the param from the URL via
     * history.replaceState so a refresh won't re-fire it.
     * ===================================================================== */

    /**
     * Inspect the current URL, act on any auth-link query param, and
     * scrub it from the address bar. Best-effort — silent on no match,
     * never throws so a malformed URL can't take the page down.
     */
    async _consumeAuthUrlParams() {
        let params;
        try {
            params = new URL(window.location.href).searchParams;
        } catch (_e) {
            return;
        }
        const magicToken  = (params.get('token')         || '').trim();
        /* The emailed link carries the secret in the query string; a link made by an administrator carries it after "#" (see reset-link.js). */
        const resetToken  = (params.get(AUTH_RESET_PARAM) || pendingHashResetToken || '').trim();
        pendingHashResetToken = '';
        const verifyToken = (params.get('verify_token')  || '').trim();
        if (!magicToken && !resetToken && !verifyToken) return;

        /* Drop the consumed param(s) from the address bar before any
           network call so a back-button or refresh doesn't replay it
           (single-use tokens would already be Used by then; keeping
           the param visible would only cause a confusing
           "invalid token" toast on the second hit). */
        const stripped = new URL(window.location.href);
        ['token', AUTH_RESET_PARAM, 'verify_token'].forEach(p => stripped.searchParams.delete(p));
        try {
            window.history.replaceState({}, '', stripped.toString());
        } catch (_e) { /* ignore — replaceState is fine on https origins */ }

        if (verifyToken) {
            await this._handleVerifyEmailToken(verifyToken);
            return;
        }
        if (resetToken) {
            this._handleResetTokenLink(resetToken);
            return;
        }
        if (magicToken) {
            await this._handleMagicLinkToken(magicToken);
            return;
        }
    }

    async _handleVerifyEmailToken(token) {
        try {
            const r = await apiFetch(
                `${this.app.config.apiUrl}?action=auth_verify_email&token=${encodeURIComponent(token)}`,
                { method: 'GET', headers: { 'X-Requested-With': 'XMLHttpRequest' } }
            );
            const data = await r.json().catch(() => ({}));
            if (r.ok && data.ok) {
                this.app.showToast?.('Email address verified. Thanks!', 'success', 4000);
            } else {
                this.app.showToast?.(
                    data.error || 'Verification link is invalid or has expired.',
                    'warning', 5000
                );
            }
        } catch {
            this.app.showToast?.('Could not verify email — network error.', 'warning', 4000);
        }
    }

    async _handleMagicLinkToken(token) {
        try {
            const r = await apiFetch(`${this.app.config.apiUrl}?action=auth_email_login_verify`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ token, ...WEB_DEVICE_DETAILS }),
            });
            const data = await r.json().catch(() => ({}));
            if (r.ok && data.token && data.user) {
                this.saveCredentials(data.token, data.user);
                this._welcomeBackIfDeletionCancelled(data);
                this._updateHeaderState();
                this.app.setList?.renderSyncBar();
                this.app.showToast?.('Signed in! Syncing setlists...', 'success', 3000);
                this.triggerSetlistSync();
            } else {
                this.app.showToast?.(
                    data.error || 'Sign-in link is invalid or has expired. Please request a new one.',
                    'warning', 5000
                );
            }
        } catch {
            this.app.showToast?.('Could not complete sign-in — network error.', 'warning', 4000);
        }
    }

    /**
     * The emailed reset link opens the "Choose a new password" screen of the sign-in window.
     * The token from the link is held in memory only; it is never shown or typed (#2300 W2).
     * @param {string} token
     */
    _handleResetTokenLink(token) {
        this.showAuthModal('reset', { resetToken: token });
    }

    /* =====================================================================
     * HEADER USER MENU — Toggle logged-in / logged-out state
     * ===================================================================== */

    /**
     * Initialise the header user dropdown menu.
     * Binds buttons and updates visibility based on auth state.
     * Call once on app init, and again after login/logout.
     */
    initUserMenu() {
        this._updateHeaderState();

        /* #2300 W3: the one-time "may your church help you back in?" question (only ever for a signed-in person with no email). */
        installResetHelpQuestion(this.app);

        /* #2300 W3: a help link pasted into a sign-in tab that is already open (only the part after "#" changes). */
        installResetHashListener(window, (token) => { this._handleResetTokenLink(token); });

        /* #898 follow-up — auto-consume any /login?{token,reset_token,
           verify_token}=... params landed via a transactional email.
           Fire-and-forget so the rest of the menu wires up regardless
           of whether the click-through has already been used. */
        this._consumeAuthUrlParams().catch(() => { /* non-fatal */ });

        /* Refresh cached user info + bump the server-side sliding expiry
           once per boot (#390). Fire-and-forget: never blocks the UI, and
           verify() itself keeps the token on network errors so an offline
           launch doesn't sign the user out. */
        if (this.isLoggedIn()) {
            this.verify().catch(() => { /* non-fatal */ });
        }

        /* Sign In button */
        document.getElementById('header-signin-btn')?.addEventListener('click', () => {
            this.showAuthModal('login');
        });

        /* Create Account button */
        document.getElementById('header-register-btn')?.addEventListener('click', () => {
            this.showAuthModal('register');
        });

        /* Sync Set Lists button */
        document.getElementById('header-sync-btn')?.addEventListener('click', async () => {
            this.app.showToast('Syncing set lists...', 'info', 2000);
            await this.triggerSetlistSync();
        });

        /* Sign Out button */
        document.getElementById('header-signout-btn')?.addEventListener('click', async () => {
            const r = await this.logout();
            if (!r.signedOut) return;   /* PR 2c-3: the person chose to stay signed in */
            this._updateHeaderState();
            /* Re-render setlist sync bar if on that page */
            this.app.setList?.renderSyncBar();
            this.app.showToast('Signed out', 'info', 2000);
        });
    }

    /**
     * Update the header dropdowns to reflect current auth state.
     *
     * The avatar menu holds only account items (always on when signed in).
     * Curator and Administration live on the iHymns (logo) dropdown and
     * are toggled per-entitlement; each section's label + divider collapse
     * with its items so users without the relevant rights see nothing.
     */
    _updateHeaderState() {
        const loggedIn = this.isLoggedIn();
        const user = this.getUser();
        const role = user?.role || null;

        /* Guest items (sign in / register) */
        ['header-user-guest', 'header-user-register-li'].forEach(id => {
            const el = document.getElementById(id);
            if (el) el.classList.toggle('d-none', loggedIn);
        });

        /* Always-on items for signed-in users (Account section) */
        [
            'header-user-name', 'header-user-role-li', 'header-user-divider',
            'header-user-settings-li', 'header-user-setlists-li', 'header-user-sync-li',
            'header-user-divider2', 'header-user-signout-li',
        ].forEach(id => {
            const el = document.getElementById(id);
            if (el) el.classList.toggle('d-none', !loggedIn);
        });

        /* Update user info text */
        if (loggedIn && user) {
            const nameEl = document.getElementById('header-user-display-name');
            const roleEl = document.getElementById('header-user-role-text');
            if (nameEl) nameEl.textContent = user.display_name || user.username || '';
            if (roleEl) roleEl.textContent = this._roleLabel(user.role || 'user');
        }

        /* Single "Manage" entry in the iHymns dropdown. Visible to any
           signed-in user holding at least one curator or administration
           entitlement; the landing page (/manage/) then reveals
           per-card links based on the same entitlements. */
        const manageEntitlements = [
            'edit_songs', 'review_song_requests', 'verify_songs',
            'view_admin_dashboard', 'view_users', 'manage_user_groups',
            'manage_organisations', 'manage_songbooks',
            'manage_entitlements', 'view_analytics',
            'run_db_install', 'drop_legacy_tables',
        ];
        /* D-135: a church's Service leader (or church admin) with the plain 'user' role has no entitlement
           above, but still needs the link to lead a service. The server says so in auth_me (`can_lead_services`,
           from userCanLeadServicesOf: the ONE lookup the pages and the API use). */
        const canManage = loggedIn && (manageEntitlements.some(
            ent => userHasEntitlement(ent, role)
        ) || user?.can_lead_services === true);
        /* Manage now sits in the Operations group with Statistics
           (no longer needs its own divider) per the dropdown reorder
           in #582. Only the <li> itself toggles. */
        const manageLi = document.getElementById('nav-manage-li');
        if (manageLi) manageLi.classList.toggle('d-none', !canManage);

        /* Update header user button (#581, #2300 W11): a signed-in person gets their avatar: an uploaded
           photo, an outside service they chose, or (the default) their initials on a colour. Signed-out
           visitors keep the generic person icon. The slot is always the same `#header-user-icon` element;
           we swap its tag so the styling on `.btn-header-icon` stays applied. Working out the picture is
           async (a scrambled email address is only made if an outside service was chosen), so we fire and
           forget; if it resolves while the person is still signed in, swap; otherwise do nothing. */
        const slot = document.getElementById('header-user-icon');
        if (!slot) return;
        if (loggedIn && user) {
            resolveAvatar(user, 64).then(av => {
                /* The person may have signed out by the time it resolves. */
                if (!this.isLoggedIn()) return;
                const current = document.getElementById('header-user-icon');
                if (!current) return;
                let el;
                if (av.url) {
                    if (current.tagName === 'IMG' && current.getAttribute('src') === av.url) return;
                    el = document.createElement('img');
                    el.src = av.url;
                    el.alt = '';
                    /* 24px to match the optical weight of the FA / BI glyphs in the adjacent header buttons (#646). */
                    el.width = 24;
                    el.height = 24;
                    el.className = 'rounded-circle header-user-avatar';
                    el.loading = 'lazy';
                    el.referrerPolicy = 'no-referrer';
                    /* A picture that cannot load falls back to the person's initials, never a broken image. */
                    el.onerror = () => {
                        el.onerror = null;
                        const f = this._initialsElement(av);
                        el.replaceWith(f);
                    };
                } else {
                    if (current.tagName === 'SPAN' && current.dataset.avatarKey === av.initials + av.colour) return;
                    el = this._initialsElement(av);
                }
                current.replaceWith(el);
            });
        } else if (slot.tagName !== 'I' || slot.classList.contains('header-user-avatar')) {
            /* Restore the generic icon for signed-out users. */
            const i = document.createElement('i');
            i.id = 'header-user-icon';
            i.className = 'fa-solid fa-user';
            i.setAttribute('aria-hidden', 'true');
            slot.replaceWith(i);
        }
    }

    /**
     * The header's initials circle: two capital letters on a colour, drawn here (nothing is requested
     * from anywhere). Decorative: the person's name is on the account menu beside it (#2300 W11).
     *
     * @param {{initials:string,colour:string}} av
     * @returns {HTMLSpanElement}
     */
    _initialsElement(av) {
        const span = document.createElement('span');
        span.id = 'header-user-icon';
        span.className = 'rounded-circle header-user-avatar d-inline-flex align-items-center justify-content-center text-white fw-semibold';
        span.dataset.avatarKey = av.initials + av.colour;
        span.setAttribute('aria-hidden', 'true');
        span.style.cssText = `width:24px;height:24px;background:${av.colour};font-size:10px;line-height:1;`;
        span.textContent = av.initials;
        return span;
    }

    /**
     * Human-readable label for a role.
     * @param {string} role
     * @returns {string}
     */
    _roleLabel(role) {
        const labels = {
            'global_admin': 'Global Admin',
            'admin': 'Admin',
            'editor': 'Curator / Editor',
            'user': 'User',
        };
        return labels[role] || role;
    }

    /* =====================================================================
     * PASSWORD RESET — Forgot password flow
     * ===================================================================== */

    /**
     * Request a password reset token.
     * @param {string} usernameOrEmail
     * @returns {Promise<{ success: boolean, message?: string, error?: string, status?: number }>}
     */
    async forgotPassword(usernameOrEmail) {
        try {
            const body = { username: usernameOrEmail };
            /* #947/#340 — see register() above; 'password_reset' is this
               form's key (see the mapping in captchaFormKeys() server-side). */
            if (this._captchaWidgets?.password_reset) {
                body[CAPTCHA_BODY_KEY] = this._captchaWidgets.password_reset.getToken();
            }
            const res = await apiFetch(`${this.app.config.apiUrl}?action=auth_forgot_password`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(body),
            });

            const data = await res.json();
            if (!res.ok) {
                if (isCaptchaRefusal(res.status, data)) this._captchaWidgets.password_reset.reset();
                return { success: false, error: data.error || 'Request failed.', status: res.status };
            }

            return { success: true, message: data.message };
        } catch {
            return { success: false, error: 'Network error. Please try again.' };
        }
    }

    /**
     * Reset password using a token.
     * @param {string} token
     * @param {string} newPassword
     * @returns {Promise<{ success: boolean, message?: string, error?: string, status?: number, reason?: string }>}
     */
    async resetPasswordWithToken(token, newPassword) {
        try {
            const res = await apiFetch(`${this.app.config.apiUrl}?action=auth_reset_password`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ token, password: newPassword }),
            });

            const data = await res.json();
            if (!res.ok) return { success: false, error: data.error || 'Reset failed.', status: res.status, reason: data.reason };

            return { success: true, message: data.message };
        } catch {
            return { success: false, error: 'Network error. Please try again.' };
        }
    }

    /**
     * Ask for an emailed sign-in code (the older "email me a code" way in). Moved here from the
     * sign-in window (#2300 W2) so every server call stays on this class.
     * @param {string} email
     * @returns {Promise<{ success: boolean, message?: string, error?: string, status?: number }>}
     */
    async requestEmailCode(email) {
        try {
            const body = { email };
            /* #947/#340: attach the solved token only when 'email_login' is gated (dormant otherwise). */
            if (this._captchaWidgets?.email_login) {
                body[CAPTCHA_BODY_KEY] = this._captchaWidgets.email_login.getToken();
            }
            const res = await apiFetch(`${this.app.config.apiUrl}?action=auth_email_login_request`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify(body),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok) {
                /* Branch on STATUS + the machine `reason` (rule #35), never the prose. */
                if (isCaptchaRefusal(res.status, data)) this._captchaWidgets.email_login.reset();
                return { success: false, error: data.error || 'Failed to send login code.', status: res.status };
            }
            return { success: true, message: data.message };
        } catch {
            return { success: false, error: 'Network error. Please try again.' };
        }
    }

    /**
     * Finish an emailed-code sign-in.
     * @param {string} email
     * @param {string} code  the 6 digits
     * @returns {Promise<{ success: boolean, data?: object, error?: string, status?: number }>}
     */
    async verifyEmailCode(email, code) {
        try {
            const res = await apiFetch(`${this.app.config.apiUrl}?action=auth_email_login_verify`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ email, code, ...WEB_DEVICE_DETAILS }),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok) return { success: false, error: data.error || 'Verification failed.', status: res.status };
            return { success: true, data };
        } catch {
            return { success: false, error: 'Network error. Please try again.' };
        }
    }

    /* =====================================================================
     * CAPTCHA MOUNTING (#947/#340)
     * ===================================================================== */

    /**
     * Mount (or re-mount) the CAPTCHA widget for the login/register form.
     *
     * ELI5: draws the "prove you're human" box above the Sign In / Create
     * Account button — but only for whichever of the two modes is currently
     * showing, since both modes share the SAME form and host div.
     *
     * DETAIL: register and sign-in render into one `#auth-captcha-host`
     * (one `<form>`, toggled by `currentMode` — see the template above), so
     * switching modes must tear down whichever widget was mounted before
     * mounting the other. Without that, `this._captchaWidgets.login` could
     * keep pointing at a widget the register-mode mount already cleared out
     * of the DOM (mountCaptcha() unconditionally does `hostEl.innerHTML=''`
     * before rendering — see captcha-widget.js), leaving a stale, harmless
     * but confusing handle sitting on the instance. Called once right after
     * the modal is built, and again from the `#auth-toggle` click handler.
     * A form that isn't gated (captchaRequired() false) leaves the host
     * untouched and its widget slot null — the byte-identical no-op case.
     *
     * @param {HTMLElement} modal The modal root (so this can run before
     *        `document.body.appendChild(modal)` returns anything useful).
     * @param {string} mode 'login' | 'register'
     */
    async _mountAuthFormCaptcha(modal, mode) {
        const hostEl = modal.querySelector('#auth-captcha-host');
        const formKey = mode === 'register' ? 'registration' : 'login';
        this._captchaWidgets = this._captchaWidgets || {};
        this._captchaWidgets.registration?.remove();
        this._captchaWidgets.login?.remove();
        this._captchaWidgets.registration = null;
        this._captchaWidgets.login = null;
        if (!hostEl || !captchaRequired(formKey)) return;
        this._captchaWidgets[formKey] = await mountCaptcha(hostEl, formKey);
    }

    /**
     * Mount (or re-mount) a standalone CAPTCHA widget — password-reset and
     * email-login each own an exclusive host div (no sibling to tear down),
     * so this just guards against double-mounting the SAME widget when its
     * view is shown, hidden, and shown again without the modal reopening.
     *
     * @param {HTMLElement|null} hostEl
     * @param {string} formKey 'password_reset' | 'email_login'
     */
    async _mountStandaloneCaptcha(hostEl, formKey) {
        this._captchaWidgets = this._captchaWidgets || {};
        this._captchaWidgets[formKey]?.remove();
        this._captchaWidgets[formKey] = null;
        if (!hostEl || !captchaRequired(formKey)) return;
        this._captchaWidgets[formKey] = await mountCaptcha(hostEl, formKey);
    }

    /* =====================================================================
     * UI: the sign-in window (drawn by js/modules/auth-window.js, #2300 W2)
     * ===================================================================== */

    /**
     * Open the sign-in window.
     * @param {string} [mode='login'] 'login' / 'register' (or a screen name: signin, create, forgot, reset, code)
     * @param {{resetToken?: string}} [opts]
     */
    showAuthModal(mode = 'login', opts = {}) {
        return showAuthWindow(this, mode, opts);
    }

    /**
     * Handle successful email-based login.
     * Stores credentials, closes modal, updates UI, and triggers sync.
     * @param {object} data  API response with { token, user }
     * @param {object} bsModal  Bootstrap Modal instance to close
     */
    _onLoginSuccess(data, bsModal) {
        this.saveCredentials(data.token, data.user);
        this._welcomeBackIfDeletionCancelled(data);
        bsModal.hide();
        this._updateHeaderState();
        this.app.setList?.renderSyncBar();
        this.app.showToast('Signed in! Syncing your data...', 'success', 3000);
        this.triggerUserDataSync();
    }

    /**
     * Trigger a setlist sync (login / register / manual "Sync Now").
     * MERGE mode — unions local + server so neither side loses a setlist on
     * a first-login reconcile. (Per-edit auto-sync uses 'replace'.)
     *
     * The server result is unioned with the CURRENT cache (re-read AFTER the
     * network round-trip) rather than the pre-await snapshot, so an edit made
     * during the reconcile window survives instead of being clobbered by the
     * write-back (review #3). The post-await same-user re-check stops a
     * logout/account-switch mid-flight from repopulating the cache with the
     * old account's data (review #4).
     */
    async triggerSetlistSync(silent = false) {
        if (!this.app.setList) return false;
        if (!(await this._awaitMergeAnswer())) return false;
        this._reconcileDataOwner();

        const uid = this.getUser()?.id;
        const res = await this.syncSetlists(this.app.setList.getAll(), 'merge');
        if (!res) return false;
        if (!this.isLoggedIn() || this.getUser()?.id !== uid) return false;

        /* Union with the CURRENT cache (current local wins for shared ids —
           it carries any in-flight edit), then persist + arm replace. The
           post-reconcile flush pushes this union as an authoritative replace,
           so the in-flight edit reaches the server too. The union + persist +
           watermark advance now live together in _absorbSetlistSync() (#1649),
           so no caller can advance the watermark without keeping the data. */
        if (!this._absorbSetlistSync(res)) return false;
        const final = this.app.setList.getAll();
        /* A paused site answered with a read-only pull: the account's lists are now
           on this device, but nothing may be pushed back, so the deleting auto-sync
           stays unarmed (it would only be refused with a 409). */
        if (res.readOnly) return true;
        this.app.setList._syncReady = true;
        /* Only announce when the user did something deliberate (login, the
           "Sync Now" button, a settings action). The automatic per-boot
           reconcile passes silent=true so a routine reload doesn't pop a
           "Synced N setlists" toast every time — favourites/tags already
           reconcile silently on that path. */
        if (!silent) {
            this.app.showToast(`Synced ${final.length} setlist${final.length !== 1 ? 's' : ''}`, 'success', 2000);
        }
        return true;
    }

    /** Union setlists by id; `current` (local, with in-flight edits) wins. */
    _unionSetlists(current, server) {
        const byId = new Map();
        for (const s of (server || [])) if (s && s.id) byId.set(s.id, s);
        for (const c of (current || [])) if (c && c.id) byId.set(c.id, c);
        return [...byId.values()];
    }

    /**
     * Trigger a favourites reconcile (first login). MERGE mode: pull the
     * server's {id, tags} list, union it with the CURRENT local favourites
     * (preserving local title/songbook/number metadata + UNIONING tags from
     * both sides so neither device's tags are lost), write the union back to
     * the cache, and arm replace so the post-reconcile flush pushes any
     * local-only favourites + in-flight edits to the server. Fixes the prior
     * gap where favourites were push-only and never appeared on a second
     * device (WS-G #1019), the in-flight-edit clobber (review #3), and the
     * cross-device tag loss (review #3 / #7).
     */
    async triggerFavoritesSync() {
        if (!this.app.favorites) return false;
        if (!(await this._awaitMergeAnswer())) return false;
        this._reconcileDataOwner();

        const uid = this.getUser()?.id;
        const payload = (this.app.favorites.getAll() || []).map(f => ({ id: f.id, tags: f.tags || [] }));
        const res = await this.syncFavorites(payload, 'merge');
        if (!res) return false;
        if (!this.isLoggedIn() || this.getUser()?.id !== uid) return false;

        /* Merge + watermark advance, in that order (#1649). */
        if (!this._absorbFavoritesSync(res)) return false;
        if (res.readOnly) return true; /* paused site: pulled only, do not arm the deleting sync */
        this.app.favorites._syncReady = true;
        return true;
    }

    /**
     * Trigger a custom-tag-pool reconcile (first login). MERGE mode: union
     * the server pool with the local pool and write the union back locally.
     */
    async triggerCustomTagsSync() {
        if (!this.app.favorites?.getCustomTags) return false;
        if (!(await this._awaitMergeAnswer())) return false;
        this._reconcileDataOwner();

        const local = this.app.favorites.getCustomTags();
        return this._absorbCustomTagsSync(await this.syncCustomTagsDetailed(local, 'merge'));
    }

    /**
     * One-time, once-per-session DB-first backfill of every user-data store
     * (WS-F/G #1018 / #1019). Reconciles setlists, favourites and the
     * custom-tag pool (all MERGE so nothing is lost on the first device
     * hand-off), and pushes the local recently-viewed backlog into
     * tblSongHistory.
     *
     * AWAITS the three merges before returning, and only latches the
     * once-per-session guard when ALL succeed — a transient failure (offline
     * at login, 500) therefore RETRIES on the next ihymns:auth-changed
     * navigation instead of being permanently suppressed (review #6). The
     * stores' _syncReady flags are set by the individual merges on success,
     * which is what unblocks the destructive 'replace' auto-sync; after the
     * merges land we flush each store's _scheduleSync so an edit made DURING
     * the reconcile window still propagates (review #1 / #9).
     */
    async triggerUserDataSync() {
        if (this._userDataSynced || this._userDataSyncing) return;
        if (!this.isLoggedIn()) return;
        /* A paused site only ever answers with a read-only pull. Having just done
           one, wait a few minutes before the next, instead of re-asking on every
           page change. */
        if (this._userDataReadOnlyAt && Date.now() - this._userDataReadOnlyAt < 5 * 60 * 1000) return;
        /* #2300 W8: if this device holds items that are not in the account, ask first; nothing is sent before the answer. */
        if (!(await this._awaitMergeAnswer())) return;
        if (this._userDataSynced || this._userDataSyncing || !this.isLoggedIn()) return;   /* things moved while the box was open */
        /* A7: before anything merges, make sure these saved songs are this
           person's (see _reconcileDataOwner). */
        this._reconcileDataOwner();
        this._userDataSyncing = true;
        this._readOnlyThisRun = false;

        let allOk = false;
        try {
            const results = await Promise.all([
                this.triggerSetlistSync(true), /* silent — routine per-boot reconcile */
                this.triggerFavoritesSync(),
                this.triggerCustomTagsSync(),
            ]);
            allOk = results.every(Boolean);
        } catch {
            allOk = false;
        } finally {
            this._userDataSyncing = false;
        }

        /* History backlog — independent + self-guarded (durable flag). */
        this.app.history?.backfillToServer?.();

        /* Flush edits made while the reconcile was in flight; _scheduleSync
           is now armed (for any store whose merge succeeded) and a no-op for
           the rest. */
        this.app.setList?._scheduleSync?.();
        this.app.favorites?._scheduleSync?.();

        /* Read-only pull on a paused site: the data was pulled, but we are NOT fully
           reconciled (nothing is armed), so do not latch. Remember when, so the next
           attempt waits a few minutes. When saving is switched back on the next
           attempt does the full, arming reconcile. */
        if (allOk && this._readOnlyThisRun) {
            this._userDataReadOnlyAt = Date.now();
            return;
        }
        this._userDataReadOnlyAt = 0;

        /* Latch only on full success so failures retry next navigation. */
        if (allOk) {
            this._userDataSynced = true;
            /* #1649 — stamp WHEN the latch was set. The latch is once-per-
               session, but a PWA "session" can be days long (the tab is never
               closed, it is just backgrounded), and the whole point of the
               watermark is that a client with a stale cache must not push an
               authoritative 'replace'. The visibilitychange handler in
               bindOfflineDrains() uses this stamp to force a fresh reconcile
               after a long sleep. */
            this._userDataSyncedAt = Date.now();
        }
    }
}
