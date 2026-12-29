/**
 * presence-identity.js — shared anonymous-follower identity (#1770 C5).
 *
 * ELI5: both ways of following a live thing in iHymns — a worship leader's
 * "Go Live" session (live-follow.js) and a church's "Service Mode" (#1335,
 * service-follow.js) — need to remember "which device is this?" and "does
 * this device currently hold a presence pass?" in EXACTLY the same shape, so
 * a follower on either path unlocks gated content the same way. This module
 * is that ONE shape, extracted so neither follower has to carry its own copy
 * (CLAUDE.md modularity rule — "when logic exists in more than one place,
 * extract it").
 *
 * DETAILED — lifted verbatim from `service-follow.js`'s pre-#1770
 * `_deviceId()` (:99-110) and `_setPresenceCookie()`/`_clearPresenceCookie()`
 * (:365-373), which #1770 C3's server work (`live_follow_join`'s additive
 * POST-presence mode, `includes/service_mode.php`'s
 * `serviceMode_presenceCcliNumber()` host branch) made a SECOND consumer of:
 * a Quick "Go Live" follower now ALSO mints a `tblServicePresence` row and
 * needs the SAME device id + the SAME `ihymns_sf_presence_token` cookie the
 * Phase-3 gate (`content_access.php:416-422`) already reads. Re-forking a
 * second copy in `live-follow.js` would be the exact regression the
 * modularity rule exists to stop; this module is the extraction instead.
 *
 * `deviceId()` is durable (localStorage — survives a reload/relaunch, NOT a
 * login) so a device's presence rows upsert onto the SAME
 * `uq_DeviceSession (SessionId, PresenceDeviceId)` key across visits rather
 * than minting a fresh row every join. The presence COOKIE is deliberately a
 * SESSION cookie (no `Max-Age`) — it should not outlive the browser session
 * the same way the anonymous device id does; the server-side presence row's
 * own `ExpiresAt` is the durable bound.
 *
 * @see js/modules/live-follow.js    Quick "Go Live" follower — consumer #1
 * @see js/modules/service-follow.js Service Mode congregant — consumer #2
 * @see includes/content_access.php:416-422  the ONE cookie-reading gate
 * @link https://developer.mozilla.org/docs/Web/API/Crypto/randomUUID
 * @link https://developer.mozilla.org/docs/Web/API/Document/cookie
 */

/** localStorage key for the durable anonymous device id. */
const PRESENCE_DEVICE_KEY = 'ihymns_sf_device';
/** Same-origin cookie name the Phase-3 gate reads (content_access.php). */
const PRESENCE_COOKIE_NAME = 'ihymns_sf_presence_token';

/**
 * Durable anonymous device id (NOT a login) — minted once per browser,
 * kept in localStorage. Falls back to a timestamp+random string when
 * `crypto.randomUUID` is unavailable (older browsers / non-secure contexts).
 *
 * @returns {string} A stable per-device identifier.
 */
