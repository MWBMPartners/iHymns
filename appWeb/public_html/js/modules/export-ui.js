/* ==========================================================================
 *  export-ui.js — End-user export of a song / songbook to worship-presentation
 *  formats (#1166). Surfaces the editor's existing export machinery
 *  (manage/editor/format-export.js → window.iHymnsFormatExport) to the PUBLIC
 *  song + songbook views, so a curator can hand a file to ProPresenter / OpenLP
 *  / VideoPsalm / FreeShow / OpenSong / Proclaim without opening the editor.
 *
 *  format-export.js is a plain global script (sets window.iHymnsFormatExport),
 *  NOT an ES module, and depends on propresenter-export.js for the ZIP writer.
 *  We load BOTH on demand (first export click) so pages that never export pay
 *  nothing. A single song comes from ?action=song_export; whole songbooks from
 *  ?action=songbook_export (both DB-direct, rule #17; both decide which songs
 *  may go into a file, #2439).
 *
 *  Wiring is ROUTER-driven (#1565), NOT fragment-inline. `initSongExport()` /
 *  `initSongbookExport()` / `initSongbookListExport()` (#1607) used to be
 *  called from a `<script>` embedded in the song.php / songbook.php AJAX
 *  fragments themselves. Two things broke that:
 *   1. The document sends an enforcing nonce CSP (`script-src 'self'
 *      'nonce-…'`, no `unsafe-inline` — #117), which refuses any inline
 *      <script> that doesn't carry that exact per-request nonce.
 *      https://developer.mozilla.org/docs/Web/HTTP/Headers/Content-Security-Policy/script-src
 *   2. These fragments are shared-cache API responses (`/api?page=song` /
 *      `?page=songbook`, rule #6 in .claude/CLAUDE.md) — the SAME cached HTML
 *      is served to every visitor, so it can never be stamped with any one
 *      request's nonce. There is no fix on the fragment side.
 *  So the inline scripts silently no-oped for every visitor from the day the
 *  CSP shipped — clicking Export did nothing. The fix mirrors home-page.js:
 *  the SPA router (`router.js` `afterPageLoad()`) imports this module as a
 *  real ES module (allowed under `script-src 'self'`) and calls these
 *  functions itself once the fragment is in the DOM, so no inline script is
 *  ever required.
 *
 *  #1607 — whole-songbook export additionally lives on the /songbooks LIST
 *  (one control per tile), per the owner's decision that the editor and the
 *  single-song view stay export-free/uncluttered and whole-book export is a
 *  /songbook and /songbooks affordance only. `initSongbookListExport()`
 *  wires N per-tile menus; it is NOT a second copy of the export logic —
 *  both it and `initSongbookExport()` (the existing single-menu /songbook/
 *  wiring) call the same `exportSongbookAs()` core below. Only the MENU
 *  DISCOVERY differs: one `.songbook-export-menu` closed over one `abbr`
 *  vs. N `.songbook-list-export-menu` elements, each resolving its own
 *  `abbr` from its tile's `data-songbook-id` (see includes/pages/songbooks.php).
 *
 *  #1571 (safe subset) — Mission-Praise-scale (3,517 songs) exports get an
 *  honest CONFIRM before the client spends real time encoding, plus coarse
 *  PROGRESS toasts during the encode so a busy page doesn't look hung. The
 *  count is read DOM-first (no extra fetch): `data-songbook-songs` on the
 *  /songbooks list tile, or the new `data-songbook-song-count` on the
 *  /songbook page's own `.page-songbook` — both same-for-everyone static
 *  markup, so they stay valid on a SHARED-CACHE fragment (rule #6). When
 *  neither is available (an older cached fragment) `exportSongbookAs()`
 *  carries its own POST-fetch belt using the real `songs.length` — the
 *  server work is already spent by then, but the client-side encode is the
 *  bigger stall and is still worth consenting to. The heavy re-architecture
 *  (chunked fetch / streaming ZIP) stays a surfaced owner decision (#1571
 *  §8.1) — this is the safe, consent+visibility subset only.
 * ========================================================================== */

import { confirmDialog } from '../utils/confirm-dialog.js';
import { apiFetch } from '../utils/api-client.js';
/* Side-effect only (#1721): hangs the shared filename helpers off
   `window.iHymnsExportFilename`, which manage/editor/format-export.js's
   baseFilename() reads so a song exported from this public page gets the
   SAME filename it would from the editor — no binding is used directly
   here, format-export.js reaches the global itself (see its own comment).
   Loaded up front (not lazily inside loadExportLibs() below) so it's ready
   the moment format-export.js is, whichever export path fires first. */
