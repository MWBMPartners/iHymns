/**
 * iHymns — what the Proposed corrections page decides (#1766 step 5b)
 *
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: how the words now and the proposed words are lined up and marked, what would be lost,
 * and what each refusal means, kept apart from the page so they can be checked on their own.
 *
 * DETAILED: for SHOWING only. Nothing here moves any song data: which section replaces which is
 * the section's id, set when the correction was sent (rule #51).
 * Plan: docs/plans/book-import-screens-1766.md section 7.
 */

import { message as importMessage } from './book-import-state.js';
import { sectionName } from './book-review-state.js';

/** The lines of two versions of a section side by side; unchanged lines sit on the same row. */
export function lineRows(now, proposed) {
    const a = now || [];
    const b = proposed || [];
    /* The longest run of unchanged lines, in order. */
    const len = Array.from({ length: a.length + 1 }, () => new Array(b.length + 1).fill(0));
    for (let i = a.length - 1; i >= 0; i--) {
        for (let j = b.length - 1; j >= 0; j--) len[i][j] = a[i] === b[j] ? len[i + 1][j + 1] + 1 : Math.max(len[i + 1][j], len[i][j + 1]);
    }
    const rows = [];
    let gone = [];
    let come = [];
    const flush = () => {
        for (let k = 0; k < Math.max(gone.length, come.length); k++) {
            const left = k < gone.length ? gone[k] : null;
            const right = k < come.length ? come[k] : null;
            rows.push({ left, right, mark: left === null ? 'Added' : right === null ? 'Removed' : 'Changed' });
        }
        gone = [];
        come = [];
    };
    let i = 0;
    let j = 0;
    while (i < a.length || j < b.length) {
        if (i < a.length && j < b.length && a[i] === b[j]) { flush(); rows.push({ left: a[i++], right: b[j++], mark: '' }); }
        else if (j >= b.length || (i < a.length && len[i + 1][j] >= len[i][j + 1])) gone.push(a[i++]);
        else come.push(b[j++]);
    }
    flush();
    return rows;
}

/** Each proposed section beside the section of the song it replaces; then those that would go. */
export function sectionRows(current, proposed) {
    const byId = new Map((current || []).map((c) => [c.id, c]));
    const used = new Set();
    const out = (proposed || []).map((p) => {
        const was = p.id && byId.has(p.id) ? byId.get(p.id) : null;
        if (was) used.add(was.id);
        const lines = lineRows(was?.lines, p.lines);
        let title = sectionName(p);
        if (!was) title += ' (new section)';
        else if (sectionName(was) !== title) title += ` (was ${sectionName(was)})`;
        return { title, lines };
    });
    for (const c of current || []) {
        if (!used.has(c.id)) out.push({ title: sectionName(c) + ' (would be removed)', lines: lineRows(c.lines, []) });
    }
    return out;
}

const DROP_LABELS = {
    chords: 'Chords', lineNotes: 'Notes on lines', languages: 'Language marks', sectionNames: 'Section names',
    runningOrder: 'The running order', namedRunningOrders: 'Named running orders', translations: 'Line translations',
    notes: 'Explanations on lines', voices: 'Singing parts', words: 'Word timings', times: 'Line timings',
    slides: 'Slide settings', rounds: 'Rounds',
};

export const dropLines = (wouldDrop) => Object.entries(wouldDrop || {}).map(([k, n]) => `${DROP_LABELS[k] || k}: ${n}`);

export function whyNot(entry) {
    if (entry.mayApprove) return 'You may approve it.';
    const why = entry.reason === 'own_correction'
        ? 'You sent this, so another administrator must approve it.'
        : 'It is not known who sent this, so it cannot be approved. Turn it down and send it again.';
    if (entry.reason !== 'own_correction' || entry.otherApprovers === null) return why;
    return entry.otherApprovers > 0
        ? `${why} ${entry.otherApprovers} other administrator${entry.otherApprovers === 1 ? '' : 's'} can.`
        : `${why} There is no other active administrator at present.`;
}

const SENTENCES = {
    no_entry: 'That entry is not in the review list.',
    already_decided: 'This entry has already been answered.',
    changed_elsewhere: 'This correction has changed. Look at it again.',
    song_changed: 'The song has changed since this correction was sent. It needs sending again: turn it down or ask for changes.',
    not_allowed: 'Only Admins and Global Admins may use the review list.',
    own_correction: 'This site needs a second administrator to approve a correction you sent.',
    sender_unknown: 'It is not known who sent this correction, and this site needs a second administrator.',
    note_required: 'Say what is wrong with this correction.',
    nothing_to_apply: 'There is no proposed version to apply.',
    song_gone: 'That song has been removed.',
    would_drop_details: 'Some details attached to the song would be lost.',
};

export function queueMessage(reply) {
    const reason = reply.data?.reason;
    return Object.hasOwn(SENTENCES, reason) ? SENTENCES[reason] : importMessage(reply);
}
