/**
 * iHymns — Recently Viewed History Module (#92)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * Tracks recently viewed songs in localStorage and displays them
 * on the home page for quick access. Stores the last 20 songs,
 * prevents duplicates (re-viewing moves a song to the top), and
 * provides a clear option.
 *
 * STORAGE FORMAT (localStorage key: 'ihymns_history'):
 *   [{ id: "CP-0001", title: "...", songbook: "CP", number: 1, viewedAt: "ISO" }, ...]
 *   Ordered by most recent first.
 */
import { escapeHtml, verifiedBadge } from '../utils/html.js';
import { toTitleCase } from '../utils/text.js';
import { songsExist } from '../utils/song-existence.js';
import { STORAGE_HISTORY, STORAGE_HISTORY_BACKFILLED, STORAGE_PAUSE_HISTORY, STORAGE_HISTORY_OPS_UNSENT, songbookLabel } from '../constants.js';
import { apiFetch } from '../utils/api-client.js';
import { confirmDialog } from '../utils/confirm-dialog.js';

export class History {
    /**
     * @param {object} app Reference to the main iHymnsApp instance
     */
    constructor(app) {
        this.app = app;

        /** @type {string} localStorage key */
        this.storageKey = STORAGE_HISTORY;

        /** @type {number} Maximum number of entries to store */
        this.maxEntries = 20;
    }

    /** Initialise. A removal made offline is sent again as soon as the browser is back online. */
    init() {
        try { window.addEventListener('online', () => { this.flushNow(); }); } catch { /* no window (tests) */ }
    }

    /* =====================================================================
     * W14 (#2300): PAUSE, REMOVE ONE, CLEAR
     *
     * ELI5: three controls over the Recently Viewed list. PAUSE stops this
     * browser adding to the list (and the server leaves the person's name off
     * new views, which still count for the song). REMOVE takes one song off.
     * CLEAR takes them all off. A removal that cannot reach the account right
     * now (offline) is kept in a small waiting list and sent again later; the
     * sign-out check counts it, so it is never thrown away unasked.
     * ===================================================================== */

    /** Is the person's history paused on this browser? */
    isPaused() {
        try { return localStorage.getItem(STORAGE_PAUSE_HISTORY) === 'true'; } catch { return false; }
    }

    /**
     * Pause or resume. For a signed-in person the ACCOUNT is told first (that is what makes the server leave their
     * name off new views), and this browser only changes once the account has accepted it, so the switch never
     * disagrees with the account. Signed out, it only changes this browser.
     *
     * @param {boolean} paused
     * @returns {Promise<boolean>} true when it was changed
     */
    async setPaused(paused) {
        const want = paused === true;
        if (this.app?.userAuth?.isLoggedIn?.()) {
            const r = await this._post('song_history_pause', { paused: want });
            if (!r.ok) return false;
        }
        try { localStorage.setItem(STORAGE_PAUSE_HISTORY, want ? 'true' : 'false'); } catch { return false; }
        this.app.syncStorage?.(STORAGE_PAUSE_HISTORY);   /* where the wider sync is on, other devices follow */
        return true;
    }

