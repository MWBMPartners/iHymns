/**
 * iHymns — v2 editor: draft-song.js (#2287, #2288, plan step P9)
 *
 * ELI5: pressing "New song" no longer puts anything in the database. It opens a
 * DRAFT: a song that exists only on screen (and as a private copy in this
 * browser) until the first time you press Save. Walk away from it and nothing
 * was ever created. This file holds the draft itself, the little form the person
 * fills in while it is a draft, and the plain rules around it.
 *
 * DETAILED:
 *   - A draft is `{ v, id: 'draft:<uuid>', songbook, number, title, altTitles[],
 *     components[] }`. `components` use the same shape the wizard always seeded
 *     (`type, number, sortOrder, lines[], chords:null, language:null`), so the one
 *     server write path (`create_song_from_draft` -> `ed2_applySongSnapshot` ->
 *     `lyricLinesWriteComponents`, rule #25) takes them unchanged.
 *   - `draftIsDirty()` says whether there is anything worth asking about: a title
 *     that is not the placeholder, an alternative title, or any typed lyric. A
 *     draft that was only opened (songbook, maybe a number) is thrown away
 *     silently when the person goes elsewhere.
 *   - `draftToRequest()` builds the `create_song_from_draft` body. The server
 *     decides the id, the songbook check and the number check; this file never
 *     guesses them.
 *   - `mountDraftPanel()` draws the draft into the Structure and Metadata panes.
 *     It makes NO server call; every edit just changes the draft and calls
 *     `onChange` so the shell can draw "Unsaved changes" and keep the private copy.
 *   - Every other tab gets a "Save the song first" note (`mountDraftPlaceholders`).
 *
 * Nothing here writes to the database. The only write is the shell's Save.
 *
 * @see docs/plans/editor-safety-and-timezones-2286.md  sections 5 (new-song draft), 7 (R13)
 * @see docs/decisions/025-editor-safety-and-save-feedback.md  item 3
 * @see ../api2.php  create_song_from_draft
 */

import { languagePickerBox } from './language-picker-box.js';

export const DRAFT_ID_PREFIX = 'draft:';
export const DRAFT_STORE_VERSION = 1;
/** The title the server uses when none is given; a draft still showing it counts as "no title typed". */
export const PLACEHOLDER_TITLE = 'New Song';

function uuid() {
    try {
        if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') { return crypto.randomUUID(); }
    } catch (_e) { /* fall through */ }
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
        const r = Math.floor(Math.random() * 16);
        return (c === 'x' ? r : ((r & 0x3) | 0x8)).toString(16);
    });
}

/** The key part used for the private copy: `new:<uuid>` (plan section 2.3). */
export function draftRecordKey(draft) { return 'new:' + String(draft.id).slice(DRAFT_ID_PREFIX.length); }
export function isDraftId(id) { return typeof id === 'string' && id.startsWith(DRAFT_ID_PREFIX); }

function cleanSections(list) {
    const out = [];
    (Array.isArray(list) ? list : []).forEach((c) => {
        if (!c || typeof c !== 'object') { return; }
        const lines = Array.isArray(c.lines) ? c.lines.map((l) => String(l == null ? '' : l)) : [''];
        out.push({
            type: String(c.type || 'verse').slice(0, 20),
            number: Math.max(0, parseInt(c.number, 10) || 0),
            sortOrder: out.length,
            lines: lines.length ? lines : [''],
            chords: null,
            language: null,
        });
    });
    return out;
}

/** Build a fresh draft from whatever the opener knows (all parts optional). */
export function makeDraft(seed = {}) {
    const num = parseInt(seed.number, 10);
    return {
        v: DRAFT_STORE_VERSION,
        id: DRAFT_ID_PREFIX + uuid(),
        songbook: String(seed.songbook || ''),
        number: Number.isFinite(num) && num > 0 ? num : null,
        title: String(seed.title || ''),
        altTitles: Array.isArray(seed.altTitles) ? seed.altTitles.map((t) => String(t)).filter((t) => t.trim() !== '') : [],
        titleAsTyped: seed.titleAsTyped === true,   // #2544 "keep my capitals exactly as typed"
        language: typeof seed.language === 'string' ? seed.language : '',   // BCP 47; decides how the title is saved
        components: cleanSections(seed.components),
    };
}

