/**
 * One song gets one file name from every ProPresenter route (#2296): single song,
 * songbook, set list, editor v2 and the old editor. The width comes from the
 * songbook's highest number, sent with the song (`songbookMaxNumber`).
 * The server side is in tests/php/test-pp7-credit-fields.php.
 *
 * All names are invented. Run: node tests/test-pp7-padding.js
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';
import protobuf from 'protobufjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (f) => fs.readFileSync(path.join(ROOT, f), 'utf8');
const EDITOR = 'appWeb/public_html/manage/editor/';
const bundle = JSON.parse(read(EDITOR + 'protos/proto-bundle.json'));
const sandbox = { window: {}, protobuf, crypto: globalThis.crypto, TextEncoder, TextDecoder, Uint8Array, Uint32Array, setTimeout, console };
vm.createContext(sandbox);
vm.runInContext(read(EDITOR + 'propresenter-export.js'), sandbox);
const pp7 = sandbox.window.iHymnsProPresenter;
await pp7.init({ protobuf, bundle });

const song = { id: 'ZZ-0042', title: 'Invented Song', number: 42, songbook: 'ZZ', songbookMaxNumber: 350,
    components: [{ type: 'verse', number: 1, lines: ['blorp fen'] }] };
const WANT = '042 (ZZ) - Invented Song.pro';

const source = read(EDITOR + 'v2/export.js');
const lift = (name) => {
    const at = source.indexOf('function ' + name + '(');
    assert.ok(at >= 0, name);
    return source.slice(at, source.indexOf('\n}\n', at) + 3);
};
const v2 = {};
vm.createContext(v2);
vm.runInContext(lift('runningOrder') + lift('buildExportSong'), v2);
const slices = { song: { SongId: 'ZZ-0042', Title: 'Invented Song', Number: 42, SongbookAbbr: 'ZZ' },
    songbookMaxNumber: 350, components: song.components };

const names = {
    'single song': (await pp7.exportSong(song, {})).filename,
    'old editor (its own song-count width)': (await pp7.exportSong(song, { padNumber: 4 })).filename,
    'songbook': (await pp7._internal.buildBulkFiles([song], {}))[0].name,
    'set list': (await pp7._internal.buildSetlistProFiles([song], {}))[0].name,
    'editor v2': (await pp7.exportSong(v2.buildExportSong({ get: (k) => slices[k] }), {})).filename,
};
for (const [route, name] of Object.entries(names)) assert.equal(name, WANT, route);

/* A song saved before the number was sent keeps the caller's width. */
const { songbookMaxNumber, ...old } = song;
assert.equal((await pp7.exportSong(old, { padNumber: 4 })).filename, '0' + WANT);

assert.match(read(EDITOR + 'editor2.php'), /store\.set\('songbookMaxNumber', data\.songbookMaxNumber/);
assert.match(read(EDITOR + 'api2.php'), /'songbookMaxNumber'\s*=>/);

console.log('  ✓ one file name from ' + Object.keys(names).length + ' routes');
