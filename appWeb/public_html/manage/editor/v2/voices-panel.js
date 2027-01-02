/* ==========================================================================
 *  voices-panel.js — the "Who sings" panel for the v2 Song Editor's
 *  Structure tab (#2073 commit 7, plan .claude/vocal-parts-2073-plan.md
 *  "Design pass 4" §4 as corrected by "Design pass 7")
 *
 *  ELI5: a little drawer under each section (verse/chorus/…), right next to
 *  the language/translation drawer, where a curator says WHO sings each
 *  line — the men, the women, everyone, a named soloist, an echo of just a
 *  few words — and can set up a round/canon where different voices come in
 *  one after another. It is this feature's front door: everything it does
 *  is a thin call into the eight `api2.php` actions #2073 commit 6 already
 *  shipped (`vocal_part_upsert`, `vocal_part_delete`, `vocal_lines_assign`,
 *  `vocal_lines_clear`, `vocal_span_upsert`, `vocal_span_delete`,
 *  `round_upsert`, `round_delete`) — this file writes NO SQL and holds NO
 *  business rule the server doesn't already enforce (rule #22); every
 *  response is read back WHOLESALE into the shared store (rule #35), so a
 *  server-side fold (a `'replace'` clearing a sibling voice, a hide-when-
 *  equal label fold, …) is always what ends up on screen.
 *
 *  THE OWNER'S ENTRY GRAIN, AND WHY (task brief, "pick a selection
 *  mechanism and justify it"): the owner's own example is MP-0120's verse —
 *  WOMEN(2)/MEN(2)/WOMEN(2)/MEN(2)/ALL(6) lines — where per-line clicking
 *  would be six separate round-trips for something that is really THREE
 *  decisions (women sing these, men sing those, everyone sings the rest).
 *  This panel therefore selects a RUN of lines via CHECKBOXES, one per
 *  line, with:
 *    - a plain click/Space toggle on any one checkbox (always works, no
 *      chording, the one thing every input method — mouse, keyboard,
 *      switch access, screen reader — already knows how to do), and
 *    - Shift-click / Shift+Space as a PROGRESSIVE ENHANCEMENT that extends
 *      the selection from the last-touched line to the one just clicked —
 *      the same "anchor and extend" convention a desktop file manager or a
 *      spreadsheet uses, so a sighted mouse user or a keyboard user who
 *      already knows that convention gets the six-line MP-0120 verse in
 *      TWO gestures (tick line 1, Shift-click line 4) instead of six.
 *  Checkboxes were chosen over a drag-select (would need its own
 *  mouse-only reimplementation of exactly what native controls already
 *  give for free, and drags are a known WCAG 2.5.1 "pointer gestures"
 *  hazard — https://www.w3.org/WAI/WCAG21/Understanding/pointer-gestures.html)
 *  and over Shift-click as the ONLY mechanism (the #2073 plan's own risk
 *  note admits "Shift+Space on a checkbox is not a native idiom; some
 *  screen readers intercept Space" — so the PLAIN toggle must always be
 *  the reliable floor, with the range gesture layered on top, never
 *  required).
 *
 *  Checked `js/modules/combobox-a11y.js` before writing any of this file's
 *  own keyboard handling, per the task brief ("use it"). It is NOT a fit
 *  here and is deliberately NOT imported: its own doc-comment states its
 *  scope exactly — a SINGLE-select autocomplete/listbox pattern (one
 *  "active" row, committed via Enter/Tab, closed via Escape) for a
 *  search-as-you-type dropdown. This panel's line list is a MULTI-select
 *  checkbox GROUP (WAI-ARIA APG "Checkbox" pattern, several boxes checked
 *  at once, no dropdown, no "active" row to commit) and its word-span
 *  picker is a set of MULTI-select TOGGLE buttons (the APG "Button, toggle"
 *  pattern, `aria-pressed`) — neither shape is what
 *  `handleComboboxKeydown()`/`applyComboboxAria()` implement, and forcing
 *  either through it would paint `role="option"`/`aria-selected`
 *  (single-select semantics) onto controls that are genuinely
 *  multi-select, which is a WORSE a11y outcome than plain native
 *  checkboxes/buttons, not a better one. (Consistent with the rest of this
 *  very file: `structure-tab.js`'s own "Source work" picker, right above
 *  where this panel is appended, ALSO doesn't import combobox-a11y.js — it
 *  relies on `place-search.js`'s own self-contained ARIA combobox instead,
 *  the one genuine autocomplete this editor has.)
 *  @see https://www.w3.org/WAI/ARIA/apg/patterns/checkbox/
 *  @see https://www.w3.org/WAI/ARIA/apg/patterns/button/#toggle_button
 *
 *  THE PART PICKER IS A PICKER OVER THE VOCABULARY (rule #43) — never a
 *  free-text box into `tblVocalParts`. `resolveKinds()` below reads
 *  `window._iHymnsVocalPartKinds`, which `editor2.php` serves straight
 *  from the PHP core's own `vocalPartsKindsProjection()` — this file
 *  contains no second, hand-typed copy of the 21-kind list (guarded by
 *  `tests/test-v2-voices-ui.js`, mirroring the enrichment panel's own
 *  `LINE_TRANSLATION_KINDS`/`LINE_ANNOTATION_TYPES` lockstep). The ONE
 *  vocabulary member with no fixed word at all, `named-singer`, is not offered
 *  as a role: it is what a musician with no role is stored as.
 *
 *  ECHO: a whole line's echo/background flag rides the SAME
 *  `vocal_lines_assign`/`vocal_lines_clear` calls as a lead-voice
 *  assignment (an `isBackground` flag on the row, `tblLyricLineVocalParts`
 *  — #1137). A PHRASE inside one line is a SUB-LINE SPAN
 *  (`vocal_span_upsert`/`_delete`, `tblLyricLineVocalSpans`, code-point
 *  offsets, rule #21) — its own `isBackground` flag marks a phrase-level
 *  echo. Both are exposed by this ONE panel; see "WORD-GRAIN SPANS" below.
 *
 *  AUTO-SAVE / D3 (owner decision, task brief): a `tblLyricLines.Id` does
 *  not exist until the section has been saved at least once. See
 *  `ensureAndResolveIds()` below for the exact four-case handling this
 *  commit's brief calls out by name (a just-added section whose create
 *  has not resolved, lines typed inside the debounce window, a failed
 *  save, and a pre-migration install) — each is a code comment right next
 *  to the branch that handles it, not a general essay here.
 *
 *  A ROLE, A MUSICIAN, OR BOTH (#2597, D-253) — two fields side by side, neither
 *  required, plus "Already in this song" buttons to reuse a part. The Musician
 *  box searches the Musicians list (`musician_search`) through place-search.js;
 *  a name that is not there can still be used. The panel sends only what was
 *  chosen and the SERVER decides whether that is an existing part (this file
 *  holds no matching rule). Readers will see the preview from voice-label.js.
 *
 *  ADDING A NAME TO MUSICIANS (D-255) waits for Save (rule #58): the part is
 *  saved with the typed name straight away, and a registry-phase entry in
 *  `ctx.singerQueue` adds the musician and links the part on Save. If Save never
 *  happens the typed name stays.
 *
 *  #2287 P8 (D-024) — THIS PANEL NO LONGER SAVES A SECTION BEHIND THE PERSON'S BACK.
 *  Assigning a voice to a line whose section has not saved yet (a new section, or
 *  lyrics still waiting for Save) used to force that section to save first. It now
 *  puts the assignment in the shell's Save list (ctx.voiceQueue) and sends it on
 *  Save, right after the section itself. Because the assignment is held by LINE
 *  POSITION until then, it is sent only if the section's lines are exactly what they
 *  were when it was queued; if the lyrics were changed again in between it is NOT
 *  applied (rule #51: never carry per-line data across an edit by position — a wrong
 *  guess lands a voice on the wrong words and looks entirely normal) and a warning
 *  says so. Part definitions, removing an assignment, spans and rounds on an already
 *  saved section still happen straight away, and the panel says so.
 *
 *  buildVoicesPanel(comp, ctx) -> { el, refresh(), destroy() }
 *    comp : one row from the store's `components` slice (structure-tab.js's
 *           own object — `comp.lines`/`comp.lineIds` are read here, never
 *           mutated; this panel owns no field on `comp` itself).
 *    ctx  : { store, api, songId, toast, hasPendingSave, onSaved, voiceQueue, singerQueue }   (#2287 P8: ensureSaved is gone; this panel never saves a section itself)
 *           store          — the shared reactive store (store.js). Reads/
 *                            writes the `vocalParts` slice (the WHOLE
 *                            song's parts/lineAssignments/spans/rounds,
 *                            `includes/vocal_parts.php`'s
 *                            `vocalPartsForSong()` shape) and subscribes to
 *                            it so every mounted card's panel — the parts
 *                            legend especially, which is song-wide — stays
 *                            in step with every OTHER card's writes.
 *           api            — editorApi (api-client.js); the eight
 *                            vocal/round methods.
 *           songId         — the server SongId.
 *           toast          — (message, type) => void.
 *           (REMOVED in #2287 P8) ensureSaved — was structure-tab.js's `ensureSaved(comp)`:
 *                            Promise<boolean>, flushes this ONE component's
 *                            pending debounced `component_upsert` right
 *                            now (never a whole-song save) and resolves
 *                            whether it landed.
 *           hasPendingSave — structure-tab.js's `hasPendingSave(comp)`:
 *                            true while a lyric/chord edit on this SAME
 *                            component is still sitting inside its
 *                            debounce window.
 *           onSaved        — structure-tab.js's `(fn) => unregisterFn`:
 *                            calls `fn` the next time THIS component saves
 *                            successfully, from ANY path (the debounce, a
 *                            manual Save-button flush, or this panel's own
 *                            `ensureSaved`) — the mechanism the D3 "queued,
 *                            not lost" retry below is built on.
 *
 *  RENDER LIFECYCLE: mirrors `enrichment-panel.js`'s own note — this panel
 *  manages its own local `renderBody()` re-render (on a store write, a
 *  selection change, or `refresh()`) without needing `structure-tab.js` to
 *  rebuild the whole card, exactly because a `comp`/store-slice mutation
 *  in place never fires that file's `store.subscribe('components', render)`.
 * ========================================================================== */

