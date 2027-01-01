/**
 * service-broadcast.js — Service Mode BROADCASTER console (#1335 Phase 2b/2c).
 *
 * The shared driver UI an OPERATOR uses to push the congregation's current song
 * to every joined device. It is consumed by BOTH broadcaster front-ends — the
 * projection laptop (manage/service-projection.php) and a separate leader device
 * (manage/service-lead.php) — so the search / section-nav / broadcast logic lives
 * in ONE place (CLAUDE.md modularity rule #1 + rule #26 "never re-fork the helper
 * core"). The matching server endpoint is `service_broadcast` in api.php, which
 * the api.php comment notes "serves BOTH broadcaster mechanisms".
 *
 * Protocol (mirrors live-follow.js's host side): the operator picks a song +
 * advances sections; each change POSTs {sessionId, songId, componentIndex} to
 * `service_broadcast`, which bumps tblLiveFollowSessions.StateRevision. Joined
 * congregants (service-follow.js) short-poll `service_poll` and mirror the song,
 * scrolling to the broadcast section (`.lyric-component` nth-child, by index).
 *
 *   - songId       : a tblSongs.SongId ('MP-1008') from the slim index
 *                    (/api?action=songs_index — DB-direct, lightweight; rule #17).
 *   - componentIndex : 0-based index into the song's components in RENDER order
 *                    (arrangement-projected — see service-sections.js), matching the
 *                    order song.php renders `.lyric-component` 1:1 so the
 *                    congregant's scrollIntoView lands on the right verse/chorus
 *                    even when the song has a custom arrangement (#160).
 *
 * Auth: operator pages carry the same-origin `ihymns_auth` cookie, which api.php
 * accepts; the injected `apiCall` only needs the X-Requested-With CSRF header
 * (the #293 pattern). The module never sees a credential.
 *
 * Docs: MDN fetch — https://developer.mozilla.org/docs/Web/API/Fetch_API
 *       Bootstrap 5 utilities — https://getbootstrap.com/docs/5.3/
 *
 * #1594 part 2 — the song picker below is now keyboard-navigable
 * (ArrowUp/Down/Home/End + ARIA: role=combobox/listbox/option,
 * aria-selected, aria-activedescendant) via the shared
 * window.iHymnsComboboxA11y helper (imported for its side effect only —
 * see combobox-a11y.js's own doc-comment). CONSERVATIVE BY DESIGN — this
 * drives a LIVE congregation display, so unlike every other #1594 part-2
 * call site this one deliberately does NOT adopt Tab-commit: tabbing out
 * of the search box still just moves focus, exactly as before, rather
 * than risking an accidental broadcast to a live room from an unintended
 * Tab press. Enter's pre-existing behaviour is also fully preserved when
 * no arrow key has been touched (broadcasts the first rendered result,
 * same as before this migration) — Enter only commits a DIFFERENT
 * (arrow-highlighted) result when the operator explicitly navigated to
 * one.
 */
import './combobox-a11y.js';
/* #2423 — the ONE place a section number is turned into a section (shared with the big screen's words). */
import { projectSections, sectionLabel } from './service-sections.js';
/* #2423 — running a service from a set list: the ONE set of pure rules the set-list screen already uses. */
import {
    buildServiceSequence, buildRunningOrder, buildRunBlock, findPlace, stepPlace, describePlace,
    serviceCountNoun, unplacedWarning,
} from './service-run.js';

/* Max search rows rendered at once — keeps the picker snappy on a ~14k-row index
   without a virtual list (the operator types to narrow long before this bites). */
const SB_MAX_RESULTS = 40;

/* #1594 part 2 — id prefix for the shared a11y helper. A module-scope
   counter (rather than a hardcoded string) in case a future page ever
   mounts more than one ServiceBroadcaster at once — mirrors
   place-search.js's own instanceSeq pattern. */
let sbInstanceSeq = 0;

export class ServiceBroadcaster {
    /**
     * @param {Object}   cfg
     * @param {Function} cfg.apiCall  async (action, {method,query,body}) -> parsed JSON.
     *                                 Supplied by the host page (cookie-authed operator call).
     * @param {number}   cfg.sessionId  the live service session to drive.
     * @param {HTMLElement} cfg.mount   container the console renders into.
     * @param {Function} [cfg.onSessionEnded]  called when the server reports the
     *                                 session is gone (404/ended) so the page can tear down.
     * @param {boolean}  [cfg.runEnabled=false]  #2423: offer "Choose a set list" and run the service from it.
     *                                 False (the default) leaves the console exactly as it was.
     */
    constructor(cfg) {
        this.apiCall   = cfg.apiCall;
        this.sessionId = cfg.sessionId;
        this.mount     = cfg.mount;
        this.onSessionEnded = typeof cfg.onSessionEnded === 'function' ? cfg.onSessionEnded : () => {};

        this.index        = [];     // slim song index [{id,number,title,songbook,songbookName}, …]
        this.currentSong  = null;   // {id, title, components:[…], arrangement:[…]} being broadcast
        this.sections     = [];     // components in RENDER order (arrangement-projected) — see service-sections.js
        this.currentIndex = 0;      // index INTO this.sections that is broadcast
        this._lastKey     = '';     // "songId|idx|state" de-dupe — don't re-POST an unchanged state (#2423: the state is part of the key)
        this._els         = {};     // cached DOM handles
        this._destroyed   = false;

        /* #2423 — running from a set list. `place` is a SLOT NUMBER in `order` (never a song id: the same song can be
           in the list twice, rule #51). -1 = the list is chosen but the service has not started. `offList` = the song
           now showing was found by search and is not in the list; Next carries on from the last place. */
        this.runEnabled = cfg.runEnabled === true;
        this.setlists   = null;     // the leader's set lists [{id,name,songs,plan}], once loaded
        this.runList    = null;     // the chosen list
        this.order      = [];       // buildRunningOrder() of the chosen list (songs and cue steps)
        this.unplaced   = [];
        this.place      = -1;
        this.offList    = false;
        this.showOrder  = true;     // the "Show the order" switch: followers get an Order button
        this._round     = null;     // #2073 round step (set by the page through setRound)
        this._lastSongId = null;    // what was last broadcast, so a state-only change (round, show order) can resend it
        this._lastIndex  = null;
        this._seq       = 0;        // order of queued changes
        this._navTok    = 0;        // counts real song/step picks; a state-only change that was waiting on a read gives way to a newer pick
        this._endedSeen = false;    // the server has said the service is over
        this._selTok    = 0;        // an answer for an earlier song pick is ignored
        /* #2436: the server's state number as it was the last time the service was where THIS device put it (from a read or a
           successful send). Sent back with a state-only change so the server can refuse it if another leader has moved. */
        this._revision  = null;

        /* #1594 part 2 — picker keyboard-highlight state (-1 = none).
           NOT auto-highlighted on render/open — see the module doc-comment
           above for why: Enter with nothing explicitly arrowed-to must
           keep broadcasting the first result exactly as it did before
           this migration. */
        this._pickerActiveIndex = -1;
        this._idPrefix = 'sb-picker-' + (++sbInstanceSeq);
    }

