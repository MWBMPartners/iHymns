/**
 * #2416 second review (Opus review of d004fa9d / e5f39032) — the faults found with a real Edge.
 *
 * S1  the "check what is really saved" step must never overwrite a Cancel / Pause / Remove that arrived meanwhile;
 * S2  the older progress message (and its "All N songs downloaded" toast in settings.js) is sent only while a job runs,
 *     plus once when a job ends as finished — never for an empty list, a status question, cancel, pause or clear;
 * small: Remove still empties the songs when the saved-state database fails; the count never passes the total;
 *        the worker's listSavedIds, the Clear cache answer and Remove stopping running requests are each guarded.
 * Real browsers, a real service worker and real caches: NOT RUN here.
 */
import fs from 'node:fs';
import vm from 'node:vm';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const pub = path.join(root, 'appWeb/public_html');
const sandbox = { setImmediate, console, Promise, JSON, Math, Object, Array, Error, AbortController };
sandbox.self = sandbox;
vm.runInNewContext(fs.readFileSync(path.join(pub, 'js/sw/download-core.js'), 'utf8'), sandbox);
const D = sandbox.IHYMNS_DOWNLOADS;
let failed = 0;
const ok = (l, c) => { console.log((c ? '  ✅ ' : '  ❌ ') + l); if (!c) failed++; };
const strip = (t) => t.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:'"`\\])\/\/[^\n]*/g, '$1');
const settle = async () => { for (let i = 0; i < 80; i++) await new Promise((r) => setImmediate(r)); };

function world(opts = {}) {
    const w = {
        store: opts.store || D.createMemoryStore(), cache: new Map(), msgs: [], done: [], batches: 0, onList: null,
        manifest: Array.from({ length: opts.n || 120 }, (_, i) => ({ id: 'MP-' + String(i + 1).padStart(4, '0'), version: 1 })), clock: 1000,
    };
    w.deps = {
        store: w.store, notify: (m) => w.msgs.push(m), now: () => (w.clock += 1), sleep: async () => {}, freeSpace: async () => null,
        saveSong: async (id, html) => { w.cache.set(id, html); }, removeSong: async (id) => { w.cache.delete(id); },
        onJobDone: async (j) => { w.done.push(j); },
        fetchManifest: async () => ({ status: 200, scope: 's', body: { songs: w.manifest } }),
        fetchBatch: async (book, ids, signal) => {
            w.batches++;
            if (opts.hang) await new Promise((r) => { w.hangStarted = true; if (signal) signal.addEventListener('abort', () => { w.aborted = true; r(); }, { once: true }); });
            return { status: 200, scope: 's', body: { results: ids.map((id) => ({ id, status: 'ok', version: 1, html: '<p>' + id + '</p>' })) } };
        },
        listSavedIds: async () => { if (w.onList) await w.onList(); return new Set(w.cache.keys()); },
    };
    w.mgr = D.createDownloadManager(w.deps);
    w.job = async () => (await w.store.listJobs())[0];
    w.evictBook = (book) => w.mgr.evictSongbook(book, async () => { for (const k of [...w.cache.keys()]) w.cache.delete(k); });
    return w;
}

console.log('S1: a Cancel / Pause / Remove that arrives while the saved list is being checked is kept');
for (const what of ['cancel', 'pause', 'remove']) {
    const w = world();
    w.onList = async () => {
        w.onList = null;
        const j = await w.job();
        if (what === 'cancel') await w.mgr.cancel(j.id);
        if (what === 'pause') await w.mgr.pause(j.id);
        if (what === 'remove') await w.evictBook('MP');
    };
    await w.mgr.start({ songbook: 'MP', name: 'Mission Praise' }); await settle();
    const j = await w.job();
    const want = what === 'cancel' ? 'cancelled' : what === 'pause' ? 'paused' : undefined;
    ok(what + ': the job is not turned back into "downloading", and nothing is fetched', (what === 'remove' ? !j : (j && j.state === want)) && w.batches === 0 && w.cache.size === 0);
    if (what === 'remove') ok('remove: nothing is left in the saved list either', Object.keys(await w.store.getSaved('MP')).length === 0);
}
{
    const w = world();
    w.onList = async () => { w.onList = null; await w.mgr.clearAll('cache-cleared', async () => {}); };
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    ok('Clear cache during the check leaves no job and fetches nothing', (await w.store.listJobs()).length === 0 && w.batches === 0);
}
{
    const w = world();
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    ok('an ordinary download still finishes and reports once', (await w.job()).state === 'finished' && w.cache.size === 120 && w.done.length === 1);
}

console.log('small 1: Remove still empties the songs when the saved-state database fails');
{
    const store = D.createMemoryStore();
    store.clearSaved = async () => { throw new Error('idb down'); };
    const w = world({ store });
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    let threw = false;
    try { await w.evictBook('MP'); } catch (e) { threw = true; }
    ok('the stored songs are cleared even though the database refused', w.cache.size === 0 && !threw);
}
{
    const store = D.createMemoryStore();
    const w = world({ store });
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    store.listJobs = async () => { throw new Error('idb down'); };
    let threw = false;
    try { await w.evictBook('MP'); } catch (e) { threw = true; }
    ok('same when even the job list cannot be read', w.cache.size === 0 && !threw);
}

