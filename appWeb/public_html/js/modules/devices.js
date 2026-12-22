/**
 * iHymns — Signed-in devices (#1671 F1; server #1409 / #1511)
 *
 * ELI5: shows every phone, tablet and computer that is signed in to your
 * account, and lets you sign any one of them out.
 *
 * ============================================================================
 * WHY THIS FILE EXISTS
 * ============================================================================
 *
 * `?action=devices_list` and `?action=device_signout` shipped complete and
 * hardened — a CSRF gate, a per-USER (never per-IP) rate limit, and a DELETE
 * whose `UserId = ?` sits INSIDE the WHERE so it can only ever reach the
 * caller's own tokens — and then had zero callers on web, Apple and Android
 * alike. A user could sign in on a borrowed laptop and had no way to revoke it.
 * This module is the first caller those endpoints have ever had.
 *
 * ============================================================================
 * THE FOUR STANDING CONSTRAINTS, AND WHY EACH IS HERE
 * ============================================================================
 *
 *  - **rule #30** — the settings fragment carries NO executable inline
 *    `<script>`. `index.php` sends an enforcing nonce CSP (#117), the fragment
 *    is a separate HTTP response that never sees the per-request nonce, and the
 *    browser refuses a nonce-less inline script with a console-only violation:
 *    no exception, no toast, a feature that looks alive and dies on click. That
 *    killed the whole public Export feature for ~7 weeks (#1565). So this is a
 *    real ES module, imported by `router.js`'s `afterPageLoad()`, reading its
 *    one input (`[data-devices-card]`) out of the DOM.
 *  - **rule #31** — every request goes through `apiFetch`, never bare `fetch()`
 *    and never a `window.fetch` override. `apiFetch` attaches
 *    `X-Requested-With` and (with `auth: true`) the bearer token BY STRUCTURE,
 *    so it cannot be half-installed the way the deleted language-filter patch
 *    was (#1031 / #1593).
 *  - **rule #29** — `device_signout` calls `validateCsrfRequest()`, which is
 *    satisfied by that same `X-Requested-With` header. Nothing here bakes a
 *    session CSRF token into the page: a token baked into a long-lived settings
 *    page goes stale and produces the sporadic "CSRF error" this codebase keeps
 *    paying for.
 *  - **rule #35** — failure KINDS are told apart by HTTP STATUS, never by
 *    regex-matching the server's sentence. See `signOutMessageForStatus()`; the
 *    server's own prose is still shown when it sends one, but the branch is on
 *    the number.
 *
 * ACCESSIBILITY. Signing a device out is destructive and irreversible, so it is
 * behind a confirm, the outcome is spoken through the shared announcer
 * (`js/utils/announce.js`, WCAG 4.1.3 Status Messages), each row's button
 * carries an accessible name that says WHICH device it signs out, and focus is
 * moved somewhere real after the row it was sitting on is removed — otherwise
 * focus falls to `<body>` and a keyboard user loses their place entirely.
 * https://www.w3.org/WAI/WCAG21/Understanding/status-messages.html
 *
 * @see appWeb/public_html/api.php — case 'devices_list' / case 'device_signout'
 * @see appWeb/public_html/includes/api_tokens.php — what a device "id" is
 */

import { confirmDialog } from '../utils/confirm-dialog.js';
import { escapeHtml } from '../utils/html.js';
import { announce } from '../utils/announce.js';
import { apiFetch } from '../utils/api-client.js';
import { serverTimestampToMs } from '../utils/datetime.js';
import { EVT_AUTH_CHANGED } from '../constants.js';

const LIST_ENDPOINT    = '/api?action=devices_list';
const SIGNOUT_ENDPOINT = '/api?action=device_signout';
const RENAME_ENDPOINT  = '/api?action=device_rename';
const KEYS_OFF_ENDPOINT = '/api?action=auth_enrol_keys_revoke';

/** The button words, kept here ONCE. The privacy page names these buttons, and tests/php/test-privacy-page-promises.php
 *  reads these two constants and the settings page so a promise can never point at a button that is called something else
 *  (PR 3 H7, rule #35). */
export const SIGN_OUT_EVERYWHERE_LABEL = 'Sign out everywhere';
export const TURN_OFF_AUTO_SIGN_IN_LABEL = 'Turn off';

/** The server's DeviceName column is VARCHAR(120); the client cleaner caps to
 *  the same width so a name that survives here also survives the server's own
 *  apiTokenCleanDeviceName() unchanged (rule #35 — one width, not two). */
const DEVICE_NAME_MAX = 120;

/* =========================================================================
 * PURE HELPERS
 *
 * Everything that makes a DECISION lives here, takes its inputs as arguments
 * and returns a value. `tests/test-batch8-ui-helpers.js` CALLS these and
 * asserts what comes back — it does not read this file's source looking for the
 * right words. That distinction is the whole lesson of
 * `test-transaction-fatal.php`: a predicate guarded by source inspection kept
 * its vocabulary, lost its behaviour, and the suite stayed green.
 *
 * (Until #2110 this named tests/test-devices-ui.js, a file that had never
 * existed; the test was real, the name written here was not.)
 * ========================================================================= */

