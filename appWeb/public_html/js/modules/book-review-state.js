/**
 * iHymns — what the book review screen decides (/manage/book-import, #1766 step 5a)
 *
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: the small decisions of the review screen, kept apart from the page so they can be
 * checked on their own: what each warning means in a sentence, how the typed boxes become the
 * song that is saved, and which pages a song is on.
 *
 * DETAILED: nothing here touches the page or the network. A section is followed by the OBJECT it
 * came from, never by its place in the list (rule #51). Refusals are chosen by HTTP status and
 * `reason` (rule #35).
 * Plan: docs/plans/book-import-screens-1766.md section 6.4.
 */

import { message as importMessage } from './book-import-state.js';

/** One plain sentence for each flag the automatic check can raise (IMPORT_CHECK_FLAGS). */
export const FLAG_SENTENCES = {
    no_title: 'No title was found.',
    no_words: 'No words were found.',
    very_short: 'The song is very short.',
    very_long: 'The song is very long: it may be two songs.',
    number_missing: 'No song number was found.',
    number_not_whole: 'The printed number is not a whole number.',
    number_repeated: 'Another song in this book has the same number.',
    number_out_of_order: 'The number does not follow the songs around it.',
    verse_gap: 'A verse number is missing.',
    odd_characters: 'There are unusual characters that may have been read wrongly.',
    many_doubtful_words: 'The scan was unsure of many of the words.',
    sections_unsure: 'It is not clear where the verses and choruses start.',
    repeated_line: 'A line appears twice in a row.',
    left_out: 'Some lines were left out of the words.',
    not_read_again: 'A later reading of the book did not find this song.',
    number_differs: 'Two readings gave this song different numbers.',
    looks_repeated: 'This looks like a song already read from this book.',
    title_repeated: 'Another song in this book has the same title.',
    matches_existing: 'This looks like a song the songbook already has.',
    match_is_partial: 'Only part of this matches a song the songbook already has.',
    same_title_different_words: 'The songbook has a song with this title but different words.',
    match_has_no_words: 'The songbook lists this song without words.',
    match_title_differs: 'The song the songbook already has goes by a different title.',
};

export const flagSentence = (flag) => (Object.hasOwn(FLAG_SENTENCES, flag) ? FLAG_SENTENCES[flag] : 'Marked to look at.');

export const STATE_LABELS = {
    waiting: 'Waiting', set_aside: 'Set aside', accepted: 'Accepted', correction_sent: 'Correction sent',
    corrected: 'Corrected', already_there: 'Already there', rejected: 'Turned down', replaced: 'Read again',
};

export const LIST_SHOWS = [
    ['waiting', 'Waiting'], ['look', 'To look at'], ['set_aside', 'Set aside'], ['accepted', 'Accepted'],
    ['already_there', 'Already there'], ['rejected', 'Turned down'], ['correction_sent', 'Correction sent'],
    ['corrected', 'Corrected'], ['all', 'All'],
];

export const SECTION_TYPES = ['verse', 'chorus', 'refrain', 'pre-chorus', 'bridge', 'tag', 'coda', 'intro', 'outro', 'interlude'];

export const canDecide = (state) => state === 'waiting' || state === 'set_aside';
export const canReopen = (state) => state === 'set_aside' || state === 'rejected' || state === 'already_there';

/** The words box as lines. Empty lines at the end are typing, not words. */
export function linesOf(text) {
    const lines = String(text ?? '').split(/\r?\n/).map((l) => l.trimEnd());
    while (lines.length > 0 && lines[lines.length - 1] === '') lines.pop();
    return lines;
}

/** Chords, notes and line languages belong to particular lines, so these words are not retyped here. */
export function hasPerLine(section) {
    return ['chords', 'notes', 'languages'].some((key) => Array.isArray(section?.[key])
        && section[key].some((v) => v !== null && v !== '' && !(Array.isArray(v) && v.length === 0)));
}

/**
 * The names a person can confirm: what the draft already has (ticked if confirmed), else what
 * was read from the page (not ticked).
 */
export function nameRows(existing, hints) {
    const have = (existing || []).filter((c) => c && c.name);
    if (have.length > 0) return have.map((c) => ({ name: c.name, confirmed: c.confirmed === true }));
    return (hints || []).map((name) => ({ name, confirmed: false }));
}

/**
 * The song to save: the draft as it was, with what the boxes say now.
 * `form.sections` are {source, type, number, text}; `source` is the section object it was loaded
 * from, or null for a new one. Only ticked names are kept.
 */
export function buildDraft(original, form) {
    const draft = { ...original };
    draft.title = String(form.title).trim();
    const number = String(form.number).trim();
    draft.number = number === '' ? null : (/^\d+$/.test(number) ? Number(number) : number);
    draft.language = String(form.language).trim() || 'und';
    draft.components = form.sections.map((row) => {
        const section = { ...(row.source || {}) };
        section.type = row.type;
        section.number = Number(row.number) || 0;
        section.lines = row.source && hasPerLine(row.source) ? row.source.lines : linesOf(row.text);
        return section;
    });
    const ticked = (rows) => rows.filter((r) => r.confirmed && r.name.trim() !== '')
        .map((r) => ({ name: r.name.trim(), confirmed: true }));
    const credits = { ...(draft.credits || {}) };
    const writers = ticked(form.writers);
    if (writers.length > 0) credits.writers = writers;
    else delete credits.writers;
    if (Object.keys(credits).length > 0) draft.credits = credits;
    else delete draft.credits;
    const tune = ticked(form.tunes)[0];
    if (tune) draft.tune = tune;
    else delete draft.tune;
    return draft;
}

export const sectionName = (s) => `${s.type} ${s.number || ''}`.trim();

/**
 * For each edited section, which section of the song we have it looks like: the same kind and
 * number, each used once. Only a suggestion for the person to check. '' means a new section.
 */
export function suggestPairs(sections, existing) {
    const used = new Set();
    return sections.map((s) => {
        const hit = existing.find((e) => !used.has(e.id) && e.type === s.type && Number(e.number) === Number(s.number));
        if (!hit) return '';
        used.add(hit.id);
        return String(hit.id);
    });
}

export function pageLabel(page, start, end) {
    return end && end > start ? `Page ${page} of ${start} to ${end}` : `Page ${page}`;
}

/** Where to go after an answer: the next waiting song, or back to the list. */
export function afterAnswer(sourceId, nextWaiting) {
    return nextWaiting
        ? `/manage/book-import?source=${sourceId}&item=${nextWaiting}`
        : `/manage/book-import?source=${sourceId}&show=waiting`;
}

const SENTENCES = {
    changed_elsewhere: 'Someone else changed this song. What you typed is kept on this device.',
    already_decided: 'That song has already been dealt with. Load it again.',
    no_item: 'That song is not in the inbox.',
    no_picture: 'There is no picture of that page.',
    storage_full: 'The site could not save the picture. It may be out of disk space.',
    not_checked: 'The book needs the check ticked before anything can be saved.',
    repeated_section: 'Two sections are matched to the same section of the song. Change one of them.',
    unknown_section: 'The song no longer has one of the sections chosen. Load it again.',
    no_change: 'The song already has these words. Mark it as already there instead.',
    not_neighbours: 'Only two songs next to each other in the same book can be joined.',
};

export function reviewMessage(reply) {
    const reason = reply.data?.reason;
    return Object.hasOwn(SENTENCES, reason) ? SENTENCES[reason] : importMessage(reply);
}
