/**
 * iHymns — reviewing the songs read from a book (/manage/book-import, #1766 step 5a)
 *
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: the list of songs read from one book (`?source=ID&show=`), and one song
 * (`&item=ID`) with the picture of its page beside the words. A person edits and saves, then
 * accepts it, turns it down, sets it aside or says we have it already. Nothing is ever accepted
 * without a press for that one song (D-034).
 *
 * DETAILED: all data comes from /api (the `admin_import_*` actions) and pictures from
 * /manage/import-file. Every value goes on the page as TEXT, never HTML. Edits wait for Save;
 * leaving with unsaved ones asks first, and a copy is kept on this device only (rule #58).
 * What a reply means is decided from its status and `reason` (book-review-state.js).
 * Plan: docs/plans/book-import-screens-1766.md section 6.4.
 */

import { apiFetch } from '../utils/api-client.js';
import { announce } from '../utils/announce.js';
import { timeElement } from '../utils/datetime.js';
import { confirmDialog } from '../utils/confirm-dialog.js';
import { bootIetfLanguagePicker } from './ietf-language-picker.js';
import { writeDraft, readDraft, removeDraft } from './local-draft.js';
import {
    flagSentence, STATE_LABELS, LIST_SHOWS, SECTION_TYPES, canDecide, canReopen, linesOf, hasPerLine,
    nameRows, buildDraft, pageLabel, afterAnswer, reviewMessage, sectionName, suggestPairs,
} from './book-review-state.js';

const root = document.getElementById('book-import');
const statusBox = document.getElementById('bi-status');
const byId = (id) => document.getElementById(id);
const DRAFT_SCOPE = 'import-item';

const state = {
    source: Number(root.dataset.source),
    item: Number(root.dataset.item),
    show: root.dataset.show || 'waiting',
    view: null,
    version: 0,
    baseline: '',       // the song as last saved, to tell whether anything changed
    sections: [],       // {source, type, number, text, box}
    writers: [],
    tunes: [],
    picks: [],          // {row, select}: which section of the song we have each one replaces
    page: 0,
    zoom: false,
    busy: false,
    tracked: false,
    timer: 0,
};

/* ------------------------------------------------------------------ small helpers */

function el(tag, props = {}, ...children) {
    const node = document.createElement(tag);
    for (const [key, value] of Object.entries(props)) {
        if (value === null || value === undefined || value === false) continue;
        if (key.startsWith('aria-') || key.startsWith('data-') || key === 'for' || key === 'scope') node.setAttribute(key, value);
        else node[key] = value;
    }
    node.append(...children.filter((c) => c !== null && c !== undefined && c !== false && c !== ''));
    return node;
}

const button = (label, className, onClick) => {
    const b = el('button', { type: 'button', className: 'btn btn-sm ' + className }, label);
    b.addEventListener('click', onClick);
    return b;
};

function say(text) {
    statusBox.textContent = text;
    statusBox.hidden = text === '';
    if (text !== '') announce(text);
}

async function call(url, init) {
    try {
        const r = await apiFetch(url, { credentials: 'same-origin', ...init });
        let data = null;
        try { data = await r.json(); } catch (_e) { data = null; }
        return { status: r.status, data };
    } catch (_e) {
        return { status: 0, data: null };
    }
}

const get = (action, query = {}) => call('/api?' + new URLSearchParams({ action, ...query }), {});
const post = (action, body) => call('/api?action=' + action, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    body: JSON.stringify(body),
});

/** One press at a time. */
async function once(work) {
    if (state.busy) return;
    state.busy = true;
    try { await work(); } finally { state.busy = false; }
}

const storage = () => { try { return window.localStorage; } catch (_e) { return null; } };
const userId = () => {
    try { return parseInt(JSON.parse(document.getElementById('ihymns-save-policy')?.textContent || '{}').userId, 10) || 0; } catch (_e) { return 0; }
};

const listAddress = (show) => `/manage/book-import?source=${state.source}&show=${show}`;
const itemAddress = (id) => `/manage/book-import?source=${state.source}&item=${id}`;
const songLink = (songId, text) => el('a', { href: '/manage/editor/?song=' + encodeURIComponent(songId), target: '_blank', rel: 'noopener' }, text);
const earlyWarning = () => el('p', { className: 'alert alert-danger', role: 'alert' },
    'This songbook was switched on before the import was finished. Songs cannot be accepted until it is switched off again.');

/* ------------------------------------------------------------------ the list */

