/**
 * iHymns — the service worker stores nothing while a church's room pass opens songs (#2613, D-266)
 *
 * ELI5: when the server answers "do not keep this" (`X-iHymns-Keep: no`), the worker must write nothing, change
 * nothing it already holds, delete nothing and send no "update available" message. With "yes", or no header at all,
 * it behaves as before.
 *
 * Detail: the REAL shipped worker is loaded (PHP head stripped) with pretend caches and a pretend network, and its
 * real `fetch`, `message`, `install` and `activate` handlers are dispatched. Every scenario runs three times: "no"
 * must leave every cache exactly as it was; "yes" and "no header" must store something, which proves the scenario
 * really reaches a store. The last section reads the worker from the tree: every `.put(` must be guarded by
 * `swMayKeep(` or say why it is exempt. A real browser: NOT RUN here.
 *
 *   node tests/test-room-saving-worker.js
 *
 * Reproduction hook: IHYMNS_SW_FILE=/path/to/old/worker node tests/test-room-saving-worker.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const SW_FILE = process.env.IHYMNS_SW_FILE || path.join(root, 'appWeb/public_html/service-worker.js.php');
const raw = fs.readFileSync(SW_FILE, 'utf8');
const source = raw.slice(raw.indexOf('?>') + 2).replace(/<\?=\s*\$swCacheKey\s*\?>/g, '9.9.9');

const ORIGIN = 'https://www.ihymns.app';
let failed = 0;
const ok = (l, c, d = '') => { console.log((c ? '  ✅ ' : '  ❌ ') + l + (!c && d ? ' — ' + d : '')); if (!c) failed++; };
const settle = async () => { for (let i = 0; i < 40; i++) await new Promise((r) => setTimeout(r, 0)); };
const abs = (x) => new URL(typeof x === 'string' ? x : x.url, ORIGIN).href;

class FakeRequest {
    constructor(input, init = {}) {
        this.url = abs(input);
        this.method = init.method || 'GET';
        this.mode = init.mode || 'cors';
        this.headers = new Headers(init.headers || (typeof input === 'object' ? input.headers : undefined));
    }
    clone() { return this; }
}

/* One pretend world. `keep` is what the server says: 'no', 'yes' or null (no header). */
function world(keep, { manager = false } = {}) {
    const stores = new Map();
    const w = { keep, stores, messages: [], handlers: {}, deps: null, status: {} };
    const openStore = (name) => {
        if (!stores.has(name)) stores.set(name, new Map());
        const m = stores.get(name);
        const find = (req, opts) => {
            const key = abs(req);
            if (m.has(key)) return m.get(key);
            if (opts && opts.ignoreSearch) {
                for (const [k, v] of m) if (k.split('?')[0] === key.split('?')[0]) return v;
            }
            return undefined;
        };
        return {
            match: async (req, opts) => { const v = find(req, opts); return v ? v.res.clone() : undefined; },
            put: async (req, res) => { m.set(abs(req), { body: await res.clone().text(), res }); },
            delete: async (req) => m.delete(abs(req)),
            keys: async () => [...m.keys()].map((url) => new FakeRequest(url)),
            addAll: async () => {},
        };
    };
    w.open = openStore;
    const caches = {
        open: async (n) => openStore(n),
        keys: async () => [...stores.keys()],
        delete: async (n) => stores.delete(n),
        match: async (req) => {
            for (const n of stores.keys()) { const r = await openStore(n).match(req); if (r) return r; }
            return undefined;
        },
    };
    const fetchStub = async (input) => {
        const url = new URL(abs(input));
        const headers = { 'Content-Type': 'text/html', ETag: '"new"' };
        if (url.pathname.startsWith('/data/') || url.pathname.startsWith('/song-media/')) headers['Content-Type'] = 'audio/mpeg';
        if (url.pathname.endsWith('.js')) headers['Content-Type'] = 'application/javascript';
        if (w.keep !== null) headers['X-iHymns-Keep'] = w.keep;
        const status = w.status[url.pathname] || 200;
        let body = 'NEW ' + url.pathname + url.search;
        if (url.searchParams.get('action') === 'bulk_songs') body = JSON.stringify({ songs: { 'MP-1': 'NEW one', 'MP-2': 'NEW two' } });
        return new Response(status === 304 ? null : body, { status, headers });
    };
    const self = {
        location: { origin: ORIGIN },
        addEventListener: (type, fn) => { w.handlers[type] = fn; },
        registration: { active: null, showNotification: async () => {} },
        clients: { matchAll: async () => [{ postMessage: (m) => w.messages.push(m), visibilityState: 'visible', url: ORIGIN + '/' }], claim: async () => {} },
        skipWaiting() {},
    };
    const core = manager ? {
        MSG: { STATE: 'state' }, createMutex: () => (fn) => fn(), legacyStateMessage: () => null,
        legacyDoneMessage: () => ({ type: 'CACHE_ALL_SONGS_PROGRESS', done: true }),
        createDownloadManager: (deps) => { w.deps = deps; return { list: async () => [], resumeAll: async () => {} }; },
    } : undefined;
    const api = new Function('self', 'caches', 'fetch', 'importScripts', 'IHYMNS_DOWNLOADS', 'IHYMNS_DOWNLOADS_IDB', 'indexedDB', 'navigator', 'Request', 'console',
        source + '\n;return { swDownloads, SAVED_CACHE, RECENT_CACHE, MEDIA_CACHE, PAGES_CACHE, CACHE_VERSION };')(
        self, caches, fetchStub, () => {}, core, manager ? { createIdbStore: () => ({}) } : undefined, manager ? {} : undefined,
        { onLine: true }, FakeRequest, { log() {}, warn() {}, error() {}, info() {} });
    w.names = api;
    w.swDownloads = api.swDownloads;
    w.seed = (cache, url, headers = {}) => openStore(cache).put(url, new Response('OLD', { status: 200, headers: { 'Content-Type': 'text/html', ...headers } }));
    w.snapshot = () => JSON.stringify([...stores].map(([n, m]) => [n, [...m].map(([k, v]) => [k, v.body]).sort()]).filter(([, e]) => e.length).sort());
    w.message = async (data) => { const waits = []; await w.handlers.message({ data, waitUntil: (p) => waits.push(p), source: null }); await Promise.all(waits); await settle(); };
    w.get = async (url, mode) => {
        let reply = null; const waits = [];
        w.handlers.fetch({ request: new FakeRequest(url, { mode }), respondWith: (p) => { reply = p; }, waitUntil: (p) => waits.push(p) });
        const res = await reply; await Promise.all(waits); await settle();
        return res;
    };
    w.lifecycle = async (type) => { const waits = []; w.handlers[type]({ waitUntil: (p) => waits.push(p) }); await Promise.all(waits); await settle(); };
    return w;
}

