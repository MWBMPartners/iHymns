/* ==========================================================================
 *  export.js — the v2 Song Editor EXPORT menu (#1200, Phase 4)
 *
 *  Single-song export to the worship formats, REUSING the existing pure
 *  serializers (window.iHymnsFormatExport for OpenSong/OpenLP/VideoPsalm/
 *  FreeShow/Proclaim/ProPresenter 6, window.iHymnsProPresenter for PP7) +
 *  the server-side EasyWorship endpoint — no serializer is re-implemented
 *  (CLAUDE.md modularity rule). The only glue is an adapter that maps the v2
 *  reactive store (PascalCase scalars + per-role credit objects) into the flat
 *  legacy song shape those serializers consume.
 *
 *  mountExportMenu(menuEl, { store, songId, toast, api, isDirty }) -> teardown fn
 *    menuEl : the <ul class="dropdown-menu"> to populate.
 * ========================================================================== */

/* Side-effect only (#1721): loading this module hangs its filename helpers
   off `window.iHymnsExportFilename`, which format-export.js's baseFilename()
   reads so an exported song's file is named the SAME way here as it is by
   the editor's other "Export song" (raw JSON) feature and the public song
   page. No binding is imported because nothing in THIS file calls these
   functions directly — format-export.js does, via the global, since it's a
   plain classic <script> that can't `import` an ES module itself (see its
   own comment on baseFilename()). This mirrors tags-tab.js's identical
   side-effect import of combobox-a11y.js. */
import '../../../js/modules/export-filename.js';
import { mountPp7Options } from '../../../js/modules/pp7-options.js';
import { showLeftOut, leftOutCount } from '../../../js/modules/export-left-out.js';
import { allowedScreenSongs, askBeforeServerFile } from './export-check.js';   // #2439

/* Formats never opened in the real app are labelled Experimental until real
   samples prove them (D-029). One list for every export picker in this editor. */
export const EXPERIMENTAL_FORMATS = Object.freeze(['proclaim', 'easyWorship']);
export function experimentalLabel(label, key) {
    return EXPERIMENTAL_FORMATS.includes(key) ? label + ' (Experimental)' : label;
}

/* What the format cannot hold (includes/ihymns_interchange.php writes the words and main details only). */
export const IHYMNS_JSON_LEAVES_OUT = 'The iHymns JSON file holds words and main details only. It leaves out chords, section names, singing parts, '
    + 'arrangers and other extra credits, tags, tune names and other codes, links, notes and translations on lines, and audio and sheet music.';

/**
 * Download the iHymns interchange JSON the server built for { id } or { abbr }
 * (#1601 D), and say plainly what it left out. The server writes the SAVED
 * songs, so the caller warns about unsaved changes. `filename` overrides the
 * server's (the whole-book export names it like the other book exports).
 */
export async function downloadIHymnsExport(api, params, toast, filename) {
    const data = await api.ihymnsExport(params);
    /* #2439 — what this account may not export is shown before the file is saved. (`leftOut` below is
       different: songs this FORMAT cannot hold.) */
    if (leftOutCount(data.accessLeftOut)) {
        const kept = ((data.document && data.document.songs) || []).length;
        const total = kept + leftOutCount(data.accessLeftOut);
        if (!(await showLeftOut(data.accessLeftOut, { total: total, kept: kept }))) { return; }
    }
    const url = URL.createObjectURL(new Blob([JSON.stringify(data.document)], { type: 'application/json' }));
    const a = document.createElement('a');
    a.href = url;
    a.download = filename || data.filename;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    setTimeout(() => URL.revokeObjectURL(url), 1000);
    const left = data.leftOut || [];
    if (left.length) {
        toast(left.length + ' song(s) were left out: ' + left.slice(0, 3).map((x) => x.id + ' (' + x.reason + ')').join('; ')
            + (left.length > 3 ? '…' : ''), 'warning');
    }
    const notes = data.notes || [];
    if (notes.length) {
        toast(notes.slice(0, 3).map((x) => (x.id ? x.id + ': ' : '') + x.note).join('; ') + (notes.length > 3 ? '…' : ''), 'info');
    }
    toast(IHYMNS_JSON_LEAVES_OUT, 'info');
    toast('Exported ' + a.download, 'success');
}

/* The song's own running order (positions into the sorted sections), which the store holds as the raw
   ArrangementJson text. null when none is set. */
function runningOrder(json) {
    try {
        const parsed = JSON.parse(json || 'null');
        return Array.isArray(parsed) ? parsed : null;
    } catch (_e) {
        return null;
    }
}

