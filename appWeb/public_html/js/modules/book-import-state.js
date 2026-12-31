/**
 * iHymns — what the "Import a book" page decides (/manage/book-import, #1766 step 4)
 *
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: the small decisions of the page, kept apart from the page so they can be checked on
 * their own: what the find box does with what was typed, what a refusal says, and when to ask
 * for the next piece of a reading, wait, or give up.
 *
 * DETAILED: nothing here touches the page or the network. Refusals are chosen by HTTP status
 * and `reason`, never by the server's sentence (rule #35).
 * Plan: docs/plans/book-import-screens-1766.md section 5.
 */

/** Failed tries in a row before the page stops asking. */
export const MAX_FAILURES = 5;

export function typedKind(text) {
    const typed = String(text ?? '').trim();
    if (typed === '') return 'empty';
    if (typed.includes('archive.org/')) return 'link';
    return /\s/.test(typed) ? 'words' : 'maybe';
}

export function readState(search) {
    const value = new URLSearchParams(search).get('source') ?? '';
    return { source: /^[1-9]\d*$/.test(value) ? Number(value) : 0 };
}

const SENTENCES = {
    signed_out: 'You have been signed out. Sign in again, then carry on.',
    forbidden: 'Your account may not import books.',
    csrf: 'The page is out of date. Load it again.',
    busy: 'This book is being read in another window.',
    archive_unreachable: 'The Internet Archive did not answer. Try again.',
    not_checked: 'This book needs the check ticked before it can be read.',
    run_closed: 'That reading has already ended.',
    server_error: 'Something went wrong on the site. Try again.',
};

export function message(reply) {
    const data = reply.data || {};
    if (reply.status === 0) return 'The site did not answer. Check your connection and try again.';
    if (data.reason === 'slow_down') {
        const minutes = Math.max(1, Math.ceil((Number(data.retryAfter) || 60) / 60));
        return `The Internet Archive asked us to slow down. Try again in ${minutes} ${minutes === 1 ? 'minute' : 'minutes'}.`;
    }
    if (Object.hasOwn(SENTENCES, data.reason)) return SENTENCES[data.reason];
    return typeof data.error === 'string' && data.error !== '' ? data.error : 'That did not work. Try again.';
}

/** After one `admin_import_read_next`: ask again (after `waitMs`), finish, or stop. */
export function nextRead(reply, failures) {
    const reason = reply.data?.reason;
    if (reply.status === 200) {
        return { action: reply.data?.stage === 'done' ? 'done' : 'again', waitMs: 0, failures: 0 };
    }
    if (reason === 'busy') return { action: 'again', waitMs: 3000, failures };
    let waitMs = null;
    if (reason === 'slow_down') waitMs = (Number(reply.data.retryAfter) || 60) * 1000;
    else if (reason === 'archive_unreachable' || reason === 'server_error' || reply.status === 0) waitMs = 5000;
    const count = failures + 1;
    if (waitMs === null || count >= MAX_FAILURES) return { action: 'stop', waitMs: 0, failures: count };
    return { action: 'again', waitMs, failures: count };
}

export function progressText(stage, done, total) {
    const mb = (bytes) => Math.round(bytes / 1048576);
    if (stage === 'download') return `Fetching the scan: ${mb(done)} of ${mb(total)} MB.`;
    if (stage === 'pages') return total > 0 ? `Keeping the pages: ${done} of ${total}.` : 'Keeping the pages.';
    if (stage === 'songs') return 'Finding the songs.';
    return 'Finished.';
}

export function percent(done, total) {
    return total > 0 ? Math.min(100, Math.max(0, Math.round((done / total) * 100))) : 0;
}

export function droppedSentence(dropped) {
    if (!dropped) return '';
    const pieces = (Number(dropped.short) || 0) + (Number(dropped.long) || 0) + (Number(dropped.overLimit) || 0);
    if (pieces === 0) return '';
    const pages = Array.isArray(dropped.pages) ? dropped.pages : [];
    let on = '';
    if (pages.length > 0) {
        const shown = pages.slice(0, 6).join(', ') + (pages.length > 6 ? ', ...' : '');
        on = ` on ${pages.length} ${pages.length === 1 ? 'page' : 'pages'} (${shown})`;
    }
    return pieces === 1
        ? `1 piece${on} was not turned into a song. Check it in the book.`
        : `${pieces} pieces${on} were not turned into songs. Check them in the book.`;
}

const STATE_WORDS = [
    ['waiting', 'waiting'], ['set_aside', 'set aside'], ['accepted', 'accepted'], ['correction_sent', 'correction sent'],
    ['corrected', 'corrected'], ['already_there', 'already there'], ['rejected', 'turned down'],
];

export function countSentences(counts) {
    return STATE_WORDS.filter(([key]) => counts?.[key] > 0).map(([key, word]) => `${counts[key]} ${word}`);
}

/** How many of the book's songs have already put words into a songbook. */
export function acceptedCount(counts) {
    return ['accepted', 'correction_sent', 'corrected'].reduce((sum, key) => sum + (Number(counts?.[key]) || 0), 0);
}

export function searchRow(book) {
    if (book.lendingOnly) return { action: null, note: 'The Archive only lends this book, so it cannot be imported.' };
    return { action: book.sourceId ? 'open' : 'add', note: '' };
}

const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;

/** What removing a withdrawn book's words would take, from the server's preview. '' = nothing left. */
export function clearSentence(p) {
    const parts = [];
    if (p.pictures) parts.push(`${plural(p.pictures, 'page picture', 'page pictures')} (${(p.pictureBytes / 1048576).toFixed(1)} MB)`);
    if (p.pagesOfWords) parts.push(`the words of ${plural(p.pagesOfWords, 'page', 'pages')}`);
    if (p.undecidedSongs) parts.push(`${plural(p.undecidedSongs, 'song', 'songs')} nobody has decided on (including any set aside, with the edits saved on them)`);
    if (p.decidedSongs) parts.push(`the words kept for ${plural(p.decidedSongs, 'decided song', 'decided songs')}`);
    if (p.corrections) parts.push(`the proposed words of ${plural(p.corrections, 'correction', 'corrections')}`);
    if (p.filesLeftOver) parts.push(`${plural(p.filesLeftOver, 'picture file', 'picture files')} left over from last time`);
    return parts.length === 0 ? '' : 'This removes ' + parts.join(', ') + '. It cannot be undone.';
}

export function keptSentence(songIds) {
    const n = (songIds || []).length;
    if (n === 0) return 'No songs from this book are in a songbook.';
    return `${plural(n, 'song', 'songs')} already accepted ${n === 1 ? 'stays in its' : 'stay in their'} songbook and ${n === 1 ? 'is' : 'are'} not changed.`;
}

export const openRun = (runs) => (runs || []).find((r) => r.status === 'queued' || r.status === 'running') || null;
export const lastFinished = (runs) => (runs || []).find((r) => r.status === 'finished') || null;