async function showList(after) {
    const r = await get('admin_import_items', { source: String(state.source), show: state.show, after: String(after || 0) });
    if (r.status !== 200) { say(reviewMessage(r)); return; }
    const box = byId('br-list');
    const { items, next, counts, songbook, source, switchedOnEarly } = r.data;
    if (!after) {
        const total = (show) => (show === 'all' || show === 'look' ? '' : ` (${counts[show] || 0})`);
        box.replaceChildren(
            el('h2', { className: 'h5' }, source.title || 'Untitled book'),
            el('p', { className: 'small' }, songbook ? `Songbook: ${songbook.name} (${songbook.abbr}).` : 'No songbook chosen yet.'),
            switchedOnEarly ? earlyWarning() : null,
            el('nav', { 'aria-label': 'Which songs to show', className: 'd-flex flex-wrap gap-2 mb-2' },
                ...LIST_SHOWS.map(([show, label]) => el('a', {
                    href: listAddress(show), className: 'btn btn-sm ' + (show === state.show ? 'btn-primary' : 'btn-outline-secondary'),
                    'aria-current': show === state.show ? 'page' : null,
                }, label + total(show)))),
            items.length === 0 ? el('p', {}, 'There are no songs in this list.') : null,
            el('ul', { className: 'list-group mb-2', id: 'br-items' }));
    }
    byId('br-more')?.remove();
    byId('br-items').append(...items.map((i) => el('li', { className: 'list-group-item' },
        el('a', { href: itemAddress(i.itemId), className: 'fw-semibold' }, [i.number ?? i.printedNumber, i.title || 'No title'].filter((v) => v !== null).join('. ')),
        el('div', { className: 'small' }, i.firstLine),
        el('div', { className: 'small text-secondary' }, [
            STATE_LABELS[i.state] || i.state,
            i.pageStart ? 'page ' + i.pageStart : '',
            ...i.flags.map(flagSentence),
        ].filter(Boolean).join(' · ')))));
    if (next) {
        const more = button('More songs', 'btn-outline-secondary', () => once(() => showList(next)));
        more.id = 'br-more';
        box.append(more);
    }
}

/* ------------------------------------------------------------------ one song: what is typed */

function formNow() {
    return {
        title: byId('br-title').value,
        number: byId('br-number').value,
        language: document.querySelector('#br-language .ietf-tag-output').value,
        sections: state.sections.map((s) => ({ source: s.source, type: s.type.value, number: s.number.value, text: s.text.value })),
        writers: state.writers.map((w) => ({ name: w.input.value, confirmed: w.tick.checked })),
        tunes: state.tunes.map((w) => ({ name: w.input.value, confirmed: w.tick.checked })),
    };
}

const draftNow = () => buildDraft(state.view.item.draft, formNow());
const isDirty = () => !!state.view && canDecide(state.view.item.state) && state.sections !== null
    && JSON.stringify(draftNow()) !== state.baseline;

/* The reason for turning a song down and the section choices are not part of the draft, so Save
   does not keep them. They are warned about as a second source (#2561). `row.pairBase` is what a
   choice showed before the person first changed it. */
const noteTyped = () => (byId('br-note')?.value.trim() || '') !== '';
const pairsChanged = () => state.picks.some((p) => p.row.pairBase !== undefined
    && state.sections.includes(p.row) && p.select.value !== p.row.pairBase);
const extrasDirty = () => !!state.view && canDecide(state.view.item.state) && (noteTyped() || pairsChanged());
const keepPairs = () => { for (const p of state.picks) { delete p.row.pairBase; p.select.dataset.was = p.select.value; } };
const dropExtras = () => { const note = byId('br-note'); if (note) note.value = ''; keepPairs(); };

function discardExtras() {
    for (const p of state.picks) if (p.row.pairBase !== undefined) p.select.value = p.row.pairBase;
    dropExtras();
}

function forgetDeviceDraft() {
    window.clearTimeout(state.timer);
    if (storage()) removeDraft(storage(), userId(), DRAFT_SCOPE, state.item);
}

function keepDeviceDraft() {
    if (!storage() || !userId() || !state.view) return;
    writeDraft(storage(), userId(), DRAFT_SCOPE, state.item, {
        page: itemAddress(state.item),
        entries: [{ key: 'draft', base: state.baseline, value: JSON.stringify(draftNow()) }],
    });
}

function changed() {
    track();
    byId('br-accept').textContent = isDirty() ? 'Save and accept' : 'Accept as a new song';
    window.clearTimeout(state.timer);
    state.timer = window.setTimeout(keepDeviceDraft, 1000);
}

