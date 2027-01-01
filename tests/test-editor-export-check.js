/**
 * iHymns — the editors ask before they make a file (#2439 step 8)
 *
 * ELI5: only admins may export every song. Both editors build files from songs
 * they already hold, so each of them has to ask the server first, leave out
 * what it is told to, and take the music off a words-only song.
 *
 *   node tests/test-editor-export-check.js
 *
 * Mutation-proven: words-only not applied; a left-out song kept; the unsaved
 * check removed; the question removed from one editor file; EasyWorship started
 * without asking. Each went red.
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { stripBlockComments } from './lib/strip-source.js';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PUB = path.join(ROOT, 'appWeb', 'public_html');
const load = (rel) => import(pathToFileURL(path.join(PUB, rel)).href);

let dialogs = [];
let asked = [];
let reply = () => ({});
let status = 200;
globalThis.window = { confirm: (text) => { dialogs.push(text); return true; }, iHymnsApp: { showToast: () => {} } };
globalThis.document = { querySelector: () => null };
globalThis.fetch = async (url, opts) => {
    const body = JSON.parse(opts.body);
    asked.push(body);
    return { ok: status === 200, status: status, json: async () => reply(body) };
};

const { allowedScreenSongs, askBeforeServerFile, exportSongsFor } = await load('manage/editor/v2/export-check.js');

let pass = 0;
let fail = 0;
async function test(name, fn) {
    dialogs = []; asked = []; status = 200;
    try { await fn(); pass++; console.log('  ✓ ' + name); }
    catch (e) { fail++; console.error('  ✗ ' + name + '\n    ' + e.message); }
}

const song = (id) => ({ id: id, title: 'T ' + id, tuneName: 'TUNE', hasAudio: true, media: [1], composers: ['C'],
    components: [{ lines: ['a'], chords: ['G'] }] });
const answer = (extra) => () => Object.assign({ ok: true, checked: true, songs: [], leftOut: { count: 0, songs: [] },
    wordsOnly: [], musicKeys: ['tuneName', 'hasAudio', 'media'] }, extra);

await test('not checked (admin, or the rule is off): the songs are used exactly as they are', async () => {
    reply = answer({ checked: false, leftOut: { count: 1, songs: [{ id: 'B', reason: 'not_available' }] } });
    const songs = [song('A'), song('B'), song('draft:1')];
    assert.equal(await allowedScreenSongs(songs), songs);
    assert.equal(dialogs.length, 0);
});

/* #2296 — a key saved, a book renumbered or a tune changed since the screen loaded must be what the
   file gets, whoever is exporting. */
for (const checked of [true, false]) {
    await test('the file takes the key, number width, book name and tune metre from the server (checked: ' + checked + ')', async () => {
        const theirs = { id: 'A', songbook: 'ZZ', songbookName: 'Zed Book', songbookMaxNumber: 1200, tuneName: 'TUNE', tuneMeter: 'CM', songKey: 'D' };
        reply = answer({ checked: checked, songs: [theirs] });
        const screen = Object.assign(song('A'), { songbook: 'ZZ', songbookName: 'ZZ', songbookMaxNumber: 90, songKey: 'C', tuneMeter: '' });
        const [got] = await allowedScreenSongs([screen]);
        assert.deepEqual([got.songKey, got.songbookMaxNumber, got.songbookName, got.tuneMeter], ['D', 1200, 'Zed Book', 'CM']);
        /* An unsaved change of tune or book is not given the saved one's details. */
        const [moved] = await allowedScreenSongs([Object.assign({}, screen, { tuneName: 'OTHER', tuneMeter: '87.87', songbook: 'QQ', songbookName: 'Q Book', songbookMaxNumber: 5 })]);
        assert.deepEqual([moved.tuneMeter, moved.songbookName, moved.songbookMaxNumber], ['', 'Q Book', 5]);
        /* #2486 — the Album tags' songbook details are refreshed the same way, and only for the same book. */
        assert.ok(!('songbookPublisher' in moved));
        const [fresh] = await allowedScreenSongs([Object.assign({}, screen, { songbookPublisher: 'Old Press', songbookYear: '1900' })]);
        assert.deepEqual([fresh.songbookPublisher, fresh.songbookYear], [theirs.songbookPublisher || '', theirs.songbookYear || '']);
    });
}

