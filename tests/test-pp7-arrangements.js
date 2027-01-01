/**
 * iHymns — ProPresenter export: arrangements (running order) (#2296 step 4, D-029)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 * This software is proprietary.
 *
 * ELI5: a song stored as Verse 1, Chorus, Verse 2, Chorus used to export as
 * Verse 1, Chorus, Verse 2. This checks the exported running order against the
 * song's own order, written out by hand below (not read back from the code).
 * The shape (a list of group references that may repeat) is the real one: see
 * the arrangements in tests/fixtures/propresenter/*.pro.
 *
 * Encodes with the CSP-safe static schema and decodes with the independent
 * reflection decoder.
 *
 * USAGE: node tests/test-pp7-arrangements.js   (also run by npm test)
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';
import protobuf from 'protobufjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const ED = path.join(ROOT, 'appWeb', 'public_html', 'manage', 'editor');
const bundle = JSON.parse(fs.readFileSync(path.join(ED, 'protos', 'proto-bundle.json'), 'utf8'));
const Presentation = protobuf.Root.fromJSON(bundle).lookupType('rv.data.Presentation');

function load() {
    const st = { protobuf, Uint8Array, Math, Object, String, Number, Error, Array, Boolean };
    st.self = st;
    vm.createContext(st);
    vm.runInContext(fs.readFileSync(path.join(ED, 'protos', 'pp7-proto-static.js'), 'utf8'), st);
    const sb = {
        window: { iHymnsPP7Proto: st.iHymnsPP7Proto }, protobuf, crypto: globalThis.crypto,
        TextEncoder, TextDecoder, Uint8Array, Uint32Array, Math, Object, Error, Array, String,
        Number, Boolean, JSON, isNaN, parseInt, Date, Promise, Buffer,
    };
    vm.createContext(sb);
    vm.runInContext(fs.readFileSync(path.join(ED, 'slide-lines.js'), 'utf8'), sb);
    vm.runInContext(fs.readFileSync(path.join(ED, 'propresenter-export.js'), 'utf8'), sb);
    return { ex: sb.window.iHymnsProPresenter, sb };
}

const { ex, sb } = load();

/* The five sections: verse 1, chorus, verse 2, bridge, chorus (a SECOND one
   with the same name as the first). */
const COMPONENTS = [
    { type: 'verse', number: 1, lines: ['a', 'b', 'c'] },
    { type: 'chorus', lines: ['first chorus'] },
    { type: 'verse', number: 2, lines: ['d'] },
    { type: 'bridge', lines: ['e'] },
    { type: 'chorus', lines: ['second chorus'] },
];

async function run(extra, options) {
    const song = vm.runInContext('(' + JSON.stringify({ title: 'Invented', components: COMPONENTS, ...extra }) + ')', sb);
    await ex.init();
    const doc = Presentation.toObject(Presentation.decode(await ex.buildPresentation(song, options)), { defaults: false });
    const groups = new Map(doc.cue_groups.map((g) => [g.group.uuid.string, g]));
    const order = (a) => a.group_identifiers.map((id) => {
        const g = groups.get(id.string);
        assert.ok(g, 'arrangement names a group that is not in the file');
        return g;
    });
    const arr = doc.arrangements.map((a) => ({
        uuid: a.uuid.string, name: a.name,
        names: order(a).map((g) => g.group.name), groups: order(a),
    }));
    assert.equal(doc.selected_arrangement.string, arr[0].uuid, 'the first arrangement is the selected one');
    return { doc, arr };
}

let pass = 0, fail = 0;
async function test(name, fn) {
    try { await fn(); console.log(`  ✓ ${name}`); pass++; }
    catch (err) { console.error(`  ✗ ${name}\n      ${err && err.message}`); fail++; }
}

console.log('ProPresenter export arrangements (#2296):');

await test('no stored order: one arrangement, every section once', async () => {
    const { arr } = await run({});
    assert.deepEqual(arr.map((a) => a.name), ['Default']);
    assert.deepEqual(arr[0].names, ['Verse 1', 'Chorus', 'Verse 2', 'Bridge', 'Chorus']);
});

await test('the chosen order keeps repeats, then "All sections"', async () => {
    const { arr } = await run({ arrangement: [0, 1, 2, 1, 3, 1] });
    assert.deepEqual(arr.map((a) => a.name), ['Default', 'All sections']);
    assert.deepEqual(arr[0].names, ['Verse 1', 'Chorus', 'Verse 2', 'Chorus', 'Bridge', 'Chorus']);
    assert.equal(arr[0].groups[1].group.uuid.string, arr[0].groups[3].group.uuid.string, 'a repeat is the same group');
    assert.deepEqual(arr[1].names, ['Verse 1', 'Chorus', 'Verse 2', 'Bridge', 'Chorus']);
});