/** Run one scenario for "no", "yes" and no header. */
async function scenario(label, run, opts) {
    for (const keep of ['no', 'yes', null]) {
        const w = world(keep, opts);
        const before = await run.seed?.(w).then(() => w.snapshot()) ?? w.snapshot();
        await run.act(w);
        const after = w.snapshot();
        const updates = w.messages.filter((m) => m && /^SONG_UPDATE/.test(m.type || ''));
        if (keep === 'no') {
            ok(`${label}: "no" stores, changes and deletes nothing`, after === before, `before ${before} after ${after}`);
            ok(`${label}: "no" sends no update message`, updates.length === 0);
        } else {
            ok(`${label}: ${keep === null ? 'no header' : '"yes"'} stores as before`, after !== before, after);
        }
    }
}

const song = '/api?page=song&id=MP-1';
const n = (w) => w.names;

console.log('messages from the page');
await scenario('Save Offline (CACHE_SONG saved)', {
    seed: async (w) => { await w.seed(n(w).RECENT_CACHE, song); },
    act: async (w) => w.message({ type: 'CACHE_SONG', url: song, saved: true }),
});
await scenario('viewing a song (CACHE_SONG)', { act: async (w) => w.message({ type: 'CACHE_SONG', url: song }) });
await scenario('"update this song" (UPDATE_SONG_CACHE)', {
    seed: async (w) => { await w.seed(n(w).SAVED_CACHE, song); },
    act: async (w) => w.message({ type: 'UPDATE_SONG_CACHE', url: song, songId: 'MP-1' }),
});
await scenario('download all, basic path', {
    seed: async (w) => { await w.seed(n(w).RECENT_CACHE, song); await w.seed(n(w).PAGES_CACHE, '/api?page=songbook&id=MP'); },
    act: async (w) => w.message({ type: 'CACHE_ALL_SONGS', songbooks: ['MP'], totalSongs: 2 }),
});
await scenario('download all, oldest path', {
    seed: async (w) => { await w.seed(n(w).SAVED_CACHE, song); },
    act: async (w) => w.message({ type: 'CACHE_ALL_SONGS', songIds: ['MP-1'] }),
});
await scenario('audio, not yet stored (CACHE_AUDIO_URLS)', {
    act: async (w) => w.message({ type: 'CACHE_AUDIO_URLS', urls: [ORIGIN + '/data/audio/MP-1.mp3'], songbook: 'MP' }),
});
await scenario('audio, changed on the server', {
    seed: async (w) => { await w.seed(n(w).MEDIA_CACHE, '/data/audio/MP-1.mp3?v=1', { ETag: '"old"' }); },
    act: async (w) => w.message({ type: 'CACHE_AUDIO_URLS', urls: [ORIGIN + '/data/audio/MP-1.mp3?v=2'], songbook: 'MP' }),
});
await scenario('audio, unchanged copy moved to a new address', {
    seed: async (w) => { w.status['/data/audio/MP-1.mp3'] = 304; await w.seed(n(w).MEDIA_CACHE, '/data/audio/MP-1.mp3?v=1', { ETag: '"old"' }); },
    act: async (w) => w.message({ type: 'CACHE_AUDIO_URLS', urls: [ORIGIN + '/data/audio/MP-1.mp3?v=2'], songbook: 'MP' }),
});