/**
 * The human name for a device row.
 *
 * `DeviceName` / `Platform` / `AppVersion` are all nullable — they shipped
 * live-dormant in #1511 and only a client that volunteers them ever fills them
 * in, so the web PWA's own token typically has all three NULL. A row with no
 * name still has to be identifiable, hence the fallback chain ending in a
 * generic label rather than an empty string.
 *
 * @param {{deviceName?:string|null, platform?:string|null}} device
 * @returns {string} Never empty.
 */
export function deviceLabel(device) {
    const name = typeof device?.deviceName === 'string' ? device.deviceName.trim() : '';
    if (name !== '') return name;
    const platform = typeof device?.platform === 'string' ? device.platform.trim() : '';
    if (platform !== '') return platform + ' device';
    return 'Unnamed device';
}

/**
 * The muted second line: platform, app version and when it was last seen.
 *
 * Returns '' when there is genuinely nothing to say, so the caller can omit the
 * element entirely rather than render an empty one.
 *
 * @param {object} device            A row from `devices_list`.
 * @param {number} [nowMs]           Injected clock — a test must be able to pin
 *                                   "now", and a helper that reads Date.now()
 *                                   internally cannot be asserted about.
 * @returns {string} Plain text (the caller escapes it).
 */
export function deviceSecondaryLine(device, nowMs = Date.now()) {
    const parts = [];
    const platform = typeof device?.platform === 'string' ? device.platform.trim() : '';
    const version  = typeof device?.appVersion === 'string' ? device.appVersion.trim() : '';
    if (platform !== '') parts.push(platform);
    if (version !== '')  parts.push('v' + version);

    /* `lastSeenAt` is NULL until a client has been seen since the #1511
       migration ran, so fall back to when the token was created. */
    const seen = relativeTime(device?.lastSeenAt || device?.createdAt || null, nowMs);
    if (seen !== '') parts.push(seen);

    return parts.join(' · ');
}

/**
 * "3 days ago" for a server timestamp, or '' if it cannot be read.
 *
 * Deliberately tolerant: the server sends MySQL DATETIME text for
 * `LastSeenAt`/`CreatedAt` and ISO-8601 for `ExpiresAt`. Both shapes are
 * handled by the shared `serverTimestampToMs()` — see `js/utils/datetime.js`
 * for why that normalisation is a separate, individually-testable function
 * rather than three inline lines here. An unreadable value yields '' and the
 * line simply omits the age; "NaN days ago" on screen is worse than nothing.
 *
 * @param {string|null|undefined} value
 * @param {number} nowMs
 * @returns {string}
 */
export function relativeTime(value, nowMs) {
    const ms = serverTimestampToMs(value);
    if (ms === null) return '';

    const secs = Math.round((nowMs - ms) / 1000);
    /* A future timestamp (clock skew between the device and the server) lands
       here as a NEGATIVE, and `secs < 90` catches it — so there is deliberately
       no separate `secs < 0` arm. An earlier draft had one; it was unreachable,
       and a mutation test proved it by deleting it without changing a single
       answer. Dead code in a guard-relevant path is worse than none: it reads
       as protection that is not there. */
    if (secs < 90)     return 'just now';
    const mins = Math.round(secs / 60);
    if (mins < 60)     return mins + (mins === 1 ? ' minute ago' : ' minutes ago');
    const hours = Math.round(mins / 60);
    if (hours < 24)    return hours + (hours === 1 ? ' hour ago' : ' hours ago');
    const days = Math.round(hours / 24);
    if (days < 30)     return days + (days === 1 ? ' day ago' : ' days ago');
    const months = Math.round(days / 30);
    if (months < 12)   return months + (months === 1 ? ' month ago' : ' months ago');
    const years = Math.round(months / 12);
    return years + (years === 1 ? ' year ago' : ' years ago');
}

/**
 * What to tell the user about a failed sign-out, chosen BY HTTP STATUS.
 *
 * Rule #35 / #1677: a client that distinguishes failure kinds by matching the
 * server's error sentence degrades to a generic toast the moment somebody
 * rewords a string, with nothing red anywhere to say so. The status code is the
 * contract; the prose is not.
 *
 * `serverMessage` is preferred where the server sent one AND the status has no
 * more specific explanation of its own — the server knows things this client
 * does not (which device, which limit).
 *
 * @param {number} status
 * @param {string} [serverMessage]
 * @returns {string}
 */
