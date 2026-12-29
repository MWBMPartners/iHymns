/**
 * test-editor-every-detail.js — the "Every detail" download of the ticked songs (#1601, D-174).
 *
 * ELI5: checks the file gets the right name and keeps everything, and that the
 * editor asks the server's export check for it. The access rule itself is
 * tested in tests/php/test-export-scope-staff.php.
 */
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { everyDetailFile } from '../appWeb/public_html/manage/editor/v2/every-detail.js';

const song = (id, songbook, number, title) => ({ id, songbook, number, title, lineTranslations: [{ text: 'x' }] });
const books = [{ abbr: 'CP', name: 'Carol Praise' }];

const one = everyDetailFile([song('CP-7', 'CP', 7, 'Seven')], [{ songbook: 'CP', number: 7 }], books, '2026-12-29');
assert.match(one.filename, /^007 \(CP\) - Seven.*\.json$/);
const book = everyDetailFile([song('CP-1', 'CP', 1, 'A'), song('CP-2', 'CP', 2, 'B')], [], books, '2026-12-29');
assert.match(book.filename, /^Carol Praise \(CP\).*\.json$/);
const mixed = everyDetailFile([song('CP-1', 'CP', 1, 'A'), song('MP-1', 'MP', 1, 'B')], [], books, '2026-12-29');
assert.strictEqual(mixed.filename, 'songs-export-2026-12-29.json');
assert.deepStrictEqual(JSON.parse(mixed.text).songs.map((s) => s.id), ['CP-1', 'MP-1']);
assert.strictEqual(JSON.parse(mixed.text).songs[0].lineTranslations[0].text, 'x', 'nothing is trimmed from a song');

const page = readFileSync(new URL('../appWeb/public_html/manage/editor/editor2.php', import.meta.url), 'utf8');
assert.ok(/all\.value = 'every-detail'/.test(page), 'the option is offered');
assert.ok(/exportSongsFor\(ids, \{ details: everyDetail \}\)/.test(page), 'the songs come from the checked export read');
assert.ok(/downloadEveryDetail\(r\)/.test(page), 'the file is downloaded');
const check = readFileSync(new URL('../appWeb/public_html/manage/editor/v2/export-check.js', import.meta.url), 'utf8');
assert.ok(/details \? \{ details: true \}/.test(check), 'the server is asked for every detail');

console.log('test-editor-every-detail: all checks passed');