/* ------------------------------------------------------------------ one song: the screen */

function sectionRow(source, readOnly) {
    const n = state.sections.length + 1;
    const locked = readOnly || (source !== null && hasPerLine(source));
    const typeValue = source?.type || 'verse';
    const types = SECTION_TYPES.includes(typeValue) ? SECTION_TYPES : [typeValue, ...SECTION_TYPES];
    const type = el('select', { className: 'form-select form-select-sm', id: `br-type-${n}`, disabled: readOnly },
        ...types.map((t) => el('option', { value: t }, t)));
    type.value = typeValue;
    const number = el('input', { type: 'number', min: 0, className: 'form-control form-control-sm', id: `br-num-${n}`,
        value: String(source?.number ?? 0), disabled: readOnly });
    const text = el('textarea', { className: 'form-control br-words', id: `br-words-${n}`, readOnly: locked, spellcheck: true });
    text.value = (source?.lines || []).join('\n');
    text.rows = Math.max(3, (source?.lines || []).length + 1);
    const row = { source, type, number, text };
    row.box = el('fieldset', { className: 'mb-3 br-section' },
        el('legend', { className: 'visually-hidden' }, `Section ${n}`),
        el('div', { className: 'd-flex flex-wrap gap-2 align-items-end mb-1' },
            el('label', { className: 'form-label small mb-0', for: `br-type-${n}` }, 'Kind'), type,
            el('label', { className: 'form-label small mb-0', for: `br-num-${n}` }, 'Number'), number,
            readOnly ? null : button('Remove this section', 'btn-outline-danger', () => {
                state.sections = state.sections.filter((s) => s !== row);
                row.box.remove();
                changed();
            })),
        el('label', { className: 'visually-hidden', for: `br-words-${n}` }, `Words of section ${n}`), text,
        !readOnly && locked ? el('p', { className: 'small' }, 'These lines have chords or notes. Change them in the song editor after accepting.') : null);
    state.sections.push(row);
    return row.box;
}

/** A name read from the page, in the shared search box, saved only when ticked. */
function nameRow(kind, row, readOnly, list) {
    const n = list.length + 1;
    const id = `br-${kind}-${n}`;
    const input = el('input', { type: 'text', className: 'form-control form-control-sm', id, value: row.name, maxLength: kind === 'tune' ? 120 : 255, disabled: readOnly });
    const hidden = el('input', { type: 'hidden' });
    const tick = el('input', { type: 'checkbox', className: 'form-check-input', id: id + '-ok', checked: row.confirmed, disabled: readOnly });
    list.push({ input, tick });
    const node = el('div', { className: 'mb-2' },
        el('label', { className: 'form-label small mb-0', for: id }, kind === 'tune' ? 'Tune' : 'Writer'),
        input, hidden,
        el('div', { className: 'form-check' }, tick, el('label', { className: 'form-check-label small', for: id + '-ok' }, 'This name is right')));
    const search = kind === 'tune'
        ? { action: 'tune_search', noun: { singular: 'tune', plural: 'tunes' } }
        : { action: 'credit_search', noun: { singular: 'name', plural: 'names' } };
    if (!readOnly && window.iHymnsPlaceSearch) {
        /* After the row is on the page: the search box places its list beside the input. */
        queueMicrotask(() => window.iHymnsPlaceSearch.attach(input, {
            hiddenIdInput: hidden, minChars: 2, pickMode: 'value', noun: search.noun,
            searchUrl: (q) => `/manage/editor/api2?action=${search.action}&q=${encodeURIComponent(q)}&limit=10`,
            parseResults: (d) => (d.suggestions || []).map((s) => ({ id: s.name, display_name: s.name, hint: s.usage ? `${s.usage} used` : '' })),
            onSelect: (c) => { input.value = c.display_name; changed(); },
        }));
    }
    return node;
}

function namesPanel(draft, hints, readOnly) {
    state.writers = [];
    state.tunes = [];
    const writers = nameRows(draft.credits?.writers, hints.writers);
    const tunes = nameRows(draft.tune ? [draft.tune] : [], hints.tunes);
    if (readOnly && writers.length === 0 && tunes.length === 0) return null;
    const writerBox = el('div', {}, ...writers.map((w) => nameRow('writer', w, readOnly, state.writers)));
    const tuneBox = el('div', {}, ...tunes.slice(0, 1).map((w) => nameRow('tune', w, readOnly, state.tunes)));
    return el('section', { className: 'mb-3', 'aria-label': 'Names read from the page' },
        el('h3', { className: 'h6' }, 'Names read from the page'), writerBox, tuneBox,
        readOnly ? null : button('Add a writer', 'btn-outline-secondary me-2', () => writerBox.append(nameRow('writer', { name: '', confirmed: false }, false, state.writers))),
        readOnly || state.tunes.length > 0 ? null : button('Add the tune', 'btn-outline-secondary', (e) => {
            tuneBox.append(nameRow('tune', { name: '', confirmed: false }, false, state.tunes));
            e.target.remove();
        }));
}