import './export-filename.js';
/* #2439 — the songs for a file come from the export check, and whatever it
   leaves out is SHOWN before the file is saved. */
import { fetchSongsForExport, exportOfflineMessage } from './export-songs.js';
import { showLeftOut, leftOutCount } from './export-left-out.js';
/* The ProPresenter choices shown in each export menu (#2296 step 7). Also
   sets window.iHymnsPP7Looks, which the exporter reads. */
import { mountPp7Options } from './pp7-options.js';
/* The "Lines per slide" box in each export menu (#2569). */
import { mountSlideLines, slideLinesFor, slideLinesNote } from './slide-lines-control.js';

let _libsPromise = null;

/** Lazy-load the export libraries once (ProPresenter ZIP writer first). */
function loadExportLibs() {
    if (window.iHymnsFormatExport) { return Promise.resolve(); }
    if (_libsPromise) { return _libsPromise; }
    _libsPromise = loadScript('/manage/editor/propresenter-export.js')
        .then(() => loadScript('/manage/editor/format-export.js'))
        .catch((err) => { _libsPromise = null; throw err; });
    return _libsPromise;
}

/* ProPresenter 7+ (.pro, #887) is a separate exporter (window.iHymnsProPresenter)
   that encodes a binary protobuf, so it needs protobufjs loaded + init() first —
   unlike the format-export.js formats. Single-song / whole-songbook here, PLUS
   (#1968 P3) set-list export — js/modules/setlist.js imports THIS function
   rather than re-implementing the same three-script load sequence a second
   time (modularity rule, .claude/CLAUDE.md).

   #1788 — load order matters: protobuf.min.js (the runtime) → pp7-proto-static.js
   (the CSP-safe precompiled schema, `pbjs -t static`, which reads the global
   `protobuf` and publishes window.iHymnsPP7Proto) → propresenter-export.js
   (which prefers that static tree over the old reflection descriptor). The
   static schema is what makes PP7 export work under the enforcing nonce CSP —
   the reflection path (`Root.fromJSON` + lazy codegen) is refused by #117. */
let _pp7Promise = null;
export function loadPP7() {
    if (_pp7Promise) { return _pp7Promise; }
    _pp7Promise = loadScript('/manage/editor/vendor/protobuf.min.js')
        .then(() => loadScript('/manage/editor/protos/pp7-proto-static.js'))
        .then(() => loadScript('/manage/editor/propresenter-export.js'))
        .then(() => {
            if (!window.iHymnsProPresenter || typeof window.iHymnsProPresenter.init !== 'function') {
                throw new Error('ProPresenter 7 exporter unavailable');
            }
            return window.iHymnsProPresenter.init({ protobuf: window.protobuf });
        })
        .catch((err) => { _pp7Promise = null; throw err; });
    return _pp7Promise;
}

function loadScript(src) {
    return new Promise((resolve, reject) => {
        if (document.querySelector('script[data-export-lib="' + src + '"]')) { resolve(); return; }
        /* A tag that fails is removed below, so trying again really loads the
           file instead of finding the dead tag and carrying on without it. */
        const s = document.createElement('script');
        s.src = src;
        s.dataset.exportLib = src;
        s.onload = () => resolve();
        s.onerror = () => { s.remove(); reject(new Error('Failed to load ' + src)); };
        document.head.appendChild(s);
    });
}

function toast(message, type, duration) {
    if (window.iHymnsApp && typeof window.iHymnsApp.showToast === 'function') {
        window.iHymnsApp.showToast(message, type || 'info', duration);
    }
}

/**
 * #1571 — the song-count above which a songbook export is "large enough to
 * warrant an honest heads-up" before the client starts encoding. Well above
 * every book in the catalogue except Mission Praise (3,517) and any future
 * full hymnal; low enough to nag on a 300-song book would just train users
 * to click through it without reading.
 *
 * This is a CLIENT-ONLY UX constant — no server pair exists for it (nothing
 * on the server enforces or even knows this number), so it is NOT a rule-#35
 * "two files must agree" violation; there is nothing to drift against.
 * The editor's whole-songbook export (manage/editor/v2/book-export.js) asks
 * through confirmLargeExport() below, so it shares this number.
 */
const LARGE_EXPORT_SONG_THRESHOLD = 500;

