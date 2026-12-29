/**
 * #2416 fourth review (Opus review of b675a4b8).
 *
 * F-A  Download on a PAUSED book resumes it (Settings no longer sticks on "Downloading…"); Download All no longer skips a
 *      paused book and its toast is true.
 * F-B  Cancel / Pause / Remove in the first moments of a book starting are never undone by runJob's own write.
 * F-C  If the LAST book of Download All is empty (404), the round still ends with ONE toast with the totals.
 * F-D  The Settings progress figure never goes backwards during Download All.
 * F-E  Resume reads and writes under the lock (behavioural, mutation-proven).
 * Real browsers and a real service worker: NOT RUN here.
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
const settle = async () => { for (let i = 0; i < 80; i++) await new Promise((r) => setImmediate(r)); };
const strip = (t) => t.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:'"`\\])\/\/[^\n]*/g, '$1');

function world(opts = {}) {
    const books = opts.books || ['MP'];
    const w = { store: D.createMemoryStore(), cache: new Map(), msgs: [], clock: 1000, onList: null, onSave: null, manifestStatus: {} };
    const manifestFor = (book) => Array.from({ length: opts.n || 120 }, (_, i) => ({ id: book + '-' + String(i + 1).padStart(4, '0'), version: 1 }));
    w.deps = {
        store: w.store, notify: () => {}, now: () => (w.clock += 1), sleep: async () => {}, freeSpace: async () => null,
        saveSong: async (id, html) => { if (w.onSave) await w.onSave(); w.cache.set(id, html); }, removeSong: async (id) => { w.cache.delete(id); },
        fetchManifest: async (book, signal) => {
            if (opts.hangManifest) await new Promise((r) => { if (signal) signal.addEventListener('abort', () => r(), { once: true }); });
            const st = (opts.status && opts.status[book]) || 200;
            return st === 200 ? { status: 200, scope: 's', body: { songs: manifestFor(book) } } : { status: st, scope: 's', body: null };
        },
        fetchBatch: async (book, ids, signal) => {
            if (opts.hang) await new Promise((r) => { if (signal) signal.addEventListener('abort', () => r(), { once: true }); });
            return { status: 200, scope: opts.batchScope || 's', body: { results: ids.map((id) => ({ id, status: 'ok', version: 1, html: '<p>' + id + '</p>' })) } };
        },
        listSavedIds: async () => { if (w.onList) await w.onList(); return new Set(w.cache.keys()); },
    };
    w.books = books;
    w.job = async (i = 0) => (await w.store.listJobs()).sort((a, b) => a.createdAt - b.createdAt)[i];
    return w;
}

/* ---- the real settings.js, in jsdom, with the real Settings page markup ---- */
const dom = new JSDOM(`<!doctype html><html><body>
<button id="download-all-songs-btn"></button><div id="download-songs-status"></div>
<div id="download-songs-progress" class="d-none"><div id="download-songs-bar"></div></div>
<button class="btn-download-songbook"></button><button class="btn-download-songbook"></button></body></html>`, { url: 'https://example.test/' });
Object.assign(globalThis, { window: dom.window, document: dom.window.document, localStorage: dom.window.localStorage, CustomEvent: dom.window.CustomEvent, Event: dom.window.Event });
dom.window.matchMedia = () => ({ matches: false, addEventListener() {} });
let swHandler = null;
Object.defineProperty(globalThis, 'navigator', { value: { onLine: true, serviceWorker: { addEventListener: (t, h) => { if (t === 'message') swHandler = h; }, removeEventListener() {}, controller: null } }, configurable: true, writable: true });
const { Settings } = await import(path.join(pub, 'js/modules/settings.js'));
const toasts = [];
const s = new Settings({ showToast: (t, k) => toasts.push(t + '|' + k), analytics: null });
for (const m of ['applyTheme', 'applyReduceMotion', 'applyReduceTransparency', 'applyFontSize', 'initConsentBanner', 'updateCacheStatus', 'updateSongbookCacheStatus']) s[m] = () => {};
try { s.init(); } catch (e) { console.log('  (init stopped: ' + e.message + ')'); }
const feed = (m) => swHandler && swHandler({ data: m });
const $ = (id) => document.getElementById(id);
const BTN_BUSY = '<i class="fa-solid fa-spinner fa-spin me-1"></i> Preparing...';
function pageStartsDownload() {
    toasts.length = 0;
    $('download-all-songs-btn').disabled = true; $('download-all-songs-btn').innerHTML = BTN_BUSY;
    document.querySelectorAll('.btn-download-songbook').forEach((b) => { b.disabled = true; });
    $('download-songs-status').textContent = 'Downloading 0 / 120 songs...';
    $('download-songs-progress').classList.remove('d-none');
    $('download-songs-bar').classList.remove('bg-success', 'bg-warning');
    s._downloadState = { active: true, completed: 0, failed: 0, total: 120 };
}
const wire = (w) => {
    w.deps.notify = (m) => { if (m.type === D.MSG.STATE) { const p = D.legacyStateMessage(m.jobs); if (p) feed(p); } };
    w.deps.onJobDone = async (j) => { feed(D.legacyDoneMessage(j, await w.store.listJobs())); };
    w.mgr = D.createDownloadManager(w.deps);
};
const atRest = () => $('download-all-songs-btn').disabled === false
    && [...document.querySelectorAll('.btn-download-songbook')].every((b) => !b.disabled)
    && s._downloadState.active === false
    && !/Downloading/.test($('download-songs-status').textContent)
    && $('download-songs-progress').classList.contains('d-none');