/* v2 store slices -> the flat song object the legacy serializers expect:
   {title, number, songbook, songbookName, language, copyright, ccli, tuneName,
    writers:[name], composers:[name], arrangers:[name], artists:[name],
    components:[{type, number, lines[], chords[]|null}], arrangement:[int]|null}. */
function buildExportSong(store) {
    const s = store.get('song') || {};
    /* The songbook's details, only while the song is still in the book they were read for (#2486). */
    const loaded = store.get('songbookDetails');
    const book = loaded && loaded.abbr === (s.SongbookAbbr || '') ? loaded : {};
    const credits = store.get('credits') || {};
    const names = (role) => (Array.isArray(credits[role]) ? credits[role] : [])
        .map((c) => c.name).filter(Boolean);
    const holders = (store.get('copyrightHolders') || []).map((h) => h.name).filter(Boolean);
    const ticked = (v) => v === true || Number(v) === 1;
    const components = (store.get('components') || []).slice()
        .sort((a, b) => (a.sortOrder || 0) - (b.sortOrder || 0))
        /* `chords` is carried through because ChordPro's inline [chord] markers
           are built from it (#1080). Without it the v2 editor's own
           "Export ▸ ChordPro" silently produced a LYRICS-ONLY file while the
           public song-page export produced a correct chord sheet — the menu
           worked, a file downloaded, and the entire point of the format was
           missing. That is the same looks-alive-but-isn't class as #1565.

           The store holds `chords` as null or an array parallel to `lines`
           (structure-tab.js:44), which is exactly the shape
           format-export.js's buildChordPro() expects, so it passes straight
           through with the same defensive Array.isArray guard as `lines`. */
        .map((c) => ({
            type:   c.type,
            number: c.number,
            lines:  Array.isArray(c.lines)  ? c.lines  : [],
            chords: Array.isArray(c.chords) ? c.chords : null,
            notes:  Array.isArray(c.notes)  ? c.notes  : null,   // ProPresenter slide notes
        }));
    return {
        id:           s.SongId || s.id || '',
        title:        s.Title || '',
        number:       (s.Number != null && s.Number !== '') ? s.Number : '',
        songbook:     s.SongbookAbbr || '',
        /* No abbreviation in place of a name we do not have: the Album box would call it the book. */
        songbookName: book.songbookName || '',
        songbookDisplayAbbr: book.songbookDisplayAbbr || '',
        songbookPublisher: book.songbookPublisher || '',
        songbookYear: book.songbookYear || '',
        songbookMaxNumber: store.get('songbookMaxNumber') || 0,
        language:     s.Language || '',
        copyright:    s.Copyright || '',
        ccli:         s.Ccli || '',
        tuneName:     s.TuneName || '',
        writers:      names('writers'),
        composers:    names('composers'),
        arrangers:    names('arrangers'),
        adaptors:     names('adaptors'),
        translators:  names('translators'),
        artists:      names('artists'),
        copyrightYears:     s.CopyrightYears || '',
        copyrightHolder:    s.CopyrightHolder || '',
        copyrightHolders:   holders,
        lyricsPublicDomain: ticked(s.LyricsPublicDomain),
        musicPublicDomain:  ticked(s.MusicPublicDomain),
        iswc:               s.Iswc || '',
        subtitle:           s.Subtitle || '',
        firstPublishedYear: s.FirstPublishedYear || null,
        /* The key and the tune's metre as loaded; the metre only while the tune is the one it was read for. */
        songKey:      (store.get('musicDetails') || {}).songKey || '',
        tuneMeter:    (store.get('musicDetails') || {}).tuneName === (s.TuneName || '') ? (store.get('musicDetails') || {}).tuneMeter || '' : '',
        components:   components,
        arrangement:  runningOrder(s.ArrangementJson),
    };
}