    /** Load the song index + paint the console. Safe to await; failures degrade gracefully. */
    async init() {
        this._render();
        try {
            const d = await this.apiCall('songs_index', { method: 'GET' });
            this.index = (d && Array.isArray(d.songs)) ? d.songs : [];
        } catch (_e) {
            this.index = [];
        }
        if (this._els.search) {
            this._els.search.placeholder = this.index.length
                ? ('Search ' + this.index.length + ' songs…')
                : 'Song list unavailable';
        }
        if (this.runEnabled) {
            await this._loadSetlists();
            await this._readResume();
            if (!this._destroyed) {
                /* keep the read-only "Now on the service" line fresh while another leader device may be moving the service */
                this._nowTimer = setInterval(() => { this._readResume(); }, 15000);
                if (this._nowTimer && typeof this._nowTimer.unref === 'function') { this._nowTimer.unref(); }
            }
        }
    }

    /**
     * Show where the service is, as TEXT ONLY (#2423 review round 2). The server keeps the song and step the service is on; this
     * reads it and says "Now on the service: ..." so a leader who reloads, or opens a second device, can see it. It never sets the
     * place, the de-dupe key or a pick, and never sends anything: restoring a set-list place by guessing could put a wrong song on
     * every phone (rule #51 — never guess a position). The leader taps a row in the order, or Next after choosing, to set the place.
     */
    async _readResume() {
        const cur = await this._readCurrent();
        if (this._destroyed || !cur) { return null; }
        /* Only a picture that is still OURS may move the number on: taking another leader's would let our next change pass. */
        if (this._isMine(cur)) { this._noteRevision(cur.revision); }
        let text = '';
        if (cur.run && cur.run.currentKind === 'cue' && cur.run.currentLabel) {
            text = String(cur.run.currentLabel);
        } else if (cur.songId) {
            const meta = this.index.find((x) => String(x.id) === String(cur.songId));
            text = meta && meta.title ? String(meta.title) : String(cur.songId);
        }
        this._serviceNow = text;
        this._serviceMine = this._isMine(cur);
        this._renderServiceNow();
        return cur;
    }

    /** Remember the server's state number (it only ever goes up, so an answer that arrives late cannot wind it back). */
    _noteRevision(n) {
        if (Number.isInteger(n) && (this._revision === null || n > this._revision)) { this._revision = n; }
    }

    /** Ask the server where the service is now. null = could not be read (or the extras are off, so there is no answer). */
    async _readCurrent() {
        try {
            const d = await this.apiCall('service_code_current', { method: 'GET', query: '&sessionId=' + encodeURIComponent(String(this.sessionId)) });
            /* The reason word says the service is over (rule #35): close the console, do not say "could not check". */
            if (d && d.reason === 'session_ended') {
                if (!this._endedSeen && !this._destroyed) { this._endedSeen = true; this._setStatus(''); this.onSessionEnded(); }
                return null;
            }
            return d && d.ok && d.current && typeof d.current === 'object' ? d.current : null;
        } catch (_e) { return null; }
    }

    /** The comparable shape of a place: song, section, set-list place and kind. Used for BOTH what the server holds and what this device sent. */
    _sigOf(songId, componentIndex, run) {
        return JSON.stringify([
            songId ? String(songId) : null,
            (componentIndex === undefined || componentIndex === null) ? null : Number(componentIndex),
            run ? Number(run.position) : null,
            run ? (run.currentKind === 'cue' ? 'cue' : 'song') : null,
        ]);
    }

    /** Is the service still on what THIS device last sent? (A device that has sent nothing is "on it" only while the service is empty.) */
    _isMine(cur) {
        const now = this._sigOf(cur.songId, cur.componentIndex, cur.run);
        return now === (this._sentSig || this._sigOf(null, null, null));
    }

