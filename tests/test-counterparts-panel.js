/**
 * tests/test-counterparts-panel.js — the editor's counterparts panel (#2441 step 7)
 *
 * ELI5: a song that only shares the title can be opened or dismissed, never linked,
 * and what the server says goes on the screen as text, not as page code.
 *
 *   node tests/test-counterparts-panel.js
 */
import { JSDOM } from 'jsdom';
import { mountCounterpartsPanel } from '../appWeb/public_html/manage/editor/v2/counterparts-panel.js';

const dom = new JSDOM('<!doctype html><div id="box"></div>');
globalThis.window = dom.window;
globalThis.document = dom.window.document;

let pass = 0, fail = 0;
const check = (label, cond, detail = '') => {
    if (cond) { pass++; console.log('PASS: ' + label); } else { fail++; console.error('FAIL: ' + label + (detail ? ' — ' + detail : '')); }
};

const row = (id, kind, extra = {}) => ({ kind, score: 0.95, reasons: ['Same words'], other: { songId: id, title: 'Harbour Lantern', songbook: id.slice(0, 3), number: 1 }, ...extra });
const answers = {
    suggestions: [row('BBB-1', 'agree'), row('GGG-1', 'differ')],
    sameTitle: [row('CCC-1', 'differ', { reasons: ['<img src=x onerror=alert(1)>', 'Different words'] }), row('DDD-1', 'check', { score: null })],
};
const linked = [];
const api = {
    songLinks: async () => ({ links: [] }),
    songLinkSuggestions: async () => answers,
    songLinkAdd: async (a, b) => { linked.push(b); },
    songLinkSuggestionDismiss: async () => ({}),
};
const box = document.getElementById('box');
mountCounterpartsPanel(box, { api, songId: 'AAA-1' });
await new Promise((r) => setTimeout(r, 0));

const rowOf = (id) => [...box.querySelectorAll('strong')].find((s) => s.textContent === id).closest('.d-flex');
const has = (id, label) => rowOf(id).querySelector(`[aria-label="${label}"]`) !== null;
check('a possible match has a Link button', has('BBB-1', 'Link as the same hymn'));
check('a same-title song with different words has no Link button', !has('CCC-1', 'Link as the same hymn'));
check('a same-title song that cannot be told has no Link button', !has('DDD-1', 'Link as the same hymn'));
check('a differ row has no Link button, whichever list it arrives in', !has('GGG-1', 'Link as the same hymn'));
check('same-title rows offer Open and Dismiss', rowOf('CCC-1').querySelector('a')?.getAttribute('href') === '/manage/editor/?song=CCC-1' && has('CCC-1', 'Dismiss — different hymns'));
check('reasons are shown', rowOf('CCC-1').textContent.includes('Different words'));
check('reasons are text, never page code', box.querySelector('img') === null && rowOf('CCC-1').textContent.includes('<img src=x'));
check('both headings say what the list is', box.textContent.includes('Possible matches in other songbooks:') && box.textContent.includes('Same title in other songbooks.'));

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
