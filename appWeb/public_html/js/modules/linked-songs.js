/**
 * iHymns — the Linked songs screen (/manage/linked-songs, #2441 plan steps 12b to 13)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the same hymn can be in several songbooks. This screen shows one set of those linked
 * copies: what differs from the copy you compare against, whether the words and the music are the
 * same, and which differences someone has said are correct. People who may copy choose what to
 * copy, look at a preview, copy, and can undo it from the history. Two sets that are the same hymn
 * can be joined, after seeing both. With no song named, it lists the linked songs whose details are
 * out of step.
 *
 * DETAILED: all data comes from /api (`admin_linked_details` and its `_mark`, `_preview`,
 * `_apply`, `_undo` and `_groups`, `admin_song_link_join`, `admin_song_link` and `admin_pd_confirm`), the same actions
 * a native app uses (rule #48). The one exception is the song search, which is the editor's own
 * (`song_search`), through the shared search box. Every value is put on the
 * page as TEXT, never as HTML. What to do with a reply is decided in linked-songs-state.js from
 * the status and `reason` (rule #35). Nothing is written without a preview and a press; a copy is
 * never sent again by itself. Sets are joined only after a preview and a yes.
 * Plan: docs/plans/linked-details-screens-2441.md, sections 2 to 5, 7 and 9.
 */

import { apiFetch } from '../utils/api-client.js';
import { announce } from '../utils/announce.js';
import { timeElement } from '../utils/datetime.js';
import { confirmDialog } from '../utils/confirm-dialog.js';
import { bootSortableTables } from './admin-table-sort.js';
import {
    MAX_OTHERS, readState, writeState, otherSongIds, setSummary, cardModel, answerButtons,
    answerSentences, chooserIds, valueLines, knownSource, songName,
    addListPage, listSummary, ACTION_LABELS, openPlan, chosenAction, chosenChoices, choicesDirty, keepTouched, chooseForAll, sizeOf,
    applyBody, warningMessages, confirmBody, previewState, applyState, undoState, undoMessage, batchModel,
    joinState, linkState, joinSides, joinConfirm, joinBody, pdCell, pdBody, pdState,
} from './linked-songs-state.js';

const root = document.getElementById('linked-songs');
const statusBox = document.getElementById('ls-status');
const body = document.getElementById('ls-body');

const state = {
    song: root.dataset.song || '',
    source: root.dataset.source || '',
    sourceChosen: !!root.dataset.source,   // false while the source is only the suggested one
    subset: null,           // the songs asked for when a set has too many copies
    data: null,
    generation: 0,          // a reply for an earlier request is ignored
    busy: false,
    canCopy: root.dataset.canCopy === '1',
    canConfirm: root.dataset.canConfirm === '1',
    pdTicks: { words: new Map(), music: new Map() },   // songId => its fingerprint when ticked
    plan: {},               // the planner's rows, for the warnings and notes
    open: {},               // the open differences something can be done to: [songId][field] => planner row
    suggested: {},          // the planner's starting choices
    touched: {},            // the choices the person has changed, '' meaning "leave it"
    planFailed: false,
    preview: null,          // the preview on screen; null once anything has changed
    choiceGeneration: 0,    // a preview asked for before a later change is ignored
    previewBox: null,
    selects: new Map(),     // "songId|field" => its "What to do" drop-down
    members: null,          // every song in the set, when it has too many copies to show at once
    join: null,             // the song picked from the other set: { id, label }
    joinGeneration: 0,      // a join preview for an earlier pick is ignored
};

/* ------------------------------------------------------------------ small builders */

/** A new element. `props` are properties, except `aria-*`, `data-*`, `for`, `scope` and `role`. */
function el(tag, props = {}, ...children) {
    const node = document.createElement(tag);
    for (const [key, value] of Object.entries(props)) {
        if (value === null || value === undefined || value === false) continue;
        if (key.startsWith('aria-') || key.startsWith('data-') || key === 'for' || key === 'scope' || key === 'role') node.setAttribute(key, value);
        else node[key] = value;
    }
    node.append(...children.filter((c) => c !== null && c !== undefined && c !== false));
    return node;
}
const button = (label, props, onClick) => {
    const b = el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary', ...props }, label);
    b.addEventListener('click', onClick);
    return b;
};
const link = (label, href, newTab = false) => el('a', {
    href, className: 'btn btn-sm btn-link', ...(newTab ? { target: '_blank', rel: 'noopener' } : {}),
}, label);
const editorLink = (songId) => link('Open in editor', '/manage/editor/editor2?song=' + encodeURIComponent(songId), true);
/** Lines of a stored value, one per row. */
const valueBlock = (key, song) => el('div', {}, ...valueLines(key, song.values[key], song).map((line) => el('div', {}, line)));

const songTitle = (s) => `${s.title} — ${songName(s)}`;
const sourceName = (songId) => (state.data.songs[songId] ? songTitle(state.data.songs[songId]) : songId);
const labelOf = (key) => (state.data.fields.find((f) => f.key === key) || { label: key }).label;

/* ------------------------------------------------------------------ the message area */

/** Show one message above the set, read it out once, and optionally move focus to it. */
function say(text, { kind = 'info', focus = false, extra = [], items = [] } = {}) {
    statusBox.className = 'ls-status alert alert-' + kind;
    statusBox.replaceChildren(el('span', {}, text), ...(items.length ? [list(items)] : []), ...extra);
    statusBox.hidden = false;
    announce([text, ...items].join(' '));
    if (focus) statusBox.focus();
}
function quiet() {
    statusBox.hidden = true;
    statusBox.replaceChildren();
}

/* ------------------------------------------------------------------ talking to the server */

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

const post = (action, payload) => call('/api?action=' + action, {
    method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload),
});
const signInLink = () => link('Sign in', '/manage/login', true);
const nameOf = (songId) => (state.data && state.data.songs[songId] ? songName(state.data.songs[songId]) : songId);
const list = (items) => el('ul', { className: 'mb-1 mt-1' }, ...items.map((text) => el('li', {}, text)));

function setUrl() {
    const q = new URLSearchParams();
    q.set('song', state.song);
    if (state.source) q.set('source', state.source);
    window.history.replaceState(null, '', '/manage/linked-songs?' + q.toString());
}

/**
 * Load the set and draw it.
 *
 * @param {{message?:string, kind?:string, items?:string[], extra?:Node[], focusId?:string}} [after]
 *   What to say once it is drawn (after a save or a copy), or the control to put focus back on.
 *   Without a message, "Comparing" is shown. Choices not yet copied are kept where still possible.
 */
async function load(after = {}) {
    const generation = ++state.generation;
    if (!after.message) {
        body.replaceChildren();
        say('Comparing linked songs');
    }
    let url = '/api?action=admin_linked_details&song=' + encodeURIComponent(state.song);
    if (state.source) url += '&source=' + encodeURIComponent(state.source);
    if (state.subset) url += '&song_ids=' + state.subset.map(encodeURIComponent).join(',');
    const reply = await call(url);
    if (generation !== state.generation) return;

    const result = readState(reply.status, reply.data);
    if (result.kind === 'ok') {
        const data = reply.data;
        /* The starting choices: a preview with nothing said, for the songs on screen (plan section 4). */
        let start = null;
        if (state.canCopy && Object.values(data.outOfStep || {}).some((keys) => keys.length > 0)) {
            start = await post('admin_linked_details_preview', { sourceId: data.sourceId, songIds: Object.keys(data.songs) });
            if (generation !== state.generation) return;
        }
        state.data = data;
        if (!state.subset) state.members = null;
        /* Ask for this same source from now on: the suggestion can change, the choices must not move to another song. */
        state.source = data.sourceId;
        const dropped = takeStartingChoices(start);
        render();
        if (after.message || dropped.length) {
            const items = [...(after.items || []), ...dropped.map(({ songId, field }) => `No longer possible, so not chosen: ${labelOf(field)}, ${nameOf(songId)}.`)];
            say(after.message || 'Some of your choices can no longer be made.',
                { kind: after.kind || (after.message ? 'success' : 'warning'), focus: true, items, extra: after.extra || [] });
        } else {
            quiet();
            const control = after.focusId && document.getElementById(after.focusId);
            if (control) control.focus();
        }
        return;
    }
    /* The copy named in the address is not one of these: take the suggested one. */
    if (result.kind === 'bad_request' && state.source) {
        state.source = '';
        state.sourceChosen = false;
        setUrl();
        /* Choices made against that copy mean nothing against another. */
        if (choicesDirty(state.suggested, state.touched)) {
            after = { ...after, kind: 'warning', message: `${after.message ? after.message + ' ' : ''}The song you were copying from is no longer in this set, so another is suggested. Your choices were cleared.` };
        }
        state.touched = {};
        state.suggested = {};
        await load(after);
        return;
    }
    renderProblem(result, after);
}

