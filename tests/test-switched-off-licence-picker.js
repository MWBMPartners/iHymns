/**
 * The songbook edit box keeps a stored default rights key that is switched off:
 * it gets its own "(switched off)" option, stays selected, and the option does
 * not carry over to the next book. Runs the page's own code in jsdom.
 * Server half: tests/php/test-licence-switched-off.php.
 *
 * Usage: node tests/test-switched-off-licence-picker.js
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';

const page = readFileSync(new URL('../appWeb/public_html/manage/songbooks.php', import.meta.url), 'utf8');
const code = page.match(/\[\['edit-default-lyrics-rights'[\s\S]*?\n {12}\}\);/)?.[0];
assert.ok(code, 'the code that fills the two default rights pickers is in songbooks.php');

const select = (id) => `<select id="${id}"><option value="">none</option><option value="ccli">CCLI</option></select>`;
const { window } = new JSDOM(select('edit-default-lyrics-rights') + select('edit-default-music-rights'));
const run = new Function('row', 'document', 'Option', code);
const fill = (row) => run(row, window.document, window.Option);
const lyrics = window.document.getElementById('edit-default-lyrics-rights');
const music = window.document.getElementById('edit-default-music-rights');

fill({ default_lyrics_rights: 'mrl', default_music_rights: 'ccli', rights_switched_off: { mrl: 'MRL (switched off)' } });
assert.equal(lyrics.value, 'mrl', 'the stored key stays selected');
assert.equal(lyrics.selectedOptions[0].textContent, 'MRL (switched off)');
assert.equal(music.value, 'ccli');
assert.equal([...music.options].some((o) => o.value === 'mrl'), false, 'only the picker that stores it offers it');

fill({ default_lyrics_rights: '', default_music_rights: '', rights_switched_off: [] });
assert.equal(lyrics.value, '');
assert.equal([...lyrics.options].some((o) => o.value === 'mrl'), false, 'the next book is not offered it');

console.log('PASS: a switched-off default rights key stays selected in the songbook edit box');
