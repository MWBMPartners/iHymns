/**
 * Credit names are plain text in every exported file (#2296).
 *
 * The editor holds each credit as an object; joined as they were, the files said
 * "[object Object]". This runs the editor's OWN export step (lifted from
 * v2/export.js) into every exporter.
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

/* The editor's own export step, run on a stand-in for its store: a credit is
   held as {name, slug}, and only the name may reach a file. */
const exportJs = read('v2/export.js');
function lift(name) {
    const at = exportJs.indexOf('function ' + name + '(');
    assert.ok(at >= 0, name + ' is in v2/export.js');
    return exportJs.slice(at, exportJs.indexOf('\n}\n', at) + 3);
}
vm.runInContext(lift('buildExportSong') + 'function runningOrder() { return []; }', sandbox);

const ROLES = ['writers', 'composers', 'arrangers', 'adaptors', 'translators', 'artists'];
const credits = {};
ROLES.forEach((r) => { credits[r] = [{ name: 'Zan ' + r.slice(0, 4) + 'son Jr.', slug: 'zan' }]; });
const stored = {
    song: { SongId: 'ZZ-0001', Number: 1, Title: 'Invented Title', SongbookAbbr: 'ZZ', SongbookName: 'Zed Book' },
    credits,
    components: [{ type: 'verse', number: 1, lines: ['blorp fen'] }],
};
const ready = sandbox.buildExportSong({ get: (k) => stored[k] });
assert.equal(typeof stored.credits.writers[0], 'object', 'the editor\'s own copy is left alone');
assert.equal(ready.writers[0], 'Zan writson Jr.');
/* The same song still holding objects, as the exporter may be handed it. */
const drawn = Object.assign({}, ready);
ROLES.forEach((r) => { drawn[r] = [{ first: 'Zan', surname: r.slice(0, 4) + 'son', suffix: 'Jr.' }]; });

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

console.log('  ✓ credit names are plain text in ' + texts.length + ' formats');
