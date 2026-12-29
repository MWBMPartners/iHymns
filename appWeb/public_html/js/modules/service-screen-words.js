/**
 * service-screen-words.js — draws the WORDS of the church service's current song on the big screen (#2423, D-135 answer 5)
 *
 * ELI5: the leader picks a song and a verse; this file puts that verse on the screen in big letters, as large
 * as will fit, and moves to two columns if even the smallest sensible letters will not fit in one. On the first
 * verse of a song that is still in copyright it adds ONE small line with the writers and the copyright owner
 * (nothing for songs in the public domain, D-109). A step that is not a song (Prayer, Sermon) shows its name
 * large. A blackout blanks the screen. If the song may not be shown on this screen it says so without naming it
 * and clears the old words, so a leftover verse can never sit under a new song.
 *
 * DETAILED
 *  - Words only ever go in with `textContent` (never innerHTML): lyric text and names come from the database.
 *  - The first statement of createScreenWords() removes any earlier instance in the same mount (rule #32), so
 *    switching words off and on, or a second start, can never leave two copies drawn on top of each other.
 *  - A late answer for an earlier song is ignored (a sequence number, plus a check of the song id).
 *  - What counts as "this song can't be shown": ONLY a clear "no" (fetchSong resolves null: the server said 404/410, or the
 *    song came back with no sections). A network blink, a 503 or a 429 makes fetchSong REJECT, and then the screen says
 *    "Loading the words..." and tries again with a growing pause, so a flaky venue network never leaves a lasting false
 *    "can't be shown" (review fix S4).
 *  - Public domain (D-109): the words are public domain when song_detail says `lyricsPublicDomain: true` (the real field;
 *    `isPublicDomain` belongs to songbooks). Such a song shows NO copyright line and NO licence claim.
 *  - Sections are counted by js/modules/service-sections.js — the SAME counting the leader's buttons use.
 *  - The cue step name comes from cueProjectorText() in service-run.js (D-038 item 5).
 *  - The licence line: when the church holds a CCLI Copyright Licence the line also says
 *    "Shown under your church’s CCLI Copyright Licence #…", the same sentence the song page shows a person
 *    following the service. ⚠️ AWAITING OWNER CONFIRMATION against CCLI's terms (D-109: "the exact church
 *    licence wording is still to be checked"); it is isolated in licenceLine() so it is changed in one place.
 *
 * Fit: chooseFit() is pure (a measuring function is passed in), so tests do not need a layout engine.
 *
 * Guards: tests/test-service-screen-words.js, tests/test-service-sections-shared.js.
 */
import { projectSections } from './service-sections.js';
import { cueProjectorText } from './service-run.js';

/** Per-device choice of what the big screen shows (like the logo switch). */
export const SHOW_PREF_KEY = 'ihymns_svcproj_show';
export const SHOW_CODE = 'code';
export const SHOW_WORDS = 'words';

export const MSG_WAITING = 'Waiting for the first song.';
export const MSG_UNAVAILABLE = "This song can't be shown on this screen.";
export const MSG_RETRYING = 'Loading the words\u2026';

/** Remembered choice; anything unknown (or no storage) is "code only" — the safe default. */
export function showPrefGet(storage) {
    try {
        const v = (storage || localStorage).getItem(SHOW_PREF_KEY);
        return v === SHOW_WORDS ? SHOW_WORDS : SHOW_CODE;
    } catch (_e) { return SHOW_CODE; }
}
export function showPrefSet(mode, storage) {
    try { (storage || localStorage).setItem(SHOW_PREF_KEY, mode === SHOW_WORDS ? SHOW_WORDS : SHOW_CODE); } catch (_e) { /* private window */ }
}

/**
 * Put the screen in a mode. The joining code and its QR picture stay on screen in BOTH modes (in "words" they
 * shrink to the bottom-right corner); only the layout class changes. Returns the mode applied.
 */
export function applyShowMode(overlay, mode) {
    const m = mode === SHOW_WORDS ? SHOW_WORDS : SHOW_CODE;
    if (overlay) {
        overlay.setAttribute('data-show', m);
        overlay.classList.toggle('svc-words-mode', m === SHOW_WORDS);
    }
    return m;
}

/**
 * Largest letter size (and whether two columns are needed) at which the words fit.
 * @param {(sizeVmin:number, columns:number) => boolean} fits  true when the words fit at that size and column count
 * @param {{max?:number, min?:number, step?:number}} [opt] sizes in vmin
 * @returns {{size:number, columns:1|2}}
 */
