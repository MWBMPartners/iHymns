/**
 * iHymns — ProPresenter set-list (.proplaylist) export (#2296 step 5)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 * This software is proprietary.
 *
 * ELI5: a set list is downloaded for ProPresenter. A song sung twice must be
 * one file, a custom order must be kept, "lines per slide" must work, and the
 * playlist must look like the ones ProPresenter itself writes.
 *
 * Where the expected values come from (never from our own exporter):
 *   - the committed fixture playlists in tests/fixtures/propresenter/ (root
 *     node name, music key, the fields a presentation item has);
 *   - docs/plans/propresenter7-fix-2296.md, E7 and E4, which record two real
 *     ProPresenter 21.4 playlists that are not committed (they hold other
 *     people's song titles): no type on the nodes, root `expanded`, platform,
 *     root SHOW with `Libraries/<library>/<file>`, application_info, `data`
 *     last;
 *   - section orders written out by hand below.
 *
 * Encodes with the CSP-safe static schema and decodes with the independent
 * reflection decoder.
 *
 * USAGE: node tests/test-pp7-setlist-export.js   (also run by npm test)
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import zlib from 'node:zlib';
import { fileURLToPath } from 'node:url';
import protobuf from 'protobufjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const ED = path.join(ROOT, 'appWeb', 'public_html', 'manage', 'editor');
/* proto-bundle.json lists each enum's names alphabetically, and protobufjs takes
   the first name as the default, so (for example) a real `platform: 1` would
   read back as "not set". proto3's default is the value 0: list values by number. */
function enumsByNumber(node) {
    if (node.values) node.values = Object.fromEntries(Object.entries(node.values).sort((a, b) => a[1] - b[1]));
    Object.values(node.nested || {}).forEach(enumsByNumber);
    return node;
}
const root = protobuf.Root.fromJSON(enumsByNumber(JSON.parse(fs.readFileSync(path.join(ED, 'protos', 'proto-bundle.json'), 'utf8'))));
const Presentation = root.lookupType('rv.data.Presentation');
const PlaylistDocument = root.lookupType('rv.data.PlaylistDocument');

/* A small reader for the ZIP's local entries, in file order. */
function readZip(buf) {
    const out = [];
    let pos = 0;
    while (pos + 30 <= buf.length && buf.readUInt32LE(pos) === 0x04034b50) {
        const method = buf.readUInt16LE(pos + 8);
        let csize = buf.readUInt32LE(pos + 18);
        const nlen = buf.readUInt16LE(pos + 26);
        const xlen = buf.readUInt16LE(pos + 28);
        const name = buf.toString('utf8', pos + 30, pos + 30 + nlen);
        const start = pos + 30 + nlen + xlen;
        if (csize === 0xffffffff) {
            /* ZIP64 sizes live in the extra field: uncompressed, then compressed. */
            csize = Number(buf.readBigUInt64LE(pos + 30 + nlen + 4 + 8));
        }
        const raw = buf.subarray(start, start + csize);
        out.push({ name, bytes: method === 8 ? zlib.inflateRawSync(raw) : raw });
        pos = start + csize;
    }
    return out;
}

const fixture = readZip(fs.readFileSync(path.join(ROOT, 'tests', 'fixtures', 'propresenter', 'bussnet-testplaylist.proplaylist')));
const fixtureDoc = PlaylistDocument.toObject(PlaylistDocument.decode(fixture.find((e) => e.name === 'data').bytes));
const fixtureItem = fixtureDoc.root_node.playlists.playlists[0].items.items.find((i) => i.presentation);

function load() {
    const st = { protobuf, Uint8Array, Math, Object, String, Number, Error, Array, Boolean };
    st.self = st;
    vm.createContext(st);
    vm.runInContext(fs.readFileSync(path.join(ED, 'protos', 'pp7-proto-static.js'), 'utf8'), st);
    const captured = [];
    class Blob { constructor(parts) { captured.push(Buffer.from(parts[0])); } }
    const sb = {
        window: { iHymnsPP7Proto: st.iHymnsPP7Proto }, protobuf, crypto: globalThis.crypto,
        TextEncoder, TextDecoder, Uint8Array, Uint32Array, Math, Object, Error, Array, String,
        Number, Boolean, JSON, isNaN, parseInt, Date, Promise, Buffer, Blob, encodeURIComponent, setTimeout,
        URL: { createObjectURL: () => 'blob:x', revokeObjectURL() {} },
        document: { createElement: () => ({ click() {}, style: {} }), body: { appendChild() {}, removeChild() {} } },
    };
    vm.createContext(sb);
    vm.runInContext(fs.readFileSync(path.join(ED, 'slide-lines.js'), 'utf8'), sb);
    vm.runInContext(fs.readFileSync(path.join(ED, 'propresenter-export.js'), 'utf8'), sb);
    return { ex: sb.window.iHymnsProPresenter, sb, captured };
}