/**
 * #1571 — an honest confirm before building a LARGE export. Returns true
 * immediately (no dialog) for a small/unknown book — `count` may legitimately
 * be `NaN` when the DOM didn't carry a count attribute (see the callers
 * below), and an unknown count is treated as "don't nag".
 * @param {number} count
 * @param {string} [what] what holds the songs, as the question names it (#2570: 'collection')
 * @returns {Promise<boolean>} false = the user declined; the caller must quietly stop.
 */
export async function confirmLargeExport(count, what = 'songbook') {
    if (!Number.isFinite(count) || count < LARGE_EXPORT_SONG_THRESHOLD) { return true; }
    return confirmDialog({
        body: 'This ' + what + ' has ' + count.toLocaleString() + ' songs. Building the export can take a few '
        + 'minutes and the page may feel busy while it works. Continue?',
        confirmLabel: 'Continue',
        danger: false,
    });
}

/**
 * #1571 — build an `onProgress(done, total)` callback that surfaces coarse
 * 20%-step toasts, but ONLY for a book at/over the large-export threshold —
 * a 12-song set list encoding in a few hundred ms doesn't need a running
 * commentary. Returns `undefined` (not a no-op function) for a small/unknown
 * total so `buildBulkFiles()`'s own `typeof options.onProgress === 'function'`
 * gate skips the per-song call entirely rather than invoking a function that
 * does nothing 3,517 times.
 * @param {number} total
 * @returns {((done: number, total: number) => void)|undefined}
 */
function makeExportProgressToast(total) {
    if (!Number.isFinite(total) || total < LARGE_EXPORT_SONG_THRESHOLD) { return undefined; }
    let lastMilestone = 0;
    return function (done, doneTotal) {
        const pct = Math.floor((done / doneTotal) * 100);
        const milestone = Math.floor(pct / 20) * 20;
        if (milestone > lastMilestone && milestone < 100) {
            lastMilestone = milestone;
            toast('Building export… ' + milestone + '% (' + done.toLocaleString() + '/' + doneTotal.toLocaleString() + ')', 'info');
        }
    };
}

async function fetchJson(url) {
    const r = await apiFetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    if (!r.ok) {
        const err = new Error('HTTP ' + r.status);
        /* Keep the status on the error so exportFailureMessage() can pick the
           wording by number, never by message text (rule #35). */
        err.status = r.status;
        throw err;
    }
    return r.json();
}

/**
 * Plain-words message for a failed export, chosen by HTTP status.
 *
 * ELI5: tells the visitor what happened without showing them a status number
 * or a raw error sentence.
 *
 * @param {unknown} err The error caught from the export attempt
 * @param {'song'|'songbook'} what What was being exported
 * @returns {string}
 */
function exportFailureMessage(err, what) {
    const status = (err && typeof err.status === 'number') ? err.status : 0;
    if (!status && exportOfflineMessage()) { return exportOfflineMessage(); }
    /* 401 = not signed in. 403 can also reach someone who IS signed in
       (an access rule, an expired page), so it must not tell them to sign in. */
    if (status === 401) { return 'Sign in to export this ' + what + '.'; }
    if (status === 403) { return "You don't have access to export this " + what + '.'; }
    if (status === 429) { return 'Please wait a moment and try again.'; }
    return "We couldn't create that file. Please try again.";
}

/**
 * Build the `options` object to hand to ONE exporter, using whichever
 * option-key spelling that exporter actually reads (#1918). The two
 * exporter surfaces predate this control and were never reconciled onto one
 * shared key name: `window.iHymnsProPresenter.exportSong()` /
 * `exportAllAsBundle()` read `options.linesPerSlide`
 * (propresenter-export.js `normaliseOptions()`); every
 * `window.iHymnsFormatExport[...]` format reads `options.maxLinesPerSlide`
 * (format-export.js `maxLinesOf()`). Centralising the mapping HERE (rather
 * than at each of the two call sites below) means a future third exporter
 * only has to be added to this one function.
 * @param {string} fmtKey
 * @param {number} linesPerSlide
 * @param {string} [slideLeftover] what happens to a leftover line (D-241)
 * @returns {{linesPerSlide: number, slideLeftover: string}|{maxLinesPerSlide: number, slideLeftover: string}}
 */
function exportOptionsFor(fmtKey, linesPerSlide, slideLeftover = 'strict') {
    return fmtKey === 'proPresenter7'
        ? { linesPerSlide: linesPerSlide, slideLeftover }
        : { maxLinesPerSlide: linesPerSlide, slideLeftover };
}