export function mountExportMenu(menuEl, opts) {
    const { store, songId } = opts;
    const toast = opts.toast || function () {};

    const fmt = (window.iHymnsFormatExport && typeof window.iHymnsFormatExport === 'object') ? window.iHymnsFormatExport : null;
    const pp7 = (window.iHymnsProPresenter && typeof window.iHymnsProPresenter === 'object') ? window.iHymnsProPresenter : null;

    /* [label, handler]. A handler that's null renders as a disabled item. */
    const ITEMS = [
        ['ProPresenter 7', pp7 ? () => exportPP7() : null],
        ['ProPresenter 6', fmt ? () => runFmt('proPresenter6') : null],
        ['OpenSong',       fmt ? () => runFmt('openSong') : null],
        ['OpenLP / OpenLyrics', fmt ? () => runFmt('openLyrics') : null],
        ['VideoPsalm',     fmt ? () => runFmt('videoPsalm') : null],
        ['FreeShow',       fmt ? () => runFmt('freeShow') : null],
        [experimentalLabel('Proclaim', 'proclaim'), fmt ? () => runFmt('proclaim') : null],
        /* ChordPro (#2068) — format-export.js has always built this format
           (window.iHymnsFormatExport.chordPro) and it's offered on the
           PUBLIC song/songbook Export menu (includes/partials/export-menu.php),
           but this ITEMS array never had a row for it, so the v2 editor's
           own menu simply never offered it — no error, no disabled item,
           just a format that quietly didn't exist here. (The v1 editor's
           own export list, manage/editor/index.php's bindFormat() calls,
           is missing it too, for the same reason — out of scope for this
           file, filed separately.) tests/test-v2-export-menu-formats.js
           now checks this list against format-export.js's real format keys
           so a future format can't go missing the same way twice. */
        ['ChordPro',       fmt ? () => runFmt('chordPro') : null],
        [experimentalLabel('EasyWorship', 'easyWorship'), () => exportEasyWorship()],
        ['iHymns JSON',    opts.api ? () => exportIHymns() : null],
    ];

    /**
     * Max lyric lines per slide — the one per-format export option v1 exposed
     * and v2 hardcoded to 0 (#1628 item 5, restoring #1065).
     *
     * ELI5: how many lines of lyrics go on one presentation slide. 0 means "keep
     * each verse whole", which is the right answer until a verse is too long for
     * the screen at the back of the hall.
     *
     * Detail: v2 passed a literal `0` to every serializer, so the setting simply
     * did not exist — a curator preparing for a venue with a small screen had no
     * way to split slides without leaving the editor. The value is read at CLICK
     * time, not at mount, so changing the number and then picking a format works
     * without any re-render or change plumbing.
     *
     * Shares v1's localStorage key deliberately: it is one operator preference
     * about one projector, not a per-editor setting, so a curator who set it in
     * v1 keeps it in v2 and vice-versa across the #1601 cutover.
     */
    const LINES_PER_SLIDE_KEY = 'ihymns_export_lines_per_slide';

    function readStoredLinesPerSlide() {
        try {
            const stored = parseInt(window.localStorage.getItem(LINES_PER_SLIDE_KEY), 10);
            return (!isNaN(stored) && stored > 0) ? Math.min(stored, 20) : 0;
        } catch (_e) {
            return 0;   // storage can throw in private mode / with cookies blocked
        }
    }

    /* Clamped to the same 0-20 as v1's input. A serializer handed a negative or
       absurd value produces a file nobody can use, and the failure shows up in
       ProPresenter rather than here. */
    function linesPerSlide() {
        const el = document.getElementById('v2-export-lines-per-slide');
        if (!el) { return readStoredLinesPerSlide(); }
        const v = parseInt(el.value, 10);
        return (!isNaN(v) && v > 0) ? Math.min(v, 20) : 0;
    }

    /* The song on screen as it may be exported (#2439: the server is asked first), or null to stop. */
    async function screenSong() {
        const allowed = await allowedScreenSongs([buildExportSong(store)]);
        return allowed ? allowed[0] : null;
    }

    async function runFmt(key) {
        try {
            const song = await screenSong();
            if (!song) { return; }
            const r = fmt[key].exportSong(song, { maxLinesPerSlide: linesPerSlide() });
            toast('Exported ' + r.filename, 'success');
        } catch (e) {
            toast('Export failed: ' + e.message, 'danger');
        }
    }

    async function exportPP7() {
        try {
            if (typeof pp7.init === 'function') { await pp7.init(); }
            const song = await screenSong();
            if (!song) { return; }
            const r = await pp7.exportSong(song, { linesPerSlide: linesPerSlide() });
            toast('Exported ' + r.filename + '. ' + (pp7.howToOpen || ''), 'success');
        } catch (e) {
            toast('ProPresenter 7 export failed: ' + e.message, 'danger');
        }
    }

    /* The iHymns interchange file, built server-side from the SAVED song. It holds
       words and main details only (no chords, section names or singing parts). */
    async function exportIHymns() {
        if (!songId) { toast('Open a song first.', 'danger'); return; }
        if (typeof opts.isDirty === 'function' && opts.isDirty()) {
            toast('This file holds the last saved version. Save first to include your changes.', 'warning');
        }
        try {
            await downloadIHymnsExport(opts.api, { id: songId }, toast);
        } catch (e) {
            toast('Export failed: ' + e.message, 'danger');
        }
    }

    /* EasyWorship is generated server-side (SQLite) — trigger a download of the
       gated GET endpoint (same-origin cookie carries the editor session). Points
       at the v2 API (api2.php), not the legacy api.php: v1's `easyworship_export`
       action was one of the endpoints epic #1601's retirement would have broken,
       so #1678 gave api2.php its own case backed by the same shared helpers. */
    async function exportEasyWorship() {
        if (!songId) { toast('Open a song first.', 'danger'); return; }
        /* #2439 — a plain download cannot show a refusal, so ask first. */
        try {
            if (!(await askBeforeServerFile({ ids: [songId] }))) { return; }
        } catch (e) {
            toast(e.message, 'danger');
            return;
        }
        /* Same setting as the client-side formats (#1628 item 5) — EasyWorship is
           generated server-side, so it travels as a query param instead of an
           options object, but it must honour the same number or the one
           server-rendered format would quietly ignore the operator's choice.
           #1855: extensionless URL — the literal .php form is 301'd by
           .htaccess; this is a GET so it would still work, but going straight
           to the clean URL skips the redirect hop (matches api-client.js). */
        const url = '/manage/editor/api2?action=easyworship_export&id=' + encodeURIComponent(songId)
            + '&maxLinesPerSlide=' + encodeURIComponent(String(linesPerSlide()));
        const a = document.createElement('a');
        a.href = url;
        a.rel = 'noopener';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
    }

    /* ---- render the dropdown items ---- */
    menuEl.innerHTML = '';
    const cleanups = [];
    ITEMS.forEach(([label, handler]) => {
        const li = document.createElement('li');
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'dropdown-item' + (handler ? '' : ' disabled');
        btn.textContent = label;
        if (handler) {
            btn.addEventListener('click', handler);
            cleanups.push(() => btn.removeEventListener('click', handler));
        } else {
            btn.title = 'Export module not loaded';
        }
        li.appendChild(btn);
        menuEl.appendChild(li);
    });

    /* ---- the lines-per-slide control, below a divider (v1's layout) ---- */
    const sepLi = document.createElement('li');
    const sep = document.createElement('hr');
    sep.className = 'dropdown-divider';
    sepLi.appendChild(sep);
    menuEl.appendChild(sepLi);

    const optLi = document.createElement('li');
    const optWrap = document.createElement('div');
    optWrap.className = 'px-3 py-1';
    const optLabel = document.createElement('label');
    optLabel.className = 'form-label small mb-1 d-block';
    optLabel.setAttribute('for', 'v2-export-lines-per-slide');
    optLabel.textContent = 'Max lines / slide';
    const optHint = document.createElement('span');
    optHint.className = 'text-muted';
    optHint.textContent = ' · presentation formats';
    optLabel.appendChild(optHint);
    const optInput = document.createElement('input');
    optInput.type = 'number';
    optInput.className = 'form-control form-control-sm';
    optInput.id = 'v2-export-lines-per-slide';
    optInput.min = '0';
    optInput.max = '20';
    optInput.step = '1';
    optInput.style.width = '5rem';
    optInput.value = String(readStoredLinesPerSlide());
    optInput.title = '0 = keep each verse on one slide. Remembered as your default.';
    /* The visible label already names this control, so aria-label would only
       ADD a second, competing accessible name (WCAG 2.5.3 Label in Name).
       https://www.w3.org/WAI/WCAG21/Understanding/label-in-name.html */

    /* Clicking inside the menu must not close it — Bootstrap's dropdown treats a
       click anywhere in .dropdown-menu as a dismiss trigger, so without this the
       menu shuts the instant the curator focuses the field and the setting is
       unreachable. Same reason v1 wraps its control in a plain <li>. */
    const stop = (e) => e.stopPropagation();
    optWrap.addEventListener('click', stop);
    cleanups.push(() => optWrap.removeEventListener('click', stop));

    /* Persist on change so the number is a remembered default, not a per-session
       one — a curator sets it once for their venue's screen. */
    const persist = () => {
        try {
            window.localStorage.setItem(LINES_PER_SLIDE_KEY, String(linesPerSlide()));
        } catch (_e) { /* private mode — the value still applies to this export */ }
    };
    optInput.addEventListener('change', persist);
    cleanups.push(() => optInput.removeEventListener('change', persist));

    optWrap.append(optLabel, optInput);
    optLi.appendChild(optWrap);
    menuEl.appendChild(optLi);
    mountPp7Options(menuEl, { song: () => ((store.get('song') || {}).Title ? buildExportSong(store) : null) });

    return function teardown() {
        cleanups.forEach((fn) => fn());
        menuEl.innerHTML = '';
    };
}