import { componentLineId } from './enrichment-panel.js';
import { iconBtn } from './ui-helpers.js';
import { straightAwayNote } from './pending-host.js';
import { voiceShownAs } from './voice-label.js';
import { confirmDialog } from '../../../js/utils/confirm-dialog.js';

/**
 * The SMALLEST usable fallback kind set — the `structure-tab.js`
 * `COMPONENT_TYPES`/`window._iHymnsSongPartTypes` posture applied to this
 * feature's own vocabulary: used only when `window._iHymnsVocalPartKinds`
 * is missing or empty (an un-migrated install — `editor2.php` serves `[]`
 * then on purpose, see that file's own comment), so the panel's controls
 * still render something sensible rather than an empty `<select>`. On a
 * migrated install the REAL, full 21-kind list always wins (`resolveKinds()`
 * below) — this is never shown alongside real data.
 *
 * `tests/test-v2-voices-ui.js` asserts this file contains NO OTHER kind-key
 * string literal anywhere outside this block and the one `=== 'group'`
 * comparison the kind needing a number requires
 * (rule #43 — a hardcoded second copy of the vocabulary is exactly the
 * regression this guards).
 */
const FALLBACK_KINDS = [
    { key: 'lead', label: 'Lead' },
    { key: 'male', label: 'Men' },
    { key: 'female', label: 'Women' },
    { key: 'all', label: 'All' },
    { key: 'backing', label: 'Backing' },
];

/** The empty `vocalPartsForSong()` shape — used before the store has ever
 *  been hydrated (`store.get('vocalParts')` is `null` until `loadSong()`
 *  runs) and as the safe fallback if a caller somehow hands this panel a
 *  malformed slice. Keys match `includes/vocal_parts.php`'s own
 *  `VOCAL_PARTS_PAYLOAD_KEYS` constant exactly — parsed and checked by
 *  `tests/test-v2-voices-ui.js`, never hand-duplicated as a second literal
 *  list a future rename could silently leave stale. */
const EMPTY_VOCAL_PARTS = {
    ready: false, spansReady: false, roundsReady: false, lyricsId: null,
    parts: [], lineAssignments: {}, spans: {}, rounds: [],
};

/** window._iHymnsVocalPartKinds, or the minimal fallback above. Rule #35/
 *  #43 — the vocabulary is served from the ONE PHP constant
 *  (`IHYMNS_VOCAL_PART_KINDS`, via `vocalPartsKindsProjection()`), never
 *  typed a second time here. */
function resolveKinds() {
    const s = window._iHymnsVocalPartKinds;
    return (Array.isArray(s) && s.length) ? s : FALLBACK_KINDS;
}

/* Unique id source for this panel's own <label for>/id pairs and toggle
   aria-controls — module-scoped (not per-panel) so two cards' panels open
   on the same page never collide on one id, mirroring enrichment-panel.js's
   own ietfPickerSeq/enrichFormSeq counters one file over. */
let panelSeq = 0;

/** A validation problem the CURATOR needs to fix before anything is sent to
 *  the server (e.g. "pick or type the singer's name") — distinct from a
 *  server-thrown error so onAssign() can show it inline without pretending
 *  a network call was ever made. */
class VoicesUiError extends Error {}

/** The one kind that takes a number ("Group 2"). */
const isGroup = (kind) => kind === 'group';

const CHOOSE_MESSAGE = 'Choose a role, a musician, or both.';

/** smallBtn(label, onClick) — matches enrichment-panel.js's identical
 *  helper exactly (a compact inline text button); duplicated rather than
 *  imported because enrichment-panel.js does not export it and this is a
 *  three-line, framework-free DOM builder, not a business rule (the
 *  modularity rule targets duplicated LOGIC/markup-with-behaviour, not
 *  every three-line `document.createElement` convenience). */
function smallBtn(label, onClick) {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'btn btn-sm btn-outline-secondary py-0 px-1 me-1';
    b.textContent = label;
    b.addEventListener('click', onClick);
    return b;
}

/** True when `err` is the "vocal-part tables aren't migrated on this
 *  install" 409 every one of the eight api2 actions answers with — the
 *  signal for a calm notice, never a red failure toast (mirrors
 *  enrichment-panel.js's identical `isEnrichmentUnmigrated()`, branching
 *  on the STATUS CODE per rule #35, never the server's wording). */
function isVocalUnmigrated(err) {
    return !!err && err.status === 409;
}

/**
 * Split a line's text into whitespace-separated word TOKENS, each carrying
 * its own 0-based, end-exclusive UTF-8 CODE-POINT offsets (rule #21) — the
 * exact shape `vocal_span_upsert`'s `start`/`end` need. `Array.from(text)`
 * iterates by code point (not UTF-16 code unit), so this is correct for
 * text outside the Basic Multilingual Plane (emoji, some scripts) the same
 * way `mb_substr`/`mb_strlen` are correct on the PHP side.
 * @see https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/String/Symbol.iterator
 * @param {string} text
 * @returns {Array<{start:number, end:number, text:string}>}
 */
function lineWordTokens(text) {
    const cps = Array.from(text || '');
    const tokens = [];
    let i = 0;
    while (i < cps.length) {
        while (i < cps.length && /\s/.test(cps[i])) { i++; }
        if (i >= cps.length) { break; }
        const start = i;
        while (i < cps.length && !/\s/.test(cps[i])) { i++; }
        tokens.push({ start: start, end: i, text: cps.slice(start, i).join('') });
    }
    return tokens;
}

/** The exact code-point substring a span's `{start,end}` names — used to
 *  show a human-readable "on “holy, holy”" phrase rather than a bare
 *  offset pair. Code-point slicing (rule #21), matching `lineWordTokens()`. */
function codePointSlice(text, start, end) {
    return Array.from(text || '').slice(start, end).join('');
}

/**
 * buildVoicesPanel(comp, ctx) — see the file header for the full contract.
 * Returns a collapsible wrapper `<div>`; the caller (`structure-tab.js`'s
 * `buildCard()`) appends it into the component card body, right after the
 * enrichment panel.
 */