/** Read the starting choices, and keep the person's own where they are still possible. */
function takeStartingChoices(start) {
    state.preview = null;
    state.choiceGeneration++;
    state.planFailed = start !== null && !(start.status === 200 && start.data && start.data.ok === true);
    if (start === null || state.planFailed) {
        state.open = {};
        state.plan = {};
        /* Nothing differs any more: any choices left over are reported as no longer possible. */
        if (start !== null) return [];
        state.suggested = {};
    } else {
        state.plan = start.data.plan || {};
        state.open = openPlan(state.data, state.plan);
        state.suggested = start.data.choices || {};
    }
    if (!state.canCopy) return [];
    const { touched, dropped } = keepTouched(state.touched, state.open);
    state.touched = touched;
    return dropped;
}

function renderProblem(result, after = {}) {
    state.data = null;
    body.replaceChildren();
    const before = after.message ? after.message + ' ' : '';
    const options = { kind: 'warning', focus: true };
    const retry = () => button('Try again', {}, () => load(after));
    switch (result.kind) {
        case 'too_many':
            renderChooser(result.members);
            /* A set just joined can be too big to show at once: still say what was done. */
            if (after.message) say(after.message, { kind: after.kind || 'success', items: after.items || [] });
            return;
        case 'not_linked':
            say('This song is not linked to another.', { ...options, extra: [
                link('Find Duplicates', '/manage/duplicate-songs'), editorLink(state.song)] });
            return;
        case 'not_found':
            say('That song no longer exists.', { ...options, extra: [link('Back to linked songs', '/manage/linked-songs')] });
            return;
        case 'not_ready':
            say('This site’s database needs an update first.', { ...options, extra:
                root.dataset.canSetup === '1' ? [link('Database setup', '/manage/setup-database')] : [] });
            return;
        case 'signed_out':
            say('You have been signed out.', { ...options, extra: [link('Sign in', '/manage/login', true), retry(), ...(after.extra || [])] });
            return;
        case 'forbidden':
            say('You do not have permission to do this.', options);
            return;
        case 'csrf':
            say('The page has expired. Reload it and try again.', options);
            return;
        default:
            say(before + 'The songs could not be loaded. Please try again.',
                { kind: 'danger', focus: true, items: after.items || [], extra: [retry(), ...(after.extra || [])] });
    }
}

/**
 * Save an answer or a mark about one copy. The server is sent the two fingerprints this page was
 * drawn from, so it refuses when either song has changed since.
 */
async function save(songId, request, okMessage, focusId) {
    if (state.busy) return;
    const release = hold();
    const source = state.data.sourceId;
    const reply = await post('admin_linked_details_mark', {
        sourceId: source, songId, ...request,
        fingerprints: { [source]: state.data.songs[source].fingerprint, [songId]: state.data.songs[songId].fingerprint },
    });
    const result = writeState(reply.status, reply.data);
    if (result.reload) {
        state.busy = false;
        const message = {
            saved: okMessage,
            changed: 'This changed while you were looking. Here is how it is now.',
            unknown: 'We could not tell whether it was saved. Here is how it is now.',
        }[result.kind];
        await load({ message, kind: result.kind === 'saved' ? 'success' : 'warning', focusId });
        return;
    }
    release();
    const text = {
        signed_out: 'You have been signed out. Nothing was saved.',
        forbidden: 'You do not have permission to do this.',
        csrf: 'The page has expired. Reload it and try again.',
        not_ready: 'This site’s database needs an update first.',
        failed: 'Nothing was saved. Please try again.',
    }[result.kind];
    say(text, { kind: 'danger', focus: true, extra: result.kind === 'signed_out' ? [link('Sign in', '/manage/login', true)] : [] });
}

/**
 * One request at a time: the controls go off until the returned function is called (or the set
 * is drawn again, which makes new ones).
 */
function hold() {
    state.busy = true;
    const controls = [...body.querySelectorAll('button:not([disabled]), select:not([disabled])'),
        ...statusBox.querySelectorAll('button:not([disabled])')];
    controls.forEach((c) => { c.disabled = true; });
    return () => {
        state.busy = false;
        controls.forEach((c) => { c.disabled = false; });
    };
}

/* ------------------------------------------------------------------ drawing a set */

/** Changing the copy-from song loses the choices, so a person who has made some is asked first. */
async function changeSource(songId, select = null) {
    if (state.busy) return;
    if (choicesDirty(state.suggested, state.touched) && !(await confirmDialog({
        title: 'Change the song you copy from?', body: 'The choices you have made will be lost.', confirmLabel: 'Change', danger: false,
    }))) {
        if (select) select.value = state.data.sourceId;
        return;
    }
    state.touched = {};
    state.suggested = {};
    state.source = songId;
    state.sourceChosen = true;
    setUrl();
    load({ focusId: 'ls-source' });
}

function renderSource() {
    const data = state.data;
    const select = el('select', { id: 'ls-source', className: 'form-select' });
    for (const [id, s] of Object.entries(data.songs)) {
        select.append(el('option', { value: id, selected: id === data.sourceId },
            songTitle(s) + (id === data.suggestedSourceId ? ' (Suggested)' : '')));
    }
    select.addEventListener('change', () => changeSource(select.value, select));
    const source = data.songs[data.sourceId];
    return el('section', { className: 'card-admin p-3 mb-3' },
        el('label', { className: 'form-label', for: 'ls-source' }, 'Copy from'),
        select,
        el('div', { className: 'd-flex flex-wrap gap-2 align-items-center mt-2' },
            editorLink(data.sourceId),
            source.note && el('span', { className: 'badge text-bg-secondary' }, source.note),
            state.subset && button('Choose different copies', {}, () => { state.subset = null; load(); })));
}

/** A choice changed, so the preview on screen no longer describes it. */
function setChoices(patch) {
    for (const [songId, rows] of Object.entries(patch)) {
        for (const [key, action] of Object.entries(rows)) {
            (state.touched[songId] = state.touched[songId] || {})[key] = action;
            const select = state.selects.get(`${songId}|${key}`);
            if (select) select.value = action;
        }
    }
    dropPreview();
}

function whatToDo(songId, key, id, describedBy) {
    const row = (state.open[songId] || {})[key];
    if (!row) return el('span', { className: 'small' }, state.planFailed ? 'The choices could not be loaded.' : 'Cannot be copied');
    const select = el('select', { id, className: 'form-select form-select-sm', ...(describedBy ? { 'aria-describedby': describedBy } : {}) },
        el('option', { value: '' }, 'Leave as it is'),
        ...Object.keys(row.offers).map((action) => el('option', { value: action }, ACTION_LABELS[action] || action)));
    select.value = chosenAction(state.touched, state.suggested, songId, key);
    select.addEventListener('change', () => setChoices({ [songId]: { [key]: select.value } }));
    state.selects.set(`${songId}|${key}`, select);
    return el('div', {},
        el('label', { className: 'visually-hidden', for: id }, `What to do: ${labelOf(key)}, ${songName(state.data.songs[songId])}`),
        select);
}

/** The planner's warning and note for one detail, in words. */
function detailNotes(songId, key, id) {
    const row = (state.plan[songId] || {})[key];
    if (!row || (!row.warning && !row.note)) return null;
    return el('div', { id, className: 'small fw-normal' },
        row.warning && el('div', {}, el('i', { className: 'bi bi-exclamation-triangle me-1', 'aria-hidden': 'true' }), `Check: ${row.warning}`),
        row.note && el('div', {}, row.note));
}

