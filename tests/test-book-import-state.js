/**
 * tests/test-book-import-state.js — the decisions of the "Import a book" page (#1766 step 4)
 *
 * ELI5: what the find box does with what was typed, what a refusal says, when the page asks
 * for the next piece of a reading, when it waits and when it gives up, and what it says about
 * pieces that did not become songs.
 *
 *   node tests/test-book-import-state.js
 */
import {
    typedKind, message, nextRead, MAX_FAILURES, progressText, percent, droppedSentence,
    countSentences, searchRow, openRun, lastFinished, acceptedCount, readState,
} from '../appWeb/public_html/js/modules/book-import-state.js';

let pass = 0, fail = 0;
const eq = (label, got, want) => {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    if (ok) { pass++; console.log('PASS: ' + label); }
    else { fail++; console.error(`FAIL: ${label}\n  got  ${JSON.stringify(got)}\n  want ${JSON.stringify(want)}`); }
};
const reply = (status, data = {}) => ({ status, data });

eq('a link is looked up', typedKind('https://archive.org/details/mybook'), 'link');
eq('one word may be an ID or part of a title', typedKind(' mybook '), 'maybe');
eq('several words are a search', typedKind('songs of praise'), 'words');
eq('nothing typed', typedKind('   '), 'empty');

eq('the address names a book', readState('?source=12'), { source: 12 });
eq('anything else is the list', [readState(''), readState('?source=x'), readState('?source=-1')], [{ source: 0 }, { source: 0 }, { source: 0 }]);

eq('the next piece is asked for at once', nextRead(reply(200, { stage: 'download', done: 1, total: 2 }), 3),
    { action: 'again', waitMs: 0, failures: 0 });
eq('done stops the chain', nextRead(reply(200, { stage: 'done' }), 0).action, 'done');
eq('another window: wait 3 seconds, not a failure', nextRead(reply(409, { reason: 'busy' }), 1),
    { action: 'again', waitMs: 3000, failures: 1 });
eq('the Archive silent: wait 5 seconds', nextRead(reply(502, { reason: 'archive_unreachable' }), 0),
    { action: 'again', waitMs: 5000, failures: 1 });
eq('slow down: wait what it says', nextRead(reply(429, { reason: 'slow_down', retryAfter: 60 }), 0),
    { action: 'again', waitMs: 60000, failures: 1 });
eq('a lost connection is retried', nextRead({ status: 0, data: null }, 0).action, 'again');
eq(`the ${MAX_FAILURES}th failure in a row gives up`, nextRead(reply(502, { reason: 'archive_unreachable' }), MAX_FAILURES - 1).action, 'stop');
for (const [status, reason] of [[422, 'borrow_only'], [409, 'not_checked'], [409, 'run_closed'], [413, 'too_large_here'], [403, 'forbidden'], [507, 'storage_full']]) {
    eq(`${reason} stops at once`, nextRead(reply(status, { reason }), 0).action, 'stop');
}

eq('refusals are picked by status and reason, not the server sentence',
    message(reply(409, { reason: 'busy', error: 'zz' })), 'This book is being read in another window.');
eq('an unknown refusal shows its sentence', message(reply(409, { reason: 'new_thing', error: 'Say this.' })), 'Say this.');
eq('nothing came back', message({ status: 0, data: null }), 'The site did not answer. Check your connection and try again.');
eq('slow down says how long', message(reply(429, { reason: 'slow_down', retryAfter: 90 })),
    'The Internet Archive asked us to slow down. Try again in 2 minutes.');

eq('progress by stage', [
    progressText('download', 3 * 1048576, 8 * 1048576), progressText('pages', 40, 422), progressText('done', 5, 5),
], ['Fetching the scan: 3 of 8 MB.', 'Keeping the pages: 40 of 422.', 'Finished.']);
eq('the bar stays within 0 to 100', [percent(0, 0), percent(5, 10), percent(20, 10)], [0, 50, 100]);

eq('dropped pieces and their pages', droppedSentence({ short: 10, long: 2, overLimit: 0, pages: [97, 138] }),
    '12 pieces on 2 pages (97, 138) were not turned into songs. Check them in the book.');
eq('one piece, page unknown', droppedSentence({ short: 1, long: 0, overLimit: 0, pages: [] }),
    '1 piece was not turned into a song. Check it in the book.');
eq('a long list of pages is cut short', droppedSentence({ short: 9, pages: [1, 2, 3, 4, 5, 6, 7, 8, 9] }),
    '9 pieces on 9 pages (1, 2, 3, 4, 5, 6, ...) were not turned into songs. Check them in the book.');
eq('nothing dropped says nothing', [droppedSentence(null), droppedSentence({ short: 0, pages: [] })], ['', '']);

eq('counts in words, in a fixed order', countSentences({ accepted: 2, waiting: 30 }), ['30 waiting', '2 accepted']);
eq('accepted includes corrections', acceptedCount({ accepted: 2, corrected: 1, correction_sent: 1, rejected: 4 }), 4);

eq('a lending-only book has no button', searchRow({ lendingOnly: true, sourceId: null }),
    { action: null, note: 'The Archive only lends this book, so it cannot be imported.' });
eq('a book already there is opened', searchRow({ lendingOnly: false, sourceId: 3 }), { action: 'open', note: '' });
eq('a new one is added', searchRow({ lendingOnly: false, sourceId: null }), { action: 'add', note: '' });

const runs = [{ runId: 9, status: 'cancelled' }, { runId: 8, status: 'running' }, { runId: 7, status: 'finished' }];
eq('the reading under way and the last finished one', [openRun(runs).runId, lastFinished(runs).runId], [8, 7]);
eq('none', [openRun([]), lastFinished([])], [null, null]);

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
