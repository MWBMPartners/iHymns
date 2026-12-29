/**
 * tests/test-editor-language-blur.js — the song editor saves a language only
 * when the curator changed it (#2137 reviews)
 *
 * ELI5: the language picker's boxes report every focus change. A focus change
 * on its own must not mark the song as changed, or a later save writes the
 * language again for nothing.
 *
 * HOW: runs the REAL onLanguageChangeEvent() cut out of
 * manage/editor/v2/metadata-tab.js, with a fake hidden field, and counts what
 * it sends. Deleting the "same value" line turns it red.
 *
 *   node tests/test-editor-language-blur.js
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const src = fs.readFileSync(path.join(__dirname, '..', 'appWeb', 'public_html', 'manage', 'editor', 'v2', 'metadata-tab.js'), 'utf8');
const at = src.indexOf('const onLanguageChangeEvent = function () {');
assert.ok(at > -1, 'onLanguageChangeEvent is in v2/metadata-tab.js');
const fn = src.slice(at, src.indexOf('\n            };', at) + '\n            };'.length);

function run(stored, composed) {
    const box = { lastSavedTag: stored, song: { Language: stored }, langTagOutput: { value: composed }, sent: [] };
    box.debouncedSave = (field, value) => box.sent.push([field, value]);
    vm.createContext(box);
    vm.runInContext(fn + '\nonLanguageChangeEvent();', box);
    return box;
}

for (const [stored, composed, why] of [
    ['en-u-ca-gregory', 'en-u-ca-gregory', 'a tag the picker keeps as it was'],
    ['en', 'en', 'an ordinary tag'],
    ['und', '', 'a song marked und, shown as empty boxes'],
    ['', '', 'a song with no language'],
]) {
    assert.deepEqual(run(stored, composed).sent, [], 'focus change only, ' + why + ': nothing is saved');
}
const changed = run('en', 'pt-PT');
assert.deepEqual(changed.sent, [['language', 'pt-PT']]);
assert.equal(changed.song.Language, 'pt-PT');
assert.deepEqual(run('en', '').sent, [['language', '']], 'clearing the language is a real change');
console.log('✓ a language is saved only when it changed');