function differenceTable(songId, keys, card) {
    const data = state.data;
    const song = data.songs[songId];
    const source = data.songs[data.sourceId];
    const head = (label, key) => el('th', { scope: 'col', 'data-col-priority': 'primary', 'data-sort-key': key, 'data-sort-type': 'text' }, label);
    /* `data-label` names each value in the phone layout; the roles keep it a table to screen readers there. */
    const cell = (label, ...children) => el('td', { 'data-col-priority': 'primary', 'data-label': label, role: 'cell' }, ...children);
    const rows = keys.map((key, i) => {
        const notes = state.canCopy ? detailNotes(songId, key, `ls-note-${card}-${i}`) : null;
        return el('tr', { role: 'row' },
        el('th', { scope: 'row', role: 'rowheader', 'data-col-priority': 'primary', 'data-sort-value': labelOf(key) },
            el('div', {}, labelOf(key)),
            notes,
            button('This difference is correct', {
                id: `ls-mark-${songId}-${i}`,
                'aria-label': `This difference is correct: ${labelOf(key)}, ${songName(song)}`,
            }, () => save(songId, { field: key, accepted: true }, `${labelOf(key)} marked as correct.`))),
        cell('In this copy', valueBlock(key, song)),
        cell('In the song you copy from', valueBlock(key, source)),
        state.canCopy ? cell('What to do', whatToDo(songId, key, `ls-do-${card}-${i}`, notes && notes.id)) : null);
    });
    return el('div', { className: 'table-responsive' },
        el('table', { role: 'table', className: 'table table-sm align-top mb-2 cp-sortable admin-table-responsive ls-table' },
            el('caption', { className: 'visually-hidden' }, `How ${songTitle(song)} differs from the song you copy from`),
            el('thead', {}, el('tr', {}, head('Detail', 'detail'), head('In this copy', 'copy'), head('In the song you copy from', 'source'),
                state.canCopy ? el('th', { scope: 'col', 'data-col-priority': 'primary' }, 'What to do') : null)),
            el('tbody', {}, ...rows)));
}

function markedList(songId, keys, open) {
    const data = state.data;
    const song = data.songs[songId];
    const items = keys.map((key) => {
        const mark = (data.accepted[songId] || {})[key] || {};
        return el('li', { className: 'mb-2' },
            el('strong', {}, labelOf(key)),
            el('div', { className: 'small' }, 'In this copy: ', valueLines(key, song.values[key], song).join('; ')),
            el('div', { className: 'small' }, 'In the song you copy from: ',
                valueLines(key, data.songs[data.sourceId].values[key], data.songs[data.sourceId]).join('; ')),
            el('div', { className: 'small text-secondary' }, `Marked by ${mark.by || 'someone whose account has gone'}, `,
                mark.at ? timeElement(mark.at) : null),
            button('Take back', { 'aria-label': `Take back: ${labelOf(key)}, ${songName(song)}` },
                () => save(songId, { field: key, accepted: false }, `${labelOf(key)} is no longer marked as correct.`)));
    });
    return el('details', { className: 'mb-2', open },
        el('summary', {}, `Marked as correct (${keys.length})`), el('ul', { className: 'list-unstyled mt-2' }, ...items));
}

function matchingList(songId, matching) {
    const song = state.data.songs[songId];
    return el('details', {},
        el('summary', {}, 'Show matching details'),
        el('dl', { className: 'row small mt-2 mb-0' }, ...matching.flatMap(({ key, unavailable }) => [
            el('dt', { className: 'col-sm-4' }, labelOf(key)),
            el('dd', { className: 'col-sm-8' }, unavailable ? 'Not available on this site yet' : valueBlock(key, song)),
        ])));
}

function renderCard(songId, summary, index) {
    const data = state.data;
    const song = data.songs[songId];
    const model = cardModel(data, songId);
    const translation = song.answers.words.from === 'translation';
    return el('section', { className: 'card-admin p-3 mb-3', 'data-song': songId },
        el('h2', { className: 'h6' }, songTitle(song)),
        el('div', { className: 'd-flex flex-wrap gap-2 align-items-center mb-2' },
            editorLink(songId),
            song.note && el('span', { className: 'badge text-bg-secondary' }, song.note),
            translation && el('span', { className: 'badge text-bg-secondary' }, 'Translation')),
        model.open.length ? differenceTable(songId, model.open, index) : el('p', { className: 'small' }, 'Nothing here differs that is not marked as correct.'),
        model.nothingToAdd && el('p', { className: 'small' }, 'The other song has nothing to add. ',
            button('Copy from this one instead', { 'aria-label': `Copy from this one instead: ${songTitle(song)}` }, () => changeSource(songId))),
        model.marked.length ? markedList(songId, model.marked, summary === 'all_marked') : null,
        model.matching.length ? matchingList(songId, model.matching) : null);
}

/** The two sets of words side by side (stacked on a phone). No match score is shown (D-183). */
async function toggleWords(songId, toggle, panel) {
    if (toggle.getAttribute('aria-expanded') === 'true') {
        toggle.setAttribute('aria-expanded', 'false');
        panel.hidden = true;
        return;
    }
    toggle.setAttribute('aria-expanded', 'true');
    panel.hidden = false;
    panel.replaceChildren(el('p', { className: 'small' }, 'Loading the words'));
    const source = state.data.sourceId;
    const ids = state.subset ? '&song_ids=' + state.subset.map(encodeURIComponent).join(',') : '';
    const reply = await call('/api?action=admin_linked_details&song=' + encodeURIComponent(state.song)
        + '&source=' + encodeURIComponent(source) + '&words=' + encodeURIComponent(songId) + ids);
    if (!panel.isConnected) return;
    if (readState(reply.status, reply.data).kind !== 'ok' || !reply.data.words) {
        panel.replaceChildren(el('p', { className: 'small' }, 'The words could not be loaded. Close this and try again.'));
        announce('The words could not be loaded.');
        return;
    }
    const column = (id, heading) => {
        const lines = reply.data.words[id] || [];
        return el('div', { className: 'col-12 col-md-6' },
            el('h4', { className: 'h6' }, heading),
            lines.length ? el('div', { className: 'ls-words small' }, lines.join('\n')) : el('p', { className: 'small' }, 'No words.'));
    };
    panel.replaceChildren(el('div', { className: 'row g-3 mt-1' },
        column(songId, `This copy (${songName(state.data.songs[songId])})`),
        column(source, `The song you copy from (${songName(state.data.songs[source])})`)));
    announce('Words shown.');
}

function answerGroup(songId, kind, index) {
    const data = state.data;
    const song = data.songs[songId];
    const current = song.answers[kind];
    const title = kind === 'words' ? 'Words' : 'Music';
    const buttons = answerButtons(kind, current).map(({ value, label, pressed }) => {
        const id = `ls-${kind}-${index}-${value}`;
        return button(label, {
            id,
            className: 'btn btn-sm ' + (pressed ? 'btn-primary' : 'btn-outline-secondary'),
            'aria-pressed': String(pressed),
            'aria-label': `${label}: ${title.toLowerCase()}, ${songName(song)}`,
        }, () => save(songId, { kind, answer: value }, 'Answer saved.', id));
    });
    const tuneFacts = kind === 'music' && el('p', { className: 'small mb-1' },
        `Tune in this copy: ${valueLines('tune', song.values.tune, song).join(' ')}. Tune in the song you copy from: `
        + `${valueLines('tune', data.songs[data.sourceId].values.tune, data.songs[data.sourceId]).join(' ')}.`);
    return el('div', { className: 'mb-2' },
        el('h4', { className: 'h6 mb-1' }, title),
        ...answerSentences(kind, current).map((text) => el('p', { className: 'small mb-1' }, text)),
        tuneFacts,
        buttons.length ? el('div', { className: 'd-flex flex-wrap gap-2', role: 'group', 'aria-label': `${title}: ${songName(song)}` }, ...buttons) : null);
}

