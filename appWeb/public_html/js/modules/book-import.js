/**
 * iHymns — the "Import a book" screen (/manage/book-import, #1766 step 4)
 *
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: find an Internet Archive book, or open one already in the inbox. Choose the songbook,
 * tick that the words may be published, and read the book in. Reading is a chain of short
 * requests, so closing the page loses nothing and "Carry on" picks it up.
 *
 * DETAILED: all data comes from /api (the `admin_import_*` actions, and
 * `admin_songbook_create`), the same actions a native app uses (rule #48). Every value is put
 * on the page as TEXT, never as HTML. What to do with a reply is decided in
 * book-import-state.js from the status and `reason` (rule #35).
 * Plan: docs/plans/book-import-screens-1766.md section 5.
 */

import { apiFetch } from '../utils/api-client.js';
import { announce } from '../utils/announce.js';
import { timeElement } from '../utils/datetime.js';
import { confirmDialog } from '../utils/confirm-dialog.js';
import { bootSortableTables } from './admin-table-sort.js';
import { bootIetfLanguagePicker } from './ietf-language-picker.js';
import {
    typedKind, readState, message, nextRead, progressText, percent, droppedSentence, countSentences,
    acceptedCount, searchRow, openRun, lastFinished, clearSentence, keptSentence,
} from './book-import-state.js';

const root = document.getElementById('book-import');
const statusBox = document.getElementById('bi-status');
const byId = (id) => document.getElementById(id);

