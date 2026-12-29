/**
 * service-screen-feed.js — the church service SCREEN follows its own service (#2423, D-135 answer 5)
 *
 * ELI5: when the big screen is set to show the words, it behaves like a very patient phone that is
 * following the service: it joins with the code on its own screen, then keeps asking "has anything
 * changed?" and hands every change (the song, the verse, a blackout) to whoever draws the words. If the
 * network blinks it just keeps showing what it last had and tries again. Only the server saying the
 * service is over (`active:false`) ends it.
 *
 * DETAILED — uses the existing anonymous endpoints `service_join` (with `role:'projector'`, which gets the
 * projector's own quicker poll budget and interval) and `service_poll` at the `pollIntervalMs` the server
 * returned. It deliberately does NOT reuse js/modules/service-follow.js: that class is the congregant's page
 * (toasts, banners, scrolling a song page). This file has no DOM and no toasts; everything it learns goes out
 * through callbacks. The device id is the browser's own with a "-screen-<random>" ending, made fresh for each screen, so the
 * screen's pass never replaces a pass the same browser holds as a congregant, and a SECOND words screen in the same
 * browser never replaces the first one's pass (the pass is unique per session and device id).
 *
 * First picture (review fix S2): the join answer is worked out BEFORE the page has set the licence cookie, so for a
 * church that holds a licence it can say "song unavailable" wrongly. So after the pass is held and the page has had
 * its `onToken` call (which sets the cookie), the feed asks ONCE more with since=0 and draws from THAT answer.
 *
 * Failure rules (so a flaky venue network never blanks the words): a network error, a 503 (maintenance or
 * busy), a 429 (too many) or an unreadable answer keeps the last words and tries again after a pause; a join
 * that cannot work yet (the code just rotated) is tried again with the screen's CURRENT code; only a join
 * answer of 410 `service_ended` or a poll answer `active:false` stops the feed and tells the page.
 * Reason words, never the server's sentence (rule #35).
 *
 * Tests: tests/test-service-screen-feed.js drives this with a pretend server.
 */
import { deviceId as browserDeviceId } from '../utils/presence-identity.js';
import { apiFetch } from '../utils/api-client.js';

const MIN_POLL_MS = 1000;
const RETRY_MS = 3000;

/**
 * @param {Object}   cfg
 * @param {() => string} cfg.getCode        the code the screen is showing right now (read again on every join try)
 * @param {(d:object) => void} cfg.onUpdate   called with the join answer, then with each CHANGED poll answer:
 *                                           {currentSongId, componentIndex, state, songUnavailable, revision}
 * @param {(token:string) => void} [cfg.onToken]   called once the screen holds a pass (for the licence cookie)
 * @param {(reason:string) => void} [cfg.onEnded]  called once when the service is over
 * @param {(text:string) => void} [cfg.onStatus]   a short plain-words line ('' = all well)
 * @param {Function} [cfg.fetchFn]          test hook; default apiFetch (js/utils/api-client.js)
 * @param {() => string} [cfg.deviceIdFn]   test hook
 * @param {Function} [cfg.setTimer]         test hook (fn, ms) => handle
 * @param {Function} [cfg.clearTimer]       test hook
 */