/** Lines per slide and the ProPresenter choices, just above the list of formats. */
function addExportOptions(menu, songId) {
    const divider = menu.querySelector && menu.querySelector('.dropdown-divider');
    const before = divider ? divider.closest('li') : null;
    mountSlideLines(menu, { before });
    mountPp7Options(menu, {
        before,
        song: () => songOnPage(menu),
        fullSong: songId ? async () => (await fetchSongsForExport([songId])).songs[0] || null : undefined,
    });
}

/** The song page's song, as far as the Album preview needs it; null on a songbook menu. */
function songOnPage(menu) {
    const page = menu.classList.contains('song-export-menu') ? document.querySelector('.page-song') : null;
    if (!page) { return null; }
    const d = page.dataset;
    return { songbookName: d.songbookName, songbook: d.songbook, songbookDisplayAbbr: d.songbookAbbrLabel, number: d.songNumber };
}

/**
 * Wire a song-view "Export ▾" dropdown. The dropdown markup (button +
 * `.song-export-menu` with `[data-export-format]` items) lives in song.php;
 * this binds the clicks.
 * @param {string} songId
 */
export function initSongExport(songId) {
    const menu = document.querySelector('.song-export-menu');
    if (!menu || menu.dataset.wired === '1' || !songId) { return; }
    menu.dataset.wired = '1';
    addExportOptions(menu, songId);

    menu.querySelectorAll('[data-export-format]').forEach((item) => {
        item.addEventListener('click', async () => {
            const fmtKey = item.dataset.exportFormat;
            try {
                toast('Preparing export…', 'info');
                /* Asked at click time, so a change in the box counts at once. */
                const slides = await slideLinesFor(menu);
                const options = exportOptionsFor(fmtKey, slides.lines, slides.leftover);
                const note = slideLinesNote(fmtKey, slides);
                const said = note ? note + ' ' : '';
                const got = await fetchSongsForExport([songId]);
                if (!(await showLeftOut(got.leftOut, { total: 1, kept: got.songs.length }))) { return; }
                const data = { song: got.songs[0] };
                if (!data.song) { throw new Error('song not found'); }
                if (fmtKey === 'proPresenter7') {
                    await loadPP7();
                    /* #1566 — exportSong() is async (it encodes the protobuf
                       then triggers the download); the songbook path below
                       (initSongbookExport) already awaits its bundle
                       equivalent. Missing this await let an encode failure
                       become an unhandled promise rejection instead of the
                       catch block's toast — the user saw nothing at all.
                       #1979 — export through exportSongAsBundle: when the song
                       has PUBLIC background video/image it produces a
                       `.probundle` that embeds the media; otherwise it degrades
                       to a bare `.pro` (identical to the old exportSong path). */
                    var ppResult = await window.iHymnsProPresenter.exportSongAsBundle(data.song, options);
                    const how = window.iHymnsProPresenter.howToOpen || '';
                    if (ppResult && ppResult.mediaIncluded) {
                        toast('Included the background in a ProPresenter bundle (experimental). ' + said + how, 'success', 8000);
                    } else if (ppResult && ppResult.mediaError) {
                        toast('Downloaded without its background, which could not be added. ' + said + how, 'warning', 8000);
                    } else {
                        toast('Downloaded. ' + said + how, 'success', 6000);
                    }
                    return;
                }
                await loadExportLibs();
                const fmt = window.iHymnsFormatExport && window.iHymnsFormatExport[fmtKey];
                if (!fmt || typeof fmt.exportSong !== 'function') { throw new Error('format unavailable'); }
                fmt.exportSong(data.song, options);
                if (note) { toast(note, 'info', 6000); }
            } catch (err) {
                console.error('[Export] song export failed:', err);
                toast(exportFailureMessage(err, 'song'), 'danger');
            }
        });
    });
}