await test('two sections with the same name stay two groups', async () => {
    const { arr, doc } = await run({ arrangement: [4, 1] });
    const [second, first] = arr[0].groups;
    assert.notEqual(second.group.uuid.string, first.group.uuid.string);
    const slideText = (g) => {
        const id = g.cue_identifiers[0].string;
        const cue = doc.cues.find((c) => c.uuid.string === id);
        return Buffer.from(cue.actions[0].slide.presentation.base_slide.elements[0].element.text.rtf_data).toString();
    };
    assert.match(slideText(second), /second chorus/);
    assert.match(slideText(first), /first chorus/);
});

await test('positions that do not exist are ignored', async () => {
    const { arr } = await run({ arrangement: [-1, 1, 99, 0, 'x', 5] });
    assert.deepEqual(arr[0].names, ['Chorus', 'Verse 1']);
    const none = await run({ arrangement: [9, 10] });
    assert.deepEqual(none.arr.map((a) => a.name), ['Default']);
    assert.equal(none.arr[0].names.length, 5);
});

await test('a section split over several slides is still one step', async () => {
    const { arr, doc } = await run({ arrangement: [0, 0] }, { linesPerSlide: 1 });
    assert.deepEqual(arr[0].names, ['Verse 1', 'Verse 1']);
    assert.equal(arr[0].groups[0].cue_identifiers.length, 3, 'three slides in the group');
    assert.equal(doc.cues.length, 7);
});

/* Nothing updates the stored named running orders when sections change, so
   they could point at the wrong sections; they are left out of the file. */
await test('stored named running orders are not exported', async () => {
    const { arr } = await run({
        arrangement: [0, 1],
        arrangements: [{ name: 'Short', componentOrder: [0, 1, 0] }],
    });
    assert.deepEqual(arr.map((a) => a.name), ['Default', 'All sections']);
    assert.deepEqual(arr[0].names, ['Verse 1', 'Chorus']);
});

await test('with no stored order, a named default is not used', async () => {
    const { arr } = await run({ arrangements: [{ name: 'Sunday', isDefault: true, componentOrder: [2, 1] }] });
    assert.deepEqual(arr.map((a) => a.name), ['Default']);
    assert.equal(arr[0].names.length, 5);
});

await test('title and blank slides lead every arrangement', async () => {
    const { arr } = await run({ arrangement: [1] }, { preSlideOrder: 'title-blank' });
    assert.deepEqual(arr[0].names, ['Title', 'Blank', 'Chorus']);
    assert.deepEqual(arr[1].names.slice(0, 3), ['Title', 'Blank', 'Verse 1']);
});

/* Song Editor v2's Export menu: the open song's own order (the stored ArrangementJson text) must reach the file. */
await test('the v2 editor Export menu passes the song\'s running order to ProPresenter', async () => {
    const dom = new JSDOM('<!doctype html><ul id="m"></ul>');
    const saved = { window: globalThis.window, document: globalThis.document, fetch: globalThis.fetch };
    /* The menu asks the server first (#2439); here it answers "not checked". */
    globalThis.fetch = async () => ({ ok: true, status: 200, json: async () => ({ ok: true, checked: false }) });
    globalThis.window = dom.window;
    globalThis.document = dom.window.document;
    try {
        let got = null;
        window.iHymnsFormatExport = {};
        window.iHymnsProPresenter = { exportSong: async (song) => { got = song; return { filename: 'a.pro' }; } };
        const { mountExportMenu } = await import(pathToFileURL(path.join(ED, 'v2', 'export.js')).href);
        const slices = {
            /* sections are given out of order: positions refer to the SORTED list */
            song: { Title: 'Invented', ArrangementJson: '[0,1,2,1]' },
            components: COMPONENTS.slice(0, 3).map((c, i) => ({ ...c, sortOrder: i })).reverse(),
            credits: {},
        };
        const menu = document.getElementById('m');
        mountExportMenu(menu, { store: { get: (k) => slices[k] }, songId: 'T-1' });
        [...menu.querySelectorAll('button')].find((b) => b.textContent === 'ProPresenter 7').click();
        await new Promise((r) => setTimeout(r, 10));
        assert.ok(got, 'the exporter was called');
        const { arr } = await run({ components: got.components, arrangement: got.arrangement });
        assert.deepEqual(arr[0].names, ['Verse 1', 'Chorus', 'Verse 2', 'Chorus']);
    } finally {
        Object.assign(globalThis, saved);
    }
});

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