function renderAnswers(ids) {
    return el('section', { className: 'card-admin p-3 mb-3' },
        el('h2', { className: 'h6' }, 'Are the words the same? Is the music the same?'),
        ...ids.map((songId, index) => {
            const panel = el('div', { id: `ls-words-panel-${index}`, hidden: true });
            const toggle = button('Look at the words', {
                'aria-expanded': 'false', 'aria-controls': panel.id,
                'aria-label': `Look at the words: ${songTitle(state.data.songs[songId])}`,
            }, () => toggleWords(songId, toggle, panel));
            return el('div', { className: 'border-top pt-2 mt-2' },
                el('h3', { className: 'h6' }, songTitle(state.data.songs[songId])),
                answerGroup(songId, 'words', index),
                answerGroup(songId, 'music', index),
                toggle, panel);
        }));
}

function render() {
    const data = state.data;
    const ids = otherSongIds(data);
    const summary = setSummary(data);
    const note = { same: 'These songs have the same details.', all_marked: 'Every difference here is marked as correct.' }[summary];
    state.selects = new Map();
    state.previewBox = null;
    const copying = state.canCopy && summary === 'differs';
    if (copying) state.previewBox = el('section', { className: 'card-admin p-3 mb-3', id: 'ls-preview-box' });
    body.replaceChildren(
        renderSource(),
        ...(note ? [el('p', { className: 'alert alert-success' }, note)] : []),
        ...ids.map((id, index) => renderCard(id, summary, index)),
        renderAnswers(ids),
        ...(copying && Object.keys(state.open).length ? [renderChooseForAll()] : []),
        ...(copying ? [state.previewBox] : []),
        renderHistory(),
        ...(state.canConfirm ? [renderPublicDomain()] : []),
        renderJoin());
    drawPreview();
    bootSortableTables();
    armUnsaved();
}

/* ------------------------------------------------------------------ choosing and copying */

function renderChooseForAll() {
    const keys = (state.data.fields || []).map((f) => f.key)
        .filter((key) => Object.values(state.open).some((rows) => rows[key]));
    const detail = el('select', { id: 'ls-all-detail', className: 'form-select' },
        ...keys.map((key) => el('option', { value: key }, labelOf(key))));
    const action = el('select', { id: 'ls-all-action', className: 'form-select' });
    const fill = () => {
        const offered = Object.keys(ACTION_LABELS).filter((a) => Object.values(state.open).some((rows) => rows[detail.value] && rows[detail.value].offers[a] !== undefined));
        action.replaceChildren(...offered.map((a) => el('option', { value: a }, ACTION_LABELS[a])), el('option', { value: '' }, 'Leave as it is'));
    };
    detail.addEventListener('change', fill);
    fill();
    const apply = (key, value, said) => {
        const patch = chooseForAll(state.open, key, value);
        setChoices(patch);
        announce(said(Object.keys(patch).length));
    };
    return el('section', { className: 'card-admin p-3 mb-3' },
        el('h2', { className: 'h6' }, 'Choose for all copies'),
        el('div', { className: 'row g-2' },
            el('div', { className: 'col-12 col-sm-6' }, el('label', { className: 'form-label', for: detail.id }, 'Detail'), detail),
            el('div', { className: 'col-12 col-sm-6' }, el('label', { className: 'form-label', for: action.id }, 'What to do'), action)),
        el('div', { className: 'd-flex flex-wrap gap-2 mt-2' },
            button('Set on every copy that offers it', { id: 'ls-all-set' },
                () => apply(detail.value, action.value, (n) => `Set on ${n} ${n === 1 ? 'copy' : 'copies'}.`)),
            button('Leave everything as it is', { id: 'ls-all-none' },
                () => apply(null, '', () => 'Everything is left as it is.'))));
}

/** Throw the preview away: the copy button stays off until there is a new one. */
function dropPreview() {
    state.choiceGeneration++;
    if (!state.preview) return;
    state.preview = null;
    drawPreview();
}

function previewTable(songId, fields) {
    const song = state.data.songs[songId];
    const keys = (state.data.fields || []).map((f) => f.key).filter((key) => fields[key]);
    const head = (label, key) => el('th', { scope: 'col', 'data-col-priority': 'primary', 'data-sort-key': key, 'data-sort-type': 'text' }, label);
    const cell = (label, ...children) => el('td', { 'data-col-priority': 'primary', 'data-label': label, role: 'cell' }, ...children);
    const value = (key, held) => el('div', {}, ...valueLines(key, held, song).map((line) => el('div', {}, line)));
    return el('div', {},
        el('h3', { className: 'h6 mt-3' }, songTitle(song)),
        el('div', { className: 'table-responsive' },
            el('table', { role: 'table', className: 'table table-sm align-top mb-0 cp-sortable admin-table-responsive ls-table' },
                el('caption', { className: 'visually-hidden' }, `What would change in ${songTitle(song)}`),
                el('thead', {}, el('tr', {}, head('Detail', 'detail'), head('Before', 'before'), head('After', 'after'))),
                el('tbody', {}, ...keys.map((key) => {
                    const row = state.preview.plan[songId][key];
                    return el('tr', { role: 'row' },
                        el('th', { scope: 'row', role: 'rowheader', 'data-col-priority': 'primary', 'data-sort-value': labelOf(key) },
                            el('div', {}, labelOf(key)),
                            row.warning && el('div', { className: 'small fw-normal' },
                                el('i', { className: 'bi bi-exclamation-triangle me-1', 'aria-hidden': 'true' }), `Check: ${row.warning}`)),
                        cell('Before', value(key, row.before)),
                        cell('After', value(key, row.after)));
                })))));
}

function drawPreview() {
    const box = state.previewBox;
    if (!box) return;
    const heading = el('h2', { className: 'h6', id: 'ls-preview-title', tabIndex: -1 }, 'Preview and copy');
    if (state.planFailed) {
        box.replaceChildren(heading, el('p', { className: 'small' }, 'The choices could not be loaded.'),
            button('Try again', {}, () => load()));
        return;
    }
    const preview = state.preview;
    const warnings = warningMessages(preview);
    const copy = button(preview ? `Copy ${sizeOf(preview.choices)}` : 'Copy', { id: 'ls-copy', className: 'btn btn-primary', disabled: !preview }, () => copyNow());
    box.replaceChildren(...[
        heading,
        el('p', { className: 'small' }, preview ? `Nothing has been copied yet. This is what would change, copying from ${sourceName(preview.sourceId)}.`
            : 'Choose what to copy above, then look at the preview. Nothing is copied until you press Copy.'),
        warnings.length ? el('div', { className: 'alert alert-warning', id: 'ls-warnings' }, ...warnings.map((text) => el('p', { className: 'mb-1' }, text))) : null,
        ...(preview ? Object.entries(preview.choices).map(([songId, fields]) => previewTable(songId, fields)) : []),
        el('div', { className: 'd-flex flex-wrap gap-2 mt-3' }, button('Preview', { id: 'ls-preview' }, () => previewNow()), copy),
    ].filter(Boolean));
    if (preview) bootSortableTables();
}

const blockedLines = (blocked) => (blocked || []).map((b) => `${nameOf(b.songId)}, ${labelOf(b.field)}${b.why ? ': ' + b.why : ''}`);

const NOTHING_CHOSEN = 'Choose at least one detail to copy.';

async function previewNow() {
    if (state.busy || !state.data) return;
    const choices = chosenChoices(state.open, state.suggested, state.touched);
    if (Object.keys(choices).length === 0) {
        say(NOTHING_CHOSEN, { kind: 'warning', focus: true });
        return;
    }
    const release = hold();
    const asked = ++state.choiceGeneration;
    const reply = await post('admin_linked_details_preview', { sourceId: state.data.sourceId, songIds: Object.keys(state.data.songs), choices });
    release();
    if (asked !== state.choiceGeneration) return;
    const kind = previewState(reply.status, reply.data);
    if (kind === 'ok') {
        state.preview = reply.data;
        quiet();
        drawPreview();
        announce(`Preview ready: ${sizeOf(reply.data.choices)}.`);
        document.getElementById('ls-preview-title').focus();
        return;
    }
    if (kind === 'reload') {
        await load({ message: 'These songs changed. Here they are now.', kind: 'warning', items: blockedLines(reply.data && reply.data.blocked) });
        return;
    }
    say({
        nothing: NOTHING_CHOSEN,
        signed_out: 'You have been signed out. Your choices are still here.',
        forbidden: 'You do not have permission to do this.',
        csrf: 'The page has expired. Reload it and try again.',
        not_ready: 'This site’s database needs an update first.',
        failed: 'The preview could not be made. Please try again.',
    }[kind], { kind: 'danger', focus: true, extra: kind === 'signed_out' ? [signInLink()] : [] });
}

