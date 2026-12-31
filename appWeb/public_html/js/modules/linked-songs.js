/**
 * iHymns — the Linked songs screen (/manage/linked-songs, #2441 plan step 12b)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the same hymn can be in several songbooks. This screen shows one set of those linked
 * copies: what differs from the copy you compare against, whether the words and the music are the
 * same, and which differences someone has said are correct.
 *
 * DETAILED: all data comes from /api (`admin_linked_details`, `admin_linked_details_mark`), the
 * same actions a native app uses (rule #48). Every value is put on the page as TEXT, never as
 * HTML. What to do with a reply is decided in linked-songs-state.js from the status and `reason`
 * (rule #35). Copying details, history and joining are later plan steps.
 * Plan: docs/plans/linked-details-screens-2441.md, sections 3 and 9.
 */

import { apiFetch } from '../utils/api-client.js';
import { announce } from '../utils/announce.js';
import { timeElement } from '../utils/datetime.js';
import { bootSortableTables } from './admin-table-sort.js';
import {
    MAX_OTHERS, readState, writeState, otherSongIds, setSummary, cardModel, answerButtons,
    answerSentences, chooserIds, valueLines, knownSource, songName,
} from './linked-songs-state.js';

const root = document.getElementById('linked-songs');
const statusBox = document.getElementById('ls-status');
const body = document.getElementById('ls-body');

const state = {
    song: root.dataset.song || '',
    source: root.dataset.source || '',
    subset: null,           // the songs asked for when a set has too many copies
    data: null,
    generation: 0,          // a reply for an earlier request is ignored
    busy: false,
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
const labelOf = (key) => (state.data.fields.find((f) => f.key === key) || { label: key }).label;

/* ------------------------------------------------------------------ the message area */

/** Show one message above the set, read it out once, and optionally move focus to it. */
function say(text, { kind = 'info', focus = false, extra = [] } = {}) {
    statusBox.className = 'ls-status alert alert-' + kind;
    statusBox.replaceChildren(el('span', {}, text), ...extra);
    statusBox.hidden = false;
    announce(text);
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

function setUrl() {
    const q = new URLSearchParams();
    q.set('song', state.song);
    if (state.source) q.set('source', state.source);
    window.history.replaceState(null, '', '/manage/linked-songs?' + q.toString());
}

/**
 * Load the set and draw it.
 *
 * @param {{message?:string, kind?:string, focusId?:string}} [after] What to say once it is drawn
 *   (after a save), or the control to put focus back on. Without a message, "Comparing" is shown.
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
        state.data = reply.data;
        render();
        if (after.message) say(after.message, { kind: after.kind || 'success', focus: true });
        else {
            quiet();
            const control = after.focusId && document.getElementById(after.focusId);
            if (control) control.focus();
        }
        return;
    }
    /* The copy named in the address is not one of these: take the suggested one. */
    if (result.kind === 'bad_request' && state.source) {
        state.source = '';
        setUrl();
        await load(after);
        return;
    }
    renderProblem(result);
}

function renderProblem(result) {
    state.data = null;
    body.replaceChildren();
    const options = { kind: 'warning', focus: true };
    const retry = () => button('Try again', {}, () => load());
    switch (result.kind) {
        case 'too_many':
            renderChooser(result.members);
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
            say('You have been signed out.', { ...options, extra: [link('Sign in', '/manage/login', true), retry()] });
            return;
        case 'forbidden':
            say('You do not have permission to do this.', options);
            return;
        case 'csrf':
            say('The page has expired. Reload it and try again.', options);
            return;
        default:
            say('The songs could not be loaded. Please try again.', { kind: 'danger', focus: true, extra: [retry()] });
    }
}

/**
 * Save an answer or a mark about one copy. The server is sent the two fingerprints this page was
 * drawn from, so it refuses when either song has changed since.
 */
async function save(songId, request, okMessage, focusId) {
    if (state.busy) return;
    state.busy = true;
    const buttons = [...body.querySelectorAll('button:not([disabled]), select:not([disabled])')];
    buttons.forEach((b) => { b.disabled = true; });
    const source = state.data.sourceId;
    const reply = await call('/api?action=admin_linked_details_mark', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            sourceId: source, songId, ...request,
            fingerprints: { [source]: state.data.songs[source].fingerprint, [songId]: state.data.songs[songId].fingerprint },
        }),
    });
    state.busy = false;
    const result = writeState(reply.status, reply.data);
    if (result.reload) {
        const message = {
            saved: okMessage,
            changed: 'This changed while you were looking. Here is how it is now.',
            unknown: 'We could not tell whether it was saved. Here is how it is now.',
        }[result.kind];
        await load({ message, kind: result.kind === 'saved' ? 'success' : 'warning', focusId });
        return;
    }
    buttons.forEach((b) => { b.disabled = false; });
    const text = {
        signed_out: 'You have been signed out. Nothing was saved.',
        forbidden: 'You do not have permission to do this.',
        csrf: 'The page has expired. Reload it and try again.',
        not_ready: 'This site’s database needs an update first.',
        failed: 'Nothing was saved. Please try again.',
    }[result.kind];
    say(text, { kind: 'danger', focus: true, extra: result.kind === 'signed_out' ? [link('Sign in', '/manage/login', true)] : [] });
}