await test('a left-out song is told to the person and not kept; a words-only song loses its music only', async () => {
    reply = answer({ leftOut: { count: 1, songs: [{ id: 'B', reason: 'not_licensed' }] }, wordsOnly: ['A'] });
    const got = await allowedScreenSongs([song('A'), song('B')]);
    assert.deepEqual(got.map((s) => s.id), ['A']);
    assert.equal(dialogs.length, 1);
    assert.deepEqual([got[0].tuneName, got[0].hasAudio, got[0].media, got[0].composers], ['', false, [], ['C']]);
    assert.equal(got[0].components[0].chords, null);
    assert.deepEqual(got[0].components[0].lines, ['a']);
});

await test('checked: every part the server names is taken off the on-screen copy; the rest is left alone', async () => {
    reply = answer({
        songs: [{ id: 'A', title: 'saved', components: [{ lines: ['a'], notes: ['n'] }] }],
        restricted: { A: ['translations', 'annotations', 'components.chords', 'media'] },
    });
    const screen = Object.assign(song('A'), {
        title: 'unsaved title', lineTranslations: [{ text: 'T' }], lineAnnotations: [{ text: 'N' }],
        components: [{ lines: ['edited'], chords: ['G'], notes: ['n'] }],
    });
    const [got] = await allowedScreenSongs([screen]);
    assert.deepEqual([got.lineTranslations, got.lineAnnotations, got.media], [[], [], []]);
    assert.deepEqual(got.components, [{ lines: ['edited'], chords: null, notes: ['n'] }]);
    assert.equal(got.title, 'unsaved title');
    assert.deepEqual(screen.components[0].chords, ['G'], 'the editor\'s own song is not changed');
});

await test('a part the server only trimmed is taken from the server copy', async () => {
    reply = answer({ songs: [{ id: 'A', media: [{ kind: 'audio' }] }], restricted: { A: ['media'] } });
    const [got] = await allowedScreenSongs([Object.assign(song('A'), { media: [{ kind: 'audio' }, { kind: 'midi' }] })]);
    assert.deepEqual(got.media, [{ kind: 'audio' }]);
});

await test('every song left out: nothing to make', async () => {
    reply = answer({ leftOut: { count: 1, songs: [{ id: 'A', reason: 'not_licensed' }] } });
    assert.equal(await allowedScreenSongs([song('A')]), null);
});

await test('an unsaved new song: an editor being checked is asked to save it first', async () => {
    reply = answer({});
    await assert.rejects(() => allowedScreenSongs([song('draft:1')]), /Save this song first/);
    assert.deepEqual(asked, [{ ids: [] }]);
});

await test('no proper answer: it throws, so no file is made', async () => {
    reply = answer({});
    status = 500;
    await assert.rejects(() => allowedScreenSongs([song('A')]), /Could not check/);
    status = 200;
    reply = () => ({});
    await assert.rejects(() => allowedScreenSongs([song('A')]), /Could not check/);
});

await test('long lists are asked for 50 at a time', async () => {
    reply = answer({});
    await exportSongsFor(Array.from({ length: 120 }, (_, i) => 'S-' + i));
    assert.deepEqual(asked.map((b) => b.ids.length), [50, 50, 20]);
});

/* #2570 — the Collections page shows how far the check has got, and picks its wording by status. */
await test('progress is reported after each piece when asked for, and nothing changes when it is not', async () => {
    reply = answer({});
    const seen = [];
    const ids = Array.from({ length: 120 }, (_, i) => 'S-' + i);
    await exportSongsFor(ids, { onProgress: (done, total) => seen.push(done + '/' + total) });
    assert.deepEqual(seen, ['50/120', '100/120', '120/120']);
    asked = [];
    await exportSongsFor(ids);
    assert.deepEqual(asked.map((b) => Object.keys(b)), [['ids'], ['ids'], ['ids']]);
});