async function copyNow() {
    const preview = state.preview;
    if (state.busy || !preview) return;
    state.busy = true;    // a second press while the question is up does nothing
    const yes = await confirmDialog({ title: 'Copy these details?', body: confirmBody(preview, sourceName(preview.sourceId)), confirmLabel: `Copy ${sizeOf(preview.choices)}`, danger: false });
    state.busy = false;
    if (!yes || state.preview !== preview) return;
    const release = hold();
    const reply = await post('admin_linked_details_apply', applyBody(preview));
    const result = applyState(reply.status, reply.data);
    const data = reply.data || {};
    const blocked = blockedLines(data.blocked);
    if (!result.keepPreview) state.preview = null;
    if (result.reload) {
        state.busy = false;
        if (result.kind === 'copied') {
            state.touched = {};
            state.suggested = {};
            const batchId = data.batchId;
            await load({ message: `Copied ${sizeOf(data.changed)}.`, extra: [button('Undo', { id: 'ls-undo-now' }, () => undo(batchId, false))] });
            return;
        }
        const message = {
            changed: `Nothing was copied. These songs changed since your preview: ${(data.songs || []).map(nameOf).join(', ')}. Preview again.`,
            not_as_previewed: 'Nothing was copied, because the result would not match the preview. Preview again.',
            not_offered: 'Nothing was copied. These cannot be done:',
            gone: 'Nothing was copied.',
            unknown: 'We could not tell whether the copy finished. Look at History below before trying again.',
        }[result.kind];
        await load({ message, kind: 'warning', items: result.kind === 'not_offered' ? blocked : [] });
        return;
    }
    release();
    drawPreview();
    say({
        nothing: NOTHING_CHOSEN,
        stopped: 'Nothing was copied. This stopped it:',
        refused: 'Nothing was copied.',
        signed_out: 'You have been signed out. Nothing was copied.',
        forbidden: 'You do not have permission to do this.',
        csrf: 'The page has expired. Reload it and try again.',
        not_ready: 'This site’s database needs an update first.',
        failed: 'Nothing was copied. Please try again.',
    }[result.kind], { kind: 'danger', focus: true, items: result.kind === 'stopped' ? blocked : [],
        extra: result.kind === 'signed_out' ? [signInLink()] : [] });
}

/* ------------------------------------------------------------------ history and undo */

/** Undo one copy. From the history it asks first; straight after copying it does not. */
async function undo(batchId, ask) {
    if (state.busy) return;
    if (ask) {
        state.busy = true;
        const yes = await confirmDialog({
            title: 'Undo this copy?', body: 'Details that have not been changed since will go back to what they were.', confirmLabel: 'Undo', danger: false,
        });
        state.busy = false;
        if (!yes) return;
    }
    const release = hold();
    const reply = await post('admin_linked_details_undo', { batchId });
    const result = undoState(reply.status, reply.data);
    if (result.reload) {
        state.busy = false;
        if (result.kind === 'done') {
            const message = undoMessage(reply.data);
            await load({
                message: message.text,
                kind: message.again || !message.text.startsWith('Undone') ? 'warning' : 'success',
                items: [...message.items, ...(reply.data.notes || [])],
                extra: message.again ? [button('Undo', { id: 'ls-undo-now' }, () => undo(batchId, false))] : [],
            });
            return;
        }
        await load({ message: {
            already: 'This was already undone.',
            gone: 'That copy is no longer there.',
            unknown: 'We could not tell whether the undo finished. Look at History below.',
        }[result.kind], kind: 'warning' });
        return;
    }
    release();
    say({
        signed_out: 'You have been signed out. Nothing was put back.',
        forbidden: 'You do not have permission to do this.',
        csrf: 'The page has expired. Reload it and try again.',
        not_ready: 'This site’s database needs an update first.',
        failed: 'Nothing was put back. Please try again.',
    }[result.kind], { kind: 'danger', focus: true, extra: result.kind === 'signed_out' ? [signInLink()] : [] });
}

function renderHistory() {
    const batches = state.data.batches || [];
    const items = batches.map((batch) => {
        const model = batchModel(batch, labelOf);
        const who = batch.createdByName || 'someone whose account has gone';
        const from = batch.sourceSongId ? nameOf(batch.sourceSongId) : 'a song since removed';
        return el('li', { className: 'border-top pt-2 mt-2' },
            el('div', {}, `${who}, `, timeElement(batch.createdAt)),
            el('div', { className: 'small' }, `From ${from} to ${model.songs.map((s) => nameOf(s.songId)).join(', ')}.`,
                batch.status === 'undone' ? ' Undone.' : ''),
            el('ul', { className: 'small mb-1' }, ...model.songs.map((s) => el('li', {}, `${nameOf(s.songId)}: ${s.details.join(', ')}`))),
            state.canCopy && model.canUndo ? button('Undo', {
                'aria-label': `Undo the copy from ${from} by ${who}`, 'data-undo': String(batch.id),
            }, () => undo(batch.id, true)) : null);
    });
    return el('section', { className: 'card-admin p-3 mb-3' },
        el('h2', { className: 'h6', id: 'ls-history-title' }, 'History'),
        items.length ? el('ul', { className: 'list-unstyled mb-0' }, ...items)
            : el('p', { className: 'small mb-0' }, 'No details have been copied between these songs.'));
}

/* ------------------------------------------------------------------ out of copyright */

const PD_HALVES = [['words', 'lyrics', 'words'], ['music', 'music', 'music']];   // screen key, request word, label

/** Which copies are confirmed out of copyright, and the two buttons that confirm (plan section 6). */
function renderPublicDomain() {
    const songs = Object.entries(state.data.songs);
    const boxes = { words: [], music: [] };
    const head = (label, key) => el('th', { scope: 'col', 'data-col-priority': 'primary', 'data-sort-key': key, 'data-sort-type': 'text' }, label);
    const cell = (songId, song, key, label) => {
        const held = pdCell((song.publicDomain || {})[key]);
        const attrs = { 'data-col-priority': 'primary', 'data-label': label === 'words' ? 'Words' : 'Music', role: 'cell' };
        if (held === 'confirmed') {
            return el('td', attrs, el('div', {}, 'Confirmed'), button('Take back', { id: `ls-pd-back-${key}-${songId}`,
                className: 'btn btn-sm btn-outline-secondary', 'aria-label': `Take back ${label} confirmation: ${songName(song)}` },
            () => takeBack(label === 'words' ? 'lyrics' : 'music', label, songId)));
        }
        if (held === 'unmarked') return el('td', attrs, el('div', {}, 'Not marked'), el('div', { className: 'small' }, 'Mark this in the editor first'));
        const input = el('input', { type: 'checkbox', className: 'form-check-input', id: `ls-pd-${key}-${songId}`, value: songId });
        /* A tick survives the set being read again, but only while the song is as it was. */
        input.checked = state.pdTicks[key].get(songId) === song.fingerprint;
        input.addEventListener('change', () => rememberTicks(key, [input]));
        boxes[key].push(input);
        return el('td', attrs, el('div', {}, 'Marked, not confirmed'), el('div', { className: 'form-check ls-pick' }, input,
            el('label', { className: 'form-check-label', for: input.id }, el('span', { 'aria-hidden': 'true' }, 'Tick to confirm'),
                el('span', { className: 'visually-hidden' }, `Confirm ${label}: ${songName(song)}`))));
    };
    const rows = songs.map(([songId, song]) => el('tr', { role: 'row' },
        el('th', { scope: 'row', role: 'rowheader', 'data-col-priority': 'primary', 'data-sort-value': songTitle(song) },
            el('div', {}, songTitle(song)), editorLink(songId)),
        ...PD_HALVES.map(([key, , label]) => cell(songId, song, key, label)),
        el('td', { 'data-col-priority': 'primary', 'data-label': 'Copyright', role: 'cell', className: 'small' },
            ...copyrightLines(song).map((line) => el('div', {}, line)))));
    const confirmButton = ([key, which, label]) => button(`Confirm ${label}`, { id: `ls-pd-${key}`, className: 'btn btn-sm btn-primary' }, () => {
        const ids = boxes[key].filter((b) => b.checked).map((b) => b.value);
        if (ids.length === 0) {
            say(`Tick at least one song whose ${label} you want to confirm.`, { kind: 'warning', focus: true });
            return;
        }
        for (const [half] of PD_HALVES) rememberTicks(half, boxes[half]);
        confirmPublicDomain('confirm', which, label, ids,
            { fingerprints: Object.fromEntries(ids.map((id) => [id, state.data.songs[id].fingerprint])) });
    });
    return el('section', { className: 'card-admin p-3 mb-3', id: 'ls-pd' },
        el('h2', { className: 'h6' }, 'Out of copyright'),
        el('p', { className: 'small' }, 'Confirm only what you have checked. Copying details never confirms anything.'),
        el('div', { className: 'table-responsive' },
            el('table', { role: 'table', className: 'table table-sm align-top mb-2 cp-sortable admin-table-responsive ls-table' },
                el('caption', { className: 'visually-hidden' }, 'Which copies are confirmed out of copyright'),
                el('thead', {}, el('tr', {}, head('Song', 'song'), head('Words', 'words'), head('Music', 'music'),
                    head('Copyright text', 'copyright'))),
                el('tbody', {}, ...rows))),
        el('div', { className: 'd-flex flex-wrap gap-2' }, ...PD_HALVES.map(confirmButton)));
}