/** A draft read back from this browser's storage, or null when it is not one of ours. */
export function normaliseStoredDraft(value) {
    if (!value || typeof value !== 'object' || value.v !== DRAFT_STORE_VERSION || !isDraftId(value.id)) { return null; }
    const d = makeDraft(value);
    d.id = value.id;
    return d;
}

/** Is there anything typed that would be lost? */
export function draftIsDirty(draft) {
    if (!draft) { return false; }
    const t = String(draft.title || '').trim();
    if (t !== '' && t !== PLACEHOLDER_TITLE) { return true; }
    if ((draft.altTitles || []).some((a) => String(a).trim() !== '')) { return true; }
    return (draft.components || []).some((c) => (c.lines || []).some((l) => String(l).trim() !== ''));
}

/** The words shown for a draft in the song list. */
export function draftListTitle(draft) {
    const t = String(draft.title || '').trim();
    return t !== '' ? t : PLACEHOLDER_TITLE;
}

/** The `create_song_from_draft` request body for this draft. */
export function draftToRequest(draft) {
    return {
        songbook: draft.songbook,
        title: String(draft.title || '').trim(),
        number: draft.number,
        altTitles: (draft.altTitles || []).map((t) => String(t).trim()).filter((t) => t !== ''),
        snapshot: { song: draft.language ? { Language: draft.language } : {}, components: cleanSections(draft.components) },
        ...(draft.titleAsTyped === true ? { titleAsTyped: true } : {}),
    };
}

/** Plain words for a refused first Save; branches on status + reason, never the server's sentence (rule #35). */
export function draftSaveProblem(err, draft) {
    const status = err && err.status;
    const reason = err && err.reason;
    if (status === 409 && reason === 'number_taken') {
        return { field: 'number', text: 'Song ' + draft.number + ' already exists in ' + draft.songbook + ' (it may have just been created). Pick a different number, or leave it empty. Your draft is still here.' };
    }
    if (status === 409 && reason === 'not_migrated') {
        return { field: null, text: 'This server cannot save part of this draft yet (a database update is needed). Remove the alternative titles, or ask an admin to run the pending updates. Your draft is still here.' };
    }
    if (status === 422 && reason === 'number_invalid') { return { field: 'number', text: 'The song number must be a whole number of 1 or more.' }; }
    if (status === 400 && (reason === 'songbook_required' || reason === 'songbook_not_found')) { return { field: 'songbook', text: 'Choose a songbook that exists.' }; }
    if (status === 403) { return { field: null, text: 'You do not have permission to create songs.' }; }
    return { field: null, text: 'Could not save the new song: ' + ((err && err.message) || 'unknown error') + ' Your draft is still here.' };
}

/* ------------------------------------------------------------------ UI */

function el(tag, cls, text) {
    const e = document.createElement(tag);
    if (cls) { e.className = cls; }
    if (text != null) { e.textContent = text; }
    return e;
}

const NEEDS_A_SAVED_SONG = {
    'v2-credits': 'credits',
    'v2-links': 'links',
    'v2-counterparts': null,
    'v2-translations': 'translation links',
    'v2-tags': 'tags',
    'v2-media': 'recordings and sheet music',
    'v2-preview': 'the preview',
    'v2-revisions': 'the revision history',
    'v2-arrangement': null,
};

/** Put the "Save the song first" note in every pane the draft does not cover. Returns a function that removes them. */
export function mountDraftPlaceholders(byId) {
    const made = [];
    Object.keys(NEEDS_A_SAVED_SONG).forEach((id) => {
        const host = byId(id);
        const what = NEEDS_A_SAVED_SONG[id];
        if (!host || what === null) { return; }
        host.innerHTML = '';
        const note = el('div', 'alert alert-secondary small mb-0', 'Save the song first to use this. Once it is saved you can add ' + what + ' here.');
        note.setAttribute('data-draft-placeholder', '1');
        host.appendChild(note);
        made.push(host);
    });
    return function removePlaceholders() { made.forEach((h) => { h.innerHTML = ''; }); };
}

