/**
 * iHymns — Service Mode congregant client (#1335 Phase 2c)
 *
 * Lets a congregant JOIN a live service by typing the rotating code shown on
 * the venue screen, then FOLLOW the songs in sync (the worship leader /
 * projection laptop broadcasts via service_broadcast). Mirrors the worship-team
 * follower in live-follow.js, but over the anonymous Service-Mode endpoints with
 * a durable per-device id (localStorage) + an opaque presence token (the gate
 * key for the Phase-3 CCLI unlock).
 *
 * Anonymous by design — no login needed to follow already-entitled content; the
 * Phase-3 unlock reads the presence token server-side. Distinct from the
 * worship-team "Live Follow" (#1268): different endpoints, a green banner, and a
 * "Join service" entry rather than the per-song "Join Live".
 */

import { apiFetch } from '../utils/api-client.js';
import { classifyJoinCode, joinMessage, JOIN_MESSAGE_NEITHER, JOIN_STOP_REASONS } from '../utils/join-reasons.js';
import { announce } from '../utils/announce.js';
import { prefersReducedMotion } from '../utils/motion.js';
/* #1770 C5 — device id + presence-cookie set/clear extracted into the
   shared util so live-follow.js's Quick-session follower can consume the
   SAME identity (CLAUDE.md modularity rule; presence-identity.js's own
   doc-comment has the full "why"). */
import { deviceId, setPresenceCookie, clearPresenceCookie } from '../utils/presence-identity.js';
/* #2073 — rounds/canon "you are here". The step SCHEDULE for a round is
   never sent over the wire (see includes/service_mode.php's own doc-block
   on serviceMode_cleanState()'s `round` key) — only the step NUMBER is.
   This end re-derives the schedule itself from the round's own data, which
   is already sitting in the DOM once the song page has rendered
   (`.page-song[data-voice-rounds]`), using the SAME pure function
   present-mode.js's projector uses — reused here rather than re-forked
   (rule #22), so the two can never disagree about what step N means. */
import { roundTimeline } from './present-mode.js';
/* #2305 W6 — what a follower sees of a running set-list service (place, next, step cards). */
import { showFollowerRun, removeFollowerRun } from './service-follow-run.js';

/* sessionStorage key carrying a pending section scroll across a FULL page load
   (the non-SPA fallback path). Not in constants.js: that file is the registry
   for DOM EVENT names (rule #31 / tests/test-event-names.js), and this is a
   storage key local to this module. */
const SF_PENDING_SCROLL = 'ihymns_sf_pending_scroll';

/* How long to wait for the song fragment to render before giving up on the
   section scroll (#1665). Generous on purpose — the failure mode of waiting
   too long is a late scroll, while the failure mode of giving up too early is
   the congregant stranded at the top of the song, which is the bug being
   fixed. */
const SF_SCROLL_TIMEOUT_MS = 5000;

const SF_POLL_MS      = 2500;                       // follower poll cadence
const SF_PRESENCE_KEY = 'ihymns_sf_presence';       // sessionStorage: {token, rev}
/* #2073 — per-DEVICE (not per-session) so a congregant's usual seat in the
   choir keeps their pick across services, the same durability class as
   `deviceId()` itself. Holds a voice NUMBER as a string, or is absent for
   "All voices" (no round-specific view). */
const SF_ROUND_VOICE_KEY = 'ihymns_round_voice';

export class ServiceFollow {
    constructor(app) {
        this.app = app;
        this.token = null;
        this.rev = 0;
        this._pollTimer = null;
        this._polling = false;
        this._pendingScroll = null;
        /* #2073 — the operator's last-broadcast `state.round` (or null when
           no round is active). Compared by id on every sync so a NEW round
           starting is announced once, not on every 2.5s poll tick. */
        this._roundState = null;
    }