    /**
     * Before a change that only alters the state (choosing a list, "Show the order", a round step, a clear): read the service and
     * allow the send ONLY if it is still on what this device last sent. Another leader device may have moved it; blindly resending
     * the older song would drag everyone back. When it has moved, nothing is sent and the read-only line says where the service is.
     * With the set-list extras off there is no `current` to read, so the old behaviour stands.
     * @returns {Promise<boolean>} true = go ahead and send
     */
    async _stillMine(tok) {
        const st = await this._mineState();
        if (this._destroyed) { return false; }
        if (tok !== undefined && this._navTok !== tok) { return false; }   // a newer pick took over while we were reading: say nothing
        this._explain(st);
        return st === 'mine';
    }

    /** Where does the service stand against what this device last sent? 'mine' | 'moved' | 'unknown' (could not read) | 'ended'. */
    async _mineState() {
        if (!this.runEnabled) { return 'mine'; }
        const cur = await this._readResume();
        if (this._destroyed) { return 'unknown'; }
        if (!cur) { return this._endedSeen ? 'ended' : 'unknown'; }
        return this._isMine(cur) ? 'mine' : 'moved';
    }

    /** Say, in plain words, why nothing was sent. */
    _explain(st) {
        /* The screens no longer show what this device last sent, so picking that same song again must send it. */
        if (st === 'moved') { this._lastKey = ''; }
        if (st === 'unknown') { this._setStatus('Could not check where the service is, so nothing was sent. Try again.'); }
        else if (st === 'moved') { this._setRunNote('The service has moved on from this device (another leader changed it). Nothing was sent. Tap the song you are on.'); }
    }

    /** The read-only "Now on the service" line. Hidden once this device has sent something of its own. */
    _renderServiceNow() {
        const el = this._els && this._els.serviceNow;
        if (!el) { return; }
        const show = !!this._serviceNow && this._serviceMine === false;
        el.textContent = show ? 'Now on the service: ' + this._serviceNow : '';
        el.hidden = !show;
    }

    /** Tear down timers/handlers + clear the DOM (host calls on end / unload). */
    destroy() {
        this._destroyed = true;
        clearTimeout(this._retryTimer);
        if (this._nowTimer) { clearInterval(this._nowTimer); this._nowTimer = null; }
        if (this._onlineHook && typeof window !== 'undefined') { window.removeEventListener('online', this._onlineHook); }
        if (this.mount) { this.mount.innerHTML = ''; }
    }

    /* ----------------------------------------------------------------- drive -- */

    /**
     * Pick a song: fetch its components (for the section list), broadcast section 0.
     * #2423: `opts.slot` (a set-list slot number) says which place in the chosen list this pick is. A song found by
     * search is looked up in the list by the PLACE rules (findPlace); if it is not in the list the place stays where it
     * was and the leader is told it is off the list.
     */
    async selectSong(songId, opts) {
        if (!songId) { return; }
        const tok = ++this._selTok;
        let song = null;
        try {
            const d = await this.apiCall('song_detail', { method: 'GET', query: '&id=' + encodeURIComponent(songId) });
            song = d && d.song ? d.song : null;
        } catch (_e) { /* fall through to a title-only entry */ }
        if (tok !== this._selTok || this._destroyed) { return; }   // a newer pick arrived while this one was loading

        if (!song) {
            /* Detail fetch failed — still broadcast by id with a single section so
               the operator isn't blocked (the congregant just won't section-scroll). */
            const meta = this.index.find((s) => String(s.id) === String(songId));
            song = { id: songId, title: meta ? meta.title : songId, components: [] };
        }
        this.currentSong  = song;
        this.sections     = projectSections(song);
        this.currentIndex = 0;
        this._round       = null;   // a new song starts with no round (the page offers it again if the song has one)
        if (this.runEnabled && this.order.length) {
            if (opts && Number.isInteger(opts.slot) && this.order[opts.slot]) {
                this.place = opts.slot; this.offList = false;
            } else {
                const hit = findPlace(this.order, String(song.id || songId), this.place);
                if (hit >= 0) { this.place = hit; this.offList = false; } else { this.offList = true; }
            }
        }
        this._renderNowPlaying();
        this._renderRun();
        this._closePicker();
        await this.broadcast(song.id || songId, 0);
    }

    /** Advance / rewind the broadcast section within the current song. */
    nextSection() { this._goSection(this.currentIndex + 1); }
    prevSection() { this._goSection(this.currentIndex - 1); }

    _goSection(idx) {
        if (!this.currentSong || !this.currentSong.id) { return; }   // nothing to move within on a step card
        const count = this.sections.length;
        const max = count > 0 ? count - 1 : 0;
        const next = Math.max(0, Math.min(max, idx));
        if (next === this.currentIndex && next !== 0) { return; }
        this.currentIndex = next;
        /* Moving to a section sends a state with NO round, exactly as before the set-list work (review fix S5): a round step
           belongs to the section it was set on. The page's round panel offers it again if the leader wants it there. */
        this._round = null;
        this._highlightSection();
        this.broadcast(this.currentSong.id, next);
    }

    /**
     * POST one broadcast. De-dupes unchanged state so a re-render can't re-POST.
     *
     * #2423 (R5/R6/R7): ONLY an answer that says the service itself is over (reason word
     * `session_ended`, sent with a 404/409) closes the console. Every other failure (the
     * connection dropped, the server was busy, a rate limit, a refused song) keeps the
     * controls open, says so in plain words in the status line, and — for the failures
     * that can pass — tries again, newest change only. Nothing is decided from the
     * server's sentence (rule #35); the reason word is the contract.
     *
     * #2423 (run from a set list): a change with NO song is allowed when a set-list place exists (a cue step such
     * as Prayer has no song); the body's `state` is built at the moment of sending by the ONE builder _buildState(),
     * so a retry carries the newest place, not the one from when the change was first queued.
     */
    async broadcast(songId, componentIndex, opts) {
        if (this._destroyed) { return; }
        if (!songId && !this._buildState().run) { return; }
        const stateOnly = !!(opts && opts.stateOnly);
        if (!stateOnly) { this._navTok++; }
        this._lastSongId = songId || null;
        this._lastIndex  = (componentIndex === undefined) ? null : componentIndex;
        this._renderServiceNow();
        const key = this._keyFor(songId || null, this._lastIndex);
        if (key === this._lastKey && !this._pending) { return; }
        this._pending = { songId: songId || null, componentIndex: this._lastIndex, seq: ++this._seq, stateOnly: stateOnly, undo: (opts && opts.undo) || null };
        await this._flush();
    }

