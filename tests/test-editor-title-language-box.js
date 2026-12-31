/**
 * iHymns — the editor says what a new language did to the title (#2544, D-232)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: puts the Title box on a pretend page and hands it the answers a language
 * save gives. Plan: docs/plans/title-case-song-titles.md section 9.5.
 *
 *   node tests/test-editor-title-language-box.js
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!DOCTYPE html><div><input id="t"></div>');
globalThis.document = dom.window.document;
const { mountTitleCaseBox, tickToSend } = await import('../appWeb/public_html/manage/editor/v2/title-case-box.js');

let failed = 0, passed = 0;
function check(label, fn) {
    try { fn(); passed++; console.log('  PASS  ' + label); }
    catch (e) { failed++; console.log('  FAIL  ' + label + ' - ' + e.message); }
}
/** A fresh box holding `value`, recording what it asks the tab to do. */
function mount(value, ready = true) {
    const host = document.createElement('div');
    const input = document.createElement('input');
    input.value = value;
    host.appendChild(input);
    const calls = [];
    const box = mountTitleCaseBox({
        input, ready, asTyped: false,
        onTick: (v) => calls.push(['tick', v]),
        onTitle: (v) => calls.push(['title', v]),
        onAdjusted: (was, now) => calls.push(['adjusted', was, now]),
    });
    const note = () => host.querySelector('#meta-title-case-note');
    return { input, box, calls, note, button: () => note().querySelector('button'), tick: () => host.querySelector('#meta-titleAsTyped') };
}
const changed = { title: 'Pan de Vida', previousTitle: 'Pan De Vida' };

console.log('The title was changed');
check('the box shows the new title and says so', () => {
    const m = mount('Pan De Vida');
    m.box.languageSaved(changed);
    assert.equal(m.input.value, 'Pan de Vida');
    assert.match(m.note().textContent, /^Title changed to "Pan de Vida" to match the language\./);
    assert.deepEqual(m.calls, [['adjusted', 'Pan De Vida', 'Pan de Vida']]);
});
check('"Keep the earlier capitals" ticks the box and queues the earlier title', () => {
    const m = mount('Pan De Vida');
    m.box.languageSaved(changed);
    assert.equal(m.button().textContent, 'Keep the earlier capitals');
    m.button().click();
    assert.equal(m.tick().checked, true);
    assert.equal(m.input.value, 'Pan De Vida');
    assert.deepEqual(m.calls.slice(1), [['tick', 1], ['title', 'Pan De Vida']]);
});
check('a site without the tick offers no button', () => {
    const m = mount('Pan De Vida', false);
    m.box.languageSaved(changed);
    assert.equal(m.input.value, 'Pan de Vida');
    assert.equal(m.button(), null);
});

console.log('A person should look');
check('the message, and "Use what was typed" queues it', () => {
    const m = mount('Grosser Gott');
    m.box.languageSaved({ titleCheck: true, titleTyped: 'GROSSER GOTT' });
    assert.match(m.note().textContent, /^Titles in this language are kept as typed\. Please check the capitals\./);
    assert.equal(m.input.value, 'Grosser Gott');
    assert.equal(m.button().textContent, 'Use what was typed');
    m.button().click();
    assert.equal(m.input.value, 'GROSSER GOTT');
    assert.deepEqual(m.calls, [['title', 'GROSSER GOTT']]);
});
check('with no typed wording there is no button', () => {
    const m = mount('Grosser Gott');
    m.box.languageSaved({ titleCheck: true });
    assert.match(m.note().textContent, /Please check the capitals/);
    assert.equal(m.button(), null);
});

console.log('Left alone');
check('a title typed since is not overwritten', () => {
    const m = mount('something else');
    m.box.languageSaved(changed);
    assert.equal(m.input.value, 'something else');
    assert.equal(m.note().textContent, '');
});
check('with the tick on, nothing happens', () => {
    const m = mount('Pan De Vida');
    m.tick().checked = true;
    m.box.languageSaved(changed);
    assert.equal(m.input.value, 'Pan De Vida');
    assert.equal(m.note().textContent, '');
});
check('an answer with nothing about the title says nothing', () => {
    const m = mount('Pan De Vida');
    m.box.languageSaved({ ok: true });
    assert.equal(m.note().textContent, '');
});