function leftOutPanel(lines, readOnly) {
    if (lines.length === 0) return null;
    const target = el('select', { className: 'form-select form-select-sm w-auto d-inline-block', id: 'br-put-into' });
    const fill = () => {
        const picked = target.value;
        target.replaceChildren(...state.sections.map((s, i) => (s.text.readOnly ? null
            : el('option', { value: String(i) }, `Section ${i + 1} (${s.type.value} ${s.number.value})`))).filter(Boolean));
        if (picked !== '') target.value = picked;
    };
    fill();
    target.addEventListener('focus', fill);
    return el('section', { className: 'mb-3' },
        el('h3', { className: 'h6' }, 'Left out of the words'),
        readOnly ? null : el('div', { className: 'small mb-1' }, el('label', { for: 'br-put-into' }, 'Put back into '), ' ', target),
        el('ul', { className: 'list-unstyled' }, ...lines.map((line) => el('li', { className: 'mb-1' },
            el('span', { className: 'me-2' }, line),
            readOnly ? null : button('Put back', 'btn-outline-secondary', (e) => {
                const section = state.sections[Number(target.value)] || state.sections.find((s) => !s.text.readOnly);
                if (!section) { say('Add a section first.'); return; }
                section.text.value = [...linesOf(section.text.value), line].join('\n');
                section.text.rows += 1;
                e.target.disabled = true;
                changed();
                say('Put back at the end of the section.');
            })))));
}

/** Select a doubtful word in the words boxes. */
function selectWord(word) {
    for (const fold of [(s) => s, (s) => s.toLowerCase()]) {
        for (const box of [...state.sections.map((s) => s.text), byId('br-title')]) {
            const at = fold(box.value).indexOf(fold(word));
            if (at < 0) continue;
            box.focus();
            box.setSelectionRange(at, at + word.length);
            return;
        }
    }
    say(`"${word}" is no longer in the words.`);
}

async function showPage() {
    const { pages, item } = state.view;
    const box = byId('br-pages');
    if (pages.length === 0) { box.replaceChildren(el('p', {}, 'This scan does not say which page this song is on, so no picture can be shown.')); return; }
    const page = pages[state.page];
    const frame = el('div', { className: 'br-picture-frame' });
    const holder = el('div', { className: 'br-scroll' + (state.zoom ? ' br-zoomed' : '') }, frame);
    const words = [...new Set(item.doubtful || [])];
    box.replaceChildren(
        el('div', { className: 'd-flex flex-wrap gap-2 align-items-center mb-1' },
            el('span', { className: 'fw-semibold' }, pageLabel(page.page, item.pageStart, item.pageEnd)),
            state.page > 0 ? button('Previous page', 'btn-outline-secondary', () => { state.page -= 1; showPage(); }) : null,
            state.page < pages.length - 1 ? button('Next page', 'btn-outline-secondary', () => { state.page += 1; showPage(); }) : null,
            button(state.zoom ? 'Zoom out' : 'Zoom in', 'btn-outline-secondary', () => { state.zoom = !state.zoom; showPage(); })),
        holder,
        item.doubtful === null ? el('p', { className: 'small' }, 'This scan does not say which words it was unsure of.') : null,
        words.length > 0 ? el('div', { className: 'mt-2' },
            el('span', { className: 'small me-2' }, 'Words the scan was unsure of:'),
            ...words.map((w) => button(w, 'btn-outline-warning me-1 mb-1 br-doubt', () => selectWord(w)))) : null);

    if (page.fileId === null && page.canFetch) {
        frame.append(el('p', { className: 'small' }, 'Fetching the picture.'));
        const r = await post('admin_import_page_picture', { sourceId: state.source, page: page.page });
        if (r.status === 200) page.fileId = r.data.fileId;
        else { frame.replaceChildren(el('p', { className: 'small' }, reviewMessage(r))); return; }
        if (state.view.pages[state.page] !== page || !frame.isConnected) return;   /* moved on meanwhile */
    }
    if (page.fileId === null) { frame.replaceChildren(el('p', { className: 'small' }, 'There is no picture of this page.')); return; }
    /* The stored file can have gone from the disk: ask for it once more, past the browser's copy. */
    const picture = el('img', { src: '/manage/import-file?id=' + page.fileId + (page.refetched ? '&again=1' : ''),
        alt: `Page ${page.page} of the book`, className: 'br-picture' });
    picture.addEventListener('error', () => {
        if (state.view.pages[state.page] !== page || !frame.isConnected) return;
        if (page.canFetch && !page.refetched) { page.refetched = true; page.fileId = null; showPage(); return; }
        frame.replaceChildren(el('p', { className: 'small' }, 'The picture of this page could not be shown.'));
    });
    frame.replaceChildren(
        picture,
        ...page.boxes.map((b) => {
            const mark = el('span', { className: 'br-box', title: b.word, 'aria-hidden': 'true' });
            Object.assign(mark.style, { left: b.left / 100 + '%', top: b.top / 100 + '%', width: b.width / 100 + '%', height: b.height / 100 + '%' });
            return mark;
        }));
}