export function signOutMessageForStatus(status, serverMessage = '') {
    const msg = typeof serverMessage === 'string' ? serverMessage.trim() : '';
    switch (status) {
        case 401:
            return 'You are no longer signed in. Sign in again, then retry.';
        case 403:
            /* validateCsrfRequest() refused — this is the same-origin gate, not
               a permissions problem, and telling the user "access denied" would
               send them looking for the wrong thing. */
            return 'That change couldn\'t be made from this page. Reload the page and try again.';
        case 404:
            return 'That device is already signed out.';
        case 429:
            return 'Too many sign-out attempts. Please wait a while and try again.';
        default:
            if (msg !== '') return msg;
            return 'Could not sign that device out. Please try again.';
    }
}

/**
 * Remove one device from a list by id, returning a NEW array.
 *
 * Extracted so the "did the row actually go?" behaviour is assertable without a
 * DOM. Unknown ids are a no-op rather than an error: the server has already
 * told us whether the revoke happened (404 vs 200), so this is only ever
 * reconciling local state with a decision already made.
 *
 * @param {Array<{id?:string}>} devices
 * @param {string} id
 * @returns {Array}
 */
export function withoutDevice(devices, id) {
    if (!Array.isArray(devices)) return [];
    return devices.filter((d) => d && d.id !== id);
}

/**
 * Is this list worth showing a "sign out the others" story about?
 *
 * A single device — the one you are reading this on — is the normal state, and
 * the card should say so plainly rather than presenting a one-row table.
 *
 * @param {Array} devices
 * @returns {boolean}
 */
export function hasOtherDevices(devices) {
    if (!Array.isArray(devices)) return false;
    return devices.filter((d) => d && d.isCurrent !== true).length > 0;
}

/**
 * Normalise a typed device name the SAME way the server's
 * apiTokenCleanDeviceName() does: trim, and cap at the column width. Empty
 * (after trim) is returned as '' and means "clear the custom name" — the row
 * then falls back to its platform/UA label. Kept in lock-step with the server
 * width via DEVICE_NAME_MAX so a name accepted here is never silently truncated
 * server-side (rule #35).
 *
 * @param {string} raw
 * @returns {string} Trimmed, ≤ DEVICE_NAME_MAX chars. '' = clear.
 */
export function cleanDeviceNameInput(raw) {
    const s = typeof raw === 'string' ? raw.trim() : '';
    return s.length > DEVICE_NAME_MAX ? s.slice(0, DEVICE_NAME_MAX) : s;
}

/**
 * Return a NEW device list with one row's name replaced, so a successful rename
 * can update local state without a second round trip. `name` of '' clears the
 * custom name (deviceName → null), mirroring the server. Unknown ids are a
 * no-op. Extracted so the outcome is assertable without a DOM.
 *
 * @param {Array<{id?:string}>} devices
 * @param {string} id
 * @param {string} name  Cleaned name; '' clears.
 * @returns {Array}
 */
export function applyRename(devices, id, name) {
    if (!Array.isArray(devices)) return [];
    return devices.map((d) =>
        (d && d.id === id) ? { ...d, deviceName: name === '' ? null : name } : d);
}

/**
 * What to tell the user about a failed RENAME, chosen BY HTTP STATUS (rule #35),
 * mirroring signOutMessageForStatus. A 409 is specific to rename: the server
 * has the device columns un-migrated, so naming genuinely isn't available here.
 *
 * @param {number} status
 * @param {string} [serverMessage]
 * @returns {string}
 */
export function renameMessageForStatus(status, serverMessage = '') {
    const msg = typeof serverMessage === 'string' ? serverMessage.trim() : '';
    switch (status) {
        case 400:
            return 'That name could not be used. Please try a different one.';
        case 401:
            return 'You are no longer signed in. Sign in again, then retry.';
        case 403:
            return 'That change couldn\'t be made from this page. Reload the page and try again.';
        case 404:
            return 'That device is no longer signed in.';
        case 409:
            return 'Renaming devices is not available on this server yet.';
        case 429:
            return 'Too many rename attempts. Please wait a while and try again.';
        default:
            if (msg !== '') return msg;
            return 'Could not rename that device. Please try again.';
    }
}

/**
 * PR 3 H6: a short plain-English note about HOW a device's sign-in was made, or ''. PURE.
 *
 * The three notes only appear where device sign-in is switched on for the site (`deviceSigninOn`), because before
 * that the claims in them are not yet true. A paired TV is true either way.
 *  - a TV paired with a code: "Paired TV"
 *  - made by the app for itself without the person typing anything: "Added automatically"
 *  - the older sign-in an Apple app made before each device had its own (no install id; browsers and the admin
 *    pages are never described this way): "Older app version, may be shared by several of your Apple devices"
 *
 * @param {{issuedVia?:string|null, boundToDevice?:boolean, platform?:string|null}} device a row from `devices_list`
 * @param {boolean} deviceSigninOn whether this site has device sign-in switched on
 * @returns {string}
 */
