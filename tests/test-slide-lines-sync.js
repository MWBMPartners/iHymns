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
    assert.deepEqual([rules.KEY, rules.UNSENT_KEY, rules.OLD_KEY],
        [C.STORAGE_LINES_PER_SLIDE, C.STORAGE_LINES_PER_SLIDE_UNSENT, C.STORAGE_LINES_PER_SLIDE_OLD]);
    assert.deepEqual([entry.scope, entry.sync, entry.cookie, entry.platforms], ['account', 'profile_sync', false, ['web']]);
    for (const k of [rules.KEY, rules.UNSENT_KEY, rules.OLD_KEY]) { assert.ok(PERSONAL_DATA_KEYS.includes(k), k); }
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

/* The number the editor kept before this setting existed. It is only a carry-over:
   it must never replace anything the account holds, or has ever removed. */
const ID = { section: 'export', key: 'linesPerSlide' };
const account = (changes) => {
    globalThis.fetch = async (url, init = {}) => {
        const from = Number(new URL(url, 'https://ihymns.test').searchParams.get('cursor') || 0);
        const body = init.method === 'POST' ? { changes: [], cursor: 9, more: false }
            : { changes: changes.filter((c) => c.version > from), cursor: 9, more: false };
        return new Response(JSON.stringify(body), { status: 200 });
    };
};
const held = (value) => [{ ...ID, value, deleted: false, version: 3 }];
const FOUR = { mode: 'own', lines: 4 };
const TWO = { mode: 'own', lines: 2 };
const usualHere = () => JSON.parse(store.get(C.STORAGE_LINES_PER_SLIDE) ?? 'null');
/* A device that has already had its first read of this person. */
const readBefore = () => store.set(C.STORAGE_PROFILE_CURSOR, JSON.stringify({ uid: '5', cursor: 9, claimed: true }));
const oldNumber = () => store.set(C.STORAGE_LINES_PER_SLIDE_OLD, '2');

for (const [when, publicPage] of [['the editor is opened', false], ['a public page draws the box before the account is read', true]]) {
    await test('old editor number: ' + when + ', the account\'s newer number wins', async () => {
        readBefore(); oldNumber(); account(held(FOUR));
        const sync = makeSync();
        if (publicPage) { globalThis.iHymnsApp = { syncStorage: (k) => sync.recordLocalChange(k) }; }
        assert.deepEqual(rules.readSaved(), TWO, 'used at once on this device');
        delete globalThis.iHymnsApp;
        assert.equal(queued(sync), undefined, 'not queued before the account is read');
        assert.equal(await sync.syncNow(), true);
        assert.equal(queued(sync), undefined);
        assert.deepEqual(usualHere(), FOUR);
        assert.equal(store.has(C.STORAGE_LINES_PER_SLIDE_MOVED), false);
    });
}

await test('old editor number: a new device takes the account\'s number', async () => {
    oldNumber(); account(held(FOUR)); rules.readSaved();
    const sync = makeSync();
    await sync.syncNow();
    assert.equal(queued(sync), undefined);
    assert.deepEqual(usualHere(), FOUR);
});

await test('old editor number: moved after the account was read, the next read still does not send it', async () => {
    readBefore(); oldNumber(); account(held(FOUR));
    const sync = makeSync();
    await sync.syncNow();
    rules.readSaved();
    await sync.syncNow();
    assert.equal(queued(sync), undefined);
    assert.deepEqual(usualHere(), FOUR);
});

await test('old editor number: a removal on the account wins too', async () => {
    readBefore(); oldNumber(); account([{ ...ID, value: null, deleted: true, version: 3 }]); rules.readSaved();
    const sync = makeSync();
    await sync.syncNow();
    assert.equal(queued(sync), undefined);
    assert.equal(usualHere(), null);
});

for (const [device, prepare] of [['a device read before', readBefore], ['a new device', () => {}]]) {
    await test('old editor number: ' + device + ' sends it when the account never held one', async () => {
        prepare(); oldNumber(); account([]); rules.readSaved();
        const sent = [];
        const answer = globalThis.fetch;
        globalThis.fetch = (url, init = {}) => {
            if (init.method === 'POST') sent.push(...JSON.parse(init.body).changes);
            return answer(url, init);
        };
        const sync = makeSync();
        await sync.syncNow();
        await sync.flushNow();
        assert.deepEqual(sent, [{ ...ID, op: 'set', value: TWO }]);
        assert.deepEqual(usualHere(), TWO);
        assert.equal(store.has(C.STORAGE_LINES_PER_SLIDE_MOVED), false);
    });
}

await test('old editor number: it counts as not sent while the account cannot be read, and a real choice replaces it', async () => {
    readBefore(); oldNumber(); rules.readSaved();
    globalThis.fetch = async () => { throw new Error('offline'); };
    const sync = makeSync();
    assert.equal(await sync.flushNow(), false);
    assert.equal(sync.pendingCount(), 1);
    rules.saveUsual(FOUR);
    assert.equal(store.has(C.STORAGE_LINES_PER_SLIDE_MOVED), false);
});

console.log('\n' + passed + ' checks passed.');
