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
let bundleOptions = null;
globalThis.window = {
    iHymnsApp: { showToast: (message, type) => toasts.push({ message, type }) },
    protobuf: {},
    iHymnsProPresenter: {
        howToOpen: HOW,
        init: async () => {},
        exportSongAsBundle: async (song, options) => { songOptions = options; return bundleResult; },
        exportAllAsBundle: async (songs, options) => { bundleOptions = options; return true; },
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
        /* The "Lines per slide" box, with a number picked for this download. */
        querySelector: (sel) => (sel === '.slide-lines' ? { slideLinesOnce: { mode: 'own', lines } } : null),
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
    assert.equal(t.message, 'Downloaded. 4 lines per slide. ' + HOW);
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
    assert.match(src, /const song = await screenSong\(\);[\s\S]{0,80}const slides = await slideLinesFor\(menuEl\);[\s\S]{0,80}pp7\.exportSong\(song, \{ linesPerSlide: slides\.lines, slideLeftover: slides\.leftover \}\)/);
});

await test('the song editor (v2) passes lines per slide for a whole songbook', () => {
    const src = read('manage', 'editor', 'v2', 'book-export.js');
    assert.match(src, /const lines = slides \? slides\.lines : 0;/);
    assert.match(src, /buildSongbookExport\(data, abbr, key, lines,/);
    const shared = read('js', 'modules', 'export-ui.js');
    assert.match(shared, /exportAllAsBundle\([\s\S]{0,300}?linesPerSlide/);
});

/* #2570 — a page with no toast place of its own passes its own progress report. */
await test('a ProPresenter bundle reports progress to the caller when asked, else to the built-in messages', async () => {
    const songs = Array.from({ length: 500 }, (_, i) => ({ id: 'T-' + i }));
    const mine = () => {};
    await ui.buildSongbookExport({ songs }, 'T', 'proPresenter7', 0, 500, { onProgress: mine });
    assert.equal(bundleOptions.onProgress, mine);
    await ui.buildSongbookExport({ songs }, 'T', 'proPresenter7', 0, 500);
    assert.equal(typeof bundleOptions.onProgress, 'function');
    assert.notEqual(bundleOptions.onProgress, mine);
});

await test('the large-export question names what holds the songs', async () => {
    const asked = [];
    globalThis.window.confirm = (text) => { asked.push(text); return false; };
    assert.equal(await ui.confirmLargeExport(600), false);
    assert.equal(await ui.confirmLargeExport(600, 'collection'), false);
    assert.equal(await ui.confirmLargeExport(499, 'collection'), true);
    assert.equal(asked.length, 2);
    assert.match(asked[0], /This songbook has 600 songs/);
    assert.match(asked[1], /This collection has 600 songs/);
    delete globalThis.window.confirm;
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