    /** POST a small JSON body to one action. Never throws. @returns {Promise<{ok:boolean,status:number,reason:?string}>} */
    async _post(action, body) {
        try {
            const res = await apiFetch(`${this.app.config.apiUrl}?action=${action}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...this.app.userAuth.authHeaders(),
                },
                body: JSON.stringify(body),
            });
            let reason = null;
            if (!res.ok) { try { reason = (await res.json())?.reason ?? null; } catch { /* no body */ } }
            return { ok: res.ok, status: res.status, reason };
        } catch {
            return { ok: false, status: 0, reason: null };   /* offline */
        }
    }

    /** The removals still waiting to reach the account (clean list). */
    _readOps() {
        let raw;
        try { raw = JSON.parse(localStorage.getItem(STORAGE_HISTORY_OPS_UNSENT)); } catch { return []; }
        if (!Array.isArray(raw)) return [];
        return raw.filter(o => o && (o.op === 'clear' || (o.op === 'remove' && typeof o.songId === 'string' && o.songId !== '')));
    }

    _writeOps(ops) {
        try {
            if (ops.length === 0) localStorage.removeItem(STORAGE_HISTORY_OPS_UNSENT);
            else localStorage.setItem(STORAGE_HISTORY_OPS_UNSENT, JSON.stringify(ops));
        } catch { /* blocked storage: nothing can be kept */ }
    }

    /** Keep a removal for later. A clear makes every earlier removal pointless, so it replaces them. */
    _queueOp(op) {
        const ops = this._readOps();
        if (op.op === 'clear') { this._writeOps([{ op: 'clear' }]); return; }
        if (ops.some(o => o.op === 'clear' || (o.op === 'remove' && o.songId === op.songId))) return;
        ops.push(op);
        this._writeOps(ops);
    }

    /** How many removals are waiting (read by the sign-out check). */
    pendingCount() { return this._readOps().length; }

    /** Drop from a list every entry a waiting removal has already taken off, so a pull cannot bring it back. */
    _withoutPending(list) {
        const ops = this._readOps();
        if (ops.some(o => o.op === 'clear')) return [];
        const gone = new Set(ops.map(o => o.songId));
        return (list || []).filter(h => !gone.has(h.id));
    }

    /**
     * Send what is waiting. Used on coming back online, before the home list is read, and at sign-out.
     * A refused or failed send keeps the removal; one the server says is unacceptable (a bad request) is dropped.
     *
     * @returns {Promise<boolean>} true when nothing is left waiting
     */
    async flushNow() {
        if (this._flushing) return this._flushing;
        if (this._readOps().length === 0) return true;
        if (!this.app?.userAuth?.isLoggedIn?.()) return false;   /* nothing can be sent until someone signs in */
        this._flushing = (async () => {
            for (const op of this._readOps()) {
                const r = op.op === 'clear'
                    ? await this._post('song_history_clear', {})
                    : await this._post('song_history_remove', { song_id: op.songId });
                const unacceptable = !r.ok && r.status >= 400 && r.status < 500 && r.status !== 401 && r.status !== 403 && r.status !== 409 && r.status !== 429;
                if (!r.ok && !unacceptable) return false;   /* keep it; try again later */
                this._writeOps(this._readOps().filter(o => !(o.op === op.op && o.songId === op.songId)));
            }
            return this._readOps().length === 0;
        })();
        try { return await this._flushing; } finally { this._flushing = null; }
    }

    /**
     * Remove ONE song from the list (and from the account's list for a signed-in person).
     *
     * @param {string} songId
     * @returns {Promise<boolean>} true when the account has it; false when it is waiting to be sent
     */
    async removeOne(songId) {
        this.saveAll(this.getAll().filter(h => h.id !== songId));
        if (!this.app?.userAuth?.isLoggedIn?.()) return true;
        const r = await this._post('song_history_remove', { song_id: songId });
        if (r.ok) return true;
        this._queueOp({ op: 'remove', songId });
        return false;
    }

    /**
     * Record a song view. Adds the song to the top of history,
     * removing any existing duplicate entry first.
     *
     * @param {string} songId   Song ID (e.g., 'CP-0001')
     * @param {string} title    Song title
     * @param {string} songbook Songbook abbreviation
     * @param {number} number   Song number
     */
    recordView(songId, title, songbook, number) {
        if (this.isPaused()) return;   /* W14: paused — this browser keeps no list while it is on */
        let history = this.getAll();

        /* Remove duplicate if already in history */
        history = history.filter(h => h.id !== songId);

        /* Add to the top */
        history.unshift({
            id: songId,
            title: title || '',
            songbook: songbook || '',
            number: number || 0,
            viewedAt: new Date().toISOString(),
        });

        /* Trim to max entries */
        if (history.length > this.maxEntries) {
            history = history.slice(0, this.maxEntries);
        }

        this.saveAll(history);
    }

    /**
     * Get all history entries, ordered by most recent first.
     *
     * `recordView()` dedupes on write, but localStorage may carry legacy
     * entries written before that logic existed (#549). Dedupe on read so
     * the returned list is always unique-by-id, keeping the first
     * occurrence (which is the most recent because the array is ordered
     * newest-first).
     *
     * @returns {Array} History entries — unique by id
     */
    getAll() {
        let raw;
        try {
            raw = JSON.parse(localStorage.getItem(this.storageKey)) || [];
        } catch {
            return [];
        }
        if (!Array.isArray(raw)) return [];

        const seen = new Set();
        const deduped = [];
        for (const h of raw) {
            if (!h?.id || seen.has(h.id)) continue;
            seen.add(h.id);
            deduped.push(h);
        }

        /* Legacy localStorage from before the on-write dedupe carries
           duplicates that recordView() only purges for the song currently
           being recorded. If we've just stripped any out, persist the
           clean version so subsequent reads stay cheap and other tabs
           pick up the cleanup via the storage sync. */
        if (deduped.length !== raw.length) {
            try { this.saveAll(deduped); } catch { /* best-effort */ }
        }

        return deduped;
    }

    /**
     * Save the history array to localStorage.
     *
     * @param {Array} history
     */
    saveAll(history) {
        localStorage.setItem(this.storageKey, JSON.stringify(history));
        this.app.syncStorage(this.storageKey);
    }

    /**
     * Clear all history — local cache and, for signed-in users, the
     * account's too (WS-G #1019) so the cleared state propagates across
     * devices instead of repopulating on the next pull. The account keeps
     * the view rows (they still count for the song) and only forgets whose
     * they were. A clear that cannot be sent right now (offline) is kept and
     * retried (W14), and counts as unsent at sign-out.
     *
     * @returns {Promise<boolean>} true when the account has it (or nobody is signed in)
     */
    async clearAll() {
        localStorage.removeItem(this.storageKey);
        this.app.syncStorage?.(this.storageKey);
        if (!this.app?.userAuth?.isLoggedIn?.()) return true;
        /* Suppress the next server pull for one render cycle so a SELECT
           can't beat the in-flight request below and resurrect the cleared
           rows (review #6). Set ONLY when a server request actually fires
           (logged in) so the flag can't leak across an auth boundary and
           suppress a legitimate cross-device pull on a later login. */
        this._clearedLocally = true;
        const r = await this._post('song_history_clear', {});
        if (r.ok) return true;
        this._queueOp({ op: 'clear' });
        return false;
    }

    /* =====================================================================
     * DB-FIRST SYNC (WS-G #1019)
     *
     * The server (tblSongHistory) is the source of truth for a signed-in
     * user's recently-viewed list — it's already populated by the
     * fire-and-forget song_view POST the router sends on every song open.
     * localStorage is the offline cache + the anonymous-user store.
     * ===================================================================== */

    /**
     * Fetch the signed-in user's recently-viewed list from the server,
     * mapped into the local {id, title, songbook, number, viewedAt} shape.
     * @returns {Promise<Array|null>} null on auth/network/parse failure.
     */
    async _fetchServerHistory() {
        if (!this.app?.userAuth?.isLoggedIn?.()) return null;
        try {
            const res = await apiFetch(`${this.app.config.apiUrl}?action=song_history`, {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    ...this.app.userAuth.authHeaders(),
                },
            });
            if (!res.ok) return null;
            const data = await res.json();
            if (!Array.isArray(data.history)) return null;
            return data.history.slice(0, this.maxEntries).map(h => ({
                id:       h.songId,
                title:    h.title || '',
                songbook: h.songbook || '',
                number:   h.number || 0,
                /* Prefer the server's UTC epoch → ISO-8601 UTC so it compares
                   correctly with the local cache's new Date().toISOString()
                   values. The raw MySQL TIMESTAMP string ('YYYY-MM-DD HH:MM:SS',
                   no 'T'/'Z') would sort wrong against ISO on same-day ties
                   (review #5). Falls back to the raw string if epoch absent. */
                viewedAt: h.viewedAtEpoch
                    ? new Date(h.viewedAtEpoch * 1000).toISOString()
                    : (h.viewedAt || ''),
            }));
        } catch {
            return null;
        }
    }

    /**
     * One-time push of the pre-existing LOCAL history into the server for
     * the signed-in account (e.g. songs viewed while anonymous, before this
     * device was signed in). Guarded by a per-device flag so it never
     * re-stacks rows. New views land server-side via the router's song_view
     * POST, so this only covers the backlog. Fire-and-forget on the login
     * path; safe to call repeatedly (no-op once the flag is set).
     */
    async backfillToServer() {
        if (!this.app?.userAuth?.isLoggedIn?.()) return;
        if (localStorage.getItem(STORAGE_HISTORY_BACKFILLED) === 'true') return;
        if (this.isPaused()) return;   /* W14: a paused history sends nothing (the server would refuse it anyway) */
        if (this.app.userAuth.mergeAskOpen?.()) return;   /* #2300 W8: this device's history is not sent before the person answers */
        /* In-flight guard: renderHomeSection awaits this AND triggerUserDataSync
           fires it — without the guard the two could double-POST before the
           durable flag is set. (Harmless if they did — the read path dedupes —
           but cheap to avoid.) */
        if (this._backfilling) return this._backfilling;

        this._backfilling = (async () => {
            const local = this.getAll();
            if (local.length === 0) {
                /* Nothing to push YET — do NOT mark done. A backlog that
                   appears later (anonymous views accumulated before sign-in,
                   a Settings→Import) must still get pushed on a later render.
                   The flag is set only after a real successful POST below, so
                   the no-op case stays cheaply re-attemptable (review #5). */
                return;
            }
            try {
                const res = await apiFetch(`${this.app.config.apiUrl}?action=song_history_backfill`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        ...this.app.userAuth.authHeaders(),
                    },
                    body: JSON.stringify({
                        views: local.map(h => ({ song_id: h.id, viewed_at: h.viewedAt })),
                        platform: 'web', /* PR 2a: which kind of app uploaded these */
                    }),
                });
                if (res.ok) localStorage.setItem(STORAGE_HISTORY_BACKFILLED, 'true');
            } catch {
                /* Offline — leave the flag unset so the backfill retries on a
                   later session. */
            }
        })();
        try { await this._backfilling; } finally { this._backfilling = null; }
    }

    /**
     * Render the recently viewed section on the home page.
     * Called by the router after the home page loads.
     *
     * DB-first: renders the local cache immediately (instant + works
     * offline / for anonymous users), then — when signed in — refreshes
     * from the server and mirrors the authoritative list into the cache so
     * recently-viewed is consistent across devices (WS-G #1019).
     */
    async renderHomeSection() {
        this._renderSection(this.getAll());

        /* #1329 — prune entries whose song has since been DELETED from the
           catalogue so a stale cache never renders an unresolvable id (the
           deleted "Here to Stay" the owner spotted). Self-healing: it rewrites
           the local cache. Runs for everyone (anon + signed-in); the signed-in
           server pull below is already clean (song_history INNER-JOINs tblSongs)
           and unions against this now-pruned cache. */
        await this._pruneDeletedSongs();

        if (this.app?.userAuth?.isLoggedIn?.()) {
            if (this._clearedLocally) {
                /* A clear just fired on this device; its server DELETE may not
                   have committed yet. Skip the pull for one cycle (review #6). */
                this._clearedLocally = false;
                return;
            }
            /* W14: send any waiting removal FIRST, so the pull below cannot bring a removed song back. */
            await this.flushNow();
            /* Push the local backlog FIRST so the server-pull below can't
               overwrite (and lose) un-synced anonymous history. Idempotent
               + flag-guarded, so this is a no-op once done. */
            await this.backfillToServer();

            const server = await this._fetchServerHistory();
            /* Mirror only a NON-EMPTY server list. An empty result (genuinely
               cleared, or a failed/partial fetch) must not wipe a populated
               local cache — the first render already showed it. Cross-device
               "clear" still propagates on the device that clicked it (it wipes
               local + POSTs the server clear); another device just keeps its
               cache until it clears or views something new. */
            if (server && server.length > 0) {
                /* Union with any LOCAL-ONLY entries (e.g. songs viewed while
                   offline, whose fire-and-forget song_view POST never reached
                   the server) so reconnecting doesn't silently drop them from
                   Recently Viewed (review #8). Server is still authoritative
                   for everything it knows; local-only views are additive. */
                const merged = this._withoutPending(this._unionByRecency(this.getAll(), server));
                this.saveAll(merged);       /* mirror to the local cache */
                this._renderSection(merged);
            }
        }
    }

    /**
     * Drop recently-viewed entries whose song no longer exists in the
     * catalogue (#1329), rewriting the local cache + re-rendering if anything
     * changed. No-op when the existence check can't run (offline / error) so a
     * transient failure never wipes the cache.
     */
    async _pruneDeletedSongs() {
        const items = this.getAll();
        if (!Array.isArray(items) || items.length === 0) return;
        const exists = await songsExist(this.app, items.map(h => h.id));
        if (!exists) return;                 /* check failed — keep the cache */
        const pruned = items.filter(h => h.id && exists.has(h.id));
        if (pruned.length !== items.length) {
            this.saveAll(pruned);
            this._renderSection(pruned);
        }
    }

    /**
     * Merge two recently-viewed lists, de-duped by song id keeping the most
     * recent view, newest-first, capped at maxEntries. ISO-8601 viewedAt
     * strings compare lexicographically == chronologically.
     * @param {Array} a
     * @param {Array} b
     * @returns {Array}
     */
    _unionByRecency(a, b) {
        const byId = new Map();
        for (const h of [...(b || []), ...(a || [])]) {
            if (!h || !h.id) continue;
            const existing = byId.get(h.id);
            if (!existing || (h.viewedAt || '') > (existing.viewedAt || '')) {
                byId.set(h.id, h);
            }
        }
        return [...byId.values()]
            .sort((x, y) => (y.viewedAt || '').localeCompare(x.viewedAt || ''))
            .slice(0, this.maxEntries);
    }

    /**
     * Build + insert the recently-viewed section for a given history list.
     * Removes any prior render first (idempotent re-render).
     * @param {Array} history
     */
    _renderSection(history) {
        if (!Array.isArray(history) || history.length === 0) {
            /* Empty — clear any stale section (e.g. server returned []). */
            document.getElementById('recent-songs-section')?.remove();
            return;
        }

        /* Find the insertion point on the home page */
        const homeSection = document.querySelector('.page-home');
        if (!homeSection) return;

        /* Remove existing recent section if present (prevents duplicates) */
        document.getElementById('recent-songs-section')?.remove();

        /* Build the section HTML.
           #1237 — the number badge shows a value ONLY when it's a real positive number;
           0 / null / '0' (Misc / Collection / non-official songbooks) render the badge
           EMPTY so the `.song-number-badge:empty::before` CSS shows the book glyph,
           matching the Popular list's renderPopularRow. The old `h.number ?? ''` was the
           bug: nullish-coalescing does NOT catch 0, so it printed a literal "0". */
        const section = document.createElement('div');
        section.id = 'recent-songs-section';
        section.className = 'mb-4';
        section.innerHTML = `
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h2 class="h5 mb-0">
                    <i class="fa-solid fa-clock-rotate-left me-2" aria-hidden="true"></i>
                    Recently Viewed
                </h2>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="clear-history-btn"
                        aria-label="Clear recent history">
                    <i class="fa-solid fa-xmark me-1" aria-hidden="true"></i>
                    Clear
                </button>
            </div>
            <div class="list-group" id="recent-songs-list">
                ${history.slice(0, 10).map(h => `
                    <div class="list-group-item p-0 d-flex align-items-stretch history-row" data-history-row="${escapeHtml(h.id)}">
                    <a href="/song/${escapeHtml(h.id)}"
                       class="list-group-item-action song-list-item flex-grow-1 border-0"
                       data-navigate="song"
                       data-song-id="${escapeHtml(h.id)}">
                        <span class="song-number-badge" data-songbook="${escapeHtml(h.songbook)}">${Number(h.number) > 0 ? escapeHtml(String(h.number)) : ''}</span>
                        <div class="song-info flex-grow-1">
                            <span class="song-title">${escapeHtml(toTitleCase(h.title))}${verifiedBadge(h)}</span>
                            <small class="text-muted d-block">${songbookLabel(h.songbook)}</small>
                        </div>
                        <i class="fa-solid fa-chevron-right text-muted" aria-hidden="true"></i>
                    </a>
                    <button type="button" class="btn btn-link text-muted px-3 history-remove-btn"
                            data-history-remove="${escapeHtml(h.id)}"
                            aria-label="Remove ${escapeHtml(toTitleCase(h.title))} from recently viewed">
                        <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                    </button>
                    </div>
                `).join('')}
            </div>`;

        homeSection.appendChild(section);

        /* Bind clear button: ask first (shared dialog), then clear. */
        document.getElementById('clear-history-btn')?.addEventListener('click', async () => {
            const yes = await confirmDialog({
                title: 'Clear your recently viewed songs?',
                body: 'The list is emptied on this device and, if you are signed in, on your account. Song totals are not affected.',
                confirmLabel: 'Clear',
            });
            if (!yes) return;
            section.remove();
            const done = await this.clearAll();
            this.app.showToast(done
                ? 'History cleared'
                : 'History cleared here. It will be cleared on your account when you are back online.', done ? 'info' : 'warning', done ? 2000 : 5000);
        });

        /* Bind the per-song remove buttons. No question: removing one song is easy to put back by opening it again. */
        section.querySelectorAll('[data-history-remove]').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const id = btn.getAttribute('data-history-remove');
                btn.closest('.history-row')?.remove();
                if (!section.querySelector('.history-row')) section.remove();
                const done = await this.removeOne(id);
                if (!done) this.app.showToast('Removed here. It will be removed from your account when you are back online.', 'warning', 5000);
            });
        });
    }

    /**
     * Escape HTML to prevent XSS.
     *
     * @param {string} str
     * @returns {string}
     */
}