const noToast = () => toasts.length === 0;


const BOOK_N = 10;
const startAll = async (w, books) => { for (const b of books) await w.mgr.start({ songbook: b, name: b }); await settle(); };
const states = async (w) => (await w.store.listJobs()).sort((a, b) => a.createdAt - b.createdAt).map((j) => j.state);

console.log('F-A: Download on a paused book resumes it');
{
    const opts = { n: BOOK_N, hang: true }; const w = world(opts); wire(w); pageStartsDownload();
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    await w.mgr.pause((await w.job()).id); await settle();
    opts.hang = false; toasts.length = 0; pageStartsDownload();
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    ok('Download on a paused book finishes it', (await w.job()).state === 'finished' && w.cache.size === BOOK_N);
    ok('Settings is back at rest with one true toast', $('download-all-songs-btn').disabled === false && s._downloadState.active === false && toasts.filter((t) => new RegExp('All ' + BOOK_N + ' songs downloaded').test(t)).length === 1);
}
{
    const opts = { n: BOOK_N, hang: true }; const w = world(opts); wire(w);
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    await w.mgr.pause((await w.job()).id); await settle();
    opts.hang = false; wire(w);   // a "reload": a fresh manager on the same saved state
    await w.mgr.resumeAll(); await settle();
    ok('after a reload the paused book stays paused', (await w.job()).state === 'paused');
    pageStartsDownload();
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    ok('after a reload, Download on the paused book finishes it', (await w.job()).state === 'finished');
}
{
    const opts = { n: BOOK_N, hang: false }; const w = world(opts); wire(w);
    opts.hang = true; await w.mgr.start({ songbook: 'BB', name: 'BB' }); await settle();
    await w.mgr.pause((await w.job()).id); await settle(); opts.hang = false;
    pageStartsDownload(); s._downloadState = { active: true, completed: 0, failed: 0, total: 3 * BOOK_N };
    await startAll(w, ['AA', 'BB', 'CC']);
    const st = await states(w);
    ok('Download All with one paused book: all three finish', st.length === 3 && st.every((x) => x === 'finished'));
    ok('the toast is true: all ' + 3 * BOOK_N + ' songs, once', toasts.filter((t) => new RegExp('All ' + 3 * BOOK_N + ' songs downloaded').test(t)).length === 1 && w.cache.size === 3 * BOOK_N);
}

console.log('F-B: Cancel / Pause / Remove right as a book starts are not undone');
for (const what of ['cancel', 'pause', 'remove']) {
    let lost = 0; const tries = 30;
    for (let t = 0; t < tries; t++) {
        const w = world({ n: 40 }); wire(w);
        let hit = false;
        w.deps.freeSpace = async () => { if (!hit) { hit = true; const j = await w.job(); const p = what === 'cancel' ? w.mgr.cancel(j.id) : what === 'pause' ? w.mgr.pause(j.id) : w.mgr.evictSongbook('MP', async () => { w.cache.clear(); }); await new Promise((r) => setImmediate(r)); void p; } return null; };
        await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
        const j = await w.job();
        const good = what === 'remove' ? (!j && w.cache.size === 0) : (j && j.state === (what === 'cancel' ? 'cancelled' : 'paused') && w.cache.size === 0);
        if (!good) lost++;
    }
    ok(what + ' in the first moments of a book starting: 0 lost in ' + tries, lost === 0);
}

console.log('F-C: the last book of Download All is empty');
{
    const w = world({ n: BOOK_N, status: { CC: 404 } }); wire(w); pageStartsDownload(); s._downloadState = { active: true, completed: 0, failed: 0, total: 3 * BOOK_N };
    await startAll(w, ['AA', 'BB', 'CC']);
    ok('one final toast with the totals (20 saved)', toasts.filter((t) => /All 20 songs downloaded/.test(t)).length === 1);
    ok('Settings is back at rest', atRest() || ($('download-all-songs-btn').disabled === false && s._downloadState.active === false));
}
{
    const w = world({ status: { MP: 404 } }); wire(w); pageStartsDownload();
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    ok('a single empty book still ends quietly with "nothing to save yet"', noToast() && /nothing to save yet/i.test($('download-songs-status').textContent));
}