console.log('The wiring');
const tab = readFileSync(new URL('../appWeb/public_html/manage/editor/v2/metadata-tab.js', import.meta.url), 'utf8');
check('the metadata tab hands the language answer to the box', () => assert.match(tab, /titleBox\.languageSaved\(res\)/));
check('a title save carries the tick; a language save only when the person changed it (#2553)', () => {
    const m = mount('Pan De Vida');
    assert.equal(tickToSend('title', m.box, {}), false);
    assert.equal(tickToSend('language', m.box, {}), undefined);   // an editor left open must not clear a colleague's tick
    m.tick().checked = true;
    assert.equal(tickToSend('language', m.box, { titleTickChanged: true }), true);
    assert.equal(tickToSend('number', m.box, { titleTickChanged: true }), undefined);
    assert.equal(tickToSend('language', null, { titleTickChanged: true }), undefined);
});
check('the tab uses it, marks a changed tick, and forgets the mark once saved', () => {
    assert.match(tab, /const keep = tickToSend\(field, titleBox, store\.get\('song'\)\);/);
    assert.match(tab, /onTick: \(v\) => \{ song\.TitleAsTyped = v; song\.titleTickChanged = true;/);
    assert.match(tab, /delete saved\.titleTickChanged;/);
});
check('the old offer is gone', () => assert.doesNotMatch(tab, /titleSuggestion/));
const books = readFileSync(new URL('../appWeb/public_html/manage/songbooks.php', import.meta.url), 'utf8');
check('"apply to all songs" says titles will be adjusted, and reports the counts', () => {
    assert.match(books, /Titles will be adjusted to match the language/);
    assert.match(books, /titlesAdjusted/);
    assert.match(books, /titlesToCheck/);
});
const languages = readFileSync(new URL('../appWeb/public_html/manage/languages.php', import.meta.url), 'utf8');
check('the tag rename says titles will be adjusted, and reports the counts', () => {
    assert.match(languages, /Titles will be adjusted to match the new language/);
    assert.match(languages, /d\.titles_adjusted/);
});

console.log('A restored draft');
/* The real tab, a restored draft holding the tick and a language, and what Save then sends. */
const page = new JSDOM('<!DOCTYPE html><div id="root"></div>', { url: 'https://example.test/manage/editor/editor2.php' });
globalThis.window = page.window;
globalThis.document = page.window.document;
page.window._iHymnsTitleAsTypedReady = true;
const { mountMetadataTab } = await import('../appWeb/public_html/manage/editor/v2/metadata-tab.js');
let state = { song: { Title: 'Pan De Vida', Language: 'en', TitleAsTyped: 0 } };
const sent = [], queues = [];
const teardown = mountMetadataTab(page.window.document.getElementById('root'), {
    store: { get: (k) => state[k], set: (k, v) => { state[k] = v; }, subscribe: () => () => {} },
    api: { updateMetadata: (id, field, value, extra) => { sent.push([field, value, extra]); return Promise.resolve({ ok: true }); }, listAltTitles: () => Promise.resolve({ ok: true, titles: [] }) },
    songId: 'ZZ-0001', toast: () => {}, getSongbooks: () => [], registerPending: (q) => queues.push(q),
});
const content = queues.find((q) => q.tab === 'metadata');
content.restore([{ key: 'metadata|titleAsTyped', value: 1, base: 0 }, { key: 'metadata|language', value: 'es', base: 'en' }]);
await content.flush();
check('the language is sent first, with the restored tick (#2553)', () => {
    assert.deepEqual(sent.map((c) => c[0]), ['language', 'titleAsTyped']);
    assert.deepEqual(sent[0][2], { titleAsTyped: true });
});
teardown();

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
