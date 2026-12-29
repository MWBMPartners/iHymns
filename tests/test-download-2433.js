/**
 * iHymns — Download All: the small faults left after the fifth check (#2433)
 *
 * ELI5: the real download manager and the real Settings page, driven together on a pretend
 * page. It checks that no book is counted twice, that "All songs downloaded" is only said
 * when it is true, that "Wi-Fi only" gives the button back, that a second tab's bar never
 * goes backwards, that the bar still reaches the end after a Cancel or Remove, and that
 * Download pressed right after Pause carries on. A real browser: NOT RUN here.
 *
 * MUTATION PROOFS are listed in the commit message.
 *
 *   node tests/test-download-2433.js
 */
import fs from 'node:fs';
import vm from 'node:vm';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const pub = process.env.PUB_ROOT || path.join(root, 'appWeb/public_html');
const sandbox = { setImmediate, console, Promise, JSON, Math, Object, Array, Error, AbortController };
sandbox.self = sandbox;
vm.runInNewContext(fs.readFileSync(path.join(pub, 'js/sw/download-core.js'), 'utf8'), sandbox);
const D = sandbox.IHYMNS_DOWNLOADS;
let failed = 0;
const ok = (l, c, d = '') => { console.log((c ? '  ✅ ' : '  ❌ ') + l + (!c && d ? ' — ' + d : '')); if (!c) failed++; };
const settle = async () => { for (let i = 0; i < 150; i++) await new Promise((r) => setImmediate(r)); };

const dom = new JSDOM(`<!doctype html><html><body>
<button id="download-all-songs-btn"></button><div id="download-songs-status"></div>
<div id="download-songs-progress" class="d-none"><div id="download-songs-bar"></div></div></body></html>`, { url: 'https://example.test/' });
Object.assign(globalThis, { window: dom.window, document: dom.window.document, localStorage: dom.window.localStorage, CustomEvent: dom.window.CustomEvent, Event: dom.window.Event });
dom.window.matchMedia = () => ({ matches: false, addEventListener() {} });
const posted = [];
const connection = {};
Object.defineProperty(globalThis, 'navigator', { value: { onLine: true, connection, serviceWorker: { addEventListener() {}, removeEventListener() {}, controller: { postMessage: (m) => posted.push(m) } } }, configurable: true, writable: true });
const { Settings } = await import(path.join(pub, 'js/modules/settings.js'));

const $ = (id) => document.getElementById(id);
function page() {
    const toasts = [];
    const s = new Settings({ showToast: (t) => toasts.push(t), analytics: null });
    for (const m of ['updateCacheStatus', 'updateSongbookCacheStatus']) s[m] = () => {};
    s._prepareStorageForDownload = async () => {};
    s.get = () => false;
    return { s, toasts };
}
const SIZES = { AA: 60, BB: 120, CC: 115 };
const BOOKS = Object.keys(SIZES);
const index = BOOKS.flatMap((b) => Array.from({ length: SIZES[b] }, (_, i) => ({ id: `${b}-${i}`, songbook: b })));

/* The real manager; `held` books wait at their first batch until released or stopped. */
function world(held = []) {
    const w = { store: D.createMemoryStore(), cache: new Set(), clock: 1000, gates: {}, watchers: [] };
    for (const b of held) w.gates[b] = true;
    const deps = {
        store: w.store, now: () => (w.clock += 1), sleep: async () => {}, freeSpace: async () => null,
        saveSong: async (id) => { w.cache.add(id); }, removeSong: async (id) => { w.cache.delete(id); },
        fetchManifest: async (b) => ({ status: 200, scope: 's', body: { songs: index.filter((x) => x.songbook === b).map((x) => ({ id: x.id, version: 1 })) } }),
        fetchBatch: async (b, ids, signal) => {
            while (w.gates[b] && !signal.aborted) await new Promise((r) => setImmediate(r));
            return { status: 200, scope: 's', body: { results: ids.map((id) => ({ id, status: 'ok', version: 1, html: 'x' })) } };
        },
        listSavedIds: async () => w.cache,
        notify: (m) => { if (m.type === D.MSG.STATE) { const p = D.legacyStateMessage(m.jobs); if (p) w.watchers.forEach((f) => f(p)); } },
        onJobDone: async (j) => { const m = D.legacyDoneMessage(j, await w.mgr.list()); w.watchers.forEach((f) => f(m)); },
    };
    w.mgr = D.createDownloadManager(deps);
    /* What the service worker does with the page's CACHE_ALL_SONGS message. */
    w.downloadAll = async (msg) => { for (const b of msg.songbooks) await w.mgr.start({ songbook: b, name: b, total: msg.counts && msg.counts[b] }); };
    w.job = async (b) => (await w.store.listJobs()).filter((j) => j.songbook === b).pop();
    return w;
}
/* A page that pressed Download All, with everything it was told. */
async function pressDownloadAll(w, p) {
    p.s.getSongsData = async () => index;
    posted.length = 0;
    await p.s.downloadAllSongs();
    w.watchers.push((m) => p.s._handleDownloadProgress(m));
    await w.downloadAll(posted.find((m) => m.type === 'CACHE_ALL_SONGS'));
    await settle();
}
const width = () => parseInt($('download-songs-bar').style.width, 10) || 0;

