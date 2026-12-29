/* ============================================================================
 * iHymns — Song print templates (#1350)
 *
 * Replaces window.print() on the chromed song page with a CLEAN standalone print
 * document built from the song's structured data (?action=song_data), in a
 * user-chosen template.
 *
 * Phase 1: built-in templates + picker. Phase 2 (this): templates are an ordered
 * BLOCK LIST so curators can compose their own in the WYSIWYG editor at
 * /manage/print-templates (saved to tblPrintTemplates, fetched via
 * ?action=print_templates and merged into the picker). The 3 built-ins below stay
 * in JS so printing always works offline. The block renderer is EXPORTED so the
 * admin editor's live preview is byte-identical to the printed page (one source of
 * truth).
 *
 * A template = { id?, name, blocks: [{type, …options}], pageOptions: {fontPt, columns} }.
 *
 * Docs: https://developer.mozilla.org/en-US/docs/Web/API/Window/print
 * ========================================================================== */

import { apiFetch } from '../utils/api-client.js';
import { fetchMyOrgs } from './org-logo.js';   /* #1840 — the shared my_organisations fetch */
/* #2439 — a printout or file takes its songs from the export check, and shows what was left out. */
import { fetchSongsForExport, exportOfflineMessage } from './export-songs.js';
import { showLeftOut, leftOutCount } from './export-left-out.js';
/* #2073 commit 8 — "who sings this line" (voice parts + echo) in print/PDF
   output. renderLyrics() below already interleaves a per-line CHORD row and
   uses `<div class="print-line">` rather than `<p>`, so — unlike
   js/modules/setlist.js's two simple re-renders — it calls these smaller
   PRIMITIVES directly inside its own existing loop instead of routing
   through the composite `renderComponentLinesHtml()`. Both paths share the
   SAME underlying pieces (run detection, chip HTML, span-aware line HTML,
   held byte-identical to the PHP renderer by
   tests/test-voice-render-lockstep.js) — only the outer assembly differs,
   because print's own line shape genuinely differs from song.php's. */
import { voiceRunsByLineIndex, voiceSpansByLineIndex, voiceRunOpenTag, voiceChipsHtml, voiceLineHtml } from './voice-parts-render.js';

/* Block-type registry — drives BOTH the renderer (below) and the editor's palette.
   `label` = editor display; `options` = editable per-block option keys + defaults. */
export const PRINT_BLOCK_TYPES = {
    title:       { label: 'Title',           options: {} },
    subtitle:    { label: 'Songbook + number', options: { showBook: true, showNumber: true, bookAbbr: false } },  /* #1767 B — bookAbbr shows the abbreviation instead of the full name */
    credits:     { label: 'Credits (authors)', options: {} },
    lyrics:      { label: 'Lyrics',          options: { showLabels: true, showChords: false, columns: 1, align: 'left', size: 'md' } },  /* #1767 A — align + font scale */
    copyright:   { label: 'Copyright',       options: {} },
    identifiers: { label: 'CCLI / ISWC',     options: { ccli: true, iswc: true } },
    scripture:   { label: 'Scripture ref.',  options: {} },                        /* #1767 N — tblSongScriptureRefs via ?include=scriptureRefs */
    tune:        { label: 'Tune + metre',    options: { showMetre: true } },       /* #1767 O — tuneName base + metre via ?include=tune */
    themes:      { label: 'Themes / tags',   options: {} },                        /* #1767 P — song.tags (#1152 theme vocab), already in payload */
    text:        { label: 'Custom text',     options: { content: '' } },
    permalink:   { label: 'Permalink (URL)', options: {} },
    qr:          { label: 'QR code',         options: { size: 'md' } },            /* #1767 R — QR of the permalink, rendered as an <img> to the CueRCode-backed /qr */
    logo:        { label: 'Organisation logo', options: { kind: 'auto', size: 'md', align: 'center' } },  /* #1830 — the org's uploaded branding, rendered as an <img> to /org-logo */
    spacer:      { label: 'Spacer',          options: { size: 'md' } },
    pagebreak:   { label: 'Page break',      options: {} },
};

/* #1830 — client mirror of IHYMNS_ORG_LOGO_KINDS (includes/org_logo_helpers.php).
   Key order IS the 'auto' fallback ladder (§4.1/§6.3 of the plan) — kept in
   lockstep with the PHP registry by tests/php/test-org-logo-surfaces.php
   (order drift is ladder drift, rule #35: a mechanism, not a comment). Only
   the label is needed client-side (the editor's `kind` picker); the
   one-line description lives server-side only. */
export const ORG_LOGO_KINDS = {
    primary: 'Primary logo',
    full: 'Combined logo',
    horizontal: 'Wide layout',
    stacked: 'Stacked layout',
    emblem: 'Symbol only',
    logotype: 'Name only',
    secondary: 'Alternative logo',
    monochrome: 'Single-colour',
    reversed: 'Light-on-dark',
    favicon: 'App icon',
};

/* Page-level option registry (#1767 G/V/AB/AM/F) — the SAME pattern as
   PRINT_BLOCK_TYPES: one source of truth that drives the renderer (printCss),
   the editor's page-options panel, AND the server allow-list ($PAGE_OPTION_SCHEMA
   in manage/print-templates.php, held in lockstep by test-print-block-registry.php,
   rule #35). Adding a page option = one line here + printCss support + the PHP
   mirror. `kind` drives the editor control; `choices` lists enum values; `def` is
   the default the renderer falls back to (so an un-set option reproduces the
   prior output). */
export const PRINT_PAGE_OPTIONS = {
    fontPt:      { label: 'Base font (pt)',   kind: 'int',   def: 12, min: 6, max: 72 },
    pageSize:    { label: 'Page size',        kind: 'enum',  def: 'A4',     choices: ['A4', 'Letter', 'Legal'] },       /* #1767 G */
    lineHeight:  { label: 'Line spacing',     kind: 'enum',  def: 'normal', choices: ['tight', 'normal', 'relaxed'] }, /* #1767 F */
    contrast:    { label: 'High contrast',    kind: 'enum',  def: 'normal', choices: ['normal', 'high'] },             /* #1767 V */
    accentColor: { label: 'Accent colour',    kind: 'color', def: '' },                                                /* #1767 AM */
    inkSaver:    { label: 'Ink-saver (mono)', kind: 'bool',  def: false },                                             /* #1767 AB */

    /* #1767 remainder P4 (§4.3) — PDF-ONLY options, each flagged
       `serverOnly: true`. Browser `@page` margin-box support is too patchy
       to ship (the reason the original #1767 slice deferred the whole
       H-family) — these three exist ONLY because the server-PDF pipeline
       (includes/pdf_renderer.php, mPDF's own SetHTMLHeader/SetHTMLFooter)
       CAN honour them reliably. `printCss()` below never reads a
       `serverOnly` key (it destructures specific known keys only), so the
       browser Print path is a structural, code-level no-op for these — not
       a documentation promise. The editor's page-options panel
       (manage/print-templates.php) groups `serverOnly` entries under a
       "PDF only" heading so a curator never expects one to affect the
       browser preview. Mirrored 1:1 (including the `serverOnly` flag) into
       `$PAGE_OPTION_SCHEMA` (includes/print_template_schema.php), held in
       lockstep by tests/php/test-print-block-registry.php. */
    pageNumbers:   { label: 'Page numbers',   kind: 'bool', def: false,  serverOnly: true },                              /* #1767 U */
    runningHeader: { label: 'Running header', kind: 'enum', def: 'none', choices: ['none', 'title', 'titleBook'], serverOnly: true }, /* #1767 H */
    onePerPage:    { label: 'One song per page (batch PDFs)', kind: 'bool', def: true, serverOnly: true },                /* #1767 T */
};

/* Accepted CSS colour shape for the accent option — #rgb or #rrggbb. Validated
   IDENTICALLY here and in the PHP sanitiser (an <input type=color> only ever
   emits #rrggbb; this guards a crafted POST). */
const PRINT_ACCENT_RE = /^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/;

/* True when any component carries a non-empty chord line. */
function componentsHaveChords(song) {
    const comps = Array.isArray(song && song.components) ? song.components : [];
    return comps.some(c => Array.isArray(c && c.chords)
        && c.chords.some(x => String(Array.isArray(x) ? x.join('') : (x || '')).trim() !== ''));
}

/* True when the song lives in a PUBLISHED (official) songbook. A song in an
   unofficial songbook, a catalogue, or any non-published grouping (rule #24 —
   `tblSongbooks.IsOfficial = 0`) has no meaningful "Songbook + number", because
   such books don't assign published song numbers. The "Songbook + number"
   (subtitle) block outputs NOTHING for those songs — the songbook reference and
   the number are simply not relevant to the printout (owner directive
   2026-08-05). Determinant: the explicit `isOfficial` flag when the payload
   carries it (authoritative), otherwise the presence of a positive song number
   (the observable proxy — an unofficial/catalogue song has none). */
function songInPublishedBook(song) {
    if (song && song.isOfficial != null) { return !!song.isOfficial; }
    const n = song ? parseInt(song.number, 10) : NaN;
    return Number.isFinite(n) && n > 0;
}