export function deviceKindNote(device, deviceSigninOn) {
    const via = typeof device?.issuedVia === 'string' ? device.issuedVia : '';
    if (via === 'device_code') return 'Paired TV';
    if (deviceSigninOn !== true) return '';
    if (via === 'enrol') return 'Added automatically';
    const platform = typeof device?.platform === 'string' ? device.platform.trim() : '';
    /* A sign-in made in a browser is never "an older Apple app", even when its platform was not recorded
       (older browser sign-ins, and ones from a browser the server could not name, are stored with none).
       Two signs say "browser": this page is itself running in a browser, so the row marked "current" is a
       browser one; and a name the server made from a browser's own User-Agent ("Chrome on Windows"). */
    if (device?.isCurrent === true) return '';
    const name = typeof device?.deviceName === 'string' ? device.deviceName.trim() : '';
    if (/^(Chrome|Safari|Firefox|Edge|Opera|Samsung Internet)\b/.test(name)) return '';
    if (device?.boundToDevice === false && via !== 'cross_surface' && platform !== 'web' && (platform === 'apple' || platform === '')) {
        return 'Older app version, may be shared by several of your Apple devices';
    }
    return '';
}

/**
 * What to tell the person when "Sign out everywhere" did NOT happen, chosen BY HTTP STATUS (rule #35). PURE.
 * A status of 0 means the server could not be reached at all. Whatever the reason, the person is still signed in here
 * and the other devices were NOT signed out; the message always says so, because that is the part that matters.
 *
 * @param {number} status
 * @returns {string}
 */
export function signOutEverywhereFailureMessage(status) {
    const tail = ' You are still signed in, and your other devices were not signed out.';
    switch (status) {
        case 403:
            return 'That change couldn\'t be made from this page. Reload the page and try again.' + tail;
        case 429:
            return 'Too many attempts. Please wait a while and try again.' + tail;
        case 0:
            return 'Could not reach the server. Check your connection and try again.' + tail;
        default:
            return 'Could not sign out everywhere. Please try again.' + tail;
    }
}

/** What to tell the person when "Turn off" (automatic sign-in) did not work, by HTTP STATUS (rule #35). PURE. */
export function keysOffFailureMessage(status) {
    switch (status) {
        case 401: return 'You are no longer signed in. Sign in again, then retry.';
        case 403: return 'That change couldn\'t be made from this page. Reload the page and try again.';
        case 429: return 'Too many attempts. Please wait a while and try again.';
        case 0:   return 'Could not reach the server. Check your connection and try again.';
        default:  return 'Could not turn off automatic sign-in. Please try again.';
    }
}

/**
 * Should the "Sign out everywhere" button and the automatic sign-in row be on the page? PURE: only where the site has
 * switched device sign-in on (`config.deviceSignin.enabled`, the admin switch plus the database objects). Off = the
 * card is exactly what it was.
 *
 * @param {{deviceSignin?:{enabled?:boolean}}|null|undefined} config
 * @returns {boolean}
 */
export function deviceSigninShown(config) {
    return config?.deviceSignin?.enabled === true;
}

/* =========================================================================
 * DOM WIRING
 * ========================================================================= */

/** Cached so a re-render after a sign-out does not need a second round trip. */
let devices = [];
/** The person's live automatic sign-in keys (platform and dates only), from `devices_list`. */
let enrolKeys = [];
/** The id of the row currently in inline-rename mode, or null. Exactly one row
 *  can be edited at a time; re-rendering keys off this. */
let editingId = null;
/** Guards against double-binding when the router re-mounts the settings page. */
let boundCard = null;
/** The live EVT_AUTH_CHANGED subscription, so a re-mount can replace it rather
 *  than stack a second one on `document`. See bootDevicesCard(). */
let authListener = null;
/**
 * In-flight guard.
 *
 * `afterPageLoad()` calls `bootDevicesCard()` and then, a few statements later,
 * dispatches EVT_AUTH_CHANGED — which this module listens for. Without this
 * flag every arrival on /settings would fire TWO identical `devices_list`
 * requests. Harmless but wasteful, and it makes the network tab lie about what
 * the feature costs.
 */
let loading = false;

/**
 * Entry point — call after the settings fragment is in the DOM.
 *
 * Idempotent, because `afterPageLoad()` runs on EVERY navigation and a user can
 * bounce off and back onto /settings without a document load. If the card is
 * absent (any other page) this is a cheap no-op.
 */
