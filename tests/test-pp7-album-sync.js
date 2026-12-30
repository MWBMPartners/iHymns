/**
 * tests/test-pp7-album-sync.js — the ProPresenter Album choice and the person's account (#2486 step 4)
 *
 * The real registry (from the server's dump), the real codec, the real sync and the real
 * stored-choice code: every choice the text maker accepts is one the account accepts, a save
 * tells the sync, a save made where there is no sync is sent later, and it is set aside at
 * sign-out.
 *
 * Usage: node tests/test-pp7-album-sync.js
 */
import assert from 'node:assert/strict';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const REPO = path.join(path.dirname(fileURLToPath(import.meta.url)), '..');
const JS = path.join(REPO, 'appWeb', 'public_html', 'js');

const store = new Map();
globalThis.localStorage = {
    getItem: (k) => (store.has(k) ? store.get(k) : null),
    setItem: (k, v) => { store.set(k, String(v)); },
    removeItem: (k) => { store.delete(k); },
    key: (i) => [...store.keys()][i] ?? null,
    get length() { return store.size; },
};

await import('../appWeb/public_html/manage/editor/pp7-album-text.js');
await import('../appWeb/public_html/manage/editor/pp7-looks.js');
const album = globalThis.iHymnsPP7Album;
const looks = globalThis.iHymnsPP7Looks;
const C = await import(path.join(JS, 'constants.js'));
const { decodeWebValue, encodeWebValue, validateSpec } = await import(path.join(JS, 'modules', 'profile-web-codec.js'));
const { PERSONAL_DATA_KEYS } = await import(path.join(JS, 'modules', 'account-data-owner.js'));
const { ProfileSync } = await import(path.join(JS, 'modules', 'profile-sync.js'));
const schema = JSON.parse(execFileSync('php', [path.join(REPO, 'tools', 'dump-profile-schema.php')], { encoding: 'utf8' }));
const entry = schema.entries.find((e) => e.id === 'export.pp7Album');

let passed = 0;
const test = async (name, fn) => { store.clear(); await fn(); passed++; console.log('  PASS  ' + name); };

await test('the entry follows the account, stays out of the shared cookie and uses the key the code spells', () => {
    assert.equal(entry.legacyWebKey, C.STORAGE_PP7_ALBUM);
    assert.equal(looks.ALBUM_KEY, C.STORAGE_PP7_ALBUM);
    assert.equal(looks.ALBUM_UNSENT_KEY, C.STORAGE_PP7_ALBUM_UNSENT);
    assert.deepEqual([entry.scope, entry.sync, entry.cookie, entry.platforms], ['account', 'profile_sync', false, ['web']]);
    assert.ok(PERSONAL_DATA_KEYS.includes(C.STORAGE_PP7_ALBUM) && PERSONAL_DATA_KEYS.includes(C.STORAGE_PP7_ALBUM_UNSENT));
});

await test('the account takes every choice the text maker takes, and hands it back unchanged', () => {
    const limits = { parts: entry.shape.parts.maxItems, affix: entry.shape.parts.item.shape.join.maxLength,
        text: entry.shape.parts.item.shape.v.maxLength, bytes: entry.maxBytes };
    assert.deepEqual(limits, { parts: album.LIMITS.parts, affix: album.LIMITS.affix, text: album.LIMITS.text, bytes: album.LIMITS.bytes });
    const choices = [{ mode: 'off' }, { mode: 'org', org: 7 },
        ...album.STYLES.map((s) => ({ mode: 'own', parts: s.parts })),
        { mode: 'own', parts: [{ k: 'text', v: 'Hymnal \u{1F3B5}', join: ' ' }, { k: 'release.title', before: '(', after: ')' }] },
        { mode: 'own', parts: Array.from({ length: 12 }, () => ({ k: 'song.number', before: 'x'.repeat(12) })) }];
    for (const tag of album.TAGS) choices.push({ mode: 'own', parts: [{ k: tag.key }] });
    for (const c of choices) {
        const made = album.normalise(c);
        assert.ok(made, JSON.stringify(c));
        assert.deepEqual(decodeWebValue(entry, encodeWebValue(entry, made)), made, JSON.stringify(c));
    }
});

await test('neither takes a damaged choice', () => {
    for (const bad of [{ mode: 'own', parts: [{ k: 'text', v: '' }] }, { mode: 'own', parts: [{ k: 'a b' }] },
        { mode: 'own', parts: [{ k: 'song.id', before: 'x'.repeat(13) }] }, { mode: 'own', parts: [{ k: 'song.id', join: 'a\u0001' }] },
        { mode: 'org', org: 0 }]) {
        assert.equal(album.normalise(bad), null, JSON.stringify(bad));
        assert.equal(validateSpec(entry, bad), false, JSON.stringify(bad));
    }
});

const makeSync = () => {
    const sync = new ProfileSync({ config: { profileSync: { enabled: true }, apiUrl: '/api' },
        userAuth: { isLoggedIn: () => true, getUser: () => ({ id: 5 }) } }, { setTimer: () => 1, clearTimer: () => {} });
    sync.schema = schema;
    return sync;
};

await test('a save tells the sync; without one it leaves a mark that is sent later', async () => {
    const told = [];
    globalThis.iHymnsApp = { syncStorage: (k) => told.push(k) };
    looks.saveAlbum({ mode: 'off' });
    assert.deepEqual(told, [C.STORAGE_PP7_ALBUM]);
    assert.equal(store.has(C.STORAGE_PP7_ALBUM_UNSENT), false);
    delete globalThis.iHymnsApp;
    looks.saveAlbum({ mode: 'own', parts: album.STYLES[4].parts });
    assert.equal(store.get(C.STORAGE_PP7_ALBUM_UNSENT), '1');
    const sync = makeSync();
    const { buildProviders } = await import(path.join(JS, 'modules', 'profile-sync-adapters.js'));
    sync.providers = buildProviders(schema, globalThis.localStorage);
    assert.ok(sync.isActive(), 'the stub app is signed in with sync on');
    sync._queueFromElsewhere();
    const item = sync.getOutbox().items['export.pp7Album'];
    assert.equal(item?.op, 'set');
    assert.deepEqual(item.value, { mode: 'own', parts: album.STYLES[4].parts });
    assert.equal(store.has(C.STORAGE_PP7_ALBUM_UNSENT), false);
});

await test('an old tick is carried over once, without being sent over the account, and then removed', () => {
    const told = [];
    globalThis.iHymnsApp = { syncStorage: (k) => told.push(k) };
    store.set(looks.STORAGE_KEY, JSON.stringify({ albumSongbook: true, look: 'left' }));
    assert.equal(looks.readAlbum().mode, 'own');
    assert.deepEqual(told, []);
    assert.deepEqual(JSON.parse(store.get(looks.STORAGE_KEY)), { look: 'left' });
    delete globalThis.iHymnsApp;
});

console.log('\n' + passed + ' checks passed.');