export function chooseFit(fits, opt) {
    const max = (opt && opt.max) || 9;
    const min = (opt && opt.min) || 3.6;
    const step = (opt && opt.step) || 0.4;
    for (let s = max; s >= min - 1e-9; s -= step) { if (fits(s, 1)) { return { size: Math.round(s * 100) / 100, columns: 1 }; } }
    /* Even the smallest sensible size does not fit in one column: two columns, shrinking only if it must. */
    for (let s = max; s >= min - 1e-9; s -= step) { if (fits(s, 2)) { return { size: Math.round(s * 100) / 100, columns: 2 }; } }
    return { size: min, columns: 2 };
}

/** The copyright line for the first section: writers and copyright owner; null for a public-domain song (D-109). */
export function copyrightLine(song, licenceNumber) {
    /* `lyricsPublicDomain` is what song_detail really sends (the words axis; the words are what this screen shows). */
    if (!song || song.lyricsPublicDomain === true) { return null; }
    const names = [];
    for (const key of ['writers', 'composers']) {
        for (const n of (Array.isArray(song[key]) ? song[key] : [])) {
            const t = String(n || '').trim();
            if (t !== '' && !names.includes(t)) { names.push(t); }
        }
    }
    const holder = String(song.copyrightHolder || '').trim();
    const years = String(song.copyrightYears || '').trim();
    const parts = [];
    if (names.length) { parts.push(names.join(', ')); }
    if (holder !== '' || years !== '') { parts.push(('\u00A9 ' + years + ' ' + holder).replace(/\s+/g, ' ').trim()); }
    const base = parts.join(' \u00B7 ');
    const lic = licenceLine(licenceNumber);
    const all = [base, lic].filter((x) => x !== '').join(' \u00B7 ');
    return all === '' ? null : all;
}

/** AWAITING OWNER CONFIRMATION (CCLI terms, D-109): the same sentence the song page shows a person following the service. */
function licenceLine(licenceNumber) {
    if (licenceNumber === null || licenceNumber === undefined) { return ''; }
    const n = String(licenceNumber).trim();
    if (n === '') { return ''; }   /* a blank number never prints "Licence" on its own (D-141) */
    return 'Shown under your church\u2019s CCLI Copyright Licence #' + n;
}

let currentInstance = null;

/**
 * @param {Object}   cfg
 * @param {HTMLElement} cfg.mount  where the words are drawn (the screen's stage)
 * @param {(songId:string) => Promise<?object>} cfg.fetchSong  the song (components, arrangement, writers…) or null when it
 *                                 may not be shown / does not exist
 * @param {() => ?string} [cfg.getLicence]  the church's CCLI number; null, undefined or blank = no licence line
 * @param {Function} [cfg.setTimer]  test hook (fn, ms) => handle
 * @param {Function} [cfg.clearTimer]  test hook
 * @param {(state:string) => void} [cfg.onDisplayState]  'live' | 'blackout' | 'logo'
 * @param {(size:number, columns:number) => boolean} [cfg.measure]  test hook for the fit
 */