console.log('small 2: the count never passes the total');
{
    const w = world({ n: 100 });
    let calls = 0;
    w.deps.fetchManifest = async () => {
        calls++;
        const songs = w.manifest.map((s) => ({ ...s }));
        if (calls >= 2) for (let i = 0; i < 30; i++) songs[i].version = 2;      // 30 songs changed while we downloaded
        return { status: 200, scope: 's', body: { songs } };
    };
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    const j = await w.job();
    ok('after the extra pass, saved is not more than total', j.state === 'finished' && j.saved <= j.total && j.total === 100);
}

console.log('small 9: Remove stops requests that are running');
{
    const w = world({ hang: true });
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    ok('a request is in flight', w.hangStarted === true);
    await w.evictBook('MP'); await settle();
    ok('Remove aborted it', w.aborted === true && (await w.store.listJobs()).length === 0);
}

console.log('worker glue (read from the real source, run on fakes)');
const swSrc = fs.readFileSync(path.join(pub, 'service-worker.js.php'), 'utf8');
function braceBlock(src, startIdx) {
    let depth = 0, i = src.indexOf('{', startIdx);
    const from = i;
    for (; i < src.length; i++) { if (src[i] === '{') depth++; else if (src[i] === '}') { depth--; if (depth === 0) return src.slice(from, i + 1); } }
    return '';
}
{
    const at = swSrc.indexOf('listSavedIds: async () =>');
    const body = braceBlock(swSrc, at);
    const mk = (url) => ({ url });
    const caches = { open: async () => ({ keys: async () => [mk('https://x.test/api?page=song&id=MP-1'), mk('https://x.test/api?page=song&id=CP-22'), mk('https://x.test/api?page=songbook&id=MP'), mk('https://x.test/other?page=song&id=ZZ-9'), mk('not a url')] }) };
    const fn = new Function('caches', 'SAVED_CACHE', 'URL', 'return (async () => ' + body + ')();');
    const ids = await fn(caches, 'saved', URL);
    ok('the worker lists exactly the saved songs (and not book pages, other paths or junk)', ids instanceof Set && ids.size === 2 && ids.has('MP-1') && ids.has('CP-22'));
}
for (const withMgr of [true, false]) {
    const at = swSrc.indexOf("event.data.type === 'CLEAR_ALL_CACHES'");
    const block = braceBlock(swSrc, at);
    const sent = []; const deleted = []; let managerCleared = false;
    const names = ['a', 'b', 'c'];
    const run = new Function('event', 'caches', 'swDownloads', 'notifyClients', 'console', block);
    let waited = null;
    run({ data: { type: 'CLEAR_ALL_CACHES' }, waitUntil: (p) => { waited = p; } },
        { keys: async () => names, delete: async (n) => { deleted.push(n); return true; } },
        () => (withMgr ? { clearAll: async (why, fn) => { managerCleared = true; await fn(); } } : null),
        (m) => sent.push(m), console);
    await waited;
    ok('Clear cache (' + (withMgr ? 'through the manager' : 'no manager') + ') deletes every cache and answers CACHES_CLEARED', deleted.length === 3 && sent.some((m) => m.type === 'CACHES_CLEARED') && managerCleared === withMgr);
}
{
    const at = swSrc.indexOf("event.data.type === 'EVICT_SONGBOOK'");
    ok('Remove answers SONGBOOK_EVICTED even if the manager throws', /try\s*\{[^}]*mgr\.evictSongbook\([^}]*\}\s*catch/.test(strip(braceBlock(swSrc, at))));
}