function matchPanel(match, deciding) {
    if (!match) return null;
    return el('section', { className: 'card-admin p-3 mb-3' },
        el('h3', { className: 'h6' }, 'The song we already have'),
        el('p', {}, songLink(match.songId, [match.number, match.title].filter(Boolean).join('. ') || match.songId)),
        ...match.sections.map((s) => el('div', { className: 'mb-2' },
            el('div', { className: 'small fw-semibold' }, `${s.type} ${s.number || ''}`.trim()),
            el('div', { className: 'br-pre' }, s.lines.join('\n')))),
        deciding ? button('This song is already there', 'btn-outline-primary', () => once(() => alreadyThere(match.songId))) : null);
}

/* ------------------------------------------------------------------ one song: saving and answering */

async function save() {
    const draft = draftNow();
    const r = await post('admin_import_item_edit', { itemId: state.item, version: state.version, draft });
    if (r.status !== 200) { refused(r); return false; }
    state.version = r.data.version;
    forgetDeviceDraft();
    state.view.item.draft = draft;
    state.baseline = JSON.stringify(draftNow());
    /* The split buttons count the saved lines, so they are made again. */
    byId('br-reshape')?.replaceWith(joinAndSplit(draft));
    changed();
    say('Saved.');
    return true;
}

/** What to show when the server says no. */
function refused(r) {
    const box = byId('br-refusal');
    box.replaceChildren();
    say(reviewMessage(r));
    const existing = r.data?.existingSongId;
    const row = state.sections[r.data?.section];
    if (row) row.box.classList.add('br-refused');
    if (r.data?.reason === 'changed_elsewhere') {
        keepDeviceDraft();
        box.append(button('Load the newer version', 'btn-outline-primary', () => once(loadItem)));
    } else if (r.data?.reason === 'same_title' && existing) {
        box.append(el('p', {}, songLink(existing, 'See the song with this title'), '. Is this a different hymn with the same title?'),
            button('Yes, it is a different hymn: accept it', 'btn-outline-primary', () => once(() => accept(true))));
    } else if (r.data?.reason === 'number_taken' && existing) {
        box.append(el('p', {}, songLink(existing, 'See the song that has this number')));
    }
}

/** Leave this song once it has been answered. */
function moveOn() {
    forgetDeviceDraft();
    dropExtras();
    state.baseline = JSON.stringify(draftNow());   /* nothing left to warn about */
    window.location.assign(afterAnswer(state.source, state.view.nextWaiting));
}

async function accept(confirmDifferent) {
    if (isDirty() && !(await save())) return;
    const r = await post('admin_import_item_accept', { itemId: state.item, version: state.version, confirmDifferent });
    if (r.status !== 200) { refused(r); return; }
    say('Accepted.');
    moveOn();
}

/** The answers that store no words: typed changes would be lost, so ask first. */
async function answer(action, extra) {
    if (isDirty()) {
        const yes = await confirmDialog({ title: 'Throw away your unsaved changes?', body: 'Press Cancel, then Save, to keep them.', confirmLabel: 'Throw them away' });
        if (!yes) return;
    }
    const r = await post(action, { itemId: state.item, version: state.version, ...extra });
    if (r.status !== 200) { refused(r); return; }
    if (action === 'admin_import_item_reopen') { forgetDeviceDraft(); await loadItem(); say('Opened again.'); return; }
    moveOn();
}

const alreadyThere = (songId) => answer('admin_import_item_already_there', { songId });