/**
 * CORE: export songbook `abbr` as format `fmtKey`. This is the ONE place
 * that knows the `songbook_export` fetch, the songbook meta shape, and the
 * ProPresenter-7 `.probundle` special case (#887) — every caller (the
 * single-menu /songbook/ wiring below and the per-tile /songbooks list
 * wiring) goes through this, per the modularity rule (.claude/CLAUDE.md) —
 * a second copy of this logic is exactly the drift #1570 already had to
 * clean up once (the songbook menu missing ChordPro).
 * @param {string} abbr    Songbook abbreviation (e.g. 'MP')
 * @param {string} fmtKey  One of the `data-export-format` keys in export-menu.php
 * @param {number} [linesPerSlide] 0 (default) = all on one slide (#1918)
 * @param {number} [knownSongCount] The DOM-first count the CALLER already
 *   consulted (via `confirmLargeExport()`) before this fetch started — pass
 *   `NaN`/`undefined` when no such count was available. #1571: this is what
 *   lets the post-fetch belt below tell "the caller already asked and the
 *   user already answered" apart from "nobody asked yet", so a book whose
 *   DOM count WAS known never gets double-prompted once the real count
 *   comes back from the server.
 * @returns {Promise<void>} Resolves once the download has been triggered (or
 *   the user declined the post-fetch belt's confirm — a QUIET return, no
 *   error); rejects with an Error (carrying `.status` for an HTTP failure) —
 *   the caller turns that into plain words with exportFailureMessage().
 */
async function exportSongbookAs(abbr, fmtKey, slides, knownSongCount) {
    const data = await fetchJson('/api?action=songbook_export&abbr=' + encodeURIComponent(abbr));
    const result = await buildSongbookExport(data, abbr, fmtKey, slides.lines, knownSongCount,
        { slideLeftover: slides.leftover });
    const note = slideLinesNote(fmtKey, slides);
    if (result && fmtKey === 'proPresenter7') {
        toast('Downloaded. ' + (note ? note + ' ' : '') + (window.iHymnsProPresenter.howToOpen || ''), 'success', 6000);
    } else if (note) {
        toast(note, 'info', 6000);
    }
}

/**
 * Turn an already-fetched `{songs, songbook}` bundle into the download. Split
 * out of exportSongbookAs() (#1601 D) so Song Editor v2 can fetch the STAFF
 * bundle itself and still use the one builder (PP7 bundle, lines per slide,
 * large-export confirm). `extraOptions` adds format options the caller wants
 * on top; the public page passes none. An `onProgress(done, total)` there replaces
 * the built-in progress messages (#2570: admin pages have no place to show them).
 */
export async function buildSongbookExport(data, abbr, fmtKey, linesPerSlide, knownSongCount, extraOptions) {
    const songs = data && data.songs;
    /* #2439 — say what was left out BEFORE anything is saved. Every song left
       out: the pop-up gives the reason and no file is made (quiet return, not
       the "couldn't create that file" error). A really empty book (nothing
       left out either) keeps the "no songs" path below. */
    const leftOut = data && data.leftOut;
    if (Array.isArray(songs) && leftOutCount(leftOut)) {
        if (!(await showLeftOut(leftOut, { total: songs.length + leftOutCount(leftOut), kept: songs.length }))) { return; }
    }
    if (!Array.isArray(songs) || !songs.length) { throw new Error('no songs to export'); }
    /* #1571 post-fetch belt: only re-consult the confirm when the caller's
       OWN DOM-first count was unavailable (an older cached fragment missing
       the count attribute) — when it WAS available, wireSongbookExportMenu()
       already asked and the user already answered; asking again here would
       double-prompt the common case. The server work is already spent
       either way, but the CLIENT encode below is the bigger stall and is
       still worth consenting to. */
    if (!Number.isFinite(knownSongCount) && !(await confirmLargeExport(songs.length))) {
        return; // quiet decline — no error toast, same as a small/normal export
    }
    /* #1919 — the names format-export.js reads; any other spelling gives every
       songbook ZIP the same generic name. */
    const meta = {
        songbookName: (data.songbook && (data.songbook.name || data.songbook.id)) || abbr,
        songbookAbbr: (data.songbook && (data.songbook.id || data.songbook.abbreviation)) || abbr,
    };
    const options = Object.assign({}, exportOptionsFor(fmtKey, linesPerSlide || 0), extraOptions || {});
    if (fmtKey === 'proPresenter7') {
        /* PP7 exports a whole songbook as a .probundle (#887). Progress is
           threaded through for THIS format only (#1571 §3.3c) — the text
           formats below are synchronous string-builders measured in
           hundreds of ms; threading progress through all eight of them is
           deferred polish, not this fix. */
        await loadPP7();
        return await window.iHymnsProPresenter.exportAllAsBundle(songs, {
            songbookAbbrev: meta.songbookAbbr,
            songbookName:   meta.songbookName,
            linesPerSlide:  options.linesPerSlide,
            slideLeftover:  options.slideLeftover,
            onProgress:     typeof options.onProgress === 'function' ? options.onProgress : makeExportProgressToast(songs.length),
        });
    }
    await loadExportLibs();
    const fmt = window.iHymnsFormatExport && window.iHymnsFormatExport[fmtKey];
    if (!fmt || typeof fmt.exportSongbook !== 'function') { throw new Error('format unavailable'); }
    return fmt.exportSongbook(songs, Object.assign({}, meta, options)) || true;
}