console.log('S2: the older progress message, through the real settings.js listener');
const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/' });
Object.assign(globalThis, { window: dom.window, document: dom.window.document, localStorage: dom.window.localStorage, CustomEvent: dom.window.CustomEvent, Event: dom.window.Event });
dom.window.matchMedia = () => ({ matches: false, addEventListener() {} });
let swHandler = null;
Object.defineProperty(globalThis, 'navigator', { value: { onLine: true, serviceWorker: { addEventListener: (t, h) => { if (t === 'message') swHandler = h; }, removeEventListener() {}, controller: null } }, configurable: true, writable: true });
const { Settings } = await import(path.join(pub, 'js/modules/settings.js'));
const toasts = [];
const s = new Settings({ showToast: (t, k) => toasts.push(t + '|' + k), analytics: null });
for (const m of ['applyTheme', 'applyReduceMotion', 'applyReduceTransparency', 'applyFontSize', 'initConsentBanner', 'updateCacheStatus', 'updateSongbookCacheStatus']) s[m] = () => {};
try { s.init(); } catch (e) { console.log('  (init stopped: ' + e.message + ')'); }
ok('the page listens for worker messages', typeof swHandler === 'function');
const feed = (m) => swHandler && swHandler({ data: m });
const pre = () => { toasts.length = 0; };
const finishedToast = () => toasts.filter((t) => /downloaded for offline use|Downloaded \d+ songs/.test(t));
// the worker's own two functions
ok('download-core offers the two message makers', typeof D.legacyProgressMessage === 'function' && typeof D.legacyDoneMessage === 'function');
const wire = (w) => {
    w.deps.notify = (m) => { w.msgs.push(m); if (m.type === D.MSG.STATE) { const p = D.legacyProgressMessage(m.jobs); if (p) feed(p); } };
    w.deps.onJobDone = async (j) => { feed(D.legacyDoneMessage(j)); };
    w.mgr = D.createDownloadManager(w.deps);
};
{ const w = world(); wire(w); pre(); await w.mgr.publish(); await w.mgr.resumeAll(); await settle();
  ok('a status question with no jobs: no toast', toasts.length === 0); }
{ const w = world(); wire(w); await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle(); pre();
  await w.mgr.publish(); await w.mgr.resumeAll(); await settle();
  ok('a reload / first visit after a finished download: no toast', toasts.length === 0); }
{ const w = world(); wire(w); pre(); await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
  const t = finishedToast();
  ok('a real download that finishes: exactly one "All 120 songs downloaded" toast', t.length === 1 && /All 120 songs downloaded for offline use\|success/.test(t[0])); }
{ const w = world({ hang: true }); wire(w); await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle(); pre();
  await w.mgr.cancel((await w.job()).id); await settle();
  ok('cancel: no toast', finishedToast().length === 0); }
{ const w = world({ hang: true }); wire(w); await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle(); pre();
  await w.mgr.pause((await w.job()).id); await settle();
  ok('pause: no toast', finishedToast().length === 0); }
{ const w = world(); wire(w); await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle(); pre();
  await w.mgr.clearAll('cache-cleared', async () => {}); await w.evictBook('MP'); await settle();
  ok('Clear cache and Remove: no toast', finishedToast().length === 0); }
{ const w = world({ hang: true }); wire(w); pre(); await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
  ok('while a job is starting (nothing counted yet) it is not reported as complete', finishedToast().length === 0 && s._downloadState.active === true); }
{ pre(); feed({ type: 'CACHE_ALL_SONGS_PROGRESS', completed: 0, failed: 0, total: 0, done: false });
  ok('total 0 with done:false is still "in progress"', !Settings.downloadIsComplete({ completed: 0, failed: 0, total: 0, done: false }) && finishedToast().length === 0); }
{ const msg = D.legacyProgressMessage([]); ok('an empty list makes no message', msg === null);
  ok('only finished/cancelled/paused jobs make no message', D.legacyProgressMessage([{ state: 'finished', done: 5, failed: 0, total: 5, songbook: 'MP', name: 'x' }, { state: 'paused', done: 1, failed: 0, total: 5, songbook: 'CP', name: 'y' }]) === null); }

console.log('small 3/4: comment and unused function');
const dl = fs.readFileSync(path.join(pub, 'js/modules/downloads.js'), 'utf8');
ok('bootDownloads() no longer talks about handing a download to the browser', !/hand a running download|hand it to the browser|hands? .{0,30}to the browser/i.test(dl));
ok('the unused hasRunningDownload() is gone', !/hasRunningDownload/.test(dl));

console.log('small 8: the Wi-Fi waiting line names the data saver when that is the cause');
{
    const M = await import(path.join(pub, 'js/modules/downloads.js'));
    const j = { id: 'j', songbook: 'MP', name: 'Mission Praise', state: 'waiting-connection', total: 10, done: 3, failed: 0, problem: 'wifi-only' };
    Object.defineProperty(globalThis, 'navigator', { value: { connection: { type: 'wifi', saveData: true } }, configurable: true, writable: true });
    ok('data saver on Wi-Fi is named', /data saver/i.test(M.describeJob(j).text));
    Object.defineProperty(globalThis, 'navigator', { value: { connection: { type: 'cellular' } }, configurable: true, writable: true });
    ok('mobile data keeps the plain Wi-Fi wording', /waiting for Wi-Fi/.test(M.describeJob(j).text) && !/data saver/i.test(M.describeJob(j).text));
}

console.log('docs');
const cl = fs.readFileSync(path.join(root, 'CHANGELOG.md'), 'utf8').split('\n');
const iHead = cl.findIndex((l) => /^## \[unreleased\]/i.test(l));
const iD138 = cl.findIndex((l) => /D-138/.test(l));
ok('the D-138 entry sits under the [unreleased] heading', iHead > -1 && iD138 > iHead && cl.slice(0, iHead).every((l) => l.trim() === ''));
ok('the older W4 entry says it was withdrawn by D-138', cl.some((l) => /Background Fetch/i.test(l) && /withdrawn by D-138/.test(l)));
const help = fs.readFileSync(path.join(pub, 'includes/pages/help.php'), 'utf8');
ok('help says downloads carry on only while iHymns stays open', /while iHymns stays open/.test(help));
console.log(failed === 0 ? '\nAll second-review assertions passed.' : '\n' + failed + ' FAILED');
process.exit(failed === 0 ? 0 : 1);