/**
 * Draw the draft into the two panes it covers.
 *
 * @param {object} p  { structure: HTMLElement, metadata: HTMLElement }
 * @param {object} ctx { draft, getSongbooks, whenSongbooksReady, findByBookAndNumber, bootLanguagePicker, onChange, onDiscard }
 * @returns {{teardown: Function, showProblem: Function, refresh: Function}}
 */
export function mountDraftPanel(p, ctx) {
    const draft = ctx.draft;
    const changed = () => { try { ctx.onChange(); } catch (_e) { /* a status label must never break typing */ } };
    const uid = 'dr' + Math.floor(Math.random() * 1e6);

    /* ---- Metadata pane: songbook, number, title, other titles ---- */
    const meta = p.metadata;
    meta.innerHTML = '';
    const note = el('div', 'alert alert-info small d-flex flex-wrap gap-2 align-items-center');
    note.setAttribute('role', 'note');
    note.appendChild(el('span', 'me-auto', 'This is a new song that has not been saved yet. Nothing is in the database until you press Save.'));
    const discardBtn = el('button', 'btn btn-sm btn-outline-danger', 'Discard this draft');
    discardBtn.type = 'button';
    discardBtn.addEventListener('click', () => { if (ctx.onDiscard) { ctx.onDiscard(); } });
    note.appendChild(discardBtn);
    meta.appendChild(note);

    const problem = el('div', 'alert alert-danger small d-none');
    problem.setAttribute('role', 'alert');
    meta.appendChild(problem);

    const row1 = el('div', 'row g-2 mb-2');
    const colBook = el('div', 'col-md-5');
    const lblBook = el('label', 'form-label small mb-1', 'Songbook');
    lblBook.htmlFor = uid + '-book';
    const selBook = el('select', 'form-select form-select-sm');
    selBook.id = uid + '-book';
    colBook.append(lblBook, selBook);
    const colNum = el('div', 'col-md-3');
    const lblNum = el('label', 'form-label small mb-1', 'Number (optional)');
    lblNum.htmlFor = uid + '-num';
    const inNum = el('input', 'form-control form-control-sm');
    inNum.type = 'number'; inNum.min = '1'; inNum.step = '1'; inNum.id = uid + '-num';
    inNum.value = draft.number == null ? '' : String(draft.number);
    const numHint = el('div', 'form-text small');
    numHint.setAttribute('aria-live', 'polite');
    colNum.append(lblNum, inNum, numHint);
    row1.append(colBook, colNum);
    meta.appendChild(row1);

    const rowT = el('div', 'mb-2');
    const lblT = el('label', 'form-label small mb-1', 'Title');
    lblT.htmlFor = uid + '-title';
    const inTitle = el('input', 'form-control form-control-sm');
    inTitle.type = 'text'; inTitle.id = uid + '-title'; inTitle.maxLength = 500; inTitle.placeholder = 'Song title';
    inTitle.value = draft.title;
    rowT.append(lblT, inTitle);
    rowT.appendChild(el('div', 'form-text small', 'The title is saved in Title Case.'));
    /* #2544 — the tick is offered only where the site can store it. */
    if (window._iHymnsTitleAsTypedReady) {
        const keepRow = el('div', 'form-check mt-1');
        const keep = el('input', 'form-check-input');
        keep.type = 'checkbox'; keep.id = uid + '-title-keep'; keep.checked = draft.titleAsTyped === true;
        const keepLabel = el('label', 'form-check-label small', 'Keep my capitals exactly as typed');
        keepLabel.htmlFor = keep.id;
        keep.addEventListener('change', () => { draft.titleAsTyped = keep.checked; changed(); });
        keepRow.append(keep, keepLabel);
        rowT.appendChild(keepRow);
    }
    meta.appendChild(rowT);

    const rowA = el('div', 'mb-2');
    const lblA = el('label', 'form-label small mb-1', 'Also known as (optional)');
    lblA.htmlFor = uid + '-alt';
    const altLine = el('div', 'd-flex gap-2');
    const inAlt = el('input', 'form-control form-control-sm');
    inAlt.type = 'text'; inAlt.id = uid + '-alt'; inAlt.maxLength = 255; inAlt.placeholder = 'Another title this song is known by';
    const addAlt = el('button', 'btn btn-sm btn-outline-secondary text-nowrap', 'Add');
    addAlt.type = 'button';
    altLine.append(inAlt, addAlt);
    const altList = el('ul', 'list-unstyled d-flex flex-wrap gap-1 mt-2 mb-0');
    rowA.append(lblA, altLine, altList);
    meta.appendChild(rowA);

    /* The song's language (#2544): it decides how the title is saved, so it can be chosen before the first Save. */
    const rowL = el('div', 'mb-2');
    const lblL = el('label', 'form-label small mb-1', 'Language (optional)');
    lblL.htmlFor = uid + '-lang';
    const langBox = languagePickerBox('ed2-draft', uid + '-lang', draft.language);
    rowL.append(lblL, langBox);
    rowL.appendChild(el('div', 'form-text small', 'German, Turkish and Azerbaijani titles are saved as typed.'));
    meta.appendChild(rowL);
    if (ctx.bootLanguagePicker) { ctx.bootLanguagePicker(langBox); }
    /* The picker fills its hidden output itself, after a moment; an empty output only
       means "no language" once the person has typed in one of the boxes. */
    let langTyped = false;
    const readLanguage = () => {
        const tag = langBox.querySelector('.ietf-tag-output').value;
        const next = tag === 'und' ? '' : tag;
        if (next === draft.language || (next === '' && !langTyped)) { return; }
        draft.language = next;
        changed();
    };
    langBox.addEventListener('input', () => { langTyped = true; readLanguage(); });
    langBox.addEventListener('focusout', readLanguage);
    meta.appendChild(el('p', 'form-text small', 'Tunes, publishers and works are added after the song is saved, on the Metadata tab.'));

    function fillBooks() {
        const books = ctx.getSongbooks ? ctx.getSongbooks() : [];
        selBook.innerHTML = '';
        const list = books.slice();
        /* An address or older draft may say "MISC" where the book is "Misc": use the book's own spelling. */
        const same = list.find((b) => String(b.abbr).toUpperCase() === String(draft.songbook).toUpperCase());
        if (same) { draft.songbook = same.abbr; }
        if (draft.songbook && !list.some((b) => b.abbr === draft.songbook)) { list.unshift({ abbr: draft.songbook, name: draft.songbook }); }
        list.forEach((b) => {
            const o = document.createElement('option');
            o.value = b.abbr;
            o.textContent = b.name === b.abbr ? b.abbr : b.name + ' (' + b.abbr + ')';
            selBook.appendChild(o);
        });
        if (draft.songbook) { selBook.value = draft.songbook; }
        else if (selBook.options.length) { draft.songbook = selBook.value; }
    }
    fillBooks();
    if (ctx.whenSongbooksReady) { ctx.whenSongbooksReady().then(() => { if (meta.isConnected) { fillBooks(); } }).catch(() => {}); }

    function updateNumHint() {
        numHint.textContent = '';
        numHint.className = 'form-text small';
        if (draft.number == null || !ctx.findByBookAndNumber) { return; }
        const hit = ctx.findByBookAndNumber(draft.songbook, draft.number);
        if (hit) {
            numHint.textContent = 'Song ' + draft.number + ' already exists in ' + draft.songbook + ' (' + hit + '). Saving will be refused unless you pick another number.';
            numHint.className = 'form-text small text-danger';
        }
    }
    updateNumHint();

    function drawAlts() {
        altList.innerHTML = '';
        draft.altTitles.forEach((t, i) => {
            const li = el('li', 'badge text-bg-light border d-inline-flex align-items-center gap-1');
            li.appendChild(el('span', null, t));
            const rm = el('button', 'btn-close btn-sm');
            rm.type = 'button';
            rm.setAttribute('aria-label', 'Remove ' + t);
            rm.addEventListener('click', () => { draft.altTitles.splice(i, 1); drawAlts(); changed(); });
            li.appendChild(rm);
            altList.appendChild(li);
        });
    }
    drawAlts();

    selBook.addEventListener('change', () => { draft.songbook = selBook.value; updateNumHint(); changed(); });
    inNum.addEventListener('input', () => {
        const n = parseInt(inNum.value, 10);
        draft.number = Number.isFinite(n) && n > 0 ? n : null;
        updateNumHint(); changed();
    });
    inTitle.addEventListener('input', () => { draft.title = inTitle.value; changed(); });
    function commitAlt() {
        const v = inAlt.value.trim();
        if (v === '' || draft.altTitles.includes(v) || draft.altTitles.length >= 20) { inAlt.value = ''; return; }
        draft.altTitles.push(v); inAlt.value = ''; drawAlts(); changed();
    }
    addAlt.addEventListener('click', commitAlt);
    inAlt.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); commitAlt(); } });

    /* ---- Structure pane: the starting sections, with a box for the words of each ---- */
    const st = p.structure;
    st.innerHTML = '';
    const stHead = el('div', 'd-flex flex-wrap gap-2 align-items-center mb-2');
    stHead.appendChild(el('span', 'me-auto small text-body-secondary', 'Sections of the new song (one line of the song per line of text). Chords, voices and enrichment come after the first Save.'));
    const typeSel = el('select', 'form-select form-select-sm w-auto');
    typeSel.setAttribute('aria-label', 'Type of section to add');
    const types = (typeof window !== 'undefined' && Array.isArray(window._iHymnsSongPartTypes) && window._iHymnsSongPartTypes.length)
        ? window._iHymnsSongPartTypes
        : [{ slug: 'verse', name: 'Verse' }, { slug: 'chorus', name: 'Chorus' }, { slug: 'bridge', name: 'Bridge' }];
    types.forEach((t) => { const o = document.createElement('option'); o.value = t.slug; o.textContent = t.name || t.slug; typeSel.appendChild(o); });
    const addSec = el('button', 'btn btn-sm btn-outline-primary', 'Add section');
    addSec.type = 'button';
    stHead.append(typeSel, addSec);
    const secList = el('div', 'd-flex flex-column gap-2');
    st.append(stHead, secList);

    function sectionLabel(c) {
        /* Custom-first like every other section heading (rule #45); a draft section has no label today. */
        if (c.label && String(c.label).trim()) { return String(c.label).trim(); }
        const base = c.type.charAt(0).toUpperCase() + c.type.slice(1);
        return c.number ? base + ' ' + c.number : base;
    }
    function drawSections() {
        secList.innerHTML = '';
        if (!draft.components.length) { secList.appendChild(el('p', 'text-muted small mb-0', 'No sections yet. Add one above, or save the song first and add them on this tab afterwards.')); return; }
        draft.components.forEach((c, i) => {
            const card = el('div', 'border rounded p-2');
            const head = el('div', 'd-flex align-items-center gap-2 mb-1');
            head.appendChild(el('strong', 'small me-auto', sectionLabel(c)));
            const rm = el('button', 'btn btn-sm btn-outline-secondary py-0', 'Remove');
            rm.type = 'button';
            rm.addEventListener('click', () => { draft.components.splice(i, 1); draft.components.forEach((x, k) => { x.sortOrder = k; }); drawSections(); changed(); });
            head.appendChild(rm);
            const ta = el('textarea', 'form-control form-control-sm');
            ta.rows = Math.max(3, c.lines.length + 1);
            ta.setAttribute('aria-label', 'Words of ' + sectionLabel(c));
            ta.value = c.lines.join('\n');
            ta.addEventListener('input', () => { c.lines = ta.value.split('\n'); changed(); });
            card.append(head, ta);
            secList.appendChild(card);
        });
    }
    drawSections();
    addSec.addEventListener('click', () => {
        const type = typeSel.value || 'verse';
        const number = type === 'verse' ? draft.components.filter((c) => c.type === 'verse').length + 1 : 0;
        draft.components.push({ type, number, sortOrder: draft.components.length, lines: [''], chords: null, language: null });
        drawSections(); changed();
    });

    return {
        teardown() { meta.innerHTML = ''; st.innerHTML = ''; },
        /** Show a refused Save in words, and put the cursor on the field to fix. */
        showProblem(text, field) {
            problem.textContent = text || '';
            problem.classList.toggle('d-none', !text);
            const target = field === 'number' ? inNum : (field === 'songbook' ? selBook : null);
            if (target) { try { target.focus(); } catch (_e) { /* ignore */ } }
        },
        refresh() { updateNumHint(); },
    };
}