export function bootDevicesCard() {
    const card = document.querySelector('[data-devices-card]');
    if (!card) { boundCard = null; return; }

    if (boundCard !== card) {
        boundCard = card;
        card.querySelector('#devices-refresh-btn')?.addEventListener('click', () => {
            loadDevices({ announceResult: true });
        });
        card.querySelector('#devices-everywhere-btn')?.addEventListener('click', (e) => { onSignOutEverywhereClick(e.currentTarget); });
        card.querySelector('#devices-keys-off-btn')?.addEventListener('click', (e) => { onKeysOffClick(e.currentTarget); });
        /* One delegated handler on the container rather than one per row, so a
           re-render cannot leak listeners (the bug pattern setlist.js works
           around by cloning nodes). Bound to the card, which the router replaces
           wholesale, so it goes away with the fragment. */
        card.querySelector('#devices-list')?.addEventListener('click', (e) => {
            if (!(e.target instanceof Element)) return;
            const signout = e.target.closest('[data-device-signout]');
            if (signout) { onSignOutClick(signout); return; }
            const rename = e.target.closest('[data-device-rename]');
            if (rename) { enterRename(rename.getAttribute('data-device-rename') || ''); return; }
            const save = e.target.closest('[data-device-rename-save]');
            if (save) { saveRename(save.getAttribute('data-device-rename-save') || ''); return; }
            const cancel = e.target.closest('[data-device-rename-cancel]');
            if (cancel) { cancelRename(); return; }
        });

        /* Keyboard: Enter saves, Escape cancels — the expected affordance for an
           inline text field. Bound to the list (which the router discards with
           the fragment), delegated so a re-render cannot leak listeners. */
        card.querySelector('#devices-list')?.addEventListener('keydown', (e) => {
            const input = e.target instanceof Element ? e.target.closest('[data-device-rename-input]') : null;
            if (!input) return;
            if (e.key === 'Enter') {
                e.preventDefault();
                saveRename(input.getAttribute('data-device-rename-input') || '');
            } else if (e.key === 'Escape') {
                e.preventDefault();
                cancelRename();
            }
        });

        /* The card only makes sense signed in, and auth can flip while the page
           is open (sign in from the Account card directly above this one).
         *
         * REMOVED BEFORE RE-ADDING, and this is the part that is easy to get
         * wrong. The two listeners above hang off `card`, which the router
         * discards with the fragment — but THIS one hangs off `document`, which
         * outlives every navigation. Without the remove, settings → home →
         * settings would leave a second listener holding a detached card, and a
         * long session would accumulate one per visit, each doing a redundant
         * `devices_list` fetch on every auth change. Same species as the #1533
         * stranded playback bar: an element-scoped cleanup does not cover a
         * document-scoped subscription. */
        if (authListener) { document.removeEventListener(EVT_AUTH_CHANGED, authListener); }
        authListener = () => syncVisibility(card);
        document.addEventListener(EVT_AUTH_CHANGED, authListener);
    }

    syncVisibility(card);
}

/**
 * Show or hide the whole card, and load its contents when it becomes visible.
 *
 * @param {Element} card
 */
function syncVisibility(card) {
    if (!card.isConnected) { boundCard = null; return; }
    const loggedIn = !!window.iHymnsApp?.userAuth?.isLoggedIn?.();
    card.classList.toggle('d-none', !loggedIn);
    if (loggedIn) {
        loadDevices({ announceResult: false });
    } else {
        devices = [];
    }
}

/**
 * Fetch the device list and render it.
 *
 * An un-migrated docroot answers `{devices: []}` rather than an error (the
 * server degrades to a graceful empty list for a read-only lookup), so "no
 * devices" and "this install has not run the #1511 migration" look the same
 * here on purpose — neither is an error state worth alarming a user with.
 *
 * @param {{announceResult?: boolean}} opts
 */
async function loadDevices({ announceResult = false } = {}) {
    const list = document.getElementById('devices-list');
    if (!list) return;
    if (loading) return;
    loading = true;

    try {
        const res = await apiFetch(LIST_ENDPOINT, { auth: true });
        if (res.status === 401) {
            /* Token expired while the page sat open. Not an error to shout
               about — the Account card above is already telling the truth. */
            devices = [];
            enrolKeys = [];
            renderDevices();
            return;
        }
        if (!res.ok) {
            showMessage(signOutMessageForStatus(res.status), 'warning');
            return;
        }
        const data = await res.json();
        devices = Array.isArray(data?.devices) ? data.devices : [];
        enrolKeys = Array.isArray(data?.enrolKeys) ? data.enrolKeys : [];
        clearMessage();
        renderDevices();
        if (announceResult) {
            announce(devices.length === 1
                ? '1 signed-in device.'
                : devices.length + ' signed-in devices.');
        }
    } catch (_e) {
        /* Network-level failure; apiFetch has already dispatched the offline
           signal, so all this needs to do is not leave "Loading…" forever. */
        showMessage('Could not load your devices. Check your connection and try Refresh.', 'warning');
    } finally {
        /* `finally`, not the end of `try` — an early `return` on the 401 path
           would otherwise leave the flag stuck on and the Refresh button dead
           for the rest of the session. */
        loading = false;
    }
}

/** Paint the current `devices` array into #devices-list. */
function renderDevices() {
    renderExtras();
    const list = document.getElementById('devices-list');
    if (!list) return;

    if (devices.length === 0) {
        list.innerHTML = '<p class="text-muted small mb-0">No signed-in devices found.</p>';
        return;
    }

    const now = Date.now();
    const rows = devices.map((d) => renderRow(d, now)).join('');
    const footnote = hasOtherDevices(devices)
        ? ''
        : '<p class="text-muted small mb-0 mt-2">This is the only device signed in to your account.</p>';

    list.innerHTML = '<ul class="list-group list-group-flush mb-0">' + rows + '</ul>' + footnote;
}