    init() {
        /* Delegated entry point — any [data-action="join-service"] triggers join. */
        document.addEventListener('click', (e) => {
            const trigger = e.target && e.target.closest ? e.target.closest('[data-action="join-service"]') : null;
            if (trigger) { e.preventDefault(); this.joinService(); }
        });

        /* Resume a join across a reload (sessionStorage is per-tab). */
        try {
            const raw = sessionStorage.getItem(SF_PRESENCE_KEY);
            if (raw) {
                const saved = JSON.parse(raw);
                if (saved && saved.token) {
                    this.token = saved.token;
                    /* -1, not the saved number: after a reload the place strip has to be
                       drawn again, and the server only resends the state when it changed
                       (a session nobody has changed is at revision 0). */
                    this.rev = -1;
                    setPresenceCookie(this.token);   /* re-assert for the gate after a reload */
                    this._showBanner();
                    this._startPolling();
                }
            }
        } catch (_e) { /* ignore */ }

        /* Consume a section scroll carried across a FULL page load (#1665).
         *
         * ELI5: if the last page sent us here to look at verse 3, go to verse 3.
         *
         * This is the READ side of the sessionStorage handoff in _applyState's
         * non-SPA branch, and it is the half that was missing before: the old
         * code assigned `_pendingScroll` in three places and read it in none,
         * so a full-page-load navigation silently dropped the section every
         * time. Writing a key nothing consumes is the same bug wearing a
         * different hat, so the two halves belong in the same change.
         *
         * Removed BEFORE use, not after: if the scroll throws, the stale key
         * must not re-fire on the next navigation in this tab. */
        try {
            const pending = sessionStorage.getItem(SF_PENDING_SCROLL);
            if (pending !== null && pending !== '') {
                sessionStorage.removeItem(SF_PENDING_SCROLL);
                const idx = parseInt(pending, 10);
                /* The document has just loaded, so the fragment may still be
                   arriving — reuse the same wait-for-render path the SPA branch
                   uses rather than assuming it is present. */
                if (Number.isInteger(idx) && idx >= 0) {
                    this._pendingScroll = idx;
                    this._scrollWhenReady(idx);
                }
            }
        } catch (_e) { /* private mode — land at the top, as before */ }

        /* #1770 C6 (rule #33) — a `?svc_code=` deep link. Two emitters point
           at it: the Service-Projection join QR (manage/service-projection.php,
           live since #1339) and the Quick host's own "show code" view
           (live-follow.js, #1770 C6) — and until now NOTHING read it, the
           exact standing violation the #1770 plan's analysis flagged (P5): a
           URL parameter another page emits is a contract, and an unread one
           fails with no error, no toast, nothing to grep. init() runs on
           EVERY full load (booted once from app.js), so this fires whether
           the link opened cold or the SPA shell was already warm.
           NEVER auto-joins (Q3 default, plan §10 S6) — a prefetch, a link
           preview bot, or an accidental tap must not silently drop someone
           into a live session; the confirm below is the one-tap gate. The
           param is stripped via replaceState regardless of outcome so a
           refresh/back never re-prompts with a stale or already-used code. */
        this._readSvcCodeParam();
    }

    /**
     * Read + consume a `?svc_code=` query param (rule #33 — see init()'s
     * doc-comment for the two emitters). Strip/validate with the SAME
     * fold a typed code goes through, then hand off to a one-tap confirm
     * (`_confirmJoinFromDeepLink`) — never an auto-join.
     */
    _readSvcCodeParam() {
        let raw = '';
        try {
            raw = new URLSearchParams(window.location.search).get('svc_code') || '';
        } catch (_e) { return; }
        if (!raw) { return; }

        /* Strip the param from the address bar unconditionally — even an
           invalid/garbled code must not keep re-prompting on every back/
           forward within this tab (mirrors the #1343-B soft-canonicalise
           replaceState pattern router.js already uses elsewhere). */
        try {
            const url = new URL(window.location.href);
            url.searchParams.delete('svc_code');
            window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash);
        } catch (_e) { /* ignore — worst case the param lingers in the bar */ }

