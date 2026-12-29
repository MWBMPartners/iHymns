/**
 * iHymns — the ProPresenter export buttons (#2296 step 6)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 * This software is proprietary.
 *
 * ELI5: after you press a ProPresenter button you are told how to open the
 * file (and if the background picture was left out); a script that failed to
 * load can be tried again; every screen passes "lines per slide" on; and the
 * kinds not yet opened in the real program say "Experimental".
 *
 * USAGE: node tests/test-pp7-export-buttons.js   (also run by npm test)
 */

import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath, pathToFileURL } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PUB = path.join(ROOT, 'appWeb', 'public_html');
const read = (...p) => fs.readFileSync(path.join(PUB, ...p), 'utf8');

/* The real exporter's line, so the screens are checked against what it says. */
const HOW = (() => {
    const sb = { window: {}, Uint8Array, Uint32Array, Math, Object, Array, String, Number, Date };
    vm.createContext(sb);
    vm.runInContext(read('manage', 'editor', 'propresenter-export.js'), sb);
    return sb.window.iHymnsProPresenter.howToOpen;
})();

let pass = 0, fail = 0;
async function test(name, fn) {
    try { await fn(); console.log(`  ✓ ${name}`); pass++; }
    catch (err) { console.error(`  ✗ ${name}\n      ${err && err.message}`); fail++; }
}

console.log('ProPresenter export buttons (#2296):');

/* A page whose script tags succeed or fail as told. */
const tags = [];
let failLoads = 0;
const loaded = [];
globalThis.document = {
    querySelector: (sel) => {
        const m = sel.match(/^script\[data-export-lib="(.*)"\]$/);
        return m ? tags.find((t) => t.dataset.exportLib === m[1]) || null : null;
    },
    createElement: () => {
        const tag = { dataset: {}, remove() { tags.splice(tags.indexOf(tag), 1); } };
        return tag;
    },
    head: {
        appendChild: (tag) => {
            tags.push(tag);
            queueMicrotask(() => {
                if (failLoads > 0) { failLoads--; tag.onerror(); } else { loaded.push(tag.src); tag.onload(); }
            });
        },
    },
};
const toasts = [];
let bundleResult = null;
let songOptions = null;
globalThis.window = {
    iHymnsApp: { showToast: (message, type) => toasts.push({ message, type }) },
    protobuf: {},
    iHymnsProPresenter: {
        howToOpen: HOW,
        init: async () => {},
        exportSongAsBundle: async (song, options) => { songOptions = options; return bundleResult; },
    },
};
globalThis.fetch = async () => ({ ok: true, status: 200, json: async () => ({ songs: [{ id: 'T-1' }], leftOut: { count: 0, songs: [] } }) });

const ui = await import(pathToFileURL(path.join(PUB, 'js', 'modules', 'export-ui.js')).href);

await test('a script that failed to load is really loaded on the next try', async () => {
    failLoads = 1;
    await assert.rejects(ui.loadPP7(), /Failed to load/);
    assert.equal(tags.length, 0, 'the failed tag is gone');
    await ui.loadPP7();
    assert.equal(loaded.length, 3, 'all three files loaded');
});

async function exportOneSong(result, lines) {
    bundleResult = result;
    toasts.length = 0;
    const handlers = [];
    const item = { dataset: { exportFormat: 'proPresenter7' }, addEventListener: (_e, f) => handlers.push(f) };
    const menu = {
        dataset: {},
        querySelectorAll: () => [item],
        querySelector: (sel) => (sel === '.export-lines-per-slide' ? { value: String(lines) } : null),
    };
    const realQuery = globalThis.document.querySelector;
    globalThis.document.querySelector = (sel) => (sel === '.song-export-menu' ? menu : realQuery(sel));
    ui.initSongExport('T-1');
    await handlers[0]();
    globalThis.document.querySelector = realQuery;
    return toasts.at(-1);
}

await test('after a song download: how to open it', async () => {
    const t = await exportOneSong({ mediaIncluded: false }, 4);
    assert.ok(HOW && /File > Import/.test(HOW));
    assert.equal(t.message, 'Downloaded. ' + HOW);
    assert.equal(songOptions.linesPerSlide, 4);
});

await test('a background that could not be added is said, as a warning', async () => {
    const t = await exportOneSong({ mediaIncluded: false, mediaError: 'HTTP 403' }, 0);
    assert.equal(t.type, 'warning');
    assert.match(t.message, /background, which could not be added/);
    assert.ok(t.message.endsWith(HOW));
});