const state = {
    source: Number(root.dataset.source) || readState('').source,
    view: null,
    busy: false,
    reading: false,     // the chain of read requests is running
    chain: 0,           // which chain of read requests is the current one
    shownSongbook: '',  // what the songbook list was last set to by the page
    clientRef: null,    // kept until the start is answered, so one press starts one reading
    picker: null,
    tracked: false,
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

/* ------------------------------------------------------------------ finding a book */

const openLink = (sourceId, text) => el('a', { href: '/manage/book-import?source=' + sourceId }, text);

function bookLine(book) {
    return [book.creator, book.publisher, book.date, book.pages ? book.pages + ' pages' : ''].filter(Boolean).join(' · ');
}

async function add(item) {
    await once(async () => {
        say('Adding the book.');
        const r = await post('admin_import_source_add', { item, partLabel: '' });
        if (r.status !== 200) { say(message(r)); return; }
        window.location.assign('/manage/book-import?source=' + r.data.sourceId);
    });
}

function resultCard(book) {
    const row = searchRow(book);
    let action = null;
    if (row.action === 'add') action = button('Add to the inbox', 'btn-outline-primary', () => add(book.item));
    else if (row.action === 'open') action = openLink(book.sourceId, 'Already in the inbox: open it');
    return el('li', { className: 'list-group-item' },
        el('div', { className: 'fw-semibold' }, book.title || book.item),
        el('div', { className: 'small' }, bookLine(book)),
        el('a', { className: 'small me-3', href: 'https://archive.org/details/' + encodeURIComponent(book.item), target: '_blank', rel: 'noopener noreferrer' }, 'See it on the Internet Archive'),
        row.note ? el('span', { className: 'small' }, row.note) : action);
}

function showResults(books, more) {
    const box = byId('bi-results');
    box.replaceChildren(el('ul', { className: 'list-group mb-2' }, ...books.map(resultCard)));
    if (more) box.append(button('More results', 'btn-outline-secondary', more));
}

async function search(words, page) {
    say('Searching.');
    const r = await get('admin_import_search', { q: words, page: String(page) });
    if (r.status !== 200) { say(message(r)); return; }
    const books = r.data.books || [];
    say(books.length === 0 ? 'No books were found.' : `${r.data.total} books found.`);
    showResults(books, r.data.total > page * 20 ? () => once(() => search(words, page + 1)) : null);
}

async function find(typed) {
    const words = typed.trim();
    const kind = typedKind(words);
    if (kind === 'empty') { say('Type a link, an ID or part of a title.'); return; }
    byId('bi-results').replaceChildren();
    if (kind !== 'words') {
        say('Looking for that book.');
        const r = await get('admin_import_look', { item: words });
        if (r.status === 200) {
            say('Found.');
            showResults([{ ...r.data, lendingOnly: false }], null);
            return;
        }
        /* One word may be part of a title, not an ID. A link is only ever a link. */
        if (kind === 'link' || r.data?.reason === 'borrow_only') { say(message(r)); return; }
    }
    await search(words, 1);
}

async function showInbox() {
    const r = await get('admin_import_sources');
    if (r.status !== 200) { say(message(r)); return; }
    const sources = r.data.sources || [];
    byId('bi-none').hidden = sources.length > 0;
    const cell = (priority, ...children) => el('td', { 'data-col-priority': priority }, ...children);
    byId('bi-inbox').querySelector('tbody').replaceChildren(...sources.map((s) => el('tr', {},
        cell('primary', openLink(s.sourceId, [s.title, s.partLabel].filter(Boolean).join(', ') || 'Untitled book')),
        cell('secondary', s.songbook ? s.songbook.name : 'Not chosen'),
        cell('primary', countSentences(s.counts).join(', ') || 'None yet'),
        cell('secondary', s.reading ? 'Being read' : (s.checked ? 'Checked' : 'Not checked')))));
    bootSortableTables();
}

/* ------------------------------------------------------------------ one book */

function showAbout() {
    const s = state.view.source;
    byId('bi-about-facts').replaceChildren(
        el('p', { className: 'fw-semibold mb-1' }, s.title || s.item || 'Untitled book'),
        el('p', { className: 'small mb-1' }, bookLine({ creator: s.creator, publisher: s.publisher, date: s.published, pages: s.pages })),
        s.url && s.url.startsWith('https://archive.org/')
            ? el('p', { className: 'small' }, el('a', { href: s.url, target: '_blank', rel: 'noopener noreferrer' }, 'See it on the Internet Archive'))
            : '');
    if (state.tracked) return;   /* never write over what is being typed */
    const form = byId('bi-about');
    byId('bi-part').value = s.partLabel;
    const pickerRoot = form.querySelector('.ietf-picker');
    pickerRoot.dataset.initialTag = s.language || '';
    form.querySelector('.ietf-tag-output').value = s.language || '';
    state.picker = bootIetfLanguagePicker(pickerRoot);
    if (window.iHymnsUnsaved?.trackForm) {
        window.iHymnsUnsaved.trackForm(form, { id: 'bi-about', label: 'About the book', onSave: saveAbout });
        state.tracked = true;
    }
}

async function saveAbout() {
    const form = byId('bi-about');
    const r = await post('admin_import_source_update', {
        sourceId: state.source,
        version: state.view.version,
        partLabel: byId('bi-part').value.trim(),
        language: form.querySelector('.ietf-tag-output').value.trim(),
    });
    if (r.status !== 200) {
        say(r.data?.reason === 'changed_elsewhere'
            ? 'Someone else changed this book. Load the page again, then make your change.'
            : message(r));
        return false;
    }
    window.iHymnsUnsaved?.rebaseline(form);
    await load();
    say('Saved.');
    return true;
}

function showSongbook() {
    const { songbook, songbooks } = state.view;
    byId('bi-songbook-now').textContent = songbook
        ? `Now: ${songbook.name} (${songbook.abbr})${songbook.hidden ? ', hidden' : ''}.`
        : 'No songbook chosen yet.';
    const list = byId('bi-songbook');
    /* A book picked but not yet used stays picked when the page reloads itself. */
    const picked = list.value !== state.shownSongbook ? list.value : '';
    list.replaceChildren(
        el('option', { value: '' }, 'Choose a songbook'),
        ...(songbooks || []).map((b) => el('option', { value: String(b.id) }, `${b.name} (${b.abbr})${b.hidden ? ', hidden' : ''}`)));
    state.shownSongbook = songbook ? String(songbook.id) : '';
    list.value = picked || state.shownSongbook;
    if (list.value !== picked) list.value = state.shownSongbook;   /* the picked book has gone */
}

async function useSongbook(songbookId) {
    const r = await post('admin_import_source_book', { sourceId: state.source, songbookId });
    if (r.status !== 200) { say(message(r)); return r; }
    state.shownSongbook = byId('bi-songbook').value;   /* used, so no longer only picked */
    await load();
    say('Songbook chosen.');
    return r;
}

async function makeSongbook() {
    const name = byId('bi-new-name').value.trim();
    const abbreviation = byId('bi-new-abbr').value.trim();
    if (name === '' || abbreviation === '') { say('Give the new songbook a name and an abbreviation.'); return; }
    const r = await post('admin_songbook_create', {
        name, abbreviation, is_official: byId('bi-new-official').checked, is_disabled: true,
    });
    if (!r.data?.id) { say(message(r)); return; }
    const chosen = await useSongbook(Number(r.data.id));
    if (chosen.status === 200) return;
    /* It exists all the same: list it and pick it, so "Use this songbook" tries again. */
    await load();
    const list = byId('bi-songbook');
    /* The connection may still be down, so that load told us nothing: list it from what we know. */
    if (![...list.options].some((o) => o.value === String(r.data.id))) {
        list.append(el('option', { value: String(r.data.id) }, `${name} (${abbreviation}), hidden`));
    }
    list.value = String(r.data.id);
    say('The songbook was made but not chosen. ' + message(chosen));
}

async function recordCheck(kind, ticked, reason) {
    const r = await post('admin_import_check', { sourceId: state.source, kind, ticked, reason });
    if (r.status !== 200) { say(message(r)); return; }
    const already = acceptedCount(state.view.counts);
    if (kind === 'withdrawn') halt();   /* or the next step's refusal would replace what is said here */
    await load();
    if (kind === 'checked') { say('Check recorded.'); return; }
    say(already === 0
        ? 'The check was taken back. No songs from this book had been accepted.'
        : `The check was taken back. ${already} ${already === 1 ? 'song' : 'songs'} from this book had already been accepted. Taking the check back does not remove ${already === 1 ? 'it' : 'them'}.`);
}

/** After the check is taken back: show what would go, then remove it. */
async function clearBook() {
    const look = await get('admin_import_clear_preview', { source: String(state.source) });
    if (look.status !== 200) { say(message(look)); return; }
    const what = clearSentence(look.data);
    if (what === '') { say('There is nothing left to remove. ' + keptSentence(look.data.songsKept)); return; }
    const yes = await confirmDialog({ title: 'Remove the words and pictures?', body: what + ' ' + keptSentence(look.data.songsKept), confirmLabel: 'Remove them' });
    if (!yes) return;
    const done = await post('admin_import_clear', { sourceId: state.source, fingerprint: look.data.fingerprint });
    if (done.status !== 200) { say(message(done)); return; }
    await load();
    say('Removed. ' + keptSentence(done.data.songsKept)
        + (done.data.filesNotRemoved ? ' Some picture files could not be removed from the disk. Press the button again later.' : ''));
}

function showCheck() {
    const { check, wordsVisibleToEveryone } = state.view;
    const box = byId('bi-check');
    const before = byId('bi-withdraw-reason');
    const typed = before?.value || '';   /* kept across a reload */
    const cursor = before && document.activeElement === before ? [before.selectionStart, before.selectionEnd] : null;
    if (check && check.kind === 'checked') {
        const reason = el('input', { type: 'text', className: 'form-control form-control-sm', id: 'bi-withdraw-reason', maxLength: 500, value: typed });
        box.replaceChildren(
            el('p', {}, `Checked by ${check.madeBy || 'someone who has since left'}, `, timeElement(check.madeAt), '.'),
            el('p', { className: 'small' }, check.evidenceText || 'The Archive gives no year or copyright information.'),
            el('label', { className: 'form-label small', for: 'bi-withdraw-reason' }, 'Reason for taking the check back'),
            reason,
            button('Take back this check', 'btn-outline-danger mt-2', () => once(async () => {
                if (reason.value.trim() === '') { say('Say why the check is being taken back.'); reason.focus(); return; }
                const yes = await confirmDialog({ title: 'Take back this check?', body: 'No more of this book can be read or accepted until it is checked again.', confirmLabel: 'Take it back' });
                if (yes) await recordCheck('withdrawn', false, reason.value.trim());
            })));
        if (cursor) { reason.focus(); reason.setSelectionRange(...cursor); }
        return;
    }
    const tick = el('input', { type: 'checkbox', className: 'form-check-input', id: 'bi-tick' });
    const record = button('Record this check', 'btn-primary mt-2', () => once(() => recordCheck('checked', true, '')));
    record.disabled = true;
    tick.addEventListener('change', () => { record.disabled = !tick.checked; });
    box.replaceChildren(
        check ? el('p', { className: 'small' }, `The last check was taken back by ${check.madeBy || 'someone who has since left'}: ${check.reason || ''}`) : '',
        el('p', { className: 'small' }, `Year the Archive lists: ${state.view.source.published || 'not given'}.`),
        wordsVisibleToEveryone ? el('p', { className: 'alert alert-warning small' },
            'Everyone who visits the website will be able to read the songs you accept, once the songbook is switched on. A church\'s song licence does not necessarily cover publishing words on a website.') : '',
        el('div', { className: 'form-check' }, tick,
            el('label', { className: 'form-check-label', for: 'bi-tick' }, 'I have checked that we may publish the words in this book on this website.')),
        record,
        check ? el('p', { className: 'small mt-3 mb-1' }, 'If we may not publish this book, you can remove what was read from it. Songs already accepted are not touched.') : '',
        check ? button('Remove its words and pictures', 'btn-outline-danger', () => once(clearBook)) : '');
}

function showReading() {
    const { check, runs, counts } = state.view;
    const checked = !!check && check.kind === 'checked';
    const open = openRun(runs);
    const done = lastFinished(runs);
    byId('bi-read-wait').textContent = checked ? '' : 'This waits for the check in part 3.';
    byId('bi-read').hidden = !checked || !!open || state.reading;
    byId('bi-read').textContent = done ? 'Read it again' : 'Read this book';
    byId('bi-carry-on').hidden = !checked || !open || state.reading;
    byId('bi-stop').hidden = !open && !state.reading;
    const result = byId('bi-read-result');
    result.replaceChildren();
    const words = countSentences(counts);
    if (words.length > 0) result.append(el('p', {}, `Songs in the inbox from this book: ${words.join(', ')}.`));
    if (state.view.toCheck > 0) result.append(el('p', { className: 'small' }, `${state.view.toCheck} of those waiting are marked to look at.`));
    if (!open && runs[0]?.status === 'failed' && runs[0].errorText) result.append(el('p', { className: 'small' }, 'The last reading failed: ' + runs[0].errorText));
    if (!done) return;
    const dropped = droppedSentence(done.dropped);
    if (dropped) result.append(el('p', { className: 'small' }, dropped));
    if (done.pagesDone === 0) result.append(el('p', { className: 'small' }, 'This scan does not say which page each song is on, so pictures cannot be shown.'));
}

function progress(stage, done, total) {
    const bar = byId('bi-progress');
    const text = progressText(stage, done, total);
    const value = stage === 'done' ? 100 : percent(done, total);
    bar.hidden = false;
    bar.setAttribute('aria-valuenow', String(value));
    byId('bi-progress-bar').style.width = value + '%';
    byId('bi-progress-text').textContent = text;
    if (bar.dataset.stage !== stage) {   /* said once for each stage, not each step */
        bar.dataset.stage = stage;
        announce(text);
    }
}

const sleep = (ms) => new Promise((resolve) => window.setTimeout(resolve, ms));

/** Stop asking. A request already on its way is ignored when it returns. */
function halt() {
    state.reading = false;
    state.chain += 1;
}

async function readOn(runId) {
    if (state.reading) return;
    state.reading = true;
    const chain = ++state.chain;
    say('');
    showReading();
    let failures = 0;
    let ending = '';
    let trouble = '';   /* the reading's own refusal, as it was said */
    for (;;) {
        const r = await post('admin_import_read_next', { runId });
        if (chain !== state.chain) return;   /* stopped, perhaps with a new reading since */
        const next = nextRead(r, failures);
        failures = next.failures;
        if (r.status === 200) {
            progress(r.data.stage, r.data.done, r.data.total);
            if (trouble !== '' && statusBox.textContent === trouble) say('');   /* leaves what other buttons said */
            trouble = '';
        } else {
            trouble = message(r);
            say(trouble);
        }
        if (next.action === 'done') { ending = 'The book has been read.'; break; }
        if (next.action === 'stop') { ending = message(r); break; }
        if (next.waitMs > 0) await sleep(next.waitMs);
        if (chain !== state.chain) return;
    }
    state.reading = false;
    await load();
    if (ending) say(ending);
}

async function start() {
    state.clientRef = state.clientRef || window.crypto.randomUUID();
    const r = await post('admin_import_read_start', { sourceId: state.source, clientRef: state.clientRef });
    if (r.status !== 0) state.clientRef = null;
    const runId = r.data?.runId;
    /* Not awaited: a reading takes minutes, and the other buttons must work meanwhile. */
    if (runId && (r.status === 200 || r.data.reason === 'already_reading')) { readOn(runId); return; }
    say(message(r));
}

async function stop() {
    const open = openRun(state.view.runs);
    halt();
    if (!open) await load();
    const runId = openRun(state.view.runs)?.runId;
    if (!runId) return;
    const r = await post('admin_import_read_stop', { runId });
    await load();
    say(r.status === 200 ? 'Reading stopped. The pages already kept stay.' : message(r));
}

async function load() {
    const r = await get('admin_import_source', { id: String(state.source) });
    if (r.status !== 200) { say(message(r)); return; }
    state.view = r.data;
    byId('bi-book').hidden = false;
    showAbout();
    showSongbook();
    showCheck();
    showReading();
}

/* ------------------------------------------------------------------ starting */

if (state.source === 0) {
    byId('bi-search')?.addEventListener('submit', (e) => {
        e.preventDefault();
        once(() => find(byId('bi-words').value));
    });
    if (byId('bi-inbox')) showInbox();
} else {
    byId('bi-about').addEventListener('submit', (e) => { e.preventDefault(); once(saveAbout); });
    byId('bi-songbook-use').addEventListener('click', () => once(async () => {
        const id = Number(byId('bi-songbook').value);
        if (id > 0) await useSongbook(id);
        else say('Choose a songbook first.');
    }));
    byId('bi-new-make')?.addEventListener('click', () => once(makeSongbook));
    byId('bi-read').addEventListener('click', () => once(start));
    byId('bi-carry-on').addEventListener('click', () => {
        const open = openRun(state.view.runs);
        if (open) readOn(open.runId);
    });
    byId('bi-stop').addEventListener('click', stop);
    load();
}