await test('a failed check carries the HTTP status', async () => {
    reply = answer({});
    for (const code of [401, 403, 429, 500]) {
        status = code;
        await assert.rejects(() => exportSongsFor(['A']), (e) => e.status === code);
    }
});

await test('before a server-built file: told what is left out; nothing left stops the download', async () => {
    reply = answer({ checked: false });
    assert.equal(await askBeforeServerFile({ abbr: 'CP' }), true);
    reply = answer({ kept: 2, leftOut: { count: 1, songs: [{ id: 'B', reason: 'not_licensed' }] } });
    assert.equal(await askBeforeServerFile({ abbr: 'CP' }), true);
    reply = answer({ kept: 0, leftOut: { count: 1, songs: [{ id: 'B', reason: 'not_licensed' }] } });
    assert.equal(await askBeforeServerFile({ abbr: 'CP' }), false);
    assert.equal(dialogs.length, 2);
});

/* ---- every place the editors make a file of songs, found from the tree ---- */
const editorDir = path.join(PUB, 'manage', 'editor');
const files = ['editor2.php']
    .concat(fs.readdirSync(path.join(editorDir, 'v2')).filter((f) => f.endsWith('.js')).map((f) => 'v2/' + f));
/* The serializers themselves, and the module that asks. */
const notCallers = new Set(['v2/export-check.js']);
const MAKES = /\.exportSong(book)?\(|\.exportAllAsBundle\(|easyworship_export|downloadBlob\(\s*JSON\.stringify\(\{\s*songs|buildSongbookExport\(|new Blob\(\[JSON\.stringify\(data\.document\)/g;
const ASKS = /allowedScreenSongs\(|await screenSong\(\)|askBeforeServerFile\(|exportSongsFor\(|songbook_export|songbookExport\(|accessLeftOut/;
/* A named function or a listener: an unnamed callback inside one belongs to it. */
const OWNER = /(\bfunction\s+[\w$]+\s*\([^()]*\)\s*$)|(addEventListener\(\s*['"]\w+['"],\s*(async\s+)?(function\s*\([^()]*\)|\([^()]*\)\s*=>)\s*$)/;

/** The text of the named function or listener holding position `at`, from its start up to `at`, and its name line. */
function owner(src, at) {
    let depth = 0;
    for (let i = at; i >= 0; i--) {
        if (src[i] === '}') { depth++; }
        else if (src[i] === '{') {
            if (depth > 0) { depth--; continue; }
            const head = src.slice(Math.max(0, i - 200), i);
            if (OWNER.test(head)) { return { body: src.slice(i, at), head: head }; }
        }
    }
    return { body: '', head: '' };
}

const code = (rel) => stripBlockComments(fs.readFileSync(path.join(editorDir, rel), 'utf8')).replace(/(^|[^:\\])\/\/[^\n]*/g, '$1');

await test('each one asks first', () => {
    let found = 0;
    const bare = [];
    for (const rel of files) {
        if (notCallers.has(rel)) { continue; }
        const src = code(rel);
        for (const m of src.matchAll(MAKES)) {
            const where = owner(src, m.index);
            found++;
            if (!ASKS.test(where.body)) { bare.push(rel + ': ' + src.slice(Math.max(0, m.index - 60), m.index + 40).replace(/\s+/g, ' ')); }
        }
    }
    assert.ok(found >= 7, 'found only ' + found + ' places');
    assert.deepEqual(bare, []);
    /* The shared "song on screen" step of the new editor's menu really asks. */
    assert.match(code('v2/export.js'), /async function screenSong\(\) \{\s*const allowed = await allowedScreenSongs\(/);
});

console.log('\neditor export check: ' + pass + ' passed, ' + fail + ' failed');
process.exit(fail ? 1 : 0);