function rememberTicks(half, boxes) {
    for (const box of boxes) {
        if (box.checked) state.pdTicks[half].set(box.value, state.data.songs[box.value].fingerprint);
        else state.pdTicks[half].delete(box.value);
    }
}

function copyrightLines(song) {
    if (song.unavailable && song.unavailable.copyright) return [song.unavailable.copyright];
    return valueLines('copyright', song.values.copyright || {}, song);
}

/** Take back a confirmation, whoever made it, after asking. */
async function takeBack(which, label, songId) {
    if (state.busy) return;
    state.busy = true;    // a second press while the question is up does nothing
    const yes = await confirmDialog({ title: 'Take back this confirmation?', danger: false, confirmLabel: 'Take back',
        body: `The ${label} of ${nameOf(songId)} will no longer count as confirmed out of copyright.` });
    state.busy = false;
    if (yes) confirmPublicDomain('unconfirm', which, label, [songId]);
}

/**
 * Confirm one half; undo that (`extra.stamps`); or take a confirmation back. It is never sent again
 * by itself. An Undo that did not clearly work stays on offer: the server removes only what that
 * confirmation made, so pressing it again is safe.
 */
async function confirmPublicDomain(op, which, label, songIds, extra = {}) {
    if (state.busy) return;
    const half = which === 'lyrics' ? 'words' : 'music';
    const release = hold();
    const reply = await post('admin_pd_confirm', pdBody(op, which, songIds, extra));
    const result = pdState(reply.status, reply.data);
    const undoButton = (ids, stamps) => button('Undo', { id: 'ls-undo-pd' }, () => confirmPublicDomain('unconfirm', which, label, ids, { stamps }));
    const again = extra.stamps ? [undoButton(songIds, extra.stamps)] : [];
    const many = (n) => `${n} ${n === 1 ? 'song' : 'songs'}`;
    const noLonger = (n) => `The ${label} of ${many(n)} ${label === 'words' ? 'are' : 'is'} no longer confirmed.`;
    if (result === 'ok') {
        state.busy = false;
        const changed = Array.isArray(reply.data.changed) ? reply.data.changed.map(String) : [];
        let message;
        let kind = 'success';
        if (op === 'confirm') {
            for (const id of changed) state.pdTicks[half].delete(id);
            message = changed.length ? `Confirmed the ${label} of ${many(changed.length)}.` : 'Nothing needed confirming.';
        } else if (extra.stamps) {
            const left = songIds.length - changed.length;
            if (changed.length === 0) message = 'Nothing was undone. It has changed since you confirmed it.';
            else message = `Undone. ${noLonger(changed.length)}${left ? ` ${many(left)} left as they are: changed since you confirmed them.` : ''}`;
            if (left) kind = 'warning';
        } else {
            message = changed.length ? `Taken back. ${noLonger(changed.length)}` : 'Nothing needed taking back.';
        }
        await load({ message, kind, extra: op === 'confirm' && changed.length ? [undoButton(changed, reply.data.stamps || {})] : [] });
        return;
    }
    if (result === 'unknown') {
        state.busy = false;
        await load({ message: 'We could not tell whether it was saved. Here is how it is now.', kind: 'warning', extra: again });
        return;
    }
    if (result === 'changed') {
        state.busy = false;
        const names = (reply.data.songs || []).map((id) => nameOf(String(id))).join(', ');
        await load({ message: `Nothing was confirmed. These changed since they were shown: ${names}. Check them and tick again.`, kind: 'warning' });
        return;
    }
    release();
    say({
        signed_out: 'You have been signed out. Nothing was changed.',
        forbidden: 'You do not have permission to do this.',
        csrf: 'The page has expired. Reload it and try again.',
        not_ready: 'This site’s database needs an update first.',
        refused: 'Nothing was changed.',
    }[result], { kind: 'danger', focus: true, extra: [...(result === 'signed_out' ? [signInLink()] : []), ...again] });
}

/* ------------------------------------------------------------------ joining with another set */

/** "Join with another song": pick a song, see both sets, then say yes. */
function renderJoin() {
    const input = el('input', { type: 'text', id: 'ls-join-search', className: 'form-control', autocomplete: 'off' });
    const result = el('div', { id: 'ls-join-result', tabIndex: -1 });
    const section = el('section', { className: 'card-admin p-3 mb-3' },
        el('h2', { className: 'h6' }, 'Join with another song'),
        el('p', { className: 'small' }, 'If another set of linked songs is the same hymn, the two sets can be joined. You see both before anything changes.'),
        el('label', { className: 'form-label', for: input.id }, 'Find a song in the other set'),
        input, result);
    const clear = () => {
        state.join = null;
        state.joinGeneration++;
        result.replaceChildren();
    };
    input.addEventListener('input', () => { if (state.join && input.value !== state.join.label) clear(); });
    const songId = state.data.sourceId;
    if (window.iHymnsPlaceSearch) {
        window.iHymnsPlaceSearch.attach(input, {
            minChars: 2,
            pickMode: 'value',
            noun: { singular: 'song', plural: 'songs' },
            searchUrl: (term) => '/manage/editor/api2?action=song_search&q=' + encodeURIComponent(term) + '&limit=20&exclude=' + encodeURIComponent(songId),
            parseResults: (d) => (d.songs || []).map((s) => ({
                id: s.id, display_name: s.title, hint: s.songbook + (s.number ? ' ' + s.number : ''),
            })),
            onSelect: (picked) => {
                state.join = { id: picked.id, label: picked.display_name };
                input.value = picked.display_name;
                previewJoin(result);
            },
        });
    } else {
        input.disabled = true;
        result.append(el('p', { className: 'small' }, 'The song search could not be loaded. Reload the page.'));
    }
    /* The set was read again because the links had changed: show the two sets as they are now. */
    if (state.join) {
        input.value = state.join.label;
        queueMicrotask(() => previewJoin(result, false));
    }
    return section;
}

/** One message about joining, read out, with the focus on it unless something else was just said. */
function joinSay(box, text, focus = true, ...extra) {
    box.replaceChildren(el('p', { className: 'small mt-2 mb-2' }, text), ...extra);
    announce(text);
    if (focus) box.focus();
}

/** Is this song already one of the set on screen (also a copy not shown, in a very large set)? */
function inThisSet(songId) {
    const wanted = songId.toLowerCase();
    return [...Object.keys(state.data.songs), ...(state.members || [])].some((id) => id.toLowerCase() === wanted);
}