/* Conditional block visibility (#1767 Y) — a UNIVERSAL `showIf` property any block
   may carry (not a per-type option), so one template can adapt to each song:
   e.g. a chords block only when the song has chords, a CCLI block only when it
   has a number. Evaluated by blockVisible() before rendering; unknown/absent =>
   visible (fail-open). The name set is mirrored by $SHOWIF_CONDITIONS in
   manage/print-templates.php, held in lockstep by the registry guard (rule #35).
   'always' is the default (no showIf) and is kept in the list so the editor's
   select has an explicit "always show" choice. */
export const PRINT_SHOWIF_CONDITIONS = {
    always:       { label: 'Always show',            test: () => true },
    hasChords:    { label: 'Only if it has chords',  test: (s) => componentsHaveChords(s) },
    hasCopyright: { label: 'Only if copyrighted',    test: (s) => !!(s && s.copyright && String(s.copyright).trim()) },
    hasCcli:      { label: 'Only if it has a CCLI #', test: (s) => !!(s && s.ccli && String(s.ccli).trim()) },
    hasScripture: { label: 'Only if it has scripture', test: (s) => Array.isArray(s && s.scriptureRefs) && s.scriptureRefs.length > 0 },
    hasThemes:    { label: 'Only if it has themes',   test: (s) => Array.isArray(s && s.tags) && s.tags.length > 0 },
    hasTune:      { label: 'Only if it has a tune',   test: (s) => !!(s && ((s.tune && s.tune.name) || s.tuneName)) },
};

/* Evaluate a block's showIf against the song. Fail-open: no condition, 'always',
   an unknown name, or a throwing predicate all render the block. */
function blockVisible(song, block) {
    const cond = block && block.showIf;
    if (!cond || cond === 'always') { return true; }
    const rule = PRINT_SHOWIF_CONDITIONS[cond];
    if (!rule || typeof rule.test !== 'function') { return true; }
    try { return !!rule.test(song); } catch (_e) { return true; }
}

/* The 3 built-ins, expressed as block templates (so built-in + custom unify). */
export const PRINT_BUILTIN_TEMPLATES = [
    { id: 'builtin:lyrics', name: 'Lyrics only', builtin: true, pageOptions: { fontPt: 12, columns: 1 },
      blocks: [ { type: 'title' }, { type: 'subtitle', showBook: true, showNumber: true },
                { type: 'lyrics', showLabels: true, showChords: false, columns: 1 },
                { type: 'copyright' }, { type: 'identifiers', ccli: true, iswc: true } ] },
    { id: 'builtin:chords', name: 'Lyrics + chords', builtin: true, pageOptions: { fontPt: 12, columns: 1 },
      blocks: [ { type: 'title' }, { type: 'subtitle', showBook: true, showNumber: true },
                { type: 'lyrics', showLabels: true, showChords: true, columns: 1 },
                { type: 'copyright' }, { type: 'identifiers', ccli: true, iswc: true } ] },
    { id: 'builtin:large', name: 'Large print', builtin: true, pageOptions: { fontPt: 18, columns: 1 },
      blocks: [ { type: 'title' }, { type: 'subtitle', showBook: true, showNumber: true },
                { type: 'lyrics', showLabels: true, showChords: false, columns: 1 },
                { type: 'copyright' } ] },
];

/* A representative song for the editor's live preview (no fetch needed). */
export const PRINT_SAMPLE_SONG = {
    id: 'SAMPLE-1', publicId: 'SAMPLEQR01',
    title: 'Amazing Grace', songbookName: 'Sample Hymnal', songbook: 'SAMPLE', number: 1,
    language: 'en', copyright: 'Public Domain', ccli: '22025', iswc: '',
    writers: ['John Newton'], composers: ['Traditional'],
    /* Sample enrichment so the editor preview renders the #1767 N/O/P blocks.
       In the real print path these arrive on song_data (tags) or via
       ?include=scriptureRefs,tune (scriptureRefs, tune). */
    tuneName: 'New Britain',
    tune: { name: 'New Britain', meter: 'C.M.' },
    tags: [{ name: 'Grace' }, { name: 'Salvation' }, { name: 'Assurance' }],
    scriptureRefs: [
        { book: 'Ephesians', chapter: 2, verseStart: 8, verseEnd: 9 },
        { book: 'John', chapter: 1, verseStart: 16 },
    ],
    components: [
        { type: 'verse', number: 1, lines: ['Amazing grace! how sweet the sound', 'That saved a wretch like me!'], chords: ['G        G7       C   G', 'G            D'] },
        { type: 'chorus', number: 0, lines: ['Praise God, praise God'], chords: ['C    G'] },
    ],
};

/* Minimal HTML escape — the print window/preview is assembled as a string, so every
   interpolated value MUST be escaped. */