    /**
     * What the service state holds besides the song: where the leader is in the set list (`run`) and the round step
     * (`round`). The ONE builder every send goes through (the server replaces the whole state on each send, so a
     * second, partial builder would silently drop the other half).
     * @returns {{run: ?object, round: ?object}}
     */
    _buildState() {
        let run = null;
        if (this.runEnabled && this.order.length && this.place >= 0 && !this.offList) {
            run = buildRunBlock(this.order, this.place, this.showOrder);
        }
        return { run: run || null, round: this._round || null };
    }

    /** The `state` for the request body, or undefined when there is nothing to carry (the body is then byte-for-byte the old one). */
    _stateBody() {
        const st = this._buildState();
        if (!st.run && !st.round) { return undefined; }
        const out = {};
        if (st.run) { out.run = st.run; }
        if (st.round) { out.round = st.round; }
        return out;
    }

    _keyFor(songId, componentIndex) {
        const st = this._stateBody();
        return songId + '|' + componentIndex + (st ? '|' + JSON.stringify(st) : '');
    }

    /** The round step changed (null clears it): resend the SAME song and section with the new state. */
    async setRound(round) {
        /* A step card has no round: a late round step (a still-running auto-play) must not put a round onto it (review fix M3). */
        if (round && !this.currentSong) { return; }
        const before = this._round;
        const tok = this._navTok;
        this._round = round || null;
        const undo = () => { if (this._navTok === tok) { this._round = before; } };
        const sent = await this.resend({ undo: undo });
        /* Only roll back if no newer song pick has happened meanwhile: that pick already set its own round (review fix S4). */
        if (sent === false) { undo(); }
    }

    /**
     * Send the current song and section again because only the state changed (round, "Show the order").
     * Guarded (#2423 review round 3): nothing is sent if another leader device has moved the service. Resolves false then.
     */
    async resend(opts) {
        if (!(await this._stillMine(this._navTok))) { return false; }
        await this.broadcast(this._lastSongId, this._lastIndex, { stateOnly: true, undo: opts && opts.undo });
        return true;
    }

    /** Send the newest waiting change; on a passable failure schedule another try. */
    async _flush() {
        if (this._destroyed || !this._pending || this._sending) { return; }
        this._sending = true;
        clearTimeout(this._retryTimer);
        const sent = this._pending;
        /* A state-only change (show order, round, clear) that failed once and is now being retried carries an OLD song. Another leader
           may have moved the service meanwhile, so read first; if it has moved, drop it rather than drag everyone back (review fix S1). */
        if (sent.stateOnly && sent.tried) {
            const st = await this._mineState();
            if (this._destroyed) { this._sending = false; return; }
            if (!this._pending || this._pending.seq !== sent.seq) { this._sending = false; if (this._pending) { await this._flush(); } return; }
            if (st === 'moved' || st === 'ended') {
                this._sending = false;
                this._pending = null;
                this._retryCount = 0;
                this._setStatus('');
                this._explain(st);
                if (typeof sent.undo === 'function') { sent.undo(); }
                return;
            }
            if (st === 'unknown') {
                /* cannot tell where the service is: send nothing, try again later */
                this._sending = false;
                this._retryCount = (this._retryCount || 0) + 1;
                this._setStatus('Not sent yet. Trying again\u2026');
                this._retryTimer = setTimeout(() => this._flush(), Math.min(15000, 2000 * Math.pow(2, Math.min(this._retryCount - 1, 3))));
                return;
            }
        }
        const state = this._stateBody();              // built NOW, so a retry carries the newest place
        if (!sent.songId && !state && !sent.clear) {
            /* A queued step card whose place has since gone (the set list was dropped): sending it now would blank the whole
               service for everyone. Nothing to send (review fix M2). */
            this._sending = false;
            if (this._pending && this._pending.seq === sent.seq) { this._pending = null; }
            return;
        }
        const key = this._keyFor(sent.songId, sent.componentIndex);
        const body = { sessionId: this.sessionId, songId: sent.songId, componentIndex: sent.componentIndex };
        if (state) { body.state = state; }
        /* #2436: only a state-only change is conditional; a new song or section always wins. Without the set-list extras
           nothing can be read back after a lost answer, so no number is sent there. */
        if (sent.stateOnly && this.runEnabled && this._revision !== null) { body.expectedRevision = this._revision; }
        let verdict = 'retry';
        let reason = '';
        try {
            const d = await this.apiCall('service_broadcast', { method: 'POST', body: body });
            if (d && d.ok) { verdict = 'ok'; this._noteRevision(d.revision); }
            else if (d && d.reason === 'session_ended') { verdict = 'ended'; }
            else if (d && d.reason === 'state_moved') { verdict = 'moved'; }
            else {
                reason = (d && d.reason) || '';
                verdict = (reason === 'not_authorised' || reason === 'unknown_song') ? 'stop' : 'retry';
            }
        } catch (_e) { verdict = 'retry'; }
        this._sending = false;
        if (this._destroyed) { return; }

        const stillNewest = () => !!this._pending && this._pending.seq === sent.seq;
        if (verdict === 'ok') {
            this._lastKey = key;
            this._sentSig = this._sigOf(sent.songId, sent.componentIndex, state && state.run ? { position: state.run.position, currentKind: state.run.current && state.run.current.kind === 'cue' ? 'cue' : 'song' } : null);
            this._serviceMine = true;
            this._renderServiceNow();
            if (stillNewest()) { this._pending = null; }
            this._retryCount = 0;
            this._setStatus('');
        } else if (verdict === 'moved') {
            /* #2436: the server refused it because another leader moved first. Drop it (never retry). A newer change that is
               already waiting goes out below on its own terms. */
            this._retryCount = 0;
            this._setStatus('');
            if (stillNewest()) {
                this._pending = null;
                this._explain('moved');
                if (typeof sent.undo === 'function') { sent.undo(); }
                await this._readResume(); // show where the service is now
            }
        } else if (verdict === 'ended') {
            this._pending = null;
            this._setStatus('');
            this.onSessionEnded();
            return;
        } else if (verdict === 'stop') {
            if (stillNewest()) { this._pending = null; }
            this._setStatus(reason === 'not_authorised'
                ? 'This device cannot control the service. Sign in again, or ask a church admin.'
                : 'That song could not be sent. Choose another.');
        } else {
            sent.tried = true;
            this._retryCount = (this._retryCount || 0) + 1;
            const wait = Math.min(15000, 2000 * Math.pow(2, Math.min(this._retryCount - 1, 3)));
            this._setStatus('Not sent yet. Trying again\u2026');
            this._retryTimer = setTimeout(() => this._flush(), wait);
            if (!this._onlineHook && typeof window !== 'undefined' && window.addEventListener) {
                this._onlineHook = () => { clearTimeout(this._retryTimer); this._flush(); };
                window.addEventListener('online', this._onlineHook);
            }
        }
        /* A newer change that arrived while this one was in flight goes straight out. */
        if (this._pending && this._pending.seq !== sent.seq) { await this._flush(); }
    }