        const { code, reason } = classifyJoinCode(raw);
        if (reason) {
            /* #2423 — a link whose code can never be right used to do nothing at all (rule #33:
               an unread instruction fails silently). Say so, in the reason's own words. */
            this.app.showToast('That link’s code didn’t work. ' + joinMessage(reason), 'warning', 6000);
            return;
        }
        this._confirmJoinFromDeepLink(code);
    }

    /** One-tap confirm before joining from a scanned/linked code (never automatic). */
    async _confirmJoinFromDeepLink(code) {
        if (this.token) { return; } /* already following something — don't interrupt */
        const ok = await this.app.showConfirm(
            'Join the live session with code ' + code + '?',
            { title: 'Join live', okText: 'Join', cancelText: 'Not now', okClass: 'btn-amber-solid' }
        );
        if (!ok || this.token) { return; } /* re-check: a race could have joined another session while the dialog was open */
        await this._doJoin(code);
    }

    async joinService() {
        if (this.token) {
            this.app.showToast('You’re already following a service.', 'info');
            return;
        }
        const raw = await this.app.showPrompt('Enter the code shown on the screen:', '', {
            title: 'Join the service', placeholder: 'e.g. ABC234', codeEntry: true,
        });
        if (raw === null) { return; }
        /* Strip-then-validate (see live-follow.js): tolerate spaces, hyphens, NBSP
           and iOS smart-punctuation in a re-typed code rather than rejecting it. */
        const { code, reason } = classifyJoinCode(raw);
        if (reason) { this.app.showToast(joinMessage(reason), 'warning', 6000); return; }
        await this._doJoin(code);
    }

    /**
     * Join a church service by code. (#2423) Every refusal is read by its HTTP status plus the
     * server's `reason` word and shown in its own plain sentence. A code that is not a live
     * church-service code may be a Go Live code, so it is tried as one — once, and the two
     * answers are combined so a rotated service code is never shown as "session not found".
     *
     * @param {string} code      tidy upper-case code
     * @param {{fromLive?: boolean}} [opts] fromLive: the Go Live box sent us here, so do not send it back
     * @returns {Promise<{joined: boolean, reason: (string|null)}>}
     */
    async _doJoin(code, opts = {}) {
        try {
            const r = await this._api('service_join', { method: 'POST', body: { code: code, presenceDeviceId: deviceId() } });
            /* Maintenance/unavailable env (503) — the anonymous congregant doesn't
               bypass maintenance, so distinguish "site down" from "wrong code". */
            if (r.status === 503 || (r.data && r.data.maintenance)) {
                const why = (r.data && r.data.maintenance) ? 'down for maintenance' : 'briefly unavailable';
                this.app.showToast('iHymns is ' + why + ' — try the code again in a minute. The code is fine.', 'warning', 6000);
                return { joined: false, reason: 'unavailable' };
            }
            if (!r.httpOk || !r.data || !r.data.ok) {
                const reason = (r.data && r.data.reason) || (r.status === 429 ? 'rate_limited' : 'code_not_active');
                /* Only a "this is not a live service code" answer may be a Go Live code; every other
                   refusal (wrong site, ended, too many tries, a typo) is final and says so. */
                if (reason === 'code_not_active' && !opts.fromLive
                    && this.app.liveFollow && typeof this.app.liveFollow._doJoin === 'function') {
                    const lf = await this.app.liveFollow._doJoin(code, { fromService: true });
                    if (lf && lf.joined) { return lf; }
                    const lfReason = lf && lf.reason;
                    if (lfReason && JOIN_STOP_REASONS.includes(lfReason)) {
                        this.app.showToast(joinMessage(lfReason), 'danger', 7000);
                    } else {
                        this.app.showToast(JOIN_MESSAGE_NEITHER, 'danger', 8000);
                    }
                    return { joined: false, reason: 'neither' };
                }
                this.app.showToast(joinMessage(reason, r.data && r.data.error), 'danger', 7000);
                return { joined: false, reason };
            }
            this.token = r.data.presenceToken;
            this.rev = -1;   /* nothing is "seen" until a picture judged with the cookie has been drawn */
            try { sessionStorage.setItem(SF_PRESENCE_KEY, JSON.stringify({ token: this.token, rev: this.rev })); } catch (_e) {}
            setPresenceCookie(this.token);
            this._showBanner();
            this.app.showToast('You’re following the service.', 'success');
            await this._drawFirstPicture(r.data);
            return { joined: true, reason: null };
        } catch (_e) {
            this.app.showToast('Could not join the service (network error). Check your connection and try again.', 'danger');
            return { joined: false, reason: 'network' };
        }
    }

    /**
     * #2435 — the first picture after joining. The join answer was worked out BEFORE this page
     * had set the licence cookie, so for a licensed church it can say "song unavailable" (or
     * hide the next title) wrongly, and the next poll would say "nothing changed". So ask once
     * more with since=-1 and draw from THAT answer (-1, because a service nobody has changed is at
     * revision 0). If that ask fails, draw what the join said, but never its "unavailable"
     * verdict: the revision stays -1, so the next poll judges it again.
     *
     * @param {Object} joined  the service_join answer
     */
    async _drawFirstPicture(joined) {
        const token = this.token;
        const drawn = await this._poll(-1);
        if (!token || this.token !== token) { return; }   /* left, or the poll said it is over */
        if (!drawn) {
            this._syncRoundState(joined.state);
            showFollowerRun(joined.state && joined.state.run);
            if (joined.songUnavailable !== true) {
                this.rev = (typeof joined.revision === 'number') ? joined.revision : 0;
                try { sessionStorage.setItem(SF_PRESENCE_KEY, JSON.stringify({ token: this.token, rev: this.rev })); } catch (_e) {}
                this._applyState(joined.currentSongId, joined.componentIndex, false);
            }
        }
        this._startPolling();
    }

    leaveService(silent = false) {
        const token = this.token;
        this.token = null;
        this.rev = 0;
        this._pendingScroll = null;
        this._roundState = null;   // #2073 — a fresh join must not show a stale round
        removeFollowerRun();       // #2305 W6 — the place strip and step card go with the following
        this._stopPolling();
        try { sessionStorage.removeItem(SF_PRESENCE_KEY); } catch (_e) {}
        clearPresenceCookie();
        this._removeBanner();
        if (token) { this._api('service_leave', { method: 'POST', body: { presenceToken: token } }).catch(() => {}); }
        if (!silent) { this.app.showToast('Left the service.', 'info'); }
    }

    _startPolling() {
        this._stopPolling();
        this._pollTimer = setInterval(() => this._poll(), SF_POLL_MS);
    }
    _stopPolling() { if (this._pollTimer) { clearInterval(this._pollTimer); this._pollTimer = null; } }

    /** @param {number} [since] revision to ask from (default: the last seen). Returns true when a changed picture was drawn. */
    async _poll(since) {
        if (!this.token || this._polling) { return false; }
        this._polling = true;
        const token = this.token;
        try {
            const r = await this._api('service_poll', { method: 'GET', query: '&presenceToken=' + encodeURIComponent(token) + '&since=' + (since === undefined ? this.rev : since) });
            if (this.token !== token) { return false; }   /* left while the answer was on its way */
            /* Mid-service maintenance — notify once, keep following so updates resume. */
            if (r.status === 503 || (r.data && r.data.maintenance)) {
                if (!this._maintNotified) {
                    this._maintNotified = true;
                    this.app.showToast('Live updates paused — iHymns is briefly down for maintenance.', 'warning', 5000);
                }
                return;
            }
            this._maintNotified = false;
            const d = r.data || {};
            if (d.active === false) {
                /* #2423: a service that is over says so, and does not look like a glitch. A phone that had already
                   left (reason 'left') gets no second message. */
                this.app.showToast(d.reason === 'left' ? 'You are no longer following the service.' : 'The service has ended.', 'info');
                this.leaveService(true);
                return;
            }
            /* #2423 (D-135): a clear heads-up shortly before the end, once, instead of a silent drop. The leader may
               add time, in which case the next answer simply stops saying "ending soon". */
            if (d.endingSoon === true && !this._endingSoonShown) {
                this._endingSoonShown = true;
                this.app.showToast('This service is about to end. If the leader adds time, you will keep following.', 'warning', 8000);
            } else if (d.endingSoon === false) {
                this._endingSoonShown = false;
            }
            if (typeof d.revision === 'number' && d.active === true) {
                this.rev = d.revision;
                try { sessionStorage.setItem(SF_PRESENCE_KEY, JSON.stringify({ token: this.token, rev: this.rev })); } catch (_e) {}
            }
            if (d.changed === true) {
                this._syncRoundState(d.state);
                showFollowerRun(d.state && d.state.run);
                this._applyState(d.currentSongId, d.componentIndex, d.songUnavailable === true);
                return true;
            }
        } catch (_e) {
            /* transient — retry next tick */
        } finally {
            this._polling = false;
        }
    }

    /* Navigate to the service's current song (if different); section scroll is
       applied after the song-page render. */
    _applyState(songId, componentIndex, songUnavailable = false) {
        /* #2280 (O5) — the leader is on a song this device may not see (public-domain rule).
           The server says so with `songUnavailable`; never navigate to a page that would 404. */
        if (songUnavailable) {
            this.app.showToast('Song not available here.', 'info');
            return;
        }
        const idx = (typeof componentIndex === 'number' && componentIndex >= 0) ? componentIndex : null;
        if (!songId) { return; }
        const page = document.querySelector('.page-song');
        const current = page ? (page.dataset.songId || '').trim() : '';
        if (current && current.toUpperCase() === String(songId).toUpperCase()) {
            /* Same song, new section — the leader moved to the bridge. */
            if (idx !== null) { this._scrollToComponent(idx); }
            return;
        }
        this._pendingScroll = idx;
        if (this.app.router && typeof this.app.router.navigate === 'function') {
            this.app.router.navigate('/song/' + encodeURIComponent(songId));
            /* Wait for the song fragment to actually LAND before scrolling
               (#1665). This used to be setTimeout(…, 600) — a fixed delay
               racing an async render.
               ELI5: we now wait until the words are on the screen instead of
               guessing how long that takes.
               Detail: _scrollToComponent queries '.page-song .lyric-component'
               and silently does nothing when it matches nothing (no element,
               no scroll, no error). If the fragment had not rendered within
               600 ms — slow phone, congregation wifi, cold cache, long song —
               the congregant simply stayed at the top of the song with no
               indication anything had failed. 600 ms is comfortable on a warm
               desktop, which is exactly why this survived: it is unreproducible
               on the developer's machine and intermittent everywhere else. */
            if (idx !== null) { this._scrollWhenReady(idx); }
        } else {
            /* Full page load: the scroll target cannot survive in memory, so
               hand it to the next document via sessionStorage (#1665). This is
               what _pendingScroll was evidently designed for — it was assigned
               in three places and READ in none, so the intent existed and the
               mechanism never did. */
            try {
                sessionStorage.setItem(SF_PENDING_SCROLL, String(idx === null ? '' : idx));
            } catch (_e) { /* private mode — degrade to landing at the top */ }
            window.location.href = '/song/' + encodeURIComponent(songId);
        }
    }

    /**
     * Scroll to a component once it exists, rather than after a guessed delay.
     *
     * Polls on animation frames up to a ceiling instead of using a
     * MutationObserver: the router replaces the whole fragment in one go, so
     * there is no partial-render state to miss, and a bounded poll cannot leak
     * an observer if the navigation is abandoned mid-flight (a real case here —
     * the leader can broadcast a different song while the first is still
     * loading).
     *
     * @param {number} index  Component ordinal to scroll to.
     */
    _scrollWhenReady(index) {
        const deadline = SF_SCROLL_TIMEOUT_MS;
        let waited = 0;
        const step = () => {
            /* A newer broadcast supersedes this one — stop chasing the old
               target rather than yanking the congregant back to it. */
            if (this._pendingScroll !== index) { return; }
            const comps = document.querySelectorAll('.page-song .lyric-component');
            if (comps.length > index) {
                this._scrollToComponent(index);
                this._pendingScroll = null;
                return;
            }
            waited += 16;
            if (waited < deadline) { requestAnimationFrame(step); }
            else { this._pendingScroll = null; }   /* give up quietly; the song still shows */
        };
        requestAnimationFrame(step);
    }

    _scrollToComponent(index) {
        const comps = document.querySelectorAll('.page-song .lyric-component');
        const el = comps && comps.length > index ? comps[index] : null;
        if (!el || typeof el.scrollIntoView !== 'function') { return; }

        /* Honour reduced motion (#1646 item 3).
           ELI5: if the user asked the site not to animate, don't animate.
           Detail: `scroll-behavior: auto !important` in the reduced-motion CSS
           does NOT override a behavior passed as a scrollIntoView OPTION — the
           argument wins. So this path animated regardless of the preference,
           and worse, it is REMOTELY triggered: a congregant with a vestibular
           disorder got animated scrolling they had explicitly opted out of,
           at a moment they did not initiate. router.js already checks this
           for exactly this reason; this now matches it — and (a11y audit
           L7, 2026-08-30) also honours the OS-level prefers-reduced-motion
           media query via the shared js/utils/motion.js helper, not just
           the in-app toggle. */
        el.scrollIntoView({
            behavior: prefersReducedMotion() ? 'auto' : 'smooth',
            block: 'start',
        });

        /* Announce the section change (#1646 item 3, WCAG 4.1.3).
           A blind congregant following a live service previously heard NOTHING
           when the leader moved to the bridge — they fell silently out of sync
           mid-service with no way to tell it had happened. A scroll is a purely
           visual event; this is the non-visual equivalent. */
        const label = (el.querySelector('.lyric-label')?.textContent || '').trim();
        announce(label ? `Now at ${label}` : `Now at section ${index + 1}`);
    }

    _showBanner() {
        if (!this.token) { return; }
        let bar = document.getElementById('service-follow-banner');
        if (!bar) {
            bar = document.createElement('div');
            bar.id = 'service-follow-banner';
            bar.setAttribute('role', 'status');
            /* Green — visually distinct from the worship-team (blue) Live Follow banner. */
            bar.style.cssText = 'position:fixed;left:0;right:0;bottom:0;z-index:1080;'
                + 'background:#198754;color:#fff;text-align:center;padding:0.4rem 1rem;'
                + 'font-size:0.85rem;line-height:1.3;box-shadow:0 -2px 8px rgba(0,0,0,.2);'
                + 'padding-bottom:calc(0.4rem + env(safe-area-inset-bottom, 0px));';
            document.body.appendChild(bar);
        }
        bar.innerHTML = '';
        const label = document.createElement('span');
        label.innerHTML = '<i class="fa-solid fa-tower-broadcast me-1" aria-hidden="true"></i>Following the service live ';
        const leave = document.createElement('button');
        leave.type = 'button';
        leave.className = 'btn btn-sm btn-light ms-2';
        leave.style.cssText = 'padding:0.05rem 0.5rem;font-size:0.78rem;';
        leave.textContent = 'Leave';
        leave.addEventListener('click', () => this.leaveService(false));
        bar.appendChild(label);
        bar.appendChild(leave);
    }

    _removeBanner() {
        const bar = document.getElementById('service-follow-banner');
        if (bar && bar.parentNode) { bar.parentNode.removeChild(bar); }
    }

    /**
     * #2073 — react to a broadcast's `state.round` (or its absence). Only
     * ANNOUNCES on a genuinely NEW round starting (compared by id), never on
     * every 2.5s poll tick that merely repeats the same one — this method
     * runs on every poll response, changed or not.
     *
     * @param {?Object} state  The decoded `state` object from service_poll /
     *                         service_join (may be null/undefined/malformed
     *                         — every shape here degrades to "no round").
     */
    _syncRoundState(state) {
        const round = (state && typeof state === 'object' && state.round && typeof state.round.id === 'number' && state.round.id > 0)
            ? state.round
            : null;
        const isNewRound = !!round && (!this._roundState || this._roundState.id !== round.id);
        this._roundState = round;
        this._renderRoundRow();
        if (isNewRound) {
            announce('The leader started a round.');
        }
    }

    /**
     * Read the CURRENTLY-displayed song page's own `.page-song[data-voice-rounds]`
     * (the same attribute present-mode.js's projector reads) and find the ONE
     * entry matching `roundId`. Returns null on anything short of a clean
     * match — an un-migrated install, a song with no rounds, the follower
     * being on a different page than the one the round belongs to, or the
     * fragment simply not having rendered yet — every one of those is a
     * silent "nothing to show yet", never an error.
     *
     * @param {number} roundId
     * @returns {?Object} the round's own shape, straight off the DOM
     */
    _resolveRoundFromDom(roundId) {
        try {
            const pageEl = document.querySelector('.page-song[data-voice-rounds]');
            if (!pageEl) { return null; }
            const parsed = JSON.parse(pageEl.dataset.voiceRounds);
            if (!Array.isArray(parsed)) { return null; }
            return parsed.find((r) => r && r.id === roundId) || null;
        } catch (_e) {
            return null;
        }
    }

    _loadRoundVoiceChoice() {
        try {
            const raw = localStorage.getItem(SF_ROUND_VOICE_KEY);
            const n = parseInt(raw, 10);
            return (Number.isInteger(n) && n > 0) ? n : null;
        } catch (_e) { return null; }
    }

    _saveRoundVoiceChoice(n) {
        try {
            if (n) { localStorage.setItem(SF_ROUND_VOICE_KEY, String(n)); }
            else { localStorage.removeItem(SF_ROUND_VOICE_KEY); }
        } catch (_e) { /* private mode — the choice just doesn't persist */ }
    }

    /**
     * Draw (or remove) the small "you are here" row inside the green
     * follow banner. Deliberately renders NOTHING — not even a placeholder —
     * when the round's own voice list can't be resolved from the DOM yet
     * (see `_resolveRoundFromDom()`): a control pointing at nothing is worse
     * than no control, matching this codebase's usual degrade posture.
     */
    _renderRoundRow() {
        const bar = document.getElementById('service-follow-banner');
        if (!bar) { return; }   // no active follow — nothing to attach to
        let row = document.getElementById('service-follow-round-row');

        if (!this._roundState) {
            if (row && row.parentNode) { row.parentNode.removeChild(row); }
            return;
        }

        const round = this._resolveRoundFromDom(this._roundState.id);
        if (!round || !Array.isArray(round.voices) || round.voices.length === 0) {
            if (row && row.parentNode) { row.parentNode.removeChild(row); }
            return;
        }

        if (!row) {
            row = document.createElement('div');
            row.id = 'service-follow-round-row';
            row.style.cssText = 'margin-top:0.3rem;display:flex;align-items:center;justify-content:center;gap:0.5rem;flex-wrap:wrap;';
            bar.appendChild(row);
        }
        row.innerHTML = '';

        const selectLabelId = 'service-follow-round-voice-label';
        const label = document.createElement('span');
        label.id = selectLabelId;
        label.textContent = 'Your voice:';

        const select = document.createElement('select');
        select.className = 'form-select form-select-sm d-inline-block w-auto';
        select.setAttribute('aria-labelledby', selectLabelId);
        const allOpt = document.createElement('option');
        allOpt.value = '';
        allOpt.textContent = 'All voices';
        select.appendChild(allOpt);
        round.voices.forEach((v) => {
            const opt = document.createElement('option');
            opt.value = String(v.number);
            opt.textContent = (v.label && String(v.label).trim()) ? v.label : ('Voice ' + v.number);
            select.appendChild(opt);
        });

        const savedChoice = this._loadRoundVoiceChoice();
        const validChoice = round.voices.some((v) => v.number === savedChoice) ? savedChoice : null;
        select.value = validChoice !== null ? String(validChoice) : '';

        const status = document.createElement('span');
        status.className = 'small';

        function updateStatus(self) {
            const chosen = select.value ? parseInt(select.value, 10) : null;
            status.textContent = self._roundStatusText(round, chosen);
        }

        select.addEventListener('change', () => {
            const chosen = select.value ? parseInt(select.value, 10) : null;
            this._saveRoundVoiceChoice(chosen);
            updateStatus(this);
            announce(status.textContent);
        });

        updateStatus(this);

        row.appendChild(label);
        row.appendChild(select);
        row.appendChild(status);
    }

    /**
     * "You are here: Voice 2 — waiting to enter" / "…singing: <line>" /
     * "…finished". No voice picked -> a plain "Round in progress" (nothing
     * to be "here" about yet). Re-derives the step's line assignments via
     * `roundTimeline()` — the SAME pure function present-mode.js's
     * projector uses (rule #22) — from data the round's own DOM entry
     * already carries, so this can never disagree with what the projector
     * itself would show for the same step.
     *
     * KNOWN, FLAGGED GAP: `.page-song[data-voice-rounds]` does not carry a
     * round's own timesThrough/bpm/beatsPerLine or a voice's own
     * entryBasis/entryBeats yet (see present-mode.js's own header) — this
     * mirrors that file's identical defaulting so the two stay consistent
     * with each other even while both are working from an incomplete
     * upstream shape.
     *
     * @param {Object} round      one entry from `.page-song[data-voice-rounds]`
     * @param {?number} chosenVoiceNumber
     */
    _roundStatusText(round, chosenVoiceNumber) {
        if (!chosenVoiceNumber) { return 'Round in progress.'; }
        const voicesForTimeline = (round.voices || []).map((v) => ({
            number: v.number,
            entryBasis: (v.entryMs !== null && v.entryMs !== undefined) ? 'ms' : 'lines',
            entryLines: v.entryLines || 0,
            entryBeats: null,
            entryMs: (v.entryMs !== null && v.entryMs !== undefined) ? v.entryMs : null,
            timesThrough: null,
        }));
        const timeline = roundTimeline(
            { timesThrough: null, endingMode: round.endingMode, bpm: null, beatsPerLine: null, codaLineIds: round.codaLineIds || [] },
            voicesForTimeline,
            round.lineIds || [],
            {},
            {}
        );
        const total = timeline.steps.length;
        if (total === 0) { return 'Round in progress.'; }
        const step = Math.max(0, Math.min((this._roundState && this._roundState.step) || 0, total - 1));
        const stepData = timeline.steps[step];
        const mine = (stepData.voices || []).find((v) => v.n === chosenVoiceNumber);
        const label = 'Voice ' + chosenVoiceNumber;
        if (!mine || mine.line === -1) { return 'You are here: ' + label + ' — waiting to enter.'; }
        if (mine.line === -2) { return 'You are here: ' + label + ' — finished.'; }
        return 'You are here: ' + label + '.';
    }

    /* Anonymous same-origin call. X-Requested-With satisfies the api.php CSRF
       guard; no auth header (congregant isn't logged in). */
    async _api(action, opts) {
        opts = opts || {};
        const url = '/api?action=' + action + (opts.query || '');
        const init = { method: opts.method || 'GET', headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' };
        if (opts.body) { init.headers['Content-Type'] = 'application/json'; init.body = JSON.stringify(opts.body); }
        const res = await apiFetch(url, init);
        let data = {};
        try { data = await res.json(); } catch (_e) {}
        return { httpOk: res.ok, status: res.status, data: data };
    }
}
