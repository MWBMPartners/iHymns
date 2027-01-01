/**
 * tests/test-pp7-album-levels.js — which Album box choice is in force (#2486, D-197)
 *
 * ELI5: "just this time" beats your usual choice, which beats your church's,
 * which beats leaving the box blank. A church that cannot be read never stops
 * a download.
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const __dirname = path.dirname(fileURLToPath(import.meta.url));

const PUB = path.resolve(__dirname, '..', 'appWeb/public_html');
const store = new Map();
globalThis.localStorage = {
    getItem: (k) => (store.has(k) ? store.get(k) : null),
    setItem: (k, v) => store.set(k, String(v)),
    removeItem: (k) => store.delete(k),
};

/* All are classic browser scripts: loading them sets the globals. */
require(path.join(PUB, 'manage/editor/pp7-album-text.js'));
require(path.join(PUB, 'manage/editor/export-churches.js'));
require(path.join(PUB, 'manage/editor/pp7-looks.js'));
require(path.join(PUB, 'manage/editor/propresenter-export.js'));
const looks = globalThis.iHymnsPP7Looks;
const PP = globalThis.iHymnsProPresenter;
const album = globalThis.iHymnsPP7Album;
const protobuf = require('protobufjs');
await PP.init({ protobuf, bundle: JSON.parse(fs.readFileSync(path.join(PUB, 'manage/editor/protos/proto-bundle.json'), 'utf8')) });

const part = (k) => [{ k }];
const own = (k) => ({ mode: 'own', parts: part(k) });
const church = (id, k, on = true) => ({ id, name: 'Church ' + id, on, parts: part(k) });
/* The same church as my_organisations sends it. */
const org = (id, k) => ({ id, name: 'Church ' + id, exportDefaults: { pp7Album: { on: true, parts: part(k) } } });
const resolve = (input) => album.resolve(input);

let pass = 0;
let fail = 0;
async function test(name, fn) {
    store.clear();
    looks.clearAlbumOnce();
    try { await fn(); pass++; console.log('  ✓ ' + name); }
    catch (e) { fail++; console.log('  ✗ ' + name + '\n      ' + e.message); }
}

(async () => {
    await test('just this time, then usual, then the church, then blank', () => {
        const churches = [church(1, 'song.title')];
        let a = resolve({ once: own('song.key'), saved: own('song.id'), churches });
        assert.deepEqual([a.from, a.parts], ['once', part('song.key')]);
        a = resolve({ saved: own('song.id'), churches });
        assert.deepEqual([a.from, a.parts], ['usual', part('song.id')]);
        a = resolve({ churches });
        assert.deepEqual([a.from, a.parts, a.church.name], ['church', part('song.title'), 'Church 1']);
        a = resolve({});
        assert.deepEqual([a.from, a.parts, a.ask], ['none', null, false]);
    });

    await test('"off" is a choice, for a person and for a church', () => {
        assert.equal(resolve({ saved: { mode: 'off' }, churches: [church(1, 'song.title')] }).parts, null);
        const a = resolve({ churches: [church(1, 'song.title', false)] });
        assert.deepEqual([a.from, a.parts], ['church', null]);
    });

    await test('two churches the same: used; different: blank and ask, until one is followed', () => {
        assert.equal(resolve({ churches: [church(1, 'song.id'), church(2, 'song.id')] }).from, 'church');
        const churches = [church(1, 'song.id'), church(2, 'song.key')];
        assert.deepEqual([resolve({ churches }).parts, resolve({ churches }).ask], [null, true]);
        const a = resolve({ saved: { mode: 'org', org: 2 }, churches });
        assert.deepEqual([a.from, a.church.id, a.parts], ['church', 2, part('song.key')]);
    });

    await test('a church left, or one that removed its default, counts as nothing saved', () => {
        const a = resolve({ saved: { mode: 'org', org: 9 }, churches: [church(1, 'song.id')] });
        assert.deepEqual([a.from, a.church.id], ['church', 1]);
        assert.equal(resolve({ saved: { mode: 'org', org: 9 }, churches: [] }).from, 'none');
    });

    await test('the church is only asked about when the answer depends on it', () => {
        assert.equal(looks.needsChurch(), true);
        looks.saveAlbum(own('song.id'));
        assert.equal(looks.needsChurch(), false);
        looks.saveAlbum({ mode: 'org', org: 1 });
        assert.equal(looks.needsChurch(), true);
        looks.setAlbumOnce(own('song.key'));
        assert.equal(looks.needsChurch(), false);
    });

    await test('a church that cannot be read, or is slow, leaves the box blank and says so', async () => {
        looks.setChurchLoader(async () => [org(1, 'song.title')]);
        assert.equal((await looks.loadChurches()).length, 1);
        assert.equal(looks.churchUnread(), false);
        looks.setChurchLoader(async () => { throw new Error('offline'); });
        assert.deepEqual(await looks.loadChurches(), []);
        assert.equal(looks.churchUnread(), true);
        looks.setChurchLoader(() => new Promise(() => {}));
        assert.deepEqual(await looks.loadChurches(20), []);
        assert.equal(looks.churchUnread(), true);
    });

    await test('a download uses the church choice, and its closing line says when it could not', async () => {
        const song = { id: 'ZB-1', title: 'Named', songbook: 'ZB', songbookName: 'Zed', number: 1,
            components: [{ type: 'verse', number: 1, lines: ['la'] }] };
        looks.setChurchLoader(async () => [org(1, 'song.title')]);
        await PP.exportSong(song, {});
        assert.ok(!/could not be read/.test(PP.howToOpen));
        looks.setChurchLoader(async () => { throw new Error('offline'); });
        await PP.exportSong(song, {});
        assert.match(PP.howToOpen, /Album choice could not be read, so the Album box is blank/);
    });

    await test('a download that fails keeps "just this time" for the retry', async () => {
        looks.setAlbumOnce(own('song.id'));
        await assert.rejects(() => PP.exportSong(null, {}));
        assert.deepEqual(looks.peekAlbumOnce(), own('song.id'));
    });

    console.log(`\n${pass} passed, ${fail} failed`);
    process.exit(fail ? 1 : 0);
})();