    /* ------------------------------------------------------------- set list -- */

    /** Load the leader's set lists for "Choose a set list". Failure is told in plain words and never blocks song search. */
    async _loadSetlists() {
        let lists = null;
        try {
            const d = await this.apiCall('user_setlists', { method: 'GET' });
            lists = (d && Array.isArray(d.setlists)) ? d.setlists : null;
        } catch (_e) { lists = null; }
        if (this._destroyed) { return; }
        this.setlists = lists || [];
        const sel = this._els.runSelect;
        if (sel) {
            while (sel.options.length > 1) { sel.remove(1); }
            this.setlists.forEach((l) => {
                const o = document.createElement('option');
                o.value = String(l.id);
                o.textContent = String(l.name || 'Set list') + (Array.isArray(l.songs) ? ' (' + l.songs.length + ')' : '');
                sel.appendChild(o);
            });
        }
        this._setRunNote(lists === null
            ? 'Your set lists could not be loaded. You can still search for songs.'
            : (this.setlists.length === 0 ? 'You have no set lists yet. Make one in iHymns, then choose it here.' : ''));
    }

    /** Choose (or, with an empty id, drop) the set list the service runs from. Nothing is sent until a song is chosen. */
    async chooseSetList(id) {
        ++this._selTok;   // an answer for an earlier song pick must not land on the new list
        const list = (id && this.setlists) ? this.setlists.find((l) => String(l.id) === String(id)) : null;
        const hadRun = !!this._buildState().run;
        if (!list) {
            this.runList = null; this.order = []; this.unplaced = []; this.place = -1; this.offList = false;
        } else {
            const seq = buildServiceSequence(list.songs, list.plan);
            this.runList = list;
            this.order = buildRunningOrder(seq.ids, seq.titles);
            this.unplaced = seq.unplaced;
            this.place = -1;
            this.offList = false;
            /* A song already showing that is in the list gives the place (rule #51: the slot, by the place rules). */
            const cur = this.currentSong && this.currentSong.id ? findPlace(this.order, String(this.currentSong.id), -1) : -1;
            if (cur >= 0) { this.place = cur; }
        }
        this._renderRun();
        /* Nothing is sent unless THIS device has already sent a song or step. If it was on a step card (Prayer...) and the new
           list has no place yet (or the list was dropped), the screens must not keep showing the old step: send a clear. */
        const nowRun = !!this._buildState().run;
        if (this._lastSongId || nowRun) { await this.resend(); }
        else if (hadRun) { await this._sendClear(); }
    }

    /** Send an explicit "nothing is showing" (no song, no state). The ONLY way an empty change is sent. */
    async _sendClear() {
        if (!(await this._stillMine())) { return false; }
        this._lastSongId = null; this._lastIndex = null;
        this._pending = { songId: null, componentIndex: null, seq: ++this._seq, clear: true, stateOnly: true };
        await this._flush();
        this._renderNowPlaying();
        return true;
    }

    /** Previous song / Next song, from the place the leader is at (a song found by search does not move the place). */
    async stepSong(direction) {
        if (!this.order.length) { return; }
        this._setRunNote('');
        if (this.place < 0) {
            if (direction === 'next') { await this.goToSlot(0); } else { this._setRunNote('The service has not started. Press Next song to begin.'); }
            return;
        }
        const r = stepPlace(this.order, this.place, direction);
        if (r.status === 'moved') { await this.goToSlot(r.index); return; }
        this._setRunNote(direction === 'next' ? 'This is the last one in the set list.' : 'This is the first one in the set list.');
    }

