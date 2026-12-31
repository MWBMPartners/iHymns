/**
 * tests/test-editor-restore-language.js — restoring a private draft shows the
 * restored language in the language boxes (#2552)
 *
 * ELI5: a draft remembers that you had changed the language. Pressing Restore
 * must put that language back on screen, not only in the waiting list.
 *
 * HOW: runs the REAL restoreQueued() cut out of manage/editor/v2/metadata-tab.js
 * against the REAL language boxes and picker, with a pretend name lookup.
 *
 *   node tests/test-editor-restore-language.js
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><body></body>');
globalThis.window = dom.window;
globalThis.document = dom.window.document;
globalThis.Event = dom.window.Event;
const NAMES = { en: 'English', pt: 'Portuguese', PT: 'Portugal' };
globalThis.fetch = async (url) => {
    const q = new URL(url, 'http://x').searchParams.get('q') || '';
    return { ok: true, json: async () => ({ suggestions: NAMES[q] ? [{ code: q, name: NAMES[q] }] : [] }) };
};
const settle = () => new Promise((r) => setTimeout(r, 20));

const v2 = '../appWeb/public_html/manage/editor/v2/';
const { languagePickerBox } = await import(v2 + 'language-picker-box.js');
const { bootIetfLanguagePicker } = await import('../appWeb/public_html/js/modules/ietf-language-picker.js');
const src = fs.readFileSync(new URL(v2 + 'metadata-tab.js', import.meta.url), 'utf8');
const at = src.indexOf('function restoreQueued(list) {');
assert.ok(at > -1, 'restoreQueued is in v2/metadata-tab.js');
const fn = src.slice(at, src.indexOf('\n    }', at) + '\n    }'.length);

const box = languagePickerBox('ed2', 'meta-language-lang', 'en');
document.body.appendChild(box);
const picker = bootIetfLanguagePicker(box);
await settle();
const shown = () => [box.querySelector('.ietf-picker-language').value, box.querySelector('.ietf-picker-region').value];
assert.deepEqual(shown(), ['English', ''], 'the saved language is shown first');

const song = { Language: 'en' };
const queued = [];
const world = {
    document, String, Number, lastSavedTag: 'en',
    languageBox: { picker, output: box.querySelector('.ietf-tag-output') },
    store: { get: () => song },
    pw: { queue: (key, value) => queued.push([key, value]) },
    save: () => {},
};
vm.createContext(world);
vm.runInContext(fn, world);

world.restoreQueued([{ key: 'language', value: 'pt-PT', base: 'en' }]);
/* Read at once: a focus change before the names arrive must not send the old tag back. */
assert.equal(world.languageBox.output.value, 'pt-PT', 'the tag to be saved is the restored one at once');
assert.equal(world.lastSavedTag, 'pt-PT', 'going back to the old tag counts as a change');
assert.equal(song.Language, 'pt-PT');
assert.deepEqual(queued, [['language', 'pt-PT']], 'the restored language waits to be saved');
await settle();
assert.deepEqual(shown(), ['Portuguese', 'Portugal'], 'the boxes show the restored language');
assert.equal(box.querySelector('.ietf-tag-output').value, 'pt-PT');

world.restoreQueued([{ key: 'language', value: '', base: 'en' }]);
await settle();
assert.deepEqual(shown(), ['', ''], 'a restored "no language" empties the boxes');
assert.ok(src.includes('languageBox = { picker: bootIetfLanguagePicker(lwrap), output: langTagOutput };'),
    'the tab keeps the picker it boots, for restoreQueued');
console.log('✓ a restored language is shown in the language boxes');