/**
 * One device row.
 *
 * EVERY interpolated value is escaped. `deviceName`, `platform` and
 * `appVersion` are client-volunteered strings stored verbatim, so they are
 * attacker-controlled in exactly the same sense a display name is.
 *
 * @param {object} device
 * @param {number} now
 * @returns {string} HTML
 */
function renderRow(device, now) {
    const label     = deviceLabel(device);
    const secondary = deviceSecondaryLine(device, now);
    const note      = deviceKindNote(device, deviceSigninShown(window.iHymnsApp?.config));
    const isCurrent = device?.isCurrent === true;
    const id        = typeof device?.id === 'string' ? device.id : '';

    /* An id-less row (should not happen) can't be signed out or renamed —
       render it as plain text so nothing dangles a broken control. */
    if (id === '') {
        return '<li class="list-group-item px-0"><strong>' + escapeHtml(label) + '</strong></li>';
    }

    /* ---- inline-rename mode ---------------------------------------------
       The input is pre-filled with the CUSTOM name (deviceName), not the
       derived label — renaming edits the stored name, and an auto/blank row
       starts empty with the current label as its placeholder so the user sees
       what it is called now. */
    if (editingId === id) {
        const custom = typeof device?.deviceName === 'string' ? device.deviceName : '';
        return '<li class="list-group-item d-flex align-items-center gap-2 px-0"'
             + ' data-device-row="' + escapeHtml(id) + '">'
             + '<input type="text" class="form-control form-control-sm flex-grow-1"'
             + ' data-device-rename-input="' + escapeHtml(id) + '"'
             + ' value="' + escapeHtml(custom) + '"'
             + ' maxlength="' + DEVICE_NAME_MAX + '"'
             + ' placeholder="' + escapeHtml(label) + '"'
             + ' aria-label="New name for ' + escapeHtml(label) + '">'
             + '<button type="button" class="btn btn-primary btn-sm flex-shrink-0"'
             + ' data-device-rename-save="' + escapeHtml(id) + '">Save</button>'
             + '<button type="button" class="btn btn-outline-secondary btn-sm flex-shrink-0"'
             + ' data-device-rename-cancel="' + escapeHtml(id) + '">Cancel</button>'
             + '</li>';
    }

    const currentBadge = isCurrent
        ? ' <span class="badge text-bg-success align-middle">This device</span>'
        : '';

    /* Rename is available on EVERY row, including the current one — naming
       "This device" is exactly what makes a mixed list legible. */
    const renameBtn =
        '<button type="button" class="btn btn-outline-secondary btn-sm flex-shrink-0"'
        + ' data-device-rename="' + escapeHtml(id) + '"'
        + ' aria-label="Rename ' + escapeHtml(label) + '">'
        + '<i class="fa-solid fa-pen me-1" aria-hidden="true"></i>Rename</button>';

    /* The current device gets no sign-out button. It would work — the server
       happily revokes the caller's own token — but it is indistinguishable from
       "Sign Out" three inches up the page, and a user who does not realise that
       is left wondering why Settings logged them out. */
    const signOutBtn = isCurrent
        ? ''
        : '<button type="button" class="btn btn-outline-danger btn-sm flex-shrink-0"'
          + ' data-device-signout="' + escapeHtml(id) + '"'
          + ' aria-label="Sign out ' + escapeHtml(label) + '">'
          + '<i class="fa-solid fa-right-from-bracket me-1" aria-hidden="true"></i>Sign out</button>';

    return '<li class="list-group-item d-flex align-items-center gap-2 px-0"'
         + ' data-device-row="' + escapeHtml(id) + '">'
         + '<div class="flex-grow-1">'
         + '<strong>' + escapeHtml(label) + '</strong>' + currentBadge
         + (secondary !== ''
             ? '<small class="text-muted d-block">' + escapeHtml(secondary) + '</small>'
             : '')
         + (note !== '' ? '<small class="text-muted d-block fst-italic">' + escapeHtml(note) + '</small>' : '')
         + '</div>'
         + renameBtn
         + signOutBtn
         + '</li>';
}

/**
 * The question asked before one device is signed out. PURE. Where this site has device sign-in on and the row is a device's
 * own sign-in, it also says the automatic sign-in key is cancelled (the server does that when a device's own sign-in is
 * ended, PR 3a review findings 3 and 4) and that the other devices are not signed out. The sentence is only said where it
 * is true: a browser, or the shared older-app sign-in, does not cancel the key.
 *
 * @param {string} label
 * @param {{boundToDevice?:boolean}|undefined} device
 * @param {boolean} deviceSigninOn
 * @returns {string}
 */