await test('a bundle with its background says it is experimental', async () => {
    const t = await exportOneSong({ mediaIncluded: true }, 0);
    assert.match(t.message, /experimental/i);
    assert.ok(t.message.endsWith(HOW));
});

await test('the song editor (v2) passes lines per slide to ProPresenter', () => {
    const src = read('manage', 'editor', 'v2', 'export.js');
    /* The song is the one on screen, after the export check (#2439). */
    assert.match(src, /allowedScreenSongs\(\[buildExportSong\(store\)\]\)/);
    assert.match(src, /const song = await screenSong\(\);[\s\S]{0,80}pp7\.exportSong\(song, \{ linesPerSlide: linesPerSlide\(\) \}\)/);
});

await test('the old editor passes lines per slide for a song and a songbook', async () => {
    const php = read('manage', 'editor', 'index.php');
    const script = [...php.matchAll(/<script>([\s\S]*?)<\/script>/g)].map((m) => m[1])
        .find((s) => s.includes('function exportCurrentSongbook'));
    assert.ok(script, 'the ProPresenter script block was found');
    const calls = {};
    const clicks = {};
    const ready = [];
    const said = [];
    const song = { id: 'T-1', songbook: 'T', _full: true };
    const sb = {
        window: {
            iHymnsProPresenter: {
                howToOpen: HOW,
                init: async () => {},
                exportSong: async (s, o) => { calls.song = o; return { filename: 'a.pro' }; },
                exportAllAsBundle: async (s, o) => { calls.book = o; return { count: 1, filename: 'T.probundle' }; },
                paddingFor: () => 0,
            },
        },
        document: {
            getElementById: (id) => {
                if (id === 'export-lines-per-slide') return { value: '6' };
                return { addEventListener: (_e, f) => { clicks[id] = f; } };
            },
            addEventListener: (_e, f) => ready.push(f),
        },
        songData: { songs: [song], songbooks: [{ id: 'T', songCount: 1 }] },
        currentSongId: 'T-1',
        getSelectedSongbookFilter: () => 'T',
        iHymnsConfirmLargeExport: async () => true,
        LARGE_EXPORT_SONG_THRESHOLD: 500,
        EDITOR_API_URL: '/x',
        fetch: async () => ({ ok: true, json: async () => ({ songs: [song], songbook: {} }) }),
        showToast: (m) => said.push(m),
        console, encodeURIComponent, Number, Math, parseInt, Promise,
        songWithTextCredits: (s) => s,   /* editor.js's; test-pp7-credit-names.js runs the real one */
    };
    /* The sandbox cannot import(); this stands in for the export check (#2439), answering "all allowed". */
    sb.__import = async () => ({ allowedScreenSongs: async (songs) => songs });
    vm.createContext(sb);
    vm.runInContext(script.replace(/\bimport\(/g, '__import('), sb);
    ready.forEach((f) => f());
    for (const id of ['pp-export-song', 'pp-export-songbook']) clicks[id]({ preventDefault() {} });
    await new Promise((r) => setTimeout(r, 20));
    assert.equal(calls.song?.linesPerSlide, 6);
    assert.equal(calls.book?.linesPerSlide, 6);
    assert.equal(said.filter((m) => m.endsWith(HOW)).length, 2, said.join(' | '));
});

await test('songbook bundles say Experimental; one song does not', () => {
    const label = (surface) => {
        const html = execFileSync('php', ['-r',
            '$exportMenuSurface = ' + JSON.stringify(surface) + '; require $argv[1];',
            path.join(PUB, 'includes', 'partials', 'export-menu.php')], { encoding: 'utf8' });
        return html.match(/data-export-format="proPresenter7">([^<]*)</)[1];
    };
    assert.equal(label('song'), 'ProPresenter 7+');
    assert.equal(label('songbook'), 'ProPresenter 7+ (Experimental)');
    assert.equal(label('songbook-list'), 'ProPresenter 7+ (Experimental)');
    assert.match(read('manage', 'editor', 'index.php'), /id="pp-export-songbook">.*\(Experimental\)/);
    assert.match(read('js', 'modules', 'setlist.js'), /Download ProPresenter playlist \(Experimental\)/);
});

await test('the song editor (v2) songbook list says Experimental', async () => {
    globalThis.window.iHymnsFormatExport = {};
    const book = await import(pathToFileURL(path.join(PUB, 'manage', 'editor', 'v2', 'book-export.js')).href);
    const row = book.bookExportFormats().find(([v]) => v === 'proPresenter7');
    assert.match(row[1], /\(Experimental\)$/);
});

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail === 0 ? 0 : 1);