console.log('a save that fails says so at once');
for (const [keep, status, want] of [['no', 200, 1], ['yes', 500, 1], ['yes', 200, 0]]) {
    const w = world(keep);
    w.status['/api'] = status;
    const replies = [];
    w.handlers.message({ data: { type: 'CACHE_SONG', url: song, saved: true }, ports: [{ postMessage: (m) => replies.push(m) }], waitUntil() {}, source: null });
    await settle();
    ok(`CACHE_SONG answering "${keep}" with ${status}: ${want ? 'told it failed' : 'no failure sent'}`, replies.length === want, JSON.stringify(replies));
}

console.log('the fetch handler');
await scenario('a song page that changed (manual updates)', {
    seed: async (w) => { await w.seed(n(w).SAVED_CACHE, song); },
    /* With "yes" the manual mode only sends a message, so a second, new song proves a store still happens. */
    act: async (w) => { await w.get(song); await w.get('/api?page=song&id=MP-2'); },
});
await scenario('a browsable page fragment', {
    seed: async (w) => { await w.seed(n(w).PAGES_CACHE, '/api?page=songbook&id=MP'); },
    act: async (w) => w.get('/api?page=songbook&id=MP'),
});
await scenario('audio played for the first time (and an older rendition)', {
    seed: async (w) => { await w.seed(n(w).MEDIA_CACHE, '/data/audio/MP-1.mp3?v=1'); },
    act: async (w) => w.get('/data/audio/MP-1.mp3?v=2'),
});
await scenario('background re-check of stored audio', {
    seed: async (w) => { await w.seed(n(w).MEDIA_CACHE, '/data/audio/MP-1.mp3', { ETag: '"old"', Date: 'Wed, 01 Jan 2020 00:00:00 GMT' }); },
    act: async (w) => w.get('/data/audio/MP-1.mp3'),
});
await scenario('opening a page (navigation)', {
    seed: async (w) => { await w.seed(n(w).CACHE_VERSION, '/song/MP-1'); },
    act: async (w) => w.get('/song/MP-1', 'navigate'),
});
await scenario('the song list (songs_index)', { act: async (w) => w.get('/api?action=songs_index') });
await scenario('a script', { act: async (w) => w.get('/js/modules/x.js') });
await scenario('a trusted outside library', { act: async (w) => w.get('https://cdn.jsdelivr.net/npm/x/x.css') });

console.log('install and activate');
{
    const pick = (w) => JSON.stringify([...w.stores].flatMap(([, m]) => [...m.keys()]).filter((k) => k.includes('/api')));
    for (const keep of ['no', 'yes']) {
        const w = world(keep);
        await w.lifecycle('install');
        const stored = pick(w);
        ok(`install, best-effort song list and pages: "${keep}"`, keep === 'no' ? stored === '[]' : stored !== '[]', stored);
        const w2 = world(keep);
        await w2.seed(w2.names.SAVED_CACHE, song);
        await w2.lifecycle('activate');
        const page = await w2.open(w2.names.PAGES_CACHE).match('/api?page=songbook&id=MP');
        ok(`activate, songbook page warm-up: "${keep}"`, keep === 'no' ? !page : !!page);
    }
}

console.log('the download manager\'s requests');
for (const keep of ['no', 'yes', null]) {
    const w = world(keep, { manager: true });
    w.swDownloads();
    const m = await w.deps.fetchManifest('MP');
    const b = await w.deps.fetchBatch('MP', ['MP-1']);
    ok(`the list and a batch pass on the server's answer (${keep})`, m.keep === (keep !== 'no') && b.keep === (keep !== 'no'), `${m.keep} ${b.keep}`);
    await w.deps.onJobDone({ songbook: 'MP' });
    const page = await w.open(w.names.PAGES_CACHE).match('/api?page=songbook&id=MP');
    ok(`songbook page warm-up after a download (${keep})`, keep === 'no' ? !page : !!page);
}

