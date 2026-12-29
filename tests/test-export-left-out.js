/**
 * iHymns — songs left out of a file are SHOWN (#2439 step 4)
 *
 * ELI5: when the server leaves songs out of an export, the person must be told,
 * with the right words, before the file is saved; and when every song is left
 * out there must be no file at all.
 *
 *   node tests/test-export-left-out.js
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { stripBlockComments, stripHtmlComments } from './lib/strip-source.js';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PUB = path.join(ROOT, 'appWeb', 'public_html');
const load = (rel) => import(pathToFileURL(path.join(PUB, rel)).href);

/* No Bootstrap here, so the shared dialog uses window.confirm: capture it. */
let dialogs = [];
let toasts = [];
let order = [];
let fixture = () => ({});
globalThis.window = {
    confirm: (text) => { dialogs.push(text); order.push('dialog'); return true; },
    iHymnsApp: { showToast: (msg, type) => toasts.push({ msg, type }) },
};
globalThis.document = { querySelector: () => null };
globalThis.fetch = async () => ({ ok: true, json: async () => fixture() });

const { describeLeftOut, showLeftOut, leftOutCount } = await load('js/modules/export-left-out.js');
const { fetchSongsForExport, EXPORT_SONGS_PER_REQUEST } = await load('js/modules/export-songs.js');
const { initSongExport, initSongbookExport } = await load('js/modules/export-ui.js');

const out = (...reasons) => ({ count: reasons.length, songs: reasons.map((r, i) => ({ id: 'MP-' + (i + 1), reason: r })) });

let pass = 0;
let fail = 0;
async function test(name, fn) {
    dialogs = []; toasts = []; order = [];
    try { await fn(); pass++; console.log('  ✓ ' + name); }
    catch (e) { fail++; console.error('  ✗ ' + name + '\n    ' + e.message); }
}

await test('each reason word gets its own wording', () => {
    assert.equal(describeLeftOut(out('not_licensed', 'not_licensed'), { total: 300 }),
        '2 of 300 songs were left out because your account or licence does not cover them.');
    assert.match(describeLeftOut(out('check_failed'), { total: 3 }), /1 of 3 songs could not be checked, so it was left out\. Please try again\./);
    assert.match(describeLeftOut(out('special_rule'), { total: 3 }), /because it is not available\./);
    assert.match(describeLeftOut(out('not_available'), { total: 3 }), /because it is not available\./);
    assert.match(describeLeftOut(out('a_new_word'), { total: 3 }), /because it is not available\./);
    assert.match(describeLeftOut(out('not_licensed'), { total: 1 }), /^This song was left out/);
});

await test('names are given for set lists, and a hidden song is never named', () => {
    const text = describeLeftOut(out('not_licensed', 'not_available'),
        { total: 2, titles: { 'MP-1': 'Amazing Grace', 'MP-2': 'Secret Title' } });
    assert.match(text, /• Amazing Grace/);
    assert.match(text, /• Song not available/);
    assert.doesNotMatch(text, /Secret Title/);
});

await test('nothing left out, or no field at all (an older reply): no message, carry on', async () => {
    assert.equal(describeLeftOut(undefined, { total: 3 }), '');
    assert.equal(leftOutCount(undefined), 0);
    assert.equal(await showLeftOut(undefined, { total: 3, kept: 3 }), true);
    assert.equal(await showLeftOut({ count: 0, songs: [] }, { total: 3, kept: 3 }), true);
    assert.equal(dialogs.length, 0);
});

await test('some left out: shown, then carry on', async () => {
    assert.equal(await showLeftOut(out('not_licensed'), { total: 3, kept: 2 }), true);
    assert.equal(dialogs.length, 1);
});

await test('all left out: shown with "No file was made", and stop', async () => {
    assert.equal(await showLeftOut(out('not_licensed'), { total: 1, kept: 0 }), false);
    assert.match(dialogs[0], /No file was made\./);
});

await test('a signed-out person is offered Sign in only for the licence reason', async () => {
    let opened = 0;
    window.iHymnsApp.userAuth = { isLoggedIn: () => false, showAuthModal: () => { opened++; } };
    await showLeftOut(out('not_licensed'), { total: 2, kept: 1 });
    /* The window.confirm fallback never picks "Sign in". */
    assert.equal(opened, 0);
    delete window.iHymnsApp.userAuth;
});

await test('songbook export: the message comes BEFORE the file is built', async () => {
    fixture = () => ({ songbook: { id: 'CP' }, songs: [{ id: 'CP-1' }], leftOut: out('not_licensed') });
    window.iHymnsFormatExport = { openSong: { exportSongbook: () => order.push('file') } };
    const item = { dataset: { exportFormat: 'openSong' }, _h: null, addEventListener(t, f) { this._h = f; } };
    const menu = { dataset: {}, querySelectorAll: () => [item] };
    document.querySelector = (s) => (s === '.songbook-export-menu' ? menu : null);
    initSongbookExport('CP');
    await item._h();
    assert.deepEqual(order, ['dialog', 'file']);
});

await test('songbook export with every song left out: no file and no "couldn\'t create" error', async () => {
    fixture = () => ({ songbook: { id: 'CP' }, songs: [], leftOut: out('not_licensed', 'check_failed') });
    window.iHymnsFormatExport = { openSong: { exportSongbook: () => order.push('file') } };
    const item = { dataset: { exportFormat: 'openSong' }, addEventListener(t, f) { this._h = f; } };
    const menu = { dataset: {}, querySelectorAll: () => [item] };
    document.querySelector = (s) => (s === '.songbook-export-menu' ? menu : null);
    initSongbookExport('CP');
    await item._h();
    assert.deepEqual(order, ['dialog']);
    assert.ok(toasts.every((t) => t.type !== 'danger'));
});