    /** Go to a numbered place in the set list: a song is sent like any pick; a step card (Prayer…) is sent with no song. */
    async goToSlot(i) {
        const slot = this.order[i];
        if (!slot) { return; }
        this._setRunNote('');
        if (slot.kind === 'cue') {
            ++this._selTok;
            this.currentSong = null; this.sections = []; this.currentIndex = 0;
            this.place = i; this.offList = false; this._round = null;
            this._renderNowPlaying();
            this._renderRun();
            await this.broadcast(null, null);
            return;
        }
        await this.selectSong(slot.id, { slot: i });
    }

    /** The "Show the order" switch. */
    async setShowOrder(on) {
        const before = this.showOrder;
        const tok = this._navTok;
        this.showOrder = on !== false;
        const undo = () => {
            if (this._navTok !== tok) { return; }
            this.showOrder = before;
            if (this._els && this._els.runShowOrder) { this._els.runShowOrder.checked = before; }   // the switch must show the real state
            this._renderRun();
        };
        const sent = await this.resend({ undo: undo });
        if (sent === false) { undo(); }
    }

    /** The one line under the set-list controls: where the leader is, and what is next. */
    runLine() {
        if (!this.order.length) { return ''; }
        const noun = serviceCountNoun(this.order);
        if (this.place < 0) { return 'Not started. ' + this.order.length + (this.order.length === 1 ? ' step' : ' steps') + ' in the order. Tap the song you are on, or press Next song to begin.'; }
        if (this.offList) { return 'Not in your set list. Next carries on from ' + noun.toLowerCase() + ' ' + (this.place + 1) + '.'; }
        const here = describePlace(this.order, this.place);
        if (!here) { return ''; }
        let next;
        if (!here.next) { next = 'Last ' + noun.toLowerCase(); }
        else if (here.next.kind === 'cue') { next = 'Next: ' + (here.next.title || 'next step'); }
        else { next = 'Next: ' + (here.next.title || here.next.id); }
        return noun + ' ' + here.position + ' of ' + here.total + ' \u00B7 ' + next;
    }

    /** A short plain-words line under the controls; empty hides it. Announced politely to screen readers. */
    _setStatus(text) {
        const el = this._els && this._els.status;
        if (!el) { return; }
        el.textContent = text;
        el.hidden = text === '';
    }

    /* --------------------------------------------------------------- render -- */

    _render() {
        if (!this.mount) { return; }
        this.mount.innerHTML = '';

        /* Now-playing strip: current song title + a horizontal scroll of section
           chips. Built with Bootstrap utilities to match the codebase idiom
           (live-follow.js uses the same class vocabulary). */
        const now = document.createElement('div');
        now.className = 'sb-now d-flex flex-column gap-1';
        const title = document.createElement('div');
        title.className = 'sb-now-title fw-semibold text-truncate';
        title.textContent = 'No song selected';
        const sections = document.createElement('div');
        sections.className = 'sb-sections d-flex flex-wrap gap-1';
        now.appendChild(title);
        now.appendChild(sections);

        /* Controls: prev / next section + open the song picker. */
        const controls = document.createElement('div');
        controls.className = 'sb-controls d-flex flex-wrap gap-2 mt-2';
        const prev = this._btn('btn-outline-secondary', '<i class="bi bi-chevron-left" aria-hidden="true"></i> Prev', () => this.prevSection());
        const next = this._btn('btn-outline-secondary', 'Next <i class="bi bi-chevron-right" aria-hidden="true"></i>', () => this.nextSection());
        const pick = this._btn('btn-amber-solid', '<i class="bi bi-search me-1" aria-hidden="true"></i>Choose song', () => this._togglePicker());
        controls.appendChild(prev);
        controls.appendChild(next);
        controls.appendChild(pick);

        /* Picker: search box + live results, hidden until opened. */
        const picker = document.createElement('div');
        picker.className = 'sb-picker mt-2';
        picker.hidden = true;
        const search = document.createElement('input');
        search.type = 'search';
        search.className = 'form-control';
        search.placeholder = 'Loading songs…';
        search.setAttribute('aria-label', 'Search songs to broadcast');
        const results = document.createElement('ul');
        results.className = 'sb-results list-group mt-2';
        results.style.cssText = 'max-height: 46vh; overflow-y: auto;';
        picker.appendChild(search);
        picker.appendChild(results);

        let debounce = null;
        search.addEventListener('input', () => {
            if (debounce) { clearTimeout(debounce); }
            /* A NEW query invalidates any previous highlight — the row it
               pointed at may not even be in the new result set. */
            this._pickerActiveIndex = -1;
            debounce = setTimeout(() => this._renderResults(search.value), 120);
        });
        /* #1594 part 2 — ArrowUp/Down/Home/End now navigate the result
           list (previously dead keys) via the shared helper; Escape
           closes the picker. Deliberately NO Tab-commit here — see the
           module doc-comment for why this one call site stays
           conservative. Enter's behaviour is layered, not replaced: the
           shared handler only claims Enter when a row is highlighted
           (handled === true below); otherwise the ORIGINAL
           "broadcast the first rendered result" fallback still runs,
           byte-for-byte the same code path as before this migration. */
        search.addEventListener('keydown', (e) => {
            let handled = false;
            if (window.iHymnsComboboxA11y) {
                handled = window.iHymnsComboboxA11y.handleComboboxKeydown(e, {
                    isOpen: () => !picker.hidden,
                    getItems: () => Array.from(results.querySelectorAll('[data-song-id]')),
                    getActiveIndex: () => this._pickerActiveIndex,
                    setActiveIndex: (i) => { this._pickerActiveIndex = i; },
                    render: () => this._renderResults(search.value),
                    /* Reuse the row's own click listener rather than a
                       second copy of selectSong()'s call — see
                       combobox-a11y.js's doc-comment for why every
                       migrated call site does this. */
                    onCommit: (i, el) => el.click(),
                    onClose: () => this._closePicker(),
                    commitOnTab: false,
                });
            }
            if (handled) { return; }
            /* Pre-existing fallback, unchanged: Enter with nothing
               explicitly arrow-highlighted broadcasts the first
               rendered result — fast keyboard-only flow. */
            if (e.key === 'Enter') {
                const first = results.querySelector('[data-song-id]');
                if (first) { e.preventDefault(); this.selectSong(first.getAttribute('data-song-id')); }
            }
        });

        this.mount.appendChild(now);
        this.mount.appendChild(controls);
        const runEls = this.runEnabled ? this._buildRunBlock() : {};
        if (runEls.wrap) { this.mount.appendChild(runEls.wrap); }
        this.mount.appendChild(picker);

        const status = document.createElement('div');
        status.className = 'sb-status small text-warning-emphasis mt-1';
        status.setAttribute('role', 'status');
        status.setAttribute('aria-live', 'polite');
        status.hidden = true;
        this.mount.insertBefore(status, picker);
        const serviceNow = document.createElement('div');
        serviceNow.className = 'sb-service-now small text-secondary mt-1';
        serviceNow.hidden = true;
        this.mount.insertBefore(serviceNow, now.nextSibling);
        this._els = Object.assign({ title, sections, picker, search, results, status, serviceNow }, runEls.els || {});
    }