/**
 * Bind click handlers on one songbook export `<ul>` (its `[data-export-format]`
 * items) to `exportSongbookAs(abbr, …)`. Shared by both the single-menu
 * /songbook/ wiring (`initSongbookExport`) and the per-tile /songbooks list
 * wiring (`initSongbookListExport`) below — the wiring boilerplate (toast,
 * idempotency guard, error handling) is identical either way; only WHICH
 * menu and WHICH abbr differ per caller.
 * @param {Element|null} menu
 * @param {string} abbr
 * @param {number} [songCount] DOM-first song count for the #1571 confirm
 *   (`data-songbook-songs` on the /songbooks list, or
 *   `data-songbook-song-count` on /songbook — see each caller below).
 *   `NaN`/`undefined` when unavailable; `exportSongbookAs()`'s post-fetch
 *   belt then takes over once the real count is known.
 */
function wireSongbookExportMenu(menu, abbr, songCount) {
    if (!menu || menu.dataset.wired === '1' || !abbr) { return; }
    menu.dataset.wired = '1';
    addExportOptions(menu);

    menu.querySelectorAll('[data-export-format]').forEach((item) => {
        item.addEventListener('click', async () => {
            const fmtKey = item.dataset.exportFormat;
            /* #1571 — pre-fetch confirm, using whatever DOM-first count this
               caller resolved. A decline is a quiet return: no fetch, no
               toast, no error. */
            if (!(await confirmLargeExport(songCount))) { return; }
            try {
                toast('Preparing songbook export…', 'info');
                await exportSongbookAs(abbr, fmtKey, await slideLinesFor(menu), songCount);
            } catch (err) {
                console.error('[Export] songbook export failed:', err);
                toast(exportFailureMessage(err, 'songbook'), 'danger');
            }
        });
    });
}

/**
 * Wire a songbook-view "Export songbook ▾" dropdown — /songbook/<abbr>,
 * ONE menu on the page. Signature unchanged (#1607): router.js still calls
 * `initSongbookExport(abbr)` with the single abbreviation read from
 * `.page-songbook`'s `data-songbook-abbr`.
 *
 * #1571 — the song count for the large-export confirm is read DOM-first
 * from that SAME `.page-songbook` element's `data-songbook-song-count`
 * (`includes/pages/songbook.php`, same-for-everyone static markup — safe on
 * a shared-cache fragment, rule #6). `parseInt` of a missing/malformed
 * attribute yields `NaN`, which `confirmLargeExport()`/`exportSongbookAs()`
 * both already treat as "unknown — don't nag pre-fetch, check again after".
 * @param {string} abbr  Songbook abbreviation (e.g. 'MP')
 */
export function initSongbookExport(abbr) {
    const page = document.querySelector('.page-songbook');
    const songCount = page ? parseInt(page.dataset.songbookSongCount, 10) : NaN;
    wireSongbookExportMenu(document.querySelector('.songbook-export-menu'), abbr, songCount);
}

/**
 * Wire EVERY per-tile "Export songbook ▾" dropdown on the /songbooks LIST
 * page (#1607). Unlike `initSongbookExport()` above (one menu, one abbr
 * closed over by the caller), this page renders N tiles — so each menu's
 * abbreviation is read from its OWN tile's `data-songbook-id`
 * (includes/pages/songbooks.php), not passed in. `wireSongbookExportMenu()`'s
 * per-menu `dataset.wired` guard makes this idempotent across repeated
 * /songbooks navigations, same as the single-menu case.
 *
 * #1571 — the song count for the large-export confirm is read DOM-first
 * from that SAME tile's PRE-EXISTING `data-songbook-songs` attribute
 * (`includes/pages/songbooks.php:116`) — no new markup needed here, unlike
 * the single-menu case above.
 */
export function initSongbookListExport() {
    document.querySelectorAll('.songbook-list-export-menu').forEach((menu) => {
        const tile = menu.closest('[data-songbook-id]');
        const abbr = tile ? tile.dataset.songbookId : '';
        const songCount = tile ? parseInt(tile.dataset.songbookSongs, 10) : NaN;
        wireSongbookExportMenu(menu, abbr, songCount);
    });
}