await test('single song left out: the reason is shown and no file is made', async () => {
    fixture = () => ({ songs: [], leftOut: out('not_licensed') });
    window.iHymnsFormatExport = { openSong: { exportSong: () => order.push('file') } };
    const item = { dataset: { exportFormat: 'openSong' }, addEventListener(t, f) { this._h = f; } };
    const menu = { dataset: {}, querySelectorAll: () => [item] };
    document.querySelector = (s) => (s === '.song-export-menu' ? menu : null);
    initSongExport('MP-1');
    await item._h();
    assert.deepEqual(order, ['dialog']);
    assert.ok(toasts.every((t) => t.type !== 'danger'));
});

await test('long lists are asked for in pieces of 50, matching the server', async () => {
    const sizes = [];
    const real = globalThis.fetch;
    globalThis.fetch = async (u, init) => {
        const ids = JSON.parse(init.body).ids;
        sizes.push(ids.length);
        return { ok: true, json: async () => ({ songs: ids.map((id) => ({ id })), leftOut: { count: 0, songs: [] } }) };
    };
    const ids = Array.from({ length: 120 }, (_v, i) => 'MP-' + i);
    const got = await fetchSongsForExport(ids);
    globalThis.fetch = real;
    assert.deepEqual(sizes, [50, 50, 20]);
    assert.deepEqual(got.songs.map((s) => s.id), ids);
    const php = fs.readFileSync(path.join(PUB, 'includes', 'export_scope.php'), 'utf8');
    assert.equal(Number(php.match(/EXPORT_MAX_SONGS_PER_REQUEST\s*=\s*(\d+)/)[1]), EXPORT_SONGS_PER_REQUEST);
});

/* The tree check: every page script that reads the PUBLIC export answers shows what was left out.
   (The editor endpoints are under /manage/editor/ with their own address constants: plan steps 7 and 8.) */
await test('every reader of the public songbook_export / song_export shows leftOut', () => {
    const readers = [];
    const walk = (dir) => {
        for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
            const p = path.join(dir, e.name);
            if (e.isDirectory()) { if (e.name !== 'vendor') walk(p); continue; }
            if (!/\.(js|php)$/.test(e.name) || e.name === 'api.php') continue;
            let src = stripBlockComments(fs.readFileSync(p, 'utf8'));
            if (e.name.endsWith('.php')) src = stripHtmlComments(src);
            if (/\/api\?action=(songbook_export|song_export)/.test(src) || /fetchSongsForExport\(/.test(src)) {
                readers.push([path.relative(PUB, p), src]);
            }
        }
    };
    walk(PUB);
    const names = readers.map((r) => r[0]);
    for (const floor of ['js/modules/export-ui.js', 'manage/songbooks.php']) {
        assert.ok(names.includes(floor), 'the scan no longer finds ' + floor);
    }
    for (const [name, src] of readers) {
        if (name === 'js/modules/export-songs.js') continue;   // only fetches; hands leftOut back
        assert.match(src, /showLeftOut\(/, name + ' reads an export answer but never shows what was left out');
    }
});

/* #2439 step 5 — set lists and printing. */
await test('every export or print function takes its songs through the export check', () => {
    const js = stripBlockComments(fs.readFileSync(path.join(PUB, 'js', 'modules', 'setlist.js'), 'utf8'));
    const bodyOf = (name) => {
        const at = js.indexOf('async ' + name + '(');
        assert.ok(at !== -1, name + ' not found');
        const next = /\n {4}(?:async\s+)?[A-Za-z_$][\w$]*\s*\(/.exec(js.slice(at + 10));
        return js.slice(at, next ? at + 10 + next.index : js.length);
    };
    for (const name of ['exportAsProplaylist', 'printSetList', '_downloadSetListPdf', '_printWholeService']) {
        const body = bodyOf(name);
        assert.match(body, /this\._songsForExport\(/, name + ' must use _songsForExport()');
        assert.doesNotMatch(body, /song_data|fetchSong\(|fetchSongData\(|caches\./, name + ' must not use the reading or offline copy');
    }
    assert.match(bodyOf('_songsForExport'), /showLeftOut\(/);
    const print = stripBlockComments(fs.readFileSync(path.join(PUB, 'js', 'modules', 'print.js'), 'utf8'));
    const dialog = print.slice(print.indexOf('async function openSongPrintDialog('));
    assert.match(dialog, /fetchSongsForPrint\(/);
    assert.match(dialog, /showLeftOut\(/);
    assert.doesNotMatch(dialog, /fetchSong\(|song_data/);
});

await test('fetchSongsForPrint keys songs by the id asked for, also for a moved song', async () => {
    const { fetchSongsForPrint } = await load('js/modules/print.js');
    const real = globalThis.fetch;
    globalThis.fetch = async (u, init) => (String(u).includes('song_export')
        ? { ok: true, json: async () => ({ songs: [{ id: 'NEW-1', redirectedFrom: 'OLD-1' }], leftOut: out('not_licensed') }) }
        : { ok: false, status: 401, json: async () => ({}) });
    const got = await fetchSongsForPrint(['OLD-1', 'MP-1']);
    globalThis.fetch = real;
    assert.equal(got.byId['OLD-1'].id, 'NEW-1');
    assert.equal(got.byId['MP-1'], undefined);
    assert.equal(got.leftOut.count, 1);
});

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail === 0 ? 0 : 1);