function esc(s) {
    return String(s == null ? '' : s)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

/* #1860 Phase 5 Commit 8 — custom-first (rule #33): a curator-set
   `comp.label` replaces the derived "Verse 1" heading, mirroring
   song.php's `includes/pages/song.php:1236-1248` derivation. `typeClass`
   below (:234, unchanged) still keys off `comp.type`, so styling stays
   structural even when the printed heading is custom text. The caller
   (renderLyrics, :236) already routes this through esc() before
   interpolating into the assembled HTML string, so no separate escaping
   is needed here. */
function componentLabel(comp) {
    const custom = (comp.label != null) ? String(comp.label).trim() : '';
    if (custom !== '') return custom;
    const type = String(comp.type || 'verse');
    const cap = type.charAt(0).toUpperCase() + type.slice(1);
    const n = comp.number;
    const num = (n != null && n !== '' && !isNaN(n) && parseInt(n, 10) > 0) ? parseInt(n, 10) : null;
    return num != null ? `${cap} ${num}` : cap;
}

/* Collect formatted credit lines from whatever credit arrays the song carries. */
function creditsLines(song) {
    const map = [['writers', 'Words'], ['composers', 'Music'], ['arrangers', 'Arr.'],
                ['adaptors', 'Adapt.'], ['translators', 'Trans.'], ['artists', 'Artist']];
    const out = [];
    map.forEach(([key, label]) => {
        const arr = Array.isArray(song[key]) ? song[key].filter(Boolean) : [];
        if (arr.length) {
            const names = arr.map(v => (typeof v === 'string') ? v : (v.name || '')).filter(Boolean);
            if (names.length) { out.push(`${label}: ${names.join(', ')}`); }
        }
    });
    return out;
}

/* ---- Per-block renderers. Each returns an HTML string (or '' to render nothing). ---- */
function renderLyrics(song, block) {
    const components = Array.isArray(song.components) ? song.components : [];
    const order = (Array.isArray(song.arrangement) && song.arrangement.length)
        ? song.arrangement.map(i => components[i]).filter(Boolean) : components;
    const cols = parseInt(block.columns, 10) === 2 ? 2 : 1;
    /* #1767 A — per-block alignment + font scale (relative to the page base font
       set in printCss). Defaults (left / md=1em) preserve the prior rendering. */
    const align = (block.align === 'center' || block.align === 'right') ? block.align : 'left';
    const scale = block.size === 'lg' ? '1.15em' : block.size === 'sm' ? '0.9em' : '1em';
    /* #2073 commit 8 — chip/span option names for THIS surface (print/PDF):
       no ARIA (a printed page has no screen reader) and no data-* attributes
       (nothing here is ever queried back out of the DOM) — the chip text and
       the italic/dashed CSS in css/print.css (`.print-line--bg`) carry the
       "this is an echo" meaning on their own, same as the on-screen version. */
    const printVoiceOpts = {
        chipClass: 'print-voice-chip', rowClass: 'print-voice-chips',
        runClass: 'print-voice-run', spanClass: 'print-voice-span',
        a11y: false, dataAttrs: false,
    };
    const body = order.map((comp) => {
        const lines = Array.isArray(comp.lines) ? comp.lines : [];
        const chords = Array.isArray(comp.chords) ? comp.chords : [];
        const typeClass = 'lyric-' + esc(String(comp.type || 'verse'));
        const label = (block.showLabels !== false)
            ? `<div class="print-label">${esc(componentLabel(comp))}</div>` : '';
        const voiceRuns = voiceRunsByLineIndex(comp);
        const spansByLine = voiceSpansByLineIndex(comp);
        const linesHtml = lines.map((line, i) => {
            const chord = (block.showChords && chords[i])
                ? String(Array.isArray(chords[i]) ? chords[i].join(' ') : chords[i]).trim() : '';
            const chordHtml = chord ? `<div class="print-chord">${esc(chord)}</div>` : '';
            /* #2073 commit 8 — a run wrapper here is a plain <div>, a SIBLING
               of each line's own <div class="print-line">, exactly the same
               "chip never nests inside the line" shape song.php uses (rule
               #22's ONE renderer, applied to a different outer skeleton). */
            const run = voiceRuns[i] || null;
            const openHtml = (run && run.start) ? voiceRunOpenTag(run.parts, printVoiceOpts) + voiceChipsHtml(run.parts, printVoiceOpts) : '';
            const closeHtml = (run && run.end) ? '</div>' : '';
            const bgClass = (run && run.allBg) ? ' print-line--bg' : '';
            const text = (line && String(line).trim()) ? voiceLineHtml(line, spansByLine[i] || [], printVoiceOpts) : '&nbsp;';
            return `${openHtml}${chordHtml}<div class="print-line${bgClass}">${text}</div>${closeHtml}`;
        }).join('');
        return `<div class="print-component ${typeClass}">${label}${linesHtml}</div>`;
    }).join('');
    return `<div class="print-lyrics" style="columns:${cols};column-gap:1.5em;text-align:${align};font-size:${scale}">${body || '<p>(No lyrics)</p>'}</div>`;
}

function renderBlock(song, block) {
    /* #1767 Y — universal conditional visibility: hide the block when its showIf
       condition doesn't hold for this song (fail-open on unknown/absent). */
    if (!blockVisible(song, block)) { return ''; }
    switch (block.type) {
        case 'title':
            return `<h1 class="print-title">${esc(song.title || 'Untitled')}</h1>`;
        case 'subtitle': {
            /* Owner directive 2026-08-05 — a song not in a published (official)
               songbook (unofficial book / catalogue / non-published grouping)
               has no meaningful "Songbook + number", so the WHOLE block outputs
               nothing: both the songbook reference AND the number are suppressed,
               not just the (already number-gated) number. See songInPublishedBook(). */
            if (!songInPublishedBook(song)) { return ''; }
            const bits = [];
            if (block.showBook !== false && (song.songbookName || song.songbook)) {
                /* #1767 B — bookAbbr prints the abbreviation (song.songbook) rather
                   than the full name; falls back to whichever is present. */
                const bookLabel = (block.bookAbbr === true)
                    ? (song.songbook || song.songbookName)
                    : (song.songbookName || song.songbook);
                bits.push(esc(bookLabel));
            }
            if (block.showNumber !== false && song.number != null && parseInt(song.number, 10) > 0) {
                bits.push('#' + parseInt(song.number, 10));
            }
            return bits.length ? `<div class="print-subtitle">${bits.join(' · ')}</div>` : '';
        }
        case 'credits': {
            const lines = creditsLines(song);
            return lines.length ? `<div class="print-credits">${lines.map(esc).join('<br>')}</div>` : '';
        }
        case 'lyrics':
            return renderLyrics(song, block);
        case 'copyright':
            return song.copyright ? `<div class="print-footer">${esc(song.copyright)}</div>` : '';
        case 'identifiers': {
            const bits = [];
            if (block.ccli !== false && song.ccli) { bits.push('CCLI Song #' + esc(song.ccli)); }
            if (block.iswc !== false && song.iswc) { bits.push('ISWC ' + esc(song.iswc)); }
            return bits.length ? `<div class="print-footer">${bits.join('<br>')}</div>` : '';
        }
        case 'scripture': {
            /* #1767 N — scripture cross-references (tblSongScriptureRefs, #1112),
               carried on the song only when the print fetch asked for
               ?include=scriptureRefs. Renders nothing when absent (graceful, like
               copyright/identifiers). Each ref → "Book C:Vs–Ve". */
            const refs = Array.isArray(song.scriptureRefs) ? song.scriptureRefs : [];
            const fmt = refs.map((r) => {
                const bookName = String(r.book || '').trim();
                if (!bookName) { return ''; }
                let s = bookName;
                const ch = parseInt(r.chapter, 10);
                if (!isNaN(ch) && ch > 0) { s += ' ' + ch; }
                const vs = parseInt(r.verseStart, 10);
                if (!isNaN(vs) && vs > 0) {
                    s += ':' + vs;
                    const ve = parseInt(r.verseEnd, 10);
                    if (!isNaN(ve) && ve > vs) { s += '–' + ve; }   // en dash for the range
                }
                return s;
            }).filter(Boolean);
            return fmt.length ? `<div class="print-scripture">${fmt.map(esc).join('; ')}</div>` : '';
        }
        case 'tune': {
            /* #1767 O — tune name (base `tuneName`, always present) + metre
               (MeterCode, carried on song.tune only via ?include=tune, #1748).
               "Tune: <name> · <metre>" — folds to just one when the other is absent. */
            const tuneName = String((song.tune && song.tune.name) || song.tuneName || '').trim();
            const metre = (block.showMetre !== false)
                ? String((song.tune && song.tune.meter) || '').trim() : '';
            if (!tuneName && !metre) { return ''; }
            let label;
            if (tuneName && metre) { label = `Tune: ${esc(tuneName)} · ${esc(metre)}`; }
            else if (tuneName)     { label = `Tune: ${esc(tuneName)}`; }
            else                   { label = `Metre: ${esc(metre)}`; }
            return `<div class="print-tune">${label}</div>`;
        }
        case 'themes': {
            /* #1767 P — theme/tag chips (song.tags, #1152 standard vocabulary),
               already on the base song_data payload. Rendered as a comma list. */
            const tags = Array.isArray(song.tags) ? song.tags : [];
            const names = tags
                .map(t => (typeof t === 'string') ? t : (t && t.name) || '')
                .map(s => String(s).trim())
                .filter(Boolean);
            return names.length
                ? `<div class="print-themes">Themes: ${names.map(esc).join(', ')}</div>` : '';
        }
        case 'text':
            return block.content ? `<div class="print-text">${esc(block.content)}</div>` : '';
        case 'permalink': {
            /* The canonical short permalink (#1343-B PublicId when present) printed as
               text so a reader can type it to open the song — and the natural payload
               for a future QR-image upgrade of this block.
               Base = window.location.origin BY DESIGN: a real printout is produced from
               the public song page, so the origin IS the public host. (The /manage
               editor's live preview runs on the admin host, so its sample URL shows that
               host — illustrative only; the actual handout uses the public origin.) */
            const origin = (typeof window !== 'undefined' && window.location) ? window.location.origin : '';
            const pid = song.publicId || song.id || '';
            if (!pid) { return ''; }
            const url = origin + '/song/' + encodeURIComponent(pid);
            return `<div class="print-permalink">Find this song online:<br>`
                + `<span class="print-permalink-url">${esc(url)}</span></div>`;
        }
        case 'qr': {
            /* #1767 R — a scannable QR of the public permalink. The QR image is
               generated by the CueRCode API server-side and served by the
               same-origin /qr endpoint (owner directive 2026-08-05 — QR via
               CueRCode; the secret key never reaches the browser). So this stays
               a PURE synchronous <img> emit: no client library, no async pre-pass.
               The URL caption is ALWAYS shown, so if /qr can't produce a code
               (CueRCode not yet configured / unreachable → 503 → the <img> fails)
               the reader still has the link (the "typed fallback always shows"
               principle). A broken-image glyph is hidden by hideBrokenPrintImages()
               below, which the print windows call — NOT by an inline onerror
               attribute: a window opened from the app inherits its
               Content-Security-Policy, which blocks inline handlers silently.
               ELI5: the picture's address is "/qr", not "/qr.php" — the trailing
               ".php" would make the server refuse the request outright before
               qr.php's own PHP code ever runs (the .htaccess "block direct PHP
               access" rule matches on the RAW request text, which never sees a
               later rewrite), a routing bug that made every printed QR block
               dead until the /qr alias was added (see .htaccess, rules #33/#38). */
            const origin = (typeof window !== 'undefined' && window.location) ? window.location.origin : '';
            const pid = song.publicId || song.id || '';
            if (!pid) { return ''; }
            const url = origin + '/song/' + encodeURIComponent(pid);
            const px = block.size === 'lg' ? 170 : block.size === 'sm' ? 90 : 128;
            /* SVG scales, so a fixed 512 canvas prints crisply at any px. */
            const src = origin + '/qr?data=' + encodeURIComponent(url) + '&format=svg&size=512';
            return `<div class="print-qr">`
                + `<img class="print-qr-img" src="${esc(src)}" alt="QR code linking to this song online"`
                + ` width="${px}" height="${px}" style="width:${px}px;height:${px}px">`
                + `<div class="print-qr-caption">${esc(url)}</div></div>`;
        }
        case 'logo': {
            /* #1830 — the organisation's uploaded branding, resolved from the
               `_printOrgLogos` stash `fetchSong()` attaches (session-cached
               my_organisations lookup, §6.3). Absent stash (anonymous user,
               no org, no logos, or the lookup itself failed) -> renders
               NOTHING, same "graceful absence" principle as subtitle/
               copyright/identifiers — never a broken-image glyph on a
               printed handout. */
            const stash = song._printOrgLogos;
            if (!stash || !stash.byKind) { return ''; }
            const available = Object.keys(stash.byKind);
            const requested = block.kind || 'auto';
            let kind = null;
            if (requested === 'auto') {
                /* The SAME ladder order as ORG_LOGO_KINDS/IHYMNS_ORG_LOGO_KINDS
                   (rule #35 lockstep, tests/php/test-org-logo-surfaces.php) —
                   prefer the most complete asset the org actually uploaded. */
                for (const k of Object.keys(ORG_LOGO_KINDS)) {
                    if (available.includes(k)) { kind = k; break; }
                }
            } else if (available.includes(requested)) {
                /* An explicit kind resolves to itself or nothing — NEVER a
                   substituted kind (the author asked for something specific;
                   silently swapping a different asset behind their back is
                   worse than absence). */
                kind = requested;
            }
            if (!kind) { return ''; }
            const meta  = stash.byKind[kind];
            const align = (block.align === 'left' || block.align === 'right') ? block.align : 'center';
            const px    = block.size === 'lg' ? 220 : block.size === 'sm' ? 90 : 150;
            /* ELI5/WHY: "/org-logo", not "/org-logo.php" — same routing-bug
               fix as the QR block above (rules #33/#42): the .htaccess block
               rule fires on the raw request text before any rewrite runs, so
               a literal ".php" in this src has never been reachable. */
            const origin = (typeof window !== 'undefined' && window.location) ? window.location.origin : '';
            const src = origin + '/org-logo?org=' + encodeURIComponent(stash.orgId)
                + '&kind=' + encodeURIComponent(kind) + '&v=' + encodeURIComponent(meta.v || '');
            const alt = meta.alt || (stash.name ? stash.name + ' logo' : 'Organisation logo');
            return `<div class="print-logo" style="text-align:${align}">`
                + `<img class="print-logo-img" src="${esc(src)}" alt="${esc(alt)}"`
                + ` style="max-height:${px}px;max-width:100%"></div>`;
        }
        case 'spacer': {
            const h = block.size === 'lg' ? '2.5em' : block.size === 'sm' ? '0.6em' : '1.2em';
            return `<div style="height:${h}"></div>`;
        }
        case 'pagebreak':
            return '<div style="break-after:page;page-break-after:always"></div>';
        default:
            return '';
    }
}

/* Render the BODY (no <html>/<head>) — used by the editor's live preview. */
export function renderTemplateBodyHtml(song, template) {
    const blocks = Array.isArray(template && template.blocks) ? template.blocks : [];
    return blocks.map(b => renderBlock(song, b)).join('\n');
}

/* The print CSS, parameterised by the template's page options (#1767 G/V/AB/AM/F).
   Every option's ABSENCE reproduces the prior output: A4 + normal line-height +
   normal contrast + no accent + colour on. */
export function printCss(pageOptions) {
    const po = pageOptions || {};
    const fontPt = parseInt(po.fontPt, 10) || 12;
    /* G — paper size → @page size keyword (CSS accepts a4/letter/legal). */
    const pageSize = ({ A4: 'A4', Letter: 'letter', Legal: 'legal' })[po.pageSize] || 'A4';
    /* F — vertical rhythm. */
    const lh = po.lineHeight === 'tight' ? 1.2 : po.lineHeight === 'relaxed' ? 1.6 : 1.35;
    const highContrast = po.contrast === 'high';       /* V */
    const inkSaver = po.inkSaver === true;              /* AB — force mono, drop accent */
    /* V/AB — muted greys collapse to pure black for legibility / crisp mono. */
    const cMuted  = (highContrast || inkSaver) ? '#000' : '#555';
    const cMuted2 = (highContrast || inkSaver) ? '#000' : '#444';
    const cFaint  = (highContrast || inkSaver) ? '#000' : '#777';
    /* AM — accent colour on title + labels; suppressed by ink-saver (mono). */
    const accent = (!inkSaver && typeof po.accentColor === 'string' && PRINT_ACCENT_RE.test(po.accentColor))
        ? po.accentColor : '';
    const titleColor = accent || '#000';
    const labelColor = accent || cMuted2;
    return `
    * { box-sizing: border-box; }
    @page { size: ${pageSize}; }
    body { font-family: Georgia, 'Times New Roman', serif; color: #000; background: #fff;
           margin: 1.5cm; font-size: ${fontPt}pt; line-height: ${lh}; }
    .print-title { font-size: ${fontPt + 6}pt; font-weight: bold; margin: 0 0 0.1em; color: ${titleColor}; }
    .print-subtitle { font-size: ${fontPt - 2}pt; color: ${cMuted}; margin: 0 0 0.6em; }
    .print-credits { font-size: ${fontPt - 2}pt; color: ${cMuted2}; margin: 0 0 0.8em; }
    .print-scripture { font-size: ${fontPt - 2}pt; color: ${cMuted2}; font-style: italic; margin: 0 0 0.5em; }
    .print-tune { font-size: ${fontPt - 2}pt; color: ${cMuted2}; margin: 0 0 0.5em; }
    .print-themes { font-size: ${fontPt - 2}pt; color: ${cMuted}; margin: 0 0 0.6em; }
    .print-component { margin: 0 0 0.9em; break-inside: avoid; }
    .print-label { font-weight: bold; font-size: ${fontPt - 2}pt; color: ${labelColor}; margin-bottom: 0.2em; }
    .lyric-chorus .print-line, .lyric-refrain .print-line { font-style: italic; }
    .print-line { margin: 0.05em 0; }
    .print-chord { font-family: 'Courier New', monospace; font-weight: bold; color: ${cMuted}; white-space: pre-wrap; margin: 0.15em 0 0; }
    /* #2073 commit 8 — "who sings this line" (voice parts + echo). Reuses
       the SAME muted-grey variables the rules above already collapse to
       pure black under ink-saver/high-contrast mode, so these inherit that
       mono-friendly behaviour automatically, with no separate flag of their
       own; the chip's WORDS + the reply icon + italics/dashes carry the
       "echo" meaning, never colour alone (WCAG 1.4.1) — matching
       css/app.css's on-screen .lyric-voice-* rules this template mirrors.
       .print-voice-run is a plain block wrapper (a SIBLING of each
       .print-line, never wrapped around it — see
       includes/voice_parts_render.php's file header for why that matters).
       NOTE FOR ANYONE EDITING THIS COMMENT: it lives inside a template string,
       so it must contain NO BACKTICKS. A backtick here ends the string early
       and everything after it is read as JavaScript instead of stylesheet text.
       That is not hypothetical — it happened, twice: once in the original
       comment, and once again in the note written to warn about it, which
       quoted the three variable names in backticks and so recreated the exact
       fault it was describing. Name things plainly here, without quoting. */
    .print-voice-run { margin: 0.15em 0; }
    .print-voice-chips { display: block; margin-bottom: 0.1em; }
    .print-voice-chip { display: inline-block; font-size: ${Math.max(7, fontPt - 5)}pt; font-weight: bold;
        text-transform: uppercase; letter-spacing: 0.04em; border: 1px solid ${cMuted2};
        border-radius: 3px; padding: 0.05em 0.4em; margin-right: 0.3em; }
    .print-voice-chip--bg { border-style: dashed; font-style: italic; text-transform: none; }
    .print-line--bg { font-style: italic; padding-left: 0.8em; color: ${cMuted}; }
    .print-voice-span { text-decoration: underline dotted; }
    .print-voice-span--bg { font-style: italic; }
    .print-text { margin: 0 0 0.8em; }
    .print-permalink { margin: 0.8em 0; font-size: ${fontPt - 2}pt; color: ${cMuted2}; }
    .print-permalink-url { font-family: 'Courier New', monospace; font-weight: bold; }
    .print-qr { margin: 0.9em 0; text-align: center; break-inside: avoid; }
    .print-qr-img { display: inline-block; max-width: 100%; height: auto;${inkSaver ? ' filter: grayscale(1);' : ''} }
    .print-qr-caption { font-family: 'Courier New', monospace; font-size: ${Math.max(8, fontPt - 4)}pt; color: ${cMuted2}; margin-top: 0.3em; word-break: break-all; }
    .print-logo { margin: 0.9em 0; break-inside: avoid; }
    .print-logo-img { display: inline-block; max-width: 100%; height: auto;${inkSaver ? ' filter: grayscale(1);' : ''} }
    .print-footer { margin-top: 1em; font-size: ${Math.max(8, fontPt - 3)}pt; color: ${cFaint}; }
    .print-ccli-notice { margin-top: 1em; font-size: ${Math.max(8, fontPt - 4)}pt; color: ${cFaint}; text-align: center; }
    @media print { body { margin: 1.2cm; -webkit-print-color-adjust: exact; print-color-adjust: exact; } }`;
}

/* #1767 remainder P5 (§6.3) — the CCLI compliance notice text. ONE literal
   format shared (in wording — PHP and JS can't share a function) with
   `printUsageCcliNoticeText()` in includes/print_usage.php; the two are
   held in LOCKSTEP by tests/php/test-print-block-registry.php (rule #35).
   This client-side copy is ADVISORY ONLY — the browser print path cannot
   enforce anything a user could edit out of the DOM before printing; the
   AUTHORITATIVE copy is the SERVER-stamped mPDF footer
   (manage/print-pdf.php -> includes/print_usage.php::printUsageCcliNoticeText()). */
export function ccliNoticeText(song, licenceKey) {
    const ccli = String((song && song.ccli) || '').trim();
    if (!ccli) { return ''; }
    return `CCLI Song #${ccli} · Reproduced under CCL Licence #${licenceKey}. Used by permission.`;
}

/* Assemble the full standalone print document. `opts.ccliLicenceKey`
   (#1767 remainder P5) appends the advisory `.print-ccli-notice` line when
   supplied AND the song carries a CCLI number — omitted entirely otherwise,
   so every caller that doesn't pass it (the admin editor's own preview,
   any future consumer) gets byte-identical output to before this option
   existed. */
export function buildPrintDoc(song, template, opts = {}) {
    const title = song.title || 'Untitled';
    const book  = song.songbookName || song.songbook || '';
    const notice = (opts && opts.ccliLicenceKey) ? ccliNoticeText(song, opts.ccliLicenceKey) : '';
    const noticeHtml = notice ? `\n<div class="print-ccli-notice">${esc(notice)}</div>` : '';
    /* #1767 remainder P7 — a template carrying a custom full-page layout
       (feature E) wraps the rendered content via applyCustomLayout();
       everything else about this function is unchanged, and a template
       with no layoutHtml renders byte-identically to before this feature. */
    const contentHtml = renderTemplateBodyHtml(song, template);
    const bodyHtml = (template && template.layoutHtml)
        ? applyCustomLayout(template.layoutHtml, song, contentHtml)
        : contentHtml;
    return `<!DOCTYPE html>
<html lang="${esc(song.language || 'und')}">
<head>
<meta charset="utf-8">
<title>${esc(title)}${book ? ' — ' + esc(book) : ''}</title>
<style>${printCss(template.pageOptions)}</style>
</head>
<body>
${bodyHtml}${noticeHtml}
</body>
</html>`;
}

/**
 * Hide a QR code or organisation logo that fails to load, inside a print
 * window.
 *
 * ELI5: if the QR picture can't be fetched, don't print an ugly "broken
 * picture" icon — the web address printed beside it still tells the reader
 * where to go.
 *
 * Detail: this replaces an inline `onerror="…"` attribute, which the site's
 * Content-Security-Policy blocks (a window opened from the app inherits that
 * policy). Image "error" events do not bubble, but a listener in the CAPTURE
 * phase on the document still sees them. Call it once per print window,
 * right after the document has been written.
 *
 * @param {Document} doc The print window's document
 */
export function hideBrokenPrintImages(doc) {
    if (!doc || typeof doc.addEventListener !== 'function') { return; }
    doc.addEventListener('error', (e) => {
        const el = e && e.target;
        if (el && el.tagName === 'IMG' && el.classList
            && (el.classList.contains('print-qr-img') || el.classList.contains('print-logo-img'))) {
            el.style.display = 'none';
        }
    }, true);
}

function printDoc(html) {
    const w = window.open('', '_blank');
    if (!w) { return false; }
    w.document.open();
    w.document.write(html);
    w.document.close();
    hideBrokenPrintImages(w.document);
    w.onload = () => { try { w.focus(); w.print(); } catch (_e) { /* user can print manually */ } };
    return true;
}

/* #1830 §6.3 / #1840 §3.3-3.4 — the print `logo` block's org-logo lookup.
   Resolves the FIRST org (my_organisations' own `ORDER BY Name ASC`) that
   has at least one ACTIVE logo, shaped exactly as renderBlock('logo') reads
   it: `{ orgId, name, byKind: { <kind>: {kind, variant, v, alt, width,
   height} } }`.
   The NETWORK CALL itself now delegates to the shared `fetchMyOrgs()`
   (js/modules/org-logo.js) — extracted the moment a second consumer (the
   #1840 header co-brand module) needed the same session-cached
   `my_organisations` lookup, so print and the header now share ONE
   in-flight request instead of two (modularity rule).
   The FOLD stays print-specific and is now VARIANT-FILTERED: `byKind[l.kind]
   = l` used to take whichever row happened to sort last for a given kind —
   harmless while only 'default' rows existed, but the moment #1840's admin
   UI can create 'light'/'dark' rows too, `orgLogoListForOrg()`'s `ORDER BY
   FIELD(Kind,…), Variant` makes 'light' (alphabetically after 'dark' and
   'default') win, silently re-branding every existing print template with
   whatever theme variant happened to be uploaded. Filtering to
   `variant === 'default'` keeps print byte-identical to before variant
   activation — paper is the 'default' rendition's home ground; a future
   "prefer a variant on paper" enhancement is a deliberate one-line change,
   not an accident (#1840 §3.4). This fix landing BEFORE any variant-upload
   UI exists (commit 3) is load-bearing, not incidental ordering. */
async function fetchPrintOrgLogos() {
    const orgs = await fetchMyOrgs();
    if (!Array.isArray(orgs)) { return null; } // anonymous / no orgs / fetch failure
    for (const org of orgs) {
        const logos = Array.isArray(org.logos) ? org.logos : [];
        if (!logos.length) { continue; }
        const byKind = {};
        logos.forEach((l) => { if (l && l.kind && l.variant === 'default') { byKind[l.kind] = l; } });
        if (Object.keys(byKind).length) {
            return { orgId: org.id, name: org.name || '', byKind };
        }
    }
    return null; // signed in, but no org (or no org with an active DEFAULT-variant logo)
}

export async function fetchSong(app, songId) {
    try {
        const base = (app && app.config && app.config.apiUrl) ? app.config.apiUrl : '/api';
        /* #1767 N/O — opt-in enrichment so the Scripture-reference and Tune+metre
           blocks have data. Back-compat: unknown/absent include blocks are ignored
           server-side and omitted from the payload; tags ship on the base shape. */
        const res = await apiFetch(
            `${base}?action=song_data&id=${encodeURIComponent(songId)}&include=scriptureRefs,tune,arrangements`,
            { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
        if (!res.ok) { return null; }
        const json = await res.json();
        const song = json.song || null;
        if (song) {
            /* #1830 — stash for renderBlock('logo'); absent when the lookup
               resolves to null (see fetchPrintOrgLogos()'s doc-block). */
            song._printOrgLogos = await fetchPrintOrgLogos();
        }
        return song;
    } catch (_e) { return null; }
}

/**
 * The songs for a printout or a file (#2439, D-150): from `song_export`, which
 * holds back what this person may not export, never from `song_data` (that is
 * the reading copy; fetchSong() above is for showing words on screen).
 *
 * @param {string[]} ids
 * @returns {Promise<{songs:object[], byId:Object<string,object>, leftOut:object}>}
 *   `byId` is keyed by the id asked for (and the new id of a moved song).
 *   Rejects when the songs could not be fetched at all.
 */
export async function fetchSongsForPrint(ids) {
    const got = await fetchSongsForExport(ids, 'scriptureRefs,tune,arrangements');
    const logos = got.songs.length ? await fetchPrintOrgLogos() : null;
    const byId = {};
    got.songs.forEach((song) => {
        song._printOrgLogos = logos;
        byId[song.id] = song;
        if (song.redirectedFrom) { byId[song.redirectedFrom] = song; }
    });
    return { songs: got.songs, byId: byId, leftOut: got.leftOut };
}

/** The words for a failed fetch, chosen by HTTP status (rule #35). */
export function exportFetchFailedMessage(err) {
    if (exportOfflineMessage() && !(err && err.status)) { return exportOfflineMessage(); }
    if (err && err.status === 429) { return 'Please wait a moment and try again.'; }
    return 'Could not load the songs. Please try again.';
}

/* #1767 R / owner directive 2026-08-05 — QR is now generated by the CueRCode API
   server-side and served by the same-origin /qr endpoint; renderBlock('qr')
   emits a plain <img> to it. There is deliberately NO client-side QR library or
   async pre-pass here any more (the old vendored `qrcode-generator` approach was
   removed — the secret CueRCode key must never reach the browser). */

/* Fetch curated custom templates (scope=song); merge after the built-ins. Failure or
   an un-migrated install yields just the built-ins (graceful). */
export async function loadTemplates(app) {
    let custom = [];
    try {
        const base = (app && app.config && app.config.apiUrl) ? app.config.apiUrl : '/api';
        const res = await apiFetch(`${base}?action=print_templates&scope=song`,
            { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
        if (res.ok) {
            const json = await res.json();
            if (Array.isArray(json.templates)) {
                custom = json.templates
                    .filter(t => t && Array.isArray(t.blocks) && t.name)
                    .map(t => ({
                        id: 'db:' + t.id, name: String(t.name), blocks: t.blocks, pageOptions: t.pageOptions || {},
                        /* #1767 remainder P7 (feature E) — the template's ALREADY-SANITISED
                           full-page layout skin (api.php's print_templates action, backed by
                           includes/print_custom_layout.php's render-path reader — it NEVER
                           serves HtmlOriginal). `null` for a template with no custom layout,
                           which every consumer below treats as "render the standard shell". */
                        layoutHtml: (typeof t.layoutHtml === 'string' && t.layoutHtml.trim() !== '') ? t.layoutHtml : null,
                    }));
            }
        }
    } catch (_e) { /* built-ins only */ }
    return PRINT_BUILTIN_TEMPLATES.concat(custom);
}

/* The one literal slot token feature E's layouts use — a named constant so
   applyCustomLayout() and the server's own validation
   (includes/print_custom_layout.php's IHYMNS_PRINT_CUSTOM_LAYOUT_TOKEN;
   PHP can't share a JS constant, so the two are held in lockstep by
   tests/php/test-print-custom-layout.php instead — rule #35) can never
   silently drift to two different spellings. */
const IHYMNS_CUSTOM_LAYOUT_CONTENT_TOKEN = '{{content}}';

/**
 * #1767 remainder P7 (§7.1 point 3) — apply a template's custom full-page
 * layout SKIN around this song's rendered content. The ONE `{{content}}`
 * substitution point for feature E, shared by every caller that can produce
 * a printed page: `buildPrintDoc()` (browser Print + the PDF-download body),
 * and the admin editor's own live preview (`manage/print-templates.php`).
 *
 * ELI5: `layoutHtml` is a curator's uploaded page design with one blank spot
 * marked `{{content}}` — this drops the song's actual printed content into
 * that spot, and fills in a small set of other blanks (title, songbook
 * number, …) if the layout used them too.
 *
 * SAFETY (plan §7.2 — "why substitution happens AFTER sanitisation"):
 * `layoutHtml` is ALREADY the server's sanitised output (never the raw
 * upload — see `loadTemplates()` above); `contentHtml` is
 * `renderTemplateBodyHtml()`'s output, escaped-by-construction (every
 * dynamic value it interpolates goes through this module's own `esc()`).
 * The metadata tokens below are escaped HERE, at substitution time, because
 * — unlike `contentHtml` — they are plain strings, not pre-built HTML.
 * Substituting `{{content}}` FIRST (raw HTML insert) and the metadata
 * tokens SECOND (escaped text insert) cannot reopen either half to
 * injection: neither half's own escaping is undone by the other's
 * insertion, and an unrecognised `{{token}}` is left VISIBLE rather than
 * silently dropped (fail-visible, so a curator notices a typo'd token
 * immediately in the preview instead of it vanishing without a trace).
 *
 * @param  {string|null} layoutHtml  A template's already-sanitised layout,
 *                                    or null/'' — returns `contentHtml`
 *                                    unchanged (no layout to apply).
 * @param  {object} song             The song being printed (for the
 *                                    metadata token set).
 * @param  {string} contentHtml      `renderTemplateBodyHtml()`'s output —
 *                                    inserted VERBATIM (it is already-safe
 *                                    HTML, not text to escape).
 * @returns {string} The layout with `{{content}}` and every recognised
 *                    metadata token substituted; `contentHtml` unchanged
 *                    when there is no layout to apply.
 */
export function applyCustomLayout(layoutHtml, song, contentHtml) {
    if (typeof layoutHtml !== 'string' || layoutHtml.trim() === '') {
        return contentHtml;
    }
    const s = song || {};
    const origin = (typeof window !== 'undefined' && window.location) ? window.location.origin : '';
    const pid = s.publicId || s.id || '';
    const pageUrl = pid ? origin + '/song/' + encodeURIComponent(pid) : '';
    const numberText = (s.number != null && parseInt(s.number, 10) > 0) ? String(parseInt(s.number, 10)) : '';

    /* {{content}} first — the ONE raw-HTML insertion point (§7.1's exact
       slot). Every other token below is plain text, escaped as it is
       substituted. */
    let out = layoutHtml.split(IHYMNS_CUSTOM_LAYOUT_CONTENT_TOKEN).join(contentHtml);

    const metaTokens = {
        '{{title}}':     esc(s.title || ''),
        '{{songbook}}':  esc(s.songbookName || s.songbook || ''),
        '{{number}}':    esc(numberText),
        '{{ccli}}':      esc(s.ccli || ''),
        '{{copyright}}': esc(s.copyright || ''),
        '{{date}}':      esc(new Date().toLocaleDateString()),
        '{{pageUrl}}':   esc(pageUrl),
    };
    Object.keys(metaTokens).forEach((token) => {
        out = out.split(token).join(metaTokens[token]);
    });
    return out;
}

/* #1767 remainder P4 (§3.3) — is the server-PDF endpoint reachable for THIS
   session? `manage/print-pdf.php?ping=1` answers 204 (authenticated + the
   mPDF engine is vendored on this install) or 401/503 (not shown — the
   Download-PDF affordance is gated on this, never assumed). Memoised at
   MODULE scope so only the FIRST print action in a page session pays the
   round trip; every subsequent pickPrintTemplate({offerPdf:true}) call
   reuses the settled promise instantly. A network failure degrades to
   "unavailable" (false), never a thrown error the picker would have to
   catch — the browser Print path is always the safe fallback. */
let _pdfPingPromise = null;
function pdfEndpointAvailable() {
    if (!_pdfPingPromise) {
        /* #1855: extensionless — see the POST below; this GET would
           survive the .htaccess 301 fine, but going straight to the clean
           URL skips a wasteful redirect round trip on every ping. */
        _pdfPingPromise = apiFetch('/manage/print-pdf?ping=1', {
            method: 'GET',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        }).then((res) => res.status === 204).catch(() => false);
    }
    return _pdfPingPromise;
}

/* Show the template picker; resolves `{ tpl, action }` (action: 'print' |
   'pdf'), or null if cancelled (Esc / backdrop / Cancel). Shared by the
   single-song Print and the set-list Print (rule #22 — one picker, one
   look). `opts.offerPdf` (default false) is what makes the "Download PDF"
   button possible to show at all — callers that haven't built the
   server-PDF POST path yet (the set-list print, still browser-only this
   phase — batch mode is #1767 remainder P6) simply never pass it, so no
   ping request fires and no button appears for them; every resolve still
   carries `action: 'print'` in that case, so an un-migrated caller needs
   no other change. */
export async function pickPrintTemplate(app, templates, opts = {}) {
    const offerPdf = !!(opts && opts.offerPdf);
    const pdfAvailable = offerPdf && await pdfEndpointAvailable();

    return new Promise((resolve) => {
        const overlay = document.createElement('div');
        overlay.className = 'print-picker-overlay';
        overlay.style.cssText = 'position:fixed;inset:0;z-index:2000;display:flex;align-items:center;'
            + 'justify-content:center;background:rgba(0,0,0,.55);padding:1rem;';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.setAttribute('aria-labelledby', 'print-picker-title');

        const opts2 = templates.map((t, i) => `
            <label class="list-group-item d-flex gap-2 align-items-center">
                <input class="form-check-input flex-shrink-0" type="radio" name="print-template"
                       value="${i}" ${i === 0 ? 'checked' : ''}>
                <span><strong>${esc(t.name)}</strong>${t.builtin ? '' : ' <span class="badge bg-secondary-subtle text-secondary-emphasis">custom</span>'}</span>
            </label>`).join('');

        const pdfBtnHtml = pdfAvailable
            ? `<button type="button" class="btn btn-outline-secondary btn-sm print-picker-pdf">
                   <i class="fa-solid fa-file-pdf me-1" aria-hidden="true"></i>Download PDF</button>`
            : '';

        const dialog = document.createElement('div');
        dialog.className = 'card shadow-lg';
        dialog.style.cssText = 'max-width:30rem;width:100%;';
        dialog.innerHTML = `
            <div class="card-body">
                <h2 class="h5 card-title d-flex align-items-center gap-2" id="print-picker-title">
                    <i class="fa-solid fa-print" aria-hidden="true"></i>Print song</h2>
                <p class="card-text small text-muted">Choose a layout — a clean, printer-friendly page (no app buttons).</p>
                <div class="list-group mb-3" style="max-height:18rem;overflow:auto">${opts2}</div>
                <div class="d-flex justify-content-end gap-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm print-picker-cancel">Cancel</button>
                    ${pdfBtnHtml}
                    <button type="button" class="btn btn-primary btn-sm print-picker-go">
                        Print <i class="fa-solid fa-arrow-right ms-1" aria-hidden="true"></i></button>
                </div>
            </div>`;
        overlay.appendChild(dialog);
        document.body.appendChild(overlay);

        const goEl     = dialog.querySelector('.print-picker-go');
        const cancelEl = dialog.querySelector('.print-picker-cancel');
        const pdfEl    = dialog.querySelector('.print-picker-pdf');
        /* Tab-trap over WHICHEVER buttons actually rendered — generalised
           (rather than hardcoding "cancel then go") so the optional pdfEl
           slots in without a separate branch. */
        const focusables = [cancelEl, pdfEl, goEl].filter(Boolean);
        const lastFocus = document.activeElement;
        let resolved = false;
        function close(result) {
            overlay.remove();
            if (lastFocus && lastFocus.focus) { lastFocus.focus(); }
            if (!resolved) { resolved = true; resolve(result); }
        }
        function pickedTemplate() {
            const sel = overlay.querySelector('input[name="print-template"]:checked');
            return templates[sel ? parseInt(sel.value, 10) : 0] || templates[0];
        }
        goEl.focus();

        overlay.addEventListener('click', (e) => { if (e.target === overlay) { close(null); } });
        overlay.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') { close(null); return; }
            if (e.key === 'Tab') {
                const idx = focusables.indexOf(document.activeElement);
                if (idx === -1) { return; }
                if (e.shiftKey && idx === 0) { e.preventDefault(); focusables[focusables.length - 1].focus(); }
                else if (!e.shiftKey && idx === focusables.length - 1) { e.preventDefault(); focusables[0].focus(); }
            }
        });
        cancelEl.addEventListener('click', () => close(null));
        if (pdfEl) {
            pdfEl.addEventListener('click', () => close({ tpl: pickedTemplate(), action: 'pdf' }));
        }
        goEl.addEventListener('click', () => close({ tpl: pickedTemplate(), action: 'print' }));
    });
}

/* Turn a title into a filesystem/URL-safe filename stem. Mirrors the
   character class manage/print-pdf.php's own Content-Disposition sanitiser
   allows (`[^A-Za-z0-9_-]` stripped server-side too) — this client-side pass
   just makes the DOWNLOADED file's name legible instead of relying solely
   on the server's stricter fallback. Exported (#1767 remainder P6) so the
   set-list batch Download-PDF path (setlist.js) can reuse the SAME
   slugifier for `{title: list.name}` — never a second slug implementation. */
export function pdfFilenameFor(song) {
    const raw = String((song && song.title) || 'ihymns-print').toLowerCase();
    const slug = raw.replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
    return slug || 'ihymns-print';
}

/* Trigger a browser "Save As" for an already-fetched Blob, without ever
   navigating the current page away. Revokes the object URL shortly after —
   long enough for the download to have started, short enough not to leak
   memory on a page that stays open a while (the print picker can be
   reopened many times in one session). */
function triggerBlobDownload(blob, filename) {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 10000);
}

/**
 * #1830 §6.4 — relativise the two SERVER-INLINED image endpoints' `<img src>`
 * in a PDF-bound document's bodyHtml.
 *
 * WHY: the print `logo` block (and the #1767 R `qr` block) emit an ABSOLUTE
 * same-origin src (`window.location.origin + '/org-logo?…'`) because the
 * browser-Print path writes into an `about:blank` popup that has no base URL
 * for a root-relative path to resolve against. The server-PDF path, though,
 * re-sanitises the POSTed bodyHtml with `includes/html_sanitizer.php`'s
 * 'layout' profile, whose `img_src` allow-list admits ONLY the root-relative
 * `#^/qr\?#` / `#^/org-logo\?#` shape (an absolute URL matches neither and is
 * dropped) — and `pdf_renderer.php`'s `_pdfInlineQrImage()` /
 * `_pdfInlineOrgLogo()` key on those same `^/…\?` prefixes. So an
 * absolute-src block image is stripped BEFORE the inliners ever run, and the
 * `logo`/`qr` block silently vanishes from the downloaded PDF (it renders only
 * in browser Print). Rewriting just these two endpoints' same-origin absolute
 * srcs back to root-relative is exactly the shape both the sanitiser and the
 * inliners already expect — it makes the already-built `_pdfInline*` resolvers
 * reachable for block images, which is what §6.4 of the plan intends.
 *
 * TARGETED, never a blanket `origin` strip: a `permalink` block and the `qr`
 * caption show the FULL absolute URL as visible TEXT (not an `src`), and that
 * must stay untouched — so the match is anchored on `src="` + the exact origin
 * + one of the two endpoint paths only.
 *
 * The `\.php` extension is deliberately ABSENT from the endpoint group: both
 * endpoints are reached only via their extensionless `.htaccess` alias
 * (`^qr$`/`^org-logo$` → `qr.php`/`org-logo.php`, the /og-image precedent,
 * rules #33/#38/#42) — a literal `.php` in the raw request line 404s at the
 * "block direct PHP access" rule before any PHP ever runs, so this function
 * (and the sanitiser/inliner it exists to feed) must never reintroduce it.
 *
 * Pure + exported for `tests/test-print-pdf-img-src.js` (rule #34 — a mutation-
 * proven guard, not a comment). Browser Print keeps absolute URLs; only the
 * PDF payload is rewritten (in `downloadPrintPdf()` below, the single choke
 * point both PDF builders funnel through).
 *
 * @param {string} html    A document's bodyHtml (as the browser rendered it).
 * @param {string} origin  `window.location.origin` for this session.
 * @returns {string} The bodyHtml with same-origin /qr + /org-logo img
 *          srcs relativised; unchanged when `html`/`origin` is empty.
 */
export function pdfRelativiseServerImgSrc(html, origin) {
    if (typeof html !== 'string' || !origin) { return html; }
    const escOrigin = origin.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    return html.replace(
        new RegExp('(src=")' + escOrigin + '(/(?:qr|org-logo)\\?)', 'g'),
        '$1$2'
    );
}

/**
 * #1767 remainder P4/P6 — POST a print-pdf.php request body (`mode`,
 * `documents`, `css`, `pageOptions`, `filename`, `copies?`) to the
 * server-PDF endpoint and download the resulting file. THE ONE POST +
 * status-branch + blob-download implementation — shared by the single-song
 * Download-PDF path (`downloadSongPdf()` below, one document) AND the
 * set-list batch Download-PDF path (`SetList._downloadSetListPdf()` in
 * setlist.js, many documents via `mode: 'batch'`) — never forked per caller
 * (rule #22). `payload.copies` (nullable) rides along so the server can log
 * CCLI print-usage in the SAME request (#1767 remainder P5/P6, §6.3) — the
 * client never makes a separate log call for either PDF path.
 *
 * Branches on HTTP STATUS (rule #35), never the response prose: 503 → the
 * PDF engine isn't installed on this server, fall back to Print; 401 → the
 * session lapsed since the ping check; 403 with `leftOut` → a song may not go
 * into the PDF, so none was made (#2439); 429 → rate-limited; anything else →
 * a generic retry toast.
 *
 * @param {object} app
 * @param {object} payload  The full print-pdf.php POST body.
 * @returns {Promise<boolean>} true on a completed download, false on any
 *          failure (the caller has already been toasted either way).
 */
export async function downloadPrintPdf(app, payload) {
    /* #1830 §6.4 — relativise the server-inlined image endpoints' srcs in the
       PDF payload so a `logo`/`qr` block survives the 'layout' sanitiser and
       reaches the PDF inliners (see pdfRelativiseServerImgSrc()'s doc-block).
       Done HERE — the one choke point both PDF builders (downloadSongPdf,
       SetList._downloadSetListPdf) funnel through — so neither can forget it. */
    const _origin = (typeof window !== 'undefined' && window.location) ? window.location.origin : '';
    if (_origin && payload && Array.isArray(payload.documents)) {
        payload = {
            ...payload,
            documents: payload.documents.map((d) => (
                d && typeof d.bodyHtml === 'string'
                    ? { ...d, bodyHtml: pdfRelativiseServerImgSrc(d.bodyHtml, _origin) }
                    : d
            )),
        };
    }

    app.showToast?.('Building PDF…', 'info', 2500);

    let res;
    try {
        /* #1855: extensionless — a literal .php URL here is 301'd by
           .htaccess, and a browser replays a 301'd POST as a body-less GET,
           which would silently drop this whole print payload. */
        res = await apiFetch('/manage/print-pdf', {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify(payload),
        });
    } catch (_e) {
        app.showToast?.('Could not build the PDF — please try again.', 'danger', 4000);
        return false;
    }

    if (res.status === 200) {
        const blob = await res.blob();
        /* Reuses the SAME slug already sent as `payload.filename` — one
           source for the stem, never a second independent slugify at
           download time that could drift from what the server was told. */
        const stem = (payload && typeof payload.filename === 'string' && payload.filename) || 'ihymns-print';
        triggerBlobDownload(blob, stem + '.pdf');
        return true;
    }
    if (res.status === 403) {
        /* #2439 — the server refuses the whole PDF and says which songs. A 403 without that list is the
           page's sign-in check, which the last branch below covers. */
        const body = await res.json().catch(() => null);
        const count = leftOutCount(body && body.leftOut);
        if (count) {
            const docs = Array.isArray(payload && payload.documents) ? payload.documents : [];
            const titles = {};
            docs.forEach((d) => { if (d && d.meta && d.meta.songId) { titles[d.meta.songId] = d.meta.title; } });
            await showLeftOut(body.leftOut, { total: docs.length, kept: docs.length - count, titles });
            app.showToast?.('No PDF was made. Reload the page and try again.', 'warning', 5000);
            return false;
        }
    }
    if (res.status === 503) {
        app.showToast?.("PDF isn't available on this server — use Print instead.", 'warning', 4500);
    } else if (res.status === 401) {
        app.showToast?.('Sign in again to download a PDF.', 'warning', 3500);
    } else if (res.status === 429) {
        app.showToast?.('Too many PDFs just now, try again in a moment.', 'warning', 4000);
    } else {
        app.showToast?.('Could not build the PDF — please try again.', 'danger', 4000);
    }
    return false;
}

/**
 * #1767 remainder P4 (§3.1/§3.3) — the single-song Download-PDF path: builds
 * the SAME HTML/CSS pieces the browser Print path builds
 * (renderTemplateBodyHtml()/printCss() — the one-renderer invariant, never a
 * second render), then delegates to the shared downloadPrintPdf() above for
 * the actual POST/download.
 */
async function downloadSongPdf(app, song, tpl, copies) {
    /* #1767 remainder P7 (§7.1 point 4) — "the client POSTs the
       post-substitution HTML": the SAME applyCustomLayout() call
       buildPrintDoc() makes for the browser path runs here too, BEFORE the
       POST — the server-PDF endpoint does "nothing special" for a custom
       layout beyond re-sanitising whatever full document it receives with
       the wider 'layout' profile (manage/print-pdf.php). */
    const contentHtml = renderTemplateBodyHtml(song, tpl);
    const bodyHtml = (tpl && tpl.layoutHtml)
        ? applyCustomLayout(tpl.layoutHtml, song, contentHtml)
        : contentHtml;
    const css      = printCss(tpl.pageOptions);
    const meta = {
        songId: song.publicId || song.id || '',
        title:  song.title || 'Untitled',
        lang:   song.language || 'und',   /* #2132 — not known, never a guessed 'en' */
        dir:    'ltr',
        book:   song.songbookName || song.songbook || '',
    };
    const payload = {
        mode: 'song',
        documents: [{ bodyHtml, meta }],
        css,
        pageOptions: tpl.pageOptions || {},
        filename: pdfFilenameFor(song),
    };
    if (copies != null) { payload.copies = copies; }

    await downloadPrintPdf(app, payload);
}

/* #1767 remainder P5 (§6.1) — session-scoped memo of print_usage_context
   results, keyed by songId. Avoids a repeat GET when the same song is
   printed twice in one page session (a plausible flow: print, notice a
   typo mid-copy-count-entry, cancel, reopen the picker). Cleared only by a
   full page reload — the licence/song-CCLI facts this reflects don't
   change mid-session in any way a stale cache here could meaningfully harm
   (worst case: one extra prompt or one fewer, in the rare window a licence
   is added/removed while the page stays open). */
const _printUsageContextCache = new Map();

/**
 * GET api.php?action=print_usage_context for this song — server-resolved,
 * NEVER a client guess about whether the signed-in account holds a
 * qualifying CCLI licence. Fails CLOSED (no prompt, no logging) on any
 * network/parse error — an under-prompt is a missed compliance log entry,
 * never a blocked print, which is the correct trade-off for a feature that
 * must never regress the core Print/Download action.
 *
 * Exported (#1767 remainder P6) so the set-list batch Download-PDF path
 * (setlist.js) can reuse this SAME context check — checked against the
 * first CCLI-bearing song in the set, since the underlying question
 * ("does this signed-in account hold a qualifying CCLI licence") is
 * licence-scoped, not song-scoped, so any one CCLI-bearing song answers it
 * for the whole batch.
 *
 * @returns {Promise<{requiresCcli:boolean, promptCopies:boolean, licenceKey:?string}>}
 */
export async function printUsageContextFor(app, songId) {
    if (_printUsageContextCache.has(songId)) { return _printUsageContextCache.get(songId); }
    const promise = (async () => {
        try {
            const base = (app && app.config && app.config.apiUrl) ? app.config.apiUrl : '/api';
            const res = await apiFetch(
                `${base}?action=print_usage_context&song_id=${encodeURIComponent(songId)}`,
                { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', auth: true });
            if (!res.ok) { return { requiresCcli: false, promptCopies: false, licenceKey: null }; }
            const json = await res.json();
            return {
                requiresCcli: !!json.requiresCcli,
                promptCopies: !!json.promptCopies,
                licenceKey: json.licenceKey || null,
            };
        } catch (_e) {
            return { requiresCcli: false, promptCopies: false, licenceKey: null };
        }
    })();
    _printUsageContextCache.set(songId, promise);
    return promise;
}

/**
 * POST api.php?action=print_usage_log — fire-and-forget from the BROWSER
 * print path (the server-PDF path logs SERVER-side instead, riding `copies`
 * into the same POST that builds the file — see downloadSongPdf()). A
 * failed log must never look like a failed print (the print already
 * happened by the time this runs), but the compliance count matters, so a
 * failure gets its own toast asking the user to retry rather than
 * disappearing silently.
 */
async function logPrintUsage(app, songId, copies, surface, templateId, setlistId) {
    try {
        const base = (app && app.config && app.config.apiUrl) ? app.config.apiUrl : '/api';
        const res = await apiFetch(`${base}?action=print_usage_log`, {
            method: 'POST',
            auth: true,
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({
                song_id: songId, copies, surface,
                ...(templateId != null ? { template_id: templateId } : {}),
                // #1897 W3 — dormant slot (rule #20): a single-song browser
                // print has no set-list context (correctly absent), but a future
                // set-list browser-print caller passes list.id here and the
                // api.php?action=print_usage_log `setlist_id` param finally has
                // its consumer. `api.php` already accepts + stores it.
                ...(setlistId ? { setlist_id: setlistId } : {}),
            }),
        });
        if (!res.ok) { throw new Error('print_usage_log failed: ' + res.status); }
    } catch (_e) {
        app.showToast?.('Could not log this print for CCLI reporting — please retry from the print dialog.', 'warning', 4500);
    }
}

/* A `db:<id>` template id (custom, curated) resolves to its numeric row id
   for the log's MetaJson.templateId; a builtin: id has none. */
function dbTemplateIdOf(tpl) {
    const id = tpl && tpl.id;
    if (typeof id === 'string' && id.startsWith('db:')) {
        const n = parseInt(id.slice(3), 10);
        return Number.isFinite(n) ? n : null;
    }
    return null;
}

/**
 * #1767 remainder P5 (§6.3) — "How many copies?" prompt. Shown ONLY when
 * `printUsageContextFor()` says this print will be logged for CCLI
 * reporting; resolves the chosen integer (1..10000, default 1), or null on
 * Cancel/Esc/backdrop-click — a Cancel here abandons the WHOLE print/
 * download (an under-count is a compliance defect per the owner's decision,
 * so silently defaulting to "1" past a user's Cancel would be worse than
 * asking again). Exported (#1767 remainder P6) so the set-list batch
 * Download-PDF path (setlist.js) shows this SAME prompt ONCE for the whole
 * set, rather than once per song.
 */
export function promptForCopies(app) {
    return new Promise((resolve) => {
        const overlay = document.createElement('div');
        overlay.className = 'print-copies-overlay';
        overlay.style.cssText = 'position:fixed;inset:0;z-index:2100;display:flex;align-items:center;'
            + 'justify-content:center;background:rgba(0,0,0,.55);padding:1rem;';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.setAttribute('aria-labelledby', 'print-copies-title');

        const dialog = document.createElement('div');
        dialog.className = 'card shadow-lg';
        dialog.style.cssText = 'max-width:22rem;width:100%;';
        dialog.innerHTML = `
            <div class="card-body">
                <h2 class="h6 card-title" id="print-copies-title">How many copies?</h2>
                <p class="card-text small text-muted">Logged for your CCLI usage reporting.</p>
                <label class="form-label small mb-1" for="print-copies-input">Copies</label>
                <input type="number" class="form-control form-control-sm mb-3" id="print-copies-input"
                       min="1" max="10000" step="1" value="1">
                <div class="d-flex justify-content-end gap-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm print-copies-cancel">Cancel</button>
                    <button type="button" class="btn btn-primary btn-sm print-copies-go">Continue</button>
                </div>
            </div>`;
        overlay.appendChild(dialog);
        document.body.appendChild(overlay);

        const inputEl  = dialog.querySelector('#print-copies-input');
        const goEl     = dialog.querySelector('.print-copies-go');
        const cancelEl = dialog.querySelector('.print-copies-cancel');
        const lastFocus = document.activeElement;
        let resolved = false;
        function close(result) {
            overlay.remove();
            if (lastFocus && lastFocus.focus) { lastFocus.focus(); }
            if (!resolved) { resolved = true; resolve(result); }
        }
        inputEl.focus();
        inputEl.select();

        overlay.addEventListener('click', (e) => { if (e.target === overlay) { close(null); } });
        overlay.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') { close(null); return; }
            if (e.key === 'Enter') { e.preventDefault(); goEl.click(); }
            if (e.key === 'Tab') {
                if (e.shiftKey && document.activeElement === cancelEl) { e.preventDefault(); goEl.focus(); }
                else if (!e.shiftKey && document.activeElement === goEl) { e.preventDefault(); cancelEl.focus(); }
            }
        });
        cancelEl.addEventListener('click', () => close(null));
        goEl.addEventListener('click', () => {
            const n = Math.max(1, Math.min(10000, parseInt(inputEl.value, 10) || 1));
            close(n);
        });
    });
}

/**
 * openSongPrintDialog(app) — entry point for the song page's Print action. Loads the
 * available templates (built-in + curated), shows the shared picker (offering
 * Download PDF alongside Print when the server-PDF endpoint is reachable —
 * #1767 remainder P4), then fetches and prints/downloads the current song in
 * the chosen template. Falls back to window.print() if we can't identify a
 * song.
 */
export async function openSongPrintDialog(app) {
    const page = document.querySelector('.page-song');
    const songId = page && page.dataset ? page.dataset.songId : '';
    if (!songId) { window.print(); return; }
    const templates = await loadTemplates(app);
    const picked = await pickPrintTemplate(app, templates, { offerPdf: true });
    if (!picked) { return; }
    const { tpl, action } = picked;

    /* #2439 — get the song through the export check FIRST: if it is left out,
       say why and stop before asking anything else. */
    app.showToast?.('Preparing print…', 'info', 1500);
    let got;
    try {
        got = await fetchSongsForPrint([songId]);
    } catch (err) {
        app.showToast?.(exportFetchFailedMessage(err), 'danger', 4000);
        return;
    }
    if (!(await showLeftOut(got.leftOut, { total: 1, kept: got.songs.length, verb: 'print' }))) { return; }
    const song = got.songs[0];
    if (!song) { app.showToast?.('Could not load the song to print.', 'danger', 3000); return; }

    /* #1767 remainder P5 (§6.3) — CCLI copies prompt. Entirely invisible
       unless the SERVER says this account holds a qualifying CCLI licence
       AND the song has a CCLI number to report against. */
    const usageCtx = await printUsageContextFor(app, songId);
    let copies = null;
    if (usageCtx.promptCopies) {
        copies = await promptForCopies(app);
        if (copies === null) { return; }
    }

    if (action === 'pdf') {
        /* `copies` rides into the SAME POST that builds the file — the
           SERVER logs it there (manage/print-pdf.php), so no separate
           logPrintUsage() call for this branch. */
        await downloadSongPdf(app, song, tpl, copies);
        return;
    }

    /* #1767 R — a `qr` block renders as an <img> to the same-origin /qr
       (CueRCode-backed) endpoint; no pre-pass needed. */
    const docOpts = usageCtx.licenceKey ? { ccliLicenceKey: usageCtx.licenceKey } : {};
    if (!printDoc(buildPrintDoc(song, tpl, docOpts))) {
        app.showToast?.('Pop-up blocked — allow pop-ups to print.', 'warning', 4000);
        return;
    }
    if (copies !== null) {
        logPrintUsage(app, songId, copies, 'browser', dbTemplateIdOf(tpl));
    }
}