/* ------------------------------------------------------------------ drawing a set */

function changeSource(songId) {
    state.source = songId;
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
    select.addEventListener('change', () => changeSource(select.value));
    const source = data.songs[data.sourceId];
    return el('section', { className: 'card-admin p-3 mb-3' },
        el('label', { className: 'form-label', for: 'ls-source' }, 'Copy from'),
        select,
        el('div', { className: 'd-flex flex-wrap gap-2 align-items-center mt-2' },
            editorLink(data.sourceId),
            source.note && el('span', { className: 'badge text-bg-secondary' }, source.note),
            state.subset && button('Choose different copies', {}, () => { state.subset = null; load(); })));
}

function differenceTable(songId, keys) {
    const data = state.data;
    const song = data.songs[songId];
    const source = data.songs[data.sourceId];
    const head = (label, key) => el('th', { scope: 'col', 'data-col-priority': 'primary', 'data-sort-key': key, 'data-sort-type': 'text' }, label);
    /* `data-label` names each value in the phone layout; the roles keep it a table to screen readers there. */
    const cell = (label, ...children) => el('td', { 'data-col-priority': 'primary', 'data-label': label, role: 'cell' }, ...children);
    const rows = keys.map((key, i) => el('tr', { role: 'row' },
        el('th', { scope: 'row', role: 'rowheader', 'data-col-priority': 'primary', 'data-sort-value': labelOf(key) },
            el('div', {}, labelOf(key)),
            button('This difference is correct', {
                id: `ls-mark-${songId}-${i}`,
                'aria-label': `This difference is correct: ${labelOf(key)}, ${songName(song)}`,
            }, () => save(songId, { field: key, accepted: true }, `${labelOf(key)} marked as correct.`))),
        cell('In this copy', valueBlock(key, song)),
        cell('In the song you copy from', valueBlock(key, source))));
    return el('div', { className: 'table-responsive' },
        el('table', { role: 'table', className: 'table table-sm align-top mb-2 cp-sortable admin-table-responsive ls-table' },
            el('caption', { className: 'visually-hidden' }, `How ${songTitle(song)} differs from the song you copy from`),
            el('thead', {}, el('tr', {}, head('Detail', 'detail'), head('In this copy', 'copy'), head('In the song you copy from', 'source'))),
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

function renderCard(songId, summary) {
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
        model.open.length ? differenceTable(songId, model.open) : el('p', { className: 'small' }, 'Nothing here differs that is not marked as correct.'),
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
    body.replaceChildren(
        renderSource(),
        ...(note ? [el('p', { className: 'alert alert-success' }, note)] : []),
        ...ids.map((id) => renderCard(id, summary)),
        renderAnswers(ids));
    bootSortableTables();
}

/* ------------------------------------------------------------------ more than 51 copies */

function renderChooser(members) {
    quiet();
    if (state.source && !knownSource(state.source, members)) {
        state.source = '';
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

/* ------------------------------------------------------------------ start */

if (state.song) {
    load();
} else {
    body.replaceChildren(el('p', {}, 'No song was chosen. Open this page for one linked song.'),
        el('p', { className: 'd-flex flex-wrap gap-2' }, link('Find Duplicates', '/manage/duplicate-songs'), link('Song Editor', '/manage/editor/')));
}