export function deviceId() {
    let id = null;
    try { id = localStorage.getItem(PRESENCE_DEVICE_KEY); } catch (_e) { /* private mode */ }
    if (!id) {
        id = (window.crypto && crypto.randomUUID)
            ? crypto.randomUUID()
            : ('dev-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10));
        try { localStorage.setItem(PRESENCE_DEVICE_KEY, id); } catch (_e) { /* private mode — in-memory only for this load */ }
    }
    return id;
}

/**
 * Set the same-origin presence-token cookie the Phase-3 content gate reads
 * (`checkContentAccess($e,$id,$uid,$plat,$presenceToken)` via `song.php` /
 * `song-media.php` / `audio-media.php`). A SESSION cookie on purpose (no
 * `Max-Age`) — presence is a "for the life of this browser session" grant,
 * never a persistent one; the server-side row's own `ExpiresAt` is what
 * actually bounds how long the token unlocks anything.
 *
 * @param {string} token The presence token minted by `service_join` or
 *                        `live_follow_join`'s POST mode.
 */
export function setPresenceCookie(token) {
    try {
        const secure = (location.protocol === 'https:') ? '; Secure' : '';
        document.cookie = PRESENCE_COOKIE_NAME + '=' + encodeURIComponent(token) + '; path=/; SameSite=Lax' + secure;
    } catch (_e) { /* cookies blocked — the gate simply sees no presence */ }
}

/** Clear the presence-token cookie (leave / session-ended / active:false). */
export function clearPresenceCookie() {
    try { document.cookie = PRESENCE_COOKIE_NAME + '=; path=/; Max-Age=0; SameSite=Lax'; } catch (_e) { /* ignore */ }
}

/**
 * The presence-token cookie as it is right now, or null when there is none. (#2423)
 *
 * ELI5: lets a page borrow the cookie for a while and put the earlier value back afterwards.
 */
export function readPresenceCookie() {
    try {
        const parts = String(document.cookie || '').split(';');
        for (const raw of parts) {
            const p = raw.trim();
            if (p.startsWith(PRESENCE_COOKIE_NAME + '=')) {
                const v = decodeURIComponent(p.slice(PRESENCE_COOKIE_NAME.length + 1));
                return v === '' ? null : v;
            }
        }
    } catch (_e) { /* cookies blocked */ }
    return null;
}

/* ---- borrowing the cookie safely when several Words tabs are open in one browser (#2423, review round 2) ----
   Two things are written:
   - sessionStorage (per tab): this tab's own record { id, token }, so a tab that crashed or reloaded can give the pass back.
   - localStorage (shared by every tab): a ledger { original, borrowers: { id: token } } holding the person's ORIGINAL value
     (taken when the FIRST borrower arrives) plus a heartbeat per live tab. The cookie goes back to `original` only when the
     LAST borrower ends, so "A starts, B starts, A closes, B closes" cannot leave A's old token behind.
   A duplicated tab copies sessionStorage, so it would otherwise "recover" the pass of a tab that is still alive: the record
   carries a per-page-load id, and recovery skips a record whose heartbeat is fresh.
   A real RELOAD keeps sessionStorage too, but the page that wrote the record is gone even though its heartbeat is still fresh
   (under HB_STALE_MS old), so on a reload the record is always recovered (told apart from a duplicated tab with the
   Navigation Timing type). A duplicated tab that skips the record also forgets its inherited copy, so a later reload of the
   duplicate cannot take the original tab's pass.
   The person's earlier cookie value is ALSO kept in this page's memory and in this tab's sessionStorage record, so when the
   shared localStorage record is full, blocked or cleared the earlier value still comes back.
   A heartbeat dated in the future (a clock that was set back) counts as dead, and stale heartbeat keys are swept.
   A tab that is hidden has its timers slowed by the browser, so the heartbeat is also written whenever the tab becomes visible
   again. */
const BORROW_KEY = 'ihymns_sf_borrowed';
const LEDGER_KEY = 'ihymns_sf_borrow_ledger';
const HB_PREFIX  = 'ihymns_sf_hb_';
const HB_EVERY_MS = 5000;
const HB_STALE_MS = 30000;
const MY_ID = 'b' + Math.random().toString(36).slice(2) + Date.now().toString(36);
let hbTimer = null;

function lsGet(k) { try { return localStorage.getItem(k); } catch (_e) { return null; } }
function lsSet(k, v) { try { localStorage.setItem(k, v); } catch (_e) { /* private window */ } }
function lsDel(k) { try { localStorage.removeItem(k); } catch (_e) { /* private window */ } }
function readLedger() {
    try {
        const l = JSON.parse(lsGet(LEDGER_KEY) || 'null');
        if (l && typeof l === 'object' && l.borrowers && typeof l.borrowers === 'object') { return l; }
    } catch (_e) { /* fall through */ }
    return null;
}
function writeLedger(l) { if (l) { lsSet(LEDGER_KEY, JSON.stringify(l)); } else { lsDel(LEDGER_KEY); } }
function isAlive(id) {
    if (id === MY_ID) { return !!hbTimer; }
    const t = Number(lsGet(HB_PREFIX + id));
    const age = Date.now() - t;
    /* a heartbeat from the future (the clock moved back) is not trusted */
    return Number.isFinite(t) && t > 0 && age >= -HB_EVERY_MS && age < HB_STALE_MS;
}
/** Remove heartbeat keys of tabs that are gone (stale, unreadable or dated in the future). */
function sweepHeartbeats() {
    try {
        const stale = [];
        for (let i = 0; i < localStorage.length; i++) {
            const k = localStorage.key(i);
            if (k && k.startsWith(HB_PREFIX)) {
                const id = k.slice(HB_PREFIX.length);
                if (id !== MY_ID && !isAlive(id)) { stale.push(k); }
            }
        }
        stale.forEach((k) => lsDel(k));
    } catch (_e) { /* private window */ }
}
function isReload() {
    try {
        const n = (typeof performance !== 'undefined' && performance.getEntriesByType) ? performance.getEntriesByType('navigation')[0] : null;
        return !!n && n.type === 'reload';
    } catch (_e) { return false; }
}
let visHooked = false;
function beat() { lsSet(HB_PREFIX + MY_ID, String(Date.now())); }
function startBeat() {
    beat();
    if (hbTimer) { return; }
    hbTimer = setInterval(beat, HB_EVERY_MS);
    if (hbTimer && typeof hbTimer.unref === 'function') { hbTimer.unref(); }
    if (!visHooked && typeof document !== 'undefined' && document.addEventListener) {
        visHooked = true;
        document.addEventListener('visibilitychange', () => { if (hbTimer && document.visibilityState !== 'hidden') { beat(); } });
    }
}
function stopBeat() {
    if (hbTimer) { clearInterval(hbTimer); hbTimer = null; }
    lsDel(HB_PREFIX + MY_ID);
}
function rememberBorrow(token, original) {
    try { sessionStorage.setItem(BORROW_KEY, JSON.stringify({ id: MY_ID, token: token, original: original, hasOriginal: true })); } catch (_e) { /* private window */ }
}
function forgetBorrow() {
    try { sessionStorage.removeItem(BORROW_KEY); } catch (_e) { /* private window */ }
}

/** Take borrower `id` (who held `token`) out of the ledger and put the cookie right. Safe to call for a dead tab. */
function endBorrow(id, token, fallback) {
    const ledger = readLedger();
    if (!ledger) {
        /* The shared record is missing (storage full, blocked or cleared): use the earlier value this tab kept itself, and only
           when the cookie is still this tab's own token. */
        if (fallback && fallback.known && readPresenceCookie() === token) {
            if (fallback.value) { setPresenceCookie(fallback.value); } else { clearPresenceCookie(); }
        }
        return;
    }
    delete ledger.borrowers[id];
    const live = Object.keys(ledger.borrowers).filter((k) => isAlive(k));
    const cur = readPresenceCookie();
    if (live.length) {
        /* Others are still borrowing: keep the cookie valid for them, and leave the original for the last one out. */
        for (const k of Object.keys(ledger.borrowers)) { if (!live.includes(k)) { delete ledger.borrowers[k]; } }
        /* only a LIVE tab's token is ever put back here, never the ended tab's */
        if (cur === token) { setPresenceCookie(ledger.borrowers[live[live.length - 1]]); }
        writeLedger(ledger);
        return;
    }
    /* The last borrower: the person's ORIGINAL value goes back, but only when the cookie is still one of the borrowed
       tokens (anything else was set by someone else meanwhile and is left alone). */
    const borrowed = new Set([token].concat(Object.keys(ledger.borrowers).map((k) => ledger.borrowers[k])));
    if (cur !== null && borrowed.has(cur)) {
        if (ledger.original) { setPresenceCookie(ledger.original); } else { clearPresenceCookie(); }
    }
    writeLedger(null);
}

/**
 * Borrow the presence cookie: set it to `token` now, and get back a function that gives it up. The function can be
 * called more than once; only the first call acts. (#2423: the church service screen shows song words under its own
 * pass while it is in "Words" mode, then gives the browser's earlier pass back when words are switched off, the service
 * ends or the page closes.)
 *
 * With several Words tabs open, the person's ORIGINAL value is remembered once (by the first tab) and put back only when
 * the last tab ends. If something else has set the cookie in the meantime (another tab following a service, a fresh
 * sign-in), that newer pass is left alone.
 *
 * @param {string} token the presence token the screen was given when it joined
 * @returns {() => void} restore
 */
export function swapPresenceCookie(token) {
    let ledger = readLedger();
    const cur = readPresenceCookie();
    /* worked out BEFORE the ledger is tidied: was the cookie one of the tokens tabs had borrowed (live or dead)? */
    const curWasBorrowed = !!ledger && cur !== null && Object.keys(ledger.borrowers).some((k) => ledger.borrowers[k] === cur);
    if (ledger) {
        /* forget tabs that are gone; if none is left and the cookie is no longer one of their tokens, start afresh */
        const liveIds = Object.keys(ledger.borrowers).filter((k) => isAlive(k));
        const stillBorrowed = cur !== null && Object.keys(ledger.borrowers).some((k) => ledger.borrowers[k] === cur);
        if (!liveIds.length && !stillBorrowed) { ledger = null; }
        else if (!liveIds.length) { ledger.borrowers = {}; }
        else { for (const k of Object.keys(ledger.borrowers)) { if (!liveIds.includes(k)) { delete ledger.borrowers[k]; } } }
    }
    if (!ledger) { ledger = { original: cur, borrowers: {} }; }
    else {
        /* A cookie that is not one of the borrowed tokens was set by someone else meanwhile (a fresh sign-in): it is the
           person's value now, so it is what the last tab must put back. */
        if (!curWasBorrowed) { ledger.original = cur; }
    }
    const original = ledger.original === undefined ? null : ledger.original;
    ledger.borrowers[MY_ID] = token;
    writeLedger(ledger);
    sweepHeartbeats();
    setPresenceCookie(token);
    rememberBorrow(token, original);
    startBeat();
    let done = false;
    return function restorePresenceCookie() {
        if (done) { return; }
        done = true;
        forgetBorrow();
        stopBeat();
        endBorrow(MY_ID, token, { known: true, value: original });
    };
}

/**
 * Call once when a page that borrows the cookie loads: if THIS tab borrowed it earlier and never gave it back (a crash,
 * a reload, a back-forward-cache return), give it up now. A record whose tab is still alive (a duplicated tab copies
 * sessionStorage) is left alone: it is not ours to undo.
 */
export function recoverBorrowedPresenceCookie() {
    let rec = null;
    try { rec = JSON.parse(sessionStorage.getItem(BORROW_KEY) || 'null'); } catch (_e) { rec = null; }
    if (rec && typeof rec.token === 'string') {
        if (rec.id && rec.id !== MY_ID && isAlive(rec.id) && !isReload()) {
            /* a duplicated tab inherited a copy of a live tab's record: it is not ours, so do not keep it either */
            forgetBorrow();
            return;
        }
        forgetBorrow();
        endBorrow(rec.id || MY_ID, rec.token, { known: rec.hasOriginal === true, value: typeof rec.original === 'string' ? rec.original : null });
    }
    recoverDeadLedger();
}

/**
 * A NEW tab (so no record of its own) after every borrowing tab has crashed: the shared record still lists them, but none has a
 * recent heartbeat. Nobody is left to give the pass back, so this tab puts the person's ORIGINAL value back, and only while the
 * cookie is still one of the borrowed tokens (anything else was set by someone else and is left alone).
 */
function recoverDeadLedger() {
    const ledger = readLedger();
    if (!ledger) { return; }
    const ids = Object.keys(ledger.borrowers);
    if (ids.some((k) => k === MY_ID ? !!hbTimer : isAlive(k))) { return; }   // somebody is still working: not ours to undo
    const cur = readPresenceCookie();
    const borrowed = ids.map((k) => ledger.borrowers[k]);
    if (cur !== null && borrowed.includes(cur)) {
        if (ledger.original) { setPresenceCookie(ledger.original); } else { clearPresenceCookie(); }
    }
    writeLedger(null);
}