    /**
     * #2423 — the "Choose a set list" block: the list picker, Previous song / Next song, the "Song 3 of 7 · Next: …"
     * line, the "Show the order" switch and the numbered order. Only built when the page asks for it (runEnabled).
     * Text goes in with textContent only.
     */
    _buildRunBlock() {
        const wrap = document.createElement('div');
        wrap.className = 'sb-run mt-2 pt-2 border-top';
        const idSuffix = this._idPrefix;

        const label = document.createElement('label');
        label.className = 'form-label small fw-semibold mb-1';
        label.setAttribute('for', idSuffix + '-list');
        label.textContent = 'Choose a set list';
        const select = document.createElement('select');
        select.id = idSuffix + '-list';
        select.className = 'form-select form-select-sm';
        const none = document.createElement('option');
        none.value = '';
        none.textContent = 'No set list (search for songs)';
        select.appendChild(none);
        select.addEventListener('change', () => this.chooseSetList(select.value));

        const warn = document.createElement('div');
        warn.className = 'small text-warning-emphasis mt-1';
        warn.hidden = true;

        const line = document.createElement('div');
        line.className = 'sb-run-line small fw-semibold mt-2';
        line.setAttribute('role', 'status');
        line.setAttribute('aria-live', 'polite');

        const note = document.createElement('div');
        note.className = 'sb-run-note small text-secondary';
        note.hidden = true;

        const row = document.createElement('div');
        row.className = 'd-flex flex-wrap gap-2 align-items-center mt-1';
        const prev = this._btn('btn-outline-secondary', '<i class="bi bi-skip-backward-fill me-1" aria-hidden="true"></i>Previous song', () => this.stepSong('prev'));
        const next = this._btn('btn-amber-solid', 'Next song<i class="bi bi-skip-forward-fill ms-1" aria-hidden="true"></i>', () => this.stepSong('next'));
        const sw = document.createElement('div');
        sw.className = 'form-check form-switch ms-1 mb-0';
        const swIn = document.createElement('input');
        swIn.type = 'checkbox';
        swIn.className = 'form-check-input';
        swIn.id = idSuffix + '-show-order';
        swIn.checked = this.showOrder;
        swIn.setAttribute('role', 'switch');
        swIn.addEventListener('change', () => this.setShowOrder(swIn.checked));
        const swLab = document.createElement('label');
        swLab.className = 'form-check-label small';
        swLab.setAttribute('for', swIn.id);
        swLab.textContent = 'Show the order';
        sw.appendChild(swIn);
        sw.appendChild(swLab);
        row.appendChild(prev);
        row.appendChild(next);
        row.appendChild(sw);

        const ol = document.createElement('ol');
        ol.className = 'sb-run-order list-group list-group-numbered mt-2';
        ol.style.cssText = 'max-height: 26vh; overflow-y: auto;';

        wrap.appendChild(label);
        wrap.appendChild(select);
        wrap.appendChild(warn);
        wrap.appendChild(line);
        wrap.appendChild(row);
        wrap.appendChild(note);
        wrap.appendChild(ol);
        return { wrap, els: { runWrap: wrap, runSelect: select, runWarn: warn, runLine: line, runNote: note, runPrev: prev, runNext: next, runOrder: ol, runShowOrder: swIn } };
    }

    /** Repaint the set-list block: the warning, the "Song 3 of 7" line, the buttons and the numbered order. */
    _renderRun() {
        const e = this._els;
        if (!this.runEnabled || !e.runLine) { return; }
        const warning = unplacedWarning(this.unplaced);
        e.runWarn.textContent = warning || '';
        e.runWarn.hidden = !warning;
        e.runLine.textContent = this.runLine();
        const has = this.order.length > 0;
        e.runPrev.disabled = !has;
        e.runNext.disabled = !has;
        e.runOrder.innerHTML = '';
        this.order.forEach((slot, i) => {
            const li = document.createElement('li');
            li.className = 'list-group-item p-0';
            const b = document.createElement('button');
            b.type = 'button';
            const here = (i === this.place && !this.offList);
            b.className = 'btn btn-sm w-100 text-start ' + (here ? 'btn-amber-solid' : 'btn-link text-decoration-none');
            if (here) { b.setAttribute('aria-current', 'step'); }
            b.textContent = slot.title || slot.id;
            b.addEventListener('click', () => this.goToSlot(i));
            li.appendChild(b);
            e.runOrder.appendChild(li);
        });
    }