function actions(item, match) {
    const deciding = canDecide(item.state);
    const note = el('textarea', { className: 'form-control form-control-sm', id: 'br-note', rows: 2, maxLength: 2000 });
    const saveButton = button('Save', 'btn-primary', () => once(save));
    saveButton.id = 'br-save';
    const acceptButton = button('Accept as a new song', 'btn-success', () => once(() => accept(false)));
    acceptButton.id = 'br-accept';
    const songId = el('input', { type: 'text', className: 'form-control form-control-sm', id: 'br-have', maxLength: 20, value: match?.songId || '' });
    return el('div', { className: 'mb-3' },
        el('div', { id: 'br-refusal', className: 'mb-2' }),
        el('div', { className: 'd-flex flex-wrap gap-2 mb-2' },
            deciding ? saveButton : null,
            deciding ? acceptButton : null,
            item.state === 'waiting' ? button('Set aside', 'btn-outline-secondary', () => once(() => answer('admin_import_item_set_aside', { note: '' }))) : null,
            canReopen(item.state) ? button('Open again', 'btn-outline-primary', () => once(() => answer('admin_import_item_reopen', {}))) : null),
        deciding ? el('details', { className: 'mb-2' }, el('summary', {}, 'Already there'),
            el('label', { className: 'form-label small', for: 'br-have' }, 'ID of the song we already have'), songId,
            button('Mark as already there', 'btn-outline-primary mt-1', () => once(async () => {
                if (songId.value.trim() === '') { say('Give the ID of the song.'); songId.focus(); return; }
                await alreadyThere(songId.value.trim());
            }))) : null,
        deciding ? el('details', { className: 'mb-2' }, el('summary', {}, 'Turn down'),
            el('label', { className: 'form-label small', for: 'br-note' }, 'Why is it turned down?'), note,
            button('Turn this song down', 'btn-outline-danger mt-1', () => once(async () => {
                if (note.value.trim() === '') { say('Say why this song is turned down.'); note.focus(); return; }
                await answer('admin_import_item_reject', { note: note.value.trim() });
            }))) : null);
}

/* ------------------------------------------------------------------ joining, splitting, correcting */

/** Joining and splitting work on the saved song, so typed changes are saved first. */
function savedFirst() {
    if (!isDirty()) return true;
    say('Save your changes first.');
    byId('br-save')?.focus();
    return false;
}

async function reshape(action, extra, said) {
    if (!savedFirst()) return;
    const r = await post(action, { itemId: state.item, version: state.version, ...extra });
    if (r.status !== 200) { refused(r); return; }
    forgetDeviceDraft();
    dropExtras();
    state.baseline = JSON.stringify(draftNow());
    say(said);
    const made = r.data.newItemIds?.[0] || r.data.itemId;
    window.location.assign(itemAddress(made));
}

function joinAndSplit(draft) {
    const { before, after } = state.view;
    const join = (other, label) => (other ? button(`${label}: ${other.title || 'no title'}`, 'btn-outline-secondary me-2 mb-1',
        () => once(async () => {
            if (!savedFirst()) return;
            const yes = await confirmDialog({ title: 'Join the two songs?', body: 'The second title will be kept as left out.', confirmLabel: 'Join them' });
            if (yes) await reshape('admin_import_item_join', { otherId: other.itemId, otherVersion: other.version }, 'Joined.');
        })) : null);
    const lines = [];
    (draft.components || []).forEach((c, section) => (c.lines || []).forEach((words, line) => {
        if (section === 0 && line === 0) return;
        lines.push(el('li', { className: 'mb-1' },
            button('A new song starts here', 'btn-outline-secondary me-2 br-split', () => once(() => reshape('admin_import_item_split', { section, line }, 'Split into two songs.'))),
            el('span', {}, words)));
    }));
    return el('details', { className: 'mb-2', id: 'br-reshape' }, el('summary', {}, 'Join or split'),
        el('div', { className: 'mb-2' }, join(before, 'Join with the one before'), join(after, 'Join with the one after')),
        el('p', { className: 'small mb-1' }, 'To split this song, press the line where the second one starts.'),
        el('ul', { className: 'list-unstyled' }, ...lines));
}

