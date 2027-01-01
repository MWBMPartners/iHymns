/**
 * tests/test-slide-lines-sync.js — the usual lines per slide and the person's account (#2569)
 *
 * The real registry (from the server's dump), the real codec, the real sync and
 * the real stored-choice code: every choice the rules make is one the account
 * accepts, a save tells the sync, a save made where there is no sync is sent
 * later (also when it was "not set"), and it is set aside at sign-out.
 *
 * Usage: node tests/test-slide-lines-sync.js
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

await import('../appWeb/public_html/manage/editor/slide-lines.js');
const rules = globalThis.iHymnsSlideLines;
const C = await import(path.join(JS, 'constants.js'));
const { decodeWebValue, encodeWebValue } = await import(path.join(JS, 'modules', 'profile-web-codec.js'));
const { PERSONAL_DATA_KEYS } = await import(path.join(JS, 'modules', 'account-data-owner.js'));
const { ProfileSync } = await import(path.join(JS, 'modules', 'profile-sync.js'));
const { buildProviders } = await import(path.join(JS, 'modules', 'profile-sync-adapters.js'));
const schema = JSON.parse(execFileSync('php', [path.join(REPO, 'tools', 'dump-profile-schema.php')], { encoding: 'utf8' }));
const entry = schema.entries.find((e) => e.id === 'export.linesPerSlide');

let passed = 0;
const test = async (name, fn) => { store.clear(); await fn(); passed++; console.log('  PASS  ' + name); };

await test('the entry follows the account, stays out of the shared cookie and uses the keys the code spells', () => {
    assert.equal(entry.legacyWebKey, C.STORAGE_LINES_PER_SLIDE);
    assert.deepEqual([rules.KEY, rules.UNSENT_KEY], [C.STORAGE_LINES_PER_SLIDE, C.STORAGE_LINES_PER_SLIDE_UNSENT]);
    assert.deepEqual([entry.scope, entry.sync, entry.cookie, entry.platforms], ['account', 'profile_sync', false, ['web']]);
    for (const k of [rules.KEY, rules.UNSENT_KEY, C.STORAGE_LINES_PER_SLIDE_OLD]) { assert.ok(PERSONAL_DATA_KEYS.includes(k), k); }
});

await test('the account takes every choice the rules make, and hands it back unchanged', () => {
    assert.equal(entry.shape.lines.max, rules.LIMITS.max);
    const choices = [{ mode: 'org', org: 7 }];
    for (let n = 0; n <= rules.LIMITS.max; n++) { choices.push({ mode: 'own', lines: n }); }
    assert.deepEqual(entry.shape.leftover.allowed, rules.LEFTOVERS);
    for (const leftover of rules.LEFTOVERS) { choices.push({ mode: 'own', lines: 3, leftover }); }
    for (const c of choices) {
        const made = rules.normalise(c);
        assert.ok(made, JSON.stringify(c));
        assert.deepEqual(decodeWebValue(entry, encodeWebValue(entry, made)), made);
    }
});

const makeSync = () => {
    const sync = new ProfileSync({ config: { profileSync: { enabled: true }, apiUrl: '/api' },
        userAuth: { isLoggedIn: () => true, getUser: () => ({ id: 5 }) } }, { setTimer: () => 1, clearTimer: () => {} });
    sync.schema = schema;
    sync.providers = buildProviders(schema, globalThis.localStorage);
    return sync;
};
const queued = (sync) => sync.getOutbox().items['export.linesPerSlide'];

await test('a save tells the sync; without one it leaves a mark that is sent later, "not set" included', () => {
    const told = [];
    globalThis.iHymnsApp = { syncStorage: (k) => told.push(k) };
    rules.saveUsual({ mode: 'own', lines: 2 });
    assert.deepEqual(told, [C.STORAGE_LINES_PER_SLIDE]);
    assert.equal(store.has(C.STORAGE_LINES_PER_SLIDE_UNSENT), false);
    delete globalThis.iHymnsApp;

    rules.saveUsual({ mode: 'own', lines: 4 });
    assert.equal(store.get(C.STORAGE_LINES_PER_SLIDE_UNSENT), '1');
    let sync = makeSync();
    sync._queueFromElsewhere();
    assert.deepEqual([queued(sync).op, queued(sync).value], ['set', { mode: 'own', lines: 4 }]);
    assert.equal(store.has(C.STORAGE_LINES_PER_SLIDE_UNSENT), false);

    store.clear();
    rules.saveUsual(null);
    assert.equal(store.has(C.STORAGE_LINES_PER_SLIDE), false);
    sync = makeSync();
    sync._queueFromElsewhere();
    assert.equal(queued(sync).op, 'delete');
});

/* The number the song editor kept before this setting existed is not carried
   over (D-244): it is never used and never sent. Sign-out still clears it. */
/* A device that has already had its first read of this person. */
const readBefore = () => store.set(C.STORAGE_PROFILE_CURSOR, JSON.stringify({ uid: '5', cursor: 9, claimed: true }));

await test('the old editor number is ignored and never sent', async () => {
    for (const prepare of [readBefore, () => {}]) {
        store.clear(); prepare();
        store.set(C.STORAGE_LINES_PER_SLIDE_OLD, '2');
        const sent = [];
        globalThis.fetch = async (url, init = {}) => {
            if (init.method === 'POST') sent.push(...JSON.parse(init.body).changes);
            return new Response(JSON.stringify({ changes: [], cursor: 9, more: false }), { status: 200 });
        };
        const sync = makeSync();
        globalThis.iHymnsApp = { syncStorage: (k) => sync.recordLocalChange(k) };
        assert.equal(rules.readSaved(), null, 'not used on this device');
        delete globalThis.iHymnsApp;
        assert.equal(await sync.syncNow(), true);
        assert.equal(await sync.flushNow(), true);
        assert.equal(sync.pendingCount(), 0);
        assert.deepEqual(sent, []);
        assert.equal(store.has(C.STORAGE_LINES_PER_SLIDE), false);
    }
});

console.log('\n' + passed + ' checks passed.');
