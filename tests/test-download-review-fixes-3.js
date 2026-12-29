/**
 * #2416 third review (Opus review of a8d9fcc8, real Edge).
 *
 * S-A  Settings must never stay on "Downloading…" after Cancel, Pause, Remove, Clear cache, an empty book (404),
 *      a song list that cannot be fetched, or a change of reading rights: a quiet "stopped" message puts the button,
 *      the status line, the bar and the page's active flag back, with no toast.
 * S-B  Cancel / Pause / Resume read and write under the lock, so a batch being saved cannot undo them.
 * small: one toast when the LAST book ends; counts only this round's jobs; empty book wording.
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

console.log('S-A: the page goes back to rest, quietly, for every way a download ends or stops');
const cases = {
    cancel:  { opts: { hang: true }, act: async (w) => { await w.mgr.cancel((await w.job()).id); } },
    pause:   { opts: { hang: true }, act: async (w) => { await w.mgr.pause((await w.job()).id); } },
    remove:  { opts: { hang: true }, act: async (w) => { await w.mgr.evictSongbook('MP', async () => { w.cache.clear(); }); } },
    'clear cache': { opts: { hang: true }, act: async (w) => { await w.mgr.clearAll('cache-cleared', async () => { w.cache.clear(); }); } },
    'empty book (404)': { opts: { status: { MP: 404 } }, act: async () => {} },
    'song list cannot be fetched': { opts: { status: { MP: 500 } }, act: async () => {}, retries: true },
    'reading rights changed': { opts: { batchScope: 'other' }, act: async () => {} },
};
for (const [name, c] of Object.entries(cases)) {
    const w = world(c.opts); wire(w); pageStartsDownload();
    await w.mgr.start({ songbook: 'MP', name: 'Mission Praise' }); await settle();
    await c.act(w); await settle();
    ok(name + ': button, songbook buttons, status, bar and active flag all back to rest', atRest());
    ok(name + ': no toast', noToast());
}
{ const w = world({ status: { MP: 404 } }); wire(w); pageStartsDownload();
  await w.mgr.start({ songbook: 'MP', name: 'Mission Praise' }); await settle();
  ok('empty book: the status line says there is nothing to save yet', /nothing to save yet/i.test($('download-songs-status').textContent)); }
{ // a real finish still ends with ONE toast and a green-ish final line
  const w = world(); wire(w); pageStartsDownload();
  await w.mgr.start({ songbook: 'MP', name: 'Mission Praise' }); await settle();
  ok('a real finish: one "All 120 songs downloaded" toast', toasts.filter((t) => /All 120 songs downloaded/.test(t)).length === 1 && s._downloadState.active === false && $('download-all-songs-btn').disabled === false); }
{ const before = s._downloadState; toasts.length = 0; feed({ type: 'CACHE_ALL_SONGS_PROGRESS', quiet: true, stopped: true, done: true, completed: 0, failed: 0, total: 0, status: '' });
  ok('a quiet stop with nothing running here changes nothing', s._downloadState === before && noToast()); }

console.log('small 1/2: Download All (several books) — one toast at the very end; only this round is counted');
{
    const w = world({ n: 10 }); wire(w);
    w.store.putJob({ id: 'old', songbook: 'ZZ', name: 'Old', state: 'finished', total: 500, saved: 500, failed: 0, createdAt: 1, updatedAt: 2 });
    pageStartsDownload(); s._downloadState = { active: true, completed: 0, failed: 0, total: 30 };
    const seen = [];
    const origUpdate = s.updateDownloadProgress.bind(s);
    s.updateDownloadProgress = (d) => { seen.push(d); origUpdate(d); };
    await w.mgr.start({ songbook: 'AA', name: 'A' }); await w.mgr.start({ songbook: 'BB', name: 'B' }); await w.mgr.start({ songbook: 'CC', name: 'C' }); await settle();
    const finishedToasts = toasts.filter((t) => /downloaded for offline use|Downloaded \d+ songs/.test(t));
    ok('exactly one finished toast for three books', finishedToasts.length === 1);
    ok('the one toast names the totals (30 songs), not one book and not the old 500', /All 30 songs downloaded/.test(finishedToasts[0] || ''));
    ok('no progress figure ever counted the old finished job (total never above 30)', seen.every((d) => (d.total || 0) <= 30));
    ok('the button is back at the end, the bar green', atRest() || ($('download-all-songs-btn').disabled === false && s._downloadState.active === false));
    ok('the bar is green only at the end', $('download-songs-bar').classList.contains('bg-success'));
}
{
    // mid-way: after the FIRST book of two finishes the page is still busy
    const w = world({ n: 10 }); wire(w); pageStartsDownload();
    let midway = null;
    const origDone = w.deps.onJobDone;
    let count = 0;
    w.deps.onJobDone = async (j) => { await origDone(j); count++; if (count === 1) midway = { disabled: $('download-all-songs-btn').disabled, active: s._downloadState.active, green: $('download-songs-bar').classList.contains('bg-success'), toast: toasts.length }; };
    w.mgr = D.createDownloadManager(w.deps);
    await w.mgr.start({ songbook: 'AA', name: 'A' }); await w.mgr.start({ songbook: 'BB', name: 'B' }); await settle();
    ok('after the first of two books: still busy, button disabled, bar not green, no toast', midway && midway.disabled === true && midway.active === true && midway.green === false && midway.toast === 0);
}
{
    const jobs = [
        { id: 'o', songbook: 'ZZ', state: 'finished', total: 500, done: 500, failed: 0, createdAt: 1, updatedAt: 2 },
        { id: 'a', songbook: 'AA', state: 'downloading', total: 10, done: 4, failed: 0, createdAt: 100, updatedAt: 150, name: 'A' },
    ];
    const p = D.legacyProgressMessage(jobs);
    ok('the progress message leaves out a job that finished before this round', p.total === 10 && p.completed === 4);
}

console.log('S-B: Cancel / Pause / Resume are not lost to a batch being saved');
for (const what of ['cancel', 'pause']) {
    let lost = 0; const tries = 25;
    for (let t = 0; t < tries; t++) {
        const w = world({ n: 60 }); wire(w);
        let hit = false;
        w.onSave = async () => { await new Promise((r) => setImmediate(r)); if (!hit) { hit = true; const j = await w.job(); (what === 'cancel' ? w.mgr.cancel(j.id) : w.mgr.pause(j.id)); } };
        await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
        const j = await w.job();
        const want = what === 'cancel' ? 'cancelled' : 'paused';
        if (j.state !== want) lost++;
        // and it must not restart by itself on the next visit
        await w.mgr.resumeAll(); await settle();
        const j2 = await w.job();
        if (j2.state !== want) lost++;
    }
    ok(what + ' during saveSong: 0 lost in ' + tries + ' tries', lost === 0);
}
for (const what of ['cancel', 'pause']) {
    let lost = 0; const tries = 25;
    for (let t = 0; t < tries; t++) {
        const w = world({ n: 60 }); wire(w);
        w.onList = async () => { w.onList = null; const j = await w.job(); what === 'cancel' ? w.mgr.cancel(j.id) : w.mgr.pause(j.id); await new Promise((r) => setImmediate(r)); };
        await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
        const j = await w.job();
        if (j.state !== (what === 'cancel' ? 'cancelled' : 'paused')) lost++;
    }
    ok(what + ' during listSavedIds: 0 lost in ' + tries + ' tries', lost === 0);
}
{
    const w = world({ n: 60, hang: true }); wire(w);
    await w.mgr.start({ songbook: 'MP', name: 'x' }); await settle();
    const id = (await w.job()).id;
    await w.mgr.pause(id); await w.mgr.resume(id);
    ok('resume after pause makes the job runnable again', ['waiting', 'downloading'].includes((await w.job()).state));
}
const core = strip(fs.readFileSync(path.join(pub, 'js/sw/download-core.js'), 'utf8'));
ok('cancel() / pause() / resume() each use lock(', ['async function cancel', 'async function pause', 'async function resume('].every((k) => { const i = core.indexOf(k); return i > 0 && /lock\(/.test(core.slice(i, i + 700)); }));

console.log('small 3 / guards: wording, worker wiring, and the two checks that must stay');
const dl = fs.readFileSync(path.join(pub, 'js/modules/downloads.js'), 'utf8');
const M = await import(path.join(pub, 'js/modules/downloads.js'));
ok('an empty book reads "nothing to save yet"', /nothing to save yet/i.test(M.describeJob({ id: 'j', songbook: 'MP', name: 'Mission Praise', state: 'finished', total: 0, done: 0, failed: 0, problem: 'empty' }).text));
ok('a normal finished book still reads "saved for offline use"', /saved for offline use/.test(M.describeJob({ id: 'j', songbook: 'MP', name: 'Mission Praise', state: 'finished', total: 5, done: 5, failed: 0 }).text));
const sw = strip(fs.readFileSync(path.join(pub, 'service-worker.js.php'), 'utf8'));
ok('the worker sends the quiet stop (legacyStateMessage) and the finished message with the job list', /legacyStateMessage\(/.test(sw) && /legacyDoneMessage\(job, allJobs\)/.test(sw));
ok('runJob keeps the "still downloading?" check before writing the saved list', /cur\.state !== STATE\.DOWNLOADING/.test(core));
ok('runJob keeps the generation check before writing the saved list', /cur\.generation !== \(await deps\.store\.getGeneration\(\)\)/.test(core));
{ // behaviour: remove each check in a copy and the S1 scenario goes wrong
    const src = fs.readFileSync(path.join(pub, 'js/sw/download-core.js'), 'utf8');
    const run = async (mut, mode) => {
        const sb = { setImmediate, console, Promise, JSON, Math, Object, Array, Error, AbortController }; sb.self = sb;
        vm.runInNewContext(mut(src), sb); const DD = sb.IHYMNS_DOWNLOADS;
        const store = DD.createMemoryStore(); let cache = new Set();
        const deps = { store, notify() {}, now: (() => { let c = 0; return () => ++c; })(), sleep: async () => {}, freeSpace: async () => null, saveSong: async (id) => { cache.add(id); }, removeSong: async () => {},
            fetchManifest: async () => ({ status: 200, scope: 's', body: { songs: Array.from({ length: 30 }, (_, i) => ({ id: 'MP-' + i, version: 1 })) } }),
            fetchBatch: async (b, ids) => ({ status: 200, scope: 's', body: { results: ids.map((id) => ({ id, status: 'ok', version: 1, html: 'x' })) } }) };
        let mgr;
        deps.listSavedIds = async () => { deps.listSavedIds = null; const j = (await store.listJobs())[0]; if (mode === 'cancel') await mgr.cancel(j.id); else await store.setGeneration(5); return new Set(); };
        mgr = DD.createDownloadManager(deps);
        await mgr.start({ songbook: 'MP', name: 'x' }); await settle();
        return { jobs: await store.listJobs(), cache };
    };
    for (const mode of ['cancel', 'generation']) {
        const hold = (r) => r.jobs[0] && r.jobs[0].queue !== null && mode === 'cancel' ? r.jobs[0].state === 'cancelled' && r.jobs[0].queue.length === 0 : (r.jobs[0] && r.jobs[0].queue === null);
        const good = await run((x) => x, mode);
        ok('baseline (' + mode + ' during the saved-list check): the late reply writes nothing', hold(good) && good.cache.size === 0);
        const bad = await run((x) => x.split(mode === 'cancel' ? 'cur.state !== STATE.DOWNLOADING' : 'cur.generation !== (await deps.store.getGeneration())').join('false'), mode);
        ok('mutation: removing the ' + (mode === 'cancel' ? 'still-downloading' : 'generation') + ' check goes red', !hold(bad));
    }
}

if (failed) { console.log('\n' + failed + ' FAILED'); process.exit(1); }
console.log('\nAll download review-3 checks passed');