export function createScreenFeed(cfg) {
    /* The shared same-origin client (#1031, rule #31): it adds X-Requested-With and passes credentials, keepalive, cache and a response status through unchanged. */
    const fetchFn = cfg.fetchFn || ((...a) => apiFetch(...a));
    const setTimer = cfg.setTimer || ((fn, ms) => setTimeout(fn, ms));
    const clearTimer = cfg.clearTimer || ((h) => clearTimeout(h));
    const screenSuffix = '-screen-' + Math.random().toString(16).slice(2, 10).padEnd(8, '0');
    const devId = () => (cfg.deviceIdFn ? cfg.deviceIdFn() : browserDeviceId()) + screenSuffix;
    let gen = 0;            /* bumped by start/stop so an answer that arrives late is ignored */
    let timer = null;
    let token = null;
    let rev = 0;
    let pollMs = 1500;
    let running = false;
    let joinAnswer = null;  /* kept until the first poll has answered (fallback if that poll shows nothing changed) */
    let first = false;      /* true until the first poll after joining has been drawn */

    const status = (t) => { if (typeof cfg.onStatus === 'function') { cfg.onStatus(t); } };
    const later = (fn, ms, myGen) => { timer = setTimer(() => { if (myGen === gen) { fn(); } }, ms); };

    async function readJson(r) { try { return await r.json(); } catch (_e) { return {}; } }

    /** Best effort: tell the server a pass is no longer wanted. */
    function leave(t) {
        try {
            fetchFn('/api?action=service_leave', {
                method: 'POST', credentials: 'same-origin', keepalive: true,
                headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ presenceToken: t }),
            }).catch(() => {});
        } catch (_e) { /* best effort */ }
    }

    async function join(myGen) {
        let r = null; let d = {};
        try {
            r = await fetchFn('/api?action=service_join', {
                method: 'POST', credentials: 'same-origin', cache: 'no-store',
                headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ code: String(cfg.getCode() || ''), presenceDeviceId: devId(), role: 'projector' }),
            });
            d = await readJson(r);
        } catch (_e) { r = null; }
        if (myGen !== gen) {
            /* Stopped while the join was in flight: a pass was made for nobody, so hand it back (best effort). */
            if (d && d.ok && typeof d.presenceToken === 'string') { leave(d.presenceToken); }
            return;
        }
        if (r && r.status === 410 && d && d.reason === 'service_ended') { end('service_ended'); return; }
        if (!r || !r.ok || !d || !d.ok || typeof d.presenceToken !== 'string') {
            status('Words paused. Trying to connect again\u2026');
            later(() => join(myGen), RETRY_MS, myGen);
            return;
        }
        token = d.presenceToken;
        rev = Number.isInteger(d.revision) ? d.revision : 0;
        pollMs = Math.max(MIN_POLL_MS, Number(d.pollIntervalMs) || 1500);
        status('');
        if (typeof cfg.onToken === 'function') { cfg.onToken(token); }
        /* Do not draw from the join answer (see the note at the top): ask again now that the pass cookie is set. */
        joinAnswer = d;
        first = true;
        poll(myGen, 0);
    }

    async function poll(myGen, sinceOverride) {
        let r = null; let d = {};
        const since = (sinceOverride === undefined) ? rev : sinceOverride;
        try {
            r = await fetchFn('/api?action=service_poll&presenceToken=' + encodeURIComponent(token) + '&since=' + since, {
                method: 'GET', credentials: 'same-origin', cache: 'no-store',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
            d = await readJson(r);
        } catch (_e) { r = null; }
        if (myGen !== gen) { return; }
        if (d && d.active === false) { end(d.reason || 'service_ended'); return; }
        if (!r || !r.ok || !d || d.active !== true) {
            /* A blink: keep the last words, say so quietly, try again (the same first-picture ask if it was the first). */
            status('Words paused. Trying to connect again\u2026');
            later(() => poll(myGen, first ? 0 : undefined), Math.max(pollMs, RETRY_MS), myGen);
            return;
        }
        status('');
        if (d.changed === true) {
            if (Number.isInteger(d.revision)) { rev = d.revision; }
            first = false; joinAnswer = null;
            cfg.onUpdate(d);
        } else if (first) {
            /* Nothing has been broadcast yet (revision 0): the join answer is the whole picture. */
            first = false;
            const j = joinAnswer; joinAnswer = null;
            if (j) { cfg.onUpdate(j); }
        }
        later(() => poll(myGen), pollMs, myGen);
    }

    function end(reason) {
        running = false;
        gen++;
        clearTimer(timer);
        token = null;
        if (typeof cfg.onEnded === 'function') { cfg.onEnded(reason); }
    }

    return {
        start() {
            if (running) { return; }
            running = true;
            gen++;
            const myGen = gen;
            join(myGen);
        },
        /** Stop for good (words switched off, the page closing). Tells the server the screen has left. */
        stop() {
            const had = token;
            running = false;
            gen++;
            clearTimer(timer);
            token = null;
            if (had) { leave(had); }
        },
        isRunning() { return running; },
    };
}
