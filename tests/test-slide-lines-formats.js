/**
 * tests/test-slide-lines-formats.js — every slide export's OUTPUT follows the
 * lines-per-slide and leftover-line choices, and no message claims a setting a
 * format ignores (#2569, D-240, D-241)
 *
 * ELI5: a screen passing the choice along proves nothing if the exporter never
 * reads it. This builds the real files and compares them.
 *
 * The formats are the exporter's own list, plus ProPresenter 7 and
 * EasyWorship, so a new one is checked without being added here.
 *
 * Usage: node tests/test-slide-lines-formats.js   (needs php on the PATH)
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import protobuf from 'protobufjs';
import { JSDOM } from 'jsdom';

const require = createRequire(import.meta.url);
const REPO = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const ED = path.join(REPO, 'appWeb/public_html/manage/editor');

const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://ihymns.test/' });
globalThis.window = dom.window;
globalThis.localStorage = dom.window.localStorage;

/* Downloads are caught, not saved; the clock and random ids are held still so
   the same choice always gives the same bytes. */
let saved = null;
globalThis.document = {
    createElement: () => ({ click() {}, set href(v) {}, set download(v) {} }),
    body: { appendChild() {}, removeChild() {} },
};
URL.createObjectURL = (blob) => { saved = blob; return 'blob:x'; };
URL.revokeObjectURL = () => {};
globalThis.Date = class extends Date { constructor(...a) { super(...(a.length ? a : [1767225600000])); } };
let seed = 0;
Math.random = () => { seed = (seed * 9301 + 49297) % 233280; return seed / 233280; };

require(path.join(ED, 'slide-lines.js'));
require(path.join(ED, 'format-export.js'));
const formats = window.iHymnsFormatExport;

/* ProPresenter 7, in its own context as its own test does. */
const sandbox = { window: {}, protobuf, TextEncoder, TextDecoder, Uint8Array, Uint32Array, Buffer, Blob, setTimeout,
    crypto: { randomUUID: () => '00000000-0000-4000-8000-000000000000', getRandomValues: (a) => a.fill(1) } };
vm.createContext(sandbox);
for (const f of ['slide-lines.js', 'propresenter-export.js']) {
    vm.runInContext(fs.readFileSync(path.join(ED, f), 'utf8'), sandbox);
}
const pp7 = sandbox.window.iHymnsProPresenter;
/* The ZIP writer format-export.js borrows. */
window.iHymnsProPresenter = pp7;

const song = { title: 'Five', number: 1, songbook: 'T', writers: [], composers: [],
    components: [{ type: 'verse', number: 1, lines: ['l1', 'l2', 'l3', 'l4', 'l5'] }] };

const bytes = async (blob) => Buffer.from(await blob.arrayBuffer()).toString('latin1');
const builders = {};
for (const key of Object.keys(formats).filter((k) => k !== '_internal')) {
    builders[key] = async (leftover, lines) => {
        const options = { maxLinesPerSlide: lines, slideLeftover: leftover };
        const out = [];
        for (const run of [() => formats[key].exportSong(song, options),
            () => formats[key].exportSongbook([song], options)]) {
            seed = 0; saved = null; run();
            out.push(await bytes(saved));
        }
        return out;
    };
}
builders.proPresenter7 = async (leftover, lines) => {
    const payload = pp7._internal.buildPresentationPayload(song, { linesPerSlide: lines, slideLeftover: leftover });
    return [JSON.stringify(payload.cues.map((c) => Buffer.from(
        c.actions[0].slide.presentation.base_slide.elements[0].element.text.rtf_data).toString()))];
};
builders.easyWorship = async (leftover, lines) => [execFileSync('php', ['-r',
    'require $argv[1]; echo _ewExport_buildRtf(json_decode($argv[2], true), (int)$argv[3], $argv[4]);',
    path.join(REPO, 'appWeb/public_html/includes/easyworship_export.php'),
    JSON.stringify(song.components), String(lines), leftover], { encoding: 'utf8' })];

/* Formats that cannot apply the setting. Their message must say so, and claim
   nothing. */
const CANNOT = ['chordPro'];

const ui = await import('../appWeb/public_html/js/modules/slide-lines-control.js');
const claim = '4 lines per slide, lines shared out evenly, from Hope Church.';

let passed = 0;
const test = async (name, fn) => { await fn(); passed++; console.log('  PASS  ' + name); };

await test('all the formats are found', () => {
    for (const known of ['openSong', 'openLyrics', 'proPresenter6', 'videoPsalm', 'freeShow', 'proclaim',
        'chordPro', 'proPresenter7', 'easyWorship']) {
        assert.ok(builders[known], known);
    }
    for (const key of CANNOT) { assert.ok(builders[key], key + ' is still a format'); }
});

await test('proclaim: its rule is not confirmed, so the message does not say the slides were split', () => {
    const said = ui.slideLinesNote('proclaim', { lines: 4, leftover: 'even', note: claim });
    assert.match(said, /could not confirm/);
    assert.ok(!/per slide, |shared out|Hope/.test(said), said);
});

for (const [key, build] of Object.entries(builders)) {
    const note = ui.slideLinesNote(key, { lines: 4, leftover: 'even', note: claim });
    if (CANNOT.includes(key)) {
        await test(key + ': the choice does not change the file, and nothing says it did', async () => {
            assert.deepEqual(await build('even', 4), await build('strict', 0));
            assert.ok(note, 'says something');
            assert.ok(!/per slide, |shared out|Hope/.test(note), note);
        });
        continue;
    }
    await test(key + ': the number and each leftover choice change the file', async () => {
        const strict = await build('strict', 4);
        assert.deepEqual(await build('strict', 4), strict, 'the same choice gives the same file');
        const all = [await build('strict', 0), strict, await build('even', 4), await build('join', 2)];
        /* At 4, join puts all five on one slide, so it is compared at 2. */
        all.push(await build('strict', 2));
        strict.forEach((_, i) => {
            assert.equal(new Set(all.map((a) => a[i])).size, all.length, `${key}, output ${i}`);
        });
    });
}

console.log('\n' + passed + ' checks passed.');