export function buildVoicesPanel(comp, ctx) {
    const { store, api, songId } = ctx;
    const toast = ctx.toast || function () {};
    const hasPendingSave = ctx.hasPendingSave || function () { return false; };
    const onSaved = ctx.onSaved || function () { return function off() {}; };
    /* #2287 P8 — the shell's waiting list for a voice assignment that must wait for its section to save.
       Without it (a test harness) the old "retry when the section next saves" behaviour is all there is. */
    const voiceQueue = ctx.voiceQueue || null;
    /* #2597 — names typed here that Save adds to Musicians. */
    const singerQueue = ctx.singerQueue || null;

    const uid = 'v2-voices-' + (++panelSeq);

    /* ---- panel-instance state (persists across renderBody() calls) ---- */
    let selected = new Set();      // 0-based indexes into comp.lines currently ticked
    let anchor = -1;                // last-touched index, for Shift-range
    let pressedWords = new Set();   // word-token indexes ticked in the span picker (only meaningful when selected.size === 1)
    let pending = null;             // a queued assign/span action waiting on THIS component's next successful save (D3)
    let offPendingSaveListener = null;
    let roundForm = null;           // {editingId, kind, label, timesThrough, endingMode, startLineId, endLineId, codaStartLineId, codaEndLineId, voices:[...]} | null
    let inlineAlertText = '';
    /* What is chosen in the two fields, kept across redraws (#2597). */
    const draft = { kind: '', group: 1, partId: 0, musicianId: null, name: '', bg: false, add: false };
    let chooseError = false;
    let rowErrors = {};             // partId -> message shown under that row in "Manage parts"
    let legendOpen = false;
    let rendering = false;          // true while the old controls are being thrown away
    let searchDetaches = [];

    /* ---- small store/shape helpers ---- */
    function vp() {
        const v = store.get('vocalParts');
        return (v && typeof v === 'object') ? v : EMPTY_VOCAL_PARTS;
    }
    function partsById() {
        const m = {};
        (vp().parts || []).forEach((p) => { m[p.id] = p; });
        return m;
    }
    function partLabel(id) {
        const p = partsById()[id];
        return p ? p.displayLabel : ('Part ' + id);
    }
    function lineIdAt(i) { return componentLineId(comp, i); }

    /* ==================================================================
     * D3 — AUTO-SAVE. See file header. Resolves the REAL tblLyricLines.Id
     * for every index in `indexes`, saving the section first if needed.
     * @returns {Promise<{ok:true, ids:number[]}|{ok:false, reason:'unsupported'|'save-failed'}>}
     * ================================================================== */
    async function ensureAndResolveIds(indexes) {
        const ids = indexes.map(lineIdAt);
        /* A pending edit is the danger: an EXISTING line rewritten heavily enough (similarity below
           lyricLinesApplyDesired()'s 0.5 fuzzy-match floor) still shows its OLD id right up until the save,
           which then deletes that line and its voice rows. Assigning against it would look like it worked
           and then vanish — so while ANY edit is waiting, no id is trusted. */
        if (!hasPendingSave(comp) && ids.every((id) => id !== 0)) { return { ok: true, ids: ids }; }
        if (comp.id && !hasPendingSave(comp)) {
            /* The section is saved but per-line ids never appeared: the pre-mirror ("LinesJson fallback")
               install enrichment-panel.js's componentLineId() doc names — `lineIds` is [] site-wide there,
               forever. Waiting would last forever, so say unsupported. */
            return { ok: false, reason: 'unsupported' };
        }
        /* #2287 P8 — the section (or its lyric edit) has not saved yet and this panel will not save it for
           the person. The caller waits for Save instead. */
        return { ok: false, reason: 'waiting' };
    }

    /** Queue an assign/span action for automatic retry the next time this
     *  component saves successfully (D3 case 3 — "a failed save").
     *  `action` is exactly the shape `retryPending()` below expects.
     *
     *  KNOWN LIMITATION (deliberately accepted, not silently ignored — a
     *  save failure serious enough to leave a curator's FIRST assignment
     *  queued while they retry a SECOND is already an unhappy path):
     *  `pending` is a single slot, not a real queue. Queuing a second
     *  action while the first is still waiting silently replaces it — the
     *  first curator gesture is lost with no toast. This mirrors the
     *  single-slot shape `saveTimers`/`pendingSaves` in structure-tab.js
     *  already use per component (one pending lyric edit at a time), so it
     *  is consistent with the rest of this editor rather than a new class
     *  of bug, but it is real and worth a follow-up if repeated failures
     *  on one section turn out to be common in practice. */
    function queuePending(action) {
        pending = action;
        if (offPendingSaveListener) { offPendingSaveListener(); }
        offPendingSaveListener = onSaved(retryPending);
        if (voiceQueue) {
            /* The lines this assignment points at BY POSITION: only valid while they stay exactly as they are now. */
            const snapshot = JSON.stringify(Array.isArray(comp.lines) ? comp.lines : []);
            voiceQueue.queue({ kind: action.kind, snapshot: snapshot }, () => sendQueued(action, snapshot));
        }
        renderBody();
    }
    function clearPending() {
        pending = null;
        if (offPendingSaveListener) { offPendingSaveListener(); offPendingSaveListener = null; }
        if (voiceQueue) { voiceQueue.cancel(); }
    }

    /**
     * Send one queued assignment (called by the shell's Save, after this section has saved, or by
     * retryPending() the moment it saves). Touches no panel DOM, so it still works if the panel was
     * rebuilt meanwhile. Resolves true when it is finished (sent, or deliberately not applied) and
     * false when it should stay in the list and be tried again.
     */
    async function sendQueued(action, snapshot) {
        if (JSON.stringify(Array.isArray(comp.lines) ? comp.lines : []) !== snapshot) {
            toast('A voice assignment was not applied because the lyrics of that section changed after you chose it. Choose the voice again.', 'warning');
            return true;
        }
        try {
            if (action.kind === 'assign') {
                const ids = action.lineIndexes.map(lineIdAt);
                if (ids.some((id) => id === 0)) { return false; }   // the section has not saved yet: stay queued
                const res = await api.assignVocalLines(songId, ids, action.partIds, action.mode, action.isBackground);
                store.set('vocalParts', res.vocalParts);
            } else {
                const lineId = lineIdAt(action.lineIndex);
                if (!lineId) { return false; }
                const res = await api.upsertVocalSpan(songId, {
                    lineId: lineId, partId: action.partId, start: action.start, end: action.end, isBackground: action.isBackground,
                });
                store.set('vocalParts', res.vocalParts);
            }
            return true;
        } catch (err) {
            if (isVocalUnmigrated(err)) { toast('Voice parts, echo and rounds are not available on this install yet — the vocal-parts migration has not been run.', 'warning'); return true; }
            toast('Could not save voices: ' + (err && err.message ? err.message : 'unknown error'), 'danger');
            return false;
        }
    }

    /** Fires once this component's NEXT save succeeds, from ANY path (the Save button, auto-save) —
     *  never a second, independent persistence path. */
    async function retryPending() {
        if (!pending) { return; }
        const action = pending;
        if (voiceQueue) {
            if (!(await voiceQueue.flush())) { return; }   // not ready, or failed: stays queued
            clearPending();
        } else {
            /* no shell list: send it directly, as before */
            const snapshot = JSON.stringify(Array.isArray(comp.lines) ? comp.lines : []);
            if (!(await sendQueued(action, snapshot))) { return; }
            clearPending();
        }
        toast('The queued voice assignment saved — the section has now saved too.', 'success');
        renderBody();
    }

    /* ---- status / error plumbing ---- */
    let statusEl = null; // set once the toolbar is built; announces selection + outcome text
    let statusTimer = null;
    function statusMsg(text) {
        if (statusTimer) { clearTimeout(statusTimer); }
        /* #2073 — debounced 150ms so a fast Shift-click/arrow sweep across
           many lines doesn't chatter a screen reader with every
           intermediate count (mirrors the plan's own "debounced 150ms"
           note for exactly this control). */
        statusTimer = setTimeout(() => { if (statusEl) { statusEl.textContent = text; } }, 150);
    }
    function inlineAlert(text) {
        inlineAlertText = text || '';
        renderBody();
    }
    function handleErr(err) {
        if (isVocalUnmigrated(err)) {
            toast('Voice parts, echo and rounds are not available on this install yet — the vocal-parts migration has not been run.', 'warning');
            return;
        }
        if (err && err.status === 400) { inlineAlert(err.message); return; }
        if (err && err.status === 404) { toast('That line or part no longer exists — the section may have changed underneath you. Try again.', 'warning'); return; }
        toast('Could not save voices: ' + (err && err.message ? err.message : 'unknown error'), 'danger');
    }

    /* ==================================================================
     *  DOM SKELETON
     * ================================================================== */
    const wrap = document.createElement('div');
    wrap.className = 'mt-2 v2-voices-panel';

    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'btn btn-sm btn-link p-0 text-decoration-none';
    toggle.id = uid + '-toggle';
    toggle.innerHTML = '<i class="bi bi-people me-1" aria-hidden="true"></i>Who sings';

    const box = document.createElement('div');
    box.id = uid + '-body';
    box.className = 'mt-1 v2-voices-body';
    box.hidden = true;
    toggle.setAttribute('aria-controls', box.id);

    /* Stays in the page across redraws, so a screen reader hears it. */
    const announcer = document.createElement('span');
    announcer.className = 'visually-hidden';
    announcer.setAttribute('role', 'status');
    announcer.setAttribute('aria-live', 'polite');
    toggle.setAttribute('aria-expanded', 'false');

    /* Auto-expand when this component already has at least one voice
       assigned — a curator re-opening a song with voices already set
       should see them without an extra click (the "hasChords" precedent
       structure-tab.js's own chords box uses). Computed ONCE at build
       time, unlike the toggle's live aria-expanded, which only ever
       reflects the CURRENT open/closed state after that. */
    (function autoExpand() {
        const map = vp().lineAssignments || {};
        const hasAny = (comp.lineIds || []).some((id) => id && Array.isArray(map[id]) && map[id].length);
        if (hasAny) {
            box.hidden = false;
            toggle.setAttribute('aria-expanded', 'true');
        }
    })();

    toggle.addEventListener('click', () => {
        const show = box.hidden;
        box.hidden = !show;
        toggle.setAttribute('aria-expanded', show ? 'true' : 'false');
        if (show) { renderBody(); }
    });

    /* ==================================================================
     *  SELECTION — checkboxes + Shift-click/Shift+Space range extend.
     *  See the file header for the full justification.
     * ================================================================== */
    function setSelected(i, on) {
        if (on) { selected.add(i); } else { selected.delete(i); }
    }
    function selectionSummary() {
        const n = selected.size;
        if (n === 0) { return 'No lines selected.'; }
        return n + ' line' + (n === 1 ? '' : 's') + ' selected.';
    }

    /* ==================================================================
     *  MAIN RENDER — rebuilds `box`'s contents from current state. Called
     *  on: toggle-open, any `vocalParts` store write, a selection change,
     *  and `refresh()` (structure-tab.js's lyrics-textarea input handler).
     * ================================================================== */
    function detachSearchBoxes() {
        searchDetaches.forEach((fn) => { try { fn(); } catch (_e) { /* already gone */ } });
        searchDetaches = [];
    }

    /** Redraw, keeping the keyboard where it was. */
    function renderBody() {
        const active = document.activeElement;
        const focusId = active && box.contains(active) ? active.id : '';
        rendering = true;
        detachSearchBoxes();
        box.innerHTML = '';
        rendering = false;
        drawBody();
        if (focusId) { restoreFocus(focusId); }
    }

    function restoreFocus(id) {
        const find = (x) => box.querySelector('#' + x);
        let el = find(id);
        if (!el || el.disabled) { el = find(uid + '-all'); }
        if (el) { el.focus({ preventScroll: true }); }
    }

    function drawBody() {
        const data = vp();

        if (!data.ready) {
            const notice = document.createElement('div');
            notice.className = 'text-muted small fst-italic';
            notice.textContent = 'Voice parts, echo and rounds are not available on this install yet — a database migration needs to be run first.';
            box.appendChild(notice);
            return;
        }

        const lines = Array.isArray(comp.lines) ? comp.lines : [];
        if (!lines.length) {
            box.innerHTML = '<div class="text-muted small fst-italic">No lines yet.</div>';
            return;
        }
        /* Clamp a stale selection after a lyric edit shortened this
           component (refresh()'s own contract — see its doc-comment). */
        selected.forEach((i) => { if (i >= lines.length) { selected.delete(i); } });
        if (anchor >= lines.length) { anchor = -1; }
        /* The word-span picker only ever makes sense while exactly one
           line is ticked (renderWordPicker()'s own guard) — drop any
           stale word ticks the instant that stops being true, so a
           second line ticked afterwards never silently carries the first
           line's word selection into a totally different Assign call. */
        if (selected.size !== 1) { pressedWords.clear(); }

        if (pending) {
            const banner = document.createElement('div');
            banner.className = 'small text-warning-emphasis bg-warning-subtle border border-warning-subtle rounded px-2 py-1 mb-2';
            banner.setAttribute('role', 'status');
            banner.textContent = 'Waiting for Save — this voice will be assigned when you save, right after the section.';
            box.appendChild(banner);
        }

        renderRunSummary(box, data, lines);
        renderLineList(box, data, lines);
        renderToolbar(box, data, lines);
        renderWordPicker(box, data, lines);
        renderRoundsSection(box, data, lines);
        renderPartsLegend(box, data);
    }

    /** One-line plain-English summary of what's already assigned in this
     *  component ("Lines 1–4: Women · Lines 5–8: Men · Line 9: Women +
     *  Men (echo)"), folding adjacent lines with the SAME assignment set
     *  into one run — a light client-side echo of the read path's own
     *  run-folding (rule #45's "the fold is derived, never stored"
     *  discipline), used here purely for a friendly caption, never as a
     *  write shape. */
    function renderRunSummary(host, data, lines) {
        const p = document.createElement('p');
        p.className = 'small text-muted mb-1';
        const runs = [];
        let cur = null;
        lines.forEach((_text, i) => {
            const lineId = lineIdAt(i);
            const assigns = (lineId && data.lineAssignments[lineId]) ? data.lineAssignments[lineId] : [];
            const key = assigns.map((a) => a.partId + (a.bg ? 'b' : 'l')).sort().join(',');
            if (cur && cur.key === key) { cur.to = i; return; }
            if (cur) { runs.push(cur); }
            cur = { key: key, from: i, to: i, assigns: assigns };
        });
        if (cur) { runs.push(cur); }
        const parts = runs.filter((r) => r.assigns.length).map((r) => {
            const label = r.assigns.map((a) => partLabel(a.partId) + (a.bg ? ' (echo)' : '')).join(' + ');
            const range = (r.from === r.to) ? ('Line ' + (r.from + 1)) : ('Lines ' + (r.from + 1) + '–' + (r.to + 1));
            return range + ': ' + label;
        });
        p.textContent = parts.length ? parts.join(' · ') : 'No voices assigned yet.';
        host.appendChild(p);
    }

    function renderLineList(host, data, lines) {
        const list = document.createElement('div');
        list.setAttribute('role', 'group');
        list.setAttribute('aria-label', 'Lines of this section — tick lines, then assign a voice below');

        lines.forEach((lineText, i) => {
            const lineId = lineIdAt(i);
            const assigns = (lineId && data.lineAssignments[lineId]) ? data.lineAssignments[lineId] : [];
            const spans = (lineId && data.spans[lineId]) ? data.spans[lineId] : [];
            const text = (lineText && String(lineText).trim()) ? String(lineText) : '(blank line)';

            const row = document.createElement('div');
            row.className = 'd-flex align-items-start gap-2 mb-1 v2-voice-line-row';
            row.dataset.lineIndex = String(i);

            const cbId = uid + '-l' + i;
            const cb = document.createElement('input');
            cb.type = 'checkbox';
            cb.className = 'form-check-input mt-1';
            cb.id = cbId;
            cb.checked = selected.has(i);
            cb.addEventListener('click', (e) => {
                if (e.shiftKey && anchor >= 0) {
                    const lo = Math.min(anchor, i), hi = Math.max(anchor, i);
                    const state = cb.checked;
                    for (let k = lo; k <= hi; k++) { setSelected(k, state); }
                } else {
                    setSelected(i, cb.checked);
                }
                anchor = i;
                statusMsg(selectionSummary());
                renderBody();
            });
            cb.addEventListener('keydown', (e) => {
                /* Progressive enhancement only — see the file header's
                   selection-mechanism note. Space alone still just toggles
                   this one box (native browser behaviour, untouched);
                   Shift+Space extends the range from the anchor, exactly
                   like Shift-click above. */
                if (e.key !== ' ' || !e.shiftKey || anchor < 0) { return; }
                e.preventDefault();
                const newState = !selected.has(i);
                const lo = Math.min(anchor, i), hi = Math.max(anchor, i);
                for (let k = lo; k <= hi; k++) { setSelected(k, newState); }
                anchor = i;
                statusMsg(selectionSummary());
                renderBody();
            });

            const label = document.createElement('label');
            label.className = 'form-check-label small flex-grow-1';
            label.htmlFor = cbId;
            label.textContent = 'Line ' + (i + 1) + ': ' + text;
            row.append(cb, label);

            if (assigns.length || spans.length) {
                const chipsId = uid + '-chips' + i;
                const chipGroup = document.createElement('span');
                chipGroup.id = chipsId;
                chipGroup.setAttribute('role', 'group');
                const names = assigns.map((a) => partLabel(a.partId) + (a.bg ? ' (echo)' : ''))
                    .concat(spans.map((s) => partLabel(s.partId) + ' on “' + codePointSlice(text, s.start, s.end) + '”' + (s.bg ? ' (echo)' : '')));
                chipGroup.setAttribute('aria-label', 'Sung by: ' + names.join(', '));

                assigns.forEach((a) => {
                    const chipEl = document.createElement('span');
                    chipEl.className = 'badge bg-secondary-subtle text-secondary-emphasis me-1 mb-1 fw-normal text-wrap text-start v2-voice-chip' + (a.bg ? ' v2-voice-chip--bg' : '');
                    chipEl.textContent = partLabel(a.partId) + (a.bg ? ' (echo) ' : ' ');
                    const x = document.createElement('button');
                    x.type = 'button';
                    x.className = 'btn-close btn-close-sm align-middle';
                    x.style.fontSize = '0.6rem';
                    x.setAttribute('aria-label', 'Remove ' + partLabel(a.partId) + ' from line ' + (i + 1));
                    x.addEventListener('click', () => removeAssignment(lineId, a.partId, a.bg));
                    chipEl.appendChild(x);
                    chipGroup.appendChild(chipEl);
                });
                spans.forEach((s) => {
                    const chipEl = document.createElement('span');
                    chipEl.className = 'badge bg-secondary-subtle text-secondary-emphasis me-1 mb-1 fw-normal fst-italic text-wrap text-start v2-voice-span-chip' + (s.bg ? ' v2-voice-chip--bg' : '');
                    chipEl.textContent = partLabel(s.partId) + ' on “' + codePointSlice(text, s.start, s.end) + '”' + (s.bg ? ' (echo)' : '') + ' ';
                    const x = document.createElement('button');
                    x.type = 'button';
                    x.className = 'btn-close btn-close-sm align-middle';
                    x.style.fontSize = '0.6rem';
                    x.setAttribute('aria-label', 'Remove this word-level voice from line ' + (i + 1));
                    x.addEventListener('click', () => {
                        api.deleteVocalSpan(songId, s.id).then((res) => { store.set('vocalParts', res.vocalParts); })
                            .catch(handleErr);
                    });
                    chipEl.appendChild(x);
                    chipGroup.appendChild(chipEl);
                });
                row.appendChild(chipGroup);
            }

            list.appendChild(row);
        });

        host.appendChild(list);
    }

    /** Remove ONE part from ONE line — composed from the two API calls
     *  that actually exist (`vocal_lines_assign`/`vocal_lines_clear`),
     *  since neither takes a single partId to remove: replay the OTHER
     *  parts of the SAME echo/lead class back with `mode:'replace'`
     *  (leaves any different-class assignment on the line untouched, the
     *  same `IsBackground`-scoped-delete rule `vocalPartsAssignLines()`'s
     *  own doc-block states), or clear that class outright when nothing
     *  would be left. */
    function removeAssignment(lineId, partId, bg) {
        const data = vp();
        const current = (data.lineAssignments[lineId] || []).filter((a) => a.bg === bg);
        const remaining = current.map((a) => a.partId).filter((pid) => pid !== partId);
        const call = remaining.length
            ? api.assignVocalLines(songId, [lineId], remaining, 'replace', bg)
            : api.clearVocalLines(songId, [lineId], bg);
        call.then((res) => { store.set('vocalParts', res.vocalParts); }).catch(handleErr);
    }

    /* ==================================================================
     *  TOOLBAR — select-all, live status, and the Assign controls.
     * ================================================================== */
    function renderToolbar(host, data, lines) {
        const selectAllBtn = document.createElement('button');
        selectAllBtn.type = 'button';
        selectAllBtn.id = uid + '-all';
        selectAllBtn.className = 'btn btn-sm btn-outline-secondary';
        const allSelected = lines.length > 0 && selected.size === lines.length;
        selectAllBtn.textContent = allSelected ? 'Clear selection' : 'Select all lines';
        selectAllBtn.addEventListener('click', () => {
            if (allSelected) { selected.clear(); } else { lines.forEach((_t, i) => selected.add(i)); }
            anchor = -1;
            statusMsg(selectionSummary());
            renderBody();
        });

        statusEl = document.createElement('span');
        statusEl.setAttribute('role', 'status');
        statusEl.setAttribute('aria-live', 'polite');
        statusEl.className = 'small text-muted ms-2';
        statusEl.textContent = selectionSummary();

        const topRow = document.createElement('div');
        topRow.className = 'd-flex flex-wrap align-items-center gap-2 mt-2';
        topRow.append(selectAllBtn, statusEl);
        host.appendChild(topRow);

        if (inlineAlertText) {
            const alert = document.createElement('div');
            alert.className = 'alert alert-danger py-1 px-2 mt-1 mb-0 small';
            alert.setAttribute('role', 'alert');
            alert.textContent = inlineAlertText;
            host.appendChild(alert);
        }

        renderExistingParts(host, data);

        const fields = document.createElement('div');
        fields.className = 'mt-2';
        fields.setAttribute('role', 'group');
        fields.setAttribute('aria-labelledby', uid + '-hint');
        const hint = document.createElement('div');
        hint.id = uid + '-hint';
        hint.className = 'small text-muted';
        hint.textContent = CHOOSE_MESSAGE;

        const row = document.createElement('div');
        row.className = 'd-flex flex-wrap align-items-end gap-2 v2-voices-assign';

        const roleSelect = buildRoleSelect(uid + '-role', draft.kind);
        const roleWrap = labelled('Role', roleSelect);

        const ordInput = document.createElement('input');
        ordInput.type = 'number';
        ordInput.id = uid + '-ord';
        ordInput.min = '1';
        ordInput.max = '9';
        ordInput.value = String(draft.group);
        ordInput.className = 'form-control form-control-sm';
        ordInput.style.width = '5rem';
        const ordWrap = labelled('Group number', ordInput);
        ordWrap.classList.toggle('d-none', !isGroup(draft.kind));

        const search = buildMusicianBox(uid + '-musician', draft.name, draft.musicianId);
        const clearBtn = smallBtn('Clear', () => {
            draft.partId = 0; draft.kind = ''; draft.musicianId = null; draft.name = '';
            chooseError = false;
            renderBody();
            const role = box.querySelector('#' + uid + '-role');
            if (role) { role.focus(); }
        });
        clearBtn.id = uid + '-clear';
        row.append(roleWrap, ordWrap, search.wrap, clearBtn);
        fields.append(hint, row);

        if (chooseError) {
            const err = document.createElement('div');
            err.id = uid + '-choose-error';
            err.className = 'text-danger small';
            err.setAttribute('role', 'alert');
            err.textContent = CHOOSE_MESSAGE;
            [roleSelect, search.input].forEach((el) => {
                el.setAttribute('aria-invalid', 'true');
                el.setAttribute('aria-describedby', err.id);
            });
            fields.appendChild(err);
        }

        const preview = document.createElement('div');
        preview.className = 'small mt-1';
        const showPreview = (announce) => {
            const text = previewText();
            preview.textContent = text ? 'Readers will see: ' + text : '';
            if (announce) { announcer.textContent = preview.textContent; }
        };
        showPreview(false);
        fields.appendChild(preview);
        host.appendChild(fields);

        /* A choice in either field replaces a pressed "Already in this song" button. */
        const chose = () => {
            chooseError = false;
            if (draft.partId) { draft.partId = 0; renderBody(); }
        };
        roleSelect.addEventListener('change', () => {
            draft.kind = roleSelect.value;
            ordWrap.classList.toggle('d-none', !isGroup(draft.kind));
            chose();
            showPreview(true);
        });
        ordInput.addEventListener('input', () => {
            draft.group = Math.max(1, Math.min(9, parseInt(ordInput.value, 10) || 1));
            showPreview(false);
        });
        search.input.addEventListener('input', () => {
            draft.name = search.input.value;
            draft.musicianId = null;
            chooseError = false;
            if (draft.partId) { draft.partId = 0; renderBody(); return; }
            showPreview(false);
        });
        search.input.addEventListener('change', () => { if (!rendering) { showPreview(true); } });
        search.hidden.addEventListener('change', () => {
            if (rendering || !search.hidden.value) { return; }
            draft.musicianId = Number(search.hidden.value);
            draft.name = search.input.value;
            chose();
            showPreview(true);
        });

        const bgWrap = checkbox(uid + '-bg', 'Echo / background', draft.bg, (on) => { draft.bg = on; showPreview(true); });
        /* Default UNCHECKED -> mode 'replace', matching vocalPartsAssignLines()'s
           own server-side default. */
        const addWrap = checkbox(uid + '-add', 'Add to any voices already on these lines', draft.add, (on) => { draft.add = on; });

        const assignBtn = document.createElement('button');
        assignBtn.type = 'button';
        assignBtn.id = uid + '-assign';
        assignBtn.className = 'btn btn-sm btn-primary';
        assignBtn.textContent = pressedWords.size ? 'Assign to words'
            : (selected.size ? 'Assign to ' + selected.size + ' line' + (selected.size === 1 ? '' : 's') : 'Assign');
        assignBtn.disabled = (selected.size === 0);

        const actions = document.createElement('div');
        actions.className = 'd-flex flex-wrap align-items-center gap-3 mt-1';
        actions.append(bgWrap, addWrap, assignBtn);
        host.appendChild(actions);

        /* Names waiting to be added to Musicians. */
        (data.parts || []).filter((p) => !p.musicianId && (p.nameShared || (singerQueue && singerQueue.has(p.id)))).forEach((p) => {
            const note = document.createElement('div');
            note.className = 'small text-muted mt-1';
            note.textContent = p.nameShared
                ? 'More than one musician is also known as ' + p.personName + ', so nobody is added or linked. Choose the musician from the list.'
                : p.personName + ' will be added to Musicians when you save, if they sing on a line or in a round and are not already there.';
            host.appendChild(note);
        });

        assignBtn.addEventListener('click', () => onAssign({ assignBtn: assignBtn }));
    }

    /** "Already in this song": one press picks a part that exists. */
    function renderExistingParts(host, data) {
        const parts = data.parts || [];
        if (!parts.some((p) => p.id === draft.partId)) { draft.partId = 0; }
        if (!parts.length) { return; }
        const group = document.createElement('div');
        group.className = 'd-flex flex-wrap align-items-center gap-1 mt-2';
        group.setAttribute('role', 'group');
        group.setAttribute('aria-labelledby', uid + '-existing');
        const title = document.createElement('span');
        title.id = uid + '-existing';
        title.className = 'small text-muted';
        title.textContent = 'Already in this song:';
        group.appendChild(title);
        parts.forEach((p) => {
            const on = draft.partId === p.id;
            const b = document.createElement('button');
            b.type = 'button';
            b.id = uid + '-p' + p.id;
            b.className = 'btn btn-sm btn-outline-secondary' + (on ? ' active' : '');
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
            b.textContent = (on ? '✓ ' : '') + p.displayLabel;
            b.addEventListener('click', () => {
                draft.partId = on ? 0 : p.id;
                if (draft.partId) { draft.kind = ''; draft.musicianId = null; draft.name = ''; }
                chooseError = false;
                announcer.textContent = draft.partId ? 'Readers will see: ' + previewText() : '';
                renderBody();
            });
            group.appendChild(b);
        });
        host.appendChild(group);
    }

    function previewText() {
        if (draft.partId) { return partLabel(draft.partId) + (draft.bg ? ' (echo)' : ''); }
        const kind = resolveKinds().find((k) => k.key === draft.kind);
        return voiceShownAs({
            personOnly: !draft.kind,
            kindLabel: kind ? kind.label : '',
            label: isGroup(draft.kind) ? 'Group ' + draft.group : '',
            person: draft.name,
            echo: draft.bg,
        });
    }

    function labelled(text, control) {
        const w = document.createElement('div');
        const l = document.createElement('label');
        l.className = 'form-label small mb-0';
        l.htmlFor = control.id;
        l.textContent = text;
        w.append(l, control);
        return w;
    }

    function checkbox(id, text, checked, onChange) {
        const w = document.createElement('div');
        w.className = 'form-check';
        const c = document.createElement('input');
        c.type = 'checkbox';
        c.className = 'form-check-input';
        c.id = id;
        c.checked = checked;
        c.addEventListener('change', () => onChange(c.checked));
        const l = document.createElement('label');
        l.className = 'form-check-label small';
        l.htmlFor = id;
        l.textContent = text;
        w.append(c, l);
        return w;
    }

    /** The Role picker: the served vocabulary, with "No role" first (rule #43). */
    function buildRoleSelect(id, current) {
        const roleSelect = document.createElement('select');
        roleSelect.id = id;
        roleSelect.className = 'form-select form-select-sm';
        const none = document.createElement('option');
        none.value = '';
        none.textContent = 'No role';
        roleSelect.appendChild(none);
        resolveKinds().filter((k) => !k.personOnly).forEach((k) => {
            const o = document.createElement('option');
            o.value = k.key;
            o.textContent = k.label;
            roleSelect.appendChild(o);
        });
        roleSelect.value = current;
        if (roleSelect.selectedIndex < 0) { roleSelect.value = ''; }
        return roleSelect;
    }

    /**
     * The Musician box: searches from two letters. A pick fills the hidden id;
     * typing empties it, so a name that is not in the list is sent as typed.
     */
    function buildMusicianBox(id, name, musicianId) {
        const input = document.createElement('input');
        input.type = 'text';
        input.id = id;
        input.className = 'form-control form-control-sm';
        input.placeholder = 'Search Musicians...';
        input.autocomplete = 'off';
        input.maxLength = 255;
        input.value = name || '';
        const hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.value = musicianId ? String(musicianId) : '';
        const wrap = labelled('Musician', input);
        wrap.className = 'position-relative';
        wrap.appendChild(hidden);
        if (window.iHymnsPlaceSearch && typeof window.iHymnsPlaceSearch.attach === 'function') {
            searchDetaches.push(window.iHymnsPlaceSearch.attach(input, {
                hiddenIdInput: hidden,
                minChars: 2,
                pickMode: 'value',
                noun: { singular: 'musician', plural: 'musicians' },
                searchUrl: (q) => '/manage/editor/api2?action=musician_search&q=' + encodeURIComponent(q) + '&limit=10',
                parseResults: (d) => (d.suggestions || []).map((m) => ({
                    id: m.id, display_name: m.name, hint: m.id ? '' : 'in song credits only',
                })),
            }));
        }
        return { wrap: wrap, input: input, hidden: hidden };
    }

    /** Is this part's typed name one that several musicians share (so nobody can be added)? */
    function sharedName(partId) {
        return (vp().parts || []).some((p) => p.id === partId && p.nameShared);
    }

    /** Add a typed name to Musicians when Save is pressed (D-255, rule #58). */
    function queueSinger(part) {
        if (!singerQueue || !part) { return; }
        const partId = part.id;
        if (part.musicianId || !part.personName || sharedName(partId)) { singerQueue.cancel(partId); return; }
        singerQueue.queue(partId, () => api.registerVocalSinger(songId, partId).then((res) => {
            store.set('vocalParts', res.vocalParts);
            setTimeout(() => { if (!box.hidden) { renderBody(); } }, 0);   // the waiting note has gone
            return true;
        }));
    }

    /** Resolve the chosen/created part id. Throws VoicesUiError when nothing is
     *  chosen (never calls the network for that case); otherwise may call
     *  `api.upsertVocalPart()` once. The server decides whether the choice is a
     *  part the song already has. */
    async function resolvePartSelection() {
        if (draft.partId) { return draft.partId; }
        const name = draft.name.trim();
        if (!draft.kind && !name) { throw new VoicesUiError(CHOOSE_MESSAGE); }
        const partInput = {};
        if (draft.kind) { partInput.kind = draft.kind; }
        if (isGroup(draft.kind)) { partInput.label = 'Group ' + draft.group; }
        if (draft.musicianId) { partInput.musicianId = draft.musicianId; }
        else if (name) { partInput.singerName = name; }
        const typed = !!partInput.singerName;
        const r = await api.upsertVocalPart(songId, partInput);
        store.set('vocalParts', r.vocalParts);
        if (typed) { queueSinger(r.part); }
        return r.part.id;
    }

    /** The Assign click — exact control flow (D3 lives here). */
    async function onAssign(ctl) {
        if (selected.size === 0) { return; }
        chooseError = false;
        inlineAlertText = '';
        ctl.assignBtn.disabled = true;
        ctl.assignBtn.setAttribute('aria-busy', 'true');
        try {
            let partId;
            try {
                partId = await resolvePartSelection();
            } catch (err) {
                if (err instanceof VoicesUiError) { chooseError = true; return; }
                handleErr(err);
                return;
            }
            /* A typed name joins Musicians only once its part is on a line, so
               putting a part on lines asks again (the server checks at Save). */
            queueSinger(((store.get('vocalParts') || {}).parts || []).find((p) => p.id === partId));

            const bg = draft.bg;
            const mode = draft.add ? 'add' : 'replace';
            const indexes = Array.from(selected).sort((a, b) => a - b);

            if (pressedWords.size) {
                const idxs = Array.from(pressedWords).sort((a, b) => a - b);
                const contiguous = idxs.every((v, i) => i === 0 || v === idxs[i - 1] + 1);
                if (!contiguous) { inlineAlert('Tick a continuous run of words.'); return; }
                const tokens = lineWordTokens(String(lineTextAt(indexes[0])));
                const start = tokens[idxs[0]].start;
                const end = tokens[idxs[idxs.length - 1]].end;

                const resolved = await ensureAndResolveIds([indexes[0]]);
                if (!resolved.ok) {
                    if (resolved.reason === 'unsupported') { inlineAlert('This installation cannot store voices per line yet (the lyric-lines migration has not been run).'); return; }
                    queuePending({ kind: 'span', lineIndex: indexes[0], partId: partId, start: start, end: end, isBackground: bg });
                    statusMsg('Waiting for Save — this voice will be assigned when you save, right after the section.');
                    return;
                }
                const res = await api.upsertVocalSpan(songId, { lineId: resolved.ids[0], partId: partId, start: start, end: end, isBackground: bg });
                store.set('vocalParts', res.vocalParts);
                statusMsg('Assigned ' + partLabel(partId) + ' to a phrase on line ' + (indexes[0] + 1) + '.');
                pressedWords.clear();
                return;
            }

            const resolved = await ensureAndResolveIds(indexes);
            if (!resolved.ok) {
                if (resolved.reason === 'unsupported') { inlineAlert('This installation cannot store voices per line yet (the lyric-lines migration has not been run).'); return; }
                queuePending({ kind: 'assign', lineIndexes: indexes, partIds: [partId], mode: mode, isBackground: bg });
                statusMsg('Waiting for Save — this voice will be assigned when you save, right after the section.');
                return;
            }
            const res = await api.assignVocalLines(songId, resolved.ids, [partId], mode, bg);
            store.set('vocalParts', res.vocalParts);
            statusMsg('Assigned ' + partLabel(partId) + (bg ? ' (echo)' : '') + ' to ' + describeLines(indexes) + '.');
            selected.clear();
        } catch (err) {
            handleErr(err);
        } finally {
            renderBody();
            /* The button was disabled while saving, which drops focus to the top
               of the page: put it back (or on "Select all" if nothing is left). */
            if (!box.contains(document.activeElement)) { restoreFocus(uid + '-assign'); }
        }
    }

    function lineTextAt(i) { return (Array.isArray(comp.lines) && comp.lines[i] != null) ? comp.lines[i] : ''; }

    function describeLines(indexes) {
        if (indexes.length === 1) { return 'line ' + (indexes[0] + 1); }
        return 'lines ' + (indexes[0] + 1) + '–' + (indexes[indexes.length - 1] + 1);
    }

    /* ==================================================================
     *  WORD-GRAIN SPANS — visible only when exactly one line is ticked
     *  AND this install has run the spans migration.
     * ================================================================== */
    function renderWordPicker(host, data, lines) {
        if (!data.spansReady || selected.size !== 1) { return; }
        const i = Array.from(selected)[0];
        const text = lineTextAt(i);
        const tokens = lineWordTokens(String(text));
        if (!tokens.length) { return; }

        const wrap = document.createElement('div');
        wrap.className = 'mt-2';
        const hint = document.createElement('div');
        hint.className = 'small text-muted mb-1';
        hint.textContent = 'Only part of this line? Tick the words:';
        wrap.appendChild(hint);

        const group = document.createElement('div');
        group.setAttribute('role', 'group');
        group.setAttribute('aria-label', 'Words of line ' + (i + 1));
        tokens.forEach((tok, ti) => {
            const b = document.createElement('button');
            b.type = 'button';
            b.id = uid + '-w' + ti;
            b.className = 'btn btn-sm btn-outline-secondary me-1 mb-1';
            b.textContent = tok.text;
            b.setAttribute('aria-pressed', pressedWords.has(ti) ? 'true' : 'false');
            if (pressedWords.has(ti)) { b.classList.add('active'); }
            b.addEventListener('click', () => {
                if (pressedWords.has(ti)) { pressedWords.delete(ti); } else { pressedWords.add(ti); }
                renderBody();
            });
            group.appendChild(b);
        });
        wrap.appendChild(group);
        host.appendChild(wrap);
    }

    /* ==================================================================
     *  ROUNDS — a compact but complete "sing as a round/canon" sub-panel.
     *  Deliberately scoped (documented, trivially extendable): the real
     *  API also supports a per-voice `entryBasis` of 'beats'/'ms', a
     *  per-voice `timesThrough` override, `intervalSemitones`, and a
     *  partner-song per-voice span — this UI exposes only the 'lines'
     *  entry basis (the round's OWN `timesThrough`/`endingMode` apply to
     *  every voice), matching the plan's own "unit fixed to lines in this
     *  UI" simplification. A curator who needs the richer shapes can still
     *  reach them by calling the same api2 actions directly; nothing here
     *  narrows what the SERVER accepts.
     * ================================================================== */
    function roundsForComponent(data) {
        const ids = comp.lineIds || [];
        return (data.rounds || []).filter((r) => ids.indexOf(r.startLineId) !== -1);
    }

    function renderRoundsSection(host, data, lines) {
        const wrap = document.createElement('div');
        wrap.className = 'mt-2';

        const existing = roundsForComponent(data);
        existing.forEach((r) => {
            const card = document.createElement('div');
            card.className = 'v2-round-card small mb-1 p-2';
            const title = document.createElement('div');
            title.className = 'fw-semibold';
            title.textContent = (r.label || (r.kind.charAt(0).toUpperCase() + r.kind.slice(1)))
                + ' — ' + r.voices.length + ' voices, ' + r.timesThrough + '× through, ends ' + r.endingMode;
            const voicesLine = document.createElement('div');
            voicesLine.className = 'text-muted';
            voicesLine.textContent = r.voices.map((v) => v.displayLabel + ' +' + v.entryLines + ' line' + (v.entryLines === 1 ? '' : 's')).join(' · ');
            const inComponent = (comp.lineIds || []).indexOf(r.endLineId) !== -1 || r.endLineId === null;
            const btnRow = document.createElement('div');
            btnRow.className = 'mt-1';
            btnRow.appendChild(iconBtn('bi-pencil', 'Edit this round', false, () => openRoundForm(r), { className: 'btn btn-sm btn-outline-secondary me-1' }));
            btnRow.appendChild(iconBtn('bi-trash', 'Delete this round', false, () => onDeleteRound(r), { className: 'btn btn-sm btn-outline-danger' }));
            card.append(title, voicesLine);
            if (!inComponent) {
                const note = document.createElement('div');
                note.className = 'fst-italic text-secondary';
                note.textContent = '→ continues into a later section';
                card.appendChild(note);
            }
            card.appendChild(btnRow);
            wrap.appendChild(card);
        });

        if (!data.roundsReady) { host.appendChild(wrap); return; }

        if (!roundForm) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn btn-sm btn-outline-secondary';
            btn.textContent = 'Sing as a round…';
            btn.disabled = selected.size === 0;
            btn.addEventListener('click', () => openRoundForm(null));
            wrap.appendChild(btn);
        } else {
            wrap.appendChild(buildRoundForm(data));
        }

        host.appendChild(wrap);
    }

    function openRoundForm(existingRound) {
        if (existingRound) {
            roundForm = {
                editingId: existingRound.id,
                kind: existingRound.kind,
                label: existingRound.label || '',
                timesThrough: existingRound.timesThrough,
                endingMode: existingRound.endingMode,
                startLineId: existingRound.startLineId,
                endLineId: existingRound.endLineId,
                codaStartLineId: existingRound.codaStartLineId,
                codaEndLineId: existingRound.codaEndLineId,
                voices: existingRound.voices.map((v) => ({ number: v.number, partId: v.partId, label: v.label, entryLines: v.entryLines })),
            };
        } else {
            const idxs = Array.from(selected).sort((a, b) => a - b);
            roundForm = {
                editingId: null, kind: 'round', label: '', timesThrough: 2, endingMode: 'complete',
                /* D3 — a brand-new round's own lines may never have been
                   saved yet, so keep their INDEXES here (never the id,
                   which could be a placeholder 0) and resolve the real
                   tblLyricLines.Id values just before saving
                   (onSaveRound() below), the SAME ensureAndResolveIds()
                   flow the line/word Assign button already uses. An
                   EXISTING round (the `if` branch above) needs none of
                   this — a round can only ever have been CREATED from
                   already-saved lines, so its ids are always real. */
                startIndex: idxs[0], endIndex: idxs.length > 1 ? idxs[idxs.length - 1] : null,
                codaStartIndex: null, codaEndIndex: null,
                voices: [
                    { number: 1, partId: null, label: null, entryLines: 0 },
                    { number: 2, partId: null, label: null, entryLines: 1 },
                ],
            };
        }
        renderBody();
    }

    async function onDeleteRound(r) {
        if (!(await confirmDialog({ body: 'Delete this round? Its own voice list goes with it — the lines themselves are untouched.', confirmLabel: 'Delete' }))) { return; }
        api.deleteRound(songId, r.id).then((res) => { store.set('vocalParts', res.vocalParts); renderBody(); }).catch(handleErr);
    }

    function buildRoundForm(data) {
        const form = document.createElement('div');
        form.className = 'v2-round-form p-2 mt-1';

        const kindRow = document.createElement('div');
        kindRow.className = 'd-flex flex-wrap gap-2 align-items-end mb-1';

        const kindWrap = document.createElement('div');
        const kindLbl = document.createElement('label');
        kindLbl.className = 'form-label small mb-0';
        kindLbl.textContent = 'Kind';
        const kindSel = document.createElement('select');
        kindSel.className = 'form-select form-select-sm';
        ['round', 'canon', 'partner-song'].forEach((k) => {
            const o = document.createElement('option'); o.value = k; o.textContent = k; if (roundForm.kind === k) { o.selected = true; }
            kindSel.appendChild(o);
        });
        kindSel.addEventListener('change', () => { roundForm.kind = kindSel.value; });
        kindWrap.append(kindLbl, kindSel);

        const labelWrap = document.createElement('div');
        const labelLbl = document.createElement('label');
        labelLbl.className = 'form-label small mb-0';
        labelLbl.textContent = 'Label (optional)';
        const labelInput = document.createElement('input');
        labelInput.type = 'text';
        labelInput.className = 'form-control form-control-sm';
        labelInput.value = roundForm.label || '';
        labelInput.addEventListener('input', () => { roundForm.label = labelInput.value; });
        labelWrap.append(labelLbl, labelInput);

        const timesWrap = document.createElement('div');
        const timesLbl = document.createElement('label');
        timesLbl.className = 'form-label small mb-0';
        timesLbl.textContent = 'Times through';
        const timesInput = document.createElement('input');
        timesInput.type = 'number';
        timesInput.min = '1'; timesInput.max = '8';
        timesInput.className = 'form-control form-control-sm';
        timesInput.style.width = '5rem';
        timesInput.value = String(roundForm.timesThrough);
        timesInput.addEventListener('input', () => { roundForm.timesThrough = Math.max(1, Math.min(8, parseInt(timesInput.value, 10) || 2)); });
        timesWrap.append(timesLbl, timesInput);

        const endingWrap = document.createElement('div');
        const endingLbl = document.createElement('label');
        endingLbl.className = 'form-label small mb-0';
        endingLbl.textContent = 'Ending';
        const endingSel = document.createElement('select');
        endingSel.className = 'form-select form-select-sm';
        ['complete', 'together', 'coda'].forEach((k) => {
            const o = document.createElement('option'); o.value = k; o.textContent = k; if (roundForm.endingMode === k) { o.selected = true; }
            endingSel.appendChild(o);
        });
        endingSel.addEventListener('change', () => { roundForm.endingMode = endingSel.value; renderBody(); });
        endingWrap.append(endingLbl, endingSel);

        kindRow.append(kindWrap, labelWrap, timesWrap, endingWrap);
        form.appendChild(kindRow);

        const hasRange = roundForm.editingId ? !!roundForm.endLineId
            : (roundForm.endIndex !== null && roundForm.endIndex !== undefined);
        const spanNote = document.createElement('div');
        spanNote.className = 'small text-muted mb-1';
        spanNote.textContent = 'Round covers ' + (hasRange ? 'the ticked lines' : 'the first ticked line') + ' from this section.';
        form.appendChild(spanNote);

        if (roundForm.endingMode === 'coda') {
            const codaRow = document.createElement('div');
            codaRow.className = 'd-flex align-items-center gap-2 mb-1';
            /* Coda span D3: same index-vs-id split as the round's own
               start/end above — an EDITING round's coda is already a real
               saved id; a NEW round's ticked coda lines might not be
               saved yet, so keep indexes and resolve them at save time. */
            const codaBtn = smallBtn('Use ticked lines for the coda', () => {
                const idxs = Array.from(selected).sort((a, b) => a - b);
                if (!idxs.length) { return; }
                if (roundForm.editingId) {
                    roundForm.codaStartLineId = lineIdAt(idxs[0]);
                    roundForm.codaEndLineId = idxs.length > 1 ? lineIdAt(idxs[idxs.length - 1]) : null;
                } else {
                    roundForm.codaStartIndex = idxs[0];
                    roundForm.codaEndIndex = idxs.length > 1 ? idxs[idxs.length - 1] : null;
                }
                renderBody();
            });
            const hasCoda = roundForm.editingId ? !!roundForm.codaStartLineId
                : (roundForm.codaStartIndex !== null && roundForm.codaStartIndex !== undefined);
            const codaNote = document.createElement('span');
            codaNote.className = 'small text-muted';
            codaNote.textContent = hasCoda ? 'Coda span set.' : 'Coda span not set yet — tick the coda lines above, then click this.';
            codaRow.append(codaBtn, codaNote);
            form.appendChild(codaRow);
        }

        const voicesHost = document.createElement('div');
        voicesHost.className = 'mt-1';
        function renderVoiceRows() {
            voicesHost.innerHTML = '';
            roundForm.voices.forEach((v, vi) => {
                const row = document.createElement('div');
                row.className = 'd-flex align-items-center gap-1 mb-1';
                const num = document.createElement('span');
                num.className = 'small text-muted';
                num.style.width = '4.5rem';
                num.textContent = 'Voice ' + (vi + 1);

                const partSel = document.createElement('select');
                partSel.className = 'form-select form-select-sm';
                partSel.style.width = 'auto';
                const none = document.createElement('option');
                none.value = ''; none.textContent = '— unnamed voice —';
                if (!v.partId) { none.selected = true; }
                partSel.appendChild(none);
                (data.parts || []).forEach((p) => {
                    const o = document.createElement('option');
                    o.value = String(p.id); o.textContent = p.displayLabel;
                    if (v.partId === p.id) { o.selected = true; }
                    partSel.appendChild(o);
                });
                partSel.addEventListener('change', () => { v.partId = partSel.value ? Number(partSel.value) : null; });

                const entry = document.createElement('input');
                entry.type = 'number';
                entry.min = '0';
                entry.className = 'form-control form-control-sm';
                entry.style.width = '5rem';
                entry.value = String(v.entryLines);
                entry.title = 'Lines after the first voice';
                entry.setAttribute('aria-label', 'Voice ' + (vi + 1) + ' entry offset, in lines');
                if (vi === 0) { entry.value = '0'; entry.disabled = true; v.entryLines = 0; }
                entry.addEventListener('input', () => { v.entryLines = Math.max(0, parseInt(entry.value, 10) || 0); });

                row.append(num, partSel, entry);
                if (roundForm.voices.length > 2) {
                    row.appendChild(iconBtn('bi-x-lg', 'Remove voice ' + (vi + 1), false, () => {
                        roundForm.voices.splice(vi, 1);
                        roundForm.voices.forEach((vv, i2) => { vv.number = i2 + 1; });
                        renderVoiceRows();
                    }, { className: 'btn btn-sm btn-outline-danger' }));
                }
                voicesHost.appendChild(row);
            });
        }
        renderVoiceRows();
        form.appendChild(voicesHost);

        const addVoiceBtn = smallBtn('Add voice', () => {
            if (roundForm.voices.length >= 8) { return; }
            roundForm.voices.push({ number: roundForm.voices.length + 1, partId: null, label: null, entryLines: roundForm.voices.length });
            renderVoiceRows();
        });
        form.appendChild(addVoiceBtn);

        const btnRow = document.createElement('div');
        btnRow.className = 'mt-2';
        const saveBtn = smallBtn('Save round', () => onSaveRound());
        saveBtn.className = 'btn btn-sm btn-primary py-0 px-2 me-1';   // matches enrichment-panel.js's own Save-button override
        const cancelBtn = smallBtn('Cancel', () => { roundForm = null; renderBody(); });
        btnRow.append(saveBtn, cancelBtn);
        form.appendChild(btnRow);

        return form;
    }

    /**
     * D3, applied to rounds. An EDITING round's line ids are already real
     * (a round can only ever have been created from already-saved lines);
     * a NEW round may reference lines that have never been saved, so this
     * resolves every index the form is holding via the SAME
     * `ensureAndResolveIds()` the line/word Assign button uses, in ONE
     * batch (never one call per field). Unlike Assign, a save failure
     * here is surfaced inline rather than queued for automatic retry —
     * setting up a round is a deliberate, occasional action a curator is
     * actively looking at when it happens (unlike the routine "tick lines,
     * pick a voice" gesture the queue exists for), so asking them to press
     * Save again is a reasonable, simpler contract; documented narrowing,
     * not an oversight.
     * @returns {Promise<{ok:true, startLineId, endLineId, codaStartLineId, codaEndLineId}|{ok:false}>}
     */
    async function resolveRoundFormLineIds() {
        if (roundForm.editingId) {
            return {
                ok: true,
                startLineId: roundForm.startLineId,
                endLineId: roundForm.endLineId,
                codaStartLineId: roundForm.endingMode === 'coda' ? roundForm.codaStartLineId : null,
                codaEndLineId: roundForm.endingMode === 'coda' ? roundForm.codaEndLineId : null,
            };
        }
        const wantCoda = roundForm.endingMode === 'coda'
            && roundForm.codaStartIndex !== null && roundForm.codaStartIndex !== undefined;
        const idxs = [roundForm.startIndex];
        if (roundForm.endIndex !== null && roundForm.endIndex !== undefined) { idxs.push(roundForm.endIndex); }
        if (wantCoda) {
            idxs.push(roundForm.codaStartIndex);
            if (roundForm.codaEndIndex !== null && roundForm.codaEndIndex !== undefined) { idxs.push(roundForm.codaEndIndex); }
        }
        const resolved = await ensureAndResolveIds(idxs);
        if (!resolved.ok) {
            if (resolved.reason === 'unsupported') { inlineAlert('This installation cannot store rounds yet (the lyric-lines migration has not been run).'); }
            else { inlineAlert('This section has changes that are waiting for Save. Press Save first, then save the round.'); }
            return { ok: false };
        }
        const byIndex = {};
        idxs.forEach((idx, k) => { byIndex[idx] = resolved.ids[k]; });
        return {
            ok: true,
            startLineId: byIndex[roundForm.startIndex],
            endLineId: (roundForm.endIndex !== null && roundForm.endIndex !== undefined) ? byIndex[roundForm.endIndex] : null,
            codaStartLineId: wantCoda ? byIndex[roundForm.codaStartIndex] : null,
            codaEndLineId: (wantCoda && roundForm.codaEndIndex !== null && roundForm.codaEndIndex !== undefined) ? byIndex[roundForm.codaEndIndex] : null,
        };
    }

    async function onSaveRound() {
        const lineIds = await resolveRoundFormLineIds();
        if (!lineIds.ok) { return; }
        if (!lineIds.startLineId) { inlineAlert('Tick at least one line before saving a round.'); return; }
        const payload = {
            id: roundForm.editingId || undefined,
            kind: roundForm.kind,
            label: roundForm.label || null,
            startLineId: lineIds.startLineId,
            endLineId: lineIds.endLineId,
            timesThrough: roundForm.timesThrough,
            endingMode: roundForm.endingMode,
            codaStartLineId: lineIds.codaStartLineId,
            codaEndLineId: lineIds.codaEndLineId,
            voices: roundForm.voices.map((v) => ({ number: v.number, partId: v.partId || null, label: v.label || null, entryLines: v.entryLines })),
        };
        try {
            const res = await api.upsertRound(songId, payload);
            store.set('vocalParts', res.vocalParts);
            /* A typed name used only in a round joins Musicians too (#2606). */
            payload.voices.forEach((v) => queueSinger((res.vocalParts.parts || []).find((p) => p.id === v.partId)));
            roundForm = null;
            renderBody();
        } catch (err) { handleErr(err); }
    }

    /* ==================================================================
     *  PARTS LEGEND — song-wide (every component's panel renders the SAME
     *  list from the SAME store slice, kept in step by the subscription
     *  below), so a rename/delete here is visible everywhere instantly.
     * ================================================================== */
    function renderPartsLegend(host, data) {
        const details = document.createElement('details');
        details.className = 'mt-2';
        details.open = legendOpen;
        details.addEventListener('toggle', () => { legendOpen = details.open; });
        const summary = document.createElement('summary');
        summary.id = uid + '-manage';
        summary.className = 'small text-muted';
        summary.textContent = 'Manage parts (' + (data.parts || []).length + ')';
        details.appendChild(summary);
        if ((data.parts || []).length) {
            const everywhere = document.createElement('div');
            everywhere.className = 'small text-muted';
            everywhere.textContent = 'A change here applies everywhere the part is sung in this song.';
            details.appendChild(everywhere);
        }

        (data.parts || []).forEach((p) => { details.appendChild(buildPartRow(data, p)); });

        /* #2287 P8 — part definitions, removals, spans and rounds on a saved section are not held for Save. */
        details.appendChild(straightAwayNote('Changing or deleting a voice part, removing an assignment, and rounds happen straight away. Choosing a voice for lines that have not saved yet, and adding a new name to Musicians, wait for Save.'));
        host.appendChild(details);
    }

    /** Change one part. An error is shown under its own row. */
    function savePart(input, typed) {
        api.upsertVocalPart(songId, input).then((res) => {
            delete rowErrors[input.id];
            store.set('vocalParts', res.vocalParts);
            if (typed) { queueSinger(res.part); }
            else if ('musicianId' in input && singerQueue) { singerQueue.cancel(input.id); }
        }).catch((err) => {
            if (err && err.status === 400) { rowErrors[input.id] = err.message; renderBody(); return; }
            handleErr(err);
        });
    }

    function buildPartRow(data, p) {
        const row = document.createElement('div');
        row.className = 'v2-voice-legend-row d-flex flex-wrap align-items-end gap-2 mt-2';

        const roleSelect = buildRoleSelect(uid + '-mr' + p.id, p.kind);
        roleSelect.addEventListener('change', () => {
            const input = { id: p.id, kind: roleSelect.value || null };
            if (isGroup(p.kind)) { input.label = null; }   // "Group 2" was the old role's wording
            savePart(input, false);
        });

        const search = buildMusicianBox(uid + '-mm' + p.id, p.personName, p.musicianId);
        search.input.setAttribute('aria-label', 'Musician for ' + p.displayLabel);
        search.hidden.addEventListener('change', () => {
            if (!rendering && search.hidden.value) { savePart({ id: p.id, musicianId: Number(search.hidden.value) }, false); }
        });
        search.input.addEventListener('change', () => {
            if (rendering || search.hidden.value) { return; }   // a pick has already saved
            const name = search.input.value.trim();
            savePart({ id: p.id, singerName: name || null, musicianId: null }, !!name);
        });

        const labelInput = document.createElement('input');
        labelInput.type = 'text';
        labelInput.id = uid + '-ml' + p.id;
        labelInput.className = 'form-control form-control-sm';
        labelInput.style.maxWidth = '220px';
        labelInput.maxLength = 120;
        labelInput.value = p.label || '';
        labelInput.placeholder = p.displayLabel;
        labelInput.addEventListener('change', () => {
            if (!rendering) { savePart({ id: p.id, label: labelInput.value }, false); }
        });

        const lineCount = Object.values(data.lineAssignments || {}).reduce((n, rows) => n + rows.filter((a) => a.partId === p.id).length, 0);
        const delBtn = iconBtn('bi-trash', 'Delete ' + p.displayLabel, false, async () => {
            const msg = lineCount
                ? ('Delete ' + p.displayLabel + '? It is sung on ' + lineCount + ' line' + (lineCount === 1 ? '' : 's') + ' — those assignments will be removed too.')
                : ('Delete ' + p.displayLabel + '?');
            if (!(await confirmDialog({ body: msg, confirmLabel: 'Delete' }))) { return; }
            api.deleteVocalPart(songId, p.id).then((res) => {
                if (singerQueue) { singerQueue.cancel(p.id); }
                store.set('vocalParts', res.vocalParts);
                renderBody();
            }).catch(handleErr);
        }, { className: 'btn btn-sm btn-outline-danger' });
        delBtn.id = uid + '-md' + p.id;

        row.append(labelled('Role', roleSelect), search.wrap, labelled('Shown as', labelInput), delBtn);

        if (p.personName && !p.musicianId) {
            const note = document.createElement('div');
            note.className = 'w-100 small text-muted';
            note.textContent = 'Not in Musicians ';
            const find = smallBtn('Find in Musicians', () => {
                search.input.focus();
                search.input.dispatchEvent(new Event('input', { bubbles: true }));
            });
            find.id = uid + '-mf' + p.id;
            note.appendChild(find);
            row.appendChild(note);
        }
        if (rowErrors[p.id]) {
            const err = document.createElement('div');
            err.className = 'w-100 small text-danger';
            err.setAttribute('role', 'alert');
            err.textContent = rowErrors[p.id];
            row.appendChild(err);
        }
        return row;
    }

    /* ==================================================================
     *  PUBLIC CONTRACT
     * ================================================================== */
    const offStore = store.subscribe('vocalParts', () => { if (!box.hidden) { renderBody(); } });

    function refresh() {
        /* Called by structure-tab.js's lyrics-textarea `input` handler
           right after renderChordRows() — re-reads the CURRENT
           comp.lines/comp.lineIds (selection clamped inside renderBody()
           itself) so a line inserted/removed above a ticked one never
           leaves this panel pointing at a stale index. */
        if (!box.hidden) { renderBody(); }
    }

    function destroy() {
        offStore();
        rendering = true;
        detachSearchBoxes();
        if (offPendingSaveListener) { offPendingSaveListener(); offPendingSaveListener = null; }
        if (statusTimer) { clearTimeout(statusTimer); }
    }

    wrap.append(toggle, box, announcer);
    if (!box.hidden) { renderBody(); }
    return { el: wrap, refresh: refresh, destroy: destroy };
}
