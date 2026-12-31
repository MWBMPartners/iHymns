/**
 * tests/test-editor-linked-line.js — the editor's quiet line about linked songs (#2441 step 14, plan section 8)
 *
 * ELI5: after a save the editor may say "Also in 3 other songbooks. 2 have different details." This
 * checks the words, that several quick saves ask only once, that a late answer about another song
 * is thrown away, and that a failure shows nothing.
 *
 * Mutation-proven: drop the "same song" check; ask on every save without waiting.
 *
 *   node tests/test-editor-linked-line.js
 */
import { readFileSync } from 'node:fs';
import { linkedLine, createLinkedLine } from '../appWeb/public_html/manage/editor/v2/linked-line.js';

let pass = 0, fail = 0;
const eq = (label, got, want) => {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    if (ok) { pass++; console.log('PASS: ' + label); }
    else { fail++; console.error(`FAIL: ${label}\n  got  ${JSON.stringify(got)}\n  want ${JSON.stringify(want)}`); }
};

const set = (others, differing) => {
    const ids = Array.from({ length: others }, (_, i) => `B-${i}`);
    return { ok: true, songs: Object.fromEntries(['AA-1', ...ids].map((id) => [id, {}])),
        outOfStep: Object.fromEntries(ids.map((id, i) => [id, i < differing ? ['writers'] : []])) };
};
eq('several, some differ', linkedLine(set(3, 2), 'AA-1'), 'Also in 3 other songbooks. 2 have different details.');
eq('one of them differs', linkedLine(set(3, 1), 'AA-1'), 'Also in 3 other songbooks. 1 has different details.');
eq('all the same', linkedLine(set(3, 0), 'AA-1'), 'Also in 3 other songbooks, with the same details.');
eq('one other that differs', linkedLine(set(1, 1), 'AA-1'), 'Also in 1 other songbook. It has different details.');
eq('one other the same', linkedLine(set(1, 0), 'AA-1'), 'Also in 1 other songbook, with the same details.');
eq('the song is named in the other case', linkedLine(set(1, 0), 'aa-1'), 'Also in 1 other songbook, with the same details.');
eq('no other songs: nothing', linkedLine(set(0, 0), 'AA-1'), null);

/* ---- asking ---- */
let timers = [];
const setTimer = (fn) => { timers.push(fn); return fn; };
const clearTimer = (fn) => { timers = timers.filter((t) => t !== fn); };
const run = async () => { const due = timers; timers = []; for (const fn of due) await fn(); };
let asked = [], shown = [], current = 'AA-1', answer = () => ({ status: 200, data: set(2, 1) });
const line = createLinkedLine({
    load: async (id) => { asked.push(id); return answer(id); },
    show: (text, id) => shown.push([text, id]),
    current: () => current,
    setTimer, clearTimer,
});

line.saved('AA-1'); line.saved('AA-1'); line.saved('AA-1');
eq('nothing is asked before the saves settle', asked, []);
await run();
eq('quick saves ask once', asked, ['AA-1']);
eq('and the line is shown for that song', shown.at(-1), ['Also in 2 other songbooks. 1 has different details.', 'AA-1']);

shown = [];
line.saved('AA-1');
answer = () => { current = 'BB-1'; return { status: 200, data: set(2, 1) }; };
await run();
eq('a late answer about another song is ignored', shown, []);

current = 'AA-1'; shown = []; asked = [];
let release;
answer = () => new Promise((resolve) => { release = () => resolve({ status: 200, data: set(3, 0) }); });
line.saved('AA-1');
const first = run();
line.saved('AA-1');
release();
await first;
eq('an answer overtaken by a newer save is ignored', shown, []);
timers = [];

for (const [label, reply] of [['not linked', { status: 409, data: { ok: false, reason: 'not_linked' } }], ['no connection', { status: 0, data: null }],
    ['a server error', { status: 500, data: null }]]) {
    shown = []; answer = () => reply;
    line.saved('AA-1'); await run();
    eq(`${label}: the line is cleared and says nothing`, shown, [[null, 'AA-1']]);
}
shown = []; answer = () => { throw new Error('boom'); };
line.saved('AA-1'); await run();
eq('a failed request shows nothing', shown, [[null, 'AA-1']]);

asked = []; shown = [];
line.saved('AA-1'); line.clear(); await run();
eq('switching songs stops a waiting question', asked, []);
eq('and clears the line', shown, [[null, null]]);

/* ---- the editor is wired to it ---- */
const read = (p) => readFileSync(new URL('../appWeb/public_html/manage/editor/' + p, import.meta.url), 'utf8');
const shell = read('editor2.php');
const body = (from, to) => shell.slice(shell.indexOf(from), shell.indexOf(to, shell.indexOf(from)));
eq('a manual Save tells it', /linkedSongs\.saved\(forSong\)/.test(body('function saveNow()', 'function autoSave()')), true);
eq('auto-save tells it', /linkedSongs\.saved\(/.test(body('function autoSave()', 'async function saveDraft()')), true);
eq('a song switch clears it', /linkedSongs\.clear\(\)/.test(body('function teardownTabs()', 'function onSongIdChange')), true);
eq('it opens the compare page with this song as the copy to copy from',
    /'\/manage\/linked-songs\?song=' \+ encodeURIComponent\(\w+\) \+ '&source=' \+ encodeURIComponent/.test(shell), true);
eq('it takes no focus and is not announced as a pop-up', /id="v2-linked-line"[^>]*(role="alert"|tabindex|autofocus)/.test(shell), false);
eq('the Links tab offers Compare details', /Compare details/.test(read('v2/counterparts-panel.js')), true);

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