export function signOutConfirmText(label, device, deviceSigninOn) {
    const base = 'Sign out "' + label + '"? It will need to sign in again.';
    if (deviceSigninOn === true && device?.boundToDevice === true) {
        return base + ' This also cancels the automatic sign-in key, so no copy of it can sign this device back in. Your other devices stay signed in.';
    }
    return base;
}

/**
 * Handle a click on one row's "Sign out" button.
 *
 * @param {Element} btn
 */
async function onSignOutClick(btn) {
    const id = btn.getAttribute('data-device-signout') || '';
    if (id === '') return;

    const device = devices.find((d) => d && d.id === id);
    const label  = device ? deviceLabel(device) : 'this device';

    /* Destructive and irreversible from the user's point of view — that device
       has to sign in again — so it asks first. */
    if (!(await confirmDialog({ body: signOutConfirmText(label, device, deviceSigninShown(window.iHymnsApp?.config)), confirmLabel: 'Sign out' }))) {
        return;
    }

    btn.disabled = true;
    try {
        const res = await apiFetch(SIGNOUT_ENDPOINT, {
            method: 'POST',
            auth: true,
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id }),
        });

        if (!res.ok) {
            /* Read the server's own sentence where there is one, but branch on
               the STATUS (rule #35). A non-JSON body is fine — the status alone
               is enough to choose a message. */
            let serverMessage = '';
            try {
                const data = await res.json();
                if (data && typeof data.error === 'string') serverMessage = data.error;
            } catch (_e) { /* no JSON body */ }

            const text = signOutMessageForStatus(res.status, serverMessage);
            showMessage(text, 'danger');
            announce(text);
            /* A 404 means the token is already gone — reconcile rather than
               leave a row the server does not have. */
            if (res.status === 404) {
                devices = withoutDevice(devices, id);
                renderDevices();
                focusAfterRemoval();
            } else {
                btn.disabled = false;
            }
            return;
        }

        devices = withoutDevice(devices, id);
        renderDevices();
        clearMessage();
        announce('Signed out ' + label + '.');
        window.iHymnsApp?.showToast?.('Signed out ' + label, 'success', 2500);
        focusAfterRemoval();
    } catch (_e) {
        const text = 'Could not reach the server. Check your connection and try again.';
        showMessage(text, 'danger');
        announce(text);
        btn.disabled = false;
    }
}

/**
 * PR 3 H6: show or hide the "Sign out everywhere" area and the automatic sign-in row. Both appear only where the site
 * has device sign-in switched on; the row also needs at least one live key to talk about.
 */
function renderExtras() {
    const box = document.getElementById('devices-everywhere');
    if (!box) return;
    const on = deviceSigninShown(window.iHymnsApp?.config);
    box.classList.toggle('d-none', !on);
    const row = document.getElementById('devices-keys-row');
    if (row) row.classList.toggle('d-none', !(on && enrolKeys.length > 0));
}

/** "Sign out everywhere": confirm, then the unsent-changes question and the server call live in UserAuth.logout(). */
async function onSignOutEverywhereClick(btn) {
    const auth = window.iHymnsApp?.userAuth;
    if (!auth || typeof auth.logout !== 'function') return;
    if (!(await confirmDialog({ title: 'Sign out everywhere?', body: 'Every device signed in to your account, including this one, will need to sign in again.', confirmLabel: 'Sign out everywhere' }))) return;
    btn.disabled = true;
    try {
        const r = await auth.logout({ everywhere: true });
        if (r.failed) {
            const text = signOutEverywhereFailureMessage(r.status ?? 0);
            showMessage(text, 'danger');
            announce(text);
            return;
        }
        if (!r.signedOut) return;   /* the person closed the unsent-changes question: nothing was changed */
        announce('Signed out everywhere.');
        window.iHymnsApp?.showToast?.('Signed out everywhere', 'info', 2500);
        window.iHymnsApp?.settings?.refreshAccountSection?.();
    } finally {
        btn.disabled = false;
    }
}

/** "Turn off" (automatic sign-in for new Apple devices): cancel every key. Devices already signed in stay signed in. */
async function onKeysOffClick(btn) {
    if (!(await confirmDialog({ body: 'Turn off automatic sign-in? New Apple devices will need you to sign in by hand. Devices already signed in stay signed in.', confirmLabel: 'Turn off' }))) return;
    btn.disabled = true;
    try {
        const res = await apiFetch(KEYS_OFF_ENDPOINT, { method: 'POST', auth: true, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({}) });
        if (!res.ok) {
            const text = keysOffFailureMessage(res.status);
            showMessage(text, 'danger');
            announce(text);
            return;
        }
        enrolKeys = [];
        renderExtras();
        clearMessage();
        announce('Automatic sign-in is off.');
        window.iHymnsApp?.showToast?.('Automatic sign-in turned off', 'success', 2500);
    } catch (_e) {
        const text = keysOffFailureMessage(0);
        showMessage(text, 'danger');
        announce(text);
    } finally {
        btn.disabled = false;
    }
}

