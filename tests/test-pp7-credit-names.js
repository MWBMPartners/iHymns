/**
 * Credit names are plain text in every exported file (#2296).
 *
 * The old editor turns each credit into {first, surname, suffix} when it draws
 * its form; joined as they were, the files said "[object Object]". This runs the
 * editor's OWN functions (lifted from editor.js) into every exporter.
 *
 * Run: node tests/test-pp7-credit-names.js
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
ROLES.forEach((r) => { drawn[r] = sandbox.normaliseCreditParts ? song[r].map(sandbox.normaliseCreditParts) : []; });
assert.equal(typeof drawn.writers[0], 'object');

const ready = sandbox.songWithTextCredits(drawn);
assert.equal(typeof drawn.writers[0], 'object', 'the editor\'s own copy is left alone');
assert.equal(ready.writers[0], 'Zan writson Jr.');

const texts = [];
let formats = 0;
for (const key of Object.keys(fmt)) {
    if (key === '_internal' || typeof fmt[key].build !== 'function') continue;
    const out = fmt[key].build(ready, {});
    texts.push([key, typeof out === 'string' ? out : JSON.stringify(out)]);
    formats++;
}
assert.ok(formats >= 6, 'every text format was built (' + formats + ')');
await pp7.init({ protobuf, bundle: JSON.parse(read('protos/proto-bundle.json')) });
const bytes = await pp7.buildPresentation(ready, { preSlideOrder: 'title' });
texts.push(['proPresenter7', Buffer.from(bytes).toString('utf8')]);
for (const [key, text] of texts) assert.ok(!text.includes('[object'), key + ' holds no [object ...]');

/* The exporter also reads either shape of object by itself. */
const direct = await pp7.buildPresentation(drawn, { preSlideOrder: 'title' });
assert.ok(!Buffer.from(direct).toString('utf8').includes('[object'), 'ProPresenter with object credits');
assert.deepEqual([...pp7._internal.creditNames([{ name: ' Ann One ' }, 'ann one', { first: 'Bo', surname: 'Two' }, '', null])],
    ['Ann One', 'Bo Two']);

/* Every place the old editor makes a file from its own copy converts it first. */
const index = read('index.php');
const asks = index.match(/allowedScreenSongs\(\[[^\]]*\]\)/g) || [];
assert.ok(asks.length >= 2, 'the old editor export paths were found');
for (const a of asks) assert.ok(a.includes('songWithTextCredits('), a + ' must convert the credits');

console.log('  ✓ credit names are plain text in ' + texts.length + ' formats');