    _setRunNote(text) {
        const el = this._els && this._els.runNote;
        if (!el) { return; }
        el.textContent = text || '';
        el.hidden = !text;
    }

    _btn(variant, html, onClick) {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-sm ' + variant;
        b.innerHTML = html;
        b.addEventListener('click', onClick);
        return b;
    }

    _togglePicker() {
        const p = this._els.picker;
        if (!p) { return; }
        p.hidden = !p.hidden;
        this._pickerActiveIndex = -1; // fresh open (or close) — no stale highlight carried over
        if (!p.hidden) {
            this._renderResults(this._els.search.value);
            this._els.search.focus();
        }
    }
    _closePicker() {
        if (this._els.picker) { this._els.picker.hidden = true; }
        this._pickerActiveIndex = -1;
    }

    /* Re-paints the result list at the CURRENT `this._pickerActiveIndex`
       — this is BOTH the normal "new query" render path AND the `render`
       callback handleComboboxKeydown calls after every arrow/Home/End
       press (see place-search.js's renderPanel() for the same
       full-rebuild-per-keypress pattern this mirrors). Callers that are
       starting a genuinely NEW result set reset `_pickerActiveIndex`
       themselves first (search input / _togglePicker above) — this
       function only ever reads it, never resets it, so an arrow-key
       re-render doesn't stomp the very highlight it's trying to move. */
    _renderResults(query) {
        const list = this._els.results;
        const search = this._els.search;
        if (!list) { return; }
        list.innerHTML = '';
        const q = (query || '').trim().toLowerCase();
        const matches = [];
        for (let i = 0; i < this.index.length && matches.length < SB_MAX_RESULTS; i++) {
            const s = this.index[i];
            if (q === '') { matches.push(s); continue; }
            const hay = (String(s.title || '') + ' ' + String(s.number || '') + ' '
                + String(s.songbook || '') + ' ' + String(s.songbookName || '')).toLowerCase();
            if (hay.indexOf(q) !== -1) { matches.push(s); }
        }
        if (matches.length === 0) {
            const li = document.createElement('li');
            li.className = 'list-group-item text-secondary small';
            li.textContent = this.index.length ? 'No matching songs.' : 'Song list unavailable.';
            list.appendChild(li);
            /* No selectable options — nothing valid for aria-activedescendant
               to point at (mirrors place-search.js's renderHint() case). */
            if (window.iHymnsComboboxA11y && search) {
                window.iHymnsComboboxA11y.applyComboboxAria({ input: search, panel: list, items: [], activeIndex: -1, idPrefix: this._idPrefix, expanded: false });
            }
            return;
        }
        matches.forEach((s, i) => {
            const li = document.createElement('button');
            li.type = 'button';
            li.className = 'list-group-item list-group-item-action d-flex justify-content-between align-items-center';
            li.classList.toggle('active', i === this._pickerActiveIndex);
            li.setAttribute('data-song-id', String(s.id));
            const left = document.createElement('span');
            left.className = 'text-truncate';
            left.textContent = s.title || s.id;
            const right = document.createElement('span');
            right.className = 'badge bg-secondary-subtle text-secondary-emphasis ms-2 flex-shrink-0';
            right.textContent = (s.songbook || '') + (s.number ? (' ' + s.number) : '');
            li.appendChild(left);
            li.appendChild(right);
            li.addEventListener('click', () => this.selectSong(String(s.id)));
            list.appendChild(li);
        });
        if (window.iHymnsComboboxA11y && search) {
            window.iHymnsComboboxA11y.applyComboboxAria({
                input: search, panel: list,
                items: Array.from(list.querySelectorAll('[data-song-id]')),
                activeIndex: this._pickerActiveIndex, idPrefix: this._idPrefix,
            });
        }
    }

    _renderNowPlaying() {
        this._renderServiceNow();
        if (!this._els.title) { return; }
        const cue = (!this.currentSong && this.runEnabled && this.place >= 0 && this.order[this.place] && this.order[this.place].kind === 'cue')
            ? this.order[this.place] : null;
        this._els.title.textContent = this.currentSong
            ? (this.currentSong.title || this.currentSong.id)
            : (cue ? (cue.title || 'Next step') : 'No song selected');
        const wrap = this._els.sections;
        wrap.innerHTML = '';
        const comps = this.sections || [];
        if (comps.length === 0) {
            const span = document.createElement('span');
            span.className = 'text-secondary small';
            span.textContent = this.currentSong ? 'Broadcasting (whole song)' : '';
            wrap.appendChild(span);
            return;
        }
        comps.forEach((c, i) => {
            const chip = document.createElement('button');
            chip.type = 'button';
            chip.className = 'btn btn-sm sb-chip ' + (i === this.currentIndex ? 'btn-amber-solid' : 'btn-outline-secondary');
            chip.textContent = sectionLabel(c, i);
            chip.addEventListener('click', () => this._goSection(i));
            wrap.appendChild(chip);
        });
    }

    _highlightSection() {
        const wrap = this._els.sections;
        if (!wrap) { return; }
        Array.prototype.forEach.call(wrap.querySelectorAll('.sb-chip'), (chip, i) => {
            chip.className = 'btn btn-sm sb-chip ' + (i === this.currentIndex ? 'btn-amber-solid' : 'btn-outline-secondary');
        });
    }
}