/**
 * Enter inline-rename mode for one row: re-render so that row becomes an input,
 * then move focus into it and select its text (a rename usually replaces the
 * whole name). Only one row edits at a time.
 *
 * @param {string} id
 */
function enterRename(id) {
    if (id === '') return;
    editingId = id;
    clearMessage();
    renderDevices();
    const input = document.querySelector('[data-device-rename-input="' + cssEscape(id) + '"]');
    if (input instanceof HTMLInputElement) { input.focus(); input.select(); }
}

/**
 * Leave inline-rename mode without saving, and put focus back on the row's
 * Rename button so a keyboard user is not dropped to `<body>` (the same
 * focus-management concern as focusAfterRemoval()).
 */
function cancelRename() {
    const id = editingId;
    editingId = null;
    renderDevices();
    if (id) {
        const btn = document.querySelector('[data-device-rename="' + cssEscape(id) + '"]');
        if (btn instanceof HTMLElement) btn.focus();
    }
}

/**
 * Read the edited value, clean it, and POST it. On success update local state
 * and leave edit mode; on failure keep the field open so the user can correct
 * it (except a 404, which means the device is gone — reconcile like sign-out).
 *
 * @param {string} id
 */
async function saveRename(id) {
    if (id === '' || editingId !== id) return;
    const input = document.querySelector('[data-device-rename-input="' + cssEscape(id) + '"]');
    const name  = input instanceof HTMLInputElement ? cleanDeviceNameInput(input.value) : '';

    try {
        const res = await apiFetch(RENAME_ENDPOINT, {
            method: 'POST',
            auth: true,
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id, name }),
        });

        if (!res.ok) {
            let serverMessage = '';
            let stored = null;
            try {
                const data = await res.json();
                if (data && typeof data.error === 'string') serverMessage = data.error;
                if (data && typeof data.deviceName !== 'undefined') stored = data.deviceName;
            } catch (_e) { /* no JSON body */ }

            const text = renameMessageForStatus(res.status, serverMessage);
            showMessage(text, 'danger');
            announce(text);

            if (res.status === 404) {
                /* The token is already gone — drop the row rather than keep an
                   edit field for a device the server does not have. */
                devices = withoutDevice(devices, id);
                editingId = null;
                renderDevices();
                focusAfterRemoval();
            }
            /* Any other error keeps the field open for a retry; stored is
               ignored here because the write did not land. */
            void stored;
            return;
        }

        /* Trust the server's echoed value (post-trim/cap), falling back to what
           we sent if it omitted one. */
        let stored = name;
        try {
            const data = await res.json();
            if (data && typeof data.deviceName !== 'undefined') {
                stored = data.deviceName === null ? '' : String(data.deviceName);
            }
        } catch (_e) { /* keep the sent value */ }

        devices = applyRename(devices, id, stored);
        editingId = null;
        renderDevices();
        clearMessage();
        const finalLabel = deviceLabel(devices.find((d) => d && d.id === id) || {});
        announce('Renamed to ' + finalLabel + '.');
        window.iHymnsApp?.showToast?.('Device renamed', 'success', 2000);
        const btn = document.querySelector('[data-device-rename="' + cssEscape(id) + '"]');
        if (btn instanceof HTMLElement) btn.focus();
    } catch (_e) {
        const text = 'Could not reach the server. Check your connection and try again.';
        showMessage(text, 'danger');
        announce(text);
    }
}

/**
 * Minimal CSS.escape shim for the truncated-hex device ids we build selectors
 * from. The ids are already regex-pinned to `[a-f0-9]{16}` server-side, so this
 * is belt-and-braces: it only ever sees lowercase hex, which needs no escaping,
 * but going through CSS.escape (where available) keeps the selector correct if
 * that ever changes.
 *
 * @param {string} id
 * @returns {string}
 */
function cssEscape(id) {
    if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') return CSS.escape(id);
    return String(id).replace(/[^a-zA-Z0-9_-]/g, '\\$&');
}

/**
 * Put focus somewhere real after the row it was on has been removed.
 *
 * Without this, removing the focused button drops focus to `<body>`: a screen
 * reader stops mid-context and a keyboard user has to tab from the top of the
 * document again. The Refresh button is the nearest still-existing control that
 * belongs to this card.
 */
function focusAfterRemoval() {
    const fallback = document.getElementById('devices-refresh-btn');
    if (fallback instanceof HTMLElement) fallback.focus();
}

/**
 * @param {string} text
 * @param {'warning'|'danger'|'success'} kind
 */
function showMessage(text, kind) {
    const el = document.getElementById('devices-msg');
    if (!el) return;
    el.className = 'alert alert-' + kind + ' py-2 small';
    el.textContent = text;
}

function clearMessage() {
    const el = document.getElementById('devices-msg');
    if (!el) return;
    el.className = 'alert d-none py-2 small';
    el.textContent = '';
}