/** Say which section of the song we have each section replaces, then send it for approval. */
function correctionPanel(match) {
    if (!match || match.sections.length === 0) return null;
    const list = el('div', {});
    let picks = [];
    /* What was chosen last time, kept on the section itself: an id, '' for "a new section", or
       undefined when nothing was chosen or the song no longer has that section. */
    const earlier = (row) => {
        if (!row.source || !('id' in row.source)) return undefined;
        if (row.source.id === null) return '';
        return match.sections.some((s) => s.id === row.source.id) ? String(row.source.id) : undefined;
    };
    const fill = () => {
        const taken = new Set(state.sections.map((s) => earlier(s)));
        const suggested = suggestPairs(state.sections.map((s) => ({ type: s.type.value, number: s.number.value })),
            match.sections.filter((s) => !taken.has(String(s.id))));
        const was = new Map(picks.map((p) => [p.row, p.select.value]));
        picks = state.sections.map((row, i) => {
            const select = el('select', { className: 'form-select form-select-sm br-pair', id: `br-pair-${i + 1}` },
                el('option', { value: '' }, 'A new section'),
                ...match.sections.map((s) => el('option', { value: String(s.id) }, `${sectionName(s)}: ${s.lines[0] || ''}`)));
            select.value = was.has(row) ? was.get(row) : earlier(row) ?? suggested[i];
            select.dataset.was = select.value;
            select.addEventListener('change', () => { row.pairBase ??= select.dataset.was; });
            return { row, select, suggested: suggested[i] };
        });
        state.picks = picks;
        list.replaceChildren(...picks.map((p, i) => el('div', { className: 'mb-1' },
            el('label', { className: 'form-label small mb-0', for: `br-pair-${i + 1}` },
                `Section ${i + 1} (${p.row.type.value} ${p.row.number.value}) replaces`), p.select)));
    };
    const send = () => once(async () => {
        /* The answer is stored in the draft, by the section's own object, never by its place. */
        for (const { row, select, suggested } of picks) {
            const source = { ...(row.source || {}) };
            /* "A new section" chosen over a suggestion is remembered as null. */
            if (select.value !== '') source.id = Number(select.value);
            else if (suggested !== '' || 'id' in source) source.id = null;
            row.source = Object.keys(source).length > 0 || row.source ? source : null;
        }
        if (isDirty() && !(await save())) return;
        keepPairs();
        const r = await post('admin_import_item_correct', { itemId: state.item, version: state.version, songId: match.songId });
        if (r.status !== 200) { refused(r); return; }
        say('Sent for approval.');
        moveOn();
    });
    const details = el('details', { className: 'mb-2', id: 'br-correct' }, el('summary', {}, 'Send as a correction'),
        el('p', { className: 'small mb-1' }, 'The song we have changes only when the correction is approved.'),
        list, button('Send the correction', 'btn-outline-primary mt-1', send));
    details.addEventListener('toggle', () => { if (details.open) fill(); });
    fill();
    return details;
}

/** Put the page together from what was loaded. `draft` is what the boxes start with. */
function render(draft) {
    const { item, match, songbook, source, switchedOnEarly, previous, next } = state.view;
    const deciding = canDecide(item.state);
    state.sections = [];
    state.picks = [];
    state.page = 0;
    byId('br-head').replaceChildren(
        el('p', {}, el('a', { href: listAddress('waiting') }, 'Songs from ' + (source.title || 'this book'))),
        el('h2', { className: 'h5 mb-1' }, item.printedNumber ? 'Song ' + item.printedNumber : 'Song with no number'),
        el('p', { className: 'small mb-1' }, STATE_LABELS[item.state] || item.state,
            item.decidedBy ? ` by ${item.decidedBy}, ` : '', item.decidedAt ? timeElement(item.decidedAt) : null,
            item.note ? `. ${item.note}` : ''),
        item.songId ? el('p', { className: 'small' }, songLink(item.songId, 'Open the song ' + item.songId)) : null,
        el('p', { className: 'small' }, songbook ? `Songbook: ${songbook.name} (${songbook.abbr}).` : 'No songbook chosen yet.'),
        switchedOnEarly ? earlyWarning() : null,
        source.open ? null : el('p', { className: 'alert alert-warning' }, 'The check on this book was taken back, so nothing can be saved or accepted.'),
        item.flags.length > 0 ? el('section', {}, el('h3', { className: 'h6' }, 'Why to look'),
            el('ul', {}, ...item.flags.map((f) => el('li', {}, flagSentence(f))))) : null);

    byId('br-title').value = draft.title || '';
    byId('br-title').disabled = !deciding;
    const asRead = byId('br-as-read');
    asRead.textContent = item.machineTitle && item.machineTitle !== draft.title ? 'As read: ' + item.machineTitle : '';
    byId('br-number').value = draft.number ?? '';
    byId('br-number').disabled = !deciding;

    const picker = byId('br-language').querySelector('.ietf-picker');
    const tag = draft.language === 'und' ? '' : draft.language || '';
    picker.dataset.initialTag = tag;
    picker.querySelector('.ietf-tag-output').value = tag;
    if (!state.picker) state.picker = bootIetfLanguagePicker(picker);
    else state.picker.setTag(tag);
    for (const input of picker.querySelectorAll('input')) input.disabled = !deciding;

    byId('br-sections').replaceChildren(...(draft.components || []).map((c) => sectionRow(c, !deciding)));
    const add = byId('br-add-section');
    add.hidden = !deciding;
    byId('br-more-panels').replaceChildren(...[
        namesPanel(draft, item.hints, !deciding),
        leftOutPanel(item.leftOut, !deciding),
        (draft.altTitles || []).length > 0 ? el('p', { className: 'small' }, 'Other titles: ' + draft.altTitles.join('; ')) : null,
        actions(item, match),
        deciding ? joinAndSplit(draft) : null,
        deciding ? correctionPanel(match) : null,
        el('nav', { 'aria-label': 'Other songs', className: 'd-flex gap-3' },
            previous ? el('a', { href: itemAddress(previous) }, 'Previous song') : null,
            next ? el('a', { href: itemAddress(next) }, 'Next song') : null),
    ].filter(Boolean));
    byId('br-match').replaceChildren(...[matchPanel(match, deciding)].filter(Boolean));
    byId('br-song').hidden = false;
    showPage();
}

