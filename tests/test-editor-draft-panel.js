/**
 * iHymns — the new-song draft form in the v2 editor (#2287, #2288, plan step P9)
 *
 * ELI5: when a new song is only a draft, the editor shows a small form (songbook,
 * number, title, other titles) and a box for the words of each section. This test
 * types into that form in a pretend browser and checks that the draft changes, that
 * nothing is sent anywhere, and that every other tab says "Save the song first".
 *
 * Mutation log (made, seen red, restored):
 *   a. remove `draft.title = inTitle.value` from draft-song.js   -> "typing a title changes the draft" red
 *   b. make mountDraftPlaceholders() skip 'v2-media'             -> "every tab that needs a saved song says so" red
 *   c. add a fetch( call to draft-song.js                        -> "the draft form makes no request" red
 *
 *   node tests/test-editor-draft-panel.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';

const here = path.dirname(fileURLToPath(import.meta.url));
const SRC = path.join(here, '..', 'appWeb', 'public_html', 'manage', 'editor', 'v2', 'draft-song.js');

const dom = new JSDOM('<!doctype html><body><div id="v2-structure"></div><div id="v2-metadata"></div><div id="v2-credits"></div><div id="v2-links"></div><div id="v2-counterparts"></div><div id="v2-tags"></div><div id="v2-media"></div><div id="v2-preview"></div><div id="v2-revisions"></div><div id="v2-arrangement"></div></body>');
globalThis.window = dom.window;
globalThis.document = dom.window.document;
let requests = 0;
globalThis.fetch = () => { requests++; return Promise.reject(new Error('no requests allowed')); };
const { makeDraft, mountDraftPanel, mountDraftPlaceholders, draftToRequest } = await import('../appWeb/public_html/manage/editor/v2/draft-song.js');

let pass = 0, fail = 0;
const check = (label, cond, detail = '') => {
    if (cond) { pass++; console.log('PASS: ' + label); }
    else { fail++; console.error('FAIL: ' + label + (detail ? ' — ' + detail : '')); }
};
const byId = (id) => document.getElementById(id);
const fire = (el, type) => el.dispatchEvent(new dom.window.Event(type, { bubbles: true }));

const draft = makeDraft({ songbook: 'MP', number: 5, components: [{ type: 'verse', number: 1, lines: [''] }] });
let changes = 0, discards = 0;
const panel = mountDraftPanel({ structure: byId('v2-structure'), metadata: byId('v2-metadata') }, {
    draft,
    getSongbooks: () => [{ abbr: 'MP', name: 'Mission Praise' }, { abbr: 'CP', name: 'Carol Praise' }],
    whenSongbooksReady: () => Promise.resolve(),
    findByBookAndNumber: (abbr, n) => (abbr === 'MP' && n === 9 ? 'MP-000009' : null),
    onChange: () => { changes++; },
    onDiscard: () => { discards++; },
});
const remove = mountDraftPlaceholders(byId);

const meta = byId('v2-metadata');
const [selBook] = meta.querySelectorAll('select');
const [inNum, inTitle, inAlt] = meta.querySelectorAll('input');
check('the songbook list is filled and the draft songbook is selected', selBook.options.length === 2 && selBook.value === 'MP');
check('the number box shows the draft number', inNum.value === '5');
check('the form says nothing is in the database yet', /not been saved yet/.test(meta.textContent) && /Nothing is in the database until you press Save/.test(meta.textContent));

inTitle.value = 'Amazing Grace'; fire(inTitle, 'input');
check('typing a title changes the draft and tells the shell', draft.title === 'Amazing Grace' && changes === 1);
selBook.value = 'CP'; fire(selBook, 'change');
check('choosing another songbook changes the draft', draft.songbook === 'CP');
inNum.value = '9'; fire(inNum, 'input');
check('a number is stored as a whole number', draft.number === 9);
inNum.value = ''; fire(inNum, 'input');
check('an empty number is stored as none', draft.number === null);
inAlt.value = 'Wondrous Love'; fire(Array.from(meta.querySelectorAll('button')).find((b) => b.textContent === 'Add'), 'click');
check('adding an alternative title puts it on the draft and in the list', draft.altTitles.join('|') === 'Wondrous Love' && /Wondrous Love/.test(meta.textContent));
fire(meta.querySelector('.btn-close'), 'click');
check('removing an alternative title takes it off the draft', draft.altTitles.length === 0);

const st = byId('v2-structure');
const ta = st.querySelector('textarea');
ta.value = 'Amazing grace\nhow sweet'; fire(ta, 'input');
check('typing the words of a section splits them into lines', draft.components[0].lines.join('|') === 'Amazing grace|how sweet');
const typeSel = st.querySelector('select');
typeSel.value = 'chorus'; fire(Array.from(st.querySelectorAll('button')).find((b) => b.textContent === 'Add section'), 'click');
check('adding a chorus appends a section with number 0', draft.components.length === 2 && draft.components[1].type === 'chorus' && draft.components[1].number === 0);
typeSel.value = 'verse'; fire(Array.from(st.querySelectorAll('button')).find((b) => b.textContent === 'Add section'), 'click');
check('adding another verse numbers it 2', draft.components[2].type === 'verse' && draft.components[2].number === 2 && draft.components.every((c, i) => c.sortOrder === i));
fire(Array.from(st.querySelectorAll('button')).find((b) => b.textContent === 'Remove'), 'click');
check('removing a section renumbers the order', draft.components.length === 2 && draft.components.every((c, i) => c.sortOrder === i));

const langOut = meta.querySelector('.ietf-picker .ietf-tag-output');
check('the new-song form offers the shared language picker', langOut !== null);
if (langOut) {
    draft.language = 'de';
    fire(meta.querySelector('.ietf-picker-language'), 'focusout');
    check('leaving the boxes before the picker has filled them keeps the language', draft.language === 'de');
    langOut.value = 'tr';
    fire(meta.querySelector('.ietf-picker-language'), 'input');
    check('choosing a language puts it on the draft and in the first Save', draft.language === 'tr' && draftToRequest(draft).snapshot.song.Language === 'tr');
    langOut.value = '';
    fire(meta.querySelector('.ietf-picker-language'), 'input');
    check('clearing it sends none', draft.language === '' && !('Language' in draftToRequest(draft).snapshot.song));
}

fire(Array.from(meta.querySelectorAll('button')).find((b) => b.textContent === 'Discard this draft'), 'click');
check('the Discard button asks the shell (it does not delete anything itself)', discards === 1);
panel.showProblem('Song 9 already exists.', 'number');
check('a refused Save is shown in words on the form', /Song 9 already exists/.test(meta.textContent) && !meta.querySelector('[role="alert"]').classList.contains('d-none'));

for (const id of ['v2-credits', 'v2-links', 'v2-tags', 'v2-media', 'v2-preview', 'v2-revisions']) {
    check(`every tab that needs a saved song says so: ${id}`, /Save the song first to use this/.test(byId(id).textContent));
}
check('panes that are only sub-panels stay empty (counterparts, arrangement)', byId('v2-counterparts').textContent === '' && byId('v2-arrangement').textContent === '');
remove();
check('removing the notes empties the panes again', byId('v2-media').textContent === '');
panel.teardown();
check('teardown empties the draft panes', meta.textContent === '' && st.textContent === '');
check('the draft form makes no request', requests === 0 && !/\bfetch\s*\(/.test(fs.readFileSync(SRC, 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '')));

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail > 0 ? 1 : 0);
