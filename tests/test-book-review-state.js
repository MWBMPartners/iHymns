/**
 * tests/test-book-review-state.js — the review screen's decisions (#1766 step 5a)
 *
 * ELI5: every warning the automatic check can raise has a sentence; typing in one section never
 * moves another section's extra data; only ticked names are saved.
 *
 * Mutation-proven: drop one sentence; build a section from its place in the list.
 *
 *   node tests/test-book-review-state.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import {
    FLAG_SENTENCES, flagSentence, linesOf, hasPerLine, nameRows, buildDraft, pageLabel, canDecide, canReopen, afterAnswer,
} from '../appWeb/public_html/js/modules/book-review-state.js';

const ROOT = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
let pass = 0, fail = 0;
const eq = (label, got, want) => {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    if (ok) { pass++; console.log('PASS: ' + label); }
    else { fail++; console.error(`FAIL: ${label}\n  got  ${JSON.stringify(got)}\n  want ${JSON.stringify(want)}`); }
};

const php = fs.readFileSync(path.join(ROOT, 'appWeb', 'public_html', 'includes', 'import_draft.php'), 'utf8');
const list = /const IMPORT_CHECK_FLAGS = \[([\s\S]*?)\];/.exec(php)[1].replace(/\/\*[\s\S]*?\*\/|\/\/.*$/gm, '');
const flags = [...list.matchAll(/'([a-z_]+)'/g)].map((m) => m[1]);
eq('the list of flags was found', flags.length > 15, true);
eq('every flag the check can raise has a sentence, and no sentence is left over', Object.keys(FLAG_SENTENCES).sort(), [...flags].sort());
eq('an unknown flag still says something', flagSentence('constructor'), 'Marked to look at.');

eq('empty lines at the end are not words', linesOf('one  \n\ntwo\n\n\n'), ['one', '', 'two']);
eq('per-line data is noticed', [hasPerLine({ chords: ['G', null] }), hasPerLine({ chords: null, notes: [''] })], [true, false]);
eq('read names are not ticked; confirmed ones are', [nameRows([], ['A B']), nameRows([{ name: 'C D', confirmed: true }], ['A B'])],
    [[{ name: 'A B', confirmed: false }], [{ name: 'C D', confirmed: true }]]);

const verse = { id: 'v1', type: 'verse', number: 1, lines: ['old'], label: 'First' };
const chorus = { id: 'c', type: 'chorus', number: 0, lines: ['keep me'], chords: ['G'], language: 'fr' };
const original = { title: 'T', altTitles: ['U'], components: [verse, chorus], credits: { writers: [{ name: 'Old', confirmed: true }] } };
const built = buildDraft(original, {
    title: ' New title ', number: '12', language: '',
    /* The chorus is now first, and its words box was tampered with: it has chords. */
    sections: [
        { source: chorus, type: 'chorus', number: '0', text: 'changed' },
        { source: verse, type: 'verse', number: '1', text: 'new words\n' },
        { source: null, type: 'verse', number: '2', text: 'added' },
    ],
    writers: [{ name: 'Read Name', confirmed: false }], tunes: [{ name: ' Invented Tune ', confirmed: true }],
});
eq('title, number and an unset language', [built.title, built.number, built.language], ['New title', 12, 'und']);
eq('each section keeps its own data wherever it moved', built.components, [
    { id: 'c', type: 'chorus', number: 0, lines: ['keep me'], chords: ['G'], language: 'fr' },
    { id: 'v1', type: 'verse', number: 1, lines: ['new words'], label: 'First' },
    { type: 'verse', number: 2, lines: ['added'] },
]);
eq('an unticked name is not saved, a ticked tune is', [built.credits, built.tune], [undefined, { name: 'Invented Tune', confirmed: true }]);
eq('other titles are kept', built.altTitles, ['U']);
eq('the draft loaded is not changed', original.components[0].lines, ['old']);
eq('a number that is not a number is sent for the server to refuse', buildDraft(original, { title: 'T', number: '12a', language: 'en', sections: [], writers: [], tunes: [] }).number, '12a');

eq('page words', [pageLabel(41, 41, 41), pageLabel(41, 41, 42)], ['Page 41', 'Page 41 of 41 to 42']);
eq('what can be done', [canDecide('set_aside'), canDecide('accepted'), canReopen('rejected'), canReopen('accepted')], [true, false, true, false]);
eq('after an answer', [afterAnswer(7, 9), afterAnswer(7, null)], ['/manage/book-import?source=7&item=9', '/manage/book-import?source=7&show=waiting']);

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
