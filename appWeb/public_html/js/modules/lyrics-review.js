/**
 * iHymns — the Proposed corrections page (/manage/lyrics-review, #1766 step 5b)
 *
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: the list of corrections waiting, and one of them (`?entry=ID`) with the words now and
 * the proposed words side by side. A person approves it, turns it down, asks for changes or
 * leaves it for later.
 *
 * DETAILED: data comes from /api (`admin_lyrics_queue*`). Every value goes on the page as text.
 * An approval that would lose chords, notes or other details is first refused with the list; only
 * a yes to THAT list sends `confirmDrop: true`, never the first press (#2490).
 * Plan: docs/plans/book-import-screens-1766.md section 7.
 */

import { apiFetch } from '../utils/api-client.js';
import { announce } from '../utils/announce.js';
import { timeElement } from '../utils/datetime.js';
import { confirmDialog } from '../utils/confirm-dialog.js';
import { sectionRows, dropLines, whyNot, queueMessage } from './lyrics-review-state.js';

const root = document.getElementById('lyrics-review');
const statusBox = document.getElementById('lr-status');
const body = document.getElementById('lr-body');
const entryId = Number(root.dataset.entry);
let entry = null;
/* Made again each time an entry is shown. */
let noteBox = null;
let afterBox = null;
let busy = false;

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

const decide = (decision, note, confirmDrop) => call('/api?action=admin_lyrics_queue_decide', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    body: JSON.stringify({ queueId: entryId, decision, note, proposalSha: entry.proposalSha, ...(confirmDrop ? { confirmDrop: true } : {}) }),
});

const songLink = (songId, text) => el('a', { href: '/manage/editor/?song=' + encodeURIComponent(songId), target: '_blank', rel: 'noopener' }, text);
const sender = (e) => e.sentBy?.name || 'somebody no longer known';

async function showList() {
    const r = await call('/api?action=admin_lyrics_queue', {});
    if (r.status !== 200) { say(queueMessage(r)); return; }
    const entries = r.data.entries;
    if (entries.length === 0) { body.replaceChildren(el('p', {}, 'No corrections are waiting.')); return; }
    body.replaceChildren(el('ul', { className: 'list-group' }, ...entries.map((e) => el('li', { className: 'list-group-item' },
        el('a', { href: '/manage/lyrics-review?entry=' + e.queueId, className: 'fw-semibold' }, e.songTitle),
        el('div', { className: 'small' }, `${e.songId}. Sent by ${sender(e)}, `, timeElement(e.sentAt),
            e.decision === 'deferred' ? '. Left for later' : ''),
        el('div', { className: 'small text-secondary' }, whyNot(e))))));
}

function comparison() {
    if (entry.proposed === null) return el('p', { className: 'alert alert-warning' }, entry.sourceClosed || 'The proposed words cannot be shown.');
    return el('div', {}, ...sectionRows(entry.current, entry.proposed).map((s) => el('div', { className: 'table-responsive' },
        el('table', { className: 'table table-sm align-top' },
            el('caption', { className: 'caption-top fw-semibold' }, s.title),
            el('thead', {}, el('tr', {}, el('th', { scope: 'col' }, 'Words now'), el('th', { scope: 'col' }, 'Proposed'), el('th', { scope: 'col' }, 'Change'))),
            el('tbody', {}, ...s.lines.map((row) => el('tr', { className: row.mark ? 'table-warning' : '' },
                el('td', {}, row.left ?? ''), el('td', {}, row.right ?? ''), el('td', {}, row.mark))))))));
}

function finish(data) {
    const approved = data.decision === 'approved';
    body.replaceChildren(
        el('p', {}, data.decision === 'deferred' ? 'Left for later.' : approved ? 'Approved. The song has changed.' : 'Answered.'),
        data.newSectionsNotInRunningOrder ? el('p', { className: 'alert alert-warning' },
            `${data.newSectionsNotInRunningOrder} new section(s) are not in the song’s running order. `, songLink(entry.songId, 'Check it in the editor'), '.') : null,
        approved && data.pdConfirmed ? el('p', {}, 'This song is still confirmed out of copyright. ', songLink(entry.songId, 'Check that it is still true'), '.') : null,
        el('p', {}, el('a', { href: '/manage/lyrics-review' }, 'Back to the list')));
    say('Done.');
}