const JOIN_PROBLEMS = {
    not_found: 'That song could not be found. Choose another.',
    busy: 'Other songs are being linked just now. Nothing was changed. Try again.',
    signed_out: 'You have been signed out. Nothing was changed.',
    forbidden: 'You do not have permission to do this.',
    csrf: 'The page has expired. Reload it and try again.',
    not_ready: 'This site’s database needs an update first.',
};
const sameBook = (lead, data) => `${lead} a song from ${(data && data.songbook) || 'the same songbook'}. Two songs in one songbook cannot be linked.`;

/** Say why a join or a link did not happen. */
function joinProblem(box, kind, data, lead, focus = true) {
    const text = kind === 'same_songbook' ? sameBook(lead, data) : (JOIN_PROBLEMS[kind] || 'Nothing was changed. Please try again.');
    const retry = kind === 'failed' || kind === 'busy' ? [button('Try again', {}, () => previewJoin(box))] : [];
    joinSay(box, text, focus, ...retry, ...(kind === 'signed_out' ? [signInLink()] : []));
}

/** Ask what joining would do. Nothing is written. */
async function previewJoin(box, focus = true) {
    const picked = state.join;
    const source = state.data && state.data.sourceId;
    if (!picked || !source) return;
    const generation = ++state.joinGeneration;
    box.replaceChildren(el('p', { className: 'small mt-2' }, 'Looking at both sets'));
    const songIds = [source, picked.id];
    const reply = await post('admin_song_link_join', { song_ids: songIds });
    if (generation !== state.joinGeneration || !box.isConnected) return;
    const kind = joinState(reply.status, reply.data, true);
    if (kind === 'ok') {
        renderJoinPreview(box, songIds, reply.data, focus);
    } else if (kind === 'not_two_groups') {
        if (inThisSet(picked.id)) joinSay(box, 'These songs are already linked.', focus);
        else await offerLink(box, songIds, generation, focus);
    } else {
        joinProblem(box, kind, reply.data, 'Both sets have', focus);
    }
}

/** The same songs, in any order and either case. `shown` is null when no such list was drawn. */
function sameSongs(shown, now) {
    const key = (ids) => ids.map((id) => String(id).toLowerCase()).sort().join('|');
    return !!shown && key(shown) === key(now);
}

/** One song's set as it is now, without changing what is on screen. */
const readSet = (songId) => call('/api?action=admin_linked_details&song=' + encodeURIComponent(songId));

/** A read that got no usable answer offers "Try again". */
const unread = (kind) => (kind === 'network' || kind === 'server_error' ? 'failed' : kind);

/**
 * Only one of the two songs is in a set. Which one? Someone else may have unlinked the song on
 * screen since it was read, and then "Link" would add it to the picked song's set.
 */
async function offerLink(box, songIds, generation, focus) {
    const picked = state.join;
    const here = await readSet(songIds[0]);
    if (generation !== state.joinGeneration || !box.isConnected) return;
    const hereKind = readState(here.status, here.data).kind;
    const linkButton = (click) => button('Link', { id: 'ls-join-link', className: 'btn btn-sm btn-primary', 'aria-label': `Link: ${picked.label}` }, click);
    /* More than 51 copies: the reply lists them, and they must be the ones this screen was drawn from. */
    const otherSet = hereKind === 'too_many' && !sameSongs(state.members, readState(here.status, here.data).members);
    if (otherSet || (hereKind === 'ok' && here.data.groupId !== state.data.groupId)) {
        /* The set on screen is another one now: read it again, keeping the pick. */
        state.subset = null;
        await load({ message: 'These links changed while you were looking. Here they are now.', kind: 'warning' });
        return;
    }
    if (hereKind === 'ok' || hereKind === 'too_many') {
        joinSay(box, 'That song is not linked to anything yet. It can be linked to this set.', focus, linkButton(() => linkPicked(box, songIds)));
        return;
    }
    if (hereKind !== 'not_linked') {
        joinProblem(box, unread(hereKind), here.data, 'Both sets have', focus);
        return;
    }
    const other = await readSet(picked.id);
    if (generation !== state.joinGeneration || !box.isConnected) return;
    const otherKind = readState(other.status, other.data).kind;
    if (!['ok', 'too_many', 'not_linked'].includes(otherKind)) {
        joinProblem(box, unread(otherKind), other.data, 'Both sets have', focus);
        return;
    }
    const found = otherKind === 'ok' ? Object.values(other.data.songs).map(songTitle)
        : (otherKind === 'too_many' ? readState(other.status, other.data).members : []);
    const text = 'The song you were looking at is no longer linked to any other. ' + (found.length
        ? `The song you picked is in this set of ${found.length}. Linking adds your song to it:`
        : 'The song you picked is not linked either. Linking makes a new set of the two.');
    const ask = async () => {
        if (state.busy) return;
        state.busy = true;    // a second press while the question is up does nothing
        const yes = await confirmDialog({ title: 'Link these songs?', body: text.replace(/:$/, '.'), confirmLabel: 'Link', danger: false });
        state.busy = false;
        if (yes && generation === state.joinGeneration) linkPicked(box, songIds);
    };
    joinSay(box, text, focus, ...(found.length ? [list(found)] : []), linkButton(ask));
}

/** Both sets in full, then the button that joins them. */
function renderJoinPreview(box, songIds, preview, focus) {
    const sides = joinSides(preview, songIds[0]);
    const removed = new Set(preview.removed || []);
    const rows = (heading, ids) => [el('h3', { className: 'h6 mt-3 mb-1' }, heading), el('ul', { className: 'small mb-0' }, ...ids.map((id) => {
        const found = (preview.songs || {})[id];
        return el('li', {}, (found ? songTitle(found) : id) + (removed.has(id) ? ' (removed)' : ''));
    }))];
    box.replaceChildren(
        ...rows('This set', sides.here), ...rows('The other set', sides.there),
        button('Join these songs', { id: 'ls-join-go', className: 'btn btn-primary mt-3' }, () => joinNow(box, songIds, preview, sides)));
    announce(`Both sets are shown: ${sides.here.length} and ${sides.there.length}. Nothing has been joined yet.`);
    if (focus) box.focus();
}

/** Join, after asking. A join is never sent again by itself. */
async function joinNow(box, songIds, preview, sides) {
    if (state.busy) return;
    state.busy = true;    // a second press while the question is up does nothing
    const generation = state.joinGeneration;
    const yes = await confirmDialog({ title: 'Join these songs?', body: joinConfirm(sides), confirmLabel: 'Join', danger: false });
    state.busy = false;
    if (!yes || generation !== state.joinGeneration) return;
    const release = hold();
    const reply = await post('admin_song_link_join', joinBody(songIds, preview));
    const kind = joinState(reply.status, reply.data, false);
    if (kind === 'joined') {
        await reloadAfterJoin(`Joined. ${sides.here.length + sides.there.length} songs are now linked.`, 'success');
    } else if (kind === 'changed' || kind === 'not_two_groups') {
        /* The set on screen may have changed too: read it again, keeping the pick, which previews again. */
        state.busy = false;
        state.subset = null;
        await load({ message: 'These links changed while you were looking. Here they are now.', kind: 'warning' });
    } else if (kind === 'unknown') {
        await reloadAfterJoin('We could not tell whether they were joined. Here are the links as they are now.', 'warning');
    } else {
        release();
        joinProblem(box, kind, reply.data, 'Both sets have');
    }
}

/** Link a song that is in no set yet to this one. */
async function linkPicked(box, songIds) {
    if (state.busy) return;
    const release = hold();
    const reply = await post('admin_song_link', { song_ids: songIds });
    const kind = linkState(reply.status, reply.data);
    if (kind === 'linked') {
        await reloadAfterJoin('Linked. That song is now part of this set.', 'success');
    } else if (kind === 'other_set') {
        release();
        previewJoin(box);
    } else if (kind === 'unknown') {
        await reloadAfterJoin('We could not tell whether it was linked. Here are the links as they are now.', 'warning');
    } else {
        release();
        joinProblem(box, kind, reply.data, 'This set already has');
    }
}

/** The set has changed: forget the pick and read the whole set again. */
async function reloadAfterJoin(message, kind) {
    state.busy = false;
    state.join = null;
    state.subset = null;
    await load({ message, kind });
}