console.log('audio saved by a short address stays saved (#2614)');
{
    /* The page sends the short addresses bulk_audio returns; the cache lists them in full. */
    const held = (w) => [...(w.stores.get(w.names.MEDIA_CACHE) ?? new Map()).keys()].map((u) => u.slice(ORIGIN.length)).sort();
    const save = (w, ...urls) => w.message({ type: 'CACHE_AUDIO_URLS', urls, songbook: 'MP' });
    const is = (l, w, want) => ok(l, JSON.stringify(held(w)) === JSON.stringify(want.sort()), JSON.stringify(held(w)));
    const old = { ETag: '"old"' };

    let w = world(null);
    const urls = ['/data/audio/MP-1.mp3', '/data/audio/MP-2.mp3', '/audio/MP-3.mp3?exp=1&sig=a', '/song-media/9?song=MP-4&v=1'];
    await save(w, ...urls);
    is('four recordings of each address shape are all kept', w, urls);
    await save(w, ...urls);
    is('saving the same ones again keeps them', w, urls);

    w = world(null);
    await w.seed(w.names.MEDIA_CACHE, '/data/audio/MP-1.mp3?v=1', old);
    await w.seed(w.names.MEDIA_CACHE, '/data/audio/MP-2.mp3?v=1', old);
    await save(w, '/data/audio/MP-1.mp3?v=2');
    is('a newer rendition replaces only its own older copy', w, ['/data/audio/MP-1.mp3?v=2', '/data/audio/MP-2.mp3?v=1']);

    w = world(null);
    w.status['/data/audio/MP-1.mp3'] = 304;
    await w.seed(w.names.MEDIA_CACHE, '/data/audio/MP-1.mp3?v=1', old);
    await save(w, '/data/audio/MP-1.mp3?v=2');
    is('an unchanged copy moved to a new short address is kept there', w, ['/data/audio/MP-1.mp3?v=2']);

    w = world(null);
    await w.seed(w.names.MEDIA_CACHE, '/data/audio/MP-1.mp3', old);
    await save(w, '/data/audio/MP-1.mp3');
    is('a stored recording the server re-sends is kept', w, ['/data/audio/MP-1.mp3']);
}

console.log('from the tree: every store in the worker asks first');
{
    const code = source.replace(/\/\*[\s\S]*?\*\//g, (c) => (c.includes('room-keep-exempt:') ? ' @@EXEMPT@@ ' : ' ')).replace(/(^|[\s;{}(),])\/\/[^\n]*/g, '$1');
    const puts = [...code.matchAll(/\.put\(/g)].map((m) => m.index);
    /* Is there, directly in this block, a "not allowed, so leave" before the store? Nested blocks do not count:
       a `return` inside a callback only leaves the callback. */
    const leftEarly = (own) => {
        const depthAt = []; let d = 0;
        for (let i = 0; i < own.length; i++) { if (own[i] === '}') d--; depthAt.push(d); if (own[i] === '{') d++; }
        for (const m of own.matchAll(/if \([^{};]*!swMayKeep\([^()]*\)[^{};]*\)\s*/g)) {
            if (depthAt[m.index] !== 0) continue;
            const after = own.slice(m.index + m[0].length);
            if (/^(return|continue)\b/.test(after)) return true;
            if (after[0] !== '{') continue;
            let k = 1, j = 1;
            while (j < after.length && k > 0) { if (after[j] === '{') k++; if (after[j] === '}') k--; j++; }
            if (/\b(return|continue)\b[^{}]*\}$/.test(after.slice(0, j))) return true;
        }
        for (const m of own.matchAll(/@@EXEMPT@@/g)) if (depthAt[m.index] === 0) return true;
        return false;
    };
    /* Walk outwards from a store: guarded when a block around it is entered only if swMayKeep() said yes, or an
       earlier statement directly in one of those blocks left when it said no. */
    const guarded = (at) => {
        let depth = 0;
        for (let i = at; i >= 0; i--) {
            const c = code[i];
            if (c === '}') depth++;
            if (c !== '{') continue;
            if (depth > 0) { depth--; continue; }
            const own = code.slice(i + 1, at);
            const head = code.slice(0, i).split(/[;{}]/).pop();
            const statement = own.split(/[;{}]/).pop();
            if (/(?<!!)swMayKeep\(/.test(head) || /(?<!!)swMayKeep\(/.test(statement) || leftEarly(own)) return true;
        }
        return false;
    };
    const bare = puts.filter((at) => !guarded(at)).map((at) => code.slice(at - 60, at + 30).replace(/\s+/g, ' '));
    ok('the worker has stores to check', puts.length >= 15, String(puts.length));
    ok('every .put( is guarded by swMayKeep( or says why it is exempt', bare.length === 0, JSON.stringify(bare, null, 1));
}

console.log(failed ? `\n${failed} failed` : '\nall passed');
process.exit(failed ? 1 : 0);