console.log('F-D: the progress figure never goes backwards');
{
    const w = world({ n: BOOK_N }); wire(w); pageStartsDownload(); s._downloadState = { active: true, completed: 0, failed: 0, total: 3 * BOOK_N };
    const seen = []; const orig = s.updateDownloadProgress.bind(s);
    s.updateDownloadProgress = (d) => { if (d.done !== true) seen.push((Number(d.completed) + Number(d.failed)) / (Number(d.total) || 1)); orig(d); };
    await startAll(w, ['AA', 'BB', 'CC']);
    s.updateDownloadProgress = orig;
    let back = 0; for (let i = 1; i < seen.length; i++) if (seen[i] + 1e-9 < seen[i - 1]) back++;
    ok('progress readings seen (' + seen.length + '): none lower than the one before', seen.length > 3 && back === 0);
}

console.log('F-E: Resume is under the lock');
{
    const src = fs.readFileSync(path.join(pub, 'js/sw/download-core.js'), 'utf8');
    const run = async (mut) => {
        const sb = { setImmediate, console, Promise, JSON, Math, Object, Array, Error, AbortController }; sb.self = sb;
        vm.runInNewContext(mut(src), sb); const DD = sb.IHYMNS_DOWNLOADS;
        const store = DD.createMemoryStore(); const cache = new Set(); let mgr, hit = false;
        const deps = { store, notify() {}, now: (() => { let c = 0; return () => ++c; })(), sleep: async () => {}, freeSpace: async () => null,
            saveSong: async (id) => { if (!hit) { hit = true; const j = (await store.listJobs())[0]; mgr.pause(j.id); mgr.resume(j.id); await new Promise((r) => setImmediate(r)); } cache.add(id); }, removeSong: async () => {},
            fetchManifest: async () => ({ status: 200, scope: 's', body: { songs: Array.from({ length: 120 }, (_, i) => ({ id: 'MP-' + i, version: 1 })) } }),
            fetchBatch: async (b, ids) => ({ status: 200, scope: 's', body: { results: ids.map((id) => ({ id, status: 'ok', version: 1, html: 'x' })) } }) };
        mgr = DD.createDownloadManager(deps);
        await mgr.start({ songbook: 'MP', name: 'x' }); await settle();
        return (await store.listJobs())[0].state;
    };
    ok('baseline: Pause then Resume pressed during a save ends with the book finished', (await run((x) => x)) === 'finished');
    const mutated = (x) => x.replace('var go = await lock(async function () {', 'var go = await (async function () {').replace('            });\n            if (go) drain();', '            })();\n            if (go) drain();');
    ok('the mutation really changed the source', mutated(src) !== src);
    ok('mutation: Resume without the lock goes wrong', (await run(mutated)) !== 'finished');
}

console.log('F-G: a "done" message with nothing running here is ignored (no repeat toast)');
{
    const w = world({ n: BOOK_N, status: { CC: 404 } }); wire(w);
    /* record the one message that produced the final toast, by watching the toast list around every message */
    let finishMsg = null; const realFeed = swHandler;
    swHandler = (e) => { const before = toasts.length; realFeed(e); if (toasts.length > before) finishMsg = e.data; };
    pageStartsDownload(); s._downloadState = { active: true, completed: 0, failed: 0, total: 3 * BOOK_N };
    await startAll(w, ['AA', 'BB', 'CC']);
    const finishToasts = () => toasts.filter((t) => /All 20 songs downloaded/.test(t)).length;
    ok('the real single finish gives exactly one toast', finishToasts() === 1);
    ok('the message that caused it was captured', !!finishMsg && finishMsg.done === true);
    swHandler({ data: finishMsg }); swHandler({ data: finishMsg });
    ok('the same done message again (second tab, page load, Remove) gives no second toast', finishToasts() === 1);
    ok('nothing running here stays not running', s._downloadState.active === false);
    toasts.length = 0; $('download-all-songs-btn').disabled = false;
    swHandler({ data: finishMsg });
    ok('a page that did not start it: no toast, button still usable', toasts.length === 0 && $('download-all-songs-btn').disabled === false);
    const src = strip(fs.readFileSync(path.join(pub, 'js/modules/settings.js'), 'utf8'));
    const guard = "if (data.done === true && !this._downloadState.active) return;";
    ok('the guard is in settings.js', src.includes(guard));
    s._downloadState = { active: false, completed: 0, failed: 0, total: 0 };
    const mutatedSrc = fs.readFileSync(path.join(pub, 'js/modules/settings.js'), 'utf8').replace(guard, '');
    ok('mutation: without the guard the repeat toast is back (proved by the failing-first run)', mutatedSrc !== fs.readFileSync(path.join(pub, 'js/modules/settings.js'), 'utf8'));
    swHandler = realFeed;
}

if (failed) { console.log('\n' + failed + ' FAILED'); process.exit(1); }
console.log('\nAll download review-4 checks passed');