function offerDeviceDraft() {
    const box = byId('br-restore');
    box.replaceChildren();
    if (!storage() || !canDecide(state.view.item.state)) return;
    const kept = readDraft(storage(), userId(), DRAFT_SCOPE, state.item);
    const entry = kept?.entries?.find((e) => e.key === 'draft');
    if (!entry) return;
    let draft = null;
    try { draft = JSON.parse(entry.value); } catch (_e) { return; }
    box.append(el('div', { className: 'alert alert-info' },
        el('span', { className: 'me-2' }, entry.base === state.baseline
            ? 'You have unsaved changes to this song kept on this device.'
            : 'You have unsaved changes kept on this device. The song has been changed since.'),
        button('Put them back', 'btn-primary me-2', () => { box.replaceChildren(); render(draft); changed(); }),
        button('Throw them away', 'btn-outline-secondary', () => { forgetDeviceDraft(); box.replaceChildren(); })));
}

async function loadItem() {
    window.clearTimeout(state.timer);
    const r = await get('admin_import_item', { id: String(state.item) });
    if (r.status !== 200) { byId('br-song').hidden = true; say(reviewMessage(r)); return; }
    if (r.data.source.sourceId !== state.source) { window.location.assign(`/manage/book-import?source=${r.data.source.sourceId}&item=${state.item}`); return; }
    state.view = r.data;
    state.version = r.data.item.version;
    say('');
    render(r.data.item.draft);
    state.baseline = JSON.stringify(draftNow());
    offerDeviceDraft();
    track();
}

/**
 * Tell the shared "you have unsaved changes" warning about this song. The footer's module may
 * still be loading when the song arrives, so this is tried again on the first change.
 */
function track() {
    if (state.tracked || !window.iHymnsUnsaved?.registerSource) return;
    /* 'editor': Ctrl/Cmd+S still saves the song when the other source is unsaved too. */
    window.iHymnsUnsaved.registerSource({ id: 'br-item', kind: 'editor', label: 'This song', hasOnSave: true,
        isDirty, save, discard: () => { forgetDeviceDraft(); state.baseline = JSON.stringify(draftNow()); } });
    window.iHymnsUnsaved.registerSource({ id: 'br-extras', kind: 'page', label: 'Your note or section choices', hasOnSave: true,
        isDirty: extrasDirty, discard: discardExtras,
        save: async () => {
            say('Save does not keep these. A note is sent with "Turn this song down", and section choices with "Send the correction".');
            return false;
        } });
    state.tracked = true;
}

/* ------------------------------------------------------------------ starting */

if (state.item > 0) {
    byId('br-add-section').addEventListener('click', () => {
        byId('br-sections').append(sectionRow(null, false));
        changed();
    });
    byId('br-form').addEventListener('submit', (e) => { e.preventDefault(); once(save); });
    for (const type of ['input', 'change']) byId('br-form').addEventListener(type, () => { if (state.view) changed(); });
    loadItem();
} else {
    showList(0);
}