async function answer(decision) {
    if (busy) return;
    busy = true;
    try {
        const note = noteBox.value.trim();
        if ((decision === 'rejected' || decision === 'needs_edits') && note === '') {
            say('Say what is wrong with this correction.');
            noteBox.focus();
            return;
        }
        if (decision === 'approved' && entry.pdConfirmed) {
            const yes = await confirmDialog({ title: 'This song is confirmed out of copyright',
                body: 'It stays confirmed after the change. Approve only if the new words are too.', confirmLabel: 'Approve' });
            if (!yes) return;
        }
        let r = await decide(decision, note, false);
        if (r.status === 409 && r.data?.reason === 'would_drop_details') {
            const yes = await confirmDialog({ title: 'These details would be lost', body: dropLines(r.data.wouldDrop).join('. ') + '.',
                confirmLabel: 'Approve and lose them', danger: true });
            if (!yes) return;
            r = await decide(decision, note, true);
        }
        if (r.status === 200) { finish(r.data); return; }
        say(queueMessage(r));
        if (r.data?.reason === 'song_changed' || r.data?.reason === 'changed_elsewhere') {
            const again = el('button', { type: 'button', className: 'btn btn-sm btn-outline-primary' }, 'Load it again');
            again.addEventListener('click', () => { say(''); showEntry(); });
            afterBox.replaceChildren(again);
        }
    } finally {
        busy = false;
    }
}

async function showEntry() {
    const r = await call('/api?action=admin_lyrics_queue_entry&id=' + entryId, {});
    if (r.status !== 200) { say(queueMessage(r)); return; }
    entry = r.data;
    const open = entry.decision === null || entry.decision === 'deferred';
    const press = (label, className, decision) => {
        const b = el('button', { type: 'button', className: 'btn btn-sm ' + className }, label);
        b.addEventListener('click', () => answer(decision));
        return b;
    };
    noteBox = el('textarea', { className: 'form-control mb-2', id: 'lr-note', rows: 2, maxLength: 2000 });
    afterBox = el('div', {});
    body.replaceChildren(
        el('p', {}, el('a', { href: '/manage/lyrics-review' }, 'All proposed corrections')),
        el('h2', { className: 'h5' }, entry.songTitle),
        el('p', { className: 'small' }, songLink(entry.songId, entry.songId), `. Sent by ${sender(entry)}, `, timeElement(entry.sentAt), '.'),
        el('p', { className: 'small' }, whyNot(entry)),
        entry.songChanged ? el('p', { className: 'alert alert-warning' },
            'The song has changed since this was sent, so it cannot be approved. Turn it down, or ask for changes, and it can be sent again.') : null,
        entry.pdConfirmed ? el('p', { className: 'alert alert-warning' }, 'These words are confirmed out of copyright, and stay confirmed after an approval. ',
            songLink(entry.songId, 'Check the confirmation'), '.') : null,
        entry.sourceClosed && entry.proposed !== null ? el('p', { className: 'alert alert-warning' }, entry.sourceClosed) : null,
        comparison(),
        open ? el('div', {},
            el('label', { className: 'form-label', for: 'lr-note' }, 'Note (needed to turn down or ask for changes)'),
            noteBox,
            el('div', { className: 'd-flex flex-wrap gap-2 mb-2' },
                entry.mayApprove && entry.proposed !== null && !entry.songChanged ? press('Approve', 'btn-success', 'approved') : null,
                press('Turn down', 'btn-outline-danger', 'rejected'),
                press('Needs changes', 'btn-outline-secondary', 'needs_edits'),
                press('Leave for later', 'btn-outline-secondary', 'deferred')),
            afterBox)
            : el('p', {}, 'This entry has been answered.' + (entry.note ? ' ' + entry.note : '')));
}

if (entryId > 0) showEntry();
else showList();