const SONGS = [
    { id: 'T-0001', number: 1, title: 'Invented One', songbook: 'T', components: [
        { type: 'verse', number: 1, lines: ['a', 'b', 'c', 'd', 'e'] },
        { type: 'chorus', lines: ['f'] },
        { type: 'verse', number: 2, lines: ['g'] },
    ] },
    { id: 'T-0002', number: 2, title: 'Invented Two', songbook: 'T', components: [
        { type: 'verse', number: 1, lines: ['h'] },
    ] },
];

async function exportSet(setlist, options) {
    const { ex, sb, captured } = load();
    await ex.init();
    const inside = (v) => vm.runInContext('(' + JSON.stringify(v) + ')', sb);
    const result = await ex.exportSetlistAsProplaylist(inside(setlist), inside(SONGS), inside(options || {}));
    const entries = readZip(captured.at(-1));
    const doc = PlaylistDocument.toObject(PlaylistDocument.decode(entries.find((e) => e.name === 'data').bytes));
    const list = doc.root_node.playlists.playlists[0];
    const pros = new Map(entries.filter((e) => e.name !== 'data').map((e) =>
        [e.name, Presentation.toObject(Presentation.decode(e.bytes))]));
    /* What one playlist item will play: its file, arrangement and section names. */
    const played = (item) => {
        const file = decodeURIComponent(item.presentation.document_path.absolute_string.split('/').pop());
        const pro = pros.get(file);
        assert.ok(pro, 'item points at a file that is in the playlist: ' + file);
        const arr = pro.arrangements.find((a) => a.uuid.string === item.presentation.arrangement.string);
        assert.ok(arr, 'item points at an arrangement that is in its file');
        const groups = new Map(pro.cue_groups.map((g) => [g.group.uuid.string, g]));
        return { file, pro, arr, names: arr.group_identifiers.map((id) => groups.get(id.string).group.name) };
    };
    return { result, entries, doc, list, pros, played };
}

let pass = 0, fail = 0;
async function test(name, fn) {
    try { await fn(); console.log(`  ✓ ${name}`); pass++; }
    catch (err) { console.error(`  ✗ ${name}\n      ${err && err.message}`); fail++; }
}

console.log('ProPresenter set-list export (#2296):');

const TWICE = {
    name: 'Sunday',
    songs: [
        { id: 'T-0001', arrangement: [1, 0, 1], arrangementLabel: 'Short' },
        { id: 'T-0002' },
    ],
    plan: { slots: [
        { id: 's1', songId: 'T-0001' },
        { id: 's2', songId: 'T-0002' },
        { id: 's3', songId: 'T-0001', arrangement: [2, 2] },
        { id: 's4', songId: 'T-0001' },
    ] },
};

await test('the same song three times: one file, each item plays its own order', async () => {
    const { result, pros, list, played } = await exportSet(TWICE);
    assert.equal(pros.size, 2, 'one .pro per different song');
    assert.equal(result.songCount, 2);
    const items = list.items.items.map(played);
    assert.equal(items.length, 4);
    assert.deepEqual(items.map((i) => i.names), [
        ['Chorus', 'Verse 1', 'Chorus'],
        ['Verse 1'],
        ['Verse 2', 'Verse 2'],
        ['Chorus', 'Verse 1', 'Chorus'],
    ]);
    assert.equal(items[0].file, items[2].file);
    assert.equal(items[0].arr.name, 'Short');
    assert.equal(items[2].arr.name, 'Set list order');
    assert.equal(items[0].arr.uuid.string, items[3].arr.uuid.string, 'the same order is one arrangement');
    assert.equal(list.items.items[0].presentation.arrangement_name, 'Short');
    const pro = items[0].pro;
    assert.deepEqual(pro.arrangements.map((a) => a.name), ['Default', 'Short', 'Set list order']);
    assert.equal(pro.selected_arrangement.string, pro.arrangements[0].uuid.string,
        'opened on its own, the file still plays the song in its usual order');
});

