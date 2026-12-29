/**
 * The old editor's exports name people in plain text (#2296).
 *
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * Drawing the credits form turns each name into {first, surname, suffix} in the
 * open song; an exporter that joins those writes "[object Object]". This runs
 * the editor's OWN functions (lifted from editor.js) into every exporter.
 *
 * Run: node tests/test-old-editor-export-names.js
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';
import protobuf from 'protobufjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const EDITOR = path.join(ROOT, 'appWeb/public_html/manage/editor');
const read = (f) => fs.readFileSync(path.join(EDITOR, f), 'utf8');

const sandbox = {
    window: {}, protobuf, crypto: globalThis.crypto, TextEncoder, TextDecoder, Uint8Array, Uint32Array,
    Blob: globalThis.Blob, URL: undefined, document: undefined, fetch: undefined, setTimeout,
    console, Buffer, btoa: globalThis.btoa,
};
vm.createContext(sandbox);
vm.runInContext(read('propresenter-export.js'), sandbox);
vm.runInContext('var iHymnsProPresenter = window.iHymnsProPresenter;', sandbox);
vm.runInContext(read('format-export.js'), sandbox);
const pp7 = sandbox.window.iHymnsProPresenter;
const fmt = sandbox.window.iHymnsFormatExport || sandbox.iHymnsFormatExport;
assert.ok(pp7 && fmt, 'exporters loaded');

/* The editor's own functions, cut out of editor.js. */
const editor = read('editor.js');
function lift(name) {
    const at = editor.indexOf('function ' + name + '(');
    assert.ok(at >= 0, name + ' is in editor.js');
    return editor.slice(at, editor.indexOf('\n}\n', at) + 3);
}
const suffix = editor.match(/var CREDIT_NAME_SUFFIX_PATTERN = .*;\n/);
assert.ok(suffix);
vm.runInContext(suffix[0] + ['composePersonNameJs', 'decomposePersonNameJs', 'normaliseCreditParts',
    'creditEntryAsString', 'songWithTextCredits'].map(lift).join('\n'), sandbox);

const ROLES = ['writers', 'composers', 'arrangers', 'adaptors', 'translators', 'artists'];
const song = { id: 'ZZ-0001', number: 1, title: 'Invented Title', songbook: 'ZZ', songbookName: 'Zed Book',
    components: [{ type: 'verse', number: 1, lines: ['blorp fen'] }] };
ROLES.forEach((r) => { song[r] = ['Zan ' + r.slice(0, 4) + 'son Jr.']; });
/* What the form's drawing does to the in-memory song. */
const drawn = Object.assign({}, song);
ROLES.forEach((r) => { drawn[r] = song[r].map(sandbox.normaliseCreditParts); });
assert.equal(typeof drawn.writers[0], 'object');

const ready = sandbox.songWithTextCredits(drawn);
assert.equal(typeof drawn.writers[0], 'object', 'the editor\'s own copy is left alone');
ROLES.forEach((r) => assert.equal(ready[r][0], song[r][0], r + ' is plain text again'));

const texts = [];
let formats = 0;
for (const key of Object.keys(fmt)) {
    if (key === '_internal' || typeof fmt[key].build !== 'function') continue;
    const out = fmt[key].build(ready, {});
    texts.push([key, typeof out === 'string' ? out : JSON.stringify(out)]);
    formats++;
}
assert.ok(formats >= 5, 'every text format was built (' + formats + ')');
await pp7.init({ protobuf, bundle: JSON.parse(read('protos/proto-bundle.json')) });
const bytes = await pp7.buildPresentation(ready, { preSlideOrder: 'title' });
texts.push(['proPresenter7', Buffer.from(bytes).toString('utf8')]);
for (const [key, text] of texts) assert.ok(!text.includes('[object'), key + ' holds no [object ...]');
assert.ok(texts.at(-1)[1].includes(song.writers[0]), 'the ProPresenter file names the writer');

/* Every place the old editor makes a file from its own copy of a song converts it first. */
const index = read('index.php');
const calls = [...index.matchAll(/\.exportSong\(\s*([^\n]*)/g)].map((m) => m[1]);
assert.ok(calls.length >= 2, 'the old editor export calls were found');
/* A call is safe when it converts in place, or passes what the export check returned for a converted copy. */
for (const c of calls) assert.ok(c.startsWith('songWithTextCredits(') || c.startsWith('allowed[0]'), c + ' must convert the credits');
for (const a of index.match(/allowedScreenSongs\(\[[^\n]*/g) || []) {
    assert.ok(a.includes('songWithTextCredits('), a + ' must convert the credits');
}

console.log('  ✓ old editor exports: names are plain text in ' + texts.length + ' formats');