export function createScreenWords(cfg) {
    /* Rule #32, first statement: nothing from an earlier start may survive. */
    if (currentInstance) { currentInstance.destroy(); currentInstance = null; }
    Array.from(cfg.mount.querySelectorAll('.svc-words')).forEach((n) => n.remove());

    const root = document.createElement('div');
    root.className = 'svc-words';
    root.setAttribute('aria-live', 'off');
    const body = document.createElement('div');
    body.className = 'svc-words-body';
    const credit = document.createElement('div');
    credit.className = 'svc-words-credit';
    credit.hidden = true;
    root.appendChild(body);
    root.appendChild(credit);
    cfg.mount.appendChild(root);

    let seq = 0;            /* bumped on every update; an answer for an older one is ignored */
    let songId = null;      /* the song whose words are cached below */
    let song = null;
    let destroyed = false;
    let last = null;        /* the last update, kept so a re-draw (resize) can repeat it */
    let retryTimer = null;
    const setTimer = cfg.setTimer || ((fn, ms) => setTimeout(fn, ms));
    const clearTimer = cfg.clearTimer || ((h) => clearTimeout(h));

    function clear() {
        body.textContent = ''; body.className = 'svc-words-body'; body.style.fontSize = ''; body.style.columnCount = '';
        body.removeAttribute('data-columns');
        credit.textContent = ''; credit.hidden = true;
    }
    function message(text) { clear(); body.classList.add('svc-words-message'); body.textContent = text; }

    function fit() {
        const measure = cfg.measure || ((size, columns) => {
            /* Measure in the FINAL layout: the two-column look is switched on by data-columns (display:block), so it must be set
               before measuring, not only after (review fix). */
            body.setAttribute('data-columns', String(columns));
            body.style.fontSize = size + 'vmin';
            body.style.columnCount = columns === 2 ? '2' : '';
            return body.scrollHeight <= body.clientHeight + 1 && body.scrollWidth <= body.clientWidth + 1;
        });
        const r = chooseFit(measure);
        body.style.fontSize = r.size + 'vmin';
        body.style.columnCount = r.columns === 2 ? '2' : '';
        body.setAttribute('data-columns', String(r.columns));
        return r;
    }

    function drawSection() {
        const sections = projectSections(song);
        const n = last && Number.isInteger(last.componentIndex) ? last.componentIndex : 0;
        const idx = (n >= 0 && n < sections.length) ? n : 0;
        const c = sections[idx];
        if (!c) { message(MSG_UNAVAILABLE); return; }
        clear();
        body.className = 'svc-words-body svc-words-lines';
        const lines = Array.isArray(c.lines) ? c.lines : [];
        for (const l of lines) {
            const d = document.createElement('div');
            d.className = 'svc-words-line';
            d.textContent = String(l);   /* textContent only */
            body.appendChild(d);
        }
        fit();
        /* First section only (D-109). The first is the first of the order the song page shows. */
        if (idx === 0) {
            const lic = typeof cfg.getLicence === 'function' ? cfg.getLicence() : null;
            const line = copyrightLine(song, lic);
            if (line) { credit.textContent = line; credit.hidden = false; }
        }
    }

    function update(d) {
        if (destroyed) { return; }
        last = d || {};
        const mySeq = ++seq;
        clearTimer(retryTimer);
        const state = (last.state && typeof last.state === 'object') ? last.state : {};
        const display = (typeof state.displayState === 'string') ? state.displayState : (state.blank === true ? 'blackout' : 'live');
        if (typeof cfg.onDisplayState === 'function') { cfg.onDisplayState(display); }
        root.setAttribute('data-display', display);
        if (display !== 'live') { clear(); return; }   /* blackout and logo show no words */

        const run = state.run;
        if (run && run.current && run.current.kind === 'cue' && !last.currentSongId) {
            songId = null; song = null;
            clear();
            body.className = 'svc-words-body svc-words-cue';
            body.textContent = cueProjectorText({ kind: 'cue', title: run.current.label });
            return;
        }
        const id = last.currentSongId ? String(last.currentSongId) : '';
        if (id === '') { songId = null; song = null; message(MSG_WAITING); return; }
        if (last.songUnavailable === true) { songId = null; song = null; message(MSG_UNAVAILABLE); return; }
        if (id === songId && song) { drawSection(); return; }   /* same song, new verse: no new fetch */

        /* A different song: the old words go NOW, so they can never sit under the new song. */
        songId = null; song = null;
        clear();
        load(id, mySeq, 0);
    }

    /** Ask for the song. A clear "no" (null / no sections) is final; a failure (a blink, 503, 429) is tried again, slowly. */
    function load(id, mySeq, attempt) {
        let p;
        try { p = Promise.resolve(cfg.fetchSong(id)); } catch (e) { p = Promise.reject(e); }
        p.then((s) => {
            if (destroyed || mySeq !== seq) { return; }   /* a late answer for an earlier song */
            if (!s || projectSections(s).length === 0) { message(MSG_UNAVAILABLE); return; }
            songId = id; song = s;
            drawSection();
        }).catch(() => {
            if (destroyed || mySeq !== seq) { return; }
            message(MSG_RETRYING);
            const wait = Math.min(15000, 2000 * Math.pow(2, Math.min(attempt, 3)));
            clearTimer(retryTimer);
            retryTimer = setTimer(() => { if (!destroyed && mySeq === seq) { load(id, mySeq, attempt + 1); } }, wait);
        });
    }

    const instance = {
        update,
        /** Draw again (the window changed size). */
        refit() { if (!destroyed && song) { drawSection(); } },
        destroy() {
            destroyed = true;
            seq++;
            clearTimer(retryTimer);
            if (root.parentNode) { root.parentNode.removeChild(root); }
        },
        element: root,
    };
    currentInstance = instance;
    return instance;
}