await test('a flat set list: the song\'s custom order is used', async () => {
    const { list, played } = await exportSet({ name: 'S', songs: [{ id: 'T-0001', arrangement: [2, 0] }] });
    assert.deepEqual(played(list.items.items[0]).names, ['Verse 2', 'Verse 1']);
});

await test('a custom order that matches the usual one adds nothing; a broken one is ignored', async () => {
    for (const arrangement of [[0, 1, 2], [9, -1], []]) {
        const { list, played } = await exportSet({ name: 'S', songs: [{ id: 'T-0001', arrangement }] });
        const item = played(list.items.items[0]);
        assert.deepEqual(item.pro.arrangements.map((a) => a.name), ['Default'], JSON.stringify(arrangement));
        assert.deepEqual(item.names, ['Verse 1', 'Chorus', 'Verse 2']);
    }
});

await test('lines per slide splits a long section in a set list', async () => {
    const one = await exportSet({ name: 'S', songs: [{ id: 'T-0001' }] });
    const two = await exportSet({ name: 'S', songs: [{ id: 'T-0001' }] }, { linesPerSlide: 2 });
    const cues = (r) => [...r.pros.values()][0].cues.length;
    assert.equal(cues(one), 3);
    assert.equal(cues(two), 5, '5 lines at 2 a slide is 3 slides, plus 1 and 1');
});

await test('the playlist has the shape of a real one', async () => {
    const { doc, list, entries } = await exportSet(TWICE);
    assert.equal(entries.at(-1).name, 'data', '`data` is last');
    assert.equal(doc.type, fixtureDoc.type);
    assert.equal(doc.root_node.name, fixtureDoc.root_node.name);
    assert.equal(doc.root_node.expanded, true);
    assert.equal(doc.root_node.type, undefined, 'no type on the root node');
    assert.equal(list.type, undefined, 'no type on the playlist');
    assert.equal(doc.application_info.platform, 1);
    assert.equal(doc.application_info.application, 1);
    assert.equal(doc.application_info.application_version.major_version, 21);
    const item = list.items.items[0].presentation;
    assert.deepEqual(item.user_music_key, fixtureItem.presentation.user_music_key);
    for (const key of Object.keys(fixtureItem.presentation)) {
        assert.ok(key in item, 'a real presentation item has ' + key);
    }
    assert.equal(item.document_path.platform, 1);
    assert.equal(item.document_path.local.root, 10);
    assert.match(item.document_path.local.path, /^Libraries\/[^/]+\/[^/]+\.pro$/);
});

await test('the set-list screen offers lines per slide and passes it on', async () => {
    const js = fs.readFileSync(path.join(ROOT, 'appWeb', 'public_html', 'js', 'modules', 'setlist.js'), 'utf8');
    assert.match(js, /mountSlideLines\(pp7Button\.parentElement/);
    assert.match(js, /slideLinesFor\(pp7Button\.parentElement\)[\s\S]{0,120}exportAsProplaylist\(list, slides\.lines, slides\.note, slides\.leftover\)/);
    assert.match(js, /exportSetlistAsProplaylist\(list, songs, \{ linesPerSlide, slideLeftover \}\)/);
});

await test('the message still says how to open the file when songs were skipped', async () => {
    const js = fs.readFileSync(path.join(ROOT, 'appWeb', 'public_html', 'js', 'modules', 'setlist.js'), 'utf8');
    const from = js.indexOf('async exportAsProplaylist(');
    const method = js.slice(from, js.indexOf('\n    /**', from)).trim().replace(/^async /, 'async function ');
    const toasts = [];
    const win = { iHymnsProPresenter: {
        howToOpen: 'OPEN IT LIKE THIS',
        exportSetlistAsProplaylist: async () => ({ skipped: ['x'] }),
    } };
    const fn = new Function('window', 'loadPP7', `return (${method});`)(win, async () => {});
    await fn.call({
        app: { showToast: (m) => toasts.push(m) },
        _songsForExport: async () => ({ songs: [{ id: 'A' }], leftOut: { count: 0, songs: [] } }),
    }, { songs: [{ id: 'A' }] });
    const last = toasts[toasts.length - 1];
    assert.match(last, /1 song\(s\) skipped/);
    assert.match(last, /OPEN IT LIKE THIS/);
});

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail === 0 ? 0 : 1);