/* ------------------------------------------------------------------ leaving with choices not copied */

/**
 * The shared leave-page warning (the admin footer arms it). "Save" there cannot mean copy, which
 * is never done without a preview and a press: it makes the preview and stays on the page.
 */
let unsavedArmed = false;
function armUnsaved() {
    const shared = window.iHymnsUnsaved;
    if (unsavedArmed || !state.canCopy || !shared || !shared.registerSource) return;
    unsavedArmed = true;
    shared.registerSource({
        id: 'linked-songs',
        kind: 'editor',
        label: 'Choices not yet copied',
        isDirty: () => choicesDirty(state.suggested, state.touched),
        save: async () => { await previewNow(); return false; },
        discard: () => {
            state.touched = {};
            for (const [key, select] of state.selects) {
                const [songId, field] = key.split('|');
                select.value = chosenAction({}, state.suggested, songId, field);
            }
            dropPreview();
        },
    });
}

/* ------------------------------------------------------------------ more than 51 copies */

function renderChooser(members) {
    quiet();
    state.members = members;
    /* A source that was only suggested is not held, unless choices have been made against it. */
    const keep = state.sourceChosen || choicesDirty(state.suggested, state.touched);
    if (state.source && (!keep || !knownSource(state.source, members))) {
        state.source = '';
        state.sourceChosen = false;
        setUrl();
    }
    const mine = state.song.toLowerCase();
    const others = members.filter((id) => id.toLowerCase() !== mine);
    const boxes = others.map((id, i) => {
        const fixed = id.toLowerCase() === state.source.toLowerCase();
        const input = el('input', { type: 'checkbox', className: 'form-check-input', id: `ls-pick-${i}`, value: id, checked: fixed });
        input.dataset.fixed = fixed ? '1' : '';
        return { input, row: el('div', { className: 'form-check ls-pick' }, input, el('label', { className: 'form-check-label', for: input.id }, id)) };
    });
    const count = el('p', { className: 'small' });
    const go = button('Compare these copies', { className: 'btn btn-primary' }, () => {
        state.subset = chooserIds(state.song, state.source, boxes.filter((b) => b.input.checked).map((b) => b.input.value));
        load();
    });
    const update = () => {
        const chosen = boxes.filter((b) => b.input.checked).length;
        for (const { input } of boxes) input.disabled = input.dataset.fixed === '1' || (!input.checked && chosen >= MAX_OTHERS);
        count.textContent = `${chosen} of ${MAX_OTHERS} chosen.`;
        go.disabled = chosen === 0;
    };
    for (const { input } of boxes) input.addEventListener('change', update);
    const heading = el('h2', { className: 'h6', tabIndex: -1 }, `Choose up to ${MAX_OTHERS} copies to compare with this one.`);
    body.replaceChildren(el('section', { className: 'card-admin p-3' },
        heading,
        el('p', { className: 'small' }, `This set has ${members.length} songs, too many to check in one go.`),
        ...boxes.map((b) => b.row), count, go));
    update();
    announce(heading.textContent);
    heading.focus();
}

/* ------------------------------------------------------------------ the list of linked songs */

/** How many copies a row names before saying how many more there are. */
const COPIES_SHOWN = 10;

const listed = { all: false, rows: [], checked: 0, next: null, fields: [], generation: 0 };
const listBox = el('div', {});

function listRow(row) {
    const labels = Object.fromEntries(listed.fields.map((f) => [f.key, f.label]));
    const names = row.songs.slice(0, COPIES_SHOWN).map(songName).join(', ')
        + (row.songs.length > COPIES_SHOWN ? ` and ${row.songs.length - COPIES_SHOWN} more` : '');
    const differs = row.tooMany ? 'Too many copies to check in one go'
        : (row.differs.length ? row.differs.map((key) => labels[key] || key).join(', ') : 'Nothing');
    const cell = (label, ...children) => el('td', { 'data-col-priority': 'primary', 'data-label': label, role: 'cell' }, ...children);
    return el('tr', { role: 'row' },
        el('th', { scope: 'row', role: 'rowheader', 'data-col-priority': 'primary', 'data-sort-value': row.title }, row.title),
        cell('Copies', names),
        cell('Differs in', differs),
        cell('Compare', el('a', {
            href: '/manage/linked-songs?song=' + encodeURIComponent(row.songId), className: 'btn btn-sm btn-outline-secondary',
            'aria-label': `Compare: ${row.title}, ${names}`,
        }, 'Compare')));
}

/** Draw what has been checked so far. `tail` is the button to carry on with, when there is one. */
function drawList(tail) {
    const summary = listSummary(listed, listed.all);
    const head = (label, key) => el('th', { scope: 'col', 'data-col-priority': 'primary', 'data-sort-key': key, 'data-sort-type': 'text' }, label);
    const line = el('p', { id: 'ls-list-summary', tabIndex: -1 }, summary.text);
    listBox.replaceChildren(...[
        line,
        summary.none ? null : el('div', { className: 'table-responsive' },
            el('table', { role: 'table', className: 'table table-sm align-middle mb-2 cp-sortable admin-table-responsive ls-table' },
                el('caption', { className: 'visually-hidden' }, 'Linked songs'),
                el('thead', {}, el('tr', {}, head('Title', 'title'), head('Copies', 'copies'), head('Differs in', 'differs'),
                    el('th', { scope: 'col', 'data-col-priority': 'primary' }, 'Compare'))),
                el('tbody', {}, ...listed.rows.map(listRow)))),
        !listed.all && listed.checked === 0 && listed.next === null ? link('Find Duplicates', '/manage/duplicate-songs') : null,
        tail,
    ].filter(Boolean));
    bootSortableTables();
    return line;
}

/** Read the next part of the list and add it. `more`: the person pressed "Check more". */
async function loadList(more = false) {
    const generation = ++listed.generation;
    if (!more) Object.assign(listed, { rows: [], checked: 0, next: null });
    say('Checking linked songs');
    const moreButton = document.getElementById('ls-more');
    if (moreButton) moreButton.disabled = true;
    if (!more) listBox.replaceChildren();
    const reply = await call('/api?action=admin_linked_details_groups'
        + (more ? '&after=' + encodeURIComponent(listed.next) : '') + (listed.all ? '&all=1' : ''));
    if (generation !== listed.generation) return;

    const result = readState(reply.status, reply.data);
    if (result.kind !== 'ok') {
        listProblem(result, more);
        return;
    }
    listed.fields = reply.data.fields || [];
    Object.assign(listed, addListPage(listed, reply.data));
    quiet();
    const next = listed.next === null ? null : button('Check more', { id: 'ls-more' }, () => loadList(true));
    const line = drawList(next);
    announce(line.textContent);
    if (more) (next || line).focus();
}

/** A part that could not be read. What was already listed stays; trying again asks for the same part. */
function listProblem(result, more) {
    const retry = button('Try again', { id: 'ls-more' }, () => loadList(more));
    if (more) drawList(null);
    const [text, extra] = {
        not_ready: ['This site’s database needs an update first.', root.dataset.canSetup === '1' ? [link('Database setup', '/manage/setup-database')] : []],
        signed_out: ['You have been signed out.', [signInLink(), retry]],
        forbidden: ['You do not have permission to do this.', []],
    }[result.kind] || ['The list could not be loaded. Please try again.', [retry]];
    say(text, { kind: 'warning', focus: true, extra });
}

function startList() {
    const choice = (value, text) => {
        const input = el('input', { type: 'radio', name: 'ls-show', id: 'ls-show-' + value, className: 'form-check-input', checked: value === 'step' });
        input.addEventListener('change', () => {
            listed.all = value === 'all';
            loadList();
        });
        return el('div', { className: 'form-check ls-pick' }, input, el('label', { className: 'form-check-label', for: input.id }, text));
    };
    body.replaceChildren(el('section', { className: 'card-admin p-3' },
        el('fieldset', { className: 'mb-2' }, el('legend', { className: 'h6' }, 'Show'),
            choice('step', 'Only those out of step'), choice('all', 'All linked songs')),
        listBox));
    loadList();
}

/* ------------------------------------------------------------------ start */

if (state.song) {
    load();
} else {
    startList();
}