console.log('1 — no book is counted twice');
{
    const w = world(['BB', 'CC']);
    await w.downloadAll({ songbooks: BOOKS }); await settle();   /* AA finishes; BB waits */
    await w.mgr.pause((await w.job('BB')).id); await w.mgr.pause((await w.job('CC')).id); await settle();
    w.gates = {};
    const p = page();
    await pressDownloadAll(w, p);
    ok('the toast says 295 songs, not 355', p.toasts.join('|') === 'All 295 songs downloaded for offline use', p.toasts.join('|'));
}

console.log('2 — "All songs downloaded" only when it is true');
for (const how of ['cancel', 'pause']) {
    const w = world(['BB', 'CC']);
    const p = page();
    await pressDownloadAll(w, p);
    await w.mgr[how]((await w.job('CC')).id); await settle();
    w.gates.BB = false; await settle();
    const t = p.toasts.join('|');
    ok(`${how}: the toast says what is left`, t === '180 songs downloaded. 1 songbook is paused or cancelled.', t);
    ok(`${how}: the status line says the same`, $('download-songs-status').textContent === '180 songs saved. 1 songbook is paused or cancelled.', $('download-songs-status').textContent);
}

console.log('3 — "Wi-Fi only" on mobile data gives the button back');
{
    localStorage.setItem('ihymns_offline_mobile_data', 'wifi-only');
    connection.type = 'cellular';
    const p = page(); p.s.getSongsData = async () => index; posted.length = 0;
    $('download-all-songs-btn').disabled = false;
    await p.s.downloadAllSongs();
    const b = $('download-all-songs-btn');
    ok('the button works again and says so', b.disabled === false && /Download All Songbooks/.test(b.innerHTML), b.innerHTML);
    ok('nothing was asked of the worker; the status says why', posted.length === 0 && $('download-songs-status').textContent === 'Waiting for Wi-Fi.');
    localStorage.clear(); delete connection.type;
}

console.log('4 — a second tab never sees the bar go backwards');
{
    const w = world();
    const second = page();
    const seen = [];
    w.watchers.push((m) => { second.s._handleDownloadProgress(m); if (!m.done) seen.push(width()); });
    const p = page(); p.s.getSongsData = async () => index; posted.length = 0;
    await p.s.downloadAllSongs();
    await w.downloadAll(posted[0]); await settle();
    const back = seen.filter((v, i) => i && v < seen[i - 1]);
    ok('the second tab\'s bar only goes forward', seen.length > 3 && back.length === 0, seen.join());
}

console.log('5 — the bar still reaches the end after a Cancel or a Remove');
for (const how of ['cancel', 'remove']) {
    const w = world(['BB', 'CC']);
    const p = page();
    await pressDownloadAll(w, p);
    if (how === 'cancel') await w.mgr.cancel((await w.job('CC')).id); else await w.mgr.evictSongbook('CC');
    await settle();
    ok(`${how}: the total drops to the books still coming`, p.s._downloadState.total === 180, String(p.s._downloadState.total));
    w.gates.BB = false; await settle();
    ok(`${how}: the bar ends at 100%`, width() === 100, String(width()));
}

console.log('6 — Download pressed right after Pause carries on');
{
    const w = world(['BB']);
    await w.mgr.start({ songbook: 'BB', name: 'BB' }); await settle();
    const id = (await w.job('BB')).id;
    const paused = w.mgr.pause(id);
    const again = w.mgr.start({ songbook: 'BB', name: 'BB' });   /* no wait between the two */
    await Promise.all([paused, again]);
    w.gates = {}; await settle();
    ok('the book finishes', (await w.job('BB')).state === 'finished', (await w.job('BB')).state);
}

console.log('the worker passes the sizes on');
ok('CACHE_ALL_SONGS gives each job its size', /total: Number\(counts\[songbook\]\) \|\| 0/.test(fs.readFileSync(path.join(pub, 'service-worker.js.php'), 'utf8')));

console.log(failed === 0 ? '\nAll #2433 assertions passed.' : '\n' + failed + ' FAILED');
process.exit(failed === 0 ? 0 : 1);
